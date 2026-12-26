# Marketing pelo WhatsApp (Superadmin › WhatsApp › Marketing)

Pedido pelo dono em 26/12/2026: campanhas, automações e envio único com os modelos da categoria Marketing, pelo número da
plataforma. **Nasce desligado** (`whatsapp.marketing.enabled`); ligado na produção em 26/12/2026, por decisão do dono. Código em `App\Services\WhatsApp\WhatsAppMarketing`.

## Quem recebe

Só quem tem **cadastro ativo**, **celular confirmado** e **aceitou** receber: em Meu perfil › Novidades pelo WhatsApp ou na
confirmação do celular, com a caixa desmarcada. `users.whatsapp_marketing_at` e `whatsapp_marketing_source` guardam quando e
onde (a prova do aceite), e a escolha fica em Atividades. As duas opções só aparecem com o marketing ligado.

**Signatários, contatos e celulares digitados pelos clientes nunca entram.** O pedido era usar todo número que passa pelo app;
não foi feito, por três motivos:

- **Os dados são dos clientes.** Para o envelope, o ODSign é operador (LGPD, art. 39): trata o celular do signatário só para
  o que o cliente pediu. Usá-lo para vender é outra finalidade, sem base legal nossa.
- **A Meta exige o aceite de cada pessoa**, com o nome da empresa, antes da primeira mensagem
  ([opt-in](https://developers.facebook.com/documentation/business-messaging/whatsapp/getting-opt-in)).
- **O número é o mesmo dos convites e dos códigos.** Bloqueio e denúncia de quem não pediu a mensagem baixam a qualidade do
  número e podem parar os dois.

Quem quiser alcançar esse público precisa pedir o aceite à própria pessoa, numa tela nossa, com decisão e texto legal próprios.

## O que dá para fazer

| | Quem | Quando |
|---|---|---|
| **Campanha** | um público: todos, cadastro nos últimos 30 dias, nunca enviaram, pararam de enviar; por plano e só administradores | uma vez, agora ou agendada |
| **Automação** | cada pessoa do público, uma vez | tantos dias depois de aceitar, do cadastro sem nenhum envio ou do último envio |
| **Envio único** | uma pessoa que aceitou | na hora |

Ligar ou retomar uma automação nunca dispara para quem já tinha passado do prazo. Quem volta a enviar enquanto espera sai da fila.
O modelo é criado no mesmo editor, na categoria Marketing: nome e empresa como variáveis e um botão com endereço fixo.

**Todos os modelos de Marketing aparecem** na aba e nas listas de escolha (26/12/2026): dá para partir do modelo para uma
campanha, uma automação ou um envio único. O que não dá para enviar aparece com a situação e o motivo. O que saiu da Meta, e só
tem o texto guardado aqui, tem **Criar de novo**: o editor abre com o texto, outro nome (a Meta segura o antigo por 30 dias) e o
que falta preencher (`TemplateBuilder::recreation`).

**Imagem no topo** (26/12/2026): o modelo com imagem se cria no Gerenciador do WhatsApp (o editor do app não a monta) e serve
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

Em Meu perfil ou no próprio WhatsApp. O webhook `user_preferences` e o erro 131050 tiram o aceite na hora; retomar no WhatsApp só
devolve o de quem saiu por lá. O que a pessoa responde continua sem ser lido, e por isso o rodapé do modelo diz como sair.

## O que fica guardado

`whatsapp_campaigns` e `whatsapp_campaign_sends` (campanha, pessoa e situação, sem o celular), que saem com o cadastro; a mensagem
fica em `whatsapp_messages`, com a ação `marketing`, fora da cota da conta e por 1 ano.

## Referências

Wati, Brevo e Klaviyo: envio único separado das sequências, público por segmento, agendamento e aceite por canal. Da Meta, os
[limites por pessoa](https://developers.facebook.com/documentation/business-messaging/whatsapp/templates/marketing-templates/per-user-limits) e os
[códigos de erro](https://developers.facebook.com/documentation/business-messaging/whatsapp/support/error-codes).

## Ordem para começar a enviar

O dono mandou ligar em 26/12/2026, antes da Política de privacidade nova. Ligado, o aceite aparece em Meu perfil e na
confirmação do celular; nada sai sem um modelo de Marketing aprovado e alguém criar o envio.

1. Política de privacidade nova, revisada pelo dono, com as novidades pelo WhatsApp (base: consentimento), e o artigo da
   central de ajuda sobre Meu perfil. Até lá, melhor não começar nenhuma campanha.
2. Superadmin › WhatsApp › Visão geral › Webhook › **Configurar automaticamente**, para assinar o campo `user_preferences`.
3. Criar o modelo de Marketing e esperar a aprovação da Meta.
4. Fazer um envio único para o próprio celular, e só então a primeira campanha.
