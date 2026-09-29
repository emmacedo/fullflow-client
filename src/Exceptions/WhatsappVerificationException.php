<?php

namespace Kicol\FullFlow\Exceptions;

/**
 * Verificação do WhatsApp do responsável (v0.11): a API recusou enviar ou
 * confirmar o código. `$codigo` é o código do envelope de erro do FullFlow,
 * para o SaaS traduzir em mensagem ao lojista:
 *
 *  - cliente_nao_encontrado      (404) — documento sem assinatura neste produto
 *  - verificacao_nao_encontrada  (404) — id desconhecido ou de outro produto
 *  - codigo_invalido             (409) — código errado; `$tentativasRestantes` diz quantas sobram
 *  - verificacao_expirada        (409) — passou da validade ou foi substituída; pedir código novo
 *  - verificacao_esgotada        (409) — 5 erros; pedir código novo
 *  - verificacao_concluida       (409) — já confirmada
 *  - reenvio_aguarde             (429) — `$reenvioApos` segundos até poder pedir de novo
 *  - limite_envios_numero        (429) — 3 envios por hora ao mesmo número
 *  - limite_diario_produto       (429) — teto diário do produto
 *  - erro_envio                  (502) — a Meta recusou a mensagem (número sem WhatsApp, por exemplo)
 *  - canal_indisponivel          (503) — canal desligado ou sem modelo aprovado; oferecer "confirmar depois"
 */
class WhatsappVerificationException extends FullFlowException
{
    public function __construct(
        string $message = '',
        public readonly string $codigo = '',
        public readonly ?int $tentativasRestantes = null,
        public readonly ?int $reenvioApos = null,
    ) {
        parent::__construct($message);
    }

    /** O lojista pode tentar de novo agora (código errado com tentativas sobrando). */
    public function podeTentarDeNovo(): bool
    {
        return $this->codigo === 'codigo_invalido' && ($this->tentativasRestantes ?? 0) > 0;
    }

    /** Só um código novo resolve. */
    public function precisaDeCodigoNovo(): bool
    {
        return in_array($this->codigo, ['verificacao_expirada', 'verificacao_esgotada', 'verificacao_nao_encontrada'], true);
    }
}
