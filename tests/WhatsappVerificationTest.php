<?php

namespace Kicol\FullFlow\Tests;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Kicol\FullFlow\Exceptions\SubscriptionNotFoundException;
use Kicol\FullFlow\Exceptions\WhatsappVerificationException;
use Kicol\FullFlow\FullFlowClient;
use Orchestra\Testbench\TestCase;

/**
 * v0.11 — verificação do WhatsApp do responsável: o que cada método envia e
 * como as recusas viram uma exceção com o código, as tentativas restantes e
 * o tempo de reenvio, para o SaaS montar a tela sem ler o corpo cru.
 */
class WhatsappVerificationTest extends TestCase
{
    private function client(): FullFlowClient
    {
        return new FullFlowClient('https://fullflow.test/api/v1', 'test-key');
    }

    public function test_request_sends_document_number_and_name_and_returns_the_id(): void
    {
        Http::fake(['*' => Http::response([
            'id' => 'ver-1', 'numero' => '5511999990001', 'expira_em' => '2026-09-29T20:05:00-03:00', 'reenvio_apos' => 60,
        ], 201)]);

        $r = $this->client()->requestWhatsappVerification([
            'cliente_documento' => '12345678000100', 'numero' => '(11) 99999-0001', 'nome_responsavel' => 'Maria',
        ]);

        $this->assertSame('ver-1', $r['id']);
        $this->assertSame(60, $r['reenvio_apos']);
        $this->assertArrayNotHasKey('codigo', $r, 'o código nunca vem na resposta');
        Http::assertSent(fn (Request $req) => $req->method() === 'POST'
            && str_ends_with($req->url(), '/verificacoes-whatsapp')
            && $req->hasHeader('X-Api-Key', 'test-key')
            && $req['cliente_documento'] === '12345678000100'
            && $req['numero'] === '(11) 99999-0001'
            && $req['nome_responsavel'] === 'Maria');
    }

    public function test_confirm_posts_the_code_to_the_verification(): void
    {
        Http::fake(['*' => Http::response(['verificado' => true, 'numero' => '5511999990001', 'verificado_em' => '2026-09-29T20:01:00-03:00'])]);

        $r = $this->client()->confirmWhatsappVerification('ver-1', '483920');

        $this->assertTrue($r['verificado']);
        Http::assertSent(fn (Request $req) => $req->method() === 'POST'
            && str_ends_with($req->url(), '/verificacoes-whatsapp/ver-1/confirmar')
            && $req['codigo'] === '483920');
    }

    public function test_wrong_code_carries_remaining_attempts(): void
    {
        Http::fake(['*' => Http::response(['codigo' => 'codigo_invalido', 'mensagem' => 'Código incorreto.', 'tentativas_restantes' => 3], 409)]);

        try {
            $this->client()->confirmWhatsappVerification('ver-1', '000000');
            $this->fail('deveria lançar');
        } catch (WhatsappVerificationException $e) {
            $this->assertSame('codigo_invalido', $e->codigo);
            $this->assertSame(3, $e->tentativasRestantes);
            $this->assertNull($e->reenvioApos);
            $this->assertTrue($e->podeTentarDeNovo());
            $this->assertFalse($e->precisaDeCodigoNovo());
            $this->assertSame('Código incorreto.', $e->getMessage());
        }
    }

    public function test_resend_too_soon_carries_seconds_to_wait(): void
    {
        Http::fake(['*' => Http::response(['codigo' => 'reenvio_aguarde', 'mensagem' => 'Aguarde.', 'reenvio_apos' => 42], 429)]);

        try {
            $this->client()->requestWhatsappVerification(['cliente_documento' => '1', 'numero' => '2']);
            $this->fail('deveria lançar');
        } catch (WhatsappVerificationException $e) {
            $this->assertSame('reenvio_aguarde', $e->codigo);
            $this->assertSame(42, $e->reenvioApos);
            $this->assertFalse($e->podeTentarDeNovo());
        }
    }

    public static function codesNeedingANewCode(): array
    {
        return [['verificacao_expirada', 409], ['verificacao_esgotada', 409], ['verificacao_nao_encontrada', 404]];
    }

    /** @dataProvider codesNeedingANewCode */
    public function test_expired_exhausted_and_unknown_ask_for_a_new_code(string $codigo, int $status): void
    {
        Http::fake(['*' => Http::response(['codigo' => $codigo, 'mensagem' => 'x'], $status)]);

        try {
            $this->client()->confirmWhatsappVerification('ver-1', '123456');
            $this->fail('deveria lançar');
        } catch (WhatsappVerificationException $e) {
            $this->assertSame($codigo, $e->codigo);
            $this->assertTrue($e->precisaDeCodigoNovo());
        }
    }

    public function test_client_not_found_is_a_verification_error_not_a_subscription_one(): void
    {
        Http::fake(['*' => Http::response(['codigo' => 'cliente_nao_encontrado', 'mensagem' => 'x'], 404)]);

        $this->expectException(WhatsappVerificationException::class);
        $this->client()->requestWhatsappVerification(['cliente_documento' => '1', 'numero' => '2']);
    }

    public static function requestRefusals(): array
    {
        return [['canal_indisponivel', 503], ['erro_envio', 502], ['limite_diario_produto', 429], ['limite_envios_numero', 429]];
    }

    /** @dataProvider requestRefusals */
    public function test_channel_unavailable_send_error_and_limits_are_typed(string $codigo, int $status): void
    {
        Http::fake(['*' => Http::response(['codigo' => $codigo, 'mensagem' => 'x'], $status)]);

        try {
            $this->client()->requestWhatsappVerification(['cliente_documento' => '1', 'numero' => '2']);
            $this->fail("deveria lançar para {$codigo}");
        } catch (WhatsappVerificationException $e) {
            $this->assertSame($codigo, $e->codigo);
        }
    }

    public function test_generic_404_still_maps_to_subscription_not_found(): void
    {
        Http::fake(['*' => Http::response(['codigo' => 'assinatura_nao_encontrada', 'mensagem' => 'x'], 404)]);

        $this->expectException(SubscriptionNotFoundException::class);
        $this->client()->getSubscription('nope');
    }
}
