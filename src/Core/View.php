<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

final class View
{
    private static string $root = '';

    public static function configure(string $root): void
    {
        self::$root = $root;
    }

    /**
     * Rendert ein Template innerhalb eines Layouts.
     * @param array<string, mixed> $data
     * @param string $layout Name des Layouts in templates/, z. B. "layout" oder "layout-plain"
     */
    public static function render(string $template, array $data = [], string $layout = 'layout'): void
    {
        if (AppBridge::active()) {
            AppBridge::view($template, $data);
        }
        $content = self::capture(self::path($template), $data);
        // Die fertige Seite gewinnt immer. Andersherum erschien der Inhalt einer bearbeiteten Datei ungefiltert an ihrer Stelle
        echo self::capture(self::path($layout), ['content' => $content] + $data);
    }

    /**
     * Rendert ein Teil-Template und liefert das Ergebnis als Zeichenkette.
     * @param array<string, mixed> $data
     */
    public static function partial(string $template, array $data = []): string
    {
        return self::capture(self::path($template), $data);
    }

    private static function path(string $template): string
    {
        // Vorlage eines Plugins: @kennung/name
        if (preg_match('#^@([a-z][a-z0-9-]*)/([A-Za-z0-9_/-]+)$#D', $template, $m) === 1 && ($plugin = Plugins::get($m[1])) !== null) {
            return $plugin->path('templates/' . $m[2] . '.php');
        }
        // Nur einfache Namen und Unterordner zulassen, keine Pfadwechsel
        if (preg_match('#^[A-Za-z0-9_/-]+$#', $template) !== 1 || str_contains($template, '..')) {
            throw new RuntimeException('Ungültiger Template-Name: ' . $template);
        }

        return self::$root . '/templates/' . $template . '.php';
    }

    /** @param array<string, mixed> $data */
    /**
     * Ein Template einlesen und ausgeben.
     *
     * Die beiden eigenen Variablen heißen bewusst so sperrig: extract() lässt
     * vorhandene Namen stehen (EXTR_SKIP), ein Template mit einer Variablen
     * namens $file bekäme sonst still den Pfad des Templates statt des
     * übergebenen Werts. Das sucht man lange.
     *
     * @param array<string, mixed> $sernuvioData
     */
    private static function capture(string $sernuvioTemplateFile, array $sernuvioData): string
    {
        if (!is_file($sernuvioTemplateFile)) {
            throw new RuntimeException('Template nicht gefunden: ' . $sernuvioTemplateFile);
        }

        extract($sernuvioData, EXTR_SKIP);
        ob_start();
        require $sernuvioTemplateFile;

        return (string) ob_get_clean();
    }
}
