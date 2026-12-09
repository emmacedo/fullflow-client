<?php

namespace Kicol\FullFlow\Tests;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Kicol\FullFlow\Events\SubscriptionTrialStarted;
use Kicol\FullFlow\Exceptions\FullFlowException;
use Kicol\FullFlow\Exceptions\InvalidPayloadException;
use Kicol\FullFlow\Exceptions\InvalidTransitionException;
use Kicol\FullFlow\Exceptions\RecontractException;
use Kicol\FullFlow\Exceptions\SubscriptionNotFoundException;
use Kicol\FullFlow\FullFlowClient;
use Kicol\FullFlow\FullFlowServiceProvider;
use Kicol\FullFlow\Http\Controllers\FullFlowWebhookController;
use Kicol\FullFlow\Webhook\IdempotencyChecker;
use Orchestra\Testbench\TestCase;

/**
 * v0.12 — recontratação de assinatura encerrada (#3839). Teste do contrato
 * com o FullFlow: caminho, verbo e corpo enviados; resposta documentada no
 * fullflow-openapi.yaml lida como veio; cada código de erro do endpoint numa
 * exceção que o SaaS trata sem ler o corpo cru; e o webhook da recontratação
 * chegando como o evento que o SaaS já escuta.
 */
class RecontractTest extends TestCase
{
    private const SECRET = 'test-webhook-secret';

    /** Resposta 200 do POST /assinaturas/{id}/recontratar, como o FullFlow devolve. */
    private const RESPOSTA = [
        'assinatura_id' => 'sub-1',
        'status' => 'trial',
        'plan_code' => 'pro_mensal',
        'valor' => 29.9,
        'periodicidade' => 'mensal',
        'dia_vencimento' => 15,
        'trial_ate' => '2026-12-09',
        'primeira_cobranca_em' => '2026-12-09',
        'cobranca' => [
            'id' => 'cob-1', 'tipo' => 'ativacao', 'status' => 'pendente', 'valor' => 29.9,
            'vencimento' => '2026-12-09', 'pix' => ['payload' => '00020126pix'],
        ],
    ];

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

    public function test_envia_plano_e_dia_de_vencimento_ao_endpoint_de_recontratacao(): void
    {
        Http::fake(['*' => Http::response(self::RESPOSTA)]);

        $r = $this->client()->recontractSubscription('sub-1', 'pro_mensal', 15);

        $this->assertSame(self::RESPOSTA, $r);
        Http::assertSent(fn (Request $req) => $req->method() === 'POST'
            && str_ends_with($req->url(), '/assinaturas/sub-1/recontratar')
            && $req->hasHeader('X-Api-Key', 'test-key')
            && $req->data() === ['plan_code' => 'pro_mensal', 'dia_vencimento' => 15]);
    }

    public function test_com_trial_false_e_motivo_vao_no_corpo_e_null_fica_de_fora(): void
    {
        Http::fake(['*' => Http::response(self::RESPOSTA)]);

        $this->client()->recontractSubscription('sub-1', 'pro_mensal', 15, comTrial: false, motivo: 'voltou pelo suporte');

        Http::assertSent(fn (Request $req) => $req->data() === [
            'plan_code' => 'pro_mensal', 'dia_vencimento' => 15, 'com_trial' => false, 'motivo' => 'voltou pelo suporte',
        ]);
    }

