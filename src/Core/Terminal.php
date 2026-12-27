<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\TerminalRepository;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * Sitzungen des Web-Terminals.
 *
 * **Diese Funktion ist die Ausnahme im Rechtemodell, und sie ist es
 * ausdrücklich.** Für alle übrigen zuschaltbaren Funktionen gilt
 * „freigeschaltet heißt ansehen, nicht bedienen“ (siehe FeatureAccess): der
 * Schalter öffnet einen Reiter, jede schreibende Route bleibt beim
 * Administrator. Ein Terminal lässt sich so nicht bauen — ein Terminal *ist*
 * Ausführung. Wer es freischaltet, gibt echte Rechte aus der Hand.
 *
 * Deshalb sind die Grenzen hier nicht die Oberfläche, sondern drei andere:
 *
 *   1. **Das Chroot.** Die Shell des Kunden läuft als das Konto seiner
 *      Webseite, in deren bestehendem Jail. Mehr als dieses Jail gibt es für
 *      sie nicht — kein /etc/shadow, kein /root, kein Weg nach oben.
 *   2. **Die Eigentumsprüfung.** Bei jedem Abruf, nicht nur beim Öffnen. Die
 *      Sitzungskennung allein reicht nie; sie wird gegen das angemeldete
 *      Konto gehalten.
 *   3. **Die Zeit.** Eine vergessene Sitzung schließt sich. Eine Shell, die
 *      über Nacht offen bleibt, ist eine Shell, die jemand übernehmen kann,
 *      der morgens an den Rechner kommt.
 *
 * Die Adminshell steht ausdrücklich **nicht** unter demselben Schalter. Sie
 * ist admin-only und läuft standardmäßig als Panel-Benutzer, nicht als root.
 */
final class Terminal
{
    /** Ohne Regung schließt sich eine Sitzung. Zehn Minuten sind eine Kaffeepause, keine Nachtschicht. */
    public const IDLE_SECONDS = 600;

    /** Und auch eine benutzte Sitzung endet. Nach vier Stunden ist sie älter als jede Arbeit daran. */
    public const MAX_SECONDS = 14400;

    /** Was an Ausgabe vorgehalten wird. Darüber hinaus fällt der Anfang weg — wie in jedem Terminal. */
    private const BUFFER = 524288;

    /** Wie viel beim Beschneiden übrig bleibt. */
    private const KEEP = 262144;

    /** Gleichzeitige Sitzungen je Konto. Mehr braucht niemand, und jede ist ein Prozess. */
    private const PER_USER = 3;

    /** Und insgesamt, damit ein Konto den Server nicht über seine Sitzungen auslastet. */
    private const TOTAL = 20;

    private const HELPER = '/usr/local/sbin/sernuvio-terminal';
    private const SETTINGS = '/etc/sernuvio/terminal.ini';

    public static function isToken(string $wert): bool
    {
        return (bool) preg_match('/^[a-f0-9]{32}$/D', $wert);
    }

    public static function directory(string $token): string
    {
        if (!self::isToken($token)) {
            throw new RuntimeException('Ungültige Sitzungskennung.');
        }

        return App::root() . '/storage/terminal/' . $token;
    }

    /**
     * Ist das Terminal auf diesem Server überhaupt einsatzbereit?
     *
     * Drei Dinge müssen stimmen, und alle drei sind Sache der Installation,
     * nicht der Oberfläche. Fehlt eines, soll die Oberfläche den Reiter gar
     * nicht erst anbieten — ein Knopf, der beim Drücken scheitert, ist
     * ärgerlicher als ein fehlender Knopf.
     */
    public static function available(): bool
    {
        return function_exists('proc_open')
            && is_executable(self::HELPER)
            && is_readable(self::SETTINGS);
    }

    /**
     * Unter welchem Konto eine Servershell hier liefe.
     *
     * Für die Spur: der Hauptserver schreibt auf, wo eine Shell lief, und
     * „als wer“ gehört bei einer Shell ohne Jail dazu.
     */
    public static function adminAccountName(): string
    {
        $eigenes = self::adminAccount();
        if ($eigenes !== '') {
            return $eigenes;
        }

        $konto = posix_getpwuid(posix_geteuid());

        return is_array($konto) ? (string) $konto['name'] : '';
    }

