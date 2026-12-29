#!/usr/bin/env bash
# Cópias de segurança do ODSign, só no AWS S3 (docs/backup.md). Rode como root.
#   backup-db.sh                          o backup diário: banco, arquivos e backup base do wal-g (timer odsign-backup-db)
#   backup-db.sh banco                    só o banco (pg_dump, formato custom)
#   backup-db.sh arquivos                 só o .env e o storage/app
#   backup-db.sh versao                   o programa no ar: código, vendor, telas e a imagem odsign-php
#   backup-db.sh imagem <versão>          só a imagem odsign-php:<versão>
#   backup-db.sh enviar <nome> <caminho>… arquivos ou pastas, num .tar.zst
#   backup-db.sh conferir <chave>         baixa, confere o hash e lê o conteúdo de uma cópia
#   backup-db.sh listar [pasta]           o que há no destino
#
# Conexão: a do wal-g (/etc/odsign/wal-g.env, usuário IAM odsign-wal), que grava, lê e lista só em
# s3://odsign-backup-db/wal-g/ e não apaga. As cópias ficam em wal-g/copias/, à parte da pasta do wal-g (wal-g/pg19).
# Vai direto do comando para o S3, sem arquivo no disco: só o hash e o índice passam por /run, que é memória. Cada cópia
# é baixada de volta e lida; só então ganha ao lado um "<nome>.sha256". Sem ele, a cópia não vale. A retenção é a do
# ciclo de vida do bucket: nada aqui apaga nem sobrescreve.
set -euo pipefail
umask 077
# Instalado fora do checkout (/usr/local/lib/odsign, cópia do root): o caminho do projeto vem da unidade do systemd.
ROOT="${ODSIGN_ROOT:-$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)}"
[[ -f $ROOT/docker-compose.yml ]] || ROOT=/opt/odsign
S3_ENV="${ODSIGN_S3_ENV:-/etc/odsign/wal-g.env}"
TARGET="${ODSIGN_BACKUP_TARGET:-s3://odsign-backup-db/wal-g/copias}"
STATUS_DIR="$ROOT/storage/app/backup"
MARKS="${ODSIGN_BACKUP_STATE:-/var/lib/odsign/backup}" # só a hora de cada etapa conferida, para o security-monitor.sh
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
DAILY=0

# storage/ é gravável pelos containers: nunca seguir um link simbólico deixado lá (o root sobrescreveria o destino).
for p in "$ROOT/storage" "$ROOT/storage/app" "$STATUS_DIR" "$ROOT/.env"; do [[ -L "$p" ]] && { echo "Recusado: $p é um link simbólico." >&2; exit 1; }; done
put_file() { # put_file <destino> <conteúdo>: arquivo novo posto no lugar (mv não segue o destino)
    local tmp; tmp="$(mktemp "$STATUS_DIR/.tmp.XXXXXX")" && printf '%s\n' "$2" > "$tmp" && chmod 644 "$tmp" && mv -f -- "$tmp" "$1"
}
falhou() {
    echo "ERRO: $1" >&2
    [[ $DAILY == 0 ]] || put_file "$STATUS_DIR/last-error" "$(date -Iseconds) $1"
    exit 1
}

[[ -r $S3_ENV && ! -L $S3_ENV ]] || falhou "falta $S3_ENV"
while IFS='=' read -r k v; do [[ $k != AWS_* ]] || export "$k=$v"; done < "$S3_ENV"
unset AWS_PROFILE
SSE=(--sse AES256)
MEM="$(mktemp -d /run/odsign-copia.XXXXXX)"
trap 'rm -rf -- "$MEM"' EXIT
cd "$ROOT"
# Sempre os arquivos do compose do projeto, nunca um COMPOSE_FILE vindo do .env (que o app consegue alterar).
compose() {
    local files=(-f docker-compose.yml)
    [[ -f docker-compose.override.yml ]] && files+=(-f docker-compose.override.yml)
    docker compose --project-directory "$ROOT" "${files[@]}" "$@"
}

# Lê o conteúdo até o fim, sem gravar: o índice do dump ou a lista do .tar.
ler() {
    case "$1" in
        *.dump)
            compose exec -T postgres pg_restore --list > "$MEM/indice"; cat > /dev/null
            (( $(grep -c 'TABLE DATA' "$MEM/indice") > 0 )) || return 1
            echo "$(grep -c 'TABLE DATA' "$MEM/indice") tabelas com dados" > "$MEM/resumo" ;;
        *.tar.zst)
            zstd -dcq | tar -t > "$MEM/indice" || return 1
            [[ -s $MEM/indice ]] || return 1
            echo "$(wc -l < "$MEM/indice") itens" > "$MEM/resumo" ;;
        *) falhou "tipo de cópia desconhecido: $1" ;;
    esac
}
# Baixa a cópia, calcula o hash e lê o conteúdo na mesma passada. Deixa o hash em $MEM/volta.
baixar_e_ler() {
    rm -f "$MEM/cano"; mkfifo "$MEM/cano"
    sha256sum < "$MEM/cano" > "$MEM/volta" & local soma=$!
    aws s3 cp --only-show-errors "$TARGET/$1" - | tee "$MEM/cano" | ler "$1" || { wait "$soma" || true; return 1; }
    wait "$soma"
}
guardar() { # guardar <chave> <comando> [argumentos]: a saída do comando vai para o S3 e é conferida
    local key="$1" soma bytes; shift
    aws s3 ls "$TARGET/$key" > /dev/null 2>&1 && falhou "já existe no destino: $key"
    rm -f "$MEM/cano"; mkfifo "$MEM/cano"
    sha256sum < "$MEM/cano" > "$MEM/ida" & soma=$!
    "$@" | tee "$MEM/cano" | aws s3 cp --only-show-errors "${SSE[@]}" --expected-size 20000000000 - "$TARGET/$key" \
        || falhou "o envio de $key não terminou; o que ficou no destino não tem .sha256 e não vale"
    wait "$soma"
    baixar_e_ler "$key" || falhou "a cópia não pôde ser lida: $key"
    [[ "$(cut -c1-64 "$MEM/ida")" == "$(cut -c1-64 "$MEM/volta")" ]] || falhou "o hash da cópia não confere: $key"
    printf '%s  %s\n' "$(cut -c1-64 "$MEM/ida")" "$(basename "$key")" | aws s3 cp --only-show-errors "${SSE[@]}" - "$TARGET/$key.sha256" \
        || falhou "o .sha256 de $key não foi gravado"
    bytes="$(aws s3 ls "$TARGET/$key" | awk 'NR==1 {print $3}')"
    LAST="$TARGET/$key ($bytes bytes, $(cat "$MEM/resumo"))"
    echo "Conferido no S3: $LAST"
}

