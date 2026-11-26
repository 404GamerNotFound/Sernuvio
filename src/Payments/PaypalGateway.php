<?php
declare(strict_types=1);

namespace Sernuvio\Payments;

/**
 * PayPal.
 *
 * Derselbe Ablauf wie bei Stripe, aber an drei Stellen anders — und jede
 * davon ist eine, an der man sich eine stille Fehlfunktion einbaut:
 *
 * **1. Die Signatur prüft PayPal, nicht dieser Server.** Es gibt keinen
 * gemeinsamen Schlüssel, mit dem sich hier etwas nachrechnen ließe. Statt
 * dessen werden die Kopfzeilen der Meldung an PayPal zurückgeschickt, und
 * PayPal sagt SUCCESS oder FAILURE. Das bedeutet: **die Prüfung braucht
 * Netz.** Fällt die Verbindung aus, ist keine Meldung prüfbar, und dann gilt
 * keine. Das ist richtig so — eine ungeprüfte Zahlungsmeldung zu buchen,
 * weil gerade das Netz klemmt, wäre die Tür, die man sucht.
 *
 * **2. Die Meldung muss unverändert zurück.** Beim Prüfen wird der Rumpf der
 * eingegangenen Meldung in die Anfrage eingesetzt — Byte für Byte so, wie er
 * ankam. Wer ihn dekodiert und neu kodiert, bekommt FAILURE, und zwar nicht
 * immer: json_encode ordnet Felder gleich an, verändert aber Escapes und
 * Zahlenschreibweise. Es funktioniert also meistens und scheitert dann bei
 * der einen Meldung, in der ein Umlaut oder eine Nachkommastelle steckt.
 * Deshalb wird die Anfrage hier als Zeichenkette zusammengesetzt und nicht
 * als Feld an json_encode übergeben.
 *
 * **3. Zustimmung ist noch kein Geld.** Bei intent=CAPTURE stimmt der Kunde
 * der Zahlung zu, eingezogen wird sie damit nicht. Den Einzug muss der
 * Händler auslösen. Wer das vergisst, hat eine Anwendung, in der alles
 * aussieht wie bezahlt und nie Geld ankommt. Darum wird auf
 * CHECKOUT.ORDER.APPROVED eingezogen — und erst die darauf folgende Meldung
 * PAYMENT.CAPTURE.COMPLETED wird als Zahlung gebucht.
 *
 * EINZURICHTEN in /etc/sernuvio/payments.json unter "paypal":
 *
 *     {"paypal": {"client_id": "…", "client_secret": "…",
 *                 "webhook_id": "…", "live": false}}
 *
 * Solange `live` nicht true ist, zeigt alles auf die Sandbox. Die webhook_id
 * steht in PayPals Oberfläche beim angelegten Webhook; sie ist nicht
 * geheim, aber ohne sie ist keine Prüfung möglich. Der Webhook braucht
 * mindestens: CHECKOUT.ORDER.APPROVED, PAYMENT.CAPTURE.COMPLETED,
 * PAYMENT.CAPTURE.DENIED, PAYMENT.CAPTURE.REFUNDED.
 */
final class PaypalGateway implements PaymentGateway
{
    private const LIVE = 'https://api-m.paypal.com';
    private const SANDBOX = 'https://api-m.sandbox.paypal.com';

    /** @param array<string, mixed> $settings */
    public function __construct(private readonly array $settings = [])
    {
    }

    public function id(): string
    {
        return 'paypal';
    }

    public function label(): string
    {
        return 'PayPal';
    }

    public function isConfigured(): bool
    {
        foreach (['client_id', 'client_secret', 'webhook_id'] as $feld) {
            if ($this->wert($feld) === '') {
                return false;
            }
        }

        return true;
    }

    public function createCheckout(array $invoice, string $returnUrl, string $cancelUrl): array
    {
        if (!$this->isConfigured()) {
            throw new PaymentException(t('billing.provider_not_ready', ['name' => $this->label()]));
        }

        $antwort = Http::post(
            $this->host() . '/v2/checkout/orders',
            (string) json_encode(self::orderPayload($invoice, $returnUrl, $cancelUrl)),
            [
                'Authorization' => 'Bearer ' . $this->token(),
                'Content-Type' => 'application/json',
                // Derselbe Gedanke wie der Idempotency-Key bei Stripe.
                'PayPal-Request-Id' => 'sv-inv-' . (int) ($invoice['id'] ?? 0)
                    . '-' . (int) ($invoice['gross_cents'] ?? 0),
            ],
        );

        $daten = Http::json($antwort['body']);
        $adresse = self::approvalLink($daten);

        if (!in_array($antwort['status'], [200, 201], true) || $adresse === '') {
            error_log('PayPal order failed: HTTP ' . $antwort['status'] . ' '
                . (string) ($daten['name'] ?? ''));

            throw new PaymentException(t('billing.checkout_failed', ['name' => $this->label()]));
        }

        return ['url' => $adresse, 'reference' => (string) ($daten['id'] ?? '')];
    }

