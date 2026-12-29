<?php

namespace Kicol\FullFlow\Tests;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Kicol\FullFlow\Exceptions\InvalidPayloadException;
use Kicol\FullFlow\FullFlowClient;
use Orchestra\Testbench\TestCase;

/**
 * Segmentos variáveis do endereço (v0.14.2, #4195): nada que venha de fora muda
 * o endereço chamado.
 */
class SegmentosDoEnderecoTest extends TestCase
{
    private function client(): FullFlowClient
    {
        return new FullFlowClient('https://fullflow.test/api/v1', 'test-key');
    }

    /** @return array<string, array{0: \Closure}> */
    public static function chamadasComSegmentoDeFora(): array
    {
        return [
            'adicional: cancelar' => [fn (FullFlowClient $c, string $v) => $c->cancelSubscriptionAddon('sub-1', $v)],
            'adicional: manter' => [fn (FullFlowClient $c, string $v) => $c->keepSubscriptionAddon('sub-1', $v)],
            'cartão: padrão' => [fn (FullFlowClient $c, string $v) => $c->setDefaultCard('sub-1', $v)],
            'cartão: remover' => [fn (FullFlowClient $c, string $v) => $c->removeCard('sub-1', $v)],
            'assinatura' => [fn (FullFlowClient $c, string $v) => $c->cancelSubscription($v)],
            'compra de pacote' => [fn (FullFlowClient $c, string $v) => $c->getAddonPurchase($v)],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('chamadasComSegmentoDeFora')]
    public function test_ponto_e_dois_pontos_sao_recusados_sem_chamada(\Closure $chamar): void
    {
        Http::fake(['*' => Http::response([])]);

        foreach (['..', '.'] as $valor) {
            try {
                $chamar($this->client(), $valor);
                $this->fail("Esperava recusa para '{$valor}'.");
            } catch (InvalidPayloadException $e) {
                $this->assertSame('Identificador inválido no endereço da chamada.', $e->getMessage());
            }
        }

        Http::assertNothingSent();
    }

    public function test_barra_e_interrogacao_saem_codificadas_e_nao_mudam_o_endereco(): void
    {
        Http::fake(['*' => Http::response(['adicional' => []])]);

        $this->client()->cancelSubscriptionAddon('sub-1', '../../cancelar?x=1');

        Http::assertSent(fn (Request $r) => $r->url() === 'https://fullflow.test/api/v1/assinaturas/sub-1/adicionais/..%2F..%2Fcancelar%3Fx%3D1/cancelar');
    }

    public function test_identificador_comum_continua_igual(): void
    {
        Http::fake(['*' => Http::response(['adicional' => []])]);

        $this->client()->keepSubscriptionAddon('0b7c1e0e-2d5a-4a51-9d0f-6f0f2a7b1c11', 'leitores_1000');

        Http::assertSent(fn (Request $r) => $r->url() === 'https://fullflow.test/api/v1/assinaturas/0b7c1e0e-2d5a-4a51-9d0f-6f0f2a7b1c11/adicionais/leitores_1000/manter');
    }
}
