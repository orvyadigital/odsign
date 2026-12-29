#!/usr/bin/env bash
# Monta neste servidor o que o git não traz: as telas (public/build), o vendor e a imagem odsign-php. Nunca publica.
#   scripts/montar.sh                      só confere e diz o que faria
#   scripts/montar.sh --montar             monta as telas (e o vendor, se o composer.lock mudou) do último commit da main
#   scripts/montar.sh --imagem <versão>    monta a imagem odsign-php:<versão> (usado na troca de versão)
#
# - Só o que está no commit entra: o código sai do git para uma pasta temporária, apagada no fim.
# - Tudo roda em contêiner com limite de memória e de processador, e é o primeiro a ser encerrado se faltar memória. Um
#   vigia interrompe a montagem se a memória livre da máquina ficar baixa.
# - Reaproveita o node_modules da pasta quando ele é o do package-lock.json, e as telas no ar quando nada delas mudou.
# - Uma tarefa pesada por vez, contando as do Orvya, que divide a máquina: a trava é a mesma.
# O resultado fica em /var/lib/odsign/montagem/<commit> até ser publicado (scripts/publicar.sh); a montagem nova apaga as
# anteriores. Limites, por variável: MONTAGEM_MEM_MB, MONTAGEM_CPUS, MONTAGEM_FOLGA_MB (o que deve sobrar livre além do
# limite), MONTAGEM_MINIMO_MB (abaixo disso o vigia interrompe) e MONTAGEM_DISCO_GB.
set -uo pipefail
ROOT="${ODSIGN_ROOT:-$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)}"
cd "$ROOT" || exit 1
if [[ ${1:-} == --imagem ]]; then MEM_MB=3072; else MEM_MB=2048; fi
MEM_MB=${MONTAGEM_MEM_MB:-$MEM_MB}; CPUS=${MONTAGEM_CPUS:-2}; FOLGA_MB=${MONTAGEM_FOLGA_MB:-2500}
MINIMO_MB=${MONTAGEM_MINIMO_MB:-1200}; DISCO_GB=${MONTAGEM_DISCO_GB:-15}
OUT=${ODSIGN_MONTAGEM:-/var/lib/odsign/montagem}
NODE='node:22-bookworm-slim'
BUILDKIT='moby/buildkit:v0.27.1@sha256:1e110c71d389d6d24f67b9438e2f7b8da749a6ff407b22a1631e025c95599368'
BOX=montagem-odsign
SITE=${HEALTH_URL:-http://127.0.0.1:8000/up}
# O que muda as telas. O Tailwind também lê as classes do PHP e do Blade.
TELAS=(resources app routes config lang vite.config.ts package.json package-lock.json tsconfig.json .npmrc)
MODE=${1:-conferir}; VERSION=${2:-}

say() { printf '%s\n' "$*"; }
die() { printf 'PAROU: %s\n' "$*" >&2; exit 1; }
free_mb() { awk '/^MemAvailable:/ {print int($2 / 1024)}' /proc/meminfo; }
g() { git -c safe.directory="$ROOT" "$@"; }

[[ $MODE =~ ^(conferir|--montar|--imagem|--chaves)$ ]] || { sed -n '2,5p' "$0" | sed 's/^# \{0,1\}//'; exit 2; }
[[ $MODE != --imagem || $VERSION =~ ^[0-9]{1,4}\.[0-9]{1,4}\.[0-9]{1,4}$ ]] || die 'uso: scripts/montar.sh --imagem <versão>'
[[ $EUID == 0 ]] || die 'rode como root.'
COMMIT=$(g rev-parse HEAD) || die 'não é um repositório git.'
SHORT=${COMMIT:0:8}
telas_de() { g ls-tree "$1" -- "${TELAS[@]}" | sha256sum | cut -c1-64; }
imagem_de() { g ls-tree -r "$1" -- docker/php | sha256sum | cut -c1-64; }
KEY=$(telas_de "$COMMIT")
# Deixado por scripts/publicar.sh ao lado das telas no ar: o commit e a soma do que as gerou.
LIVE=$(sed -n 's/^commit=//p' public/build/.montagem 2>/dev/null); LIVE_KEY=$(sed -n 's/^telas=//p' public/build/.montagem 2>/dev/null)

# O que está instalado é o que a trava pede?
# -I: sem ele, o Python do root carregaria um módulo deixado nesta pasta, que os contêineres gravam.
node_ok() { python3 -I - <<'PY'
import json, sys
try:
    have = json.load(open('node_modules/.package-lock.json'))['packages']; want = json.load(open('package-lock.json'))['packages']
except OSError: sys.exit(1)
bad = [k for k, x in have.items() if k and want.get(k, {}).get('version') != x.get('version')]
bad += [k for k, x in want.items() if k and k not in have and not x.get('optional') and not x.get('peer')]
sys.exit(1 if bad else 0)
PY
}
vendor_ok() { python3 -I - <<'PY'
import json, sys
try:
    have = {p['name']: p['version'] for p in json.load(open('vendor/composer/installed.json'))['packages']}; lock = json.load(open('composer.lock'))
except OSError: sys.exit(1)
want = {p['name']: p['version'] for p in lock['packages'] + lock['packages-dev']}
sys.exit(0 if have == want else 1)
PY
}

# Para o scripts/publicar.sh, que já tem a trava: o que as telas, a imagem e o vendor deste commit têm de ser. Só lê.
if [[ $MODE == --chaves ]]; then
    say "telas=$KEY"; say "imagem=$(imagem_de "$COMMIT")"
    if vendor_ok; then say 'vendor=1'; else say 'vendor=0'; fi
    exit 0
fi

# ------------------------------------------------------------------------------------------------ conferência
problems=(); no() { problems+=("$1"); }
if [[ $MODE != --imagem ]]; then
    [[ $(g symbolic-ref --short -q HEAD) == main ]] || no 'a pasta não está na main.'
    [[ -z $LIVE ]] || g merge-base --is-ancestor "$LIVE" "$COMMIT" 2>/dev/null || no "o commit $SHORT não contém o das telas no ar (${LIVE:0:8})."
fi
free=$(free_mb); (( free >= MEM_MB + FOLGA_MB )) || no "memória disponível: $free MB; precisa de $((MEM_MB + FOLGA_MB)) MB."
disk=$(df --output=avail -BG /var/lib | tail -1 | tr -dc 0-9); (( disk >= DISCO_GB )) || no "disco livre: $disk GB; precisa de $DISCO_GB GB."
awk -v n="$(nproc)" '{exit !($1 < n)}' /proc/loadavg || no "processador ocupado (carga $(cut -d' ' -f1 /proc/loadavg) em $(nproc) núcleos)."
exec 8>/run/lock/montagem-vps.lock
flock -n 8 || no 'há outra montagem em andamento (trava /run/lock/montagem-vps.lock).'
units=(orvya-deploy orvya-php-backup odsign-backup-db); [[ $MODE == --imagem ]] || units+=(odsign-deploy)
for unit in "${units[@]}"; do
    [[ $(systemctl show -p ActiveState --value "$unit.service" 2>/dev/null) != activating ]] || no "trabalho em andamento: $unit."
done
# O docker-init só repete o comando que abriu o contêiner, mesmo depois de ele terminar: o trabalho de verdade tem o próprio processo.
busy=$(ps -eo pid=,args= | grep -E '(docker(-compose| compose| buildx)? .*build|vite(\.js)? build|gradle[^ ]* |composer (install|update)|npm (ci|install)|docker save|pg_restore|pg_dump)' | grep -vE "grep|montar\.sh|^ *[0-9]+ [^ ]*docker-init " | head -3 | cut -c1-110)
[[ -z $busy ]] || no "outra tarefa pesada em andamento: $busy"

say "ODSign, commit $SHORT ($(g log -1 --format=%s | cut -c1-90))"
if [[ -n $LIVE ]]; then say "Telas no ar: commit ${LIVE:0:8}."; else say 'Telas no ar: de antes deste roteiro, commit desconhecido.'; fi
say "Memória disponível: $free MB. Disco livre: $disk GB."
do_telas=0; do_node=0; do_vendor=0; do_image=0
if [[ $MODE == --imagem ]]; then
    PREV=$(tr -d '[:space:]' < VERSION); IMAGE_KEY=$(imagem_de "$COMMIT")
    same() { [[ $(docker image inspect --format '{{index .Config.Labels "br.com.odsign.php"}}' "odsign-php:$1" 2>/dev/null) == "$IMAGE_KEY" ]]; }
    # A base (php:8.5-cli) não é fixa: com mais de 30 dias, a imagem é refeita para levar as correções dela.
    recent() { (( $(date +%s) - $(date -d "$(docker image inspect --format '{{.Created}}' "odsign-php:$1")" +%s) < 2592000 )); }
    if same "$VERSION"; then say "  imagem: odsign-php:$VERSION já montada"
    elif same "$PREV" && recent "$PREV"; then do_image=1; REUSE=$PREV; say "  imagem: igual à $PREV, reaproveita"
    else do_image=1; REUSE=''; say "  imagem: monta odsign-php:$VERSION"; fi
else
    dirty=$(g status --porcelain)
    [[ -z $dirty ]] || { say 'AVISO: estas mudanças sem commit não entram na montagem (o PHP desta pasta já vale no site):'; sed 's/^/  /' <<<"$dirty"; }
    [[ $(g rev-parse -q --verify origin/main) == "$COMMIT" ]] || say 'AVISO: a main local é diferente da última main conhecida do GitHub.'
    if [[ $LIVE_KEY == "$KEY" ]]; then say '  telas: nada mudou, ficam as do ar'
    elif [[ $(sed -n 's/^telas=//p' "$OUT/$SHORT/build/.montagem" 2>/dev/null) == "$KEY" ]]; then say '  telas: já montadas'
    else do_telas=1; say '  telas: monta'; node_ok || { do_node=1; say '  node_modules: não é o do package-lock.json; instala à parte'; }; fi
    vendor_ok || { do_vendor=1; say '  vendor: não é o do composer.lock; monta'; }
fi
say "Limites: $MEM_MB MB de memória, $CPUS núcleos; interrompe com menos de $MINIMO_MB MB livres na máquina."
if (( ${#problems[@]} )); then say 'Não pode começar:'; printf '  - %s\n' "${problems[@]}"; exit 1; fi
(( do_telas + do_vendor + do_image )) || { say 'Nada a montar.'; exit 0; }
[[ $MODE != conferir ]] || { say 'Pode montar: scripts/montar.sh --montar'; exit 0; }

# ------------------------------------------------------------------------------------------------ montagem
tmp=$(mktemp -d /var/tmp/montagem-odsign.XXXXXX); log=$tmp/montagem.log; ok=0; watcher=''
finish() {
    trap - EXIT INT TERM
    [[ -z $watcher ]] || kill "$watcher" 2>/dev/null
    docker rm -f "$BOX" >/dev/null 2>&1
    if (( ! ok )); then
        [[ ! -s $tmp/motivo ]] || say "PAROU: $(cat "$tmp/motivo")" >&2
        [[ ! -s $log ]] || { say 'Fim do registro:'; tail -40 "$log"; }
        say 'A montagem não terminou; nada mudou na produção.' >&2
    fi
    rm -rf -- "$tmp"
    (( ok )) || exit 1
}
trap finish EXIT; trap 'exit 1' INT TERM
LIMITS=(--name "$BOX" --memory "${MEM_MB}m" --memory-swap "${MEM_MB}m" --cpus "$CPUS" --cpu-shares 128 --oom-score-adj 1000)

# Vigia: interrompe com pouca memória na máquina e mede a memória e a resposta do site.
( low=0; echo "$free" > "$tmp/menor"; echo 0 > "$tmp/pico"; echo 0 > "$tmp/site"
  while sleep 1; do
    now=$(free_mb); (( now >= $(cat "$tmp/menor") )) || echo "$now" > "$tmp/menor"
    id=$(docker inspect -f '{{.Id}}' "$BOX" 2>/dev/null) || id=nenhum
    used=$(awk '/^(anon|shmem|kernel) / {t += $2} END {print int(t / 1048576)}' "/sys/fs/cgroup/system.slice/docker-$id.scope/memory.stat" 2>/dev/null || echo 0)
    (( ${used:-0} <= $(cat "$tmp/pico") )) || echo "$used" > "$tmp/pico"
    ms=$(curl -s -o /dev/null --max-time 10 -w '%{time_total}' "$SITE" | awk '{print int($1 * 1000)}')
    (( ${ms:-0} <= $(cat "$tmp/site") )) || echo "$ms" > "$tmp/site"
    if (( now < MINIMO_MB )); then low=$((low + 1)); else low=0; fi
    if (( low >= 2 )); then echo "a memória livre da máquina caiu para $now MB." > "$tmp/motivo"; docker rm -f "$BOX" >/dev/null 2>&1; exit; fi
  done ) 8>&- & watcher=$!
mkdir "$tmp/src" && g archive "$COMMIT" | tar -x -C "$tmp/src" || die 'não foi possível separar o código do commit.'
started=$SECONDS

if (( do_image )); then
    ref=odsign-php:$VERSION
    if [[ -n $REUSE ]]; then docker tag "odsign-php:$REUSE" "$ref" || die 'não foi possível reaproveitar a imagem.'
    else
        docker run -d "${LIMITS[@]}" --privileged -v montagem-buildkit:/var/lib/buildkit -v "$tmp/src/docker/php:/src:ro" "$BUILDKIT" --oci-max-parallelism 2 >/dev/null || die 'o contêiner da montagem não subiu.'
        for _ in $(seq 30); do docker exec "$BOX" buildctl debug workers >/dev/null 2>&1 && break; sleep 1; done
        docker exec "$BOX" buildctl build --progress plain --frontend dockerfile.v0 --local context=/src --local dockerfile=/src \
            --opt "label:br.com.odsign.php=$IMAGE_KEY" --opt "label:br.com.odsign.commit=$COMMIT" --output "type=docker,name=$ref" 2>>"$log" | docker load >>"$log" 2>&1 \
            || die 'a imagem não foi montada.'
    fi
    same "$VERSION" || die 'a imagem não é a deste commit.'
    docker run --rm --network none --memory 256m "$ref" sh -c 'php -r "foreach ([\"pdo_pgsql\",\"redis\",\"gd\",\"intl\",\"zip\",\"pcntl\"] as \$e) if (!extension_loaded(\$e)) exit(1);" && command -v qpdf gs tesseract composer >/dev/null' || die 'a imagem está incompleta.'
fi

stage=$tmp/pronto; mkdir -p "$stage"
if (( do_telas )); then
    modules=$ROOT/node_modules
    if (( do_node )); then
        say 'Instalando o node_modules do commit...'
        docker run --rm "${LIMITS[@]}" -v "$tmp/src:/opt/odsign" -w /opt/odsign -e HOME=/tmp "$NODE" npm ci --no-audit --no-fund >>"$log" 2>&1 || die 'o npm ci falhou.'
        mv "$tmp/src/node_modules" "$tmp/node_modules"; modules=$tmp/node_modules
    fi
    say 'Montando as telas...'
    mkdir -p "$tmp/src/node_modules"; : > "$tmp/src/.env"
    # No mesmo caminho da produção e sem rede: o resultado não depende de nada de fora do commit.
    docker run --rm --network none "${LIMITS[@]}" -v "$tmp/src:/opt/odsign" -v "$modules:/opt/odsign/node_modules:ro" -w /opt/odsign -e HOME=/tmp \
        "$NODE" node node_modules/vite/bin/vite.js build --configLoader runner >>"$log" 2>&1 || die 'a montagem das telas falhou.'
    grep -q 'built in' "$log" || die 'a montagem das telas não chegou ao fim.'
    mv "$tmp/src/public/build" "$stage/build"
    # Todo arquivo do manifesto existe e não está vazio.
    python3 -I - "$stage/build" <<'PY' || die 'as telas estão incompletas.'
import json, os, sys
base = sys.argv[1]; items = json.load(open(base + '/manifest.json')).values(); files = set()
for item in items: files.update([item['file'], *item.get('css', []), *item.get('assets', [])])
sys.exit(0 if files and all(os.path.getsize(f'{base}/{f}') > 0 for f in files) else 1)
PY
    printf 'commit=%s\ntelas=%s\n' "$COMMIT" "$KEY" > "$stage/build/.montagem"
fi
if (( do_vendor )); then
    say 'Montando o vendor...'
    docker run --rm "${LIMITS[@]}" -v "$tmp/src:/var/www/html" -w /var/www/html -e COMPOSER_ALLOW_SUPERUSER=1 -e HOME=/tmp "odsign-php:$(tr -d '[:space:]' < VERSION)" \
        composer install --no-interaction --no-scripts --prefer-dist --optimize-autoloader >>"$log" 2>&1 || die 'o composer install falhou.'
    [[ -s $tmp/src/vendor/autoload.php ]] && ( cd "$tmp/src" && vendor_ok ) || die 'o vendor está incompleto.'
    mv "$tmp/src/vendor" "$stage/vendor"
fi
took=$((SECONDS - started))
if (( do_telas + do_vendor )); then
    install -d -m 0755 "$OUT"; find "$OUT" -mindepth 1 -maxdepth 1 ! -name "$SHORT" -exec rm -rf -- {} +
    mkdir -p "$OUT/$SHORT"
    for part in "$stage"/*; do rm -rf -- "${OUT:?}/$SHORT/$(basename "$part")"; mv "$part" "$OUT/$SHORT/"; done
fi
ok=1
say "Pronto em $took s. Pico da montagem: $(cat "$tmp/pico") MB. Menor memória livre da máquina: $(cat "$tmp/menor") MB. Resposta mais lenta do site: $(cat "$tmp/site") ms."
if [[ $MODE == --imagem ]]; then say "Imagem odsign-php:$VERSION pronta, sem publicar."
else say "Em $OUT/$SHORT, sem publicar. Para publicar, com a ordem do dono: scripts/publicar.sh --valer"; fi
