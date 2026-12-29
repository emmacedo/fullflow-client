<?php

namespace Kicol\FullFlow\Tests;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Kicol\FullFlow\Events\SubscriptionAddonCancellationScheduled;
use Kicol\FullFlow\Events\SubscriptionAddonCancellationUndone;
use Kicol\FullFlow\Events\SubscriptionAddonContracted;
use Kicol\FullFlow\Events\SubscriptionAddonEnded;
use Kicol\FullFlow\Events\SubscriptionAddonUpdated;
use Kicol\FullFlow\Exceptions\CardUnavailableException;
use Kicol\FullFlow\Exceptions\FullFlowException;
use Kicol\FullFlow\Exceptions\SubscriptionAddonException;
use Kicol\FullFlow\Exceptions\SubscriptionNotFoundException;
use Kicol\FullFlow\FullFlowClient;
use Kicol\FullFlow\FullFlowServiceProvider;
use Kicol\FullFlow\Http\Controllers\FullFlowWebhookController;
use Kicol\FullFlow\Webhook\IdempotencyChecker;
use Orchestra\Testbench\TestCase;

/**
 * v0.14 — adicional recorrente de cota (#4178). Teste do contrato com o
 * FullFlow: caminho, verbo e corpo de cada chamada; os códigos de recusa numa
 * exceção própria, só nestes endpoints; e os cinco avisos como eventos.
 */
class SubscriptionAddonTest extends TestCase
{
    private const SECRET = 'test-webhook-secret';

    private const ADICIONAL = [
        'addon_code' => 'leitores_1000', 'name' => 'Mais 1.000 leitores', 'module_code' => 'leitores',
        'unidades' => 2, 'unidades_pendentes' => 0, 'unidades_a_cancelar' => 0,
        'cota_por_unidade' => 1000, 'cota_total' => 2000,
        'valor_unitario' => 39.9, 'valor_por_ciclo' => 79.8,
        'status' => 'ativo', 'contratado_em' => '2026-12-28T10:00:00-03:00', 'valido_ate' => null,
    ];

    private const COTAS = [['module_code' => 'leitores', 'plano' => 5000, 'adicionais' => 2000, 'total' => 7000]];

