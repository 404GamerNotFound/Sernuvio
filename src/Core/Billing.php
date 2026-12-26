<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use DateTimeImmutable;
use RuntimeException;
use Sernuvio\Repositories\InvoiceRepository;
use Sernuvio\Repositories\PlanRepository;
use Sernuvio\Repositories\SubscriptionRepository;
use Sernuvio\Repositories\UserRepository;

/**
 * Verträge abschließen und Rechnungen daraus stellen.
 *
 * Die Stelle, an der aus einem Paket ein Betrag wird. Drei Grundsätze:
 *
 *   - **Kopieren statt verknüpfen.** Preis, Steuersatz und Paketname landen
 *     beim Abschluss im Vertrag und beim Stellen in der Rechnung. Wer morgen
 *     das Paket ändert, ändert nichts an dem, was schon vereinbart oder
 *     gestellt wurde.
 *   - **Gestellt ist gestellt.** Eine Rechnung mit Nummer wird nicht mehr
 *     angefasst. Falsch heißt stornieren und neu stellen.
 *   - **Gebucht wird, was der Webhook sagt.** Die Rückkehr des Kunden aus
 *     dem Bezahlvorgang ist ein Hinweis, keine Tatsache.
 */
final class Billing
{
    /** Wie lange eine Rechnung zum Zahlen hat, in Tagen. */
    private const DEFAULT_DUE_DAYS = 14;

    public function __construct(
        private readonly SubscriptionRepository $vertraege = new SubscriptionRepository(),
        private readonly InvoiceRepository $rechnungen = new InvoiceRepository(),
        private readonly PlanRepository $pakete = new PlanRepository(),
    ) {
    }

    public static function isEnabled(): bool
    {
        return (bool) App::config('billing.enabled', false);
    }

    /**
     * Einen Vertrag abschließen.
     *
     * Der Zeitraum beginnt sofort. Gibt es schon einen laufenden Vertrag,
     * wird er beendet — zwei gleichzeitige Verträge für dasselbe Konto
     * wären eine Frage, die niemand beantworten kann: welcher gilt?
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $plan
     */
    public function subscribe(array $user, array $plan, string $period, string $provider = 'manual'): int
    {
        if (!in_array($period, SubscriptionRepository::PERIODS, true)) {
            throw new RuntimeException(t('billing.period_invalid'));
        }

        $preis = $this->priceOf($plan, $period);
        $jetzt = new DateTimeImmutable('now');
        $userId = (int) $user['id'];

        $laufend = $this->vertraege->activeForUser($userId);
        if ($laufend !== null) {
            $this->vertraege->update((int) $laufend['id'], [
                'status' => 'ended',
                'ended_at' => $jetzt->format('Y-m-d H:i:s'),
            ]);
        }

        return $this->vertraege->create([
            'user_id' => $userId,
            'plan_id' => (int) $plan['id'],
            'plan_name' => (string) $plan['name'],
            'period' => $period,
            'status' => 'active',
            'currency' => Money::currency((string) ($plan['currency'] ?? 'EUR')),
            'price_cents' => $preis,
            'vat_percent' => Money::clampVat((int) ($plan['vat_percent'] ?? 0)),
            'started_at' => $jetzt->format('Y-m-d H:i:s'),
            'period_start' => $jetzt->format('Y-m-d H:i:s'),
            'period_end' => self::advance($jetzt, $period)->format('Y-m-d H:i:s'),
            'provider' => $provider,
        ]);
    }

    /**
     * Kündigen — zum Ende des bezahlten Zeitraums.
     *
     * Sofort abschalten wäre eine Leistung, die bezahlt wurde und nicht
     * erbracht wird. Der Vertrag bleibt aktiv, bis `period_end` erreicht ist;
     * der Planer beendet ihn dann, statt zu verlängern.
     */
    public function cancel(int $subscriptionId): bool
    {
        return $this->vertraege->update($subscriptionId, [
            'cancel_at_period_end' => 1,
            'canceled_at' => (new DateTimeImmutable('now'))->format('Y-m-d H:i:s'),
        ]);
    }

    public function resume(int $subscriptionId): bool
    {
        return $this->vertraege->update($subscriptionId, [
            'cancel_at_period_end' => 0,
            'canceled_at' => null,
        ]);
    }

