# AGENTS.md

Zentrale Projektbeschreibung für KI-Agenten und Entwickler. Vor jedem Projekt-Scan zuerst hier lesen.

## Projekt

Sernuvio ist eine herunterladbare Webapp zur Hosting-Verwaltung, als Alternative zu Plesk. Sie verwaltet:

- **Webseiten** mit Domain, Dokumentenverzeichnis, PHP-Version, SSL-Schalter und Status
- **FTP- und SSH-Zugänge** je Webseite, verschlüsselt gespeichert
- **Benutzer und Rollen**, mit Zuweisung einzelner Zugänge an einzelne Benutzer
- **Die Webserver-Konfiguration**: Sernuvio erzeugt den vHost je Webseite und wendet ihn
  über einen privilegierten Helfer an (nginx oder Apache)
- **PHP-Versionen und Erweiterungen**: erkennen, anzeigen und aus einer Positivliste
  installieren (Debian/Ubuntu oder RHEL/Remi)
- **MySQL-, MariaDB- und SQLite-Datenbanken** je Webseite. MySQL-Konten erhalten Rechte auf ihre
  jeweilige Datenbank. SQLite-Dateien werden zentral außerhalb der öffentlichen Verzeichnisse abgelegt.
- **Dateien** im Dokumentenverzeichnis: blättern, hochladen, bearbeiten, umbenennen, löschen
- **Zertifikate von Let's Encrypt**: anfordern, erneuern, Ablauf überwachen, HTTPS scharf schalten

Plesk dient als Orientierung, nicht als Vorlage. Die Navigation ist flacher (vier Bereiche statt
verschachtelter Menüs), und auf der Website-Detailseite sind die Funktionen in drei Gruppen
zusammengefasst. Was noch nicht umgesetzt ist, wird als Kachel mit der Markierung „Geplant"
angezeigt statt als toter Link.

Zielumgebung: **ein eigener Server (VPS oder Wurzelserver)**, auf dem der Webserver läuft.
Für die einmalige Einrichtung des Helfers braucht es root. Danach läuft Sernuvio als normale
PHP-Anwendung. Kein Node, kein Build-Schritt.

Auf Shared Hosting läuft alles außer der Webserver-Verwaltung; dort bleibt die erzeugte
Konfiguration eine Vorschau zum Kopieren.

## Stack

- PHP >= 8.2 mit den Erweiterungen `pdo`, `pdo_sqlite` und `sodium`
- SQLite über PDO (MySQL ist per DSN möglich, die Migrationen sind bewusst portabel gehalten)
- Bootstrap 5.3.9, als Datei mitgeliefert unter `public/assets/vendor/` — kein CDN, kein Build
- Symbole als Inline-SVG aus Bootstrap Icons 1.13.1, nur die genutzten, in `resources/icons.php`
- Kein PHP-Framework, keine Laufzeit-Abhängigkeiten. Composer nur für das Autoloading.

## Struktur

```
install.sh                Einrichtung des Servers, wiederholbar
rollout.sh                Vollständiges Updatepaket bauen und über SSH verteilen
bin/                      CLI: migrate.php, create-user.php, set-role.php, doctor.php,
                          check-translations.php, git-worker.php, scheduler.php,
                          screenshot.php, backup.php, monitor.php, import-websites.php,
                          share-files.php, cms-install.php, website-sync.php,
                          website-mirror.php, website-sqlite.php, sync-status.php,
                          cluster.php, cluster-setup.php, cluster-login.php, cluster-hosting.php
config/app.php            Konfiguration (Secret, DB, Abschnitt "hosting")
config/routes.php         Alle HTTP-Routen, mit Flags für Anmeldung und Adminrechte
database/migrations/      Nummerierte SQL-Dateien, werden der Reihe nach angewendet
lang/                     Übersetzungen: de.php, en.php, es.php
public/                   Webroot: index.php, .htaccess, assets/ (app.css, app.js, vendor/)
deploy/                   Helfer sernuvio-apply, sernuvio-php, sernuvio-cert,
                          sernuvio-update,
                          sernuvio-discover und sernuvio-sync, dazu sernuvio-cert-hook,
                          apply.conf.example, php.conf.example, cert.conf.example,
                          discover.conf.example, sernuvio.sudoers, sernuvio.logrotate,
                          phpmyadmin.conf.php, cluster.example.json, cluster.md
                          (Betriebsanleitung des Verbunds) und die systemd-Einheiten
                          sernuvio-sync-bridge.socket, sernuvio-sync-bridge@.service,
                          sernuvio-sync-catalog.service samt .timer
resources/icons.php       Symbolsammlung (Inline-SVG)
resources/vhost/          Vorlagen der Webserver-Konfiguration: nginx.php, apache.php
resources/php/            Paketprofile: debian.php, rhel.php
src/Core/                 App, Router, View, Database, Migrator, Auth, Role, Csrf, Crypto,
                          Security, Flash, Input, Icons, Response, Repository, Translator,
                          Hosting, VhostManager, PhpManager, MysqlManager, FileManager,
                          CertManager, GitManager, CronManager, CronExpression,
                          ScreenshotManager, LogManager, LoginGuard, BackupManager,
                          SystemMetrics, MonitorManager, QuotaManager, Chart,
                          ProtectionManager, PhpSettings, SystemCheck, WebsiteDiscovery,
                          DiscoveryManager, PhpMyAdmin, helpers.php
                          CMS: CmsCatalog, CmsInstaller, CmsFastCgi
                          Verbund: ClusterServers, ClusterSetup, ClusterSetupPreflight,
                          ClusterPlan, ClusterRuntime, ClusterLogin, HaproxyConfig,
                          ServerOverview
                          Synchronisierung: WebsiteSync, WebsiteMirrorManager,
                          MirrorSnapshot, WebsiteSqlite, SyncStatus
                          Anmeldedienst je Webseite: WebsiteLogin
                          Pakete: PhpReleases, UpdateManager
src/Controllers/          Auth, Account, Dashboard, Website, Credential, Database, File, Cert,
                          Git, Cron, Screenshot, Log, Backup, Monitor, Quota,
                          Protection, PhpSetting, Discovery, User, Settings, Language,
                          WebsiteSync, ClusterLogin, ClusterSetup, OpenId, WebsiteLogin,
                          Update
src/Repositories/         User, Website, Credential, Access, Database, Git, Cron, Backup,
                          Metric, Usage, Protection, PhpSetting, WebsiteServer,
                          WebsiteSync, WebsiteMirror, WebsiteLogin
templates/                layout.php, layout-plain.php, partials/, auth/, websites/,
                          credentials/, users/, databases/, files/, ssl/, git/, cron/, logs/,
                          backups/, monitor/, quotas/, protected/, php/, account/,
                          settings/, login-server/
storage/                  SQLite-Datei und Laufzeitdaten (nicht versioniert)
storage/vhosts/           Ablageordner: hierhin schreibt Sernuvio die erzeugten vHosts
storage/php-jobs/         Installationsaufträge für den PHP-Helfer, samt Protokoll
storage/cert-jobs/        Zertifikatsaufträge samt Protokoll
storage/cert-status/      Statusdateien der Zertifikate, vom Helfer geschrieben
storage/login-server/     Schlüssel des Anmeldedienstes (key.pem, 0600)
storage/update-jobs/      Aufträge, Protokolle und Status der Serveraktualisierung
storage/php-versions.json Was die Paketquelle an PHP-Versionen hergibt (Zwischenspeicher)
storage/php-releases-8.json  Pflegestand der PHP-Zweige laut php.net (Zwischenspeicher)
storage/git-jobs/         Git-Aufträge samt Protokoll
storage/git-run/          Arbeitsordner für Git: known_hosts, flüchtige Zugangsdateien (0700)
storage/cron/             Sperrdatei und Lebenszeichen des Planers
storage/screenshots/      Vorschaubilder, dazu Fehler- und Sperrdateien
storage/backups/          Archive der Sicherungen, je Webseite ein Ordner nach ID
storage/backup-run/       Sperrdateien und flüchtige Zugangsdateien für mysqldump (0700)
storage/monitor/          Zählerstände der letzten Messung, Lesemarken der Zugriffsprotokolle
storage/cms-install/      Aufträge der CMS-Installation samt Protokoll (0700)
storage/sessions/         Sitzungen der Oberfläche, getrennt von denen der Webseiten (0700)
```

## Gemeinsame Bausteine

Vier Stellen, an denen dasselbe Verfahren mehrfach gebraucht wird. Wer eine
fünfte Stelle baut, die eines davon braucht, nimmt den Baustein — und nicht
eine Kopie, denn eine Kopie bekommt die nächste Korrektur nicht mit. Genau
das war hier passiert: Composer und Python waren zweimal dasselbe in anderer
Sprache, und eine Korrektur am einen ging am anderen vorbei.

**`src/Core/PackageJobs.php`** — die Mechanik von Composer und Python:
einreihen, abkoppeln, root-Helfer rufen, Protokoll mitschreiben, Zustand
beantworten, im Cluster weiterreichen. `ComposerManager` und `PythonManager`
erben davon und steuern nur bei, was mit der jeweiligen Sprache zu tun hat —
die Vorgänge, die Form eines Paketnamens, das Lesen der Projektdatei und das,
was nach einem Lauf zu tun ist (`payload()`, `validPackage()`, `info()`,
`afterRun()`). Die Konstanten oben in jeder Unterklasse sagen, welcher Helfer,
welche ini, welche Umgebungsvariable. `src/Controllers/PackageController.php`
tut dasselbe für die vier Abrufe der Oberfläche, `public/assets/package-jobs.js`
für das Nachfragen im Browser, `bin/package-worker.php` für den abgekoppelten
Arbeiter — er bekommt die Art als Argument.

**`src/Core/JobFiles.php`** — Aufträge als Dateien, für Zertifikate und Git.
Ein Auftrag ist eine JSON-Datei mit einer Kennung aus Zeitstempel und Zufall;
der Zustand ergibt sich aus leeren Marken daneben (`.running`, `.done`,
`.failed`), nicht aus einem Eintrag in der Datenbank — der Arbeiter läuft als
anderes Konto und soll keinen Schreibzugriff darauf brauchen. Die Kennung
beginnt mit dem Zeitstempel, damit `rsort()` über die Dateinamen nach Alter
sortiert, ohne eine Datei zu öffnen. Ein `.running`, das älter ist als die
Frist der jeweiligen Klasse, gilt als gescheitert: sonst stünde die
Oberfläche nach einem abgeschossenen Arbeiter für immer auf „läuft".

**`src/Core/ProcessRunner.php`** — ein fremdes Programm starten, mitlesen,
nach einer Frist abbrechen. Benutzt von den geplanten Aufgaben und von den
Vorschaubildern. Vier Feinheiten stecken darin, die man erst nach dem ersten
Fehlschlag hineinschreibt: nicht blockierend lesen und `stream_select()`
(sonst lässt sich keine Frist durchsetzen), **beide** Leitungen zusammen
(sonst blockiert das Programm im Schreiben und scheint zu hängen), erst nach
dem Lesen auf das Ende prüfen (sonst fehlen die letzten Zeilen), und nach dem
Abbruch weiterlesen (dort steht oft, warum es zu lange dauerte). Abgebrochen
wird mit Rückgabewert 124, wie `timeout(1)`.

**`src/Core/QuotaTable.php`** — Belegung und Grenze nebeneinander, mit
Prozentsatz, Warnschwelle und Überschreitung. Einmal je Konto
(`PlanManager`), einmal je Webseite (`QuotaManager`); die Felder
unterscheiden sich, die Rechnung nicht. `limit === 0` heißt **unbegrenzt**,
nicht „nichts erlaubt" — deshalb gibt es dort keinen Prozentsatz.

In den Vorlagen gilt dasselbe: `templates/billing/subscription-facts.php` und
`templates/billing/invoice-facts.php` zeigen dieselben Zahlen in der
Verwaltungs- und in der Kundenansicht. Vorher standen sie zweimal da, und als
der Bruttohinweis dazukam, stand er zuerst nur an einer der beiden Stellen.

## Befehle

```bash
composer dump-autoload                              # Autoloader erzeugen
export SERNUVIO_SECRET="…"                          # mind. 32 Zeichen, Pflicht
php bin/migrate.php                                 # offene Migrationen anwenden (idempotent)
php bin/migrate.php --status                        # offene Migrationen anzeigen, ohne sie anzuwenden
php bin/create-user.php <email> <name> <passwort> [admin|user]   # ohne Angabe: admin
php bin/set-role.php <email> <admin|user>           # Rettungsanker ohne Administrator
php bin/check-translations.php                      # Sprachdateien gegen den Code prüfen
php bin/git-worker.php                              # offene Git-Aufträge abarbeiten
php bin/git-worker.php --update-all                 # jedes verbundene Repository aktualisieren
php bin/scheduler.php                               # einen Takt der geplanten Aufgaben
php bin/scheduler.php --dry-run                     # nur zeigen, was jetzt liefe
php bin/scheduler.php --task=<id>                   # eine Aufgabe sofort ausführen
php bin/screenshot.php --check                      # ist ein Browser installiert?
php bin/screenshot.php --website=<id>|--stale|--all # Vorschaubilder aufnehmen
php bin/backup.php --job=<id>                       # einen Sicherungsvorgang abarbeiten
php bin/backup.php --due [--dry-run]                # fällige Sicherung anstoßen
php bin/monitor.php                                 # messen und Traffic zählen
php bin/monitor.php --now                           # aktuelle Werte zeigen
php bin/monitor.php --traffic|--prune               # nur zählen / alte Messwerte löschen
php bin/doctor.php [--quiet]                        # ist der Server eingerichtet?
php bin/share-files.php [--dry-run]                 # Dateien der Webseiten der Webserver-Gruppe geben
php bin/cms-install.php                             # offene CMS-Installationen abarbeiten
php bin/website-sync.php <id>                       # eine Webseite zu ihren Zielen übertragen
php bin/website-mirror.php <id>                     # einen empfangenen Spiegel einspielen
php bin/website-sqlite.php <id>                     # SQLite-Webseite übertragen
php bin/sync-status.php                             # Stand der Synchronisierung zeigen
php bin/cluster.php --routes|--haproxy|--vhosts=<server>  # Plan des Verbunds ausgeben
php bin/cluster-setup.php                           # Verbund einrichten (ohne Angabe: Hilfe)
php bin/cluster-login.php init <quelle> <ziel>…     # Anmeldung über Panels hinweg einrichten
php bin/cluster-login.php trust <ziel> <quelle> <key>     # Vertrauen auf dem Zielpanel setzen
sudo ./install.sh [--yes] [--no-packages]           # Server einrichten (wiederholbar)
sudo ./install.sh --panel-user=sernuvio             # eigener Benutzer samt FPM-Pool für die Oberfläche
sudo ./install.sh --keep-web-user                   # alter Aufbau: Oberfläche als Webserver-Benutzer
sudo ./install.sh --move-to=/opt/sernuvio           # Projekt dorthin verschieben und von dort weiterlaufen
php -S localhost:8000 -t public                     # Entwicklungsserver
php -l <datei>                                      # Syntaxcheck
```

## Einrichtung

`install.sh` richtet einen Server vollständig ein; `bin/doctor.php` und die Seite **System** in der
Oberfläche sehen nach, ob das geklappt hat. Beide fragen **dieselbe** Klasse `Core\SystemCheck`,
damit es nur eine Antwort darauf gibt, was „fertig eingerichtet" heißt.

Das Skript ist wiederholbar: jeder Schritt prüft erst, ob er nötig ist. Ein vorhandener Schlüssel
wird nie neu erzeugt (das würde alle gespeicherten Zugangsdaten unlesbar machen), eine vorhandene
`/etc/sernuvio/*.conf` nie überschrieben, der Crontab-Eintrag nie verdoppelt.

Was es macht: Pakete (nach einer Rückfrage), `/etc/sernuvio/secret`, die fünf Helfer samt
sudo-Regel und certbot-Hook, die Konfigurationen aus den Beispielen mit echten Pfaden, `storage/`
samt Rechten, Migrationen, Crontab-Eintrag für den Planer, einen vHost für die Oberfläche selbst
und das erste Administratorkonto. Es erkennt aktive Bestands-vHosts und bietet die Eingabe eines
MySQL-/MariaDB-Verwaltungskontos an. Am Ende schreibt es `/etc/sernuvio/installed` und lässt
`bin/doctor.php` laufen.

Wenn `php bin/doctor.php` als root gestartet wird, liest es den Panel-Benutzer aus der
root-eigenen Installationsmarke und wiederholt die Prüfung unter diesem Konto. Der Installer
erzeugt die sudoers-Datei aus der Vorlage für genau dieses Konto, prüft die Syntax mit `visudo`
und fragt anschließend für jeden der fünf Helfer einzeln ab, ob der Aufruf erlaubt ist.

Ohne explizite Vorgabe wählt `Hosting::phpVersion()` die neueste Version mit einem vorhandenen
FPM-Socket. Der Installer verwendet dieselbe Auswahl für die Oberfläche, sofern sie keinen
eigenen Pool hat. Eine feste Vorgabe kann über `SERNUVIO_DEFAULT_PHP_VERSION` gesetzt werden.
Beim Wechsel vom Webserver- zum Panel-Benutzer erhalten auch die vorhandenen Zugangsdaten für
Cluster-Anmeldung und Sync die neue Panel-Gruppe. Ein vorhandener Sync-Empfangs-Socket mit dem
alten Benutzer wird neu gestartet und unter dem neuen Konto geprüft.

**Beim Bauen aufgefallen, beides echte Fallen:**

1. Liegt das Projekt an einer Stelle, die der Webserver-Benutzer nicht betreten darf (etwa unter
   `/root`), scheitern Migration und alles Weitere mit „Could not open input file". Das Skript
   prüft darum ganz am Anfang `sudo -u <webuser> test -r …` und bricht mit einer Erklärung ab.
2. Unter PHP-FPM zeigt `PHP_BINARY` auf den **FPM-Prozess**, nicht auf das CLI-PHP. Die in der
   Oberfläche angezeigte Crontab-Zeile wäre damit unbrauchbar gewesen, und die abgekoppelten
   Aufrufe (Planer, Git-Arbeiter, Vorschaubilder) hätten den falschen Interpreter gestartet.
   Dafür gibt es jetzt `App::phpCli()`: im CLI `PHP_BINARY`, sonst die passende Version aus
   `PHP_BINDIR`. **Neuer Code startet PHP nie über `PHP_BINARY`.**

Ohne IPv6 auf dem Server lehnt nginx ein `listen [::]` rundweg ab — und zwar die ganze
Konfiguration. Der erzeugte vHost für die Oberfläche bekommt die Zeile deshalb nur, wenn
`/proc/net/if_inet6` vorliegt.

Der Schlüssel kommt aus `SERNUVIO_SECRET` oder, wenn das leer ist, aus `/etc/sernuvio/secret`
(Pfad über `SERNUVIO_SECRET_FILE`). Eine Datei mit 0640 und `root:www-data` ist überall gleich
einzurichten; eine Umgebungsvariable für den FPM-Pool ist es nicht.

## Eigener Benutzer für die Oberfläche

Bis 0.12 lief die Oberfläche im PHP-FPM-Pool des Webservers, also unter demselben Benutzer wie
jede gehostete Webseite. Damit kam der Code **jeder** Webseite an `/etc/sernuvio/secret`, an die
SQLite-Datenbank mit allen Passwort-Hashes und verschlüsselten Zugängen und an
`storage/vhosts` — den Ordner, aus dem der privilegierte Helfer die Webserver-Konfiguration
übernimmt. Eine verwundbare Webseite genügte für alles.

Seit 0.13 legt `install.sh` einen eigenen Systembenutzer an (`--panel-user`, Vorgabe `sernuvio`)
samt eigenem Pool `sernuvio-panel.conf`. Webseiten ohne eigene Isolation bleiben im gemeinsamen Pool. Was dem
Panel-Benutzer gehört — `storage/`, der Schlüssel, `mysql.json`, die sudo-Regel, der Eintrag des
Planers —, ist für den Webserver-Benutzer nicht erreichbar.

Beide Seiten brauchen aber **dieselben Dateien**: der Webserver liefert aus, die Oberfläche
verwaltet. Das trägt die Gruppe des Webservers, in der der Panel-Benutzer Mitglied ist — diese
Richtung und nur diese:

| Was | Wem | Rechte |
|---|---|---|
| `storage/`, Schlüssel, `mysql.json` | Panel-Benutzer | 0750 / 0640, Webserver hat keinen Zugriff |
| `<vhost_root>` und die Webseiten darin | Webserver-Benutzer, Gruppe des Webservers | 2775 (setgid), beide schreiben |
| `logs/` je Webseite | Panel-Benutzer, Gruppe des Webservers | 2750, Webserver schreibt die Dateien |
| `auth/*.htpasswd` | Panel-Benutzer, Gruppe des Webservers | 0640, Webserver liest |

Damit das auch für neu entstehende Dateien gilt, setzt `App::init()` die Maske aus
`hosting.umask` (Vorgabe 0002) und `Hosting::share()` beziehungsweise `Hosting::shareTree()`
ziehen Gruppe und Rechte nach — beim Anlegen eines Dokumentenverzeichnisses, bei jedem Upload,
nach einem Wiederherstellen aus einer Sicherung und nach einer Veröffentlichung aus Git. Ohne
das könnte der Webserver eine hochgeladene Datei nicht mehr ändern.

Zwei Fallen beim Umstieg einer bestehenden Installation, die `install.sh` deshalb selbst erledigt:

- Der **vHost der Oberfläche** zeigt noch auf den Pool der Webseiten. Bliebe die Zeile stehen,
  liefe die Oberfläche weiter unter dem alten Benutzer und käme nicht mehr an ihre eigene
  Datenbank — jede Seite endete mit einem Fehler. `panel_socket_nachziehen()` stellt die Zeile um
  und legt eine Sicherung daneben.
- Der **Eintrag des Planers** steht in der Crontab des Webserver-Benutzers und muss dort weg,
  sonst liefe er ohne Zugriff auf die Datenbank weiter.

Die vorhandenen Dateien bekommen Gruppe und Schreibrecht über `bin/share-files.php`. Das Skript
lässt Verzeichnisse, die einem fremden Benutzer gehören, ausdrücklich liegen und benennt sie —
eine Bestandswebseite, die jemand anderem gehört, war vorher auch nur lesbar.

`--keep-web-user` behält den alten Aufbau. Die Systemprüfung sagt dann deutlich, was das kostet.

## Webseiten kopieren und Verwaltungskacheln

Unter **Webseiten → Webseite → Verwaltung → Webseite kopieren** legen Administratoren eine
lokale Kopie mit eigener Domain an. GET und CSRF-geschützter POST verwenden
`/websites/{id}/copy`. `WebsiteCopy` nutzt das bestehende Sicherungsformat, einen privaten
Arbeitsordner und die Sperren für Platzierung, CMS und Sicherungen. Sie kopiert das
Dokumentenverzeichnis beziehungsweise das aktive Release samt `shared`. Interne symbolische
Verknüpfungen werden für die Kopie angepasst. Externe Verknüpfungen und unvollständige Archive
brechen den Auftrag ab. Git-Metadaten bleiben außen vor. Vorhandene Zieldomains und
Zielverzeichnisse werden abgelehnt. Bei isolierten Quellen erhält die Kopie ein eigenes
Systemkonto und Dokumentenverzeichnis.

Optional werden die erfassten MySQL-/MariaDB- und SQLite-Datenbanken kopiert. MySQL erhält neue
Datenbanknamen und eigene Konten. Der Import läuft mit Rechten auf der Zieldatenbank.
SQLite wird über einen konsistenten Snapshot kopiert und zentral beim Ziel abgelegt.
Kopien behalten die PHP-Version und den Besitzer. Sie starten gesperrt und ohne veröffentlichten
vHost, TLS-Zertifikat, Aliasse oder Cluster-Ziele. Anwendungsdateien können Original-Domain und
Zugangsdaten enthalten. Der Betreiber stellt sie vor der Freigabe um. Bei Fehlern werden nur die
für den Auftrag neu angelegten Ressourcen zurückgerollt. Die Kopierfunktion arbeitet auf dem
lokalen Hosting-Server.

Die Kacheln in `templates/websites/show.php` verlinken auf direkte Routen oder auf serverseitig
ausgewählte Reiter über `?tab=…`. Ist eine Funktion für die Website oder das Konto gesperrt,
öffnet die Kachel die Erklärung über `?feature=…`. Die Daten der Kacheln stammen aus den
vorhandenen Messungen und Reitern. Dazu gehören Speicher, Monatstraffic, Sicherungsdatum,
aktive Aufgaben, Git-Rückstand und Zertifikatsablauf. Composer verwendet auf aktiven entfernten
Webseiten die vorhandene signierte Schnittstelle.

### Reiter PHP und Reiter Sicherheit

- **PHP** ist ein eigener Reiter (`?tab=php`) und steht nicht mehr in den Einstellungen. Version und
  Pool speichert `updatePhp`; `updateSettings` lässt beide unverändert und richtet den Pool nur neu
  ein, wenn sich das Dokumentenverzeichnis ändert (open_basedir). `PhpSettingController` leitet in den
  Reiter PHP zurück, für Administratoren wie Kunden.
- **Sicherheit** (`?tab=security`, `templates/websites/security.php`): Empfehlungen aus der Einrichtung,
  `Core\WebsiteSecurity::advise()`. Der Controller sammelt nur Fakten, die die Seite ohnehin geladen hat
  (`WebsiteController::sicherheitsFakten`); was der Betrachter nicht sehen darf, bleibt `null` und
  erzeugt keine Empfehlung. Stufen *Wichtig*, *Empfohlen*, *Hinweis*; das Abzeichen am Reiter zählt die
  ersten beiden. Geprüft werden: HTTPS und Zertifikat (fehlt, abgelaufen, läuft ab, deckt nicht alle
  Namen), veralteter vHost, PHP-Zweig ohne Pflege oder nur mit Sicherheitsupdates (`PhpReleases`),
  `display_errors`, Isolation bzw. eigener Pool, ModSecurity aus oder nur protokollierend, Sicherungen
  (keine, älter als 7 Tage ohne Zeitplan, kein Zeitplan, keine zweite Kopie), FTP-Zugänge, Besitzer
  ohne Zwei-Faktor-Anmeldung. Gesperrte Webseiten bekommen keine Empfehlungen. „Öffnen" führt nur in
  einen Reiter, den der Betrachter auch sehen darf. Neue Regeln brauchen `websec.<key>` und
  `websec.<key>_title`; ein Test prüft das.
