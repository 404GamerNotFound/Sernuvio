<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use DateTimeImmutable;
use RuntimeException;
use Sernuvio\Controllers\ApiError;
use Sernuvio\Plugin\Plugin;
use Sernuvio\Plugin\Refused;
use Sernuvio\Repositories\WebsiteRepository;
use Throwable;

/**
 * Plugins laden und an das Panel anschließen. Anleitung: docs/plugins.md
 *
 * Ein Plugin ist PHP-Code mit allen Rechten des Panels. Deshalb kommt es nur als root auf den Server
 * (bin/plugin.php) und wird nur geladen, wenn seine Dateien root gehören: Ein übernommenes Admin-Konto
 * soll keinen eigenen Code einschleusen können. In der Oberfläche wird nur ein- und ausgeschaltet.
 *
 * Ein fehlerhaftes Plugin darf das Panel nicht mitreißen: Ausnahmen werden protokolliert, nach einem
 * Absturz wird das Plugin beim nächsten Aufruf übersprungen, bis es jemand wieder einschaltet.
 */
final class Plugins
{
    /** Fassung der Schnittstelle. Wird nur erhöht, wenn alte Plugins sonst nicht mehr liefen. */
    public const API = 1;
    public const KEY = '/^[a-z][a-z0-9-]{1,30}$/D';
    public const DIR = '/opt/sernuvio-plugins';
    private const SETTING = 'plugins';
    private const FATAL = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR;

    /** @var array<string, Plugin> */
    private static array $loaded = [];
    /** @var array<string, list<array<string, mixed>>> Art der Andockstelle => Einträge, jeder mit „plugin“ */
    private static array $hooks = [];
    /** Welches Plugin gerade arbeitet, für die Schuldfrage nach einem Absturz. */
    private static string $running = '';

    // --- Laden -------------------------------------------------------------

    public static function dir(): string
    {
        return rtrim((string) App::config('plugins.dir', self::DIR), '/');
    }

    /** Alle eingeschalteten Plugins laden. Ein Fehler hier kostet höchstens das eine Plugin. */
    public static function load(): void
    {
        // Nicht als root (Helfer, install.sh) und nicht ohne Datenbank. Nur einmal: public/index.php ruft App::init() zweimal
        if (self::$loaded !== [] || (function_exists('posix_geteuid') && posix_geteuid() === 0) || !Database::exists()
            || getenv('SERNUVIO_NO_PLUGINS') === '1' || ($an = self::enabled()) === []) {
            return;
        }
        register_shutdown_function(static function (): void {
            $fehler = error_get_last();
            if (self::$running !== '' && $fehler !== null && ($fehler['type'] & self::FATAL) !== 0) {
                self::note(self::$running, 'crashed', $fehler['message'] . ' (' . basename($fehler['file']) . ':' . $fehler['line'] . ')');
            }
        });
        foreach ($an as $key => $version) {
            $manifest = self::manifest(self::dir() . '/' . $key);
            if ($manifest === null || self::problem($manifest) !== '' || self::remark($key, 'crashed') !== null) {
                continue;
            }
            $vorher = self::$hooks;
            $ok = self::call($key, static function () use ($manifest, $key, $version): bool {
                self::boot($manifest);
                if ($version !== $manifest['version']) {
                    self::migrate($manifest);
                    self::remember($key, $manifest['version']);
                }

                return true;
            }, [], false);
            if ($ok !== true) {
                // Halb angemeldet ist schlimmer als gar nicht
                self::$hooks = $vorher;
                unset(self::$loaded[$key]);
            }
        }
        // Fragt ein Plugin beim Laden nach der Sprache, ist die Sitzung noch nicht da: später neu bestimmen
        Translator::reset();
    }

