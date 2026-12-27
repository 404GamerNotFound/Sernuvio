<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use Sernuvio\Repositories\FeatureRepository;
use Sernuvio\Repositories\UserRepository;

/**
 * Zuschaltbare Funktionen eines Kontos.
 *
 * **Zwei Stufen: ansehen und bedienen.** Freigeschaltet heißt zunächst, dass
 * der Reiter erscheint. Ob darin auch Knöpfe wirken, sagt `OPERABLE`.
 *
 * Anfangs war alles nur ansehen, und die schreibenden Routen blieben
 * sämtlich `admin: true`. Das war für den Anfang richtig und auf Dauer
 * falsch: ein Kunde, der sein eigenes Zertifikat nicht ausstellen, seine
 * eigene PHP-Grenze nicht heraufsetzen und seine eigene Sicherung nicht
 * anstoßen kann, ruft deswegen an. Die sechs Funktionen in `OPERABLE` sind
 * deshalb Stück für Stück dafür gebaut worden — nicht durch Entfernen der
 * Schranke, sondern indem jede schreibende Stelle ihre Eingaben auf die
 * eigene Webseite begrenzt:
 *
 *   - `php` schreibt eine `.user.ini` aus einer Positivliste mit Grenzen;
 *     was der Pool bestimmt (open_basedir, disable_functions), steht nicht
 *     darin und lässt sich von hier nicht anfassen.
 *   - `tls` stellt für die Domains **dieser** Webseite aus; welche das sind,
 *     steht im Datensatz, nicht in der Eingabe.
 *   - `protection` und `git` schreiben nur unterhalb des
 *     Dokumentenverzeichnisses dieser Webseite.
 *   - `backups` sichert und stellt wieder her, was dieser Webseite gehört.
 *   - `login_server` verwaltet die Anwendung dieser Webseite; wer sich
 *     anmelden darf, bleibt auf das eigene Konto begrenzt.
 *
 * Die Prüfung dafür steht in `canOperate()` und ist in jedem schreibenden
 * Controller die erste Zeile. Wer hier eine Funktion in `OPERABLE` aufnimmt,
 * ohne das getan zu haben, öffnet eine Tür, keine Funktion.
 *
 *   - `credentials` legt FTP- und SFTP-Zugänge an, die es nur im FTP-Dienst gibt:
 *     Ordner und Benutzer leitet der root-Helfer aus der Webseite ab.
 *
 * `mirror` bleibt bewusst nur zum Ansehen: die Spiegelung richtet sich auf andere Server.
 *
 * Woher die Antwort kommt: das Paket bringt eine Grundausstattung mit, das
 * Konto kann davon abweichen. Ohne Eintrag am Konto gilt das Paket.
 *
 * **Zwei Funktionen fallen aus dieser Regel heraus: `terminal` und
 * `composer`.** Ein Terminal
 * lässt sich nicht freischalten, ohne Ausführung zu gewähren — es *ist*
 * Ausführung. Wer diesen Schalter umlegt, gibt dem Konto eine echte Shell,
 * nicht nur einen Reiter. Das ist Absicht und kein Versehen: so verkauft jeder
 * Hostinganbieter SSH-Zugang. Die Grenzen liegen dort woanders, nämlich im
 * Chroot der Webseite, in der Eigentumsprüfung bei jedem Abruf und im
 * Zeitablauf — siehe src/Core/Terminal.php.
 *
 * Für `composer` und `python` gilt dasselbe aus einem anderen Grund: eine
 * composer.json darf `post-install-cmd` enthalten, und eine Quelldistribution
 * für pip bringt ihre eigene `setup.py` mit — beides wird ausgeführt. Auch dort ist
 * die Grenze nicht die Oberfläche, sondern das Konto, unter dem es läuft —
 * das der Webseite, nie der Panel-Benutzer; siehe src/Core/ComposerManager.php. Wer hier eine weitere Funktion
 * ergänzt, sollte sich fragen, zu welcher der beiden Arten sie gehört, und
 * die Antwort hinschreiben.
 */
