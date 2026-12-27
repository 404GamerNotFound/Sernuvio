<?php
/**
 * Läuft unter dem Konto des Pterodactyl-Panels und benutzt dessen Klassen (geschrieben gegen Panel 1.11
 * bis 1.15). Aufgerufen von sernuvio-update mit dem Ordner des Panels und einer JSON-Datei:
 *
 *   {"op": "import", "nest": 3, "nest_name": "", "eggs": [{"name": …, "json": …, "egg": 0}, …]}
 *   {"op": "delete", "eggs": [12, 13]}
 *
 * `egg` ist die Nummer eines vorhandenen Eggs, das ersetzt werden soll. Ausgegeben wird je Egg eine Zeile;
 * Sernuvio\Core\GameEggs::result() liest sie.
 */
declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\UploadedFile;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Nest;
use Pterodactyl\Services\Eggs\EggDeletionService;
use Pterodactyl\Services\Eggs\Sharing\EggImporterService;
use Pterodactyl\Services\Eggs\Sharing\EggUpdateImporterService;
use Pterodactyl\Services\Nests\NestCreationService;

[, $ordner, $datei] = $argv;
$auftrag = json_decode((string) file_get_contents($datei), true, 16, JSON_THROW_ON_ERROR);
chdir($ordner);
require $ordner . '/vendor/autoload.php';
$app = require $ordner . '/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$gut = $schlecht = 0;
$zeile = static function (string $art, string $text) use (&$gut, &$schlecht): void {
    $art === 'fehler' ? $schlecht++ : $gut++;
    echo "[$art] " . trim((string) preg_replace('/[\p{C}\s]+/u', ' ', mb_scrub($text))) . "\n";
};
$grund = static function (Throwable $f): string {
    // Fehler der Datenbank enthalten die ganze Anweisung samt Skript
    $text = method_exists($f, 'getMessageBag') ? implode(' ', $f->getMessageBag()->all()) : $f->getMessage();

    return mb_substr($text, 0, 300);
};

if ($auftrag['op'] === 'delete') {
    foreach ($auftrag['eggs'] as $id) {
        $name = (string) (Egg::query()->find($id)?->name ?? '#' . $id);
        try {
            $app->make(EggDeletionService::class)->handle($id);
            $zeile('entfernt', $name);
        } catch (Throwable $f) {
            $zeile('fehler', $name . ': ' . $grund($f));
        }
    }
    exit($gut > 0 || $schlecht === 0 ? 0 : 1);
}

$nest = null;
$angelegt = false;
try {
    if (array_filter($auftrag['eggs'], static fn (array $e): bool => $e['egg'] === 0) !== []) {
        $nest = $auftrag['nest'] > 0 ? Nest::query()->findOrFail($auftrag['nest']) : Nest::query()->where('name', $auftrag['nest_name'])->first();
        $angelegt = $nest === null;
        $nest ??= $app->make(NestCreationService::class)->handle(['name' => $auftrag['nest_name'], 'description' => null]);
    }
} catch (Throwable $f) {
    fwrite(STDERR, 'Nest: ' . $grund($f) . "\n");
    exit(1);
}
$tmp = tempnam(sys_get_temp_dir(), 'egg');
foreach ($auftrag['eggs'] as $e) {
    file_put_contents($tmp, $e['json']);
    clearstatcache(true, $tmp);
    $upload = new UploadedFile($tmp, 'egg.json', 'application/json', null, true);
    try {
        if ($e['egg'] > 0) {
            $app->make(EggUpdateImporterService::class)->handle(Egg::query()->findOrFail($e['egg']), $upload);
            $zeile('ersetzt', $e['name']);
        } else {
            $app->make(EggImporterService::class)->handle($upload, $nest->id);
            $zeile('neu', $e['name']);
        }
    } catch (Throwable $f) {
        $zeile('fehler', $e['name'] . ': ' . $grund($f));
    }
}
unlink($tmp);
if ($angelegt && !Egg::query()->where('nest_id', $nest->id)->exists()) {
    $nest->delete();
}
exit($gut > 0 ? 0 : 1);