    /**
     * Das busybox, das in die Jails kopiert wird — oder null.
     *
     * @return ?array{path: string, static: bool}
     */
    public static function busybox(): ?array
    {
        $werte = @parse_ini_file(self::SETTINGS, false, INI_SCANNER_RAW);
        $pfad = is_array($werte) ? trim((string) ($werte['busybox'] ?? '/usr/bin/busybox')) : '';

        if ($pfad === '' || !is_file($pfad) || !is_executable($pfad)) {
            return null;
        }

        // Statisch oder dynamisch gebunden? Der Unterschied entscheidet, ob
        // im Jail noch ein Lader und eine libc liegen müssen. Gesucht wird
        // der Name des Laders im Programmkopf — genau genommen steht er im
        // PT_INTERP-Abschnitt, und der liegt am Anfang der Datei.
        $kopf = (string) @file_get_contents($pfad, false, null, 0, 4096);

        return ['path' => $pfad, 'static' => !str_contains($kopf, 'ld-linux')
            && !str_contains($kopf, 'ld.so')];
    }

    /** Läuft die Adminshell als eigenes Konto — oder als der Panel-Benutzer selbst? */
    public static function adminAccount(): string
    {
        $werte = @parse_ini_file(self::SETTINGS, false, INI_SCANNER_RAW);
        $name = is_array($werte) ? (string) ($werte['admin_user'] ?? '') : '';

        return preg_match('/^[a-z_][a-z0-9_-]{0,30}$/D', $name) === 1 ? $name : '';
    }

    /**
     * Darf dieses Konto ein Terminal für diese Webseite öffnen?
     *
     * Dieselbe Prüfung wie bei jedem anderen Reiter — Eigentum und
     * Freischaltung — plus zwei, die nur hier gelten: die Webseite muss
     * isoliert sein, und ohne Isolation gibt es kein Konto, in dessen Namen
     * die Shell laufen könnte. Eine Shell auf einer nicht isolierten Webseite
     * liefe als der Benutzer, dem der Webserver und das Panel gehören — das
     * wäre keine Kundenshell, das wäre der Server.
     *
     * @param array<string, mixed> $website
     */
    public static function allowedOnWebsite(array $website): bool
    {
        if (!FeatureAccess::onWebsite($website, 'terminal')) {
            return false;
        }

        // Liegt die Webseite auf einem Nebenserver, weiss dieser Server
        // nichts über ihr Chroot — sein Eintrag hat nicht einmal ein
        // Dokumentenverzeichnis. Die Isolation prüft der Knoten, bei dem die
        // Dateien liegen; hier wird entschieden, wer fragen darf.
        return self::isRemote($website) || SiteIsolation::enabled($website);
    }

    /**
     * Eine Sitzung beginnen, wo auch immer sie läuft. Benutzt vom Browser und von der App.
     * Wer darf, hat der Aufrufer vorher geprüft (allowedOnWebsite beziehungsweise Administrator).
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed>|null $website null für die Servershell
     * @param int $server Hosting-Knoten für die Servershell, 0 für diesen Server
     */
    public static function begin(array $user, ?array $website, int $server, int $columns, int $rows): string
    {
        if ($website === null) {
            return $server > 0 ? self::openAdminRemote($user, $server, $columns, $rows)
                : self::open($user, null, $columns, $rows);
        }
        if (self::isRemote($website)) {
            return self::openRemote($user, $website, $columns, $rows);
        }
        // Das Jail einer isolierten Webseite ist für internal-sftp gebaut und darum
        // leer. Bei jedem Öffnen, nicht nur wenn busybox fehlt: im Jail liegen Kopien,
        // und nach einem libc-Update trüge es sonst als Einziges noch die alte. Der
        // Helfer überspringt, was schon stimmt. Auf einem Knoten macht er das selbst.
        self::prepare($website);

        return self::open($user, $website, $columns, $rows);
    }

