<?php
declare(strict_types=1);

/**
 * Arbeiter für die Sicherungen.
 *
 * Die Oberfläche legt einen Vorgang an und startet dieses Programm abgekoppelt;
 * eine Sicherung kann Minuten dauern, so lange soll keine Seite warten.
 *
 * Aufrufe:
 *   php bin/backup.php --job=<id>        einen Vorgang abarbeiten
 *   php bin/backup.php --due             fällige Sicherungen anstoßen (für den Planer)
 *   php bin/backup.php --due --dry-run   nur zeigen, was fällig wäre
 *
 * Läuft mit den Rechten des Webserver-Benutzers, ohne sudo.
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use Sernuvio\Core\App;
use Sernuvio\Core\BackupManager;
use Sernuvio\Core\CronManager;
use Sernuvio\Core\WebsiteSync;
use Sernuvio\Repositories\BackupRepository;
use Sernuvio\Repositories\DatabaseRepository;
use Sernuvio\Repositories\WebsiteMirrorRepository;

App::init(dirname(__DIR__));

if (!BackupManager::isEnabled()) {
    fwrite(STDERR, "Sicherungen sind abgeschaltet (backups.enabled).\n");
    exit(1);
}

CronManager::applyTimezone();

$jobId = null;
foreach ($argv as $argument) {
    if (preg_match('/^--job=(\d+)$/', $argument, $treffer) === 1) {
        $jobId = (int) $treffer[1];
    }
}

$faellig = in_array('--due', $argv, true);
$trocken = in_array('--dry-run', $argv, true);

$sicherungen = new BackupRepository();
$manager = new BackupManager();

if ($faellig) {
    exit(stosseFaelligeAn($manager, $sicherungen, $trocken) ? 0 : 1);
}

if ($jobId === null) {
    fwrite(STDERR, "Nichts zu tun. --job=<id> oder --due angeben.\n");
    exit(1);
}

exit(arbeite($jobId, $manager, $sicherungen) ? 0 : 1);

/** Einen Vorgang abarbeiten: sichern oder wiederherstellen. */
function arbeite(int $jobId, BackupManager $manager, BackupRepository $sicherungen): bool
{
    $job = $sicherungen->findJobWithWebsite($jobId);

    if ($job === null) {
        fwrite(STDERR, "Vorgang $jobId gibt es nicht.\n");

        return false;
    }

    if ((string) $job['status'] !== BackupManager::STATUS_RUNNING) {
        fwrite(STDERR, "Vorgang $jobId ist schon abgeschlossen.\n");

        return false;
    }

    $websiteId = (int) $job['website_id'];

    // Nur ein Vorgang je Webseite. Sichern und Wiederherstellen gleichzeitig
    // wäre ein Archiv aus zwei Zuständen.
    $sperre = $manager->lock($websiteId);

    if ($sperre === false) {
        $sicherungen->finishJob(
            $jobId,
            BackupManager::STATUS_FAILED,
            'Für diese Webseite läuft bereits ein Vorgang.',
            0,
            CronManager::stamp()
        );

        return false;
    }

    $website = [
        'id' => $websiteId,
        'domain' => (string) $job['domain'],
        'origin_domain' => $job['origin_domain'],
        'document_root' => (string) $job['document_root'],
        'status' => (string) $job['website_status'],
    ];

    $scope = array_values(array_filter(explode(',', (string) $job['scope'])));
    $start = microtime(true);

    try {
        $ergebnis = (string) $job['action'] === BackupManager::ACTION_RESTORE
            ? stelleWiederHer($job, $website, $scope, $manager, $sicherungen)
            : sichere($job, $website, $scope, $manager, $sicherungen);
    } catch (Throwable $fehler) {
        $ergebnis = ['ok' => false, 'message' => 'Fehler: ' . $fehler->getMessage()];
    } finally {
        flock($sperre, LOCK_UN);
        fclose($sperre);
    }

    $sicherungen->finishJob(
        $jobId,
        $ergebnis['ok'] ? BackupManager::STATUS_OK : BackupManager::STATUS_FAILED,
        (string) $ergebnis['message'],
        (int) round((microtime(true) - $start) * 1000),
        CronManager::stamp()
    );

    $sicherungen->pruneJobs($websiteId, (int) App::config('backups.keep_jobs', 20));

    if (!$ergebnis['ok']) {
        fwrite(STDERR, (string) $ergebnis['message'] . "\n");
    }

    \Sernuvio\Core\Plugins::emit('backup.finished', ['website' => $website, 'action' => (string) $job['action'], 'ok' => (bool) $ergebnis['ok'], 'message' => (string) $ergebnis['message']]);

    return (bool) $ergebnis['ok'];
}

