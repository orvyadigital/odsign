# Backup e restauração (produção)

| O quê | Onde | Como | Retenção |
|---|---|---|---|
| Documentos, assinaturas, PDFs finais, logotipos (bucket `odsign-s3-storage`) | `odsign-s3-bkp` | Replicação nativa do S3 (regra `documentos-para-backup`, papel IAM `odsign-s3-replicacao`): cada gravação é copiada em segundos; exclusões viram marcador de exclusão no backup | Arquivos atuais: enquanto existirem na origem. Apagados ou substituídos: 90 dias (depois de 30 dias vão para Glacier Instant Retrieval) |
| Banco PostgreSQL (`odsign`) | `odsign-backup-db/wal-g/copias/banco/odsign-banco-<data>.dump` (até 27/12/2026, `postgresql/`) | `scripts/backup-db.sh` (`pg_dump` direto para o S3, baixado de volta e conferido), pelo timer diário `odsign-backup-db` às 06:00 UTC | 35 dias (ciclo de vida do bucket) |
| Banco PostgreSQL, a qualquer momento (desde 01/12/2026) | `odsign-backup-db/wal-g/pg19` | wal-g: cada segmento do WAL vai em até 60 s (`archive_command`) e o backup base vai todo dia pelo mesmo timer | 35 dias (ciclo de vida do bucket) |
| `.env` (contém o `APP_KEY`, que decifra as credenciais das integrações) e `storage/app` | `odsign-backup-db/wal-g/copias/arquivos/odsign-arquivos-<data>.tar.zst` (até 27/12/2026, `config/`) | junto com o banco | 35 dias |
| Programa no ar (código, `vendor`, telas e imagem `odsign-php`) | `odsign-backup-db/wal-g/copias/versoes/` | `scripts/backup-db.sh versao`, antes de cada publicação | 35 dias |
| Arquivos e pastas avulsos, antes de uma mudança | `odsign-backup-db/wal-g/copias/avulsos/` | `scripts/backup-db.sh enviar <nome> <caminho>` | 35 dias |

Todos em `sa-east-1`, com versionamento, sem acesso público e criptografados (SSE-S3). Documentos de produção não expiram sozinhos: quem define a guarda é o cliente (controlador, LGPD); a aplicação apaga. Um documento apagado some dos backups em até 90 dias — isso deve constar da política de privacidade e do DPA.

Na hospedagem compartilhada da Hostinger (`odsign.io`, `docs/hostinger.md`), o banco vai todo dia às 06:00 UTC para
`~/odsign-backups` (dump conferido e cópia do `.env`, 14 dias) pelo `scripts/hostinger/backup-db.sh`, chamado pelo
agendador; os backups da própria Hostinger (hPanel › Backups) levam essa pasta e os documentos guardados no servidor.

**No servidor de `app.odsign.com.br` nenhuma cópia fica guardada (decisão do dono, 27/12/2026).** `scripts/backup-db.sh` liga a saída de
cada comando direto ao envio; só o hash e o índice passam por `/run`, que é memória. Cada cópia é baixada de volta e lida até o fim, e só
então ganha ao lado um `.sha256`: **sem ele, a cópia não vale.** Com `ODSIGN_WAL_BACKUP=1` (drop-in `wal.conf`,
`scripts/install-wal-g.sh`), o timer também faz o backup base do wal-g. Se o envio ou a conferência falhar, o roteiro para e nada é
guardado no servidor no lugar.
Uma falha marca o serviço como falho, e o monitor (`odsign-security@monitor`) avisa o Superadmin quando o serviço falhou, quando o banco,
os arquivos ou o backup base não têm cópia conferida há menos de 30 horas (a hora de cada um fica em `/var/lib/odsign/backup`), ou
quando o arquivamento do WAL está falhando (`pg_stat_archiver`).
Entre 18/11 e 01/12/2026, nenhum dump do PostgreSQL chegou ao S3: o envio usava a credencial do aplicativo, sem permissão no bucket.

## Prazos de guarda no app (23/12/2026)

