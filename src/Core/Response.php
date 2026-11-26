<?php
declare(strict_types=1);

namespace Sernuvio\Core;

final class Response
{
    /** Leitet weiter und beendet die Ausführung. */
    public static function redirect(string $location): never
    {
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
            header('Location: /');
            exit;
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
