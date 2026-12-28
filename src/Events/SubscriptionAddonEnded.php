<?php

namespace Kicol\FullFlow\Events;

/** `adicional.encerrado` (v0.14). A cota do adicional deixa de valer agora. */
class SubscriptionAddonEnded extends AbstractSubscriptionAddonEvent
{
    /** cancelamento, assinatura_encerrada, estorno ou plano_sem_preco. */
    public function motivo(): ?string
    {
        return $this->data()['motivo'] ?? null;
    }
}