/**
 * @param array<string, mixed> $job
 * @param array<string, mixed> $website
 * @param list<string> $scope
 * @return array{ok: bool, message: string}
 */
function sichere(
    array $job,
    array $website,
    array $scope,
    BackupManager $manager,
    BackupRepository $sicherungen
): array {
    $websiteId = (int) $website['id'];
    $datenbanken = datenbankNamen($websiteId);

    $ergebnis = $manager->create($website, $datenbanken, $scope);

    if (!$ergebnis['ok']) {
        return ['ok' => false, 'message' => (string) $ergebnis['message']];
    }

    // Zweite Kopie. Schlägt sie fehl, bleibt die Sicherung trotzdem gültig.
    $zeile = (new \Sernuvio\Repositories\WebsiteRepository())->find($websiteId) ?? [];
    $kopie = trim((string) ($zeile['backup_copy_dir'] ?? ''));
    $kopieMeldung = '';
    if ($kopie !== '') {
        try {
            $manager->copyArchive($manager->path($websiteId, (string) $ergebnis['filename']), $kopie, (string) $ergebnis['filename']);
            $kopieMeldung = 'Kopie geschrieben: ' . $kopie . '.';
        } catch (\RuntimeException $fehler) {
            $kopieMeldung = 'Kopie fehlgeschlagen: ' . $fehler->getMessage();
        }
    }

    // Entfernte Kopie per FTPS. Auch hier bleibt die Sicherung gültig, wenn es scheitert.
    $entfernt = (string) ($zeile['backup_remote_url'] ?? '');
    $entfernterBenutzer = (string) ($zeile['backup_remote_user'] ?? '');
    $entfernterSchluessel = (string) ($zeile['backup_remote_secret'] ?? '');
    $entfernteMeldung = '';
    if ($entfernt !== '') {
        try {
            \Sernuvio\Core\BackupRemote::upload(
                $manager->path($websiteId, (string) $ergebnis['filename']),
                $entfernt,
                $entfernterBenutzer,
                $entfernterSchluessel,
                (string) $ergebnis['filename']
            );
            $entfernteMeldung = 'Entfernt gesichert: ' . \Sernuvio\Core\BackupRemote::target($entfernt, '');
        } catch (\RuntimeException $fehler) {
            $entfernteMeldung = 'Entfernte Kopie fehlgeschlagen: ' . $fehler->getMessage();
        }
    }

    $sicherungen->create(
        $websiteId,
        (string) $ergebnis['filename'],
        (int) $ergebnis['size'],
        $ergebnis['scope'] ?? $scope,
        $ergebnis['databases'],
        (string) $job['source'],
        CronManager::stamp()
    );

    // Aufbewahrung durchsetzen: was zu viel ist, fällt weg — erst die Datei,
    // dann der Eintrag, damit nichts Verwaistes stehen bleibt.
    $keep = BackupManager::clampKeep((int) ($job['backup_keep'] ?? App::config('backups.keep', 7)));
    $weg = 0;

    foreach ($sicherungen->beyondKeep($websiteId, $keep) as $alt) {
        $manager->delete($websiteId, (string) $alt['filename']);
        $manager->deleteCopy($kopie, (string) $alt['filename']);
        \Sernuvio\Core\BackupRemote::delete($entfernt, $entfernterBenutzer, $entfernterSchluessel, (string) $alt['filename']);
        $sicherungen->delete((int) $alt['id']);
        $weg++;
    }

    $zeilen = array_filter([
        'Gesichert: ' . $ergebnis['filename'] . ' (' . groesse((int) $ergebnis['size']) . ').',
        $ergebnis['databases'] === []
            ? ''
            : 'Datenbanken: ' . implode(', ', $ergebnis['databases']) . '.',
        $kopieMeldung,
        $entfernteMeldung,
        $weg === 0 ? '' : 'Ältere Sicherungen entfernt: ' . $weg . ' (Aufbewahrung: ' . $keep . ').',
        (string) $ergebnis['message'],
    ], static fn (string $zeile): bool => $zeile !== '');

    return ['ok' => true, 'message' => implode("\n", $zeilen)];
}

