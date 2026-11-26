<?php
declare(strict_types=1);

namespace Sernuvio\Payments;

/**
 * Stripe.
 *
 * Der Weg: Sernuvio legt eine Checkout-Sitzung an, der Kunde bezahlt auf
 * Stripes Seite, Stripe meldet das Ergebnis per Webhook zurück. Eine
 * Kartennummer sieht dieser Server dabei nie — und soll es auch nie.
 *
 * ZWEI ENTSCHEIDUNGEN, die beim Lesen überraschen könnten:
 *
 * **Ein Posten, nicht viele.** Die Rechnung wird Stripe als eine einzige
 * Zeile über den Bruttobetrag übergeben, nicht als Liste ihrer Posten. Der
 * Grund ist die Steuer: sobald mehrere Posten erscheinen, will Stripe
 * wissen, wie sie zu versteuern sind, und rechnet im Zweifel selbst. Die
 * Steuer steht aber schon auf der Rechnung, ausgerechnet und festgeschrieben
 * (siehe 024_billing.sql). Zwei Stellen, die denselben Betrag ausrechnen,
 * ergeben irgendwann zwei verschiedene Beträge. Also rechnet nur eine — und
 * Stripe zieht ein, was auf der Rechnung steht.
 *
 * **Der Betrag wandert unverändert.** `gross_cents` ist die kleinste Einheit
 * der Währung, und genau die will Stripe in `unit_amount`. Keine Umrechnung,
 * kein Fließkomma, keine Rundung.
 *
 * EINZURICHTEN in /etc/sernuvio/payments.json unter "stripe":
 *
 *     {"stripe": {"secret_key": "sk_live_…", "webhook_secret": "whsec_…"}}
 *
 * Der Webhook muss bei Stripe auf die Adresse zeigen, die
 * Gateways::webhookUrl('stripe') liefert, und mindestens diese Ereignisse
 * senden: checkout.session.completed, checkout.session.async_payment_succeeded,
 * checkout.session.async_payment_failed, checkout.session.expired,
 * charge.refunded.
 */
final class StripeGateway implements PaymentGateway
{
    private const API = 'https://api.stripe.com';

    /**
     * Wie alt eine Meldung sein darf. Fünf Minuten ist der Wert, den Stripe
     * selbst in seinen Bibliotheken verwendet: lang genug für eine langsame
     * Leitung, kurz genug, dass eine abgefangene Meldung nicht morgen noch
     * eingelöst werden kann.
     */
    private const TOLERANCE = 300;

    /** @param array<string, mixed> $settings */
    public function __construct(private readonly array $settings = [])
    {
    }

    public function id(): string
    {
        return 'stripe';
    }

    public function label(): string
    {
        return 'Stripe';
    }

    public function isConfigured(): bool
    {
        return $this->secret() !== '' && $this->webhookSecret() !== '';
    }

    public function createCheckout(array $invoice, string $returnUrl, string $cancelUrl): array
    {
        if (!$this->isConfigured()) {
            throw new PaymentException(t('billing.provider_not_ready', ['name' => $this->label()]));
        }

        $antwort = Http::post(
            self::API . '/v1/checkout/sessions',
            http_build_query(self::checkoutParams($invoice, $returnUrl, $cancelUrl), '', '&'),
            [
                'Authorization' => 'Bearer ' . $this->secret(),
                'Content-Type' => 'application/x-www-form-urlencoded',
                'Stripe-Version' => '2024-06-20',
                // Zweimal auf "Bezahlen" geklickt soll zweimal dieselbe
                // Sitzung ergeben, nicht zwei. Der Schlüssel hängt an der
                // Rechnung und am Betrag — ändert sich der Betrag, ist es
                // ein anderer Vorgang.
                'Idempotency-Key' => 'sv-inv-' . (int) ($invoice['id'] ?? 0)
                    . '-' . (int) ($invoice['gross_cents'] ?? 0),
            ],
        );

        $daten = Http::json($antwort['body']);

        if ($antwort['status'] !== 200 || !is_string($daten['url'] ?? null)) {
            // Stripes Fehlertext kann Schlüsselreste enthalten, also landet
            // er im Protokoll und nicht in der Oberfläche.
            error_log('Stripe checkout failed: HTTP ' . $antwort['status'] . ' '
                . (string) ($daten['error']['message'] ?? ''));

            throw new PaymentException(t('billing.checkout_failed', ['name' => $this->label()]));
        }

        return [
            'url' => (string) $daten['url'],
            'reference' => (string) ($daten['id'] ?? ''),
        ];
    }

