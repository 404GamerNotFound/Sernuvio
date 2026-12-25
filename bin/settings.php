<?php
declare(strict_types=1);

/**
 * Betriebseinstellungen von der Kommandozeile: dieselben Werte wie unter
 * Einstellungen → Betrieb. Gedacht für Hosting-Knoten, die keine eigene
 * Oberfläche haben, und als Rückweg, wenn eine Einstellung den Zugang stört.
 *
 *   php bin/settings.php                          alle Werte, * = geändert
 *   php bin/settings.php --set backups.hour=2     Wert setzen (Einheit wie in der Oberfläche)
 *   php bin/settings.php --reset backups.hour     zurück auf die Vorgabe
 *   php bin/settings.php --reset-all              alles zurück auf die Vorgabe
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use Sernuvio\Core\App;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\PanelOptions;

App::init(dirname(__DIR__));

$aktion = $argv[1] ?? '';
$angabe = $argv[2] ?? '';
$geaendert = [];

if ($aktion === '--set' && str_contains($angabe, '=')) {
    [$key, $eingabe] = explode('=', $angabe, 2);
    $form = PanelOptions::definition($key);
    $wert = $form === null ? null : PanelOptions::parse($form, $eingabe);
    if ($wert === null) {
        fwrite(STDERR, $form === null ? "Unbekannte Einstellung: $key\n" : "Ungültiger Wert für $key: $eingabe\n");
        exit(1);
    }
    $geaendert = PanelOptions::save([$key => $wert]);
} elseif ($aktion === '--reset' && PanelOptions::definition($angabe) !== null) {
    $geaendert = PanelOptions::reset([$angabe]);
} elseif ($aktion === '--reset-all') {
    $geaendert = PanelOptions::reset(array_merge(...array_map(array_keys(...), array_values(PanelOptions::GROUPS))));
} elseif ($aktion !== '') {
    fwrite(STDERR, "Aufruf: php bin/settings.php [--set schlüssel=wert | --reset schlüssel | --reset-all]\n");
    exit(1);
}

if ($aktion !== '') {
    if ($geaendert !== []) {
        AuditLog::record('options_changed', 'cli', mb_substr(implode(' ', $geaendert), 0, 250));
    }
    echo $geaendert === [] ? "Nichts geändert.\n" : 'Geändert: ' . implode(', ', $geaendert) . "\n";
    exit(0);
}

foreach (array_keys(PanelOptions::GROUPS) as $bereich) {
    echo "\n[$bereich]\n";
    foreach (PanelOptions::fields($bereich) as $key => $feld) {
        echo ($feld['changed'] ? '* ' : '  ') . str_pad($key, 34) . ($feld['value'] === '' ? '–' : $feld['value'])
            . ($feld['changed'] ? '  (Vorgabe: ' . ($feld['base'] === '' ? '–' : $feld['base']) . ')' : '')
            . ($feld['fixed'] !== '' ? '  [fest]' : '') . "\n";
    }
}