    /** Konsole einer virtuellen Maschine; wer sie öffnen darf, hat der Aufrufer über VmManager::find() geprüft. @param array<string, mixed> $vm */
    public static function beginVm(array $user, array $vm, int $columns, int $rows): string
    {
        return self::open($user, null, $columns, $rows, vm: $vm);
    }

    /**
     * Sitzung bei jedem Abruf neu prüfen: Gehört sie dem Konto, und darf es noch?
     * Wurde die Freischaltung inzwischen entzogen, endet sie hier.
     *
     * `site` (dieser Server) und `remote` (Knoten) zählen gleich. Prüfte man nur
     * `site`, bekäme ein Kunde auf einem Knoten ab dem ersten Tastendruck 403.
     *
     * @param array<string, mixed> $user
     * @return array{0: ?array<string, mixed>, 1: string} Sitzung, sonst null und `session` oder `revoked`
     */
    public static function check(string $token, array $user): array
    {
        $meta = self::session($token, $user);
        if ($meta === null) {
            return [null, 'session'];
        }
        if (in_array((string) $meta['mode'], ['site', 'remote'], true)) {
            $website = (new WebsiteRepository())->find((int) $meta['website_id']);
            $darf = $website !== null && self::allowedOnWebsite($website);
        } elseif ((string) $meta['mode'] === 'vm') {
            $darf = VmManager::find((int) ($meta['vm_id'] ?? 0), $user) !== null;
        } else {
            $darf = Role::isAdmin((string) ($user['role'] ?? ''));
        }
        if (!$darf) {
            self::stop($token);

            return [null, 'revoked'];
        }

        return [$meta, ''];
    }

    /**
     * Eine Sitzung beginnen.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed>|null $website null für die Adminshell
     */
    public static function open(array $user, ?array $website, int $columns, int $rows,
        bool $perUserLimit = true, ?array $vm = null): string
    {
        $columns = max(20, min(500, $columns));
        $rows = max(5, min(200, $rows));

        $buch = new TerminalRepository();
        $buch->prune();

        // Auf einem Nebenserver gilt die Grenze je Konto nicht: dort sind
        // alle Sitzungen dasselbe Konto, nämlich der Hauptserver. Die Grenze
        // hat er schon angewendet, bevor er weiterreichte — hier würde sie
        // jeden dritten Kunden aussperren.
        if ($perUserLimit && $buch->countForUser((int) $user['id']) >= self::PER_USER) {
            throw new RuntimeException(t('terminal.too_many_own'));
        }
        if ($buch->countOpen() >= self::TOTAL) {
            throw new RuntimeException(t('terminal.too_many_total'));
        }

        $token = bin2hex(random_bytes(16));
        $ordner = self::directory($token);

        if (!mkdir($ordner, 0770, true)) {
            throw new RuntimeException(t('terminal.start_failed'));
        }

        $meta = [
            'user_id' => (int) $user['id'],
            'website_id' => $website === null ? 0 : (int) $website['id'],
            'domain' => $vm !== null ? 'VM ' . $vm['name'] : ($website === null ? '' : SiteIsolation::origin($website)),
            'mode' => $vm !== null ? 'vm' : ($website === null ? 'admin' : 'site'),
            'vm_id' => (int) ($vm['id'] ?? 0),
            'columns' => $columns,
            'rows' => $rows,
            'started' => time(),
            'seen' => time(),
            'dropped' => 0,
            'pid' => 0,
        ];

        self::writeMeta($token, $meta);
        touch($ordner . '/in');
        touch($ordner . '/out');

        // Der Eintrag im Buch ist nicht die Sitzung, er ist die Spur. Wer
        // wann eine Shell geöffnet hat, muss ein Hostinganbieter beantworten
        // können, auch Monate später — die Dateien der Sitzung sind dann
        // längst weg.
        $buch->record($token, $meta);

        self::startWorker($token);

        return $token;
    }