O que não é prova do envelope tem prazo, e sai sozinho de madrugada, em lotes. A trilha (`audit_events`), os documentos, o carimbo, o selo
e as fotos de quem assinou ficam enquanto o envelope existir.

| O quê | Prazo | Quem apaga |
|---|---|---|
| Fotos do documento pessoal e selfies de **quem não assinou** | 30 dias depois da recusa, da anulação ou do vencimento do envelope | `identity:prune` (04:20 UTC): até 500 por noite, com o total apagado e o que falta no log |
| Entregas de webhook | 90 dias | `model:prune` (04:10 UTC) |
| Histórico de mensagens do WhatsApp e SMS | 1 ano; o de envelope ainda em curso fica até ele acabar | `model:prune` |
| Registro de atividades (`activity_log`) | 1 ano | `model:prune` |
| SHA-256 e data do documento concluído que foi excluído (`erased_documents`) | 10 anos da conclusão | `model:prune` |
| Valor, data e CPF ou CNPJ dos pagamentos de conta excluída (`erased_payments`) | 5 anos do pagamento | `model:prune` |
| Links curtos: o código do que foi excluído (`retired_short_codes`) | sem prazo; só o HMAC do código, sem o destino, para ninguém reaproveitar o endereço. A conta sai com a exclusão dela | — |
| Links curtos: o registro que conta no limite e vai para a fatura (`short_url_records`) | enquanto a conta existir; sem o destino nem quem criou | a exclusão da conta |
| Links curtos grátis do site: quantos cada rede e cada navegador já criou (`free_link_uses`, 26/12/2026) | 30 dias a rede e 1 ano o navegador; só o HMAC, sem o link | `model:prune` |
| Links curtos grátis do site: o destino e o código (`short_urls` sem conta) | sem prazo, para o link não parar de abrir; sem nada de quem criou | — |
| Quem aceitou as novidades pelo WhatsApp depois de assinar, sem cadastro (`whatsapp_subscribers`, 26/12/2026) | até a pessoa sair e mais 1 ano, sem receber nada, como prova do aceite | `model:prune`; antes, por **Excluir dados** na aba Marketing |
| Notificações do sino | 90 dias | `notifications:prune` |
| Códigos de verificação | 30 dias | `model:prune` |
| Registros de acesso do Marco Civil | 200 dias | rotação do log (`docs/instalacao.md`) |

O apagado ainda aparece nos backups pelo prazo deles, na tabela do começo.

## WAL contínuo (wal-g, 01/12/2026)
- O serviço `postgres` (`docker-compose.override.yml`) roda com `archive_mode=on`, `archive_command=wal-g wal-push %p` e
  `archive_timeout=60`: no máximo um minuto de dados perdidos se o servidor for perdido. O binário (`/usr/local/lib/odsign/wal-g`,
  versão fixa e conferida pelo SHA-256 em `scripts/install-wal-g.sh`) e o pacote de certificados de CA do host são montados
  só para leitura (a imagem do postgres não traz certificados de CA; sem eles o envio fica preso no TLS).
- Configuração e chave em `/etc/odsign/wal-g.env` (root, 0600): `WALG_S3_PREFIX=s3://odsign-backup-db/wal-g/pg19`,
  `WALG_S3_SSE=AES256`, `WALG_COMPRESSION_METHOD=zstd`, `AWS_REGION=sa-east-1` e a chave do usuário IAM `odsign-wal`.
- Situação: `docker compose exec -u postgres postgres psql -c 'select * from pg_stat_archiver'` e
  `docker compose exec -u postgres postgres wal-g backup-list`. Se o S3 ficar fora, o WAL se acumula em `pg_wal` até voltar.
- Ao trocar a versão principal do PostgreSQL, use um prefixo novo (`wal-g/pg20`) e faça um backup base logo depois.
- Teste de 01/12/2026: recuperação a um horário exato num PostgreSQL 19 descartável (parou antes da transação seguinte) e
  restauração do backup base de produção num container isolado, com as mesmas contagens de envelopes, usuários, contas e tabelas.

