<?php
declare(strict_types=1);

namespace Sernuvio\Payments;

/**
 * Was ein Anbieter gemeldet hat, auf das Wesentliche gebracht.
 *
 * Absichtlich arm: Rechnungskennung, Betrag, Zustand. Alles, was ein
 * bestimmter Anbieter darüber hinaus schickt, bleibt bei ihm. Wer hier
 * anfängt, Felder von Stripe durchzureichen, hat in einem Jahr eine
 * Schnittstelle, in die PayPal nicht mehr passt.
 */
final class PaymentEvent
{
    public const SETTLED = 'settled';
    public const FAILED = 'failed';
    public const REFUNDED = 'refunded';

    public function __construct(
        /** Die Kennung des Ereignisses beim Anbieter — gegen doppelte Zustellung. */
        public readonly string $eventId,
        public readonly string $provider,
        /** Die Rechnung, um die es geht. 0, wenn sie sich nicht zuordnen lässt. */
        public readonly int $invoiceId,
        public readonly string $status,
        public readonly int $amountCents,
        public readonly string $currency,
        public readonly string $reference = '',
    ) {
    }

    public function isSettled(): bool
    {
        return $this->status === self::SETTLED;
    }
}
