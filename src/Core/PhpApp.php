<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\PhpAppRepository;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * PHP-Anwendung mit artisan (Laravel) an einer isolierten Webseite.
 *
 * Was dazugehört, steckt in vier Teilen:
 *   - Webstamm public/ (websites.web_dir), damit .env und vendor/ nicht im Netz stehen
 *   - Veröffentlichen: composer install, migrate, Caches, queue:restart
 *     (Auftrag „deploy", auf Knopfdruck oder nach jeder Git-Veröffentlichung)
 *   - Queue-Worker als systemd-Dienst unter dem Konto der Webseite
 *   - Laravel-Planer (schedule:run) als systemd-Timer, jede Minute
 *
 * Root-Arbeit macht der Helfer sernuvio-phpapp, Kundencode läuft nie als root
 * und nie als Panel-Benutzer. Nur auf diesem Server (nicht auf Hosting-Knoten).
 */
final class PhpApp extends PackageJobs
{
    protected const HELPER = '/usr/local/sbin/sernuvio-phpapp';
    protected const SETTINGS = '/etc/sernuvio/phpapp.ini';
    protected const REQUEST_VAR = 'SERNUVIO_PHPAPP';
    protected const NAME = 'phpapp';
    protected const BINARY_KEY = 'php';
    protected const JOBS = 'phpapp-jobs';
    protected const LOCAL_ONLY = true;
    protected const TIMEOUT = 1800;

    public const WEB_DIRS = ['', 'public'];

    /** artisan-Befehle für den Knopf; der Helfer hat dieselbe Liste. */
    public const ARTISAN = ['migrate', 'migrate:status', 'config:cache', 'config:clear', 'route:cache', 'route:clear',
        'view:cache', 'view:clear', 'cache:clear', 'optimize', 'optimize:clear', 'storage:link', 'queue:restart',
        'down', 'up', 'about'];

    /** @return list<string> */
    public static function actions(): array
    {
        return ['deploy', 'artisan'];
    }

    public static function validPackage(string $name): bool
    {
        return false;
    }

    public static function validWebDir(string $dir): bool
    {
        return in_array($dir, self::WEB_DIRS, true);
    }

    public static function validQueues(string $queues): bool
    {
        return $queues === '' || preg_match('/^[A-Za-z0-9_-]{1,40}(,[A-Za-z0-9_-]{1,40}){0,9}$/D', $queues) === 1;
    }

    /** Ein eigenes Konto gibt es nur mit Isolation. */
    public static function hasAccount(array $website): bool
    {
        return SiteIsolation::enabled($website);
    }

    public static function unavailableReason(array $website): string
    {
        if (!static::isRemote($website) && !SiteIsolation::enabled($website)) {
            return t('phpapp.needs_isolation');
        }

        return parent::unavailableReason($website);
    }

    /** Laravel erkannt? artisan im Verzeichnis der Webseite. @param array<string, mixed> $website */
    public static function detected(array $website): bool
    {
        $wurzel = static::root($website);

        return $wurzel !== null && is_file($wurzel . '/artisan') && !is_link($wurzel . '/artisan');
    }

    /**
     * @param array<string, mixed> $website
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    protected static function payload(array $website, array $job): array
    {
        $einstellungen = self::settings($website);
        $befehl = (string) ($job['command'] ?? '');

        return [
            'php' => preg_match('/^[5-8]\.[0-9]$/D', (string) ($website['php_version'] ?? '')) === 1 ? (string) $website['php_version'] : '',
            'migrate' => $einstellungen['migrate_on_deploy'],
            'command' => in_array($befehl, self::ARTISAN, true) ? $befehl : '',
        ];
    }

    /**
     * @param array<string, mixed> $website
     * @return array{worker: bool, scheduler: bool, queues: string, memory: int, migrate_on_deploy: bool, deploy_after_git: bool, configured: bool}
     */
    public static function settings(array $website): array
    {
        try {
            return (new PhpAppRepository())->forWebsite((int) $website['id']);
        } catch (\Throwable) {
            return ['worker' => false, 'scheduler' => false, 'queues' => '', 'memory' => 256, 'migrate_on_deploy' => true,
                'deploy_after_git' => true, 'configured' => false];
        }
    }

    public static function memoryMax(): int
    {
        return max(64, min(65536, (int) (static::setting('memory_max') ?? 1024)));
    }

    /**
     * @param array<string, mixed> $website
     * @return array<string, mixed>
     */
    public static function info(array $website): array
    {
        $id = (int) $website['id'];

        return [
            'detected' => static::detected($website),
            'web_dir' => (string) ($website['web_dir'] ?? ''),
            'has_public' => ($wurzel = static::root($website)) !== null && is_dir($wurzel . '/public') && !is_link($wurzel . '/public'),
            'settings' => self::settings($website),
            'result' => static::stored($id, 'result') ?? [],
        ];
    }

    protected static function afterRun(int $id): void
    {
        $ergebnis = static::takeResult($id);
        if ($ergebnis !== null) {
            static::store($id, 'result', $ergebnis + ['finished' => time()]);
        }
    }

    /** Einen artisan-Befehl einreihen. @param array<string, mixed> $website */
    public static function artisan(array $website, string $befehl): void
    {
        if (!in_array($befehl, self::ARTISAN, true)) {
            throw new RuntimeException(t('phpapp.unknown_command'));
        }
        static::queue($website, 'artisan', [], ['command' => $befehl]);
    }

    /**
     * Webstamm umstellen ('' oder 'public') und die Konfiguration anwenden.
     *
     * @param array<string, mixed> $website
     */
    public static function setWebDir(array $website, string $dir): void
    {
        if (!self::validWebDir($dir) || !static::allowedOnWebsite($website)) {
            throw new RuntimeException(t('phpapp.not_allowed'));
        }
        $wurzel = static::root($website);
        if ($dir !== '' && ($wurzel === null || !is_dir($wurzel . '/' . $dir) || is_link($wurzel . '/' . $dir))) {
            throw new RuntimeException(t('phpapp.public_missing'));
        }
        (new WebsiteRepository())->setWebDir((int) $website['id'], $dir);
    }

    /**
     * Worker und Planer nach den Einstellungen einrichten. Gespeichert wird
     * vorher; scheitert der Helfer, bleibt die Einstellung und die Meldung sagt warum.
     *
     * @param array<string, mixed> $website
     * @param array{worker: bool, scheduler: bool, queues: string, memory: int, migrate_on_deploy: bool, deploy_after_git: bool} $werte
     * @return array{ok: bool, output: string, status: ?array<string, mixed>}
     */
    public static function saveSettings(array $website, array $werte): array
    {
        if (!static::allowedOnWebsite($website)) {
            throw new RuntimeException(t('phpapp.not_allowed'));
        }
        if (!self::validQueues($werte['queues'])) {
            throw new RuntimeException(t('phpapp.invalid_queues'));
        }
        $werte['memory'] = max(64, min(self::memoryMax(), $werte['memory']));
        $vorher = self::settings($website);
        (new PhpAppRepository())->save((int) $website['id'], $werte);

        $dienste = ['worker', 'scheduler', 'queues', 'memory'];
        $geaendert = array_intersect_key($vorher, array_flip($dienste)) !== array_intersect_key($werte, array_flip($dienste));
        if (!$geaendert && !($werte['worker'] || $werte['scheduler'])) {
            return ['ok' => true, 'output' => '', 'status' => null];
        }

        return self::service($website, 'apply');
    }

    /**
     * Synchroner Aufruf für die Dienste: apply, restart, disable, status, logs.
     *
     * @param array<string, mixed> $website
     * @return array{ok: bool, output: string, status: ?array<string, mixed>}
     */
    public static function service(array $website, string $aktion): array
    {
        if (!in_array($aktion, ['apply', 'restart', 'disable', 'status', 'logs'], true)) {
            throw new RuntimeException(t('phpapp.unknown_command'));
        }
        if (!static::allowedOnWebsite($website)) {
            throw new RuntimeException(t('phpapp.not_allowed'));
        }
        if (!static::installed()) {
            throw new RuntimeException(t('phpapp.not_installed'));
        }
        $werte = self::settings($website);
        $auftrag = json_encode([
            'action' => $aktion,
            'id' => (int) $website['id'],
            'domain' => SiteIsolation::origin($website),
            'php' => preg_match('/^[5-8]\.[0-9]$/D', (string) ($website['php_version'] ?? '')) === 1 ? (string) $website['php_version'] : '',
            'worker' => $werte['worker'],
            'scheduler' => $werte['scheduler'],
            'queues' => $werte['queues'],
            'memory' => $werte['memory'],
            'lines' => 300,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $lauf = ProcessRunner::run(['sudo', '-n', static::HELPER], null,
            [static::REQUEST_VAR => $auftrag, 'PATH' => '/usr/sbin:/usr/bin:/sbin:/bin'], 90, 262144, t('phpapp.start_failed'));
        $status = NodeApps::lastJson($lauf['output']);

        return ['ok' => $lauf['code'] === 0, 'output' => $aktion === 'logs' ? $lauf['output'] : NodeApps::cleanOutput($lauf['output']),
            'status' => $status];
    }

    /**
     * Nach einer Git-Veröffentlichung: den Ablauf einreihen, wenn eingeschaltet.
     *
     * @param array<string, mixed> $website
     */
    public static function afterGitDeploy(array $website): string
    {
        if (!static::detected($website) || !self::settings($website)['deploy_after_git']
            || !FeatureAccess::ownerAllows($website, 'phpapp')) {
            return '';
        }
        try {
            static::queueAsSystem($website, 'deploy');

            return 'Laravel: Veröffentlichung (composer install, migrate, Caches) eingereiht.';
        } catch (RuntimeException $fehler) {
            return 'Laravel: nicht eingereiht: ' . $fehler->getMessage();
        }
    }

    /**
     * Beim Löschen der Webseite: Worker und Planer abbauen. Danach kennt sie niemand mehr.
     *
     * @param array<string, mixed> $website
     */
    public static function retire(array $website): void
    {
        if (static::isRemote($website)) {
            return;
        }
        $repository = new PhpAppRepository();
        try {
            $werte = $repository->forWebsite((int) $website['id']);
        } catch (\Throwable) {
            return;
        }
        if (!$werte['configured']) {
            return;
        }
        if (static::installed() && ($werte['worker'] || $werte['scheduler'])) {
            $lauf = ProcessRunner::run(['sudo', '-n', static::HELPER], null, [static::REQUEST_VAR => json_encode([
                'action' => 'disable', 'id' => (int) $website['id'], 'domain' => SiteIsolation::origin($website),
            ], JSON_THROW_ON_ERROR), 'PATH' => '/usr/sbin:/usr/bin:/sbin:/bin'], 60, 65536, t('phpapp.start_failed'));
            if ($lauf['code'] !== 0) {
                throw new RuntimeException(t('phpapp.retire_failed') . ' ' . NodeApps::cleanOutput($lauf['output']));
            }
        }
        $repository->delete((int) $website['id']);
        static::forget((int) $website['id']);
    }
}