    /** @param array<string, mixed> $manifest */
    private static function boot(array $manifest): void
    {
        $key = $manifest['key'];
        $dir = $manifest['dir'];
        $namensraum = 'Plugin\\' . str_replace(' ', '', ucwords(str_replace('-', ' ', $key))) . '\\';
        spl_autoload_register(static function (string $klasse) use ($namensraum, $dir): void {
            if (str_starts_with($klasse, $namensraum)) {
                $datei = $dir . '/src/' . str_replace('\\', '/', substr($klasse, strlen($namensraum))) . '.php';
                if (is_file($datei)) {
                    require $datei;
                }
            }
        });
        foreach (array_keys(Translator::SUPPORTED) as $sprache) {
            if (is_file($datei = $dir . '/lang/' . $sprache . '.php')) {
                Translator::add($sprache, 'plugin.' . $key . '.', (array) require $datei);
            }
        }
        self::$loaded[$key] = $plugin = new Plugin($key, $manifest);
        foreach ($manifest['docker'] as $name => $app) {
            self::register('docker', $key, ['name' => $name, 'app' => $app]);
            Translator::alias('docker.app_' . $name, static fn (): string => $plugin->label($app['description']));
            Translator::alias('docker.app_' . $name . '_after', static fn (): string => $plugin->label($app['after']));
        }
        $start = (static fn (string $datei): mixed => require $datei)($dir . '/plugin.php');
        if (!is_callable($start)) {
            throw new RuntimeException('plugin.php must return a function');
        }
        $start($plugin);
    }

    /** Die eigenen Tabellen eines Plugins anlegen, wie bei den Migrationen des Panels. @param array<string, mixed> $manifest */
    public static function migrate(array $manifest): void
    {
        if (is_dir($manifest['dir'] . '/migrations')) {
            $sperre = fopen(self::storage() . '/migrate.lock', 'ce');
            if ($sperre === false || !flock($sperre, LOCK_EX)) {
                throw new RuntimeException('migrate.lock');
            }
            try {
                (new Migrator($manifest['dir'] . '/migrations', 'plugin/' . $manifest['key'] . '/'))->run();
            } finally {
                fclose($sperre);
            }
        }
    }

    // --- Bestand -----------------------------------------------------------

    /**
     * plugin.json lesen und prüfen. null, wenn dort kein Plugin liegt.
     *
     * @return array<string, mixed>|null  „error“ ist leer, wenn alles stimmt
     */
    public static function manifest(string $dir): ?array
    {
        $roh = @file_get_contents($dir . '/plugin.json');
        if (!is_string($roh)) {
            return null;
        }
        $d = json_decode($roh, true);
        $d = is_array($d) ? $d : [];
        $text = static fn (string $feld, int $max = 200): string => is_scalar($d[$feld] ?? null) ? mb_substr(trim((string) $d[$feld]), 0, $max) : '';
        $url = $text('url');
        $braucht = is_array($d['requires'] ?? null) ? $d['requires'] : [];
        $aus = [
            'dir' => $dir, 'key' => $text('key'), 'name' => $text('name', 60), 'version' => $text('version', 30),
            'description' => $text('description', 300), 'author' => $text('author', 80), 'license' => $text('license', 40),
            'url' => str_starts_with($url, 'https://') ? $url : '', 'api' => (int) ($d['api'] ?? 0),
            'php' => (string) ($braucht['php'] ?? ''), 'sernuvio' => (string) ($braucht['sernuvio'] ?? ''),
            'extensions' => array_values(array_filter((array) ($braucht['extensions'] ?? []), 'is_string')),
            'docker' => [], 'includes' => [], 'error' => '',
        ];
        $fehler = match (true) {
            $d === [] => 'plugin.json is not valid JSON',
            preg_match(self::KEY, $aus['key']) !== 1 => 'key: lowercase letters, digits and hyphens only',
            $aus['name'] === '' => 'name is missing',
            preg_match('/^\d+\.\d+(\.\d+)?([.-][0-9A-Za-z.-]+)?$/D', $aus['version']) !== 1 => 'version: for example 1.0.0',
            $aus['api'] < 1 => 'api is missing (currently ' . self::API . ')',
            !is_file($dir . '/plugin.php') => 'plugin.php is missing',
            default => '',
        };
        foreach ($fehler === '' ? (array) ($d['docker'] ?? []) : [] as $name => $app) {
            $sauber = self::dockerApp((string) $name, (array) $app);
            if ($sauber === null) {
                $fehler = 'docker: ' . $name;
                break;
            }
            $aus['docker'][$name] = $sauber;
        }

        foreach (array_slice((array) ($d['includes'] ?? []), 0, 50) as $teil) {
            if (is_array($teil) && is_string($teil['name'] ?? null)) {
                $aus['includes'][] = ['name' => mb_substr($teil['name'], 0, 60)] + self::licence($teil);
            }
        }

        return ['error' => $fehler] + $aus;
    }