## Credenciais
- App: usuário IAM `odsign-app`, só lê/grava/apaga em `odsign-s3-storage` (cadastrado em Superadmin › Integrações › S3).
- Backup diário, cópias avulsas e WAL: usuário IAM `odsign-wal` (política `wal-g-sem-apagar`), em `/etc/odsign/wal-g.env`; grava, lê e lista só em `odsign-backup-db/wal-g/*`, **sem apagar**. A retenção é feita pelo ciclo de vida do bucket.
- Usuário IAM `odsign-backup`, perfil `odsign-backup` no AWS CLI do root: só grava, sem ler, e por isso não consegue conferir a cópia. Sem uso desde 27/12/2026.
- As cópias em `wal-g/` são lidas com a chave do servidor. Para as antigas (`postgresql/` e `config/`) e para os documentos, é preciso uma credencial com leitura nos buckets de backup (a conta AWS de administração).

## Instalar o backup diário (uma vez, como root)
```bash
scripts/install-backup-agent.sh
```
Conferir: `systemctl list-timers odsign-backup-db.timer` · rodar agora: `systemctl start odsign-backup-db.service` · logs: `journalctl -u odsign-backup-db.service` · último sucesso/erro: `storage/app/backup/last-success` e `last-error`.

## Fazer e conferir uma cópia agora
```bash
systemctl start odsign-backup-db.service      # o backup diário inteiro
scripts/backup-db.sh banco                    # só o banco; também: arquivos, versao, enviar <nome> <caminho>
scripts/backup-db.sh listar banco             # o que há na pasta
scripts/backup-db.sh conferir banco/odsign-banco-<data>.dump   # baixa, confere o hash e lê o conteúdo
```

## Restaurar o banco
Restaure sempre num banco vazio, nunca por cima do que está em uso, e compare antes de trocar:
```bash
scripts/backup-db.sh listar banco             # escolha o arquivo
( set -a; . /etc/odsign/wal-g.env; set +a; unset AWS_PROFILE
  docker compose exec -T postgres sh -c 'createdb -U "$POSTGRES_USER" -O "$ODSIGN_DB_USER" odsign_restore_test'
  aws s3 cp s3://odsign-backup-db/wal-g/copias/banco/odsign-banco-<data>.dump - |
    docker compose exec -T postgres sh -c 'exec pg_restore -U "$POSTGRES_USER" -d odsign_restore_test --no-owner --role="$ODSIGN_DB_USER" --exit-on-error' )
```
Para pôr o banco restaurado no lugar do atual: `php artisan down`, filas e agendador parados, troca dos nomes dos dois bancos e
`php artisan up`, só com a ordem do dono. Se o servidor foi perdido, traga também o `.env` (mesmo `APP_KEY`), senão as credenciais das
integrações não decifram: `aws s3 cp s3://odsign-backup-db/wal-g/copias/arquivos/odsign-arquivos-<data>.tar.zst - | zstd -dc | tar -x -C <pasta vazia>`.
As cópias de antes de 27/12/2026 (`postgresql/odsign-<data>.sql.gz`) entram com `zcat | psql`, no mesmo banco vazio.

## Voltar o programa a uma versão anterior
`scripts/backup-db.sh versao` guarda, antes de cada publicação, o código com `vendor` e telas e a imagem `odsign-php`:
```bash
scripts/backup-db.sh listar versoes           # escolha os dois arquivos da versão
( set -a; . /etc/odsign/wal-g.env; set +a; unset AWS_PROFILE; V=s3://odsign-backup-db/wal-g/copias/versoes
  aws s3 cp $V/<imagem>.tar.zst - | zstd -dc | docker load
  aws s3 cp $V/<código>.tar.zst - | zstd -dc | tar -x -C <pasta vazia> )
```
Confira a pasta e, com a ordem do dono, leve `vendor` e `public/build` para `/opt/odsign` com o app em atualização; o código volta por
um commit que desfaça a mudança. Migração não se desfaz: por isso toda migração funciona também com o código anterior.