    public function checkoutHosts(): array
    {
        // www.paypal.com im Betrieb, www.sandbox.paypal.com beim Testen.
        // Beide liegen unter paypal.com.
        return ['paypal.com'];
    }

    public function parseWebhook(string $body, array $headers): ?PaymentEvent
    {
        if (!$this->isConfigured()) {
            throw new PaymentException(t('billing.provider_not_ready', ['name' => $this->label()]));
        }

        if (!$this->verify($body, $headers)) {
            throw new PaymentException(t('billing.bad_signature'));
        }

        $meldung = Http::json($body);
        $art = (string) ($meldung['event_type'] ?? '');
        $gegenstand = is_array($meldung['resource'] ?? null) ? $meldung['resource'] : [];
        $ereignisId = (string) ($meldung['id'] ?? '');

        if ($ereignisId === '') {
            return null;
        }

        if ($art === 'CHECKOUT.ORDER.APPROVED') {
            // Hier wird Geld bewegt, nicht gebucht: der Kunde hat zugestimmt,
            // also wird eingezogen. Gebucht wird erst die Meldung, die PayPal
            // daraufhin schickt. Eine Zahlung, die hier gebucht würde, wäre
            // eine Zahlung, die vielleicht nie eingezogen wurde.
            $this->capture((string) ($gegenstand['id'] ?? ''));

            return null;
        }

        return match ($art) {
            'PAYMENT.CAPTURE.COMPLETED' => $this->ausEinzug($ereignisId, $gegenstand, PaymentEvent::SETTLED),
            'PAYMENT.CAPTURE.DENIED' => $this->ausEinzug($ereignisId, $gegenstand, PaymentEvent::FAILED),
            'PAYMENT.CAPTURE.REFUNDED' => $this->ausEinzug($ereignisId, $gegenstand, PaymentEvent::REFUNDED),
            default => null,
        };
    }

    /**
     * Einen zugestimmten Vorgang einziehen.
     *
     * Öffentlich, weil es auch den Weg ohne Webhook geben muss: ist bei
     * PayPal kein Webhook eingerichtet, kommt niemand auf
     * CHECKOUT.ORDER.APPROVED, und die Rückkehrseite ist die einzige Stelle,
     * an der eingezogen werden kann. Zweimal einzuziehen ist ungefährlich —
     * PayPal lehnt den zweiten Versuch ab, und das wird hier geschluckt.
     */
    public function capture(string $orderId): bool
    {
        if ($orderId === '' || !$this->isConfigured()) {
            return false;
        }

        $antwort = Http::post(
            $this->host() . '/v2/checkout/orders/' . rawurlencode($orderId) . '/capture',
            '{}',
            [
                'Authorization' => 'Bearer ' . $this->token(),
                'Content-Type' => 'application/json',
                'PayPal-Request-Id' => 'sv-cap-' . $orderId,
            ],
        );

        if (in_array($antwort['status'], [200, 201], true)) {
            return true;
        }

        $daten = Http::json($antwort['body']);
        $grund = (string) ($daten['details'][0]['issue'] ?? ($daten['name'] ?? ''));

        // Schon eingezogen ist kein Fehler, sondern der Normalfall beim
        // zweiten Versuch.
        if (in_array($grund, ['ORDER_ALREADY_CAPTURED', 'ORDER_NOT_APPROVED'], true)) {
            return $grund === 'ORDER_ALREADY_CAPTURED';
        }

        error_log('PayPal capture failed: HTTP ' . $antwort['status'] . ' ' . $grund);

        return false;
    }

