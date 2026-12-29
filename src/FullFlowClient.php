<?php

namespace Kicol\FullFlow;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Kicol\FullFlow\Exceptions\ApiKeyException;
use Kicol\FullFlow\Exceptions\CardException;
use Kicol\FullFlow\Exceptions\CardUnavailableException;
use Kicol\FullFlow\Exceptions\FullFlowException;
use Kicol\FullFlow\Exceptions\InvalidPayloadException;
use Kicol\FullFlow\Exceptions\InvalidTransitionException;
use Kicol\FullFlow\Exceptions\LastCardException;
use Kicol\FullFlow\Exceptions\RecontractException;
use Kicol\FullFlow\Exceptions\SubscriptionAddonException;
use Kicol\FullFlow\Exceptions\SubscriptionAlreadyExistsException;
use Kicol\FullFlow\Exceptions\SubscriptionNotFoundException;
use Kicol\FullFlow\Exceptions\WhatsappVerificationException;

class FullFlowClient
{
    /** Códigos 409 do módulo de cartão (v0.10) que viram CardException. */
    private const CARD_CODES = [
        'assinatura_sem_plano_de_cobranca',
        'sem_cobranca_em_aberto',
        'cobranca_nao_elegivel',
        'assinatura_sem_cliente',
    ];

    /** Códigos do adicional recorrente (v0.14) que viram SubscriptionAddonException. */
    private const SUBSCRIPTION_ADDON_CODES = [
        'item_ja_comprado',
        'addon_nao_encontrado',
        'addon_nao_recorrente',
        'assinatura_em_teste',
        'assinatura_inativa',
        'preco_nao_definido',
        'modulo_fora_do_plano',
        'cancelamento_agendado',
        'limite_de_unidades',
        'cobranca_indisponivel',
        'contratacao_pendente',
        'adicional_nao_contratado',
        'quantidade_invalida',
        'renovacao_ja_emitida',
        'pagamento_em_andamento',
        'renovacao_em_aberto',
        'valor_mudou',
        'url_retorno_obrigatoria',
        'erro_pagamento',
    ];

    /** Códigos da recontratação (v0.12) que viram RecontractException. */
    private const RECONTRACT_CODES = [
        'plano_invalido',
        'debito_em_aberto',
        'teste_indisponivel',
        'recontratacao_em_andamento',
        'cobranca_requer_ajuste',
    ];

    /** Códigos da verificação de WhatsApp (v0.11) que viram WhatsappVerificationException. */
    private const WHATSAPP_VERIFICATION_CODES = [
        'cliente_nao_encontrado',
        'verificacao_nao_encontrada',
        'codigo_invalido',
        'verificacao_expirada',
        'verificacao_esgotada',
        'verificacao_concluida',
        'reenvio_aguarde',
        'limite_envios_numero',
        'limite_diario_produto',
        'erro_envio',
        'canal_indisponivel',
    ];

    public function __construct(
        public readonly string $baseUrl,
        protected readonly string $apiKey,
        protected readonly int $timeout = 15,
    ) {}

    /**
     * Cria nova assinatura.
     *
     * @param array $data Payload conforme guia (referencia_externa, cliente, assinatura, fiscal)
     * @return array {assinatura_id, status, trial_ate, primeira_cobranca_em}
     */
    public function createSubscription(array $data): array
    {
        return $this->call('post', '/assinaturas', $data);
    }

    public function getSubscription(string $uuid): array
    {
        return $this->call('get', "/assinaturas/{$this->seg($uuid)}");
    }

    /**
     * Busca assinatura pela referência externa (do produto autenticado).
     * Lança SubscriptionNotFoundException se não existir.
     *
     * O endpoint responde no formato do SubscriptionResource ('id'), mas o
     * create responde 'assinatura_id' — o onboarding reaproveita
     * 'assinatura_id' após um 409, então normalizamos aqui para o consumidor
     * ler o MESMO nome nos dois caminhos.
     *
     * @param string $reference Ex: 'kicol_customer_13' ou 'kicol_store_5'
     */
    public function getSubscriptionByReference(string $reference): array
    {
        $data = $this->call('get', '/assinaturas', ['referencia_externa' => $reference]);

        if (! isset($data['assinatura_id']) && isset($data['id'])) {
            $data['assinatura_id'] = $data['id'];
        }

        return $data;
    }

