<?php
declare(strict_types=1);

namespace Sernuvio\Plugin;

use InvalidArgumentException;
use PDO;
use RuntimeException;
use Sernuvio\Core\App;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\CronExpression;
use Sernuvio\Core\Crypto;
use Sernuvio\Core\Database;
use Sernuvio\Core\FeatureAccess;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Icons;
use Sernuvio\Core\NotificationManager;
use Sernuvio\Core\Plugins;
use Sernuvio\Core\SecuritySettings;
use Sernuvio\Core\Translator;
use Sernuvio\Core\View;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * Die Schnittstelle für Plugins. plugin.php bekommt dieses Objekt und meldet damit an, was das Plugin beisteuert:
 *
 *     return static function (Sernuvio\Plugin\Plugin $plugin): void {
 *         $plugin->menu('Mein Plugin');
 *         $plugin->page('/', fn () => $plugin->render('start'));
 *     };
 *
 * Nur diese Klasse und Refused sind zugesagt. Alles unter Sernuvio\Core kann sich mit jeder Version ändern.
 * Vollständige Anleitung: docs/plugins.md
 *
 * Beschriftungen sind Schlüssel aus lang/<sprache>.php des Plugins oder, wenn es den Schlüssel nicht gibt, fertiger Text.
 * Zugriff: „admin“ (Vorgabe), „user“ (jedes angemeldete Konto) oder „public“ (ohne Anmeldung).
 */
final class Plugin
{
    private const ACCESS = ['admin', 'user', 'public'];
    private const FIELDS = ['text', 'textarea', 'password', 'number', 'bool', 'select'];
    /** Gruppen der Übersicht einer Webseite. */
    private const GROUPS = ['data', 'dev', 'security'];

    /** @param array<string, mixed> $manifest */
    public function __construct(private readonly string $key, private readonly array $manifest)
    {
    }

    // --- Über das Plugin ---------------------------------------------------

    public function key(): string
    {
        return $this->key;
    }

    public function name(): string
    {
        return (string) $this->manifest['name'];
    }

    public function version(): string
    {
        return (string) $this->manifest['version'];
    }

    /** Pfad einer Datei im Ordner des Plugins (nur lesen, er gehört root). */
    public function path(string $file = ''): string
    {
        return $this->manifest['dir'] . ($file === '' ? '' : '/' . ltrim($file, '/'));
    }

    /** Eigener Ordner für Daten, nur für das Panel lesbar. */
    public function storage(): string
    {
        return Plugins::storage($this->key);
    }

    /** Datenbank des Panels. Eigene Tabellen heißen plugin_<kennung>_… und entstehen in migrations/. */
    public function db(): PDO
    {
        return Database::connection();
    }

    public function log(string $text): void
    {
        error_log('Sernuvio-Plugin ' . $this->key . ': ' . $text);
    }

    /** Eintrag im Ereignisprotokoll des Panels. */
    public function audit(string $target, string $detail = ''): void
    {
        AuditLog::record('plugin_event', $target, $this->name() . ($detail === '' ? '' : ': ' . $detail));
    }

    // --- Texte und Adressen ------------------------------------------------

    /** Text aus lang/<sprache>.php. @param array<string, scalar> $params */
    public function t(string $key, array $params = []): string
    {
        return Translator::translate('plugin.' . $this->key . '.' . $key, $params);
    }

    /** Beschriftung: Schlüssel aus lang/ oder fertiger Text. */
    public function label(string $text): string
    {
        return $text !== '' && Translator::has($voll = 'plugin.' . $this->key . '.' . $text) ? Translator::translate($voll) : $text;
    }

    /** Adresse einer eigenen Seite. */
    public function url(string $path = '/'): string
    {
        return rtrim('/p/' . $this->key . '/' . ltrim($path, '/'), '/');
    }

    /** Adresse eines Bereichs bei einer Webseite. */
    public function websiteUrl(int $websiteId, string $slug): string
    {
        return '/websites/' . $websiteId . '/p/' . $this->key . '/' . $slug;
    }

    /** Adresse einer Datei aus assets/. */
    public function asset(string $file): string
    {
        return '/p/' . $this->key . '/assets/' . rawurlencode($file) . '?v=' . rawurlencode($this->version());
    }

    // --- Seiten ------------------------------------------------------------

    /** Seite unter /p/<kennung>/…; {name} im Pfad kommt als $params['name'] an. fn (array $params): void */
    public function page(string $path, callable $handler, string $access = 'admin'): void
    {
        $this->route('GET', '/p/' . $this->key, $path, $handler, $access);
    }

