<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use Sernuvio\Repositories\DatabaseRepository;
use Sernuvio\Repositories\GitRepository;
use Sernuvio\Repositories\NotificationRepository;
use Sernuvio\Repositories\OwnershipRepository;
use Sernuvio\Repositories\WebsiteRepository;
use RuntimeException;
use Throwable;

/**
 * Eine Webseite mit allem löschen, was zu ihr gehört.
 *
 * Bis zur Webserver-Konfiguration bricht jeder Fehler ab, und die Webseite bleibt stehen. Danach geht es immer bis zum
 * Ende: Was sich nicht entfernen ließ, kommt als Hinweis zurück, statt die Webseite halb gelöscht stehen zu lassen.
 *
 * Bleiben: E-Mail, DNS-Zone, Kopien von Sicherungen an anderen Orten, Spiegel auf anderen Servern, das Ereignisprotokoll
 * und Ordner, die nicht Sernuvio angelegt hat.
 */
final class WebsiteRemoval
{
    /** @return list<string> Was übrig blieb, als fertige Sätze */
    public static function run(array $site): array
    {
        return [...self::local($site), ...self::forget($site)];
    }

    /** Alles auf diesem Server, der Eintrag im Panel bleibt. Auch für die alte Fassung nach einem Umzug. @return list<string> */
    public static function local(array $site): array
    {
        $id = (int) $site['id'];
        $domain = (string) $site['domain'];
        if (CmsInstaller::busy($id) && $site['status'] === 'active') {
            throw new RuntimeException(t('cms.working'));
        }
        // Diese Datei verwaltet der Verbund (/etc/sernuvio/website-sqlite.json), nicht das Panel
        if (WebsiteSqlite::info($domain) !== null) {
            throw new RuntimeException(t('websites.delete_registered_sqlite'));
        }
        if (BackupManager::isEnabled() && (new BackupManager())->isRunning($id)) {
            throw new RuntimeException(t('websites.delete_backup_running'));
        }
        $datenbanken = (new DatabaseRepository())->forWebsite($id);
        if ($datenbanken !== []) {
            // Vorher fragen, ob der Datenbankserver antwortet. Danach gibt es kein Zurück mehr
            (new MysqlManager())->connection();
        }

        $postgres = (new \Sernuvio\Repositories\PostgresRepository())->forWebsite($id);
        if ($postgres !== [] && ($grund = Postgres::problem()) !== null) {
            throw new RuntimeException($grund);
        }

        NodeApps::retire($site);
        PhpApp::retire($site);
        DockerApps::retire($site);
        self::unpublish($domain);
        // Vor den Dateien: Ein Pool, dessen Ordner fehlt, lässt den ganzen PHP-Dienst nicht mehr starten
        $fehler = FpmPool::enabled($site) ? FpmPool::apply(['fpm_pool' => 0] + $site) : null;
        if ($fehler !== null) {
            throw new RuntimeException($fehler);
        }
        foreach ($datenbanken as $datenbank) {
            self::dropDatabase($datenbank);
        }
        array_map(Postgres::drop(...), $postgres);

        $rest = [];
        $versuch = static function (string $was, callable $tun) use (&$rest): void {
            try {
                $tun();
            } catch (Throwable $fehler) {
                $rest[] = t('websites.delete_left', ['what' => $was, 'message' => mb_substr(trim($fehler->getMessage()), 0, 400)]);
            }
        };
        $isoliert = SiteIsolation::enabled($site);
        if (SiteIsolation::available() || $isoliert) {
            $versuch(t('website.group_files'), static fn () => (new SiteIsolation())->run($site, 'purge'));
        }
        $dateien = self::ownsFolder($site, (new WebsiteRepository())->all());
        if ($dateien || LogManager::isEnabled()) {
            $versuch(t('website.group_files'), static fn () => self::purge($domain, $dateien, (string) $site['document_root']));
        }
        if (!$dateien && !$isoliert && is_dir((string) $site['document_root'])) {
            $rest[] = t('websites.delete_folder_kept', ['path' => (string) $site['document_root']]);
        }
        if (CertManager::isEnabled()) {
            $versuch(t('website.tab_ssl'), static fn () => (new CertManager())->forgetDomain($domain));
        }

        return $rest;
    }