    /** Lizenz und Projektseite eines mitgebrachten Teils. @param array<string, mixed> $d @return array{license: string, url: string} */
    public static function licence(array $d): array
    {
        return ['license' => is_string($d['license'] ?? null) ? mb_substr(trim($d['license']), 0, 60) : '',
            'url' => is_string($d['url'] ?? null) && str_starts_with($d['url'], 'https://') ? $d['url'] : ''];
    }

    /** @param array<string, mixed> $app @return array<string, mixed>|null */
    private static function dockerApp(string $name, array $app): ?array
    {
        $env = (array) ($app['env'] ?? []);
        $ok = preg_match(self::KEY, $name) === 1 && !isset(DockerCatalog::APPS[$name])
            && is_string($app['image'] ?? null) && DockerApps::validImage($app['image'])
            && (int) ($app['port'] ?? 0) >= 1024 && (int) $app['port'] <= 65535
            && count($env) === count(array_filter($env, 'is_scalar'));

        return !$ok ? null : [
            'name' => mb_substr((string) ($app['name'] ?? $name), 0, 60), 'image' => $app['image'], 'port' => (int) $app['port'],
            'memory' => max(64, min(1024, (int) ($app['memory'] ?? 256))), 'https' => (bool) ($app['https'] ?? false),
            'env' => array_map('strval', $env), 'description' => (string) ($app['description'] ?? ''), 'after' => (string) ($app['after'] ?? ''),
        ] + self::licence($app);
    }

    /** Warum ein Plugin hier nicht laufen kann, leer wenn alles passt. @param array<string, mixed> $m */
    public static function problem(array $m): string
    {
        if ($m['error'] !== '') {
            return t('plugins.broken', ['reason' => $m['error']]);
        }
        if (basename((string) $m['dir']) !== $m['key']) {
            return t('plugins.broken', ['reason' => 'folder name']);
        }
        if ($m['api'] > self::API || ($m['sernuvio'] !== '' && version_compare((string) App::config('version', '0'), $m['sernuvio'], '<'))) {
            return t('plugins.needs_newer', ['version' => $m['sernuvio'] ?: 'API ' . $m['api']]);
        }
        if ($m['php'] !== '' && version_compare(PHP_VERSION, $m['php'], '<')) {
            return t('plugins.needs_php', ['version' => $m['php']]);
        }
        if (($fehlt = array_filter($m['extensions'], static fn (string $e): bool => !extension_loaded($e))) !== []) {
            return t('plugins.needs_extension', ['names' => implode(', ', $fehlt)]);
        }
        if (is_file($m['dir'] . '/.off')) {
            return t('plugins.off_on_server');
        }

        return self::owned($m['dir']) ? '' : t('plugins.not_owned');
    }

    /** Gehört alles root, und kann niemand sonst schreiben? Abschaltbar nur in config/app.php, für die Entwicklung. */
    private static function owned(string $dir): bool
    {
        if (App::fileConfig('plugins.allow_unowned', false) === true) {
            return true;
        }
        foreach ([dirname($dir), $dir, $dir . '/plugin.json', $dir . '/plugin.php'] as $pfad) {
            $stat = @lstat($pfad);
            if ($stat === false || $stat['uid'] !== 0 || ($stat['mode'] & 0022) !== 0 || is_link($pfad)) {
                return false;
            }
        }

        return true;
    }

    /** @return list<array<string, mixed>> alles, was auf dem Server liegt, mit Zustand */
    public static function installed(): array
    {
        $an = self::enabled();
        $aus = [];
        foreach (glob(self::dir() . '/*/plugin.json') ?: [] as $datei) {
            $m = self::manifest(dirname($datei));
            if ($m === null) {
                continue;
            }
            $key = basename(dirname($datei));
            $aus[] = ['key' => $key] + $m + ['enabled' => isset($an[$key]), 'problem' => self::problem($m),
                'crashed' => self::remark($key, 'crashed'), 'failure' => self::remark($key, 'error'),
                'settings' => self::has('settings', $key), 'running' => isset(self::$loaded[$key])];
        }

        return $aus;
    }

