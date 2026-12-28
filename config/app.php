<?php
declare(strict_types=1);

// Das PHP für die Kommandozeile. Unter PHP-FPM zeigt PHP_BINARY auf den
// FPM-Prozess; ein daraus gebauter Hintergrundaufruf liefe mit dem falschen
// Interpreter. Die Klasse weiß es besser — diese Datei muss sich aber auch
// ohne Autoloader lesen lassen, etwa aus dem Installationsskript heraus.
$phpCli = static function (): string {
    if (class_exists(\Sernuvio\Core\App::class, true)) {
        return \Sernuvio\Core\App::phpCli();
    }

    return PHP_SAPI === 'cli' ? PHP_BINARY : 'php';
};

$mysqlPath = getenv('SERNUVIO_MYSQL_CONFIG_FILE') ?: '/etc/sernuvio/mysql.json';
$mysql = is_readable($mysqlPath) ? json_decode((string) file_get_contents($mysqlPath), true) : [];
$accessLogsPath = getenv('SERNUVIO_ACCESS_LOGS_FILE') ?: '/etc/sernuvio/access-logs.json';
$accessLogs = is_readable($accessLogsPath) ? json_decode((string) file_get_contents($accessLogsPath), true) : [];
$installation = is_readable('/etc/sernuvio/installed')
    ? (string) file_get_contents('/etc/sernuvio/installed') : '';
preg_match('/^Webserver: (apache|nginx),/m', $installation, $installedWebserver);

