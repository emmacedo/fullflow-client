# kicol/fullflow-client

Cliente PHP/Laravel oficial para integrar SaaS Kicol ao **FullFlow** — módulo de Assinaturas (cobrança recorrente via Asaas, gerenciada pelo FullFlow).

Encapsula:
- Cliente HTTP autenticado por API key
- Validação HMAC-SHA256 de webhooks
- Idempotência por `evento_id`
- Replay protection por timestamp
- Eventos Laravel para reagir a transições
- Middleware de bloqueio por status
- Comando de reconciliação periódica
- Migration do schema local sugerido

> Documentação completa do contrato da API e dos webhooks: ver [`fullflow-saas-integration-guide.md`](https://fullflow.app.br/docs) (cópia interna do guia).

## Instalação

Configurar repositório (até estar no Packagist):

```json
// composer.json do SaaS
"repositories": [
    {
        "type": "path",
        "url": "../fullflow-client"
    }
]
```

Instalar:

```bash
composer require kicol/fullflow-client:dev-main
```

Publicar config (opcional, para customizar) e migration:

```bash
php artisan vendor:publish --tag=fullflow-config
php artisan vendor:publish --tag=fullflow-migrations
php artisan migrate
```

## Configuração

`.env`:

```dotenv
FULLFLOW_BASE_URL=https://fullflow.app.br/api/v1
FULLFLOW_API_KEY=ff_live_xxxxxxxxxxxxxxxxxxxxxxxxxxxx
FULLFLOW_WEBHOOK_SECRET=whsec_yyyyyyyyyyyyyyyyyyyyyy
FULLFLOW_TIMEOUT=15
FULLFLOW_REPLAY_MINUTES=5
FULLFLOW_IDEMPOTENCY_TTL_HOURS=24
```

## Uso — chamar a API

```php
use Kicol\FullFlow\Facades\FullFlow;
use Kicol\FullFlow\Exceptions\SubscriptionAlreadyExistsException;

try {
    $result = FullFlow::createSubscription([
        'referencia_externa' => "kimobe_sub_{$user->id}",
        'cliente' => [
            'tipo' => 'pj',
            'documento' => preg_replace('/\D/', '', $user->document),
            'nome' => $user->name,
            'email' => $user->email,
            // ... endereço opcional
        ],
        'assinatura' => [
            'periodicidade' => 'mensal',
            'valor' => 299.90,
            'dia_vencimento' => 10,
            'com_trial' => true,
        ],
    ]);

    // $result = ['assinatura_id' => 'uuid', 'status' => 'trial', 'trial_ate' => '...']
    \App\Models\FullFlowSubscription::create([
        'user_id' => $user->id,
        'fullflow_id' => $result['assinatura_id'],
        'reference' => "kimobe_sub_{$user->id}",
        'status' => $result['status'],
        'trial_until' => $result['trial_ate'],
        'amount' => 299.90,
        'billing_cycle' => 'mensal',
    ]);
} catch (SubscriptionAlreadyExistsException) {
    // ref duplicada — usuário já tem assinatura
}
```

Outros métodos:

```php
FullFlow::getSubscription($uuid);
FullFlow::cancelSubscription($uuid, 'Cliente solicitou via chat');
FullFlow::reactivateSubscription($uuid);
FullFlow::recontractSubscription($uuid, 'pro_mensal', 10); // encerrada (v0.12)
FullFlow::listClientSubscriptions('12345678000100');
FullFlow::setPlatform($uuid, 'tray');
```

### Recontratar assinatura encerrada (v0.12)

A referência externa é única por produto: quem teve a assinatura encerrada
(`cancelada`) não assina de novo com `createSubscription` (409
`referencia_externa_duplicada`). Volta pela própria assinatura, com o histórico
de cobranças preservado:

```php
use Kicol\FullFlow\Exceptions\InvalidTransitionException;
use Kicol\FullFlow\Exceptions\RecontractException;

try {
    $r = FullFlow::recontractSubscription($uuid, 'pro_mensal', diaVencimento: 10);
    // $r['status'] = 'trial'; $r['trial_ate'] = fim do teste grátis, ou hoje quando
    // aguarda o primeiro pagamento — nesse caso $r['cobranca'] traz boleto/Pix
    // (nula com o provedor fora: o FullFlow emite na rotina diária).
    // Fica 'ativa' no webhook assinatura.ativada. Plano sem valor já volta 'ativa'.
} catch (InvalidTransitionException) {
    // a assinatura não está encerrada (use reactivateSubscription ou upgrade)
} catch (RecontractException $e) {
    // $e->codigo: plano_invalido | debito_em_aberto ($e->detalhes['cobrancas_em_aberto'])
    //             | teste_indisponivel | recontratacao_em_andamento
    //             | cobranca_requer_ajuste ($e->detalhes['itens_ativos'])
    // $e->podeTentarDeNovo(): recontratacao_em_andamento
}
```

O teste grátis vem do plano, e só para assinatura que nunca usou um;
`comTrial: false` recusa mesmo assim. O FullFlow avisa pelo webhook
`assinatura.trial_iniciado` (`dados.previous_status = cancelada`,
`dados.trial_ate`), que o receptor já traduz em `SubscriptionTrialStarted`.

### Cartão de crédito (v0.10)

O FullFlow devolve um **segredo de sessão**, não uma URL: o SaaS monta o
formulário do provedor num modal (Stripe Embedded Checkout com a
`chave_publicavel`) e o lojista não sai do sistema. Nenhum dado de cartão passa
pelo SaaS. O resultado do pagamento chega pelos webhooks de assinatura.

```php
use Kicol\FullFlow\Exceptions\CardException;
use Kicol\FullFlow\Exceptions\CardUnavailableException;
use Kicol\FullFlow\Exceptions\LastCardException;

$aceite = ['versao' => 'v1', 'ip' => $ipDoLojista, 'user_agent' => $request->userAgent()];

try {
    // Pagar a cobrança em aberto com cartão (o cartão fica salvo: débito automático)
    $r = FullFlow::openCardCheckout($uuid, $aceite, route('assinatura', ['pagamento' => 1]));
    // $r['checkout']['client_secret'], $r['checkout']['chave_publicavel'], $r['cartao_salvo']
} catch (CardUnavailableException) {
    // sem provedor de cartão no momento — manter boleto/Pix
} catch (CardException $e) {
    // $e->codigo: sem_cobranca_em_aberto | cobranca_nao_elegivel | assinatura_sem_plano_de_cobranca
}

FullFlow::listCards($uuid);                       // ['cartoes' => [...]] — o padrão primeiro
FullFlow::openCardSetup($uuid, $aceite, $url);    // cadastrar sem cobrança (mesmo checkout)
FullFlow::setDefaultCard($uuid, $cartaoId);

try {
    FullFlow::removeCard($uuid, $cartaoId);
} catch (LastCardException) {
    // último cartão de quem está em débito automático: perguntar e repetir com confirm
    FullFlow::removeCard($uuid, $cartaoId, confirm: true);
}

// Pacote adicional no cartão salvo: sai pago na hora (sem `checkout` na resposta);
// sem cartão salvo vem `checkout` para o formulário.
FullFlow::purchaseAddon($ref, 'pacote_5k', 1, 'card');
FullFlow::purchaseAddon($ref, 'pacote_5k', 1, 'card', guardarCartao: true, consentimento: $aceite);
```

O aceite é obrigatório sempre que o cartão pode ficar guardado. `ip` e
`user_agent` são do **lojista** (o servidor do SaaS é quem chama o FullFlow, e
registrar o endereço dele daria uma falsa prova). O texto do aviso é do SaaS;
`versao` identifica qual texto foi mostrado.

### Verificação do WhatsApp do responsável (v0.11)

Todo cliente de SaaS da Kicol tem um responsável com WhatsApp verificado. O
FullFlow envia o código de 6 dígitos, guarda só o hash e confere; **o código
nunca chega ao SaaS**, que só mostra o campo e repassa o que foi digitado.

```php
use Kicol\FullFlow\Exceptions\WhatsappVerificationException;

try {
    $v = FullFlow::requestWhatsappVerification([
        'cliente_documento' => $customer->cnpj,     // CPF/CNPJ do cliente no FullFlow
        'numero' => $customer->phone,               // sem código de país = Brasil
        'nome_responsavel' => $customer->name,
    ]);
    // guardar $v['id'] na sessão; mostrar o campo; habilitar "reenviar" após $v['reenvio_apos'] s
} catch (WhatsappVerificationException $e) {
    // $e->codigo: cliente_nao_encontrado | reenvio_aguarde ($e->reenvioApos) | limite_envios_numero
    //             | limite_diario_produto | erro_envio | canal_indisponivel (oferecer "confirmar depois")
}

try {
    FullFlow::confirmWhatsappVerification($idNaSessao, $codigoDigitado);   // ['verificado' => true, 'numero' => ...]
} catch (WhatsappVerificationException $e) {
    if ($e->podeTentarDeNovo()) {   // codigo_invalido: "$e->tentativasRestantes tentativa(s)"
    } elseif ($e->precisaDeCodigoNovo()) {   // expirada / esgotada / não encontrada
    }
}
```

Regras do FullFlow: validade de 5 minutos, 5 tentativas por código, reenvio ao
mesmo número após 60 s, 3 envios por número por hora e um teto diário por
produto. Um pedido novo substitui o código anterior ao mesmo número — em
timeout, esperar `reenvio_apos` e pedir de novo.

## Receber webhooks

Em `routes/api.php` ou `routes/web.php`:

```php
use Kicol\FullFlow\Http\Controllers\FullFlowWebhookController;

Route::post('/webhooks/fullflow', FullFlowWebhookController::class);
```

(Sem CSRF; sem autenticação — validação é por HMAC.)

O controller automaticamente:
1. Valida assinatura HMAC (header `X-Fullflow-Signature`)
2. Valida replay (header `X-Fullflow-Timestamp`, tolerância 5 min)
3. Dedupe por `evento_id` (cache 24h)
4. Dispatcha evento Laravel correspondente

## Reagir a eventos

Crie listeners para os eventos relevantes:

```php
// app/Listeners/HandleFullFlowActivation.php
use Kicol\FullFlow\Events\SubscriptionActivated;

class HandleFullFlowActivation
{
    public function handle(SubscriptionActivated $event): void
    {
        $sub = \App\Models\FullFlowSubscription::where('fullflow_id', $event->subscriptionId())->first();
        $sub?->update([
            'status' => 'ativa',
            'current_period_start' => $event->data()['inicio_periodo'] ?? null,
            'current_period_end' => $event->data()['fim_periodo'] ?? null,
        ]);
    }
}
```

Registre em `EventServiceProvider`:

```php
protected $listen = [
    \Kicol\FullFlow\Events\SubscriptionActivated::class => [
        \App\Listeners\HandleFullFlowActivation::class,
    ],
    \Kicol\FullFlow\Events\SubscriptionSuspended::class => [
        \App\Listeners\HandleFullFlowSuspension::class,
    ],
    // ...
];
```

Eventos disponíveis:
- `SubscriptionTrialStarted`
- `SubscriptionActivated`
- `SubscriptionPaymentReceived`
- `SubscriptionPastDue`
- `SubscriptionSuspended`
- `SubscriptionReactivated`
- `SubscriptionCancellationScheduled`
- `SubscriptionEnded`

Cada um expõe `eventId()`, `subscriptionId()`, `externalReference()`, `timestamp()`, `data()`.

Eventos disponíveis (`Kicol\FullFlow\Events\*`): `SubscriptionTrialStarted`,
`SubscriptionActivated`, `SubscriptionPastDue`, `SubscriptionSuspended`,
`SubscriptionReactivated`, `SubscriptionCancellationScheduled`,
`SubscriptionEnded`, `SubscriptionPaymentReceived`, `SubscriptionTrialExtended`
(v0.10), `AddonConfirmed`, `AddonRefunded` (v0.10), `FullFlowPlanUpdated` e
`WhatsappConfirmationReceived` (v0.13). Do adicional recorrente (v0.14):
`SubscriptionAddonContracted`, `SubscriptionAddonCancellationScheduled`,
`SubscriptionAddonCancellationUndone`, `SubscriptionAddonUpdated` e
`SubscriptionAddonEnded`.

### Adicional recorrente de cota (v0.14)

Cota que o assinante mantém enquanto paga, cobrada junto com a mensalidade.

```php
// Pacotes recorrentes do plano (amount = preço de uma unidade por ciclo).
$pacotes = FullFlow::listAddons('pro_mensal', 'recorrente')['addons'];

// Contratar: cobra o proporcional até a renovação.
try {
    $r = FullFlow::subscribeAddon($uuid, 'leitores_1000', 2);            // Pix
    $pix = $r['cobranca']['pix'] ?? null;                                // null: nada a pagar, já ativo
} catch (SubscriptionAddonException $e) {
    if ($e->temPedidoPendente()) {
        $pix = $e->detalhes['cobranca']['pix'] ?? null;                  // pedido anterior em aberto
    }
    // $e->codigo: assinatura_em_teste, preco_nao_definido, modulo_fora_do_plano...
}

FullFlow::listSubscriptionAddons($uuid);                 // adicionais, cotas, valor_adicionais
FullFlow::cancelSubscriptionAddon($uuid, 'leitores_1000');   // vale até o fim do período pago
FullFlow::keepSubscriptionAddon($uuid, 'leitores_1000');     // desfaz o cancelamento
```

A cota só vale depois do pagamento. Libere pelo evento, e sempre substituindo
o que está guardado pela lista que chega:

```php
public function handle(SubscriptionAddonContracted $e): void
{
    $conta = Conta::where('fullflow_ref', $e->externalReference())->firstOrFail();
    $conta->update(['limite_leitores' => $e->cotaDoModulo('leitores')]);
}
```

`cotaDoModulo()` devolve o total (plano + adicionais) ou `null` quando o plano
não limita o módulo. Os cinco eventos trazem a mesma lista: o mesmo listener,
registrado em cada um dos cinco, mantém o limite local certo.

### Confirmação de cadastro pelo WhatsApp (v0.13)

`WhatsappConfirmationReceived` (`whatsapp.confirmacao_recebida`) chega quando o
consumidor manda a mensagem com o código ao número da Kicol. O evento não é de
uma assinatura (`subscriptionId()` e `externalReference()` vêm vazios) e expõe:

- `codigo()`: `KC-XXXX-XXXX`, em maiúsculas;
- `telefone()`: só dígitos, com o código do país, como a Meta informa. Celular
  do Brasil pode vir sem o nono dígito;
- `mensagemId()`: identificador da mensagem na Meta;
- `recebidaEm()`: ISO 8601.

O FullFlow não sabe se o código é válido: validade, uso único e loja são do
SaaS. O payload traz dado pessoal e não deve ir ao log.

## Bloquear acesso por status

No model User:

```php
use Kicol\FullFlow\Models\Concerns\HasFullFlowSubscription;

class User extends Authenticatable
{
    use HasFullFlowSubscription;
}
```

Em rotas:

```php
Route::middleware(['auth', 'fullflow.subscription.active'])->group(function () {
    // rotas que exigem assinatura em status liberador
});
```

Status que liberam (configurável em `config/fullflow.php`):
`trial`, `ativa`, `past_due`, `cancelamento_agendado`.

Resposta padrão:
- `expectsJson()` → `402 {error: subscription_blocked, status: ...}`
- Senão → `redirect()->route('subscription.blocked')`

## Reconciliação periódica

O comando `fullflow:reconcile` itera assinaturas locais não-canceladas e sincroniza status com o FullFlow. Útil contra perda de webhook.

```bash
php artisan fullflow:reconcile
php artisan fullflow:reconcile --limit=50
```

Agende em `app/Console/Kernel.php`:

```php
$schedule->command('fullflow:reconcile')->everySixHours();
```

Comportamento:
- Assinaturas marcadas como `cancelada` localmente são puladas
- Sincroniza status, teste, período, valor e — desde a v0.10 — `plan_code` e
  `billing_cycle` (a troca de plano feita no FullFlow não tem webhook próprio)
- Drift detectado é loggado como `warning` em `laravel.log`
- 404 do FullFlow → log + skip
- Erros de rede → log + segue

## Exceções

Todas estendem `Kicol\FullFlow\Exceptions\FullFlowException`:

- `ApiKeyException` (401)
- `SubscriptionNotFoundException` (404)
- `SubscriptionAlreadyExistsException` (409, ref duplicada)
- `InvalidTransitionException` (409, transição inválida — ex: cancelar assinatura já cancelada)
- `InvalidPayloadException` (400) — possui `$errors` com detalhes campo→erro
- `CardException` (409/404 do módulo de cartão) — possui `$codigo`
- `LastCardException` (409 `ultimo_cartao`) — repetir `removeCard` com `confirm: true`
- `CardUnavailableException` (503 `cartao_indisponivel`)
- `WhatsappVerificationException` (404/409/429/502/503 da verificação de WhatsApp) — possui `$codigo`, `$tentativasRestantes`, `$reenvioApos`
- `RecontractException` (400/409 da recontratação) — possui `$codigo`, `$detalhes` e `podeTentarDeNovo()`
- `FullFlowException` (genérica)

## Schema local sugerido

A migration publicável cria `fullflow_subscriptions`:

| coluna | tipo |
|---|---|
| user_id | FK users |
| fullflow_id | UUID único |
| reference | string único |
| plan_code | string nullable |
| status | string |
| trial_until | date nullable |
| current_period_start | date nullable |
| current_period_end | date nullable |
| amount | decimal(12,2) |
| billing_cycle | string |
| last_synced_at | timestamp nullable |

Customize o nome da tabela com `FULLFLOW_SUBSCRIPTIONS_TABLE` no `.env`.

## Testes do package

```bash
cd fullflow-client
composer install
vendor/bin/phpunit
```

## Suporte

- E-mail: dev@kicol.com.br
- Issues: GitHub `kicol/fullflow-client`

## Licença

Proprietary — Kicol Tecnologia LTDA.