    public function cancelSubscription(string $uuid, ?string $motivo = null): array
    {
        return $this->call('post', "/assinaturas/{$this->seg($uuid)}/cancelar", array_filter([
            'motivo' => $motivo,
        ]));
    }

    public function reactivateSubscription(string $uuid, ?string $motivo = null): array
    {
        return $this->call('post', "/assinaturas/{$this->seg($uuid)}/reativar", array_filter([
            'motivo' => $motivo,
        ]));
    }

    /**
     * Recontrata a assinatura ENCERRADA (status `cancelada`) na própria
     * assinatura (v0.12, #3839): mesma referência externa e histórico de
     * cobranças preservado, com o plano escolhido e ciclo novo a partir de hoje.
     *
     * O ciclo novo começa em `trial`: com teste grátis, se o plano oferece e a
     * assinatura nunca usou um; sem teste, `trial_ate` é hoje e a cobrança de
     * ativação vem em `cobranca` — a assinatura passa a `ativa` quando ela é
     * paga (webhook `assinatura.ativada`). Plano sem valor já volta `ativa`.
     * Com o provedor de pagamento fora, `cobranca` vem nula e o FullFlow a
     * emite na rotina diária, como na criação.
     * O FullFlow avisa pelo webhook `assinatura.trial_iniciado`, com
     * `dados.previous_status = cancelada` e `dados.trial_ate`.
     *
     * Erros: InvalidTransitionException (assinatura não encerrada),
     * RecontractException (ver códigos lá), InvalidPayloadException (400),
     * SubscriptionNotFoundException (404, inclusive assinatura de outro produto).
     *
     * @param bool|null $comTrial false recusa o teste mesmo se disponível; null deixa o FullFlow decidir.
     * @return array {assinatura_id, status, plan_code, valor, periodicidade, dia_vencimento, trial_ate, primeira_cobranca_em, cobranca}
     */
    public function recontractSubscription(
        string $uuid,
        string $planCode,
        int $diaVencimento,
        ?bool $comTrial = null,
        ?string $motivo = null,
    ): array {
        $response = $this->http()->post("/assinaturas/{$this->seg($uuid)}/recontratar", array_filter([
            'plan_code' => $planCode,
            'dia_vencimento' => $diaVencimento,
            'com_trial' => $comTrial,
            'motivo' => $motivo,
        ], fn ($v) => $v !== null));

        // Códigos próprios da recontratação, tratados só aqui, para não mudar o
        // tratamento de erro das outras chamadas.
        $body = $response->successful() ? [] : ($response->json() ?: []);
        $codigo = $body['codigo'] ?? null;

        if (in_array($codigo, self::RECONTRACT_CODES, true)) {
            throw new RecontractException(
                (string) ($body['mensagem'] ?? $response->body()),
                $codigo,
                array_diff_key($body, array_flip(['codigo', 'mensagem'])),
            );
        }

        return $this->handle($response);
    }

    /**
     * Upgrade — vigora imediato, gera cobrança avulsa proporcional.
     */
    public function upgradeSubscription(string $uuid, string $planCode, ?string $motivo = null): array
    {
        return $this->call('post', "/assinaturas/{$this->seg($uuid)}/upgrade", array_filter([
            'plan_code' => $planCode,
            'motivo' => $motivo,
        ]));
    }

    /**
     * Downgrade — vigora no próximo ciclo (Trial troca imediato), gera credit.
     */
    public function downgradeSubscription(string $uuid, string $planCode, ?string $motivo = null): array
    {
        return $this->call('post', "/assinaturas/{$this->seg($uuid)}/downgrade", array_filter([
            'plan_code' => $planCode,
            'motivo' => $motivo,
        ]));
    }

    /**
     * Informa (ou limpa, com null) a plataforma da loja da assinatura
     * (ex.: 'tray', 'nuvemshop'). Serve à segmentação no FullFlow.
     */
    public function setPlatform(string $uuid, ?string $plataforma): array
    {
        return $this->call('post', "/assinaturas/{$this->seg($uuid)}/plataforma", ['plataforma' => $plataforma]);
    }

    // ------------------------------------------------------------------
    // Cartão de crédito (v0.10)
    // ------------------------------------------------------------------