    /**
     * Formular oder Knopf. Danach geht es zurück auf $back (Vorgabe: die Startseite des Plugins).
     * csrf: false nur für Webhooks, die ein fremder Dienst aufruft; dann die Herkunft selbst prüfen.
     */
    public function action(string $path, callable $handler, string $access = 'admin', bool $csrf = true, ?string $back = '/'): void
    {
        $this->route('POST', '/p/' . $this->key, $path, $handler, $access, csrf: $csrf, back: $back === null ? '' : $this->url($back));
    }

    /** Eintrag in der Hauptleiste. */
    public function menu(string $label, string $path = '/', string $icon = 'package', string $access = 'admin'): void
    {
        $this->add('menu', ['label' => $label, 'url' => $this->url($path), 'icon' => $icon, 'access' => $this->access($access)]);
    }

    /**
     * Bereich bei jeder Webseite: Kachel, Eintrag in der Leiste und Seite.
     *
     * @param callable $show fn (array $website, array $params): void
     * @param callable|null $save fn (array $website, array $params): void  für das Formular (POST auf dieselbe Adresse)
     * @param callable|null $note fn (array $website): string  Zustand auf der Kachel
     * @param string $access admin oder user: dann sieht ihn auch der Besitzer der Webseite
     * @param string $feature nur mit dieser freigeschalteten Funktion (siehe feature())
     */
    public function websitePage(string $slug, string $label, callable $show, ?callable $save = null, string $icon = 'package',
        string $group = 'dev', string $access = 'admin', string $feature = '', ?callable $note = null): void
    {
        if (preg_match(Plugins::KEY, $slug) !== 1 || !in_array($group, self::GROUPS, true) || $access === 'public') {
            throw new InvalidArgumentException('websitePage: ' . $slug);
        }
        $feature = $feature === '' ? '' : $this->featureKey($feature);
        $this->add('websitePage', ['slug' => $slug, 'label' => $label, 'icon' => $icon, 'group' => $group, 'access' => $access,
            'feature' => $feature, 'note' => $note]);
        $this->route('GET', '/websites/{id}/p/' . $this->key, $slug, $show, $access, true, $feature);
        if ($save !== null) {
            $this->route('POST', '/websites/{id}/p/' . $this->key, $slug, $save, $access, true, $feature, back: '/websites/{id}/p/' . $this->key . '/' . $slug);
        }
    }

    /** Angabe im Kopf einer Webseite. fn (array $website): ?array{label, value, url?, icon?} */
    public function websiteFact(callable $code): void
    {
        $this->add('websiteFact', ['code' => $code]);
    }

    /**
     * HTML an einer Stelle einsetzen. Eingaben darin mit e() absichern.
     *
     * Stellen: dashboard, website.overview (array $website), website.settings (array $website), user (array $user),
     * account, login, footer.
     */
    public function slot(string $name, callable $code): void
    {
        $this->add('slot', ['name' => $name, 'code' => $code]);
    }

    /** CSS (.css) oder JavaScript (.js) aus assets/ auf jeder Seite laden. */
    public function assets(string ...$files): void
    {
        foreach ($files as $file) {
            $this->add('asset', ['file' => $file]);
        }
    }

    /** Eigenes Symbol: Inhalt eines SVG mit viewBox 0 0 16 16. */
    public function icon(string $name, string $svg): void
    {
        Icons::add($name, $svg);
    }

    /** Vorlage aus templates/ im Rahmen des Panels ausgeben. $plugin steht darin bereit. @param array<string, mixed> $data */
    public function render(string $template, array $data = [], string $title = ''): void
    {
        $titel = $title === '' ? $this->name() : $this->label($title);
        View::render('@' . $this->key . '/' . $template, $data + ['plugin' => $this, 'title' => $titel, 'breadcrumb' => [['label' => $titel]]]);
    }

    /** Vorlage als Zeichenkette, zum Beispiel für slot(). @param array<string, mixed> $data */
    public function partial(string $template, array $data = []): string
    {
        return View::partial('@' . $this->key . '/' . $template, $data + ['plugin' => $this]);
    }

    /** Meldung auf der nächsten Seite: success, error oder info. */
    public function flash(string $type, string $text): void
    {
        Flash::set($type, $this->label($text));
    }

    // --- Einstellungen und Rechte ------------------------------------------