    protected function getPackageProviders($app): array
    {
        return [FullFlowServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('fullflow.webhook_secret', self::SECRET);
    }

    private function client(): FullFlowClient
    {
        return new FullFlowClient('https://fullflow.test/api/v1', 'test-key');
    }

    public function test_listagem_de_pacotes_so_manda_tipo_quando_informado(): void
    {
        Http::fake(['*' => Http::response(['addons' => []])]);

        $this->client()->listAddons('pro_mensal');
        $this->client()->listAddons('pro_mensal', 'recorrente');

        $enviadas = Http::recorded()->map(fn ($par) => $par[0]->url())->all();
        $this->assertStringContainsString('/addons?plan_code=pro_mensal', $enviadas[0]);
        $this->assertStringNotContainsString('tipo=', $enviadas[0]);
        $this->assertStringContainsString('tipo=recorrente', $enviadas[1]);
    }

    public function test_contratar_envia_pacote_unidades_e_forma_de_pagamento(): void
    {
        $resposta = ['adicional' => ['status' => 'pendente'] + self::ADICIONAL, 'cobranca' => ['id' => 'c-1', 'valor' => 50.54, 'pix' => ['qrcode_image' => 'img', 'payload' => '0002']]];
        Http::fake(['*' => Http::response($resposta, 201)]);

        $r = $this->client()->subscribeAddon('sub-1', 'leitores_1000', 2);

        $this->assertSame($resposta, $r);
        Http::assertSent(fn (Request $req) => $req->method() === 'POST'
            && str_ends_with($req->url(), '/assinaturas/sub-1/adicionais')
            && $req->hasHeader('X-Api-Key', 'test-key')
            && $req->data() === ['addon_code' => 'leitores_1000', 'quantity' => 2, 'payment_method' => 'pix']);
    }

    public function test_contratar_no_cartao_leva_o_endereco_de_retorno(): void
    {
        Http::fake(['*' => Http::response(['adicional' => self::ADICIONAL, 'cobranca' => null], 201)]);

        $this->client()->subscribeAddon('sub-1', 'leitores_1000', 1, 'card', 'https://saas.test/volta', 25.27);

        Http::assertSent(fn (Request $req) => $req->data() === [
            'addon_code' => 'leitores_1000', 'quantity' => 1, 'payment_method' => 'card', 'url_retorno' => 'https://saas.test/volta', 'valor_esperado' => 25.27,
        ]);
    }

    public function test_listar_cancelar_e_manter_usam_os_caminhos_do_contrato(): void
    {
        Http::fake(['*' => Http::response(['adicionais' => [self::ADICIONAL], 'cotas' => self::COTAS, 'valor_adicionais' => 79.8])]);

        $estado = $this->client()->listSubscriptionAddons('sub-1');
        $this->client()->cancelSubscriptionAddon('sub-1', 'leitores_1000');
        $this->client()->cancelSubscriptionAddon('sub-1', 'leitores_1000', 1);
        $this->client()->keepSubscriptionAddon('sub-1', 'leitores_1000');

        $this->assertSame(7000, $estado['cotas'][0]['total']);
        $chamadas = Http::recorded()->map(fn ($par) => [$par[0]->method(), parse_url($par[0]->url(), PHP_URL_PATH), $par[0]->data()])->all();
        $this->assertSame(['GET', '/api/v1/assinaturas/sub-1/adicionais', []], $chamadas[0]);
        $this->assertSame(['POST', '/api/v1/assinaturas/sub-1/adicionais/leitores_1000/cancelar', []], $chamadas[1]);
        $this->assertSame(['POST', '/api/v1/assinaturas/sub-1/adicionais/leitores_1000/cancelar', ['quantity' => 1]], $chamadas[2]);
        $this->assertSame(['POST', '/api/v1/assinaturas/sub-1/adicionais/leitores_1000/manter', []], $chamadas[3]);
    }

    public function test_cotar_manda_simular_e_devolve_so_a_cotacao(): void
    {
        Http::fake(['*' => Http::response(['cotacao' => ['valor' => 50.54, 'valor_por_ciclo' => 79.8]])]);

        $cotacao = $this->client()->quoteSubscriptionAddon('sub-1', 'leitores_1000', 2);

        $this->assertSame(50.54, $cotacao['valor']);
        Http::assertSent(fn (Request $req) => $req->method() === 'POST'
            && str_ends_with($req->url(), '/assinaturas/sub-1/adicionais')
            && $req->data() === ['addon_code' => 'leitores_1000', 'quantity' => 2, 'simular' => true]);
    }

    /** @return array<string, array{0: int, 1: string}> */
    public static function codigosDoAdicional(): array
    {
        return [
            'pacote inexistente' => [404, 'addon_nao_encontrado'],
            'pacote avulso' => [409, 'addon_nao_recorrente'],
            'em teste' => [409, 'assinatura_em_teste'],
            'inativa' => [409, 'assinatura_inativa'],
            'sem preço' => [409, 'preco_nao_definido'],
            'módulo fora do plano' => [409, 'modulo_fora_do_plano'],
            'cancelamento agendado' => [409, 'cancelamento_agendado'],
            'limite' => [409, 'limite_de_unidades'],
            'cobrança indisponível' => [409, 'cobranca_indisponivel'],
            'não contratado' => [404, 'adicional_nao_contratado'],
            'quantidade' => [409, 'quantidade_invalida'],
            'renovação emitida' => [409, 'renovacao_ja_emitida'],
            'sem retorno' => [422, 'url_retorno_obrigatoria'],
            'renovação em aberto' => [409, 'renovacao_em_aberto'],
            'valor mudou' => [409, 'valor_mudou'],
            'provedor' => [502, 'erro_pagamento'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('codigosDoAdicional')]
    public function test_codigos_do_adicional_viram_subscription_addon_exception(int $http, string $codigo): void
    {
        Http::fake(['*' => Http::response(['codigo' => $codigo, 'mensagem' => "erro {$codigo}"], $http)]);

        try {
            $this->client()->subscribeAddon('sub-1', 'leitores_1000');
            $this->fail("Esperava SubscriptionAddonException para {$codigo}.");
        } catch (SubscriptionAddonException $e) {
            $this->assertSame($codigo, $e->codigo);
            $this->assertSame("erro {$codigo}", $e->getMessage());
            $this->assertInstanceOf(FullFlowException::class, $e);
            $this->assertSame($codigo === 'erro_pagamento', $e->podeTentarDeNovo());
            $this->assertFalse($e->temPedidoPendente());
        }
    }

    public function test_pedido_pendente_traz_o_adicional_e_a_cobranca_em_aberto(): void
    {
        Http::fake(['*' => Http::response([
            'codigo' => 'contratacao_pendente', 'mensagem' => 'Já existe um pedido aguardando pagamento.',
            'adicional' => self::ADICIONAL, 'cobranca' => ['id' => 'c-1', 'valor' => 50.54],
        ], 409)]);

        try {
            $this->client()->subscribeAddon('sub-1', 'leitores_1000', 3);
            $this->fail('Esperava SubscriptionAddonException.');
        } catch (SubscriptionAddonException $e) {
            $this->assertTrue($e->temPedidoPendente());
            $this->assertSame('c-1', $e->detalhes['cobranca']['id']);
            $this->assertSame('leitores_1000', $e->detalhes['adicional']['addon_code']);
            $this->assertArrayNotHasKey('codigo', $e->detalhes);
        }
    }

    public function test_assinatura_inexistente_e_cartao_indisponivel_seguem_as_excecoes_de_sempre(): void
    {
        Http::fake(['*' => Http::sequence()
            ->push(['codigo' => 'assinatura_nao_encontrada', 'mensagem' => 'Assinatura não encontrada.'], 404)
            ->push(['codigo' => 'cartao_indisponivel', 'mensagem' => 'Cartão indisponível.'], 503)]);

        try {
            $this->client()->listSubscriptionAddons('nao-existe');
            $this->fail('Esperava SubscriptionNotFoundException.');
        } catch (SubscriptionNotFoundException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(CardUnavailableException::class);
        $this->client()->subscribeAddon('sub-1', 'leitores_1000', 1, 'card', 'https://saas.test/volta');
    }

    public function test_compra_avulsa_nao_muda_de_excecao_com_os_codigos_em_comum(): void
    {
        Http::fake(['*' => Http::response(['codigo' => 'preco_nao_definido', 'mensagem' => 'Sem preço.'], 409)]);

        try {
            $this->client()->purchaseAddon('sub_x', 'pacote_5k', 1);
            $this->fail('Esperava FullFlowException.');
        } catch (FullFlowException $e) {
            $this->assertNotInstanceOf(SubscriptionAddonException::class, $e);
        }
    }

    public function test_compra_avulsa_com_pedido_em_andamento_lanca_recusa_propria(): void
    {
        Http::fake(['*' => Http::response(['codigo' => 'pagamento_em_andamento', 'mensagem' => 'Já há um pedido em andamento.'], 409)]);

        try {
            $this->client()->purchaseAddon('sub_x', 'pacote_5k', 1);
            $this->fail('Esperava SubscriptionAddonException.');
        } catch (SubscriptionAddonException $e) {
            $this->assertSame('pagamento_em_andamento', $e->codigo);
            $this->assertSame('Já há um pedido em andamento.', $e->getMessage());
            $this->assertInstanceOf(FullFlowException::class, $e);
        }
    }

    /** @return array<string, array{0: string, 1: class-string}> */
    public static function avisosDoAdicional(): array
    {
        return [
            'contratado' => ['adicional.contratado', SubscriptionAddonContracted::class],
            'cancelamento agendado' => ['adicional.cancelamento_agendado', SubscriptionAddonCancellationScheduled::class],
            'cancelamento desfeito' => ['adicional.cancelamento_desfeito', SubscriptionAddonCancellationUndone::class],
            'atualizado' => ['adicional.atualizado', SubscriptionAddonUpdated::class],
            'encerrado' => ['adicional.encerrado', SubscriptionAddonEnded::class],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('avisosDoAdicional')]
    public function test_cada_aviso_do_adicional_chega_como_o_seu_evento(string $evento, string $classe): void
    {
        $this->artisan('migrate')->run();
        IdempotencyChecker::resetTableAvailabilityCache();
        Route::post('/webhooks/fullflow', FullFlowWebhookController::class);
        Event::fake([$classe]);

        $encerrado = $evento === 'adicional.encerrado';
        $body = json_encode([
            'evento_id' => '6f1d2c3b-4178-4e3a-9a1b-'.substr(md5($evento), 0, 12),
            'evento' => $evento,
            'assinatura_id' => 'sub-1',
            'referencia_externa' => 'ebookview_conta_4178',
            'timestamp' => '2026-12-28T10:00:00-03:00',
            'dados' => [
                'addon_code' => 'leitores_1000', 'module_code' => 'leitores',
                'unidades' => $encerrado ? 0 : 2, 'cota_por_unidade' => 1000, 'cota_total' => $encerrado ? 0 : 2000,
                'valor_unitario' => 39.9, 'valido_ate' => '2027-01-14',
                'adicionais' => $encerrado ? [] : [self::ADICIONAL],
                'cotas' => $encerrado ? [['module_code' => 'leitores', 'plano' => 5000, 'adicionais' => 0, 'total' => 5000]] : self::COTAS,
            ] + ($encerrado ? ['motivo' => 'cancelamento'] : []),
        ]);

        $this->call('POST', '/webhooks/fullflow', [], [], [], [
            'HTTP_X-Fullflow-Signature' => hash_hmac('sha256', $body, self::SECRET),
            'CONTENT_TYPE' => 'application/json',
        ], $body)->assertOk();

        Event::assertDispatched($classe, fn ($e) => $e->subscriptionId() === 'sub-1'
            && $e->addonCode() === 'leitores_1000'
            && $e->moduleCode() === 'leitores'
            && $e->unidades() === ($encerrado ? 0 : 2)
            && $e->validoAte() === '2027-01-14'
            && count($e->adicionais()) === ($encerrado ? 0 : 1)
            && $e->cotaDoModulo('leitores') === ($encerrado ? 5000 : 7000)
            && $e->cotaDoModulo('envios') === null
            && (! $encerrado || $e->motivo() === 'cancelamento'));
    }
}