## Restaurar o banco a um momento exato (wal-g)
Restaure sempre primeiro num volume novo e confira; só depois troque o volume da produção.
```bash
docker volume create odsign-pitr
M="-v /usr/local/lib/odsign/wal-g:/usr/local/bin/wal-g:ro -v /etc/ssl/certs/ca-certificates.crt:/etc/ssl/certs/ca-certificates.crt:ro"
docker run --rm -u postgres --env-file /etc/odsign/wal-g.env $M -v odsign-pitr:/var/lib/postgresql postgres:19.0 sh -c '
  D=/var/lib/postgresql/19/docker; mkdir -p $D && chmod 700 $D && wal-g backup-fetch $D LATEST && touch $D/recovery.signal &&
  printf "%s\n" "restore_command = '"'"'/usr/local/bin/wal-g wal-fetch %f %p'"'"'" \
    "recovery_target_time = '"'"'2026-12-01 15:00:00-03'"'"'" "recovery_target_action = '"'"'promote'"'"'" >> $D/postgresql.auto.conf'
docker run -d --name odsign-pitr --env-file /etc/odsign/wal-g.env $M -v odsign-pitr:/var/lib/postgresql postgres:19.0 postgres -c archive_mode=off
docker exec -u postgres odsign-pitr psql -d odsign -c 'select count(*) from envelopes'   # confira
```
Sem `recovery_target_time`, a recuperação vai até o último segmento enviado. O backup base mais antigo que o horário
desejado é escolhido com `wal-g backup-fetch $D <nome>` (veja `wal-g backup-list`). A recuperação abre uma linha do tempo
nova: depois de colocar o volume na produção, faça um backup base (`systemctl start odsign-backup-db.service`).

## Restaurar documentos
- **Um arquivo apagado ou sobrescrito há menos de 30 dias:** está nas versões do próprio `odsign-s3-storage` (`aws s3api list-object-versions --bucket odsign-s3-storage --prefix <caminho>`; copie a versão desejada por cima).
- **Até 90 dias ou se o bucket principal foi perdido:** use `odsign-s3-bkp` (mesmos caminhos). Arquivos atuais: `aws s3 sync s3://odsign-s3-bkp s3://odsign-s3-storage`. Versões apagadas: `list-object-versions` no `odsign-s3-bkp`.

## Recuperar o que foi excluído (02/12/2026)
Desde a exclusão definitiva de 02/12/2026 não há Lixeira, Restaurar nem Desfazer no app nem no Superadmin: envelope,
modelo, contato, pasta, usuário, conta, plano, cupom, parceiro, webhook ou notificação excluídos saem do banco na hora,
e o envelope sai com todos os arquivos do armazenamento (`App\Services\Erasure`). A única volta é o backup, dentro da
retenção acima: o registro pelo banco (de preferência o wal-g, a um momento logo antes da exclusão, num volume ou banco
temporário) e os arquivos pelo armazenamento (versões do bucket, `odsign-s3-bkp` ou o `storage/app` do arquivo diário).
Restaure à parte e copie só o que foi pedido; nunca volte a produção inteira por causa de uma exclusão. O pedido do
cliente e o que foi recuperado ficam registrados no pedido.

## Teste feito em 27/12/2026
A cópia diária do banco foi restaurada, pelo comando acima, num PostgreSQL 19 descartável e sem rede: 81 tabelas e 108 migrações, como na produção. No mesmo dia, a volta inteira foi ensaiada numa rede sem saída: a imagem 2.0.0, o código com as telas, o `.env` e o banco vieram do S3 em 25 s, `/up` e `/login` responderam 200 e as contagens de envelopes e usuários bateram com as da produção.

## Teste feito em 10/11/2026
Dump enviado pelo script, conferido que o perfil `odsign-backup` não consegue ler, restaurado num banco temporário com as mesmas tabelas e contagens do banco de produção. Replicação: arquivo gravado pelo app apareceu no backup (`REPLICA`) e, ao ser apagado, virou marcador de exclusão no backup com a versão preservada.
