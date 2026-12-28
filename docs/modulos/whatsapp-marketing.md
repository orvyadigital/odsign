# Marketing pelo WhatsApp (Superadmin › WhatsApp › Marketing)

Pedido pelo dono em 26/12/2026: campanhas, automações e envio único com os modelos da categoria Marketing, pelo número da
plataforma. **Nasce desligado** (`whatsapp.marketing.enabled`); ligado na produção em 26/12/2026, por decisão do dono. Código em `App\Services\WhatsApp\WhatsAppMarketing`.

## Quem recebe

Só quem **aceitou** receber, com o **celular confirmado** por código. As opções só aparecem com o marketing ligado, e os três
convites na tela, com o interruptor **Convites na tela** dos Ajustes, que nasce desligado e está desligado na produção (26/12/2026, decisão do dono):

| Onde | Como |
|---|---|
| **Início** (convite) | "Receber novidades do ODSign pelo WhatsApp?", com Aceitar e Agora não, que não volta. Vem depois do convite do celular, um por vez, e não aparece para quem já saiu nem no "acessar como". Sem o celular confirmado, Aceitar leva a confirmá-lo |
| **Cadastro** no site (convite) | caixa **desmarcada**; começa a valer quando a pessoa confirmar o celular |
| **Confirmação do celular** e **Meu perfil** | caixa desmarcada e interruptor |
| **Depois de assinar**, para quem não tem cadastro (convite) | a pessoa digita o próprio nome e o próprio celular e o confirma por código (`SignerNews`); até 3 códigos por hora para o mesmo número |

Quem tem cadastro fica em `users.whatsapp_marketing_at` e `whatsapp_marketing_source`, com a escolha em Atividades. Quem só assinou
fica em `whatsapp_subscribers` (nome, celular, onde e quando). O mesmo celular nas duas listas recebe uma vez, pelo cadastro.

**Os celulares digitados pelos clientes, nos envelopes e nos contatos, nunca entram**, e ninguém é marcado como aceito pela equipe.
O pedido, em 26/12/2026, era usar todo número que passa pelo app; não foi feito, por três motivos:

- **Os dados são dos clientes.** Para o envelope, o ODSign é operador (LGPD, art. 39): trata o celular do signatário só para
  o que o cliente pediu. Usá-lo para vender é outra finalidade, sem base legal nossa.
