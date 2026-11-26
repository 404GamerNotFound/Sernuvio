<?php
declare(strict_types=1);

namespace Sernuvio\Payments;

/**
 * Der kleine HTTP-Teil, den die Zahlungsanbieter brauchen.
 *
 * Absichtlich klein und absichtlich eigen: die vorhandenen Aufrufe im
 * Projekt (PhpReleases, CmsCatalog) holen öffentliche Dateien ab und dürfen
 * dabei Umleitungen folgen. Hier gilt das Gegenteil.
 *
 * Drei Festlegungen, die nicht verhandelbar sind:
 *
 *   - **Keine Umleitungen.** Eine API, die umleitet, ist nicht die API.
 *     Würde man folgen, ließe sich ein Schlüssel im Authorization-Kopf an
 *     einen fremden Rechner schicken, indem man die Antwort unterwegs
 *     verbiegt.
 *   - **TLS wird geprüft.** Kein CURLOPT_SSL_VERIFYPEER => false, nie.
 *     Hier fließt Geld; wer die Prüfung abschaltet, hat das Verfahren
 *     nicht verstanden.
 *   - **Die Antwort wird begrenzt.** Ein Anbieter, der plötzlich hundert
 *     Megabyte schickt, soll den Speicher nicht füllen.
 *
 * Der Rumpf wird roh zurückgegeben, nicht entschlüsselt. Bei PayPal ist das
 * wesentlich: dort muss eine Meldung Byte für Byte so weitergegeben werden,
 * wie sie ankam.
 */
final class Http
{
    /** Vier Sekunden zum Verbinden, fünfzehn für alles. Zahlungen sind ein Dialog, kein Download. */
    private const CONNECT_TIMEOUT = 5;
    private const TIMEOUT = 20;
    private const MAX_BODY = 512 * 1024;

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string}
     * @throws PaymentException wenn die Verbindung gar nicht zustande kommt
     */
    public static function post(string $url, string $body, array $headers): array
    {
        return self::send('POST', $url, $body, $headers);
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string}
     */
    public static function get(string $url, array $headers): array
    {
        return self::send('GET', $url, null, $headers);
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string}
     */
    private static function send(string $verfahren, string $url, ?string $body, array $headers): array
    {
        if (!function_exists('curl_init')) {
            throw new PaymentException(t('billing.curl_missing'));
        }

        if (!str_starts_with($url, 'https://')) {
            // Zugangsdaten über eine ungesicherte Verbindung: nein.
            throw new PaymentException(t('billing.insecure_endpoint'));
        }

        $curl = curl_init($url);
        if ($curl === false) {
            throw new PaymentException(t('billing.request_failed'));
        }

        $kopf = [];
        foreach ($headers as $name => $wert) {
            $kopf[] = $name . ': ' . $wert;
        }

        $inhalt = '';
        $optionen = [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'Sernuvio',
            CURLOPT_HTTPHEADER => $kopf,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $teil) use (&$inhalt): int {
                $inhalt .= $teil;

                return strlen($inhalt) > self::MAX_BODY ? 0 : strlen($teil);
            },
        ];

        if ($verfahren === 'POST') {
            $optionen[CURLOPT_POST] = true;
            $optionen[CURLOPT_POSTFIELDS] = (string) $body;
        }

        curl_setopt_array($curl, $optionen);

        $ok = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $fehler = curl_errno($curl);
        curl_close($curl);

        // Abbruch durch die Größenbremse zählt nicht als Fehler, solange ein
        // Status da ist — dann hat der Anbieter mehr geschickt als erwartet,
        // und der Aufrufer merkt es beim Auswerten.
        if ($ok === false && $status === 0) {
            // Die curl-Nummer gehört ins Protokoll, nicht in die Meldung: dem
            // Kunden sagt eine 6 nichts, dem Administrator im Protokoll sagt
            // sie, ob der Name nicht auflösbar war oder die Zeit abgelaufen ist.
            error_log('Sernuvio Zahlungsanbieter nicht erreichbar: curl ' . $fehler
                . ' (' . parse_url($url, PHP_URL_HOST) . ')');

            throw new PaymentException(t('billing.request_failed'));
        }

        return ['status' => $status, 'body' => $inhalt];
    }

    /**
     * Die Kopfzeilen einer eingehenden Anfrage, Namen klein geschrieben.
     *
     * Webserver schreiben Kopfzeilen unterschiedlich — Stripe-Signature,
     * HTTP_STRIPE_SIGNATURE, stripe-signature. Wer sich auf eine Schreibweise
     * verlässt, hat einen Fehler, der erst beim Umzug auf einen anderen
     * Webserver auffällt.
     *
     * @param array<string, mixed> $server
     * @return array<string, string>
     */
    public static function normalizeHeaders(array $server): array
    {
        $aus = [];
        foreach ($server as $name => $wert) {
            if (!is_string($name) || !is_scalar($wert)) {
                continue;
            }

            if (str_starts_with($name, 'HTTP_')) {
                $name = substr($name, 5);
            } elseif (!in_array($name, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true)) {
                continue;
            }

            $aus[strtolower(str_replace('_', '-', $name))] = (string) $wert;
        }

        return $aus;
    }

    /** @param array<string, string> $headers */
    public static function header(array $headers, string $name): string
    {
        $klein = strtolower($name);

        foreach ($headers as $vorhanden => $wert) {
            if (strtolower((string) $vorhanden) === $klein) {
                return (string) $wert;
            }
        }

        return '';
    }

    /**
     * Einen Betrag in ganzen Cent als Zeichenkette mit Dezimaltrennzeichen.
     *
     * PayPal will "12.90", nicht 1290. Gerechnet wird mit intdiv und Modulo,
     * nicht über Fließkomma: 1290/100 ist in Fließkomma nicht genau 12.9, und
     * number_format würde den Fehler nur verstecken.
     */
    public static function decimal(int $cents, string $currency): string
    {
        // Währungen ohne Nachkommastellen. Bei ihnen ist der "Cent" schon die
        // Einheit selbst, und ein Punkt im Betrag wird abgelehnt.
        $ohneNachkomma = ['HUF', 'JPY', 'TWD'];
        $vorzeichen = $cents < 0 ? '-' : '';
        $betrag = abs($cents);

        if (in_array(strtoupper($currency), $ohneNachkomma, true)) {
            return $vorzeichen . (string) $betrag;
        }

        return $vorzeichen . (string) intdiv($betrag, 100)
            . '.' . str_pad((string) ($betrag % 100), 2, '0', STR_PAD_LEFT);
    }

    /** @return array<string, mixed> */
    public static function json(string $body): array
    {
        $daten = json_decode($body, true);

        return is_array($daten) ? $daten : [];
    }
}