    /**
     * Der Rumpf einer Bestellung.
     *
     * Was hier **nicht** steht, ist Absicht: das Feld `invoice_id`. PayPal
     * verlangt, dass es im Konto einmalig ist, und lehnt eine zweite
     * Bestellung mit derselben Nummer ab (DUPLICATE_INVOICE_ID). Bricht ein
     * Kunde also ab und versucht es erneut, wäre der zweite Versuch nicht
     * mehr möglich. Die Rechnungskennung steht deshalb in `custom_id`, das
     * diese Einschränkung nicht hat und bis in den Einzug durchgereicht wird.
     *
     * @param array<string, mixed> $invoice
     * @return array<string, mixed>
     */
    public static function orderPayload(array $invoice, string $returnUrl, string $cancelUrl): array
    {
        $waehrung = strtoupper((string) ($invoice['currency'] ?? 'EUR'));
        $brutto = (int) ($invoice['gross_cents'] ?? 0);
        $nummer = (string) ($invoice['number'] ?? '');

        return [
            'intent' => 'CAPTURE',
            'purchase_units' => [[
                'reference_id' => 'invoice-' . (int) ($invoice['id'] ?? 0),
                'custom_id' => (string) (int) ($invoice['id'] ?? 0),
                'description' => $nummer !== '' ? $nummer : 'Rechnung',
                'amount' => [
                    'currency_code' => $waehrung,
                    'value' => Http::decimal($brutto, $waehrung),
                ],
            ]],
            'payment_source' => [
                'paypal' => [
                    'experience_context' => [
                        'return_url' => $returnUrl,
                        'cancel_url' => $cancelUrl,
                        // Ohne das steht auf PayPals Knopf "Weiter" und der
                        // Kunde erwartet noch einen Schritt, den es nicht gibt.
                        'user_action' => 'PAY_NOW',
                        'shipping_preference' => 'NO_SHIPPING',
                    ],
                ],
            ],
        ];
    }

    /**
     * Die Adresse, auf die der Kunde geschickt wird.
     *
     * PayPal nennt diesen Link je nach Aufbau der Bestellung anders:
     * `payer-action`, wenn payment_source.experience_context verwendet wird,
     * und `approve` beim älteren application_context. Beide kommen in
     * Umlauf, und welcher es ist, hängt an Feinheiten der Anfrage. Also
     * werden beide genommen — das ist billiger als ein Ausfall, weil PayPal
     * eine Benennung umgestellt hat.
     *
     * @param array<string, mixed> $order
     */
    public static function approvalLink(array $order): string
    {
        $links = is_array($order['links'] ?? null) ? $order['links'] : [];

        foreach (['payer-action', 'approve'] as $gesucht) {
            foreach ($links as $link) {
                if (!is_array($link)) {
                    continue;
                }

                if ((string) ($link['rel'] ?? '') === $gesucht && is_string($link['href'] ?? null)) {
                    return (string) $link['href'];
                }
            }
        }

        return '';
    }

    /**
     * Die Anfrage, mit der PayPal eine Meldung bestätigt.
     *
     * Zusammengesetzt als Zeichenkette, damit `webhook_event` genau die
     * Bytes enthält, die angekommen sind. Siehe den Hinweis oben an der
     * Klasse — das ist der Fehler, der sich hier am teuersten einbaut, weil
     * er fast immer funktioniert.
     *
     * @param array<string, string> $headers
     */
    public static function verificationBody(array $headers, string $webhookId, string $rawBody): string
    {
        $felder = [
            'auth_algo' => Http::header($headers, 'paypal-auth-algo'),
            'cert_url' => Http::header($headers, 'paypal-cert-url'),
            'transmission_id' => Http::header($headers, 'paypal-transmission-id'),
            'transmission_sig' => Http::header($headers, 'paypal-transmission-sig'),
            'transmission_time' => Http::header($headers, 'paypal-transmission-time'),
            'webhook_id' => $webhookId,
        ];

        $teile = [];
        foreach ($felder as $name => $wert) {
            $teile[] = json_encode($name) . ':' . json_encode($wert);
        }

        $teile[] = '"webhook_event":' . $rawBody;

        return '{' . implode(',', $teile) . '}';
    }

    /**
     * Ist die Adresse des Zertifikats eine von PayPal?
     *
     * Geprüft wird sie, obwohl sie nur weitergegeben und nicht abgerufen
     * wird. Der Grund ist einfach: eine Kopfzeile, die ein Fremder setzt,
     * sollte nicht ungeprüft in eine Anfrage wandern, und wenn dort etwas
     * anderes als PayPal steht, ist die Meldung ohnehin keine von PayPal.
     */
    public static function certUrlLooksRight(string $url): bool
    {
        if (!str_starts_with($url, 'https://')) {
            return false;
        }

        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return $host === 'paypal.com' || str_ends_with($host, '.paypal.com');
    }

