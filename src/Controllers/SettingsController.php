<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Hosting;
use Sernuvio\Core\Input;
use Sernuvio\Core\App;
use Sernuvio\Core\ComposerManager;
use Sernuvio\Core\PanelOptions;
use Sernuvio\Core\PhpManager;
use Sernuvio\Core\PhpReleases;
use Sernuvio\Core\SecuritySettings;
use Sernuvio\Core\SettingsSearch;
use Sernuvio\Core\SystemCheck;
use Sernuvio\Core\Response;
use Sernuvio\Core\View;

final class SettingsController
{
    /** Einstieg: alle Einstellungsseiten auf einen Blick, nach Aufgabe sortiert. */
    public function index(array $params = []): void
    {
        $alles = SettingsSearch::all();
        $suche = mb_substr(Input::query('q'), 0, 100);
        View::render('settings/index', [
            'entries' => $alles,
            'found' => SettingsSearch::find($alles, $suche),
            'query' => $suche,
            'title' => t('nav.settings'),
            'breadcrumb' => [['label' => t('nav.settings')]],
            'changed' => count(array_filter(array_keys(SecuritySettings::all()),
                static fn (string|int $name): bool => str_starts_with((string) $name, PanelOptions::PREFIX))),
        ]);
    }

    /**
     * Systemprüfung: dieselben Punkte, die install.sh herstellt.
     * So lässt sich nachsehen, was noch fehlt, ohne auf den Server zu müssen.
     */
    public function system(array $params = []): void
    {
        $pruefung = new SystemCheck();
        $punkte = $pruefung->all();

        View::render('settings/system', [
            'title' => t('settings.system_title'),
            'breadcrumb' => [
                ['label' => t('nav.settings'), 'url' => '/settings'],
                ['label' => t('settings.system_title')],
            ],
            'checks' => $punkte,
            'summary' => $pruefung->summary($punkte),
            'installed' => SystemCheck::installed(),
            'installedAt' => SystemCheck::installedAt(),
        ]);
    }

    public function php(array $params = []): void
    {
        $manager = new PhpManager();

        // "Aktualisieren" verwirft den Zwischenspeicher der Paketabfrage.
        // Sonst zeigte die Seite nach dem Einrichten einer neuen Paketquelle
        // bis zu sechs Stunden lang den alten Stand.
        if (Input::query('refresh') !== '') {
            $manager->forgetCache();
            $manager->refreshVersions();
        }

        try {
            $profile = $manager->profile();
            $overview = $manager->overview();
            $error = null;
        } catch (RuntimeException $exception) {
            $profile = ['label' => '?', 'package_manager' => '?'];
            $overview = [];
            $error = $exception->getMessage();
        }

        // Für jede angebotene Version die schon vorhandenen Erweiterungen merken
        $installedByVersion = [];
        foreach ($overview as $row) {
            $installedByVersion[(string) $row['version']] = $row['extensions'];
        }

        // Vorauswahl: die neueste installierte Version, sonst die neueste angebotene
        $offered = $manager->offeredVersions();
        $selectedVersion = $offered === [] ? '' : (string) end($offered);
        foreach ($overview as $row) {
            if ($row['installed'] && $row['offered']) {
                $selectedVersion = (string) $row['version'];
            }
        }

        // Pflegestand der Zweige. Steht nichts bereit, bleibt die Spalte
        // leer — abgerufen wird vom Planer, nicht hier.
        $support = [];
        foreach (PhpReleases::branches('8') as $zweig => $werte) {
            $support[$zweig] = [
                'phase' => $werte['phase'],
                'until' => $werte['until'],
                'tone' => match ($werte['phase']) {
                    PhpReleases::ACTIVE => 'success',
                    PhpReleases::SECURITY => 'warning',
                    PhpReleases::EOL => 'danger',
                    default => 'secondary',
                },
            ];
        }

        View::render('settings/php', [
            'title' => t('settings.php_title'),
            'breadcrumb' => [['label' => t('nav.settings'), 'url' => '/settings'], ['label' => 'PHP']],
            'profile' => $profile,
            'overview' => $overview,
            'offeredVersions' => $offered,
            'selectedVersion' => $selectedVersion,
            'offeredExtensions' => $manager->offeredExtensions(),
            'installedByVersion' => $installedByVersion,
            'jobs' => $manager->jobs(),
            'support' => $support,
            'discovered' => (array) App::config('php.versions', []) === [],
            'autoInstall' => PhpManager::autoInstallEnabled(),
            'sourceMissing' => PhpManager::sourceMissing(),
            'defaultVersion' => Hosting::phpVersion(''),
            'error' => $error,
        ]);
    }

    /**
     * Composer auf dem Server einrichten.
     *
     * Der Knopf dazu hängt am Systemprüfpunkt und erscheint nur, wenn
     * Composer fehlt. Was dann geschieht, entscheidet der root-Helfer: erst
     * die Paketverwaltung, sonst der geprüfte Download.
     */
    public function provisionComposer(array $params = []): void
    {
        $ergebnis = ComposerManager::provision();

        Flash::set($ergebnis['ok'] ? 'success' : 'error',
            ($ergebnis['ok'] ? t('composer.provision_ok') : t('composer.provision_failed'))
            . ($ergebnis['output'] === '' ? '' : ' ' . self::letzteZeile($ergebnis['output'])));

        Response::redirect('/settings/system');
    }

    /**
     * Die letzte brauchbare Zeile einer Ausgabe.
     *
     * Eine Meldung im Band trägt keinen Fließtext von `apt-get`; was zählt,
     * steht am Ende — dort schreibt der Helfer sein Ergebnis hin.
     */
    private static function letzteZeile(string $text): string
    {
        $zeilen = array_values(array_filter(array_map('trim', explode("\n", $text)),
            static fn (string $zeile): bool => $zeile !== ''));

        return $zeilen === [] ? '' : mb_substr(end($zeilen), 0, 300);
    }

    /** Paketquelle mit mehreren PHP-Versionen einrichten. */
    public function phpSource(array $params = []): void
    {
        try {
            $manager = new PhpManager();
            $manager->createSourceJob();
            $manager->startWorker();
            AuditLog::record('php_source', 'packages.sury.org');
            Flash::set('success', t('phpsource.started'));
        } catch (RuntimeException $exception) {
            Flash::set('error', $exception->getMessage());
        }

        Response::redirect('/settings/php');
    }

    public function installPhp(array $params = []): void
    {
        $manager = new PhpManager();

        $version = Input::text('version');
        $withFpm = Input::bool('with_fpm');

        $selected = $_POST['extensions'] ?? [];
        $extensions = [];
        if (is_array($selected)) {
            foreach ($selected as $extension) {
                if (is_string($extension)) {
                    $extensions[] = $extension;
                }
            }
        }

        try {
            $manager->createJob($version, $extensions, $withFpm);
            $manager->startWorker();
            Flash::set('success', t('flash.php_job_created'));
        } catch (RuntimeException $exception) {
            Flash::set('error', $exception->getMessage());
        }

        Response::redirect('/settings/php');
    }
}
