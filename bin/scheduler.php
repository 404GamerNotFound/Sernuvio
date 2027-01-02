<?php
declare(strict_types=1);

/**
 * Der Planer. Gehört einmal in die System-Crontab des Webserver-Benutzers:
 *
 *     * * * * * /usr/bin/php /pfad/zu/sernuvio/bin/scheduler.php
 *
 * Bei jedem Aufruf prüft er, welche Aufgaben in dieser Minute dran sind, und
 * führt sie aus. Lief er eine Weile nicht, holt er nach, was in der Zwischenzeit
 * fällig war — begrenzt durch cron.catch_up_minutes, damit nach einem längeren
 * Ausfall nicht hunderte Läufe auf einmal starten.
 *
 * Läuft mit den Rechten des Webserver-Benutzers, ohne sudo.
 *
 * Aufrufe:
 *   php bin/scheduler.php              einen Takt abarbeiten
 *   php bin/scheduler.php --dry-run    nur zeigen, was jetzt liefe
 *   php bin/scheduler.php --task=<id>  genau eine Aufgabe sofort ausführen
 *   php bin/scheduler.php --worker     eingereihte Aufgaben abarbeiten (ruft der Planer selbst auf)
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use Sernuvio\Core\App;
use Sernuvio\Core\BackupManager;
use Sernuvio\Core\Billing;
use Sernuvio\Core\ClusterRuntime;
use Sernuvio\Core\CronExpression;
use Sernuvio\Core\CronManager;
use Sernuvio\Core\MonitorManager;
use Sernuvio\Core\NotificationManager;
use Sernuvio\Core\PhpManager;
use Sernuvio\Core\PhpReleases;
use Sernuvio\Core\QuotaManager;
use Sernuvio\Core\UpdateManager;
use Sernuvio\Core\ScreenshotManager;
use Sernuvio\Core\WebsiteSync;
use Sernuvio\Repositories\BackupRepository;
use Sernuvio\Repositories\CronRepository;
use Sernuvio\Repositories\InvoiceRepository;
use Sernuvio\Repositories\SubscriptionRepository;
use Sernuvio\Repositories\WebsiteRepository;

App::init(dirname(__DIR__));

if (!ClusterRuntime::canRunPanel()) {
    exit(0);
}

if (!CronManager::isEnabled()) {
    fwrite(STDERR, "Geplante Aufgaben sind abgeschaltet (cron.enabled).\n");
    exit(1);
}

CronManager::applyTimezone();

$cron = new CronManager();
$tasks = new CronRepository();

$dryRun = in_array('--dry-run', $argv, true);
$single = null;

foreach ($argv as $argument) {
    if (preg_match('/^--task=(\d+)$/', $argument, $match) === 1) {
        $single = (int) $match[1];
    }
}

$jetzt = CronManager::now();
$now = $jetzt->setTime((int) $jetzt->format('G'), (int) $jetzt->format('i'), 0);

// Eine einzelne Aufgabe von Hand: ohne Sperre, ohne Zeitplan, ohne Lebenszeichen
if ($single !== null) {
    exit(fuehreAus($single, 'manual', $cron, $tasks) ? 0 : 1);
}

// Ein Arbeiter für fällige Aufgaben (CronManager::startWorkers)
if (in_array('--worker', $argv, true)) {
    $cron->work(static fn (int $id): bool => fuehreAus($id, 'schedule', $cron, $tasks));
    exit(0);
}

// Nur ein Takt gleichzeitig. Dauert ein Lauf länger als eine Minute, soll der
// nächste Aufruf aus der Crontab nicht daneben herlaufen.
$lockFile = $cron->runDir() . '/scheduler.lock';
$lock = fopen($lockFile, 'c');

if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);
}

// Liegengebliebene Läufe freigeben, etwa nach einem Neustart
$stale = (int) App::config('cron.stale_after_minutes', 60);
$tasks->releaseStale(CronManager::stamp($now->modify('-' . max(5, $stale) . ' minutes')));

// Welche Minuten sind seit dem letzten Takt zu prüfen?
$letzterTakt = $cron->lastBeat();
$nachholen = max(0, (int) App::config('cron.catch_up_minutes', 30));
$von = $now;

if ($letzterTakt !== null && $nachholen > 0) {
    $von = $letzterTakt->modify('+1 minute');
    $frueheste = $now->modify('-' . $nachholen . ' minutes');

    if ($von < $frueheste) {
        $von = $frueheste;
    }

    if ($von > $now) {
        $von = $now;
    }
}

$geplant = 0;

foreach ($tasks->dueCandidates() as $task) {
    $zeitplan = (string) $task['schedule'];

    if (!CronExpression::isValid($zeitplan)) {
        continue;
    }

    $treffer = CronExpression::parse($zeitplan)->matchesBetween($von, $now, $nachholen + 1);
    if ($treffer === []) {
        continue;
    }

    // Auch wenn mehrere Minuten nachzuholen sind: die Aufgabe läuft einmal
    $geplant++;

    if ($dryRun) {
        printf(
            "%s  %s (#%d, %s) %s\n",
            $treffer[0]->format('Y-m-d H:i'),
            (string) $task['name'],
            (int) $task['id'],
            (string) $task['domain'],
            count($treffer) > 1 ? '[' . count($treffer) . ' Termine nachgeholt]' : ''
        );

        continue;
    }

    $cron->enqueue((int) $task['id'], (int) $task['website_id']);
}
if (!$dryRun && $cron->queued() > 0 && !$cron->startWorkers()) {
    $cron->work(static fn (int $id): bool => fuehreAus($id, 'schedule', $cron, $tasks));
}

// Nach dem Update auf 0.25: Protokolle in den root-eigenen Ordner
if (!$dryRun && ($fehler = \Sernuvio\Core\LogManager::migrate(time())) !== '') {
    fwrite(STDERR, 'Umzug der Protokolle: ' . $fehler . "\n");
}

// Vorschaubilder auffrischen: je Takt höchstens eines, damit der Browser den
// Server nicht belastet. 60 Takte je Stunde reichen für jede Zahl von Webseiten.
if (ScreenshotManager::isEnabled() && (bool) App::config('screenshots.auto_refresh', true)) {
    $shots = new ScreenshotManager();

    if ($shots->available()) {
        foreach ((new WebsiteRepository())->all() as $website) {
            $websiteId = (int) $website['id'];

            if ($shots->isRunning($websiteId) || !$shots->isDue($websiteId)) {
                continue;
            }

            if ($dryRun) {
                printf("Vorschaubild fällig: %s\n", (string) $website['domain']);
            } else {
                $shots->start($websiteId);
            }

            break;
        }
    }
}

// Zeitgesteuerte Sicherungen. Auch hier höchstens eine je Takt: ein Archiv
// zu schreiben kostet Platte und Zeit, und eilig ist es nie.
if (BackupManager::isEnabled()) {
    $sicherungen = new BackupRepository();
    $backups = new BackupManager();

    // Was der Arbeiter nicht zu Ende gebracht hat, nicht ewig als "läuft" stehen lassen
    $sicherungen->releaseStaleJobs(CronManager::stamp(
        $now->modify("-" . max(60, (int) (((int) App::config("backups.timeout", 1800)) / 60) + 30) . " minutes")
    ));

    $faellig = $backups->startDue($sicherungen, $dryRun);

    if ($faellig !== null && $dryRun) {
        printf("Sicherung fällig: %s (%s)\n", (string) $faellig['domain'], (string) $faellig['backup_schedule']);
    }
}

// Leistungsanzeige: Traffic wird in jedem Takt fortgeschrieben — das ist nur
// ein Stück Protokoll ab der letzten Lesemarke. Eine Messung des Servers
// kommt seltener, sie soll den Verlauf nicht mit Zeilen zuschütten.
if (MonitorManager::isEnabled() && !$dryRun) {
    try {
        $monitor = new MonitorManager();
        $monitor->collectAll();
        // Damit Übersicht und Leistung nicht bei jedem Aufruf selbst messen müssen
        $monitor->metrics()->remember();

        $abstand = max(1, (int) App::config('monitor.sample_minutes', 5));
        $letzte = $monitor->latest();
        $faellig = $letzte === null
            || strtotime((string) $letzte['taken_at']) <= $now->getTimestamp() - $abstand * 60;

        if ($faellig && \Sernuvio\Core\SystemMetrics::available()) {
            $zeile = $monitor->sample($now);

            // Schwellwerte prüfen: nur bei einer neuen Messung, nicht bei jedem Takt
            (new NotificationManager())->checkServer($zeile);
        }

        // Wohin Arbeitsspeicher, Prozessor und Platz gehen, für das Flussbild der Übersicht
        if ((int) $now->format('i') % 5 === 0) {
            \Sernuvio\Core\ResourceFlow::measureLoad();
            \Sernuvio\Core\ResourceFlow::startDisk((int) $now->format('i'));
        }

        // Einmal am Tag, kurz nach Mitternacht, fällt der alte Verlauf weg
        if ((int) $now->format('G') === 0 && (int) $now->format('i') < $abstand) {
            $monitor->prune();
            $tage = (int) \Sernuvio\Core\App::config('audit.keep_days', 365);
            \Sernuvio\Core\AuditLog::prune($tage);
            (new \Sernuvio\Repositories\TerminalRepository())->forget($tage);
            (new InvoiceRepository())->pruneEvents();
            (new \Sernuvio\Repositories\ClusterJoinRepository())->prune(time() - 86400);
        }
    } catch (Throwable $fehler) {
        fwrite(STDERR, 'Leistungsanzeige: ' . $fehler->getMessage() . "\n");
    }
}

// Zertifikate: alle Viertelstunde genügt, Abläufe ändern sich nicht minütlich.
if (!$dryRun && (int) $now->format('i') % 15 === 0) {
    try {
        (new NotificationManager())->checkCertificates();
    } catch (Throwable $fehler) {
        fwrite(STDERR, 'Zertifikate prüfen: ' . $fehler->getMessage() . "\n");
    }
}

// VPN-Geräte von Konten, die keine Administratoren mehr sind
if (!$dryRun) {
    try {
        foreach (\Sernuvio\Core\AdminVpn::prune() as $geraet) {
            \Sernuvio\Core\AuditLog::record('vpn_removed', $geraet, 'scheduler');
        }
    } catch (Throwable $fehler) {
        fwrite(STDERR, 'VPN-Geräte prüfen: ' . $fehler->getMessage() . "\n");
    }
}

// Virtuelle Maschinen: Füllstand des Speichers für die Hinweise, gelöschte Einträge aufräumen
if (!$dryRun && (int) $now->format('i') % 5 === 0 && \Sernuvio\Core\VmManager::ready()) {
    try {
        \Sernuvio\Core\VmManager::status();
        \Sernuvio\Core\VmWindows::prune();
    } catch (Throwable $fehler) {
        fwrite(STDERR, 'Virtuelle Maschinen: ' . $fehler->getMessage() . "\n");
    }
}

// FTP-Zugänge gesperrter, gelöschter und umgezogener Webseiten nachziehen
if (!$dryRun) {
    try {
        \Sernuvio\Core\FtpAccounts::tick();
    } catch (Throwable $fehler) {
        fwrite(STDERR, 'FTP-Zugänge: ' . $fehler->getMessage() . "\n");
    }
}

// Mailversand: Grenzen an Postfix übergeben, Zählerstände für Anzeige und Hinweise holen
if (!$dryRun && (int) $now->format('i') % 5 === 0) {
    try {
        \Sernuvio\Core\MailManager::tick();
        \Sernuvio\Core\MailSetup::tick();
    } catch (Throwable $fehler) {
        fwrite(STDERR, 'Mailversand: ' . $fehler->getMessage() . "\n");
    }
}

// Sicherung des ganzen Servers: Stand merken, zur eingestellten Stunde anstoßen
if (!$dryRun && (int) $now->format('i') % 5 === 0 && \Sernuvio\Core\ServerBackup::ready()) {
    try {
        \Sernuvio\Core\ServerBackup::tick($now);
    } catch (Throwable $fehler) {
        fwrite(STDERR, 'Sicherung des Servers: ' . $fehler->getMessage() . "\n");
    }
}

// Sicherheitsmeldungen: neue Administratoren, gehäufte Fehlversuche. Alle fünf Minuten.
if (!$dryRun) {
    \Sernuvio\Core\License::refreshIfDue(time());
    \Sernuvio\Core\PanelUpdate::checkIfDue(time());
    \Sernuvio\Core\UsageReport::runIfDue(time());
}

if (!$dryRun && (int) $now->format('i') % 5 === 0) {
    try {
        (new NotificationManager())->checkSecurity();
    } catch (Throwable $fehler) {
        fwrite(STDERR, 'Sicherheitsmeldungen: ' . $fehler->getMessage() . "\n");
    }
}

// Prozessor, Arbeitsspeicher und Speicherplatz je Webseite, sobald sich etwas geändert hat
if (!$dryRun) {
    try {
        \Sernuvio\Core\DnsSecondary::tick();
    } catch (Throwable $fehler) {
        fwrite(STDERR, 'Weitere Nameserver: ' . $fehler->getMessage() . "\n");
    }
    try {
        \Sernuvio\Core\SiteLimits::tick();
    } catch (Throwable $fehler) {
        fwrite(STDERR, 'Grenzen der Webseiten: ' . $fehler->getMessage() . "\n");
    }
}

// Warnungen an Kunden: Speicher, Traffic, Postfächer, Zertifikate. Einmal je Stunde.
if (!$dryRun && (int) $now->format('i') === 25) {
    try {
        \Sernuvio\Core\CustomerNotices::run();
    } catch (Throwable $fehler) {
        fwrite(STDERR, 'Warnungen an Kunden: ' . $fehler->getMessage() . "\n");
    }
}

// Erreichbarkeit der Webseiten: alle fünf Minuten, parallel (UptimeMonitor)
if (!$dryRun && (int) $now->format('i') % 5 === 0 && \Sernuvio\Core\UptimeMonitor::isEnabled()) {
    try {
        (new \Sernuvio\Core\UptimeMonitor())->run();
    } catch (Throwable $fehler) {
        fwrite(STDERR, 'Erreichbarkeit prüfen: ' . $fehler->getMessage() . "\n");
    }
}

// Push an die App, wenn ein Versanddienst eingetragen ist (PushSender). Jede Minute: gelesen werden nur gespeicherte Stände.
if (!$dryRun && \Sernuvio\Core\PushSender::isEnabled()) {
    try {
        (new \Sernuvio\Core\PushSender())->run();
    } catch (Throwable $fehler) {
        fwrite(STDERR, 'Push-Mitteilungen: ' . $fehler->getMessage() . "\n");
    }
}

// Traffic-Grenzen: ebenfalls alle Viertelstunde
if (!$dryRun && (int) $now->format('i') % 15 === 0) {
    try {
        (new \Sernuvio\Core\QuotaManager())->enforceTraffic();
    } catch (Throwable $fehler) {
        fwrite(STDERR, 'Traffic-Grenzen prüfen: ' . $fehler->getMessage() . "\n");
    }
}

// Belegung einer Webseite messen: je Takt höchstens eine. Ein großes
// Dokumentenverzeichnis durchzuzählen dauert, und eine Minute später ist die
// Zahl ohnehin wieder eine andere.
if (QuotaManager::isEnabled()) {
    $quoten = new QuotaManager();
    $faellig = $quoten->nextToMeasure((int) App::config('quotas.measure_after_minutes', 60));

    if ($faellig !== null) {
        if ($dryRun) {
            printf("Belegung fällig: %s\n", (string) $faellig['domain']);
        } else {
            try {
                $quoten->measure($faellig);
            } catch (RuntimeException $error) {
                error_log('Website usage ' . $faellig['domain'] . ': ' . $error->getMessage());
            }
        }
    }
}

// Verträge verlängern, deren Zeitraum abgelaufen ist.
//
// Je Takt höchstens fünf: Rechnungen zu stellen ist nichts, was man in einem
// Rutsch für tausend Konten tun will, und der nächste Takt kommt gleich.
// Gekündigte Verträge werden hier beendet statt verlängert.
if (Billing::isEnabled()) {
    $abrechnung = new Billing();
    $vertraege = new SubscriptionRepository();
    $jetzt = (new DateTimeImmutable('now'))->format('Y-m-d H:i:s');

    foreach ($vertraege->dueForRenewal($jetzt, 5) as $vertrag) {
        if ($dryRun) {
            printf("Vertrag fällig: %s (%s)\n", (string) $vertrag['plan_name'], (string) $vertrag['period_end']);
            continue;
        }
        try {
            $abrechnung->renew($vertrag);
        } catch (Throwable $fehler) {
            error_log('Vertrag ' . $vertrag['id'] . ': ' . $fehler->getMessage());
        }
    }

    // Offene Rechnungen, deren Frist verstrichen ist: der Vertrag wird
    // überfällig. Abgeschaltet wird nichts — das ist eine Entscheidung, die
    // ein Mensch trifft, nicht ein Planer um drei Uhr nachts.
    if (!$dryRun) {
        foreach ((new InvoiceRepository())->open(100) as $rechnung) {
            if (($rechnung['due_at'] ?? null) !== null && (string) $rechnung['due_at'] < $jetzt) {
                $offen = $vertraege->activeForUser((int) $rechnung['user_id']);
                if ($offen !== null && $offen['status'] === 'active') {
                    $vertraege->update((int) $offen['id'], ['status' => 'past_due']);
                }
            }
        }
    }
}

// Neue PHP-Versionen von selbst nachinstallieren.
//
// Angeboten wird, was die Paketquelle hergibt; fehlt davon etwas auf dem
// Server, legt der Planer einen Auftrag an. Höchstens einen je Takt: ein
// apt-Lauf dauert Minuten, und drei gleichzeitig wären ein Kampf um dieselbe
// Paketsperre. Nur neuere, freigegebene Versionen (PhpManager::newVersions).
if (PhpManager::autoInstallEnabled()) {
    try {
        $ergaenzt = (new PhpManager())->completeExtensions(time(), $dryRun);
        if ($ergaenzt !== '' && $dryRun) {
            printf("PHP %s bekäme fehlende Erweiterungen\n", $ergaenzt);
        }
        $neu = $ergaenzt !== '' ? '' : (new PhpManager())->installNew($dryRun);
        if ($neu !== '' && $dryRun) {
            printf("PHP %s fehlt und würde installiert\n", $neu);
        }
        // Eine neue Version steht erst in der Auswahl, wenn der Paketindex sie kennt. Frischt ihn sonst niemand auf, dann hier
        if (!$dryRun && $neu === '' && UpdateManager::isEnabled() && (int) @filemtime('/var/cache/apt/pkgcache.bin') < time() - 172800) {
            $pakete = new UpdateManager();
            if ((int) strtotime($pakete->status()['checked_at']) < time() - 172800 && $pakete->readiness()['ok'] && !$pakete->busy()) {
                $pakete->startWorker($pakete->createJob(UpdateManager::ACTION_CHECK));
            }
        }
    } catch (Throwable $fehler) {
        fwrite(STDERR, 'PHP-Versionen: ' . $fehler->getMessage() . "\n");
    }
}

// Geplante Aktualisierung der Serverpakete.
//
// Der eigentliche Lauf gehört dem Helfer; hier wird nur der Auftrag gelegt.
// Dass dabei Dienste neu starten, ist der Grund für die Uhrzeit in der
// Konfiguration — und dafür, dass ohne Eintrag gar nichts passiert.
if (UpdateManager::isEnabled()) {
    try {
        $updates = new UpdateManager();

        if ($updates->scheduleDue($now) && !$updates->busy()) {
            if ($dryRun) {
                echo "Serveraktualisierung wäre jetzt fällig\n";
            } else {
                $updates->rememberSchedule($now);
                $updates->startWorker($updates->createJob(UpdateManager::ACTION_UPGRADE));
            }
        }
    } catch (Throwable $fehler) {
        fwrite(STDERR, 'Serveraktualisierung: ' . $fehler->getMessage() . "\n");
    }
}

// Einmal am Tag nachsehen, welche PHP-Zweige noch gepflegt werden. Das ist
// der einzige Abruf nach draußen, und er gehört hierher und nicht in einen
// Seitenaufruf: ohne Internetzugang bleibt einfach der alte Stand stehen.
if (!$dryRun && PhpReleases::isEnabled() && PhpReleases::isStale('8')) {
    PhpReleases::refresh('8');
}
// Führt die Paketquelle schon PHP 9, braucht auch das einen Pflegestand. Einmal je Stunde, solange php.net ihn nicht kennt
if (!$dryRun && PhpReleases::isEnabled() && (int) date('i') === 17 && PhpReleases::isStale('9')
    && array_filter((new PhpManager())->offeredVersions(), static fn (string $v): bool => str_starts_with($v, '9.')) !== []) {
    PhpReleases::refresh('9');
}

// Aufgaben der Plugins, in einem eigenen Prozess
if (!$dryRun) {
    \Sernuvio\Core\Plugins::startTick();
}

// HTTPS von selbst, sobald eine Domain hierher zeigt. Weit hinten: Die Prüfung fragt im Netz nach und darf dauern.
if (!$dryRun) {
    try {
        \Sernuvio\Core\AutoCertificate::tick(time());
    } catch (Throwable $fehler) {
        fwrite(STDERR, 'HTTPS einrichten: ' . $fehler->getMessage() . "\n");
    }
}

// Automatische WordPress-Aktualisierungen: einmal am Tag zur eingestellten
// Stunde (wordpress.auto_update_hour), je Webseite nach ihrer Einstellung.
if (!$dryRun) {
    try {
        \Sernuvio\Core\WordPress::autoUpdate($now);
    } catch (Throwable $fehler) {
        fwrite(STDERR, 'WordPress: ' . $fehler->getMessage() . "\n");
    }
    // Steam-Spieleserver: Zustand für die Hinweise, nachts Updates
    try {
        \Sernuvio\Core\SteamManager::tick($now);
    } catch (Throwable $fehler) {
        fwrite(STDERR, 'Steam-Server: ' . $fehler->getMessage() . "\n");
    }
    // Schwachstellen-Feed einmal am Tag (wordpress.vulndb_hour), im Hintergrund
    if (\Sernuvio\Core\VulnDb::configured() && (int) $now->format('G') === (int) App::config('wordpress.vulndb_hour', 2)
        && \Sernuvio\Core\VulnDb::stale()) {
        \Sernuvio\Core\VulnDb::startRefresh();
    }
    // Geplante Schadcode-Suchen (malware.auto_scan_hour), je Webseite täglich oder wöchentlich
    try {
        \Sernuvio\Core\MalwareScan::autoScan($now);
    } catch (Throwable $fehler) {
        fwrite(STDERR, 'Schadcode-Suche: ' . $fehler->getMessage() . "\n");
    }
}

if (!$dryRun) {
    $cron->beat($now);

    $isSyncSource = WebsiteSync::identity() !== null;
    $isSyncTarget = is_writable(WebsiteSync::BRIDGE);
    $workers = ['cms-install'];
    if ($isSyncSource) {
        $workers[] = 'website-sync';
    }
    if ($isSyncTarget) {
        $workers[] = 'website-mirror';
    }
    if ($isSyncSource || $isSyncTarget) {
        $workers[] = 'sync-status';
        if (is_file(\Sernuvio\Core\WebsiteSqlite::CONFIG)) {
            $workers[] = 'website-sqlite';
        }
    }
    // Statistik: Abgleich (Hauptserver) und Import der Zugriffsprotokolle (jeder Server mit Verbindung)
    if (\Sernuvio\Core\Analytics::config() !== null) {
        $workers[] = 'analytics';
    }
    foreach ($workers as $name) {
        $worker = escapeshellarg(App::phpCli()) . ' ' . escapeshellarg(__DIR__ . '/' . $name . '.php');
        $process = popen($worker . ' > /dev/null 2>&1 &', 'r');
        if ($process !== false) {
            pclose($process);
        }
    }
}

// Neue Version von Sernuvio. Ganz am Ende: Danach tauscht der Helfer den Code dieses Programms aus.
if (!$dryRun) {
    try {
        \Sernuvio\Core\PanelUpdate::nodesIfDue(time());
        \Sernuvio\Core\PanelUpdate::autoIfDue(time());
    } catch (Throwable $fehler) {
        fwrite(STDERR, 'Panel-Update: ' . $fehler->getMessage() . "\n");
    }
}

flock($lock, LOCK_UN);
fclose($lock);

if ($dryRun) {
    printf("%d Aufgabe(n) wären gelaufen (Fenster %s bis %s, Zeitzone %s).\n",
        $geplant, $von->format('H:i'), $now->format('H:i'), CronManager::timezone());
}

/**
 * Eine Aufgabe ausführen und den Lauf festhalten.
 *
 * @param ?array<string, mixed> $task bereits geladene Aufgabe samt Webseite
 */