    /**
     * Liegt die Webseite auf einem Nebenserver?
     *
     * Dann geschieht nichts davon hier. Der Hauptserver prüft, wer darf, und
     * reicht Tastatur und Bildschirm über WireGuard weiter; die Shell läuft
     * dort, wo die Dateien liegen. Alles andere wäre falsch — eine Shell auf
     * dem Hauptserver nützt nichts, wenn die Webseite drei Rechner weiter
     * liegt.
     *
     * @param array<string, mixed> $website
     */
    public static function isRemote(array $website): bool
    {
        return (int) ($website['hosting_server_id'] ?? 0) > 0;
    }

    /**
     * Eine Sitzung auf einem Nebenserver beginnen.
     *
     * Der Browser bekommt eine Kennung dieses Servers, nicht die des Knotens.
     * Das ist kein Zufall: die Kennung des Knotens gehört in die Leitung
     * zwischen den Servern und nicht in eine Adresszeile.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $website
     */
    public static function openRemote(array $user, array $website, int $columns, int $rows): string
    {
        $columns = max(20, min(500, $columns));
        $rows = max(5, min(200, $rows));

        $buch = new TerminalRepository();
        $buch->prune();

        if ($buch->countForUser((int) $user['id']) >= self::PER_USER) {
            throw new RuntimeException(t('terminal.too_many_own'));
        }

        $antwort = ClusterHosting::request($website, 'terminal-open',
            ['columns' => $columns, 'rows' => $rows]);

        $fremd = (string) ($antwort['token'] ?? '');
        if (!self::isToken($fremd)) {
            throw new RuntimeException(t('terminal.start_failed'));
        }

        $token = bin2hex(random_bytes(16));
        $ordner = self::directory($token);

        if (!mkdir($ordner, 0770, true)) {
            throw new RuntimeException(t('terminal.start_failed'));
        }

        $meta = [
            'user_id' => (int) $user['id'],
            'website_id' => (int) $website['id'],
            'domain' => (string) $website['domain'],
            'mode' => 'remote',
            'remote_token' => $fremd,
            'columns' => $columns,
            'rows' => $rows,
            'started' => time(),
            'seen' => time(),
            'dropped' => 0,
            'pid' => 0,
        ];

        self::writeMeta($token, $meta);
        $buch->record($token, $meta, '', (string) ($website['hosting_server_id'] ?? ''));

        return $token;
    }

    /** @return array<string, mixed>|null */
    public static function readMeta(string $token): ?array
    {
        $datei = self::directory($token) . '/meta.json';
        $roh = is_file($datei) ? @file_get_contents($datei) : false;
        $daten = is_string($roh) ? json_decode($roh, true) : null;

        return is_array($daten) ? $daten : null;
    }

    /** @param array<string, mixed> $meta */
    public static function writeMeta(string $token, array $meta): void
    {
        file_put_contents(self::directory($token) . '/meta.json',
            json_encode($meta, JSON_THROW_ON_ERROR), LOCK_EX);
    }

    /**
     * Gehört diese Sitzung diesem Konto?
     *
     * Bei **jedem** Abruf, nicht nur beim Öffnen. Die Kennung ist zufällig
     * und schwer zu raten, aber sie wandert durch Protokolle, Verläufe und
     * Lesezeichen. Eine Kennung, die für sich allein eine Shell öffnet, ist
     * ein Kennwort, das man versehentlich weitergibt.
     *
     * @param array<string, mixed> $user
     * @return array<string, mixed>|null
     */
    public static function session(string $token, array $user): ?array
    {
        if (!self::isToken($token)) {
            return null;
        }

        $meta = self::readMeta($token);
        if ($meta === null || (int) $meta['user_id'] !== (int) $user['id']) {
            return null;
        }

        return $meta;
    }