    /**
     * Einstellungen des Plugins. Das Formular dazu baut das Panel.
     *
     * @param array<string, array<string, mixed>> $fields Name => ['label', 'type', 'default', 'hint', 'options', 'min', 'max']
     */
    public function settings(array $fields): void
    {
        foreach ($fields as $name => $feld) {
            if (preg_match('/^[a-z][a-z0-9_]{0,40}$/D', (string) $name) !== 1 || !in_array($feld['type'] ?? 'text', self::FIELDS, true)) {
                throw new InvalidArgumentException('settings: ' . $name);
            }
        }
        $this->add('settings', ['fields' => $fields]);
    }

    /** @return array<string, array<string, mixed>> */
    public function fields(): array
    {
        $aus = [];
        foreach (Plugins::hooks('settings') as $s) {
            $aus += $s['plugin'] === $this->key ? $s['fields'] : [];
        }

        return $aus;
    }

    /** Gespeicherter Wert, sonst die Vorgabe. Zahlen kommen als int, Schalter als bool, Passwörter entschlüsselt. */
    public function setting(string $name): string|int|bool
    {
        $feld = $this->fields()[$name] ?? throw new InvalidArgumentException('setting: ' . $name);
        $wert = SecuritySettings::all()['plugin.' . $this->key . '.' . $name] ?? null;
        if ($wert !== null && ($feld['type'] ?? 'text') === 'password') {
            $wert = $wert === '' ? '' : Crypto::decrypt($wert);
        }
        $wert ??= $feld['default'] ?? '';

        return match ($feld['type'] ?? 'text') {
            'number' => (int) $wert,
            'bool' => (bool) $wert,
            default => (string) $wert,
        };
    }

    /** Wert speichern. Ungültiges lehnt es mit Refused ab. */
    public function saveSetting(string $name, mixed $value): void
    {
        $feld = $this->fields()[$name] ?? throw new InvalidArgumentException('setting: ' . $name);
        $art = $feld['type'] ?? 'text';
        $text = $art === 'bool' ? (in_array($value, [true, 1, '1', 'on'], true) ? '1' : '0') : trim(is_scalar($value) ? (string) $value : '');
        $ok = mb_strlen($text) <= 5000 && match ($art) {
            'number' => preg_match('/^-?\d{1,12}$/D', $text) === 1 && (int) $text >= ($feld['min'] ?? PHP_INT_MIN) && (int) $text <= ($feld['max'] ?? PHP_INT_MAX),
            'select' => array_key_exists($text, $feld['options'] ?? []),
            'textarea', 'bool' => true,
            default => !str_contains($text, "\n"),
        };
        if (!$ok) {
            throw new Refused(t('plugins.setting_invalid', ['name' => $this->label((string) ($feld['label'] ?? $name))]));
        }
        SecuritySettings::save(['plugin.' . $this->key . '.' . $name => $art === 'password' && $text !== '' ? Crypto::encrypt($text) : $text]);
    }

    /** Zuschaltbare Funktion für Pakete und Konten. Danach mit websitePage(feature: …) oder allows() benutzen. */
    public function feature(string $name, string $label, string $hint = ''): void
    {
        $key = $this->featureKey($name);
        Translator::alias('feature.' . $key, fn (): string => $this->label($label));
        Translator::alias('feature.' . $key . '_hint', fn (): string => $this->label($hint));
        $this->add('feature', ['key' => $key]);
    }

    /** Hat dieses Konto die Funktion? @param array<string, mixed> $user */
    public function allows(array $user, string $feature): bool
    {
        return FeatureAccess::allows($user, $this->featureKey($feature));
    }

    // --- Ereignisse, Aufgaben, Schnittstellen --------------------------------

    /**
     * Auf ein Ereignis reagieren. fn (array $data, string $event): void
     *
     * Vorher, mit Refused abzulehnen: website.creating, website.deleting.
     * Danach: backup.finished, cron.finished, git.deployed, cms.installed, vhost.applied und jeder Eintrag des
     * Ereignisprotokolls unter seinem Namen (login_ok, website_created, user_created, database_created …).
     * „*“ bekommt alles.
     */
    public function on(string $event, callable $code): void
    {
        $this->add('event', ['event' => $event, 'code' => $code]);
    }

    /**
     * Einen Wert verändern und zurückgeben. fn (mixed $value, …): mixed
     *
     * menu (Einträge der Hauptleiste), notification (['subject', 'body']), backup.exclude (Muster für tar, array $website).
     */
    public function filter(string $name, callable $code): void
    {
        $this->add('filter', ['name' => $name, 'code' => $code]);
    }

