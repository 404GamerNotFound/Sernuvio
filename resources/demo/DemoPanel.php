<?php
declare(strict_types=1);

/**
 * The public exhibition is a separate application. No autoloader, no production config,
 * no database, no root helper, no actual controller, no plugin and no PHP session.
 * The same immutable fixture data is returned for every visitor.
 */
final class DemoPanel
{
    public const LANGUAGES = ['de' => 'Deutsch', 'en' => 'English', 'es' => 'Español', 'fr' => 'Français'];
    private static string $lang = 'en';
    private static array $messages = [];
    private static array $icons = [];

    public static function enabled(string $root): bool
    {
        $file = $root . '/.demo-enabled';
        clearstatcache(true, $file);
        return !is_link($file) && is_file($file) && @file_get_contents($file, false, null, 0, 9) === "enabled\n";
    }

    public static function serve(string $root): void
    {
        // Header, query and request body cannot enable the demo.
        self::headers();
        $locale = $_GET['lang'] ?? null;
        if (!is_string($locale) || !isset(self::LANGUAGES[$locale])) {
            $locale = strtolower(substr((string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? 'en'), 0, 2));
        }
        self::$lang = isset(self::LANGUAGES[$locale]) ? $locale : 'en';
        self::$messages = require $root . '/lang/' . self::$lang . '.php';
        self::$icons = require $root . '/icons.php';
        $version = trim((string) file_get_contents($root . '/version.txt'));
        require $root . '/DemoData.php';
        $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = parse_url($uri, PHP_URL_PATH);
        $path = is_string($path) && $path !== '' ? $path : '/';
        $path = $path === '/' ? $path : rtrim($path, '/');
        $site = null;
        $siteId = null;
        $tab = 'overview';
        $data = [];
        $sites = DemoData::sites();
        $pages = DemoData::pages();
        $sections = DemoData::sections();
        $type = 'notice';
        $title = t('demo.mode');
        $notice = '';
        $noticeTone = 'warning';

        if (!self::enabled($root)) {
            http_response_code(503);
            header('Retry-After: 3600');
            $notice = t('demo.disabled');
            $type = 'disabled';
        } elseif (!in_array($method, ['GET', 'HEAD'], true)) {
            // Deliberately do not read form data, POST fields, files, authentication or JSON.
            // Even a direct request to a known productive URL lands here, with no side effects.
            http_response_code(403);
            $notice = t('demo.simulated');
        } elseif ($path === '/') {
            $type = 'dashboard';
            $title = t('nav.dashboard');
        } elseif ($path === '/websites') {
            $type = 'websites';
            $title = t('nav.websites');
        } elseif (preg_match('~^/websites/([1-9][0-9]*)(?:/([a-z]+))?$~D', $path, $match) === 1 && isset($sites[(int) $match[1]])) {
            $siteId = (int) $match[1];
            $site = $sites[$siteId];
            $tab = $match[2] ?? ($_GET['tab'] ?? 'overview');
            if (is_string($tab) && ($tab === 'overview' || isset($sections[$tab]))) {
                $type = 'website';
                $title = $site['name'];
                if ($tab !== 'overview') { $data = DemoData::section($site, $tab); }
            } else {
                http_response_code(404);
                $notice = t('demo.not_available');
                $site = null;
                $siteId = null;
                $tab = 'overview';
            }
        } elseif (isset($pages[$path])) {
            $type = 'table';
            $title = t($pages[$path][2]);
            $data = DemoData::page($path);
        } else {
            // No fallback to a real application, including /api, /phpmyadmin and /terminal.
            http_response_code(404);
            $notice = t('demo.not_available');
        }
        if ($method === 'HEAD') { return; }
        require $root . '/layout.php';
    }

    private static function headers(): void
    {
        header('Content-Type: text/html; charset=UTF-8');
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex, nofollow');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: no-referrer');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
        header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; connect-src 'none'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'; object-src 'none'");
    }

    public static function language(): string { return self::$lang; }
    public static function translate(string $key): string { return (string) (self::$messages[$key] ?? $key); }
    public static function icon(string $key): string
    {
        // Icon definitions come exclusively from the shipped Bootstrap icon catalogue.
        $body = self::$icons[$key] ?? '';
        return $body === '' ? '' : '<svg class="bi" width="16" height="16" viewBox="0 0 16 16" fill="currentColor" aria-hidden="true">' . $body . '</svg>';
    }
}

function e(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function t(string $key): string { return DemoPanel::translate($key); }
function icon(string $key): string { return DemoPanel::icon($key); }
function languageName(): string { return DemoPanel::LANGUAGES[DemoPanel::language()]; }
/** Only paths authored by the demo are passed here. Language is an enumerated value. */
function url(string $path, ?string $lang = null): string { return $path . '?lang=' . rawurlencode($lang ?? DemoPanel::language()); }