    public function checkoutHosts(): array
    {
        // Stripe liefert checkout.stripe.com, bei eigener Domain auch
        // billing.stripe.com oder pay.stripe.com. Alles unter stripe.com.
        return ['stripe.com'];
    }

    public function parseWebhook(string $body, array $headers): ?PaymentEvent
    {
        if (!$this->isConfigured()) {
            throw new PaymentException(t('billing.provider_not_ready', ['name' => $this->label()]));
        }

        $signatur = Http::header($headers, 'stripe-signature');

        if (!self::verifySignature($body, $signatur, $this->webhookSecret(), self::TOLERANCE, time())) {
            throw new PaymentException(t('billing.bad_signature'));
        }

        $meldung = Http::json($body);
        $art = (string) ($meldung['type'] ?? '');
        $gegenstand = is_array($meldung['data']['object'] ?? null) ? $meldung['data']['object'] : [];
        $ereignisId = (string) ($meldung['id'] ?? '');

        if ($ereignisId === '') {
            return null;
        }

        return match ($art) {
            // Sofort bezahlt (Karte), oder nachträglich eingegangen
            // (Lastschrift, Sofortüberweisung — die brauchen Tage).
            'checkout.session.completed',
            'checkout.session.async_payment_succeeded' =>
                $this->ausSitzung($ereignisId, $gegenstand),

            'checkout.session.async_payment_failed',
            'checkout.session.expired' =>
                $this->ausSitzung($ereignisId, $gegenstand, PaymentEvent::FAILED),

            'charge.refunded' => $this->ausBelastung($ereignisId, $gegenstand),

            // Stripe schickt viel mehr, als uns angeht. Eine echte, aber
            // belanglose Meldung ist kein Fehler.
            default => null,
        };
    }

    /**
     * Die Felder für eine Checkout-Sitzung.
     *
     * Öffentlich und ohne Nebenwirkung, damit sich prüfen lässt, was dieser
     * Server wirklich abschickt — ohne dafür eine Sitzung bei Stripe
     * anzulegen.
     *
     * @param array<string, mixed> $invoice
     * @return array<string, mixed>
     */
    public static function checkoutParams(array $invoice, string $returnUrl, string $cancelUrl): array
    {
        $waehrung = strtolower((string) ($invoice['currency'] ?? 'EUR'));
        $brutto = (int) ($invoice['gross_cents'] ?? 0);
        $nummer = (string) ($invoice['number'] ?? '');
        $id = (string) (int) ($invoice['id'] ?? 0);

        return [
            'mode' => 'payment',
            'success_url' => $returnUrl,
            'cancel_url' => $cancelUrl,

            // Zwei Wege, dieselbe Rechnung wiederzufinden: der eine steht in
            // der Sitzung, der andere wandert über den Zahlungsvorgang bis
            // in die Belastung und ist deshalb bei einer Rückzahlung noch da.
            'client_reference_id' => $id,
            'metadata' => ['invoice_id' => $id, 'invoice_number' => $nummer],
            'payment_intent_data' => [
                'description' => $nummer,
                'metadata' => ['invoice_id' => $id, 'invoice_number' => $nummer],
            ],

            'line_items' => [[
                'quantity' => 1,
                'price_data' => [
                    'currency' => $waehrung,
                    'unit_amount' => $brutto,
                    'product_data' => ['name' => $nummer !== '' ? $nummer : 'Rechnung'],
                ],
            ]],
        ];
    }