    /** Regelmäßige Aufgabe, Zeitplan in Cron-Schreibweise. fn (): void */
    public function schedule(string $name, string $cron, callable $code): void
    {
        if (!CronExpression::isValid($cron)) {
            throw new InvalidArgumentException('schedule: ' . $cron);
        }
        $this->add('schedule', ['name' => $name, 'cron' => $cron, 'code' => $code]);
    }

    /** Befehl für die Kommandozeile: php bin/plugin.php run <kennung> <name> … fn (array $args): int */
    public function command(string $name, callable $code): void
    {
        $this->add('command', ['name' => $name, 'code' => $code]);
    }

    /**
     * Adresse der REST-API unter /api/v1/plugins/<kennung>/… fn (array $params, array $body): mixed
     *
     * Rückgabe erscheint als „data“. Ablehnen mit Refused. POST verlangt einen Schlüssel mit Schreibrecht.
     */
    public function api(string $method, string $path, callable $code, string $access = 'admin'): void
    {
        if (!in_array($method, ['GET', 'POST'], true) || $access === 'public') {
            throw new InvalidArgumentException('api: ' . $method . ' ' . $path);
        }
        $regex = '#^' . preg_replace('#\\\\\{(\w+)\\\\\}#', '(?P<$1>[^/]+)', preg_quote('/' . trim($path, '/'), '#')) . '$#D';
        $this->add('api', ['method' => $method, 'regex' => $regex, 'code' => $code, 'access' => $this->access($access)]);
    }

    /** Punkt in der Systemprüfung. fn (): array{state: 'ok'|'warn'|'fail', detail: string, hint?: string} */
    public function check(string $label, callable $code): void
    {
        $this->add('check', ['label' => $label, 'code' => $code]);
    }

    /**
     * Hinweise unter „Braucht Aufmerksamkeit“. fn (array $websites, bool $admin): list<array{key, title, detail?, level?, path?, website_id?}>
     * Läuft bei jedem Aufruf der Startseite: nur Gespeichertes lesen, nichts messen.
     */
    public function alerts(callable $code): void
    {
        $this->add('alert', ['code' => $code]);
    }

    /** Weiterer Weg für Meldungen des Panels. fn (string $subject, string $body): void */
    public function notifier(callable $code): void
    {
        $this->add('notifier', ['code' => $code]);
    }

    /** Eine Meldung auf allen eingerichteten Wegen verschicken. */
    public function notify(string $subject, string $body): void
    {
        (new NotificationManager())->custom($subject, $body);
    }

    // --- Hosting -------------------------------------------------------------

    /**
     * Ein CMS für „Webseite anlegen“. Das Paket muss eine ZIP-Datei mit bekannter SHA-256-Prüfsumme sein.
     *
     *   name       Anzeigename
     *   login      Pfad der Anmeldung, z. B. /admin
     *   release    fn (string $phpVersion): array{version, url, sha256, folder}   folder: oberster Ordner im ZIP, leer wenn keiner
     *   install    Datei im Plugin, läuft im PHP der Webseite: return function (array $data, string $root): void
     *   configure  optional, fn (array $data): array<string, string>   Pfad im Webverzeichnis => Inhalt, vor der Installation
     *   database   false, wenn das CMS keine Datenbank braucht (Vorgabe true)
     *   php        kleinste PHP-Version
     *   detect     Datei, an der man das CMS im Webverzeichnis erkennt
     *   deny       Pfade, die der Webserver nie ausliefert; deny_in + deny_ext: Endungen nur in diesen Ordnern
     *
     * @param array<string, mixed> $cms
     */
    public function cms(string $key, array $cms): void
    {
        if (preg_match(Plugins::KEY, $key) !== 1 || in_array($key, ['empty', 'wordpress', 'drupal'], true) || isset(Plugins::cms()[$key])
            || !is_callable($cms['release'] ?? null) || !is_file($this->path((string) ($cms['install'] ?? '')))
            || !str_starts_with((string) ($cms['login'] ?? ''), '/')) {
            throw new InvalidArgumentException('cms: ' . $key);
        }
        $this->add('cms', ['key' => $key, 'name' => (string) ($cms['name'] ?? $key), 'login' => $cms['login'], 'release' => $cms['release'],
            'install' => $this->path($cms['install']), 'configure' => $cms['configure'] ?? null, 'database' => (bool) ($cms['database'] ?? true),
            'php' => (string) ($cms['php'] ?? ''), 'detect' => (string) ($cms['detect'] ?? ''), 'deny' => (array) ($cms['deny'] ?? []),
            'deny_in' => (array) ($cms['deny_in'] ?? []), 'deny_ext' => (array) ($cms['deny_ext'] ?? [])] + Plugins::licence($cms));
    }