    /** @return array<string, string> Kennung => Fassung, deren Tabellen angelegt sind */
    public static function enabled(): array
    {
        $liste = json_decode(SecuritySettings::get(self::SETTING, '[]'), true);

        return array_filter(is_array($liste) ? $liste : [], static fn (mixed $v, mixed $k): bool
            => is_string($v) && is_string($k) && preg_match(self::KEY, $k) === 1, ARRAY_FILTER_USE_BOTH);
    }

    public static function enable(string $key): void
    {
        $m = preg_match(self::KEY, $key) === 1 ? self::manifest(self::dir() . '/' . $key) : null;
        if ($m === null || ($grund = self::problem($m)) !== '') {
            throw new RuntimeException($grund ?? t('plugins.unknown'));
        }
        foreach (['crashed', 'error'] as $art) {
            @unlink(self::storage() . '/' . $key . '.' . $art);
        }
        // Ohne Fassung: Der nächste Aufruf legt die Tabellen an
        self::remember($key, self::enabled()[$key] ?? '');
    }

    public static function disable(string $key): void
    {
        $liste = self::enabled();
        unset($liste[$key]);
        SecuritySettings::save([self::SETTING => json_encode((object) $liste, JSON_THROW_ON_ERROR)]);
    }

    private static function remember(string $key, string $version): void
    {
        SecuritySettings::save([self::SETTING => json_encode([$key => $version] + self::enabled(), JSON_THROW_ON_ERROR)]);
    }

    // --- Fehler ------------------------------------------------------------

