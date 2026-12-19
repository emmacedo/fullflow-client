<?php

namespace Kicol\FullFlow\Events;

/**
 * `whatsapp.confirmacao_recebida`: o consumidor mandou, do próprio WhatsApp, a
 * mensagem com o código de confirmação do cadastro ao número da Kicol.
 *
 * O FullFlow só reconhece o formato e repassa: se o código existe, vale e é
 * desta loja, quem decide é o SaaS. Não fala de assinatura, então
 * `subscriptionId()` e `externalReference()` vêm vazios.
 *
 * Traz dado pessoal (o telefone): não gravar o payload em log.
 */
class WhatsappConfirmationReceived extends AbstractWebhookEvent
{
    /** Em maiúsculas, com o prefixo e os hífens: `KC-XXXX-XXXX`. */
    public function codigo(): string
    {
        return (string) ($this->data()['codigo'] ?? '');
    }

    /**
     * Só dígitos, com o código do país, como a Meta informa. Celular do Brasil
     * pode vir sem o nono dígito: compare as duas formas.
     */
    public function telefone(): string
    {
        return (string) ($this->data()['telefone'] ?? '');
    }

    /** O identificador da mensagem na Meta (wamid). Contém o telefone codificado. */
    public function mensagemId(): string
    {
        return (string) ($this->data()['mensagem_id'] ?? '');
    }

    /** Quando o consumidor mandou a mensagem, em ISO 8601 com fuso. */
    public function recebidaEm(): string
    {
        return (string) ($this->data()['recebida_em'] ?? '');
    }
}