    /** @return array<string, array{0: int, 1: string, 2: array<string, mixed>}> */
    public static function codigosDaRecontratacao(): array
    {
        return [
            'plano inválido' => [400, 'plano_invalido', []],
            'débito em aberto' => [409, 'debito_em_aberto', ['cobrancas_em_aberto' => 2]],
            'teste indisponível' => [409, 'teste_indisponivel', []],
            'em andamento' => [409, 'recontratacao_em_andamento', []],
            'provedor fora' => [502, 'erro_pagamento', []],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('codigosDaRecontratacao')]
    public function test_codigos_da_recontratacao_viram_recontract_exception(int $http, string $codigo, array $extras): void
    {
        Http::fake(['*' => Http::response(array_merge(['codigo' => $codigo, 'mensagem' => "erro {$codigo}"], $extras), $http)]);

        try {
            $this->client()->recontractSubscription('sub-1', 'pro_mensal', 15);
            $this->fail("Esperava RecontractException para {$codigo}.");
        } catch (RecontractException $e) {
            $this->assertSame($codigo, $e->codigo);
            $this->assertSame("erro {$codigo}", $e->getMessage());
            $this->assertSame($extras, $e->detalhes);
            $this->assertInstanceOf(FullFlowException::class, $e);
            $this->assertSame(in_array($codigo, ['erro_pagamento', 'recontratacao_em_andamento'], true), $e->podeTentarDeNovo());
        }
    }

    public function test_assinatura_que_nao_esta_encerrada_vira_invalid_transition(): void
    {
        Http::fake(['*' => Http::response(['codigo' => 'transicao_invalida', 'mensagem' => 'Só assinatura encerrada pode ser recontratada. Situação atual: ativa.', 'status' => 'ativa'], 409)]);

        $this->expectException(InvalidTransitionException::class);
        $this->client()->recontractSubscription('sub-1', 'pro_mensal', 15);
    }

    public function test_assinatura_de_outro_produto_vira_not_found(): void
    {
        Http::fake(['*' => Http::response(['codigo' => 'assinatura_nao_encontrada', 'mensagem' => 'Assinatura não encontrada ou não pertence a este produto.'], 404)]);

        $this->expectException(SubscriptionNotFoundException::class);
        $this->client()->recontractSubscription('sub-1', 'pro_mensal', 15);
    }

    public function test_payload_invalido_vira_invalid_payload_com_detalhes(): void
    {
        Http::fake(['*' => Http::response(['codigo' => 'payload_invalido', 'mensagem' => 'Payload inválido.', 'detalhes' => ['dia_vencimento' => ['inválido']]], 400)]);

        try {
            $this->client()->recontractSubscription('sub-1', 'pro_mensal', 32);
            $this->fail('Esperava InvalidPayloadException.');
        } catch (InvalidPayloadException $e) {
            $this->assertNotInstanceOf(RecontractException::class, $e);
        }
    }

    public function test_erro_pagamento_das_outras_chamadas_continua_como_antes(): void
    {
        // O código `erro_pagamento` também sai do cartão e do pacote adicional;
        // a exceção nova vale só para a recontratação.
        Http::fake(['*' => Http::response(['codigo' => 'erro_pagamento', 'mensagem' => 'provedor fora'], 502)]);

        try {
            $this->client()->openCardCheckout('sub-1', ['versao' => 'v1'], 'https://saas.test/volta');
            $this->fail('Esperava FullFlowException.');
        } catch (FullFlowException $e) {
            $this->assertNotInstanceOf(RecontractException::class, $e);
            $this->assertSame('FullFlow API error (502): provedor fora', $e->getMessage());
        }
    }

    public function test_webhook_da_recontratacao_chega_como_trial_iniciado(): void
    {
        $this->artisan('migrate')->run();
        IdempotencyChecker::resetTableAvailabilityCache();
        Route::post('/webhooks/fullflow', FullFlowWebhookController::class);
        Event::fake([SubscriptionTrialStarted::class]);

        $payload = [
            'evento_id' => '6f1d2c3b-3839-4e3a-9a1b-000000003839',
            'evento' => 'assinatura.trial_iniciado',
            'assinatura_id' => 'sub-1',
            'referencia_externa' => 'kicol_store_3839',
            'timestamp' => '2026-12-09T10:00:00-03:00',
            'dados' => [
                'status' => 'trial', 'previous_status' => 'cancelada', 'trial_ate' => '2026-12-09',
                'plano' => ['code' => 'pro_mensal', 'name' => 'Pro'], 'valor' => 29.9, 'periodicidade' => 'mensal',
                'inicio_periodo' => null, 'fim_periodo' => null,
                'context' => ['recontratacao' => true, 'com_teste' => false],
            ],
        ];
        $body = json_encode($payload);

        $this->call('POST', '/webhooks/fullflow', [], [], [], [
            'HTTP_X-Fullflow-Signature' => hash_hmac('sha256', $body, self::SECRET),
            'CONTENT_TYPE' => 'application/json',
        ], $body)->assertOk();

        Event::assertDispatched(SubscriptionTrialStarted::class, fn (SubscriptionTrialStarted $e) => $e->subscriptionId() === 'sub-1'
            && $e->data()['trial_ate'] === '2026-12-09'
            && $e->data()['previous_status'] === 'cancelada');
    }
}
