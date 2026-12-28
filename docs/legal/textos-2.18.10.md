# Política e Acordo 2.18.10: o assistente do chat resolve na conta

**Situação:** proposta de 28/12/2026. O dono aprovou a Política no mesmo dia; **falta o aceite da frase do Acordo**, abaixo. Nada muda no site nem no app até a publicação. Parte da 2.18.9. Libera as
ferramentas da conta do assistente (`support:atende --ferramentas-on`), que ficam desligadas até lá. As de envelope **não** entram: continuam
fechadas (`--envelopes-from=nunca`), e por isso não há o aviso de 30 dias do Acordo (7.2).

**O que ela faz:** a 2.18.9 diz que o assistente não vê nem altera contas. Com as ferramentas, ele consulta e muda plano, cobranças, forma de
pagamento, dados da conta e usuários, a pedido de um administrador identificado e depois da confirmação dele.

## Política de privacidade

### Resumo

**Trocar** "Ele tira dúvidas sobre o ODSign e não vê nem altera contas, documentos ou envelopes. Quando ele não resolve, a equipe continua a
conversa." **por:**

> Ele tira dúvidas sobre o ODSign e, se você confirmar quem é, consulta e muda a sua conta a seu pedido, como o plano e as cobranças. Ele não vê
> nem altera documentos ou envelopes. Quando ele não resolve, a equipe continua a conversa.

### 3.4, O que o assistente consulta

**Trocar o item inteiro por:**

> **O que o assistente consulta e faz:** sem você se identificar, só as informações do próprio produto, como a central de ajuda, os planos e o
> funcionamento do ODSign. No aplicativo, você já entra identificado pelo seu login; no site, confirmamos quem você é com um código enviado ao seu
> e-mail de login. Identificado, ele pode consultar o resumo da sua conta e enviar o link para você criar outra senha. Se você for administrador,
> ele também pode consultar as cobranças, os dados da conta e os usuários e, depois de mostrar o que vai mudar e de você confirmar, contratar,
> mudar ou cancelar o plano, trocar a forma de pagamento, atualizar os dados da conta e gerenciar os usuários. Cada ação fica registrada em
> Atividades. Ele não vê nem altera documentos ou envelopes, nunca pede a sua senha nem os dados do seu cartão e não os recebe.

> **O que vai à Anthropic nesse caso:** além das mensagens, o que o assistente consultou para responder, como o nome e o e-mail dos usuários, o
> plano, os valores, os vencimentos e o link da fatura. O que você escrever na conversa, inclusive sobre um envelope, também vai: escreva só o
> necessário. Os dados de envelopes que você citar continuam sendo do cliente que os enviou, e nós os tratamos em nome dele (seção 2).

### 6.1, linha "Anthropic (atendimento)"

**Trocar** "Recebe as mensagens da conversa e os dados de contato que tivermos, e nenhum dado da conta nem dos envelopes além do que você
escrever" **por:**

> Recebe as mensagens da conversa, os dados de contato que tivermos e, se você se identificar, os dados da conta que o assistente consultar para
> atender você (usuários, plano e cobranças), e nenhum dado dos envelopes além do que você escrever

### 7.1, linha "Anthropic (atendimento)"

**Trocar** "As mensagens da conversa e, quando os temos, o nome, o e-mail, o celular, o país e um identificador interno" **por:**

> As mensagens da conversa; quando os temos, o nome, o e-mail, o celular, o país e um identificador interno; e, se você se identificar, os dados da
> conta que o assistente consultar para atender você (usuários, plano e cobranças)

## Acordo de tratamento de dados

O assistente segue sem consultar nem mudar envelopes, que são os Dados do Cliente; por isso não há o aviso de 30 dias (7.2). Muda uma frase, que
deixaria de ser verdade.

### 7.3, tabela de suboperadores, linha "Anthropic (atendimento)"

**Trocar** "Responder às dúvidas no chat, sem consultar a Conta nem os envelopes" **por:**

> Atender no chat, sem consultar os envelopes

**Situação desta frase:** achada em 28/12/2026, na hora de publicar, depois do aceite do dono ao resto do texto. Falta o aceite dela.

## Ao publicar

1. No mesmo dia, no site (`resources/views/site/legal/privacy.blade.php`) e no app (`app/Support/LegalInfo.php` e
   `app/Console/Commands/LegalNotify.php`), pelo caminho de sempre.
2. Só depois, ligar as ferramentas: `docs/integracoes/atendimento.md`, "Operar".
3. Atualizar "Textos legais e dados de envelopes" em `docs/integracoes/atendimento.md` e a linha 1 de `docs/pendencias.md`.

**Para o dono decidir:** se avisa os administradores (`legal:notify`), já que o assistente passa a mudar contas.

**Para o advogado:** o mesmo da 2.18.9.