    /**
     * Der Rest im Panel: Statistik, Sicherungen, Bilder, Aufträge und zuletzt der Eintrag selbst, der seine Zeilen in den
     * anderen Tabellen mitnimmt. Allein aufgerufen für Webseiten, deren Dateien auf einem Hosting-Server lagen.
     *
     * @return list<string>
     */
    public static function forget(array $site): array
    {
        $id = (int) $site['id'];
        $domain = (string) $site['domain'];
        $rest = [];
        $matomo = (int) ($site['analytics_site_id'] ?? 0);
        if ($matomo > 0) {
            try {
                (new Analytics())->deleteSite($matomo);
            } catch (Throwable $fehler) {
                $rest[] = t('websites.delete_left', ['what' => t('website.tab_analytics'), 'message' => mb_substr($fehler->getMessage(), 0, 400)]);
            }
        }

        // Jeder Schritt für sich: Eine abgeschaltete Funktion darf die übrigen nicht aufhalten
        foreach ([
            static fn () => (new OwnershipRepository())->keepNames($site),
            static fn () => (new ScreenshotManager())->forget($id),
            static fn () => (new BackupManager())->removeAll($id),
            static fn () => (new QuotaManager())->forget($id),
            static fn () => (new MonitorManager())->forget($id),
            static fn () => (new CronManager())->forgetWebsite($id),
            static fn () => AnalyticsImport::forget($domain),
            static function () use ($site, $id): void {
                $git = new GitManager();
                $repository = (new GitRepository())->forWebsite($id);
                if ($repository !== null) {
                    $git->jobForget('repository_id', (int) $repository['id']);
                }
                $git->removeClone($site);
            },
            static fn () => (new NotificationRepository())->forget(
                ["uptime.$id", "malware.$id", "wordpress.$id", "cert.$domain", "cert.expired.$domain"]),
            static function () use ($id): void {
                foreach ([ComposerManager::class, PythonManager::class, NodeApps::class, PhpApp::class, WordPress::class, MalwareScan::class] as $klasse) {
                    $klasse::forgetWebsite($id);
                }
            },
        ] as $schritt) {
            try {
                $schritt();
            } catch (Throwable $fehler) {
                error_log('Sernuvio: Aufräumen nach ' . $domain . ': ' . $fehler->getMessage());
            }
        }

        (new WebsiteRepository())->delete($id);
        CmsInstaller::forget($id);

        return $rest;
    }

    /**
     * Gehört der Ordner <vhost_root>/<domain> dieser Webseite allein? Eine übernommene Webseite hat ihn nicht von
     * Sernuvio, und liegt eine andere Webseite darin, bleibt er.
     *
     * @param array<string, mixed> $site
     * @param list<array<string, mixed>> $alle
     */
    public static function ownsFolder(array $site, array $alle): bool
    {
        $ordner = GitManager::websiteDir((string) $site['domain']);
        if (!Hosting::isValidHostname((string) $site['domain']) || (int) ($site['vhost_managed'] ?? 0) !== 1
            || !(SiteIsolation::enabled($site) || str_starts_with((string) $site['document_root'] . '/', $ordner . '/'))) {
            return false;
        }
        foreach ($alle as $andere) {
            if ((int) $andere['id'] !== (int) $site['id'] && str_starts_with((string) $andere['document_root'] . '/', $ordner . '/')) {
                return false;
            }
        }

        return true;
    }

    /** Vom Netz nehmen. Klappt das nicht, kommt die abgelegte Konfiguration zurück, und nichts ist gelöscht. */
    private static function unpublish(string $domain): void
    {
        $vhosts = new VhostManager();
        $pfad = $vhosts->stagedPath($domain);
        $vorher = is_file($pfad) ? file_get_contents($pfad) : false;
        if ($vorher === false) {
            return;
        }
        if (!$vhosts->remove($domain)) {
            throw new RuntimeException(t('hosting.webserver_failed'));
        }
        if (trim((string) App::config('hosting.apply_command', '')) === '') {
            return;
        }
        $lauf = $vhosts->apply();
        // Eine abgelehnte Datei einer anderen Webseite lässt den Helfer auch dann scheitern, wenn diese hier schon weg ist
        if (!$lauf['ok'] && (!str_contains($lauf['output'], 'entfernt: ' . $vhosts->fileName($domain)) || !str_contains($lauf['output'], 'Fertig.'))) {
            file_put_contents($pfad, $vorher, LOCK_EX);
            throw new RuntimeException(t('hosting.webserver_failed') . ' ' . mb_substr($lauf['output'], 0, 800));
        }
    }

    /** @param array<string, mixed> $datenbank */
    private static function dropDatabase(array $datenbank): void
    {
        $mysql = new MysqlManager();
        $repository = new DatabaseRepository();
        foreach ($repository->users((int) $datenbank['id']) as $user) {
            $mysql->dropUser((string) $user['username'], (string) $user['host']);
        }
        $mysql->dropDatabase((string) $datenbank['name']);
        $repository->delete((int) $datenbank['id']);
        AuditLog::record('database_deleted', (string) $datenbank['name']);
    }

    /** Nur ein Wunsch: sernuvio-apply prüft Domain und Ordner selbst und löscht als root. */
    public static function purge(string $domain, bool $dateien, string $root): void
    {
        if (trim((string) App::config('hosting.apply_command', '')) === '') {
            throw new RuntimeException(t('msg.kein_befehl_konfiguriert_hosting_apply_com'));
        }
        $wunsch = Hosting::stagingDir() . '/purge.' . $domain;
        if (@file_put_contents($wunsch, json_encode(['files' => $dateien, 'root' => $root], JSON_THROW_ON_ERROR), LOCK_EX) === false) {
            throw new RuntimeException(t('msg.kein_befehl_konfiguriert_hosting_apply_com'));
        }
        $lauf = (new VhostManager())->apply();
        clearstatcache();
        // Liegt der Wunsch noch da, kennt der installierte Helfer ihn nicht
        if (is_file($wunsch)) {
            @unlink($wunsch);
            throw new RuntimeException(t('helper.missing', ['name' => 'sernuvio-apply']));
        }
        if (!$lauf['ok']) {
            throw new RuntimeException($lauf['output']);
        }
    }
}