    /**
     * Neueste Veröffentlichung eines GitHub-Projekts für cms(release: …), mit der Prüfsumme von GitHub.
     *
     * @param string $asset Muster für den Dateinamen, z. B. '/^grav-v[\d.]+\.zip$/'
     * @return array{version: string, url: string, sha256: string}
     */
    public function githubRelease(string $repository, string $asset): array
    {
        if (preg_match('#^[A-Za-z0-9._-]+/[A-Za-z0-9._-]+$#D', $repository) !== 1) {
            throw new InvalidArgumentException('githubRelease: ' . $repository);
        }
        $d = json_decode($this->http('https://api.github.com/repos/' . $repository . '/releases/latest'), true);
        foreach ((array) ($d['assets'] ?? []) as $a) {
            if (preg_match($asset, (string) ($a['name'] ?? '')) === 1 && str_starts_with((string) ($a['digest'] ?? ''), 'sha256:')) {
                return ['version' => ltrim((string) $d['tag_name'], 'v'), 'url' => (string) $a['browser_download_url'], 'sha256' => substr((string) $a['digest'], 7)];
            }
        }
        throw new RuntimeException('release');
    }

    /** Einträge für jede neue DNS-Zone. fn (string $zone): list<array{name, type, content}>   name „@“ ist die Zone selbst */
    public function dns(callable $code): void
    {
        $this->add('dns', ['code' => $code]);
    }

    /** Pfade, die der Webserver bei einer Webseite nie ausliefert. fn (array $website): list<string> */
    public function denyPaths(callable $code): void
    {
        $this->add('deny', ['code' => $code]);
    }

    /** Zahlungsanbieter. fn (): Sernuvio\Payments\PaymentGateway */
    public function paymentGateway(callable $code): void
    {
        $this->add('gateway', ['code' => $code]);
    }

    /** @return array<string, mixed>|null */
    public function website(int|string $idOrDomain): ?array
    {
        $webseiten = new WebsiteRepository();

        return is_int($idOrDomain) ? $webseiten->find($idOrDomain) : $webseiten->findByDomain($idOrDomain);
    }

    /** @return list<array<string, mixed>> */
    public function websites(): array
    {
        return (new WebsiteRepository())->all();
    }

    /**
     * HTTPS-Abruf mit geprüftem Zertifikat und Frist. Mit $json als POST. Ein Status ab 400 ist ein Fehler.
     *
     * @param array<string, mixed>|null $json
     * @param list<string> $headers
     */
    public function http(string $url, ?array $json = null, array $headers = [], int $timeout = 15): string
    {
        if (!str_starts_with($url, 'https://')) {
            throw new InvalidArgumentException('http: https only');
        }
        $curl = curl_init($url);
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => $timeout, CURLOPT_FAILONERROR => true, CURLOPT_USERAGENT => 'Sernuvio',
            CURLOPT_HTTPHEADER => [...$headers, ...($json === null ? [] : ['Content-Type: application/json'])]]
            + ($json === null ? [] : [CURLOPT_POSTFIELDS => json_encode($json, JSON_THROW_ON_ERROR)]));
        $antwort = curl_exec($curl);
        if (!is_string($antwort)) {
            throw new RuntimeException(parse_url($url, PHP_URL_HOST) . ': ' . curl_error($curl));
        }

        return $antwort;
    }

    // --- Intern --------------------------------------------------------------

    private function route(string $method, string $base, string $path, callable $handler, string $access, bool $website = false,
        string $feature = '', bool $csrf = true, string $back = ''): void
    {
        $path = trim($path, '/');
        if (preg_match('#^[A-Za-z0-9_{}/.-]*$#D', $path) !== 1 || str_starts_with($path, 'assets/')) {
            throw new InvalidArgumentException('page: ' . $path);
        }
        $this->add('route', ['method' => $method, 'path' => rtrim($base . '/' . $path, '/'), 'code' => $handler, 'access' => $this->access($access),
            'website' => $website, 'feature' => $feature, 'csrf' => $csrf, 'back' => $back]);
    }

    private function access(string $access): string
    {
        return in_array($access, self::ACCESS, true) ? $access : throw new InvalidArgumentException('access: ' . $access);
    }

    private function featureKey(string $name): string
    {
        return 'plugin_' . str_replace('-', '_', $this->key . '_' . $name);
    }

    /** @param array<string, mixed> $entry */
    private function add(string $type, array $entry): void
    {
        Plugins::register($type, $this->key, $entry);
    }
}
