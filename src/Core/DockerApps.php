<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\DockerAppRepository;
use Sernuvio\Repositories\NodeAppRepository;
use Throwable;

/**
 * Ein Docker-Container je isolierter Webseite, hinter dem Webserver.
 *
 * Der Webserver reicht an 127.0.0.1:<port> weiter — derselbe Weg wie bei
 * Node.js (VhostManager → nodePort), und derselbe Portbereich. Eine Webseite
 * hat entweder eine Node.js-Anwendung oder einen Container, nicht beides.
 *
 * Was laufen darf und wie, entscheidet der Helfer sernuvio-docker aus der
 * root-eigenen docker.ini (Apps aus dem Katalog, weitere Images, Grenzen). Das
 * Panel liest dieselbe Datei nur, um die Auswahl anzuzeigen.
 */
final class DockerApps
{
    private const HELPER = '/usr/local/sbin/sernuvio-docker';
    private const SETTINGS = '/etc/sernuvio/docker.ini';
    private const REQUEST_VAR = 'SERNUVIO_DOCKER';

    public const SERVICE = ['start', 'restart', 'stop', 'disable', 'pull'];

    public static function installed(): bool
    {
        return function_exists('proc_open') && is_executable(self::HELPER) && is_readable(self::SETTINGS);
    }

    /** @return array<string, string> */
    private static function settings(): array
    {
        $werte = @parse_ini_file(self::SETTINGS, false, INI_SCANNER_RAW);

        return is_array($werte) ? array_map('strval', $werte) : [];
    }

    /** Die erlaubten Images aus docker.ini, wie der Helfer sie liest. @return list<string> */
    public static function images(): array
    {
        return self::allowed(self::settings());
    }

