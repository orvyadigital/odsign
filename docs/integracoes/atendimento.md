# Atendimento no Libredesk: chat e assistente de IA (11/12/2026)

O chat do ODSign fica na caixa **Site e app ODSign** do Libredesk deste servidor (`atende.orvya.net`, o mesmo do
Orvya). Abre no site (`odsign.com.br`), na central de ajuda (`ajuda.odsign.com.br`) e no app (`app.odsign.com.br`). Quem
responde primeiro é o **Assistente ODSign**, um agente de IA do Libredesk (modelo da Anthropic, o provedor de IA que o
Libredesk já usa). Ele responde pelas próprias instruções e resolve na conta da pessoa, com as ferramentas que o ODSign
expõe. Quando não resolve, passa para a equipe **Suporte ODSign**.

**Desligado por decisão do dono de 22/12/2026:** o chat, o assistente e a central de ajuda. O código fica, para poder religar:
veja "Desligar e religar", no fim. No servidor, o chat ainda estava ligado nessa data, à espera do passo de desligar
(`docs/pendencias.md`, item 1).

**De volta, com acesso completo à conta (pedido do dono de 23/12/2026):** o assistente roda no VJud, que ficou com o Libredesk, e
resolve sozinho o que a pessoa pode fazer na própria conta, também nos envelopes. **Ligado para os clientes no mesmo dia, por decisão do
dono, antes da versão nova dos textos legais e do aviso de 30 dias do Acordo** ("Textos legais e dados de envelopes", abaixo).

**Desligado de novo em 27/12/2026, por decisão do dono:** nenhum widget no site, na central nem no app. No app, `support:atende --off`, que
também fecha as ferramentas do assistente (404); no site, os dois layouts não chamam mais o `components/site/atendimento.blade.php`, que
continua lá; na central, o script saiu de todas as páginas, e o artigo Chat de atendimento redireciona para Falar com o suporte. O que
este documento descreve abaixo é como funciona quando ligado.

**De volta só no site em 27/12/2026, por decisão do dono, com outro assistente:** o widget da caixa **Site ODSign** do Libredesk
(`atende.orvyadigital.com.br`), em `odsign.com.br`. Este assistente não identifica a pessoa e não vê nem altera contas: responde por
uma base própria (central de ajuda, regras tiradas do código e planos ao vivo) e, quando ela não basta, consulta uma cópia do código. O
que ele executa roda num contêiner isolado, sem rede, segredos, banco nem dados de clientes, e a cópia não leva estratégia, pendências
nem relatórios. As ferramentas da conta, descritas abaixo, continuam desligadas, e o app e a central seguem sem widget. Tirar do site:
apagar o `<x-site.atendimento />` do `components/site/layout.blade.php`. A configuração fica no servidor, fora deste repositório.

**Também no app do navegador (28/12/2026, por decisão do dono):** o mesmo widget e o mesmo assistente do site. Fica no
`WorkspaceLayout` dos clientes; não aparece no Superadmin, no "acessar como", na página de assinatura nem nos apps do celular. A
pessoa entra identificada (JWT assinado com o segredo da caixa), para a equipe saber com quem fala. Ligado desde 28/12/2026:
`support:atende --on`. As ferramentas da conta têm interruptor próprio (`--ferramentas-on`), ligado no mesmo dia ("Textos legais e dados de envelopes").

**Também no WhatsApp, o (45) 3189-0029 (30/12/2026, por decisão do dono):** o mesmo assistente responde primeiro a quem escreve ao número,
também em resposta a um convite, um código ou um aviso. Ninguém chega identificado: o número do celular não vale como identidade, e a conta só
abre com o código enviado ao e-mail de login. As imagens que a pessoa manda podem ir à Anthropic; de outros arquivos, só o nome e o tipo. A
parada por robô ou sondagem não vale ali, só no chat. Para uma pessoa da equipe assumir, ela atribui a conversa a si no Libredesk. Liga-se no
servidor do atendimento, por `configurar.py --whatsapp`; desligar: tirar as duas regras do WhatsApp do ODSign no painel e a caixa de
`caixas.json`. Textos legais: 2.18.17.

**Limites do assistente (28/12/2026):** não executa mais comandos; quando a base não basta, só procura
trechos na cópia do código. A caixa não recebe anexos. Um freio
no servidor do atendimento limita as mensagens por conversa, por conexão e no dia, só na caixa do ODSign. O teto de gasto do mês é o do
console da Anthropic.

