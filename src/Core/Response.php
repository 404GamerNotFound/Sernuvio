<?php
declare(strict_types=1);

namespace Sernuvio\Core;

final class Response
{
    /**
     * Eine JSON-Antwort für die Abrufe der Oberfläche: nie zwischengespeichert
     * (darin stehen Protokolle, Zustände, Token), nie als etwas anderes
     * gedeutet, ungültiges UTF-8 ersetzt statt die ganze Antwort zu verlieren.
     *
     * @param array<string, mixed>|list<mixed> $daten
     */
    public static function json(array $daten, int $status = 200): void
    {
        if (AppBridge::active()) {
            AppBridge::json($daten, $status);
        }
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');

        echo json_encode($daten, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * Weiterleitung auf eine der eigenen Webseiten (Anmeldung ins WordPress-
     * Backend). http ist hier erlaubt — eine Webseite ohne Zertifikat gibt es —,
     * aber nur zu einem Namen, den das Panel dieser Webseite selbst zuordnet.
     * Sonst würde aus einer Einstellung in der Datenbank der Webseite eine
     * offene Weiterleitung des Panels.
     *
     * @param list<string> $erlaubteHosts
     */
    public static function toWebsite(string $url, array $erlaubteHosts): never
    {
        $teile = parse_url($url);
        $host = strtolower((string) ($teile['host'] ?? ''));

        if (preg_match('/[\x00-\x20\x7f]/', $url) === 1 || !in_array($teile['scheme'] ?? '', ['http', 'https'], true)
            || !in_array($host, array_map('strtolower', $erlaubteHosts), true) || isset($teile['user']) || isset($teile['pass'])) {
            self::redirect('/');
        }
        if (AppBridge::active()) {
            AppBridge::finish('', $url);
        }

        header('Location: ' . $url);
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        exit;
    }

    /** Leitet weiter und beendet die Ausführung. */
    public static function redirect(string $location): never
    {
        if (AppBridge::active()) {
            AppBridge::finish($location);
        }
        header('Location: ' . (self::isLocalPath($location) ? $location : '/'));
        exit;
    }

    /**
     * Weiterleitung auf die Bezahlseite eines Anbieters.
     *
     * Die Ausnahme von der Regel unten — und sie ist eng gefasst. Ein Kunde
     * muss zum Bezahlen zu Stripe oder PayPal, aber eine Umleitung nach
     * außen ist genau der Weg, über den eine nachgemachte Bezahlseite
     * eingeschoben würde. Deshalb drei Bedingungen, alle gleichzeitig:
     *
     *   - https, nicht http
     *   - ein Rechnername, der zu dem Anbieter gehört, den man gerade
     *     bezahlt — die Liste gibt der Gateway selbst an
     *   - keine Steuerzeichen in der Adresse
     *
     * Die Adresse kommt aus der Antwort des Anbieters auf eine
     * TLS-geprüfte, mit Schlüssel angemeldete Anfrage. Sie ist also schon
     * vertrauenswürdig; die Prüfung hier ist das zweite Schloss.
     *
     * @param list<string> $erlaubteHosts
     */
    public static function external(string $url, array $erlaubteHosts): never
    {
        if (!self::isProviderUrl($url, $erlaubteHosts)) {
            self::redirect('/');
        }
        if (AppBridge::active()) {
            AppBridge::finish('', $url);
        }

        header('Location: ' . $url);
        exit;
    }

    /** @param list<string> $erlaubteHosts */
    public static function isProviderUrl(string $url, array $erlaubteHosts): bool
    {
        if (!str_starts_with($url, 'https://') || preg_match('/[\x00-\x1f\x7f]/', $url) === 1) {
            return false;
        }

        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host === '') {
            return false;
        }

        foreach ($erlaubteHosts as $erlaubt) {
            $erlaubt = strtolower($erlaubt);

            // Gleich oder eine Unterdomain davon. Nicht str_ends_with allein:
            // "paypal.com.beispiel.invalid" endet nicht auf ".paypal.com",
            // aber "boesepaypal.com" würde auf "paypal.com" enden.
            if ($host === $erlaubt || str_ends_with($host, '.' . $erlaubt)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Sernuvio leitet ausschließlich innerhalb der eigenen Oberfläche weiter.
     * Deshalb muss jedes Ziel ein Pfad dieser Installation sein.
     *
     * Entscheidend ist das zweite Zeichen: "//fremder-host/pfad" ist für den
     * Browser eine protokollrelative Adresse und führt vom Server weg, obwohl
     * die Zeichenkette wie ein Pfad aussieht. Dasselbe gilt für "/\host",
     * weil Browser den umgekehrten Schrägstrich hier wie einen normalen lesen.
     */
    public static function isLocalPath(string $path): bool
    {
        if ($path === '' || $path[0] !== '/') {
            return false;
        }

        if (isset($path[1]) && ($path[1] === '/' || $path[1] === '\\')) {
            return false;
        }

        return preg_match('/[\x00-\x1f\x7f]/', $path) !== 1;
    }
}