    /** @param array<string, string> $headers */
    private function verify(string $body, array $headers): bool
    {
        // Ein Rumpf, der kein JSON-Objekt ist, kann keine Meldung sein — und
        // würde eingesetzt die Prüfanfrage zerstören.
        if ($body === '' || !is_array(json_decode($body, true))) {
            return false;
        }

        foreach (['paypal-transmission-id', 'paypal-transmission-sig', 'paypal-transmission-time',
            'paypal-cert-url', 'paypal-auth-algo'] as $pflicht) {
            if (Http::header($headers, $pflicht) === '') {
                return false;
            }
        }

        if (!self::certUrlLooksRight(Http::header($headers, 'paypal-cert-url'))) {
            return false;
        }

        $antwort = Http::post(
            $this->host() . '/v1/notifications/verify-webhook-signature',
            self::verificationBody($headers, $this->wert('webhook_id'), $body),
            [
                'Authorization' => 'Bearer ' . $this->token(),
                'Content-Type' => 'application/json',
            ],
        );

        $daten = Http::json($antwort['body']);

        // Nur ein ausdrückliches SUCCESS zählt. Nicht "kein FAILURE" — bei
        // einer leeren oder unverständlichen Antwort ist nichts geprüft.
        return $antwort['status'] === 200
            && (string) ($daten['verification_status'] ?? '') === 'SUCCESS';
    }

    /**
     * @param array<string, mixed> $einzug
     */
    private function ausEinzug(string $ereignisId, array $einzug, string $zustand): ?PaymentEvent
    {
        $rechnung = (int) ($einzug['custom_id'] ?? 0);

        if ($rechnung <= 0) {
            // Kommt bei Rückzahlungen vor, die in PayPals Oberfläche von Hand
            // angelegt wurden: dort fehlt custom_id. Ohne Zuordnung wird
            // nichts gebucht — das muss dann von Hand nachgetragen werden.
            return null;
        }

        $betrag = is_array($einzug['amount'] ?? null) ? $einzug['amount'] : [];
        $waehrung = strtoupper((string) ($betrag['currency_code'] ?? 'EUR'));

        return new PaymentEvent(
            eventId: $ereignisId,
            provider: $this->id(),
            invoiceId: $rechnung,
            status: $zustand,
            amountCents: self::cents((string) ($betrag['value'] ?? '0'), $waehrung),
            currency: $waehrung,
            reference: (string) ($einzug['id'] ?? ''),
        );
    }

    /**
     * "12.90" zurück in 1290.
     *
     * Ohne Fließkomma: (int) round(12.90 * 100) ist zwar meistens 1290, aber
     * bei manchen Beträgen 1289. In Cent gerechnet gibt es dieses Problem
     * nicht, und genau deshalb rechnet das ganze Modul in Cent.
     */
    public static function cents(string $wert, string $currency): int
    {
        $wert = trim($wert);
        $minus = str_starts_with($wert, '-');
        $wert = ltrim($wert, '+-');

        $teile = explode('.', $wert, 2);
        $ganz = (int) preg_replace('/\D/', '', $teile[0] ?? '0');

        if (in_array(strtoupper($currency), ['HUF', 'JPY', 'TWD'], true)) {
            return $minus ? -$ganz : $ganz;
        }

        $bruch = substr((string) preg_replace('/\D/', '', $teile[1] ?? ''). '00', 0, 2);
        $summe = $ganz * 100 + (int) $bruch;

        return $minus ? -$summe : $summe;
    }

    /** Ein Zugangstoken. */
    private function token(): string
    {
        $antwort = Http::post(
            $this->host() . '/v1/oauth2/token',
            'grant_type=client_credentials',
            [
                'Authorization' => 'Basic ' . base64_encode(
                    $this->wert('client_id') . ':' . $this->wert('client_secret')
                ),
                'Content-Type' => 'application/x-www-form-urlencoded',
            ],
        );

        $token = Http::json($antwort['body'])['access_token'] ?? null;

        if ($antwort['status'] !== 200 || !is_string($token) || $token === '') {
            error_log('PayPal token failed: HTTP ' . $antwort['status']);

            throw new PaymentException(t('billing.provider_unreachable', ['name' => $this->label()]));
        }

        return $token;
    }

    private function host(): string
    {
        return ($this->settings['live'] ?? false) === true ? self::LIVE : self::SANDBOX;
    }

    private function wert(string $feld): string
    {
        $wert = $this->settings[$feld] ?? '';

        return is_string($wert) ? trim($wert) : '';
    }
}