    /**
     * Die Signatur einer Meldung prüfen.
     *
     * Der Kopf sieht so aus:
     *
     *     t=1492774577,v1=5257a86…,v1=2f9eaf3…,v0=6ffbb59…
     *
     * Vier Dinge daran sind leicht falsch zu machen, und alle vier sind hier
     * absichtlich gelöst:
     *
     *   1. **Mehrere v1 sind erlaubt.** Beim Wechsel des Webhook-Schlüssels
     *      gibt es eine Zeit, in der Stripe mit beiden Schlüsseln
     *      unterschreibt. Wer nur den ersten Eintrag prüft, hat während des
     *      Wechsels Ausfälle. Es genügt, wenn *einer* passt.
     *   2. **v0 wird übergangen.** Das ist ein Prüfwert für Stripes eigene
     *      Zwecke, nicht für diesen.
     *   3. **Unbekannte Einträge sind kein Fehler.** Im Kopf können
     *      zusätzliche Felder stehen; ein Fehler darauf wäre ein Ausfall,
     *      sobald Stripe etwas ergänzt.
     *   4. **Erst die Signatur, dann die Zeit.** Umgekehrt verrät die
     *      Antwortzeit, ob ein Zeitstempel geraten war.
     *
     * Verglichen wird mit hash_equals, nicht mit ===: ein Vergleich, der
     * beim ersten falschen Zeichen abbricht, verrät über seine Laufzeit, wie
     * viele Zeichen stimmten.
     */
    public static function verifySignature(
        string $body,
        string $header,
        string $secret,
        int $tolerance,
        int $now,
    ): bool {
        if ($header === '' || $secret === '') {
            return false;
        }

        $zeit = 0;
        $signaturen = [];

        foreach (explode(',', $header) as $teil) {
            $paar = explode('=', trim($teil), 2);
            if (count($paar) !== 2) {
                continue;
            }

            [$name, $wert] = $paar;

            if ($name === 't') {
                $zeit = (int) $wert;
            } elseif ($name === 'v1') {
                $signaturen[] = $wert;
            }
            // v0 und alles Unbekannte: übergehen, nicht ablehnen.
        }

        if ($zeit <= 0 || $signaturen === []) {
            return false;
        }

        $erwartet = hash_hmac('sha256', $zeit . '.' . $body, $secret);
        $passt = false;

        foreach ($signaturen as $signatur) {
            // Nicht abbrechen, wenn es passt: die Schleife läuft bewusst
            // durch, damit ihre Laufzeit nicht verrät, welcher Eintrag es war.
            if (hash_equals($erwartet, $signatur)) {
                $passt = true;
            }
        }

        if (!$passt) {
            return false;
        }

        return abs($now - $zeit) <= $tolerance;
    }

    /**
     * @param array<string, mixed> $sitzung
     */
    private function ausSitzung(string $ereignisId, array $sitzung, string $zustand = ''): ?PaymentEvent
    {
        $rechnung = (int) ($sitzung['client_reference_id']
            ?? ($sitzung['metadata']['invoice_id'] ?? 0));

        if ($zustand === '') {
            // completed heißt nicht bezahlt: bei Lastschrift steht die
            // Sitzung auf "unpaid", und das Geld kommt Tage später. Wer hier
            // nicht hinsieht, schaltet Leistungen frei, die nie bezahlt
            // werden.
            $bezahlt = (string) ($sitzung['payment_status'] ?? '') === 'paid';
            $zustand = $bezahlt ? PaymentEvent::SETTLED : '';

            if ($zustand === '') {
                return null;
            }
        }

        return new PaymentEvent(
            eventId: $ereignisId,
            provider: $this->id(),
            invoiceId: $rechnung,
            status: $zustand,
            amountCents: (int) ($sitzung['amount_total'] ?? 0),
            currency: strtoupper((string) ($sitzung['currency'] ?? 'EUR')),
            reference: (string) ($sitzung['payment_intent'] ?? ($sitzung['id'] ?? '')),
        );
    }

    /**
     * Eine Rückzahlung.
     *
     * Die Rechnungskennung steht hier in den Zusatzfeldern der Belastung —
     * dort, wo sie beim Anlegen der Sitzung über payment_intent_data
     * hingelegt wurde. Ohne diesen Umweg wäre eine Rückzahlung keiner
     * Rechnung zuzuordnen.
     *
     * @param array<string, mixed> $belastung
     */
    private function ausBelastung(string $ereignisId, array $belastung): ?PaymentEvent
    {
        $rechnung = (int) ($belastung['metadata']['invoice_id'] ?? 0);

        if ($rechnung <= 0) {
            return null;
        }

        return new PaymentEvent(
            eventId: $ereignisId,
            provider: $this->id(),
            invoiceId: $rechnung,
            status: PaymentEvent::REFUNDED,
            amountCents: (int) ($belastung['amount_refunded'] ?? 0),
            currency: strtoupper((string) ($belastung['currency'] ?? 'EUR')),
            reference: (string) ($belastung['payment_intent'] ?? ($belastung['id'] ?? '')),
        );
    }

    private function secret(): string
    {
        $wert = $this->settings['secret_key'] ?? '';

        return is_string($wert) ? trim($wert) : '';
    }

    private function webhookSecret(): string
    {
        $wert = $this->settings['webhook_secret'] ?? '';

        return is_string($wert) ? trim($wert) : '';
    }
}
