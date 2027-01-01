<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\ContainerRepository;

/**
 * Eigene Docker-Container: beliebige Images, unabhängig von Webseiten, nur für Administratoren und nur auf diesem Server.
 *
 * Was ein Container höchstens darf, legt der root-Helfer sernuvio-docker fest (kein Ordner des Servers, keine Sonderrechte). Er tauscht
 * ihn auch im Hintergrund aus und behält die alte Fassung, wenn die neue nicht startet. Hier stehen Formular, Prüfung und Anzeige.
 */
final class Containers
{
    /**
     * Vorlagen, die das Formular ausfüllen. {password} wird ein neues Kennwort. Datenbanken sind nur auf dem Server selbst erreichbar.
     * license und url stehen auf /settings/licenses.
     */
    public const PRESETS = [
        'nginx' => ['name' => 'nginx', 'license' => 'BSD-2-Clause', 'url' => 'https://nginx.org', 'image' => 'nginx:stable-alpine', 'memory' => 128,
            'ports' => "8090:80", 'volumes' => '/usr/share/nginx/html', 'env' => ''],
        'mariadb' => ['name' => 'MariaDB', 'license' => 'GPL-2.0-only', 'url' => 'https://mariadb.org', 'image' => 'mariadb:lts', 'memory' => 512,
            'ports' => '127.0.0.1:3307:3306', 'volumes' => '/var/lib/mysql', 'env' => "MARIADB_ROOT_PASSWORD={password}\nMARIADB_DATABASE=app\nMARIADB_USER=app\nMARIADB_PASSWORD={password}"],
        'postgres' => ['name' => 'PostgreSQL', 'license' => 'PostgreSQL', 'url' => 'https://www.postgresql.org', 'image' => 'postgres:17-alpine', 'memory' => 512,
            'ports' => '127.0.0.1:5433:5432', 'volumes' => '/var/lib/postgresql/data', 'env' => "POSTGRES_DB=app\nPOSTGRES_USER=app\nPOSTGRES_PASSWORD={password}"],
        'valkey' => ['name' => 'Valkey', 'license' => 'BSD-3-Clause', 'url' => 'https://valkey.io', 'image' => 'valkey/valkey:8-alpine', 'memory' => 128,
            'ports' => '127.0.0.1:6380:6379', 'volumes' => '/data', 'env' => '', 'command' => 'valkey-server --save 60 1 --requirepass {password}'],
        'gitea' => ['name' => 'Gitea', 'license' => 'MIT', 'url' => 'https://about.gitea.com', 'image' => 'gitea/gitea:1', 'memory' => 512,
            'ports' => "3010:3000\n2223:22", 'volumes' => '/data', 'env' => 'GITEA__database__DB_TYPE=sqlite3'],
        'grafana' => ['name' => 'Grafana', 'license' => 'AGPL-3.0-only', 'url' => 'https://grafana.com/oss/grafana/', 'image' => 'grafana/grafana:latest', 'memory' => 512,
            'ports' => '3011:3000', 'volumes' => '/var/lib/grafana', 'env' => 'GF_SECURITY_ADMIN_PASSWORD={password}'],
        'jellyfin' => ['name' => 'Jellyfin', 'license' => 'GPL-2.0-only', 'url' => 'https://jellyfin.org', 'image' => 'jellyfin/jellyfin:latest', 'memory' => 2048,
            'ports' => '8096:8096', 'volumes' => "/config\n/cache\n/media", 'env' => ''],
    ];

    public const FIELDS = ['name', 'image', 'command', 'env', 'ports', 'volumes', 'group', 'memory', 'cpus', 'autostart'];

    public static function ready(): bool
    {
        return DockerApps::installed() && is_executable('/usr/bin/docker');
    }

    /** Das Formular für einen neuen Container. @return array<string, mixed> */
    public static function blank(string $preset = ''): array
    {
        $v = self::PRESETS[$preset] ?? [];
        $fuellen = static fn (string $text): string => (string) preg_replace_callback('/\{password\}/', static fn (): string => bin2hex(random_bytes(12)), $text);

        return ['name' => $v === [] ? '' : $preset, 'image' => $v['image'] ?? '', 'command' => $fuellen($v['command'] ?? ''), 'env' => $fuellen($v['env'] ?? ''),
            'ports' => $v['ports'] ?? '', 'volumes' => $v['volumes'] ?? '', 'group' => '', 'memory' => $v['memory'] ?? 512, 'cpus' => '1', 'autostart' => true];
    }