dump_banco() { compose exec -T postgres sh -c 'exec pg_dump --format=custom --no-owner --no-acl --username="$POSTGRES_USER" "$POSTGRES_DB"'; }
# O tar sai com 1 quando um arquivo muda durante a leitura (log, cache): a cópia vale. Qualquer outro erro, não.
pasta_zst() { { tar --warning=no-file-changed -c "$@" || [[ $? == 1 ]]; } | zstd -q -T2 -3 -c; }
imagens_zst() { docker save "$@" | zstd -q -T2 -3 -c; }
# O código do commit no ar já está no git; aqui vão também o vendor e as telas montadas, que não estão.
codigo_zst() { { git -c safe.directory="$ROOT" ls-files -z && printf '%s\0' vendor public/build; } | tar --warning=no-file-changed --null --ignore-failed-read -c -T - | zstd -q -T2 -3 -c; }

copia_banco() { guardar "banco/odsign-banco-$STAMP.dump" dump_banco; }
copia_arquivos() {
    [[ -f "$ROOT/.env" ]] || falhou ".env ausente"
    guardar "arquivos/odsign-arquivos-$STAMP.tar.zst" pasta_zst -C "$ROOT" .env storage/app
}
copia_imagem() { # copia_imagem <versão>: a mesma imagem já conferida no destino não é enviada de novo
    local id
    [[ "${1:-}" =~ ^[0-9A-Za-z][0-9A-Za-z._-]*$ ]] || falhou "versão inválida: ${1:-}"
    id="$(docker image inspect --format '{{.Id}}' "odsign-php:$1" 2> /dev/null)" || falhou "falta a imagem odsign-php:$1"
    id="${id#sha256:}"; id="${id:0:8}"
    if aws s3 ls "$TARGET/versoes/odsign-imagem-$1-$id-" 2> /dev/null | grep -q '\.sha256$'; then
        echo "A imagem odsign-php:$1 já está conferida no S3 (versoes/odsign-imagem-$1-$id-*)."
        return 0
    fi
    guardar "versoes/odsign-imagem-$1-$id-$STAMP.tar.zst" imagens_zst "odsign-php:$1"
}
copia_versao() {
    local version commit
    version="$(tr -d '[:space:]' < VERSION)"; commit="$(git -c safe.directory="$ROOT" rev-parse --short=8 HEAD)"
    guardar "versoes/odsign-codigo-$version-$commit-$STAMP.tar.zst" codigo_zst
    copia_imagem "$version"
}
diario() {
    DAILY=1
    mkdir -p "$STATUS_DIR"; install -d -m 0700 "$MARKS"
    copia_banco; touch "$MARKS/banco"
    local banco="$LAST"
    copia_arquivos; touch "$MARKS/arquivos"
    # Backup base do wal-g: o ponto de partida da recuperação a qualquer momento com o WAL contínuo.
    if [[ "${ODSIGN_WAL_BACKUP:-0}" == 1 ]]; then
        compose exec -T -u postgres postgres sh -c 'exec wal-g backup-push "$PGDATA"' || falhou "backup base do wal-g falhou"
        touch "$MARKS/wal-base"
    fi
    put_file "$STATUS_DIR/last-success" "$(date -Iseconds) $banco"
    rm -f "$STATUS_DIR/last-error"
}

case "${1:-diario}" in
    diario) diario ;;
    banco) copia_banco ;;
    arquivos) copia_arquivos ;;
    versao) copia_versao ;;
    imagem) copia_imagem "${2:-}" ;;
    enviar)
        [[ "${2:-}" =~ ^[a-z0-9][a-z0-9._-]*$ && $# -ge 3 ]] || falhou "uso: enviar <nome> <caminho>…"
        name="$2"; shift 2; paths=()
        for p in "$@"; do p="$(realpath -e -- "$p")" || falhou "não existe: $p"; paths+=("${p#/}"); done
        guardar "avulsos/odsign-$name-$STAMP.tar.zst" pasta_zst -C / "${paths[@]}" ;;
    conferir)
        [[ -n "${2:-}" ]] || falhou "uso: conferir <chave>"
        baixar_e_ler "$2" || falhou "a cópia não pôde ser lida: $2"
        [[ "$(aws s3 cp --only-show-errors "$TARGET/$2.sha256" - | cut -c1-64)" == "$(cut -c1-64 "$MEM/volta")" ]] || falhou "o hash não confere: $2"
        echo "Confere: $TARGET/$2 ($(cat "$MEM/resumo"))" ;;
    listar) aws s3 ls --human-readable "$TARGET/${2:+${2%/}/}" ;;
    *) sed -n '2,11p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'; exit 2 ;;
esac