    /**
     * Die Felder, die jeder weitergereichte Abruf mitführen muss.
     *
     * `scope` entscheidet auf dem Knoten, ob eine Sitzung zu einer Webseite
     * oder zum Server selbst gehört. Fehlte es bei den Folgeabrufen, suchte
     * der Knoten eine Webseite zu einem Schlüssel, den es nicht gibt, und
     * wiese ab — die Shell wäre geöffnet und ab dem ersten Tastendruck tot.
     *
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $weitere
     * @return array<string, mixed>
     */
    private static function relayArguments(array $meta, array $weitere): array
    {
        $auftrag = ['token' => (string) ($meta['remote_token'] ?? '')] + $weitere;

        if ((string) ($meta['mode'] ?? '') === 'remote-admin') {
            $auftrag['scope'] = 'admin';
        }

        return $auftrag;
    }

    /**
     * Wohin eine Sitzung weitergereicht wird — oder null, wenn sie hier läuft.
     *
     * Abgeleitet aus den Metadaten und nicht als Parameter durchgereicht:
     * sonst müsste jeder Aufrufer wissen, ob eine Kennung lokal oder entfernt
     * ist, und einer vergisst es. Die Webseite wird frisch geladen, weil ihr
     * Hosting-Schlüssel sich geändert haben kann, seit die Sitzung begann.
     *
     * @param array<string, mixed> $meta
     * @return array<string, mixed>|null
     */
    public static function target(array $meta): ?array
    {
        $modus = (string) ($meta['mode'] ?? '');

        if ($modus === 'remote') {
            $website = (new WebsiteRepository())->find((int) $meta['website_id']);

            if ($website === null) {
                throw new RuntimeException(t('hosting.unavailable'));
            }

            return $website;
        }

        if ($modus === 'remote-admin') {
            return ClusterHosting::serverTarget((int) ($meta['server_id'] ?? 0));
        }

        return null;
    }

    /**
     * Eine Servershell auf einem Nebenserver beginnen.
     *
     * Der Knoten entscheidet für sich, unter welchem Konto sie läuft — seine
     * eigene terminal.ini, nicht die des Hauptservers. Ein Verbund, in dem
     * ein Server über die Rechte auf einem anderen bestimmt, wäre schwerer zu
     * durchschauen als einer, in dem jeder Server seine eigene Antwort gibt.
     *
     * @param array<string, mixed> $user
     */
    public static function openAdminRemote(array $user, int $serverId, int $columns, int $rows): string
    {
        $knoten = ClusterHosting::nodes();

        if (!isset($knoten[$serverId])) {
            throw new RuntimeException(t('terminal.unknown_server'));
        }

        $columns = max(20, min(500, $columns));
        $rows = max(5, min(200, $rows));

        $buch = new TerminalRepository();
        $buch->prune();

        if ($buch->countForUser((int) $user['id']) >= self::PER_USER) {
            throw new RuntimeException(t('terminal.too_many_own'));
        }

        $antwort = ClusterHosting::request(ClusterHosting::serverTarget($serverId),
            'terminal-open', ['scope' => 'admin', 'columns' => $columns, 'rows' => $rows]);

        $fremd = (string) ($antwort['token'] ?? '');
        if (!self::isToken($fremd)) {
            throw new RuntimeException(t('terminal.start_failed'));
        }

        $token = bin2hex(random_bytes(16));
        $ordner = self::directory($token);

        if (!mkdir($ordner, 0770, true)) {
            throw new RuntimeException(t('terminal.start_failed'));
        }

        $meta = [
            'user_id' => (int) $user['id'],
            'website_id' => 0,
            'domain' => '',
            'mode' => 'remote-admin',
            'server_id' => $serverId,
            'remote_token' => $fremd,
            'columns' => $columns,
            'rows' => $rows,
            'started' => time(),
            'seen' => time(),
            'dropped' => 0,
            'pid' => 0,
        ];

        self::writeMeta($token, $meta);
        $buch->record($token, $meta, (string) ($antwort['account'] ?? ''), (string) $knoten[$serverId]['name']);

        return $token;
    }