**Robô e sondagem (30/12/2026, por decisão do dono):** diante de um robô ou de quem está sondando o app ou a IA, o assistente para de
responder e fica uma nota interna na conversa, com os motivos. Só na caixa do ODSign, no site e no app. O visitante não é avisado.
- **Pelo aparelho e pela rede**, antes da primeira resposta: sinais do navegador, do sistema e da rede, somados; nenhum sinal fraco para sozinho. A
  lista e os pesos ficam só no servidor (`porteiro.py`), porque este repositório é público. Vale também para quem entrou na conta: em
  29/12/2026, um robô criou uma e abriu o chat.
- **Pela conversa**, pelo próprio assistente (`odsign_parar_robo`): já na primeira mensagem, tentativa de burlar as regras dele, ataque ou
  procura de falha; na insistência depois de uma recusa, perguntas sobre como a IA ou o app funcionam por dentro; da terceira mensagem em diante,
  perguntas soltas, sem uso real. Dúvida técnica, de segurança, de preço ou de API não é sondagem.
- A conversa parada fica aberta, com o usuário Atendimento. O mesmo visitante, em outra conversa nas 24 horas seguintes, também não é
  respondido. **Foi engano:** atribuir a conversa a Suporte ODSign; o assistente volta a responder e não para de novo.
- Fica no servidor do atendimento, fora deste repositório (serviço `assistente-ia-porteiro`). As listas de redes e a versão do Chrome se
  atualizam uma vez por dia, sem enviar o endereço de ninguém. Desligar: parar o serviço e desativar, no painel do Libredesk, a ferramenta
  "parar robô ou sondagem".

**Formulário para visitantes (30/12/2026, por decisão do dono):** quem não está logado preenche nome, e-mail, telefone (com o código do país) e a
mensagem antes de começar, tudo obrigatório. Quem usa o chat dentro do app, já identificado, não o vê. No site, todos são visitantes, também o cliente que
não abriu o app; quem já conversou naquele navegador não preenche de novo. O que a pessoa digita não a identifica: para mexer na conta, segue o código por
e-mail. Muda-se no painel do Libredesk ou por `configurar.py --formulario`, no servidor do atendimento.

**A central de ajuda não fica mais no Libredesk** (23/12/2026): é a da Hostinger, com as próprias páginas (`docs/site-e-ajuda.md`). Daqui é só o
chat e o assistente.

## Peças

| Onde | O quê |
|---|---|
| ODSign | `App\Services\Support\SupportTools` (ferramentas), `AtendeIdentity` (quem é a pessoa), `SupportAtende` (situação), `SupportChat` (widget no app), `App\Http\Controllers\Api\AtendeToolsController`, rotas `GET /api/atende/ferramentas` e `POST /api/atende/ferramentas/{nome}` (fora do contrato da API v1), comando `support:atende`, `resources/js/lib/supportChat.ts` (carregado pelo `WorkspaceLayout`). Teste: `tests/Feature/AtendeToolsTest.php` |
| Libredesk | caixa, equipe, ferramentas, assistente e regra (conversa nova da caixa vai para o assistente) criados por `/root/assistente-odsign/configura_vjud.py` (a caixa já existia). Sem central de ajuda do ODSign |
| Site (Hostinger) | o script do widget no fim das páginas, com a caixa |

## Ferramentas

Todas com o prefixo `odsign_` (os nomes são únicos no Libredesk, que também tem as do Orvya).

| Ferramenta | O que faz | Quem |
|---|---|---|
| `odsign_identificar_pessoa`, `odsign_confirmar_codigo`, `odsign_esquecer_identidade` | código de 6 dígitos no e-mail de login, que liga a conversa à conta por 12 h | visitante do site |
| `odsign_planos_disponiveis` | planos à venda, preços e limites | qualquer um |
| `odsign_resumo_da_conta` | perfil, plano, assinatura, uso do mês, cancelamento, administradores, funcionalidades fora do plano | identificado |
| `odsign_enviar_link_de_senha` | link para criar nova senha (`PasswordLinks`), só ao e-mail de login da própria pessoa | identificado |
| `odsign_cobrancas`, `odsign_segunda_via` | últimas cobranças, fatura, Pix copia e cola e linha digitável | administrador |
| `odsign_alterar_plano` | plano maior por Pix ou boleto (`BillingService::checkout`), com o cupom que a pessoa tiver; no cartão, só o link da página de pagamento; plano menor, no próximo vencimento (`PlanChange::schedule`) | administrador, com prévia |
| `odsign_desistir_da_mudanca`, `odsign_cancelar_pedido`, `odsign_trocar_forma_de_pagamento` | `PlanChange::undo`, `BillingService::cancelPending`, `PaymentMethodChange::to` (Pix e boleto; cartão, pelo app) | administrador, com prévia |
| `odsign_cancelar_plano`, `odsign_desfazer_cancelamento` | `PlanCancellation::cancel` e `resume`; a prévia conta o direito de arrependimento, quando ainda vale | administrador, com prévia |
| `odsign_atualizar_dados_da_conta` | nome, CPF ou CNPJ e e-mail de contato da empresa | administrador, com prévia |
| `odsign_usuarios`, `odsign_gerenciar_usuario` | lista; convidar, mudar o perfil, bloquear, desbloquear e excluir, com prévia; mandar o link de acesso, na hora | administrador |
| `odsign_webhooks` | situação, últimas entregas e erros; testar, ligar e desligar | administrador |
| `odsign_buscar_envelopes`, `odsign_ver_envelope` | envelopes que a pessoa vê, com o diagnóstico da entrega | identificado, a partir do fim do aviso |
| `odsign_reenviar_convite`, `odsign_lembrar_destinatario`, `odsign_destravar_envelope`, `odsign_reprocessar_prova` | reenvio, lembrete, conclusão ou convite parado, carimbo e selo com falha | quem enviou ou administra |
| `odsign_corrigir_envelope`, `odsign_concluir_correcao`, `odsign_enviar_rascunho`, `odsign_anular_envelope`, `odsign_excluir_envelope` | corrigir (contato, canal, autenticação, incluir, retirar, assunto, mensagem, prazo, lembretes), sair da correção, enviar, anular e excluir | quem enviou ou administra, com prévia |
| `odsign_confirmar` | executa a última prévia da conversa | quem recebeu a prévia |

