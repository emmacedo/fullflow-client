<?php

namespace Kicol\FullFlow\Exceptions;

/**
 * Adicional recorrente de cota (v0.14, #4178): o FullFlow recusou ou não
 * concluiu a operação. `$codigo` é o código do envelope de erro, para o SaaS
 * traduzir em mensagem ao assinante:
 *
 *  - renovacao_em_aberto      — há renovação da assinatura emitida e não paga: pagar antes de
 *                               contratar, cancelar ou manter; `$detalhes['renovacao']` traz
 *                               `valor` e `vencimento`
 *  - valor_mudou              — o valor calculado passou do `$valorEsperado`; nada foi cobrado e
 *                               `$detalhes['cotacao']` traz o valor novo
 *  - addon_nao_encontrado     — pacote inexistente, inativo ou de outro produto (404)
 *  - addon_nao_recorrente     — o pacote é de compra avulsa: usar purchaseAddon
 *  - assinatura_em_teste      — só depois do primeiro pagamento da assinatura
 *  - assinatura_inativa       — a situação da assinatura não permite contratar
 *  - preco_nao_definido       — o plano da assinatura não oferece este adicional
 *  - modulo_fora_do_plano     — o plano não limita o módulo do adicional
 *  - cancelamento_agendado    — desfazer o cancelamento antes de contratar mais
 *  - limite_de_unidades       — passou do máximo de unidades por assinatura
 *  - cobranca_indisponivel    — a cobrança da assinatura precisa de ajuste do suporte
 *  - contratacao_pendente     — já há pedido diferente aguardando pagamento;
 *                               `$detalhes['adicional']` e `$detalhes['cobranca']` trazem o pedido
 *  - adicional_nao_contratado — a assinatura não tem este adicional (404)
 *  - quantidade_invalida      — unidades a cancelar fora do intervalo
 *  - renovacao_ja_emitida     — a renovação saiu sem o adicional: contratar de novo
 *  - pagamento_em_andamento   — no cancelar: o pedido está pago ou em pagamento e NÃO foi
 *                               cancelado; `$detalhes` traz `adicional` e `cobranca`
 *  - url_retorno_obrigatoria  — cartão sem cartão salvo exige `$urlRetorno` (422)
 *  - erro_pagamento           — o provedor não gerou a cobrança (502)
 *
 * Assinatura inexistente continua vindo como SubscriptionNotFoundException e
 * cartão indisponível como CardUnavailableException.
 */
class SubscriptionAddonException extends FullFlowException
{
    /** @param array<string, mixed> $detalhes */
    public function __construct(
        string $message = '',
        public readonly string $codigo = '',
        public readonly array $detalhes = [],
    ) {
        parent::__construct($message);
    }

    /** Falha passageira: a mesma chamada pode ser repetida depois. */
    public function podeTentarDeNovo(): bool
    {
        return $this->codigo === 'erro_pagamento';
    }

    /** A renovação da assinatura precisa ser paga antes desta ação. */
    public function exigeRenovacaoPaga(): bool
    {
        return $this->codigo === 'renovacao_em_aberto';
    }

    /** Já existe pedido aguardando pagamento: mostrar a cobrança de `$detalhes`. */
    public function temPedidoPendente(): bool
    {
        return in_array($this->codigo, ['contratacao_pendente', 'pagamento_em_andamento'], true);
    }
}