    /**
     * Eine Sitzung auf einem Nebenserver, geprüft gegen ihre Webseite.
     *
     * Auf dem Knoten gibt es keine Anmeldung — er vertraut der signierten
     * Leitung. Was er trotzdem prüfen kann und muss: dass die Kennung zu
     * **dieser** Webseite gehört. Ohne das könnte ein Fehler im Hauptserver
     * die Sitzung einer fremden Webseite weiterreichen, und der Knoten würde
     * gehorchen.
     *
     * @return array<string, mixed>|null
     */
    public static function nodeSession(string $token, int $websiteId): ?array
    {
        if (!self::isToken($token)) {
            return null;
        }

        $meta = self::readMeta($token);
        if ($meta === null || (int) ($meta['website_id'] ?? -1) !== $websiteId) {
            return null;
        }

        // Eine Servershell des Knotens gehört keiner Webseite, also wird sie
        // mit 0 angesprochen. Dann muss die Sitzung auch wirklich eine
        // Servershell sein — sonst wäre 0 ein Hauptschlüssel für jede Sitzung,
        // deren Webseite gerade gelöscht wurde.
        if ($websiteId === 0 && (string) ($meta['mode'] ?? '') !== 'admin') {
            return null;
        }

        return $meta;
    }

    /** Was der Browser getippt hat. */
    public static function write(string $token, string $data): void
    {
        if ($data === '') {
            return;
        }

        $meta = self::readMeta($token) ?? [];
        $ziel = self::target($meta);

        if ($ziel !== null) {
            ClusterHosting::request($ziel, 'terminal-input',
                self::relayArguments($meta, ['data' => base64_encode($data)]));
            self::touchSeen($token);

            return;
        }

        file_put_contents(self::directory($token) . '/in', $data, FILE_APPEND | LOCK_EX);
        self::touchSeen($token);
    }

    /**
     * Was die Shell ausgegeben hat, ab einer Stelle.
     *
     * Die Stelle zählt absolut über die ganze Sitzung, nicht ab Dateianfang.
     * Dadurch merkt die Oberfläche, wenn ihr etwas entgangen ist: liegt ihre
     * Stelle vor dem, was noch da ist, hat der Puffer in der Zwischenzeit
     * vorne etwas abgeworfen.
     *
     * @return array{data: string, offset: int, closed: bool, reason: string}
     */
    public static function read(string $token, int $since): array
    {
        $ordner = self::directory($token);
        $meta = self::readMeta($token) ?? [];
        $ziel = self::target($meta);

        if ($ziel !== null) {
            $antwort = ClusterHosting::request($ziel, 'terminal-output',
                self::relayArguments($meta, ['since' => $since]));

            self::touchSeen($token);

            if (($antwort['closed'] ?? false) === true) {
                self::finish($token, (string) ($antwort['reason'] ?? ''));
            }

            return [
                'data' => (string) base64_decode((string) ($antwort['data'] ?? ''), true),
                'offset' => (int) ($antwort['offset'] ?? $since),
                'closed' => (bool) ($antwort['closed'] ?? false),
                'reason' => (string) ($antwort['reason'] ?? ''),
            ];
        }

        $abgeworfen = (int) ($meta['dropped'] ?? 0);

        clearstatcache(true, $ordner . '/out');
        $groesse = is_file($ordner . '/out') ? (int) filesize($ordner . '/out') : 0;
        $ende = $abgeworfen + $groesse;

        $ab = $since < $abgeworfen ? 0 : $since - $abgeworfen;
        $daten = '';

        if ($ab < $groesse) {
            $datei = fopen($ordner . '/out', 'r');
            if ($datei !== false) {
                fseek($datei, $ab);
                $daten = (string) stream_get_contents($datei);
                fclose($datei);
            }
        }

        self::touchSeen($token);

        $schluss = is_file($ordner . '/schluss') ? (string) file_get_contents($ordner . '/schluss') : null;

        return [
            'data' => $daten,
            'offset' => $ende,
            'closed' => $schluss !== null,
            'reason' => trim((string) $schluss),
        ];
    }