final class FeatureAccess
{
    /**
     * Die Funktionen, die sich zuschalten lassen, in der Reihenfolge der
     * Oberfläche. Der Schlüssel ist die Kennung in der Datenbank.
     */
    public const FEATURES = [
        'mirror',        // Spiegelung auf weitere Server, mit deren öffentlicher IP
        'backups',       // Sicherungen: Bestand, Zeitplan, Stände
        'credentials',   // FTP- und SSH-Zugänge der eigenen Webseiten
        'tls',           // Zertifikate und ihre Laufzeiten
        'php',           // PHP-Einstellungen je Webseite
        'protection',    // Geschützte Verzeichnisse
        'git',           // Git-Veröffentlichung
        'login_server',  // Anmeldedienst der eigenen Webseite
        'terminal',      // Shell im Chroot der eigenen Webseite — siehe unten
        'composer',     // Composer im Verzeichnis der eigenen Webseite — ebenfalls Ausführung
        'python',       // pip in der eigenen Umgebung — aus demselben Grund Ausführung
        'nodejs',       // Node.js-Anwendung als Dienst — Ausführung, die dauerhaft läuft
        'phpapp',       // Laravel: artisan, Queue-Worker, Planer — ebenfalls dauerhafte Ausführung
        'docker',       // Docker-Container hinter dem Webserver — nur Images aus docker.ini, nie Standard im Paket
        'robots',       // robots.txt und IP-/Bot-Sperre der eigenen Webseiten — schreibt nur deren Webserver-Konfiguration
        'cache',        // Seiten-Cache von nginx für die eigenen Webseiten — ebenfalls nur deren Webserver-Konfiguration
        'wordpress',    // WordPress-Verwaltung — Ausführung über WP-CLI als Konto der Webseite
        'malware',      // Schadcode-Suche auf Abruf — liest als Konto der Webseite
        'games',        // eigene Spieleserver anlegen, mit Kontingenten je Konto
        'vms',          // eigene virtuelle Maschinen — root in der Maschine, begrenzt durch VmQuota; für kein Paket voreingestellt
        'dns',          // DNS-Zonen der eigenen Webseiten, eigene Zonen nur mit Freischaltung
        'mail',         // Postfächer und Aliase der eigenen Domains
    ];

    /**
     * Was nicht nur sichtbar, sondern bedienbar ist.
     *
     * Jeder Eintrag hier hat eine schreibende Strecke, die ihre Eingaben auf
     * die eigene Webseite begrenzt — siehe den Klassenkopf. `terminal`,
     * `composer` und `python` stehen nicht in dieser Liste, weil sie keine
     * Formulare freischalten, sondern Ausführung; ihre Prüfung sitzt in der
     * jeweiligen Klasse.
     */
    public const OPERABLE = ['backups', 'credentials', 'tls', 'php', 'protection', 'git', 'login_server', 'robots', 'cache'];

    /** @var array<int, list<string>> */
    private static array $gemerkt = [];

    /** Die eigenen Funktionen und die der Plugins. @return list<string> */
    public static function all(): array
    {
        return [...self::FEATURES, ...Plugins::features()];
    }

    public static function isFeature(string $feature): bool
    {
        return in_array($feature, self::all(), true);
    }

