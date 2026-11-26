<?php
declare(strict_types=1);

namespace Sernuvio\Payments;

/**
 * Überweisung.
 *
 * Der Anbieter, der kein Anbieter ist: die Rechnung wird gestellt, der Kunde
 * überweist, und jemand hakt den Eingang von Hand ab. Keine Bezahlseite, kein
 * Webhook.
 *
 * Das ist nicht nur ein Platzhalter, bis Stripe eingerichtet ist. Im Hosting
 * zahlen Geschäftskunden regelmäßig so, und ein Verfahren, das ohne jede
 * Anbindung funktioniert, ist dasjenige, das auch dann noch geht, wenn ein
 * Anbieter Konten sperrt oder seine Schnittstelle ändert.
 */
final class BankTransfer implements PaymentGateway
{
    public function id(): string
    {
        return 'manual';
    }

    public function label(): string
    {
        return t('billing.provider_manual');
    }

    public function isConfigured(): bool
    {
        // Es gibt nichts einzurichten. Die Bankverbindung steht auf der
        // Rechnung, nicht in dieser Klasse.
        return true;
    }

    public function createCheckout(array $invoice, string $returnUrl, string $cancelUrl): array
    {
        throw new PaymentException(t('billing.manual_no_checkout'));
    }

    public function checkoutHosts(): array
    {
        // Es gibt keine Bezahlseite, also auch keinen Rechner dafür.
        return [];
    }

    public function parseWebhook(string $body, array $headers): ?PaymentEvent
    {
        // Eine Bank meldet sich nicht bei uns. Wer hier etwas schickt, hat
        // sich geirrt oder versucht etwas.
        throw new PaymentException(t('billing.manual_no_webhook'));
    }
}