    /**
     * Eine Rechnung für einen Zeitraum des Vertrags anlegen und stellen.
     *
     * @param array<string, mixed> $subscription
     */
    public function invoiceFor(array $subscription, ?DateTimeImmutable $zeitpunkt = null): int
    {
        $zeitpunkt ??= new DateTimeImmutable('now');
        $netto = (int) $subscription['price_cents'];
        $satz = Money::clampVat((int) $subscription['vat_percent']);
        $steuer = Money::vat($netto, $satz);

        $von = (string) ($subscription['period_start'] ?? $zeitpunkt->format('Y-m-d H:i:s'));
        $bis = (string) ($subscription['period_end'] ?? $zeitpunkt->format('Y-m-d H:i:s'));
        $tage = max(1, (int) App::config('billing.due_days', self::DEFAULT_DUE_DAYS));

        $id = $this->rechnungen->createDraft(
            [
                'user_id' => (int) $subscription['user_id'],
                'subscription_id' => (int) $subscription['id'],
                'currency' => (string) $subscription['currency'],
                'net_cents' => $netto,
                'vat_cents' => $steuer,
                'gross_cents' => $netto + $steuer,
                'vat_percent' => $satz,
                'bill_to' => $this->billTo((int) $subscription['user_id']),
                'period_start' => $von,
                'period_end' => $bis,
                'due_at' => $zeitpunkt->modify('+' . $tage . ' days')->format('Y-m-d H:i:s'),
            ],
            [[
                'description' => t('billing.item_subscription', [
                    'plan' => (string) $subscription['plan_name'],
                    'from' => substr($von, 0, 10),
                    'to' => substr($bis, 0, 10),
                ]),
                'quantity' => 1,
                'unit_net_cents' => $netto,
                'net_cents' => $netto,
                'vat_percent' => $satz,
            ]]
        );

        $this->rechnungen->issue($id, $zeitpunkt, (string) App::config('billing.number_format', 'RE-{year}-{number}'));

        return $id;
    }

    /**
     * Einen abgelaufenen Vertrag weiterführen — oder beenden.
     *
     * Gekündigt heißt hier: nicht verlängern. Sonst wird der nächste Zeitraum
     * aufgezogen und dafür gestellt.
     *
     * @param array<string, mixed> $subscription
     */
    public function renew(array $subscription, ?DateTimeImmutable $zeitpunkt = null): string
    {
        $zeitpunkt ??= new DateTimeImmutable('now');
        $id = (int) $subscription['id'];

        if ((int) ($subscription['cancel_at_period_end'] ?? 0) === 1) {
            $this->vertraege->update($id, [
                'status' => 'ended',
                'ended_at' => $zeitpunkt->format('Y-m-d H:i:s'),
            ]);

            return 'ended';
        }

        $beginn = new DateTimeImmutable((string) $subscription['period_end']);
        $ende = self::advance($beginn, (string) $subscription['period']);

        // Zeitraum und Rechnung gehören zusammen: Rückte nur der Zeitraum weiter, fehlte eine Rechnung für immer
        return $this->rechnungen->atomic(function () use ($id, $beginn, $ende, $zeitpunkt): string {
            $this->vertraege->update($id, [
                'period_start' => $beginn->format('Y-m-d H:i:s'),
                'period_end' => $ende->format('Y-m-d H:i:s'),
                'status' => 'active',
            ]);

            $vertrag = $this->vertraege->find($id);
            if ($vertrag !== null && (int) $vertrag['price_cents'] > 0) {
                $this->invoiceFor($vertrag, $zeitpunkt);
            }

            return 'renewed';
        });
    }