    /**
     * Abre o formulário de cartão para a cobrança em aberto da assinatura.
     *
     * Devolve um segredo de sessão, não uma URL: o SaaS monta o formulário
     * do provedor num modal e o lojista não sai do sistema. O resultado do
     * pagamento chega pelos webhooks de assinatura, nunca por esta resposta.
     * O cartão fica guardado para as próximas cobranças (débito automático) —
     * por isso o aceite é obrigatório: `['versao' => 'v1', 'ip' => ..., 'user_agent' => ...]`,
     * com o IP e o navegador do LOJISTA (não do servidor do SaaS).
     *
     * @return array {cobranca_id, valor, vencimento, checkout{client_secret, chave_publicavel}, cartao_salvo{descricao, validade}|null}
     *
     * @throws CardException             409 (sem cobrança em aberto, fora do motor, cobrança não elegível)
     * @throws CardUnavailableException  503 (sem provedor de cartão)
     */
    public function openCardCheckout(string $uuid, array $consentimento, ?string $urlRetorno = null): array
    {
        return $this->call('post', "/assinaturas/{$this->seg($uuid)}/checkout-cartao", array_filter([
            'consentimento' => $consentimento,
            'url_retorno' => $urlRetorno,
        ], fn ($v) => $v !== null));
    }

    /**
     * Cartões salvos do cliente da assinatura, o padrão primeiro.
     *
     * @return array {cartoes: [{id, descricao, bandeira, final, validade, vencido, padrao, ultimo_uso}]}
     */
    public function listCards(string $uuid): array
    {
        return $this->call('get', "/assinaturas/{$this->seg($uuid)}/cartoes");
    }

    /**
     * Cadastra um cartão SEM cobrança (validação sem débito no provedor).
     * Devolve `checkout{client_secret, chave_publicavel}` para o formulário;
     * o cartão chega depois, pelo aviso do provedor — a tela consulta
     * listCards() de novo.
     *
     * @throws CardException | CardUnavailableException
     */
    public function openCardSetup(string $uuid, array $consentimento, ?string $urlRetorno = null): array
    {
        return $this->call('post', "/assinaturas/{$this->seg($uuid)}/cartoes", array_filter([
            'consentimento' => $consentimento,
            'url_retorno' => $urlRetorno,
        ], fn ($v) => $v !== null));
    }

    /** Torna o cartão o padrão das próximas cobranças. @return array {cartao} */
    public function setDefaultCard(string $uuid, string|int $cardId): array
    {
        return $this->call('post', "/assinaturas/{$this->seg($uuid)}/cartoes/{$this->seg($cardId)}/padrao");
    }

    /**
     * Remove um cartão. O último cartão de quem está em débito automático é
     * recusado com LastCardException; repetir com `$confirm = true` remove e
     * as cobranças voltam a sair por boleto/Pix.
     *
     * @return array {removido: true}
     *
     * @throws LastCardException | CardException
     */
    public function removeCard(string $uuid, string|int $cardId, bool $confirm = false): array
    {
        return $this->call('delete', "/assinaturas/{$this->seg($uuid)}/cartoes/{$this->seg($cardId)}", $confirm ? ['confirmar' => true] : []);
    }

    /**
     * Lista cobranças de uma assinatura.
     *
     * @param string $status 'em_aberto' (default), 'pagas' ou 'todas'
     */
    public function listCharges(string $uuid, string $status = 'em_aberto'): array
    {
        return $this->call('get', "/assinaturas/{$this->seg($uuid)}/cobrancas", ['status' => $status]);
    }

    /**
     * Lista cobranças de todas as assinaturas de um cliente (no produto autenticado).
     */
    public function listClientCharges(string $documento, string $status = 'em_aberto'): array
    {
        $documento = preg_replace('/\D/', '', $documento);
        return $this->call('get', "/clientes/{$this->seg($documento)}/cobrancas", ['status' => $status]);
    }

    /**
     * Lista assinaturas de um cliente (apenas do produto autenticado).
     */
    public function listClientSubscriptions(string $documento): array
    {
        $documento = preg_replace('/\D/', '', $documento);
        return $this->call('get', "/clientes/{$this->seg($documento)}/assinaturas");
    }

    /**
     * Declara/atualiza módulos do produto no FullFlow (idempotente).
     *
     * @param array $modules Lista de [slug, label, tipo, descricao?, visivel_ao_cliente?]
     * @return array {criados[], atualizados[], arquivados[], total}
     */
    public function syncModules(array $modules): array
    {
        return $this->call('post', '/modulos/sync', ['modulos' => $modules]);
    }