function fuehreAus(int $id, string $source, CronManager $cron, CronRepository $tasks, ?array $task = null): bool
{
    $task = $task ?? $tasks->findWithWebsite($id);

    if ($task === null) {
        fwrite(STDERR, "Aufgabe $id gibt es nicht.\n");

        return false;
    }

    $start = CronManager::now();
    $startStempel = CronManager::stamp($start);

    // Belegen. Klappt das nicht, läuft die Aufgabe noch von vorhin.
    if (!$tasks->claim($id, $startStempel)) {
        return false;
    }

    $runId = $tasks->startRun($id, $startStempel, $source);

    // Die Abfrage liefert Aufgabe und Webseite in einer Zeile
    $website = [
        // Ohne die Kennung gälte jede Webseite als nicht isoliert
        'id' => (int) $task['website_id'],
        'domain' => (string) $task['domain'],
        'document_root' => (string) $task['document_root'],
        'php_version' => (string) ($task['php_version'] ?? ''),
        'aliases' => (string) ($task['aliases'] ?? ''),
        'ssl_enabled' => (int) ($task['ssl_enabled'] ?? 0),
    ];

    try {
        $ergebnis = $cron->run($task, $website);
    } catch (Throwable $exception) {
        $ergebnis = [
            'status' => CronManager::STATUS_FAILED,
            'exit_code' => null,
            'duration_ms' => 0,
            'output' => 'Fehler: ' . $exception->getMessage(),
        ];
    }

    $ende = CronManager::stamp();

    $tasks->finishRun(
        $runId,
        (string) $ergebnis['status'],
        $ergebnis['exit_code'] === null ? null : (int) $ergebnis['exit_code'],
        (int) $ergebnis['duration_ms'],
        (string) $ergebnis['output'],
        $ende
    );

    $tasks->release(
        $id,
        (string) $ergebnis['status'],
        $ergebnis['exit_code'] === null ? null : (int) $ergebnis['exit_code'],
        (int) $ergebnis['duration_ms'],
        $ende
    );

    $tasks->pruneRuns($id, (int) App::config('cron.keep_runs', 20));

    // Fehlgeschlagene Läufe melden. Ein Fehler beim Melden darf den Lauf nicht stören.
    try {
        (new NotificationManager())->taskFinished(
            $id,
            (string) $task['name'],
            (string) $task['domain'],
            (string) $ergebnis['status'],
            (string) $ergebnis['output']
        );
    } catch (Throwable $fehler) {
        error_log('Benachrichtigung Aufgabe ' . $id . ': ' . $fehler->getMessage());
    }

    \Sernuvio\Core\Plugins::emit('cron.finished', ['task' => $id, 'name' => (string) $task['name'], 'domain' => (string) $task['domain'], 'status' => (string) $ergebnis['status']]);

    return $ergebnis['status'] === CronManager::STATUS_OK;
}