    /**
     * Ein Ereignis eines Anbieters verbuchen.
     *
     * Doppelte Zustellung wird hier abgefangen, nicht beim Anbieter: Stripe
     * und PayPal schicken dieselbe Meldung erneut, wenn die erste Antwort
     * ausbleibt.
     *
     * Merken und Buchen sind eine Transaktion: Scheitert das Buchen, gilt die
     * Meldung nicht als bekannt, und die Wiederholung des Anbieters holt es nach.
     * Bezahlt ist eine Rechnung nur, wenn Betrag und Währung stimmen; sonst steht
     * die Zahlung mit einem Vermerk daneben, und ein Mensch entscheidet.
     */
    public function applyEvent(\Sernuvio\Payments\PaymentEvent $ereignis): bool
    {
        if ($this->rechnungen->find($ereignis->invoiceId) === null) {
            error_log('Sernuvio: Zahlungsmeldung ' . $ereignis->provider . ' ' . $ereignis->eventId . ' ohne passende Rechnung.');

            return false; // nicht gemerkt, damit eine erneute Zustellung noch zählt
        }

        return $this->rechnungen->atomic(function () use ($ereignis): bool {
            // Zuerst schreiben: Damit hält SQLite die Sperre, bevor gelesen wird
            if (!$this->rechnungen->rememberEvent($ereignis->provider, $ereignis->eventId)) {
                return false;
            }

            $rechnung = $this->rechnungen->find($ereignis->invoiceId);
            if ($rechnung === null) {
                return false;
            }

            $passt = $ereignis->amountCents === (int) $rechnung['gross_cents']
                && strcasecmp($ereignis->currency, (string) $rechnung['currency']) === 0;
            $jetzt = new DateTimeImmutable('now');
            $this->rechnungen->addPayment([
                'invoice_id' => (int) $rechnung['id'],
                'provider' => $ereignis->provider,
                'provider_reference' => $ereignis->reference,
                'status' => $ereignis->isSettled() ? 'settled' : $ereignis->status,
                'amount_cents' => $ereignis->amountCents,
                'currency' => $ereignis->currency,
                'note' => $ereignis->isSettled() && !$passt ? t('billing.amount_mismatch') : '',
                'settled_at' => $ereignis->isSettled() ? $jetzt->format('Y-m-d H:i:s') : null,
            ]);

            if ($ereignis->isSettled() && !$passt) {
                error_log('Sernuvio: Zahlung zu Rechnung ' . $rechnung['id'] . ' weicht im Betrag ab, nicht als bezahlt gebucht.');
            } elseif ($ereignis->isSettled()) {
                $this->rechnungen->markPaid((int) $rechnung['id'], $jetzt);
                $this->clearPastDue((int) $rechnung['user_id']);
            }

            return true;
        });
    }

    /** Eine Zahlung von Hand verbuchen — der Weg für Überweisungen. */
    public function settleManually(int $invoiceId, string $notiz = ''): bool
    {
        $rechnung = $this->rechnungen->find($invoiceId);
        if ($rechnung === null || $rechnung['status'] !== 'open') {
            return false;
        }

        $jetzt = new DateTimeImmutable('now');
        $this->rechnungen->addPayment([
            'invoice_id' => $invoiceId,
            'provider' => 'manual',
            'status' => 'settled',
            'amount_cents' => (int) $rechnung['gross_cents'],
            'currency' => (string) $rechnung['currency'],
            'note' => $notiz,
            'settled_at' => $jetzt->format('Y-m-d H:i:s'),
        ]);

        $this->rechnungen->markPaid($invoiceId, $jetzt);
        $this->clearPastDue((int) $rechnung['user_id']);

        return true;
    }

    /** Der Preis eines Pakets für einen Zeitraum, in Cent netto. */
    public function priceOf(array $plan, string $period): int
    {
        return Money::clampCents((int) ($period === 'yearly'
            ? ($plan['price_yearly_cents'] ?? 0)
            : ($plan['price_monthly_cents'] ?? 0)));
    }

    /** Einen Zeitraum weiterrücken. */
    public static function advance(DateTimeImmutable $von, string $period): DateTimeImmutable
    {
        // PHP rechnet den überzähligen Tag weiter: der 31. Januar plus einen
        // Monat ist der 3. März, der 29. Februar plus ein Jahr der 1. März.
        // Für eine Laufzeit ist beides falsch — wer am 31. bucht, soll am
        // letzten Tag des Folgemonats den nächsten Zeitraum beginnen, nicht
        // ein paar Tage später. Sonst wandert das Datum über die Jahre nach
        // vorn und ein Kunde bezahlt irgendwann dreizehn Monate im Jahr.
        $ziel = $von->modify($period === 'yearly' ? '+1 year' : '+1 month');

        if ((int) $ziel->format('d') !== (int) $von->format('d')) {
            $ziel = $ziel->modify('first day of this month')->modify('-1 day')
                ->setTime((int) $von->format('H'), (int) $von->format('i'), (int) $von->format('s'));
        }

        return $ziel;
    }

    /** Hat das Konto noch offene, überfällige Rechnungen? Dann bleibt der Vertrag überfällig. */
    private function clearPastDue(int $userId): void
    {
        $vertrag = $this->vertraege->activeForUser($userId);
        if ($vertrag === null || $vertrag['status'] !== 'past_due') {
            return;
        }

        foreach ($this->rechnungen->forUser($userId, 20) as $rechnung) {
            if ($rechnung['status'] === 'open') {
                return;
            }
        }

        $this->vertraege->update((int) $vertrag['id'], ['status' => 'active']);
    }

    /** Die Anschrift, wie sie auf die Rechnung kommt. */
    private function billTo(int $userId): string
    {
        $user = (new UserRepository())->find($userId);
        if ($user === null) {
            return '';
        }

        return trim((string) $user['name'] . "\n" . (string) $user['email']);
    }
}
