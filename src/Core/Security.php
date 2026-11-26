<?php
declare(strict_types=1);

namespace Sernuvio\Core;

/**
 * Schutzmaßnahmen, die für jede Antwort gelten: Sicherheitskopfzeilen, der
 * Einmalwert für das eingebettete Skript im Kopf und die Frage, ob die
 * Anfrage verschlüsselt angekommen ist.
 *
 * Die Erkennung ist bewusst nachsichtig: Sernuvio läuft auch im Klartext,
 * etwa hinter einem Proxy, der die Verschlüsselung übernimmt, oder in einem
 * WireGuard-Netz, in dem die Strecke schon geschützt ist. Ein hart gesetztes
 * `secure` am Sitzungs-Cookie würde die Anmeldung dort unmöglich machen —
 * deshalb entscheidet die Konfiguration, und die Vorgabe erkennt selbst.
 */
final class Security
{
    private static string $nonce = '';

    /** Einmalwert für das Skript im Kopf. Gleicher Wert in Kopfzeile und Seite. */
    public static function nonce(): string
    {
        if (self::$nonce === '') {
            self::$nonce = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
        }

        return self::$nonce;
    }

    /**
     * Kam die Anfrage über TLS? Geprüft wird, was der Webserver sagt; ein
     * weitergeleitetes Protokoll gilt nur, wenn ausdrücklich ein Proxy
     * davorsteht (`auth.trust_forwarded_for`). Sonst denkt sich jeder eine
     * Kopfzeile aus und das Cookie wäre plötzlich an `secure` gebunden.
     */
    public static function isHttps(): bool
    {
        $https = strtolower(trim((string) ($_SERVER['HTTPS'] ?? '')));

        if ($https !== '' && $https !== 'off') {
            return true;
        }

        if ((int) ($_SERVER['SERVER_PORT'] ?? 0) === 443) {
            return true;
        }

        if ((bool) App::config('auth.trust_forwarded_for', false)) {
            $weiter = strtolower(trim((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')));

            if ($weiter !== '') {
                return trim(explode(',', $weiter)[0]) === 'https';
            }
        }

        return false;
    }

    /**
     * Soll das Sitzungs-Cookie `secure` tragen?
     *
     * 'auto' (Vorgabe) richtet sich nach der Anfrage. true erzwingt es —
     * richtig, wenn das Panel ausschließlich über TLS erreichbar ist, auch
     * wenn ein Proxy davorsteht. false schaltet es ab.
     */
    public static function cookieSecure(): bool
    {
        $wert = App::config('auth.cookie_secure', 'auto');

        if (is_bool($wert)) {
            return $wert;
        }

        return self::isHttps();
    }

    /**
     * Die Kopfzeilen jeder Antwort.
     *
     * Die Inhaltsregel (CSP) ist auf das zugeschnitten, was die Oberfläche
     * wirklich braucht: eigene Dateien, das eingebettete Skript im Kopf über
     * seinen Einmalwert, und `style`-Attribute in den Vorlagen. Fremde
     * Quellen gibt es nicht — alles, auch Bootstrap, liegt mit im Projekt.
     */
    public static function sendHeaders(?string $gameSocket = null): void
    {
        if (headers_sent()) {
            return;
        }

        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');

        if ((bool) App::config('security.frame_deny', true)) {
            header('X-Frame-Options: DENY');
        }

        if ((bool) App::config('security.csp', true)) {
            header('Content-Security-Policy: ' . self::csp($gameSocket));
        }

        // Nur wo TLS wirklich anliegt und nur auf Wunsch: ein selbst
        // ausgestelltes Panel-Zertifikat plus HSTS sperrt den Zugang aus,
        // sobald es abläuft oder ersetzt wird.
        $hsts = (int) App::config('security.hsts_seconds', 0);

        if ($hsts > 0 && self::isHttps()) {
            header('Strict-Transport-Security: max-age=' . $hsts);
        }
    }

    public static function csp(?string $gameSocket = null): string
    {
        $eigene = (string) App::config('security.csp_policy', '');

        if (trim($eigene) !== '') {
            return str_replace('{nonce}', self::nonce(), trim($eigene));
        }

        $connect = "connect-src 'self'";
        if ($gameSocket !== null && preg_match('#^wss://[a-z0-9.-]+(?::[0-9]{1,5})?$#iD', $gameSocket) === 1) {
            $connect .= ' ' . $gameSocket;
        }

        return implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'nonce-" . self::nonce() . "'",
            // style-Attribute in den Vorlagen (Breite von Balken und Feldern)
            // lassen sich nicht über einen Einmalwert freigeben.
            "style-src 'self' 'unsafe-inline'",
            "img-src 'self' data:",
            "font-src 'self'",
            $connect,
            "form-action 'self'",
            "base-uri 'self'",
            "frame-ancestors 'none'",
            "object-src 'none'",
        ]);
    }
}
