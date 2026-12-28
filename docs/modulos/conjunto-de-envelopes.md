# Um PDF assinado para cada documento — conjunto de envelopes (`envelope_sets`)

Quem envia vários documentos juntos escolhe se eles viram **um PDF assinado só** (o padrão de sempre) ou **um para cada
documento**. Na segunda forma, cada documento sai como um envelope, com o próprio PDF assinado, a própria trilha, o próprio
SHA-256 e a própria verificação pública. O que os une é o envio: cada pessoa recebe **um** convite, assina **uma** vez e recebe
**um** aviso de conclusão. Serve, por exemplo, para o termo de cada setor que o mesmo responsável assina.

Decisão de 27/12/2026, ligada para todos no mesmo dia, por decisão do dono. No código nasce desligada (`envelope_sets`, padrão `false`): numa
instalação nova, liga-se em Superadmin › Funcionalidades.
No código, os envelopes do mesmo envio são o **conjunto** (`EnvelopeSet`); nas telas, "Do mesmo envio".

## Pontos de entrada

| Onde | O quê |
|---|---|
| `Envelopes/Prepare.vue` | Com 2 documentos ou mais, o interruptor **Um PDF assinado para cada documento**, desligado; ligado, diz quantos envelopes saem e quantos restam no mês. Fica guardado no rascunho (`envelopes.split_documents`). |
| `EnvelopeService::send` → `EnvelopeSets::send` | Rascunho com a opção e mais de um documento: numa transação, o rascunho vira o primeiro envelope e cada um dos outros documentos, um envelope novo, com as mesmas pessoas e só os campos dele. |
| `GET /envelopes?conjunto=<id>` | A lista só com os do mesmo envio, para onde o envio leva. No envelope, o cartão **Do mesmo envio**; em Anular, a caixa para anular também os outros em curso (`whole_set`). |
| `GET /assinar/{token}` | Qualquer link da pessoa no conjunto abre todos os que ela tem para assinar (`EnvelopeSets::toSign`), com um botão **Assinar N documentos**. |
| `SigningService::openAll`, `consentAll`, `finishAll`, `declineSome` | Abrir, aceitar o termo, assinar e recusar, documento por documento. |
| `POST /api/v1/envelopes` e `POST /api/app/envelopes` | `split_documents=1`. A resposta traz o primeiro envelope e, em `set.envelopes`, todos. `GET /api/v1/envelopes?set_id=` lista os do envio, e os webhooks levam `envelope.set_id`. |
| Apps | O mesmo interruptor em Preparar, com `capabilities.split_documents`, e a seção **Do mesmo envio** no envelope. |
| Dados | `envelope_sets` (assunto e total), `envelopes.set_id`, `set_position`, `split_documents` e `set_announced_at`, `recipients.set_key` (a mesma pessoa em todos) e `envelope_set_links` (os links herdados). |

## Regras importantes

- **Só o que foi enviado junto.** O conjunto nunca reúne tudo o que está pendente para a pessoa, nem o que outra conta mandou.
- **Cada documento conta como um envelope**, em todos os planos, também no Pague pelo uso e no excedente. Sem saldo para todos,
  **nenhum** sai, e a mensagem diz quantos faltam. Uma falha no meio desfaz tudo, com os arquivos já copiados.
- **Limites:** até 20 documentos (`EnvelopeSet::MAX`), sem ordem de assinatura e sem a Assinatura pelo WhatsApp (o convite pelo WhatsApp
  vale normalmente). Quem assina pelo campo, sem forma de autenticação (API), precisa do campo em todos os documentos. Nos modelos e no
  envio em massa, a opção não existe.
- **O assunto** de cada envelope é o nome do documento, sem a extensão. O que a pessoa digitou fica no conjunto e vai nos avisos, com
  a quantidade: "Termos por setor (10 documentos)". Os modelos do WhatsApp são os mesmos, com esse texto no lugar do nome.
- **Uma confirmação, uma prova por documento.** O CPF, o código, o desenho, a foto do documento e a selfie são pedidos uma vez e
  gravados em cada envelope, com o aceite do termo, a versão lida e a hora. O código de abertura (de acesso, pelo WhatsApp ou por SMS) também
  entra na trilha de cada documento que ele libera (`SigningService::unlocks`). O aceite é conferido em todos: o que voltou de uma
  correção sem ele o pede de novo.
- **A trilha diz só o que aconteceu.** Na assinatura, o que a pessoa confirmou de uma vez e quais documentos (`signed_together`), e não que os
  outros foram assinados: disso, cada trilha fala por si. A foto ou o arquivo reaproveitado diz para qual documento foi enviado.
- **Um não segura os outros.** Cada documento é travado e assinado por si. O que falhar (corrigido na mesma hora, por exemplo) continua na
  página para assinar, e os demais valem. Assinado ou recusado o último, a página mostra a situação e o arquivo de cada um.
- **Recusar** pergunta quais: os escolhidos são encerrados, e os outros continuam para assinar.
- **Correção:** é por envelope. O que ela deixar diferente dos outros (outra forma de autenticação, por exemplo) é assinado sozinho, depois. Se a
  pessoa muda (também só o nome), ela sai do conjunto naquele envelope e recebe o próprio convite. O link que ela já tinha segue abrindo os outros.
- **Avisos** (`SetNotices::together`): o que acontece com vários envelopes numa ação só sai num aviso por pessoa, com um só
  botão. O de conclusão (pelo WhatsApp, só a quem recebe apenas a cópia, 28/12/2026) espera o último documento, até 24 horas (`CompletionService::SET_WAIT_HOURS`); depois, sai com os prontos.
  Lembretes, expiração e anulação seguem a mesma regra. Reenviar e Lembrar, em um deles, valem pelos que a pessoa ainda não assinou.
- **Links:** o convite é um só e é o link de um dos envelopes. Excluído esse envelope, ou trocada ou retirada a pessoa nele, os links que
  ela recebeu passam a abrir os que ficaram (`EnvelopeSets::handOver`, tabela `envelope_set_links`, só com o hash), e o convite que ainda
  está na fila sai por eles. O conjunto sai com o último envelope dele (`forgetEmpty`).
- **API:** a função fora da conta é um `422`, e não um envio com tudo num PDF só. Os eventos dos webhooks saem um por envelope.

## Termo de aceite e o que falta

O termo de uso de assinatura eletrônica (`Signing/Show.vue`) tem um parágrafo a mais no conjunto: diz os documentos e que o aceite, a
confirmação e o que a pessoa informar ou fotografar valem para cada um. É texto legal, aprovado pelo dono em 27/12/2026; mudou, precisa de
nova revisão. Falta percorrer um envio de verdade, por e-mail e pelo WhatsApp, e publicar as versões dos apps com a opção.

## Testes

`tests/Feature/EnvelopeSetTest.php`, `tests/Feature/MobileAppFixturesTest.php` (`envelope-set.json`, lido pelos dois apps) e
`tests/Browser/conjunto.spec.ts` (390 e 1280 px).