    /** Vom Arbeiter: Ausgabe anhängen und den Puffer in Grenzen halten. */
    public static function appendOutput(string $token, string $data): void
    {
        $ordner = self::directory($token);
        file_put_contents($ordner . '/out', $data, FILE_APPEND | LOCK_EX);

        clearstatcache(true, $ordner . '/out');
        if ((int) filesize($ordner . '/out') <= self::BUFFER) {
            return;
        }

        $inhalt = (string) file_get_contents($ordner . '/out');
        $rest = substr($inhalt, -self::KEEP);
        $weg = strlen($inhalt) - strlen($rest);

        file_put_contents($ordner . '/out', $rest, LOCK_EX);

        $meta = self::readMeta($token);
        if ($meta !== null) {
            $meta['dropped'] = (int) ($meta['dropped'] ?? 0) + $weg;
            self::writeMeta($token, $meta);
        }
    }

    /** Die Oberfläche bittet um Schluss. */
    public static function stop(string $token): void
    {
        $meta = self::readMeta($token) ?? [];
        $weitergereicht = in_array((string) ($meta['mode'] ?? ''), ['remote', 'remote-admin'], true);

        if (!$weitergereicht) {
            // Hier läuft ein eigener Arbeiter; der sieht die Marke und räumt
            // selbst ab. Das ist wichtiger, als es aussieht: er muss die
            // Shell erst beenden, bevor die Sitzung als geschlossen gilt.
            @touch(self::directory($token) . '/stop');

            return;
        }

        try {
            $ziel = self::target($meta);

            if ($ziel !== null) {
                ClusterHosting::request($ziel, 'terminal-close',
                    self::relayArguments($meta, []));
            }
        } catch (RuntimeException) {
            // Der Knoten ist nicht erreichbar oder die Webseite ist weg. Seine
            // Sitzung läuft dann in den Zeitablauf — unschön, aber nicht
            // gefährlich, und von hier aus ist nichts mehr zu retten.
        }

        self::finish($token, 'closed');
    }

    /** Vom Arbeiter: die Sitzung ist zu Ende. */
    public static function finish(string $token, string $grund): void
    {
        @file_put_contents(self::directory($token) . '/schluss', $grund);
        (new TerminalRepository())->close($token, $grund);
    }

    /** Eine beendete Sitzung wegräumen. */
    public static function discard(string $token): void
    {
        $ordner = self::directory($token);
        foreach (['meta.json', 'in', 'out', 'schluss', 'stop', 'sperre'] as $name) {
            @unlink($ordner . '/' . $name);
        }
        @rmdir($ordner);
    }

    /**
     * Der Befehl, mit dem die Shell startet.
     *
     * @param array<string, mixed> $meta
     * @return list<string>
     */
    public static function shellCommand(array $meta): array
    {
        if ((string) $meta['mode'] === 'vm') {
            return ['sudo', '-n', VmManager::HELPER];
        }
        if ((string) $meta['mode'] === 'site' || self::adminAccount() !== '') {
            return ['sudo', '-n', self::HELPER];
        }

        // Adminshell ohne eigenes Konto: als Panel-Benutzer, also ohne jeden
        // Rechtegewinn — und deshalb auch ohne den privilegierten Helfer.
        // setsid -c gibt der Shell ein Steuerterminal, sonst bliebe Strg+C
        // wirkungslos; stty setzt die Größe, bevor die Shell übernimmt.
        $shell = is_executable('/bin/bash') ? '/bin/bash' : '/bin/sh';
        $start = sprintf('stty rows %d columns %d; exec %s',
            (int) $meta['rows'], (int) $meta['columns'], $shell);

        return is_executable('/usr/bin/setsid')
            ? ['/usr/bin/setsid', '-c', '/bin/sh', '-c', $start]
            : ['/bin/sh', '-c', $start];
    }

    /**
     * Wo die Shell startet.
     *
     * Nur für die Adminshell ohne Helfer: der Helfer wechselt selbst ins
     * Heimverzeichnis beziehungsweise nach /site im Jail. Ohne diese Angabe
     * erbt die Shell das Arbeitsverzeichnis des Prozesses, der sie gestartet
     * hat — und das ist das des Webservers, also irgendetwas.
     *
     * @param array<string, mixed> $meta
     */
    public static function shellDirectory(array $meta): ?string
    {
        if ((string) $meta['mode'] === 'vm') {
            return null;
        }
        if ((string) $meta['mode'] === 'site' || self::adminAccount() !== '') {
            return null;
        }

        $konto = posix_getpwuid(posix_geteuid());
        $heim = is_array($konto) ? (string) $konto['dir'] : '';

        return $heim !== '' && is_dir($heim) ? $heim : App::root();
    }

