<?php

namespace Kicol\FullFlow\Events;

/**
 * Avisos do adicional recorrente de cota (v0.14, #4178). Todo aviso leva a
 * lista completa de adicionais e a cota por módulo: o SaaS substitui o que
 * tem guardado por `adicionais()` e `cotas()`, sem somar nem subtrair. Assim
 * um aviso perdido ou fora de ordem se corrige no seguinte.
 */
abstract class AbstractSubscriptionAddonEvent extends AbstractWebhookEvent
{
    /** Código do pacote a que o aviso se refere. */
    public function addonCode(): string
    {
        return (string) ($this->data()['addon_code'] ?? '');
    }

    public function moduleCode(): ?string
    {
        return $this->data()['module_code'] ?? null;
    }

    /** Unidades valendo deste pacote depois do aviso (0 quando encerrou). */
    public function unidades(): int
    {
        return (int) ($this->data()['unidades'] ?? 0);
    }

    /** Último dia com as unidades canceladas (Y-m-d), quando há cancelamento. */
    public function validoAte(): ?string
    {
        return $this->data()['valido_ate'] ?? null;
    }

    /** Todos os adicionais da assinatura, como em listSubscriptionAddons(). */
    public function adicionais(): array
    {
        return $this->data()['adicionais'] ?? [];
    }

    /** Cota por módulo: [{module_code, plano, adicionais, total}]. */
    public function cotas(): array
    {
        return $this->data()['cotas'] ?? [];
    }

    /** Cota total do módulo, ou null se o plano não o limita. */
    public function cotaDoModulo(string $moduleCode): ?int
    {
        foreach ($this->cotas() as $cota) {
            if (($cota['module_code'] ?? null) === $moduleCode) {
                return (int) $cota['total'];
            }
        }

        return null;
    }
}
