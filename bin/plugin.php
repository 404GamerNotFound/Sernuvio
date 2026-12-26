<?php
declare(strict_types=1);

/**
 * Plugins verwalten. Anleitung: docs/plugins.md
 *
 *   sudo php bin/plugin.php install <datei.zip|ordner|mitgeliefertes plugin>   einspielen oder aktualisieren
 *   sudo php bin/plugin.php remove <kennung>    vom Server löschen, Tabellen und Einstellungen bleiben
 *   sudo php bin/plugin.php off|on <kennung>    sperren und wieder zulassen, auch wenn das Panel nicht mehr startet
 *   php bin/plugin.php list                     was auf dem Server liegt
 *   php bin/plugin.php check <ordner>           ein eigenes Plugin prüfen
 *   php bin/plugin.php new <kennung> [ordner]   Vorlage für ein eigenes Plugin
 *   php bin/plugin.php run <kennung> [befehl …] Befehl eines Plugins ausführen
 *   php bin/plugin.php tick                     fällige Aufgaben der Plugins (ruft der Planer auf)
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use Sernuvio\Core\App;
use Sernuvio\Core\ClusterRuntime;
use Sernuvio\Core\CronManager;
use Sernuvio\Core\PluginInstaller;
use Sernuvio\Core\Plugins;
use Sernuvio\Core\SystemCheck;

$befehl = $argv[1] ?? '';
$wert = $argv[2] ?? '';
$root = function_exists('posix_geteuid') && posix_geteuid() === 0;
$ende = static function (string $text, int $code = 1): never {
    fwrite($code === 0 ? STDOUT : STDERR, $text . "\n");
    exit($code);
};

// Alles mit Datenbank läuft als Benutzer des Panels, nie als root
if (in_array($befehl, ['run', 'tick'], true)) {
    if ($root) {
        $marke = is_file(SystemCheck::MARKER) && fileowner(SystemCheck::MARKER) === 0 ? (string) file_get_contents(SystemCheck::MARKER) : '';
        if (preg_match('/^Oberflaeche: ([a-z_][a-z0-9_-]*):/m', $marke, $m) !== 1 || $m[1] === 'root') {
            $ende('Bitte als Benutzer des Panels ausführen.');
        }
        $lauf = proc_open(['/usr/sbin/runuser', '-u', $m[1], '--', PHP_BINARY, __FILE__, ...array_slice($argv, 1)], [STDIN, STDOUT, STDERR], $pipes);
        exit(is_resource($lauf) ? proc_close($lauf) : 1);
    }
    App::init(dirname(__DIR__));
    CronManager::applyTimezone();
    if ($befehl === 'tick') {
        if (ClusterRuntime::canRunPanel()) {
            Plugins::tick(new DateTimeImmutable('now'));
        }
        exit(0);
    }
    $namen = [];
    foreach (Plugins::hooks('command') as $c) {
        if ($c['plugin'] === $wert) {
            if ($c['name'] === ($argv[3] ?? '')) {
                exit((int) Plugins::call($wert, $c['code'], [array_slice($argv, 4)], 1));
            }
            $namen[] = $c['name'];
        }
    }
    $ende(Plugins::get($wert) === null ? 'Plugin nicht aktiv: ' . $wert : 'Befehle: ' . (implode(', ', $namen) ?: 'keine'));
}

App::boot(dirname(__DIR__));
$ziel = Plugins::dir();
$key = static fn (): string => preg_match(Plugins::KEY, $wert) === 1 && is_dir($ziel . '/' . $wert) && !is_link($ziel . '/' . $wert)
    ? $wert : $ende('Dieses Plugin gibt es hier nicht: ' . $wert);
$nurRoot = static fn () => $root || is_writable(is_dir($ziel) ? $ziel : dirname($ziel)) ? null : $ende('Bitte mit sudo ausführen.');

switch ($befehl) {
    case 'install':
        $nurRoot();
        $quelle = preg_match(Plugins::KEY, $wert) === 1 && !file_exists($wert) ? App::root() . '/resources/plugins/' . $wert : $wert;
        if ($wert === '' || !file_exists($quelle)) {
            $ende('Nicht gefunden: ' . $wert);
        }
        umask(0022);
        try {
            $m = PluginInstaller::install($quelle, $ziel);
        } catch (RuntimeException $e) {
            $ende('Nicht eingespielt: ' . $e->getMessage());
        }
        foreach ($m['docker'] as $app) {
            echo 'Gibt für Docker frei: ' . $app['image'] . "\n";
        }
        $ende($m['name'] . ' ' . $m['version'] . " ist auf dem Server.\nEinschalten: Einstellungen → Plugins", 0);

    case 'remove':
        $nurRoot();
        PluginInstaller::remove($ziel . '/' . $key());
        $ende('Entfernt. Tabellen und Einstellungen des Plugins sind noch da.', 0);

    case 'off':
    case 'on':
        $nurRoot();
        $datei = $ziel . '/' . $key() . '/.off';
        $befehl === 'off' ? touch($datei) : (is_file($datei) && unlink($datei));
        $ende($befehl === 'off' ? 'Gesperrt.' : 'Wieder zugelassen.', 0);

    case 'list':
        foreach (glob($ziel . '/*/plugin.json') ?: [] as $datei) {
            $m = Plugins::manifest(dirname($datei));
            printf("%-24s %-10s %s\n", basename(dirname($datei)), $m['version'], $m['error'] ?: $m['name'] . (is_file(dirname($datei) . '/.off') ? ' (gesperrt)' : ''));
        }
        exit(0);

    case 'check':
        $m = Plugins::manifest(rtrim($wert, '/')) ?? $ende('plugin.json fehlt');
        $fehler = $m['error'] ?: PluginInstaller::lint(rtrim($wert, '/'));
        $ende($fehler ?: 'In Ordnung: ' . $m['name'] . ' ' . $m['version'], $fehler === '' ? 0 : 1);

    case 'new':
        $ordner = rtrim($argv[3] ?? getcwd(), '/') . '/' . $wert;
        if (preg_match(Plugins::KEY, $wert) !== 1 || file_exists($ordner)) {
            $ende('Kennung aus Kleinbuchstaben, Ziffern und Bindestrichen angeben. Der Ordner darf noch nicht da sein.');
        }
        mkdir($ordner . '/templates', 0755, true);
        mkdir($ordner . '/lang');
        file_put_contents($ordner . '/plugin.json', json_encode(['key' => $wert, 'name' => ucfirst($wert), 'version' => '1.0.0', 'api' => Plugins::API,
            'description' => '', 'author' => '', 'license' => 'AGPL-3.0', 'requires' => ['php' => '8.2']], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        file_put_contents($ordner . '/plugin.php', <<<'PHP'
            <?php
            declare(strict_types=1);

            use Sernuvio\Plugin\Plugin;

            return static function (Plugin $plugin): void {
                $plugin->menu('title');
                $plugin->page('/', static fn () => $plugin->render('start'));
            };

            PHP);
        file_put_contents($ordner . '/templates/start.php', "<h1 class=\"h4\"><?= e(\$plugin->t('title')) ?></h1>\n<p><?= e(\$plugin->t('hello')) ?></p>\n");
        foreach (['de' => 'Hallo aus dem Plugin.', 'en' => 'Hello from the plugin.'] as $sprache => $text) {
            file_put_contents($ordner . '/lang/' . $sprache . '.php', "<?php\nreturn [\n    'title' => '" . ucfirst($wert) . "',\n    'hello' => '" . $text . "',\n];\n");
        }
        $ende("Angelegt: $ordner\nEinspielen: sudo php " . App::root() . "/bin/plugin.php install $ordner", 0);

    default:
        preg_match('#/\*\*(.*?)\*/#s', (string) file_get_contents(__FILE__), $hilfe);
        $ende(trim((string) preg_replace('/^ ?\* ?/m', '', $hilfe[1])));
}