return [
    'name' => 'Sernuvio',
    // Quellcode dieser Fassung, für alle Benutzer verlinkt. Wer Sernuvio verändert, trägt hier seine eigene Adresse ein (AGPL-3.0).
    'source_url' => 'https://sernuvio.de/quellcode',

    // Sernuvio ist Open Source und braucht keine Lizenzprüfung ('required' bleibt weg). Der Server liefert auch die Updates.
    'license' => ['server' => getenv('SERNUVIO_LICENSE_SERVER') ?: 'https://sernuvio.de'],
    // Einmal in der Stunde melden, dass dieses Panel läuft: zufällige Kennung, Version, System, PHP, Webserver, Zahl der Server und Anzahl der
    // Webseiten, Spieleserver und virtuellen Maschinen.
    // Auch unter Einstellungen → Betrieb → Allgemein.
    'usage_report' => ['enabled' => true],
    'timezone' => 'Europe/Berlin',

    // Die Adresse, unter der dieses Panel von außen erreichbar ist, mit
    // Protokoll und ohne Schrägstrich am Ende — etwa 'https://manage.example.com'.
    // Nötig für die Zahlungsanbieter: sie rufen hierher zurück und können mit
    // einem relativen Pfad nichts anfangen. Bleibt der Wert leer, wird die
    // Adresse aus der laufenden Anfrage abgeleitet; das genügt zum Ausprobieren,
    // aber nicht für den Betrieb, weil der Rechnername aus der Anfrage vom
    // Aufrufer kommt.
    'url' => '',

    // Schlüsselmaterial für die Verschlüsselung der Zugangsdaten (mind. 32 Zeichen).
    // Erst die Umgebung, dann die Datei: eine Umgebungsvariable für den
    // Webserver-Prozess zu setzen ist je nach Aufbau umständlich, eine Datei
    // mit 0640 und root:www-data ist überall gleich.
    'secret' => (static function (): string {
        $aus = getenv('SERNUVIO_SECRET');
        if (is_string($aus) && $aus !== '') {
            return $aus;
        }

        $datei = getenv('SERNUVIO_SECRET_FILE') ?: '/etc/sernuvio/secret';

        return is_readable($datei) ? trim((string) file_get_contents($datei)) : '';
    })(),

    'database' => [
        'dsn' => 'sqlite:' . __DIR__ . '/../storage/sernuvio.sqlite',
        'user' => null,
        'password' => null,

        // Millisekunden, die ein Schreibvorgang auf einen anderen wartet,
        // bevor er aufgibt. Mehrere Prozesse schreiben hier gleichzeitig:
        // Webserver, Planer und die abgekoppelten Arbeiter.
        'busy_timeout' => 5000,
    ],

    'hosting' => [
        // Öffentlicher SSH-/FTP-Endpunkt dieses Servers, falls ein Proxy oder NAT davorsteht.
        'access_host' => getenv('SERNUVIO_ACCESS_HOST') ?: '',
        'ssh_port' => (int) (getenv('SERNUVIO_SSH_PORT') ?: 22),
        'ftp_port' => (int) (getenv('SERNUVIO_FTP_PORT') ?: 21),

        // Basisverzeichnis aller Webseiten. Daraus wird das Dokumentenverzeichnis
        // abgeleitet: <vhost_root>/<domain>/<docroot_suffix>
        'vhost_root' => getenv('SERNUVIO_VHOST_ROOT') ?: '/var/www/vhosts',
        'docroot_suffix' => 'httpdocs',

        // Benutzer und Gruppe, unter denen der Webserver läuft.
        //
        // Sernuvio läuft nach der Installation unter einem eigenen Benutzer
        // (siehe install.sh --panel-user), nicht mehr unter dem des
        // Webservers. Dadurch kommt eine übernommene Webseite nicht mehr an
        // den Schlüssel, die Datenbank und den Ablageordner der Anwendung.
        //
        // Beide Seiten brauchen aber dieselben Dateien: der Webserver liefert
        // aus, Sernuvio verwaltet. Deshalb gehören die Dateien der Webseiten
        // der Gruppe des Webservers, und Sernuvio ist Mitglied darin. Was
        // Sernuvio anlegt, bekommt diese Gruppe und Schreibrecht für sie.
        'web_user' => 'www-data',
        'web_group' => 'www-data',

        // Maske für alles, was Sernuvio anlegt. 0002 lässt die Gruppe
        // mitschreiben — ohne das könnte der Webserver eine hochgeladene
        // Datei nicht mehr ändern.
        'umask' => 0002,

        // Neue Verzeichnisse in den Webseiten: setgid, damit die Gruppe
        // erhalten bleibt, und Schreibrecht für sie.
        'dir_mode' => 02775,
        'file_mode' => 0664,

        // Darf beim Anlegen ein abweichendes Verzeichnis eingetragen werden?
        // Aus bleibt sauberer; an ist nötig, wenn Bestandsseiten woanders liegen.
        'allow_custom_docroot' => true,

        // 'nginx' oder 'apache'. Bestimmt, welche Vorlage erzeugt wird.
        'webserver' => getenv('SERNUVIO_WEBSERVER') ?: ($installedWebserver[1] ?? 'nginx'),

        // Socket von PHP-FPM. {php_version} wird durch die Version der Webseite ersetzt.
        'fpm_socket' => '/run/php/php{php_version}-fpm.sock',

        // Leer bedeutet: die neueste PHP-Version mit einem aktiven FPM-Socket wählen.
        'default_php_version' => getenv('SERNUVIO_DEFAULT_PHP_VERSION') ?: '',

        // Wie HTTP/2 in den nginx-Block geschrieben wird:
        //   'listen'    -> "listen 443 ssl http2;"  (nötig für nginx < 1.25)
        //   'directive' -> "http2 on;"              (ab nginx 1.25.1)
        //   'off'       -> gar nicht
        'nginx_http2' => 'listen',

        // Zusätzlich auf IPv6 lauschen. Auf Servern ohne IPv6 muss das aus sein,
        // sonst startet der Webserver nicht ("Address family not supported").
        'ipv6' => true,

        // Verzeichnis, in das Sernuvio die erzeugten Konfigurationen legt.
        // Der Helfer kopiert sie von dort in die echte Webserver-Konfiguration.
        'staging_dir' => __DIR__ . '/../storage/vhosts',

        // Pfade der Zertifikate, wenn für eine Webseite SSL aktiv ist.
        // {domain} wird ersetzt. Vorgabe folgt der Ablage von Let's Encrypt.
        'ssl_certificate' => '/etc/letsencrypt/live/{domain}/fullchain.pem',
        'ssl_certificate_key' => '/etc/letsencrypt/live/{domain}/privkey.pem',

        // Ohne installierten Helfer bleibt die Webserver-Verwaltung manuell.
        // Der Aufruf hat keine Argumente, damit die sudo-Regel eng bleibt.
        'apply_command' => is_executable('/usr/local/sbin/sernuvio-apply')
            ? 'sudo -n /usr/local/sbin/sernuvio-apply'
            : '',
    ],

    'php' => [
        // Paketprofil: 'debian' (Debian/Ubuntu, ondrej) oder 'rhel' (Remi)
        'profile' => getenv('SERNUVIO_PHP_PROFILE') ?: 'debian',

        // PHP-Versionen, die zur Installation angeboten werden.
        //
        // Leer heißt: was die Paketquelle dieses Servers hergibt. Sernuvio
        // fragt dafür den Paketindex (apt-cache beziehungsweise dnf
        // repoquery) und braucht dazu weder root noch Internet. Eine neue
        // PHP-Version steht damit von selbst zur Wahl, sobald die Quelle sie
        // führt, und eine abgekündigte verschwindet von selbst.
        //
        // Steht hier eine Liste, gilt ausschließlich sie. Das ist der Weg,
        // wenn du die Auswahl bewusst klein halten willst.
        'versions' => [],

        // Untergrenze gegen alte Zweige, die eine fremde Paketquelle noch
        // führt. Greift nur, wenn 'versions' leer ist.
        'min_version' => '8.1',

        // Wie lange das Ergebnis der Paketabfrage gilt. Der Knopf
        // "Aktualisieren" auf der PHP-Seite verwirft es sofort.
        'discovery_minutes' => 360,

        // Woher Sernuvio erfährt, welche Zweige noch gepflegt werden.
        // {major} wird durch den Hauptzweig ersetzt. Leer schaltet die
        // Angabe ab; dann steht neben den Versionen nichts dazu.
        //
        // Abgerufen wird einmal am Tag vom Planer, nie beim Seitenaufruf.
        'releases_url' => 'https://www.php.net/releases/index.php?json=1&version={major}&max=-1',
        'releases_minutes' => 1440,
        'releases_timeout' => 15,

        // Neue Versionen selbsttätig nachinstallieren.
        //
        // Taucht in der Paketquelle eine Version auf, die angeboten wird und
        // noch fehlt, legt der Planer von sich aus einen Installationsauftrag
        // an — höchstens einen je Durchlauf, damit nicht drei apt-Läufe
        // gleichzeitig starten. Nur Versionen, die neuer als die neueste
        // vorhandene und laut php.net freigegeben sind, mit deren Erweiterungen.
        'auto_install' => true,

        // Positivliste der Erweiterungen. Der Helfer prüft dieselbe Liste noch
        // einmal in seiner eigenen Konfiguration; diese hier steuert nur die Anzeige.
        'extensions' => [
            'bcmath', 'bz2', 'curl', 'dba', 'dom', 'enchant', 'gd', 'gmp', 'imagick',
            'imap', 'intl', 'ldap', 'mbstring', 'memcached', 'mysql', 'odbc', 'opcache',
            'pgsql', 'redis', 'soap', 'sqlite3', 'ssh2', 'tidy', 'xml', 'xsl', 'zip',
        ],

        // Ablage der Installationsaufträge für den Helfer
        'jobs_dir' => __DIR__ . '/../storage/php-jobs',

        // Helfer, der die Aufträge abarbeitet. Ebenfalls ohne Argumente.
        'install_command' => 'sudo -n /usr/local/sbin/sernuvio-php',
    ],

    // Pakete des Servers aktualisieren (apt-get update && upgrade).
    //
    // Ausgeführt wird das vom Helfer als root, nicht von der Anwendung. Der
    // Helfer nimmt keine Argumente; im Auftrag steht nur "nachsehen" oder
    // "aktualisieren".
    'update' => [
        'enabled' => true,

        // Neue Versionen von Sernuvio nachts von selbst einspielen, ab dieser
        // Stunde. Vorher wird gesichert, bei einem Fehler kommt die alte zurück.
        'panel_auto' => true,
        'panel_auto_hour' => 5,

        'jobs_dir' => __DIR__ . '/../storage/update-jobs',

        // Helfer, der die Aufträge abarbeitet. Ebenfalls ohne Argumente.
        'command' => 'sudo -n /usr/local/sbin/sernuvio-update',

        // Wie viele Durchgänge aufgehoben werden. Ältere fallen samt
        // Protokoll weg, sobald ein neuer Auftrag entsteht.
        'keep_runs' => 20,

        // Zeitplan: '' (nur auf Knopfdruck), 'daily' oder 'weekly'.
        //
        // Ein Upgrade startet Dienste neu, darunter PHP-FPM, der Webserver
        // und die Datenbank. Nachts ist das weniger schlimm als mittags,
        // unbeaufsichtigt bleibt es trotzdem: wer einen Zeitplan setzt,
        // sollte am nächsten Morgen hineinsehen.
        'schedule' => '',

        // Stunde der Auslösung, 0 bis 23, in der Zeitzone dieser Anwendung.
        'schedule_hour' => 4,

        // Wochentag bei 'weekly': 1 ist Montag, 7 ist Sonntag.
        'schedule_weekday' => 7,
    ],

    'mysql' => [
        // Verwaltung der Datenbanken an- oder abschalten
        'enabled' => true,

        'host' => getenv('SERNUVIO_MYSQL_HOST') ?: ($mysql['host'] ?? '127.0.0.1'),
        'port' => (int) (getenv('SERNUVIO_MYSQL_PORT') ?: ($mysql['port'] ?? 3306)),

        // Eigenes Konto für Sernuvio, nicht root. Es braucht ALL PRIVILEGES
        // mit GRANT OPTION, um Datenbanken und Benutzer anlegen zu können.
        'admin_user' => getenv('SERNUVIO_MYSQL_USER') ?: ($mysql['user'] ?? 'sernuvio'),
        'admin_password' => getenv('SERNUVIO_MYSQL_PASSWORD') ?: ($mysql['password'] ?? ''),

        // Von wo aus sich die angelegten Benutzer verbinden dürfen.
        // 'localhost' ist die sichere Vorgabe; '%' erlaubt jede Herkunft.
        'user_host' => 'localhost',

        // Präfix für Datenbanken und Benutzer. Verhindert Namenskollisionen
        // mit Datenbanken, die nicht von Sernuvio stammen.
        'prefix' => 'sv_',
    ],

    // Warnungen per E-Mail an Kunden: Speicher, Traffic, Postfächer, Zertifikate
    'notices' => [
        'customers' => true,
    ],

    'ssl' => [
        // Zertifikatsverwaltung über Let's Encrypt an- oder abschalten
        'enabled' => true,

        // Ablage der Aufträge und der Statusdateien, die der Helfer schreibt.
        // Sernuvio liest die Statusdateien; /etc/letsencrypt selbst ist nur für root lesbar.
        'jobs_dir' => __DIR__ . '/../storage/cert-jobs',
        'status_dir' => __DIR__ . '/../storage/cert-status',

        // Helfer, der certbot aufruft. Ohne Argumente.
        'command' => 'sudo -n /usr/local/sbin/sernuvio-cert',

        // Zertifikat und HTTPS von selbst, sobald die Domain hierher zeigt (je Webseite abschaltbar)
        'auto' => true,

        // Ab wann die Oberfläche zur Erneuerung mahnt
        'warn_days' => 21,
    ],

    'git' => [
        // Git-Anbindung an- oder abschalten
        'enabled' => true,

        // Unterverzeichnis im Ordner der Webseite, in dem die Klone liegen.
        // Es liegt bewusst neben dem Dokumentenverzeichnis, nicht darin:
        // ein .git im Dokumentenverzeichnis wäre über den Webserver erreichbar.
        'clone_dir' => 'git',

        // Ablage der Aufträge für den Arbeiter (Klonen, Holen, Veröffentlichen)
        'jobs_dir' => __DIR__ . '/../storage/git-jobs',

        // Arbeitsverzeichnis für die flüchtigen Zugangsdateien (Askpass-Skript,
        // privater Schlüssel) und für known_hosts. Muss nur für Sernuvio lesbar sein.
        'run_dir' => __DIR__ . '/../storage/git-run',

        // Arbeiter, der die Aufträge abarbeitet. Läuft mit den Rechten des
        // Webserver-Benutzers, kein sudo: Git braucht hier keine Sonderrechte.
        'worker_command' => $phpCli() . ' ' . __DIR__ . '/../bin/git-worker.php',

        // git-Programm
        'binary' => 'git',

        // Sekunden, nach denen ein Netzwerkaufruf abgebrochen wird.
        // 'probe' ist die Zugangsprüfung im Dialog, 'job' das Holen im Hintergrund.
        'probe_timeout' => 25,
        'job_timeout' => 600,

        // Wie viele Commits die Verlaufsanzeige höchstens lädt
        'log_limit' => 15,
    ],

    'cron' => [
        // Geplante Aufgaben an- oder abschalten
        'enabled' => true,

        // Zeitzone, in der geplant wird. Leer heißt: die des Servers.
        // Sie steht auch in der Oberfläche, damit "3 Uhr" eindeutig ist.
        'timezone' => getenv('SERNUVIO_TIMEZONE') ?: '',

        // Arbeitsordner des Planers: Sperrdatei, Lebenszeichen, letzter Takt
        'run_dir' => __DIR__ . '/../storage/cron',

        // Der Planer. Die Oberfläche ruft ihn für "Jetzt ausführen" abgekoppelt
        // auf, damit die Seite nicht auf einen langen Lauf wartet.
        'scheduler_command' => $phpCli() . ' ' . __DIR__ . '/../bin/scheduler.php',

        // Private Netze, aus denen "Adresse abrufen" laden darf, z. B. ['10.9.0.0/24'] für einen Verteiler.
        // Öffentliche Adressen und die dieses Servers gehen immer.
        'allowed_networks' => [],

        // Sekunden, nach denen ein Lauf abgebrochen wird
        'timeout' => 300,

        // Wie viele Minuten der Planer nachholt, wenn er eine Weile nicht lief.
        // Bei 0 läuft nur, was genau in dieser Minute dran ist.
        'catch_up_minutes' => 30,

        // Nach so vielen Minuten gilt ein hängender Lauf als abgebrochen
        'stale_after_minutes' => 60,

        // Aufgaben je Webseite und aufbewahrte Läufe je Aufgabe
        'max_tasks_per_website' => 50,
        'keep_runs' => 20,

        // Größe der aufbewahrten Ausgabe je Lauf
        'max_output_bytes' => 65536,

        // Wie lange das Lebenszeichen des Planers frisch ist. Danach warnt die
        // Oberfläche, dass der Eintrag in der System-Crontab fehlt.
        'heartbeat_warn_minutes' => 15,
    ],

    'screenshots' => [
        // Vorschaubilder der Webseiten an- oder abschalten
        'enabled' => true,

        // Ablage. Liegt außerhalb des Webroots; ausgeliefert wird über eine Route
        // mit Rechteprüfung, nicht als Datei.
        'dir' => __DIR__ . '/../storage/screenshots',

        // Fester Pfad zum Browser. Leer heißt: suchen.
        'binary' => getenv('SERNUVIO_BROWSER') ?: '',

        // Danach wird gesucht, der erste ausführbare gewinnt.
        'binaries' => [
            'chromium', 'chromium-browser', 'google-chrome', 'google-chrome-stable',
            '/usr/bin/chromium', '/usr/bin/chromium-browser', '/usr/bin/google-chrome',
            '/usr/bin/google-chrome-stable', '/snap/bin/chromium',
        ],

        // Fenstergröße der Aufnahme und Breite des gespeicherten Bildes.
        // Verkleinert wird nur, wenn GD vorliegt.
        'width' => 1280,
        'height' => 800,
        'thumb_width' => 640,

        // Wie lange die Seite laden darf, bevor ausgelöst wird (Millisekunden),
        // und nach wie vielen Sekunden der Browser hart beendet wird.
        'wait_ms' => 4000,
        'timeout' => 45,

        // Eigenschaften, die Chromium für eine Aufnahme nicht gebrauchen kann.
        // HttpsUpgrades und HttpsFirstBalancedMode leiten http:// still auf
        // https:// um; bei einer Webseite ohne Zertifikat käme dann ein weißes
        // Bild zurück, ohne dass der Browser etwas meldet.
        'disable_features' => 'HttpsUpgrades,HttpsFirstBalancedMode,HttpsFirstModeV2',

        // Chromium bringt eine eigene Sandbox mit. Auf manchen Systemen, etwa in
        // Containern ohne Benutzer-Namespaces, startet es damit nicht. Dann hier
        // abschalten — der Browser rendert fremde Seiten also ungeschützter.
        'no_sandbox' => false,

        // Zertifikatsfehler der eigenen Seite übergehen. Ohne das gibt es kein
        // Bild, solange ein Zertifikat fehlt oder gerade erneuert wird.
        'ignore_certificate_errors' => true,

        // Der Planer frischt je Takt höchstens ein Bild auf, das älter ist als …
        'auto_refresh' => true,
        'max_age_days' => 7,

        // … und wartet nach einem gescheiterten Versuch so lange, bevor er es
        // erneut probiert. Sonst klopft er bei einer Domain, die nicht
        // erreichbar ist, jede Minute wieder an.
        'retry_after_minutes' => 60,

        // Aufnahme-Programm, wird abgekoppelt gestartet
        'command' => $phpCli() . ' ' . __DIR__ . '/../bin/screenshot.php',
    ],

    'backups' => [
        // Sicherungen an- oder abschalten
        'enabled' => true,

        // Ablage. Bewusst außerhalb des Ordners der Webseite: sonst landete
        // jede Sicherung in der nächsten, und der Dateimanager käme heran.
        'dir' => __DIR__ . '/../storage/backups',

        // Arbeitsordner: Sperrdateien und die flüchtige Zugangsdatei für
        // mysqldump. Das Passwort steht nie in der Befehlszeile, sonst stünde
        // es in der Prozessliste.
        'run_dir' => __DIR__ . '/../storage/backup-run',

        // Wie viele Sicherungen je Webseite aufbewahrt werden, wenn beim
        // Anlegen nichts anderes eingetragen ist. Ältere fallen weg.
        'keep' => 7,

        // Uhrzeit, zu der der Planer die zeitgesteuerten Sicherungen anstößt.
        // Lief der Server zu dieser Stunde nicht, holt er sie am selben Tag nach.
        'hour' => 3,

        // Sekunden, nach denen ein Sichern oder Wiederherstellen abgebrochen wird
        'timeout' => 1800,

        // Programme. Leer heißt: suchen. mysqldump heißt auf MariaDB-Systemen
        // oft mariadb-dump, der Abzug ist derselbe.
        'tar' => 'tar',
        'dump_binaries' => ['mysqldump', 'mariadb-dump'],
        'client_binaries' => ['mysql', 'mariadb'],

        // Verzeichnisnamen, die nicht mitgesichert werden. Sie lassen sich
        // jederzeit wiederherstellen und machen das Archiv nur groß.
        'exclude' => ['node_modules', '.cache'],

        // Arbeiter, der sichert und wiederherstellt. Läuft abgekoppelt, damit
        // die Seite nicht auf ein großes Archiv wartet.
        'worker_command' => $phpCli() . ' ' . __DIR__ . '/../bin/backup.php',

        // Wie viele Vorgänge je Webseite im Verlauf stehen bleiben
        'keep_jobs' => 20,
    ],

    'monitor' => [
        // Leistungsanzeige an- oder abschalten
        'enabled' => true,

        // Arbeitsordner: Zählerstände der letzten Messung und die Lesemarken
        // der Zugriffsprotokolle
        'run_dir' => __DIR__ . '/../storage/monitor',

        // Abstand der gespeicherten Messungen in Minuten. Der Planer läuft
        // jede Minute, misst aber nur, wenn so viel Zeit vergangen ist.
        'sample_minutes' => 5,

        // Wie lange der Verlauf aufgehoben wird. Messwerte sind grob, Traffic
        // je Tag ist klein — deshalb darf er länger bleiben.
        'keep_days' => 30,
        'keep_traffic_days' => 400,

        // Fenster für die Momentaufnahme in der Oberfläche, in Sekunden.
        // So lange hält der Seitenaufruf an, um CPU und Netz zu messen.
        'instant_window' => 0.2,

        // Wie viel je Durchgang höchstens aus einem Zugriffsprotokoll gelesen wird
        'chunk_bytes' => 4194304,

        // Platte, die angezeigt wird. Leer heißt: die, auf der die Webseiten liegen.
        'disk_path' => '',

        // Netzwerkschnittstellen, die zählen. Leer heißt: alle außer lo und
        // den virtuellen (docker, veth, br-, …).
        'interfaces' => [],
    ],

    'quotas' => [
        // Quoten an- oder abschalten
        'enabled' => true,

        // Vorgaben für neue Webseiten, in Megabyte beziehungsweise Stück.
        // 0 heißt: keine Grenze.
        'default_disk_mb' => 0,
        'default_db_mb' => 0,
        'default_traffic_mb' => 0,
        'default_databases' => 0,
        'default_credentials' => 0,
        'default_tasks' => 0,

        // Nach so vielen Minuten gilt eine Messung als alt; der Planer frischt
        // je Takt höchstens eine Webseite auf.
        'measure_after_minutes' => 60,

        // Notbremse beim eigenen Durchzählen, falls du fehlt: so viele Dateien
        // höchstens, damit ein Verzeichnis mit Millionen Einträgen den Takt
        // nicht sprengt.
        'max_entries' => 500000,
    ],

    'protection' => [
        // Geschützte Verzeichnisse an- oder abschalten
        'enabled' => true,

        // Format der Passwortdatei: 'apr1' lesen nginx und Apache beide ohne
        // Zusatzmodul. 'bcrypt' ist der bessere Hash, nginx kann ihn aber nur,
        // wenn die crypt()-Bibliothek des Systems ihn kennt (libxcrypt ja,
        // ältere glibc nein). Im Zweifel bei apr1 bleiben.
        'hash' => 'apr1',

        // Wie viele geschützte Verzeichnisse je Webseite höchstens
        'max_per_website' => 20,

        // Mindestlänge der Passwörter
        'min_password_length' => 6,
    ],

    // Push-Mitteilungen der iOS-App über einen eigenen Versanddienst (Quelltext im
    // Repository der App, Ordner relay/). Leer heißt: aus, die App fragt dann selbst nach.
    'push' => [
        'relay_url' => getenv('SERNUVIO_PUSH_RELAY') ?: '',
    ],

    // Anmeldedienst je Webseite: eine Webseite lässt ihre Besucher mit dem
    // Sernuvio-Konto anmelden (OpenID Connect).
    'login_server' => [
        'enabled' => true,

        // Die Adresse, unter der dieses Panel als Anmeldestelle auftritt.
        // Sie steht in jedem Anmeldeschein, und die angebundenen Anwendungen
        // vergleichen sie. Leer heißt: aus der Anfrage bilden — richtig,
        // solange das Panel unter einer Adresse erreichbar ist. Ist es unter
        // mehreren erreichbar, gehört hier die eine hin, z. B.
        // 'https://panel.beispiel.de'.
        'issuer' => '',

        // Wie viele Rücksprungadressen eine Webseite hinterlegen darf.
        'max_redirect_uris' => 10,

        // Im Klartext stellt Sernuvio nichts aus: Code und Geheimnis gingen
        // sonst offen über die Leitung. Nur einschalten, wenn die Strecke
        // anders geschützt ist — etwa im WireGuard-Netz eines Verbunds oder
        // hinter einem Proxy, der die Verschlüsselung übernimmt und
        // X-Forwarded-Proto setzt (dann besser auth.trust_forwarded_for).
        'allow_plain' => false,

        // Steht hier etwas, zeigt es die Seite jemandem, der sich an einer
        // Webseite anmelden will, für die sein Konto nicht freigegeben ist —
        // z. B. 'hilfe@beispiel.de'.
        'support' => '',
    ],

    'php_settings' => [
        // PHP-Einstellungen je Webseite an- oder abschalten
        'enabled' => true,
    ],

    'discovery' => [
        // Erkennung bestehender Webseiten an- oder abschalten
        'enabled' => true,

        // Der privilegierte Helfer, der den vHost-Abzug ausgibt. Er nimmt
        // keine Argumente entgegen; was er ausführt, steht in
        // /etc/sernuvio/discover.conf.
        'helper' => '/usr/local/sbin/sernuvio-discover',
        'command' => '/usr/bin/sudo -n /usr/local/sbin/sernuvio-discover',

        // Sekunden, nach denen der Abzug abgebrochen wird
        'timeout' => 20,

        // Der eigene Hostname des Panels. Die Verwaltung soll sich nicht
        // selbst als Webseite anbieten.
        'panel_host' => getenv('SERNUVIO_PANEL_HOST') ?: '',
    ],

    'auth' => [
        // Mindestlänge für Passwörter in der Oberfläche
        'min_password_length' => 10,

        // Rate-Limit der Anmeldung. Gezählt werden nur Fehlversuche, je
        // Absenderadresse und je eingegebenem Konto getrennt.
        'window_minutes' => 15,
        'max_per_account' => 5,
        'max_per_ip' => 20,

        // Steht Sernuvio hinter einem Proxy, kommt die echte Adresse im
        // Kopf X-Forwarded-For. Nur einschalten, wenn der Proxy ihn auch
        // wirklich setzt — sonst kann sich jeder eine Adresse ausdenken und
        // die Sperre damit umgehen.
        'trust_forwarded_for' => false,

        // Sitzungen der Oberfläche enden nach so vielen Minuten ohne Aktivität
        // und spätestens so viele Tage nach der Anmeldung. 0 schaltet ab.
        // Vorher galt eine Sitzung bis zu 30 Tage ohne Aktivität weiter.
        'session_idle_minutes' => 720,
        'session_max_days' => 14,

        // Anmeldung von Apps (iOS-App) über POST /api/v1/auth/login. Die App
        // erhält einen eigenen API-Schlüssel, der nach app_token_days abläuft
        // und mit jedem Passwortwechsel endet. false schaltet den Weg ab;
        // von Hand angelegte Schlüssel bleiben davon unberührt.
        'app_login' => true,
        'app_token_days' => 90,

        // Trägt das Sitzungs-Cookie das Merkmal `secure`?
        //
        // 'auto' richtet sich nach der Anfrage: über TLS ja, im Klartext
        // nein. Das ist die Vorgabe, weil das Panel auch im Klartext
        // erreichbar sein darf — hinter einem Proxy, der die Verschlüsselung
        // übernimmt, oder in einem WireGuard-Netz, in dem die Strecke schon
        // geschützt ist. Mit `true` wird es erzwungen; richtig, wenn die
        // Oberfläche ausschließlich über TLS erreichbar ist. Steht ein Proxy
        // davor, der nur X-Forwarded-Proto setzt, braucht 'auto'
        // zusätzlich `trust_forwarded_for`.
        'cookie_secure' => 'auto',
    ],

    // Kopfzeilen, die jede Antwort trägt.
    'security' => [
        // Die Oberfläche in einen fremden Rahmen zu setzen gibt es nicht.
        'frame_deny' => true,

        // Inhaltsregel (Content-Security-Policy). Alles, was die Oberfläche
        // lädt, liegt mit im Projekt — fremde Quellen sind deshalb nicht
        // vorgesehen. Wer eigene einbindet, schaltet sie hier ab oder
        // hinterlegt unten eine eigene Regel.
        'csp' => true,

        // Eigene Regel statt der eingebauten. '{nonce}' wird durch den
        // Einmalwert des Skripts im Seitenkopf ersetzt; ohne ihn bleibt die
        // Farbwahl beim Laden stehen.
        'csp_policy' => '',

        // Strict-Transport-Security in Sekunden; 0 schaltet es ab.
        //
        // Bewusst aus: install.sh stellt ein selbst ausgestelltes Zertifikat
        // aus, und HSTS würde den Zugang zur Oberfläche sperren, sobald das
        // Zertifikat ersetzt wird oder die Adresse auch im Klartext
        // gebraucht wird. Nur einschalten, wenn ein gültiges Zertifikat
        // dauerhaft steht (z. B. 15552000 für 180 Tage).
        'hsts_seconds' => 0,
    ],

    'logs' => [
        // Protokollansicht an- oder abschalten
        'enabled' => true,
        'access_paths' => is_array($accessLogs) ? $accessLogs : [],

        // Nur noch zum Lesen: Hier lagen die Protokolle bis 0.24, neben dem Dokumentenverzeichnis. Neue liegen unter
        // /var/log/sernuvio/<domain>, fest auch in sernuvio-apply; der ganze Pfad gehört root.
        'dir' => 'logs',

        // Welche Dateien es gibt. Die Schlüssel stehen in den vHost-Vorlagen;
        // etwas anderes als diese Schlüssel nimmt die Anwendung nicht entgegen.
        'files' => [
            'access' => 'access.log',
            'error' => 'error.log',
        ],

        // Wie viel beim ersten Laden vom Ende gelesen wird
        'tail_bytes' => 65536,

        // Wie viel je Nachladen höchstens dazukommt
        'chunk_bytes' => 262144,

        // Zeilen, die die Ansicht höchstens behält
        'max_lines' => 2000,

        // Abstand der Selbstauffrischung in Sekunden
        'poll_seconds' => 3,
    ],

    'files' => [
        // Dateimanager an- oder abschalten
        'enabled' => true,

        // Obergrenzen. Beim Hochladen zählt zusätzlich upload_max_filesize aus der php.ini.
        'max_upload_bytes' => 32 * 1024 * 1024,
        'max_edit_bytes' => 1024 * 1024,

        // Wie viele Einträge ein Verzeichnis höchstens anzeigt
        'max_entries' => 2000,
    ],
    // --- Plugins -----------------------------------------------------------
    //
    // Anleitung: docs/plugins.md. Eingespielt wird mit bin/plugin.php als root.
    'plugins' => [
        'dir' => getenv('SERNUVIO_PLUGINS') ?: '/opt/sernuvio-plugins',

        // Nur zum Entwickeln auf dem eigenen Rechner: auch Plugins laden, die nicht root gehören.
        // Auf einem Server könnte damit ein übernommenes Konto eigenen Code einschleusen.
        'allow_unowned' => getenv('SERNUVIO_PLUGINS_DEV') === '1',
    ],

    // --- E-Mail ------------------------------------------------------------
    'mail' => [
        // Empfänger je Postfach und Stunde, 0 = keine Grenze. Bremst ein gestohlenes Postfach,
        // bevor der Server auf Sperrlisten landet. Je Postfach änderbar.
        'send_limit' => 200,
        // Empfänger je Webseite und Stunde für Mails aus PHP; Webseiten ohne eigenes Konto teilen sich die Grenze.
        'web_limit' => 200,
    ],

    // --- Abrechnung --------------------------------------------------------
    //
    // Aus, solange nichts eingerichtet ist. Eingeschaltet erscheinen Preise
    // am Paket und Vertrag samt Rechnungen am Konto.
    'billing' => [
        'enabled' => false,

        // Zahlungsfrist einer Rechnung in Tagen.
        'due_days' => 14,

        // Der Nummernkreis. {year} und {number} werden ersetzt; die laufende
        // Nummer beginnt jedes Jahr neu bei 1 und hat keine Lücken.
        //
        // Nach dem ersten gestellten Beleg nicht mehr ändern: eine Rechnung
        // trägt ihre Nummer für immer, und zwei Formate nebeneinander sind
        // genau das, was bei einer Prüfung auffällt.
        'number_format' => 'RE-{year}-{number}',
    ],

];
