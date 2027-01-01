<?php
declare(strict_types=1);

namespace Sernuvio\Core;

/**
 * Bildschirme für die App: aus den Werten einer Seite der Oberfläche wird eine
 * Beschreibung aus Abschnitten, Zeilen, Formularen und Aktionen. Die App stellt
 * sie mit einem einzigen Baustein dar und braucht für eine neue Funktion kein
 * Update.
 *
 * Aufbau (beschrieben in docs/api.md, Abschnitt „Bildschirme der App“):
 *   Bildschirm  title, subtitle, poll, sections
 *   Abschnitt   title, footer, rows, form
 *   Zeile       type = fact | text | log | link | item | action
 *   Aktion      label, icon, path, kind, style, confirm, values, fields
 *
 * REGEL: Jeder Wert wird hier einzeln genannt, nie ein Datensatz durchgereicht.
 * Sonst reist die nächste Spalte mit einem Hash oder Geheimnis still mit.
 */
final class AppScreens
{
    use AppWebsiteScreens;
    use AppToolScreens;
    use AppServerScreens;
    use AppPanelScreens;
    use AppVmScreens;
    use AppSteamScreens;
    use AppContainerScreens;
    use AppAccountScreens;
    use AppDataScreens;

    // Bausteine -------------------------------------------------------------

    /** @param list<array<string, mixed>|null> $sections */
    private static function screen(string $title, array $sections, bool $poll = false, string $subtitle = ''): array
    {
        return ['title' => $title, 'subtitle' => $subtitle, 'poll' => $poll,
            'sections' => array_values(array_filter($sections, static fn (?array $s): bool
                => $s !== null && ($s['rows'] !== [] || $s['form'] !== null || $s['footer'] !== '')))];
    }

    /**
     * @param list<array<string, mixed>|null> $rows
     * @param array<string, mixed>|null $form Aktion, deren Felder gleich im Abschnitt stehen
     */
    private static function section(string $title, array $rows = [], string $footer = '', ?array $form = null): array
    {
        return ['title' => $title, 'rows' => array_values(array_filter($rows)), 'footer' => $footer,
            'form' => $form === [] ? null : $form];
    }

    private static function fact(string $label, string|int|float|null $value, string $tone = '', bool $mono = false): array
    {
        return ['type' => 'fact', 'label' => $label, 'value' => $value === null || $value === '' ? '–' : (string) $value,
            'tone' => $tone, 'mono' => $mono];
    }

    /**
     * Verlauf als Kurve. `text` steht für Apps, die Kurven noch nicht kennen.
     *
     * @param list<string> $labels Beschriftung je Punkt
     * @param array<string, list<float|int>> $series Name => Werte
     */
    private static function chart(array $labels, array $series, string $text): ?array
    {
        $reihen = [];
        foreach ($series as $name => $werte) {
            $reihen[] = ['label' => (string) $name, 'values' => array_map(floatval(...), array_values($werte))];
        }

        return count($labels) < 2 ? null : ['type' => 'chart', 'text' => $text, 'labels' => $labels, 'series' => $reihen];
    }

    /**
     * Rangliste mit Balken: der größte Wert füllt die Zeile.
     *
     * @param list<array{0: string, 1: int|float}> $werte
     * @return list<array<string, mixed>>
     */
    private static function ranking(array $werte): array
    {
        $hoechster = max([1, ...array_column($werte, 1)]);

        return array_map(static fn (array $w): array => self::fact($w[0], number_format((float) $w[1], 0, ',', '.'))
            + ['share' => round((float) $w[1] / $hoechster, 3)], $werte);
    }

    private static function text(string $text, string $tone = ''): ?array
    {
        return $text === '' ? null : ['type' => 'text', 'text' => $text, 'tone' => $tone];
    }

    /** Ausgabe eines Programms, höchstens das Ende: ein Protokoll kann Megabyte haben. */
    private static function log(string $text): ?array
    {
        $text = trim($text);
        if ($text === '') {
            return null;
        }

        return ['type' => 'log', 'text' => strlen($text) > 30000 ? '…' . mb_strcut($text, strlen($text) - 30000) : $text];
    }