    /**
     * Push do catálogo declarativo completo no contrato 3.3 (EN):
     * {modules[], features[], module_features[]}. Usado pelo catalog-sync
     * v0.8 quando o catálogo vive nas tabelas locais (CL-8).
     *
     * @return array {criados[], atualizados[], arquivados[], total}
     */
    public function syncCatalog(array $catalog): array
    {
        return $this->call('post', '/modulos/sync', $catalog);
    }

    /**
     * Lista planos visíveis ao cliente do produto autenticado.
     * Retorna o array bruto da API; use FullFlow::pullCatalog() para também
     * persistir nas tabelas locais.
     */
    public function listPlans(): array
    {
        return $this->call('get', '/planos');
    }

    /**
     * Lista pacotes excedentes (add-ons) disponíveis para um plano.
     *
     * @param string|null $tipo 'avulso', 'recorrente' ou 'todos' (v0.14). Sem o
     *        parâmetro o FullFlow devolve só os avulsos, como sempre devolveu.
     *        Cada pacote traz `tipo`; o recorrente traz também `periodicidade`,
     *        e o `amount` dele é o preço de uma unidade por ciclo do plano.
     */
    public function listAddons(string $planCode, ?string $tipo = null, ?string $preco = null): array
    {
        $query = ['plan_code' => $planCode];
        if ($tipo !== null) {
            $query['tipo'] = $tipo;
        }
        // v0.14 (#4184): 'fixo' (padrão do FullFlow), 'variavel' ou 'todos'.
        if ($preco !== null) {
            $query['preco'] = $preco;
        }

        return $this->call('get', '/addons', $query);
    }

    /**
     * Adicionais recorrentes da assinatura e cota por módulo (v0.14, #4178).
     *
     * @return array {adicionais: array, cotas: array, valor_adicionais: float}
     */
    public function listSubscriptionAddons(string $uuid): array
    {
        return $this->callAdicional('get', "/assinaturas/{$this->seg($uuid)}/adicionais");
    }

    /**
     * Contrata unidades de um adicional recorrente (v0.14, #4178). O FullFlow
     * cobra o proporcional até a renovação; a cota só vale depois do pagamento,
     * avisado pelo webhook `adicional.contratado`. Da renovação seguinte em
     * diante o adicional é cobrado junto com a mensalidade.
     *
     * @param string $paymentMethod 'pix' (default) ou 'card'
     * @param string|null $urlRetorno obrigatório no cartão sem cartão salvo
     * @return array {adicional, cobranca?: {id, valor, status, pix?: {qrcode_image, payload, expires_at}, checkout?}}
     *         `cobranca` vem null quando não há proporcional a pagar.
     *
     * @throws SubscriptionAddonException recusa de regra (ver os códigos na classe)
     */
    public function subscribeAddon(
        string $uuid,
        string $addonCode,
        int $quantity = 1,
        string $paymentMethod = 'pix',
        ?string $urlRetorno = null,
        ?float $valorEsperado = null,
    ): array {
        $data = [
            'addon_code' => $addonCode,
            'quantity' => $quantity,
            'payment_method' => $paymentMethod,
        ];
        if ($urlRetorno !== null) {
            $data['url_retorno'] = $urlRetorno;
        }
        // O valor que o assinante confirmou na tela (de quoteSubscriptionAddon):
        // se o calculado for maior, o FullFlow recusa com `valor_mudou`.
        if ($valorEsperado !== null) {
            $data['valor_esperado'] = $valorEsperado;
        }

        return $this->callAdicional('post', "/assinaturas/{$this->seg($uuid)}/adicionais", $data);
    }

    /**
     * Quanto a contratação cobraria agora, sem criar pedido nem cobrar
     * (v0.14): para mostrar o valor antes de debitar o cartão salvo.
     *
     * @return array {addon_code, unidades, valor, valor_unitario_por_ciclo, valor_por_ciclo, dias_restantes, dias_do_periodo, proxima_renovacao}
     *
     * @throws SubscriptionAddonException as mesmas recusas de subscribeAddon
     */
    public function quoteSubscriptionAddon(string $uuid, string $addonCode, int $quantity = 1): array
    {
        return $this->callAdicional('post', "/assinaturas/{$this->seg($uuid)}/adicionais", [
            'addon_code' => $addonCode,
            'quantity' => $quantity,
            'simular' => true,
        ])['cotacao'] ?? [];
    }