Fora de propósito, porque custaria à empresa: desconto, cortesia, estorno, crédito e limite acima do plano. Fora também o que
protege a própria pessoa: e-mail de login, celular, duas etapas, a senha em si, dados de cartão, link de assinatura, documentos,
fotos e códigos, que ela troca ou vê no app. O estorno do arrependimento e a exclusão da conta vão para a equipe.

## Segurança

- **Sem shell nem acesso ao código**: o assistente só chama estas ferramentas, que usam os mesmos serviços das telas
  (regras de visão, perfis, travas, log de atividades). Nenhum comando livre no servidor.
- **Quem é a pessoa**: vem só dos cabeçalhos que o servidor do Libredesk põe em cada chamada (`X-Libredesk-Contact-*`), que
  o modelo não vê nem altera. No app, o widget leva um JWT assinado com o segredo da caixa. O id externo é
  `ods-{id}.{assinatura}`, com HMAC da chave do app, e um contato criado à mão no Libredesk não age como ninguém. No site, a
  pessoa recebe o código no e-mail de login (assunto "Código para o atendimento do ODSign"), com até 3 tentativas por código
  e limite de envios por contato e por e-mail. A resposta é a mesma com ou sem conta.
- **Recusados pelo código**: Superadmin e quem usa a verificação em duas etapas, porque o código por e-mail não pode valer
  mais que o segundo fator. Quem usa as duas etapas abre o chat logado no app. O Superadmin vê o chat no app, mas as
  ferramentas nunca agem como ele, nem pelo login: para usar o atendimento, ele confirma o código de um usuário comum. Com um login
  comum no app, é nele que as ferramentas agem, e o código de outra conta é recusado. O "acessar como" não tem o chat.
- **Usuário bloqueado** (27/12/2026): quem um administrador bloqueou não usa nenhuma ferramenta, nem com o login ou o código de antes, nem
  confirma uma prévia pendente; só o `odsign_resumo_da_conta` responde, com quem são os administradores.
- **Conta suspensa pela equipe** (29/12/2026): só `odsign_resumo_da_conta`, `odsign_cobrancas` e `odsign_segunda_via` respondem; nada muda na
  conta pelo chat.
- **Convites de usuário** (29/12/2026): o mesmo teto por conta e por dia do site (`limits.user_invites`), com o mesmo contador.
- **Prévia e confirmação**: o que mexe em dinheiro, avisa alguém ou não tem volta devolve só a prévia, e `odsign_confirmar`
  executa exatamente os dados que a pessoa viu, em até 30 minutos, na mesma conversa. A confirmação só vale com uma mensagem nova
  da pessoa (`X-Libredesk-Message-UUID`): o assistente não consegue confirmar sozinho, mesmo que alguém peça para ele não perguntar.
  Sem esse cabeçalho, nada com prévia é executado.
- **Trilha**: o que o assistente faz sai em nome da pessoa que pediu, sem o IP nem o navegador do servidor do atendimento
  (`AuditLogger`), com `via: atendimento` nos dados do evento, e entra em Atividades.
- **Token**: no ODSign fica só o hash SHA-256 (integração `support_atende`, cifrada). O token fica no Libredesk (cabeçalho
  das ferramentas) e em `/opt/libredesk-deploy/.env` (`ODSIGN_ATENDE_TOOLS_TOKEN`).