    private static function link(string $label, string $path, string $icon = '', string $detail = '', string $badge = '',
        string $tone = ''): array
    {
        return ['type' => 'link', 'label' => $label, 'path' => $path, 'icon' => $icon, 'detail' => $detail,
            'badge' => $badge, 'tone' => $tone];
    }

    /** @param list<array<string, mixed>> $actions */
    private static function item(string $title, string $subtitle = '', string $badge = '', string $tone = '', array $actions = [],
        string $path = '', string $icon = ''): array
    {
        return ['type' => 'item', 'title' => $title, 'subtitle' => $subtitle, 'badge' => $badge, 'tone' => $tone,
            'icon' => $icon, 'path' => $path, 'actions' => array_values(array_filter($actions))];
    }

    /** Eine Aktion als eigene Zeile. @param array<string, mixed> $action */
    private static function button(array $action): ?array
    {
        return $action === [] ? null : ['type' => 'action'] + $action;
    }

    /**
     * Eine Aktion der Oberfläche. Steht ihre Adresse nicht auf der Liste der
     * Brücke, fällt sie weg: ein Knopf, der nur scheitern kann, hilft niemandem.
     *
     * @param array<string, mixed> $values feste Werte
     * @param list<array<string, mixed>|null> $fields was die App vorher abfragt
     */
    private static function act(string $label, string $path, array $values = [], array $fields = [], string $confirm = '',
        bool $destructive = false, string $icon = '', string $kind = 'post'): array
    {
        if (!AppBridge::allows($kind === 'download' ? 'GET' : 'POST', $path)) {
            error_log('Sernuvio: Aktion für die App fehlt auf der Liste: ' . $path);

            return [];
        }

        return ['label' => $label, 'path' => $path, 'kind' => $kind, 'icon' => $icon, 'confirm' => $confirm,
            'style' => $destructive ? 'destructive' : '', 'values' => (object) $values,
            'fields' => array_values(array_filter($fields))];
    }

    /** @param array<string, string> $query */
    private static function download(string $label, string $path, array $query = []): array
    {
        return self::act($label, $path, $query, icon: 'download', kind: 'download');
    }

    /** @param array<string, string>|list<string> $options Wert => Beschriftung */
    private static function field(string $name, string $label, string $type = 'text', mixed $value = '', string $hint = '',
        array $options = [], bool $required = false): array
    {
        $liste = [];
        foreach ($options as $wert => $text) {
            $liste[] = ['value' => (string) $wert, 'label' => (string) $text];
        }

        return ['name' => $name, 'label' => $label, 'type' => $type, 'hint' => $hint, 'required' => $required, 'options' => $liste,
            'value' => match ($type) {
                'toggle' => (bool) $value,
                'multi' => array_values(array_map(strval(...), (array) $value)),
                default => (string) $value,
            }];
    }

    /** Auswahl, deren Beschriftung unter $prefix . Wert steht. @param list<string> $values @return array<string, string> */
    private static function choices(array $values, string $prefix): array
    {
        $aus = [];
        foreach ($values as $wert) {
            $aus[$wert] = t($prefix . $wert);
        }

        return $aus;
    }

    private static function yesNo(bool $an): string
    {
        return t($an ? 'app.yes' : 'app.no');
    }

    /**
     * „belegt / Grenze“ einer Zeile aus QuotaTable.
     *
     * @param array<string, mixed> $zeile
     * @param string $einheit '' zählt Stück, 'bytes' und 'MB' sind Größen
     */
    private static function quota(string $label, array $zeile, string $einheit = ''): array
    {
        $zeige = static fn (int $n): string => $einheit === 'bytes' ? bytes_text($n)
            : number_format($n, 0, ',', '.') . ($einheit === '' ? '' : ' ' . $einheit);
        $grenze = (int) ($zeile['limit'] ?? 0);

        return self::fact($label, $zeige((int) ($zeile['used'] ?? 0)) . ' / ' . ($grenze === 0 ? t('plan.unlimited') : $zeige($grenze)),
            ($zeile['over'] ?? false) ? 'bad' : (($zeile['warn'] ?? false) ? 'warn' : ''));
    }

    /** NAME=Wert je Zeile. @param array<string, mixed> $env */
    private static function env(array $env): string
    {
        return implode("\n", array_map(static fn (string $name, mixed $wert): string => $name . '=' . $wert,
            array_map(strval(...), array_keys($env)), $env));
    }
}
