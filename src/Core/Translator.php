<?php
declare(strict_types=1);

namespace Sernuvio\Core;

/**
 * Übersetzungen über Schlüssel wie "nav.websites". Sprache: Session, dann Cookie,
 * dann Browser-Einstellung (Accept-Language), sonst Deutsch.
 */
final class Translator
{
    /** Unterstützte Sprachen mit ihrem Namen in der jeweiligen Sprache. */
    public const SUPPORTED = [
        'de' => 'Deutsch',
        'en' => 'English',
        'es' => 'Español',
        'fr' => 'Français',
    ];

    private const DEFAULT_LOCALE = 'de';
    private const COOKIE = 'sernuvio_lang';

    private static ?string $locale = null;

    /** @var array<string, array<string, string>> */
    private static array $cache = [];

    /** @var array<string, array<string, string>> Texte der Plugins, je Sprache */
    private static array $extra = [];

    /** @var array<string, \Closure(): string> Schlüssel, deren Text ein Plugin liefert */
    private static array $alias = [];

    public static function locale(): string
    {
        return self::$locale ??= self::detect();
    }

    /** Sprache nur für diesen Prozess, ohne Sitzung und Cookie. Für Texte aus dem Planer. */
    public static function use(string $locale): void
    {
        if (isset(self::SUPPORTED[$locale])) {
            self::$locale = $locale;
        }
    }

    /** Setzt die Sprache für Session und Cookie. Liefert false bei unbekannter Sprache. */
    public static function set(string $locale): bool
    {
        if (!isset(self::SUPPORTED[$locale])) {
            return false;
        }

        self::$locale = $locale;
        $_SESSION['_locale'] = $locale;
        setcookie(self::COOKIE, $locale, [
            'expires' => time() + 60 * 60 * 24 * 365,
            'path' => '/',
            'secure' => Security::cookieSecure(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        return true;
    }

    /** @param array<string, scalar> $params Platzhalter im Text, z. B. ":code" */
    public static function translate(string $key, array $params = []): string
    {
        $text = self::messages(self::locale())[$key]
            ?? self::messages(self::DEFAULT_LOCALE)[$key]
            ?? self::extra($key)
            ?? (isset(self::$alias[$key]) ? (self::$alias[$key])() : $key);

        foreach ($params as $name => $value) {
            $text = str_replace(':' . $name, (string) $value, $text);
        }

        return $text;
    }

    /** Die Sprache beim nächsten Text neu bestimmen. */
    public static function reset(): void
    {
        self::$locale = null;
    }

    /** Texte eines Plugins, unter seinem Präfix. @param array<string, mixed> $texts */
    public static function add(string $locale, string $prefix, array $texts): void
    {
        foreach ($texts as $key => $text) {
            self::$extra[$locale][$prefix . $key] = (string) $text;
        }
    }

    /** @param \Closure(): string $text */
    public static function alias(string $key, \Closure $text): void
    {
        self::$alias[$key] = $text;
    }

    public static function has(string $key): bool
    {
        return self::extra($key) !== null;
    }

    /** Text eines Plugins; fehlt die Sprache, dann Englisch, dann die erste vorhandene. */
    private static function extra(string $key): ?string
    {
        foreach ([self::locale(), 'en', ...array_keys(self::$extra)] as $locale) {
            if (isset(self::$extra[$locale][$key])) {
                return self::$extra[$locale][$key];
            }
        }

        return null;
    }

    /** Sprache auf der Kommandozeile: SERNUVIO_LANG, sonst die Wahl aus install.sh, sonst Englisch. */
    public static function cliLocale(): string
    {
        return str_starts_with(getenv('SERNUVIO_LANG') ?: (string) @file_get_contents('/etc/sernuvio/language', false, null, 0, 8), 'de') ? 'de' : 'en';
    }

    /** Text eines Programms unter bin/, ohne Eintrag in den Sprachdateien. */
    public static function cli(string $en, string $de): string
    {
        return self::cliLocale() === 'de' ? $de : $en;
    }

    private static function detect(): string
    {
        foreach ([$_SESSION['_locale'] ?? null, $_COOKIE[self::COOKIE] ?? null] as $candidate) {
            if (is_string($candidate) && isset(self::SUPPORTED[$candidate])) {
                return $candidate;
            }
        }

        foreach (explode(',', (string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '')) as $part) {
            $code = strtolower(substr(trim(explode(';', $part)[0]), 0, 2));
            if (isset(self::SUPPORTED[$code])) {
                return $code;
            }
        }

        return self::DEFAULT_LOCALE;
    }

    /** @return array<string, string> */
    private static function messages(string $locale): array
    {
        if (!isset(self::$cache[$locale])) {
            $file = App::root() . '/lang/' . $locale . '.php';
            self::$cache[$locale] = is_file($file) ? require $file : [];
        }

        return self::$cache[$locale];
    }
}