    /**
     * Cancela um adicional recorrente (v0.14): vale até o fim do período já
     * pago (`adicional.valido_ate`) e não entra na renovação seguinte.
     *
     * @param int|null $quantity unidades a cancelar; null cancela todas
     * @return array {adicional: ?array, cotas: array} `adicional` vem null quando
     *         só havia um pedido aguardando pagamento, que é desfeito na hora.
     */
    public function cancelSubscriptionAddon(string $uuid, string $addonCode, ?int $quantity = null): array
    {
        return $this->callAdicional(
            'post',
            "/assinaturas/{$this->seg($uuid)}/adicionais/{$this->seg($addonCode)}/cancelar",
            $quantity !== null ? ['quantity' => $quantity] : [],
        );
    }

    /**
     * Desfaz o cancelamento agendado de um adicional recorrente (v0.14).
     *
     * @return array {adicional: array, cotas: array}
     */
    public function keepSubscriptionAddon(string $uuid, string $addonCode): array
    {
        return $this->callAdicional('post', "/assinaturas/{$this->seg($uuid)}/adicionais/{$this->seg($addonCode)}/manter");
    }

    /**
     * Inicia compra de add-on.
     *
     * @param string $paymentMethod 'pix' (default) ou 'card'. Com cartão salvo, a
     *        compra sai debitada na hora e a resposta vem SEM `checkout`; sem
     *        cartão salvo, vem `checkout{client_secret, chave_publicavel}` para
     *        o formulário embutido (v0.10).
     * @param bool|null $guardarCartao no cartão novo, guardar para as próximas
     *        compras (opcional; exige `$consentimento` com 'versao').
     * @param array|null $consentimento ['versao' => 'v1', 'ip' => ..., 'user_agent' => ...]
     * @param string|null $urlRetorno para onde o formulário do provedor devolve o
     *        lojista (v0.10.1). Obrigatório na prática para cartão novo: a sessão
     *        embutida exige endereço de retorno, e sem ele o FullFlow responde
     *        502 `erro_pagamento`.
     * @return array {purchase_id, addon_code, quantity, total_amount, credits_total, status, payment_method, pix?, checkout?}
     */
    public function purchaseAddon(
        string $subscriptionCode,
        string $addonCode,
        int $quantity = 1,
        string $paymentMethod = 'pix',
        ?bool $guardarCartao = null,
        ?array $consentimento = null,
        ?string $urlRetorno = null,
    ): array {
        $data = [
            'subscription_code' => $subscriptionCode,
            'addon_code' => $addonCode,
            'quantity' => $quantity,
            'payment_method' => $paymentMethod,
        ];

        if ($guardarCartao !== null) {
            $data['guardar_cartao'] = $guardarCartao;
        }
        if ($consentimento !== null) {
            $data['consentimento'] = $consentimento;
        }
        if ($urlRetorno !== null) {
            $data['url_retorno'] = $urlRetorno;
        }

        return $this->callCompraAvulsa($data);
    }

    /**
     * Compra avulsa de preço fixo (v0.14.1): só a recusa da trava de pedido
     * simultâneo (409 `pagamento_em_andamento`) vira SubscriptionAddonException,
     * para o SaaS mostrar "aguarde" em vez de erro. Os demais códigos seguem
     * com a exceção que a compra avulsa sempre lançou.
     */
    protected function callCompraAvulsa(array $data): array
    {
        $response = $this->http()->post('/addons/comprar', $data);

        if ($response->status() === 409) {
            $body = $response->json() ?: [];

            if (($body['codigo'] ?? null) === 'pagamento_em_andamento') {
                throw new SubscriptionAddonException(
                    $body['mensagem'] ?? $body['message'] ?? $response->body(),
                    'pagamento_em_andamento',
                    array_diff_key($body, ['codigo' => true, 'mensagem' => true]),
                );
            }
        }

        return $this->handle($response);
    }

    /**
     * Preço de venda de um item de pacote de preço variável (v0.14, #4184),
     * sem criar compra. O SaaS informa o custo do item (ex.: a narração de um
     * livro); o FullFlow aplica a margem e o preço mínimo e devolve o valor a
     * mostrar ao assinante. A margem não vem na resposta.
     *
     * @return array {addon_code, referencia_item, custo, valor, preco_minimo_aplicado}
     */
    public function quoteAddonItem(string $subscriptionCode, string $addonCode, float $custo, ?string $referenciaItem = null): array
    {
        $data = [
            'subscription_code' => $subscriptionCode,
            'addon_code' => $addonCode,
            'custo' => $custo,
        ];
        if ($referenciaItem !== null) {
            $data['referencia_item'] = $referenciaItem;
        }

        return $this->call('post', '/addons/cotar', $data);
    }