- Nebenbei behoben: Der Reiter Sicherungen bekam `copy_dir`, `remote_url`, `remote_user` und
  `remote_set` nicht übergeben; das Formular für zweite Kopie und entferntes Ziel zeigte immer leere
  Felder (PHP-Warnungen „Undefined variable").

## Webseiten-Isolation und SFTP

Administratoren stellen eine verwaltete Webseite unter **Webseiten → Webseite → Zugänge →
Webseiten-Isolation und SFTP** um. Der Ablauf setzt die Webseite zunächst auf „Gesperrt“.
Vor dem Kopieren müssen externe Schreibzugriffe pausieren, die Git-Verbindung getrennt und
PHP-Skriptaufgaben deaktiviert sein. PHP-Skriptaufgaben des Planers laufen unter dem Panel-Konto.
Für isolierte Seiten bleiben geplante HTTP-Aufrufe verfügbar.

Die aktuelle Umsetzung gilt für lokale Webseiten auf Debian und Ubuntu mit systemd, OpenSSH, ACLs
und einem eigenen Panel-Benutzer. Webseiten mit Cluster-Platzierung, eingehendem Spiegel oder
ausgehenden Sync-Zielen behalten ihren bisherigen Betriebsmodus. Die Sync- und Platzierungsrouten
weisen neue Ziele für isolierte Webseiten zurück.

### Umschaltung

- `SiteIsolation` verwendet eine aus Webseiten-ID und Domain abgeleitete Systemkennung
  `svs_<20 Hex-Zeichen>`. Das Dokumentenverzeichnis liegt unter
  `/var/lib/sernuvio/site-jails/<kennung>/site`.
- Die Anwendung wendet zuerst die gesperrte Webserver-Konfiguration an und kopiert anschließend die
  Dateien mit den Rechten des Panel-Benutzers. Symbolische Verknüpfungen und Spezialdateien stoppen
  die Übernahme. Das alte Verzeichnis bleibt erhalten. Ein Fehler beim Umschalten führt die
  abgelegte Webserver-Konfiguration auf das alte Verzeichnis zurück. Die Datenbankzuordnungen
  bleiben über dieselbe Webseiten-ID erhalten.
- Dokumentenverzeichnis, Webserver-Verwaltung und installierte PHP-Version sind an den eigenen
  Dienst gebunden. Für PHP-FPM ist eine Debian-Version ab PHP 8.2 erforderlich. Nach der Umstellung
  setzt der Administrator die Website wieder auf „Aktiv“ und wendet den vHost an. PHP-Routen über
  `index.php` werden bei Apache für bestehende PHP-Frontcontroller unterstützt. Anlagen, die
  zusätzliche `.htaccess`-Regeln brauchen oder eigene absolute Dateipfade speichern, benötigen
  vor der Aktivierung eine Prüfung.
- Zertifikatsprüfungen gehen bei isolierten Seiten in ein separates Verzeichnis unter
  `/var/lib/sernuvio/site-acme/<kennung>`. Die Website- und SFTP-Konten können dort nicht schreiben.
  Nach Umstellung einer Webseite mit vorhandener Certbot-Konfiguration im SSL-Reiter **Erneut
  ausstellen** wählen, damit Certbot den neuen Pfad für künftige Verlängerungen speichert.
- Website-Einstellungen, CMS-Aufträge, Sync-Auswahl und Isolation verwenden dieselbe Sperrdatei je
  Webseite in `storage/cms-install/`. Dateimanager, Git und Wiederherstellung verwenden bei
  isolierten Pfaden die vorhandenen ACLs. `bin/share-files.php` überspringt diese Pfade.

### Die Falle: busybox gibt es zweimal

Debian und Ubuntu liefern zwei Pakete. `busybox-static` ist statisch
gebunden, das gewöhnliche `busybox` nicht. Liegt das dynamische im Jail und
fehlt sein Lader, meldet `execve` **ENOENT** — „No such file or directory"
für eine Datei, die sichtbar dort liegt. Das ist der verwirrendste Fehler
dieser Strecke: die Datei ist da, die Rechte stimmen, und der Kernel sagt
trotzdem, es gebe sie nicht. Gemeint ist nicht das Programm, sondern sein
ELF-Interpreter.

`libraries()` im Helfer kümmert sich darum: Ist busybox dynamisch gebunden,
wandern der Lader und die Bibliotheken mit ins Jail, unter genau den Pfaden,
unter denen das Programm sie sucht. Ist es statisch gebunden, geschieht
nichts. Zwei Einzelheiten sind Absicht:

- **Gelesen, nicht ausgeführt.** Welchen Interpreter ein Programm braucht,
  steht in seinem Programmkopf (`PT_INTERP`), und `interpreter()` liest ihn
  von dort. `ldd` wäre bequemer, führt das Programm aber unter Umständen aus
  — und dieser Helfer ist root. Etwas als root zu starten, nur um
  herauszufinden, wie es gestartet werden müsste, ist die falsche
  Reihenfolge. Aufgezählt werden die Bibliotheken mit `ld.so --list`, das
  liest ebenfalls nur.
- **Bei jedem Öffnen aufgefrischt**, nicht nur beim ersten Mal. Im Jail
  liegen Kopien, und Kopien veralten: nach einem libc-Update wäre ein Jail
  sonst irgendwann das einzige auf dem Server, das noch die alte trägt.
  `TerminalController` ruft deshalb `Terminal::prepare()` bei jedem Öffnen
  auf statt nur, wenn `bin/busybox` fehlt; der Helfer überspringt, was schon
  stimmt (gleiche Größe, gleiche Zeit). Ein kaputtes Jail heilt damit von
  selbst, sobald jemand das Terminal erneut aufmacht.

`install.sh` zieht trotzdem `busybox-static` vor und installiert es nach,
wenn das vorhandene busybox dynamisch gebunden ist: was nicht im Jail liegt,
kann dort auch nicht veralten. `SystemCheck::checkTerminal()` sagt, welcher
der beiden Fälle vorliegt.

Scheitert `execve` trotz allem, schreibt der Helfer **eine** Zeile mit der
wahrscheinlichen Ursache. Vorher standen dort zwei PHP-Warnungen mit
Dateipfad und Zeilennummer — in einem Fenster, das der Kunde als sein
Terminal sieht.

### Welchen Pfad der Kunde sieht

Das Dokumentenverzeichnis einer isolierten Webseite liegt auf dem Wirt unter
`/var/lib/sernuvio/site-jails/svs_…/site`. **In der Sitzung des Kunden gibt es
diesen Pfad nicht.** Die sshd-Regel setzt `ChrootDirectory` auf das Jail, also
landet er beim Verbinden in dessen Wurzel und sieht sein Verzeichnis als
`/site`. Zeigte die Oberfläche ihm den Pfad des Wirts, liefe jeder ins Leere,
der ihn in seinen FTP-Client, eine `cron`-Zeile oder eine Konfigurationsdatei
kopiert — und das Panel hätte ihm den Fehler gezeigt.

`SiteIsolation::displayRoot()` beantwortet deshalb die Frage „welchen Pfad
sieht *dieser* Betrachter": Administratoren den des Wirts, weil sie dort
arbeiten; allen anderen `/site`. `pathIsChrooted()` sagt, ob sich beides
unterscheidet — daran hängt der erklärende Satz in der Oberfläche. Für eine
Webseite **ohne** Isolation ändert sich nichts: dort ist der Pfad des Wirts
auch der des Kunden.

Benutzt wird das überall, wo ein Pfad angezeigt wird: Webseitenliste,
Detailseite, Zugangsdaten, der Hinweis im Cron-Formular, das Zielfeld der
Git-Veröffentlichung und die Meldung über ein fehlendes
Dokumentenverzeichnis. Nachgewiesen: als Kunde angemeldet taucht
`site-jails` auf keiner dieser Seiten mehr im HTML auf, als Administrator auf
allen.

Zwei Dinge sind ausdrücklich **nicht** Teil davon. Erstens ist der Pfad des
Wirts kein Geheimnis — das Konto `svs_…` ist zugleich der SFTP-Benutzername,
und die Grenze hängt am Chroot und an den Rechten, nicht an Unkenntnis. Es
geht um Brauchbarkeit. Zweitens stehen in den Protokollen von Composer und
pip weiterhin echte Pfade, weil die Werkzeuge sie selbst schreiben; ein
Protokoll umzuschreiben hieße, etwas anderes zu behaupten als das, was lief.

`displayRoot()` braucht Kennung **und** Domain im übergebenen Datensatz, denn
`enabled()` leitet das Konto aus beidem ab. Fehlt die Domain, gibt es den Pfad
des Wirts zurück, statt eine Warnung zu erzeugen und beiläufig „nicht
isoliert" zu behaupten — wer einen Datensatz von Hand zusammenstellt, etwa
aus einer Zugangsdaten-Zeile, muss die Domain mitgeben.

### Konten und Dienste

- `install.sh` ergänzt bei Debian/Ubuntu die Pakete `acl` und `openssh-server`, wenn sie fehlen.
  Es prüft `sshd_config` vor der Aktivierung, lädt einen laufenden SSH-Dienst neu und verwendet
  `deploy/sshd-site-isolation.conf` ausschließlich für Mitglieder der Gruppe `sernuvio-sftp`.
- `deploy/sernuvio-site-isolation` nimmt über sudo keine Argumente und über stdin nur die
  Operationen `prepare`, `grant`, `revoke` und `retire` entgegen. Die vorbereiteten
  Benutzernamen, Konfigurationspfade und Dienstnamen werden ausschließlich vom Helfer abgeleitet.
  Die Vorgaben in `/etc/sernuvio/site-isolation.ini` und die Kontometadaten in
  `/var/lib/sernuvio/site-auth/<kennung>/` gehören root. Der Helfer prüft die für das
  jeweilige Konto wirksamen OpenSSH-Regeln, bevor er einen Zugang freigibt.
- Die Chroot-Wurzel gehört root. Darunter erlauben ACLs dem Website- und Panel-Konto
  Dateizugriff und dem HTTP-Frontend das Lesen für die Auslieferung. Apache deaktiviert
  `.htaccess`, CGI, Includes und symbolische Links. nginx deaktiviert symbolische Links in
  der Dokumentenwurzel. Anwendungen, die noch unter dem gemeinsamen Webserver-Benutzer
  laufen, erben dessen Leserechte. Die Trennung der PHP-Konten wirkt zwischen isolierten
  Webseiten.
- Jede isolierte Webseite hat eine eigene systemd-Einheit `sernuvio-site-<kennung>.service`
  mit eigenem FPM-Hauptprozess, eigenem OPcache und privaten PHP-Sitzungs- und Upload-Verzeichnissen.
  Die FPM-Konfiguration liegt unter `/etc/sernuvio/php-fpm-<kennung>.conf`. PHP-Sitzungen und
  Upload-Zwischendateien liegen unter `/var/lib/sernuvio/site-runtime/<kennung>` außerhalb der
  SFTP-Chroot.
  Der Socket `/run/sernuvio-<kennung>/php.sock` ist nur für den HTTP-Frontend-Benutzer offen.
  Der Dienst läuft mit einem schreibgeschützten System und Schreibpfaden für die jeweilige
  Webseite und ihre Laufzeitdaten.
- SFTP startet in `/site` und akzeptiert hinterlegte öffentliche Ed25519-Schlüssel. Host und
  Port kommen aus der Panel-Konfiguration. Shell, SSH-Weiterleitungen und Passwortanmeldung
  sind gesperrt. Ein entfernter Schlüssel kann keine neue Sitzung beginnen. Beim Löschen der
  Webseite entfernt der Helfer die Zugangsschlüssel und stoppt den FPM-Dienst. Die Dateien bleiben
  für eine spätere manuelle Sicherung oder Bereinigung erhalten.

## Programmcode auf mehreren Instanzen aktualisieren

`./rollout.sh build` erzeugt standardmäßig `/tmp/sernuvio-update.run`. Composer erstellt den
Autoloader auf dem Build-Rechner. Das Paket enthält den gesamten verwalteten Programmcode
einschließlich Assets und Installationshelfern. `deploy/release-paths.sh` legt fest, welche
Dateien zum Release gehören. Das Paket enthält insbesondere keinen Inhalt aus `storage/`,
keine `config/app.php`, keine lokalen Konfigurationsdateien und keinen Git-Verlauf.

Für NeoServer das Paket per SFTP auf die Zielserver nach `/root/sernuvio-update.run` laden.
Das Skript **Sernuvio · Vollständiger Rollout** ist in NeoServer für die ZAP-Gruppe vorgesehen.
Es lässt auf jeder Instanz die Vorprüfung laufen und startet das Paket nur, wenn sie erfolgreich ist.
Für Rechner mit bereits funktionierendem OpenSSH-Zugang gibt es alternativ
`./rollout.sh deploy [--dry-run] root@SERVER [root@WEITERER-SERVER …]`. Der Befehl prüft
hinterlegte Hostschlüssel und verarbeitet die angegebenen Server nacheinander.

Auf dem Zielserver ermittelt das Paket Installation und Panel-Benutzer über
`/etc/sernuvio/installed`. Ein `current`-Symlink wird aufgelöst und bleibt bestehen. Das Paket
prüft Prüfsumme, PHP-Syntax, aktiven PHP-FPM-Dienst und Panel-Antwort. Die Standardprüfadresse
ist `https://127.0.0.1:8443/login`. Dazu nimmt das Paket ein optionales `--health-url=URL` an.
Bei ausstehenden Panel-Datenbankmigrationen bricht es vor dem Austausch ab. Die Migration
gehört dann in einen eigenen Schritt mit Datenbanksicherung. Ein Rückrollen des Programmcodes
darf keine Live-Datenbank auf einen früheren Stand zurücksetzen.

Bei einem manuellen Austausch muss das Schema ebenfalls vor dem ersten Login aktuell sein.
Ab `020_cluster_hosting.sql` lädt die Sitzung die Hosting-Zuordnung des Benutzers aus `users`.
Fehlt diese Spalte, kann der Login die Sitzung anlegen, doch der folgende Seitenaufruf endet
mit HTTP 500. `php bin/migrate.php --status` zeigt ausstehende Migrationen lesend an. Migrationen
werden nach der Sicherung mit `php bin/migrate.php` unter dem Panel-Benutzer angewendet.

Der Austausch wirkt dateiweise. Das Paket sichert die bisher vorhandenen Dateien unter
`/var/lib/sernuvio-rollouts/<kennung>/before.*`, lädt PHP-FPM neu und prüft das Panel erneut.
Schlägt der Austausch oder die anschließende Prüfung fehl, stellt es die betroffenen
Programmdateien aus dieser Sicherung wieder her. Die Dateiliste des letzten erfolgreichen
Rollouts dient dazu, beim nächsten Update entfernte Programmdateien ebenfalls aus der
Installation zu entfernen. Beim ersten Rollout bleiben unbekannte Dateien erhalten.
Installierte Helfer unter `/usr/local/sbin` und ein vorhandener Certbot-Hook werden mit
aktualisiert. Systemkonfiguration, Datenbankdateien, Zertifikate, Zugangsdaten, Website-Verzeichnisse
und Cluster-Konfiguration liegen außerhalb der Austauschliste.

## Wo das Projekt liegt

Der Code gehört in einen eigenen Ordner, üblicherweise `/opt/sernuvio`. `install.sh` weist
`/root`, `/var/www`, `/`, `/usr`, `/etc`, `/var`, `/opt` und `/tmp` ausdrücklich ab:

- unter `/root` kann der Webserver den Code nicht lesen — nichts läuft;
- in `/var/www` läge `hosting.vhost_root` (`/var/www/vhosts`) **innerhalb** des Projekts, die
  Oberfläche stünde neben `/var/www/html`, und ein verrutschter vHost liefert den Quellcode aus.

Statt nur zu meckern, verschiebt der Installer das Projekt auf Wunsch selbst (`--move-to=`, oder
nach Rückfrage) und startet sich von der neuen Stelle neu. Verschoben werden genau die Teile aus
`PROJEKT_TEILE` — `.git` eingeschlossen, damit ein Checkout nicht verwaist. Was im alten Ordner
liegt und nicht dazugehört (etwa `/var/www/html`), bleibt liegen und wird benannt. Ein Ziel, das
nicht leer ist oder schon eine Installation enthält, wird abgelehnt.

Nach einem Verschieben zieht der Installer den Eintrag des Planers auf den neuen Pfad um; sonst
zeigte er weiter auf einen Ordner, den es nicht mehr gibt, und lief still ins Leere.

Der Cluster-Hauptserver verwendet seit dem 23. November 2026 `/opt/sernuvio`.
Beim Umzug wurden die vorhandene Installation und `storage/` auf demselben Dateisystem
verschoben. Die root-eigene Installationsmarke, Apache-vHosts, der Panel-FPM-Pool, die
Pfadkonfiguration der Helfer und die Crontab des Panel-Benutzers verweisen direkt auf
`/opt/sernuvio`. Die Dateiliste des Rollouts wurde für den neuen Pfad übernommen.
Der alte Pfad `/var/www/manage.brueser.eu/current` dient als Verweis für bestehende absolute
Pfade, etwa in gespeicherten Einträgen. Die gesicherte Panel-Datenbank und die ursprüngliche
Dienstkonfiguration liegen root-geschützt unter `/root/sernuvio-relocation.*`.

Die APT-Paketprüfung wertet die Paketkandidaten auch bei einer deutschsprachigen
Serverinstallation zuverlässig aus. Bei der Dienstsuche gilt ein fehlender optionaler
Dienst wie `crond.service` auf Debian als normal, damit der Installer nach der
Paketinstallation mit der Panel-Einrichtung fortfährt.

Der Sync-Assistent setzt eine funktionierende private Verbindung voraus, etwa
WireGuard. `deploy/sernuvio-sync` liest das Panel-Konto aus `Oberflaeche` in
`/etc/sernuvio/installed`. Alte Installationen fallen auf `Webserver` zurück.
Der Sync-Schlüssel und der lokale Empfangs-Socket sind damit für den tatsächlichen
Panel-Benutzer erreichbar, auch wenn Webseiten unter einem anderen Konto laufen.

### Cluster-Anmeldung

Der Cluster-Admin ist ein normales Administratorkonto mit der zusätzlichen Rolle
`cluster_admin` am zentralen HTTPS-Anmeldepanel. Dort lässt sich die Rolle unter **Benutzer**
auswählen. Auf den Zielpanels startet **Mit Cluster-Konto anmelden** die Anmeldung. Jedes Ziel
wird ausdrücklich für das zentrale Anmeldepanel eingerichtet.

1. Am Anmeldepanel als root `php bin/cluster-login.php init https://QUELLE:8443 https://ZIEL:8443` aufrufen.
   Weitere Zieladressen können als Argumente folgen. Der Befehl zeigt den öffentlichen Schlüssel.
2. Je Zielpanel als root `php bin/cluster-login.php trust https://ZIEL:8443 https://QUELLE:8443 PUBLIC_KEY`
   mit dem überprüften öffentlichen Schlüssel aufrufen. Für ein neues Ziel ergänzt
   `php bin/cluster-login.php allow https://ZIEL:8443` am Anmeldepanel die Liste.
3. Auf der Quelle unter **Benutzer** einen **Cluster-Admin** anlegen. Bestehende Konten lassen
   sich auf der Quelle auch mit `php bin/set-role.php <email> cluster_admin` umstellen.

Verwendet werden HTTPS-Adressen, unter denen der Browser die Panels erreicht. Die Datei
`/etc/sernuvio/cluster-login.json` gehört root und ist nur für das jeweilige Panel lesbar.
Der private Ed25519-Schlüssel und die Passwörter bleiben auf der Quelle. Die signierte Bestätigung
ist 60 Sekunden gültig. Sie bindet Zieladresse und einmalige Anmeldeanfrage an die Sitzung im
Browser. Die Formulare für Start und Bestätigung bleiben auf ihrem jeweiligen Panel. Die Antwort
navigiert anschließend per Browser zum eingerichteten HTTPS-Panel. Die Bestätigung reist im
URL-Fragment und wird auf dem Ziel aus der Adresszeile entfernt und per Formular übermittelt.
Sitzungen auf einem Ziel laufen nach 15 Minuten ab. Eine Sperre, Rollenänderung
oder Passwortänderung an der Quelle greift bei neuen Anmeldungen sofort. Bereits ausgestellte
Zielsitzungen enden spätestens nach Ablauf der 15 Minuten. Seit der zentralen Hosting-Verwaltung
läuft die Anmeldung im Browser ausschließlich am Hauptpanel. Die Zielserver bleiben über ihre
Kommandozeile administrierbar.

### Sync-Ziele einer Webseite

Administratoren öffnen auf der Detailseite den Reiter **Synchronisierung**. Das Formular
aus `templates/websites/sync.php` zeigt die am Quellserver eingerichteten Ziele und den Status
der letzten Übertragung. Mehrere Ziele lassen sich gleichzeitig speichern. Ein bearbeitbarer
Spiegel zeigt im selben Reiter seine Rücksync-Einstellung. Die POST-Routen leiten wieder in diesen
Reiter weiter. Die Ausgabe für HA-Platzierung bleibt bei eingerichtetem HA-Verbund
unter **Einstellungen**. Die gewählte Ansicht wird beim direkten Aufruf über `?tab=sync`
oder `?tab=settings` bereits serverseitig aktiviert.

Der Sync-Arbeiter legt das Archiv über `BackupManager::create()` in seinem temporären
Arbeitsordner ab und überträgt genau diese Datei. Reguläre Sicherungen liegen weiterhin
unter `storage/backups/<website-id>/`. Bei einem `current`-Verweis auf ein Release enthält
das Sync-Archiv das aktive Release und den vorhandenen `shared`-Ordner. Registrierte
MySQL-Datenbanken werden mitgesichert. Empfang und Rücksync verwenden dasselbe Archivformat.

### Verbund: Lastverteilung und Übernahme

Mehrere Server laufen als Verbund über ein privates Netz, üblicherweise WireGuard. Die
Betriebsanleitung dafür steht in `deploy/cluster.md`; hier nur, welcher Teil des Codes was tut.

`ClusterSetup` hält die Beschreibung des Verbunds als JSON an einem festen Pfad: je Server die
Felder aus `SERVER_FIELDS`, dazu die Infrastruktur aus `INFRASTRUCTURE_FIELDS`, beides geprüft,
bevor es gespeichert wird. `ClusterSetupPreflight` sieht nach, was auf der Maschine fehlt, und
richtet es ein. `ClusterServers` liefert die Kennungen und Anzeigenamen aus
`cluster.servers`; eine Kennung muss `[a-z][a-z0-9-]{0,62}` sein.

`ClusterPlan` leitet aus dieser Beschreibung ab, welche Webseite auf welchem Server läuft
(`websites()`), welche Routen daraus folgen (`routes()`) und welche vHosts ein bestimmter Server
braucht (`vhosts()`). `HaproxyConfig` erzeugt daraus die Konfiguration des Verteilers, der vor
den Servern steht. Alles drei lässt sich auf der Kommandozeile ansehen:
`php bin/cluster.php --routes | --haproxy | --vhosts=<server>`.

**Die Übernahme des Panels gehört nicht Sernuvio.** Pacemaker entscheidet, wer übernimmt, und
sorgt für das Abschalten des anderen Knotens; Sernuvio sieht ausschließlich nach, ob das
Panel-Volume hier eingehängt ist (`ClusterRuntime::canRunPanel()`,
`ClusterRuntime::requirePanelVolume()`, `writableMount()`). Diese Grenze ist Absicht: eine
zweite, eigene Übernahmelogik im Panel wäre genau die Sorte Wettlauf, die ein HA-Verbund
verhindern soll. `ClusterRuntime::HEALTH_PATH` liefert dem Verteiler den Gesundheitszustand.

Drei systemd-Einheiten gehören dazu: `sernuvio-sync-bridge.socket` öffnet einen lokalen Socket
(`/run/sernuvio-sync-bridge.sock`, 0600, dem Webserver-Benutzer gehörend, höchstens acht
Verbindungen), über den ein Spiegel an die Archive kommt, ohne Leserechte im ganzen
Projekt zu brauchen; `sernuvio-sync-bridge@.service` bedient eine einzelne Verbindung;
`sernuvio-sync-catalog.service` samt `.timer` hält die Liste der Spiegel aktuell.

### Ein-Klick-Installation für Webseiten

**Webseiten → Webseite anlegen** bietet eine leere Webseite als Vorgabe sowie WordPress und
Drupal. Der CMS-Dialog erfasst das Administratorkonto für die neue Webseite. Bei leeren Webseiten
schreibt `Hosting::ensureDocumentRoot()` die übersetzte, responsive Startseite aus
`templates/websites/placeholder.php` in ein leeres Verzeichnis. Legt der Helfer das Verzeichnis
erst beim Anwenden des vHosts an, erzeugt er seine eigene Startseite im gleichen Stil.
Bei einer lokalen leeren Webseite im Standard-Dokumentenverzeichnis schreibt und aktiviert
`WebsiteController::store()` sofort den eigenen HTTP-vHost, sofern ein Apply-Befehl konfiguriert ist.
Die Domain wird zuvor gegen bekannte und erkannte vHosts geprüft. Der Helfer weist gleichnamige
fremde Dateien und Verknüpfungen im Zielverzeichnis ab. Bei einem Fehler bleibt die Webseite im
Panel gespeichert und die Webserver-Konfiguration lässt sich dort erneut anwenden.
`WebsiteDiscovery::apache()` protokolliert nicht lesbare Konfigurationsdateien über `error_log()`
und setzt die Prüfung fort. `STDERR` ist unter PHP-FPM nicht verfügbar und führte hier zu HTTP 500.
Die Vorlagen erzeugen die HTTPS-Umleitung erst mit aktiviertem SSL. Der ACME-Prüfpfad bleibt
über HTTP erreichbar. Abweichende Dokumentenverzeichnisse können weiterhin manuell verwaltet werden.

`CmsCatalog` fragt beim Installieren die offiziellen Release-Daten ab. WordPress verwendet die
Version-Check-API und die Prüfsummen für alle Paketdateien. Drupal verwendet die veröffentlichte
Release-Historie, aktive stabile Releases mit Sicherheitsabdeckung und die Archivprüfsumme.
Dateien werden in einem Zwischenverzeichnis entpackt. Archivpfade werden geprüft, und Einträge
werden ausschließlich als reguläre Dateien oder Verzeichnisse angelegt. Die Liste der angebotenen
CMS ist fest, die Versionsnummern kommen von den jeweiligen Projekten.

`bin/cms-install.php` bearbeitet Aufträge im Hintergrund, sofort nach dem Anlegen und zusätzlich
aus `bin/scheduler.php`. Die Aufträge liegen je Server in `storage/cms-install/` (0700). Das
verschlüsselte CMS-Passwort wird beim Start aus dem Auftrag entfernt. Die CMS-Initialisierung läuft
im PHP-FPM-Pool der Webseite über dessen lokalen Unix-Socket. Danach wendet Sernuvio den vHost an,
registriert die eigens erstellte MySQL-Datenbank und veröffentlicht das fertig eingerichtete
Verzeichnis per Umbenennen. Vorhandene Webseiten-Dateien werden dabei nicht ersetzt. Bei einem
Fehler vor der Veröffentlichung räumt der Arbeiter seine neue Datenbank und Arbeitsdateien auf.
Nach einem Prozessabbruch zeigt das Panel den Status „unterbrochen“ und bewahrt mögliche Daten zur
Prüfung auf. nginx blendet bei Drupal die internen Verzeichnisse, Konfigurationsdateien und
ausführbares PHP im Upload-Verzeichnis aus. Apache nutzt die mit Drupal gelieferte `.htaccess`.

Für Selbstbedienung bietet der Dialog auch WordPress an. Die Installation verwendet den
Hosting-Server des Kunden und für isolierte Webseiten deren eigenen PHP-FPM-Pool.
Migration `021_hosted_cms.sql` reserviert bei der Webseitenanlage einen Datenbankplatz im
Kundenpaket. Bei entferntem Hosting übermittelt der Planer den Auftrag signiert an den Knoten
und liest dessen Status zurück. Der Knoten verwendet seine lokale MySQL-/MariaDB-Verbindung.
Für einen erneuten Versuch werden die CMS-Zugangsdaten eingegeben. Bis zum Abschluss bleiben
die WordPress-Dateien außerhalb des öffentlichen Dokumentenverzeichnisses. Dateien einer
vorbereiteten leeren Webseite werden durch die CMS-Veröffentlichung nicht überschrieben.

Voraussetzungen sind ein eingerichtetes MySQL- oder MariaDB-Verwaltungskonto, `php-curl`, PHP-ZIP
und PHP-XML für das Panel, ein erreichbarer PHP-FPM-Pool für die Webseite und der installierte
Webserver-Helfer. `install.sh` installiert ZIP und XML mit den PHP-Paketen und aktualisiert den
Helfer. DNS und TLS für die neue Domain bleiben Teil der normalen Webseiten-Einrichtung.

## Bestandswebseiten

`install.sh` liest bei Apache die aktiven VirtualHost-Positionen über `apache2ctl -S`
beziehungsweise `apachectl -S` und bei nginx die aktive Konfiguration über `nginx -T`. Es
übergibt die Ausgabe an `bin/import-websites.php`, das unter dem Webserver-Benutzer läuft.
`WebsiteDiscovery` normalisiert Domains, erkennt feste Dokumentenverzeichnisse und fasst
HTTP- und HTTPS-Blöcke zusammen. Die Anwendung selbst und registrierte Domains werden
übersprungen. Der Import speichert ausschließlich Datensätze mit `vhost_managed = 0`.
Interaktiv gibt es eine Vorschau und eine Rückfrage. Bei `--yes` wird direkt importiert,
`--no-import-websites` überspringt den Schritt. Das PHP-Skript bietet separat `--dry-run`
und `--apply`.

### In der Oberfläche

Dieselbe Erkennung gibt es unter **Webseiten → Bestehende suchen** (`/websites/discover`, nur für
Administratoren). Die Seite fragt den Webserver bei jedem Aufruf neu, zieht ab, was Sernuvio
schon kennt — als Domain **oder** als weiteren Hostnamen einer anderen Webseite —, und zeigt den
Rest zum Ankreuzen. Je Zeile ein Schalter: *von Sernuvio verwalten*.

| Schalter | `vhost_managed` | Folge |
|---|---|---|
| aus | 0 | Die vorhandene Webserver-Konfiguration bleibt unangetastet. Sernuvio verwaltet Dateien, Datenbanken, Aufgaben, Sicherungen. |
| an | 1 | Sernuvio erzeugt den Server-Block neu — **wirksam erst beim Anwenden** im Reiter Webserver, und dann ersetzt er die bisherige Datei samt eigener Feinheiten. |

Beim Übernehmen wird dem Formular **nicht geglaubt**: der Controller fragt den Webserver erneut
und übernimmt nur, was dort auch wirklich steht. Sonst ließe sich über ein nachgebautes Formular
eine Webseite mit beliebigem Dokumentenverzeichnis anlegen — und damit der Dateimanager auf
jeden Ordner des Servers richten.

### Der vierte Helfer

`apachectl -S` und `nginx -T` lesen die gesamte Konfiguration samt eingebundener Dateien; als
Webserver-Benutzer ist sie unvollständig lesbar — das Ergebnis sähe aber vollständig aus. Deshalb
holt `deploy/sernuvio-discover` den Abzug, wie die anderen drei Helfer: als root, über eine enge
sudo-Regel, **ohne Argumente**, mit der Vorgabe aus `/etc/sernuvio/discover.conf`.

Er ändert nichts, er liest. Zusätzlich ist er auf das eingeengt, wofür er da ist: als Programm
sind nur `apachectl`, `apache2ctl`, `httpd`, `apache2` und `nginx` erlaubt, als Argumente nur
`-S`, `-T`, `-t`, `-q`, `-D DUMP_VHOSTS`. Die Konfiguration gehört zwar root — aber ein Vertipper
darin soll nicht dazu führen, dass der Helfer als root beliebige Dateien ausgibt und die
Anwendung sie anzeigt.

### Eine Falle beim Zusammenfassen

HTTP- und HTTPS-Block derselben Domain werden zu einer Webseite verschmolzen, wobei der
HTTPS-Block das Dokumentenverzeichnis bestimmt. Die PHP-Version darf er aber nur überschreiben,
wenn er selbst eine nennt: ein reiner SSL-Block enthält die PHP-Behandlung oft gar nicht, und je
nach Reihenfolge im Abzug löschte er sonst die Version aus dem HTTP-Block.


## Konten und Anmeldung

**Passwörter** lassen sich in der Oberfläche ändern: jeder sein eigenes unter *Mein Konto* (mit
Eingabe des alten), Administratoren das jedes Kontos auf dessen Benutzerseite. Bis dahin ging das
nur über die Kommandozeile — wer sein Passwort vergaß, brauchte einen Zugang zum Server.

Die Regeln sind bewusst knapp: Mindestlänge aus `auth.min_password_length` (Vorgabe 10), nicht
gleich der eigenen E-Mail, zweimal gleich eingegeben. Keine erzwungenen Sonderzeichen — Länge
trägt mehr und führt seltener zu Zetteln am Monitor.

`UserRepository::find()` liefert **ohne** Passwort-Hash (`PUBLIC_COLUMNS`); zum Prüfen eines
Passworts gibt es `findWithHash()`. Dass der Hash nicht überall mitreist, ist Absicht — also beim
Prüfen bewusst nachladen.

Die Anmeldung am Hauptpanel sucht zuerst nach der exakten E-Mail-Adresse und danach unabhängig
von Groß- und Kleinschreibung. Bei mehreren historischen Varianten bleibt nur die exakte
Schreibweise gültig. Beim Anlegen verhindert das Repository weitere Varianten derselben Adresse
in derselben SQL-Anweisung, auch bei Anlage über die Kommandozeile. Konten und Sitzungen bleiben
auf dem Hauptserver. `hosting_server_id` bestimmt nur den Ablageort neuer Webseiten.

**Rate-Limit** (`Core\LoginGuard`): gezählt werden nur Fehlversuche, in `login_attempts`, getrennt
nach Absenderadresse **und** nach eingegebenem Konto. Beides ist nötig:

- Ohne Zählung je Konto ließe sich aus einem Botnetz heraus ein einzelnes Konto bearbeiten, ohne je
  ein IP-Limit zu reißen.
- Ohne Zählung je Adresse ließe sich von einer Stelle aus eine ganze Kontoliste mit je wenigen
  Versuchen durchgehen.

Gezählt wird auch für E-Mails, die es gar nicht gibt: sonst wäre die Sperre je Konto durch Raten zu
umgehen. Die Sperre läuft von selbst ab (`auth.window_minutes`), eine erfolgreiche Anmeldung löscht
die Zähler. Fehlt die Tabelle, wird **nicht** gesperrt — lieber ungeschützt als ausgesperrt.

`auth.trust_forwarded_for` ist aus. Erst einschalten, wenn wirklich ein Proxy davor steht, der den
Kopf setzt: sonst denkt sich jeder eine Adresse aus und hebelt die Sperre je Adresse aus.

**Sitzungen und Passwortwechsel.** Jedes Konto hat einen Zählstand (`users.session_version`),
jede Sitzung merkt sich den Stand, mit dem sie angemeldet wurde. `UserRepository::updatePassword()`
erhöht ihn in derselben Anweisung, in der der neue Hash gespeichert wird — damit gibt es keinen
Weg, ein Passwort zu ändern und die alten Sitzungen zu vergessen. `Auth::user()` vergleicht beides
und verwirft die Sitzung bei Abweichung.

Wer sein **eigenes** Passwort ändert, bleibt angemeldet: `Auth::refreshSessionVersion()` übernimmt
den neuen Stand in die eigene Sitzung, alle anderen Sitzungen desselben Kontos sind damit hinfällig.
Setzt ein Administrator das Passwort eines übernommenen Kontos zurück, endet damit auch der
Zugriff, der ihn dazu gebracht hat — vorher lief die Sitzung des Angreifers weiter, und zwar genau
nach dem Griff, mit dem man so etwas beendet.

Sitzungen aus der Zeit vor dieser Prüfung kennen den Stand nicht und werden einmalig abgemeldet.

**HTTPS für die Oberfläche** richtet `install.sh` von selbst ein: ein selbst ausgestelltes
Zertifikat unter `/etc/sernuvio/panel/`, der vHost lauscht auf 8443 mit TLS. Bei nginx fängt
`error_page 497` den Fall ab, dass jemand `http://` auf dem TLS-Port aufruft. Mit `--panel-http`
bleibt es bei Klartext — sinnvoll nur hinter einem Proxy, der die Verschlüsselung übernimmt.

## Webserver-Konfiguration

Der Ablauf ist bewusst zweistufig, damit die Anwendung selbst nie erhöhte Rechte braucht:

1. Sernuvio erzeugt den vHost aus `resources/vhost/<webserver>.php` und legt ihn unter
   `storage/vhosts/<domain>.conf` ab. Das passiert als Webserver-Benutzer.
2. Beim Anwenden ruft Sernuvio `sudo -n /usr/local/sbin/sernuvio-apply` auf. Der Helfer läuft
   als root, übernimmt die abgelegten Dateien, testet die Konfiguration und lädt den Dienst neu.

Regeln, die dabei nicht verhandelbar sind:

- Der Helfer nimmt **keine Argumente** entgegen. Alles, was er wissen muss, steht in
  `/etc/sernuvio/apply.conf`, einer Datei, die root gehört. In der sudo-Regel steht hinter jedem
  Befehl ein `""`: nur der Aufruf ohne Argumente ist erlaubt. Ohne diese Angabe ließe sudo
  beliebige Argumente durch.
- Der Helfer prüft beim Start, dass er selbst und seine Konfiguration root gehören und nicht für
  Gruppe oder alle beschreibbar sind. Sonst bricht er ab.
- Er übernimmt nur Dateien, deren Name auf `[a-z0-9.-]+\.conf` passt, die keine Symlinks sind und
  die mit `# sernuvio:managed` beginnen. Fremde Dateien im Zielverzeichnis bleiben unangetastet.
- **Er prüft den Inhalt**, Zeile für Zeile, gegen die Zeilen, die die Vorlagen wirklich erzeugen
  (`nginxTemplates()` und `apacheTemplates()` im Helfer, mit Platzhaltern für Pfade, Hostnamen und
  den Text im Anmeldefenster). Name und Marker allein genügten nicht: eine Webserver-Konfiguration
  nennt Dateien, in die der Dienst als root schreibt, und bei Apache Programme, die er als root
  startet. Wer in den Ablageordner schreiben darf, bestimmte damit vorher, was root installiert.
  - Protokollpfade müssen auf `.log` enden und unterhalb von `log_bases` liegen, zusätzlich gilt
    der Ordner über dem Dokumentenverzeichnis derselben Datei — eine abweichende
    `hosting.vhost_root` soll nicht dazu führen, dass keine Webseite mehr aktiv wird.
  - FPM-Sockets müssen unterhalb von `socket_bases` liegen (Vorgabe `/run` und `/var/run`).
  - Auf oberster Ebene steht nur `server { … }` beziehungsweise `<VirtualHost>`; jede Anweisung
    gehört hinein.
  - **Eine abgelehnte Datei nimmt die Webseite nicht vom Netz.** Ihre bereits aktive Konfiguration
    gilt nicht als verwaist und bleibt stehen; der Helfer endet mit einem Fehler und nennt Datei,
    Zeile und Grund. Andernfalls hätte eine zu strenge Prüfung Webseiten abgeschaltet.
  - Wird eine Vorlage erweitert, gehört die neue Zeile in die Liste im Helfer. Ohne das wird sie
    abgelehnt — das ist die gewollte Richtung.
- Fehlt eine Zertifikatsdatei, bricht er ab, **bevor** er etwas anfasst. Sonst würde eine einzelne
  kaputte Webseite das Anwenden aller anderen blockieren.
- Er legt fehlende Dokumentenverzeichnisse an, aber **ausschließlich** unterhalb von
  `document_root_base`. Ohne diese Schranke könnte über eine veränderte Konfigurationsdatei jedes
  beliebige Verzeichnis entstehen und dem Webserver-Benutzer übereignet werden. Übereignet werden
  zudem nur die neu angelegten Ebenen; bestehende Verzeichnisse bleiben unangetastet.
- Schlägt der Test des Webservers fehl, rollt er auf den vorherigen Stand zurück und lädt nicht neu.
- Der Anwendungscode darf dem Webserver-Benutzer **nicht** gehören. Sonst könnte ein übernommenes
  Admin-Konto `config/app.php` ändern und über den Helfer root erreichen.

Alles, was in eine Vorlage eingesetzt wird, muss vorher durch `Hosting::isValidHostname()` oder
`Hosting::isValidPath()` gelaufen sein. Diese Prüfungen sind die einzige Trennung zwischen
Benutzereingabe und einer Datei, die der Webserver als root liest.

### Auffang-Server für Port 443

**Fehler, gemeldet am 28.11.2026:** Eine neu verknüpfte Domain ohne eigenes Zertifikat zeigte unter
`https://` Zertifikat und Inhalt einer **anderen** gehosteten Webseite. Ursache: Gibt es für einen Namen
keinen Server-Block auf 443, nimmt nginx den mit `default_server` oder sonst den ersten, Apache den ersten
`<VirtualHost *:443>`. Sernuvio richtete keinen eigenen Standard-Server ein. Auf Port 80 kann eine
Domain ohne aktiven eigenen vHost ebenfalls im Standard-vHost landen und dessen HTTPS-Umleitung
erben. Bei neuen leeren Webseiten im Standardpfad wendet die Anlage deshalb direkt den HTTP-vHost an.

`deploy/default-vhost.sh` (von `install.sh` geladen, `dv_einrichten`) legt einen Auffang-Server an:
- nginx: `/etc/nginx/conf.d/00-sernuvio-default.conf`, `listen 443 ssl default_server` (IPv6 nur mit
  `/proc/net/if_inet6`), ab nginx 1.19.4 `ssl_reject_handshake on` — der Browser meldet einen
  Verbindungsfehler, es wird gar kein Zertifikat gezeigt. Ältere nginx: snakeoil und `return 444`.
  Ist schon ein anderer Server `default_server` auf 443 (auskommentierte Zeilen zählen nicht), bleibt alles
  unverändert, weil nginx zwei davon ablehnt.
- Apache: `sites-enabled/000-sernuvio-default.conf` (bzw. `/etc/httpd/conf.d/`), „000-" sortiert vor jeder
  Domain und ist damit der erste VirtualHost auf 443; snakeoil, `Require all denied`, 403 mit kurzem Text.
  Nur mit geladenem mod_ssl.
- Die Datei trägt **nicht** die Marke `# sernuvio:managed`, sonst entfernte `sernuvio-apply` sie als verwaist.
- `nginx -t` bzw. `apachectl configtest` vor dem Neuladen; scheitert das, wird der vorige Stand zurückgelegt.
- Geprüft in Ubuntu 24.04: ohne Auffang lieferte `https://b.test` den Inhalt von a.test (Zertifikat CN a.test),
  mit Auffang TLS-Fehler (nginx) bzw. 403 mit snakeoil (Apache); a.test über HTTPS und b.test über HTTP
  unverändert; zweiter Lauf, fremder `default_server` und die snakeoil-Variante ebenfalls.

## PHP-Verwaltung

Gleiches Muster wie bei den vHosts, nur mit einem zweiten Helfer:

1. Sernuvio erkennt lesend, welche Versionen und Erweiterungen da sind (`PhpManager`), und legt
   bei einer Anfrage eine Auftragsdatei unter `storage/php-jobs/<id>.json` ab.
2. `sudo -n /usr/local/sbin/sernuvio-php` wird abgekoppelt gestartet, arbeitet die Aufträge ab
   und schreibt Protokoll und Status daneben. Die Oberfläche lädt sich nach, solange etwas läuft.

Die entscheidende Regel: **Ein Auftrag enthält nur Auswahlwerte, keine Paketnamen.** Version und
Erweiterung sind Schlüssel, aus denen der Helfer die Paketnamen über seine fest eingebauten
Profile zusammensetzt, und er prüft beide gegen die Positivliste in `/etc/sernuvio/php.conf`.
Diese Liste ist die maßgebliche; die in `config/app.php` steuert nur, was die Oberfläche anbietet.
Ein untergeschobenes Feld wie `packages` wird schlicht ignoriert.

Weiter gilt: nur ein Lauf gleichzeitig (Sperrdatei), hängende Aufträge gelten nach 15 Minuten als
fehlgeschlagen, und ein fehlgeschlagener Neustart von PHP-FPM lässt den Auftrag nicht scheitern.

Deinstallieren ist bewusst nicht vorgesehen und bleibt der Kommandozeile vorbehalten.

### Welche Versionen angeboten werden

Keine Handliste. `php.versions` in `config/app.php` ist leer, und dann entscheidet **die
Paketquelle dieses Servers**: `PhpManager::availableVersions()` liest den Paketindex
(`apt-cache search` beziehungsweise `dnf repoquery`, Muster im Profil unter `resources/php/`).
Gefragt wird nach dem FPM-Paket — eine Version ohne FPM nützt einem Hosting-Panel nichts, und so
fällt alles weg, was nur Erweiterung oder Hilfspaket ist.

Die Abfrage braucht **kein root und kein Internet**: sie liest den Index, den apt ohnehin
vorhält. Findet sie nichts, bleibt es bei den installierten Versionen — eine leere Auswahl wäre
die schlechtere Antwort als eine knappe.

**Gefragt wird nur, wer darum bittet.** `apt-cache` braucht gut eine Sekunde, und die soll
niemand beim Öffnen einer Seite absitzen. `availableVersions()` liest deshalb nur den
Zwischenspeicher (`storage/php-versions.json`, sechs Stunden) und nimmt, wenn der leer oder
abgelaufen ist, die installierten Versionen. Nur mit `availableVersions(true)` darf sie bei
leerem Zwischenspeicher nachfragen — das tut der Planer. `refreshVersions()` fragt immer und
gehört dem Knopf „Aktualisieren" auf der PHP-Seite, der zusätzlich `forgetCache()` aufruft.
Ohne diese Trennung kostete jeder Aufruf von `/settings/php` und jede Webseiten-Seite eine
Sekunde.

`php.min_version` hält alte Zweige draußen, die eine fremde Quelle noch führt. Steht in
`php.versions` doch eine Liste, gilt ausschließlich sie.

**Der Helfer zieht mit:** `allowed_versions = auto` in `/etc/sernuvio/php.conf` lässt ihn
dieselbe Frage selbst stellen, statt eine Liste zu führen. `install.sh` stellt eine bestehende
Konfiguration darauf um, aber nur wenn sie erkennbar die unveränderte Vorgabe früherer Fassungen
trägt (`php_conf_auto_nachziehen`, Sicherung `.vor-auto`); eine selbst gepflegte Liste bleibt
stehen und es gibt nur einen Hinweis. Sonst böte die Oberfläche eine
Version an, die der Helfer anschließend ablehnt. Die Schranke verschwindet dabei nicht, sie
verschiebt sich von „welche Version" zu „welches Paket aus welcher Quelle" — und das war ohnehin
der tragende Teil, denn die Paketnamen entstehen aus dem fest eingebauten Profil.

### Nachinstallieren ohne Zutun

Mit `php.auto_install` legt der Planer selbst einen Auftrag an, sobald eine angebotene Version
auf dem Server fehlt. **Höchstens eine je Durchlauf:** ein apt-Lauf dauert Minuten, und drei
gleichzeitig wären ein Kampf um dieselbe Paketsperre. Installiert wird FPM und CLI, keine
Erweiterungen — welche eine Webseite braucht, weiß nur sie selbst.

Ein noch offener Auftrag verhindert einen zweiten für dieselbe Version. Ein *fertiger* zählt
dabei mit: hat er die Version trotzdem nicht eingespielt, stimmt etwas anderes nicht, und dann
soll der Planer nicht minütlich einen neuen apt-Lauf starten.

### Pflegestand der Zweige

`PhpReleases` liest einmal am Tag die Veröffentlichungsliste von php.net und leitet daraus ab, ob
ein Zweig aktiv gepflegt wird, nur noch Sicherheitsfixes bekommt oder gar nichts mehr. Gerechnet
wird nach dem veröffentlichten Ablauf von PHP: zwei Jahre aktiv, danach zwei Jahre Sicherheit,
jeweils bis Jahresende, gemessen am Erscheinen des Zweigs.

Das Feld `tags` aus der Liste taugt dafür **nicht** — es beschreibt die letzte Veröffentlichung,
nicht den Zweig. 8.4 trägt dort `security`, obwohl der Zweig in aktiver Pflege ist.

Der Abruf gehört in den Planer, nicht in den Seitenaufruf: ohne Internetzugang bleibt einfach der
alte Stand stehen, und niemand wartet beim Öffnen der Seite auf php.net. Die Angabe ist eine
**Beschriftung, keine Schranke**. Wer eine Altanwendung betreibt, braucht auch einen Zweig, den
niemand mehr pflegt.

## Pakete des Servers aktualisieren

### Warum es stumm scheiterte

Der Arbeiter wird mit `popen(... &)` im Hintergrund gestartet. Seine Ausgabe ging nach
`/dev/null`. Sagte `sudo` nein — weil der Helfer fehlte oder die Regel —, verschwand die Meldung
spurlos: der Auftrag blieb liegen, und `jobStatus()` meldete ihn nach einer Viertelstunde als
**fehlgeschlagen, ohne Protokoll**. Wer das sah, suchte den Fehler bei apt. Er lag daran, dass
`/usr/local/sbin/sernuvio-update` gar nicht installiert war.

Das ist der häufigste Fall bei einem Update per FTP: die Anwendung wird ausgetauscht, aber Helfer
und sudo-Regel kommen aus `install.sh` und bleiben alt oder fehlen.

Zwei Dinge sind deshalb jetzt anders:

- `UpdateManager::readiness()` prüft **vorher** und ohne Nebenwirkung: Befehl eingetragen, Helfer
  vorhanden, gehört root, ausführbar, und `sudo -n -l` lässt ihn zu. `createJob()` bricht damit ab,
  statt einen Auftrag anzulegen, den niemand aufgreift; die Seite zeigt denselben Grund als Banner.
- `startWorker()` hängt die Startausgabe an `<auftrag>.log` an, statt sie wegzuwerfen. Läuft der
  Helfer wirklich los, schreibt er dieselbe Datei neu — verloren geht also nur, was niemand braucht.

Die dritte Falle sitzt zwischen den beiden Seiten: **`jobs_dir` muss in `config/app.php` und in
`/etc/sernuvio/update.conf` dasselbe Verzeichnis meinen.** Tut es das nicht, legt die Oberfläche
Aufträge ab, die der Helfer nie findet, und meldet `jobs_dir fehlt` mit einem Pfad, den im Panel
niemand kennt. Das passiert nach einem Umzug des Projekts: `konf_anlegen` in `install.sh` lässt
eine bestehende `update.conf` absichtlich unangetastet, damit eigene Einstellungen nicht bei jedem
Lauf verlorengehen — und der alte Pfad bleibt stehen. `readiness()` vergleicht beide Pfade und
nennt sie, `update_conf_nachziehen` in `install.sh` korrigiert genau diese eine Zeile (Sicherung:
`update.conf.vor-umzug`).

`UpdateManager::jobsDir()` räumt den Pfad dafür auf. Die Vorgabe aus der Konfiguration kommt als
`config/../storage/update-jobs`; zeichenweise verglichen wäre das nie dasselbe wie der Pfad in der
`update.conf`, und die Oberfläche meldete einen Unterschied, den es gar nicht gibt. `realpath()`
allein reicht nicht: es gibt `false` zurück, solange das Verzeichnis fehlt — und genau dann wird
verglichen.

Am Helfer selbst steht jetzt `NEEDRESTART_MODE=l`. Ubuntu bringt seit 22.04 `needrestart` mit, das
sich als dpkg-Hook in den Lauf hängt und fragt, welche Dienste neu starten sollen. Hier sitzt
niemand, der antworten könnte. `l` listet nur auf und startet nichts von sich aus — dieselbe
Zurückhaltung wie beim Neustart des Servers.

### Clusterweit

`ClusterUpdates` fächert denselben Auftrag über die Hosting-Leitung auf alle Knoten. Im Auftrag
steht nur `check` oder `upgrade`; `HostingNodeController` weist alles andere ab, und ein Paketname
reist nie über diese Leitung. Jeder Knoten entscheidet selbst, ob sein Helfer bereitsteht —
`update-status` liefert dafür `ready` und den Grund mit.

Drei Entscheidungen, die zusammengehören:

- **Gewartet wird nicht.** `dispatch()` stößt je Knoten nur an. Ein Upgrade dauert Minuten; würde
  der Request darauf warten, addierte sich das über die Zahl der Knoten auf.
- **Ein toter Knoten hält die übrigen nicht auf.** Sein Fehler landet in seiner Zeile, der
  Durchgang geht weiter. Alles andere hieße, dass ein abgeschalteter Server die Wartung des ganzen
  Verbunds verhindert.
- **Der Stand liegt eine Minute im Zwischenspeicher**, und `update-status` fragt mit kurzer Geduld
  (2 s Verbindung, 8 s gesamt statt 4/35). Diese Abfrage hängt an einem Seitenaufruf; die
  Vorgaben von `ClusterHosting::request()` passen für Aufträge, die etwas tun, nicht für eine
  Anzeige.

Diese Aufträge brauchen keine Webseite. Sie laufen wie `check-domain` über einen frisch erzeugten
Schlüssel, den der Knoten gar nicht erst nachschlägt.


Dasselbe Muster noch einmal, mit `sernuvio-update` als fünftem Helfer. Im Auftrag steht genau
eine Angabe: `check` oder `upgrade`. Ein Paketname steht dort nie — ausgelöst werden kann nur,
was der Server ohnehin als Aktualisierung anstehen hat.

- **`check`** frischt die Paketliste auf und rechnet durch, was anstünde (`apt-get -s upgrade`).
  Es fasst nichts an.
- **`upgrade`** spielt ein. Bewusst `upgrade` und **nicht** `dist-upgrade`: `upgrade` entfernt
  niemals ein Paket. Was einen Austausch bräuchte, bleibt liegen und wird gemeldet, statt im
  Vorbeigehen etwas abzuräumen. `--force-confold` behält eigene Konfigurationsdateien; ohne das
  wartet dpkg auf eine Antwort, die niemand geben kann, und der Lauf hängt bis zum Zeitlimit.

Abgekoppelt läuft das, weil ein Upgrade Dienste neu startet — PHP-FPM eingeschlossen. Im Request
träfe es den Prozess, der gerade auf das Ergebnis wartet.

**Neustarts gibt es nicht.** Ob einer nötig ist, steht im Status (`/var/run/reboot-required`);
auslösen muss ihn ein Mensch. Ein Panel, das seinen eigenen Server neu startet, ist eines, das
man danach womöglich nicht mehr erreicht.

Der Zeitplan steht in `update.schedule` (`''`, `daily`, `weekly`) mit Stunde und Wochentag.
Gemerkt wird der Zeitpunkt der letzten **geplanten** Auslösung, nicht der letzten überhaupt: wer
zwischendurch von Hand aktualisiert, verschiebt den Zeitplan damit nicht. `allow_upgrade = 0` in
`/etc/sernuvio/update.conf` lässt nur noch das Nachsehen zu — richtig auf Servern, deren
Paketpflege woanders hingehört, etwa unter `unattended-upgrades`.

Alte Durchgänge fallen weg, sobald ein neuer entsteht (`update.keep_runs`, Vorgabe 20). Ohne das
kämen bei täglichem Zeitplan dreihundertfünfundsechzig Auftragssätze im Jahr zusammen, jeder mit
einem Protokoll von bis zu einem Viertelmegabyte.

## Zertifikate

Gleiches Muster wie bei vHosts und PHP, mit einem dritten Helfer. Sernuvio ruft certbot nie selbst
auf und liest `/etc/letsencrypt` auch nicht: das Verzeichnis gehört root. Stattdessen:

1. Sernuvio legt einen Auftrag unter `storage/cert-jobs/<id>.json` ab und startet
   `sudo -n /usr/local/sbin/sernuvio-cert` abgekoppelt.
2. Der Helfer baut den certbot-Aufruf selbst, führt ihn aus und schreibt danach für **jedes**
   ausgestellte Zertifikat eine Statusdatei nach `storage/cert-status/<domain>.json` (0644).
   Nur diese Dateien liest Sernuvio.

Der Auftrag enthält Aktion, Domain, weitere Hostnamen, Dokumentenverzeichnis und optional die
in der SSL-Ansicht eingegebene Kontakt-E-Mail. Der Helfer prüft die Adresse und nutzt andernfalls
die Vorgabe aus `/etc/sernuvio/cert.conf`. Certbot-Pfad und Testumgebung kommen aus der
root-eigenen Konfiguration. Zusätzlich gilt:

- Domain und alle Aliasnamen müssen auf das Hostnamen-Muster passen. Das fängt den Versuch ab,
  über einen Aliasnamen weitere certbot-Optionen einzuschleusen (`-d x --config-dir /tmp/…`).
- Der aufgelöste Pfad des Dokumentenverzeichnisses muss unterhalb von `webroot_base` liegen.
  Symbolische Links im Challenge-Pfad werden zurückgewiesen.
- **`webroot_base` darf mehrere Pfade aufzählen, durch Komma getrennt**
  (`/var/www/vhosts, /var/www`). Ein Server hat seine Webseiten nicht
  zwangsläufig alle unter einem Dach: neben dem Verzeichnis des Panels gibt es
  gewachsene Pfade, und ein einzelner Eintrag zwingt entweder zum Umzug aller
  Webseiten oder dazu, die Schranke ganz weit aufzumachen. Jeder Eintrag wird
  einzeln und genauso streng geprüft wie vorher der eine. `AcmeCheck::bases()`
  liest dieselbe Liste aus `cert.conf` — **nicht** aus `config/app.php`, denn
  der Helfer liest die Datei, und zwei Quellen für dieselbe Frage hieße: die
  Prüfung in der Oberfläche geht durch und das Ausstellen scheitert später.
  Passt der Pfad nicht, nennt die Meldung jetzt das gefundene Verzeichnis und
  die erlaubten Basen — vorher stand dort nur, dass es nicht passt.
- **`SystemCheck::checkWebrootBases()`** sieht das von der anderen Seite nach:
  liegt das Dokumentenverzeichnis einer Webseite außerhalb aller Basen, steht
  das unter Einstellungen → System und in `bin/doctor.php` — am Server, wo der
  Fehler hingehört, und nicht erst beim Anfordern eines Zertifikats an einer
  einzelnen Webseite. Gefragt wird dabei `AcmeCheck::webroot()` und
  `rootAllowed()`, nicht `document_root` von Hand: bei einer isolierten
  Webseite ist der ACME-Pfad ein anderer und liegt absichtlich außerhalb.
  Webseiten auf einem Knoten bleiben außen vor; von hier aufgelöst wäre ihr
  Pfad eine Aussage über den falschen Rechner.
- Nur die Aktionen `issue` und `renew`. Kein `revoke`, kein `delete`.
- Nur ein Lauf gleichzeitig (Sperrdatei), hängende Aufträge gelten nach 15 Minuten als gescheitert.

**Automatische Erneuerung** übernimmt der Zeitplan von certbot selbst. Damit der Webserver danach
das neue Zertifikat lädt, gehört `deploy/sernuvio-cert-hook` nach
`/etc/letsencrypt/renewal-hooks/deploy/`. Der Hook setzt `SERNUVIO_CERT_MODE=post-renew` und ruft
denselben Helfer auf, der dann nur Status auffrischt und den Webserver neu lädt. Über sudo lässt
sich diese Variable nicht setzen, weil sudo die Umgebung zurücksetzt.

Im Reiter **SSL** lässt sich die HTTP-Konfiguration einer aktiven, verwalteten Webseite anwenden.
`AcmeCheck` legt eine kurzlebige Prüfdatei unter `/.well-known/acme-challenge/` an und ruft sie über
Port 80 für Hauptdomain und Aliasnamen ab. Jede öffentliche A- und AAAA-Adresse wird separat
geprüft. Die Abfrage verwendet die aufgelöste Adresse ohne Weiterleitungen und prüft den Inhalt
der Antwort. Die temporäre Datei wird anschließend entfernt. Das Ergebnis erscheint je Name und
Adresse im SSL-Reiter. Bei der Anforderung prüft Sernuvio den Pfad erneut vor dem Start von Certbot.

**Prüfdatei in fremden Dokumentenverzeichnissen (28.11.2026).** Die Oberfläche läuft unter eigenem
Benutzer. Gehört das Dokumentenverzeichnis einem anderen Konto (Bestandswebseite, z. B. aus ISPConfig,
`webN:clientN 0755`) oder hat certbot `.well-known` früher als root angelegt, durfte sie die Prüfdatei
nicht schreiben, und die Prüfung meldete pauschal „Testdatei … kann nicht geschrieben werden". Da das
Ausstellen eine bestandene Prüfung voraussetzt, ging gar nichts — obwohl certbot als root hätte
schreiben können. Jetzt (`AcmeCheck::place`):
- zuerst wie bisher als Benutzer der Oberfläche;
- scheitert das, legt `sernuvio-cert` die Datei als root an: Aufträge `probe`/`unprobe` im selben
  Auftragsordner, gestartet wie jeder Auftrag (`CertManager::probeFile`, wartet bis 20 s auf die Marke,
  bricht den Helfer nie ab, weil er dabei auch einen echten certbot-Lauf abarbeiten könnte). Der Helfer
  prüft den Pfad mit derselben Regel wie beim Ausstellen (`webrootErlaubt`: unter `webroot_base`, keine
  Verknüpfung in `.well-known`), den Dateinamen streng (`sernuvio-` + 36 Hex), legt fehlende Ordner
  root-eigen 0755 an wie certbot. Hält ein anderer Lauf die Sperre, kommt „bitte in einer Minute
  wiederholen", und der Auftrag wird verworfen. `jobs()` blendet diese Aufträge aus;
- die Meldung nennt jetzt den Grund: Verknüpfung mit Ziel, oder Ordner mit Besitzer, Rechten und dem
  Benutzer der Oberfläche, dazu die Antwort des Helfers.
Geprüft in Ubuntu 24.04 mit echter sudo-Regel: fremdes Verzeichnis (web9, 0755) — Datei als root angelegt
und entfernt, zweiter Lauf ebenso; eigenes Verzeichnis ohne Helfer; Verknüpfung und Pfad außerhalb der
Basis mit klarer Meldung. Bei extern verwalteten vHosts muss die fremde Konfiguration
`/.well-known/acme-challenge/` weiterhin aus dem Dokumentenverzeichnis ausliefern; das prüft der
HTTP-Abruf danach.

**Umleitungen im Prüfpfad (28.11.2026).** Bisher galt jede 3xx-Antwort als Fehler („Der Prüfpfad wird
umgeleitet"), auch die übliche Umleitung von http auf https, der Let's Encrypt ohne Weiteres folgt.
`AcmeCheck::probe` folgt jetzt wie Let's Encrypt: höchstens 10 Umleitungen, nur http/https, nur Port 80
oder 443, nur zu Hostnamen (keine IP-Adressen, keine Zugangsdaten in der Adresse), Ziel muss öffentlich
auflösen (`publicAddress`, sonst würde der Server sich selbst intern abfragen), bei https ohne
Zertifikatsprüfung. Ergebnis `ok_redirect` zählt als bestanden; scheitert eine Umleitung, steht `redirect`
mit Ziel (`location`) und Grund (`reason`: target, dns, loop, connection, http, content) da, und der
SSL-Reiter zeigt ein nginx-Beispiel, wie man den Prüfpfad von der Umleitung ausnimmt. Häufigster Fall bei
einer neuen Domain: http leitet auf https um, für den Namen gibt es aber noch keinen HTTPS-Server —
seit dem Auffang-Server bricht der Handschlag ab (`connection`). Geprüft in Ubuntu 24.04 mit nginx: direkt,
http→https mit Datei, https ohne Server, Umleitung auf www mit leerem Verzeichnis (404), Port 8080.

**`reload_command` fehlte in cert.conf (gefunden am 28.11.2026 auf dem Live-Server).** `konf_anlegen`
kommentiert bei Apache die nginx-Zeilen aus und schaltet die auskommentierten Apache-Zeilen ein. In
`cert.conf.example` gab es keine Apache-Zeile, also stand danach gar kein `reload_command` drin, und
`sernuvio-cert` brach bei **jedem** Aufruf ab („Eintrag fehlt in /etc/sernuvio/cert.conf: reload_command") —
nicht nur bei der Prüfdatei, auch beim Ausstellen. Behoben dreifach: Apache-Zeile in der Vorlage,
`cert_conf_nachziehen` im Installer ergänzt die fehlende Zeile in bestehenden Dateien (Sicherung
`cert.conf.vor-reload`), und der Helfer nimmt ohne Eintrag den laufenden Webserver (`defaultReload`,
feste Befehle). Wer eine Vorlage mit nginx/Apache-Varianten erweitert: **beide** Zeilen eintragen.

**Release-Struktur und Erneuerung.** certbot bekam bisher `-w` mit dem aufgelösten Pfad
(`…/releases/<zeitstempel>`) und merkt ihn sich für die Erneuerung. Nach dem nächsten Deploy zeigte er auf
ein altes oder gelöschtes Release. Jetzt geht der gespeicherte Pfad (`…/current`) an certbot, geprüft wird
weiterhin das Ziel. Bereits ausgestellte Zertifikate behalten ihren alten Pfad in
`/etc/letsencrypt/renewal/<domain>.conf` (`webroot_path`, `[[webroot_map]]`), bis sie neu ausgestellt werden.

Die Vorlagen für Apache und nginx lassen den HTTP-Prüfpfad auch bei geschützten Webseiten durch.
Die zugehörigen festen Anweisungen stehen in der Positivliste von `sernuvio-apply`. Beim Aktivieren
von HTTPS müssen alle Hostnamen abgedeckt sein. Sernuvio speichert den SSL-Schalter nach dem
erfolgreichen Anwenden des vHosts. Bei extern verwalteten vHosts bleibt die Aktivierung bei der
externen Webserver-Konfiguration. Ein Startfehler des Certbot-Helfers erscheint im Auftragsprotokoll.

## SSH- und FTP-Verbindungsdaten

Jeder Eintrag gehört über `website_id` genau einer Webseite. Neue Einträge nehmen Host und Port
vom Server. `hosting.access_host` beziehungsweise `SERNUVIO_ACCESS_HOST` kann einmalig den von
außen erreichbaren Namen oder die IP vorgeben. Ohne Vorgabe verwendet Sernuvio die Serveradresse
des Requests oder den vollqualifizierten Rechnernamen. Der vom Browser gesendete Host-Header
und die Domain der Webseite bestimmen den Zugangsendpunkt nicht. Die Ports sind über
`SERNUVIO_SSH_PORT` und `SERNUVIO_FTP_PORT` einstellbar und lauten standardmäßig 22 und 21.
Das gemeinsame Formular auf der Zugangsseite und im Webseiten-Reiter verzichtet auf Host- und
Portfelder. Sernuvio zeigt beide Werte in den Verbindungsdaten. Vorhandene Einträge behalten
ihre gespeicherten Werte. Die Detailansicht zeigt auch die Domain und ihr Dokumentenverzeichnis.

Die Freigabe in Sernuvio gilt ausschließlich für die zugeordnete Webseite. Die Einträge speichern
Verbindungsdaten für bestehende Serverkonten. Ein auf das Hosting-Verzeichnis begrenzter
Dateizugriff wird im SSH- oder FTP-Dienst des Servers durchgesetzt. Eine SSH-Shell und SFTP
erfordern unterschiedliche Betriebs- und Rechtekonzepte.

## Externe Webseiten an Sernuvio übergeben

Eine Webseite ist „extern“ (`vhost_managed = 0`), wenn beim Anlegen ein eigenes Dokumentenverzeichnis
gewählt wurde **oder der Helfer `sernuvio-apply` fehlte** (`hosting.apply_command` leer, z. B. vor
`install.sh`) — oder wenn der Schalter in den Einstellungen aus ist. Dann schreibt Sernuvio keinen
Server-Block, die Domain landet bei irgendeinem anderen Block (Umleitung auf HTTPS, 403 …) und die
ACME-Prüfung scheitert. Früher geschah das beim Anlegen stillschweigend; jetzt gibt es dazu den
Hinweis `vhost.created_external`.

Im SSL-Reiter steht bei externen Webseiten **„Von Sernuvio verwalten lassen“**
(`POST /websites/{id}/vhost/manage`, `WebsiteController::vhostManage`): prüft den Helfer, sucht in
`nginx -T`/`apachectl -S`-Abzug (Discovery-Helfer) nach **fremden** Dateien mit der Domain oder einem
Alias in `server_name`/`ServerName`/`ServerAlias` (Dateien mit `# sernuvio:managed` zählen nicht) und
bricht mit deren Pfad ab, setzt dann `vhost_managed`, schreibt und wendet an. Scheitert der
Webserver-Test, wird die Datei entfernt, neu angewendet und die Webseite wieder extern. Der
Sernuvio-Block enthält den Prüfpfad vor jeder Umleitung (`resources/vhost/nginx.php`). Ohne
Discovery-Helfer entfällt die Vorprüfung, dann entscheidet nur der Webserver-Test.

## Datenbanken

Sernuvio verbindet sich mit einem **eigenen** MySQL-Konto (`mysql.admin_user`), nicht als root.
Das Konto braucht `ALL PRIVILEGES ... WITH GRANT OPTION`, weil es Datenbanken und Benutzer anlegt.

Der interaktive Installer prüft Host, Port und Zugangsdaten vor dem Speichern unter
`/etc/sernuvio/mysql.json` (root und Webserver-Gruppe, 0640). Die Prüfung benutzt den
PHP-Benutzer und denselben `MysqlManager` wie die Oberfläche. Umgebungsvariablen haben
Vorrang. `--yes` und `--no-mysql-setup` unterdrücken die Eingabe.

Beim Anlegen entstehen immer beide Dinge zusammen: die Datenbank und ein Benutzer, der
`GRANT ALL PRIVILEGES ON <datenbank>.*` bekommt — und sonst nichts. Es gibt **nie** ein Recht auf
`*.*`; das `USAGE ON *.*`, das MySQL automatisch anlegt, bedeutet nur „darf sich anmelden".

Weitere Regeln:

- Namen von Datenbanken und Benutzern laufen durch `MysqlManager::isValidName()` und zusätzlich
  durch `quoteIdentifier()`. MySQL erlaubt in `CREATE DATABASE`, `GRANT` und `CREATE USER` keine
  Platzhalter, deshalb sind diese beiden Prüfungen die einzige Schranke.
- Alles bekommt das Präfix aus `mysql.prefix`, damit fremde Datenbanken auf demselben Server
  nicht kollidieren und nicht versehentlich angefasst werden.
- Passwörter werden erzeugt, nie eingegeben, und liegen mit `Crypto::encrypt()` verschlüsselt.
- Schlägt beim Anlegen ein späterer Schritt fehl, wird das bereits Angelegte im MySQL-Server
  wieder entfernt, damit keine verwaiste Datenbank zurückbleibt.
- Eine Webseite mit Datenbanken lässt sich **nicht** löschen. Die Datenbanken müssen zuerst
  einzeln gelöscht werden, sonst gingen Daten unbemerkt verloren.

### Die Oberfläche: eine Liste statt dreier Karten

`templates/databases/panel.php` zeigt **alle** Datenbanken einer Webseite — MySQL und SQLite —
als eine Liste in einer Karte. Vorher waren das drei Karten, zwei davon Formulare, zwischen denen
der eigentliche Inhalt stand. Angelegt wird jetzt über den Knopf **Datenbank anlegen** rechts in
der Kopfzeile; er klappt ein Bootstrap-Collapse auf.

- Jede MySQL-Datenbank ist ein `<details>`-Element. Die `<summary>`-Zeile trägt Name, Art, Größe,
  Tabellenzahl, Zeichensatz und Benutzerzahl sowie die Knöpfe für phpMyAdmin und Löschen. Die
  Benutzer stehen im aufgeklappten Teil.
- SQLite-Dateien sind einfache Zeilen in derselben Liste. Sie klappen nicht auf, weil es zu ihnen
  keine Benutzer gibt.
- Knöpfe innerhalb einer `<summary>` stecken in einem Element mit `data-sv-stop`. Ohne das würde
  ein Klick darauf zusätzlich die Zeile auf- oder zuklappen.
- Der Umschalter **Art der Datenbank** erscheint nur, wenn wirklich beides zur Wahl steht
  (`$beideArten`). Steht nur eine Art zur Verfügung, bekommt das Formular **kein**
  `data-sv-case` — sonst blendete der Umschalter in `app.js` mangels Auswahlfeld alles aus und
  das Anlegen wäre unmöglich. `app.js` lässt inzwischen zusätzlich alle Fälle stehen, wenn ein
  `data-sv-switch` kein zugehöriges Feld findet.

**Verbindungsdaten klappen in der Zeile auf.** Das Formular zeigt weiterhin auf
`/databases/users/{id}/reveal` und funktioniert damit ohne JavaScript. Ist JavaScript da, fängt
`app.js` den Absenden-Vorgang ab, holt `/databases/users/{id}/connection` als JSON und baut den
Kasten **von Hand über `textContent`** auf — die Werte kommen aus der Datenbank und haben in
keinem Markup etwas zu suchen. Die Antwort trägt `Cache-Control: no-store`; das Passwort steht
nie im ausgelieferten Markup der Seite.

`MysqlManager::grantsFor()` schneidet den `IDENTIFIED BY`-Teil ab, den `SHOW GRANTS` an die
`USAGE`-Zeile hängt: der Passwort-Hash sagt nichts über die Rechte und wandert sonst in jeden
Screenshot.

**Löschen verlangt den getippten Namen.** Das Modal zeigt ein Eingabefeld; `DatabaseController::
destroy()` vergleicht `confirm` mit dem Namen der Datenbank und bricht sonst mit
`flash.db_confirm_mismatch` ab, ohne etwas anzufassen. Ein einfaches `confirm()` im Browser war
für einen Vorgang, der Daten endgültig entfernt, zu wenig.

**Eine Abfrage für alle Zeilen.** `MysqlManager::overview(array $names)` holt Existenz, Größe,
Tabellenzahl, Zeichensatz und Kollation für alle Datenbanken in **zwei** Abfragen gegen
`information_schema` statt in zwei je Datenbank. Bei sechs Datenbanken misst das 3 ms statt 12 ms;
der Abstand wächst mit jeder weiteren.

### SQLite-Datenbanken je Webseite

Administratoren können unter **Webseiten → Datenbanken** mehrere benannte SQLite-Dateien anlegen,
auch ohne MySQL-Konfiguration. Der CSRF-geschützte POST auf
`/websites/{id}/sqlite-databases` prüft die Webseite und das gemeinsame Datenbanklimit.
Der Dateiname wird kleingeschrieben und folgt dem Muster `[a-z0-9][a-z0-9_-]{0,62}`.
Die Dateien liegen unter `/var/lib/sernuvio/managed-sqlite/<webseitenkennung>/<name>.sqlite`.
Das Panel zeigt Dateipfad, Größe und letzten Änderungszeitpunkt. Den Pfad trägt der Betreiber in der
Anwendung ein, zum Beispiel in einem PDO-SQLite-DSN. Der Dateityp benötigt kein eigenes SQL-Konto.

Die Anlage verwendet die für CMS, Webseiten-Einstellungen und Isolation bestehende Sperre je
Webseite. Die Anwendung initialisiert und prüft eine temporäre SQLite-Datei. Ein Hardlink im
selben Verzeichnis veröffentlicht die fertige Datei atomar und erhält eine bereits vorhandene Datei.
Das Dateiverzeichnis ist der Katalog. Dadurch braucht die Funktion keine Migration der Panel-Datenbank.
Die Dateien zählen bei Datenbankanzahl und Verbrauch mit. Vorhandene Dateien sperren die Löschung
des Website-Datensatzes. Auf bereitgestellten Hosting-Webseiten können Besitzer und Administratoren
SQLite-Dateien separat archivieren. Der herkömmliche Datenbank-Reiter zeigt verwaltete Dateien an.

Der bestehende root-Helfer `deploy/sernuvio-site-isolation` richtet über `sqlite-prepare` das
Verzeichnis und die ACLs für Panel und PHP-Laufzeit ein. Die Funktion setzt damit den getrennten
Panel-Benutzer, ACL-Unterstützung und die Einrichtung des Helfers durch `install.sh` voraus.
Die Verzeichnisse gehören root, tragen eine Gruppe je Webseite und liegen außerhalb der SFTP-Chroot.
Dateien und SQLite-Journale erben über setgid und die Standard-ACLs die Rechte der Gruppe.
Im gemeinsamen PHP-Pool bleibt der Webserver-Benutzer die Laufzeitidentität aller dort gehosteten
Webseiten. Bei Isolation erhält nur der zuständige PHP-FPM-Benutzer den Zugriff neben dem Panel.
Der FPM-Dienst hat dafür einen Schreibpfad für das zugehörige Datenbankverzeichnis. Beim Wechsel
von einem gemeinsamen auf einen isolierten Pool bleiben die SQLite-Dateien am selben Ort. Bei einem
Fehler während der Umschaltung stellt der Ablauf die bisherigen Ordnerrechte wieder her.
Website-Stammdaten und vHost-Erzeugung lehnen Dokumentenwurzeln ab, die den zentralen Speicher einschließen.

Die neuen Dateien liegen lokal auf dem jeweiligen Server. Eingehende Spiegel und HA-Platzierungen
unterstützen ihre Anlage derzeit nicht. Die bestehende Registrierung in
`/etc/sernuvio/website-sqlite.json` mit `/var/lib/sernuvio/website-sqlite/<domain>/website.sqlite`
bleibt separat, einschließlich ihres Snapshot-Verfahrens für Spiegel. Sernuvio-Sicherungen und
die automatische Synchronisierung erfassen die neu angelegten SQLite-Dateien derzeit nicht.

### SQLite ansehen, bearbeiten, löschen

Jede SQLite-Zeile unter **Webseiten → Datenbanken** hat **Öffnen**, **Exportieren** (Download) und
Löschen; die bestehende Datenbank der Webseite (`website-sqlite.json`) nur Öffnen, **nur lesend**
(ihre Anwendung benutzt sie direkt, auf Spiegeln wird sie überschrieben). Nur Administratoren, wie
phpMyAdmin. `SqliteController` unter `/websites/{id}/sqlite/{db}` (`{db}` = Dateiname oder `_site`,
`SqliteBrowser::REGISTERED`; ein gültiger Dateiname kann nicht mit `_` beginnen). Welche Datei,
entscheidet nur `SqliteBrowser::locate()` über `WebsiteSqlite::managed()`/`info()` — nie ein Pfad
aus der Anfrage.

- Tabellen und Sichten mit Zeilenzahl, Daten seitenweise (50, sortierbar), Struktur (Spalten aus
  `table_xinfo`, Indizes, `CREATE`), Zeilen bearbeiten/einfügen/löschen über die Zeilen-ID (`rowid`,
  bei gleichnamiger Spalte `_rowid_`/`oid`; Sichten und `WITHOUT ROWID` nur über SQL). Werte gehen
  als Text hinein, die Typaffinität der Spalte wandelt; Blobs bleiben beim Bearbeiten unverändert;
  leere Felder einer neuen Zeile bekommen den Standardwert.
- SQL-Konsole: ohne „Änderungen erlauben“ öffnet die Datei `SQLITE3_OPEN_READONLY`; mit Häkchen
  laufen alle Anweisungen in **einer** Transaktion (`BEGIN IMMEDIATE`, Rücknahme bei Fehler), außer
  sie steuern sie selbst (BEGIN/COMMIT/VACUUM …). `SqliteBrowser::split()` trennt an Semikolons
  außerhalb von Zeichenketten, Bezeichnern, Kommentaren und `CREATE TRIGGER … END`. Ergebnis der
  letzten Anweisung mit Spalten, höchstens 500 Zeilen.
- **Sicherheit:** Erweiterung `sqlite3` statt PDO, weil nur sie `setAuthorizer` hat: ATTACH/DETACH,
  `load_extension` und `temp_store_directory`/`data_store_directory` sind verboten, zusätzlich
  ATTACH und `VACUUM INTO` per Text. Sonst käme man über die Konsole an jede Datei, die der
  Panel-Benutzer lesen oder schreiben darf (auch an die Panel-Datenbank). Falle: `VACUUM INTO` löst
  beim Authorizer ATTACH aus — der Download nimmt deshalb `WebsiteSqlite::snapshot()` (PDO, nur
  lesend), Kopie in `storage/tmp/sqlite-*`, danach gelöscht. Ohne Erweiterung (`php-sqlite3`) kein
  Öffnen-Knopf.
- Löschen verlangt den getippten Namen und geht über den root-Helfer (`sqlite-archive`): Datei samt
  `-wal`/`-shm`/`-journal` nach `/var/lib/sernuvio/site-sqlite-archives/<konto>-<zufall>/`, bei
  isolierten Webseiten mit kurz angehaltenem FPM-Dienst. **30 Tage** aufbewahrt, ältere Archive
  entfernt der Helfer bei jedem Archivieren (`pruneSqliteArchives`). Der Helfer verlangt `site.json`
  nur noch, wenn es sie gibt — Webseiten im gemeinsamen PHP-Pool haben keine. Helfer-Änderung wirkt
  erst nach `install.sh`.
- Falle: `t()` ersetzt Platzhalter der Reihe nach, `:page` zerstört `:pages` („2s“) — Platzhalter
  dürfen nicht Präfix eines anderen sein.
- Protokoll (Audit): Löschen, gespeicherte/gelöschte Zeilen, SQL mit Änderungen.
- Geprüft in der Testumgebung: Ansicht, Sortierung, Seiten, Blob/NULL/HTML-Escaping, Struktur,
  `WITHOUT ROWID`, Sicht, Konsole lesend/schreibend/Rücknahme, Sperren, Bearbeiten, Einfügen
  (NOT NULL-Fehler), Löschen, Download, `_site` nur lesend, 404 für fremde Namen, Helfer-Archiv und
  Aufräumen. Nicht gegen einen Hosting-Knoten: dort liegen die Dateien auf dem Knoten, die Seite
  sieht sie nicht.

### phpMyAdmin

Unter **Webseiten → Datenbanken** öffnet der Button **phpMyAdmin** die Tabellen der ausgewählten
MySQL- oder MariaDB-Datenbank. Der Start ist ein CSRF-geschützter POST und erfordert eine
Administratorsitzung am HTTPS-Panel. `PhpMyAdmin` bindet die Freigabe an diese Panel-Sitzung
und Datenbank-ID. Sie läuft nach 30 Minuten ab. Abmelden in phpMyAdmin beendet die Freigabe
für diese Datenbank. Das Panel prüft seine Sitzung und die Datenbankrechte bei jedem PHP-Aufruf.

Der Signon-Adapter verwendet die bereits verschlüsselten Zugangsdaten eines registrierten
Datenbankbenutzers. `MysqlManager` prüft dazu das tatsächlich angemeldete SQL-Konto und seine
Grants. Die Anmeldung ist auf genau die ausgewählte Datenbank beschränkt. Die Zugangsdaten
werden serverseitig übergeben. Die URL enthält nur die Datenbank-ID und den Namen.

`install.sh` installiert auf Debian und Ubuntu das Paket `phpmyadmin` ab 5.2 aus den
eingerichteten APT-Quellen. phpMyAdmin liegt in `/usr/share/phpmyadmin`. Der Installer
deaktiviert bei der Paketinstallation die automatische Webserver-Alias- und Datenbank-Einrichtung,
legt `storage/phpmyadmin` für temporäre Dateien an und installiert die Sernuvio-Konfiguration in
`/etc/phpmyadmin/conf.d/90-sernuvio.php`. Sie wird nur beim Zugriff über Sernuvio aktiv.
Das Frontend ist über den vorhandenen Panel-vHost unter `/tools/phpmyadmin/<id>/` erreichbar.
Bei nginx leitet `location ^~ /tools/phpmyadmin/ { rewrite ^ /index.php last; }` die Anfragen
an Sernuvio. Der Installer ergänzt die Route in eigenen vHosts mit Sicherung und Konfigurationsprüfung.
`--no-phpmyadmin` überspringt die Einrichtung.

## Dateimanager

Die gesamte Sicherheit hängt an `FileManager::resolve()`: jeder Pfad wird über `realpath()`
aufgelöst und muss danach innerhalb des Dokumentenverzeichnisses liegen. Damit sind `../` und
Symlinks nach außen gleichermaßen abgedeckt. Zusätzlich gilt:

- `..` wird in Pfadangaben gar nicht erst zugelassen; nach oben führt die Oberfläche über den
  fertigen Pfad des übergeordneten Verzeichnisses.
- Neue Namen laufen durch `assertValidName()`: keine Pfadtrenner, keine Steuerzeichen.
- Bei Uploads zählt nur der Basisname; ein mitgeschickter Pfad wird verworfen.
- Beim Löschen von Verzeichnissen werden Symlinks entfernt, nicht verfolgt.
- Bearbeiten nur für Dateien ohne Nullbytes und unterhalb von `files.max_edit_bytes`.

Gearbeitet wird mit den Rechten des **Webserver-Benutzers**. Gehört ihm das Dokumentenverzeichnis
nicht, kann er nur lesen; die Oberfläche weist darauf hin und blendet die ändernden Aktionen aus.
Wer Schreibzugriff bei getrennten Systembenutzern je Webseite braucht, müsste die Dateioperationen
über einen dritten Helfer führen — das ist bewusst nicht umgesetzt.

Der Dateimanager ist für alle erreichbar, die die Webseite sehen dürfen: Wer einen FTP-Zugang
dazu hat, käme ohnehin an dieselben Dateien.

## Datenbank-Export und -Import

Im Datenbankbereich einer Webseite lädt der Administrator eine MySQL-Datenbank als SQL-Datei herunter
(`GET /databases/{id}/export`) und spielt eine Datei wieder ein (`POST /databases/{id}/import`, Feld `dump`).
Beides läuft über `Core\BackupManager::exportDatabase()` und `importDatabase()`, also über dieselben
`mysqldump`- und `mysql`-Aufrufe mit Zugangsdatei wie die Sicherungen, ohne Shell.

- Der Export nutzt `--single-transaction --routines --triggers --add-drop-table`. Die Datei enthält
  deshalb `DROP TABLE` vor jeder Tabelle. Ein Import ersetzt vorhandene Tabellen gleichen Namens; die
  Oberfläche fragt vorher nach.
- Die Datei liegt im Arbeitsordner, Ordner `export-<zufall>` mit Modus 0700, und wird nach dem Versand
  gelöscht. Ein Import ist auf 64 MB begrenzt und läuft direkt aus dem Upload-Speicher ohne Kopie.
- Ein Import ist nicht atomar: bricht `mysql` mitten in der Datei ab, bleiben die bis dahin ausgeführten
  Anweisungen erhalten. Die Fehlermeldung nennt den Grund.
- Die Funktion ist Administratoren vorbehalten. Der Import führt die Datei mit dem Panel-Konto aus, das
  alle Datenbanken verwalten darf. Deshalb sollte nur eine vertrauenswürdige Datei eingespielt werden.

## Protokolle

Je Webseite ein eigener Ordner, neben dem Dokumentenverzeichnis:

```
<vhost_root>/<domain>/logs/access.log
<vhost_root>/<domain>/logs/error.log
```

**Warum nicht /var/log/nginx?** Dort gehören die Dateien `root:adm` und der Webserver-Benutzer darf
sie nicht lesen. Ihn in die Gruppe `adm` zu stecken wäre der kurze Weg — und würde ihm sämtliche
Systemprotokolle öffnen. Ein eigener Ordner je Webseite kostet eine Zeile in der vHost-Vorlage und
hält den Zugriff auf genau das begrenzt, was zur Webseite gehört. Der Dateimanager kommt nicht
heran, er bleibt im Dokumentenverzeichnis.

Geschrieben wird vom Webserver als root (er öffnet die Dateien beim Start), gelesen von Sernuvio.
Den Ordner legt Sernuvio an: beim Anlegen der Webseite und bei jedem Erzeugen der vHost-Datei —
nginx startet nicht, wenn das Verzeichnis für seine Protokolle fehlt.

**Gelesen wird nie über einen Pfad aus der Anfrage**, sondern über einen Schlüssel (`access`,
`error`), den `LogManager` selbst zu einem Pfad auflöst. Was nicht in `logs.files` steht, gibt es
nicht.

**Nachladen**: `GET /websites/{id}/logs/tail?file=…&offset=…` liefert JSON mit den Zeilen seit dem
Offset. Die Ansicht fragt im Takt von `logs.poll_seconds` und hängt an, statt die Seite neu zu
bauen — ein Neuaufbau würde Scrollstand, Filter und Auswahl jedes Mal verlieren.

Drei Feinheiten, die beim Lesen am Ende einer wachsenden Datei zählen:

1. Eine **halbe Zeile** am Ende wird zurückgehalten und erst beim nächsten Abruf ausgeliefert,
   sonst erschiene sie zweimal — einmal angeschnitten, einmal vollständig.
2. Beim Lesen **vom Ende** (erster Abruf) beginnt der Ausschnitt mitten in einer Zeile; die erste
   wird darum verworfen. Beim **Fortsetzen ab einem Offset** steht dort ein Zeilenanfang — dort
   darf nichts verworfen werden, sonst verschluckt jeder Abruf die erste neue Zeile.
3. Ist die Datei **kleiner als der Offset**, wurde sie gedreht. Dann beginnt die Ansicht von vorn.

**Steuerzeichen** werden entfernt, bevor Zeilen die Oberfläche erreichen: Protokollzeilen enthalten,
was Fremde angefragt haben.

**Gedreht** wird mit logrotate (`deploy/sernuvio.logrotate`, vom Installationsskript eingespielt),
wöchentlich, acht Stück. Sernuvio dreht nicht selbst — ein Panel, das ungefragt Protokolle
wegräumt, ist eine schlechte Überraschung. Leeren lässt sich eine Datei von Hand; abgeschnitten
statt gelöscht, damit der Webserver in dieselbe Datei weiterschreibt.

Die gedrehten Kopien im selben Ordner (`access.log.1`, `access.log.2.gz` …) listet die Oberfläche unter
der Ansicht auf und bietet sie zum Herunterladen an. Gelesen wird dort nie, und ein Name wird nur angenommen,
wenn er in dieser Liste steht (`LogManager::rotated()`, `GET /websites/{id}/logs/rotated?key=…&name=…`).

**Bestandsseiten** schreiben noch nach `/var/log`, bis ihre vHost-Datei neu erzeugt und angewendet
wurde. Die Ansicht sagt das, statt eine leere Fläche zu zeigen.

## Vorschaubilder

Jede Webseite bekommt ein Bild von sich selbst: in der Liste als Kopf der Karte, auf der Detailseite
neben den Angaben. Aufgenommen wird mit einem Browser **auf dem eigenen Server** (Chromium oder
Chrome im Kopflos-Betrieb), nicht über einen Dienst im Netz — keine Kundendomain verlässt die
Maschine.

Eine Tabelle gibt es nicht: **der Stand der Datei ist der Zustand.**

```
storage/screenshots/<id>.png        das Bild (640 px breit, verkleinert mit GD)
storage/screenshots/<id>.error      warum der letzte Versuch scheiterte
storage/screenshots/<id>.running    Sperre, solange aufgenommen wird
```

Die Bilder liegen außerhalb des Webroots und gehen über eine Route mit derselben Rechteprüfung
raus wie die Webseite selbst — ein Vorschaubild zeigt, wie eine Seite aussieht, und sei es eine,
die noch niemand sehen soll. Ausgeliefert wird mit ETag und `Cache-Control: private`.

**Drei Fallen, die beim Bauen aufgefallen sind** — alle drei liefern ein Bild, das aussieht wie ein
Erfolg:

1. Chromium leitet `http://` still auf `https://` um (HttpsUpgrades, HttpsFirstBalancedMode). Bei
   einer Webseite ohne Zertifikat kam ein **weißes Bild** zurück, ohne eine einzige Fehlermeldung.
   Darum `--disable-features=HttpsUpgrades,HttpsFirstBalancedMode,HttpsFirstModeV2`.
2. Lädt die Seite nicht, zeichnet Chromium **seine eigene Fehlerseite** — englisch, mit Lupe. Als
   Vorschau wäre das irreführend. Deshalb läuft `--dump-dom` mit, und wenn in der Ausgabe
   `main-frame-error` **und** `neterror` stehen, gilt die Aufnahme als gescheitert.
3. Bleibt die Seite leer, ist das Bild einfarbig. Ein Raster von 40×25 Punkten mit höchstens zwei
   Farben gilt als leer.

Dazu wird **vor** dem Browserstart angeklopft (HEAD mit kurzer Frist). Antwortet die Seite gar
nicht, spart das den Browser und liefert eine Meldung, die den Grund nennt — „Could not resolve
host" ist eine Auskunft, ein weißes Bild nicht. Ein Fehler der Anwendung (500) wird dagegen
aufgenommen: das ist eine ehrliche Vorschau.

**Aufgefrischt** wird auf zwei Wegen: der Knopf auf der Detailseite und der Planer, der je Takt
höchstens **ein** Bild erneuert, das älter als `screenshots.max_age_days` ist. Nach einem
Fehlversuch wartet er `screenshots.retry_after_minutes`, damit eine tote Domain nicht jede Minute
wieder angeklopft bekommt.

Chromium läuft mit den Rechten des Webserver-Benutzers, sein Profil liegt in einem Ordner je
Aufnahme und wird danach gelöscht (sonst legt es `dconf` und Profilreste in die Ablage). Die
eigene Sandbox von Chromium bleibt an; wo sie nicht startet, lässt sich `screenshots.no_sandbox`
setzen — mit dem Hinweis, dass der Browser dann fremde Seiten ungeschützter rendert.

## Entfernte Kopie per FTPS, SFTP oder S3

Je Webseite lässt sich eine Adresse `ftps://Host[:Port]/Ordner` mit Benutzer und Passwort hinterlegen
(Spalten `backup_remote_url`, `backup_remote_user`, `backup_remote_secret`, Migration 041). Das Passwort
liegt mit `Crypto::encrypt()` verschlüsselt in der Datenbank.

- `Core\BackupRemote` lädt mit curl hoch (`CURLOPT_UPLOAD`, `CURLUSESSL_ALL`, Zertifikat wird geprüft).
  Das Passwort geht über `CURLOPT_USERPWD`, nie über die Befehlszeile.
- Drei Ziele, unterschieden am Schema. `ftps://Host/Ordner` mit FTP-Benutzer. `sftp://Host/Ordner?hostkey=TYP:SCHLÜSSEL`
  mit SSH-Benutzer und Passwort. `s3://Endpunkt/Bucket[/Ordner]?region=R` mit Access-Key-ID als Benutzer und
  Secret-Key als Passwort. Klartext-FTP ist ausgeschlossen, weil es das Passwort offen überträgt. Hostnamen müssen
  gültig sein; IP-Adressen werden derzeit nicht angenommen.
- **SFTP prüft den Host-Schlüssel.** Der Schlüssel steht in der Adresse (`ssh-ed25519` oder `ecdsa-sha2-nistp*`,
  nur der Base64-Teil ohne Hostnamen). `BackupRemote::knownHostsLine()` baut daraus eine `known_hosts`-Zeile,
  die curl über `CURLOPT_SSH_KNOWNHOSTS` nutzt. Die Datei liegt im Systemtemp-Ordner mit 0600 und wird nach
  jedem Aufruf gelöscht. Ein anderer Schlüssel bricht die Verbindung ab. Ohne Schlüssel gibt es keine Verbindung.
  Der Ordner muss auf dem Server schon existieren. RSA-Schlüssel passen nicht in die Adresse (255 Zeichen).
  Getestet gegen einen lokalen `sshd` mit Upload, Löschen, falschem Schlüssel und falschem Passwort.
- S3 nutzt `Core\SigV4` (Signatur Version 4 mit `UNSIGNED-PAYLOAD` beim Upload). Der Test in `tests/run.php`
  prüft die Signatur gegen das Beispiel von AWS. Anfragen gehen per PUT beim Hochladen und DELETE beim Löschen.
- Der Worker lädt nach dem Erstellen hoch. Scheitert der Upload, bleibt die Sicherung gültig und das
  Protokoll nennt den Grund. Die Aufbewahrung und das Löschen von Hand entfernen auch die Kopie auf dem Server.
- Ein leeres Passwortfeld behält das gespeicherte, solange der Benutzer gleich bleibt.
- Nur Administratoren. Die Karte ist auf dem Sicherungs-Tab sichtbar, wenn die Funktion verfügbar ist.

## Composer nach dem Veröffentlichen

Je Git-Repository lässt sich `composer install` nach jedem erfolgreichen Veröffentlichen einreihen
(`git_repositories.composer_after_deploy`, Migration 040, Schalter `POST /websites/{id}/git/composer`).

- Der Git-Worker ruft nach dem Schritt `deploy` `GitManager::afterDeployComposer()`. Das läuft nur, wenn das
  Ziel das Dokumentenverzeichnis ist und dort eine `composer.json` liegt. Sonst steht im Protokoll, warum nicht.
- Der eigentliche Lauf ist ein gewöhnlicher Composer-Auftrag (`ComposerManager::queue()`), mit denselben
  Sperren, Rechten und dem Protokoll wie ein Auftrag aus dem Composer-Bereich.
- Scheitert das Einreihen (etwa weil gerade ein Composer-Lauf läuft), bleibt das Veröffentlichen gültig.
  Das Protokoll nennt den Grund.

## Zweite Kopie der Sicherungen

Administratoren hinterlegen je Webseite einen Zielordner (`websites.backup_copy_dir`, Migration 039).
Jede neue Sicherung wird dorthin kopiert, etwa auf eine zweite Festplatte. Die Kopie erhält denselben
Dateinamen und wird über `Core\BackupManager::copyArchive()` geschrieben: erst als `.part`, dann
umbenannt, damit kein halbes Archiv unter dem richtigen Namen liegt.

- Der Worker `bin/backup.php` kopiert nach dem Erstellen. Schlägt die Kopie fehl, bleibt die Sicherung
  gültig, und das Auftragsprotokoll meldet den Grund.
- Die Aufbewahrung räumt die Kopien zusammen mit den Originalen weg, ebenso das Löschen von Hand.
- Ein Zielordner darf nicht im Sicherungsordner des Panels liegen (`copyDirProblem()`), sonst würde eine
  Kopie über sich selbst geschrieben. Leer lässt die Kopie aus.
- Der Ordner muss für den Webserver-Benutzer beschreibbar sein. Das Panel prüft das beim Speichern.
  Ändert sich der Zielordner später, bleiben alte Kopien am alten Ort liegen.

## Ereignisprotokoll

Wer hat was getan. `Core\AuditLog::record(art, gegenstand, notiz, konto)` schreibt in `audit_log`
(Migration 042). Erfasst werden: Anmeldungen, erfolgreich und fehlgeschlagen (bei Fehlschlag mit der
eingegebenen E-Mail), Benutzer anlegen, Passwort zurücksetzen und löschen, Webseiten anlegen und löschen,
Datenbanken anlegen und löschen. Nie gespeichert werden Passwörter oder andere Eingaben.

- Die Ansicht `/ereignisse` ist nur für Administratoren (`admin: true`), seitenweise mit 50 Einträgen.
- Der Planer entfernt einmal am Tag Einträge älter als `audit.keep_days` (Vorgabe 365 Tage).
- Ein Fehler beim Schreiben landet im Fehlerprotokoll, der Vorgang selbst bricht nicht ab.
- Zusätzlich erfasst: Sicherungen anlegen und löschen, Git-Repository verbinden und entfernen, geplante
  Aufgaben anlegen und löschen, FTP- und SSH-Zugänge anlegen und löschen, Zertifikat anfordern, Einstellungen
  einer Webseite und das Paket eines Kontos ändern. Der Eintrag steht jeweils direkt vor der Erfolgsmeldung.
- Noch nicht erfasst: Dateien hochladen und ändern, Wiederherstellungen, Fehlversuche der Zwei-Faktor-Abfrage,
  Änderungen an Plänen und Servereinstellungen. Wer das ergänzen will, ruft `AuditLog::record()` an der
  Stelle auf, an der der Vorgang erfolgreich war.

## Geplante Aufgaben

Sernuvio plant selbst, statt in die Crontab zu schreiben. In der System-Crontab steht **eine**
Zeile, alles Weitere steht in der Datenbank:

```
* * * * * www-data /usr/bin/php /pfad/zu/sernuvio/bin/scheduler.php
```

Das kostet einen Eintrag bei der Installation und bringt dafür Verlauf mit Ausgabe, Dauer und
Rückgabewert, einen Schalter zum Anhalten und einen Knopf für den Sofortstart. Fehlt die Zeile,
sagt die Oberfläche das deutlich und zeigt sie zum Kopieren an; erkannt wird das am Lebenszeichen,
das der Planer bei jedem Takt in `storage/cron/heartbeat` schreibt.

**Zwei Arten von Aufgaben, mehr nicht:**

| Art | Was läuft | Grenze |
|---|---|---|
| `script` | eine `.php`-Datei im Dokumentenverzeichnis, mit der PHP-Version der Webseite | Pfad muss nach dem Auflösen im Dokumentenverzeichnis liegen |
| `url` | eine Adresse der eigenen Webseite | Hostname muss die Domain oder ein weiterer Hostname sein, kein eigener Port |

Eine freie Befehlszeile gibt es **nicht**, und das ist der Kern des Entwurfs: wer Aufgaben anlegen
darf, kann damit nichts, was er nicht ohnehin über eine hochgeladene PHP-Datei könnte. Die
Einschränkung bei `url` verhindert, dass die Oberfläche als Umweg zu fremden oder internen Diensten
dient (`169.254.169.254`, `127.0.0.1`, ein Nachbarsystem im LAN).

**Rechte**: wie beim Dateimanager die des Webserver-Benutzers, kein sudo. Deshalb ist der Tab auch
für zugeordnete Benutzer offen, nicht nur für Administratoren.

**Ablauf eines Takts** (`bin/scheduler.php`):

1. Sperrdatei greifen (`flock`), sonst beenden. Ein langer Lauf blockiert den nächsten Takt nicht,
   er lässt ihn aus.
2. Hängende Läufe freigeben, die älter als `cron.stale_after_minutes` sind — etwa nach einem
   Neustart des Servers.
3. Fenster bestimmen: vom letzten Lebenszeichen bis jetzt, höchstens `cron.catch_up_minutes`.
   Lief der Planer eine Weile nicht, wird nachgeholt — aber je Aufgabe nur **einmal**, auch wenn
   mehrere Termine im Fenster lagen.
4. Jede eingeschaltete Aufgabe aktiver Webseiten prüfen, Treffer ausführen.
5. Lebenszeichen schreiben.

Belegt wird eine Aufgabe über `UPDATE … WHERE id = ? AND running_since IS NULL`. Die Bedingung
steht in der Abfrage, nicht davor: zwei Planer, die sich überholen, starten dieselbe Aufgabe nicht
zweimal.

**Zeitpläne** versteht `Core/CronExpression`: fünf Felder, dazu `*`, Listen, Bereiche, Schritte,
Monats- und Wochentagsnamen sowie `@daily` und Verwandte. Die Eigenheit von cron ist übernommen:
sind Tag **und** Wochentag eingeschränkt, reicht **eines** von beiden. `nextRun()` sucht tageweise,
nicht minütlich, sonst bräuchte „29. Februar" Millionen Schritte.

**Zeiten** in den Cron-Tabellen sind Ortszeit des Servers, nicht UTC: wer „3 Uhr" einträgt, meint
drei Uhr nachts. Die Zeitzone steht in der Oberfläche, damit das eindeutig ist, und lässt sich über
`cron.timezone` festlegen.

**Grenzen**: `cron.timeout` beendet einen Lauf hart (Status `timeout`), `cron.max_output_bytes`
kürzt die Ausgabe, `cron.keep_runs` hält den Verlauf kurz, `cron.max_tasks_per_website` deckelt
die Zahl der Aufgaben.

## Benachrichtigungen

Zwei Auslöser, beide per E-Mail über SMTP. Der Versand liegt in `Core\Mailer`, ohne fremde Bibliothek.

| Auslöser | Wann geprüft | Klasse |
|---|---|---|
| Schwellwerte des Servers (CPU, Arbeitsspeicher, Platte) | nach jeder Messung, im Planer und in `bin/monitor.php` | `Core\NotificationManager::checkServer()` |
| Geplante Aufgabe fehlgeschlagen (`failed`, `timeout`) | nach jedem Lauf in `fuehreAus()` | `Core\NotificationManager::taskFinished()` |

- **Nur beim Wechsel.** Überschreiten schickt eine Meldung, Unterschreiten eine Entwarnung. Der Zustand
  steht in `notification_state`. Scheitert der Versand, bleibt der Zustand unverändert, damit der nächste
  Takt es erneut versucht. Bei Aufgaben kommt die Entwarnung still, ohne Mail.
- **Einstellungen** in `notification_settings` (eine Zeile). Das Kennwort wird mit `Crypto::encrypt()`
  gespeichert, nie angezeigt. Ein leeres Kennwortfeld beim Speichern lässt das bisherige stehen.
- **Verschlüsselung** `starttls`, `ssl` oder `none`. Die Zertifikatsprüfung ist immer an. Anmeldung mit
  AUTH PLAIN oder LOGIN, je nachdem, was der Server anbietet.
- **Oberfläche:** `/settings/system/notifications`, nur Administratoren, mit Testmail-Knopf.
- Der Versand läuft synchron im Planer, pro Mail höchstens 15 Sekunden Wartezeit. Fehler gehen nur ins
  `error_log`, nie in eine Antwort an den Browser.
- Texte: `notifications.*` in allen drei Sprachdateien.

## Spieleserver (Pterodactyl)

Sernuvio verwaltet den laufenden Spieleserver-Betrieb unter `/games`. Das Pterodactyl-Panel mit
Datenbank und Job-Queue sowie Wings auf den Spielhosts bleiben die Dienste hinter der Oberfläche.

- Klassen: `Core\PterodactylClient` (HTTP mit curl, TLS-Prüfung an, keine Weiterleitungen),
  `Core\GameServerManager` (Einstellungen, Eggs, Anlegen), `Core\GameOperations` und
  `GameOperationController` (Verwaltung). Die Application-API legt Server an, ändert Limits
  und löscht Server. Die Client-API listet auch vorhandene Spieleserver des eingetragenen
  Besitzerkontos und liefert Laufzeitdaten und Aktionen. Beide Schlüssel sind serverseitig
  verschlüsselt gespeichert. Beim Wechsel der Panel-Adresse werden vorhandene Schlüssel
  verworfen, beim Wechsel des Besitzers der Client-Schlüssel.
- Anlegen: Egg und seine Standardwerte laden, dann `POST /api/application/servers`. Im Formular
  lädt Sernuvio die Spielhosts des eingestellten Pterodactyl-Standorts und zeigt je Host die laut
  Panel noch zuweisbare Menge an RAM und Plattenplatz. Im Wartungsmodus vorhandene Hosts sind
  gesperrt. Bei automatischer Wahl nutzt Pterodactyl weiterhin `deploy` mit Standort und Portbereich.
  Bei einer manuellen Wahl prüft Sernuvio Standort, Wartungsstatus und Kapazität erneut. Die Anfrage
  verwendet `allocation.default` mit einem aktuell freien Port dieses Hosts im eingestellten Bereich.
  Der API-Schlüssel benötigt für die Auswahl Leserechte auf Knoten und Portzuweisungen. Die lokale
  Sperre `storage/game-create.lock` lässt jeweils nur einen Anlageauftrag aus Sernuvio zu. Die
  Anfrage baut `GameServerManager::payload()`, eine reine Funktion ohne Netzzugriff.
- Unter **Pakete → Paket → Funktionen** schaltet `games` die Anlage für Konten mit diesem Paket
  frei. Unter **Benutzer → Konto → Funktionen** kann ein Administrator die Anlage ausdrücklich
  erlauben, sperren oder vom Paket erben lassen. `GameQuota` summiert die zugeteilte Anzahl, den
  Arbeitsspeicher, den Speicherplatz und die CPU-Prozente aller Server eines Kontos. Einzelwerte
  im Benutzerprofil überschreiben die entsprechenden Paketwerte. Standard sind ein Server,
  1024 MB RAM, 3072 MB Speicherplatz und 100 % CPU. `0` hebt die jeweilige Kontingentgrenze auf.
  Kunden wählen das Spiel und die Ressourcen. Pterodactyl wählt den Spielhost am konfigurierten
  Standort. Pro Kundenserver gelten mindestens 256 MB RAM, 512 MB Speicher und 1 % CPU.
- `029_game_quotas.sql` ergänzt Paket- und Benutzergrenzen, Kundenbesitzer und Panel-UUID in
  `game_servers` sowie `game_provisions` für offene Anlagen. Bestehende Anmeldungen und Pakete
  erhalten die Funktion erst bei einer ausdrücklichen Freigabe. Bisherige Server bleiben dem
  administrativen Bestand zugeordnet. `/games` zeigt Kunden ausschließlich eigene Einträge.
  Spieladressen aus der Client-API werden gegen die Panel-UUID und die Server-ID geprüft.
  `/games/create` und `/games/retry` prüfen die Kontofreigabe. Mutationen verlangen CSRF.
  Kunden verwalten ihre eigenen Server: Status, Start/Stopp, Konsole, Dateien, Sicherungen, Startparameter, Zeitpläne, Einstellungen und Löschen. `GameOperationController::authorize()` prüft vor jeder Aktion, ob das Konto den Server besitzt. Netzwerkänderungen, Neuinstallation und die Pterodactyl-Verbindungsdaten bleiben Administratoren vorbehalten. Limits prüft `GameQuota` weiterhin.
- Unter `storage/game-create.lock` prüft die Anwendung das aktuelle Konto und seine Kontingente.
  Vor dem API-Aufruf reserviert sie die Ressourcen mit einer eindeutigen `external_id`.
  Bei unklarem Ergebnis prüft die Wiederaufnahme dieselbe ID bei Pterodactyl, bevor sie eine
  Anfrage erneut sendet. Lokaler Eintrag und Freigabe der Reservierung laufen in einer
  Datenbanktransaktion. Limitänderungen für Kundenserver prüfen und aktualisieren dieselbe
  Zuteilung. Eine erfolgreiche Löschung über Sernuvio gibt die Ressourcen wieder frei.
- Am 25. November 2026 wurde das vollständige Sernuvio-Release mit `029_game_quotas.sql`
  auf Hauptserver, Frankfurt 2, ZAP-Hosting Deutschland und ZAP-Hosting Finnland installiert.
  Jede Instanz erhielt vor offenen Migrationen eine mit `PRAGMA quick_check` geprüfte
  SQLite-Sicherung unter `/var/lib/sernuvio-rollouts/game-quota-schema.*/panel.sqlite`.
  Nach dem Austausch wurden auf allen vier Instanzen das Panel mit HTTP 200, der
  Migrationsstand, das neue Kontingentschema und der aktive Wings-Dienst geprüft.
  Die Paketfreigabe und die vier Kontingentfelder erschienen im Browser am Hauptpanel.
- **Verwalten** öffnet Status, Auslastung, Spieladresse und Start/Stopp/Neustart. Die Live-Konsole
  erhält je Spieleserver einen kurzlebigen Wings-Token. Browser und Download-Anfragen verwenden
  nur die erwartete TLS-Adresse des eigenen Spielhosts. In Wings `allowed_origins` um die exakte
  HTTPS-Origin von Sernuvio inklusive abweichendem Port ergänzen. Der Standard-CSP erlaubt auf
  der Konsolenseite genau dessen WSS-Origin. Eine individuell konfigurierte CSP muss diese Origin
  selbst enthalten.
- Dateien lassen sich hochladen, herunterladen, als UTF-8 bearbeiten, umbenennen, entpacken und
  löschen. Es gibt Sicherungen mit Wiederherstellung, Sperre und Download für den Wings-Speicher.
  Wiederherstellung überschreibt vorhandene Dateien aus dem Archiv und lässt zusätzliche Dateien
  liegen. Neue Server beginnen mit drei Sicherungsplätzen. Das Limit lässt sich je Server ändern.
- Startparameter, Name, CPU/RAM/Speicher, Spielports und Zeitpläne lassen sich im selben Bereich
  verwalten. Pterodactyl-Optionen und Limits bestimmen, ob zusätzliche Ports angelegt werden
  können. Neue Zeitpläne erhalten einen Neustart, eine Sicherung oder einen Spielbefehl. Beim
  Anlegen bleibt der Zeitplan pausiert, bis die Aktion gespeichert wurde. Serverlöschung verlangt
  den exakten Namen. Knoten und neue Spielvorlagen werden in Pterodactyl eingerichtet.
- Der Hauptserver erhielt die Verwaltung und `028_game_client_key.sql` nach einer geprüften
  SQLite-Sicherung. Ein HTTPS-Testdienst prüfte die API-Aufrufe und das Rendern aller Reiter.
  Am 25. November 2026 wurde der separate Client-Schlüssel des eingestellten Besitzerkontos
  verschlüsselt hinterlegt. Er akzeptiert nur die öffentliche Hauptserver-Adresse und den lokalen
  Zugriff über `127.0.0.1`. Alle vier Wings-Knoten akzeptieren die exakte Sernuvio-Origin
  `https://194.62.29.8:8443`. TLS und die Origin-Antwort wurden auf allen vier Knoten geprüft.
  Beim laufenden Vanilla-Minecraft-Server auf ZAP Deutschland wurden die WebSocket-Anmeldung
  der Live-Konsole und das Laden aller Verwaltungsreiter im Browser bestätigt.
- Pterodactyl verwendet für die Integration weiterhin das Dienstkonto aus `owner_user_id`.
  Kundenbesitzer und deren Kontingente werden auf dem Sernuvio-Hauptserver geführt.
- Die Live-Prüfung am 25. November 2026 bestätigte 14 Spielvorlagen und vier Spielhosts im
  Installationsformular. Sernuvio kann auf jedem Host einen freien Port für eine passende
  Anforderung ermitteln. Der bestehende IP-beschränkte API-Schlüssel erhielt Leserechte auf
  Knoten und Portzuweisungen.

## Installation der Spieleserver

`install.sh` installiert das Pterodactyl-Panel und Wings auf Wunsch. Auf bestehenden Hosts führt
`--games-only` die gewählten Spieleserver-Schritte direkt aus. Die Pakete kommen aus den Paketquellen
des Servers, Panel und Wings aus den offiziellen GitHub-Releases.

- `--with-game-panel --game-panel-host=<Hostname> --game-panel-email=<E-Mail>` richtet ein zentrales
  Panel mit eigener MariaDB-Datenbank, Redis und eigenem PHP-FPM-Pool ein. Cron und `pteroq` laufen
  unter `pterodactyl`. Apache oder nginx liefern den HTTPS-vHost mit Zertifikat per Certbot-Webroot
  aus. Die Zugangsdaten stehen unter `/etc/sernuvio/game-panel.env` mit Modus `0600`. Das Konto
  heißt `admin`. Der Anwendungsschlüssel wird vor der ersten Artisan-Ausführung erzeugt und bei
  Wiederholungen beibehalten. Das Programmverzeichnis gehört root, `.env` und Laravel-Laufzeitordner
  gehören dem Dienstkonto.
- `--with-game-node` installiert Docker und das passende Wings-Binary für AMD64 oder ARM64.
  `--game-node-host=<Hostname> --game-node-email=<E-Mail>` richtet auf einem bestehenden
  Sernuvio-Webserver ein Zertifikat für den Knoten ein. Die Verbindungsdaten kommen vom zentralen
  Panel. `--game-node-panel=<HTTPS-Adresse> --game-node-token-file=<Datei> --game-node-id=<ID>`
  lädt die Konfiguration. Die Token-Datei gehört root und hat Modus `0400` oder `0600`. Ein
  konfigurierter Knoten startet mit `wings.service`. Vorhandene Konfigurationen werden übernommen.
  Der Installationslauf mit eigenem TLS-Host legt einen Certbot-Hook an, damit ein laufendes Wings
  sein erneuertes Zertifikat übernimmt.
- Jeder Knoten hat einen eigenen öffentlichen DNS-Namen und freie Ports für Wings, SFTP und die
  Spiele. Knoten desselben Pterodactyl-Standorts können sich einen in Sernuvio konfigurierten
  Portbereich teilen. Pterodactyl wählt bei der Anlage einen verfügbaren Knoten und Port.
- Application-API-Schlüssel und Client-API-Schlüssel werden in Sernuvio unter `/games` mit
  Panel-Adresse, Pterodactyl-Besitzer-ID und Standort hinterlegt. Der Client-Schlüssel muss zum
  eingetragenen Besitzerkonto gehören. Beide Schlüssel nach Möglichkeit auf die IP des
  Sernuvio-Hauptservers beschränken.

### Spieleserver-Verbund vom 25. November 2026

Das zentrale Pterodactyl-Panel läuft am Hauptserver unter `https://games.brueser.eu`.
Die Sernuvio-Datenbank wurde vor `027_game_servers.sql` gesichert. Sernuvio verwendet einen auf
seine Adresse begrenzten Application-API-Schlüssel, den `GameServerManager::saveSettings()`
verschlüsselt speichert. Das Pterodactyl-Panel authentifiziert den Hauptknoten
`wings-main.brueser.eu:8080` über HTTPS. Auf diesem Knoten sind 512 MiB RAM und 4 GiB Plattenplatz
für Spiele eingetragen. Der Standort `Sernuvio` hat dort 101 zugewiesene Spielports (25565–25665).

Docker und Wings laufen auf allen vier Hosts. Netcup CloudDNS veröffentlicht für `brueser.eu`
folgende zusätzlichen A-Einträge mit der Standard-TTL der Zone. Google Public DNS und Cloudflare
haben die drei Adressen bestätigt.

| Name | IPv4 | RAM / Plattenplatz für Spiele |
|---|---|---|
| `wings-frankfurt.brueser.eu` | `147.189.175.28` | 1536 MiB / 8 GiB |
| `wings-de.brueser.eu` | `134.255.234.72` | 3072 MiB / 16 GiB |
| `wings-fi.brueser.eu` | `88.214.58.15` | 3072 MiB / 6 GiB |

Das zentrale Panel hat sich bei allen vier Wings-Knoten auf Port 8080 über HTTPS authentifiziert
und ihre Systemdaten abgerufen. Jeder Knoten hat im Standort `Sernuvio` 101 Spielport-Zuweisungen
(25565–25665). Der Certbot-Deploy-Hook `sernuvio-wings` lädt den Dienst nach der Erneuerung
seines Zertifikats neu.

## Git

Von einem entfernten Repository holen und veröffentlichen. Bewusst kein Arbeitsplatz: kein Commit,
kein Push, keine Arbeitskopie im Dokumentenverzeichnis.

```
<vhost_root>/<domain>/git/repo.git   nackter Klon, außerhalb des Dokumentenverzeichnisses
<Zielverzeichnis>                    die veröffentlichten Dateien, ohne .git
```

Veröffentlicht wird mit `git --git-dir=… --work-tree=<ziel> checkout --force <commit> -- .`.
Deshalb landet kein `.git` im Dokumentenverzeichnis — bei Apache wäre es über das Netz lesbar,
weil `<FilesMatch "^\.">` nur Dateinamen trifft, nicht Verzeichnisse.

Bei extern verwalteten vHosts prüft man nach einem erfolgreichen Git-Auftrag zusätzlich
`DocumentRoot` (Apache) oder `root` (nginx) in der aktiven Konfiguration. Das Git-Ziel und
der Dateimanager verwenden die in Sernuvio gespeicherten Pfade. Der Webserver liefert aus
seinem eigenen konfigurierten Verzeichnis. Bei einer Umstellung bleiben das bisherige
Verzeichnis und eine Kopie der vHost-Konfiguration als Rückfallmöglichkeit erhalten.

**Löschen beim Veröffentlichen**: Checkout entfernt nichts. Darum wird vorher
`git diff --no-renames --diff-filter=D --name-only` zwischen dem zuletzt veröffentlichten und dem
neuen Commit gelesen und genau diese Pfade werden im Ziel entfernt. Dateien, die nie im Repository
standen — Uploads, `.env` — bleiben liegen. Jeder Pfad wird vor dem Löschen geprüft: relativ, ohne
`..`, nach dem Auflösen noch im Ziel; symbolische Verweise werden gelöscht, nicht verfolgt.

**Rechte**: alles läuft mit den Rechten des Webserver-Benutzers, wie der Dateimanager. Kein sudo,
kein Helfer: Git braucht hier keine Sonderrechte. Der Arbeiter ist `bin/git-worker.php`, die
Oberfläche startet ihn abgekoppelt; er lässt sich auch aus einem Cronjob aufrufen.

Mit `--update-all` legt der Arbeiter für jede Verbindung, die schon einen Klon hat, selbst einen
`update`-Auftrag an — für einen Cronjob.

**Aufträge** liegen wie bei PHP und Zertifikaten unter `storage/git-jobs/` und enthalten **nur**
Aktion und Repository-Nummer. Adresse, Branch, Ziel und Zugangsdaten holt der Arbeiter selbst aus
der Datenbank. Erlaubt sind `clone`, `fetch`, `deploy`, `update`; `clone` und `update` veröffentlichen
anschließend. Auftragsnummern müssen auf `[0-9]{8}-[0-9]{6}-[0-9a-f]{6}` passen, sonst wird nichts
belegt — eine untergeschobene Auftragsdatei bleibt wirkungslos.

**Zugang**, drei Varianten, je Repository wählbar:

| Variante | Transport | Gespeichert wird |
|---|---|---|
| `none` | https oder ssh | nichts |
| `token` | nur https | Token, verschlüsselt |
| `key` | nur ssh | privater Schlüssel, verschlüsselt; öffentlicher im Klartext |

Der Token wandert nie in die Adresse (sonst stünde er in `.git/config`) und nie in die Befehlszeile.
Git fragt über `GIT_ASKPASS` nach, ein kurzes Skript antwortet aus einer Umgebungsvariablen. Der
private Schlüssel liegt nur für die Dauer des Aufrufs als Datei mit 0600 im Arbeitsverzeichnis und
wird danach überschrieben und gelöscht. `known_hosts` steht in `storage/git-run/`, mit
`StrictHostKeyChecking=accept-new`: beim ersten Verbinden wird der Serverschlüssel gemerkt, eine
spätere Änderung bricht ab.

**Prüfungen vor jedem Aufruf**:

- Adresse: nur `https://`, `ssh://` und `git@host:pfad`. Kein `git://`, kein `file://`, kein `ext::`
  (das kann beliebige Befehle starten), keine Zugangsdaten in der Adresse, kein führendes `-`
  (sonst liest Git sie als Option, etwa `--upload-pack=<befehl>`). Hostnamen ohne Punkt und
  IP-Adressen sind erlaubt, damit ein eigenes GitLab im LAN erreichbar bleibt.
- Branch: `^[A-Za-z0-9][A-Za-z0-9._/-]*$`, ohne `..`, ohne `.lock`, höchstens 100 Zeichen.
- Ziel: das Dokumentenverzeichnis der Webseite oder ein Pfad im Ordner der Webseite. Nie der Klon
  selbst. Das Dokumentenverzeichnis zählt auch dann, wenn es anderswo liegt — bei Bestandsseiten
  ist das üblich, und der Dateimanager schreibt ohnehin schon dorthin.
- Jeder Aufruf mit `protocol.allow=never` plus Positivliste für https und ssh, mit
  `core.hooksPath=/dev/null` (keine Hooks aus dem Repository), ohne Credential-Helper,
  `GIT_TERMINAL_PROMPT=0`, ohne System- und Benutzerkonfiguration.
- Argumente gehen als Liste an `proc_open`, nie durch eine Shell. Netzwerkaufrufe haben eine Frist
  (`probe_timeout` im Dialog, `job_timeout` im Hintergrund), danach wird der Prozess beendet.
- Ausgaben werden vor dem Anzeigen von Zugangsdaten befreit (`scrub`).

**Submodule** werden nicht unterstützt: ein nackter Klon holt sie nicht, und der Checkout füllt sie
nicht. Das ist gewollt, ein Submodul kann auf einen fremden Transport zeigen.

## Sicherungen

Eine Sicherung ist **genau eine Datei**. Im Archiv liegen nebeneinander:

```
manifest.json      Herkunft, Zeitpunkt, Inhalt
databases/*.sql    je Datenbank ein Abzug
<httpdocs>/…       das Dokumentenverzeichnis, unter seinem eigenen Namen
```

Dadurch lässt sich ein Archiv auch ohne Sernuvio auspacken und lesen. Gebaut wird es mit **einem**
`tar`-Aufruf, der zweimal das Verzeichnis wechselt (`-C`): erst der Arbeitsordner mit Manifest und
Abzügen, dann das übergeordnete Verzeichnis des Dokumentenverzeichnisses. So stehen keine absoluten
Pfade im Archiv.

**Wo die Archive liegen**: in `storage/backups/<website-id>/`, also **außerhalb** des Ordners der
Webseite. Drei Gründe: sonst landete jede Sicherung in der nächsten, der Dateimanager käme heran,
und ein versehentlich geleertes Dokumentenverzeichnis nähme die Sicherungen mit. Der Ordnername ist
die ID, nicht die Domain — die kann sich ändern.

**Nur für Administratoren.** Anders als die Aufgaben oder der Dateimanager: im Archiv stecken die
Datenbankabzüge, und Einspielen überschreibt den laufenden Stand.

**Zugangsdaten**: `mysqldump` und `mysql` bekommen Benutzer und Passwort über eine
`--defaults-extra-file` mit 0600, die danach gelöscht wird. Nie über die Befehlszeile — Argumente
stehen in der Prozessliste und wären für jeden Benutzer des Servers sichtbar.

**Einspielen** (`BackupManager::restore`):

| | Verhalten |
|---|---|
| Dateien | werden über den Bestand gelegt; Neueres bleibt liegen, außer „Verzeichnis vorher leeren" ist gesetzt |
| Datenbanken | vollständig ersetzt (`--add-drop-table` im Abzug) |
| Fremde Datenbanken | werden **übersprungen**: eingespielt wird nur, was heute noch zu dieser Webseite gehört |
| Fremde Archive | abgewiesen, die `website_id` im Manifest muss stimmen |

Wurde am Ende keine einzige Datenbank eingespielt, gilt der Vorgang als **fehlgeschlagen**. Sonst
stünde „Fertig" da, obwohl nichts passiert ist.

**Ein Vorgang je Webseite**, über eine `flock`-Sperrdatei in `storage/backup-run/`. Sichern und
Einspielen gleichzeitig ergäbe ein Archiv aus zwei Zuständen. Die Oberfläche fragt die Sperre nur
ab (`isRunning()`), gehalten wird sie vom Arbeiter.

**Ablauf**: die Oberfläche legt eine Zeile in `backup_jobs` an und startet `bin/backup.php --job=<id>`
abgekoppelt — ein großes Archiv zu schreiben dauert, so lange soll keine Seite warten. Der Arbeiter
trägt Ergebnis und Meldung in dieselbe Zeile ein; der Tab frischt sich über `data-sv-poll` selbst
auf, solange etwas läuft. Hat sich ein Arbeiter verabschiedet, räumt der nächste Takt des Planers
den Vorgang weg (`releaseStaleJobs`), damit nicht für immer „läuft" dasteht.

**Zeitplan**: bewusst **keine** zweite Cron-Schreibweise. Je Webseite nur `täglich`, `wöchentlich`
oder aus (`websites.backup_schedule`), die Uhrzeit steht in `backups.hour`. Fällig heißt: die
Stunde ist erreicht und seit dem letzten erfolgreichen Lauf ist der Tag (bzw. die Woche)
vergangen — dadurch wird am selben Tag nachgeholt, wenn der Server zur fraglichen Stunde aus war.
Der Planer stößt **höchstens eine** Sicherung je Takt an.

**Aufbewahrung**: `websites.backup_keep` (Vorgabe `backups.keep`). Nach jedem erfolgreichen Lauf
fällt weg, was darüber hinausgeht — erst die Datei, dann der Eintrag. Beim Senken des Werts in der
Oberfläche ebenso, sofort.

## Leistungsanzeige

Zwei Quellen, beide ohne Sonderrechte und ohne fremde Programme:

| Was | Woher | Klasse |
|---|---|---|
| CPU, Last, Speicher, Swap, Prozesse, Laufzeit | `/proc` | `Core\SystemMetrics` |
| Platte | `disk_free_space` auf `vhost_root` | `Core\SystemMetrics` |
| Netzdurchsatz | `/proc/net/dev`, Differenz zweier Messungen | `Core\SystemMetrics` |
| Traffic und Anfragen je Webseite | das Zugriffsprotokoll des vHosts | `Core\MonitorManager` |

Auf Systemen ohne `/proc` liefern die Methoden `null` statt zu scheitern; die Oberfläche zeigt dann
„nicht messbar" statt einer erfundenen Zahl.

**CPU und Netz brauchen einen Vergleich über die Zeit**, deshalb gibt es sie zweimal:
`instant()` misst in diesem Prozess über ein kurzes Fenster (Vorgabe 0,2 s) — das ist die
Momentaufnahme oben auf der Seite. `sinceLast()` vergleicht mit der letzten gespeicherten Messung
und schreibt den Zustand fort — das ist der Verlauf, den der Planer alle `monitor.sample_minutes`
Minuten in `metric_samples` ablegt. Nach einem Neustart laufen die Zähler bei null wieder los; eine
Differenz, die kleiner als null oder älter als ein Tag ist, wird verworfen statt umgedeutet.

Bei eingerichteter Server-Synchronisierung zeigt **Leistung** den lokalen Server und alle
bekannten Gegenstellen in einer gemeinsamen Übersicht. Jede Zeile zeigt CPU, RAM, Speicherplatz
und Netzwerk. Die aufklappbaren Details enthalten Messzeitpunkt, weitere Werte und Dienste. Der
Serververgleich nutzt dieselben normalisierten Messfelder wie der Austausch in `Core\SyncStatus`.
Für entfernte Server gelten dessen bestehende Fristen für aktuelle und veraltete Messwerte.
Der Messknopf, die Verlaufsdiagramme und der Webseiten-Traffic beziehen sich auf den lokalen Server.

Die Startseite zeigt Administratoren bei aktivierter Leistungsanzeige eine Kurzfassung.
`Core\ServerOverview` kombiniert die lokale Momentaufnahme mit den zwischengespeicherten
Sync-Messwerten. In die Summen gehen nur aktuelle, für die jeweilige Kennzahl vollständige
Messungen ein. Die CPU-Auslastung ist nach Kernzahl gewichtet. RAM und Platz auf dem Dateisystem
des Webseitenverzeichnisses werden über die Server addiert. Gemeinsam eingehängte Dateisysteme
können dabei mehrfach in die Summe eingehen. Die Übersicht nennt die Anzahl der berücksichtigten
Server. In der Serverliste und unter **Mögliche Engpässe** wird Auslastung ab 75 Prozent als hoch
und ab 90 Prozent als kritisch markiert. Die Markierungen beziehen sich auf eine Momentaufnahme.

**Traffic wird fortlaufend gezählt, nicht neu berechnet.** Je Webseite steht in
`storage/monitor/traffic-<id>.json`, bis wohin gelesen wurde; gezählt wird nur das Neue. Das kostet
auch bei einem Protokoll von hundert Megabyte nichts. Eine angefangene letzte Zeile bleibt liegen,
sie ist beim nächsten Durchgang vollständig. Wird die Datei kleiner (logrotate), wird der Rest aus
`access.log.1` noch mitgenommen, bevor die Marke auf null geht — sonst fehlte der Traffic zwischen
der letzten Messung und der Drehung. Der Tag kommt aus der Protokollzeile, nicht von der Uhr:
nachgeholte Zeilen landen am richtigen Tag.

**Kurven ohne JavaScript-Bibliothek.** `Core\Chart` erzeugt SVG: `lines()`, `bars()`, `spark()`.
Farben kommen über CSS-Variablen, dadurch stimmen sie im hellen wie im dunklen Modus; die Größe
über `viewBox`. Ein `null` in den Werten unterbricht die Linie, statt sie auf null zu ziehen — eine
Messung, die es nicht gab, ist nicht dasselbe wie eine Messung mit dem Wert null. Der Controller
verdichtet vorher auf höchstens 180 Punkte (Mittelwert je Gruppe), sonst zeichnete eine Woche
zweitausend Striche.

## Pakete

Benannte Kontingente für ein **Konto**. Die sechs Quoten aus dem nächsten Abschnitt hängen an der
Webseite und beantworten „wie viel in dieser hier"; ein Paket hängt am Konto und beantwortet die
Frage davor: „wie viel darf dieser Kunde insgesamt".

**Paket und Rolle sind getrennt.** Die Rolle sagt, was jemand darf, das Paket nur, wie viel.
Administratoren bekommen kein Paket — `PlanManager::planOf()` gibt für sie immer `null` zurück,
und `UserController::assignPlan()` lehnt die Zuweisung ab. Ohne Paket gibt es keine Grenze.

Ein Paket hat zwei Gruppen von Zahlen, und der Unterschied ist der ganze Punkt:

| Gruppe | Spalten | Wirkung |
|---|---|---|
| Grenzen je Konto | `max_websites`, `max_databases`, `max_credentials`, `max_tasks`, `max_disk_mb`, `max_traffic_mb` | gelten **jetzt**, über alle Webseiten des Kontos summiert |
| Vorgaben je Webseite | `site_disk_mb`, `site_db_mb`, `site_traffic_mb`, `site_databases`, `site_credentials`, `site_tasks` | werden beim Anlegen **einmal kopiert** in die `quota_*`-Spalten der Webseite |

Die zweite Gruppe ist eine Vorlage, keine Fernsteuerung. Eine spätere Korrektur am Paket
verschiebt nicht rückwirkend die Grenzen laufender Webseiten — sonst änderte ein Tippfehler in
einem Formular stillschweigend die Bedingungen von Kunden, die längst produktiv sind. Wer eine
einzelne Webseite nachjustieren will, tut das weiterhin unter **Verbrauch**.

0 heißt überall: keine Grenze.

### Mail-Kontingente

Fünf Werte, im Paket (0 = keine Grenze) und je Benutzer überschreibbar (NULL = aus dem Paket), wie die
Spieleserver-Grenzen; Migration 050, `Core\MailQuota`:

| Feld | Bedeutung |
|---|---|
| `max_mail_domains`, `max_mailboxes`, `max_mail_aliases` | Anzahl über alle Mail-Domains des Kontos |
| `max_mail_storage_mb` | Summe der **vergebenen** Postfachgrößen, nicht des Inhalts |
| `mailbox_quota_mb` | Größe neuer Postfächer und Obergrenze für jedes einzelne |

- **Wem eine Mail-Domain zählt:** dem Besitzer der Webseite, die sie als Domain oder Alias trägt
  (`OwnershipRepository::ownerOfDomain`). Ohne Besitzer oder bei einem Administrator zählt sie nirgends.
- **Gezählt wird die vergebene Größe**, sonst ließe sich der Speicher verteilen, solange die Postfächer leer
  sind. Folge: Mit Speichergrenze gibt es kein unbegrenztes Postfach mehr. Ein neues Postfach bekommt
  `mailbox_quota_mb`, gedeckelt durch den freien Speicher (`MailQuota::newMailboxSize`); ist nichts mehr
  frei, wird es nicht angelegt.
- **Wer die Größe ändert:** der Administrator immer, der Kunde nur, wenn für sein Konto überhaupt eine
  Mail-Grenze gilt (`MailQuota::limited`) — ohne Grenzen könnte er sich sonst unbegrenzt machen. Beide
  bleiben in den Grenzen des Kundenkontos (`sizeProblem`); mehr gibt es über die Werte am Benutzer.
  Verkleinern geht immer, auch über der Grenze (wie „Herabstufen geht immer").
- Geprüft in `MailController` bei Domain, Postfach und Alias (`anzahlPruefen`) und bei der Größe. Die
  Regeln selbst sind rein (`countProblem`, `newMailboxSize`, `sizeProblem`) und in `tests/run.php` geprüft.
- Oberfläche: Paketformular und Benutzerseite (`templates/mail/quota-fields.php`, `POST /users/{id}/mail-limits`),
  Kunden sehen auf der Mail-Seite Balken, sobald eine Grenze gilt. Bestehende Pakete stehen nach der
  Migration auf 0, ändern also nichts, bis man Werte einträgt.
- Geprüft über die echte Oberfläche (PHP-Server, SQLite): zweite Domain, viertes Postfach und zweiter Alias
  abgelehnt, drittes Postfach bekam nur den Rest (200 statt 400 MB), Vergrößern über die Größe je Postfach
  und auf 0 abgelehnt, Verkleinern angenommen, auch der Administrator bleibt in der Grenze.

### Besitzer und Anlage einer Webseite

Vor den Paketen gehörte eine Webseite niemandem; der Zugriff lief ausschließlich über zugewiesene
Zugänge. `websites.owner_id` ergänzt das, ersetzt es aber nicht:

- Der Besitzer sieht die Webseite in seiner Liste — `WebsiteRepository::allForUser()` und
  `findForUser()` prüfen jetzt `owner_id` **oder** einen zugewiesenen Zugang.
- Die Webseite zählt gegen das Paket ihres Besitzers.
- Eine Webseite **ohne** Besitzer verhält sich wie vor der Einführung der Pakete: sie zählt
  nirgends mit und bleibt reine Administratorensache. Bestandswebseiten bleiben deshalb ohne
  Besitzer; die Migration setzt nichts.

Administratoren wählen beim Anlegen einen Besitzer. Benutzer mit einem Paket können selbst leere
Webseiten für ihr Konto anlegen. Die Zuordnung zum Konto und zu dessen Hosting-Server kommt aus
der zentralen Datenbank. Die Anlage setzt keinen DNS-Eintrag voraus. `HostedSite::assertDomainAvailable()`
prüft reservierte Namen sowie bereits erfasste Domains und Aliasse. Bei der Anlage auf einem
Hosting-Knoten prüft der Knoten seine Domains ebenfalls. Für die öffentliche Erreichbarkeit
zeigt die Website-Detailseite anschließend den DNS-Eintrag für den Zielserver an. Das Kontingent
für die Anzahl der Webseiten wird unter einer gemeinsamen Sperre geprüft. Die Vorgaben des Pakets
werden bei der Reservierung in die Webseite kopiert. Ein Wechsel des Besitzers lässt die Quoten
der Webseite unangetastet.

### Zentrale Anmeldung und Hosting-Knoten

Die Migration `020_cluster_hosting.sql` ergänzt `users.hosting_server_id`,
`websites.hosting_server_id`, die eindeutige `websites.hosting_key` und eine Tabelle für bereits
verwendete Auftragskennungen. Für den Rollout wird wie bei anderen offenen Migrationen vorab ein
Sicherungspunkt der Panel-Datenbank angelegt und die Migration angewendet.

Administratoren wählen unter **Benutzer → Hosting-Server** den Hauptserver oder einen dafür
registrierten Sync-Knoten. WireGuard, Website-Sync und Cluster-Login allein fügen keinen Knoten
zur Hosting-Auswahl hinzu. Erst `bin/cluster-hosting.php` hinterlegt dessen öffentliche IP für
DNS und den geprüften TLS-Pin für Hosting-Aufträge. Die Zuordnung wird beim Anlegen in die
Webseite übernommen. Eine spätere Neuzuweisung von Konten mit Webseiten auf dem bisherigen
Server wird abgelehnt, bis die betroffenen Daten gezielt umgezogen wurden.

Ein Server mit Cluster-Login-Zielrolle oder eingerichteten Sync-Empfang ist ein Hosting-Knoten.
Eine gültige Ausstellerkonfiguration kennzeichnet den Hauptserver. Auf Knoten zeigt der
HTTP-Einstieg eine Hinweisseite zur Anmeldung am Hauptserver. Er prüft dabei vor den
Anmelde-, OIDC- und phpMyAdmin-Routen und vor der Wiederverwendung alter Browser-Sitzungen.
Öffentliche Webseiten und die vorhandenen CLI-/Sync-Dienste laufen durch ihre eigenen Einstiegspunkte.

Einrichtung eines Hosting-Knotens auf einer bestehenden WireGuard-/Sync-Verbindung:

1. Ziel und Hauptserver wie unter **Cluster-Anmeldung** mit vertrauenswürdigem Ed25519-Schlüssel
   einrichten. Der Zielserver braucht einen konfigurierten Sync-Empfang und den Websites-
   Isolationshelfer aus `install.sh`.
2. Auf dem Zielserver den öffentlichen TLS-Schlüssel des Panel-Zertifikats lokal verifizieren.
   Für das Standardzertifikat liefert
   `openssl x509 -in /etc/sernuvio/panel/cert.pem -pubkey -noout | openssl pkey -pubin -outform DER | openssl dgst -sha256 -binary | openssl base64 -A`
   die Zeichenfolge für den Pin mit vorangestelltem `sha256//`.
3. Auf dem Hauptserver als root
   `php bin/cluster-hosting.php WIREGUARD-IP ZIELORIGIN OEFFENTLICHE-IP SHA256-PIN [PANEL-PORT]`
   ausführen. Das Kommando speichert den Pin und die öffentliche IP in
   `/etc/sernuvio/cluster-hosting.json` (root und Panel-Gruppe, 0640). Der Server erscheint in
   der Benutzerauswahl, wenn die private IP zur bestehenden Sync-Serverliste passt und die
   Origin zur Ausstellerkonfiguration gehört.

Als Funktionsprüfung eignet sich ein signierter `check-domain`-Auftrag vom Hauptserver mit einer
ungenutzten `.invalid`-Domain. Dabei wird keine Webseite reserviert oder angelegt.

Der Hauptserver speichert bei dezentralem Hosting eine Reservierung ohne lokalen Dateipfad oder
vHost-Verwaltung. Der Zielknoten richtet
Dokumentenverzeichnis, isolierten PHP-Dienst und vHost ein. Er empfängt den Auftrag über
`/_sernuvio/hosting-node` via HTTPS mit fest hinterlegtem öffentlichen TLS-Schlüssel.
Die Nachricht wird getrennt von Browser-Anmeldetokens signiert und bindet Ziel, Inhalt,
Zeitfenster und einmalige Auftragskennung. Der Knoten prüft auch die registrierte private
Absenderadresse. Bei einer abgebrochenen Verbindung kann derselbe Website-Schlüssel
erneut eingerichtet werden. Ein fremder oder bereits zugeordneter Domain-Datensatz wird
dabei nicht übernommen.

Auf der Website-Seite zeigt das Hauptpanel den Zielserver und den A-/AAAA-Eintrag für dessen
öffentliche IP. Reservierte und entfernte Webseiten verwenden dieselbe Detailansicht
`websites/show.php` mit Reitern für Dateien und Datenbanken. Reiter ohne passende Anbindung,
etwa SSL auf einem entfernten Knoten, sind sichtbar und gesperrt. Der Router weist direkte
Aufrufe lokaler Werkzeuge für diese Webseiten zurück. Der Dateimanager führt seine Aktionen
über den signierten Kanal auf dem Knoten aus. Die Zugriffskontrolle lässt Besitzer und
Administratoren zu. Der Knoten beschränkt die Operationen auf die auftragsbezogene Webseite
und ihr isoliertes Dokumentenverzeichnis. Dateiübertragungen sind derzeit auf 8 MiB je Datei
begrenzt. Bei reservierten Webseiten kann der Helfer mit `prepare-files` schon das endgültige
Dokumentenverzeichnis bereitstellen. Der PHP-Dienst und die Webserver-Konfiguration lassen
sich danach erneut einrichten. Die abgelegten Dateien bleiben am selben Pfad.
Die isolierten PHP-Dienste protokollieren über Syslog, da der Journal-Socket unter
`/proc/self/fd/2` nicht als Protokolldatei geöffnet werden kann. Der Helfer setzt den
systemd-Fehlerstatus vor einem erneuten Start zurück.

Besitzer und Administratoren können MySQL-/MariaDB-Datenbanken und verwaltete SQLite-Dateien
bereits vor der Aktivierung anlegen. `HostedDatabases` führt die Operation auf dem zugewiesenen
Server aus. Ein MySQL-Konto hat nur Zugriff auf seine Datenbank. Zugangsdaten erscheinen
auf Anforderung per CSRF-geschütztem POST mit `Cache-Control: no-store`. SQLite-Dateien
liegen außerhalb der Dokumentenwurzel. `022_hosted_databases.sql` hält die Datenbankreservierungen
für die Paketprüfung im Hauptpanel. Ein abgebrochener Auftrag lässt sich mit demselben Namen
wiederholen. Der separate WordPress-Datenbankplatz zählt weiterhin zum Kontingent.

Beim Löschen entfernt der Hosting-Server erst den vHost und legt den isolierten Dienst und
seine SFTP-Zugänge still. Das Hauptpanel entfernt seinen Eintrag nach Bestätigung des Knotens.
Das Webverzeichnis bleibt zur Wiederherstellung erhalten. Vorhandene Datenbanken müssen einzeln
mit Namensbestätigung entfernt werden. SQLite-Dateien samt Journaldateien werden unter
`/var/lib/sernuvio/site-sqlite-archives/` zur Wiederherstellung abgelegt. Bei laufendem PHP
hält der Helfer den Dienst für die Archivierung kurz an. MySQL wird nach Bestätigung aus dem
Datenbankserver gelöscht. Zertifikate, Sicherungen und Git auf entfernten Knoten benötigen
zusätzliche Cluster-Aufträge.

### Wo durchgesetzt wird

**Ein Einstieg, nicht zwei.** `PlanManager::withQuota($website, $dimension, $zusatz)` fragt erst
die Quote der Webseite und dann das Paket des Besitzers; die erste Grenze, die nein sagt, gewinnt.
Beide liefern dieselbe Antwort — leere Zeichenkette oder den Grund als Text. Alle Stellen, die
vorher `QuotaManager::check()` aufgerufen haben, rufen jetzt `withQuota()` auf:

| Stelle | Dimension | Paketgrenze |
|---|---|---|
| Datenbank anlegen | `db_count` | `max_databases` |
| Zugang anlegen | `credentials` | `max_credentials` |
| Aufgabe anlegen | `tasks` | `max_tasks` |
| Dateimanager, Hochladen und Speichern | `disk` | `max_disk_mb` |
| Webseite anlegen | — | `max_websites` (direkt in `WebsiteController`) |

Die Namen unterscheiden sich, weil die Bezugsgröße eine andere ist: `db_count` zählt in einer
Webseite, `databases` über alle Webseiten eines Kontos. Die Zuordnung steht als
`PLAN_FOR_QUOTA` in `PlanManager`. **Neue Prüfstellen gehen über `withQuota()`** — wer direkt
`QuotaManager::check()` aufruft, hebelt die Paketgrenze stillschweigend aus.

Traffic lässt sich nicht blocken, hier so wenig wie bei den Quoten: der Webserver liefert aus,
bevor PHP etwas davon mitbekommt. Überschritten wird er angezeigt, nicht verhindert.

**Herabstufen geht immer.** Ein Paket wird auch dann zugewiesen, wenn das Konto schon mehr belegt,
als es erlaubt — sonst ließe sich ein Kunde nie auf eine kleinere Stufe setzen. Angelegt wird ab
dann nichts mehr, und die Balken stehen rot. Dasselbe gilt fürs Löschen eines Pakets: die Konten
verlieren das Paket, nicht sich selbst und nicht ihre Webseiten.

### Gemessen wird nicht neu

`PlanRepository::usageForUser()` holt alles in **einer** Abfrage über die Webseiten des Kontos.
Die Zählwerte kommen frisch aus der Datenbank, Platz und Traffic aus den Messwerten, die der
Planer für die Quoten ohnehin pflegt. Eine Seite, die sechs Grenzen einzeln nachmisst, wird mit
jedem Kunden zäher.

### In der Oberfläche

**Pakete** in der Seitenleiste (nur für Administratoren): Liste, Anlegen über einen Knopf,
Bearbeiten auf einer eigenen Seite, Löschen mit getipptem Namen — an einem Paket hängen Konten,
und ein Fehlgriff in einer Liste gleichartiger Zeilen ist zu leicht. Zugewiesen wird auf der
Seite des Benutzers; dort stehen auch die Balken und die Webseiten des Kontos.

Die Migration legt **Premium 1, 2 und 3** als Startpunkt an. Sie sind frei umbenennbar, änderbar
und löschbar; wer eigene Stufen will, legt sie in der Oberfläche an.

## Preise und Zahlungen

Angebunden: Preise, Verträge und Rechnungen stehen, Stripe und PayPal rufen ihre API wirklich
auf, und ein Kunde bezahlt unter `/billing` seine eigene Rechnung. Überweisung geht weiter von
Hand.

Ausgeschaltet über `billing.enabled` in `config/app.php`. Solange es aus ist, zeigt die
Oberfläche weder Preise am Konto noch Rechnungen.

### Drei Regeln, die überall gelten

**Beträge sind ganze Cent in `int`.** Niemals Fließkomma, nirgends. `0.1 + 0.2` ist in
Fließkomma nicht `0.3`, und bei Geld fällt das irgendwann jemandem auf die Füße — meistens dem
Kunden, der einen Cent zu viel bezahlt hat, und dann dem Steuerberater. `Money` rechnet
ausschließlich ganzzahlig, auch beim Runden der Steuer (`intdiv` auf `netto * satz + halber
Teiler`).

**Steuersätze stehen in Hundertstel Prozent.** 1900 ist 19,00 %, 810 ist 8,10 %. Damit sind auch
krumme Sätze abbildbar, ohne dafür Fließkomma zu brauchen.

**Preis und Steuersatz werden kopiert, nicht verknüpft.** Beim Abschluss landen sie im Vertrag,
beim Stellen in der Rechnung. Wer morgen das Paket teurer macht, ändert damit nichts an dem, was
gestern vereinbart oder gestellt wurde. Dieselbe Regel wie bei den Quoten einer Webseite — und
hier noch wichtiger, weil ein rückwirkend geänderter Rechnungsbetrag nicht nur ärgerlich, sondern
falsch ist.

### Der Nummernkreis

`invoice_numbers` hält je Jahr die zuletzt vergebene Nummer. Hochgezählt und vergeben wird in
**einer Transaktion** (`InvoiceRepository::issue()`), damit zwei gleichzeitige Rechnungen nie
dieselbe Nummer bekommen und dazwischen keine Lücke entsteht.

Ein **Entwurf verbraucht keine Nummer**. Sie wird erst beim Stellen vergeben — sonst hinterließe
jeder verworfene Entwurf ein Loch, und genau das will ein Prüfer nicht sehen. Zweimal stellen
vergibt keine zweite Nummer, sondern gibt die vorhandene zurück.

**Gestellt ist gestellt.** `InvoiceRepository` hat absichtlich kein `update()`. Es gibt
`markPaid()` und `void()`, und beide ändern nur den Zustand, nie die Beträge. Falsch gestellt
heißt stornieren und neu stellen; eine vergebene Nummer verschwindet nicht wieder aus den
Büchern. Das Format steht in `billing.number_format` und sollte nach dem ersten Beleg nicht mehr
geändert werden.

### Laufzeiten

`Billing::advance()` rückt einen Zeitraum weiter und **klemmt dabei auf den Monatsletzten**. PHP
rechnet den überzähligen Tag sonst weiter: der 31. Januar plus ein Monat wäre der 3. März, der
29. Februar plus ein Jahr der 1. März. Über die Jahre wanderte das Datum damit nach vorn, und ein
Kunde bezahlte irgendwann dreizehn Monate im Jahr.

Gekündigt wird **zum Ende des bezahlten Zeitraums**, nie sofort: bezahlt ist bezahlt. Der Planer
beendet den Vertrag dann, statt ihn zu verlängern, und stellt für gekündigte nichts mehr.

### Zahlungsanbieter

`PaymentGateway` ist nach dem geschnitten, was Stripe und PayPal gemeinsam haben: Bezahlseite
erzeugen, Kunde bezahlt **außerhalb** dieser Anwendung, Anbieter meldet sich über einen Webhook.

**Kartennummern und Bankverbindungen berührt Sernuvio nie.** Wer eine Umsetzung baut, die ein
Kartenfeld in die eigene Oberfläche holt, hat sie falsch gebaut — dann gelten plötzlich die
Regeln von PCI-DSS für diesen Server. Zugangsdaten der Anbieter stehen in
`/etc/sernuvio/payments.json` (Vorlage: `deploy/payments.json.example`), nicht in `config/app.php`:
das liegt im Projektordner und reist in jedem Backup und jedem FTP-Upload mit.

**Gebucht wird, was der Webhook sagt.** Die Rückkehr des Kunden aus dem Bezahlvorgang ist ein
Hinweis, keine Tatsache: Browser schließen sich, Netze brechen ab, und die Adresse lässt sich
tippen.

**Die Signaturprüfung gehört in den Gateway, nicht in den Controller.** Sie ist bei jedem
Anbieter anders — Stripe rechnet lokal mit HMAC, PayPal fragt beim eigenen Server nach. Der
Controller kennt nur den Ablauf drumherum und antwortet nach außen mit 204 oder 400, nie mit
einem Hinweis darauf, was gefehlt hat.

**Doppelte Zustellung wird abgefangen.** `payment_events` merkt sich Anbieter und Ereigniskennung;
`Billing::applyEvent()` steigt aus, wenn die Meldung schon da war. Ohne das würde eine Zahlung
zweimal verbucht, sobald die erste Antwort einmal ausbleibt — und beide Anbieter wiederholen dann.

**Die Adresse der Weiterleitung wird geprüft.** `Response::redirect()` lässt nur eigene Pfade
zu — das ist richtig so. Für die Bezahlseite gibt es `Response::external()`, und die nimmt nur
https und einen Rechnernamen, den der Gateway selbst über `checkoutHosts()` angibt. Ein
Controller mit einer Liste aller Anbieter wäre die Stelle, die beim nächsten Anbieter vergessen
wird.

### Stripe

Checkout-Sitzung über `/v1/checkout/sessions`, Betrag als **ein Posten** über den Bruttobetrag.
Nicht als Liste der Rechnungsposten: sobald mehrere erscheinen, will Stripe wissen, wie sie zu
versteuern sind, und rechnet im Zweifel selbst. Die Steuer steht aber schon festgeschrieben auf
der Rechnung. Zwei Stellen, die denselben Betrag ausrechnen, ergeben irgendwann zwei verschiedene
Beträge.

`gross_cents` wandert unverändert in `unit_amount` — Stripe rechnet ebenfalls in der kleinsten
Einheit.

Die Signaturprüfung steht in `StripeGateway::verifySignature()`, öffentlich und ohne
Nebenwirkung, damit sie prüfbar ist. Vier Dinge daran sind leicht falsch zu machen:

- **Mehrere `v1` sind erlaubt.** Beim Schlüsselwechsel unterschreibt Stripe mit beiden; wer nur
  den ersten Eintrag prüft, hat während des Wechsels Ausfälle. Einer, der passt, genügt.
- **`v0` wird übergangen**, unbekannte Einträge geduldet — sonst bricht es, sobald Stripe etwas
  ergänzt.
- **Erst die Signatur, dann der Zeitstempel.** Umgekehrt verrät die Antwortzeit, ob ein
  Zeitstempel geraten war.
- Verglichen wird mit `hash_equals`, und die Schleife läuft bewusst durch, statt beim Treffer
  abzubrechen.

`checkout.session.completed` heißt **nicht bezahlt**: bei Lastschrift steht `payment_status` auf
`unpaid`, und das Geld kommt Tage später über `async_payment_succeeded`. Wer da nicht hinsieht,
schaltet Leistungen frei, die nie bezahlt werden.

Für Rückzahlungen wandert die Rechnungskennung über `payment_intent_data[metadata]` bis in die
Belastung — ohne diesen Umweg wäre `charge.refunded` keiner Rechnung zuzuordnen.

### PayPal

Drei Unterschiede zu Stripe, und jeder ist eine stille Fehlfunktion, wenn man ihn übersieht:

1. **Die Signatur prüft PayPal**, nicht dieser Server: `/v1/notifications/verify-webhook-signature`.
   Das heißt, die Prüfung braucht Netz, und ohne Netz gilt keine Meldung. Richtig so — eine
   ungeprüfte Zahlungsmeldung zu buchen, weil das Netz klemmt, wäre die Tür, die man sucht.
2. **Der Rumpf muss Byte für Byte zurück.** `verificationBody()` setzt die Anfrage als
   Zeichenkette zusammen und schiebt den rohen Rumpf unverändert hinein. Wer ihn dekodiert und
   neu kodiert, bekommt FAILURE — aber nicht immer, sondern erst bei der Meldung mit einem
   Umlaut oder einer Nachkommastelle.
3. **Zustimmung ist kein Geld.** Bei `intent=CAPTURE` muss der Händler einziehen. Deshalb wird
   auf `CHECKOUT.ORDER.APPROVED` eingezogen und erst die darauf folgende Meldung
   `PAYMENT.CAPTURE.COMPLETED` gebucht. `capture()` ist öffentlich, weil die Rückkehrseite es
   auch ohne eingerichteten Webhook auslösen können muss; zweimal einziehen ist unschädlich.

Kein `invoice_id` in der Bestellung: PayPal verlangt es im Konto einmalig und lehnt eine zweite
Bestellung damit ab. Bricht ein Kunde ab und versucht es erneut, wäre der zweite Versuch nicht
mehr möglich. Die Rechnungskennung steht in `custom_id`.

Der Zustimmungslink heißt je nach Aufbau `payer-action` oder `approve`. `approvalLink()` nimmt
beide — billiger als ein Ausfall, weil PayPal eine Benennung umgestellt hat.

Beträge: `Http::decimal()` macht aus 1535 die Zeichenkette "15.35", gerechnet mit `intdiv` und
Modulo. `PaypalGateway::cents()` den Weg zurück. Nie über Fließkomma — `(int) round(12.90 * 100)`
ist bei manchen Beträgen 1289.

### Der Weg des Kunden

`CheckoutController` unter `/billing`. Zwei Regeln tragen ihn:

- **Die Rechnungskennung aus der Adresse beweist nichts.** Jede Rechnung wird geladen und gegen
  das angemeldete Konto geprüft. Fremde und nicht vorhandene Rechnungen ergeben dieselbe Antwort,
  sonst wäre der Unterschied eine Auskunft darüber, welche Nummern vergeben sind.
- **Die Rückkehrseite bucht nichts.** Sie zeigt den Stand und sagt bei offener Rechnung, dass die
  Bestätigung noch aussteht.

Die Rückkehrrouten sind GET ohne CSRF-Marke — der Anbieter kennt keine. Unbedenklich, weil dort
nichts gebucht wird. Die Anmeldung überlebt den Umweg, weil das Sitzungs-Cookie auf
`SameSite=Lax` steht; bei `Strict` käme der Kunde abgemeldet zurück.

Bei abgeschalteter Abrechnung antworten alle vier Aktionen mit 404. Der Webhook bleibt offen:
eine echte, geprüfte Meldung über bereits geflossenes Geld soll nicht verlorengehen, nur weil der
Schalter umgelegt wurde.

### Die eigene Adresse

`App::baseUrl()`. Erst `app.url` aus `config/app.php`, sonst die laufende Anfrage — aber nur bei
HTTPS, weil `HTTP_HOST` vom Aufrufer kommt. Bleibt beides aus, gibt es eine leere Zeichenkette
und der Bezahlvorgang bricht mit einer klaren Meldung ab, statt eine halbe Adresse zu bauen. Für
den Betrieb gehört `app.url` gesetzt.

Die Meldeadresse je Anbieter steht zum Kopieren auf `/plans`, zusammen mit dem Hinweis, ob
Zugangsdaten hinterlegt sind. Schlüssel zeigt die Seite nie.

### Offenes Ende

Nach einer vollständigen Rückzahlung bleibt die Rechnung auf `paid` und bekommt nur eine Zahlung
mit Zustand `refunded` daneben. Buchhalterisch ist das vertretbar — eine bezahlte Rechnung wird
nicht unbezahlt, man schreibt gut. Nur sieht man es in der Oberfläche bisher nicht. Ob daraus
eine Gutschrift, ein eigener Rechnungszustand oder nur ein Hinweis wird, ist eine
Entscheidung, keine Nacharbeit.

### Überweisung ist kein Platzhalter

`BankTransfer` hat keine Bezahlseite und keinen Webhook; abgehakt wird von Hand. Das ist nicht
bloß die Lücke, bis Stripe eingerichtet ist: im Hosting zahlen Geschäftskunden regelmäßig so, und
ein Verfahren ohne jede Anbindung geht auch dann noch, wenn ein Anbieter Konten sperrt oder seine
Schnittstelle ändert.

## Web-Terminal

Eine Shell im Browser. Für eine isolierte Webseite läuft sie als deren Konto in
deren Chroot; für einen Administrator als Shell auf dem Server, ohne Jail.

### Die Ausnahme im Rechtemodell

Für alle übrigen zuschaltbaren Funktionen gilt „freigeschaltet heißt ansehen,
nicht bedienen“. **Für `terminal` gilt das nicht, und das ist Absicht.** Ein
Terminal lässt sich nicht freischalten, ohne Ausführung zu gewähren — es *ist*
Ausführung. So verkauft jeder Hostinganbieter SSH-Zugang.

Die Grenzen liegen deshalb woanders:

1. **Das Chroot.** Die Kundenshell sieht nur das Jail ihrer Webseite. Kein
   `/etc/shadow`, kein `/root`, und `cd ..` führt aus der Jail-Wurzel nicht
   heraus.
2. **Die Eigentumsprüfung bei jedem Abruf**, nicht nur beim Öffnen. Wird eine
   Freischaltung während einer laufenden Sitzung entzogen, endet die Sitzung
   beim nächsten Abruf.
3. **Die Zeit.** Zehn Minuten ohne Eingabe, vier Stunden insgesamt.

Die **Servershell steht nicht unter diesem Schalter** und wird es nie: sie
läuft ohne Jail und ist `admin: true`. Standardmäßig läuft sie als
Panel-Benutzer und gewinnt damit keine Rechte dazu — der privilegierte Helfer
wird für sie gar nicht erst aufgerufen. Wer root will, trägt ihn in
`/etc/sernuvio/terminal.ini` ein, als root auf dem Server. Eine root-Shell
hinter einem Webpanel macht aus jeder Panel-Lücke eine root-Lücke, und diese
Entscheidung gehört deshalb nicht hinter einen Klick.

### Warum das Jail bestückt werden muss

Das Chroot der isolierten Webseiten ist **leer**. `internal-sftp` läuft
innerhalb von sshd und braucht keine Programme darin. Eine Shell schon.

`sernuvio-terminal prepare` kopiert eine statische busybox hinein, legt
Symlinks für ihre Befehle an, erzeugt die Gerätedateien (`/dev/null` und
Geschwister — ohne die erste bricht die Hälfte von allem) und schreibt ein
`/etc/passwd` mit genau einem Konto. Keine Bind-Mounts: die müssten gepflegt
werden, überleben keinen Neustart von allein und würden der Webseite jedes
Programm des Servers geben.

**Damit gibt es im Kundenterminal kein php, kein git, kein composer.** Wer das
braucht, muss Programme samt ihrer Bibliotheken ins Jail kopieren — machbar,
aber eine eigene Entscheidung und nicht gebaut.

Einige busybox-Befehle sind ausgeschlossen (`su`, `mount`, `chroot`, `wget`,
`nc`, `crond`, …): sie verwalten ein System oder öffnen Netzverbindungen, und
beides hat in einer Webseiten-Shell nichts zu suchen.

### Der Auftrag geht über eine Umgebungsvariable

Die übrigen Helfer bekommen ihren Auftrag über stdin. Beim Terminal **ist**
stdin die Tastatur — ein Auftrag dort wäre ein Protokoll, das der Benutzer
sprechen kann.

Ein zusätzlicher Dateideskriptor wäre ordentlicher und scheitert an sudo: das
schließt alles über 2. Die Option dagegen, `closefrom_override`, ließe den
Aufrufer *beliebige* offene Deskriptoren in einen root-Prozess und von dort in
die Kundenshell reichen. Also eine benannte Variable, in sudoers mit
`env_keep` freigegeben, vom Helfer geprüft wie jede fremde Eingabe und vor dem
Start der Shell wieder entfernt. Sie enthält Kennung, Domain und
Fenstergröße — nichts Geheimes.

### Was der Helfer garantiert und was nicht

**Nicht:** wer etwas darf. Das kann er nicht wissen, er sieht nur den
Panel-Benutzer. Die Berechtigung entscheidet das Panel.

**Doch:** dass aus jedem Auftrag eine unprivilegierte, an die Webseite
gebundene Shell in deren Chroot wird. Das Konto wird aus Kennung und Domain
**abgeleitet**, nie aus dem Auftrag übernommen; ein mitgeschicktes `user`-Feld
wird ignoriert. Ein Panel, das zur falschen Webseite überredet wird, bekommt
deren Shell — nicht root, nicht ein fremdes Dienstkonto, nicht eine Shell
außerhalb eines Jails.

Zusätzlich geprüft: das Konto muss in der Gruppe `sernuvio-sftp` sein, als
primäre **oder** als zusätzliche Gruppe. Nur die Mitgliederliste zu prüfen
weist jedes real angelegte Konto ab, weil eine Gruppe ihre primären Mitglieder
nicht aufführt.

### Zwei Fallen am Pseudoterminal

**Die Fenstergröße** wird mit `stty` auf dem eigenen Terminal gesetzt, bevor
die Shell übernimmt — nicht über die übliche Hilfsfunktion, die stdin auf
`/dev/null` zeigt: `stty` ohne Terminal auf stdin ändert still nichts. Das
Symptom wäre eine Shell, die sich für 80×24 hält, während der Browser etwas
anderes zeigt.

**Ohne eigene Sitzung gibt es kein Strg+C.** Ohne Steuerterminal existiert
keine Vordergrund-Prozessgruppe, und ohne die liefert der Kernel kein SIGINT.
`setsid -c` richtet beides ein. Fehlt das, ist jeder durchgelaufene Befehl
nicht mehr abzubrechen.

Beim Abräumen: eine interaktive Shell **ignoriert SIGTERM** — sie soll nicht
durch ein versehentliches `kill` verschwinden. Erst den Master schließen, dann
SIGHUP, dann SIGKILL. Wer auf SIGTERM wartet, wartet ewig.

### Warum Abrufe und kein offener Strom

PHP-FPM beantwortet Anfragen, es hält keine Verbindungen. Eine stehende
Verbindung je Terminal belegt einen Arbeiter; bei `max_children = 10` genügen
zehn offene Terminals, um das Panel stillzulegen.

Dazu kommt der Cluster: Frage und Antwort lassen sich über WireGuard
weiterreichen, ein offener Strom nicht.

Damit Tippen trotzdem flüssig wirkt, richtet sich der Abstand nach dem
Betrieb — 60 ms solange etwas passiert, bis 1 s im Leerlauf.

Verständigung über Dateien im Sitzungsverzeichnis (`in`, `out`, `meta.json`,
`schluss`), nicht über einen Socket: überlebt einen Neustart des Webservers,
braucht im Cluster keine zweite Zustellungsart, und ein Sitzungsstand lässt
sich im Fehlerfall ansehen. Die Ausgabe wird bei 512 KB vorn beschnitten; die
Oberfläche zählt absolut und merkt daran, wenn ihr etwas entgangen ist.

### Im Cluster

Liegt die Webseite auf einem Nebenserver, läuft die Shell dort — alles andere
wäre sinnlos, denn dort liegen die Dateien. Der Hauptserver entscheidet, wer
darf, und reicht Tastatur und Bildschirm über die vorhandene signierte Leitung
weiter (`terminal-open`, `-input`, `-output`, `-close`).

Der Browser bekommt dabei eine Kennung **des Hauptservers**, nicht die des
Knotens: die Kennung des Knotens gehört in die Leitung zwischen den Servern
und nicht in eine Adresszeile.

**Die Servershell lässt sich ebenfalls auf einem Knoten öffnen.** Sie gehört
keiner Webseite, also wird sie über ein Scheinziel adressiert
(`ClusterHosting::serverTarget()`, dasselbe Verfahren wie bei der
Paketpflege): ein Knoten, ein zufälliger Schlüssel, den der Knoten gar nicht
erst nachschlägt. Dass es um die Servershell geht, sagt `scope: 'admin'` im
Auftrag — und zwar bei **jedem** Abruf, nicht nur beim Öffnen. Fehlte es bei
den Folgeabrufen, suchte der Knoten eine Webseite zu einem Schlüssel, den es
nicht gibt: die Shell wäre geöffnet und ab dem ersten Tastendruck tot.

Ein fehlender Schlüssel allein öffnet die Servershell nicht — der Hauptserver
muss sie ausdrücklich verlangen. Sonst wäre jeder nicht auffindbare Schlüssel
ein Weg dorthin.

**Jeder Knoten entscheidet für sich**, unter welchem Konto seine Servershell
läuft: seine eigene `terminal.ini`, nicht die des Hauptservers. Ein Verbund,
in dem ein Server über die Rechte auf einem anderen bestimmt, wäre schwerer zu
durchschauen als einer, in dem jeder Server seine eigene Antwort gibt.

Der Knoten prüft, was er prüfen kann: dass die Webseite isoliert ist und dass
eine Sitzungskennung zu **dieser** Webseite gehört. Eine Servershell wird mit
Webseitenkennung 0 angesprochen; dann muss die Sitzung auch wirklich eine
Servershell sein, sonst wäre 0 ein Hauptschlüssel für jede Sitzung, deren
Webseite gerade gelöscht wurde. Die Grenze je Konto gilt
dort nicht — auf dem Knoten sind alle Sitzungen derselbe Aufrufer, nämlich der
Hauptserver, und der hat seine Grenze schon angewendet.

**Die globale Knotensperre gilt für Terminaloperationen nicht.** Deren Abrufe
kommen alle paar Hundertstelsekunden; eine Sperre dafür stellte jede andere
Clusterarbeit hinter einer offenen Shell an.

### Die Spur

`terminal_sessions` ist nicht die Sitzung — die lebt in Dateien und ist nach
Minuten weg. Sie ist die Spur: wer wann auf welcher Webseite eine Shell offen
hatte, von welcher Adresse aus. Ein Hostinganbieter muss das auch Monate
später beantworten können.

Was dort **nicht** steht: was getippt oder ausgegeben wurde. Eine Mitschrift
wäre eine Datei, in der früher oder später ein Kennwort steht, das jemand
eingetippt hat — und die läge dann für immer in der Datenbank des Panels.

### Das Ziel steht in der Sitzung, nicht im Aufruf

`Terminal::target()` leitet aus den Metadaten ab, wohin ein Abruf geht — lokal,
an die Webseite auf einem Knoten, oder an einen Knoten ohne Webseite. Früher
war das ein Parameter, den jeder Aufrufer mitgeben musste; einer vergisst ihn.

Dabei fiel ein Fehler auf, der genau so entstanden war: die Prüfung im
Controller kannte nur `site` und behandelte `remote` wie eine Adminsitzung.
Ein Kunde, dessen Webseite auf einem Nebenserver liegt, hätte ab dem ersten
Tastendruck 403 bekommen. Beide Webseiten-Arten gehören zusammen geprüft.

### Nicht geprüft

Der Clusterweg wurde auf der Knotenseite geprüft — Servershell und
Webseiten-Shell, einschließlich der Abgrenzungen — aber nie über zwei echte
Server mit WireGuard dazwischen.

## Composer

Composer im Verzeichnis einer Webseite: installieren, aktualisieren, Pakete
hinzufügen und entfernen, mit laufendem Protokoll.

### Warum das nicht wie Git und der CMS-Installer gebaut ist

Beide arbeiten als **Panel-Benutzer**, und beide dürfen das: sie bewegen
Dateien. Composer ist anders, und zwar an genau einer entscheidenden Stelle —
**es führt Code aus, den der Kunde geschrieben hat.** Eine `composer.json`
darf `post-install-cmd` enthalten, und `composer install` führt das aus. Als
Panel-Benutzer wäre das beliebige Codeausführung als genau das Konto, das die
root-Helfer per sudo aufrufen darf.

Deshalb gibt es `sernuvio-composer`, und der existiert **um Rechte abzugeben,
nicht um welche zu verleihen**: er wird als root aufgerufen, leitet das Konto
der Webseite aus Kennung und Domain ab und wird zu diesem Konto, bevor
Composer startet. Dass das wirkt, ist nachgewiesen und nicht behauptet — ein
`post-install-cmd`, das sein eigenes Konto aufschreibt, schreibt `svs_…` und
nicht den Panel-Benutzer.

Daraus folgt, was Composer wirklich braucht: **ein Konto, das nicht das
Panel-Konto ist.** Dafür gibt es zwei Formen, und der Auftrag sagt dem Helfer
im Feld `scope`, welche gilt:

- `site` — die Webseite ist isoliert. Konto und Verzeichnis werden aus Kennung
  und Domain abgeleitet, ein Pfad im Auftrag wird ignoriert.
- `web` — keine Isolation. Dann läuft Composer als **Benutzer des Webservers**,
  also als das Konto, dem die Dateien ohnehin gehören. Das ist weniger
  Trennung, aber die Grenze, auf die es ankommt, hält: der Webserver-Benutzer
  darf keinen der root-Helfer aufrufen.

Sind Panel und Webserver dasselbe Konto, weist der Helfer den Lauf ab — es
gäbe nichts abzugeben, und das ganze Bauwerk wäre umsonst.
`ComposerManager::separateWebUser()` beantwortet dieselbe Frage für die
Oberfläche und liest dazu `web_user` aus der root-eigenen `composer.ini`, nicht
aus der Konfiguration des Panels.

Dass die Isolation vorher Pflicht war, kostete den Normalfall: eine
Bestandswebseite unter `/var/www`, bedient von `www-data`, bekam in der Kachel
„Composer benötigt eine isolierte Webseite" zu lesen, obwohl ein passendes
Konto dastand.

### Kein Chroot, anders als beim Terminal

Composer braucht php-cli, git, unzip und die Zertifikatsablage. Das alles in
jedes Jail zu legen hieße, eine zweite Kopie der Werkzeugkette je Webseite zu
pflegen und bei jedem PHP-Update nachzuziehen. Das Konto ist ohnehin
unprivilegiert; das Jail schützt interaktive Sitzungen, nicht diesen Lauf.

### Was der Helfer prüft

- **Der Unterbefehl steht auf einer Liste, nicht auf einem Muster.** Nicht
  dabei und mit Absicht: `run-script` und `exec` (sie führen ein benanntes
  Skript aus und machen die Liste damit zur Formsache), `config` (schreibt
  Einstellungen, die spätere Läufe verändern, Repository-Adressen
  eingeschlossen), `create-project` (schreibt einen ganzen Baum dorthin, wohin
  man zeigt) und `self-update` (der phar gehört dem Server, nicht einer
  Webseite).
- **Paketnamen** haben eine feste Form und dürfen nie mit einem Strich
  beginnen — sonst wäre `require --working-dir=/etc …` eine Bitte, die der
  Helfer bereitwillig erfüllt. Zusätzlich trennt `--` die Namen von den
  Optionen.
- **Das Arbeitsverzeichnis wird abgeleitet**, wie beim Terminal das Konto — bei
  `scope = site`. Ein Pfad im Auftrag ist dort ein Wunsch, keine Tatsache, und
  wird ignoriert.
- Bei `scope = web` gibt es nichts abzuleiten, also kommt das Verzeichnis aus
  dem Auftrag — und wird geprüft: absolut, ohne `..`, **aufgelöst**, und
  unterhalb eines der in `composer.ini` aufgezählten `roots`. Ein Auftrag kann
  diese Liste nicht erweitern; das kann nur root durch Bearbeiten der Datei.
  Verglichen wird der aufgelöste Pfad, sonst käme ein Symlink
  `/var/www/beliebig -> /etc` durch die Zeichenkettenprüfung.

### Zwei Fallen, die beim Bauen zugeschnappt sind

**Symlinks haben immer `rwxrwxrwx`.** Die Prüfung „gehört root und ist nicht
für andere beschreibbar“ ist für einen Symlink bedeutungslos — seine
Rechtebits ignoriert der Kernel. `/usr/bin/php` ist auf Debian und Ubuntu ein
Symlink über das Alternatives-System, und eine Prüfung, die darauf besteht,
dass ein Pfad sein eigenes Ziel ist, lässt Composer auf praktisch keinem
Server anlaufen. Geprüft wird deshalb der Besitzer des Symlinks **und jedes
Verzeichnis auf dem Weg** — wer einen Symlink umhängen will, muss das
Verzeichnis beschreiben dürfen, in dem er liegt. Dieselbe Falle lag im
Terminal-Helfer bei busybox, weil `/bin` auf neueren Debian-Systemen ein
Symlink auf `/usr/bin` ist; dort ist sie mit behoben.

**`composer install` ohne Lock-Datei ist ein Update.** Es führt dann
`post-update-cmd` aus und nicht `post-install-cmd`. Wer die Rechteabgabe mit
einem `post-install-cmd` nachweisen will und keine Lock-Datei hat, prüft
nichts und merkt es nicht.

### Eigenes Zuhause je Webseite

`COMPOSER_HOME`, Zwischenspeicher und `sys_temp_dir` liegen im Jail der
Webseite. Ohne Isolation gibt es kein Jail; dann liegt das Zuhause unter
`/var/lib/sernuvio/composer-homes/<20 Hex aus dem Pfad>`, dem Webserver-Konto
gehörend und 0700. **Nicht** im Dokumentenverzeichnis: dort läge der
Zwischenspeicher — und alles, was eine `auth.json` darin enthielte — hinter der
öffentlichen Adresse der Webseite, und ein Punkt am Anfang des Namens ist keine
Zugriffsregel, sondern eine Konvention, die jede Webserver-Konfiguration anders
behandelt. Bei einem gemeinsamen Zuhause teilten sich alle Webseiten
Zwischenspeicher und hinterlegte Zugangsdaten, was genau einmal gut geht. Und
auf einem Server mit knappem `/tmp` scheitern Installationen sonst mit einer
Meldung, die nach einem Fehler des Projekts aussieht.

### Lesen statt ausführen

Der Zustand der Seite — Projektname, angeforderte Pakete, installierte
Versionen — kommt aus `composer.json` und `composer.lock`, nicht aus
`composer show`. Ein Composer-Lauf bei jedem Seitenaufruf wäre für eine reine
Ansicht zu teuer. Der Panel-Benutzer kommt dafür über die Vorgabe-ACLs an die
Dateien, die die Isolation ohnehin setzt.

### Im Cluster

`composer-queue` und `composer-status` über die signierte Leitung. Der Zustand
kommt zusammen mit dem Protokoll in **einer** Antwort: die Oberfläche fragt im
Sekundentakt nach, solange etwas läuft, und zwei Abrufe daraus zu machen hieße,
zwei Runden über WireGuard zu drehen, wo eine reicht.

Geprüft wird auf dem Knoten, nicht auf dem Hauptserver — ihm gehören weder das
Chroot noch das Konto, unter dem Composer laufen wird, und auch `web_user` ist
seine Angelegenheit. Der Knoten leitet `scope` und Verzeichnis aus **seinem**
Datensatz der Webseite ab.

### Was in `composer.ini` steht

`panel_user`, `composer`, `php`, `memory_limit` — und seit der zweiten Form
zusätzlich `web_user` (Vorgabe `www-data`) und `roots`, eine Komma-Liste der
Verzeichnisse, unterhalb derer eine nicht isolierte Webseite liegen darf
(Vorgabe `<vhost_root>, /var/www`). ### Composer herbeischaffen, statt darauf hinzuweisen

Fehlt Composer selbst, richtet Sernuvio es ein: **erst die Paketverwaltung,
dann der geprüfte Download.** Was aus dem Paketarchiv der Distribution kommt,
ist signiert, bevor es den Rechner erreicht, und wird mit dem System
aktualisiert — das ist der bessere Weg, auch wenn die Version dort manchmal
hinterherhinkt. Composer aktualisiert sich innerhalb eines Projekts ohnehin
nicht selbst, und `self-update` steht aus gutem Grund nicht auf der Liste der
erlaubten Unterbefehle.

Der Download ist der Rückfall für Distributionen ohne Paket. Geprüft wird die
Prüfsumme des Installers gegen die von composer.github.io veröffentlichte
Signatur — das von Composer selbst dokumentierte Verfahren. Es schützt gegen
eine unterwegs veränderte Datei, nicht gegen einen übernommenen Herausgeber;
etwas Besseres gibt es an dieser Stelle nicht. Passt die Prüfsumme nicht, wird
**nichts** abgelegt.

Drei Dinge daran sind nicht offensichtlich und je einen Satz wert:

1. **Der Installer läuft als `nobody`**, nicht als root. Er ist ein
   PHP-Programm aus dem Netz, und nichts an seiner Aufgabe verlangt Rechte.
2. **Sein Arbeitsverzeichnis gehört `nobody` und ist 0700**, und was dort
   herauskommt, wird geprüft, bevor eine Zeile gelesen wird: reguläre Datei,
   Eigentümer `nobody`, und beim Öffnen derselbe Inode wie bei der Prüfung.
   `nobody` ist auf einem Server kein exklusives Konto; ein Symlink an dieser
   Stelle hieße sonst, dass root eine beliebige Datei nach `/usr/local/bin`
   kopiert. Kopiert, nicht verschoben: die endgültige Datei entsteht in einem
   Verzeichnis, das root gehört.
3. **Findet die Paketverwaltung Composer an einer anderen Stelle**, schreibt
   der Helfer den Pfad in `composer.ini`. Ohne das hätte der Server Composer,
   und jeder Lauf scheiterte trotzdem an einem Pfad, der ins Leere zeigt.

Dieselbe Strecke steckt hinter dem Knopf an `SystemCheck::checkComposer()`
(Einstellungen → System) und hinter `install.sh`: das Skript ruft den Helfer
auf, statt die Logik ein zweites Mal zu führen.

`install.sh` schreibt beides mit — und ergänzt die beiden Schlüssel auch in
einer **bestehenden** `composer.ini`, statt sie wie bisher nur bei einer
Neuinstallation zu schreiben. Ohne das griffen bei einem Update die Vorgaben
des Helfers (`www-data` und `/var/www`), und bei einem abweichenden
Basisverzeichnis wiese er jede nicht isolierte Webseite ab — mit einer Meldung
über Pfade, die niemand gesetzt hat.

### Nicht geprüft

Ein Lauf gegen packagist.org: der Sandkasten kommt netzseitig nicht dorthin.
Geprüft wurde der volle Ablauf mit einem lokalen Paket-Verzeichnis — echtes
Composer, echtes `vendor/`, echte Skriptausführung — und der Fehlerweg, wenn
das Netz fehlt. Für `scope = web` ist nachgewiesen: ein `post-install-cmd`
schreibt `www-data` und nicht den Panel-Benutzer, das Zuhause liegt außerhalb
des Dokumentenverzeichnisses, und die fünf Abweisungen (Pfad außerhalb der
`roots`, Pfad mit `..`, fehlender Pfad, Symlink auf ein verbotenes Ziel,
`web_user` gleich Panel-Benutzer) greifen. Ebenso ungeprüft bleibt der Clusterweg über zwei echte Server.

## Python je Webseite

`pip` im Verzeichnis einer Webseite: eine eigene Umgebung anlegen, Pakete aus
`requirements.txt` installieren, einzelne hinzufügen und entfernen, mit
laufendem Protokoll. Gebaut wie Composer, aus demselben Grund und mit
denselben Prüfungen — **`pip install` führt Code aus, den der Kunde gewählt
hat.** Eine Quelldistribution bringt ihre eigene `setup.py` mit, und pip führt
sie aus. Nachgewiesen und nicht behauptet: eine `setup.py`, die ihr eigenes
Konto aufschreibt, schreibt `www-data` beziehungsweise `svs_…` und nie den
Panel-Benutzer.

Dieselben zwei Formen wie bei Composer, dasselbe Feld `scope` im Auftrag:
`site` für eine isolierte Webseite (Konto und Verzeichnis abgeleitet), `web`
für alle anderen (Webserver-Benutzer, Verzeichnis aus dem Auftrag und gegen
`roots` aus `/etc/sernuvio/python.ini` geprüft). Sind Panel und Webserver
dasselbe Konto, weist der Helfer ab.

### Die Umgebung liegt nicht im Dokumentenverzeichnis

Hier geht Python einen Schritt weiter als Composer, und zwar weil es kann.
`vendor/` muss im Verzeichnis der Webseite liegen — PHP lädt von dort. Eine
venv muss das nicht: sie wird nie ausgeliefert. Sie liegt deshalb unter
`/var/lib/sernuvio/python-envs/<20 Hex>`, dem Konto der Webseite gehörend und
0700. Im Dokumentenverzeichnis lägen Interpreter, Zwischenspeicher und eine
etwaige `pip.conf` hinter der öffentlichen Adresse, und ein Punkt am Anfang
des Namens ist keine Zugriffsregel, sondern eine Konvention, die jede
Webserver-Konfiguration anders behandelt.

Was im Verzeichnis der Webseite bleibt, ist `requirements.txt`: die Datei des
Kunden, die in seine Versionsverwaltung gehört. Gelesen wird sie vom Panel,
geschrieben nur bei der ausdrücklichen Aktion `freeze`.

### Was installiert ist, steht in keiner Sperrdatei

Python kennt nichts, was `composer.lock` entspräche. Der Helfer hängt deshalb
an **jeden** Lauf einen Block zwischen `--- sernuvio:freeze` und
`--- sernuvio:end` an; `PythonManager::harvest()` liest ihn aus dem Protokoll,
legt ihn als `storage/python-jobs/<id>.packages.json` ab und **kürzt das
Protokoll an dieser Stelle**. So braucht die Oberfläche weder einen zweiten
Lauf noch Lesezugriff auf die Umgebung — der ihr gerade nicht offenstehen
soll —, und im Protokoll steht hinterher nur, was ein Mensch lesen wollte.

### Was der Helfer prüft

Dieselbe Liste wie bei Composer, mit Python-Besonderheiten:

- **Die Aktion steht auf einer Liste, nicht auf einem Muster**: `install`,
  `update`, `add`, `remove`, `freeze`, `check`, `recreate`. Nicht dabei und
  mit Absicht: alles, was pip auf ein beliebiges Ziel richten könnte
  (`--target`, `--prefix`), das Ausführen beliebiger Module und `pip config`,
  das Paketquellen für spätere Läufe umschreibt.
- **Paketnamen** nach PEP-508-Form, nie mit führendem Strich, und ein `--`
  trennt sie zusätzlich von den Optionen.
- **`requirements.txt` liest pip** als abgegebenes Konto, nie dieser Helfer
  als root.
- Eine Umgebung wird **vor** dem Abgeben der Rechte angelegt und dem Konto
  übereignet; danach legt `python -m venv` sie als dieses Konto an.

### Eine Falle: venv ist nicht im Interpreter enthalten

Debian und Ubuntu liefern `venv` und `ensurepip` in einem eigenen Paket aus.
Ohne `python3-venv` scheitert der allererste Lauf mit einer Meldung, die nach
einem Fehler des Projekts aussieht statt nach einem fehlenden Paket. `install.sh`
installiert das Paket deshalb mit, und `SystemCheck::checkPython()` fragt nicht
„gibt es die Datei", sondern lässt `import venv, ensurepip` laufen.

### Im Cluster

`python-queue` und `python-status` über die signierte Leitung, Zustand und
Protokoll in **einer** Antwort — wie bei Composer. Der Knoten leitet `scope`
und Verzeichnis aus **seinem** Datensatz der Webseite ab.

### Nicht geprüft

Der Clusterweg über zwei echte Server. Geprüft sind beide Spielarten lokal mit
echtem pip gegen PyPI, die Abweisungen (unbekannte Aktion, Paketname mit
führendem Strich, Pfad außerhalb der `roots`, Pfad mit `..`, fehlende
`requirements.txt`, Aktion ohne Paket) und der Rechteabfall über eine
`setup.py`, die ihr Konto aufschreibt.

## Zuschaltbare Funktionen

### Zwei Stufen: ansehen und bedienen

Anfangs galt **freigeschaltet heißt ansehen, nicht bedienen**: jede
schreibende Route dieser Funktionen trug `admin: true`, freigeschaltet wurde
nur der Reiter. Das war für den Anfang richtig und auf Dauer falsch. Ein
Kunde, der sein eigenes Zertifikat nicht ausstellen, seine eigene PHP-Grenze
nicht heraufsetzen und seine eigene Sicherung nicht anstoßen kann, ruft
deswegen an — und ein Hostingpanel, bei dem man für jede Kleinigkeit anrufen
muss, ist keines.

Sechs Funktionen sind deshalb bedienbar geworden. Sie stehen in
`FeatureAccess::OPERABLE`: `php`, `tls`, `protection`, `git`, `backups`,
`login_server`. Die Schranke ist nicht gefallen, sie ist **umgezogen**: von
der Route in den Controller, wo beides bekannt ist — wer fragt und worüber.
`FeatureAccess::canOperate($website, $feature)` prüft Eigentum **und**
Freischaltung **und** ob die Funktion überhaupt für Kunden gebaut ist; sie ist
in jedem der sechs Controller die erste Zeile nach dem Laden der Webseite.

`mirror` und `credentials` bleiben bewusst nur zum Ansehen: die Spiegelung
richtet sich auf andere Server, und ein Zugang, den der Kunde selbst anlegt,
ist ein Konto auf dem Wirt.

### Warum gerade diese sechs sicher sind

Nicht weil sie harmlos wären, sondern weil ihre Eingaben bereits auf die
eigene Webseite begrenzt waren — das war beim Bauen schon so gedacht:

- **`php`** schreibt eine `.user.ini` aus einer Positivliste mit Grenzen
  (acht Werte, jeder mit Minimum und Maximum). Was der FPM-Pool bestimmt —
  `open_basedir`, `disable_functions` — steht nicht darin und lässt sich von
  dort nicht anfassen.
- **`tls`** stellt für die Domains **dieser** Webseite aus. Domain und
  Aliasse kommen aus dem Datensatz, der Pfad aus `AcmeCheck::webroot()`; aus
  der Eingabe kommt nur die Kontaktadresse.
- **`protection`** nimmt einen Pfad entgegen, aber `isValidPath()` lässt
  weder `..` noch Sonderzeichen durch, und geschrieben wird in den vHost
  genau dieser Webseite.
- **`git`** hatte die Prüfung von Anfang an: ein eigenes Ziel muss unterhalb
  des Verzeichnisses der Webseite liegen, „sonst wäre es ein Schreibrecht
  nach außen".
- **`backups`** arbeitet auf Sicherungen, deren `website_id` passen muss;
  Zeitplan und Aufbewahrung sind geprüft und begrenzt, und zwei Vorgänge
  gleichzeitig gibt es nicht.
- **`login_server`** ist der einzige Fall, der dafür **geändert** werden
  musste — siehe unten.

### Der Anmeldedienst: nur das eigene Konto

Die Auswahl `all` hieße: jeder im Panel darf sich an dieser Anwendung
anmelden. Die namentliche Liste könnte fremde Konten enthalten. Beides mag
ein Administrator entscheiden, der Kunde entscheidet es nicht — das wäre
keine Einstellung seiner Webseite mehr, sondern eine über andere Leute.

`readAccess()` gibt für Nicht-Administratoren deshalb fest `list` zurück, und
`saveMembers()` trägt in diesem Fall genau ein Konto ein: das eigene. Die
Oberfläche zeigt statt der Auswahl eine Zeile, die sagt, woran man ist. Die
Kontenliste des Panels bekommt der Kunde ohnehin nicht zu sehen — der
Controller liefert ihm eine leere.

### Nachgewiesen

Als Kunde angemeldet, mit allen sechs Freischaltungen: `.user.ini`
geschrieben (`memory_limit = 512M`), geschütztes Verzeichnis angelegt,
Anmeldedienst eingerichtet, Sicherung angestoßen, ungültige Git-Adresse
richtig abgewiesen. Gegenprobe auf eine fremde Webseite: alle sechs Routen
weisen ab (302 auf die Übersicht oder 404). Gegenprobe mit abgeschalteter
Funktion: Reiter verschwindet **und** Route weist ab. Als Administrator
unverändert: kein abgeschalteter Block, Zugangsauswahl vorhanden.



Was ein Paket an Grenzen setzt, beantwortet „wie viel". Eine Funktion beantwortet die Frage
davor: **ob überhaupt**. Zehn davon lassen sich zuschalten — ihre Kennungen stehen in
`FeatureAccess::FEATURES`:

`mirror`, `backups`, `credentials`, `tls`, `php`, `protection`, `git`, `login_server`,
`terminal`, `composer`, `python`. Die letzten drei sind die Ausnahmen vom Satz
unten: sie gewähren echte Ausführung.

### Freigeschaltet heißt ansehen, nicht bedienen

Das ist die tragende Entscheidung, und sie ist bewusst eng: **jede schreibende Route dieser
Funktionen bleibt `admin: true`.** Freigeschaltet wird nur der Reiter und sein Inhalt, und dieser
Inhalt kommt in einem `<fieldset disabled class="sv-readonly">` mit einem Hinweis darüber.

Git veröffentlicht Code, der Verzeichnisschutz schreibt Webserver-Konfiguration, der Anmeldedienst
entscheidet über fremde Konten. Nichts davon gehört dem Kunden in die Hand, solange es nicht Stück
für Stück dafür gebaut wurde. **`FeatureAccess` trifft deshalb keine Rechteentscheidung, sondern
beantwortet eine Sichtbarkeit.** Wer das einmal übersieht und eine Route öffnet, hebelt die ganze
Zurückhaltung aus.

Das Ausblenden der Knöpfe ist reine Kosmetik, und das darf es sein: wer den Schreibschutz im
Browser aushebelt und absendet, bekommt vom Router 403. Die Sicherheit hängt nicht am CSS.

### Woher die Antwort kommt

Zwei Tabellen aus `023_features.sql`. `plan_features` ist die Grundausstattung eines Pakets,
`user_features` die Abweichung eines Kontos — mit **zwei** Werten, nicht nur „Zeile vorhanden":

| Stand am Konto | Wirkung |
|---|---|
| keine Zeile | es gilt das Paket |
| `enabled = 1` | freigeschaltet, auch wenn das Paket es nicht mitbringt |
| `enabled = 0` | weggenommen, auch wenn das Paket es mitbringt |

Ohne den dritten Stand ließe sich einem einzelnen Kunden nichts entziehen, ohne ihm ein eigenes
Paket zu bauen. Administratoren bekommen immer alle Funktionen; für sie ist nichts zuschaltbar.

`FeatureAccess::onWebsite()` verlangt **Besitz**, nicht bloß Sichtbarkeit: ein zugewiesener Zugang
auf eine fremde Webseite öffnet deren Sicherungen oder Zertifikate nicht.

### Wo es greift

`WebsiteController::show()` entscheidet über `$sicht('<kennung>')`, ob die Daten eines Reiters
überhaupt geladen werden — ein Kunde ohne die Funktion bekommt `null` und nicht nur einen
versteckten Reiter. `templates/websites/show.php` hat dieselbe Prüfung als `$darf()` für Reiter
und Inhalt.

Zwei Funktionen weichen vom Muster ab:

- **`mirror`** bekommt eine eigene Ansicht, `templates/websites/sync-public.php`, nicht das
  ausgegraute Admin-Formular. Der Kunde hat hier eine andere Frage: wohin wird gespiegelt, lief
  die letzte Übertragung, und **wie lautet die öffentliche IP** für seinen DNS-Eintrag. Die IPs
  kommen aus `ClusterHosting::nodes()`, also aus `/etc/sernuvio/cluster-hosting.json`; ohne diese
  Datei steht dort, dass keine hinterlegt ist. Die WireGuard-Adresse wird **nicht** gezeigt — sie
  nützt ihm nichts und verrät die innere Struktur.
- **`php`** hat für alle einen eigenen Reiter `#sv-php`. Der Administrator sieht dort zusätzlich
  PHP-Version und eigenen Pool (`templates/websites/php-runtime.php`, `POST /websites/{id}/php-runtime`,
  `WebsiteController::updatePhp`); der Kunde nur die freigeschalteten Einstellungen der `.user.ini`,
  damit die Freischaltung nicht nebenbei die Serverkonfiguration öffnet. Ohne Freischaltung gibt es
  für den Kunden keinen PHP-Reiter.

Beim `login_server` leert der Controller `users` für alle außer Administratoren: der Besitzer sieht
die Anmeldedaten seiner Webseite, aber nicht, welche Panel-Konten sich dort anmelden dürfen. Das
sind fremde Namen und Adressen.

Bei `credentials` verschiebt sich der Umfang statt der Sichtbarkeit: freigeschaltet sieht der
Besitzer **alle** Zugänge seiner Webseiten, sonst nur die ihm ausdrücklich zugewiesenen.

### Eine Falle beim Erweitern

Die Reiterleiste und die Inhalte stehen in `templates/websites/show.php` in großen
`<?php if ($isAdmin): ?>`-Blöcken. Wer einen davon für eine Funktion öffnet, muss nachsehen, **wo
der Block endet** — der Spiegelungs-Reiter stand im selben Block wie Webserver und Einstellungen,
und eine freigeschaltete Spiegelung öffnete damit beim ersten Versuch die Serverkonfiguration
gleich mit. Der Block ist deshalb jetzt vor dem Webserver-Reiter geschlossen.

## Quoten

Sechs Grenzen je Webseite, 0 heißt jeweils „keine": Speicherplatz, Datenbankgröße, Monatstraffic,
Anzahl Datenbanken, Anzahl Zugänge, Anzahl Aufgaben.

**Durchgesetzt wird in der Anwendung, nicht vom Dateisystem.** Echte Quoten des Kernels
(`setquota`) brauchen einen eigenen Systembenutzer je Webseite — den gibt es noch nicht (siehe
„Offen"). Geprüft wird deshalb dort, wo Sernuvio etwas zu sagen hat:

| Stelle | Dimension | Besonderheit |
|---|---|---|
| Dateimanager, Hochladen | `disk` | Summe aller ausgewählten Dateien **vor** dem ersten Schreiben |
| Dateimanager, Speichern | `disk` | nur der Zuwachs: kleiner speichern geht auch über der Grenze |
| Datenbank anlegen | `db_count` | |
| Zugang anlegen | `credentials` | |
| Aufgabe anlegen | `tasks` | zusätzlich zu `cron.max_tasks_per_website` |

Wer per FTP oder SSH daran vorbeiarbeitet, kann eine Grenze überschreiten. Das ist kein Loch im
Entwurf, sondern seine Grenze: gemessen wird das Verzeichnis und nicht die Summe der erlaubten
Vorgänge, die Anzeige bleibt also ehrlich. Traffic lässt sich gar nicht blocken — der Webserver
liefert aus, bevor PHP etwas davon mitbekommt; überschritten wird er angezeigt, nicht verhindert.

**Gemessen wird im Hintergrund.** `QuotaManager::measure()` nimmt `du -sb` (und `find` zum Zählen
der Dateien), sonst zählt PHP selbst durch; Verknüpfungen werden nicht verfolgt, sonst zählte ein
Link nach `/` das halbe System mit.

**Der Einstiegspfad wird vorher aufgelöst**, und zwar nur dieser. Bei einer
Release-Struktur ist das Dokumentenverzeichnis selbst ein Symlink
(`…/current` auf `…/releases/<zeitstempel>`), und weder `du` noch `find`
folgen einem Symlink von sich aus: `du -sb` meldete dann den Platzbedarf des
Symlinks — die Länge des Zielpfads, rund fünfzig Bytes — und `find` null
Dateien. Die Kachel schrieb „0 Dateien" und „51 B belegt" für eine
Webseite, die voll war. Aufgelöst wird mit `realpath()` und **nicht** mit
`du -sbL`: `-L` folgte auch *innen* jedem Symlink und zählte Verzeichnisse
mit, die gar nicht zur Webseite gehören. Derselbe Stolperstein lag in
`ComposerManager`, wo ein `is_link()`-Riegel das Dokumentenverzeichnis
verwarf, statt es aufzulösen — die Composer-Kachel meldete „kein Projekt",
obwohl eine `composer.json` dalag. Das Ergebnis steht in `website_usage`; der Planer frischt je
Takt **eine** Webseite auf, die länger als `quotas.measure_after_minutes` nicht gemessen wurde.
Die Zählwerte (Datenbanken, Zugänge, Aufgaben) kommen dagegen immer frisch aus der Datenbank, die
kosten nichts.

## Anmeldedienst je Webseite

Eine Webseite, die über Sernuvio läuft, kann ihre Besucher **mit dem Sernuvio-Konto** anmelden
lassen, statt eine eigene Benutzerverwaltung zu führen. Sernuvio ist dabei die Anmeldestelle, die
Webseite der Anwender.

Gesprochen wird **OpenID Connect im Code-Ablauf mit PKCE**. Nicht, weil es das kürzeste Verfahren
wäre, sondern weil es das einzige ist, für das WordPress, Nextcloud, Gitea, Grafana und Matomo
fertige Anschlüsse mitbringen. Ein eigenes Verfahren hieße: in jede Webseite eigenes PHP einbauen.

Je Webseite gibt es **genau einen** Anwender — die Webseite *ist* der Anwender. Beim Einrichten
entstehen Kennung und Geheimnis; das Geheimnis zeigt die Oberfläche **ein einziges Mal** und
bewahrt es nur als Hash auf. Wer es verliert, lässt ein neues ausstellen; das alte gilt sofort
nicht mehr.

**Wer sich anmelden darf**, entscheidet der Administrator je Webseite: jedes Konto des Panels, nur
Administratoren, oder eine namentliche Liste. Geprüft wird bei der Anmeldung *und* bei jedem Abruf
der Kontoangaben — eine Einschränkung wirkt damit auch auf laufende Anmeldungen.

**Zustimmung** wird einmal je Konto und Webseite gefragt und gemerkt. Fragt die Webseite später
mehr ab als beim letzten Mal, wird erneut gefragt; fragt sie weniger, nicht. Die Anfrage liegt
dabei in der Sitzung, nicht in versteckten Formularfeldern: sonst könnte der Besucher zwischen
Frage und Zustimmung etwas anderes einsetzen als das, was ihm angezeigt wurde.

Abweichungen von der üblichen Auslegung, jede mit Absicht:

- **PKCE ist Pflicht, und nur S256.** `plain` gibt es nicht — dort wäre der Prüfwert der Nachweis.
- **Die Rücksprungadresse muss zeichengleich hinterlegt sein.** Kein Präfix, kein Platzhalter:
  ein Präfixvergleich ließe `https://beispiel.de/zurück` auch für `…/zurück.fremder-host` gelten,
  und dort landete dann der Code.
- **Das Zugriffsmerkmal ist ein Zufallswert aus der Datenbank**, kein in sich prüfbares Merkmal.
  Nur so lässt sich eine Anmeldung zurücknehmen: ein gelöschtes Konto, ein geändertes Passwort,
  ein abgeschalteter Dienst wirken sofort statt erst nach Ablauf der Gültigkeit. Daran hängt die
  Sitzungszählung des Kontos (`session_version`) — dieselbe, die auch die Panel-Sitzungen entwertet.
- **Signiert wird mit RS256.** Das Panel kann Ed25519 (siehe Cluster-Anmeldung), aber die
  Anschlüsse der Webanwendungen können es meist nicht.
- **`email_verified` fehlt im Anmeldeschein.** Sernuvio prüft keine E-Mail-Adressen. `true` wäre
  eine Behauptung, `false` lässt manche Anwendung die Anmeldung ablehnen. Wer nichts weiß, sagt
  nichts.
- **Ohne TLS wird nichts ausgestellt.** Code und Geheimnis gingen sonst offen über die Leitung;
  `login_server.allow_plain` hebt das für geschützte Strecken auf (WireGuard, Proxy davor).

Der Schlüssel liegt in `storage/login-server/key.pem` (0600), erzeugt beim Einrichten des ersten
Dienstes — unter einer Sperre und mit erneutem Lesen danach, sonst legten zwei gleichzeitige
Anfragen je einen Schlüssel an und die bis dahin ausgestellten Scheine wären nicht mehr prüfbar.

Die Endpunkte: `/.well-known/openid-configuration`, `/oauth/jwks`, `/oauth/authorize`,
`/oauth/authorize/approve`, `/oauth/token`, `/oauth/userinfo`. `/oauth/token` ist die **einzige**
POST-Route ohne Sitzungsmerkmal gegen fremde Formulare (`csrf: false` im Router): dort ruft der
Server der Webseite, der kein Merkmal mitbringen kann und sich mit Kennung und Geheimnis ausweist.

Der Panel-vHost braucht `location ~ /\.(?!well-known)` statt `location ~ /\.` — sonst antwortet
er auf die Beschreibung des Dienstes mit 403. `install.sh` legt neue vHosts so an und zieht
bestehende nach (`panel_wellknown_nachziehen`, Sicherung `.vor-wellknown`).

**Nicht eingebaut**, bewusst: öffentliche Anwender ohne Geheimnis, `refresh_token`, Abmelden über
den Dienst (RP-initiated Logout), CORS. Alles davon braucht erst, wer die Anmeldung aus einer
Anwendung im Browser heraus betreibt statt vom Server der Webseite.

## Geschützte Verzeichnisse

Den Schutz setzt der **Webserver** durch, nicht PHP: `auth_basic` bei nginx, `AuthType Basic` bei
Apache. Damit ist auch geschützt, was gar kein PHP ist — ein Ordner mit Bildern, ein
Verzeichnislisting, eine statische Vorschau. Eine Lösung in PHP liefe genau daran vorbei.

Die Passwortdateien liegen in `<vhost_root>/<domain>/auth/<id>.htpasswd`, also **neben** dem
Dokumentenverzeichnis: im Dokumentenverzeichnis wären sie über den Webserver abrufbar und über den
Dateimanager änderbar. Der Dateiname kommt aus der ID des Eintrags, nie aus einer Eingabe.

**Hashformat ist APR1** (`$apr1$…`). Es ist das einzige, das nginx und Apache beide ohne
Zusatzmodul lesen; bcrypt kann nginx nur, wenn die crypt()-Bibliothek des Systems es kann. Die
eigene Umsetzung ist gegen `htpasswd -nbm` geprüft und liefert bei gleichem Salz dasselbe Ergebnis.
Klartext wird nirgends aufbewahrt, auch nicht verschlüsselt: anders als bei FTP muss Sernuvio das
Passwort nie wieder anzeigen können.

**Die nginx-Vorlage hat zwei Eigenheiten**, beide hart erkauft:

1. Ein Präfix-Block (`location ^~ /pfad/`) gewinnt gegen den regulären Ausdruck für `.php`. Ohne
   eigene Kopie der PHP-Behandlung im geschützten Block liefe PHP dort als **Quelltext** aus.
2. Der Rückfall für Adressen ohne eigene Datei darf **nicht** `/index.php` sein. Ein interner
   Sprung dorthin ordnet die Behandlung neu zu und landet im ungeschützten PHP-Block — der Schutz
   wäre für jede hübsche Adresse (`/intern/irgendwas`) weg. Deshalb endet der Rückfall in einem
   eigenen, ebenfalls geschützten `@sv_protected_N`.

Bei **Apache** deckt `<Directory>` ab, was auf der Platte liegt; für Anwendungen mit hübschen
Adressen kommt `<LocationMatch "^/pfad(/|$)">` dazu, weil `.htaccess`-Regeln sonst auf ein
`index.php` im Dokumentenverzeichnis umschreiben und damit aus dem Verzeichnis herauslaufen. Sind
Wurzel **und** Unterverzeichnis geschützt, verlangt Apache nach dem internen Sprung die Zugangsdaten
der Wurzel — strenger als gedacht, aber nie durchlässiger.

Jede Änderung schreibt die Passwortdateien neu, legt den vHost ab und ruft den Helfer. Deshalb ist
der Reiter **nur für Administratoren**. Fällt der letzte Benutzer eines Eintrags weg, wird der
Schutz ganz aufgehoben: ein Verzeichnis, in das niemand mehr hineinkommt, ist kein Schutz, sondern
eine Mauer.

## Weiterleitungen und Hotlink-Schutz

Tabellen `website_redirects` und `website_hotlink` (Migration 030). Die Werte gehen über
`RoutingManager::forVhost()` in die Vorlagen `resources/vhost/nginx.php` und `apache.php`.
Oberfläche: Reiter „Webserver“ der Webseite, nur für Administratoren.

- Zieladressen und Pfade werden streng geprüft: nur unbedenkliche Zeichen, kein `$`, kein `;`.
  Ohne diese Grenze könnte nginx Variablen einsetzen oder die Konfiguration zerbrechen.
- Eine Weiterleitung, die einen geschützten Pfad berührt (oder ihn umfasst), wird weder angelegt
  noch erzeugt. nginx und Apache entscheiden dort sonst verschieden über den Passwortschutz.
- nginx: Die Hosts stehen in `valid_referers` ausdrücklich, ohne das Schlüsselwort `server_names`.
  Das Schlüsselwort kollidiert mit `server_name`, sobald dieselben Namen auch explizit stehen, und
  nginx bricht den Start ab. Dubletten in der Liste brechen ihn ebenfalls ab.
- nginx: Der Hotlink-Block trägt den Root-Passwortschutz mit, damit er nicht daneben läuft.
- Bekannter Unterschied: In geschützten Ordnern greift der Hotlink-Schutz bei nginx nicht, bei Apache
  schon. Der Passwortschutz gilt in beiden Fällen, es ist also keine Lücke, nur eine Abweichung.
- Geprüft gegen nginx 1.24 und Apache 2.4.58: Weiterleitungen mit und ohne Query-String, Hotlink mit
  fremdem, erlaubtem und leerem Referer, Passwortschutz für Bilder.

## Angemeldete Sitzungen

Die Sitzung liegt weiter bei PHP. Daneben steht je Anmeldung ein Eintrag in `user_sessions`
(Migration 032), dessen Schlüssel der **SHA-256-Hash** eines Tokens ist. Das Token trägt die
Sitzung in `$_SESSION['session_row']`; der Klartext liegt nie in der Datenbank.

- **Fehlt der Eintrag, ist die Sitzung beendet.** `Auth::user()` prüft das bei jeder Anfrage.
  Dadurch wirkt das Beenden auch auf Sitzungen, die PHP noch kennt.
- **Die Sitzungs-ID ist dafür nicht geeignet.** Sie wechselt bei `session_regenerate_id`, etwa beim
  Passwortwechsel. Deshalb hängt der Eintrag am Token und nicht an der Kennung.
- Die letzte Aktivität wird höchstens alle fünf Minuten geschrieben. Einträge, die 30 Tage nicht
  aktiv waren, entfernt das nächste Anmelden.
- Das Beenden der eigenen Sitzung ist nicht vorgesehen; dafür gibt es die Abmeldung.

## Serverschutz (install.sh, abschaltbar mit --without-hardening)

Liegt in `deploy/hardening.sh` (Präfix `hd_`). Läuft standardmäßig mit; `--without-hardening`
schaltet ab.

- **Firewall:** Öffnet SSH (Ports aus `sshd -T`), 80, 443 und alles, was beim Einrichten schon
  öffentlich lauscht. Datenbanken (3306, 5432, 6379, 11211) bleiben immer zu, auch wenn sie
  lauschen. Bei `--with-game-node` zusätzlich 8080, 2022 und 25565–25665.
  Neue Dienste muss man selbst freigeben.
- **Reihenfolge:** Die SSH-Ports kommen vor dem Aktivieren der Firewall. Sonst sperrt man sich
  beim ersten Aktivieren selbst aus.
- **Fail2ban** sperrt SSH (`backend = systemd`), FTP, Mail, die Anmeldung der Oberfläche und
  Roundcube, dazu `recidive` (siehe „Sicherheit der Oberfläche"). Die eigene Drosselung von Sernuvio
  (`LoginGuard`) wirkt je Konto und Adresse in der Anwendung; Fail2ban sperrt die Adresse zusätzlich an
  der Firewall, für alle Dienste.
- **`--hardening-ignore=…`** nimmt IP-Adressen oder Netze (Leerzeichen-getrennt) von Fail2ban aus,
  z. B. die eigene Adresse. Eingaben werden vorher auf Adressformat geprüft.
- Auf Debian/Ubuntu ufw, auf RHEL-Familie firewalld (mit `--permanent` und `--reload`).

## Sicherheit der Oberfläche

Seite `/settings/system/security` (nur Administratoren), `Controllers\SecurityController`. Werte in
`panel_settings` (Migration 049, Name und Wert), gelesen über `Core\SecuritySettings`. Fehlt die Tabelle,
gilt alles als aus — wie bei `LoginGuard` lieber ungeschützt als ausgesperrt.

- **Erlaubte Netze für Administratoren** (`admin_networks`, `Core\AdminNetworks`). Gilt nur für die Rollen
  `admin` und `cluster_admin`; Kunden melden sich weiter von überall an. Durchgesetzt an zwei Stellen:
  beim Anmelden (`AuthController::login`, nach dem Passwort, zählt als Fehlversuch und landet damit auch bei
  Fail2ban) und bei **jeder** Anfrage in `Auth::user()` über `Auth::networkAllows()`. Eine Sitzung, die aus
  einem fremden Netz kommt, endet dort; eine gestohlene Sitzung nützt von außen nichts.
  - Loopback (127.0.0.0/8, ::1) ist immer erlaubt: ein SSH-Tunnel bleibt der Weg zurück. Kehrseite: steht
    ein Proxy auf demselben Server davor und `auth.trust_forwarded_for` ist aus, kommt jede Anfrage von
    127.0.0.1 und die Liste wirkt nicht.
  - Familien werden nicht vermischt: 10.0.0.0/8 erlaubt kein `::ffff:10.0.0.1`.
  - Wer speichert, muss danach noch hineinkommen; sonst lehnt das Formular ab. Rettung von der
    Kommandozeile: `php bin/security.php --clear-admin-networks` (auch `--add-admin-network=NETZ`,
    `--no-admin-2fa`; ohne Angabe zeigt es den Stand).
- **Zwei-Faktor-Pflicht für Administratoren** (`require_admin_2fa`). Der Router lässt einen Admin ohne
  zweiten Faktor nur noch auf `/account*` und `/logout` (`Router::secondFactorMissing`), Abschalten des
  eigenen zweiten Faktors wird dann abgelehnt. Einschalten geht erst, wenn das eigene Konto ihn hat.
  Konten über die Cluster-Anmeldung (ohne lokale Kennung) prüft das Anmeldepanel.
- **Sicherheitsmeldungen** (`security_alerts`, an bis zum Abschalten; `login_alert_threshold`, Vorgabe 30)
  über die vorhandenen Benachrichtigungen, `NotificationManager::checkSecurity()`, alle fünf Minuten im Planer:
  - Neues Administratorkonto: Abgleich mit `known_admins` (Kennungen), egal ob über Oberfläche,
    `create-user.php` oder `set-role.php` entstanden. Beim ersten Lauf still übernommen; scheitert der
    Versand, bleibt die alte Liste und der nächste Takt versucht es wieder.
  - Fehlversuche der letzten Stunde (`LoginGuard::recentFailures`) ab der Schwelle, mit den fünf häufigsten
    Absendern. Eine Meldung je Welle (`notification_state` `security.logins`). `LoginGuard::prune()` behält
    deshalb mindestens zwei Stunden.
- **Fail2ban für die Oberfläche:** `LoginGuard::recordFailure()` schreibt
  `sernuvio-panel[pid]: authentication failure; rhost=<ip>` (Facility auth) ins Journal, ohne E-Mail.
  Filter `/etc/fail2ban/filter.d/sernuvio-panel.conf` mit `journalmatch = SYSLOG_IDENTIFIER=sernuvio-panel`,
  Jail `sernuvio-panel` (10 Versuche, Ports 80, 443 und der Panel-Port). Ein Test in `tests/run.php` hält
  Zeile und Filter gleich. Roundcube: mitgelieferter Filter `roundcube-auth` auf
  `/var/lib/sernuvio-webmail/logs/errors.log` (Datei wird angelegt, sonst startet die Jail nicht). Dazu
  `recidive`: wer fünfmal am Tag gesperrt wird, bleibt eine Woche draußen, auf allen Ports.
  Geprüft mit `fail2ban-regex` gegen echte Zeilen und `fail2ban-client -t`; ein laufendes Journal gab es in
  der Prüfumgebung nicht.
- **Automatische Sicherheitsupdates:** `hd_auto_updates`, `unattended-upgrades` mit eigener Datei
  `52sernuvio-auto-upgrades` (gewinnt gegen `20auto-upgrades`, ohne sie anzufassen), auf der RHEL-Familie
  `dnf-automatic` nur mit Sicherheitsupdates. Abschaltbar mit `--without-auto-updates`. Roundcube kommt nicht
  über Systemupdates: Version und Prüfsumme in `deploy/mail-dns.sh` (`RC_VERSION`, `RC_SHA256`) von Hand
  nachziehen, wenn Roundcube eine Sicherheitsmeldung herausgibt.
- **SSH nur mit Schlüssel** (`--ssh-keys-only`, sonst unberührt): `/etc/ssh/sshd_config.d/10-sernuvio.conf`
  mit `PermitRootLogin prohibit-password`, `PasswordAuthentication no`. Nur, wenn in
  `/root/.ssh/authorized_keys` oder `/home/*/.ssh/authorized_keys` ein Schlüssel steht und sshd das Verzeichnis
  liest; `sshd -t` vor dem Neuladen, sonst wird die Datei entfernt. 10-…, weil sshd den ersten Wert nimmt und
  `50-cloud-init.conf` sonst gewinnt. Kunden-SFTP der isolierten Webseiten läuft ohnehin über Schlüssel.

### ModSecurity: drei Modi

`websites.waf_mode` ist `off`, `detect` oder `block` (`Core\Waf`). Je Modus eine Regeldatei:
`/etc/sernuvio/modsec/sernuvio-detect.conf` und `…/sernuvio-block.conf`; der Platzhalter `%waf%` im Helfer
erlaubt genau diese zwei. Apache setzt den Modus im vHost (`SecRuleEngine DetectionOnly|On|Off`), die Regeln
lädt dort `security2.conf` global. Erst eine Zeit lang protokollieren und das Fehlerprotokoll ansehen, dann
blockieren — bei CMS gibt es Fehlalarme.

**Falle, beim Prüfen gefunden:** `owasp-crs.load` enthält `IncludeOptional`, das nur ModSecurity 2 (Apache)
kennt. nginx nutzt ModSecurity 3 und lehnte die ganze Regeldatei ab — `nginx -t` scheiterte, der Helfer rollte
zurück. ModSecurity hat unter nginx also nie gewirkt. `hd_waf_regeln` schreibt die Liste jetzt mit `Include`
und nur vorhandenen optionalen Dateien. `modsecurity.conf-recommended` taugt aus demselben Grund nicht
(`SecRequestBodyInMemoryLimit` kennt Version 3 nicht); ohne eigene `modsecurity.conf` steht stattdessen
`SecRequestBodyAccess On` in der Datei. Nach dem Ausrollen `bash ./install.sh` laufen lassen, damit die
Regeldateien neu entstehen. Geprüft in Ubuntu 24.04 mit nginx 1.24 und Apache 2.4.58: normale Anfrage 200,
SQL-Injection/XSS in der Abfrage 403 bei `block`, 200 und Eintrag im Fehlerprotokoll bei `detect`; der Helfer
nimmt alle sechs Varianten an und lehnt eine fremde Regeldatei ab.

### Mail: echtes Zertifikat, Redis, CAA

- `deploy/sernuvio-mail-tls` (nach `/usr/local/sbin`, ohne sudo-Regel, nur root): sucht unter
  `/etc/letsencrypt/live` ein gültiges Zertifikat, das `myhostname` abdeckt (`openssl x509 -checkhost`, also
  auch Wildcards), nimmt das mit der längsten Laufzeit und stellt Postfix (`smtpd_tls_cert_file`) und Dovecot
  (`99-sernuvio-tls.conf`, 2.3: `ssl_cert = <…`, 2.4: `ssl_server_cert_file`) um. Der live-Pfad bleibt, damit
  Erneuerungen ohne Umstellung greifen. Läuft beim Einrichten und als certbot-Hook
  (`renewal-hooks/deploy/sernuvio-mail-tls`), lädt nach jeder Erneuerung neu (`RENEWED_LINEAGE`). Ohne
  passendes Zertifikat bleibt snakeoil; die Systemprüfung meldet das als Warnung. Der einfachste Weg zum
  Zertifikat: eine Webseite mit dem Mailnamen anlegen und SSL einschalten. Geprüft: Dovecot (993) und Postfix
  (25, STARTTLS) liefern danach das Wildcard-Zertifikat aus.
- Rspamd mit Redis (`redis-server`, nur 127.0.0.1, 6379 bleibt in der Firewall zu): `local.d/redis.conf`,
  Bayes in Redis mit `autolearn`, Greylisting ab 4 Punkten. Läuft Redis nicht, wie bisher ohne beides.
  Geprüft: `rspamadm configtest`, `rspamc stat` zeigt die Bayes-Statistik als `type: redis`.
- DNS-Vorlagen setzen zusätzlich `CAA 0 issue "letsencrypt.org"`. Nur ein Eintrag: jede Vorlage ersetzt den
  ganzen Satz gleichen Namens und Typs, ein zweiter (`issuewild`) hätte den ersten überschrieben; `issue`
  gilt ohne `issuewild` auch für Wildcards.

## Statistik (Matomo)

Matomo läuft **einmal im Verbund, auf dem Hauptserver**, unter `/analytics/` auf der Adresse der
Oberfläche. Jeder Server mit Webseiten — Hauptserver, Hosting-Knoten, Server mit Spiegeln hinter dem
Verteiler — liest die Zugriffsprotokolle **seiner** Webseiten und schickt neue Zeilen über die
Tracking-Schnittstelle (`matomo.php`, Bulk) an diese Instanz. Protokolldateien verlassen nie den Server.
Bei Lastverteilung landen die Teile aller Server in derselben Matomo-Seite.

**Einrichtung** (`deploy/analytics.sh`, `analytics_einrichten`, abschaltbar mit `--without-analytics`):
- Auf einem Knoten (`cluster-login.json` mit `"mode": "target"`) wird nichts installiert.
- **Immer die neueste Version:** `deploy/sernuvio-analytics-update` (installiert nach
  `/usr/local/sbin`, täglich 04:41 aus `/etc/cron.d/sernuvio-analytics`, auch bei jedem `install.sh`).
  Neueste stabile Version von `api.matomo.org/1.0/getLatestVersion/` mit `php_version` (dieselbe Quelle
  wie die Update-Prüfung von Matomo; liefert nur, was zur PHP-Version passt), sonst
  `builds.matomo.org/LATEST`. Offizielles Paket, geprüft mit GPG gegen den fest eingetragenen Schlüssel
  `F529A27008477483777FC23D63BB30D0E5D2C749` (wie im offiziellen Docker-Image; Ersatzweg
  `builds.matomo.org/signature.asc` nur mit passendem Fingerabdruck), ohne `VALIDSIG` wird nichts
  ausgepackt; zusätzlich PHP-Mindestversion aus `composer.json`. Ablauf: `flock`, `mysqldump` nach
  `/var/backups/sernuvio-analytics` (3 behalten), `current` atomar umschalten, FPM neu laden,
  `core:update`; scheitert es, zurück auf die alte Version **und** die Sicherung. Nie auf eine ältere
  Version. Programmordner: aktuelle und vorige Version bleiben. Stand für die Oberfläche in
  `/etc/sernuvio/analytics-update.json` (Einstellungen → System → Statistik, Systemprüfung warnt bei
  Fehler oder wenn er seit 3 Tagen nicht lief), Protokoll `/var/log/sernuvio-analytics-update.log`.
  Ohne Netz: Plugin und `bootstrap.php` trotzdem auffrischen, als Fehler melden. `MA_VERSION` in
  `analytics.sh` ist nur noch Ersatz für die allererste Einrichtung. Matomos eigener Updater bleibt aus
  (`enable_auto_update = 0`: der Programmordner gehört root). Geprüft: Umschalten, Rückfall samt
  Sicherung (mit absichtlich kaputtem `core:update`), ohne Netz; nicht live: Download und Signatur.
- Programm root-eigen unter `/opt/sernuvio-analytics/releases/<v>`, `current` zeigt darauf.
  Konfiguration und temporäre Dateien unter `/var/lib/sernuvio-analytics` (`bootstrap.php` im
  Programmordner setzt `PIWIK_USER_PATH`). Eigener Benutzer, eigener FPM-Pool
  (`/run/php/sernuvio-analytics.sock`), eigene MariaDB-Datenbank `sernuvio_matomo` (MariaDB wird bei
  Bedarf installiert, Zugang als root über den Socket).
- **Ohne Assistent im Browser:** Matomo hat keinen Installationsbefehl. `deploy/matomo-install.php`
  macht die Schritte des Assistenten nach (`DbHelper::createTables`, Updater, Superuser, Abschluss),
  legt das Konto `sernuvio-import` an und gibt zwei Schlüssel aus. Falle beim Bauen:
  `UsersManager\Model::addTokenAuth()` hasht selbst — wer vorher hasht, bekommt einen Schlüssel, den
  Matomo nie annimmt. Die Tabellen müssen vor `FrontController::init()` entstehen, sonst bricht es an
  `matomo_option` ab.
- `/etc/sernuvio/analytics.json` (root, Gruppe der Oberfläche, 0640): `api_url` und `token` (Superuser,
  bleibt auf dem Hauptserver), `import_url`/`import_token`, `public_path`. Zugang für Administratoren zur
  Matomo-Oberfläche: `/root/sernuvio-analytics-admin.txt` (0600), Benutzer `admin`.
- Einstellungen: Berichte nur im Zeitplan (`/etc/cron.d/sernuvio-analytics`, stündlich `core:archive`),
  kein Archivieren beim Aufruf, keine Aktualisierung und kein Marktplatz aus der Oberfläche,
  `enable_trusted_host_check = 0` (die Oberfläche kennt ihren öffentlichen Namen nicht immer; erreichbar
  ist Matomo nur über ihren vHost), `force_ssl` bei TLS, IP-Adressen um zwei Bytes gekürzt.
- vHost: wie Webmail eine eigene Datei (`snippets/sernuvio-analytics.conf` bzw.
  `/etc/sernuvio/analytics/apache.conf`), im vHost eine Zeile. nginx mit **Positivliste**: Einstiegspunkte
  (`index.php`, `matomo.php` …) und statische Dateien, alles andere 404 (geprüft: `console`, `LICENSE`,
  `config/`, `core/`, `vendor/`, `bootstrap.php`, `.gitignore`). Apache-Einbindung ungetestet.

**Zwei Schlüssel.** Der Superuser-Schlüssel legt Seiten an und liest Berichte, nur auf dem Hauptserver.
Das Importkonto hat Schreibrecht nur auf die Seiten, die Sernuvio anlegt (`UsersManager.setUserAccess`);
Schreibrecht genügt für Aufrufe mit `cip` und alten `cdt` (`Request::authenticateSuperUserOrAdminOrWrite`).
Nur dieser Schlüssel geht an andere Server. Missbraucht ließe er erfundene Besuche zu, sonst nichts.

**Abgleich** (`Analytics::syncSites`, nur Hauptserver, stündlich und per Knopf): je Webseite der
Hauptdatenbank — auch die auf Knoten — eine Matomo-Seite mit Domain und Aliasnamen (http und https).
Kennung in `websites.analytics_site_id`, Prüfwert der Adressen in `analytics_urls`; ändern sich die
Aliasnamen, wird die Seite angepasst. Falle: `SitesManager.addSite` antwortet mit `{"value": id}`, und
`(int)` auf ein Feld ergibt immer 1 — im Test landeten so alle Webseiten auf Seite 1. Gelöschte Webseiten
behalten ihre Matomo-Seite (Verlauf).

**Knoten.** `Analytics::pushToNodes` schickt beim Abgleich `analytics-config` über den signierten
Hosting-Kanal (`ClusterHosting::serverTarget`). Der Knoten baut die Adresse selbst aus der **privaten
Absenderadresse** des geprüften Auftrags (WireGuard) und dem Port des Hauptservers — die öffentliche
Adresse hat meist ein selbst ausgestelltes Zertifikat, und eine Adresse aus dem Auftrag wäre ein Weg,
den Import umzulenken. Speichert `storage/analytics-node.json` (0600). Server ohne Hosting-Kanal (Spiegel
im HA-Verbund): `php bin/analytics.php connect URL TOKEN`, die Zeile zeigt der Hauptserver unter
Einstellungen → System → Statistik. TLS wird geprüft, außer das Ziel ist eine Loopback- oder private
Adresse (`Analytics::post`).

**Import** (`AnalyticsImport`, `bin/analytics.php`, vom Planer jede Minute gestartet, läuft nie doppelt,
importiert alle 15 Minuten):
- Je Webseite ohne `hosting_server_id` das Protokoll aus `LogManager::path()`. Matomo-Seite aus der
  Datenbank, sonst auf Knoten über `SitesManager.getSitesIdFromSiteUrl` nach Domain (noch nicht angelegt:
  überspringen, der Hauptserver legt sie beim Abgleich an).
- Stand je Datei in `analytics_offsets` (Inode, Position) der Datenbank **dieses** Servers. Nur bis zum
  letzten Zeilenende; anderer Inode: erst Rest von `access.log.1`, dann die neue Datei von vorn; kleiner
  als die Position: von vorn. Die Position rückt erst nach Annahme durch Matomo vor; höchstens 50 000
  Zeilen je Webseite und Lauf, je Anfrage 200.
- Eigener Code statt `import_logs.py`: kein Python, keine Matomo-Kopie auf Knoten. Gleiche Regeln wie dessen
  Vorgaben: nur GET mit 200/304, Downloads (pdf, zip …) als Download, ohne statische Dateien, ohne Bots
  und Werkzeuge (Liste `BOT`), ohne `.well-known`, `wp-cron.php` und Ähnliches. Die Zeilen (Format
  combined) nennen keinen Host; Schema und Domain kommen von der Webseite.

**Anmeldung mit dem Sernuvio-Konto** (Plugin `deploy/matomo-plugin/SernuvioLogin`, vom Update-Skript
in jede Version gelegt und aktiviert):
- `GET /analytics-login` (Sernuvio, nur Hauptserver, `Analytics::ssoAvailable`) stellt ein Ticket aus:
  base64url(JSON) `.` HMAC-SHA256 mit `sso_secret` (64 hex, in `analytics.json` und in Matomos
  `[SernuvioLogin] secret`; `install.sh` legt es an, auch bei älteren Installationen), 60 s gültig, Nonce
  wird in Matomos `option`-Tabelle gemerkt (zweiter Aufruf scheitert), Ziel nur `index.php?…` ohne
  `module=Login`. Inhalt: uid, E-Mail, admin, Matomo-Seiten aus `allForUser`, Sprache.
- Das Plugin (`index.php?module=SernuvioLogin&action=sso`) legt den Benutzer an (Login = Sernuvio-E-Mail,
  bei Kollision mit Zusatz; nie ein fremdes Konto wie `admin`), Zuordnung über uid in `option`. Bei jeder
  Anmeldung: Administratoren → Superuser, alle anderen → `view` genau auf ihre Seiten (alte Rechte weg).
  Kein bekanntes Passwort, E-Mail `…@sernuvio.invalid` (Zurücksetzen per Mail führt ins Leere);
  `Login.userRequiresPasswordConfirmation` → aus für diese Konten (wie LoginLdap), sonst könnten
  Admins nichts bestätigen. Sitzung über `Session\SessionInitializer` mit eigener `Auth`.
- Matomos Anmeldeformular (GET, nicht angemeldet) leitet nach `/analytics-login?ziel=…`; Notfallzugang
  des lokalen `admin`: `/analytics/index.php?module=Login&local=1`. Abmelden: `login_logout_url` →
  `SernuvioLogin.loggedOut` → `/` (sonst sofort wieder angemeldet). Falle: ein Cookie beim Abmelden
  geht nicht, Matomos `Common::sendHeader` ersetzt alle `Set-Cookie`. Falle: Matomo cacht die Ereignisse
  der Plugins — nach neuen Plugin-Dateien `console cache:clear`.
- Gelöschte Sernuvio-Benutzer behalten ihr Matomo-Konto, können sich aber nicht mehr anmelden.

**Oberfläche:** Reiterleiste der Webseite → „Statistik“ (`/websites/{id}/statistik`, Besitzer und
Administratoren, auch für Webseiten auf Knoten). Kacheln, Verlauf, Seiten, Verweise, Herkunft, Browser,
Geräte, Downloads, 7/30/90 Tage, Bezeichnungen in der Sprache der Oberfläche, 15 Minuten
zwischengespeichert (`storage/cache/analytics`). „In Matomo öffnen“ für alle, die die Webseite sehen
(über `/analytics-login?site=…`).
Leerer Zeitraum: Hinweis statt nur Nullen. `Analytics::report` fragt dann `Live.getCounters` (Rohdaten,
**höchstens 2880 Minuten**, mehr lehnt Matomo ab) und unterscheidet „eingelesen, aber noch nicht
ausgewertet“, „noch kein Import“ (Stand aus `storage/analytics-state.json`, Fehler nur für Admins) und
„Webseite auf anderem Server“. Leere Berichte werden nur 2 Minuten zwischengespeichert. Der Hinweis sagt
auch, dass kein Tracking-Code nötig ist — Nutzer erwarten sonst einen. Einstellungen → System → Statistik: Stand, Knoten, Abgleich per Knopf,
Befehl zum Verbinden. Systemprüfung: „Statistik“.

**Geprüft in Ubuntu 24.04** mit Matomo 6.0.0 aus dem Git-Stand des Tags (das Paket selbst war aus der
Prüfumgebung nicht erreichbar; Signaturprüfung daher nicht live getestet), MariaDB 10.11, PHP 8.3, nginx:
Einrichtung und zweiter Lauf (keine neuen Schlüssel), Auslieferung und Sperren, Abgleich (2 Seiten,
Aliasse nachgezogen), Import (527 Zeilen → 251 Aufrufe → 149 Besuche), `core:archive`, Berichte über die
API und als Seite für Admin und Kunde, fremde Webseite 404, ein zweiter Server mit eigener Datenbank per
`connect` in dieselbe Matomo-Seite, gedrehtes Protokoll ohne Doppelungen. Nicht getestet: der signierte
Auftrag an einen echten Knoten, Apache, Debian 13.

## PHP-Einstellungen je Webseite

Umgesetzt über eine **`.user.ini`** im Dokumentenverzeichnis. Das ist der einzige Weg, der ohne
root, ohne Neustart und bei nginx wie bei Apache gleich funktioniert, solange sich alle Webseiten
einen FPM-Pool teilen. Zwei Grenzen gehören dazugesagt, sie stehen auch in der Oberfläche:

- PHP liest die Datei nur alle `user_ini.cache_ttl` Sekunden neu (Vorgabe 300). Eine Änderung
  wirkt nicht in derselben Sekunde.
- Es gehen nur Einstellungen der Stufen `PHP_INI_ALL` und `PHP_INI_PERDIR`. `disable_functions`,
  `open_basedir` und Verwandte bestimmt der Pool; sie kommen mit einem eigenen Pool je Webseite.

Erlaubt ist ausschließlich, was in `PhpSettings::allowed()` steht, und auch das nur in den dort
angegebenen Grenzen. Die Datei wird nie aus Eingaben zusammengesetzt, sondern aus geprüften Werten
erzeugt; Werte mit Zeilenumbruch fallen weg, bevor sie eine zweite Zeile werden können. Bytewerte
landen in einer Schreibweise (`268435456` wird zu `256M`), damit in der Oberfläche nicht zweimal
dasselbe in zwei Formen steht.

**Geplante Aufgaben bekommen dieselben Werte** als `-d name=wert` auf die Kommandozeile. Sonst
liefe dieselbe Datei im Browser mit 256 MB und nach Zeitplan mit 128 MB — ein Fehler, den man
stundenlang sucht. Was auf der Kommandozeile keinen Sinn ergibt (`upload_max_filesize`,
`post_max_size`, `max_input_time`), bleibt weg.

## SQLite unter mehreren Prozessen

Es schreiben gleichzeitig: der Webserver, der Planer und die abgekoppelten Arbeiter für
Sicherungen, Git und Vorschaubilder. Deshalb steht die Datenbank im **WAL-Modus** mit
`busy_timeout` (Vorgabe 5 s) und `synchronous = NORMAL`. Ohne das sperrt jeder Schreibvorgang die
ganze Datei und ein zweiter Prozess scheitert sofort mit „database is locked", statt kurz zu
warten. Neben der `.sqlite` liegen dann `-wal` und `-shm`; beide gehören dem Webserver-Benutzer
und sind nicht versioniert.

Für eigene Skripte: ein offener Cursor hält eine Lesetransaktion. `fetchColumn()` ohne
`closeCursor()` kann einem parallelen Schreiber im Weg stehen — die Repositories tun das nicht,
weil ihre Statements sofort aus dem Gültigkeitsbereich fallen.

## Konventionen

- Code auf Englisch. Jede PHP-Datei beginnt mit `declare(strict_types=1);`, Namespace `Sernuvio\…`,
  ein Typ pro Datei.
- **Alle** sichtbaren Texte laufen über `t('bereich.schluessel')` und stehen in allen drei
  Sprachdateien. Keine festen Texte in Templates oder Controllern. Fallback ist Deutsch.
  Nach jeder Textänderung `php bin/check-translations.php` ausführen.
- SQL nur in Repositories, ausschließlich mit Prepared Statements.
- Ausgaben in Templates immer mit `e()` escapen. Schreibende Formulare enthalten `csrf_field()`;
  der Router prüft jeden POST automatisch.
- Routen nur in `config/routes.php`. Rechte dort über `auth:` und `admin:` setzen, nicht im
  Controller nachbauen. Controller bleiben schlank und rufen Repositories auf.
- Schemaänderungen nur als **neue** Migrationsdatei in `database/migrations/`. Bestehende Dateien
  nie ändern, sonst laufen vorhandene Installationen auseinander.
- Eine Migration muss bestehende Installationen funktionsfähig lassen, nicht nur das Schema
  treffen. `002_user_roles.sql` setzt vorhandene Konten deshalb auf `admin`: vor den Rollen durfte
  jedes Konto alles, und die Spaltenvorgabe `user` hätte alle Bestandsbenutzer ausgesperrt.
- Bootstrap-Klassen bevorzugen. Eigenes CSS nur in `public/assets/app.css` und nur, wo Bootstrap
  nichts anbietet. Eigene Farben über die Variablen `--sv-*`.
- Beim Anlegen einer Webseite versucht Sernuvio, das Dokumentenverzeichnis selbst zu erstellen
  (`Hosting::ensureDocumentRoot()`). Scheitert das an fehlenden Rechten, ist das kein Fehler:
  der Helfer holt es beim Anwenden der Webserver-Konfiguration nach. Die Detailseite warnt,
  solange das Verzeichnis fehlt.
- Das Dokumentenverzeichnis wird aus der Domain abgeleitet (`Hosting::documentRoot()`), nicht
  eingetippt. Der beim Anlegen errechnete Pfad wird gespeichert, damit eine spätere Änderung am
  Basispfad bestehende Webseiten nicht verschiebt.
- Neue Angaben, die in den vHost einfließen, immer in **beiden** Vorlagen ergänzen (nginx und
  Apache) und danach gegen `nginx -t` beziehungsweise `apachectl configtest` prüfen.
- Neue Paketangaben immer in **beiden** Profilen ergänzen (`resources/php/debian.php` und
  `rhel.php`) und zusätzlich in den fest eingebauten Profilen von `deploy/sernuvio-php`.

## Darstellung

- Zwei Flächen-Ebenen: `--sv-bg` ist die Seite, `--sv-surface` sind Karten und Kacheln. Sie müssen
  sich unterscheiden, sonst wirkt die Oberfläche flach.
- Heller und dunkler Modus über `data-bs-theme`. Die Wahl liegt in `localStorage`, ein kurzes
  Skript im `<head>` setzt sie vor dem ersten Rendern.
- Für neutrale Knöpfe `.sv-chip` verwenden, **nicht** `btn-light`: das bliebe im dunklen Modus hell.
- Die Seitenleiste teilt sich zwei Klassen: `.sv-sidebar-panel` für die Optik, `.sv-sidebar` nur
  für die feste Leiste ab Desktop-Breite. Das Offcanvas darf `.sv-sidebar` **nicht** bekommen,
  sonst überschreibt `position: sticky` Bootstraps `position: fixed` und das Menü bleibt im
  Textfluss stehen.

### Auslieferung von CSS und JavaScript

Die Oberfläche liefert rund 350 KB CSS und JavaScript aus, davon allein 232 KB Bootstrap.
Komprimiert bleiben davon 79 KB. nginx komprimiert von Haus aus **nur** `text/html`, Apache ohne
`mod_deflate` gar nichts — deshalb trägt `install.sh` `gzip_types` beziehungsweise
`AddOutputFilterByType` in den vHost der Oberfläche ein, bei bestehenden Installationen über
`panel_auslieferung_nachziehen` (Marke `# sernuvio-auslieferung`, Sicherung `.vor-auslieferung`).

Damit die Dateien zugleich lange im Browser bleiben dürfen, hängt der Helfer `asset()` aus
`src/Core/helpers.php` den **Änderungszeitpunkt** an die Adresse: `/assets/app.css?v=1795354370`.
Nach einem Update ändert sich die Adresse und der Browser holt die Datei von selbst neu. Erst
dadurch ist `Cache-Control: public, max-age=2592000, immutable` auf `/assets/` gefahrlos — ohne
die Marke behielte er nach einem Update bis zu einem Monat lang die alte Fassung, und das ist der
Fehler, der sich am schwersten finden lässt. **Neue Verweise auf `/assets/` immer über `asset()`
schreiben.**

## Sicherheit (verbindlich)

- Passwörter nur mit `password_hash` / `password_verify`, mindestens 8 Zeichen.
- FTP- und SSH-Secrets nur verschlüsselt über `Crypto::encrypt()`. Sie dürfen nie in Listen
  erscheinen, nie geloggt und nie in Fehlermeldungen ausgegeben werden. Entschlüsselt werden sie
  ausschließlich auf der Seite „Verbindungsdaten", die per POST aufgerufen wird und
  `Cache-Control: no-store` setzt.
- `SERNUVIO_SECRET` (mind. 32 Zeichen) muss gesetzt sein, sonst bricht die Verschlüsselung ab.
- Rollen: `admin` sieht und verwaltet alles. `user` sieht nur Zugänge, die ihm zugewiesen sind,
  und nur die Webseiten dazu. Die Einschränkung wird in den Repositories über die Abfrage
  durchgesetzt, nicht erst in der Ansicht.
- Der letzte Administrator und das eigene Konto lassen sich nicht löschen. Bleibt dennoch kein
  Administrator übrig, hilft `php bin/set-role.php <email> admin`.
- Bei falscher Anmeldung die gleiche Meldung für falsche E-Mail und falsches Passwort, damit sich
  vorhandene Konten nicht erraten lassen.
- Webserver-Dokumentenroot ist `public/`. Der Rest des Projekts darf nicht öffentlich erreichbar
  sein. `storage/`, `vendor/` und `config/*.local.php` werden nicht versioniert.
- Die Oberfläche läuft unter einem **eigenen Systembenutzer** mit eigenem FPM-Pool, nicht unter dem
  des Webservers (siehe „Eigener Benutzer für die Oberfläche"). Was sie in den Webseiten anlegt,
  bekommt Gruppe und Schreibrecht des Webservers über `Hosting::share()` / `shareTree()`.
- Der privilegierte Helfer prüft **den Inhalt** jeder abgelegten Datei gegen die Zeilen, die die
  Vorlagen erzeugen. Neue Anweisungen in einer Vorlage gehören in dieselbe Liste im Helfer.
- Jede Antwort trägt `X-Frame-Options`, `Referrer-Policy`, `X-Content-Type-Options` und eine
  Inhaltsregel (CSP) mit Einmalwert für das Skript im Seitenkopf (`Core\Security`). Deshalb gibt
  es in Vorlagen **keine** eingebetteten Handler wie `onsubmit`; Rückfragen laufen über
  `data-sv-confirm` und einen Zuhörer in `app.js`.
- Weitergeleitet wird ausschließlich auf Pfade dieser Installation (`Response::isLocalPath()`).
  Ein Pfad, der mit `//` oder `/\` beginnt, ist für den Browser eine fremde Adresse.
- `auth.cookie_secure` entscheidet über das Merkmal `secure` am Sitzungs-Cookie. Vorgabe `'auto'`:
  über TLS ja, im Klartext nein — die Oberfläche darf hinter einem Proxy oder in einem
  WireGuard-Netz auch im Klartext erreichbar sein. `security.hsts_seconds` ist bewusst 0, weil
  `install.sh` ein selbst ausgestelltes Zertifikat ausstellt.
- Die `.user.ini` einer Webseite verwaltet Sernuvio; der Dateimanager fasst sie nicht an
  (`FileManager::managedNames()`). Eine `.user.ini` in einem **Unterordner** bleibt Sache des
  Benutzers und kann die Grenzen dort weiterhin anheben — die PHP-Einstellungen je Webseite sind
  eine Betriebseinstellung, keine Schranke. Erst ein eigener Pool je Webseite macht sie dicht.

## Status

**Umgesetzt:**
- Verbund mehrerer Server über ein privates Netz: Plan je Server, Lastverteilung über HAProxy,
  Übernahme des Panels über ein von Pacemaker verwaltetes Volume
- Synchronisierung einer Webseite auf Zielserver, dazu bearbeitbare Spiegel mit Rückweg zur Quelle
- Anmeldung über Panels hinweg mit der Rolle `cluster_admin`
- Anmeldedienst je Webseite (OpenID Connect mit PKCE): Webseiten melden Besucher mit dem
  Sernuvio-Konto an, mit Freigabe je Webseite und einmaliger Zustimmung
- PHP-Versionen kommen aus der Paketquelle statt aus einer Handliste, mit Pflegestand von
  php.net daneben; fehlende Versionen installiert der Planer von selbst nach
- Pakete des Servers aktualisieren, auf Knopfdruck oder nach Zeitplan, über `sernuvio-update`
- Ein-Klick-Installation von WordPress und Drupal; die Versionen kommen von den Projekten selbst
- phpMyAdmin je Datenbank mit zeitlich begrenzter Freigabe
- Oberfläche unter eigenem Systembenutzer und eigenem PHP-FPM-Pool, getrennt von den Webseiten
- Inhaltsprüfung der abgelegten Webserver-Konfigurationen im privilegierten Helfer
- Sitzungen werden bei jedem Passwortwechsel entwertet, die eigene bleibt bestehen
- Sicherheitskopfzeilen samt Inhaltsregel für jede Antwort
- Anmeldung, Abmeldung, Sessionschutz, CSRF-Prüfung für alle POST-Anfragen
- Rollen `admin` und `user` samt Rechteprüfung auf Routen- und Abfrageebene
- Übersicht mit Kennzahlen und zuletzt angelegten Webseiten
- Webseiten: anlegen (Dokumentenverzeichnis wird abgeleitet), auflisten, Detailseite mit Tabs,
  löschen (mit Kaskade, entfernt auch den abgelegten vHost)
- Webseiten-Einstellungen: PHP-Version, SSL-Schalter, Status, Pfad, weitere Hostnamen
- Webserver-Konfiguration erzeugen, ablegen und über den Helfer anwenden (nginx und Apache),
  mit Rückrollen bei fehlerhafter Konfiguration
- Einstellungen: installierte PHP-Versionen und Erweiterungen anzeigen, aus der Positivliste
  nachinstallieren, Aufträge im Hintergrund mit Protokoll
- MySQL-Datenbanken je Webseite anlegen und löschen, mehrere Benutzer je Datenbank, Passwort
  neu setzen, Verbindungsdaten mit den tatsächlich vergebenen Rechten anzeigen
- Dateimanager je Webseite: blättern, hochladen, Ordner und Dateien anlegen, Textdateien
  bearbeiten, umbenennen, herunterladen, löschen
- Dokumentenverzeichnis wird beim Anlegen erstellt, mit Platzhalterseite
- Let's-Encrypt-Zertifikate anfordern und erneuern, Ablauf im Blick, HTTPS mit einem Knopf
  einschalten; automatische Erneuerung über certbot samt Hook zum Neuladen
- FTP- und SSH-Zugänge: anlegen, auflisten, löschen, Verbindungsdaten anzeigen
- Benutzerverwaltung: anlegen, auflisten, löschen, Zugänge zuweisen und entziehen
- Mehrsprachige Oberfläche (Deutsch, Englisch, Spanisch) mit Browser-Erkennung und Umschalter
- Heller und dunkler Modus, Mobilansicht mit ausfahrbarem Menü
- Eigenes Konto: Name und Passwort ändern; Administratoren setzen Passwörter zurück
- Rate-Limit der Anmeldung, je Adresse und je Konto
- HTTPS für die Oberfläche, vom Installationsskript eingerichtet
- Protokolle je Webseite: Zugriffe und Fehler ansehen, laufend nachgeladen, mit Filter und
  Hervorhebung; logrotate wird mit eingerichtet
- Installationsskript, das einen Server vollständig einrichtet, dazu Systemprüfung auf der
  Kommandozeile und in der Oberfläche samt Hinweis, solange etwas fehlt
- Vorschaubild je Webseite, mit Chromium auf dem eigenen Server aufgenommen; aufgefrischt
  über den Planer und auf Knopfdruck
- Geplante Aufgaben je Webseite: PHP-Skript oder Adresse nach Zeitplan, Verlauf mit Ausgabe,
  Sofortstart, Anhalten; eigener Planer mit einem Eintrag in der System-Crontab
- Git je Webseite: Repository verbinden, holen, veröffentlichen, Verlauf ansehen; Zugang
  öffentlich, per Token über HTTPS oder per Deploy-Key über SSH, Schlüssel auf Wunsch erzeugt
- Sicherungen je Webseite: Dateien und Datenbanken in einem Archiv, herunterladen, einspielen
  (wahlweise mit Leeren des Dokumentenverzeichnisses), löschen, täglich oder wöchentlich über
  den Planer, Aufbewahrung begrenzt
- Leistungsanzeige: CPU, Last, Speicher, Swap, Platte und Netz als Momentaufnahme und als
  Verlauf über Stunden bis Tage, Kurven als serverseitig erzeugtes SVG, Zustand der Dienste
- Traffic und Anfragen je Webseite, fortlaufend aus den Zugriffsprotokollen gezählt
- Quoten je Webseite: Speicherplatz, Datenbankgröße, Monatstraffic sowie Anzahl Datenbanken,
  Zugänge und Aufgaben; durchgesetzt beim Hochladen, Speichern und Anlegen
- Geschützte Verzeichnisse je Webseite: Passwortschutz über den Webserver, mehrere Benutzer je
  Verzeichnis, Passwortdateien außerhalb des Dokumentenverzeichnisses
- Weiterleitungen je Webseite: Pfad und alles darunter an eine Adresse, Codes 301, 302, 307, 308;
  nur Administratoren, durch den Webserver umgesetzt (nginx und Apache)
- Hotlink-Schutz je Webseite: Bilder, Videos und PDFs nur von den eigenen Hosts und den eingetragenen
  Hosts (Wildcards möglich); ebenfalls im Webserver
- Eigene Fehlerseiten je Webseite für 404 und 503 (Wartung); nginx liefert sie intern aus, Apache
  über `ErrorDocument`; die Dateien liegen im `errors/`-Ordner der Webseite und werden geprüft
- Name einer Webseite in den Einstellungen änderbar (höchstens 100 Zeichen, keine Steuerzeichen);
  der Domainname bleibt unverändert
- Angemeldete Sitzungen je Konto auf der Kontoseite: Browser, Adresse, Anmeldung und letzte Aktivität
  sehen, einzelne beenden oder alle anderen. Passwortwechsel beendet die übrigen Sitzungen, der
  Administrator beendet beim Zurücksetzen alle. Bestehende Anmeldungen werden einmal abgemeldet.
- Passwort vergessen: Link per E-Mail über die SMTP-Einstellungen der Benachrichtigungen, nur
  mit öffentlicher Adresse (`app.url`) und Versandserver sichtbar; gleiche Antwort für vorhandene
  und fehlende Konten, drei Links je Konto und Stunde, Link einmal gültig für 60 Minuten,
  nach dem Zurücksetzen enden alle Sitzungen des Kontos
- Anmeldeadresse auf der Kontoseite ändern: nur mit dem aktuellen Passwort, Prüfung auf Eindeutigkeit
  ohne Rücksicht auf Groß- und Kleinschreibung in einem SQL-Befehl. Offene Sitzungen bleiben.
- Zwei-Faktor-Anmeldung mit Authenticator-App (TOTP nach RFC 6238, eigene Umsetzung, sechs Stellen,
  30 Sekunden, ein Schritt Toleranz). Das Geheimnis ist verschlüsselt, ein Code gilt nur einmal
  (`totp_last_step`), acht Wiederherstellungscodes stehen als Hash da. Nach dem Passwort folgt die
  Abfrage unter `/login/2fa`; erst dann ist das Konto angemeldet. Ausschalten nur mit dem Passwort.
- Benachrichtigung bei ablaufenden Zertifikaten: der Scheduler prüft alle 15 Minuten jede Webseite mit
  SSL, meldet beim Wechsel auf „läuft ab“ und auf „abgelaufen“ (je eine Meldung, auch wenn „läuft ab“
  vorausging) und gibt Entwarnung, sobald das Zertifikat wieder gültig ist. Versand über die SMTP-Einstellungen der Benachrichtigungen.
- Zugriffsauswertung je Webseite: Anfragen je Tag (14 Tage), Statuscodes, Pfade und Adressen, übertragene
  Menge und Anteil der Fehler, aus den letzten 5 MB des Zugriffsprotokolls im combined-Format
  (`Core\AccessStats`, rein und ohne Dateizugriff testbar).
- Zeitpläne in Worten: häufige Muster (alle N Minuten, stündlich, täglich, werktags, wöchentlich,
  monatlich) stehen im Klartext neben der Cron-Schreibweise; andere bleiben unverändert
  (`CronExpression::describe`).
- FTP- und SSH-Zugänge bearbeiten: Benutzer und Port; das Passwort lässt sich ersetzen, leer lässt es
  unverändert. Nur Administratoren. Typ und Host bleiben, wie sie sind.
- Benachrichtigungen per Webhook (https), zusätzlich zur E-Mail: JSON mit subject, text, host, time.
  Die Felder passen zu eingehenden Webhooks wie Slack; Discord-Adressen bekommen `content` (höchstens 2000
  Zeichen), Telegram-Adressen `https://api.telegram.org/bot<Token>/sendMessage?chat_id=<Nummer>` bekommen
  `chat_id` und `text` (höchstens 4096 Zeichen); siehe `NotificationManager::payload()` und `webhookProblem()`. Bei einem Fehler wird beim nächsten Takt erneut gesendet,
  dann kommt die E-Mail eventuell doppelt.
- Geplante Aufgaben aller Webseiten an einer Stelle (`/cron`): Zeitplan, Zustand und letzter Lauf. Sichtbar
  wie die Webseiten selbst; bearbeitet wird je Webseite.
- Zeitplan im Formular: die Beschreibung in Worten aktualisiert sich beim Tippen (`GET /cron/describe`,
  nur Lesen, ungültige Ausdrücke ergeben keine Beschreibung).
- Tests ohne Fremdbibliothek: `php tests/run.php`. Geprüft werden TOTP nach RFC 6238, Zeitpläne,
  gedrehte Protokolldateien, die Zugriffsauswertung und die Übersetzungsschlüssel.
- Vorschaubild einer Unterseite statt der Startseite: Pfad auf der eigenen Domain (`/shop?x=1`), nur
  Administratoren. Wird der Pfad geändert, entfernt Sernuvio das alte Bild (`ScreenshotManager::pathProblem()`).
- Vorschaubilder in zwei Größen: 640 Pixel für die Detailseite, 320 Pixel für die Liste (`?size=klein`, Datei
  `<id>-klein.png`). Fehlt die kleine Fassung, wird die große gezeigt.
- Traffic-Grenze je Webseite mit der Aktion „Webseite anhalten“: der Planer setzt den Status alle 15 Minuten,
  wenn das Monatslimit erreicht ist, und meldet es über die Benachrichtigungen. Die Serverkonfiguration folgt beim
  nächsten Schreiben. Wer wieder freischalten will, erhöht das Limit oder stellt die Aktion auf „nichts tun“.
- Veröffentlichen per Webhook (Schema von GitHub und Gitea, HMAC-SHA256 mit X-Hub-Signature-256): je Repository
  ein Geheimnis, das sich erneuern lässt. Ein Push auf den eingestellten Branch startet den Update-Job. Die Route
  `/hooks/git/{id}` ist ohne Anmeldung erreichbar; angenommen wird nur eine gültige Signatur.
- Gedrehte Protokolldateien (`access.log.1`, `.2.gz` …) je Protokoll aufgelistet und zum Herunterladen
  angeboten. Der Dateiname muss in der Liste des Ordners stehen; Pfade aus der Anfrage werden nicht benutzt.
- Serverschutz per `install.sh --with-hardening`: Firewall (ufw oder firewalld) und Fail2ban für SSH
- PHP-Einstellungen je Webseite über eine .user.ini, mit Positivliste und Grenzen; geplante
  Aufgaben erben dieselben Werte
- Bestehende Webseiten des Servers erkennen und übernehmen — beim Installieren und jederzeit
  in der Oberfläche, je Webseite mit der Wahl, ob Sernuvio die Konfiguration verwaltet
- Benachrichtigungen per E-Mail: Schwellwerte für CPU, Arbeitsspeicher und Platte sowie fehlgeschlagene
  geplante Aufgaben, Entwarnung bei Wechsel, Testmail, SMTP mit STARTTLS, SSL oder ohne Verschlüsselung
- Spieleserver über die API eines Pterodactyl-Panels: Eggs auswählen, Limits setzen, Server mit einem Klick
  anlegen, Verbindung testen
- Ereignisprotokoll für Administratoren: Anmeldungen sowie Benutzer, Webseiten und Datenbanken, mit Aufbewahrungsfrist
- Eigener PHP-FPM-Pool je Webseite ohne Isolation (`websites.fpm_pool`, Migration 045): eigener Socket
  `/run/php/sernuvio-<kennung>.sock`, eigene Prozessgrenzen und `open_basedir`, läuft im gemeinsamen
  PHP-FPM-Dienst als Webserver-Benutzer. Die Datei schreibt `deploy/sernuvio-fpm-pool`, der vorher
  mit `php-fpm -t` prüft und bei Fehler zurücksetzt. Der Webserver-Benutzer steht in
  `/etc/sernuvio/web-user`, den `install.sh` schreibt. Isolierte Webseiten behalten ihren eigenen Dienst.
  Ungetestet auf einem echten Server.
- Migrationssystem für Datenbankänderungen
- DNS auf eigenem PowerDNS-Server (`/dns`): Zonen anlegen und löschen, Einträge A, AAAA, CNAME, MX, TXT,
  NS, SRV, CAA. Die Prüfung steckt in `DnsRecords`, die API spricht `PowerDns` nur über 127.0.0.1 mit
  Schlüssel aus `/etc/sernuvio/powerdns.key`. Einrichtung durch `install.sh` (Standard, abschaltbar mit
  `--without-dns`, Code in `deploy/mail-dns.sh`). Fallen, die dort abgefangen werden:
  - `pdns-server` empfiehlt `pdns-backend-bind`; dessen Datei in `pdns.d` bricht den Start ab
    (»unknown setting 'bind-config'«). Installiert wird mit `--no-install-recommends`, das Paket wird
    entfernt, fremde Dateien in `pdns.d` kommen nach `pdns.d.sernuvio-abgelegt`, `pdns.conf` schreibt
    Sernuvio selbst (Original: `pdns.conf.sernuvio-orig`).
  - `pdns.d/sernuvio.conf` muss `root:pdns 0640` sein, sonst »Unable to open«.
  - Das Schema liegt je nach Version woanders; gesucht wird mit `dpkg -L pdns-backend-sqlite3`.
  - Die Vorgabe `local-address=0.0.0.0, ::` bricht auf Servern ohne IPv6 ab und stößt mit
    systemd-resolved (127.0.0.53) zusammen. `local-address` wird deshalb immer ausdrücklich gesetzt:
    nur öffentliche Adressen (ohne RFC 1918, CGNAT, Link-Local, IPv6-ULA, ohne Docker-/Bridge-
    Schnittstellen, ohne tentative/dadfailed), dazu 127.0.0.1 und `::1` nur mit IPv6. Ohne öffentliche
    Adresse (NAT) gelten alle nutzbaren. Dazu `local-address-nonexist-fail=no`: eine nicht bindbare
    Adresse wird übersprungen statt den Start zu verhindern (gesehen: ULA »Cannot assign requested
    address« auf blue-alligator). Neue IP → `install.sh` erneut ausführen.
  - Läuft ein fremder DNS-Dienst auf allen Adressen (BIND, dnsmasq), wird nichts eingerichtet.
  - Nach dem Start wird gewartet und die API geprüft; bei Fehler steht das Journal in der Ausgabe.
  Geprüft in Ubuntu 24.04 mit PowerDNS 4.8: Start, API, Zone anlegen, geteilter DKIM-TXT-Eintrag.
  `install.sh` schreibt außerdem `/etc/sernuvio/dns.json` (öffentliche IPv4/IPv6, Mailname = Postfix
  `myhostname`, Nameserver). Daraus nimmt `DnsTemplates::defaults()` die Werte, wenn `dns.*` in der
  Konfiguration fehlt; private Adressen und Namen ohne Punkt werden verworfen.
- Mail auf eigenem Server (`/mail`): virtuelle Domains, Postfächer mit SHA512-CRYPT-Passwörtern,
  Aliase, DKIM-Schlüssel (2048 Bit, verschlüsselt in der Datenbank). Die Anwendung schickt den
  Gesamtzustand an den Root-Helfer `sernuvio-mail`, der ihn jedes Mal vollständig neu schreibt und
  jede Zeile vorher prüft. Einrichtung durch `install.sh` (Standard, abschaltbar mit `--without-mail`).
  Webmail ist bewusst nicht enthalten. Läuft schon ein fremder Mailserver öffentlich auf Port 25 oder hat
  Postfix eigene virtuelle Domains, wird Mail übersprungen. Dovecot 2.3 (Ubuntu 24.04) und 2.4 (Debian 13)
  haben verschiedene Schreibweisen; der Installer erkennt die Version und prüft mit `doveconf -n`.
  Ohne IPv6 bekommen Dovecot `listen = *` und Postfix `inet_protocols = ipv4`. OpenDKIM: Debian setzt den
  Socket in `/etc/default/opendkim`, der die Konfigurationsdatei überschreibt; beide werden gesetzt,
  Postfix kommt in die Gruppe opendkim, Milter `local:opendkim/opendkim.sock`. Port 587 nur mit TLS und
  Anmeldung, bis zum eigenen Zertifikat mit snakeoil. Geprüft in Ubuntu 24.04: Dovecot-Anmeldung über
  `sernuvio-users`, Postfachpfad, Sockets für Postfix. Dovecot 2.4 ist ungetestet.
- `install.sh` ohne Schalter richtet Serverschutz, DNS und Mail ein (`--without-hardening`,
  `--without-dns`, `--without-mail` schalten ab; `--with-*` bleibt für alte Aufrufe). DNS und Mail laufen
  vor dem Serverschutz, damit die Firewall ihre Ports schon sieht; 53/udp wird bei laufendem PowerDNS
  geöffnet, die Wings-Ports bei laufendem Wings auch ohne `--with-game-node`. Fehler in diesen Schritten
  brechen die Einrichtung nicht ab. Die Systemprüfung (`doctor.php`) zeigt »DNS-Server« und »Mail«.
  Ungetestet auf einem echten Server: Postfix, Dovecot und OpenDKIM laufen nur nach Konfiguration von
  Hand gegen die Vorlagen in `deploy/mail-dns.sh` (TLS-Zertifikate, Firewall-Ports 25/587/993).
- ModSecurity je Webseite: aus, protokollieren oder blockieren (`websites.waf_mode`, Migration 043, siehe
  „ModSecurity: drei Modi"). Unter nginx wirkte es bis zum 28.11.2026 nie (IncludeOptional, siehe dort).
- Fail2ban für FTP (vsftpd, Pure-FTPd), Mail (Postfix, Dovecot), die Anmeldung der Oberfläche, Roundcube und
  `recidive`. Jede Jail nur, wenn der Dienst da ist.
- Sicherheit der Oberfläche (Migration 049): erlaubte Netze für Administratoren, Zwei-Faktor-Pflicht,
  Sicherheitsmeldungen, automatische Sicherheitsupdates, SSH nur mit Schlüssel auf Wunsch.
- DNS-Vorlagen für Webseiten (`Core\DnsTemplates`): A, AAAA, MX, SPF, DKIM, DMARC und CAA. Sie werden beim
  Anlegen einer Zone angewendet und sind über den Button »Vorlagen anwenden« jederzeit nachholbar. Ein
  Eintrag wird nur ergänzt, wo er fehlt; Bestehendes bleibt. DKIM-Schlüssel stehen in Stücke von 200
  Zeichen geteilt (PowerDNS fügt sie zusammen). Die Werte kommen aus `dns.ipv4`, `dns.ipv6`, `dns.mail_host`
  in der Konfiguration. Bei fehlendem Wert entfällt der Eintrag.
- Die Mailübersicht prüft den DKIM-Status nach dem Laden über `GET /mail/dkim-status`. Der Abruf
  berücksichtigt dieselben Domainrechte wie die Übersicht und gibt die Sitzung vor der DNS-Abfrage frei.
  `MailManager` fragt den TXT-Eintrag des hinterlegten Selektors über den Systemresolver ab.
  Ein eindeutiger Eintrag mit passendem öffentlichem Schlüssel erhält eine grüne Bestätigung.
  Die Anzeige unterscheidet fehlende Einträge, abweichende oder mehrdeutige Einträge und Abfragefehler.
  Der Status bleibt in der kompakten Domainzeile sichtbar. Ein natives Klappelement öffnet die
  Einstellungen über die volle Kartenbreite. DNS-Name und TXT-Wert lassen sich darunter einzeln
  öffnen beziehungsweise über die gemeinsame Zwischenablage-Funktion kopieren.
- Kunden-Selbstbedienung für DNS und Mail (`Core\CustomerAccess`): Die Funktionen `dns` und `mail` stehen in
  `FeatureAccess::FEATURES`, also in den Plänen und auf dem Konto. Ein Kunde sieht und ändert nur Zonen und
  Mail-Domains, deren Name zu einer seiner Webseiten gehört (Domain oder Alias). Zonen sind über
  `dns_zones.owner_id` zugeordnet (0 = vom Administrator angelegt). Die Freischaltung allein reicht nicht.
  Die Routen sind nicht mehr `admin: true`, die Prüfung steht im Controller. Ungetestet auf einem echten Server.
  Migration 046: `dns_zones`, Spalten `mail_domains.spam_filter`, `mail_domains.forward_to`, `mail_accounts.vacation_text`.
- Wildcard-Zertifikate per DNS-01 (SSL-Reiter, Knopf »Wildcard-Zertifikat«, Route `/websites/{id}/ssl/wildcard`):
  Zertifikat für `domain` und `*.domain` plus weitere Hostnamen, die der Wildcard nicht abdeckt. Vorprüfung im
  `CertController`: PowerDNS eingerichtet, Zone der Domain liegt hier und gehört dem Konto (`CustomerAccess::ownsZone`),
  dasselbe für jeden weiteren Hostnamen, und die öffentlichen NS-Einträge zeigen auf einen der eigenen Nameserver
  (`CertManager::delegatedTo`, eigene Nameserver aus `/etc/sernuvio/dns.json` oder `dns.nameservers`; ohne bekannte
  Nameserver entfällt diese Prüfung). Der Helfer `sernuvio-cert` baut `certbot certonly --manual
  --preferred-challenges dns` und gibt sich selbst als Auth-/Cleanup-Hook an (`SERNUVIO_CERT_MODE=dns-auth|dns-cleanup`,
  vor der Auftragssperre ausgewertet, über sudo nicht setzbar). Der Hook ergänzt bzw. entfernt gezielt einzelne Werte
  unter `_acme-challenge.<domain>` (für domain und *.domain kommen zwei Werte unter demselben Namen), TTL 60, und
  leert danach den PowerDNS-Cache für diesen Namen. certbot speichert die Hooks, `certbot renew` erneuert also
  ohne Zutun. Statusdateien behalten `*.`-Namen; `CertManager::nameCovered()` wertet sie aus (eine Ebene: deckt
  www.domain, nicht domain selbst und nicht a.b.domain). Geprüft in Ubuntu 24.04 gegen PowerDNS 4.8 mit einem
  nachgebauten certbot (Hooks über die Shell): beide Werte gleichzeitig gesetzt, DNS-Antwort sofort aktuell,
  danach vollständig entfernt, ungültige Eingaben und fremde Domains abgewiesen. Gegen Let's Encrypt selbst
  ungetestet (braucht eine an den Server delegierte Domain); Port 53 muss öffentlich erreichbar sein.
- Versteckte Pfade (.git, .env, .svn …) sind in beiden vHost-Vorlagen gesperrt, mit Antwort 404 (28.11.2026).
  nginx: `if ($uri ~ "/\.(?!well-known/|sernuvio-errors/)") { return 404; }` in der Server-Phase. Die Location
  `~ /\.(?!well-known)` allein reichte nicht: nginx nimmt die erste passende Regex-Location, und PHP-Regel und
  Hotlink-Schutz standen davor (PHP in versteckten Ordnern lief, Bilder darin kamen heraus); in geschützten
  Verzeichnissen (`^~`) greift gar keine Regex-Location. Apache: `FilesMatch "^\."` prüft nur den Dateinamen,
  `/.git/config` kam deshalb auf nicht isolierten Webseiten heraus (die Ordnersperre galt nur für isolierte). Jetzt
  `<DirectoryMatch "/\.(?!well-known)[^/]+">` für alle und `RewriteRule "(^|/)\.(?!well-known/|sernuvio-errors/)"
  - [R=404,L]`, die vor der Rechteprüfung greift und so auch von `<LocationMatch … Require valid-user>` nicht
  ausgehebelt wird. `.well-known` bleibt erreichbar (Let's Encrypt, security.txt, Anmeldedienst). Beide Zeilen stehen in
  der Positivliste von `sernuvio-apply`; ein Test prüft Vorlage, Positivliste und das Muster. Geprüft mit echtem nginx und
  Apache in Ubuntu 24.04, alte gegen neue Vorlage. Bestehende Webseiten zeigen danach »veraltet« und übernehmen die
  Sperre beim nächsten Anwenden. Der Git-Deploy selbst legt kein .git ins Dokumentenverzeichnis (bare-Klon außerhalb,
  `checkout --work-tree`).
- Prüfung der gesamten Anwendung (27.11.2026): Syntax aller 324 PHP-Dateien und PHP-Helfer, bash -n und
  shellcheck aller Shell-Skripte, Tests; dazu eigene Prüfskripte (nur lesend): jede Route zeigt auf eine vorhandene
  Controller-Methode (232), jeder statische Zugriff `Klasse::methode()`/`KONSTANTE` existiert (3332), jeder feste
  Schlüssel `t('…')` hat Texte in allen Sprachen, alle Migrationen lassen sich einspielen und jede SQL-Anweisung aus
  `src/` lässt sich gegen das Schema vorbereiten (349), jedes Formular und jede Weiterleitung trifft eine Route.
  Behoben: Text für die Zertifikats-Aktion `wildcard` fehlte (Auftragsliste zeigte den Schlüssel; dazu ein Test, der
  alle `CertManager::ACTIONS` und `BackupManager::SCOPES` abdeckt); `OwnershipRepository::domainsOf` trennte weitere
  Hostnamen nur an Leerzeichen, nicht an Kommas wie `Hosting::parseAliases` (Kunden verloren den Zugriff auf DNS und
  Mail solcher Domains); Kunden sahen DNS und Mail in der Seitenleiste auch ohne eingerichteten Dienst;
  shellcheck SC1087 in install.sh. PHPStan ließ sich in der Prüfumgebung nicht laden.
- Postfach-Kontingent und Weiterleitung je Postfach (Migration 048: `quota_mb`, 0 = keine Grenze; `forward_to`,
  `forward_keep`). Kontingente setzt nur der Administrator (`MailController::updateMailbox`), Weiterleitungen auch
  Kunden. Der Helfer schreibt `sernuvio-users` immer mit allen sieben Feldern (`adresse:{SHA512-CRYPT}hash::::::extra`):
  die userdb ist jetzt `passwd-file` mit `default_fields` statt `static`, und sie findet Zeilen mit nur Benutzer und
  Passwort nicht (»User no longer exists«). Das Kontingent steht als `userdb_quota_rule=*:storage=<n>M`. Zähler `count`,
  `quota_grace` 10 %, Policy-Dienst `quota-status` auf 127.0.0.1:12340 in `smtpd_recipient_restrictions`: Postfix
  lehnt schon bei RCPT ab, wenn der Absender die Größe ankündigt; sonst lehnt LMTP mit 552 ab. Konfiguration in
  `89-sernuvio-quota.conf` (muss vor `91-…` stehen, sonst greift `mail_plugins` nicht im protocol-Block der Sieve-Datei).
  Nur Dovecot 2.3; mit 2.4 meldet der Installer, dass Postfächer ohne Grenze laufen. Weiterleitung: je Postfach eine
  Zeile in `sernuvio_virtual_aliases` (`adr adr, ziel` mit Kopie, `adr ziel` ohne), zusammengeführt mit dem
  Selbst-Alias des Catch-All. Verbrauch: Helfer-Aktion `usage` (`doveadm -f tab quota get -A`), `MailManager::parseQuota`,
  Balken auf der Mail-Seite. Geprüft in Ubuntu 24.04: 2,7-MB-Mail an 1-MB-Postfach per LMTP mit 552 abgelehnt, bei
  angekündigter Größe schon bei RCPT, Postfach ohne Grenze nimmt sie an; Kette mit Kopie und Weiterleitung ohne Kopie.
  Achtung beim Testen mit swaks: `--attach datei` hängt den Namen an, den Inhalt nur `--attach @datei`.
  Achtung beim Bearbeiten mit Python: `read_text()` wandelt `\r` in `\n` um. Escape-Folgen in PHP-Quelltext deshalb
  nie als echte Steuerzeichen schreiben (so ist es bei `vacationText` einmal passiert und wurde korrigiert).
- E-Mail in den Sicherungen: dritter Umfang `mail` (`BackupManager::SCOPES`, also auch in geplanten
  Sicherungen). Gehört zur Webseite, wenn der Name einer Mail-Domain ihre Domain oder ein weiterer Hostname ist
  (`MailBackup::domainsFor`); ohne passende Mail-Domain fällt der Teil still weg und steht nicht im Inhalt.
  Im Archiv unter `mail/`: `config.json` (Domains mit Einstellungen und verschlüsseltem DKIM-Schlüssel, Konten mit
  Hash und Abwesenheitsnotiz, Aliase; nur für dieses Panel brauchbar) und `postfaecher.tar.gz`. Die Postfächer
  liefert `sernuvio-mail` (`{"action":"export"}`, tar nach stdout), denn `/var/vmail` gehört vmail. Einspielen
  (`{"action":"import","archive":…}`): das Archiv muss dem Benutzer gehören, der über sudo aufruft (`SUDO_UID`,
  von sudo gesetzt); entpackt wird in einen root-eigenen Ordner unter `/var/vmail`, Symlinks, harte Links und
  Sonderdateien brechen ab (auch im Bestand), dann `cp -a` über den Bestand, `chown -R vmail`, `doveadm
  force-resync`. Vorher legt `MailBackup::restoreConfig` fehlende Domains, Konten und Aliase an; Vorhandenes bleibt
  (geänderte Passwörter werden nicht zurückgedreht). Nicht für Spiegel und Website-Kopien. Geprüft in Ubuntu 24.04:
  Export, gelöschte Mail zurück, Eigentümer vmail, Dovecot zählt richtig; abgewiesen: root-eigenes Archiv, Symlink
  auf /etc/shadow im Archiv, `..` im Pfad, Symlink als Archivpfad, Domain mit Pfadteil.
- Webmail: Roundcube unter `/webmail/` auf der Adresse der Oberfläche (Standard in `install.sh`, abschaltbar mit
  `--without-webmail`). Version und SHA-256 stehen fest in `deploy/mail-dns.sh` (`RC_VERSION`, `RC_SHA256`, Quelle
  roundcube.net/download); für ein Update beide ändern und `install.sh` laufen lassen (neuer Ordner unter
  `/opt/sernuvio-webmail/releases/`, `current` wird umgehängt, `bin/updatedb.sh` passt die Datenbank an). Nicht das
  Debian-Paket: es zieht Apache nach. Programm root-eigen, Konfiguration `/etc/sernuvio/webmail/config.inc.php`
  (einmal geschrieben, `des_key` bleibt), Daten in `/var/lib/sernuvio-webmail` (SQLite, temp, Protokolle). Eigener
  PHP-FPM-Pool `sernuvio-webmail` mit eigenem Benutzer und `open_basedir`. Roundcube ab 1.7 verlangt `public_html`
  als Wurzel (sonst nur die Meldung »configure your HTTP server to point to /public_html«): nginx `alias` darauf,
  nur `index.php` und `static.php` (PATH_INFO) laufen als PHP, `installer.php` und der Installer-Ordner sind
  gesperrt bzw. gelöscht. Eingebunden über `/etc/nginx/snippets/sernuvio-webmail.conf` bzw.
  `/etc/sernuvio/webmail/apache.conf` und eine Zeile im vHost der Oberfläche (Marke `sernuvio-webmail`, Sicherung
  `.vor-webmail`, bei Fehler zurück). IMAP `localhost:143`, Versand `tls://localhost:587` mit Anmeldung.
  Geprüft in Ubuntu 24.04 mit nginx, PHP-FPM 8.3, Dovecot 2.3 und Postfix: Login-Seite, Anmeldung, Nachrichtenliste,
  falsches Passwort (401, protokolliert), Versand über 587 mit STARTTLS, alle Sperren, zweiter Lauf. Apache-Einbindung
  ungetestet.
- Mail-Extras (Migration 047: `mail_domains.catch_all`, `mail_accounts.vacation_subject`), alles über den
  Gesamtzustand an `sernuvio-mail`, der jedes Feld selbst noch einmal prüft:
  - Spamfilter je Domain: Rspamd als zweiter Milter (`inet:127.0.0.1:11332`, nach OpenDKIM), ablehnen ab 15,
    markieren ab 6 Punkten, Greylisting ab 4 mit Redis (siehe „Mail: echtes Zertifikat, Redis, CAA"). Domains mit abgeschaltetem Filter schreibt der Helfer
    nach `/etc/rspamd/local.d/settings.conf` (`want_spam`). Markierte Mail (`X-Spam: Yes`) legt das globale
    Sieve-Skript `/etc/dovecot/sieve/sernuvio-spam.sieve` (sieve_before, mit `sievec` übersetzt) in `Junk`.
    Achtung beim Testen: GTUBE greift in Rspamd vor `want_spam`, taugt also nicht, um die Ausnahme zu prüfen;
    das Muster `YJS…` (markieren) kennt Rspamd 3.8 nicht.
  - Catch-All: `@domain ziel` in `sernuvio_virtual_aliases` plus Selbst-Aliase für jedes Postfach, sonst
    verschluckt der Catch-All die echten Postfächer. In derselben Domain muss das Ziel ein Postfach sein (sonst
    Schleife); wird das Postfach gelöscht, fällt der Catch-All weg (`MailRepository::deleteAccount`).
  - Weiterleitung ganzer Domains: Domain wandert nach `sernuvio_virtual_alias_domains` (neue Map,
    `virtual_alias_domains`) und bekommt `@domain @ziel`. Einzelne Aliase gewinnen weiter, Postfächer der
    Domain bekommen nichts mehr. Direkte Rückweiterleitung wird abgelehnt.
  - Abwesenheitsnotiz: Sieve `vacation :days 3`, Skript unter `/var/vmail/sieve/<domain>/<postfach>/scripts/`,
    aktiv über `active.sieve`. Nicht im Postfachverzeichnis: das ist zugleich Maildir, dort hielte Dovecot
    `.dovecot.sieve` für einen Mailordner (im Test so passiert: »Not a directory«, Zustellung hing). Sieve
    antwortet nur, wenn die eigene Adresse in To/Cc steht, also nicht auf Mail über Catch-All oder Listen.
  Geprüft in Ubuntu 24.04 (Postfix 3.8, Dovecot 2.3, Rspamd 3.8) mit echter SMTP-Zustellung: Catch-All, Alias vor
  Domain-Weiterleitung, Selbst-Aliase, harter Spam abgelehnt, markierter Spam in Junk, Ausnahme je Domain,
  Abwesenheitsantwort mit leerem Absender erzeugt. Dovecot 2.4 (Debian 13) ungetestet; die Sieve-Konfiguration
  liegt deshalb in einer eigenen Datei (`91-sernuvio-sieve.conf`), die der Installer bei Fehlern wieder entfernt.

**Offen:**
- Mail: Lernen über Junk-Ordner (IMAPSieve; Bayes lernt bisher nur automatisch), MTA-STS und TLS-RPT,
  DMARC nach einer Beobachtungszeit auf `quarantine` (bisher bewusst `p=none`), Webmail auch unter
  webmail.<domain> (bisher nur /webmail/ auf der Adresse der Oberfläche), Roundcube-Updates aus der Oberfläche
- Aufräumen: die leere Datei `src/Core/CustomerAccess.php.tmp` entfernen (Löschen war nicht erlaubt) und
  `lang/en 2.php` prüfen (Dublette)
- Ein eigener Systembenutzer je Webseite statt eines gemeinsamen Webserver-Benutzers.
  Erst damit sind echte Quoten des Dateisystems möglich (`setquota`) statt der Prüfung
  in der Anwendung.
- Bei überschrittenem Traffic drosseln (Bandbreite begrenzen)
- Verwaltung von Python-Anwendungen
- Dateimanager mit Schreibrechten bei getrennten Systembenutzern je Webseite
- Git: Submodule, flache Klone, mehrere Repositories je Webseite
- Vorschaubilder: Aufnahme hinter einem Passwortschutz
- Protokolle: Protokolle von PHP-FPM je Webseite
- PostgreSQL neben MySQL
- Eigene Zertifikate hochladen statt nur Let's Encrypt
- Zertifikate widerrufen und löschen
- Zertifikate selbst beantragen und erneuern (bisher wird nur geprüft, ob die Datei da ist)

- Erweiterungen und PHP-Versionen wieder entfernen (bisher nur installieren)
- Die Paketquellen selbst einrichten (ondrej-PPA beziehungsweise Remi)
- Der Domainname
  lässt sich noch nicht ändern, weil daran der vHost, die Zertifikate und das Dokumentenverzeichnis hängen.
- Paketierung als herunterladbares Release
- Einrichtung: Deinstallation, unbeaufsichtigte Einrichtung aus einer Antwortdatei
- Serverschutz, Rest: Virenscanner (bewusst zurückgestellt: Ressourcenbedarf). ModSecurity und
  Fail2ban sind in der Prüfumgebung getestet, nicht auf einem echten Server; ebenso die Firewall-Regeln.
  Weiter offen: neue Webseiten standardmäßig isolieren (berührt Anlage, CMS-Installation und entfernte
  Knoten), verschlüsselte Sicherungen, DNSSEC mit Anzeige der DS-Einträge, Sicherheits-Header je Webseite.