    /** @param array<string, string> $settings docker.ini @return list<string> */
    public static function allowed(array $settings): array
    {
        $worte = static fn (string $schluessel): array => preg_split('/[\s,]+/', (string) ($settings[$schluessel] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $apps = $worte('apps');
        $liste = array_filter(DockerCatalog::apps(), static fn (string $kennung): bool => in_array('*', $apps, true) || in_array($kennung, $apps, true),
            ARRAY_FILTER_USE_KEY);

        return array_values(array_unique([...array_column($liste, 'image'), ...array_filter($worte('images'), self::validImage(...))]));
    }

    /** Wings nennt seine Container nach der Kennung des Spieleservers. */
    public static function isGameServer(string $name): bool
    {
        return preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}(_installer)?$/D', $name) === 1;
    }

    /**
     * Alle Container des Servers, auch fremde wie die der Spieleserver.
     *
     * @return array{containers: list<array<string, mixed>>, images: string, size: string, reclaimable: string}
     */
    public static function overview(): array
    {
        $lauf = self::run(['action' => 'list'], 30);
        $daten = NodeApps::lastJson($lauf['output']);
        if ($lauf['code'] !== 0 || !is_array($daten['containers'] ?? null)) {
            throw new RuntimeException(t('docker.start_failed') . ' ' . NodeApps::cleanOutput($lauf['output']));
        }

        return $daten;
    }

    /**
     * Für die REST-API: eine Zeile je Container, auch für eingerichtete, die gerade nicht laufen. Rein, für Tests.
     *
     * @param list<array<string, mixed>> $container aus overview()
     * @param array<int, array<string, mixed>> $apps Zeilen aus docker_apps, Schlüssel ist die Webseite
     * @param array<int, string> $own Namen der eigenen Container, Schlüssel ist die Nummer
     * @param array<int, array<string, mixed>> $websites Webseiten, die das Konto sehen darf, Schlüssel ist die Nummer
     * @return list<array<string, mixed>>
     */
    public static function inventory(array $container, array $apps, array $websites, bool $admin, array $own = []): array
    {
        $aus = [];
        $offen = array_intersect_key($apps, $websites);
        foreach ($container as $c) {
            $id = (int) ($c['website'] ?? 0);
            $eigen = isset($offen[$id]);
            if (!$eigen && !$admin) {
                continue;
            }
            unset($offen[$id]);
            // Eigene Container heißen für Docker svc-<Nummer>
            $nummer = $admin ? (int) ($c['own'] ?? 0) : 0;
            $aus[] = self::inventoryRow($eigen ? 'website-' . $id : ($nummer > 0 ? 'container-' . $nummer : (string) $c['name']), $eigen ? $websites[$id] : null,
                $own[$nummer] ?? (string) $c['name'], (string) $c['image'], (string) $c['state'])
                + ['cpu_percent' => is_numeric($cpu = rtrim((string) $c['cpu'], '%')) ? (float) $cpu : null,
                    'memory_used' => self::bytes(explode('/', (string) $c['memory'])[0]), 'memory_limit' => self::bytes(explode('/', (string) $c['memory'])[1] ?? '')];
        }
        foreach ($offen as $id => $app) {
            // Eingeschaltet, aber noch kein Container da: Docker lädt das Image
            $aus[] = self::inventoryRow('website-' . $id, $websites[$id], '', (string) $app['image'], (bool) $app['enabled'] ? 'loading' : 'exited')
                + ['cpu_percent' => null, 'memory_used' => null, 'memory_limit' => (int) $app['memory'] * 1048576];
        }

        return $aus;
    }

    /** @param array<string, mixed>|null $website @return array<string, mixed> */
    private static function inventoryRow(string $id, ?array $website, string $container, string $image, string $state): array
    {
        $app = $website === null ? null : DockerCatalog::keyOf($image);

        return ['id' => $id, 'name' => $app !== null ? DockerCatalog::apps()[$app]['name'] : ($website === null ? $container : $image), 'container' => $container,
            'image' => $image, 'state' => $state, 'website_id' => $website === null ? null : (int) $website['id'],
            'domain' => $website === null ? null : (string) $website['domain'], 'game_server' => self::isGameServer($container)];
    }

    /** „45.2MiB“ aus docker stats in Bytes. */
    public static function bytes(string $text): ?int
    {
        if (preg_match('/^([\d.]+)\s*([kKMGT]?)(i?)B$/D', trim($text), $t) !== 1) {
            return null;
        }

        return (int) round((float) $t[1] * ($t[3] === 'i' ? 1024 : 1000) ** (int) strpos(' KMGT', strtoupper($t[2]) ?: ' '));
    }

    public static function validImage(string $bild): bool
    {
        return strlen($bild) <= 200 && !str_starts_with($bild, '-')
            && preg_match('#^[a-z0-9]+([._-][a-z0-9]+)*(:[0-9]{1,5})?(/[a-z0-9]+([._-][a-z0-9]+)*)*(:[A-Za-z0-9_][A-Za-z0-9_.-]{0,127})?(@sha256:[a-f0-9]{64})?$#D', $bild) === 1;
    }

    public static function memoryMax(): int
    {
        return max(64, min(65536, (int) (self::settings()['memory_max'] ?? 1024)));
    }

    public static function cpuMax(): float
    {
        return max(0.1, min(64.0, (float) (self::settings()['cpu_max'] ?? 1)));
    }

    /** @param array<string, mixed> $website */
    public static function allowedOnWebsite(array $website): bool
    {
        if (PackageJobs::isRemote($website) || !SiteIsolation::enabled($website)) {
            return false;
        }

        return FeatureAccess::onWebsite($website, 'docker');
    }

    public static function available(): bool
    {
        return self::installed() && self::images() !== [] && is_executable(self::settings()['docker'] ?? '/usr/bin/docker');
    }

    /** @param array<string, mixed> $website */
    public static function unavailableReason(array $website): string
    {
        if (PackageJobs::isRemote($website)) {
            return t('docker.remote');
        }
        if (!SiteIsolation::enabled($website)) {
            return t('docker.needs_isolation');
        }
        if (!self::installed()) {
            return t('docker.not_installed');
        }
        if (!self::available()) {
            return t('docker.not_set_up');
        }

        return t('tile.package_access');
    }

    /**
     * @param array<string, mixed> $website
     * @return array{image: string, internal_port: int, port: ?int, memory: int, cpus: float, env: array<string, string>, enabled: bool, configured: bool}
     */
    public static function config(array $website): array
    {
        $vorgabe = ['image' => self::images()[0] ?? '', 'internal_port' => 8080, 'port' => null, 'memory' => min(256, self::memoryMax()),
            'cpus' => min(0.5, self::cpuMax()), 'env' => [], 'enabled' => false, 'configured' => false];
        try {
            $zeile = (new DockerAppRepository())->forWebsite((int) $website['id']);
        } catch (Throwable) {
            return $vorgabe;
        }
        if ($zeile === null) {
            return $vorgabe;
        }
        $env = [];
        if ((string) $zeile['env'] !== '') {
            $daten = json_decode(Crypto::decrypt((string) $zeile['env']), true);
            $env = is_array($daten) ? array_map('strval', $daten) : [];
        }

        return ['image' => (string) $zeile['image'], 'internal_port' => (int) $zeile['internal_port'], 'port' => (int) $zeile['port'],
            'memory' => (int) $zeile['memory'], 'cpus' => (float) $zeile['cpus'], 'env' => $env,
            'enabled' => (bool) $zeile['enabled'], 'configured' => true];
    }

    /**
     * Eine App aus dem Katalog einrichten und starten.
     *
     * @param array<string, mixed> $website
     * @return array{ok: bool, output: string, status: ?array<string, mixed>, vhost: bool}
     */
    public static function install(array $website, string $app): array
    {
        $vorlage = DockerCatalog::apps()[$app] ?? null;
        if ($vorlage === null) {
            throw new RuntimeException(t('docker.image_not_allowed'));
        }
        if ($vorlage['https'] && !(bool) $website['ssl_enabled']) {
            throw new RuntimeException(t('docker.needs_https', ['name' => $vorlage['name']]));
        }
        if (self::config($website)['configured']) {
            throw new RuntimeException(t('docker.remove_first'));
        }
        self::saveConfig($website, $vorlage['image'], $vorlage['port'], $vorlage['memory'], 1.0,
            NodeApps::envText(DockerCatalog::env($app, $website)));

        return self::service($website, 'start');
    }

    /** new, loading, updating, running, starting, failed oder stopped. @param array<string, mixed>|null $status */
    public static function state(bool $configured, ?array $status): string
    {
        $aktiv = (string) ($status['active'] ?? '');

        return match (true) {
            !$configured => 'new',
            (bool) ($status['pulling'] ?? false) => 'updating',
            // Die Einheit läuft, der Container fehlt noch: Docker lädt das Image
            $aktiv === 'active' && ($status['container'] ?? 'running') === '' => 'loading',
            $aktiv === 'active' => 'running',
            in_array($aktiv, ['activating', 'reloading'], true) => 'starting',
            $aktiv === 'failed' => 'failed',
            default => 'stopped',
        };
    }

    /**
     * Einstellungen speichern. Läuft der Container, startet er neu.
     *
     * @param array<string, mixed> $website
     * @return string leer heißt: geklappt; sonst die Ausgabe des gescheiterten Neustarts
     */
    public static function saveConfig(array $website, string $image, int $innen, int $memory, float $cpus, string $envText): string
    {
        if (!self::allowedOnWebsite($website)) {
            throw new RuntimeException(t('docker.not_allowed'));
        }
        if (!in_array($image, self::images(), true)) {
            throw new RuntimeException(t('docker.image_not_allowed'));
        }
        if ($innen < 1 || $innen > 65535) {
            throw new RuntimeException(t('docker.invalid_port'));
        }
        if (NodeApps::proxyPort($website) > 0) {
            throw new RuntimeException(t('docker.node_running'));
        }
        $env = NodeApps::parseEnv($envText);
        $repository = new DockerAppRepository();
        $bisher = $repository->forWebsite((int) $website['id']);
        $port = $bisher === null ? null : (int) $bisher['port'];
        if ($port === null) {
            [$min, $max] = NodeApps::portRange();
            $port = (new NodeAppRepository())->freePort($min, $max);
            if ($port === null) {
                throw new RuntimeException(t('nodejs.no_port'));
            }
        }
        $repository->save((int) $website['id'], [
            'image' => $image, 'internal_port' => $innen,
            'memory' => max(64, min(self::memoryMax(), $memory)), 'cpus' => max(0.1, min(self::cpuMax(), round($cpus, 2))),
            'env' => $env === [] ? '' : Crypto::encrypt((string) json_encode($env, JSON_THROW_ON_ERROR)),
        ], $port);

        if ($bisher !== null && (bool) $bisher['enabled']) {
            $ergebnis = self::service($website, 'restart');

            return $ergebnis['ok'] ? '' : $ergebnis['output'];
        }

        return '';
    }

    /**
     * Starten, neu starten, stoppen, entfernen, Image holen. Nach Start und
     * Stopp wird die Webserver-Konfiguration neu geschrieben: die Weitergabe
     * gibt es nur, solange der Container läuft.
     *
     * @param array<string, mixed> $website
     * @return array{ok: bool, output: string, status: ?array<string, mixed>, vhost: bool}
     */
    public static function service(array $website, string $aktion): array
    {
        if (!in_array($aktion, self::SERVICE, true)) {
            throw new RuntimeException(t('docker.unknown_action'));
        }
        if (!self::allowedOnWebsite($website)) {
            throw new RuntimeException(t('docker.not_allowed'));
        }
        if (!self::installed()) {
            throw new RuntimeException(t('docker.not_installed'));
        }
        $config = self::config($website);
        if (!$config['configured'] && $aktion !== 'disable') {
            throw new RuntimeException(t('docker.not_configured'));
        }
        if (in_array($aktion, ['start', 'restart'], true) && NodeApps::proxyPort($website) > 0) {
            throw new RuntimeException(t('docker.node_running'));
        }

        $lauf = self::call($website, $aktion, ['app' => [
            'image' => $config['image'], 'internal_port' => $config['internal_port'], 'port' => $config['port'],
            'memory' => $config['memory'], 'cpus' => $config['cpus'], 'env' => (object) $config['env'],
        ]], 120);
        $ok = $lauf['code'] === 0;
        $status = NodeApps::lastJson($lauf['output']);

        $vhost = false;
        if ($config['configured'] && $aktion !== 'pull') {
            $nachher = in_array($aktion, ['start', 'restart'], true) && ($ok || ($status['active'] ?? '') === 'active');
            (new DockerAppRepository())->setEnabled((int) $website['id'], $nachher);
            if ($nachher !== $config['enabled']) {
                $vhost = true;
            }
        }
        if ($aktion === 'disable') {
            (new DockerAppRepository())->delete((int) $website['id']);
            $vhost = $config['enabled'];
        }
        AuditLog::record('docker_' . $aktion, (string) $website['domain'], $ok ? $config['image'] : 'failed');

        return ['ok' => $ok, 'output' => NodeApps::cleanOutput($lauf['output']), 'status' => $status, 'vhost' => $vhost];
    }

    /** @param array<string, mixed> $website @return ?array<string, mixed> */
    public static function status(array $website): ?array
    {
        if (!self::installed() || !self::config($website)['configured']) {
            return null;
        }

        return NodeApps::lastJson(self::call($website, 'status', [], 30)['output']);
    }

    /** @param array<string, mixed> $website */
    public static function logs(array $website): string
    {
        return self::call($website, 'logs', ['lines' => 300], 30)['output'];
    }

    /** Für VhostManager: der Port, an den weitergereicht wird, oder 0. @param array<string, mixed> $website */
    public static function proxyPort(array $website): int
    {
        try {
            if ((int) ($website['id'] ?? 0) <= 0 || !SiteIsolation::enabled($website)) {
                return 0;
            }
            $zeile = (new DockerAppRepository())->forWebsite((int) $website['id']);
            if ($zeile === null || !(bool) $zeile['enabled']) {
                return 0;
            }
            [$min, $max] = NodeApps::portRange();
            $port = (int) $zeile['port'];

            return $port >= $min && $port <= $max ? $port : 0;
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * Für Sicherungen: den Container anhalten und seine Daten lesbar machen. Ohne das scheiterte die Sicherung
     * an Dateien, die nur die App lesen darf, und eine gerade schreibende Datenbank käme beschädigt ins Archiv.
     *
     * @param array<string, mixed> $website
     * @return bool ob danach thaw() nötig ist
     */
    public static function freeze(array $website): bool
    {
        try {
            if (!self::installed() || (new DockerAppRepository())->forWebsite((int) $website['id']) === null) {
                return false;
            }
            self::call($website, 'freeze', [], 120);

            return true;
        } catch (Throwable $fehler) {
            error_log('Docker vor der Sicherung: ' . $fehler->getMessage());

            return false;
        }
    }

    /** @param array<string, mixed> $website */
    public static function thaw(array $website): void
    {
        try {
            self::call($website, 'thaw', [], 60);
        } catch (Throwable $fehler) {
            // Der Helfer weckt den Container spätestens nach 15 Minuten selbst
            error_log('Docker nach der Sicherung: ' . $fehler->getMessage());
        }
    }

    /** Beim Löschen der Webseite den Container abbauen. @param array<string, mixed> $website */
    public static function retire(array $website): void
    {
        try {
            $zeile = (new DockerAppRepository())->forWebsite((int) $website['id']);
        } catch (Throwable) {
            return;
        }
        if ($zeile === null) {
            return;
        }
        if (self::installed()) {
            $lauf = self::call($website, 'disable', [], 60);
            if ($lauf['code'] !== 0) {
                throw new RuntimeException(t('docker.retire_failed') . ' ' . NodeApps::cleanOutput($lauf['output']));
            }
        }
        (new DockerAppRepository())->delete((int) $website['id']);
    }

    /**
     * @param array<string, mixed> $website
     * @param array<string, mixed> $extra
     * @return array{code: int, output: string}
     */
    private static function call(array $website, string $aktion, array $extra, int $timeout): array
    {
        return self::run($extra + ['action' => $aktion, 'id' => (int) $website['id'], 'domain' => SiteIsolation::origin($website)], $timeout);
    }

    /** Für Core\Containers. @param array<string, mixed> $request @return array{code: int, output: string} */
    public static function request(array $request, int $timeout): array
    {
        return self::run($request, $timeout);
    }

    /** @param array<string, mixed> $request @return array{code: int, output: string} */
    private static function run(array $request, int $timeout): array
    {
        $auftrag = json_encode($request, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        return ProcessRunner::run(['sudo', '-n', self::HELPER], null,
            [self::REQUEST_VAR => $auftrag, 'PATH' => '/usr/sbin:/usr/bin:/sbin:/bin'], $timeout, 262144, t('docker.start_failed'));
    }
}