    /**
     * Code eines Plugins ausführen. Eine Ausnahme wird protokolliert, zurück kommt dann $default.
     *
     * @param array<int, mixed> $args
     */
    public static function call(string $key, callable $code, array $args = [], mixed $default = null): mixed
    {
        $vorher = self::$running;
        self::$running = $key;
        $puffer = ob_get_level();
        try {
            return $code(...$args);
        } catch (Refused | ApiError $e) {
            throw $e;
        } catch (Throwable $e) {
            while (ob_get_level() > $puffer) {
                ob_end_clean();
            }
            self::note($key, 'error', $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');

            return $default;
        } finally {
            self::$running = $vorher;
        }
    }

    private static function note(string $key, string $art, string $text): void
    {
        error_log('Sernuvio-Plugin ' . $key . ': ' . $text);
        try {
            file_put_contents(self::storage() . '/' . $key . '.' . $art,
                json_encode(['time' => time(), 'text' => mb_substr(AuditLog::clean($text, 500), 0, 500)], JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX);
        } catch (Throwable) {
            // steht schon im Fehlerprotokoll
        }
    }

    /** @return array{time: int, text: string}|null */
    private static function remark(string $key, string $art): ?array
    {
        $datei = App::root() . '/storage/plugins/' . $key . '.' . $art;
        $d = is_file($datei) ? json_decode((string) @file_get_contents($datei), true) : null;

        return is_array($d) ? ['time' => (int) ($d['time'] ?? 0), 'text' => (string) ($d['text'] ?? '')] : null;
    }

    public static function storage(string $key = ''): string
    {
        $dir = App::root() . '/storage/plugins' . ($key === '' ? '' : '/' . $key);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException($dir);
        }

        return $dir;
    }

    // --- Andockstellen -----------------------------------------------------

    /** Nur für Sernuvio\Plugin\Plugin. @param array<string, mixed> $entry */
    public static function register(string $type, string $key, array $entry): void
    {
        self::$hooks[$type][] = ['plugin' => $key] + $entry;
    }

    /** @return list<array<string, mixed>> */
    public static function hooks(string $type): array
    {
        return self::$hooks[$type] ?? [];
    }

    public static function has(string $type, string $key = ''): bool
    {
        foreach (self::hooks($type) as $eintrag) {
            if ($key === '' || $eintrag['plugin'] === $key) {
                return true;
            }
        }

        return false;
    }

    public static function get(string $key): ?Plugin
    {
        return self::$loaded[$key] ?? null;
    }

    private static function label(array $eintrag, string $feld = 'label'): string
    {
        return self::$loaded[$eintrag['plugin']]->label((string) $eintrag[$feld]);
    }

    /**
     * Jede Andockstelle dieser Art fragen und alles sammeln, was kein null ist.
     *
     * @return list<mixed>
     */
    private static function collect(string $type, mixed ...$args): array
    {
        $aus = [];
        foreach (self::hooks($type) as $eintrag) {
            $wert = self::call($eintrag['plugin'], $eintrag['code'], $args);
            if ($wert !== null) {
                $aus[] = $wert;
            }
        }

        return $aus;
    }

    /**
     * Ein Ereignis melden. Namen mit „…ing“ kommen vorher und dürfen mit Refused ablehnen.
     *
     * @param array<string, mixed> $data
     */
    public static function emit(string $event, array $data = []): void
    {
        foreach (self::hooks('event') as $eintrag) {
            if ($eintrag['event'] === $event || $eintrag['event'] === '*') {
                self::call($eintrag['plugin'], $eintrag['code'], [$data, $event]);
            }
        }
    }

    /** Einen Wert der Reihe nach durch alle Filter schicken. */
    public static function filter(string $name, mixed $value, mixed ...$args): mixed
    {
        foreach (self::hooks('filter') as $eintrag) {
            if ($eintrag['name'] === $name) {
                $neu = self::call($eintrag['plugin'], $eintrag['code'], [$value, ...$args], $value);
                // Ein Filter, der die Art des Werts ändert oder das return vergisst, wird übergangen
                $value = get_debug_type($neu) === get_debug_type($value) ? $neu : $value;
            }
        }

        return $value;
    }

    /** HTML an einer Stelle einer Seite einsetzen. */
    public static function slot(string $name, mixed ...$args): string
    {
        $aus = '';
        foreach (self::hooks('slot') as $eintrag) {
            if ($eintrag['name'] === $name) {
                $aus .= (string) self::call($eintrag['plugin'], $eintrag['code'], $args, '');
            }
        }

        return $aus;
    }

    // --- Oberfläche --------------------------------------------------------

    /** Seiten der Plugins an den Router hängen. Die eigenen Routen des Panels gewinnen immer. */
    public static function routes(Router $router): void
    {
        foreach (self::hooks('route') as $r) {
            $code = static function (array $params) use ($r): void {
                if ($r['website'] && ($params = self::websiteParams($r, $params)) === null) {
                    http_response_code(404);
                    View::render('error', ['title' => t('error.title', ['code' => 404]), 'code' => 404, 'message' => t('error.404')]);

                    return;
                }
                try {
                    if (self::call($r['plugin'], $r['code'], $r['website'] ? [$params['website'], $params] : [$params], false) !== false) {
                        if ($r['method'] === 'POST' && $r['back'] !== '') {
                            Response::redirect(str_replace('{id}', (string) ($params['website']['id'] ?? ''), $r['back']));
                        }

                        return;
                    }
                    $text = t('plugins.failed', ['name' => self::$loaded[$r['plugin']]->name()]);
                } catch (Refused $e) {
                    $text = $e->getMessage();
                    if ($r['method'] === 'POST' && $r['back'] !== '') {
                        Flash::set('error', $text);
                        Response::redirect(str_replace('{id}', (string) ($params['website']['id'] ?? ''), $r['back']));
                    }
                }
                http_response_code(500);
                View::render('error', ['title' => t('error.title', ['code' => 500]), 'code' => 500, 'message' => $text], Auth::check() ? 'layout' : 'layout-plain');
            };
            $anmeldung = $r['access'] !== 'public';
            $admin = $r['access'] === 'admin';
            $r['method'] === 'GET' ? $router->get($r['path'], $code, $anmeldung, $admin) : $router->post($r['path'], $code, $anmeldung, $admin, $r['csrf']);
        }
    }

    /** Die Webseite zu einer Seite laden und prüfen, ob dieses Konto sie dort sehen darf. */
    private static function websiteParams(array $r, array $params): ?array
    {
        $website = (new WebsiteRepository())->find((int) ($params['id'] ?? 0));

        return $website !== null && self::mayWebsite($r, $website) ? ['website' => $website] + $params : null;
    }

    /** @param array<string, mixed> $website */
    private static function mayWebsite(array $r, array $website): bool
    {
        if (Auth::isAdmin()) {
            return true;
        }
        if ($r['access'] === 'admin') {
            return false;
        }

        return $r['feature'] !== '' ? FeatureAccess::onWebsite($website, $r['feature'])
            : Auth::id() !== null && (int) ($website['owner_id'] ?? 0) === Auth::id();
    }

    /** @return list<array{url: string, label: string, icon: string, match: string}> */
    public static function menu(): array
    {
        $aus = [];
        foreach (self::hooks('menu') as $m) {
            if ($m['access'] !== 'admin' || Auth::isAdmin()) {
                $aus[] = ['url' => $m['url'], 'label' => self::label($m), 'icon' => Icons::exists($m['icon']) ? $m['icon'] : 'package', 'match' => 'prefix'];
            }
        }

        return $aus;
    }

    /** Bereiche für die Detailseite einer Webseite. @param array<string, mixed> $website @return array<string, array<string, mixed>> */
    public static function websitePages(array $website): array
    {
        $aus = [];
        foreach (self::hooks('websitePage') as $s) {
            if (self::mayWebsite($s, $website)) {
                $aus['plugin-' . $s['plugin'] . '-' . $s['slug']] = ['title' => self::label($s), 'group' => $s['group'],
                    'icon' => Icons::exists($s['icon']) ? $s['icon'] : 'package',
                    'url' => '/websites/' . (int) $website['id'] . '/p/' . $s['plugin'] . '/' . $s['slug'],
                    'note' => $s['note'] === null ? '' : (string) self::call($s['plugin'], $s['note'], [$website], '')];
            }
        }

        return $aus;
    }

    /** @param array<string, mixed> $website @return list<array{label: string, value: string, url: string, icon: string}> */
    public static function websiteFacts(array $website): array
    {
        return array_map(static fn (array $f): array => ['label' => (string) ($f['label'] ?? ''), 'value' => (string) ($f['value'] ?? ''),
            'url' => (string) ($f['url'] ?? ''), 'icon' => (string) ($f['icon'] ?? 'package')], array_filter(self::collect('websiteFact', $website), 'is_array'));
    }

    /** @return list<string> Adressen der Stylesheets („css“) oder Skripte („js“) aller Plugins */
    public static function assets(string $art): array
    {
        return array_map(static fn (array $a): string => self::$loaded[$a['plugin']]->asset($a['file']),
            array_values(array_filter(self::hooks('asset'), static fn (array $a): bool => str_ends_with($a['file'], '.' . $art))));
    }

    // --- Server und Dienste --------------------------------------------------

    /** @return list<array<string, mixed>> Punkte für die Systemprüfung */
    public static function checks(): array
    {
        $aus = [];
        foreach (self::hooks('check') as $c) {
            $r = self::call($c['plugin'], $c['code'], [], ['state' => SystemCheck::WARN, 'detail' => t('plugins.failed', ['name' => $c['plugin']])]);
            if (is_array($r)) {
                $aus[] = ['id' => 'plugin-' . $c['plugin'], 'label' => self::label($c), 'action' => null,
                    'state' => in_array($r['state'] ?? '', [SystemCheck::OK, SystemCheck::WARN, SystemCheck::FAIL], true) ? $r['state'] : SystemCheck::WARN,
                    'detail' => (string) ($r['detail'] ?? ''), 'hint' => (string) ($r['hint'] ?? '')];
            }
        }

        return $aus;
    }

    /** @return list<array<string, mixed>> Hinweise für Startseite, API und App */
    public static function alerts(array $websites, bool $admin): array
    {
        $aus = [];
        foreach (self::hooks('alert') as $a) {
            foreach ((array) self::call($a['plugin'], $a['code'], [$websites, $admin], []) as $h) {
                if (is_array($h) && isset($h['key'], $h['title'])) {
                    $pfad = (string) ($h['path'] ?? '');
                    $aus[] = ['key' => 'plugin:' . $a['plugin'] . ':' . $h['key'],
                        'level' => in_array($h['level'] ?? '', ['high', 'medium', 'low'], true) ? $h['level'] : 'medium',
                        'title' => (string) $h['title'], 'detail' => (string) ($h['detail'] ?? ''),
                        'website_id' => isset($h['website_id']) ? (int) $h['website_id'] : null, 'path' => Response::isLocalPath($pfad) ? $pfad : '/'];
                }
            }
        }

        return $aus;
    }

    /** @return list<array{name: string, type: string, ttl: int, content: string, prefix: string}> geprüfte Einträge für neue DNS-Zonen */
    public static function dnsRecords(string $zone): array
    {
        $aus = [];
        foreach (self::collect('dns', rtrim($zone, '.')) as $liste) {
            foreach ((array) $liste as $r) {
                $typ = strtoupper((string) ($r['type'] ?? ''));
                $name = trim((string) ($r['name'] ?? ''), '.');
                $inhalt = DnsRecords::content($typ, (string) ($r['content'] ?? ''));
                $voll = DnsRecords::fqdn($name === '' || $name === '@' ? $zone : $name . '.' . $zone);
                if ($inhalt !== null && $voll !== null) {
                    $aus[] = ['name' => $voll, 'type' => $typ, 'ttl' => DnsRecords::TTL_DEFAULT, 'content' => $inhalt,
                        'prefix' => $typ === 'TXT' ? mb_substr($inhalt, 0, 8) : ''];
                }
            }
        }

        return $aus;
    }

    /** Eine Meldung an alle Wege der Plugins geben. Liefert, wie viele es gibt. */
    public static function notify(string $subject, string $body): int
    {
        self::collect('notifier', $subject, $body);

        return count(self::hooks('notifier'));
    }

    /** @return list<\Sernuvio\Payments\PaymentGateway> */
    public static function gateways(): array
    {
        return array_values(array_filter(self::collect('gateway'), static fn (mixed $g): bool => $g instanceof \Sernuvio\Payments\PaymentGateway));
    }

    /** @return array<string, array<string, mixed>> Kennung => ['name', 'login', …] */
    public static function cms(): array
    {
        return array_column(self::hooks('cms'), null, 'key');
    }

    /** @return array<string, array<string, mixed>> */
    public static function dockerApps(): array
    {
        return array_column(self::hooks('docker'), 'app', 'name');
    }

    /** @return list<string> Kennungen der zuschaltbaren Funktionen */
    public static function features(): array
    {
        return array_column(self::hooks('feature'), 'key');
    }

    /**
     * Pfade, die der Webserver bei dieser Webseite nie ausliefern soll, etwa Konten und Protokolle eines CMS.
     *
     * @param array<string, mixed> $website
     * @return array{paths: string, in: string, ext: string} fertige Muster, leer wenn nichts zu sperren ist
     */
    public static function denied(array $website, string $documentRoot): array
    {
        $pfade = [];
        $in = [];
        $endungen = [];
        foreach (self::cms() as $key => $cms) {
            if (($website['installing_cms'] ?? '') === $key || ($cms['detect'] !== '' && is_file($documentRoot . '/' . $cms['detect']))) {
                $pfade = [...$pfade, ...$cms['deny']];
                $in = [...$in, ...$cms['deny_in']];
                $endungen = [...$endungen, ...$cms['deny_ext']];
            }
        }
        foreach (self::collect('deny', $website) as $liste) {
            $pfade = [...$pfade, ...array_filter((array) $liste, 'is_string')];
        }

        return self::denyPatterns($pfade, $in, $endungen);
    }

    /**
     * @param list<string> $paths @param list<string> $in @param list<string> $ext
     * @return array{paths: string, in: string, ext: string}
     */
    public static function denyPatterns(array $paths, array $in, array $ext): array
    {
        $muster = static function (array $liste): string {
            $gut = array_filter(array_map(static fn (string $p): string => trim($p, '/'), $liste), static fn (string $p): bool
                => preg_match('#^[A-Za-z0-9_][A-Za-z0-9_.-]*(/[A-Za-z0-9_][A-Za-z0-9_.-]*)*$#D', $p) === 1);

            return str_replace('.', '\\.', implode('|', array_unique($gut)));
        };
        $endungen = implode('|', array_unique(array_filter($ext, static fn (string $e): bool => preg_match('/^[a-z0-9]{1,8}$/D', $e) === 1)));
        $ordner = $muster($in);

        return ['paths' => $muster($paths), 'in' => $endungen === '' ? '' : $ordner, 'ext' => $ordner === '' ? '' : $endungen];
    }

    /** REST-API: /api/v1/plugins/<kennung>/<pfad>. @param array<string, mixed> $body */
    public static function api(string $method, string $key, string $path, array $body): mixed
    {
        foreach (self::hooks('api') as $a) {
            if ($a['plugin'] === $key && $a['method'] === $method && preg_match($a['regex'], '/' . trim($path, '/'), $treffer) === 1) {
                if ($a['access'] === 'admin' && !Auth::isAdmin()) {
                    throw new ApiError(403, 'forbidden', t('error.403'));
                }
                $fehler = new \stdClass();
                $aus = self::call($key, $a['code'], [array_filter($treffer, 'is_string', ARRAY_FILTER_USE_KEY), $body], $fehler);
                if ($aus === $fehler) {
                    throw new ApiError(500, 'plugin_failed', t('plugins.failed', ['name' => $key]));
                }

                return $aus;
            }
        }

        throw new ApiError(404, 'not_found', 'Unknown endpoint.');
    }

    // --- Planer und Kommandozeile ------------------------------------------

    /** Fällige Aufgaben der Plugins, je Lauf nacheinander. Eigener Prozess: Hängt eine, steht der Planer nicht. */
    public static function tick(DateTimeImmutable $now): void
    {
        $sperre = fopen(self::storage() . '/tick.lock', 'ce');
        if ($sperre === false || !flock($sperre, LOCK_EX | LOCK_NB)) {
            return;
        }
        $datei = self::storage() . '/tick.json';
        $stand = json_decode((string) @file_get_contents($datei), true);
        $stand = is_array($stand) ? $stand : [];
        foreach (self::hooks('schedule') as $a) {
            $id = $a['plugin'] . '/' . $a['name'];
            // Neu dazugekommen: ab jetzt zählen, nicht sofort loslaufen
            $zuletzt = isset($stand[$id]) ? $now->setTimestamp((int) $stand[$id]) : $now->modify('-1 minute');
            $faellig = CronExpression::parse($a['cron'])->nextRun($zuletzt);
            if ($faellig !== null && $faellig <= $now) {
                $stand[$id] = $now->getTimestamp();
                self::saveTick($datei, $stand);
                self::call($a['plugin'], $a['code']);
            } elseif (!isset($stand[$id])) {
                $stand[$id] = $now->getTimestamp();
                self::saveTick($datei, $stand);
            }
        }
        fclose($sperre);
    }

    /** @param array<string, int> $stand */
    private static function saveTick(string $datei, array $stand): void
    {
        file_put_contents($datei . '.neu', json_encode($stand, JSON_THROW_ON_ERROR));
        rename($datei . '.neu', $datei);
    }

    /** Vom Planer: abkoppeln, wenn es etwas zu tun geben kann. */
    public static function startTick(): void
    {
        if (self::has('schedule') && function_exists('popen')) {
            $lauf = @popen(escapeshellarg(App::phpCli()) . ' ' . escapeshellarg(App::root() . '/bin/plugin.php') . ' tick > /dev/null 2>&1 &', 'r');
            if ($lauf !== false) {
                pclose($lauf);
            }
        }
    }

    /** Nur für Tests. */
    public static function forgetAll(): void
    {
        self::$loaded = self::$hooks = [];
        self::$running = '';
    }

    /** Nur für Tests: ein Plugin ohne Datenbank und Einstellungen anmelden. @param array<string, mixed> $manifest */
    public static function bootForTest(array $manifest): void
    {
        self::boot($manifest);
    }
}
