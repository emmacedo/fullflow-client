# Changelog — kicol/fullflow-client

## v0.14.2 — não publicada

Correção de segurança (#4195). Os métodos que montam o endereço da chamada com
um valor recebido de fora (identificador da assinatura, do cartão, da compra,
da verificação de WhatsApp, código do adicional e documento do cliente)
colocavam o valor cru no caminho. Com `..`, o cliente HTTP colapsava o segmento
e a chamada ia para outro endereço: `.../adicionais/../cancelar` virava
`.../cancelar`, o cancelamento da assinatura.

- Todo segmento variável passa a sair codificado (`rawurlencode`).
- `.` e `..` são recusados antes de qualquer chamada, com
  `InvalidPayloadException` ("Identificador inválido no endereço da chamada.").
- Identificadores comuns (UUID, código de pacote, número de cartão) não mudam.

Atualizar em todos os SaaS. A rota do SaaS que recebe o identificador do
navegador deve continuar restringindo o formato; a biblioteca é a segunda barreira.

## v0.14.1 — 2026-12-29

- `purchaseAddon`: a recusa da trava de pedido simultâneo do FullFlow (409
  `pagamento_em_andamento`, #4184) passa a vir como `SubscriptionAddonException`
  com esse código, em vez da `FullFlowException` genérica. Um segundo pedido do
  mesmo pacote enviado enquanto o primeiro ainda é processado não cria compra:
  o SaaS deve pedir que o assinante aguarde, sem tratar como erro. A exceção
  estende `FullFlowException`, então quem já captura a genérica não muda nada.
  Os demais códigos da compra avulsa continuam como antes.

## v0.14.0 — 2026-12-29

### Pacote avulso de preço variável (#4184)

Para item cujo custo muda a cada venda (ex.: narração de um livro). O SaaS
calcula o custo; o FullFlow aplica a margem e o preço mínimo e cobra. A margem
não sai do FullFlow.

- `listAddons($planCode, $tipo, $preco)`: terceiro parâmetro opcional (`fixo`,
  `variavel`, `todos`). Sem ele a listagem segue devolvendo só os pacotes de
  preço fixo. Cada pacote traz `preco`; o variável vem com `amount: null` e
  `preco_minimo`.
- `quoteAddonItem($subscriptionCode, $addonCode, $custo, $referenciaItem)`: o
  valor a mostrar ao assinante, sem criar compra.
- `purchaseAddonItem($subscriptionCode, $addonCode, $custo, $referenciaItem,
  $paymentMethod, $valorEsperado, $urlRetorno, $guardarCartao, $consentimento,
  $novaCompra)`:
  a compra. Lança `SubscriptionAddonException` com `valor_mudou` (traz
  `detalhes['cotacao']`), `pagamento_em_andamento` ou `item_ja_comprado` (item
  já pago; para comprar de novo, último parâmetro `$novaCompra = true`).
- O webhook `addon.confirmado` e `getAddonPurchase()` trazem `referencia_item`.

### Adicional recorrente de cota (#4178)

O FullFlow passou a vender cota adicional recorrente: unidades que o assinante
mantém enquanto paga, cobradas junto com a mensalidade (ex.: mais 1.000
leitores por mês). É o pacote de tipo `recorrente`; o `avulso` continua sendo a
compra única de crédito.

- `listAddons($planCode, $tipo)`: segundo parâmetro opcional (`avulso`,
  `recorrente`, `todos`). Sem ele a listagem segue devolvendo só os avulsos.
  Cada pacote traz `tipo`; o recorrente traz `periodicidade`, e o `amount` dele
  é o preço de uma unidade por ciclo do plano.
- Métodos novos: `listSubscriptionAddons($uuid)`, `subscribeAddon($uuid,
  $addonCode, $quantity, $paymentMethod, $urlRetorno)`,
  `cancelSubscriptionAddon($uuid, $addonCode, $quantity)` e
  `keepSubscriptionAddon($uuid, $addonCode)`.
- `quoteSubscriptionAddon($uuid, $addonCode, $quantity)`: só a cotação, sem
  criar pedido, para mostrar o valor antes de debitar o cartão salvo.
- `subscribeAddon` aceita `$valorEsperado` (o valor que a cotação mostrou): se
  o calculado for maior, lança `valor_mudou` com a cotação nova e não cobra.
- Com a renovação da assinatura emitida e não paga, contratar, cancelar e
  manter lançam `renovacao_em_aberto` (`exigeRenovacaoPaga()`): o assinante
  paga a renovação e repete a ação.
- Exceção nova: `SubscriptionAddonException`, com `codigo`, `detalhes`,
  `podeTentarDeNovo()` e `temPedidoPendente()`. Só os endpoints novos a lançam.
- Eventos novos, todos com `addonCode()`, `moduleCode()`, `unidades()`,
  `validoAte()`, `adicionais()`, `cotas()` e `cotaDoModulo($moduleCode)`:
  `SubscriptionAddonContracted` (`adicional.contratado`),
  `SubscriptionAddonCancellationScheduled` (`adicional.cancelamento_agendado`),
  `SubscriptionAddonCancellationUndone` (`adicional.cancelamento_desfeito`),
  `SubscriptionAddonUpdated` (`adicional.atualizado`) e
  `SubscriptionAddonEnded` (`adicional.encerrado`, com `motivo()`).
- `listSubscriptionAddons` traz também `pedidos_recentes` (48 horas), com o
  `desfecho` de cada pedido. O cancelar lança `pagamento_em_andamento` quando
  o pedido está pago ou em pagamento e não foi cancelado.
- A consulta da assinatura e as respostas de upgrade e downgrade passam a
  trazer `adicionais`, `cotas` e `valor_adicionais`.

A cota só vale depois do pagamento do proporcional: liberar pelo evento
`SubscriptionAddonContracted`, não pela resposta de `subscribeAddon`. Todo
aviso leva a lista completa; o SaaS substitui o que tem guardado, sem somar.

Retrocompatível e aditiva: nenhum método, exceção ou evento existente muda. O
SaaS em versão anterior responde 200 e ignora os avisos novos, que não são
reenviados: atualizar o pacote antes de cadastrar pacote recorrente no FullFlow.

## v0.13.0 — 2026-12-19

### Confirmação de cadastro pelo WhatsApp (#4080)

O FullFlow passou a reconhecer a mensagem de confirmação de cadastro que o
consumidor manda ao número da Kicol e a repassá-la ao SaaS.

- Webhook novo: `whatsapp.confirmacao_recebida`, no envelope de `plan.updated`
  (`event_type`, `event_id`, `occurred_at`, `timestamp`, `product_code` e
  `data`), com `data.codigo`, `data.telefone`, `data.mensagem_id` e
  `data.recebida_em`.
- Evento novo: `WhatsappConfirmationReceived`, com `codigo()`, `telefone()`,
  `mensagemId()` e `recebidaEm()`. Não é de uma assinatura.

Retrocompatível e aditiva: nenhum evento ou método existente muda. O SaaS em
versão anterior responde 200 e ignora o evento, que não é reenviado: atualizar
o pacote antes de ligar o recurso no FullFlow.

## v0.12.0 — não publicada

### Recontratação de assinatura encerrada (#3839)

O FullFlow passou a aceitar a recontratação da assinatura encerrada na própria
assinatura: mesma referência externa, histórico de cobranças e notas
preservado, plano escolhido e ciclo novo a partir de hoje. Antes o lojista com
assinatura encerrada não voltava sozinho (a criação recusa referência já
usada) e nem o suporte reativava.

- `recontractSubscription($uuid, $planCode, $diaVencimento, $comTrial = null, $motivo = null)`:
  `POST /assinaturas/{id}/recontratar`. Devolve `{assinatura_id, status,
  plan_code, valor, periodicidade, dia_vencimento, trial_ate,
  primeira_cobranca_em, cobranca}`. O ciclo novo começa em `trial` — com teste
  grátis se o plano oferece e a assinatura nunca usou um; senão com
  `trial_ate` hoje e a cobrança de ativação em `cobranca`, ficando `ativa` no
  pagamento. Com o provedor de pagamento fora, `cobranca` vem nula e o
  FullFlow a emite na rotina diária.
- Exceção nova: `RecontractException` (com `$codigo`, `$detalhes` e
  `podeTentarDeNovo()`) para `plano_invalido`, `debito_em_aberto`,
  `teste_indisponivel`, `recontratacao_em_andamento` e
  `cobranca_requer_ajuste`, só nesta chamada. Assinatura que não está encerrada continua
  `InvalidTransitionException`.
- Webhook: a recontratação avisa com `assinatura.trial_iniciado`
  (`dados.previous_status = cancelada`, `dados.trial_ate`,
  `dados.context.recontratacao = true`), evento que o receptor já trata.

Retrocompatível e aditiva: nenhuma assinatura de método muda, nenhum evento
novo, nenhum tratamento de erro das chamadas existentes muda.

## v0.11.0 — 2026-09-29

### Verificação do WhatsApp do responsável (#1950)

O FullFlow passou a verificar, por código de 6 dígitos, o WhatsApp do
responsável pelo cliente de cada SaaS. O código nunca chega ao SaaS: o
FullFlow envia, guarda o hash e confere; o SaaS só mostra o campo.

- `requestWhatsappVerification(['cliente_documento', 'numero', 'nome_responsavel'?])`:
  pede o envio. Devolve `{id, numero, expira_em, reenvio_apos}`.
- `confirmWhatsappVerification($id, $codigo)`: confere o código. No acerto
  o FullFlow grava o número como verificado no cliente.
- Exceção nova: `WhatsappVerificationException` (com `$codigo`,
  `$tentativasRestantes` e `$reenvioApos`, mais `podeTentarDeNovo()` e
  `precisaDeCodigoNovo()`), para todos os códigos da verificação — inclusive
  os 404, que não viram `SubscriptionNotFoundException`.

## v0.10.1 — 2026-09-23

- `purchaseAddon(...)` ganha `$urlRetorno` (`url_retorno`): a sessão de cartão
  embutida exige endereço de retorno, e sem ele o FullFlow não consegue abrir
  o formulário para a compra com cartão novo. Chamadas antigas continuam
  válidas.

## v0.10.0 — 2026-09-23

### Cartão de crédito, plataforma e pacote adicional no cartão

O FullFlow passou a aceitar cartão nas assinaturas de SaaS (formulário do
provedor embutido no SaaS, cartão salvo com débito automático, régua de
recusa). Esta versão expõe isso no cliente — até aqui cada SaaS chamava a
API direto.

- `openCardCheckout($uuid, $consentimento, $urlRetorno)`: abre o formulário
  de cartão para a cobrança em aberto. Devolve `checkout{client_secret,
  chave_publicavel}`; o resultado do pagamento chega pelos webhooks.
- `listCards`, `openCardSetup` (cadastro sem cobrança), `setDefaultCard`,
  `removeCard($uuid, $id, $confirm)`.
- `setPlatform($uuid, $plataforma)`: plataforma da loja.
- `purchaseAddon(...)` ganha `$guardarCartao` e `$consentimento`; com
  `payment_method = 'card'` e cartão salvo a compra sai paga na hora (sem
  `checkout` na resposta).
- Exceções novas: `CardException` (com `$codigo`), `LastCardException`
  (409 `ultimo_cartao` — repetir com `$confirm = true`) e
  `CardUnavailableException` (503).
- Eventos novos no receptor: `SubscriptionTrialExtended`
  (`assinatura.trial_estendido`) e `AddonRefunded` (`addon.estornado`).
  Antes eram ignorados em silêncio.
- `fullflow:reconcile` passa a gravar `plan_code` e `billing_cycle`
  quando a API os devolve: a troca de plano feita no FullFlow (painel ou
  redução agendada) não tem webhook próprio, e o espelho ficava com o
  plano antigo.
- Catálogo: `fullflow_plans.list_amount` (preço de tabela, migration
  condicional) gravado na replicação e no `plan.updated`. É o "de" do
  "de/por" do plano anual.

Retrocompatível: nenhuma assinatura de método muda; as chamadas antigas de
`purchaseAddon` continuam válidas.

## v0.9.0 — 2026-07-11

### Assinatura v2 de webhooks — timestamp dentro do HMAC

No esquema v1, o HMAC cobre só o body e o anti-replay valida o header
`X-Fullflow-Timestamp`, que **não é assinado** — um webhook capturado
poderia ser reenviado com timestamp novo. O v2 fecha isso:

- `SignatureValidator::isValidV2()`: valida o header
  `X-Fullflow-Signature-V2` no formato `t=<unix>,v1=<hmac>`, com
  `hmac = HMAC-SHA256("<t>.<rawBody>", secret)`. O `t` assinado é validado
  contra a janela `replay_protection_minutes` (default 5 min).
- `FullFlowWebhookController`: quando o header v2 está presente, valida
  **somente** o v2 (v2 inválida = 401 direto, sem fallback — evita
  downgrade). Sem o header, segue o fluxo v1 legado inalterado.
- Config nova `webhook_require_v2` (`FULLFLOW_WEBHOOK_REQUIRE_V2`, default
  `false`): quando `true`, rejeita webhooks sem o header v2. Ligar somente
  depois que o FullFlow sender estiver emitindo v2 (em produção desde
  2026-07-11 — o sender emite v1 + v2 simultaneamente).

Retrocompatível: nenhuma mudança de schema, nenhum comportamento alterado
para quem não setar a config. Rollout sugerido: atualizar o pacote →
observar `assinatura v2` nos logs → ligar `FULLFLOW_WEBHOOK_REQUIRE_V2`.

## v0.8.0 — 2026-06-05

Versão do plano de migração KicolApps↔FullFlow (CL-1..CL-8). Projetada para
rodar **sem mudança de comportamento** sobre o schema atual (duais com
fallback legado) — o consumo pelo KicolApps acontece na fase F3 da migração.

### CL-1 — Mapeamento de erro 422
`FullFlowClient::handle()` mapeia `422` (validação Laravel, formato
`{message, errors}`) para `InvalidPayloadException`, além do `400` legado
(envelope `{codigo, mensagem, detalhes}`). Um único tipo de exception para
"payload rejeitado", independente da camada que rejeitou.

### CL-2 — `getSubscriptionByReference()`
Novo método: `GET /assinaturas?referencia_externa={ref}`. Normaliza
`assinatura_id = id` (o endpoint responde no formato do
`SubscriptionResource`; o create responde `assinatura_id` — o onboarding
reaproveita o mesmo nome após um 409).

### CL-3 — `purchaseAddon` com `payment_method`
4º parâmetro `paymentMethod` (default `'pix'`) enviado como
`payment_method`. Retrocompatível com call sites de 3 argumentos.

### CL-4 — `plan.updated` + idempotência durável + reconcile
- `PlanUpdatedHandler`: aplica o evento no espelho local com idempotência
  em 3 camadas (event_id no receiver, gate de `plan_version`, transação
  atômica). Dispara `FullFlowPlanUpdated` após o commit (invalidação de
  caches no SaaS). Payload sem `plan.code`/`plan_version` → 400 sem marcar
  processado (failed imediato + alerta no FullFlow, sem retry inútil).
- Migration auto-load `received_webhook_events` (idempotência durável —
  a fase F2 do KicolApps NÃO deve recriar). `event_id` VARCHAR(64): o
  produtor real emite UUID de 36 chars.
- Dedup por **máquina de estados** com claim atômico (`insertOrIgnore` na
  PK; `Cache::add` na janela pré-migrate): o evento só vira `processed`
  APÓS o side effect concluir. Duplicata em voo → **425** (retry com
  backoff no sender); claim de worker morto (stale, default 10 min,
  `FULLFLOW_IDEMPOTENCY_STALE_MINUTES`) → reclamado pela re-entrega;
  falha conhecida → release imediato. Crash entre claim e processamento
  não vira perda silenciosa de side effect (crédito de addon, status de
  assinatura).
- Migration auto-load `plan_version` + `active` em `fullflow_plans`.
- Comando `fullflow:catalog-reconcile` + schedule semanal (sábado,
  `FULLFLOW_RECONCILE_AT`, default 03:30) — rede de segurança do webhook.
- Validação opt-in de `product_code` (`FULLFLOW_PRODUCT_CODE`): payload de
  outro produto → 400 (sync 4.8 passo 3).

### CL-5 — `store_config_id` + `forStore()` dual + `ReferenceResolver`
- Stub publicável `add_store_config_id_to_fullflow_subscriptions`
  (nullable + index + FK; sem `->after()` — coluna de tenant varia).
- `forStore()`: primário por `store_config_id`, fallback `legacyForStore()`
  (hook sobrescrito pelo SaaS).
- `ReferenceResolver::storeConfigId()`: `kicol_store_X` direto;
  `kicol_customer_X` via closure registrada em runtime pelo SaaS.

### CL-6 — `getQuota()` com fonte dual
Se o plano tem linhas no espelho novo `fullflow_plan_features`
(`plan_id` + `feature_id` → `features.key`), ele é a autoridade — key
ausente retorna NULL sem cair no legado (não mistura fontes). Espelho
vazio/tabelas ausentes → `fullflow_plan_modules.quota_value` (idêntico
ao v0.7). Aliases slug legado→feature_key em
`config('fullflow.feature_key_aliases')`.

### CL-7 — Receiver aceita envelope PT e EN
`WebhookPayload` normaliza `evento_id/event_id`, `evento/event_type`,
`dados/data` etc. Accessors dos eventos são duais. Log de auditoria
`fullflow.webhook.received` com o formato detectado (critério de saída
do cutover B-coordenado, sync 4.9).

### CL-8 — Push do catálogo a partir das tabelas locais
`fullflow:catalog-sync` lê `modules`/`features`/`module_features` locais
(quando existem e populadas) e envia o contrato 3.3 EN completo via
`syncCatalog()`; fallback ao `config/fullflow.php` legado (formato PT)
para SaaS sem as tabelas. `pullCatalog()` também espelha
`fullflow_plan_features` (parser usa só `key`+`quota` do superset do GET)
e marca planos ausentes como `active=false` em vez de deletar.

## v0.7.0 e anteriores

Histórico anterior à adoção deste changelog — ver mensagens de commit.
