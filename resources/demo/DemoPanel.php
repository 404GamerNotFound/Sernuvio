<?php
declare(strict_types=1);

/**
 * Die öffentliche Demo: gibt fertige Seiten aus dem Ordner views aus, sonst nichts.
 *
 * Kein Autoloader, keine Einstellungen des Panels, keine Datenbank, keine Sitzung, kein Cookie, kein Controller.
 * Aus einer Anfrage zählen nur Methode, Pfad und zwei bekannte Angaben (Sprache, Ansicht). Daraus entsteht eine
 * Prüfsumme, und nur unter ihr wird gesucht: Ein Pfad aus der Anfrage erreicht das Dateisystem nie.
 */
final class DemoPanel
{
    public const LANGUAGES = ['de', 'en', 'es', 'fr'];
    private const MAX_URI = 600;

    public static function enabled(string $root): bool
    {
        $file = $root . '/.demo-enabled';
        clearstatcache(true, $file);

        return !is_link($file) && is_file($file) && @file_get_contents($file, false, null, 0, 9) === "enabled\n";
    }

    public static function serve(string $root): void
    {
        self::headers();
        $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $lang = self::language();
        if (!self::enabled($root)) {
            header('Retry-After: 3600');
            self::message($root, 503, 'demo.disabled', $lang);
            return;
        }
        if (!in_array($method, ['GET', 'HEAD'], true)) {
            // Formulardaten, Dateien und Anmeldungen werden absichtlich nicht gelesen
            header('Allow: GET, HEAD');
            self::message($root, 403, 'demo.simulated', $lang);
            return;
        }
        $file = self::view($root, $uri, $lang);
        if ($file === null) {
            self::message($root, 404, 'demo.not_available', $lang);
            return;
        }
        $tag = '"' . substr(basename($file), 0, 16) . '-' . dechex((int) filemtime($file)) . '"';
        header('ETag: ' . $tag);
        header('Vary: Accept-Encoding, Accept-Language');
        if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $tag) {
            http_response_code(304);
            return;
        }
        if ($method === 'HEAD') {
            return;
        }
        $body = (string) file_get_contents($file);
        // Gepackt abgelegt: So kostet eine Seite den Server fast nichts
        if (preg_match('~(?:^|[\s,])gzip(?:\s*;\s*q=(?:1|0\.[0-9]*[1-9]))?\s*(?:,|$)~', (string) ($_SERVER['HTTP_ACCEPT_ENCODING'] ?? '')) === 1
            && !filter_var(ini_get('zlib.output_compression'), FILTER_VALIDATE_BOOL)) {
            header('Content-Encoding: gzip');
            header('Content-Length: ' . strlen($body));
            echo $body;
            return;
        }
        echo gzdecode($body);
    }

    /** Die Datei zur Anfrage oder null. Nur Adressen, die es beim Bauen gab. */
    private static function view(string $root, string $uri, string $lang): ?string
    {
        if (strlen($uri) > self::MAX_URI || preg_match('~^/[\x21-\x7e]*$~D', $uri) !== 1) {
            return null;
        }
        $path = (string) parse_url($uri, PHP_URL_PATH);
        $path = $path === '/' ? '/' : rtrim($path, '/');
        if (preg_match('~^(?:/|(?:/[A-Za-z0-9_.@-]+)+)$~D', $path) !== 1 || preg_match('~/\.~', $path) === 1) {
            return null;
        }
        $query = $_GET;
        $customer = ($query['view'] ?? '') === 'customer';
        unset($query['lang'], $query['view'], $query['refresh'], $query['fresh']);
        foreach ($query as $value) {
            if (!is_string($value)) {
                return null;
            }
        }
        ksort($query);
        $route = $lang . '|' . $path . ($query === [] ? '' : '?' . http_build_query($query));
        foreach ($customer ? ['customer', 'guest'] : ['admin', 'guest'] as $role) {
            $file = $root . '/views/' . hash('sha256', $role . '|' . $route) . '.gz';
            if (is_file($file) && !is_link($file)) {
                return $file;
            }
        }

        return null;
    }

    private static function language(): string
    {
        $lang = $_GET['lang'] ?? null;
        if (!is_string($lang) || !in_array($lang, self::LANGUAGES, true)) {
            $lang = strtolower(substr((string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? 'en'), 0, 2));
        }

        return in_array($lang, self::LANGUAGES, true) ? $lang : 'en';
    }

    private static function message(string $root, int $code, string $key, string $lang): void
    {
        http_response_code($code);
        header('Cache-Control: no-store');
        $texts = json_decode((string) @file_get_contents($root . '/texts.json'), true);
        $text = static fn (string $k): string => htmlspecialchars((string) ($texts[$lang][$k] ?? 'Demo'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
            return;
        }
        echo '<!doctype html><html lang="', $lang, '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow">',
            '<title>', $text('demo.mode'), ' · Sernuvio</title><link rel="stylesheet" href="/assets/vendor/bootstrap.min.css"><link rel="stylesheet" href="/assets/app.css"><script src="/assets/demo-theme.js"></script></head>',
            '<body><div class="sv-auth"><div class="sv-auth-card"><div class="card"><div class="card-body text-center"><h1 class="h5">', $text('demo.mode'), '</h1><p class="text-secondary">', $text($key), '</p>',
            $code === 503 ? '' : '<a class="btn btn-primary" href="/?lang=' . $lang . '">' . $text('demo.back') . '</a>', '</div></div></div></div></body></html>';
    }

    private static function headers(): void
    {
        header_remove('X-Powered-By');
        header('Content-Type: text/html; charset=UTF-8');
        // Zwischenspeichern ja, aber nie ohne Rückfrage: Abschalten wirkt sofort
        header('Cache-Control: no-cache');
        header('X-Robots-Tag: noindex, nofollow');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: no-referrer');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()');
        header('Cross-Origin-Opener-Policy: same-origin');
        header('Cross-Origin-Resource-Policy: same-origin');
        // Formulare und Abrufe sperrt der Browser selbst: Was jemand eintippt, verlässt seinen Rechner nicht
        header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self'; connect-src 'none'; form-action 'none'; base-uri 'none'; frame-ancestors 'none'; object-src 'none'");
        if (($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off') {
            header('Strict-Transport-Security: max-age=31536000');
        }
    }
}
