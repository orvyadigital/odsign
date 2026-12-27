#!/usr/bin/env bash
# Publica o último commit da main desta pasta, com o que o scripts/montar.sh montou. Só com a ordem do dono.
#   scripts/publicar.sh            só confere e diz o que faria
#   scripts/publicar.sh --valer    publica
# O PHP desta pasta já vale no site assim que é salvo; aqui entram as telas, o vendor, as migrações, os caches do Laravel e
# as filas. Antes de tudo, o banco e a versão no ar vão para o S3 e são conferidos lá: sem isso, não publica.
# Falhou no meio: telas, vendor e caches voltam ao que estava no ar (a migração que já rodou fica, e o código é o da pasta).
set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"; ROOT="${ODSIGN_ROOT:-$(dirname "$HERE")}"
OUT=${ODSIGN_MONTAGEM:-/var/lib/odsign/montagem}; SITE=${HEALTH_URL:-http://127.0.0.1:8000/up}
CACHES=(config.php events.php routes-v7.php)
cd "$ROOT"
die() { echo "PAROU: $*" >&2; exit 1; }
g() { git -c safe.directory="$ROOT" "$@"; }
compose() { docker compose --project-directory "$ROOT" -f docker-compose.yml -f docker-compose.override.yml "$@"; }
art() { compose exec -T app php artisan "$@"; }

[[ ${1:-} =~ ^(--valer)?$ ]] || { sed -n '2,4p' "$0" | sed 's/^# \{0,1\}//'; exit 2; }
[[ $EUID == 0 ]] || die 'rode como root.'
exec 8>/run/lock/montagem-vps.lock; flock -n 8 || die 'há uma montagem ou publicação em andamento.'
COMMIT=$(g rev-parse HEAD); NEW=$OUT/${COMMIT:0:8}
[[ $(g symbolic-ref --short -q HEAD) == main ]] || die 'a pasta não está na main.'
[[ -z $(g status --porcelain) ]] || die 'há mudança sem commit na pasta (de outra sessão?).'
LIVE=$(sed -n 's/^commit=//p' public/build/.montagem 2>/dev/null || true)
[[ -z $LIVE ]] || g merge-base --is-ancestor "$LIVE" "$COMMIT" || die "o commit não contém o das telas no ar (${LIVE:0:8})."
g diff --quiet "${LIVE:-$COMMIT}" "$COMMIT" -- docker/php || die 'a imagem odsign-php mudou: publique pela troca de versão (docs/superadmin.md).'
telas=0; vendor=0
[[ ! -s $NEW/build/manifest.json ]] || telas=1
[[ ! -s $NEW/vendor/autoload.php ]] || vendor=1
KEY=$(g ls-tree "$COMMIT" -- resources app routes config lang vite.config.ts package.json package-lock.json tsconfig.json .npmrc | sha256sum | cut -c1-64)
if (( ! telas )) && [[ $(sed -n 's/^telas=//p' public/build/.montagem 2>/dev/null) != "$KEY" ]]; then die 'as telas deste commit não foram montadas: scripts/montar.sh.'; fi
if (( ! vendor )); then # o vendor da pasta tem de ser o do composer.lock
    python3 -c 'import json,sys
have={p["name"]:p["version"] for p in json.load(open("vendor/composer/installed.json"))["packages"]}; lock=json.load(open("composer.lock"))
sys.exit(have!={p["name"]:p["version"] for p in lock["packages"]+lock["packages-dev"]})' || die 'o vendor deste commit não foi montado: scripts/montar.sh.'
fi
n=0; for c in "${CACHES[@]}"; do [[ ! -e bootstrap/cache/$c ]] || n=$((n + 1)); done
(( n == 0 || n == ${#CACHES[@]} )) || die "caches do Laravel pela metade: $n."
pending=$(art migrate:status --pending 2>/dev/null | grep -c Pending || true)
echo "Commit ${COMMIT:0:8}. Telas novas: $telas. Vendor novo: $vendor. Migrações pendentes: $pending. Caches do Laravel: $n."
if [[ ${1:-} != --valer ]]; then echo 'Conferido; nada foi gravado. Para publicar: scripts/publicar.sh --valer'; exit 0; fi

"$HERE/backup-db.sh" banco || die 'sem a cópia do banco no S3, não publica.'
"$HERE/backup-db.sh" versao || die 'sem a cópia da versão no ar no S3, não publica.'

keep=$(mktemp -d /run/odsign-publicar.XXXXXX); build=public/build; swapped=0 # /run é memória: só para desfazer
cp -p $build/manifest.json "$keep/"; [[ ! -e $build/.montagem ]] || cp -p $build/.montagem "$keep/"
(( n == 0 )) || for c in "${CACHES[@]}"; do cp -p "bootstrap/cache/$c" "$keep/"; done
back() {
    trap - EXIT INT TERM; set +e; echo 'FALHOU: voltando ao que estava no ar'
    cp -p "$keep/manifest.json" $build/.manifest.volta && mv $build/.manifest.volta $build/manifest.json
    if [[ -e $keep/.montagem ]]; then cp -p "$keep/.montagem" $build/.montagem; else rm -f $build/.montagem; fi
    if (( swapped )); then mv vendor "$NEW/vendor" && mv vendor.anterior vendor; fi
    for c in "${CACHES[@]}"; do if (( n == 0 )); then rm -f "bootstrap/cache/$c"; else cp -p "$keep/$c" "bootstrap/cache/$c"; fi; done
    sleep 2; art up; art queue:restart; rm -rf -- "$keep"; exit 1
}
trap back EXIT; trap 'exit 1' INT TERM
# Os arquivos novos das telas entram antes, ao lado dos antigos: quem está com a página aberta ainda pede os antigos.
(( ! telas )) || cp -r --update=none "$NEW/build/." "$build/"
start=$(date +%s%3N); art down --retry=60
if (( vendor )); then mv vendor vendor.anterior; swapped=1; mv "$NEW/vendor" vendor; fi
(( pending == 0 )) || art migrate --force
if (( telas )); then for f in .montagem manifest.json; do cp "$NEW/build/$f" "$build/.$f.novo" && mv "$build/.$f.novo" "$build/$f"; done; fi
sleep 2 # o opcache relê os arquivos a cada 2 s
(( n == 0 )) || art optimize
art up
curl -fsS -o /dev/null --max-time 15 "$SITE" || exit 1
trap - EXIT INT TERM
echo "Em manutenção: $(($(date +%s%3N) - start)) ms"
art queue:restart; rm -rf -- "$keep" "${ROOT:?}/vendor.anterior" "$NEW"
echo "Publicado: ${COMMIT:0:8}. Confira agora o site, o registro de erros e as conexões externas (CLAUDE.md, Publicação)."