    /**
     * @param array<string, mixed> $meta
     * @return array<string, string>
     */
    public static function shellEnvironment(array $meta): array
    {
        $umgebung = [
            'TERM' => 'xterm-256color',
            'LANG' => 'C.UTF-8',
            'PATH' => '/usr/local/bin:/usr/bin:/bin',
        ];

        $konto = posix_getpwuid(posix_geteuid());
        if (is_array($konto)) {
            $umgebung['HOME'] = (string) $konto['dir'];
            $umgebung['USER'] = (string) $konto['name'];
            $umgebung['LOGNAME'] = (string) $konto['name'];
        }

        if ((string) $meta['mode'] === 'vm') {
            $umgebung['SERNUVIO_VM'] = json_encode(['action' => 'console', 'id' => (int) $meta['vm_id'], 'columns' => (int) $meta['columns'],
                'rows' => (int) $meta['rows']], JSON_THROW_ON_ERROR);
        } elseif ((string) $meta['mode'] === 'site' || self::adminAccount() !== '') {
            $umgebung['SERNUVIO_TERMINAL'] = json_encode([
                'action' => (string) $meta['mode'] === 'site' ? 'open' : 'admin',
                'id' => (int) $meta['website_id'],
                'domain' => (string) $meta['domain'],
                'columns' => (int) $meta['columns'],
                'rows' => (int) $meta['rows'],
            ], JSON_THROW_ON_ERROR);
        }

        return $umgebung;
    }

    /** Das Jail einer Webseite mit einer Shell bestücken. */
    public static function prepare(array $website): void
    {
        $auftrag = json_encode([
            'action' => 'prepare',
            'id' => (int) $website['id'],
            'domain' => SiteIsolation::origin($website),
            'columns' => 80,
            'rows' => 24,
        ], JSON_THROW_ON_ERROR);

        $prozess = proc_open(['sudo', '-n', self::HELPER],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $leitungen, null, ['SERNUVIO_TERMINAL' => $auftrag, 'PATH' => '/usr/sbin:/usr/bin:/sbin:/bin']);

        if (!is_resource($prozess)) {
            throw new RuntimeException(t('terminal.prepare_failed'));
        }

        $ausgabe = trim((string) stream_get_contents($leitungen[1]));
        fclose($leitungen[1]);

        if (proc_close($prozess) !== 0) {
            throw new RuntimeException(t('terminal.prepare_failed') . ' ' . $ausgabe);
        }
    }

    private static function touchSeen(string $token): void
    {
        $meta = self::readMeta($token);
        if ($meta !== null && time() - (int) ($meta['seen'] ?? 0) >= 2) {
            $meta['seen'] = time();
            self::writeMeta($token, $meta);
        }
    }

    /**
     * Den Arbeiter abkoppeln.
     *
     * Dasselbe Muster wie bei den übrigen Hintergrundarbeiten: abgekoppelt
     * starten, damit die Anfrage sofort antworten kann. Die Ausgabe geht in
     * eine Protokolldatei und nicht nach /dev/null — ein Arbeiter, der stumm
     * scheitert, kostet eine Stunde Suche.
     */
    private static function startWorker(string $token): void
    {
        $ordner = self::directory($token);
        $befehl = escapeshellarg(App::phpCli()) . ' '
            . escapeshellarg(App::root() . '/bin/terminal-worker.php') . ' '
            . escapeshellarg($token)
            . ' >> ' . escapeshellarg($ordner . '/worker.log') . ' 2>&1 &';

        $handle = popen($befehl, 'r');
        if ($handle !== false) {
            pclose($handle);
        }
    }
}