    /**
     * Aus dem Formular wird, was der Helfer versteht. Rein, für Tests.
     *
     * @param array<string, mixed> $f
     * @return array<string, mixed>
     */
    public static function spec(array $f): array
    {
        $name = trim((string) $f['name']);
        if (preg_match('/^[a-z][a-z0-9-]{1,39}$/D', $name) !== 1) {
            throw new RuntimeException(t('ct.bad_name'));
        }
        $image = trim((string) $f['image']);
        if (!DockerApps::validImage($image)) {
            throw new RuntimeException(t('ct.bad_image'));
        }
        $gruppe = trim((string) $f['group']);
        if ($gruppe !== '' && preg_match('/^[a-z][a-z0-9-]{1,19}$/D', $gruppe) !== 1) {
            throw new RuntimeException(t('ct.bad_group'));
        }
        $ports = [];
        foreach (self::lines((string) $f['ports']) as $zeile) {
            // Wie bei Docker: [127.0.0.1:]außen:innen[/udp]
            if (preg_match('/^(127\.0\.0\.1:)?(\d{1,5}):(\d{1,5})(?:\/(tcp|udp))?$/D', $zeile, $m) !== 1 || (int) $m[2] < 1024 || (int) $m[2] > 65535 || (int) $m[3] < 1 || (int) $m[3] > 65535) {
                throw new RuntimeException(t('ct.bad_port', ['line' => $zeile]));
            }
            $ports[] = ['host' => (int) $m[2], 'container' => (int) $m[3], 'proto' => $m[4] ?? 'tcp', 'public' => $m[1] === ''];
        }
        $ordner = self::lines((string) $f['volumes']);
        foreach ($ordner as $o) {
            if (preg_match('#^(/[A-Za-z0-9_][A-Za-z0-9_.-]*)+$#D', $o) !== 1 || preg_match('#^/(proc|sys|dev)(/|$)#', $o) === 1) {
                throw new RuntimeException(t(str_contains($o, ':') ? 'ct.no_bind' : 'ct.bad_volume', ['line' => $o]));
            }
        }
        $env = [];
        foreach (self::lines((string) $f['env']) as $zeile) {
            [$k, $v] = explode('=', $zeile, 2) + [1 => null];
            if ($v === null || preg_match('/^[A-Za-z_][A-Za-z0-9_.]{0,99}$/D', $k) !== 1) {
                // Ohne Wert: Er könnte ein Kennwort sein, das so in einer Meldung stünde
                throw new RuntimeException(t('ct.bad_env', ['line' => mb_substr($k, 0, 40)]));
            }
            $env[$k] = $v;
        }
        if (count($ports) > 20 || count($ordner) > 10 || count($env) > 100) {
            throw new RuntimeException(t('ct.too_many'));
        }

        return ['name' => $name, 'image' => $image, 'group' => $gruppe, 'command' => self::words((string) $f['command']), 'env' => $env, 'volumes' => $ordner, 'ports' => $ports,
            'memory' => max(32, min(1048576, (int) $f['memory'])), 'cpus' => max(0.1, min(64.0, round((float) str_replace(',', '.', (string) $f['cpus']), 2))), 'autostart' => (bool) $f['autostart']];
    }

    /** @return list<string> */
    private static function lines(string $text): array
    {
        return array_values(array_filter(array_map(trim(...), preg_split('/\R/', $text) ?: []), static fn (string $z): bool => $z !== '' && $z[0] !== '#'));
    }

    /** Einen Befehl in Wörter zerlegen, mit Anführungszeichen, aber ohne Shell. @return list<string> */
    public static function words(string $text): array
    {
        $aus = [];
        preg_match_all('/(?:"(?:[^"\\\\]|\\\\.)*"|\'[^\']*\'|[^\s"\'])+/', $text, $m);
        foreach ($m[0] as $wort) {
            $aus[] = (string) preg_replace_callback('/"((?:[^"\\\\]|\\\\.)*)"|\'([^\']*)\'/', static fn (array $t): string => isset($t[2]) ? $t[2] : (string) preg_replace('/\\\\(.)/', '$1', $t[1]), $wort);
        }

        return $aus;
    }

    /** @param array<string, mixed> $f @return int Nummer des Containers */
    public static function save(?array $alt, array $f): int
    {
        $spec = self::spec($f);
        $repository = new ContainerRepository();
        $id = (int) ($alt['id'] ?? 0);
        if ($repository->nameTaken($spec['name'], $id)) {
            throw new RuntimeException(t('ct.name_taken'));
        }
        $werte = Crypto::encrypt((string) json_encode(array_intersect_key($f, array_flip(self::FIELDS)), JSON_THROW_ON_ERROR));
        if ($id === 0) {
            $id = $repository->create($spec['name'], $spec['image'], $werte);
        }
        try {
            self::call(['action' => 'c-save', 'id' => $id, 'env' => (object) $spec['env']] + $spec);
        } catch (RuntimeException $fehler) {
            $alt === null && $repository->delete($id);
            throw $fehler;
        }
        $alt === null || $repository->update($id, $spec['name'], $spec['image'], $werte);
        AuditLog::record($alt === null ? 'container_created' : 'container_changed', $spec['name'], $spec['image']);

        return $id;
    }

