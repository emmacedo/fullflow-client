<?php

namespace Kicol\FullFlow\Exceptions;

/**
 * Recontratação de assinatura encerrada (v0.12, #3839): a API recusou ou não
 * concluiu a operação. `$codigo` é o código do envelope de erro do FullFlow,
 * para o SaaS traduzir em mensagem ao lojista:
 *
 *  - plano_invalido             — plano inexistente, inativo ou de outro produto (400)
 *  - debito_em_aberto           — há cobrança em aberto do ciclo encerrado (409);
 *                                 `$detalhes['cobrancas_em_aberto']` traz a quantidade
 *  - teste_indisponivel         — plano de teste, e a assinatura já usou o teste (409)
 *  - recontratacao_em_andamento — outra chamada para a mesma assinatura está em curso (409)
 *  - erro_pagamento             — o provedor não emitiu a cobrança; nada mudou, pode tentar de novo (502)
 *
 * Assinatura que não está encerrada continua vindo como
 * InvalidTransitionException (409 `transicao_invalida`).
 */
class RecontractException extends FullFlowException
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
        return in_array($this->codigo, ['erro_pagamento', 'recontratacao_em_andamento'], true);
    }
}