## Textos legais e dados de envelopes

A Política de privacidade e o Acordo 2.18.10 (28/12/2026, `docs/legal/textos-2.18.10.md`) descrevem o chat atual: só no site e no app do
navegador, sem arquivos e sem acesso a envelopes; na conta, o assistente consulta e, com a confirmação do administrador identificado, muda
plano, forma de pagamento, dados da conta e usuários. **Webhooks, envelopes, arquivos ou o chat em outro lugar pedem antes uma versão nova dos
textos**; se o assistente voltar a consultar envelopes, que são Dados do Cliente, também o aviso de 30 dias do Acordo (7.2). A 2.18.12
(30/12/2026, `docs/legal/textos-2.18.12.md`) acrescenta o formulário e a identificação de robôs, e a 2.18.13, o app na seção 3.3.

**Ligado em 28/12/2026** com `--envelopes-from=nunca --ferramentas-on`. O cadastro no Libredesk leva só as ferramentas da conta: as de
envelope e a de webhooks ficam de fora. Quem chama as ferramentas é uma ponte no servidor do atendimento, que guarda o token e só deixa passar
`odsign_confirmar` quando a última mensagem da pessoa é um sim claro.

**O mesmo chat no site e no app (28/12/2026):** ao encerrar, o assistente pede a nota de 1 a 5 estrelas, e a conversa parada por 2 horas se
encerra sozinha. As boas respostas viram sugestão, que só entra na base depois de aprovada no painel.

## Operar

```bash
php artisan support:atende                                   # situação
php artisan support:atende --token-hash=<sha256> --url=https://atende.orvya.net --inbox=<uuid> --widget-secret=<segredo> --on   # só o chat
php artisan support:atende --ferramentas-on                  # as ferramentas da conta, à parte; --ferramentas-off desliga
php artisan support:atende --envelopes-from=aaaa-mm-dd       # a partir de quando valem; "nunca" fecha
php artisan support:atende --off                             # desliga o chat no app e as ferramentas na hora
```

## Desligar e religar

Desligado é a configuração, sem mudar código: `php artisan support:atende --off` (chat e assistente) e `DOCS_DOMAIN=` vazio no
`.env` (os links do app para a central; é também o padrão de `config/site.php`), com `php artisan config:clear`, `php artisan optimize` e o reinício de
`queue`, `queue-fast` e `scheduler`. O que cada ponto faz (`HelpCenterOffTest`):

| Onde | Com o atendimento e os links da central desligados |
|---|---|
| Menu do perfil | sem Falar com o atendimento e sem Central de ajuda; no lugar, **Fale conosco**, do site |
| Botão e script do chat | não carregam (numa aba já aberta, somem ao recarregar) |
| `/api/atende/ferramentas` | 404 |
| Configurações › API e automações | somem os quatro guias da central; a Referência da API e a de eventos continuam, porque são do site |
| `/.well-known/oauth-authorization-server` | sem `service_documentation` |
| Contrato da API | os guias apontam para `odsign.com.br/ajuda/api` |
| Apps do iPhone e do Android | Central de ajuda abre o Fale conosco (o endereço vem do servidor) |
| E-mails | não usam a central: os links do rodapé são os de Superadmin › Configurações gerais › E-mails |

Fora deste repositório: o site tem links para a central (o script do chat saiu em 27/12/2026), a URL de suporte da App Store é
`https://odsign.com.br/contato`, e a central segue no ar na Hostinger, também para os apps já instalados, os buscadores e os links
antigos.

Para religar o chat: `support:atende --on` no app e, no site e na central, repor o script (a versão anterior dos dois está no S3, em `avulsos/odsign-site-20261227T174548Z.tar.zst` e `avulsos/odsign-ajuda-20261227T174542Z.tar.zst`). Os links da central: `DOCS_DOMAIN=ajuda.odsign.com.br` e `php artisan api:spec`.

No VJud, o assistente usa **Responder só pelas próprias instruções**: a base de conhecimento de lá é uma só para todos os assistentes,
e a de outra empresa não pode chegar aos clientes do ODSign.

Mudou o nome, a descrição ou os parâmetros de uma ferramenta? Rode de novo `python3 /root/assistente-odsign/configura_vjud.py`
para o VJud ler as definições. As instruções, os limites, o modo e os tempos do assistente são os do painel do VJud, e o script não
mexe neles; só com `--textos` ele põe no lugar os `instrucoes.md` e `limites.md` dessa pasta, que são uma cópia. `--desligar` tira as conversas novas do assistente, sem mexer no chat, e `--ligar` as devolve.
O `odsign_atende.py` antigo não vale mais.
