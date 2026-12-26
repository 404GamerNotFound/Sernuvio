<?php
declare(strict_types=1);

namespace Sernuvio\Core;

/** Liefert Symbole als Inline-SVG. Quelle: resources/icons.php (Bootstrap Icons, MIT). */
final class Icons
{
    /** @var array<string, string>|null */
    private static ?array $map = null;

    public static function render(string $name, string $classes = ''): string
    {
        $body = self::map()[$name] ?? null;
        if ($body === null) {
            return '';
        }

        $class = trim('bi ' . $classes);

        return '<svg class="' . htmlspecialchars($class, ENT_QUOTES) . '" width="16" height="16"'
            . ' viewBox="0 0 16 16" fill="currentColor" aria-hidden="true" focusable="false">'
            . $body . '</svg>';
    }

    /** Symbol eines Plugins. Ein vorhandenes wird nicht ersetzt. */
    public static function add(string $name, string $body): void
    {
        self::$map = self::map() + [$name => $body];
    }

    public static function exists(string $name): bool
    {
        return isset(self::map()[$name]);
    }

    /** @return array<string, string> */
    private static function map(): array
    {
        if (self::$map === null) {
            $file = App::root() . '/resources/icons.php';
            self::$map = is_file($file) ? require $file : [];
        }

        return self::$map;
    }
}