    /**
     * Compra um item de pacote de preço variável (v0.14, #4184). O FullFlow
     * recalcula o preço a partir do custo e cobra o que ele calculou. Um novo
     * pedido do mesmo `$referenciaItem` desfaz o anterior ainda sem pagamento.
     * A confirmação chega pelo webhook `addon.confirmado`, que traz
     * `referencia_item`: é por ela que o SaaS sabe qual item liberar.
     *
     * @param float|null $valorEsperado o `valor` que quoteAddonItem devolveu e o
     *        assinante confirmou. Se o valor atual for maior, lança
     *        SubscriptionAddonException `valor_mudou`, com `detalhes['cotacao']`.
     * @return array {purchase_id, addon_code, total_amount, referencia_item, status, payment_method, pix?, checkout?}
     *
     * @throws SubscriptionAddonException `valor_mudou`, `pagamento_em_andamento` ou
     *         `item_ja_comprado` (traz `detalhes['purchase_id']`; repita com `$novaCompra`)
     */
    public function purchaseAddonItem(
        string $subscriptionCode,
        string $addonCode,
        float $custo,
        string $referenciaItem,
        string $paymentMethod = 'pix',
        ?float $valorEsperado = null,
        ?string $urlRetorno = null,
        ?bool $guardarCartao = null,
        ?array $consentimento = null,
        bool $novaCompra = false,
    ): array {
        $data = [
            'subscription_code' => $subscriptionCode,
            'addon_code' => $addonCode,
            'quantity' => 1,
            'custo' => $custo,
            'referencia_item' => $referenciaItem,
            'payment_method' => $paymentMethod,
        ];
        if ($valorEsperado !== null) {
            $data['valor_esperado'] = $valorEsperado;
        }
        if ($urlRetorno !== null) {
            $data['url_retorno'] = $urlRetorno;
        }
        if ($guardarCartao !== null) {
            $data['guardar_cartao'] = $guardarCartao;
        }
        if ($consentimento !== null) {
            $data['consentimento'] = $consentimento;
        }
        // Item já pago só se compra de novo com confirmação do assinante;
        // sem isso o FullFlow lança `item_ja_comprado`.
        if ($novaCompra) {
            $data['nova_compra'] = true;
        }

        return $this->callAdicional('post', '/addons/comprar', $data);
    }

    /**
     * Consulta status de uma compra de add-on.
     */
    public function getAddonPurchase(string $purchaseId): array
    {
        return $this->call('get', "/addons/compra/{$this->seg($purchaseId)}");
    }

    /**
     * Sincroniza planos+módulos no banco LOCAL (tabelas fullflow_plans,
     * fullflow_modules, fullflow_plan_modules). Idempotente.
     */
    public function pullCatalog(): array
    {
        $payload = $this->listPlans();
        $planos = $payload['planos'] ?? [];

        $now = now();
        $modulesByCode = [];
        $modulesById = [];

        \Illuminate\Support\Facades\DB::transaction(function () use ($planos, $now, &$modulesByCode, &$modulesById) {
            // 1) Coletar todos os módulos únicos por slug
            $allModules = collect($planos)
                ->flatMap(fn ($p) => $p['modulos'] ?? [])
                ->unique('slug')
                ->values();

            foreach ($allModules as $m) {
                $module = \Kicol\FullFlow\Models\FullFlowModule::updateOrCreate(
                    ['slug' => $m['slug']],
                    [
                        'label' => $m['label'],
                        'description' => $m['description'] ?? null,
                        'type' => $m['tipo'],
                        'visible_to_client' => true,
                        'synced_at' => $now,
                    ]
                );
                $modulesByCode[$m['slug']] = $module->id;
            }

            // 2) Upsert dos planos e sincronizar pivots
            $planosKept = [];
            foreach ($planos as $p) {
                $plan = \Kicol\FullFlow\Models\FullFlowPlan::updateOrCreate(
                    ['code' => $p['code']],
                    [
                        'name' => $p['name'],
                        'description' => $p['description'] ?? null,
                        'billing_cycle' => $p['billing_cycle'],
                        'amount' => $p['amount'],
                        // Preço de tabela (v0.10): o "de" do "de/por" do plano
                        // com desconto (anual). Nulo quando não há desconto.
                        'list_amount' => $p['list_amount'] ?? null,
                        'is_custom_pricing' => $p['is_custom_pricing'] ?? false,
                        'visible_to_client' => $p['visible_to_client'] ?? true,
                        'trial_days' => $p['trial_days'] ?? 0,
                        'sort_order' => $p['sort_order'] ?? 0,
                        'plan_version' => $p['plan_version'] ?? 0,
                        'active' => true,
                        'synced_at' => $now,
                    ]
                );
                $planosKept[] = $plan->code;

                $sync = [];
                foreach ($p['modulos'] ?? [] as $m) {
                    if (! isset($modulesByCode[$m['slug']])) {
                        continue;
                    }
                    $sync[$modulesByCode[$m['slug']]] = ['quota_value' => $m['quota'] ?? null];
                }
                $plan->modules()->sync($sync);

                // Espelho de features (v0.8): o GET retorna superset
                // (key/label/unit/period/quota) — o parser usa SÓ key+quota,
                // mesmo contrato do webhook plan.updated (nota da Etapa 3).
                $this->syncPlanFeaturesMirror($plan, $p['features'] ?? []);
            }

            // 3) Planos que não vieram sumiram do GET (active=true no
            // FullFlow) → marca inativo em vez de deletar (reconcile 4.10):
            // preserva histórico para assinaturas antigas.
            \Kicol\FullFlow\Models\FullFlowPlan::query()
                ->whereNotIn('code', $planosKept)
                ->update(['active' => false, 'synced_at' => $now]);
        });

        return [
            'planos' => count($planos),
            'modulos' => count($modulesByCode),
            'synced_at' => $now->toIso8601String(),
        ];
    }

