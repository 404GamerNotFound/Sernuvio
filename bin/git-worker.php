<?php
declare(strict_types=1);

/**
 * Arbeitet die Git-Aufträge ab.
 *
 * Läuft mit den Rechten des Webserver-Benutzers, ohne sudo: Git braucht hier
 * keine Sonderrechte. Die Oberfläche startet dieses Skript im Hintergrund,
 * es lässt sich aber auch von Hand oder aus einem Cronjob aufrufen.
 *
 * Ein Auftrag enthält nur die Aktion und die Nummer des Repositorys. Adresse,
 * Branch, Ziel und Zugangsdaten holt dieses Skript selbst aus der Datenbank:
 * eine untergeschobene Auftragsdatei kann damit nichts bestimmen, was über die
 * Positivliste der Aktionen hinausgeht.
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use Sernuvio\Core\App;
use Sernuvio\Core\GitManager;
use Sernuvio\Repositories\GitRepository;
use Sernuvio\Repositories\WebsiteRepository;

App::init(dirname(__DIR__));

if (!GitManager::isEnabled()) {
    fwrite(STDERR, "Die Git-Anbindung ist abgeschaltet (git.enabled).\n");
    exit(1);
}

$git = new GitManager();
$repositories = new GitRepository();
$websites = new WebsiteRepository();

// Nur ein Lauf gleichzeitig. Die Oberfläche stößt den Arbeiter bei jedem
// Knopfdruck an; ohne Sperre würden sich zwei Läufe ins Gehege kommen.
$lockFile = rtrim((string) App::config('git.run_dir', sys_get_temp_dir()), '/') . '/worker.lock';
if (!is_dir(dirname($lockFile))) {
    @mkdir(dirname($lockFile), 0700, true);
}

$lock = fopen($lockFile, 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    // Ein anderer Lauf ist schon dabei und nimmt die offenen Aufträge mit
    exit(0);
}

$git->pruneJobs();

// Mit --update-all legt der Arbeiter für jede Verbindung einen Auftrag an und
// arbeitet ihn gleich mit ab. Damit lässt sich das Aktualisieren aus einem
// Cronjob fahren, ohne dass jemand in der Oberfläche einen Knopf drückt.
if (in_array('--update-all', $argv, true)) {
    foreach ($repositories->all() as $row) {
        $repositoryId = (int) $row['id'];

        if ($git->hasUnfinishedJob($repositoryId)) {
            continue;
        }

        $website = $websites->find((int) $row['website_id']);
        if ($website === null) {
            continue;
        }

        // Was noch nie geholt wurde, wird hier nicht im Vorbeigehen geklont:
        // das erste Holen ist eine bewusste Entscheidung in der Oberfläche.
        if (!$git->isCloned($website) && !$git->needsReclone($row, $website)) {
            continue;
        }

        $git->createJob('update', $repositoryId);
    }
}

$stamp = static fn (): string => gmdate('H:i:s');

foreach ($git->pendingJobs() as $job) {
    $id = (string) $job['id'];
    if (!$git->claim($id)) {
        continue;
    }

    $action = (string) $job['action'];
    $repositoryId = (int) $job['repository_id'];
    $ok = false;

    try {
        $repository = $repositories->findWithSecret($repositoryId);
        if ($repository === null) {
            $git->appendLog($id, '[' . $stamp() . "] Das Repository gibt es nicht mehr.\n");
            $git->finish($id, false);

            continue;
        }

        $website = $websites->find((int) $repository['website_id']);
        if ($website === null) {
            $git->appendLog($id, '[' . $stamp() . "] Die Webseite gibt es nicht mehr.\n");
            $git->finish($id, false);

            continue;
        }

        $git->appendLog($id, '[' . $stamp() . '] ' . $action . ' für ' . $website['domain'] . "\n");

        // "update" ist der übliche Weg: holen und anschließend veröffentlichen.
        // Nach dem ersten Klonen wird ebenfalls gleich veröffentlicht.
        $steps = match ($action) {
            'update' => ['fetch', 'deploy'],
            'clone' => ['clone', 'deploy'],
            default => [$action],
        };
        if ($action !== 'clone' && $git->needsReclone($repository, $website)) {
            array_unshift($steps, 'clone');
            $steps = array_values(array_diff($steps, ['fetch']));
        }
        $ok = true;

        foreach ($steps as $step) {
            if (!$ok) {
                break;
            }

            // Nach dem Holen kann sich der gespeicherte Stand geändert haben
            $current = $repositories->findWithSecret($repositoryId) ?? $repository;

            $result = match ($step) {
                'clone' => $git->cloneRepository($current, $website),
                'fetch' => $git->fetchRepository($current, $website),
                'deploy' => $git->deploy($current, $website),
                default => ['code' => 1, 'output' => 'Unbekannter Schritt: ' . $step],
            };

            $git->appendLog(
                $id,
                '[' . $stamp() . '] $ git ' . $step . "\n"
                . rtrim((string) $result['output']) . "\n"
            );

            $ok = (int) $result['code'] === 0;

            if ($ok && $step === 'clone') {
                $repositories->markCloned($repositoryId);
                $git->removeOldClone($website);
            }

            // Laravel-Ablauf (PhpApp) bringt composer install selbst mit; dann nicht doppelt
            $laravel = $ok && $step === 'deploy' ? \Sernuvio\Core\PhpApp::afterGitDeploy($website) : '';
            if ($laravel !== '') {
                $git->appendLog($id, '[' . $stamp() . '] ' . $laravel . "\n");
            } elseif ($ok && $step === 'deploy' && (int) ($current['composer_after_deploy'] ?? 0) === 1) {
                $git->appendLog($id, '[' . $stamp() . '] ' . $git->afterDeployComposer($current, $website) . "\n");
            }

            if ($ok && $step === 'deploy' && ($result['commit'] ?? '') !== '') {
                $repositories->markDeployed($repositoryId, (string) $result['commit']);
            }
        }

        $git->appendLog($id, '[' . $stamp() . '] ' . ($ok ? "Fertig.\n" : "Abgebrochen.\n"));
    } catch (Throwable $exception) {
        $git->appendLog($id, '[' . $stamp() . '] Fehler: ' . $exception->getMessage() . "\n");
        $ok = false;
    }

    $git->finish($id, $ok);
    if ($ok && in_array('deploy', $steps ?? [], true)) {
        \Sernuvio\Core\Plugins::emit('git.deployed', ['website' => $website]);
    }
}

flock($lock, LOCK_UN);
fclose($lock);