    /**
     * Die freigeschalteten Funktionen eines Kontos.
     *
     * Administratoren bekommen alle: für sie ist nichts zuschaltbar, sie
     * dürfen ohnehin alles. Gemerkt wird je Aufruf der Seite, weil eine
     * Webseitenansicht die Frage für acht Reiter stellt.
     *
     * @param array<string, mixed> $user
     * @return list<string>
     */
    public static function forUser(array $user): array
    {
        if (Role::isAdmin((string) ($user['role'] ?? ''))) {
            return self::all();
        }

        $id = (int) ($user['id'] ?? 0);
        if ($id <= 0) {
            return [];
        }
        if (isset(self::$gemerkt[$id])) {
            return self::$gemerkt[$id];
        }

        $repository = new FeatureRepository();
        $ausPaket = $repository->forPlan((int) ($user['plan_id'] ?? 0));
        $amKonto = $repository->forUser($id);

        $aktiv = [];
        foreach (self::all() as $feature) {
            $erlaubt = $amKonto[$feature] ?? in_array($feature, $ausPaket, true);
            if ($erlaubt) {
                $aktiv[] = $feature;
            }
        }

        // Kunden eines Wiederverkäufers bekommen höchstens, was er selbst hat. Spieleserver und virtuelle Maschinen
        // zählen nicht gegen sein Paket, deshalb gibt es sie dort nicht.
        if ((int) ($user['reseller_id'] ?? 0) > 0) {
            $reseller = (new UserRepository())->find((int) $user['reseller_id']);
            $aktiv = array_values(array_diff($reseller === null ? [] : array_intersect($aktiv, self::forUser($reseller)), ['games', 'vms']));
        }

        return self::$gemerkt[$id] = $aktiv;
    }

    /** @param array<string, mixed> $user */
    public static function allows(array $user, string $feature): bool
    {
        return in_array($feature, self::forUser($user), true);
    }

    /**
     * Darf der angemeldete Benutzer diesen Reiter dieser Webseite sehen?
     *
     * Zwei Bedingungen, und beide müssen stimmen: die Funktion ist für sein
     * Konto frei, und die Webseite gehört ihm. Ein zugewiesener Zugang reicht
     * nicht — wer nur ein FTP-Konto für eine fremde Webseite hat, soll nicht
     * deren Sicherungen oder Zertifikate sehen.
     *
     * @param array<string, mixed> $website
     */
    /**
     * Darf dieses Konto diese Funktion an dieser Webseite **bedienen**?
     *
     * Die Frage, die jede schreibende Route stellt. Sie ist strenger als
     * `onWebsite()`: zur Freischaltung und zum Eigentum kommt, dass die
     * Funktion überhaupt für den Kunden gebaut ist.
     *
     * @param array<string, mixed> $website
     */
    public static function canOperate(array $website, string $feature): bool
    {
        if (Auth::isAdmin()) {
            return true;
        }

        return in_array($feature, self::OPERABLE, true) && self::onWebsite($website, $feature);
    }

    public static function onWebsite(array $website, string $feature): bool
    {
        if (Auth::isAdmin()) {
            return true;
        }

        $user = Auth::user();
        if ($user === null || (int) ($website['owner_id'] ?? 0) !== (int) $user['id']) {
            return false;
        }

        return self::allows($user, $feature);
    }

    /**
     * Erlaubt das Konto des Besitzers diese Funktion? Für Läufe ohne
     * Anmeldung (Planer): Webseiten ohne Kundenkonto gehören der Verwaltung
     * und dürfen alles; sonst entscheidet das Paket bzw. das Konto.
     *
     * @param array<string, mixed> $website
     */
    public static function ownerAllows(array $website, string $feature): bool
    {
        $besitzer = (int) ($website['owner_id'] ?? 0);
        if ($besitzer <= 0) {
            return true;
        }

        $konto = (new UserRepository())->find($besitzer);

        return $konto !== null && (Role::isAdmin((string) $konto['role']) || self::allows($konto, $feature));
    }

    /** Nach einer Änderung an den Funktionen eines Kontos. */
    public static function forget(int $userId): void
    {
        unset(self::$gemerkt[$userId]);
    }

    /**
     * Die Funktionen aller Konten eines Pakets vergessen. Wird gebraucht,
     * wenn sich die Grundausstattung des Pakets ändert.
     */
    public static function forgetPlan(int $planId): void
    {
        foreach ((new UserRepository())->idsForPlan($planId) as $id) {
            unset(self::$gemerkt[$id]);
        }
    }
}