    /** @return array<string, mixed>|null Zeile samt „values“ (Formular) */
    public static function find(int $id): ?array
    {
        $zeile = (new ContainerRepository())->find($id);
        if ($zeile === null) {
            return null;
        }
        $werte = json_decode(Crypto::decrypt((string) $zeile['settings']), true);

        return ['values' => (is_array($werte) ? $werte : []) + ['name' => $zeile['name'], 'image' => $zeile['image']] + self::blank()] + $zeile;
    }

    /** @param array<string, mixed> $c */
    public static function update(array $c): void
    {
        self::call(['action' => 'c-update', 'id' => (int) $c['id']]);
        AuditLog::record('container_updated', (string) $c['name'], (string) $c['image']);
    }

    /** @param array<string, mixed> $c */
    public static function delete(array $c): void
    {
        self::call(['action' => 'c-delete', 'id' => (int) $c['id']]);
        (new ContainerRepository())->delete((int) $c['id']);
        AuditLog::record('container_deleted', (string) $c['name'], (string) $c['image']);
    }

    /** Starten, stoppen, neu starten: ein eigener (Zeile) oder ein fremder (Name). @param array<string, mixed>|string $c */
    public static function power(array|string $c, string $was): void
    {
        if (!in_array($was, ['start', 'stop', 'restart'], true)) {
            throw new RuntimeException(t('docker.unknown_action'));
        }
        self::call(['action' => 'c-power', 'power' => $was] + self::target($c));
        AuditLog::record('container_' . $was, is_array($c) ? (string) $c['name'] : $c);
    }

    /** @param array<string, mixed>|string $c */
    public static function log(array|string $c): string
    {
        $text = mb_scrub(DockerApps::request(['action' => 'c-logs'] + self::target($c), 30)['output'], 'UTF-8');

        // Farben und andere Steuerzeichen; der Zeilenumbruch bleibt
        return mb_substr((string) preg_replace(['/\x1b\[[0-9;?]*[A-Za-z]/', '/[\x00-\x08\x0b-\x1f\x7f]/'], '', $text), -60000);
    }

    public static function prune(): void
    {
        self::call(['action' => 'c-prune'], 300);
    }

    /** @param array<string, mixed>|string $c @return array<string, mixed> */
    private static function target(array|string $c): array
    {
        return is_array($c) ? ['id' => (int) $c['id']] : ['name' => $c];
    }

    /** @param array<string, mixed> $auftrag */
    private static function call(array $auftrag, int $sekunden = 90): void
    {
        if (!self::ready()) {
            throw new RuntimeException(t('ct.not_ready'));
        }
        $lauf = DockerApps::request($auftrag, $sekunden);
        if ($lauf['code'] !== 0) {
            throw new RuntimeException(NodeApps::cleanOutput($lauf['output']) ?: t('docker.service_failed'));
        }
    }

    /**
     * Zeile und Stand zusammen. Rein, für Tests.
     *
     * @param array<string, mixed> $zeile
     * @param array<string, mixed>|null $stand aus DockerApps::overview()
     * @return array{state: string, error: string, kept: bool, busy: bool, live: ?array<string, mixed>, job: array<string, mixed>}
     */
    public static function state(array $zeile, ?array $stand): array
    {
        $id = (int) $zeile['id'];
        $live = $eigen = null;
        foreach ($stand['containers'] ?? [] as $c) {
            (int) ($c['own'] ?? 0) === $id && $live = $c;
        }
        foreach ($stand['own'] ?? [] as $e) {
            (int) $e['id'] === $id && $eigen = $e;
        }
        $job = (array) ($eigen['job'] ?? []);
        $arbeitet = (bool) ($eigen['busy'] ?? false);
        $gescheitert = !$arbeitet && ($job['state'] ?? '') === 'failed';

        return ['state' => match (true) {
            $stand === null => 'unknown',
            $arbeitet => ($job['action'] ?? '') === 'update' ? 'updating' : 'loading',
            $live === null => $gescheitert ? 'failed' : 'missing',
            in_array($live['state'], ['running', 'restarting', 'paused'], true) => (string) $live['state'],
            default => 'stopped',
        }, 'error' => $gescheitert ? ((string) ($job['error'] ?? '') ?: t('ct.interrupted')) : '', 'kept' => (bool) ($job['kept'] ?? false), 'busy' => $arbeitet, 'live' => $live, 'job' => $job];
    }

    /** Die Einrichtung von Docker über den Knopf. @return array<string, mixed>|null */
    public static function setupJob(): ?array
    {
        return SecurityAudit::toolJob('docker');
    }
}