/**
 * @param array<string, mixed> $job
 * @param array<string, mixed> $website
 * @param list<string> $scope
 * @return array{ok: bool, message: string}
 */
function stelleWiederHer(
    array $job,
    array $website,
    array $scope,
    BackupManager $manager,
    BackupRepository $sicherungen
): array {
    $sicherung = $sicherungen->find((int) ($job['backup_id'] ?? 0));

    if ($sicherung === null || (int) $sicherung['website_id'] !== (int) $website['id']) {
        return ['ok' => false, 'message' => 'Die Sicherung gibt es nicht mehr.'];
    }

    $kind = (string) $sicherung['source'];
    $websiteId = (int) $website['id'];
    $mirrorSourceId = match ($kind) {
        'mirror' => $websiteId,
        'mirror-safety' => (int) ((new WebsiteMirrorRepository())->byWebsite($websiteId)['source_id'] ?? $websiteId),
        default => null,
    };
    $databases = datenbankNamen($websiteId);
    if ($mirrorSourceId !== null) {
        $copy = $website;
        $source = WebsiteSync::sourcePaths((string) $website['document_root']);
        $copy['document_root'] = $source['path'];
        $copy['id'] = (int) ((new WebsiteMirrorRepository())->byWebsite($websiteId)['source_id'] ?? $websiteId);
        $beforeScope = $databases === [] ? ['files'] : BackupManager::SCOPES;
        $before = $manager->create($copy, $databases, $beforeScope, $manager->websiteDir($websiteId), $source['release_base'], true);
        if (!$before['ok'] || $before['message'] !== '') {
            return ['ok' => false, 'message' => 'Der bisherige Stand konnte vor dem Rücksync nicht vollständig gesichert werden.'];
        }
        $sicherungen->create($websiteId, $before['filename'], $before['size'], $beforeScope,
            $before['databases'], 'mirror-safety', CronManager::stamp());
    }
    // Teilweise: Pfade und Datenbanken aus dem Vorgang (Migration 062)
    $pfade = json_decode((string) ($job['paths'] ?? ''), true);
    $pfade = is_array($pfade) ? array_values(array_filter($pfade, 'is_string')) : [];
    $nurDbs = (string) ($job['only_databases'] ?? '') === '' ? null : json_decode((string) $job['only_databases'], true);
    $nurDbs = is_array($nurDbs) ? array_values(array_filter($nurDbs, 'is_string')) : null;
    $ergebnis = $manager->restore(
        $website,
        (string) $sicherung['filename'],
        $scope,
        (int) $job['clean'] === 1,
        $databases,
        $mirrorSourceId,
        $pfade,
        $nurDbs
    );

    $kopf = 'Eingespielt aus ' . (string) $sicherung['filename']
        . ($pfade !== [] || $nurDbs !== null ? ' (Auswahl)' : '') . ':';

    return [
        'ok' => (bool) $ergebnis['ok'],
        'message' => trim($kopf . "\n" . (string) $ergebnis['message']),
    ];
}

/**
 * Fällige Sicherungen anstoßen. Je Aufruf höchstens eine, damit der Planer
 * nicht alle Webseiten auf einmal auf die Platte schreibt.
 */
function stosseFaelligeAn(BackupManager $manager, BackupRepository $sicherungen, bool $trocken): bool
{
    $problem = $manager->problem();

    if ($problem !== '') {
        fwrite(STDERR, $problem . "\n");

        return false;
    }

    $website = $manager->startDue($sicherungen, $trocken);

    if ($website !== null && $trocken) {
        printf("Sicherung fällig: %s (%s)\n", (string) $website['domain'], (string) $website['backup_schedule']);
    }

    return true;
}

/** @return list<string> */
function datenbankNamen(int $websiteId): array
{
    $namen = [];

    foreach ((new DatabaseRepository())->forWebsite($websiteId) as $zeile) {
        $namen[] = (string) $zeile['name'];
    }

    return $namen;
}

function groesse(int $bytes): string
{
    $einheiten = ['B', 'KB', 'MB', 'GB', 'TB'];
    $wert = (float) $bytes;
    $i = 0;

    while ($wert >= 1024 && $i < count($einheiten) - 1) {
        $wert /= 1024;
        $i++;
    }

    return ($i === 0 ? (string) (int) $wert : number_format($wert, 1, ',', '.')) . ' ' . $einheiten[$i];
}