    /**
     * Sincroniza o espelho fullflow_plan_features (plan_id + feature_id →
     * features.key — DDL do catálogo 3.2) a partir da lista de features do
     * GET/webhook. Ignora campos extras (label/unit/period); key desconhecida
     * no catálogo local é pulada com warning (features é autoridade do dev).
     * No-op quando as tabelas ainda não existem (janela pré-F3).
     */
    protected function syncPlanFeaturesMirror(\Kicol\FullFlow\Models\FullFlowPlan $plan, array $features): void
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('fullflow_plan_features')
            || ! \Illuminate\Support\Facades\Schema::hasTable('features')) {
            return;
        }

        $rows = [];
        foreach ($features as $f) {
            $key = (string) ($f['key'] ?? '');
            if ($key === '') {
                continue;
            }

            $featureId = \Illuminate\Support\Facades\DB::table('features')->where('key', $key)->value('id');
            if ($featureId === null) {
                \Illuminate\Support\Facades\Log::warning('FullFlow pullCatalog: feature_key desconhecida no catálogo local — pivot pulado.', [
                    'plan_code' => $plan->code,
                    'feature_key' => $key,
                ]);

                continue;
            }

            $rows[] = ['plan_id' => $plan->id, 'feature_id' => $featureId, 'quota' => $f['quota'] ?? null];
        }

        \Illuminate\Support\Facades\DB::table('fullflow_plan_features')->where('plan_id', $plan->id)->delete();
        if ($rows !== []) {
            \Illuminate\Support\Facades\DB::table('fullflow_plan_features')->insert($rows);
        }
    }

    // ------------------------------------------------------------------
    // Verificação do WhatsApp do responsável (v0.11)
    // ------------------------------------------------------------------

    /**
     * Pede o envio de um código de 6 dígitos ao WhatsApp do responsável.
     *
     * O código NÃO volta na resposta: só o celular o recebe. O SaaS mostra um
     * campo para digitar e chama confirmWhatsappVerification(). O cliente é
     * localizado pelo documento e precisa ter assinatura neste produto.
     *
     * @param  array{cliente_documento: string, numero: string, nome_responsavel?: string}  $data
     * @return array {id, numero, expira_em, reenvio_apos}
     *
     * @throws WhatsappVerificationException cliente_nao_encontrado, reenvio_aguarde, limite_*, erro_envio, canal_indisponivel
     */
    public function requestWhatsappVerification(array $data): array
    {
        return $this->call('post', '/verificacoes-whatsapp', $data);
    }

    /**
     * Confere o código digitado. No acerto o FullFlow grava o número como
     * WhatsApp verificado do cliente.
     *
     * @return array {verificado: true, numero, verificado_em}
     *
     * @throws WhatsappVerificationException codigo_invalido (com tentativas restantes), verificacao_expirada, verificacao_esgotada, verificacao_concluida, verificacao_nao_encontrada
     */
    public function confirmWhatsappVerification(string $id, string $codigo): array
    {
        return $this->call('post', "/verificacoes-whatsapp/{$this->seg($id)}/confirmar", ['codigo' => $codigo]);
    }

    /**
     * Segmento variável do endereço (v0.14.2, #4195). O valor costuma chegar do
     * navegador do assinante: cru no caminho, um ".." era colapsado pelo cliente
     * HTTP e a chamada ia para outro endereço (".../adicionais/../cancelar"
     * virava ".../cancelar"). Tudo sai codificado; "." e ".." são recusados
     * antes de qualquer chamada.
     */
    protected function seg(string|int $valor): string
    {
        $valor = (string) $valor;

        if ($valor === '.' || $valor === '..') {
            throw new InvalidPayloadException('Identificador inválido no endereço da chamada.', []);
        }

        return rawurlencode($valor);
    }

    protected function http(): PendingRequest
    {
        return Http::withHeaders([
            'X-Api-Key' => $this->apiKey,
            'Accept' => 'application/json',
        ])->timeout($this->timeout)->baseUrl($this->baseUrl);
    }

    protected function call(string $method, string $path, array $data = []): array
    {
        $response = $this->http()->{$method}($path, $data);
        return $this->handle($response);
    }

    /**
     * Chamada dos endpoints de adicional recorrente: os códigos de recusa
     * próprios viram SubscriptionAddonException. Fica restrito a esses
     * endpoints para não mudar a exceção que os outros já lançam.
     */
    protected function callAdicional(string $method, string $path, array $data = []): array
    {
        $response = $this->http()->{$method}($path, $data);

        if (! $response->successful()) {
            $body = $response->json() ?: [];
            $codigo = $body['codigo'] ?? null;

            if (in_array($codigo, self::SUBSCRIPTION_ADDON_CODES, true)) {
                throw new SubscriptionAddonException(
                    $body['mensagem'] ?? $body['message'] ?? $response->body(),
                    $codigo,
                    array_diff_key($body, ['codigo' => true, 'mensagem' => true]),
                );
            }
        }

        return $this->handle($response);
    }

    protected function handle(Response $response): array
    {
        if ($response->successful()) {
            return $response->json() ?: [];
        }

        $body = $response->json() ?: [];
        $codigo = $body['codigo'] ?? null;
        // 'mensagem' = envelope de erro do FullFlow; 'message' = formato padrão
        // do Laravel (422 de FormRequest vem assim).
        $mensagem = $body['mensagem'] ?? $body['message'] ?? $response->body();

        match (true) {
            $response->status() === 401 => throw new ApiKeyException($mensagem),
            // Verificação de WhatsApp (v0.11): códigos próprios em 404/409/429/502/503,
            // antes dos genéricos para 404 não virar "assinatura não encontrada".
            in_array($codigo, self::WHATSAPP_VERIFICATION_CODES, true)
                => throw new WhatsappVerificationException($mensagem, $codigo, $body['tentativas_restantes'] ?? null, $body['reenvio_apos'] ?? null),
            // Cartão que não pertence ao cliente é 404 com código próprio —
            // não é "assinatura não encontrada".
            $response->status() === 404 && $codigo === 'cartao_nao_encontrado'
                => throw new CardException($mensagem, $codigo),
            $response->status() === 404 => throw new SubscriptionNotFoundException($mensagem),
            $response->status() === 409 && $codigo === 'referencia_externa_duplicada'
                => throw new SubscriptionAlreadyExistsException($mensagem),
            $response->status() === 409 && $codigo === 'transicao_invalida'
                => throw new InvalidTransitionException($mensagem),
            $response->status() === 409 && $codigo === 'ultimo_cartao'
                => throw new LastCardException($mensagem, $codigo),
            $response->status() === 409 && in_array($codigo, self::CARD_CODES, true)
                => throw new CardException($mensagem, $codigo),
            $response->status() === 503 && $codigo === 'cartao_indisponivel'
                => throw new CardUnavailableException($mensagem, $codigo),
            $response->status() === 400 => throw new InvalidPayloadException($mensagem, $body['detalhes'] ?? []),
            // 422 = validação Laravel (FormRequest): errors é dict campo→mensagens.
            $response->status() === 422 => throw new InvalidPayloadException($mensagem, $body['errors'] ?? $body['detalhes'] ?? []),
            default => throw new FullFlowException("FullFlow API error ({$response->status()}): {$mensagem}"),
        };
    }
}