- **A Meta exige o aceite de cada pessoa**, com o nome da empresa, antes da primeira mensagem
  ([opt-in](https://developers.facebook.com/documentation/business-messaging/whatsapp/getting-opt-in)).
- **O número é o mesmo dos convites e dos códigos.** Bloqueio e denúncia de quem não pediu a mensagem baixam a qualidade do
  número e podem parar os dois.

Por isso o convite depois de assinar pede tudo de novo à própria pessoa: o aceite é dado ao ODSign, e nada vem do envelope.

## O que dá para fazer

| | Quem | Quando |
|---|---|---|
| **Campanha** | um público: todos, cadastro nos últimos 30 dias, nunca enviaram, pararam de enviar, assinaram sem cadastro; por plano e só administradores, que deixam de fora quem só assinou | uma vez, agora ou agendada |
| **Automação** | cada pessoa do público, uma vez | tantos dias depois de aceitar, do cadastro sem nenhum envio ou do último envio |
| **Envio único** | uma pessoa que aceitou | na hora |

Ligar ou retomar uma automação nunca dispara para quem já tinha passado do prazo. Quem volta a enviar enquanto espera sai da fila.
O modelo é criado no mesmo editor, na categoria Marketing: nome e empresa como variáveis, um botão com endereço fixo e o **Não quero receber**, que entra sozinho. Modelo sem ele não é enviado: na lista,
**Criar nova versão** abre o editor com o texto e a imagem do atual e outro nome, e a versão nova passa pela análise da Meta. Com um
botão de link e outro de resposta, a mensagem não abre no WhatsApp do computador, só no celular; a saída num toque vale mais.
Modelo que fala da empresa não vai a quem só assinou.

**Todos os modelos de Marketing aparecem** na aba e nas listas de escolha (26/12/2026): dá para partir do modelo para uma
campanha, uma automação ou um envio único. O que não dá para enviar aparece com a situação e o motivo. O que saiu da Meta, e só
tem o texto guardado aqui, tem **Criar de novo**: o editor abre com o texto, outro nome (a Meta segura o antigo por 30 dias) e o
que falta preencher (`TemplateBuilder::recreation`).

**Imagem no topo** (26/12/2026): o modelo com imagem nova se cria no Gerenciador do WhatsApp (o editor do app só reaproveita a de
um modelo que já existe) e serve
nos três envios, sempre com a imagem aprovada. O servidor a lê do endereço que a Meta devolve com o modelo, só nos servidores
dela, sobe uma vez para o número e manda o ID, que vale 30 dias (`TemplateImage`, renovado aos 25). O endereço da Meta vence e
não vai na mensagem nem na tela: a prévia passa por `superadmin.whatsapp.templates.image`. Sem a imagem, nada sai, e a campanha
para com o motivo. Vídeo e documento no topo não servem.

## Freios

- Só pela Cloud API: com o QR Code em uso, nada sai.
- Das 8h às 20h de Brasília, 20 por minuto (`whatsapp:marketing`, a cada minuto), na fila `slow`, atrás dos convites. O envio
  único sai na hora.
- Mensagens por dia (padrão 100): o limite do número na Meta é dividido com os convites. Dias entre mensagens para o mesmo
  celular (padrão 7), que não vale para o envio único.
- Tudo é conferido de novo na hora de sair: aceite, situação da campanha, modelo e intervalo.
- **Para sozinho:** qualidade do número baixa (`RED`) segura tudo; os erros de `HALTS` (antispam, modelo pausado, conta
  bloqueada) pausam a campanha, com o motivo na lista.
- Limite da Meta ou falha de rede: a pessoa volta para a espera, até 3 vezes. O 131049 (limite de marketing da pessoa) não é repetido.

## Como a pessoa sai

A saída vale para o celular: por qualquer caminho abaixo, saem todos os cadastros com o mesmo número confirmado e o aceite de quem assinou.

- **Não quero receber**, em toda mensagem: o webhook casa o clique com a nossa mensagem (`context.id`), tira o celular das duas
  listas na hora e responde uma vez, na conversa que o toque abriu, que a saída valeu. Só esse botão é lido, e nada do que a pessoa
  escreve.
- **Meu perfil** ou a opção do próprio WhatsApp: o webhook `user_preferences` e o erro 131050 tiram o aceite na hora; retomar no
  WhatsApp só devolve o de quem saiu por lá.
- **Equipe**, para pedido que chegar por outro canal: em **Quem aceitou**, na aba, **Tirar da lista**; para quem só assinou, também
  **Excluir dados**, que apaga o cadastro da pessoa e as mensagens dela. Pôr alguém de volta, só a própria pessoa.

## O que fica guardado

`whatsapp_campaigns` e `whatsapp_campaign_sends` (campanha, pessoa e situação, sem o celular), que saem com o cadastro; a mensagem
fica em `whatsapp_messages`, com a ação `marketing`, fora da cota da conta e por 1 ano. Quem só assinou
fica até sair e por mais 1 ano, sem receber, como prova do aceite (`docs/backup.md`).

## Referências

Wati, Brevo e Klaviyo: envio único separado das sequências, público por segmento, agendamento e aceite por canal. Da Meta, os
[limites por pessoa](https://developers.facebook.com/documentation/business-messaging/whatsapp/templates/marketing-templates/per-user-limits) e os
[códigos de erro](https://developers.facebook.com/documentation/business-messaging/whatsapp/support/error-codes).

## Ordem para começar a enviar

Ligado em 26/12/2026, com a Política 2.18.7 em vigor no mesmo dia. Nada sai sem um modelo de Marketing aprovado e alguém criar o envio.

1. O artigo da central de ajuda sobre Meu perfil. A Política já está no ar (`docs/legal/textos-2.18.7.md`).
2. Superadmin › WhatsApp › Visão geral › Webhook › **Configurar automaticamente**, para assinar o campo `user_preferences`.
3. Criar o modelo de Marketing, ou a nova versão do que não tem o Não quero receber, e esperar a aprovação da Meta.
4. Fazer um envio único para o próprio celular, e só então a primeira campanha.
