# AGENTS.md

Zentrale Projektbeschreibung für KI-Agenten und Entwickler. Vor jedem Projekt-Scan zuerst hier lesen.

## Projekt

Sernuvio ist eine herunterladbare, selbst gehostete Webapp zur Hosting-Verwaltung. Sie verwaltet:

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

Leitlinie der Oberfläche: flache Navigation (wenige Bereiche statt verschachtelter Menüs), und auf der Website-Detailseite sind die Funktionen in drei Gruppen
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
install.sh                Einrichtung des Servers, wiederholbar (--web: im Browser)
rollout.sh                Vollständiges Updatepaket bauen und über SSH verteilen
bin/                      CLI: migrate.php, create-user.php, set-role.php, doctor.php,
                          check-translations.php, git-worker.php, scheduler.php,
                          screenshot.php, backup.php, monitor.php, import-websites.php,
                          share-files.php, cms-install.php, website-sync.php,
                          website-mirror.php, website-sqlite.php, sync-status.php,
                          settings.php (Betriebseinstellungen), license.php (Lizenz), cluster.php, cluster-setup.php, cluster-login.php, cluster-hosting.php,
                          cluster-node.php (für sernuvio-cluster),
                          package-worker.php (composer|python|nodejs|wordpress|malware|phpapp),
                          plesk-import.php, vulndb.php (Schwachstellen-Feed holen),
                          server-restore.php (letzter Schritt der Wiederherstellung, vom Helfer aufgerufen),
                          sernuvio-mcp.php (MCP-Server, läuft beim Nutzer)
config/app.php            Konfiguration (Secret, DB, Abschnitt "hosting")
config/routes.php         Alle HTTP-Routen, mit Flags für Anmeldung und Adminrechte
database/migrations/      Nummerierte SQL-Dateien, werden der Reihe nach angewendet
lang/                     Übersetzungen: de.php, en.php, es.php, fr.php
public/                   Webroot: index.php, .htaccess, assets/ (app.css, app.js, vendor/)
deploy/                   Helfer sernuvio-apply, sernuvio-php, sernuvio-cert,
                          sernuvio-update, sernuvio-panel-cert (Zertifikat der Oberfläche,
                          täglich über /etc/cron.daily), sernuvio-ssh (SSH absichern), sernuvio-vpn (Admin-Geräte im VPN), sernuvio-cluster (Server aufnehmen),
                          sernuvio-discover und sernuvio-sync, dazu sernuvio-cert-hook,
                          apply.conf.example, php.conf.example, cert.conf.example,
                          discover.conf.example, sernuvio.sudoers, sernuvio.logrotate,
                          phpmyadmin.conf.php, cluster.example.json, cluster.md
                          (Betriebsanleitung des Verbunds) und die systemd-Einheiten
                          sernuvio-sync-bridge.socket, sernuvio-sync-bridge@.service,
                          sernuvio-sync-catalog.service samt .timer; sernuvio-node und
                          node.ini.example (Node.js-Anwendungen), sernuvio-firewall,
                          sernuvio-vm (virtuelle Maschinen mit Incus), sernuvio-steam (Spieleserver mit SteamCMD), sernuvio-serverbackup (ganzer Server),
                          sernuvio-ftp (ProFTPD), sernuvio-mail-policy (Sendelimit), sernuvio-mail-fetch (alte Mails holen), sernuvio-mail-list (Mailinglisten),
                          sernuvio_radicale.py (Anmeldung am Kalender), dns-secondary.sh (zweiter Nameserver, läuft für sich), calendar.sh, postgres.sh, disk-quota.sh, sernuvio-sitetool und sitetool.ini.example (WordPress,
                          Schadcode-Suche), sernuvio-phpapp und phpapp.ini.example
                          (Laravel), sernuvio-docker und docker.ini.example (Container)
docs/api.md               REST-API und MCP-Server, für Nutzer
docs/plugins.md           Plugins benutzen und schreiben
docs/whmcs.md             WHMCS-Modul (resources/whmcs/sernuvio)
                          (iOS-App: eigenes Repository Sernuvio-App-IOS, siehe „Anmeldung der iOS-App“)
resources/icons.php       Symbolsammlung (Inline-SVG)
resources/vhost/          Vorlagen der Webserver-Konfiguration: nginx.php, apache.php
resources/php/            Paketprofile: debian.php, rhel.php
src/Core/                 App, Router, View, Database, Migrator, Auth, Role, Csrf, Crypto,
                          Security, SecondFactor, Flash, Input, Icons, Response, Repository, Translator,
                          Hosting, VhostManager, PhpManager, MysqlManager, FileManager, SiteFiles,
                          DnsActions, MailActions,
                          CertManager, CertActions, GitManager, CronManager, CronExpression,
                          ScreenshotManager, LogManager, LoginGuard, BackupManager,
                          SystemMetrics, MonitorManager, QuotaManager, Chart,
                          ProtectionManager, PhpSettings, SystemCheck, WebsiteDiscovery,
                          DiscoveryManager, PhpMyAdmin, helpers.php
                          CMS: CmsCatalog, CmsInstaller, CmsFastCgi
                          Verbund: ClusterServers, ClusterSetup, ClusterSetupPreflight,
                          ClusterPlan, ClusterRuntime, ClusterLogin, HaproxyConfig,
                          ServerOverview, NodeError, ClusterJoin (Server aufnehmen)
                          Synchronisierung: WebsiteSync, WebsiteMirrorManager,
                          MirrorSnapshot, WebsiteSqlite, SyncStatus
                          Anmeldedienst je Webseite: WebsiteLogin
                          Hosting-Knoten: ClusterHosting, HostedSite, HostedFiles,
                          HostedDatabases, HostedCertificates, HostedBackups, HostedCron,
                          HostedLogs, HostedProtection, HostedRouting, HostedGit
                          Übersicht aller Server: ClusterOverview · Web-Einrichtung: WebSetup, SetupServer
                          Hinweise: Alerts, PushSender (Push an die App) · LogSearch
                          Startseite: ResourceFlow, Sankey
                          Git: GitManager, GitActions, GitWebhook
                          Oberfläche: WebsiteNav (Bereiche der Webseite in der Hauptleiste)
                          Pakete: PhpReleases, UpdateManager
                          API: ApiTokens · Umzug: PleskImport, PleskMigration
                          Node.js: NodeApps (auf PackageJobs)
                          DNS-Diagnose: DnsLookup, DnsDiagnosis · Sperre: BotBlocker,
                          FirewallManager · robots.txt: RobotsTxt · Wartungsmodus: MaintenanceMode
                          WordPress: WordPress (auf PackageJobs) · Schadcode: MalwareScan
                          Prüfung: SecurityAudit · Unterdomains: Subdomains
                          App-Brücke: AppBridge, AppScreens, AppDataScreens, AppWebsiteScreens, AppToolScreens,
                          AppServerScreens, AppPanelScreens, AppAccountScreens
                          Ganzer Server: ServerBackup · FTP und SFTP: FtpAccounts · eigene Zertifikate: CustomCertificate
                          · Aufruf eines root-Helfers mit JSON: RootHelper
                          Kunden über die API: Customers · Grenzen je Webseite: SiteLimits · DNS: DnsSecondary, Dnssec
                          · PostgreSQL: Postgres · Mailinglisten: MailLists · Einrichtung, Kalender: MailSetup
src/Controllers/          Auth, Account, Dashboard, Website, Credential, Database, File, Cert,
                          Git, Cron, Screenshot, Log, Backup, Monitor, Quota,
                          Protection, PhpSetting, Discovery, User, Settings, Language,
                          WebsiteSync, ClusterLogin, ClusterSetup, ClusterJoin, OpenId, WebsiteLogin,
                          Update, HostingNode, HostedWebsite, HostedCert, HostedBackup,
                          HostedCron, HostedLog, HostedRules, HostedGit, GitWebhook,
                          Api (+ ApiError), PleskImport, NodeApp, DnsDiagnosis, Blocking, Firewall, Robots,
                          Maintenance, ServerBackup, Ftp
src/Repositories/         User, Website, Credential, Access, Database, Git, Cron, Backup,
                          Metric, Usage, Protection, PhpSetting, WebsiteServer,
                          WebsiteSync, WebsiteMirror, WebsiteLogin, ApiToken, NodeApp,
                          Blocking, Firewall, Robots, Maintenance
templates/                layout.php, layout-plain.php, partials/, auth/, websites/,
                          credentials/, users/, databases/, files/, ssl/, git/, cron/, logs/,
                          backups/, monitor/, quotas/, protected/, php/, account/,
                          settings/, login-server/, import/ (Plesk), nodejs/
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
storage/plesk-import/     Verbindung, Bestand, Aufträge und Arbeitsordner des Plesk-Umzugs (0700)
storage/nodejs-jobs/      npm-Aufträge der Node.js-Anwendungen samt Protokoll
storage/moves/            Umzüge zwischen eigenen Servern: Stand je Webseite, Pakete (0700)
```

## Gemeinsame Bausteine

**Oberflächentests** (`tests/ui`, Playwright, `docs/ui-tests.md`, läuft bei jedem Push): das echte Panel auf der Bühne der Demo (`resources/demo/stage/world.php`), im Browser. Nach jeder Änderung an Vorlagen, Controllern, `app.css` oder
`app.js` laufen lassen. Node braucht nur dieser Test, das Panel weiterhin nicht. `formulare` schickt jedes Formular ab; neue Formulare, die die eigene Sitzung beenden, gehören dort in `NICHT`.

- Schrift in Signalfarben kommt aus `--sv-danger`, `--sv-success`, `--sv-warning`, `--sv-info`, Grau aus `--bs-secondary-color`. Nie Bootstraps Flächenfarben für Schrift.
- Weiterleitungen auf `/websites/4#sv-cron` öffnen den Bereich über `app.js`. Das Ziel muss in den Vorlagen als `id` stehen.

**Öffentliche Demo:** `php bin/demo.php build NEUES_VERZEICHNIS` startet das **echte Panel** einmal in einem Wegwerfordner (`resources/demo/stage/`, erfundene Datenbank,
ohne Netz und Programme), folgt allen Links und speichert die Seiten als fertiges HTML: Administrator, Kunde und Anmeldung in vier Sprachen. Siehe `docs/demo.md`.

- **Nie** die produktive Anwendung unter einer öffentlichen Demo-Domain anmelden. Ausgeliefert wird nur `DemoPanel.php`, das Dateien zu Prüfsummen ausgibt: kein Autoloader, keine
  Datenbank, keine Sitzung, kein Cookie, nur GET und HEAD.
- Neue Seiten kommen von selbst mit. Ein PHP-Fehler auf irgendeiner Seite bricht den Bau ab; er findet so auch echte Fehler des Panels (erster Fund: ein Knopf auf der Benutzerseite, der nie erschien).
- Neue Abfragen an Server oder Programme brauchen eine erfundene Antwort (`answers.php`, `patches.php`), neue Abrufe aus dem Browser einen Eintrag in `DemoBuild::ANSWERS` oder `demo.js`.
- Nur erfundene Namen und reservierte Domains und Adressen; `php tests/demo.php` prüft das auf jeder Seite, dazu jeden Link.
- Steckt nur im Quellarchiv, nicht in den Paketen für Panels. Auf demo.sernuvio.de baut `bin/demo-update.py` (Repository der Webseite) sie nach jedem Release selbst.

Stellen, an denen dasselbe Verfahren mehrfach gebraucht wird. Wer eine
fünfte Stelle baut, die eines davon braucht, nimmt den Baustein — und nicht
eine Kopie, denn eine Kopie bekommt die nächste Korrektur nicht mit. Genau
das war hier passiert: Composer und Python waren zweimal dasselbe in anderer
Sprache, und eine Korrektur am einen ging am anderen vorbei.

**`src/Core/SafeFiles.php`** — jeder Dateizugriff des Panels in einem Ordner, in dem auch die Webseite schreiben darf. Deren Code kann
Ordner und Dateien jederzeit gegen Verknüpfungen tauschen, auch zwischen Prüfung und Zugriff; `realpath()` vorher zu fragen genügt deshalb nicht.
`root()` prüft den Ausgangsordner (nie das Panel, nie `/etc/sernuvio`), `enter()` betritt Ordner für Ordner und prüft, wo man wirklich steht,
gearbeitet wird mit `./name`; `open()`/`openPath()` vergleichen die geöffnete Datei mit dem Eintrag, `put()` schreibt daneben und benennt um.
**Im Dokumentenverzeichnis, in `errors/` und `auth/` nie `fopen`, `file_put_contents`, `chmod` oder `unlink` mit ganzem Pfad.**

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

**`src/Core/GitActions.php`** — was die Knöpfe im Git-Reiter tun (verbinden, Schlüssel, prüfen,
einreihen, Webhook-Geheimnis, Composer-Schalter, trennen), ohne Oberfläche. Rückgabe ist eine
Liste von Meldungen `[Art, Text]`; `GitActions::flash()` setzt sie lokal als Flash, `HostedGit`
schickt sie vom Knoten zurück. `GitController` ist seitdem nur noch Formular lesen → Aktion →
Meldungen → zurück. Ebenso `GitWebhook::handle()` für die Auswertung eines Webhook-Aufrufs.

**`src/Core/CertActions.php`** — „Zertifikat anfordern“ (Erreichbarkeit prüfen, bei Bedarf
VhostTakeover, Auftrag an certbot) und „HTTPS einschalten“ (vHost schreiben, anwenden, bei Fehler
die vorige Datei zurücklegen). Rückgabe Meldungen `[Art, Text]` wie bei GitActions;
`CertActions::flash()` macht Flash-Meldungen daraus. Benutzt von `CertController` und der REST-API.

**`src/Core/SiteFiles.php`** — Dateien einer Webseite, egal ob im Dokumentenverzeichnis, bereitgestellt oder
auf einem Knoten; `change()` prüft die Quote (nur Zuwachs) und mit `hash`, ob die Datei seit dem Öffnen
geändert wurde. Benutzt von beiden Dateimanagern und der REST-API.
**`src/Core/DnsActions.php`** (Eintrag ergänzen/löschen) und **`src/Core/MailActions.php`** (Postfach, Alias,
Abwesenheit samt Rechten und Kontingent): Oberfläche und REST-API. Fehler als `RuntimeException` mit
übersetzter Meldung. „Gespeichert, aber nicht übernommen“ ist auch eine; danach neu laden.

**`src/Core/SecondFactor.php`** — Prüfung des zweiten Faktors (TOTP, jeder Zeitschritt nur einmal,
oder Wiederherstellungscode). Benutzt von der Anmeldung im Browser und von `POST /api/v1/auth/login`.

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
php bin/create-user.php <email> <name> <passwort|-> [admin|user]   # zuletzt ein Benutzername; ohne Angabe: admin; - liest das Passwort von stdin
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
sudo sernuvio-ssh --keys-only|--close|--open|--confirm|--undo|--status   # SSH absichern (auf dem Server)
bash tests/ssh.sh                                    # Helfer für SSH prüfen (ändert nichts)
bash tests/vpn.sh                                    # Helfer für das Admin-VPN prüfen (ändert nichts)
bash tests/cluster.sh                                # Aufnahme neuer Server prüfen (ändert nichts)
sudo sernuvio-cluster --join=CODE|--repair[=ADRESSE]|--leave|--status   # Verbund (auf dem jeweiligen Server)
bash tests/php-versions.sh                           # Helfer für PHP-Versionen prüfen (ändert nichts)
sudo -u sernuvio php bin/php-source.php              # Paketquelle mit mehreren PHP-Versionen einrichten
cd tests/ui && npx playwright test                   # Oberfläche im Browser, siehe docs/ui-tests.md
php tests/security.php                               # Verknüpfungen, Rechte, Zahlungen, gegen eine Kopie mit eigener Datenbank (ändert nichts)
bash tests/update.sh                                 # Helfer für Paketupdates prüfen (ändert nichts)
bash tests/protect.sh                                # Helfer für Fail2ban und Updates prüfen (ändert nichts)
php bin/settings.php [--set k=v|--reset k|--reset-all]   # Betriebseinstellungen, auch auf Knoten
php tests/firewall-ports.php                         # Port-Übersicht des Firewall-Helfers prüfen
sudo php bin/plugin.php install|remove|off|on …; php bin/plugin.php list|check|new|run   # Plugins, siehe docs/plugins.md
bash tests/fpm-sandbox.sh                            # Freigabe des PHP-Dienstes prüfen (ändert nichts)
bash tests/serverbackup.sh                           # Sicherung des Servers prüfen (ändert nichts)
php bin/monitor.php --flow                           # Platz je Bereich messen, für das Flussbild der Übersicht
sudo sernuvio-serverbackup --run                     # jetzt sichern (auf dem Server)
sudo sernuvio-serverbackup --restore=DATEI [--snapshot=ID]   # auf einem neuen Server zurückspielen
python3 tests/mail_fetch.py; python3 tests/mail_list.py   # Übernahme alter Mails und Mailinglisten, nachgebaut (ändert nichts)
bash tests/ftp.sh                                    # Helfer für FTP und SFTP prüfen (ändert nichts)
sudo sernuvio-ftp --setup                            # ProFTPD einrichten (auf dem Server)
bash tests/steam.sh                                  # Helfer für Steam-Spieleserver prüfen (ändert nichts)
sudo sernuvio-steam --setup                          # SteamCMD einrichten (auf dem Server)
bash tests/vm.sh                                     # Helfer für virtuelle Maschinen prüfen (ändert nichts)
sudo sernuvio-vm --setup [--size=GB]|--net           # virtuelle Maschinen einrichten, Netzregeln neu setzen (auf dem Server)
sudo sernuvio-vm --iso=/pfad/zur.iso                 # ISO von Windows Server aufnehmen (auf dem Server)
bash tests/docker.sh [--real [app …]]                # Docker-Helfer prüfen; --real startet die Apps wirklich
sudo sernuvio-docker --setup|--list|--allow IMAGE|--deny IMAGE   # Docker einrichten, Images freigeben (auf dem Server)
php bin/doctor.php [--quiet|--json]                        # ist der Server eingerichtet?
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
sudo ./install.sh --web [--web-port=8444] [--web-minutes=60]  # im Browser einrichten, später prüfen und reparieren
sudo ./install.sh [--yes] [--no-packages]           # Server einrichten (wiederholbar)
bash tests/web-setup.sh                              # Web-Einrichtung mit nachgebautem install.sh (ändert nichts)
bash tests/install.sh                                # Dienste, Platzprüfung und Abbruchmeldung von install.sh (ändert nichts)
php bin/website-move.php --site=<id>                 # Umzug zwischen eigenen Servern (startet die Oberfläche)
sudo SERNUVIO_REAL_TEST=wegwerfserver bash tests/real.sh erster|zweiter <ordner>   # alles mit echten Programmen, NUR auf Wegwerfservern
php bin/games-connect.php --check|<https-Adresse>    # Spieleserver-Panel verbinden (Schlüssel über stdin, von install.sh)
sudo ./install.sh --lang=de                          # Ausgaben auf Deutsch (Vorgabe: Englisch)
sudo ./install.sh --panel-user=sernuvio             # eigener Benutzer samt FPM-Pool für die Oberfläche
sudo ./install.sh --keep-web-user                   # alter Aufbau: Oberfläche als Webserver-Benutzer
sudo ./install.sh --move-to=/opt/sernuvio           # Projekt dorthin verschieben und von dort weiterlaufen
php -S localhost:8000 -t public                     # Entwicklungsserver
php -l <datei>                                      # Syntaxcheck
```

## Einrichtung

**Zwei Sprachen:** Alle Ausgaben im Terminal gibt es auf Englisch (Vorgabe) und Deutsch, gewählt mit `--lang=de` oder `SERNUVIO_LANG`. Die Wahl steht in `/etc/sernuvio/language`; Helfer, Updates und
`bin/` lesen sie dort. Jede Meldung steht zweimal da, erst englisch: `ok "Done." "Fertig."`, sonst `txt` (`deploy/lang.sh`, in eigenständigen Helfern eine kleine Kopie), in `bin/` `Translator::cli()`.
`tests/install.sh` lehnt Meldungen ab, die mit Deutsch beginnen. Die Einrichtung im Browser gibt ihre Sprache mit.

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

**Platz und Abbrüche:** Vor den Paketen verlangt `install.sh` 2000 MB frei unter `/var/lib` und nennt nicht zugeteilten
LVM-Platz. Endet es über `set -e`, meldet ein ERR-Trap Datei und Zeile. **Falle:** `systemctl list-unit-files` endet ohne
Treffer mit 1; mit `pipefail` braucht so eine Zuweisung `|| true`.

**Doppeltes nginx:** Debian und Ubuntu tauschen nginx bei jeder Paketinstallation im laufenden Betrieb aus, und manchmal bleibt der alte Hauptprozess übrig. Er antwortet weiter mit seinem alten Stand („Welcome to nginx“
statt der neuen Webseite). `deploy/nginx-single.sh` (`nginx_einer`, von `install.sh` und jedem Update) räumt das auf. **Nicht abgedeckt:** ein nginx-Update durch unattended-upgrades dazwischen.

**`befehl | grep -q` mit pipefail** heißt „nicht gefunden“, wenn der Befehl beim Abbruch noch schreibt oder selbst mit 1 endet (`apt-cache policy`, `quotaon -p`). Erst in eine Variable lesen.

**sudo-rs** (Ubuntu ab 25.10) lehnt eine sudoers-Datei mit unbekannter Einstellung ganz ab. `requiretty` in unserer Regel hieß dort: kein
einziger Helfer lief, gemeldet am 26.12.2026 beim Anlegen einer Webseite. `sudo_regel_bauen` (`deploy/sudo-rule.sh`) lässt die Zeile weg, wenn `visudo` sie nicht
annimmt. Neue `Defaults` nur, wenn beide sie kennen. Gegen sudo-rs nur am Quelltext (0.2.13) geprüft.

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

## Einrichtung im Browser

`sudo ./install.sh --web` zeigt im Terminal eine Adresse und einen Code. Im Browser klickt man sich durch Server, Konto,
Adresse, Dienste, Spieleserver und Übersicht; Datenbank, DNS, Mail, Webmail, Statistik, Schutz und Pterodactyl sind
angewählt und lassen sich abwählen oder überspringen. **Eingerichtet wird weiterhin nur von `install.sh`:** Die Seite
baut dessen Aufruf. Eine neue Frage heißt also: Schalter in `install.sh`, Feld in `WebSetup::apply()`/`flags()`, Vorlage
in `templates/setup/`, Texte `setup.*`. Ein Test prüft, dass `install.sh` jeden Schalter kennt.

- `Core\WebSetup` (Regeln, rein, getestet), `Core\SetupServer` (kleiner HTTPS-Server, läuft als root), `bin/web-setup.php`,
  `deploy/web-setup.sh` (Zertifikat, Code, Firewall, Aufräumen), `public/assets/setup.js`.
- **Ohne Datenbank und ohne Sitzung:** `App::boot()` statt `App::init()`. Eine von root geöffnete SQLite-Datei ließe
  `-wal`/`-shm` zurück, die die Oberfläche nicht mehr schreiben kann.
- **Schutz:** nur TLS, 80-Bit-Code (reist hinter der Raute, steht also in keinem Protokoll), eigenes Formularmerkmal,
  ausgeliefert werden nur CSS und JS aus `public/assets`. Stand und Protokoll liegen in `/run/sernuvio-setup.*` (0700) und
  werden am Ende gelöscht. Passwörter gehen über die Umgebung an `install.sh`, das sie sofort entfernt, nie über Argumente.
- **Auf einem eingerichteten Server** (`/etc/sernuvio/installed`) kommt zuerst die Systemprüfung (`bin/doctor.php --json`, im
  Hintergrund, `templates/setup/health.php`). **„Reparieren“ (`/repair`) startet sofort ohne eine Frage**, „Ergänzen oder ändern“ öffnet nur die Übersicht. Vorgewählt ist, was schon
  läuft (`SetupServer::current()`), nicht alles. Webserver und Adresse der Oberfläche bleiben fest (`WebSetup::panelAddress()`);
  steht dort ein selbst geschriebener vHost, geht `--no-panel` mit. Neue Dienste auch in `current()` eintragen.
- **Der Link gilt begrenzt** (`--web-minutes`, Vorgabe 60): ab Start, letztem Klick eines Angemeldeten oder Ende der
  Installation. Aufrufe ohne Code verlängern nichts. Das Protokoll liegt danach in `/var/log/sernuvio-setup.log` (0600).
- Der Port ist nur währenddessen offen. `hd_firewall` lässt ihn bei den dauerhaften Freigaben aus (`SERNUVIO_SETUP_PORT`).
- Die Einrichtung läuft in eigener Sitzung (`setsid`) weiter, wenn Browser oder Terminal geschlossen werden. **Falle:** Der
  Server hat `umask 077`; vor dem Start von `install.sh` wird sie auf 022 gesetzt, sonst wären alle Dateien unlesbar.
- **Datenbankserver** (`deploy/database-local.sh`, auch für Spieleserver und Statistik): Vorhanden ist er erst mit Dienst. **Falle:** `mariadbd`
  steckt in `mariadb-server-core` und bleibt liegen, wenn `mariadb-server` scheitert (volle Platte). Fehlt der Zugang, wählt „Reparieren“ ihn wieder
  vor, außer er wurde abgewählt (`Datenbank: ohne` in der Installationsmarke). Ein fremdes Konto `sernuvio` wird nie geändert, Zugänge zu anderen Servern nie ersetzt.
- `--mysql-local` legt das Konto `sernuvio` über den lokalen root-Zugang an. `--server-name` setzt den Hostnamen (Postfix).
- **„Prüfen“ im Schritt Spieleserver** (`WebSetup::gameChecks()`, rein und getestet; `POST /step` mit `check=1`): A- und AAAA-Einträge beider Namen, belegte Ports,
  Speicher, Container, Architektur, GitHub und Let's Encrypt erreichbar. Ohne JavaScript nutzbar. Ob Ports von außen offen sind, lässt sich so nicht prüfen; das sagt die Seite.
- `--game-connect` (`deploy/game-connect.sh`, `deploy/pterodactyl-connect.php`, `bin/games-connect.php`) legt im
  Pterodactyl-Panel Standort, zwei API-Schlüssel und mit `--with-game-node` den Knoten samt Ports 25565–25665 an und
  schreibt die Wings-Konfiguration mit `allowed_origins`. Scheitern die Spieleserver, läuft der Rest der Einrichtung weiter.
- Geprüft: Ablauf mit nachgebautem `install.sh` (`tests/web-setup.sh`) und im Browser. **Nicht geprüft:** ein echter Lauf auf
  einem frischen Debian/Ubuntu, das Verbinden mit einem echten Pterodactyl (nach dessen Quelltext geschrieben), firewalld.

## Lizenz

Sernuvio ist seit dem 26. Dezember 2026 Open Source unter der **AGPL-3.0** (`LICENSE`). Kein Verkauf, keine Testzeit, keine Schlüssel.

- **Warum kein Verkauf:** Die EU-Produkthaftung (Richtlinie 2024/2853, Art. 2 Abs. 2) nimmt freie Software nur aus, wenn sie außerhalb einer
  Geschäftstätigkeit bereitgestellt wird. Ein Preis hebt das auf, ebenso personenbezogene Daten, die für etwas anderes als Sicherheit,
  Kompatibilität und Interoperabilität dienen. **Deshalb nichts einbauen, was Daten sammelt, wirbt, Konten verlangt oder etwas verkauft**, ohne
  den Betreiber ausdrücklich zu fragen. Das betrifft nicht `billing`: Damit rechnet ein Hoster mit seinen eigenen Kunden ab.
- `License::state()` liefert immer `opensource`, unbegrenzt und ohne Lizenzabfrage. Seite `/settings/license`.
- **Die alte Prüfung bleibt im Code** (Bescheinigung, Schreibschutz, Schlüssel) und gilt nur mit `license.required = true` in `config/app.php`.
  Aus dem root-Helfer `sernuvio-apply` ist sie entfernt.
- Panels bis 0.15 fragen noch; sernuvio.de antwortet jedem mit einer unbegrenzten Lizenz und speichert nichts (`sales = false` dort).
- **Stündliche Meldung** (`Core\UsageReport`, `usage_report.enabled`, Vorgabe an, auf Wunsch des Betreibers): zufällige Kennung, Version, System,
  PHP, Webserver, Zahl der Server im Verbund an `POST /api/v1/report`, seit 0.30 auf Wunsch des Betreibers auch die Anzahl der Webseiten, Spieleserver (Pterodactyl und Steam) und
  virtuellen Maschinen, samt denen auf Knoten. **Keine weiteren Felder** ohne ihn zu fragen, nie Domains, Namen oder Kunden. Ein neues Feld gehört auch in die Datenschutzerklärung von sernuvio.de. Erst eine Stunde nach dem Start; die Frist beginnt von
  vorn, wenn `UsageReport::FIELDS` sich ändert; die schon bekannten Felder laufen solange weiter. Abschalten löscht den Eintrag dort (`off`). Knoten melden sich
  nicht. In der Web-Einrichtung nur beim ersten Mal wählbar (`--without-usage-report`).
- **Quellcode anbieten** (AGPL, Abschnitt 13): Er liegt unter `sernuvio.de/quellcode`, weil das Repository privat ist; `rollout.sh package` baut dafür
  `sernuvio-<version>-source.tar.gz` aus allen Dateien im Git (auch `AGENTS.md`). `License::source()` steht in der Seitenleiste und auf den Seiten ohne Anmeldung. Nicht entfernen.
  Wer eine veränderte Fassung anbietet, setzt `source_url` in `config/app.php`.
- **Namensnennung:** Urheber ist Tony Brüser-Moore. Datei `NOTICE` (Zusatzbedingung nach Abschnitt 7 b und c der AGPL) und `License::COPYRIGHT` in Seitenleiste, Seiten ohne
  Anmeldung und `/settings/license`. Nicht entfernen; `LICENSE` bleibt der unveränderte Wortlaut. Bei Änderungen auch `sernuvio.de/lizenz` und die App anpassen.
- Neue mitgelieferte Teile brauchen eine Lizenz, die zur AGPL-3.0 passt, und gehören in den Abschnitt „Lizenz“ der `README.md`.
- **Fremde Software** (`/settings/licenses`, `Core\Licenses`): Neue mitgelieferte Teile in `BUNDLED`, neue Programme des Installers in `SERVER`; Docker-Apps und CMS
  nennen `license` und `url` in ihrem Katalog (ein Test verlangt es). Themes und Plugins erscheinen von selbst, ohne Angabe erkannt an der Datei `LICENSE`
  (Themes beim Hinzufügen und Aktualisieren, die Seite selbst fragt nie im Netz). n8n ist nicht Open Source; die Seite weist darauf hin.
- **Dieses Repository ist zur Veröffentlichung bestimmt:** keine Hostnamen, IP-Adressen, Namen oder Zugänge echter Server. Betriebsnotizen
  gehören nach `AGENTS.local.md` (nicht im Git).

## Beta

Sernuvio ist seit Dezember 2026 eine Beta („Im Test auf mehreren Systemen“), vorher Early Alpha. Im Panel steht das in `Version::STAGE` und `license.beta`, auf sernuvio.de über `beta` in
`config/config.php` auf jeder Seite.

## Neue Versionen des Panels

GitHub → sernuvio.de → Panel. Karte oben auf `/settings/update`, dazu ein Hinweis auf der Startseite (`Alerts`).

1. **Release auf GitHub veröffentlichen**, Tag `v1.2.3`. `.github/workflows/release.yml` setzt die Zahl in `Core\Version` ein, lässt die Tests
   laufen und ruft `./rollout.sh package`. Angehängt werden Paket für neue Server, Updatepaket (`.run`) und `latest.json`, beide Pakete ohne
   `AGENTS.md` und `rollout.sh` (braucht nur, wer entwickelt). Die Version steht in `Core\Version`, **nicht** in `config/app.php`: Die fasst
   ein Update nie an.
2. **sernuvio.de** holt das neueste Release mit einem nur lesenden Token (`Releases` im Repository `Sernuvio-Website`). Panels sprechen nie mit GitHub.
3. **Panel:** `Core\PanelUpdate` fragt viermal am Tag nach und zeigt an. Der Knopf legt den Auftrag `panel` an; Hosting-Server bekommen ihn über
   `ClusterUpdates` zuerst. Der root-Helfer `sernuvio-update` lädt selbst von der fest eingetragenen Adresse, prüft Unterschrift und
   Prüfsumme, lehnt gleiche und ältere Versionen ab und startet das Paket mit `--migrate`.

- **Automatik** (`PanelUpdate::autoIfDue()`, `update.panel_auto`, Vorgabe an): spielt eine neue Version zum nächsten Termin ein (`update.panel_auto_hour`, 5 Uhr, Minute je
  Server verschieden), nie während einer Sicherung, höchstens dreimal je Version, und meldet das Ergebnis. Hosting-Server aktualisiert ihr Hauptserver mit. Läuft am Ende von
  `bin/scheduler.php`, weil danach dessen Code ausgetauscht wird. **Folge:** Ein Release erreicht in der nächsten Nacht fast alle Panels. Vorher auf einem Testserver einspielen.
- **Dateien weglassen:** Die Liste des letzten Updates prüft `release_path_before()`, nicht die heutige Liste. In 0.39.0 war das anders, und kein Panel mit 0.38 als Update kam weiter (01.01.2027).
  `tests/real.sh update` spielt deshalb erst das Paket der vorletzten Version ein.
- `apply-release.sh` behält die fünf neuesten Rückrollsicherungen und `storage/vor-update-*.sqlite`.
- **Unterschrift:** `latest.json` ist mit Ed25519 unterschrieben. Der geheime Schlüssel liegt nur als GitHub-Secret `SERNUVIO_RELEASE_KEY` und beim
  Betreiber (`~/.config/sernuvio/release.key`), **nicht** auf sernuvio.de. Eine übernommene Webseite kann so keinem Panel Code unterschieben. Es
  ist ein anderer Schlüssel als der für Lizenzen. Öffentlicher Teil in `PanelUpdate::PUBLIC_KEY`, im Helfer und in `config/config.php` der Webseite.
- `apply-release.sh --migrate` sichert die Datenbank (`storage/vor-update-*.sqlite`), wendet Migrationen an und tauscht dann aus; bei einem Fehler
  kommt der alte Code zurück, die Datenbank nie. Antwortet das Panel nicht auf 8443, prüft es ohne HTTP (`cli`).
- **Grenze:** Ausgetauscht werden nur Helfer, die schon installiert sind. Die sudo-Regel erneuert jedes Update, auch `get.sh`; so lässt sich ein Server
  reparieren, dessen Panel keinen Helfer starten darf. Neue Helfer und Pakete bringt erst `sudo ./install.sh --web`.
  Ausnahme: `sernuvio-serverbackup`, `sernuvio-ftp`, `sernuvio-usage` und `sernuvio-mail-policy` legt schon das Update an, weil sie sich beim Einrichten selbst holen, was fehlt.
  Neue Helfer in `HELFER` (install.sh, mit Zeile in `sernuvio.sudoers`; was das Panel nie aufruft, in `HELFER_INTERN`) und in der Liste von `apply-release.sh` eintragen; ein Test vergleicht.
- Abschalten: `allow_panel_update = 0` in `/etc/sernuvio/update.conf`.
- Geprüft: Paketbau, Abruf, Unterschrift, falsches Paket, ältere Version, Anzeige. **Nicht geprüft:** der Lauf auf GitHub und das Einspielen als root.

## Abgeschotteter PHP-Dienst

Debian ab 13 startet PHP-FPM mit `ProtectSystem=full`, `RestrictNamespaces`, `PrivateDevices` und weiteren Sperren. Alles, was das Panel über sudo startet, erbt sie:
`/etc` ist schreibgeschützt, und kein Helfer kann etwas einrichten („Read-only file system“, gemeldet am 27.12.2026 beim Anwenden und bei WordPress). Aus dem Planer lief
dasselbe, weil cron nicht abgeschottet ist. `deploy/fpm-sandbox.sh` (`fpm_freigeben`, von `install.sh` und jedem Update) nimmt den Dienst mit dem Pool der Oberfläche davon aus,
per Ergänzung `/etc/systemd/system/<dienst>.d/sernuvio.conf`, und startet ihn neu, sonst gilt sie nicht.

- **Nicht über `nsenter` lösen:** `RestrictNamespaces` verbietet es. `systemd-run` zeigte Kennwörter in den Eigenschaften der Einheit.
- **Der Pool der Oberfläche liegt in genau einer PHP-Version.** Bis 0.35.0 nahm `install.sh` immer die neueste; kam später eine dazu, lag er doppelt, beide wollten denselben Socket, und ein PHP-Dienst startete nicht mehr
  samt seiner Webseiten (28.12.2026). `fpm_doppelte()` räumt das beim Einrichten und bei jedem Update auf. Es bleibt die Version des `php` auf der Kommandozeile.
- Isolierte Webseiten haben eigene Dienste und bleiben abgeschottet. Nicht isolierte im selben Dienst verlieren die Sperren mit, wie auf Debian 12 und Ubuntu.
- `SystemCheck::checkFpmSandbox()` meldet den Zustand. Test: `bash tests/fpm-sandbox.sh`. **Auf einem echten Debian 13 ungetestet.**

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
| `/var/log/sernuvio/<domain>` | root, Gruppe des Panel-Benutzers | 0750, geschrieben wird nur als root |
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

Die Werkzeuge in `$groups` (`templates/websites/show.php`, angezeigt als Liste in `overview.php`) verlinken auf direkte Routen oder auf serverseitig
ausgewählte Reiter über `?tab=…`. Ist eine Funktion für die Website oder das Konto gesperrt,
öffnet der Eintrag die Erklärung über `?feature=…`. Die Daten stammen aus den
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

**Neue Webseiten sind von Anfang an getrennt** (`WebsiteController::isolateNew()`, Schalter „Eigenes Systemkonto“ beim Anlegen, Vorgabe an), wenn der Server es kann. Scheitert das Einrichten,
entsteht die Webseite wie früher im gemeinsamen Pool, mit Hinweis. Auch WordPress läuft dann im eigenen Konto. Bestehende Webseiten stellt man weiter von Hand um:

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
  Webseite entfernt `purge` Dienst, Ordner und Systemkonto (siehe „Webseite löschen").

## Webseite löschen

`Core\WebsiteRemoval` nimmt alles mit: Dateien, Datenbanken (MySQL und SQLite samt Archiven), Sicherungen auf diesem Server, Protokolle,
Statistik (Traffic, Erreichbarkeit, Lesemarken, Matomo-Seite), Zertifikat, Git-Klon, Aufträge. Verlangt den getippten Domainnamen. Vorher blieben Dateien und Protokolle
liegen, und eine neue Webseite unter derselben Domain erbte deren Zugriffe; auch die Webserver-Konfiguration verschwand erst beim nächsten Anwenden.

- **Bis die Webseite vom Netz ist, bricht jeder Fehler ab**, danach geht es bis zum Ende, und Übriggebliebenes kommt als Hinweis. Der eigene PHP-Pool muss vor den Dateien weg:
  Ein Pool mit fehlendem Ordner lässt den ganzen PHP-Dienst nicht mehr starten.
- **Gelöscht wird als root nur nach einem Wunsch** (`purge.<domain>` im Ablageordner, `purgeSites()` in `sernuvio-apply`): genau `<document_root_base>/<domain>` und nur, wenn keine
  Webserver-Konfiguration mehr auf den Ordner zeigt. Übernommene Webseiten (`vhost_managed = 0`), eigene Dokumentenverzeichnisse und Ordner, in denen eine andere Webseite liegt, bleiben.
- Das Zertifikat bleibt, wenn eine Datei unter `/etc` es noch nennt, etwa Postfix (`forget` in `sernuvio-cert`).
- **Bleiben:** E-Mail, DNS-Zone, Kopien von Sicherungen an anderen Orten, Spiegel, Ereignisprotokoll. Der Text im Löschfenster nennt das; bei Änderungen beides anpassen.
- Neue Daten je Webseite außerhalb von Tabellen mit `ON DELETE CASCADE` gehören in `WebsiteRemoval::forget()`, neue Ordner in die beiden Helfer.
- Hosting-Server: `site-retire` mit `purge`. Ein älterer Knoten kennt das nicht, behält die Dateien und lehnt bei Datenbanken ab.
- Geprüft: `tests/security.php` mit dem echten Code von `sernuvio-apply`. **Nicht geprüft:** `purge` im Isolationshelfer, certbot, Matomo und ein echter Server.

## Domain einer Webseite ändern

`Core\WebsiteRename` (Knopf „Domain ändern“, `/websites/{id}/rename`, auch in der App und auf Hosting-Servern über `site-rename`). Umbenannt wird `<vhost_root>/<domain>`, danach wird die
Konfiguration neu geschrieben; bis die neue Domain ausgeliefert wird, führt jeder Fehler zum alten Stand zurück. Auf Wunsch bleibt die alte Domain als weiterer Name.

- **Systemkonto, Dienste und Ordner im Jail hängen an `websites.origin_domain`** (Migration 073), nicht an der aktuellen Domain. Wer einem root-Helfer eine Webseite nennt, übergibt
  `SiteIsolation::origin($site)`, sonst leitet er nach einer Umbenennung ein anderes Konto ab.
- HTTPS ist danach aus, bis es ein neues Zertifikat gibt. WordPress bekommt neue Adressen. E-Mail und DNS bleiben bei der alten Domain; die Oberfläche sagt das.

## Webseite auf einen anderen eigenen Server umziehen

`/websites/{id}/move` (nur Administratoren, `Core\WebsiteMove` steuert vom Hauptserver, `Core\MovePackage` packt und packt aus, `bin/website-move.php`, Aufträge `move-*`). Hauptserver → Hosting-Server, zurück oder
zwischen zweien; das Paket läuft in Stücken über den Hauptserver, mit Prüfsumme je Datei.

- Während des Umzugs ist die Webseite gesperrt und der Router weist Änderungen an ihr ab. Scheitert etwas, geht sie am alten Ort wieder an, und das Ziel wird geräumt.
- **Die alte Fassung bleibt gesperrt liegen**, bis ein Administrator sie auf derselben Seite löscht.
- Mit kommen Dateien, Datenbanken samt Kennwörtern, SQLite und die Tabellen in `MoveRepository::TABLES`. Neue Tabelle mit `website_id`: dort eintragen, wenn ihre Zeilen auf einem anderen Server gelten.
  **Nicht mit:** Zertifikat, DNS (die neue Adresse steht am Ende da), FTP-Zugänge, Sicherungen, Protokolle, Git. Node.js, Laravel-Dienste und Container müssen vorher aus sein.
- Am Ziel ist die Webseite immer isoliert. `.htaccess` gilt dort nicht; darauf weist das Ergebnis hin.
- Geprüft: `tests/security.php` (Ablauf und Rückweg mit nachgebauter Leitung) und `tests/real.sh` (packen auf einem, auspacken auf einem anderen Server). **Nicht geprüft:** die Übertragung über die Leitung zwischen zwei Servern.

## Als Kunde anmelden, mehrere Zugänge, Wiederverkäufer

`Repositories\MemberRepository`, `TeamController`, Migration 072 (`account_members`, `users.reseller`, `reseller_id`, `member_only`).

- **`Auth::user()` ist das Konto, in dem gearbeitet wird, `Auth::real()` der angemeldete Mensch.** Eigentum und Rechte fragen `user()`; alles, was den Menschen betrifft (Kennwort, 2FA, Sitzungen, API-Schlüssel), `real()`.
  Das Ereignisprotokoll hält immer den Menschen fest. Ein Balken oben zeigt, in wessen Konto man ist.
- **`/acting/{id}/start`** dürfen Administratoren, der Wiederverkäufer des Kontos und eingeladene Zugänge (`Auth::mayActFor()`, bei jeder Anfrage neu geprüft). Nie in das Konto eines Administrators.
- **Zugänge** (`/team`): Der Kunde lädt andere ein, mit „verwalten“ oder „nur ansehen“. Nur ansehen setzt der Router durch: kein POST (`actingProblem()`).
- **Wiederverkäufer** (`/customers`): legt eigene Kunden an, höchstens mit den Funktionen und Grenzen, die er selbst hat. Der Verbrauch seiner Kunden zählt gegen sein Paket.
- Nicht in der App. API-Schlüssel arbeiten nur im eigenen Konto.

## Programmcode auf mehreren Instanzen aktualisieren

`./rollout.sh build` erzeugt standardmäßig `/tmp/sernuvio-update.run`. Composer erstellt den
Autoloader auf dem Build-Rechner. Das Paket enthält den gesamten verwalteten Programmcode
einschließlich Assets und Installationshelfern. `deploy/release-paths.sh` legt fest, welche
Dateien zum Release gehören. Das Paket enthält insbesondere keinen Inhalt aus `storage/`,
keine `config/app.php`, keine lokalen Konfigurationsdateien und keinen Git-Verlauf.

Das Paket per SFTP auf den Zielserver laden und dort als root starten.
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

### Server mit einem Befehl aufnehmen

`/servers/add` (nur Administratoren, `Core\ClusterJoin`, `ClusterJoinController`, root-Helfer `deploy/sernuvio-cluster`, Migration 083). Das Panel zeigt `get.sh … --join=CODE`; auf dem neuen Server installiert das Sernuvio, richtet
WireGuard ein und tauscht alle Schlüssel. Ersetzt für neue Server die Handarbeit mit `cluster-login.php`, `cluster-hosting.php` und `sernuvio-sync`; die geht weiter.

- **Der Code allein nimmt nichts auf.** Er gilt eine Stunde und gehört dem ersten Server, der sich meldet (an dessen WireGuard-Schlüssel gebunden). Auf beiden Seiten steht ein Vergleichscode (`words()` hier, `compareCode()` im Helfer, ein Test
  vergleicht sie). Erst nach Bestätigung mit Kennwort bekommt der neue Server seine Adresse und die Schlüssel. Zertifikat oder SSH-Schlüssel danach zu tauschen lehnt das Panel ab.
- Der Code nennt dem neuen Server Adresse und Zertifikatsschlüssel des Hauptservers; ohne den passenden Schlüssel spricht er nicht mit ihm.
- **Eigenes Netz `wg-sernuvio`** (UDP 51872, Stand `/etc/sernuvio/cluster-vpn.json`), Stern um den Hauptserver, die Verbindung geht vom neuen Server aus. Vorhandene VPNs werden nur gelesen. Firewall-Regeln tragen `sernuvio-cluster`.
- **Abgelehnt** werden Server mit Webseiten, Server eines anderen Verbunds und der HA-Verbund. Auf dem neuen Server laufen kein DNS, keine Mail und keine Statistik.
- Aufgenommen gilt er erst, wenn Dateiübertragung und ein signierter Auftrag über das VPN gingen (`ready()`). Scheitert das, steht der Grund auf der Seite, und derselbe Befehl macht dort weiter.
- **`/servers/{id}/connection`** prüft Schritt für Schritt (VPN, Zertifikat, Aufträge, Dateien), repariert, ändert Name und öffentliche Adresse und entfernt den Server. Hat der Hauptserver eine neue Adresse: auf dem anderen
  `sudo sernuvio-cluster --repair=ADRESSE`. Entfernen geht nur ohne Webseiten, Kunden und Spiegel; war er nicht erreichbar, dort `--leave`.
- `sync_servers.joined` unterscheidet so aufgenommene Server von Hand verbundenen. Nicht in der App.
- Geprüft: `tests/cluster.sh`, `tests/security.php`, `tests/real-cluster.sh` (zwei Server mit echtem WireGuard, in `real.yml`). **Nicht geprüft:** zwei Server bei verschiedenen Anbietern, firewalld.

### Alle Server auf einen Blick

`/servers` (Administratoren und Cluster-Admins, `ServerController`, `templates/servers/index.php`), API `GET /servers`, MCP
`list_servers`, App unter „Server“. `Core\ClusterOverview::servers()` führt zusammen, was bisher getrennt stand: Sync-Gegenstellen,
`sync_servers`, `/etc/sernuvio/cluster-hosting.json` und die Server des HA-Verbunds. Ein Server, dem noch etwas fehlt (Sync,
Anmeldung, Hosting-Eintrag), erscheint mit dem Grund statt gar nicht. `Leistung` und die Startseite benutzen dieselbe Liste
(`peers()`). Mit `live` fragt sie Hosting-Knoten über den signierten Auftrag `server-status` ab, 60 Sekunden zwischengespeichert
in `storage/cluster-servers.json`. Neue Quellen in `merge()` ergänzen (rein, getestet). Nicht gegen einen echten Knoten geprüft.

**Warum ein Server nicht antwortet, muss dort stehen** (26.12.2026: zwei Server „Veraltet“, keiner bekam Updates, nirgends ein Grund):

- `ClusterHosting::request()` wirft `NodeError` mit `reason` (`certificate`, `unreachable`, `refused`, `answered`, `other`). Der Planer
  fragt jede Minute im Hintergrund (`ClusterOverview::refresh()` in `bin/sync-status.php`); Seiten, Startseite und Leistung lesen dieselben
  Stände. Texte: `servers.reason_*`, zusammengestellt in `ClusterOverview::notes()` für Browser, App und API. Nach zehn Minuten ein Eintrag in `Alerts`.
- Läuft der Austausch über dieselbe private Adresse, ist WireGuard nicht schuld: dann `port` statt `unreachable`, bei angenommener Verbindung `timeout`.
  Nach einem Fehlschlag wird jede Minute neu gefragt.
- Gerechnet wird mit der Eingangszeit der Antwort, nicht mit der Uhr des Knotens.
- **Zertifikat gewechselt:** Aufträge gehen nur an den Schlüssel aus `cluster-hosting.json`. `sernuvio-panel-cert` erzeugte bis 0.18.0 bei
  jeder Erneuerung einen neuen und schnitt damit jeden Knoten ab; seitdem behält er ihn. Einen neuen Schlüssel bestätigt ein Administrator auf
  `/servers` mit Passwort und Blick auf den Fingerabdruck (`confirmPin()`, `storage/cluster-pins.json`). Nie von selbst annehmen.
- **WireGuard-Port:** Der Serverschutz las nur lauschende TCP-Ports, der UDP-Port von WireGuard blieb zu. `deploy/wireguard-port.sh` gibt ihn
  frei, beim Einrichten und bei jedem Update (nur im Verbund, nur ohne vorhandene Regel zu diesem Port).
- **Fassungen vor 0.14** kennen den Auftrag `panel` nicht. `ClusterUpdates::tooOld()` merkt das an der Abfrage `server-status`; die Seite zeigt dann den Befehl statt des Knopfs.
- **Verpasste Updates:** Knoten melden ihre Version (`update-status`, `server-status`). Wer hinterherhinkt, hat auf `/settings/update` einen
  Knopf und wird nachts nachgeholt (`PanelUpdate::nodesIfDue()`). Vorher ging das nie, sobald der Hauptserver selbst aktuell war.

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

**Nicht Übernehmbares** steht mit Grund darunter (`WebsiteDiscovery::skipped()`: ohne Domain, Weiterleitung, Proxy, ohne Ordner). Vorher blieb die Seite leer, wenn nur die Standardseite lief.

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

**Benutzername** (`users.username`, Migration 081, freiwillig): Anmelden geht mit E-Mail oder Benutzername (`findByLogin()`), auch in API und App. Fehlversuche zählen immer auf die E-Mail des Kontos, sonst hätte jedes Konto zwei
Zähler. Ein `@` ist nicht erlaubt, damit er nie wie eine Adresse aussieht.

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
Zertifikat unter `/etc/sernuvio/panel/`, der vHost lauscht auf 8443 mit TLS. Seit Dezember 2026
gilt es **825 Tage** und trägt `extendedKeyUsage=serverAuth` sowie alle IPv4-Adressen des Servers:
iOS und macOS lehnen längere oder unmarkierte Server-Zertifikate seit iOS 13 auch nach
ausdrücklichem Vertrauen ab (die iOS-App bekam -1200). Zuständig ist der Helfer
`deploy/sernuvio-panel-cert` (als `/usr/local/sbin/sernuvio-panel-cert`, läuft als root, kein
sudo-Eintrag nötig): er legt das Zertifikat an und ersetzt ein selbst ausgestelltes, das fehlt,
in 30 Tagen abläuft, länger als 825 Tage gilt oder kein `serverAuth` trägt. Der bisherige
Hostname bleibt, das alte Paar liegt danach als `*.pem.vorher` daneben. `install.sh` ruft ihn
bei jedem Lauf und legt `/etc/cron.daily/sernuvio-panel-cert` an (`--reload --quiet`: Webserver
nach `configtest` neu laden, Eintrag im Syslog). Rückgabe 0 unverändert, 10 erneuert, 1 Fehler. `sernuvio-panel-cert --fingerprint` zeigt den SHA-256-Fingerabdruck zum
Vergleich mit der iOS-App (die App nennt nur diesen Befehl, keinen fremden Programmnamen).
Ein Zertifikat einer echten Stelle (Aussteller ≠ Inhaber) bleibt unberührt. Folge einer
Erneuerung: neuer Fingerabdruck, Browser und iOS-App fragen einmal neu. Bei nginx fängt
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

### Neue Versionen von selbst

Mit `php.auto_install` (Vorgabe an) legt der Planer einen Auftrag an, sobald eine neue Version da ist (`PhpManager::installNew()`), höchstens einen je Takt.

- **Nur neuere als die neueste vorhandene und nur von php.net freigegebene** (`newVersions()`, rein, getestet). Die Quelle führt Vorabversionen schon
  Monate früher und alte Zweige noch lange. Ohne Stand von php.net kommt nichts von selbst.
- **Installiert ist nur, was ein Programm hat** (`cli_binary`, `fpm_binary` im Profil). `/etc/php/<version>` gibt es auf manchen Servern leer auch für 5.6 bis 8.3;
  bis 0.21.0 zählten sie als installiert und standen bei den Webseiten zur Wahl.
- **Mit denselben Erweiterungen** wie die ältere Version, die am meisten davon hat (`reference()`; `like` im Auftrag, der Helfer sieht in der Paketdatenbank nach). Fehlt ein Paket in der neuen
  Version (opcache steckt ab 8.5 im Kern), wird es übersprungen, statt alles scheitern zu lassen.
- **Nichts wechselt von selbst:** `createJob()` hält `hosting.default_php_version` vorher fest, sonst zögen Webseiten ohne eigene Angabe um. Der Helfer lässt
  `/usr/bin/php` bei der alten Version (`update-alternatives`), sonst liefe der Planer plötzlich mit einem PHP ohne seine Erweiterungen.
- **Lücken füllen** (`completeExtensions()`): Vor 0.21 kamen neue Versionen ohne Erweiterungen, und die nächste erbte die Lücke. Der Planer holt sie nach, höchstens
  dreimal je Version. **Beim Neuschreiben aller vHosts bleibt jede Webseite bei ihrem PHP** (`VhostManager::keepPhp()`). In 0.25.0 fehlte beides: Der Umzug der Protokolle
  stellte Webseiten ohne eigene Angabe auf ein PHP ohne SQLite um (26.12.2026).
- **Ob es eine Version gibt, sagt nicht der Socket allein** (`Hosting::fpmAvailable()`): Beim Neustart des Dienstes fehlt er kurz, und wer dann schrieb, wechselte die Version.
- Ein gescheiterter Auftrag wird nach einem Tag wiederholt. Ist der Paketindex zwei Tage alt, stößt der Planer ein Nachsehen an.
- **Paketquelle:** Debian und Ubuntu liefern nur eine Version. Der Knopf auf der PHP-Seite (`source` im Auftrag; auf Hosting-Servern `bin/php-source.php`)
  bindet `packages.sury.org` ein. Adresse und Fingerabdruck stehen fest im Helfer. Seit 2026 gilt sie auch für Ubuntu, das PPA `ondrej/php` ist eingefroren.
  `53sernuvio-php` nimmt sie in unattended-upgrades auf, sonst bekäme PHP keine automatischen Sicherheitsupdates mehr. Nicht für RHEL (Remi dort von Hand).
- Test: `bash tests/php-versions.sh` (nachgebautes apt). **Auf einem echten Server ungetestet.**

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

**Der Helfer darf nicht im PHP-Dienst laufen** (26.12.2026: Update „läuft“ endlos). Aus der Oberfläche gestartet gehört er zu dessen Prozessen; aktualisiert apt PHP,
beendet systemd beim Neustart den Helfer samt apt, und dpkg bleibt halb fertig liegen. `sernuvio-update` und `sernuvio-php` starten sich deshalb über `systemd-run` neu
(`detach()`), bringen Liegengebliebenes mit `dpkg --configure -a` zu Ende und schließen verwaiste Läufe (`closeOrphans()`). Das Panel erkennt einen abgebrochenen Lauf daran, dass
niemand mehr die Sperre hält (`ProcessRunner::lockFree()`). Neue Helfer, die Pakete einspielen, brauchen dasselbe. Test: `bash tests/update.sh`; mit echtem systemd ungetestet.

**Abbrechen** (`UpdateManager::cancel()`, `POST /settings/update/cancel`, auch für Hosting-Server und in der App): Ein wartender Auftrag ist sofort weg. Für einen laufenden legt
das Panel `<id>.cancel` daneben. Der Helfer beendet dann die ganze Prozessgruppe (`setsid`), erst mit TERM, nach 60 Sekunden mit KILL, damit `apply-release.sh` zurückrollen kann, und
lässt danach `dpkg --configure -a` laufen. Reagiert er nicht, beendet ihn nach 90 Sekunden ein zweiter Helfer (`forceLock()`). Die Sperre wird nicht vererbt (`'ce'`), sonst hielte sie
ein übrig gebliebenes Programm. Anlass (26.12.2026): „läuft“ stand stundenlang da. Die Seite lud sich nicht neu (`data-sv-poll` fehlte), und ein hängender Lauf galt zwei Stunden als laufend.

**Neustarts gibt es nicht.** Ob einer nötig ist, steht im Status (`/var/run/reboot-required`);
auslösen muss ihn ein Mensch. Ein Panel, das seinen eigenen Server neu startet, ist eines, das
man danach womöglich nicht mehr erreicht.

Der Zeitplan steht in `update.schedule` (`''`, `daily`, `weekly`) mit Stunde und Wochentag. Einstellbar unter Einstellungen → Betrieb → Updates.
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
- Kein `revoke`. Gelöscht wird ein Zertifikat nur zusammen mit seiner Webseite (`forget`).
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

**`reload_command` fehlte in cert.conf (gefunden am 28.11.2026).** `konf_anlegen`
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

### HTTPS von selbst

`Core\AutoCertificate` (Planer, höchstens zwei Webseiten je Takt, Migration 074): Führt die Domain hierher, holt es das Zertifikat und schaltet HTTPS ein. Es benutzt `CertActions`,
also denselben Weg wie die Knöpfe. Schalter oben im Reiter SSL (`websites.auto_ssl`), für alle unter Betrieb (`ssl.auto`).

- **An für neue Webseiten, aus für alle, die es vor 074 schon gab:** Deren Betreiber haben sich vielleicht bewusst dagegen entschieden. Wer HTTPS von Hand ausschaltet, schaltet auch die Automatik aus.
- Vor jedem Antrag wird geprüft, ob alle Namen hierher führen. Scheitert etwas, wachsen die Abstände (`delay()`), sonst sperrte Let's Encrypt den Server. Warum es noch nicht ging, steht im Reiter.
- WordPress bekommt beim Einschalten `https` in seine Adressen (`WordPress::useHttps()`, Vorgang `wp-fix`, Schritt `https`).
- Hosting-Server machen es mit ihrem eigenen Planer. Einen Schalter dafür gibt es im Hauptpanel nicht.
- Zertifikat und HTTPS sind zwei Zustände: Der SSL-Reiter zeigt ein verwendbares Zertifikat bei noch
  ausgeschaltetem HTTPS mit einer Warnung und dem Aktivierungsknopf ganz oben. Die Automatik bleibt optional.
  Webseitenliste und Detailseite verlinken lokal verwaltete Webseiten ohne HTTPS über HTTP
  (`Hosting::websiteUrl()`), statt auf den Auffang-vHost auf Port 443.
- Geprüft mit nachgebauter Prüfung und in `tests/real.sh` bis zur Absage (die Testdomain gibt es nicht). **Nicht geprüft:** ein echtes Zertifikat.

### Eigene Zertifikate

Hochladen im Reiter SSL (`CertActions::upload()`, `CustomCertificate::check()`): Text oder Dateien, Reihenfolge egal, Kennwortschutz wird abgelehnt. Panel **und** `sernuvio-cert` prüfen Schlüssel, Laufzeit und Name. Der Auftrag `upload`
legt das Paar unter `/etc/sernuvio/certs/<domain>` ab (root), der Schlüssel wird danach aus dem Auftrag entfernt. Der Status trägt `source` (`custom` oder `letsencrypt`); `Hosting::sslCertificate()` richtet sich danach. Ein eigenes hat Vorrang und
sperrt Let's Encrypt, bis es entfernt ist; danach übernimmt ein noch gültiges von Let's Encrypt, sonst geht HTTPS aus. Erneuert wird nichts, gewarnt schon. Nicht für Webseiten auf Hosting-Servern. Nicht auf einem echten Server geprüft.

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

## FTP- und SFTP-Konten

`Core\FtpAccounts`, `FtpController`, `templates/credentials/managed.php`, root-Helfer `deploy/sernuvio-ftp` (Migration 071). Echte Konten mit Kennwort,
in `access_credentials` mit `managed = 1`; die übrigen Zeilen dort bleiben reine Notizen.

- **ProFTPD** aus den Paketquellen: FTP nur mit TLS auf Port 21 (passiv 40000–40100), SFTP auf **Port 2222**. OpenSSH bleibt unberührt, damit kein Fehler hier die Verwaltung
  aussperrt. Läuft schon ein anderer FTP-Dienst, bricht die Einrichtung ab und nennt ihn. Nur Debian und Ubuntu.
- **Keine Systembenutzer:** Die Konten stehen in `/etc/proftpd/sernuvio.passwd`. Benutzer und Gruppe sind die der Webseite (isoliert `svs_…`, sonst der Webserver), der Helfer leitet beides
  ab und prüft, dass der Ordner zur Webseite gehört. Jedes Konto sieht nur seinen Ordner (`DefaultRoot ~`, keine Verknüpfungen als Wurzel).
- Der Name endet immer auf `@<domain>`. Das Panel hält das Kennwort verschlüsselt (Anzeige unter „Verbindungsdaten“) und seinen SHA-512-Hash für die Liste.
- Übergeben wird immer die ganze Liste. `tick()` gleicht jede Minute ab, etwa nach dem Sperren einer Webseite; offene Sitzungen gelöschter Konten enden.
- Bedienen dürfen Administratoren und Besitzer mit der Funktion `credentials`. Einrichten nur Administratoren (Knopf auf `/credentials`, `--with-ftp`, Web-Einrichtung, Vorgabe aus).
- Nicht für Webseiten auf Hosting-Servern. Geprüft: `tests/ftp.sh` und `tests/real.sh` (echtes ProFTPD, lftp).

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
Webserver-Test, wird die Datei entfernt, neu angewendet und die Webseite wieder extern. Logik in
`Core\VhostTakeover` (eligible/run/foreignConfigs/matches).

**Automatisch an den SSL-Knöpfen:** „HTTP-Prüfung starten“ und „Zertifikat anfordern“ übernehmen
selbst, wenn die Prüfung scheitert und `VhostTakeover::eligible()` gilt (extern, kein `hosting_key`,
Dokumentenverzeichnis = `Hosting::documentRoot()` also von Sernuvio angelegt, Helfer da), und prüfen
danach noch einmal. Automatisch nur, wenn die Suche nach fremden Dateien **möglich** war und nichts
fand (`run(..., automatisch: true)`); sonst Hinweis mit Grund. Eigene Dokumentenverzeichnisse werden
nie automatisch übernommen. Geprüft mit nachgebauten Helfern: fremde Datei → Hinweis, keine → Block
geschrieben (mit Prüfpfad) und `vhost_managed = 1`, Webserver-Test scheitert → Datei weg, wieder
extern, ohne Discovery-Helfer → Hinweis, von Hand trotzdem möglich.
Der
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
- Wird die Webseite gelöscht, gehen ihre Datenbanken mit (siehe „Webseite löschen").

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
Die Dateien zählen bei Datenbankanzahl und Verbrauch mit. Auf bereitgestellten Hosting-Webseiten können Besitzer und Administratoren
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

**Falle:** Im Layout heißt die fertige Seite `$content`. Bis 0.39.1 gewann dort ein gleichnamiger Wert der Seite: Der Editor zeigte Dateien dargestellt statt zum Bearbeiten, ungefiltert im Panel (`View::render()`).

**Per SFTP oder als root Hochgeladenes** darf das Panel oft nur lesen (0644 macht aus der ACL `rwx` ein `r--`). Deshalb ersetzt `write()` eine nicht beschreibbare Datei durch eine neue, wenn der Ordner
beschreibbar ist (`canWrite()`). Sonst hilft der Knopf „Schreibrechte setzen“ (`Core\FileAccess`, Vorgang `files-access` in `sernuvio-sitetool`, läuft als Konto der Webseite). Er öffnet nur die Gruppe und lässt aus, was
andere nicht lesen dürfen (0600, 0700). Dateien fremder Konten nennt er nur.

Der Dateimanager ist für alle erreichbar, die die Webseite sehen dürfen: Wer einen FTP-Zugang
dazu hat, käme ohnehin an dieselben Dateien.

### ZIP entpacken und herunterladen

`Core\SiteArchive` und `Core\ZipWriter`, auch in App, API und auf Hosting-Servern (dort bis 8 MB).

- **Entpackt wird nie mit `extractTo()`:** Jeder Eintrag geht einzeln durch `SafeFiles`. Verknüpfungen, `.user.ini` und Pfade nach außen werden ausgelassen. Gibt es Dateien schon, geschieht nichts, bis man
  „ersetzen“ wählt. Grenzen: 50.000 Einträge, 2 GB; die Quote zählt vorher.
- Gepackt wird mit eigenem Code, weil `ZipArchive` Dateien über ihren Pfad öffnet und die Webseite sie dazwischen gegen eine Verknüpfung tauschen könnte.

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

Je Webseite ein eigener Ordner:

```
/var/log/sernuvio/<domain>/access.log
/var/log/sernuvio/<domain>/error.log
```

Der ganze Pfad gehört root (0750, Gruppe der Oberfläche); der Webserver öffnet die Dateien als root, das Panel liest nur. Angelegt wird der
Ordner von `sernuvio-apply` (`createLogDirs`), sonst startet nginx nicht. **Bis 0.24 lagen sie unter `<vhost_root>/<domain>/logs`.** Dort konnte
Code einer Webseite den Ordner austauschen, und root schrieb, wohin eine Verknüpfung zeigte. Nicht zurückverlegen.

- **Umzug:** `LogManager::migrate()` im Planer schreibt einmal alle abgelegten vHosts neu und wendet sie an (`logs_root` in `panel_settings`,
  bei einem Fehler nach sechs Stunden erneut). Bis dahin liest `pathFor()` am alten Ort. Alte Dateien bleiben liegen.
- **Leeren** geht über den Helfer: Das Panel legt `storage/vhosts/clear.<datei>.<domain>` ab, `sernuvio-apply` leert und wendet dabei nichts an.
- Jedes Protokoll mit `LogManager::open()` öffnen, nie mit `fopen()`.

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

**Übernommene Webseiten** schreiben noch an ihren alten Ort, bis ihre vHost-Datei neu erzeugt und angewendet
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

## Sicherung des ganzen Servers

`/settings/server-backup` (nur Administratoren, `Core\ServerBackup`, `ServerBackupController`, root-Helfer `deploy/sernuvio-serverbackup`, `bin/server-restore.php`). Mit **restic**: verschlüsselt,
überträgt nur Geändertes, nach SFTP, S3 oder in einen Ordner auf einer anderen Platte.

- **Inhalt:** Datenbank und Schlüssel des Panels, Ordner der Webseiten, alle MySQL-Datenbanken, SQLite, Postfächer, DNS-Zonen, Webmail, Zertifikate. **Nicht:** virtuelle Maschinen, Spieleserver,
  Container, Webseiten auf Hosting-Servern. Neue Daten außerhalb dieser Ordner gehören in `stage()`, neue Dateien unter `/etc/sernuvio` in `SECRETS`.
- Datenbanken werden vorher als Abzug nach `/var/lib/sernuvio/serverbackup/stage` gelegt und danach gelöscht. Fehlt ein Abzug, gilt der Lauf als fehlgeschlagen.
- **Kennwort der Ablage und Zugangsdaten** stehen in `/etc/sernuvio/serverbackup.json` (root, 0600), das Panel bekommt sie nie zu sehen. Einzige Ausnahme ist die
  **Wiederherstellungsdatei** (nur mit eigenem Kennwort, keine Ablage im Panel). Ohne sie ist die Sicherung nach einem Ausfall wertlos; deshalb erinnert `Alerts`, bis jemand die passende heruntergeladen hat (`recovery_id`).
- Der Host-Schlüssel eines SFTP-Ziels wird vor dem Speichern bestätigt. Ein Ziel wird beim Speichern wirklich angefasst. Lokale Ziele nie unter Ordnern, die selbst gesichert werden.
- **Zurückspielen** (`--restore=`) nur als root auf einem frisch eingerichteten Server ohne Webseiten. Benutzer und Gruppen werden nach Namen zugeordnet, nicht nach Nummer. Was offen bleibt, steht am Ende als Liste.
- In der App nur Stand und „Jetzt sichern“.
- Geprüft: `tests/serverbackup.sh` und `tests/real.sh` (echtes restic, Ordner als Ziel, Wiederherstellung auf einem zweiten Server). **Nicht geprüft:** SFTP und S3 als Ziel.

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

**Rechte**: Ein Skript ist Code des Kunden und läuft über `sernuvio-sitetool` (Vorgang `cron-script`) als
Webserver-Benutzer, **nie als Panel-Benutzer** (so war es bis 0.24; damit kam jeder Kunde an Schlüssel, Datenbank und root-Helfer).
Direkt gestartet wird nur, wenn beide derselbe Benutzer sind. Fehlt der Helfer, scheitert der Lauf; Abhilfe ist `install.sh`.
Eingeschaltet wird eine Aufgabe nur, wenn `CronManager::problem()` nichts findet, auch über API und Knoten.

**Adressen**: Den Namen löst der Kunde auf. `allowedAddresses()` lässt nur öffentliche Adressen und die dieses Servers zu, cURL wird daran
festgehalten. Andere private Netze stehen in `cron.allowed_networks` (config/app.php), etwa das eines Verteilers.

**Ablauf eines Takts** (`bin/scheduler.php`):

1. Sperrdatei greifen (`flock`), sonst beenden. Ein langer Lauf blockiert den nächsten Takt nicht,
   er lässt ihn aus.
2. Hängende Läufe freigeben, die älter als `cron.stale_after_minutes` sind — etwa nach einem
   Neustart des Servers.
3. Fenster bestimmen: vom letzten Lebenszeichen bis jetzt, höchstens `cron.catch_up_minutes`.
   Lief der Planer eine Weile nicht, wird nachgeholt — aber je Aufgabe nur **einmal**, auch wenn
   mehrere Termine im Fenster lagen.
4. Jede eingeschaltete Aufgabe aktiver Webseiten prüfen, Treffer einreihen (`storage/cron/queue/<webseite>-<aufgabe>`) und bis zu
   sechs Arbeiter starten (`--worker`, `CronManager::work()`), je Webseite höchstens einer zugleich. Der Takt wartet nicht darauf.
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

### Warnungen an Kunden

`Core\CustomerNotices` (Planer, einmal je Stunde, Migration 075): eine E-Mail an den Kunden, wenn Speicher, Datenbanken oder Traffic seines Pakets oder einer Webseite 80 % erreichen, ein Postfach 90 % oder ein
Zertifikat abläuft, und noch eine an der Grenze. Beim Postfach bekommt sie auch das Postfach selbst.

- Versand über den Server aus den Benachrichtigungen (`Mailer::configured()`), sonst geschieht nichts. Abschaltbar für alle (`notices.customers`) und je Konto unter „Mein Konto“ (`users.notices`).
- Gemerkt wird in `notification_state` (`notice.…`), erst nach dem Versand. Von vorn beginnt es, wenn der Wert zehn Punkte unter der Schwelle liegt.
- `users.locale` ist die Sprache der letzten Anmeldung, für E-Mails an dieses Konto.
- Dieselben Grenzen stehen für Kunden in `Alerts`, also auf der Startseite, in der App und als Push. Neuer Anlass: Zeile in `issues()`, Texte `notices.<text>`, `…_full` und `notices.subject_<text>`.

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
- **Anlegen in zwei Schritten:** `/games/new` wählt das Spiel, `/games/new?egg=…` fragt Name, Größe und die Variablen des Eggs ab. Ohne das scheitert jedes Egg mit leerem
  Pflichtfeld (BeamMP, 27.12.2026: „The Authentication Key variable field is required“). `variables()` liest die Regeln (`required`, `in:`), `environment()` prüft Pflichtfelder;
  alles Weitere prüft Pterodactyl. Kunden sehen und setzen nur Variablen, die das Egg freigibt. Ein offener Auftrag (`game_provisions.payload`) liegt verschlüsselt, weil
  Schlüssel darin stehen. „No allocations/nodes satisfying …“ übersetzt `deploymentProblem()`. In der App dieselben Bildschirme (`gameNew`).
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
- Pterodactyl verwendet für die Integration weiterhin das Dienstkonto aus `owner_user_id`.
  Kundenbesitzer und deren Kontingente werden auf dem Sernuvio-Hauptserver geführt.

**Betrieb und Technik sind getrennt** (Wunsch des Betreibers, 02.01.2027): `/games` zeigt nur Server und den Knopf zum Anlegen (`/games/new` wählt erst das Spiel). Verbindung, Schlüssel, Standort und Einrichtung stehen auf
`/games/connection`, Eggs daneben; beide tragen in `MainNav` `setup` und stehen in der Reiterleiste abgesetzt rechts. Beim einzelnen Server liegen Einstellungen, Startparameter und Netzwerk unter „Konfiguration“
(`GameOperationController::CONFIG`). Ohne Anbindung und ohne Server führt `/games` Administratoren zur Verbindung. Verlinkt wird dorthin trotzdem: Karte „Einrichtung“ unter der Liste, Zahnrad je Server. SteamCMD hat dort immer Reiter und Karte, auch uneingerichtet; vorher fand es der Betreiber nicht. Nichts davon wieder mischen.

## Spieleserver mit einem Klick

Karte `#game-setup` auf `/games/connection` (nur Administratoren): Pterodactyl samt Zertifikaten auf diesem Server einrichten, mit Sernuvio verbinden und
auf Wunsch diesen Server als Spielhost eintragen. `Core\GameSetup`, `GameServerController::setup()`, `templates/games/setup.php`.

- **Kein eigener Helfer:** Ein Panel-Update tauscht nur vorhandene Helfer aus. Deshalb Auftrag `games` für `sernuvio-update`, mit `host`, `email`, `node_host`, `origin`. Der
  Helfer prüft sie selbst (`gameFlags()`), führt `install.sh --games-only` nur aus, wenn der ganze Weg dorthin root gehört (`trustedProject()`), und lässt sich mit `allow_games = 0` abschalten.
- `ACTION_GAMES` steht mit Absicht **nicht** in `UpdateManager::ACTIONS`: Was dort steht, nimmt ein Hosting-Server vom Hauptserver an.
- Fragen und „Prüfen“ kommen aus der Web-Einrichtung (`WebSetup::apply()`, `gameChecks()`). Meldet die Prüfung einen Fehler, startet nichts, außer mit Häkchen.
- `gp_installieren` holt die Zertifikate **zuerst**: Daran scheitert es am ehesten, und dann ist noch nichts eingerichtet. Wiederholen geht immer; steht Pterodactyl schon, gelten sein Name und seine E-Mail.
- **Client-Schlüssel** aus Pterodactyl: `createToken()->plainTextToken` ist nur der hintere Teil, davor gehört `accessToken->identifier`. Bis 0.25.2 scheiterte daran das Verbinden.
- **Redis zuerst** (`gp_redis`): Das Kennwort muss in der `.env` stehen, bevor `artisan` läuft. Auf Servern mit Mail hat Redis schon eins; bis 0.25.1 brach die Einrichtung dort mit NOAUTH ab.
- Hinter einem Router erreicht der Server die eigenen Namen oft nicht. `gc_hosts` trägt sie dann in `/etc/hosts` ein (Marke `# sernuvio-spiele`).
- Eine öffentliche Domain und Port 80 von außen bleiben nötig (Let's Encrypt). Nur Debian und Ubuntu, nicht in der App.
- Geprüft: Helfer und `gc_hosts` mit nachgebauten Befehlen, Seiten im Browser. **Nicht geprüft:** ein echter Lauf auf einem Server.

## Eggs verwalten

`/games/eggs` (nur Administratoren, `Core\GameEggs`, `GameEggController`, `templates/games/eggs.php`, `public/assets/eggs.js`): Eggs von Pterodactyl
ansehen, importieren (viele Dateien, ZIP, GitHub-Link auf Repository, Ordner oder Datei) und löschen.

- **Lesen über die API, schreiben über den Helfer.** Pterodactyl kann Eggs über die API nicht importieren. Der Auftrag `eggs` für `sernuvio-update` führt
  `deploy/pterodactyl-eggs.php` mit den Klassen von Pterodactyl aus, unter dessen Konto. Geht nur mit dem Pterodactyl, das Sernuvio auf diesem Server
  eingerichtet hat; `host` im Auftrag muss zu `game-panel.env` passen. Sonst zeigt die Seite den Weg in Pterodactyl. `ACTION_EGGS` steht wie `games` nicht in `ACTIONS`.
- Die Eggs liegen als `eggs-<kennung>.bundle` neben dem Auftrag, nicht darin: `jobs()` liest alle Aufträge bei jedem Aufruf.
- **Erst Vorschau, dann Import** (`plan()`): neu, vorhanden (gleicher Name, wird nur angehakt überschrieben), doppelt (die neueste Fassung gilt), nicht möglich. `read()` prüft
  wie Pterodactyl; das Format von Pelican (`PLCN`) nimmt es nicht an.
- **Falle:** Die API schickt jedes Egg samt Skript, bei ein paar hundert mehr als 8 MB. `nests()` hält deshalb eine schlanke Liste zehn Minuten vor (`storage/game-eggs/`), auch für `/games`.
- **Falle:** PHP nimmt je Upload nur 20 Dateien an und lässt den Rest still weg. `eggs.js` macht aus vielen Dateien eine.
- In der App nur zum Ansehen. Abschaltbar mit `allow_games = 0`.
- Geprüft: `tests/update.sh` mit nachgebautem Pterodactyl (`tests/pterodactyl-stub.php`), im Browser mit echten Sammlungen von GitHub. **Nicht geprüft:** ein echtes Pterodactyl.

## Spieleserver mit SteamCMD

`/steam` (nur Administratoren, `Core\SteamManager`, `SteamCatalog`, `SteamController`, `SteamRepository`, Migration 070, `templates/steam/`): Spiele direkt von Valve, ohne Pterodactyl
und ohne Docker. Die Arbeit macht der root-Helfer `deploy/sernuvio-steam` (Auftrag über stdin, Vorgabe `/etc/sernuvio/steam.ini`, Stand `/var/lib/sernuvio/steam`, Daten `/var/lib/sernuvio-steam/<nr>`).

- **Je Server ein Systembenutzer** (`svsteam<nr>`) und ein Dienst (`sernuvio-steam-<nr>.service`) mit Grenzen für Arbeitsspeicher und Prozessor, der nur seinen Ordner schreiben kann.
  SteamCMD, das Spiel und der Dateizugriff laufen nie als root. Deshalb darf das Panel den Startbefehl bestimmen; der Helfer prüft nur die Form.
- **Anmeldung bei Steam nur anonym.** Zugangsdaten nie einbauen. Spiele, die ein Konto verlangen, und reine Windows-Server gehen nicht; der Helfer erkennt beides am Text von SteamCMD.
- **Einrichten:** Knopf (Auftrag `steam` an `sernuvio-update`, startet `install.sh --steam-only`), `--with-steam`, Web-Einrichtung (Vorgabe aus). `ACTION_STEAM` steht mit Absicht nicht in
  `UpdateManager::ACTIONS`; abschaltbar mit `allow_steam = 0`. Nur Debian und Ubuntu auf x86-64. SteamCMD ist nicht Open Source und wird deshalb nie mitgeliefert, nur geladen.
- **Neues Spiel:** Eintrag in `SteamCatalog::GAMES`. Ein Test prüft Platzhalter und Ports. `{port}` und `{port+1}` setzt der Helfer ein, weil er den Port vergibt.
- **`validate` nur bei der ersten Installation:** Es setzt mitgelieferte Dateien zurück, auch geänderte Einstellungen (`serverconfig.xml` bei 7 Days to Die).
- **Planer** (`SteamManager::tick()`): merkt sich jede Minute den Zustand (`storage/steam-state.json`, daraus der Hinweis `steam:<nr>` in `Alerts`) und aktualisiert zwischen 5 und 6 Uhr
  laufende Server mit `auto_update`.
- **API:** `/steam…` nur für Administratoren, ohne Einstellungen (Kennwörter). Benutzt von App und Home Assistant.
- **Firewall:** Der Helfer öffnet die Ports in ufw und merkt sich, was er selbst geöffnet hat; vorhandene Regeln bleiben. Mit firewalld geschieht nichts.
- Kennwörter liegen verschlüsselt in `settings`, stehen aber im Startbefehl und damit in der Prozessliste. Anders nehmen die meisten Spiele sie nicht an.
- **Grenzen:** nur der Server mit dem Panel, keine Sicherungen, keine Kundenkonten, keine Begrenzung des Speicherplatzes, kein Hochladen von Dateien.
- Geprüft: `bash tests/steam.sh` (nachgebaute Befehle, auch SteamCMD) und die Seiten im Browser. **Nicht geprüft:** ein echter Server, ein echter Download und der Start auch nur eines Spiels. App-Nummern
  und Startbefehle stammen aus offenen Egg-Sammlungen und aus dem Gedächtnis.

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
- Application-API-Schlüssel und Client-API-Schlüssel werden in Sernuvio unter `/games/connection` mit
  Panel-Adresse, Pterodactyl-Besitzer-ID und Standort hinterlegt. Der Client-Schlüssel muss zum
  eingetragenen Besitzerkonto gehören. Beide Schlüssel nach Möglichkeit auf die IP des
  Sernuvio-Hauptservers beschränken.

## Git

Von einem entfernten Repository holen und veröffentlichen. Bewusst kein Arbeitsplatz: kein Commit,
kein Push, keine Arbeitskopie im Dokumentenverzeichnis.

```
storage/git-clones/<website-id>/repo.git   nackter Klon, für die Webseite nicht erreichbar
<Zielverzeichnis>                          die veröffentlichten Dateien, ohne .git
```

Bis 0.24 lag der Klon neben dem Dokumentenverzeichnis; dort konnte die Webseite seine Einstellungen ändern, und Git startet daraus Programme als
Panel-Benutzer. Alte Klone werden nicht übernommen, sondern beim nächsten Auftrag neu geholt (`needsReclone()`).

Veröffentlicht wird mit `git --git-dir=… --work-tree=. checkout --force <commit> -- .` aus dem betretenen Zielordner (`SafeFiles::enter()`).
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

**Gesperrte Ordner:** Darf das Panel in einen Ordner nicht schreiben (die Webseite hält ihn etwa mit 0700 für sich), lässt `deploy()` ihn aus, wenn sich darin seit dem letzten
veröffentlichten Commit nichts geändert hat (`lockedFolders()`). Bis 0.36 galt dann jede Veröffentlichung als gescheitert, obwohl der Rest ankam, und `last_commit` blieb stehen. Hat sich darin etwas geändert, scheitert sie
weiterhin und nennt den Ordner. Rechte solcher Ordner nie von selbst lockern: Dort liegen oft Schlüssel.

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
`websites/show.php` mit Reitern für Dateien, Datenbanken und (bei aktiven Webseiten auf einem
Knoten) SSL, Sicherungen, Aufgaben, Git, Schutz und Weiterleitungen; Protokolle sind eine eigene
Seite. Was es auf Knoten noch nicht gibt (Zugänge, Verbrauch, Webserver, Synchronisierung,
Einstellungen), steht gesperrt in der Leiste. Der Router weist direkte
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

Beim Löschen räumt der Hosting-Server alles ab, was zur Webseite gehört (siehe „Webseite löschen"), danach entfernt das Hauptpanel
seinen Eintrag. Zertifikate, Sicherungen, Aufgaben, Protokolle, geschützte Verzeichnisse, Weiterleitungen und Git haben eigene
Cluster-Aufträge (nächste Abschnitte).

### Muster: Reiter, deren Arbeit auf dem Knoten geschieht

Zertifikate, Sicherungen und Aufgaben folgen demselben Bau. Wer einen weiteren Reiter auf den
Knoten bringt, baut ihn genauso:

1. **Knoten:** eine Klasse `Core\Hosted<Funktion>` mit `OPERATIONS` (Präfix je Funktion, etwa
   `backup-`) und `perform($site, $operation, $input)`. Sie tut, was der lokale Controller tut,
   ohne Oberfläche, und antwortet mit dem vollständigen Stand (`snapshot()`), damit die Oberfläche
   nach jedem Knopf ohne zweiten Abruf weiß, was gilt. Fehler als `RuntimeException` mit
   übersetztem Text — `HostingNodeController` macht daraus HTTP 409 mit der Meldung.
   Eingehängt in `HostingNodeController::apply()` nach der Prüfung, dass die Webseite lokal ist.
2. **Hauptpanel:** `normalize()` in derselben Klasse bringt die Antwort in die Form der lokalen
   Vorlage — feste Typen, unbekannte Werte auf harmlose Vorgaben, Kennungen, die im HTML landen,
   nur aus harmlosen Zeichen. Das schützt die Vorlage vor einem halben Rollout.
3. **Controller** `Controllers\Hosted<Funktion>Controller` mit `available()` (aktive Webseite,
   eingerichteter Knoten, Zugriff), `panel()` (kurze Geduld: 3 s / 12 s) und je Knopf eine
   Methode, die unter `ClusterHosting::lock()` einen Auftrag schickt und nach `?tab=<reiter>`
   zurückleitet. Routen unter `/websites/{id}/hosting/<funktion>`; die Klasse kommt in die
   Ausnahmeliste im `Router`, sonst antwortet er für entfernte Webseiten 404.
4. **Vorlage:** die lokale, mit einstellbarem Formularziel (`$actionBase` bei SSL, `$base` bei
   Sicherungen und Aufgaben, jeweils mit `??=` und der lokalen Vorgabe).
5. **Detailseite:** `HostedWebsiteController::detail()` trägt den Reiter in `remoteTabs` ein und
   lädt den Stand nur für den geöffneten Reiter. `show.php` kennt die Beschriftung in
   `$remoteLabels`, nimmt sie aus `$lockedTabs` heraus und hat einen eigenen Zweig im
   `tab-content`. Die Kachel bekommt `'url' => ($remoteTabs['<reiter>'] ?? false) ? … : null`.

### Sicherungen auf Hosting-Knoten

`Core\HostedBackups` (Aufträge `backup-status|create|restore|delete|schedule|chunk`),
`HostedBackupController`, Routen `/websites/{id}/hosting/backups…`. Recht: `FeatureAccess`
mit `backups`. Archive, `backups`/`backup_jobs` und der Zeitplan (`websites.backup_schedule`,
`backup_keep`) liegen in der Datenbank **des Knotens**; dessen Planer stößt fällige Sicherungen
selbst an. Die Arbeit macht `bin/backup.php` dort im Hintergrund.

- **Ohne E-Mail:** die Postfächer liegen am Hauptserver. `scope()` streicht `mail`, die Vorlage
  bekommt `withMail => false`.
- **Ohne zweite und entfernte Kopie:** Einstellungen des Knotens, nicht über diese Leitung
  (`offsite => false` blendet beide Karten aus). Beim Löschen räumt der Knoten trotzdem eine
  vorhandene Kopie mit weg.
- **Herunterladen in Stücken:** `backup-chunk` liefert ab `offset` bis zu `CHUNK` (6 MiB) roh,
  base64-kodiert rund 8 MiB, unter `ClusterHosting::MAX_MESSAGE`. Der Hauptserver schreibt die
  Stücke durch und hält dabei **nicht** `ClusterHosting::lock()` — ein großes Archiv braucht
  viele Abrufe, so lange sollen andere Aufträge nicht warten. Bricht ein Abruf mitten im
  Download ab, sind die Kopfzeilen schon gesendet; erkennbar ist der Abbruch dann an der
  `Content-Length`.
- Verwaltete SQLite-Dateien liegen außerhalb des Dokumentenverzeichnisses und sind (wie lokal)
  nicht im Archiv.

### Aufgaben auf Hosting-Knoten

`Core\HostedCron` (Aufträge `cron-status|store|update|toggle|run|delete|runs`),
`HostedCronController`, Routen `/websites/{id}/hosting/cron…`. Recht wie bei Dateien und
Datenbanken auf dem Knoten: Besitzer und Administratoren. Der Planer des Knotens führt aus.

- Webseiten auf Knoten sind isoliert, dort lehnt `CronManager::problem()` PHP-Skripte ab. Die
  Vorlage bekommt deshalb `onlyUrl => true` (`cron/form.php` zeigt dann nur Adressen), und der
  Controller schickt immer `type = url`.
- **Paketgrenze:** prüft der Hauptserver vor `cron-store` mit
  `PlanManager::withQuota($site, 'tasks', <Aufgaben dieser Webseite auf dem Knoten> + 1)`. Aufgaben
  **anderer** entfernter Webseiten desselben Kontos zählt die Paketsumme noch nicht mit
  (`PlanRepository::usageForUser()` zählt nur lokale Zeilen). Die Grenze je Webseite aus
  `cron.max_tasks_per_website` prüft der Knoten.
- Der Verlauf einer Aufgabe ist eine eigene Seite (`cron/runs.php` mit `$base` und `$back`),
  Ausgabe je Lauf höchstens 20 000 Zeichen (das Ende).

### Protokolle auf Hosting-Knoten

`Core\HostedLogs` (Aufträge `log-index|read|clear|stats|chunk`), `HostedLogController`, Routen
`/websites/{id}/hosting/logs…`. Dieselben Seiten wie lokal (`logs/index.php`, `logs/stats.php`,
jeweils mit `$base`). Recht: Besitzer und Administratoren. Der Pfad kommt nie aus dem Auftrag,
nur der Schlüssel aus `logs.files`; eine gedrehte Kopie muss in der Liste des Ordners stehen
(`LogManager::rotated()`), heruntergeladen wird sie in Stücken wie die Sicherungen.

- **Takt:** mindestens 5 Sekunden (`HostedLogController::MIN_POLL`), jeder Abruf ist ein Auftrag.
  `tail` gibt die Sitzung vor dem Abruf frei (`session_write_close()`), sonst stünden andere
  Seiten derselben Sitzung so lange.
- **Ohne globale Sperre:** `HostingNodeController::receive()` nimmt die reinen Leseabrufe
  `log-index`, `log-read`, `log-stats`, `log-chunk` und `backup-chunk` wie das Terminal von
  `ClusterHosting::lock()` aus. Sonst stünde das Nachladen hinter jeder Zertifikatsprüfung.
- Die gültigen Schlüssel prüft auch der Hauptserver (`normalizeIndex()`) gegen **seine**
  `logs.files`. Haupt- und Knotenkonfiguration müssen darin übereinstimmen (Vorgabe in
  `config/app.php`).

### Geschützte Verzeichnisse und Weiterleitungen auf Hosting-Knoten

`Core\HostedProtection` (Aufträge `protect-status|store|realm|delete|user-add|user-password|user-delete`)
und `Core\HostedRouting` (`routing-status|redirect-add|redirect-delete|hotlink|error-page|error-page-delete`),
beide auf der Hauptseite über `HostedRulesController`. Reiter **Schutz** (Recht `protection` wie
lokal) und **Weiterleitungen und Hotlink-Schutz** (nur Administratoren, die Routen tragen
`admin: true` wie lokal; auf Knoten ein eigener Reiter, weil der Webserver-Reiter dort fehlt).

- Gehasht wird auf dem Knoten. Das Passwort reist im Klartext durch die signierte, an den
  TLS-Schlüssel gebundene Leitung; Hashes reisen nie zurück (`snapshot()` liefert je Benutzer nur
  Kennung und Name, ein Test prüft das).
- Jede Änderung schreibt den Server-Block des Knotens neu (`HostedProtection::applyVhost()`, von
  beiden benutzt) und hält dafür `CmsInstaller::lockWebsite()`. Scheitert das Anwenden, ist die
  Änderung trotzdem gespeichert: die Antwort trägt dann `warning`, das Hauptpanel zeigt es als
  Fehler. Löscht man den letzten Benutzer, hebt der Knoten den Schutz auf und meldet das in `notice`.
- `routing-status` gibt Zahlen ausdrücklich als Zahlen zurück; JSON macht die Schlüssel 404/503
  der Fehlerseiten zu Text, `HostedRouting::normalize()` holt sie wieder unter die Zahl.

### Git auf Hosting-Knoten

`Core\HostedGit` (Aufträge `git-status|save|key|probe|queue|webhook-secret|composer|delete|webhook`),
`HostedGitController`, Routen `/websites/{id}/hosting/git…`, Recht `FeatureAccess` mit `git`.
Was die Knöpfe tun, steht für lokal und Knoten an **einer** Stelle: `Core\GitActions` (siehe
„Gemeinsame Bausteine"). Klon, Zugangsdaten, Webhook-Geheimnis und `bin/git-worker.php` laufen
auf dem Knoten; Geheimnisse reisen nie zurück (der Stand sagt nur `has_secret`/`has_webhook`).

**Isolation.** Die Sorge war, dass Git Dateien unter dem falschen Konto ablegt. Gelöst über den
Aufbau, den `sernuvio-site-isolation` ohnehin anlegt: das Jail ist `02770` mit Gruppe der Webseite
und Standard-ACL (`d:u:<panel>:rwx`, `d:u:<web>:r-x`, `d:g::rwx`). Was der Panel-Benutzer dort
schreibt, bekommt Gruppe und ACL der Webseite; PHP der Webseite darf es ändern, der Webserver
lesen. `Hosting::shareTree()` setzt danach für isolierte Pfade nur die Modi (`02770`/`0660`).
Genauso schreibt schon der Dateimanager auf Knoten. Geändert wurde in `GitManager`:

- `repoDir()`: `storage/git-clones/<website-id>/repo.git`, inzwischen für alle Webseiten.
  `cloneRoot()` ist die Ablage; `removeClone()` löscht nur darin.
- `targetBase()`: wo ein eigenes Ziel liegen darf — isoliert das Jail, sonst der Ordner der
  Webseite. `isAllowedTarget()` lässt isoliert nur das Jail und Unterordner zu (kein `/../`).
  Die Vorlage zeigt `targetBase()` als Hinweis (`websiteDir` in `git/panel.php`).

**Webhook.** Der Git-Dienst ruft den Hauptserver: `/hooks/git/site/{website-id}`
(`GitWebhookController::receiveHosted()`, ohne Anmeldung und CSRF wie `/hooks/git/{id}`). Der
Hauptserver prüft nur, was ohne Geheimnis geht — Webseite auf einem Knoten, höchstens 1 MiB, Form
`sha256=<64 hex>` — und reicht Text (base64), Signatur und Ereignis als `git-webhook` weiter. Der
Knoten prüft die Signatur mit seinem Geheimnis (`GitWebhook::handle()`, dieselbe Auswertung wie
lokal) und antwortet mit Status und kurzem Text; der Hauptserver gibt beides an den Git-Dienst
zurück (nur `[a-z ]`, sonst `node error`; Knoten weg: 502). Die Adresse in der Meldung beim
Einrichten baut der Hauptserver (`HostedGitController::webhookUrl()`) und schickt sie mit: nur er
kennt seine öffentliche Adresse (`app.url`). Geprüft mit dem Entwicklungsserver: falsche Form 403,
Webseite nicht auf einem Knoten 404, Knoten nicht erreichbar 502; lokal gültig 409 (nicht
geklont), ping 200, falsche Signatur 403.

Offen: Ein Webhook-Aufruf ohne gültige Signatur kostet den Hauptserver trotzdem einen Auftrag an
den Knoten (die Formprüfung filtert nur grobe Fehlaufrufe); ein Ratenlimit je Webseite wäre der
nächste Schritt.

Geprüft für Sicherungen, Aufgaben, Protokolle, Schutz, Weiterleitungen und Git: Syntax, `tests/run.php` (Normalisierung, Routen, Leitung,
Vorlagen), Vorlagen mit nachgebauten Knotenantworten gerendert. **Ungetestet gegen einen echten
Knoten**, insbesondere Einspielen auf isolierten Webseiten (Dateirechte nach dem Entpacken).

### Zertifikate auf Hosting-Knoten

Seit dem 3. Dezember 2026 hat eine **aktive** Webseite auf einem Hosting-Knoten den Reiter
**SSL** im Hauptpanel. Vorher war er gesperrt, und Kundenwebseiten auf Knoten blieben ohne HTTPS.

**Wo was passiert.** certbot, `sernuvio-cert`, die Auftragsdateien und die Statusdateien bleiben
auf dem Knoten, bei der Webseite. Das Hauptpanel hält keinen eigenen Zertifikatsstand; es fragt
bei jedem Aufruf des Reiters nach. Dadurch erneuert certbot auf dem Knoten auch dann, wenn der
Hauptserver gerade nicht erreichbar ist.

- **Knoten:** `Core\HostedCertificates::perform()` nimmt die Aufträge `cert-status`, `cert-check`,
  `cert-prepare`, `cert-request`, `cert-renew` und `cert-activate` an (`OPERATIONS`). Eingehängt in
  `HostingNodeController::apply()` nach der Prüfung, dass die Webseite lokal ist; schreibende
  Aufträge halten zusätzlich `CmsInstaller::lockWebsite()`. Jede Antwort ist der vollständige
  Stand (`snapshot()`): Zertifikat, benötigte Namen, Abdeckung, letzte fünf Aufträge mit dem
  **Ende** des Protokolls (höchstens `LOG_LIMIT` Zeichen), Vorbedingungen, `ssl_enabled` und bei
  `cert-check`/`cert-request` das Prüfergebnis. `activate` folgt `CertController::activate`:
  erst schreiben und anwenden, dann speichern, bei Fehler die alte Datei zurück und neu anwenden.
  `cert-request` legt bei gescheiterter HTTP-Prüfung **keinen** Auftrag an, antwortet aber ohne
  Fehler mit dem Prüfergebnis — die Oberfläche zeigt dann `cert.check_failed` und die Liste.
- **Hauptpanel:** `HostedCertController`, Routen `/websites/{id}/hosting/ssl/{check|prepare|request|renew|activate}`.
  Der Router lässt diese Klasse wie `HostedWebsiteController` für entfernte Webseiten durch.
  `available()` verlangt aktive Webseite, eingerichteten Knoten und `FeatureAccess::onWebsite(…, 'tls')`;
  schreibende Routen zusätzlich `canOperate(…, 'tls')`, sonst 404. Die Antwort des Knotens geht
  immer durch `HostedCertificates::normalize()`: feste Typen, unbekannte Zustände auf harmlose
  Vorgaben, Auftragskennung nur `[A-Za-z0-9-]` (sie wird zur Element-Kennung im HTML). Das
  Prüfergebnis liegt 15 Minuten in `$_SESSION['hosted_acme_check']`.
- **Vorlage:** `templates/ssl/panel.php` ist dieselbe wie lokal. Neu ist `$actionBase` für die
  Formularziele (Vorgabe `/websites/{id}/ssl`). `show.php` übergibt die Werte des Knotens für
  `ssl_enabled`, `vhost_managed` und `document_root` und setzt `dnsReady` auf false. Der Reiter ist
  ein Link (`?tab=ssl`) wie Dateien und Datenbanken; der Stand wird nur dann beim Knoten erfragt,
  mit kurzer Geduld (3 s Verbindung, 12 s gesamt), damit ein abgeschalteter Knoten die Seite nicht
  aufhält. Ist er nicht erreichbar, steht die Meldung im Reiter.
- **`websites.ssl_enabled` im Hauptpanel** wird nur nachgezogen, und nur zum Einschalten
  (`syncFlag()`): Liste und Kopfzeile verlinken danach auf https. Ausgeschaltet wird über diesen Weg nie.

Nicht enthalten: Wildcard per DNS-01 (der Prüfeintrag müsste in den PowerDNS des Hauptservers, der
Hook auf dem Knoten spricht nur seinen eigenen), Meldungen über ablaufende Zertifikate im
Hauptpanel (`NotificationManager::checkCertificates()` sieht für entfernte Webseiten keine
Statusdatei und überspringt sie; der Knoten meldet nur mit eigenen SMTP-Einstellungen).
Geprüft: Syntax, `tests/run.php` (Normalisierung, Routen, Leitung, Vorlage), die Vorlage mit
einer nachgebauten Knotenantwort gerendert. **Ungetestet gegen einen echten Knoten** und gegen
Let's Encrypt.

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

**Benutzer → Pakete** (nur für Administratoren): Liste, Anlegen über einen Knopf,
Bearbeiten auf einer eigenen Seite, Löschen mit getipptem Namen — an einem Paket hängen Konten,
und ein Fehlgriff in einer Liste gleichartiger Zeilen ist zu leicht. Zugewiesen wird auf der
Seite des Benutzers; dort stehen auch die Balken und die Webseiten des Kontos.

Die Migration legt **Premium 1, 2 und 3** als Startpunkt an. Sie sind frei umbenennbar, änderbar
und löschbar; wer eigene Stufen will, legt sie in der Oberfläche an.

## Kunden über die API, Sperren und WHMCS

`Core\Customers` (Migration 076) ist die eine Stelle, an der Konten von Kunden entstehen, gesperrt und gelöscht werden: für die Oberfläche, die API (`/plans`, `/customers…`, `POST /websites`) und das
WHMCS-Modul (`resources/whmcs/sernuvio`, Anleitung `docs/whmcs.md`).

- **Sperren** hält die Webseiten an (`suspended_by_account` merkt welche), beendet Sitzungen und API-Schlüssel und gibt den Postfächern ein Kennwort, das niemand kennt; Mails kommen weiter an.
- **Löschen über die API** verlangt die E-Mail-Adresse des Kunden, mit `purge` gehen seine Webseiten mit.
- **Anmeldelink** (`login_links`): einmal gültig, nur als Hash gespeichert, nie für Administratoren.
- Das Modul heftet auf Wunsch das Zertifikat des Panels an. Geprüft mit nachgebautem WHMCS gegen ein echtes Panel, **nicht mit einem echten WHMCS**.

## Feste Grenzen je Webseite

`Core\SiteLimits` (Migration 077): Prozessor und Arbeitsspeicher als systemd-Slice `sernuvio-<konto>.slice` (PHP, Node.js, Laravel; Docker hat eigene Grenzen), Speicherplatz als Gruppen-Quota des
Dateisystems. Nur für getrennte Webseiten. NULL heißt: aus dem Paket, 0: keine Grenze.

- `deploy/disk-quota.sh` richtet die Quota auf ext4 ein (neue Server von selbst, vorhandene mit `--with-disk-quota`), sichert vorher `/etc/fstab`. Ob sie gilt, sagt `/etc/sernuvio/disk-quota`.
- `tick()` im Planer übergibt nur, was sich geändert hat (`limits_applied`).

## PostgreSQL

`Core\Postgres` (Migration 078, `site_postgres`, `deploy/postgres.sh`, `--with-postgres`, Vorgabe aus): je Webseite Datenbanken mit gleichnamiger Rolle, für Administratoren und den Besitzer.

- Bedient über `psql`, damit das PHP des Panels keine Erweiterung braucht. Die Verwaltungsrolle ist **kein Superuser**.
- **Fremde SQL-Dateien** laufen als Rolle der Datenbank und hinter `\restrict` (`guard()`), sonst startete `\!` Programme als Panel-Benutzer. Ein psql, das das nicht kennt, lehnt ab.
- In den Sicherungen (Webseite und ganzer Server) dabei. **Nicht:** Kopieren, Umzug zwischen Servern, Hosting-Server, Auswahl einzelner Datenbanken beim Zurückspielen.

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

Einige Funktionen sind deshalb bedienbar geworden. Sie stehen in
`FeatureAccess::OPERABLE`, zuerst: `php`, `tls`, `protection`, `git`, `backups`,
`login_server`. Die Schranke ist nicht gefallen, sie ist **umgezogen**: von
der Route in den Controller, wo beides bekannt ist — wer fragt und worüber.
`FeatureAccess::canOperate($website, $feature)` prüft Eigentum **und**
Freischaltung **und** ob die Funktion überhaupt für Kunden gebaut ist; sie ist
in jedem der sechs Controller die erste Zeile nach dem Laden der Webseite.

`mirror` bleibt bewusst nur zum Ansehen: Die Spiegelung richtet sich auf andere
Server. `credentials` ist seit 0.31 bedienbar, aber nur für die Konten des
FTP-Dienstes: Das sind keine Konten auf dem Wirt, und sie enden im Ordner der
Webseite. Eingetragene Serverkonten ändert weiterhin nur ein Administrator.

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
Besitzer **alle** Zugänge seiner Webseiten, sonst nur die ihm ausdrücklich zugewiesenen. FTP- und SFTP-Konten legt er damit selbst an.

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
- Fail2ban sperrt die Netze von WireGuard und Tailscale nicht (`hd_vpn_netze`), sonst sperrte sich der Betreiber
  mit Tippfehlern über das VPN aus.
- **rpcbind** (`hd_rpcbind`): Port 111 wird nie freigegeben. Der Dienst wird abgeschaltet und eine
  frühere Freigabe 111/tcp entfernt, außer NFS (Server, Einhängung, fstab) oder ein anderes
  RPC-Programm braucht ihn.
- **SSH absichern** (`deploy/sernuvio-ssh`, nach `/usr/local/sbin`): `--keys-only`/`--keys-off` (nur mit
  Schlüssel) und `--close`/`--open` (nur über WireGuard oder Tailscale, nur mit ufw). Bedient aus drei
  Stellen: Kommandozeile, `install.sh` (`--ssh-keys-only`, `--ssh-vpn-only`, `--ssh-include-sftp`; ohne
  Schalter eine Frage mit Vorgabe Nein, mit `--yes` keine) und Oberfläche (`/settings/system/ssh`,
  `SshController`, `Core\SshGuard`, Auftrag als ein Wort in `SERNUVIO_SSH`).
  - **Beweis oder Probe.** Sofort gilt eine Änderung nur, wenn die laufende Sitzung selbst beweist, dass
    man noch hereinkommt (läuft über das VPN bzw. laut Journal mit Schlüssel angemeldet). Sonst gilt sie
    10 Minuten auf Probe (Rückgabe 3), aus der Oberfläche immer. `--confirm` verlangt eine offene
    SSH-Sitzung **mit Terminal**, deren Verbindung nach der Änderung begann (bei VPN: darüber).
    Verbindungen zwischen Servern des Verbunds haben kein Terminal und zählen nicht.
  - Die Rücknahme ist `/etc/cron.d/sernuvio-ssh` (jede Minute `--tick`, eigener PATH, weil cron `/usr/sbin`
    nicht kennt). Sie steht, **bevor** etwas geändert wird, und übersteht einen Neustart; ohne laufenden
    cron wird nichts geändert. Stand der Probe: `/etc/sernuvio/ssh-probe`. Nur eine Probe zugleich.
  - Folge: `install.sh --yes --ssh-keys-only` ohne Schlüssel-Sitzung nimmt sich ohne `--confirm` zurück.
  - Lockern (`open`, `keys-off`) verlangt in der Oberfläche das eigene Passwort, `undo` nicht.
  - VPN: Autostart und von ufw gefiltertes IPv6 sind Pflicht; der WireGuard-Port (UDP) wird freigegeben,
    sonst käme nach einem Neustart niemand mehr ins VPN. Eigene ufw-Regeln (Kommentar `sernuvio-ssh`)
    stehen ganz oben: spätere Freigaben für SSH, auch aus der Oberfläche, geben Administratoren solange
    keinen Zugang von außen (Hinweis auf der Firewall-Seite).
  - Marke `/etc/sernuvio/ssh-vpn`: `install.sh` gibt SSH bei `mode=full` nicht frei und setzt die Regeln erneut.
    Scheitert das, wird SSH wieder geöffnet (lieber offen als ausgesperrt) und gemeldet.
  - **Kunden-SFTP läuft über denselben Port** und geht deshalb weiter. `--close` wählt selbst (`mode` in der Marke):
    - `sftp`, sobald eine Webseite SFTP-Schlüssel hat: Der Port bleibt offen, aber sshd lässt über jede andere
      Adresse des Servers als die im VPN nur die Gruppe `sernuvio-sftp` herein
      (`/etc/ssh/sshd_config.d/11-sernuvio-vpn.conf`, `Match LocalAddress *,!<VPN-Adresse>` mit `AllowGroups`).
      Vor dem Neuladen prüft `sftp_regel_wirksam` die wirksamen Werte von außen und über das VPN und
      dass ein Webseiten-Konto im Chroot landet. ufw sperrt die VPN-Adresse auf anderen Schnittstellen.
      `/etc/cron.d/sernuvio-ssh-vpn` übernimmt alle fünf Minuten eine geänderte VPN-Adresse.
    - `full` ohne SFTP-Zugänge oder mit `--include-sftp`: Der Port ist von außen zu. Kommen später
      Zugänge dazu, zeigt die Oberfläche das an; `--allow-sftp` stellt auf `sftp` um.
  - **Falle:** Mit `Match LocalAddress` brauchen Aufrufe von `sshd -T -C …` auch `laddr=…`, manche
    OpenSSH-Versionen brechen sonst ab. `expectedSshPolicy()` in `sernuvio-site-isolation` gibt es deshalb mit.
  - Andere SSH-Konten (Einträge vom Typ `ssh` unter Zugänge) trifft beides. Die Oberfläche nennt sie vorher
    (`SshGuard::affectedAccounts()`), ebenso betroffen sind `rollout.sh` und Verwaltungsprogramme.
    FTP läuft über eigene Ports und bleibt unberührt.
  - **Hinterlegte Schlüssel** (`--keys`, `--key-remove KONTO KENNUNG`; Karte auf derselben Seite, Entfernen verlangt
    das eigene Passwort): root und Konten mit Anmelde-Shell, ohne die SFTP-Konten der Webseiten, mit letzter
    Anmeldung laut Journal. Entfernbar ist ein Schlüssel nur, wenn ein **anderer** bewährt ist: laut Journal
    schon benutzt, bei root oder einem Konto in sudo/wheel/admin, ohne Einschränkung (`command=`, `from=`).
    Derselbe Schlüssel an zwei Konten zählt nicht als zweiter. Ordner fremder Konten liest und schreibt der
    Helfer nur mit deren Rechten (`runuser`), sonst führte eine Verknüpfung root auf fremde Dateien.
    Entferntes steht in `/etc/sernuvio/ssh-entfernte-schluessel`. Während einer Probe geht Entfernen nicht.
  - Die Seite gilt nur für den Server, auf dem das Panel läuft; auf Knoten die Kommandozeile benutzen.
  - Neue Fehlerkennung im Helfer: auch in `SshGuard::ERRORS` und den drei Sprachdateien (ein Test prüft das).
  - Test: `bash tests/ssh.sh` (nachgebaute Befehle, die sshd-Regeln zusätzlich mit dem echten sshd). Auf einem echten Server ungetestet.

## VPN für Administratoren

`/settings/system/vpn` (`VpnController`, `Core\AdminVpn`, root-Helfer `deploy/sernuvio-vpn`, Auftrag in `SERNUVIO_VPN`):
nimmt Geräte eines Administrators in das WireGuard-Netz des Verbunds auf. Nur vom Hauptserver aus, die anderen
Server brauchen keine Änderung.

- **Eigene Schnittstelle `wg-admin`** (UDP 51871, Dienst `wg-quick@wg-admin`, läuft nur mit mindestens einem Gerät). Das Netz der Server
  wird gelesen, nie geändert: Der Helfer sucht die WireGuard-Schnittstelle, über die ein Eintrag aus `sync_servers`
  erreichbar ist. Zu den anderen Servern geht es per NAT; dort erscheinen Geräte mit der VPN-Adresse des Hauptservers.
- **Weitergeleitet wird nur** von `wg-admin` in dieses Netz (iptables-Kette `SERNUVIO-VPN`), nie ins Internet, nie zwischen Geräten.
  War die Weiterleitung der Server-Schnittstelle vorher aus, bleibt sie für die übrigen Server durch eine eigene Regel zu.
- **Privater Schlüssel:** entsteht im Panel (sodium), steht einmal in der Antwort (Datei und QR-Code), wird nirgends abgelegt.
  Mit eigenem öffentlichen Schlüssel sieht ihn das Panel nie. Deshalb nach dem Anlegen keine Weiterleitung mit Flash.
- Aufnehmen verlangt das eigene Passwort. `AdminVpn::prune()` (Planer, jede Minute) entfernt Geräte gelöschter Konten und von
  Konten ohne Administratorrolle.
- `sernuvio-ssh` zählt `wg-admin` nicht als VPN, gibt SSH darüber aber frei, wenn SSH auf das VPN beschränkt ist.
- Grenzen: nur IPv4, nicht mit firewalld, höchstens 50 Geräte. Im HA-Verbund gilt es nur auf dem Knoten, auf dem es eingerichtet wurde.
  Nicht in der App: Ein App-Schlüssel soll keinen Zugang zum Servernetz ausstellen.
- `Core\QrCode`: QR-Code als SVG ohne Fremdbibliothek (Bytes, Stufe L, bis Version 20), gegengelesen mit dem Leser von macOS.
- Test: `bash tests/vpn.sh` (nachgebaute Befehle). **Auf einem echten Server mit WireGuard ungetestet.**

## Einstellungen in der Oberfläche

`/settings` ist der Einstieg und verlinkt alle Einstellungsseiten (`Core\SettingsSearch::PAGES`; neue Seiten dort eintragen).
Die Suche darüber findet Seiten, jeden Wert unter „Betrieb“ und die Karten von „Mein Konto“; weitere Suchwörter stehen je Sprache unter `settings.words.<adresse mit Punkten>`. app.js filtert beim Tippen, ohne JavaScript
liefert `?q=` dasselbe. Nicht in der App. **Server → Systemprüfung** zeigt nur noch die Systemprüfung.

**Betrieb** (`/settings/options`, `OptionsController`, `Core\PanelOptions`): rund 80 Werte aus `config/app.php`.

- **Die Datei bleibt die Vorgabe.** In `panel_settings` steht unter `option.<schlüssel>` nur, was abweicht.
  `App::init()` legt die Abweichungen über die Datei (`App::reloadOptions()`), `App::config()` liefert danach für
  Oberfläche, Planer und Arbeiter denselben Wert; `App::fileConfig()` die Vorgabe. Eine gesetzte
  Umgebungsvariable (`env` in der Liste) sperrt das Feld, ebenso ein Wert in der Datei, der sich nicht abbilden lässt.
- **Neuer Eintrag:** Zeile in `PanelOptions::GROUPS`, Texte `options.<schlüssel>` (und `_hint`) in allen Sprachen.
  Tests vergleichen die Vorgabe mit `config/app.php` und prüfen, dass der Schlüssel gelesen wird.
- **Nicht aufnehmen:** Pfade, Befehle, Programme, Benutzer, Zugangsdaten und Schalter, die einen Schutz aufheben
  (`trust_forwarded_for`, `allow_plain`, `csp`, `no_sandbox` …). Darüber käme ein übernommenes Admin-Konto auf den
  Server; ein Test weist solche Namen ab. Werte werden beim Speichern **und** beim Laden geprüft.
- `cookie_secure` und HSTS lassen sich nur über HTTPS einschalten (sonst Aussperrung). Rückweg:
  `php bin/settings.php --reset auth.cookie_secure`.
- Verbunden wird beim Start nur, wenn die Datenbankdatei existiert (`Database::exists()`): sonst entstünde auf dem
  passiven Knoten eines Verbunds eine leere Datenbank.
- Die Werte gelten je Server. Hosting-Knoten haben ihre eigenen (dort `bin/settings.php`); eine Verteilung vom
  Hauptserver gibt es nicht.

**Angriffsschutz und Sicherheitsupdates** (`/settings/protection`, `ProtectController`, `Core\ServerProtect`, root-Helfer
`deploy/sernuvio-protect`, Auftrag in `SERNUVIO_PROTECT`): gesperrte Adressen je Jail ansehen und freigeben,
Versuche/Zeitraum/Dauer/Ausnahmen von Fail2ban, automatische Sicherheitsupdates an und aus (aus nur mit eigenem Passwort).

- Zeiten aus fester Liste, 3–20 Versuche, Ausnahmen höchstens /16 bzw. /48. Jails, Filter und Aktionen kann er nicht ändern.
- Schreibt `/etc/fail2ban/jail.d/sernuvio-panel.local`; `.local` gewinnt gegen `sernuvio.conf` aus `install.sh`. `ignoreip`
  wird dabei ersetzt, deshalb stehen die Ausnahmen aus `install.sh` (Loopback, VPN) mit darin; `hd_fail2ban` ruft
  dafür `--refresh` auf. Eigene Werte einzelner Jails (`sernuvio-panel` 10 Versuche, `recidive`) bleiben. Erst
  `fail2ban-client -t`, dann neu laden; bei Fehler kommt der vorige Stand zurück.
- Abgeschaltete Updates merkt sich `/etc/sernuvio/auto-updates-off`, sonst schaltete `install.sh` sie wieder ein.
- Wird ein Neustart nötig, meldet `checkSecurity()` das einmal je Anlass. Neu gestartet wird nie von selbst.
- Test: `bash tests/protect.sh` mit nachgebautem Fail2ban. Auf einem echten Server ungetestet.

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
- **SSH nur mit Schlüssel oder nur über VPN:** `deploy/sernuvio-ssh`, siehe „Serverschutz". Schreibt
  `/etc/ssh/sshd_config.d/10-sernuvio.conf` (`PermitRootLogin prohibit-password`, `PasswordAuthentication no`),
  nur wenn ein Schlüssel hinterlegt ist, und prüft danach die **wirksamen** Werte (`sshd -T -C` für root
  von einer fremden Adresse), nicht nur `sshd -t`. 10-…, weil sshd den ersten Wert nimmt und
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

### Mail: Absender, Sendelimit, Warteschlange

- **Absender:** `sernuvio-mail` schreibt `/etc/postfix/sernuvio_sender_login` (`absender()`, rein, getestet); für angemeldete Absender gilt `reject_authenticated_sender_login_mismatch`. Ein Postfach sendet nur mit seiner Adresse, seinen
  Aliassen und denen weitergeleiteter Domains. `mail_accounts.send_any` erlaubt jede Adresse der eigenen Domain. Geprüft wird der Umschlagabsender, **nicht** die Zeile `From:`.
- **Sendelimit:** `sernuvio-mail-policy`, von Postfix über `spawn` als `sernuvio-mailpol` gestartet, zählt Empfänger je Postfach und Stunde. Vorgabe `mail.send_limit` (200), je Postfach `send_limit` (NULL = Vorgabe, 0 = keine),
  nur vom Administrator änderbar. Bei einem Fehler lässt er durch.
- **Warteschlange:** `/mail/queue`, nur Administratoren. `absichern()` läuft bei jedem Abgleich und trägt fehlende Einstellungen nach, damit es ohne `install.sh` wirkt.
- Erreicht ein Postfach die Grenze, gibt es einen Eintrag in `Alerts` und eine Benachrichtigung. Geprüft mit echtem Postfix (`tests/real.sh`), für angemeldete Postfächer nur nachgebaut.

### Mails aus Webseiten

- `mail()` läuft über `/usr/local/bin/sernuvio-sendmail`, das sich per SMTP bei Postfix meldet. So kennt `sernuvio-mail-policy` das Systemkonto (`web:<konto>`) und zählt Empfänger je Stunde; Vorgabe `mail.web_limit` (200), 0 = keine.
  Webseiten ohne eigenes Konto teilen sich eine Grenze. Das echte sendmail ginge in isolierten Diensten ohnehin nicht (`NoNewPrivileges`).
- `sernuvio-mail-guard` (iptables, eigener Dienst) sperrt Port 25 nach außen für alle außer Postfix, root und Panel. 587 und 465 bleiben frei. `sernuvio-mail-guard --off` nimmt das zurück.
- Wer verschickt, steht auf `/mail/queue`; an der Grenze gibt es einen Eintrag in `Alerts`.

### Mailprotokoll und automatische Einrichtung

- **`/mail/log`**: Was wurde aus einer Mail? Der Helfer (`log` in `sernuvio-mail`) liest das Postfix-Protokoll und gibt nur Zeit, Absender, Empfänger, Ergebnis und Grund heraus, Kunden nur für ihre Domains.
- **Einrichtung** (`Core\MailSetup`): Thunderbird und Outlook holen feste Dateien von der Webseite der Domain (`/.well-known/autoconfig/mail/config-v1.1.xml`, `/autodiscover/autodiscover.xml`; Zeilen in beiden
  vHost-Vorlagen und in der Positivliste), dazu SRV-Einträge aus den DNS-Vorlagen. Für iPhone und Mac gibt es ein Profil je Postfach zum Herunterladen. Nie mit Kennwort.
- Outlook verlangt dafür HTTPS mit gültigem Zertifikat. Nicht mit echten Mailprogrammen geprüft.

### Aussehen des Webmail

`deploy/roundcube-skin.php` ersetzt im CSS des Skins Elastic die festen Farben durch Variablen und hängt `roundcube-skin.css` an; das Original bleibt als `*.orig` liegen, also beliebig oft. Läuft beim Einrichten und bei jedem Update.

- Die Farben des gewählten Themes kommen aus `/webmail-theme.css` (ohne Anmeldung, `Themes::webmail()`). Ein Test prüft, dass jede benutzte Variable geliefert wird.
- Elastic nimmt denselben Grauton als Schrift (hell) und als Fläche (dunkel). Deshalb wird nach Eigenschaft ersetzt, nicht blind.
- Hell oder dunkel wählt jeder im Webmail selbst. Geprüft mit Roundcube 1.6.12 und nachgebautem IMAP, im Betrieb läuft 1.7.

### Kennwort und Filter im Webmail

Wer nur ein Postfach hat, kommt nicht ins Panel. In Roundcube ändert er unter „Einstellungen“ Kennwort, Filter und Abwesenheit selbst.

- **Kennwort:** Der Treiber `deploy/roundcube-password.php` ruft `POST /mail/password` der Oberfläche auf (`MailboxPasswordController`, ohne Anmeldung, geprüft wird das bisherige Kennwort). Roundcube bekommt
  dafür keinen Zugriff auf Datenbank oder root-Helfer. Fehlversuche zählen je Postfach (`mailbox:<adresse>`), nicht je Adresse: Alle Anfragen kommen vom Server selbst.
- **Filter:** `dovecot-managesieved`, nur auf 127.0.0.1:4190. Kunden dürfen keine Programme starten (`vnd.dovecot.pipe` gilt nur für die Skripte des Servers).
- **Falle:** Debian 13 öffnet für die Filter zusätzlich den veralteten Port 2000 auf allen Adressen (`20-managesieve.conf`). `deploy/sieve-port.sh` schließt ihn beim Einrichten und bei jedem Update
  und nimmt die Freigabe in ufw zurück, die der Serverschutz dafür angelegt hatte. Test: `bash tests/sieve-port.sh`.
- **Die Abwesenheitsnotiz aus dem Panel** liegt deshalb getrennt als `sernuvio-vacation.sieve` und läuft vor den eigenen Filtern. Vorher hätte sie `active.sieve` überschrieben.
- Kommt nur mit `install.sh` („Reparieren“) auf bestehende Server, ein Update allein genügt nicht.
- Eigene Filter sind in der Sicherung des ganzen Servers, nicht in der einer Webseite.
- Geprüft mit `tests/real.sh` (Ubuntu 24.04, Dovecot 2.3). Dovecot 2.4 (Debian 13) ungeprüft.

### Alte Mails von einem anderen Anbieter

„Alte Mails übernehmen“ je Postfach: `sernuvio-mail` startet `sernuvio-mail-fetch` als eigene Einheit. Es holt über IMAP (nur 993 oder 143 mit STARTTLS, Zertifikat wird geprüft, nur öffentliche Adressen) und
legt die Mails direkt ins Maildir. Der Teil im Netz läuft als `vmail`.

- Das Kennwort steht nur in einer Datei in `/run`, die als Erstes gelöscht wird, nie in Datenbank oder Argumenten.
- Wiederholbar: Je Ordner sind die geholten UIDs vermerkt (`/var/lib/sernuvio/mail-fetch`). Nummeriert der Anbieter neu, bricht es ab, statt zu verdoppeln.
- Microsoft lässt Anmeldung mit Kennwort nicht zu. Private Adressen erlaubt die Datei `/etc/sernuvio/mail-fetch-private`.

### Kalender und Kontakte

Radicale (`deploy/calendar.sh`, Dienst `sernuvio-dav`, 127.0.0.1:5232), Anmeldung mit Adresse und Kennwort des Postfachs (`sernuvio_radicale.py` fragt Dovecot). Abschaltbar mit `--without-calendar`.

- Erreichbar unter `https://<Mail-Domain>/.well-known/dav/` der Webseite, also mit deren Zertifikat; ohne HTTPS bleibt es aus (`MailSetup::dav()`). Geräte finden es über `/.well-known/caldav` selbst.
- Die Drosselung sitzt im Anmeldemodul, weil Dovecot immer nur 127.0.0.1 sieht.
- Beim ersten Anmelden entstehen ein Kalender und ein Adressbuch. Ein gelöschtes Postfach nimmt sie mit.

### Dovecot 2.4 (Debian 13)

Debian setzt dort `mail_inbox_path = /var/mail/%{user}` und für `lmtp` `auth_username_format = %{user | username | lower}`. Beides überschreibt `90-sernuvio.conf` (mit vollem Pfad: Ein leerer Wert legte den Posteingang nach `.INBOX`, an Übernahme und Sicherung vorbei); ohne das kam bis 0.34 keine einzige Mail an
(„User doesn't exist“), obwohl die Anmeldung ging. `apply-release.sh` trägt es auf vorhandenen Servern nach.

### Mailinglisten

`Core\MailLists` (Migration 079), verteilt von `sernuvio-mail-list` (Postfix-Transport, Benutzer `sernuvio-mailpol`). Eine Mail je Mitglied, höchstens 500, höchstens 20 Mails je Stunde und Liste.

- **Als Absender steht immer die Liste**, sonst fielen die Mails bei DMARC durch. Der Schreiber steht im Namen und unter „Antworten an“.
- Abmelden (`/list/leave`, ohne Anmeldung) geht nur mit Prüfsumme; Öffnen allein meldet nicht ab. Braucht die Adresse der Oberfläche beim Anlegen, sonst führt der Link zum Ansprechpartner.
- Wer schreiben darf, prüft das Programm am Absender. Der lässt sich fälschen; dagegen hilft nur der Spamfilter. Als Spam Markiertes bekommt allein der Ansprechpartner.
- Listen zählen als Aliasse. Sie stehen nicht in der Sicherung einer einzelnen Webseite und nicht in der App.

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

## REST-API und MCP-Server

Eine schmale REST-API unter `/api/v1` und darauf ein MCP-Server, damit Skripte und
KI-Assistenten (Claude Desktop u. a.) Sernuvio bedienen können. Beschreibung für Nutzer:
`docs/api.md`.

- **Schlüssel** (`api_tokens`, Migration 052): Form `svt_<12 hex>_<48 hex>`. Gespeichert wird
  nur der SHA-256 des ganzen Schlüssels, der erste Teil dient zum Nachschlagen. Angelegt im
  eigenen Konto (Karte `#sv-api`, höchstens 20 je Konto, Ablauf 30/90/365 Tage oder nie),
  einmal angezeigt. `scope` `read` oder `write`; ein Lese-Schlüssel bekommt auf jedem POST 403
  `read_only_token`. `ApiTokens::authenticate()` prüft Hash, Ablauf, Konto und
  `Auth::networkAllows`, `last_used_at` wird höchstens einmal je Minute geschrieben.
- **Rechte**: ein Schlüssel handelt als sein Konto. `Auth::actAs($user)` setzt das Konto ohne
  Sitzung; danach greifen dieselben Prüfungen wie in der Oberfläche (Eigentum,
  `FeatureAccess`). Fremde Webseiten sehen aus wie nicht vorhandene (404).
- **Weg**: `public/index.php` reicht `/api/v1…` vor Router und phpMyAdmin an `ApiController`.
  Nur über HTTPS, außer `auth.cookie_secure` ist ausdrücklich `false`. Apache mit PHP-FPM
  verschluckt `Authorization`; `public/.htaccess` reicht ihn als `HTTP_AUTHORIZATION` weiter,
  `authorizationHeader()` liest auch `REDIRECT_HTTP_AUTHORIZATION`.
- **Antworten**: `{"data":…}` oder `{"error":{"code","message"}}`; fachliche Ablehnungen
  (RuntimeException) als 409 mit der übersetzten Meldung. Webseiten auf Knoten gehen über
  `ClusterHosting::request`.
- **Routen** stehen als Tabelle in `ApiController::ROUTES` (Methode, Muster, Handler,
  schreibend?). Nur POST schreibt — der Test prüft das. Neue Route: Zeile dort, Methode
  dazu, Werkzeug in `bin/sernuvio-mcp.php`, Zeile in `docs/api.md`.
- **MCP-Server** `bin/sernuvio-mcp.php`: eigenständig (stdio, JSON-RPC 2.0, Protokolle
  2025-06-18, 2025-03-26, 2024-11-05), braucht nur PHP mit curl und spricht ausschließlich die
  REST-API — er läuft beim Nutzer, nicht auf dem Server. Umgebung: `SERNUVIO_URL`,
  `SERNUVIO_TOKEN`, optional `SERNUVIO_CA_FILE`, `SERNUVIO_INSECURE`. Werkzeuge mit
  `readOnlyHint`; Ganzzahlen und Aufzählungen werden vor dem Aufruf geprüft.

### Anmeldung der iOS-App

Die iOS-App liegt im eigenen Repository `Sernuvio-App-IOS` (SwiftUI, iOS 27.2, keine
Abhängigkeiten) und spricht ausschließlich diese REST-API. Damit sie keinen von Hand angelegten
Schlüssel braucht, gibt es drei Routen (Dezember 2026):

- `GET /info` und `POST /auth/login` sind die **einzigen öffentlichen** Routen (fünftes Feld
  `true` in `ApiController::ROUTES`). Sie laufen ebenfalls nur über HTTPS.
- `POST /auth/login` tauscht E-Mail, Passwort und den zweiten Faktor gegen einen Schlüssel mit
  `kind = 'app'` (Migration 065). Gleiche Regeln wie `AuthController::login`: `LoginGuard`
  vorher und bei jedem Fehlversuch, gleiche Meldung für falsche E-Mail und falsches Passwort,
  `Auth::networkAllows`, Audit-Eintrag mit Detail `app`. Fehlt der Code bei eingerichteter 2FA,
  kommt 401 `second_factor_required` — das zählt **nicht** als Fehlversuch, ein falscher Code schon.
- Die Prüfung des zweiten Faktors steht in `Core\SecondFactor` und wird von Browser und API
  gemeinsam benutzt. Nicht zurück in den Controller kopieren.
- App-Schlüssel merken sich `users.session_version`; `ApiTokens::authenticate()` verwirft sie bei
  Abweichung. Ein Passwortwechsel beendet also auch die App, wie jede Browser-Sitzung.
- `device` ersetzt bei erneuter Anmeldung den Schlüssel desselben Geräts, höchstens
  `ApiTokens::MAX_APPS_PER_USER` (10) App-Schlüssel je Konto, die ältesten fallen weg. Die Grenze
  von 20 auf der Kontoseite zählt nur `kind = 'manual'`.
- `DELETE /auth/token` löscht den Schlüssel der Anfrage. Ausnahme von „nur POST schreibt“: es
  ändert nur den eigenen Zugang und muss auch mit einem Lese-Schlüssel gehen. Der Test kennt
  beide Ausnahmen ausdrücklich.
- `/info` nennt bewusst keine Versionsnummer.
- Für die Auth-Routen gibt es kein MCP-Werkzeug; der MCP-Server arbeitet mit einem festen Schlüssel.
- Abschalten: `auth.app_login = false`, Laufzeit `auth.app_token_days` (Vorgabe 90).

Für die App kamen danach vier Aktionen dazu (zweite Runde, Dezember 2026), jeweils lokal und für Hosting-Knoten:
`POST …/certificate/renew`, `POST
…/backups/{backup}/restore` (gleiche Prüfungen wie `BackupController::restore`: Besitz, Archiv
vorhanden, kein laufender Vorgang, `problem()`), `POST …/cron/{task}/toggle` und `services` in
`GET /server` (`MonitorManager::services()`). `GET …/certificate` meldet zusätzlich `busy`.

Dritte Runde (Dezember 2026): **`Core\CertActions`** ist der Baustein für „Zertifikat anfordern“ (Prüfung,
Übernahme über VhostTakeover, Auftrag) und „HTTPS einschalten“ (schreiben, anwenden, bei Fehler
zurücklegen). Rückgabe Meldungen `[Art, Text]` wie GitActions; `CertController` setzt daraus
Flash-Meldungen und merkt sich die Prüfung in der Sitzung, die API antwortet mit `checks`. Nicht
zurück in den Controller kopieren. Dazu `GET …/stats` (Traffic, `UptimeMonitor::summary`),
`POST …/uptime`, `GET /server/history` (höchstens 240 Punkte) und `GET /events` (Ereignisprotokoll,
Bezeichnung über `audit.action.*`).

Vierte Runde (Dezember 2026): Dateien (`…/files`, `…/files/content`; nur UTF-8, Rumpf bis 4 MB, sonst 64 KB),
Seiten-Cache, DNS-Einträge, Postfächer/Aliasse/Abwesenheit, Systemupdates, gesperrte Adressen, offene
Ports (nur lesen). Rechte wie in der Oberfläche; bereitgestellte Webseiten nur für Besitzer und
Administratoren. Postfächer anlegen hat bewusst kein MCP-Werkzeug (Passwort).

**`GET /alerts`** (`Core\Alerts`, auch Karte „Braucht Aufmerksamkeit“ auf der Startseite, MCP `list_alerts`): nicht
erreichbar, Zertifikat läuft ab, Schadcode, letzte Sicherung oder Aufgabe gescheitert, für Administratoren stehende
Dienste und volle Platte. Nur gespeicherte Stände, keine Messung und kein Netz, denn die App fragt im Hintergrund ab.
`key` bleibt gleich, solange das Problem besteht. Kunden sehen nur eigene Webseiten.

Fünfte Runde (Dezember 2026), **App-Brücke** (`GET`/`POST /panel/<Pfad der Oberfläche>`, `Core\AppBridge`): Statt
jede Aktion für die App ein zweites Mal zu bauen, läuft der echte Router mit dem echten Controller. Nur das Ende
ist anders: `Response` macht aus einer Weiterleitung die Flash-Meldungen als JSON, `View::render` übergibt die Daten
der Seite an `Core\AppScreens` (Traits `AppDataScreens`, `AppWebsiteScreens`, `AppToolScreens`, `AppServerScreens`, `AppPanelScreens`, `AppAccountScreens`),
das daraus Abschnitte, Zeilen, Formulare und Aktionen macht. Die App zeigt sie mit einem einzigen Baustein. Eine
neue Funktion braucht deshalb **kein App-Update**, nur einen Bildschirm hier. Format: `docs/api.md`.

- **Erreichbar ist nur, was in `SCREENS`, `ACTIONS` oder `FILES` steht.** Neuer Bereich: Pfadmuster dort eintragen und
  Methode in `AppScreens` ergänzen. `act()` lässt eine Aktion ohne Eintrag weg und schreibt das ins Fehlerprotokoll.
- **Nur App-Schlüssel** (`kind = app`), sonst 403 `app_only`. Deshalb gibt es dafür auch kein MCP-Werkzeug.
- `Router::dispatch(…, csrf: false)` benutzt **nur** die Brücke: Der Schlüssel kommt in einer Kopfzeile, die ein fremdes
  Formular nicht setzen kann. Ein Test zählt die Aufrufe.
- `AppScreens` nennt jedes Feld einzeln; nie ein Datenfeld der Vorlage ungeprüft durchreichen (Geheimnisse).
- **Bezahlen gibt es in der App nicht** (`/billing/…/pay` fehlt in `ACTIONS`, Rechnungen nur zum Ansehen): Apple erlaubt
  Begleit-Apps für Webhosting ohne eigenen Kauf nur ohne Verweis auf einen Kauf (3.1.3(f)). Ein Test prüft das.
- Bewusst nur im Browser: Plugins einspielen (geht nur auf dem Server), Anmeldung und 2FA-Einrichtung, API-Schlüssel, SSH, Verbund und Spiegel, Plesk-Umzug,
  Isolation, Anmeldedienst, Verbindungsdaten von Matomo, Spieleserver-Panel und Schwachstellen-Feed, Sicherungsziele, E-Mail-Adresse des Kontos.
- Ein Passwortwechsel aus der App heraus behält genau diesen App-Schlüssel (`refreshSessionVersion`), alle anderen enden.
- Geprüft gegen ein lokales Testpanel (Administrator, Kunde, nur lesen, fremde Webseite, Hoch- und Herunterladen).
  Nicht geprüft: Webseiten auf Hosting-Knoten, echte Datenbanken, Spieleserver, Node.js, Docker, WordPress und Laravel
  (nur mit Beispieldaten im Test).

Sechste Runde (25. Dezember 2026, Migration 068):

- **Terminal in der App** (`/terminal…`, nur `kind = app`): Eine Shell hinter einem 90 Tage gültigen Schlüssel wäre zu viel.
  Jedes Gerät wird deshalb einzeln freigegeben (`api_tokens.terminal`), **nur im Browser** unter Mein Konto und nur mit dem
  eigenen Passwort. Eine neue Anmeldung der App beginnt wieder gesperrt. `requireTerminal()` prüft bei jedem Abruf.
  Browser und API teilen `Terminal::begin()` und `Terminal::check()`; dort liegt die Prüfung, nicht im Controller. Kein MCP-Werkzeug.
- **Protokollsuche** (`GET /logs/search`, `Core\LogSearch`, MCP `search_logs`): letztes Megabyte je Datei, höchstens 6 Sekunden,
  20 Treffer je Datei; Webseiten auf Knoten stehen in `skipped`.
- **Push** (`Core\PushSender`, `push_devices`, Planer jede Minute): neue Einträge aus `Alerts` an die App, je Gerät mit
  AES-256-GCM verschlüsselt, über den Versanddienst aus `push.relay_url` (leer = aus; Quelltext im App-Repository unter
  `relay/`). Apples Schlüssel gehört nie auf ein Panel. Antwort 410 löscht das Gerät. Nie gegen Apple gelaufen.
- `GET /me` nennt in `features`, was Panel und Anmeldung davon können.

Neunte Runde (26. Dezember 2026): Panel und Hosting-Server aktualisieren, Themes samt Anpassen, Plugins, Lizenz und stündliche Meldung,
neues Zertifikat eines Servers bestätigen (`Core\AppPanelScreens`). `GET /me` nennt mit `accent` die Farbe des Themes, lesbar auf Weiß und Schwarz.

Zehnte Runde (27. Dezember 2026): `/steam…` (siehe „Spieleserver mit SteamCMD“), Hinweis `steam:<nr>` bei Absturz; `features` in `GET /me` nennt `steam` und `containers`.
Die App zeigt damit Spieleserver und Container in eigenen Ansichten.

Elfte Runde (28. Dezember 2026): DNSSEC, Mailinglisten, Übernahme alter Mails, eigenes Zertifikat und Ordner als ZIP über die App-Brücke; Prüfpunkte von WordPress mit Klartext und „Beheben“.
Feldtyp für Kennwörter ist `secure`: `password` kannte die App bis 1.1 nicht und zeigte es offen an.

Siebte Runde (25. Dezember 2026), Bearbeiten in der App: `POST /dns/zones/{zone}/records/update` (`DnsActions::updateRecord`,
MCP `update_dns_record`) ersetzt einen Wert in **einem** Schritt; Löschen und Anlegen ließe bei einem Fehler nichts zurück.
Die TTL gilt für den ganzen Satz aus Name und Typ. TXT darf bis 2000 Zeichen lang sein (`DnsRecords::TXT_MAX`) und wird in
Stücke zu 255 geteilt. `/security-audit` nennt je Punkt den `path` in der App-Brücke, `/mail/domains` `forward_keep` und `can_set_quota`.

Achte Runde (25. Dezember 2026): Besucherstatistik und SQLite-Dateien in der App (`Core\AppDataScreens`, gleiche Rechte wie im
Browser). Neue Bausteine der App-Brücke: `chart` (Verlauf), `share` am Fakt (Balken), `tabs` am Bildschirm. SQL mit Ergebnis kommt als
Bildschirm aus einem POST zurück. Beim Bearbeiten einer Zeile fehlen Binärdaten und Spalten mit `[` im Namen. Hochladen auf
Hosting-Knoten überschreibt nur mit `replace` (die App fragt vorher), lokal überschreibt es wie bisher immer.

Vorschaubilder in der App: `GET /websites/{id}/screenshot` liefert das PNG (einzige Antwort ohne JSON, kein MCP-Werkzeug),
`screenshot` in den Webseiten-Daten ist die Aufnahmezeit. Neu aufnehmen läuft über die App-Brücke.

Die App vertraut dem selbst ausgestellten Panel-Zertifikat erst nach Bestätigung des
SHA-256-Fingerabdrucks (Leaf-Zertifikat) und heftet ihn dann an. Damit iOS das annimmt, muss das
Zertifikat höchstens 825 Tage gelten und `serverAuth` tragen (siehe „Konten und Anmeldung“,
HTTPS für die Oberfläche); ältere Installationen bekommen es mit dem nächsten Lauf von `install.sh`. Ein öffentlich gültiges
Zertifikat (Let's Encrypt) wird nicht angeheftet, damit Erneuerungen nichts brechen.

## Umzug von cPanel

Dieselbe Seite, Verbindung und Aufträge wie bei Plesk (nächster Abschnitt); `PleskImport::check()` erkennt, was dort läuft, und merkt es sich in `source.json` (`panel`). Nur das Lesen ist eigen: `Core\CpanelDetails`
fragt `whmapi1` und `uapi` als JSON, die Auswertung ist rein und getestet.

- **Datenbanken gehören bei cPanel zum Konto**, nicht zu einer Domain; sie kommen mit der Hauptdomain. Zur Zusatzdomain gehört eine gleichnamige Unterdomain, die ausgelassen wird. Geparkte Domains werden weitere Namen.
- Liegt eine Zusatzdomain im Ordner der Hauptdomain, bleibt sie dort außen vor (`excludes`).
- Postfächer behalten ihr Kennwort (SHA-512-Hash aus `~/etc/<domain>/shadow`), Datenbankbenutzer ihres. Weiterleitungen kommen aus `/etc/valiases`, nur an Adressen, nie an Programme.
- Nicht übernommen: Cronjobs, FTP-Konten, Zertifikate, Filter.
- **Nicht gegen ein echtes cPanel geprüft**, die Antworten sind nach der Dokumentation angenommen.

## Umzug aus Plesk

Webseiten mit Dateien, Datenbanken (samt Benutzern mit bisherigem Passwort) und Postfächern
von einem Plesk-Server übernehmen. Nur für Administratoren, `/import/plesk`
(`PleskImportController`, `templates/import/plesk.php`).

- **Verbindung** (`PleskImport`, Ablage `storage/plesk-import/`, alles 0700/0600): Sernuvio
  erzeugt ein eigenes SSH-Schlüsselpaar (privater Teil mit `Crypto` verschlüsselt in
  `source.json`), liest den Hostschlüssel per `ssh-keyscan` und zeigt die Fingerabdrücke. Erst
  nach „Vertrauen“ wird verbunden: `BatchMode`, `StrictHostKeyChecking=yes`, `IdentitiesOnly`,
  flüchtige Schlüssel- und known_hosts-Dateien. `check()` liest `plesk version`.
- **Bestand** über `plesk db -N -B -e` (vier Abfragen: Domains mit Hosting, Aliase,
  Datenbanken mit Benutzern, Postfächer), zwischengespeichert in `inventory.json`. Was nicht
  passt, steht mit Grund in `skipped` und wird nicht still übergangen — als Schlüssel und
  Werte (`['plesk.skip_root', ['path' => …]]`), übersetzt erst beim Anzeigen
  (`PleskImport::note()`). Dokumentenwurzeln nur unter `/var/www/vhosts`.
- **Aufträge** (`jobs/`, Arbeiter `bin/plesk-import.php` mit flock): ein Auftrag enthält nur
  Domain, Teile und Besitzer; was übernommen wird, liest der Arbeiter aus dem Bestand.
- **Ablauf** (`PleskMigration`): Webseite anlegen (bricht ab, wenn die Domain schon da ist;
  PHP-Version nur, wenn hier installiert), Dateien per `tar` über SSH, Datenbanken per
  `mysqldump` mit `/etc/psa/.psa.shadow` und `BackupManager::importDatabase`, Benutzer mit dem
  übertragbaren Hash (`mysql_native_password`, sonst neues Zufallspasswort mit Hinweis),
  Postfächer mit Klartextpasswort aus `mail_auth_view` (sonst Zufall), Mails als tar mit
  `--transform` nach `<domain>/<postfach>` und `MailBackup::import`. Jeder Schritt läuft
  für sich; ein Fehler wird protokolliert, der Rest läuft weiter, der Auftrag endet „fehlgeschlagen“.
- **DNS-Zone** (Teil `dns`, `PleskDetails::rrsets`): `dns_recs` über `domains.dns_zone_id`; NS, SOA,
  PTR bleiben draußen (setzt dieser Server), ebenso der DKIM-Schlüssel des alten Servers. A/AAAA mit
  einer Adresse aus `IP_Addresses` werden auf `DnsTemplates::defaults()` umgeschrieben, ebenso
  `ip4:`/`ip6:` in SPF; AAAA ohne eigene IPv6 entfällt; CNAME neben anderen Einträgen entfällt.
  Zone per PowerDNS mit Besitzer; eine vorhandene Zone bleibt unangetastet. Unterdomains liegen in
  der Zone der Hauptdomain.
- **Kunde und Paket** (Besitzer „aus Plesk“ = `owner_id -1`): `clients` (nicht `admin`) → Konto per
  E-Mail finden oder mit Zufallskennwort anlegen (Kunde setzt es über „Kennwort vergessen“; es wird
  keine Mail verschickt); Paket über `Subscriptions`/`PlansSubscriptions`/`Templates` per Name finden
  oder anlegen, Grenzen aus `TmplData` (`disk_space`, `max_traffic`, `max_db`, `max_site`, `max_box`,
  `mbox_quota`; −1 → 0), Funktionen vom ersten bestehenden Paket; zugewiesen nur, wenn das Konto noch
  keins hat. Unterdomains erben Kunde und Paket.
- Jede Zusatzabfrage läuft für sich (`withDetails`); kennt eine Plesk-Version eine Tabelle nicht, fehlt
  nur dieser Teil mit Hinweis (`plesk.skip_part`). Parser rein und getestet (`PleskDetails`,
  `PleskImport::mergeDetails`).
- **Zertifikate** werden bewusst nicht übernommen: fast immer Let's Encrypt, nach dem Umstellen in
  Minuten neu; fremde Schlüssel bräuchten einen eigenen Pfad durch Vorlagen und Zertifikatshelfer.
  Vor dem Umstellen prüft man über die Vorschau-Adresse.
- **Geprüft** gegen einen nachgebauten Plesk (sshd, MariaDB mit psa-Tabellen, gefälschtes
  `plesk`): Bestand, Dateien, Datenbank samt Benutzer mit altem Passwort. Mail nur bis zum
  Packen (im Prüfaufbau kein Mail-Helfer). Nicht gegen ein echtes Plesk.

## Node.js-Anwendungen

Eine Node.js-Anwendung je Webseite als systemd-Dienst, nur für **isolierte** Webseiten:
ein Prozess, der dauerhaft läuft, braucht ein eigenes Konto. Unter dem gemeinsamen
Webserver-Benutzer läse er jede andere Webseite mit — deshalb gibt es anders als bei Composer
und Python keinen `web`-Weg. Seite `/websites/{id}/nodejs` (`NodeAppController`,
`templates/nodejs/index.php`, `public/assets/nodejs.js`), in der Hauptleiste unter „Entwicklung“.
Zuschaltbar als Funktion `nodejs` (Ausführung, nicht in `OPERABLE`).

- **Zwei Arten von Arbeit** (`NodeApps extends PackageJobs`): `install` (mit
  package-lock.json `npm ci`, sonst `npm install`) und `build` (`npm run build`) laufen als
  Auftrag mit Protokoll über `bin/package-worker.php nodejs` (`storage/nodejs-jobs/`).
  Starten, Neustarten, Stoppen, Entfernen, Zustand und Journal laufen direkt
  (`NodeApps::service()`, `status()`, `logs()`).
- **Einstellungen** (`node_apps`, Migration 053, eine Zeile je Webseite): Unterordner,
  Startart (Datei mit `node` oder `npm run <skript>`), Arbeitsspeicher, Umgebungsvariablen
  (verschlüsselt mit `Crypto`), Port. Der Port wird beim ersten Speichern vergeben, aus dem
  Bereich in `/etc/sernuvio/node.ini` (Vorgabe 31000–31999), und bleibt.
- **Root-Helfer `deploy/sernuvio-node`** (sudo, Auftrag in `SERNUVIO_NODE`): leitet Konto und
  Verzeichnis aus ID und Domain ab und prüft `site-auth/<konto>/site.json`; Unterordner,
  Startdatei (`.js/.mjs/.cjs`, kein führender Strich, nach `realpath` innerhalb der Webseite),
  Skriptname, Port (Bereich, nicht von einer anderen Webseite beansprucht, nicht schon belegt)
  und Umgebung (Namen streng, reservierte wie PORT/HOST/PATH/LD_PRELOAD abgewiesen, keine
  Zeilenumbrüche) werden dort noch einmal geprüft. npm läuft nach dem Rechteabfall als Konto
  der Webseite, mit Zuhause unter `/var/lib/sernuvio/node-home/<konto>` (0700).
- **Unit** `/etc/systemd/system/sernuvio-node-<konto>.service`: `User=` Konto,
  `HOST=127.0.0.1`, `PORT`, `NODE_ENV=production`, Umgebung aus
  `/etc/sernuvio/node-env/<konto>.env` (root, 0600; Werte in doppelten Anführungszeichen,
  Backslash, Anführungszeichen, `$` und Backtick maskiert — systemd liest sie nach Shell-Regeln, Rundlauf getestet),
  `MemoryMax`, `TasksMax=256`, `NoNewPrivileges`, `ProtectSystem=strict` mit Schreibrecht nur
  für Jail und Zuhause, `InaccessiblePaths` für `/etc/sernuvio`, `site-auth`, `node-apps`.
  Wem welcher Port gehört, steht root-eigen in `/var/lib/sernuvio/node-apps/<konto>.json`.
- **Weitergabe**: solange `enabled`, setzt `VhostManager` `nodePort` (`NodeApps::proxyPort()`,
  wirft nie). nginx: `location /` mit `proxy_pass` und WebSocket-Kopfzeilen; Apache: über
  `mod_rewrite [P]`, **nicht** ProxyPass — ProxyPass greift vor mod_alias, Weiterleitungen
  liefen ins Leere; deshalb stehen Weiterleitungen dort ebenfalls als Rewrite-Regeln vor der
  Weitergabe, und der Passwortschutz geht über `<Location>`. Ausgenommen bleiben der
  ACME-Prüfpfad und die Fehlerseiten; Sperre versteckter Pfade, Weiterleitungen,
  Passwort- und Hotlink-Schutz gelten weiter. `sernuvio-apply` kennt die Zeilen; der Port
  (`%port%`) muss im Bereich aus `node.ini` liegen, sonst ließe sich jeder Dienst auf
  127.0.0.1 nach außen reichen. Apache braucht `proxy proxy_http proxy_wstunnel headers` (install.sh).
- **Löschen**: `NodeApps::retire()` baut den Dienst vor dem Löschen der Webseite ab (auch auf
  Knoten in `HostedSite::retire`); scheitert das, bleibt die Webseite stehen.
- **Knoten**: `nodejs-queue`, `nodejs-status`, `nodejs-config`, `nodejs-service` über die
  signierte Leitung; der Knoten prüft Isolation selbst. `Router` lässt Composer, Python und
  Node.js für Webseiten auf Knoten durch (Python fehlte dort vorher).
- **API/MCP**: `GET /websites/{id}/nodejs` (Umgebung nur mit Namen), `POST
  /websites/{id}/nodejs/{start|restart|stop}`; Werkzeuge `get_nodejs_app`, `control_nodejs_app`.
- **Geprüft**: Helfer im Prüfaufbau mit echtem npm als Konto der Webseite und allen
  Abweisungen; Vorlagen mit `nginx -t`/`apachectl configtest` und Durchstich mit curl
  (Weitergabe, Weiterleitung mit Query, 401/Passwort, 404 für versteckte Pfade, ACME-Pfad,
  Hotlink 403, WebSocket-Upgrade) bei beiden Webservern; Panel → Helfer → `sernuvio-apply` →
  nginx → Anwendung samt Umgebungsvariable. **Nicht** mit echtem systemd (der Prüfaufbau hat
  keins; `systemctl` war nachgebildet) und nicht über zwei Server.

## DNS-Diagnose

`/dns/diagnose?domain=…` (`DnsDiagnosisController`, `templates/dns/diagnose.php`), Knopf in der
DNS-Zone und Kennzahl „DNS prüfen“ im Kopf jeder Webseite; API `GET /dns/diagnose/{domain}`,
MCP-Werkzeug `diagnose_dns`. Bewusst ohne die Funktion „dns“: gelesen wird nur, was ohnehin
öffentlich ist. Kunden prüfen die Domains ihrer Webseiten (`CustomerAccess::ownsDomain`).

- **Gefragt wird die Welt, nicht die Zone hier** (`DnsLookup`): ein Resolver — der des Systems,
  `dns.diagnose_resolver` oder `SERNUVIO_DNS_RESOLVER`. Fragt sich der Server selbst (lokaler
  PowerDNS als Resolver), sähe er die eigene Zone statt der öffentlichen Sicht; dann einen
  öffentlichen Resolver eintragen.
- **dig, wenn vorhanden** (`+noall +answer +comments`): nur so lässt sich jeder Nameserver einzeln
  und ohne Rekursion fragen (Antwort? maßgeblich, `aa`? gleiche Seriennummer?) und NXDOMAIN von
  SERVFAIL/Zeitüberschreitung trennen. Die Adresse des Nameservers wird über den Resolver
  aufgelöst, nicht über dig — sonst fragte dig den Systemresolver. Ohne dig fällt `DnsLookup`
  auf `dns_get_record()` zurück, die Serverprüfung entfällt (Hinweis). `install.sh` installiert
  `bind9-dnsutils` bzw. `bind-utils`.
- **Erwartet wird, was das Panel weiß** (`DnsDiagnosis::context()`): Webseite hier → A muss auf
  `dns.ipv4` zeigen, www muss auflösen, wenn es Alias ist; Mail-Domain hier → MX, SPF mit diesem
  Server, DKIM passend zum Schlüssel, DMARC; Zone hier → Delegation auf die eigenen Nameserver;
  zeigt die Domain auf die Nameserver hier, ohne dass es die Zone gibt, oder MX auf den
  Mailserver hier ohne Mail-Domain → Fehler bzw. Warnung. Liegt nichts hier, wird nur beschrieben.
- SPF: genau ein Eintrag, kein `+all`, ein Abschluss, höchstens 10 Abfragen (`analyzeSpf`).
  CAA wird von oben geerbt (Elternzonen bis vor die TLD); sperrt es Let’s Encrypt, ist das bei
  einer Webseite hier ein Fehler.
- Die Sitzung wird vor den Abfragen freigegeben. Getestet mit Attrappe (Unit) und gegen BIND im
  Prüfaufbau (gesunde Zone, toter Nameserver, falsches A, doppeltes SPF, CAA ohne LE).

## Weitere Nameserver und DNSSEC

- **Weitere Nameserver** (`Core\DnsSecondary`, nur Administratoren, Liste in `panel_settings`): Zonen werden „Master“, die eingetragenen Adressen dürfen sie holen (AXFR) und bekommen Bescheid, der NS-Eintrag
  kommt dazu. Den zweiten Server richtet `deploy/dns-secondary.sh` ein, eine Datei ohne den Rest von Sernuvio; ein Anbieter mit „Secondary DNS“ geht ebenso. Gelöschte Zonen räumt er täglich ab, erst beim
  zweiten Mal, und nie, wenn der Hauptserver schweigt.
- `tick()` (Planer) gibt nach jeder Änderung noch dreimal Bescheid: Der erste kommt oft an, während PowerDNS die alte Seriennummer noch zwischenspeichert, und der andere Server fragte sonst erst nach Stunden wieder.
- **DNSSEC** (`Core\Dnssec`): Schalter je Zone, PowerDNS unterschreibt. Die Seite zeigt DS und DNSKEY für den Registrar und vergleicht mit dem, was dort steht. **Ausschalten ist gesperrt, solange oben ein DS steht.**
- Beides braucht einen Lauf von `install.sh` ab 0.35 (`primary`, `gsqlite3-dnssec`).

## IP- und Bot-Sperre je Webseite

Karte `#sv-blocking` im Reiter Sicherheit (`templates/websites/security.php`), speichern dürfen
Administratoren und Besitzer mit der Funktion `robots` (`BlockingController`, siehe „robots.txt je
Webseite“) — jede Änderung schreibt die Webserver-Konfiguration dieser Webseite. Daten in
`website_blocking` (Migration 054).

- Drei gepflegte User-Agent-Listen in `BotBlocker` (Angriffswerkzeuge, SEO-Crawler, KI-Crawler),
  bewusst im Code statt aus dem Netz: eine Liste, die sich selbst ändert, änderte die
  Webserver-Konfiguration selbst. Dazu bis 200 eigene Adressen/Netze (zu weite Netze, /0–/7 bzw.
  IPv6 bis /15, abgewiesen; `#` leitet Kommentare ein). Eigene Adresse in der Liste → Hinweis.
- nginx: `deny <netz>;` und `if ($http_user_agent ~* "(?:…)") { return 403; }` in der
  Server-Phase vor jeder location. Apache: Rewrite-Regeln (`RewriteCond expr "-R '<netz>'"`,
  `RewriteCond %{HTTP_USER_AGENT} … [NC]`, `RewriteRule ^ - [F]`) direkt nach der Sperre versteckter
  Pfade — **nicht** über `Require`: ein `<Directory>` mit Passwortschutz ersetzte die Sperre, ein
  `<Location>` hebelte umgekehrt den Schutz aus. Gilt auch mit Node.js-Weitergabe. Auch der
  ACME-Pfad ist für gesperrte Adressen zu (unschädlich, Let’s Encrypt ist nicht gesperrt).
- `sernuvio-apply` kennt `%cidr%` und `%agents%` (nur Buchstaben, Ziffern, `_ - |` und maskierter Punkt).
- Geprüft: `nginx -t`/`apachectl configtest`, curl mit Browser-, KI- und Scanner-User-Agent und
  gesperrter Adresse bei beiden Webservern, Passwortschutz bleibt (401). Nur lokale Webseiten;
  auf Knoten fehlt die Leitung.

## Eigene Firewall-Regeln

`/settings/system/firewall` (`FirewallController`, `FirewallManager`, `firewall_rules`,
Migration 054), verlinkt aus der Systemprüfung und dem Sicherheitsbereich. Dienste nur für
bestimmte Adressen öffnen (SSH, FTP mit passiven Ports, MySQL, PostgreSQL, Redis, Web, Mail, DNS,
eigene Ports) oder Adressen ganz sperren.

- **Root-Helfer `deploy/sernuvio-firewall`** (sudo, Auftrag in `SERNUVIO_FIREWALL`): bekommt den
  Gesamtzustand und gleicht ab. ufw: eigene Regeln tragen den Kommentar `sernuvio:<12 hex>`
  (Prüfsumme der Regel), gelöscht wird von hinten nach Nummer, Sperren mit `ufw prepend`.
  firewalld: Rich Rules, Sperren mit `priority="-10"`, eigene Regeln in
  `/var/lib/sernuvio/firewall-rules.json`. Fremde Regeln (install.sh, von Hand) fasst er nicht an.
- Abgewiesen: Sperre ohne Quelle, alle Ports für jeden, zu viele Ports (10) oder Regeln (200).
  Das Panel weist außerdem jede Sperre ab, die die Adresse des angemeldeten Administrators trifft
  — ohne Schalter. Scheitert das Anwenden, wird die Änderung in der Datenbank zurückgenommen.
- Ohne laufende Firewall sagt die Seite das und legt nichts an.
- **Offene Ports** (`/settings/system/ports`, `OpenPorts`, Auftrag `ports`): `ss` gegen `ufw status verbose` gerechnet
  (erste passende Regel, IPv4 und IPv6 getrennt, nur Schnittstellen mit Standardroute), dazu veröffentlichte Ports
  aus `docker ps`. Docker geht an ufw vorbei, solche Ports gelten immer als offen und lassen sich hier nicht
  schließen. Stufen: Datenbanken und Ähnliches `high`, Verwaltungsoberflächen `medium`, Unbekanntes `low`;
  `high` und `medium` stehen auch in der Sicherheitsprüfung.
  - **Schließen** legt eine Regel mit der Quelle `public` an (`FirewallManager::PUBLIC`, nicht über das Formular):
    `deny in on <öffentliche Schnittstelle>`, VPN und Docker-Netze kommen weiter heran. Freigaben einzelner Adressen
    stehen davor, auch später angelegte. Nur mit ufw. SSH und WireGuard verweigert der Helfer, Panel, 80 und 443
    die Anwendung; geprüft wird gegen die frisch gelesene Liste, nicht gegen das Formular.
  - Eine Firewall des Anbieters sieht der Server nicht. Geprüft mit nachgebauten Ausgaben, nicht auf einem echten Server.
- Geprüft mit echtem ufw 0.36 im Prüfaufbau: Anlegen, Sperre vor Freigaben, fremde Regel (22/tcp)
  bleibt, Löschen, zweimal Anwenden ändert nichts. firewalld ungetestet; ufw mit IPv6-Quellen nur
  per `--dry-run` (Prüfaufbau ohne IPv6).

## robots.txt je Webseite

Karte `#sv-robots` im Reiter Sicherheit (`templates/websites/robots.php`, `RobotsController`,
`RobotsTxt`, `website_robots`, Migration 055); API `GET`/`POST /websites/{id}/robots`,
MCP `get_robots_txt`, `set_robots_txt`. Bedienen dürfen Administratoren und Besitzer mit der
Funktion **`robots`** („robots.txt und Bot-Sperre“, in `OPERABLE`); dieselbe Funktion gibt seither
auch die IP- und Bot-Sperre für Besitzer frei (vorher nur Administratoren). Migration 055 trägt
sie in alle bestehenden Pakete ein; abschalten am Paket oder Konto.

- **Zwei Arten:** `site` — die Webseite liefert selbst (Datei im Dokumentenverzeichnis oder vom
  CMS erzeugt), Sernuvio greift nicht ein. `managed` — der Webserver liefert den gespeicherten
  Inhalt aus `<vhost_root>/<domain>/errors/robots.txt` aus (neben den Fehlerseiten, außerhalb des
  Dokumentenverzeichnisses, Gruppe des Webservers, 0640). Überdeckt eine Datei der Webseite (die
  Karte sagt das), überlebt Git und CMS-Updates, gilt auch vor Node.js. Ausgeliefert wird nur, wenn
  die Datei existiert — ein Alias ins Leere gäbe 404 statt der Datei der Webseite.
- **Vorlagen** (`applyPreset`, werden auf den Formularinhalt angewendet und gleich gespeichert,
  schalten auf `managed`): alles erlauben, alles sperren, WordPress ersetzen nur die Gruppe für `*`;
  KI-Training und SEO hängen je eine Gruppe an (aus `BotBlocker::AI`/`SEO`, dazu
  `Google-Extended`, `Applebot-Extended`, die es nur in robots.txt gibt); Sitemap ergänzt eine Zeile.
  Zweimal anwenden ändert nichts.
- **Prüfung** (`lint`): Syntax, unbekannte Felder, Regel vor dem ersten User-agent, Pfad ohne `/`,
  Sitemap ohne volle Adresse, Crawl-delay (Google ignoriert ihn), > 500 KiB, keine Gruppe für `*`,
  und gesperrte Pfade, die etwas verraten (`/admin`, `backup` … — `/wp-admin/` ausgenommen).
- **Tester** (`test`) nach RFC 9309 wie Google: genauester Name (auch `Googlebot-News` → `Googlebot`),
  Gruppen gleichen Namens zusammengelegt, längste passende Regel, Gleichstand → Allow, `*` und `$`.
- **noindex:** `X-Robots-Tag: noindex, nofollow` auf jede Antwort (nginx `add_header … always` in der
  Server-Phase, keine location setzt eigene; Apache `Header always set`). Für Staging.
- Vorlagen: nginx `location = /robots.txt { alias …/errors/robots.txt; }` (gewinnt gegen jede andere
  location); Apache `Alias "/robots.txt"` mit `<Directory>`-Freigabe des Fehlerseiten-Ordners, in
  der Node.js-Weitergabe ist `/robots.txt` von `[P]` ausgenommen. `sernuvio-apply` nimmt den Pfad
  nur, wenn er auf `/errors` endet und unter `log_bases` liegt.
- **Bewusst nicht automatisch:** noindex für Spiegel. Ein Spiegel trägt dieselbe Domain und kann
  im Störfall live ausliefern — noindex nähme dann die echte Webseite aus dem Index.
- Geprüft: Kundenkonto mit Paket legt Vorlagen an und speichert (UI), nginx und Apache liefern
  Datei und Kopfzeile aus (auch mit Node.js-Weitergabe), API und MCP setzen den Inhalt. Nur lokale
  Webseiten; auf Knoten fehlt die Leitung.

## WordPress-Verwaltung

Nach dem Vorbild des WP Toolkit. Übersicht `/wordpress` (alle eigenen Installationen, Sammelaktionen
`/wordpress/bulk`: prüfen, alles intelligent aktualisieren, nur Plugins, Prüfsummen, wp-config
härten), je Webseite `/websites/{id}/wordpress` (`WordPressController` auf `PackageController`,
`templates/wordpress/{index,overview}.php`, Kachel und Eintrag in der Leiste „Entwicklung“).
Funktion **`wordpress`** (nicht in `OPERABLE`: Ausführung, Prüfung in `WordPress::allowedOnWebsite`);
Migration 056 (`wordpress_sites`, Funktion für alle Pakete). API `GET /wordpress`,
`GET`/`POST /websites/{id}/wordpress`; MCP `list_wordpress`, `get_wordpress`, `run_wordpress_task`.

- **Ausführung** über den neuen root-Helfer `deploy/sernuvio-sitetool` (`/etc/sernuvio/sitetool.ini`,
  Variable `SERNUVIO_SITETOOL`, sudoers mit `env_keep`), gebaut wie `sernuvio-composer`: gibt Rechte
  **ab** an das Konto der Webseite (isoliert, abgeleitet aus Kennung und Domain) bzw. an `web_user`
  (nicht isoliert, Pfad unter `roots`). Grund: WP-CLI lädt `wp-config.php` = Code des Kunden.
  Feste Vorgangsliste (`wp-scan`, `wp-update`, `wp-plugin-activate|deactivate`, `wp-verify`,
  `wp-maintenance-on|off`, `wp-harden`, `wp-cron-off|on`, `wp-search-replace`, `wp-rollback`);
  `eval`, `shell`, `package` sind nicht erreichbar. Slugs `^[a-z0-9][a-z0-9._-]{0,99}$`, nie mit
  Bindestrich vorn; search-replace nur Domain gegen Domain (`//alt` → `//neu`, `--precise`).
  WP-CLI läuft immer mit `--skip-plugins --skip-themes` (ein kaputtes Plugin darf das Update nicht
  verhindern). Liste im Panel = Liste im Helfer (Test).
- **Ergebnis-Kanal:** der Helfer hängt an das Protokoll eine Zeile `@@SERNUVIO-RESULT@@ {json}`;
  `PackageJobs::takeResult()` schneidet sie in `afterRun()` heraus, `store()` legt sie als
  `storage/wordpress-jobs/<id>.{scan,result,snapshots}.json` ab. Nach jedem Vorgang scannt der Helfer
  neu, damit Übersicht und Prüfpunkte stimmen.
- **Erkennen ohne Ausführen:** `WordPress::detect()` liest `wp-includes/version.php` per Regex
  (nicht `require`). Die Übersicht kostet so keinen WP-CLI-Lauf. WordPress muss im
  Dokumentenverzeichnis liegen (Unterordner-Installationen erkennt es nicht).
- **Intelligent aktualisieren:** Probe der Startseite über 127.0.0.1 mit `--resolve` (Status < 500,
  keine „critical error“-/Fatal-/DB-Fehlerseite), Stand (`wp db export` + Kopie von `plugins`/`themes`
  + Kernversion in `meta.json`) unter `<jail>/sitetool/snapshots/` bzw. `/var/lib/sernuvio/sitetool-homes/<hash>/`
  — außerhalb des Dokumentenverzeichnisses, drei werden behalten. Antwortet die Seite vorher und
  danach nicht mehr: Ordner zurück, `core update --version=<alt> --force`, `db import` (Exit 3,
  `rolled_back` im Ergebnis). Ein Screenshot-Vergleich wie im WP Toolkit fehlt bewusst (bräuchte
  einen Browser je Lauf). Stände lassen sich auch von Hand zurückspielen (`wp-rollback`).
- **Automatisch:** Einstellung je Webseite `off|minor|all` (+ intelligent); `bin/scheduler.php` ruft
  `WordPress::autoUpdate()` zur Stunde `wordpress.auto_update_hour` (Vorgabe 3), einmal am Tag
  (`last_auto`). Läuft ohne Anmeldung: die Prüfung „Paket erlaubt `wordpress`“ macht `autoUpdate`
  selbst über das Besitzerkonto (Schalter `$system`).
- **Härtung:** `wp-harden` setzt `DISALLOW_FILE_EDIT` (optional `shuffle-salts`). Webserver-Regeln
  je Webseite (`harden`, `xmlrpc` in `wordpress_sites`) über `WordPress::forVhost()` →
  `$wordpress` in beiden Vorlagen: nginx als `if ($uri ~* …)` in der Server-Phase (wie Drupal),
  Apache als `RewriteRule` direkt nach der Sperre (wie BotBlocker). Gesperrt: wp-config(-sample).php,
  readme.html, license.txt (404), PHP in `wp-content/uploads` (404), PHP direkt in `wp-includes/` (404),
  `xmlrpc.php` (403). Die vier Zeilen je Server stehen wörtlich in der Positivliste von `sernuvio-apply`.
- **wp-cron:** „Vom Panel übernehmen lassen“ legt eine geplante Aufgabe `url`
  `/wp-cron.php?doing_wp_cron` alle 5 Minuten an (`cron_task_id`) und reiht `wp-cron-off`
  (`DISABLE_WP_CRON`) ein; zurück löscht die Aufgabe und entfernt die Konstante.
- **Staging:** Webseite kopieren (`WebsiteCopy`, Administratoren), auf der Kopie „Adressen ersetzen“
  (Vorschlag: Host aus `siteurl` → Domain der Kopie), robots noindex setzen.
- **Prüfpunkte** (`WordPress::checks`, Stufen wie `WebsiteSecurity`): nie geprüft, Kern veraltet
  (high), Plugins/Themes veraltet, Datei-Editor an, WP_DEBUG sichtbar, Webserver-Regeln aus, Konto
  `admin`, xmlrpc offen, Wartungsmodus hängt, inaktive Plugins.
- **Installieren und Aufräumen:** `wp-plugin-install` (optional `--activate`), `wp-theme-install`,
  `wp-plugin-delete`, `wp-theme-delete`, `wp-theme-activate` — nur über Slugs aus dem offiziellen
  Verzeichnis, nie eine Adresse oder ein ZIP aus dem Auftrag. Dazu `wp-debug-off` (WP_DEBUG und
  WP_DEBUG_DISPLAY aus) und `wp-index-on|off` (`blog_public`). Löschknöpfe fragen über
  `data-sv-confirm` am Knopf nach (app.js liest dafür `submitter`).
- **Beheben** (`WordPress::fixable()`, `fix()`, `POST …/wordpress/fix`, Vorgang `wp-fix`): ein Knopf je Prüfpunkt und einer für alle, auch in App, API und auf Knoten. Neuer Prüfpunkt: Schritt in
  `fixable()` und bei Bedarf in `FIX_STEPS` samt `fix()` im Helfer. Aktualisiert wird intelligent und zuerst. Vor dem Löschen inaktiver Plugins und dem Sperren von `xmlrpc.php` wird gefragt; in einem
  WordPress-Netzwerk wird nicht gelöscht. Das Konto `admin` bleibt Handarbeit. **Falle:** Ohne Isolation gehört `wp-config.php` der Oberfläche (0640); vor jedem Schreiben
  ersetzt `configWritable()` im Helfer sie durch eine gleiche Datei des Webserver-Kontos. Nur mit nachgebautem WP-CLI geprüft.
- **Benachrichtigung:** schlägt eine Aktualisierung fehl oder wird sie zurückgerollt, meldet
  `NotificationManager::wordpressUpdate()` das einmal je Serie (`wordpress.<id>`); ein gelungener Lauf
  beendet die Serie still. Die Übersichtskarte „Sicherheit und Pflege“ auf dem Dashboard zeigt offene
  Aktualisierungen, Schadcode-Funde und für Administratoren die Ampel (ohne Firewall-Abfrage).
- **WP-CLI** holt `install.sh` aus `wp-cli/builds` (gh-pages) und prüft die veröffentlichte SHA-512.
- Getestet in der Prüfumgebung mit einem **WP-CLI-Testdouble** (`/opt/sernuvio-test/wp`, wordpress.org
  ist dort nicht erreichbar): Scan, Aktualisieren mit Rückrolle bei kaputter Startseite, Plugins,
  Wartungsmodus, Härtung, Prüfsummen, Ersetzen, Rückrollen, wp-cron, Auto-Update aus dem Planer,
  Webserver-Regeln mit echtem nginx und Apache (404/403 geprüft). **Nicht** gegen echtes WP-CLI und
  echtes WordPress getestet.

## Schadcode-Suche

`/websites/{id}/malware` (`MalwareController`, `MalwareScan` auf `PackageJobs`, derselbe Helfer,
Vorgang `malware-scan`, `BINARY_KEY = php`), Kachel und Leisteneintrag unter „Sicherheit“, Funktion
**`malware`**. API `GET`/`POST /websites/{id}/malware`, MCP `get_malware_scan`, `start_malware_scan`.
Läuft als Konto der Webseite und **löscht nichts**. Quellen: eigene Muster (`malwareRules()` im Helfer:
verschleiertes eval, Ausführung von Anfrage-Eingaben, bekannte Webshell-Kennungen, `preg_replace /e`,
lange base64-/Hex-Blöcke; dazu PHP in `wp-content/uploads` und PHP-Code in Bilddateien), bei WordPress
`core verify-checksums` und `plugin verify-checksums --all`, ClamAV, wenn `clamscan` in sitetool.ini
eingetragen und vorhanden ist (install.sh installiert es **nicht**: ~1 GB RAM je Lauf). Grenzen: 4 MB je
Datei, 300 000 Dateien, 20 Minuten; `.git` und `node_modules` übersprungen, Symlinks nicht verfolgt.
ClamAV nur mit Testdouble geprüft.

- **Quarantäne** (`malware-quarantine`, `malware-restore`, `POST /websites/{id}/malware/{quarantine,restore}`):
  verschiebt Dateien nach `<sitetool-home>/quarantine/<stamp>-<hex>/file` (0600, mit `entry.json`),
  außerhalb des Dokumentenverzeichnisses; nichts wird gelöscht. Das Panel nimmt **nur Pfade, die die
  letzte Suche gemeldet hat** (`MalwareScan::quarantine`); der Helfer prüft zusätzlich relative Pfade
  ohne `..`, löst auf und verschiebt nur echte Dateien innerhalb der Webseite (Symlinks werden
  übersprungen). Zurücklegen nur, wenn am alten Ort nichts liegt. Die Liste kommt im Ergebnis zurück
  (`<id>.quarantine.json`), verschobene Dateien fallen aus der Fundliste.
- **Zeitplan** je Webseite `off|daily|weekly` (`website_malware`, Migration 057,
  `POST /websites/{id}/malware/schedule`), aus dem Planer über `MalwareScan::autoScan()` zur Stunde
  `malware.auto_scan_hour` (Vorgabe 4); ohne Anmeldung prüft er das Paket des Besitzers selbst.
  Funde meldet `NotificationManager::malwareFindings()` (`malware.<id>`), mit Entwarnung, sobald eine
  spätere Suche nichts mehr findet.
- **Endgültig löschen** (`malware-purge`, `POST /websites/{id}/malware/purge`, Eintrag oder `all`):
  löscht im Zuhause des Helfers `file` und `entry.json`, nur Einträge der festen Namensform.
- **Fehlalarme** (`website_malware_ignore`, Migration 059, `POST /websites/{id}/malware/ignore`):
  der Helfer hängt jedem Fund `hash` (sha1 der Datei, ≤ 32 MB) an; stumm gilt Pfad + Prüfsumme, ohne
  Prüfsumme (WP-Prüfsummenfehler) Pfad + Regel. Ändert sich die Datei, kommt der Fund wieder.
  Gefiltert in `MalwareScan::info` und vor der Benachrichtigung; nur gemeldete Funde lassen sich
  stummschalten.

## Sicherheitsprüfung

`/security-audit` (nur Administratoren, `SecurityAuditController`, `SecurityAudit`,
`templates/security/audit.php`, Sprachschlüssel `secaudit.*` — `audit.*` gehört dem
Ereignisprotokoll). Ampel je Webseite (rot = mindestens ein `high`, gelb = `medium`) aus
`WebsiteSecurity::advise()` mit den billigen Fakten (HTTPS, PHP-Pflegestand, Isolation, Pool, WAF —
Zertifikate und Sicherungen bleiben im Reiter der Webseite), WordPress-Prüfpunkten und der letzten
Schadcode-Suche (nie / älter als 30 Tage / Funde). Server: Administratoren ohne 2FA, 2FA nicht Pflicht,
Verwaltung aus jedem Netz, Firewall (fehlt / unbekannt / aus), WP-CLI und ClamAV fehlen, Redis ohne
Kennwort, Summen ohne
HTTPS / ohne Isolation / PHP ohne Pflege. API `GET /security-audit`, MCP `security_audit`.

**Fehlende Werkzeuge per Knopf** (ClamAV, WP-CLI, Kennwort für Redis): Auftrag `tools` an `sernuvio-update`, der nur die Skripte aus `TOOLS` startet (`deploy/clamav.sh`, `wp-cli.sh`, `redis-secure.sh`; abschaltbar mit `allow_tools = 0`).
`ACTION_TOOLS` steht wie `games` nicht in `UpdateManager::ACTIONS`. ClamAV wird unter 2400 MB Arbeitsspeicher samt Auslagerung nicht angeboten (`MalwareScan::clamFits()`): Ein Lauf lädt rund 1 GB.

**Arbeitsspeicher** (`deploy/memory.sh`, beim Einrichten und bei jedem Update): Rspamd ohne den zweiten Prüfprozess, wenn der Proxy selbst prüft, und der PHP-Pool `www` startet Prozesse erst bei Bedarf. Von Hand geänderte Pools bleiben.

## Unterdomains

Eine Unterdomain ist eine **eigene Webseite** mit eigenem Verzeichnis (Aliase = weitere Namen für
dasselbe Verzeichnis bleiben in den Einstellungen). Keine Spalte `parent_id`: die Zuordnung ergibt
sich aus dem Namen (`Subdomains::closestParent`) und demselben Besitzer; Webseiten ohne Kundenkonto
dürfen unter jeder Hauptdomain hängen. Karte `#sv-subdomains` in der Übersicht der Webseite
(`templates/websites/subdomains.php`), `POST /websites/{id}/subdomains` (`SubdomainController`, auch
für Webseiten auf Knoten im Router freigegeben): baut aus Label + Domain die Felder des
Anlegeformulars und ruft **`WebsiteController::store()`** — kein zweiter Anlegeweg, Paketgrenzen,
belegte Domains und Platzierung gelten unverändert; Kunden landen in `HostedWebsiteController::create`.
`www` ist kein Label. Die Webseitenliste stellt Unterdomains hinter ihre Hauptdomain
(`Subdomains::order`), der Plesk-Bestand vermerkt `parent` und ordnet ebenso (Plesk-Unterdomains
waren schon vorher eigene Domains mit `htype = vrt_hst` und wurden als Webseiten übernommen).

## Seitenvorschau ohne DNS

Jede verwaltete, lokale Webseite bekommt eine Adresse `<domain-mit-strichen>-<hmac8>.<vorschau-domain>`
(`SitePreview::hostFor`, HMAC mit `App::config('secret')`, also nicht erratbar). Einstellung unter
`/settings/system/extras` (`HostingExtrasController`, `templates/settings/extras.php`, gespeichert in
`panel_settings`: `preview_domain`, `preview_cert`, `preview_key`; Pfade nur unter `/etc/`). Ändert sich
etwas, schreibt `VhostManager::rewriteAll()` alle verwalteten Webseiten neu und wendet einmal an.

- In beiden Vorlagen ein eigener Server-Block bzw. VirtualHost (80, mit Zertifikat auch 443), der an
  `<target>://127.0.0.1` mit `Host: <domain>` weiterreicht (`target` = https, wenn die Webseite https
  hat — sonst leitet ihr Block um) und Links umschreibt: nginx `sub_filter` (http, https, www und
  JSON-escaped `https:\/\/`), `proxy_redirect`; Apache `mod_substitute`, `ProxyPassReverse`.
  `Accept-Encoding` wird entfernt, damit der Filter Klartext sieht. `X-Robots-Tag: noindex`.
  Geschützte Verzeichnisse und Sperren gelten, weil die Anfrage den normalen Block durchläuft.
- Zeilen stehen wörtlich in der Positivliste von `sernuvio-apply`; `access_log off;` gibt es dort
  bewusst nicht (die Regel für `access_log %logpath%` greift zuerst).
- Hotlink-Schutz lässt den Vorschau-Host zu. Link „Vorschau“ in den Fakten der Webseite.
- install.sh: `a2enmod substitute ssl`.

## Seiten-Cache je Webseite

nginx-FastCGI-Cache, Zone `sernuvio` in `/etc/nginx/conf.d/sernuvio-cache.conf` (install.sh legt sie an,
prüft `nginx -t`, entfernt sie bei Fehler), Ablage `/var/cache/nginx/sernuvio`. `PageCache`,
`PageCacheRepository`, Tabelle `website_cache` (Migration 058), Funktion **`cache`** (in `OPERABLE`,
für alle Pakete). Karte im Reiter Einstellungen (`templates/websites/cache.php`, `PageCacheController`,
`POST /websites/{id}/cache`, `/cache/purge`). Apache: nicht verfügbar.

- Umgangen bei POST/PUT/DELETE, Query-String, Cookies (`wordpress_logged_in`, `comment_author`,
  `woocommerce_items_in_cart`, `PHPSESSID`, …) und Pfaden wie `/wp-admin/`, `/cart/`, `/checkout/`,
  `/warenkorb/` (Variable `$sv_nocache`). Antworten mit `Set-Cookie` speichert nginx ohnehin nicht.
- Leeren = Generation im Schlüssel erhöhen (`fastcgi_cache_key … :<gen>`); alte Einträge laufen über
  `inactive` aus. Kein Cache, wenn die ganze Seite passwortgeschützt ist. Kopfzeile `X-Cache`.
- **Kein Redis-Objektcache je Webseite:** Redis ist ein gemeinsamer Dienst (rspamd, Game-Panel);
  ein Kennwort für alle trennt Webseiten nicht voneinander.

## Redis mit Kennwort

`deploy/redis-secure.sh` (Funktion `redis_absichern`, auch allein: `sudo bash deploy/redis-secure.sh`).
Grund: Redis lauscht auf 127.0.0.1, dorthin kann jeder Prozess, auch PHP einer Kundenwebseite; ohne
Kennwort wären die Bayes-Daten von rspamd und die **Sitzungen und Warteschlange des Game-Panels**
(Pterodactyl mit `--session=redis --queue=redis`) offen. Reihenfolge, damit nichts ausfällt: Kennwort
nach `/etc/sernuvio/redis.pass` (0600; ein vorhandenes `requirepass` wird übernommen) → rspamd
`local.d/redis.conf` (`password = …`, root:_rspamd 0640) und Game-Panel `.env` (`REDIS_PASSWORD`) →
`requirepass` in der Redis-Konfiguration und sofort per `CONFIG SET` → rspamd neu laden,
`config:clear`/`config:cache` und `pteroq` neu starten → prüfen (ohne Kennwort NOAUTH, mit PONG).
Das Kennwort steht nie auf einer Befehlszeile (`REDISCLI_AUTH`). `mail-dns.sh` und `game-panel.sh`
rufen es nach dem Schreiben ihrer Konfiguration auf; die Redis-Prüfung in `mail-dns.sh` nutzt das
Kennwort. Die Sicherheitsprüfung meldet „Redis ohne Kennwort“ (`SecurityAudit::redisOpen`, PING auf
6379, 0,3 s) und nennt das Skript. Geprüft mit echtem Redis (ohne systemd): erster Lauf, Wiederholung,
Kennwort bleibt, rspamd-Datei nach erneutem Schreiben wieder ergänzt.

## Anmeldung ins WordPress-Backend

`POST /websites/{id}/wordpress/login` (`WordPressController::login`, Knopf auf der Seite und je Zeile in
der Übersicht, öffnet in neuem Tab). `WordPress::loginLink()` ruft `runNow('wp-login')` (synchron, kein
Auftrag, `queue()` lehnt `wp-login` ab). Der Helfer schreibt ein Must-Use-Plugin
`wp-content/mu-plugins/sernuvio-login.php` und eine Option `sernuvio_login_<sha256(token)[0:32]>` (60 s,
`autoload=no`, alte werden gelöscht); das Plugin prüft auf `init`, löscht die Option **vor** dem Anmelden
(einmalig) und setzt das Cookie des ersten Administrators. Das Token steht nur im Ergebnis (`MARKER`-Zeile,
von `runNow` aus der Ausgabe entfernt), nie in einer Datei des Panels. `Response::toWebsite()` leitet nur
zu Namen der Webseite (Domain, www, Aliase, Vorschau) weiter, mit `no-store` und `no-referrer`; zeigt
`siteurl` woanders hin, wird die URL mit der Domain neu gebaut. Protokoll `wordpress_login`.

## Schwachstellen-Feed

`VulnDb`, `bin/vulndb.php`, Wordfence Intelligence v3 (Scanner-Feed,
`https://www.wordfence.com/api/intelligence/v3/vulnerabilities/scanner`, `Authorization: Bearer`,
kostenloser Schlüssel, auch gewerblich). Schlüssel unter `/settings/system/extras` (`vulndb_api_key`).
Der Planer startet den Abruf einmal am Tag zur Stunde `wordpress.vulndb_hour` (Vorgabe 2) im
Hintergrund; nach einem Fehlschlag erst nach drei Stunden wieder.

- Der Feed (~80 MB) wird **gestreamt** gelesen (`VulnDb::records`: Klammertiefe mit Blick auf
  Zeichenketten, `strcspn` statt Zeichenschleife, Objekt- oder Listenform; 83 MB in 0,6 s, 4 MB
  Speicher). Behalten wird nur, was zu installierten Plugins/Themes/Kern passt (`wanted()`, auch aus den
  Spiegeln der Knoten) → `storage/vulndb/index.json`. Der Versionsabgleich (`affected`, `findings`)
  läuft bei jedem Aufruf, eine Aktualisierung beendet den Fund sofort.
- Prüfpunkt `wp_vulnerable` (high) in `WordPress::checks` → WordPress-Seite (Liste mit CVSS und
  „behoben in“), Übersicht, Sicherheitsprüfung, API. Neu installierte Plugins zählen erst nach dem
  nächsten Abruf.

## WordPress und Schadcode-Suche auf Hosting-Knoten

`LOCAL_ONLY` ist für beide aus. Auf dem Hauptserver reiht `PackageJobs::queue` wie bei Composer über
`ClusterHosting::request(<name>-queue)` ein; `state()` holt `<name>-status` und legt die `info` des
Knotens als Spiegel ab (`<id>.remote.json`). `WordPress::info/detect/snapshots` und `MalwareScan::info`
lesen für entfernte Webseiten diesen Spiegel (Einstellungen und Zeitplan bleiben auf dem Hauptserver).
Knoten (`HostingNodeController::siteTool`): `wordpress-queue|status|login|settings`,
`malware-queue|status`, jedes Feld neu geprüft. `wordpress-settings` speichert Härtung/XML-RPC auf dem
Knoten und schreibt dessen Server-Block (`HostedProtection::applyVhost`).

- **Behobener Fehler:** Der Knoten hat keine Anmeldung; `allowedOnWebsite()` lehnte delegierte
  Aufträge (auch Composer, Python, Node.js) deshalb ab. `receive()` läuft jetzt in
  `PackageJobs::asSystem()` — die Berechtigung prüft der Hauptserver.
- Offen: wp-cron-Übernahme (wirft `wordpress.cron_remote`), Benachrichtigungen bei Funden/Rückrolle
  entstehen auf dem Knoten, nicht im Hauptpanel.

## Laravel (PHP-Anwendungen mit artisan)

`/websites/{id}/phpapp` (`PhpAppController` auf `PackageController`, `PhpApp` auf `PackageJobs`,
`templates/phpapp/index.php`), Kachel und Leiste „Entwicklung“, Funktion **`phpapp`** (Pakete mit
`nodejs` bekommen sie, Migration 060). Nur isolierte Webseiten, nur Hauptserver (`LOCAL_ONLY`).
Root-Helfer `deploy/sernuvio-phpapp` (`/etc/sernuvio/phpapp.ini`: `panel_user`, `php`,
`php_pattern = /usr/bin/php{version}`, `composer`, `memory_max`; Variable `SERNUVIO_PHPAPP`).

- **Webstamm** `websites.web_dir` (`''` oder `public`): `VhostManager::render` hängt ihn an
  `$documentRoot` — nur isoliert, weil dort der ACME-Pfad getrennt liegt. Achtung: `render()` extrahiert
  `$data` mit `EXTR_SKIP`, die Vorlage sieht also die **lokale** Variable `$documentRoot`; sie wird
  vor `$data` umgesetzt. `SiteIsolation::enabled` hängt am unveränderten `document_root`.
- **Veröffentlichen** (Auftrag `deploy`, als Konto der Webseite): composer install --no-dev (wenn
  composer.json), optional `migrate --force`, `config:cache`, `route:cache`, `view:cache` (diese drei
  nicht entscheidend), `storage:link` (wenn `public/storage` fehlt), `queue:restart`. Nach jeder
  Git-Veröffentlichung, wenn eingeschaltet (`bin/git-worker.php` → `PhpApp::afterGitDeploy`, prüft
  das Paket des Besitzers; der Composer-Haken entfällt dann).
- **artisan** nur aus einer festen Liste (Panel = Helfer, Test).
- **Dienste** (`apply|restart|disable|status|logs`, synchron): `sernuvio-phpapp-<konto>.service`
  (`queue:work --sleep=3 --tries=3 --max-time=3600`, optional `--queue=`, `Restart=always`, damit
  `queue:restart` neuen Code lädt) und `…-schedule.timer` + `.service` (`schedule:run` jede Minute),
  beide mit `NoNewPrivileges`, `ProtectSystem=strict`, Schreiben nur im Jail und im Zuhause
  `/var/lib/sernuvio/phpapp-home/<konto>`. Beim Löschen der Webseite `PhpApp::retire`.

## Docker-Container je Webseite

`/websites/{id}/docker` (`DockerController`, `DockerApps`, `DockerCatalog`), Funktion **`docker`** (für kein Paket voreingestellt), Tabelle
`docker_apps`. Nur isolierte Webseiten, nur Hauptserver. Übersicht aller Container und Freigaben: `/settings/system/docker` (nur lesen,
Administratoren). Root-Helfer `deploy/sernuvio-docker` (`/etc/sernuvio/docker.ini`, Variable `SERNUVIO_DOCKER`).

- **Einrichten:** `sudo sernuvio-docker --setup` installiert Docker (apt), gibt den Katalog frei (`apps = *`) und legt das Netz an. `install.sh
  --with-docker` und der Schalter in der Web-Einrichtung (Vorgabe aus) rufen dasselbe auf. Dazu `--allow IMAGE`, `--deny IMAGE`, `--list`.
  Das Panel kann das nicht: Die sudo-Regel erlaubt nur den Aufruf ohne Argumente. Die Freigabe einzelner Images für Webseiten hat bewusst keinen Knopf.
- **Fertige Apps:** `CATALOG` im Helfer (Image, Datenordner, flüchtige Ordner) und `DockerCatalog::APPS` im Panel (Name, Port, Umgebung);
  ein Test vergleicht. Aufnehmen nur, was unter einem fremden Konto, ohne Sonderrechte und schreibgeschützt läuft **und** nicht ohne Anmeldung
  offen im Netz steht (Node-RED deshalb nicht). Texte `docker.app_<kennung>` und `…_after`. Neue App zuerst mit
  `bash tests/docker.sh --real <kennung>` starten.
- **Wie:** `docker run` als Einheit `sernuvio-docker-<konto>.service`, `--user` der Webseite, `--cap-drop ALL`, `no-new-privileges`,
  `--read-only`, Grenzen für Prozesse, Speicher, CPU, nur `127.0.0.1:<port>`, `--env-file` (root, 0600), einziger Ordner
  `<site>/.docker-data` (Punktordner: beide Vorlagen liefern ihn nicht aus). Alle hängen im Netz `sernuvio` mit
  `enable_icc=false`: Container verschiedener Webseiten erreichen sich nicht.
- **userns-remap ist nicht nötig und wird umgangen** (`--userns host`): Kein Prozess im Container ist je root, und umgerechnet wäre das Konto ein
  anderes und könnte nicht nach `/data` schreiben. Bis 0.18 verlangte der Helfer es und hätte damit nie funktioniert. Auf Spielhosts
  verträgt sich Wings nicht damit. `require_userns` in alten docker.ini wird ignoriert.
- **Laden im Hintergrund:** `docker run` holt ein fehlendes Image selbst; solange es den Container nicht gibt, zeigt das Panel „wird geladen“
  (`DockerApps::state()`). Aktualisieren läuft als `sernuvio-docker-pull-<konto>` und startet danach neu. Alte Images räumt niemand auf.
- **Sicherungen** (`BackupManager::create()` ruft `freeze()`/`thaw()`): Der Container steht, solange das Archiv entsteht, und seine Dateien werden für das
  Panel lesbar gemacht. Sonst scheiterte `tar` an Dateien mit 0600 und damit die ganze Sicherung. Ein Timer weckt ihn spätestens nach 15 Minuten.
- **API:** `GET /containers` (`DockerApps::inventory()`, rein), `POST /websites/{id}/docker/{start|stop|restart}`; benutzt von der Home-Assistant-Integration (eigenes, öffentliches Repository `ha-sernuvio`).
- **Weitergabe** wie Node.js: `VhostManager` nimmt `NodeApps::proxyPort() ?: DockerApps::proxyPort()`; gemeinsamer Portbereich (node.ini), je
  Webseite nur eins von beiden. Umgebung verschlüsselt (`Crypto`).
- Geprüft: `bash tests/docker.sh` (nachgebautes Docker). **Nicht geprüft:** die Apps mit einem echten Docker (`--real`), die Startskripte der Images
  nur gelesen; ein echter Lauf mit systemd und apt.

## Eigene Docker-Container

`/containers` (nur Administratoren, `Core\Containers`, `ContainerController`, `ContainerRepository`, Migration 082, `templates/containers/`): beliebige Images anlegen, ändern, aktualisieren, schalten und löschen, unabhängig von
Webseiten. Die Liste zeigt auch fremde Container; die lassen sich nur schalten und lesen. Die frühere Seite `/settings/system/docker` führt hierher.

- **Anderes Schutzkonzept als bei Webseiten:** Dort entscheidet `docker.ini`, welches Image läuft. Hier ist das Image frei, dafür legt der Helfer fest, was ein Container erreicht (`containerSpec()`, `containerJob()`): **nie** ein Ordner
  des Servers, nur eigene Volumes, kein `--privileged`, kein Netz des Servers, kurze Liste von Capabilities, Grenzen für Speicher, Prozessor und Prozesse. Neue Felder nur mit fester Form. Abschalten: `allow_containers = 0` in `docker.ini`.
- **Gebaut wird im Hintergrund** (`sernuvio-container-<nr>`, `sernuvio-docker --container=<nr>`), der Stand liegt in `/var/lib/sernuvio/containers/<nr>.job`. Die bisherige Fassung heißt solange `svc-<nr>-old`; startet die neue nicht, kommt sie zurück.
- Ordner, die das Image als Volume nennt, bekommen von selbst ein eigenes Volume, sonst wären die Daten nach jeder Änderung weg. Der Name des Volumes hängt am Pfad.
- Ports ab 1024, nicht aus den Bereichen von Node.js und der virtuellen Maschinen. Öffentliche Ports gehen an ufw vorbei; das Formular sagt das.
- **Gemeinsames Netz** (`svg-<name>`): Container mit demselben Namen erreichen sich. Alle anderen sehen sich nicht.
- **Einrichten** per Knopf: Auftrag `tools` mit `docker` (`deploy/docker-setup.sh`), derselbe Weg wie ClamAV.
- Vorlagen in `Containers::PRESETS` (Lizenz und Adresse Pflicht). Datenbanken darin nur auf 127.0.0.1.
- **Grenzen:** nur der Server mit dem Panel, keine Sicherung der Daten, kein Compose, keine privaten Registrys, kein HTTPS davor (dafür der Container einer Webseite).
- Geprüft: `bash tests/docker.sh` mit nachgebautem Docker, im Browser über die Demo.

## Virtuelle Maschinen

`/vms` (`VmController`, `Core\VmManager`, `VmSupport`, `VmCatalog`, `VmQuota`, `VmRepository`, Migration 069, `templates/vms/`), Funktion **`vms`** (für kein Paket
voreingestellt), Kontingent am Paket und am Konto. Dahinter steht **Incus**, bedient nur vom root-Helfer `deploy/sernuvio-vm` (Variable `SERNUVIO_VM`, Vorgaben
`/etc/sernuvio/vm.ini`, Stand `/var/lib/sernuvio/vms`). Der Panel-Benutzer darf nie in die Gruppe `incus-admin`: Wer mit Incus sprechen darf, ist root.

- **Unterstützung** prüft `VmSupport` sofort und ohne root; der Hinweis steht oben auf der Seite, auch vor der Einrichtung. Ohne KVM bleiben Container, im
  Container oder auf altem System nichts. Incus gibt es erst ab Debian 13 und Ubuntu 24.04.
- **Platz** prüft `--setup` vor den Paketen (mindestens 16 GB frei). Auf einem vServer fehlt meist KVM; dann gibt es nur Container, und ist er selbst ein Container, gar nichts.
- **Einrichten:** Knopf (Auftrag `vms` an `sernuvio-update`, startet `install.sh --vms-only`), `--with-vms`, Web-Einrichtung (Vorgabe aus). Wie bei den Spieleservern
  steht `ACTION_VMS` mit Absicht nicht in `UpdateManager::ACTIONS`; abschaltbar mit `allow_vms = 0` in `update.conf`.
- **Wem was gehört, steht im Panel; Adresse, Ports und Zustand beim Helfer.** Er fasst nur an, was er angelegt hat (Name `sv<id>` und Kennzeichen `user.sernuvio`). Eine Nummer
  wird nie zweimal vergeben. Eine Zeile verschwindet erst, wenn `status()` die Maschine nicht mehr sieht (`deleting`).
- **Aufträge** laufen als eigene systemd-Einheit weiter (`sernuvio-vm-job-sv<id>`), je Maschine einer. Kennwort-Hash und Schlüssel gehen über die Eingabe an Incus, nie über Argumente,
  und stehen nach dem Lauf nicht mehr im Stand.
- **Speicher:** eigener LVM-Pool in einer Datei. Kein `dir` (keine Grenzen) und kein btrfs (Incus rät für VMs ab). Arbeitsspeicher und Platte werden nie mehr vergeben als da sind; ab 85 %
  Belegung keine Snapshots mehr und ein Eintrag in `Alerts`.
- **Netz:** eigene Brücke `svbr0`, feste Adresse je Maschine, kein IPv6. `netRules()` sperrt Maschinen untereinander, private Netze (Verbund, Metadaten des Anbieters) und alle Dienste
  auf privaten Adressen. Weiterleitungen nur aus `port_min`–`port_max`: DNAT greift vor den Diensten des Servers, Port 443 wäre sonst zu kapern. Diese Ports gehen an ufw vorbei.
- **Konsole** über das Web-Terminal (Modus `vm`), geprüft bei jedem Abruf mit `VmManager::find()`. Anmeldung mit dem root-Kennwort; SSH nur mit Schlüssel.
- **Falle:** SPICE-Modul, UEFI-Firmware und Incus-Agent sind bei Debian und Ubuntu nur „empfohlen“. Ohne sie gelingt das Anlegen, erst der Start scheitert mit „Failed to run: forklimits …“
  (nach den Paketlisten, noch auf keinem Server beobachtet). `vmPackages()` nennt sie ausdrücklich, `completeVmPackages()` holt sie vor jedem Start nach. `reason()` zeigt den Grund aus `qemu.log`.
- **Falle:** Neuere Incus-Versionen reservieren Adressen für das Nachstecken von Arbeitsspeicher. Auf Prozessoren mit 36 Bit (64 GB) startet dann keine VM: „phys-bits too low“ (27.12.2026 auf einem
  Server). `memoryConfig()` schaltet das ab; die Größe ändert sich ohnehin nur bei ausgeschalteter Maschine.
- Neues Betriebssystem: `IMAGES` im Helfer und `VmCatalog` (ein Test vergleicht). Nur Varianten `/cloud`, sonst fehlt cloud-init.
- **Grenzen:** nur der Server mit dem Panel, keine Aufnahme in die Sicherungen. In der App ohne Konsole und ohne Anlegen von Windows.
- Geprüft: `bash tests/vm.sh` und die Seiten mit nachgebautem Incus. **Nicht geprüft:** ein echter Lauf mit Incus, LVM, iptables neben Docker und ufw, die Konsole.

### Windows Server

Nur mit einer ISO-Datei, die ein Administrator selbst hochlädt (`VmWindows`, in Stücken zu 16 MB, setzt fort) oder mit `--iso` aufnimmt. **Nie mitliefern oder von selbst laden:**
Microsoft erlaubt die Weitergabe nicht. Anlegen und neu aufsetzen dürfen nur Administratoren, weil das Vermieten an Kunden einen eigenen Vertrag braucht; der Besitzer darf bedienen.

- **Aufnahme** (`prepareWindows()`, eigene Einheit): Version, Sprache und Editionen stehen am Ende des Abbilds und werden mitgelesen (`wimDescription()`). Daraus entsteht je Version eine kleine
  Start-CD: Windows PE aus der ISO, Treiber, `install.cmd`. Die ISO bleibt unverändert. Fremde Dateien zerlegt nur `nobody` (`low()`), nie root.
- **Treiber:** virtio-win von Fedora, Version und SHA-256 fest im Helfer (Quelle der Summe: nixpkgs), weil Fedora nicht unterschreibt. Neue Windows-Version: `WINDOWS` im Helfer, `VmCatalog::WINDOWS`, neuere Treiber.
- **Installation** ohne das Setup von Microsoft (`diskpart`, `dism /Apply-Image`, `bcdboot`, `unattend.xml`): läuft in jeder Version gleich und fragt nie. Am Ende schaltet Windows sich aus; bleibt es 25 Sekunden aus,
  ist es fertig. Die CD mit dem Kennwort wird danach gelöscht. Platte vor CD in der Startreihenfolge, sonst begänne die Installation nach jedem Neustart von vorn.
- **Remotedesktop** ist nur für eingetragene IPv4-Adressen offen (`rdp_from`, Kette `SERNUVIO-VM-RDP`, ersetzt in einem Schritt mit `iptables-restore`).
- **Bildschirm** (`screen()`): eigener QMP-Anschluss über `raw.qemu`, je Abruf ein Bild und die Eingaben seitdem. QEMU schreibt in eine übergebene offene Datei, weil es selbst keine Rechte hat. Tasten nach Lage
  (`KeyboardEvent.code`), also unabhängig von der Sprache.
- Nur x86_64. Secure Boot ist aus.
- Geprüft: `tests/vm.sh` samt nachgebautem QEMU, Upload und Bildschirm im Browser. **Nicht geprüft:** eine echte ISO-Datei, also Start-CD, `install.cmd`, `unattend.xml` und die Ausgabe von QEMU.

## Themes

`/settings/themes` (nur Administratoren): Farben, Schrift und Formen des Panels über GitHub-Links, dazu „Anpassen“ im Panel. `Core\Themes`, `ThemeController`, `templates/settings/themes.php`.

- **Ein Theme ist nur `theme.json`** mit Werten aus einer festen Liste, das CSS baut das Panel. **Kein fremdes CSS, keine Bilder, keine Schriften
  nachladen:** Damit ließen sich Warnungen verstecken oder Aufrufe an Fremde melden. Unlesbare Themes werden abgelehnt (`CONTRAST`).
- Geholt wird nur auf Knopfdruck von `raw.githubusercontent.com`; der geprüfte Stand liegt in `panel_settings` (`themes`, benutzt: `theme`) und wird bei
  jedem Lesen noch einmal geprüft. Gilt je Panel für alle; hell oder dunkel wählt jeder selbst.
- Standard in der Liste: `404GamerNotFound/Sernuvio-Theme-Example` (öffentlich, MIT, Vorlage samt Anleitung in der README). `resources/themes/example.json` ist
  die mitgelieferte Fassung, bei Änderungen an beiden Stellen nachziehen. Neue Farbe: `COLORS` (Pflichtvorgabe) oder `DERIVED` (richtet sich nach einer
  anderen), `css()` und die README dort. Neue Form: `STYLE` oder `NUMBERS` (samt `CHOICES`), `styleCss()`, Texte `themes.o.*` und `themes.v.*`; ein Test baut jeden Wert.
- **„Anpassen“** (`panel_settings`, `theme_custom`) liegt über dem gewählten Theme (`customize()`). Aus einer Hauptfarbe entstehen lesbare Link- und Symbolfarben. Passt
  es nicht zum Theme, gilt das Theme allein.
- Farben für Fehler und Warnungen sind mit Absicht nicht einstellbar.
- Neues CSS nimmt deshalb `--sv-*`/`--bs-*` statt fester Farben, in der Seitenleiste `--sv-sidebar-strong` statt Weiß und auf Markenfarbe `--sv-on-brand`.
- Nicht betroffen: Web-Einrichtung, phpMyAdmin, Matomo, Webmail und die App.

## Plugins

Anleitung für Autoren: `docs/plugins.md`. Ein Plugin ist ein Ordner mit `plugin.json` und `plugin.php` unter `/opt/sernuvio-plugins/<kennung>`
(`plugins.dir`), also außerhalb des Projekts, damit Updates und Umzüge ihn nicht berühren.

- `Core\Plugins` (laden, prüfen, alle Andockstellen), `Sernuvio\Plugin\Plugin` (die zugesagte Schnittstelle, sonst nur `Refused`),
  `Core\PluginInstaller`, `bin/plugin.php`, `PluginController` (`/settings/system/plugins`). Mitgeliefert, nicht eingespielt: `resources/plugins/demo` und `grav`.
- **Plugins haben die Rechte des Panels.** Deshalb kommen sie nur als root auf den Server, geladen wird nur, was root gehört, und im Panel gibt es
  **bewusst kein Hochladen**. `plugins.allow_unowned` nur zum Entwickeln, nie in `PanelOptions`.
- `App::init()` lädt sie einmal je Prozess, nie als root. Eingeschaltete stehen in `panel_settings` (`plugins`: Kennung → Fassung); ändert sich die Fassung,
  laufen die Migrationen des Plugins (`migrations`-Name `plugin/<kennung>/…`).
- **Jeder Aufruf in ein Plugin geht über `Plugins::call()`**: Ausnahmen werden protokolliert, das Panel läuft weiter. Nach einem Absturz (Speicher, Zeit) wird das
  Plugin übersprungen (`storage/plugins/<kennung>.crashed`), bis man es neu einschaltet. `Refused` und `ApiError` gehen durch.
- Neue Andockstelle: Methode in `Plugin`, Auswertung in `Plugins`, Zeile in `docs/plugins.md` (ein Test vergleicht). Vorhandene Methoden nicht ändern;
  geht es nicht anders, `Plugins::API` erhöhen. Neue Ereignisse mit `Plugins::emit()`; `AuditLog::record()` meldet jeden Eintrag schon von selbst.
- Listen, die Plugins erweitern: `FeatureAccess::all()`, `CmsCatalog::entries()`, `DockerCatalog::apps()`. Nicht die Konstanten dahinter benutzen.
- Texte aus Plugins (`Translator::add/alias`) erst beim Anzeigen auflösen: Beim Laden gibt es noch keine Sitzung, also keine Sprache.
- CMS: Paket nur mit SHA-256; `install.php` des Plugins läuft im PHP der Webseite. Gesperrte Pfade (`denyPatterns`) stehen als `%deny%` in der Positivliste
  von `sernuvio-apply`. Nur Hauptserver, nur Administratoren.
- Docker-Apps aus `plugin.json` liest auch der root-Helfer selbst, mit eigener Prüfung.
- Geprüft: Beispiel-Plugin über den Entwicklungsserver (Seiten, Rechte, Fehler, Absturz, API, Aufgaben), Grav 2.2 aus dem Original-Paket (Installer mit echtem PHP-FPM, Sperren hinter Apache, Anmeldung). **Nicht geprüft:** ein Lauf als root auf
  einem Server, die Sperrregeln mit echtem nginx.
- **Bekannt:** Isolierte Webseiten unter Apache bekommen den Kopf `Authorization` nicht (`CGIPassAuth` fehlt, `.htaccess` ist aus). Grav nutzt `X-API-Token`.

## Teile einer Sicherung zurückholen

`/websites/{id}/backups/{backup}/browse` (`BackupController::browse`, `templates/backups/browse.php`,
Knopf „Einzelne Dateien wählen“ im Wiederherstellen-Bereich, nur lokal). `BackupManager::archiveIndex()`
liest Manifest (`tar -xzOf … manifest.json`) und Inhaltsverzeichnis (`tar -tzf`) einmal je Archiv und legt
es als `index-<id>-<sha1(name:mtime:size)>.json` im Arbeitsordner ab (höchstens 500 000 Einträge);
`browseIndex()` zeigt einen Ordner, auch Ordner, die nur implizit vorkommen. Auswahl
(`POST …/restore-selected`, höchstens 100 Pfade, ganze Ordner zählen als einer): jeder Pfad muss
`validRestorePath()` bestehen (relativ, kein `..`, keine Steuerzeichen, nicht mit `-`) **und** im
Inhaltsverzeichnis stehen (`indexHas()`); Datenbanken nur aus dem Manifest. Der Vorgang läuft wie jede
Wiederherstellung im Arbeiter; Pfade und Datenbanken stehen in `backup_jobs.paths`/`only_databases`
(JSON, Migration 062). `restore()` packt dann nur `manifest.json`, `<files_dir>/<pfad>` und bei Bedarf
`databases` aus (`--no-wildcards --`), leert nie und spielt keine Mail. Datenbanken ganz, nicht je Tabelle.

## Erreichbarkeits-Wächter

`UptimeMonitor` (Planer alle fünf Minuten, `curl_multi`, 20 parallel, 15 s je Abruf), Tabellen
`website_uptime` (Stand) und `website_uptime_hours` (Stundenwerte, 31 Tage), Migration 063. Abruf über
die öffentliche Adresse wie ein Besucher (DNS, Zertifikat wird geprüft, bis 5 Weiterleitungen).
Ausgefallen = keine Antwort, Zertifikatsfehler oder Status ≥ 500; 401/403/404 gelten als erreichbar.
Meldung erst nach zwei Fehlschlägen (`evaluate()`, getestet), Entwarnung beim ersten Erfolg
(`NotificationManager::uptime`, Schlüssel `uptime.<id>`). Nur aktive Webseiten, auch die auf Knoten.
Anzeige: Fakt „Erreichbar 99,9 %“ in der Übersicht, Karte `#sv-uptime` im Reiter Einstellungen
(24 h/7 d/30 d, Antwortzeit, letzte Prüfung), an/aus je Webseite (`POST /websites/{id}/uptime`, Besitzer
oder Administrator). Abschaltbar mit `uptime.enabled = false`. Geprüft: erreichbar (200),
Zertifikatsfehler, nicht auflösbar.

## Sicherheits-Header je Webseite

`SecurityHeaders` (feste Vorlagen `off|standard|strict`, HSTS als eigener Schalter, nur mit HTTPS),
Tabelle `website_headers` (Migration 064), Karte `#sv-headers` im Reiter Einstellungen
(`SecurityHeaderController`, `POST /websites/{id}/headers`, nur lokal verwaltete vHosts). Keine freie
Eingabe: jede mögliche Zeile steht wörtlich in der Positivliste von `sernuvio-apply` (Test vergleicht
`allLines()` mit dem Helfer). nginx: `add_header … always;` in der Server-Phase. **Fallstrick:** eine
location mit eigenem `add_header` erbt keine — der Seiten-Cache setzt `X-Cache` im PHP-Block, deshalb
wiederholt `$serverHeader` dort alle Server-Header (behebt nebenbei, dass `X-Robots-Tag` bei
eingeschaltetem Cache verloren ging). Apache: `Header always set` neben `X-Robots-Tag`. Geprüft mit echtem
nginx (statisch und PHP mit Cache) und `apache2 -t`.

## Junk-Lernen (IMAPSieve)

`mail_junk_lernen` in `deploy/mail-dns.sh`, eigene Datei `92-sernuvio-junk-learn.conf` (bei Fehlern nur
sie entfernt). In Junk verschieben/kopieren → `rspamc learn_spam`, aus Junk heraus → `learn_ham`, außer in
den Papierkorb (Trash/Papierkorb/Deleted Messages) oder innerhalb von Junk. Skripte
`/etc/dovecot/sieve/bin/sernuvio-learn-{spam,ham}.sh` (root, 0755, laufen als vmail) über
`vnd.dovecot.pipe`, rspamd-Controller `127.0.0.1:11334` (lokal ohne Kennwort). Sieve-Skripte werden
vorab übersetzt (`sievec -x '+vnd.dovecot.pipe +vnd.dovecot.environment'`). Dovecot 2.3: `imapsieve_mailbox*`;
2.4: `mailbox Junk { sieve_script … }` in `namespace inbox` und `imapsieve_from Junk`. **Geprüft** mit
echtem Dovecot 2.3.21 und IMAP (nach Junk = learn_spam, zurück = learn_ham, Papierkorb = nichts);
2.4 nur nach Dokumentation, ungeprüft. Roundcube („markasjunk“) verschiebt nach Junk und lernt damit mit.

## Konventionen

- **Keine fremden Produktmarken** in Oberfläche, Texten und Doku, also keine Vergleiche wie
  „Alternative zu …“ oder „wie in …“ mit anderen Panels. Ausnahmen: der Plesk-Umzug (die
  Funktion heißt so, weil sie genau dieses Produkt anspricht) und Dienste, die Sernuvio
  tatsächlich anbindet (Zahlungsanbieter, Webhooks von Git-Plattformen, Spieleserver-Panel,
  MCP-Hinweis). Technologien und Standards (PHP, Git, Node.js, MySQL, WordPress, Let's Encrypt …)
  heißen weiter bei ihrem Namen.

- Code auf Englisch. Jede PHP-Datei beginnt mit `declare(strict_types=1);`, Namespace `Sernuvio\…`,
  ein Typ pro Datei.
- **Alle** sichtbaren Texte laufen über `t('bereich.schluessel')` und stehen in allen vier
  Sprachdateien (`Translator::SUPPORTED`). Das gilt auch für Ausnahmen und Meldungen aus `src/` (`msg.*`). Keine festen Texte in Templates oder Controllern. Fallback ist Deutsch.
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
- **Zentrale Bausteine statt Kopien** (Aufräumen vom 4. Dezember 2026):
  - Einstellung, die im Webserver landet: `VhostManager::refreshWithFlash($website, 'schluessel.not_managed')`
    — schreibt und wendet nur für **verwaltete** Webseiten an und hinterlässt die Meldungen. Nicht
    `write()`/`apply()` von Hand im Controller (die geschützten Verzeichnisse schrieben so auch für
    fremd verwaltete Webseiten eine eigene Konfiguration).
  - Externe Programme mit Frist: `ProcessRunner::run()`; root-Helfer mit JSON-Auftrag auf stdin:
    `ProcessRunner::helper($pfad, $auftrag, $sekunden, $startFehler)` (Mail, PHP-Pool, Isolation —
    vorher ohne Frist). Helfer mit Auftrag in einer Umgebungsvariablen: `ProcessRunner::run()` mit
    `$env` (Composer-Einrichtung) bzw. `PackageJobs` für abgekoppelte Läufe.
  - JSON-Antworten der Oberfläche: `Response::json($daten, $status)` (immer `no-store`, `nosniff`).
  - Läufe des Planers ohne Anmeldung: `FeatureAccess::ownerAllows($website, $funktion)` und
    `PackageJobs::queueAsSystem()`; `PackageJobs::LOCAL_ONLY` für Werkzeuge ohne Knoten-Weg.
  - Bewusst **nicht** zentralisiert: `trusted()`, `rootPath()`, `program()` stehen in jedem root-Helfer
    unter `deploy/` einzeln. Ein gemeinsames Include müsste vor dem Laden selbst geprüft werden und
    wäre eine Datei mehr, deren Besitz über root-Rechte entscheidet.
- Neue Paketangaben immer in **beiden** Profilen ergänzen (`resources/php/debian.php` und
  `rhel.php`) und zusätzlich in den fest eingebauten Profilen von `deploy/sernuvio-php`.

## Darstellung

### Detailseite einer Webseite (`templates/websites/show.php`)

Seit dem 3. Dezember 2026 gegliedert in drei Teile:

1. **Kopf:** Name, Domain, Zustand, rechts die Aktionen; darunter Kennzahlen als Chips
   (`.sv-site-facts`): PHP-Version, HTTPS an/aus, Hosting-Server, letzte Sicherung, Belegung.
   Ein Chip erscheint nur, wenn der Wert bekannt ist.
2. **Bereiche in der Hauptleiste:** Ist eine Webseite geöffnet, klappen unter „Webseiten“ ihr
   Name und ihre Bereiche auf (`.sv-subnav` in `partials/sidebar.php`), eingerückt, kompakter als
   die Hauptpunkte, Gruppen durch dünne Linien getrennt (Übersicht; Dateien und Datenbanken;
   Entwicklertools; Sicherheit; Server und Verwaltung). Keine zweite Leiste neben dem Inhalt —
   der Inhalt hat die volle Breite. Gebaut wird die Liste **einmal** in `show.php` als `$nav`
   (Gruppe → Einträge); ein Eintrag ist ein Reiter (`target` = Kennung des Bereichs, dazu `href`
   als Rückfall), ein Verweis (`href`: eigene Seite oder Reiter eines Hosting-Knotens) oder
   gesperrt (`locked` = Grund, grau mit Schloss). **Neue Bereiche kommen in `$nav`.**
   - Übergabe an die Leiste: `Core\WebsiteNav::publish()`. View::render() erfasst den Inhalt
     vor dem Layout, deshalb liegt die Liste in einer statischen Eigenschaft, wenn die Leiste
     gezeichnet wird. Auf der Detailseite schalten die Einträge ohne Neuladen um (Bootstraps Tab;
     alle Einträge stehen in **einem** `ul.nav`, weil Bootstrap `active` nur innerhalb desselben
     Elternteils abräumt).
   - Unterseiten (`/websites/{id}/files`, `/logs`, `/composer`, `/terminal`, `/statistik`,
     `/hosting/logs` …): `WebsiteNav::forPath()` nimmt die schlanke Fassung aus der Sitzung
     (`$_SESSION['website_nav']`, die letzten zehn Webseiten; nur Beschriftung, Symbol, Verweis,
     Sperre — keine Zähler). Aktiv ist der Eintrag, dessen Verweis ohne Anfrage dieser Pfad ist.
     War die Detailseite in der Sitzung noch nicht offen, zeigt die Leiste Name und Übersicht
     (eine Abfrage, gleiche Sichtbarkeit wie die Detailseite). Die Verweise laufen wie jede
     Adresse durch die Rechteprüfung; eine veraltete Fassung öffnet nichts.
   - Im ausfahrbaren Menü (schmale Bildschirme) sind es gewöhnliche Verweise, kein Umschalten.
   - **Schmale Bildschirme:** zusätzlich die wischbare Zeile `.sv-site-nav` über dem Inhalt
     (`d-lg-none`), mit Ausblendung rechts als Hinweis — die Hauptleiste steckt dort hinter dem
     Menüknopf, und für jeden Bereichswechsel zwei Tipps wären zu viel.
3. **Übersicht** (`templates/websites/overview.php`, Rechnen in `Core\WebsiteOverview`, seit dem 26. Dezember 2026): Zugriffe je Tag mit Fehleranteil,
   Vorschaubild und Eckdaten, dann Erreichbarkeit, Speicher, Sicherungen und Zertifikat, dann Hinweise und „Zuletzt passiert“, unten die Werkzeuge als Liste mit
   ihrem Stand. **Keine Kachelwand mehr:** Das Menü steht links, hier stehen Werte.
   - Nur gespeicherte Werte, beim Öffnen wird nichts gemessen und nichts geholt. Fehlen Daten oder Rechte (`null`), fehlt die Karte; bei Webseiten auf Knoten
     bleiben Erreichbarkeit, Eckdaten und Werkzeuge.
   - Grafiken: `Chart::columns()` (ohne Schrift im SVG, die stünde auf dem Handy sonst winzig da) und `Chart::ring()`.
   - Werkzeuge kommen weiter aus `$groups` in `show.php`; `short` ist der kurze Stand rechts, sonst gilt `note`. Gesperrte stehen als eine Zeile darunter.

Verworfen: eine eigene senkrechte Bereichsleiste neben dem Inhalt (erste Fassung desselben
Tages). Drei Spalten machten den Inhalt auf Laptop-Breite eng, zwei gleich aussehende Leisten
nebeneinander waren verwirrend, und auf den Unterseiten fehlte sie.

Geprüft mit dem Entwicklungsserver und Chromium bei 1440 und 400 Pixel Breite: Umschalten über
die Hauptleiste ohne Neuladen, Unterseite mit und ohne vorherigen Besuch der Detailseite, keine
Unterpunkte auf der Liste der Webseiten.


- **Hauptnavigation** (`Core\MainNav`): wenige Bereiche in der Seitenleiste, verwandte Seiten als Reiter oben auf der Seite (`partials/area-tabs.php`): Webseiten (Zugänge,
  Geplante Aufgaben, WordPress), Server (Leistung, Systemprüfung, Terminal), Sicherheit (Ereignisse), Benutzer (Pakete). Neue Seite: Zeile in `MainNav::own()` mit ihrem Bereich;
  ein neuer Bereich nur, wenn sie nirgends hineinpasst. Selteneres gehört nach `/settings`. Spieleserver stehen für Administratoren erst in der Leiste, wenn sie eingeschaltet sind.
- Bei einer geöffneten Webseite klappen Entwicklertools, Sicherheit und Verwaltung zu (`WebsiteNav::sections()`), ein Punkt an der Gruppe zeigt Warnungen. Gesperrte Einträge stehen
  nur noch in der Übersicht der Webseite.
- Zwei Flächen-Ebenen: `--sv-bg` ist die Seite, `--sv-surface` sind Karten und Kacheln. Sie müssen
  sich unterscheiden, sonst wirkt die Oberfläche flach.
- Heller und dunkler Modus über `data-bs-theme`. Die Wahl liegt in `localStorage`, ein kurzes
  Skript im `<head>` setzt sie vor dem ersten Rendern.
- Für neutrale Knöpfe `.sv-chip` verwenden, **nicht** `btn-light`: das bliebe im dunklen Modus hell.
- Die Seitenleiste teilt sich zwei Klassen: `.sv-sidebar-panel` für die Optik, `.sv-sidebar` nur
  für die feste Leiste ab Desktop-Breite. Das Offcanvas darf `.sv-sidebar` **nicht** bekommen,
  sonst überschreibt `position: sticky` Bootstraps `position: fixed` und das Menü bleibt im
  Textfluss stehen.

### Startseite und Flussbild

`templates/dashboard.php`, `dashboard-flow.php`, `Core\ResourceFlow` (messen, zuordnen), `Core\Sankey` (zeichnen). Das Bild zeigt für diesen Server, wohin Speicherplatz, Arbeitsspeicher und
Prozessor gehen: Bereiche, dann die größten Verbraucher. Kunden sehen nur den Platz ihrer eigenen Webseiten.

- **Gemessen wird nur im Planer**, die Seite liest gespeicherte Stände (`storage/monitor/flow-*.json`). Arbeitsspeicher und Prozessor kommen ohne Sonderrechte aus den cgroups (alle fünf Minuten, ohne Dateicache),
  Platz je Webseite aus `website_usage`, fremde Ordner (Mail, Datenbankserver, Steam, Pterodactyl, Incus, Docker) einmal je Stunde über den root-Helfer `sernuvio-usage`. Der nimmt weder Argumente noch Eingaben und gibt nur Größen heraus.
- Was sich nicht zuordnen lässt, steht als „System und Übriges“ da. Ordner auf einer anderen Platte als die Webseiten zählen nicht mit.
- **Neuer Dienst:** Zeile in `classify()`, neuer Ordner in `AREAS` im Helfer und in `disk()`. Neuer Bereich: `GROUPS`, Text `flow.group_*` und zwei Farben in `app.css` (hell und dunkel, auf Farbenblindheit geprüft).
- Container von Pterodactyl und Docker lassen sich ohne root nicht einzeln benennen. Andere Server des Verbunds sind nicht dabei. Nicht in der App.

### Schnelle Seiten

Gemessen mit 84 Webseiten: Startseite 348 → 15 Abfragen, Sicherheitsprüfung 176 → 8, Systemprüfung 205 → 22 ms.

- **Keine Abfrage je Webseite in Übersichten.** Für Listen gibt es Sammelabfragen (`allStates()`, `lastFailed()`,
  `failing()`) und `MalwareScan::brief()`, das die stummgeschalteten Funde nur liest, wenn es Funde gibt.
- `SystemMetrics::instant()` vergleicht mit den Zählern, die der Planer jede Minute ablegt (`storage/monitor/recent.json`,
  `remember()`), statt 0,2 s zu warten. Nur ohne frischen Stand (älter als zwei Minuten, Neustart) misst sie selbst.
- `SystemCheck::checkSudo()` fragt alle Helfer gleichzeitig ab.
- Migration 067 ergänzt Indizes auf Tabellen, die mit der Zeit wachsen.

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
- Rollen: `admin` sieht und verwaltet alles, `cluster_admin` genauso (dazu die Anmeldung auf anderen Panels). Deshalb immer
  `Role::isAdmin()` fragen, nie mit `'admin'` vergleichen; ein Test prüft das, die App macht es in `Me.isAdmin` ebenso. `user` sieht nur Zugänge, die ihm zugewiesen sind,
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

### Prüfung vom 17. Dezember 2026

Durchgesehen: SQL (nur vorbereitete Anweisungen, Bezeichner über Positivlisten), Ausgaben in
Vorlagen (`e()`), JavaScript ohne `innerHTML` mit Serverdaten, Prozessaufrufe (Argumentlisten oder
`escapeshellarg`, Befehle nur aus der Konfiguration), CSRF, Weiterleitungen, Dateimanager
(`realpath`), Git (nur https/ssh, kein `ext::`), Webhooks (HMAC, `hash_equals`), Rechte je Route
und Webseite. Gefunden und behoben:

- **Abrufe von Kundenadressen folgen keiner Umleitung mehr auf fremde Ziele (SSRF).** Eine Seite
  der Webseite konnte per Umleitung auf `127.0.0.1:…`, interne Netze oder `169.254.169.254`
  zeigen; der Abruf folgte und zeigte die Antwort.
  - Geplante Aufgaben (Adresse): `CronManager::fetchUrl()` folgt höchstens drei Umleitungen
    selbst, jede wieder durch `url()` geprüft (eigene Hostnamen, http/https, kein Port).
  - Vorschaubilder: Chromium läuft mit totem Proxy (`127.0.0.1:9`), `<-loopback>` und nur den
    Hostnamen der Webseite als Ausnahme, diese per `--host-resolver-rules` fest auf ihre geprüfte
    öffentliche Adresse (`publicTargets()`, `FILTER_FLAG_GLOBAL_RANGE`, gegen DNS-Rebinding).
    Ohne öffentliche Adresse keine Aufnahme. Fremde Inhalte (CDN, Schriften) fehlen dadurch.
    Ein PAC-Skript reicht nicht: Chromium nimmt Loopback davon immer aus (getestet).
  - Erreichbarkeits-Wächter: folgt keiner Umleitung mehr; 3xx zählt ohnehin als erreichbar.
    Vorher ließ sich über Umleitungen und die Fehlermeldung das interne Netz abtasten.
  Einordnung: Kunden mit PHP können interne Dienste auch aus ihrem eigenen Code erreichen; die
  Sperre verhindert, dass das Panel selbst dafür der Umweg ist (auch für Konten ohne PHP).
- **Sitzungen laufen ab:** nach `auth.session_idle_minutes` (Vorgabe 720) ohne Aktivität und
  `auth.session_max_days` (Vorgabe 14) nach der Anmeldung, geprüft in
  `SessionRepository::touch()`. Vorher galt eine Sitzung bis zu 30 Tage ohne Aktivität.
- **Anmeldung verrät Konten nicht mehr über die Laufzeit:** `Auth::passwordMatches()` prüft bei
  unbekannter E-Mail gegen einen festen bcrypt-Wert (Kosten 12). Benutzt von Browser und API.
- **Dateiname im Download-Kopf** des Dateimanagers ohne Anführungszeichen und Steuerzeichen,
  dazu `filename*` (RFC 5987).

Bekannt und bewusst so: `login_server.issuer` wird ohne Eintrag aus `HTTP_HOST` gebildet — für
Betrieb unter mehreren Adressen eintragen. `config/app.php` gehört nicht zum Update-Paket; neue
Schlüssel haben deshalb ihre Vorgabe im Code (`App::config(…, Vorgabe)`).

### Prüfung vom 26. Dezember 2026 (Fremdprüfung von 0.24.2)

Drei kritische Funde: PHP-Aufgaben liefen als Panel-Benutzer, Git folgte Verknüpfungen als Zielordner, der Webserver schrieb als root in
Ordner der Webseiten. Behoben an den Stellen oben (Protokolle, Geplante Aufgaben, Git, `SafeFiles`). Dazu:

- **root-Helfer** `sernuvio-update`, `-php`, `-cert` fassen den Auftragsordner nur mit den Rechten des Panel-Benutzers an (`asPanel()`, `jobWrite()` …).
  Der Block ist in allen dreien gleich, ein Test vergleicht. Neue Helfer mit Auftragsordner: denselben Block.
- **`createDocumentRoot()`** in `sernuvio-apply` betritt jede Ebene und übereignet `.`, nie einen Pfad.
- **Mail-Domains** legen Kunden nur mit Nachweis an (`Core\DomainProof`: MX hierher, eigene Nameserver oder TXT `_sernuvio-challenge`); sonst fing ein
  Kunde die Mail anderer Kunden an eine fremde Domain ab. Unterdomains fremder Domains lehnt `HostedWebsiteController::create()` ab. Administratoren dürfen beides.
- **„Passwort vergessen“** gibt es nur mit eingetragener Adresse (`url`), nie aus dem Host-Header. Versand erst nach der Antwort. Ein Zurücksetzen löscht auch die API-Schlüssel.
- **Anmeldesperre:** Eine erfolgreiche Anmeldung löscht nur die Zähler des Kontos, nicht die der Adresse. Bei einem Datenbankfehler (außer fehlender Tabelle) gilt gesperrt.
- **Zahlungen:** Merken und Buchen sind eine Transaktion; bezahlt ist eine Rechnung nur bei passendem Betrag und passender Währung.
- **SQL-Import** mit `--binary-mode --local-infile=0`. Isolierte PHP-Dienste haben `TasksMax=256` und `MemoryMax=60%` (gilt nach dem nächsten Vorbereiten der Webseite).
- **IPv6:** Dem vHost der Oberfläche fehlte dort `ssl` (`deploy/panel-ipv6.sh`, auch beim Update).
- **Bewusst so gelassen:** Webseiten des Administrators sind nicht von selbst isoliert (Hinweis in der Sicherheitsprüfung). Pterodactyl, Wings und WP-CLI kommen
  ohne feste Version, weil sonst deren Sicherheitsupdates ausblieben. Sicherungen sind nicht verschlüsselt.
- Geprüft mit `tests/security.php` und nachgebauten Helfern. **Nicht geprüft:** ein Lauf als root auf einem Server, samt Umzug der Protokolle.

### Prüfung vom 29. Dezember 2026

Oberfläche, API, root-Helfer, Installer und die Webseite durchgesehen. Behoben:

- **Mit dem Namen einer Webseite kamen fremde Postfächer und DNS-Zonen mit.** Wer eine Domain anlegen durfte, deren Mail-Domain oder Zone es hier schon gab, bediente sie danach. `CustomerAccess::nameProblem()` prüft das
  bei Anlage, Umbenennen, API und WHMCS (`HostedWebsiteController::assertOwn()`, auch für Administratoren, die im Namen eines Kunden anlegen). `OwnershipRepository::keepNames()` hält vor dem Löschen oder
  Umbenennen fest, wem die Mail-Domain gehört (`mail_domains.owner_id`, Migration 080). Neue Wege zu einer Webseite brauchen dieselbe Prüfung.
- **Einladung ins Konto mit fremder E-Mail-Adresse:** Ein Konto, dessen Adresse niemand bestätigt hat (`users.email_unproven`), lässt sich nicht einladen. Bestätigt ist sie nach „Passwort vergessen“.
- **Zwei-Faktor-Pflicht gilt auch für die API** (`Router::lacksSecondFactor()`, 403 `second_factor_required_for_admins`), sonst umging sie jeder App-Schlüssel.
- **Anmeldesperre:** IPv6-Absender zählen je /64, und das Kennwort eines Postfachs zählt auch je Adresse, wenn der Aufruf nicht vom Server selbst kommt.
- **Mailinglisten:** höchstens 2000 Empfänger je Stunde und Domain, über alle Listen zusammen.
- **Anmeldedienst (OpenID)** meldet den Menschen an (`Auth::real()`), nicht das Konto, in dem er gerade arbeitet, und lehnt gesperrte Konten ab.
- Node.js- und Laravel-Dienste sehen auch einen abweichenden Ordner der Webseiten nicht mehr.
- Nicht im Einzelnen gelesen: `sernuvio-vm`, `sernuvio-docker`, das WHMCS-Modul, `DnsSecondary`, `Dnssec`, `PushSender`.

### Wartungsmodus (18. Dezember 2026)

**`Core\MaintenanceMode`** — eine weitere Funktion, die Konkurrenzprodukte (Plesk, cPanel) schon
länger haben und die hier fehlte: der Besitzer schaltet seine Webseite selbst in den
Wartungsmodus, mit einer eigenen Adressliste, die währenddessen trotzdem die echte Webseite sieht.
Anders als `VhostManager`s `$suspended` (administrative Sperre des ganzen Kontos, ohne Ausnahme)
ist das jederzeit selbst umkehrbar und für geplante Umstellungen gedacht.

- Tabelle `website_maintenance` (Migration 066): `enabled`, `ips` (Zeilen, über
  `BotBlocker::parseIps()` geprüft wie bei der IP-/Bot-Sperre — dieselbe Schreibweise,
  umgekehrter Sinn: dort sperrt eine Liste aus, hier lässt sie herein).
- Bedienen dürfen Administratoren und Besitzer mit der schon vorhandenen Funktion `robots` (steht
  für „robots.txt und Bot-Sperre“ und damit auch für die eigene Sichtbarkeit der Webseite nach
  außen) — keine neue Funktion, keine neue Migration an `plan_features`.
- Die Wartungsseite ist die vorhandene eigene Fehlerseite für den Code 503 (`ErrorPageManager`,
  `RoutingController`). Beim ersten Einschalten ohne eigene 503-Seite legt `MaintenanceMode::save()`
  eine einfache Standardseite an; eine vorhandene bleibt unberührt und lässt sich wie jede eigene
  Fehlerseite weiter bearbeiten.
- **nginx:** `allow <ip>;` je erlaubter Adresse, `deny all;`, dazu `error_page 403 =503 …` — nur
  wenn eine eigene 503-Seite existiert, sonst bleibt es bei nginx' eingebauter 403-Seite. Dieselbe
  Server-Phase wie die vorhandene IP-/Bot-Sperre (`$sperre()`), beide Listen vertragen sich: eine
  erlaubte Adresse gewinnt unabhängig von der Reihenfolge der beiden `deny`-Ketten.
- **Apache:** `RewriteCond expr "!-R '<ip>'"` je erlaubter Adresse (negiert, ohne `[OR]`, also UND
  verknüpft — die Regel greift nur, wenn *keine* der Adressen passt), dann
  `RewriteRule "^/(?!\.well-known/|\.sernuvio-errors/)" - [R=503,L]`. `-R` ist derselbe
  Ausdruck wie in der vorhandenen IP-Sperre (`$sperre()`), hier nur umgekehrt angewandt. `[R=503]`
  liefert den Code direkt (kein echtes Redirect bei 4xx/5xx), die eigene 503-Seite kommt über das
  schon gesetzte `ErrorDocument 503` aus `$fehlerseiten()` — kein eigener Umweg über 403 nötig wie
  ursprünglich befürchtet, da `RedirectMatch`/`RewriteRule` in Apache einen beliebigen Status
  direkt setzen können.
- Geprüft: beide erzeugten Konfigurationen (ein-/ausgeschaltet, mit/ohne Adressliste, mit
  Node.js-Proxy) mit `nginx -t` und `apachectl -t` gegen echte, lokal installierte Server — nicht
  nur `php -l`.
- API: `GET`/`POST /websites/{id}/maintenance`, MCP-Werkzeuge `get_maintenance_mode` und
  `set_maintenance_mode`.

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
- Mehrsprachige Oberfläche (Deutsch, Englisch, Spanisch, Französisch) mit Browser-Erkennung und Umschalter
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
- Anmeldung der iOS-App über die REST-API (`/auth/login` mit 2FA, eigener App-Schlüssel, der mit
  dem Passwortwechsel endet, Abmelden über `DELETE /auth/token`); App in `Sernuvio-App-IOS`
- REST-API für die App erweitert: Zertifikat anfordern, erneuern und HTTPS einschalten, Sicherung
  einspielen, geplante Aufgaben anhalten/einschalten, Erreichbarkeits-Wächter schalten, Statistik
  je Webseite (`/stats`), Verlauf des Servers (`/server/history`), Dienste in `/server`,
  Ereignisprotokoll (`/events`); jeweils mit MCP-Werkzeug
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
- Spieleserver über die API eines Pterodactyl-Panels: Eggs auswählen, ansehen, importieren und löschen, Limits setzen, Server mit einem Klick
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
    address«). Neue IP → `install.sh` erneut ausführen.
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

- Zertifikate für Webseiten auf Hosting-Knoten: SSL-Reiter im Hauptpanel, Aufträge `cert-*` über
  den signierten Hosting-Kanal, certbot und Erneuerung bleiben auf dem Knoten (siehe
  „Zertifikate auf Hosting-Knoten"). Ungetestet gegen einen echten Knoten.
- Sicherungen und geplante Aufgaben für Webseiten auf Hosting-Knoten: Reiter im Hauptpanel,
  Archive und Planer auf dem Knoten, Herunterladen in Stücken (siehe „Sicherungen auf
  Hosting-Knoten" und „Aufgaben auf Hosting-Knoten"). Ungetestet gegen einen echten Knoten.
- Protokolle, geschützte Verzeichnisse, Weiterleitungen, Hotlink-Schutz und Fehlerseiten für
  Webseiten auf Hosting-Knoten (siehe die Abschnitte dazu). Ungetestet gegen einen echten Knoten.
- Git für Webseiten auf Hosting-Knoten und isolierte Webseiten: Klon im `storage/` des Panels,
  Veröffentlichen ins Jail mit Gruppe und ACL der Webseite, Webhook über den Hauptserver
  weitergereicht und auf dem Knoten geprüft (siehe „Git auf Hosting-Knoten"). Ungetestet gegen
  einen echten Knoten.
- Detailseite einer Webseite neu gegliedert: Kopf mit Kennzahlen, Bereiche aufgeklappt in der
  Hauptleiste unter „Webseiten“ (auch auf den Unterseiten) statt zweier Zeilen Reiter,
  Steckbrief mit kleinem Vorschaubild (siehe „Darstellung").
- REST-API mit Schlüsseln je Konto und MCP-Server darauf (siehe „REST-API und MCP-Server").
- Umzug aus Plesk über SSH: Webseiten, Dateien, Datenbanken samt Benutzern, Postfächer
  (siehe „Umzug aus Plesk"). Ungetestet gegen ein echtes Plesk.
- Node.js-Anwendungen je isolierter Webseite als systemd-Dienst mit Weitergabe durch nginx
  oder Apache (siehe „Node.js-Anwendungen"). Ungetestet mit echtem systemd.
- DNS-Diagnose einer Domain (siehe „DNS-Diagnose").
- robots.txt-Konfigurator je Webseite mit Vorlagen, Prüfung, Tester und noindex, auch für Kunden
  (siehe „robots.txt je Webseite“).
- IP- und Bot-Sperre je Webseite und eigene Firewall-Regeln aus der Oberfläche (siehe
  „IP- und Bot-Sperre je Webseite“, „Eigene Firewall-Regeln“). firewalld ungetestet.
- WordPress-Verwaltung nach dem Vorbild des WP Toolkit mit intelligentem Aktualisieren, Härtung,
  wp-cron, Staging, Installieren und Löschen von Plugins/Themes; Schadcode-Suche je Webseite mit
  Zeitplan, Quarantäne und Benachrichtigung; Sicherheitsprüfung als Ampel; Unterdomains als
  eigene Webseiten (siehe die gleichnamigen Abschnitte). Nur mit WP-CLI-/ClamAV-Testdouble geprüft.
- Seitenvorschau ohne DNS, Seiten-Cache (nginx), WordPress-Anmeldung mit einem Klick, Plesk-Umzug mit
  DNS-Zone, Kunden und Paketen, WordPress/Schadcode-Suche auf Knoten, Schwachstellen-Feed (Wordfence),
  Quarantäne endgültig löschen und Fehlalarme, Laravel (Webstamm, Veröffentlichen, Worker, Planer),
  Docker-Container je Webseite (siehe die gleichnamigen Abschnitte).
- Virtuelle Maschinen und Container mit Incus, mit Konsole, Snapshots und Kontingenten (siehe „Virtuelle Maschinen“).
- Teile einer Sicherung zurückholen, Erreichbarkeits-Wächter, Sicherheits-Header je Webseite,
  Junk-Lernen über IMAPSieve, Redis mit Kennwort (siehe die gleichnamigen Abschnitte).
- Sicherung des ganzen Servers mit Wiederherstellung, FTP- und SFTP-Konten, Schutz beim Mailversand, eigene Zertifikate (siehe die gleichnamigen Abschnitte).

- Neue Webseiten von Anfang an getrennt, Grenze für Mails aus Webseiten, Mailprotokoll und automatische Einrichtung, Als Kunde anmelden, mehrere Zugänge, Wiederverkäufer, Domain ändern, Umzug zwischen eigenen
  Servern, Umzug von cPanel (siehe die gleichnamigen Abschnitte).

**Offen:**
- `tests/real.sh` (über `.github/workflows/real.yml`, Knopf „Run workflow“ oder Zweig `pruefung/…`) spielt Einrichtung, Mail, FTP, Sicherung und Wiederherstellung auf zwei frischen Servern (Ubuntu 24.04, nginx) durch. **Vor jedem
  Release mit Änderungen an Installer, Helfern, Mail oder Sicherung laufen lassen.** Gleich beim ersten Mal (27.12.2026) fand er, was kein nachgebauter Befehl zeigte: Isolation wurde unter Ubuntu 24.04 nie
  eingerichtet (`/run/sshd` fehlt mit `ssh.socket`), OpenDKIM durfte seine Schlüssel nicht lesen und Postfix wies die Mails ab, die Serversicherung scheiterte am 0700-Ordner, Junk-Lernen blieb aus. Dazu das Update von der letzten Version (`update`). Meldet er „Prüfmaschine ist ungeeignet“, belegt GitHub dort selbst Port 443: `gh run rerun --failed`. Offen: Debian 13, Apache.
- FTP-Konten und eigene Zertifikate auf Hosting-Servern.
- Virtuelle Maschinen: auf einem echten Server prüfen, auf Hosting-Servern, Sicherungen, eigene Images.
- App: Protokollsuche auf Hosting-Knoten.
- Node.js: Version je Webseite (nvm/fnm oder mehrere Pakete), Ablaufmeldung bei Absturz,
  Teilpfad statt ganzer Domain (`/api` an die Anwendung, Rest PHP). Python-Anwendungen
  (WSGI/ASGI) können auf demselben Weg gebaut werden.
- Plesk-Umzug: Zertifikate (bewusst nicht, siehe Abschnitt); nicht gegen ein echtes Plesk geprüft
  (Tabellen `dns_recs`, `clients`, `Subscriptions`, `TmplData` nach Dokumentation angenommen).
- WordPress: Installationen in Unterordnern; Screenshot-Vergleich beim intelligenten Aktualisieren;
  Sammel-Härtung der Webserver-Regeln; Unterdomain direkt mit WordPress anlegen; auf Knoten
  wp-cron-Übernahme und Benachrichtigungen im Hauptpanel.
- Objektcache (Redis) je Webseite: erst mit ACL-Benutzer je Webseite oder eigener Instanz.
- Laravel und Docker: auf Hosting-Knoten; Docker-Apps mit echtem Daemon prüfen (`tests/docker.sh --real`);
  mehrere Container je Webseite oder Compose.
- API für Skripte: DNS-Zonen und Mail-Domains anlegen, Dateien hochladen (die App
  kann das über die App-Brücke); Ratenlimit je Schlüssel.
- Sperre: für Webseiten auf Knoten; gepflegte IP-Listen (z. B. Spamhaus DROP) als Option mit
  geprüftem Abruf; DNS-Diagnose zusätzlich gegen die Zone hier vergleichen und regelmäßig
  im Hintergrund laufen lassen (Meldung bei Fehlern).
- Die Positivliste von `sernuvio-apply` kennt die Zeilen der Knoten-Spielart nicht
  (`set $sernuvio_forwarded_https …`, `SetEnvIf X-Forwarded-Proto …`, Prüfpfad): eine
  Konfiguration mit `proxyHealthPath` würde abgewiesen. Klären, ob Knoten diesen Helfer
  überhaupt benutzen.
- Webseiten auf Hosting-Knoten, nächste Schritte in dieser Reihenfolge (Bau nach dem „Muster:
  Reiter, deren Arbeit auf dem Knoten geschieht"): Zugänge (FTP/SFTP), Verbrauch und
  PHP-Einstellungen; Ratenlimit für weitergereichte Git-Webhooks. Danach Umzug einer Webseite bzw. eines Kontos zwischen Hauptserver und Knoten (heute lehnt
  **Benutzer → Hosting-Server** die Neuzuweisung ab, solange Webseiten am alten Ort liegen; der
  Umzug kann auf dem Sicherungsarchiv und `backup-chunk` aufbauen). Für Zertifikate fehlen noch
  Wildcard per DNS-01 und Ablaufmeldungen im Hauptpanel; für Aufgaben die Zählung entfernter
  Aufgaben in der Paketsumme; für Sicherungen die Einstellung der Kopien aus dem Hauptpanel.
- Mail: Junk-Lernen unter Dovecot 2.4 prüfen; MTA-STS und TLS-RPT,
  DMARC nach einer Beobachtungszeit auf `quarantine` (bisher bewusst `p=none`), Webmail auch unter
  webmail.<domain> (bisher nur /webmail/ auf der Adresse der Oberfläche), Roundcube-Updates aus der Oberfläche
- Aufräumen: `src/Core/CustomerAccess.php.tmp` (leer) und `lang/en 2.php` (alte Kopie vom
  25. November, 88 KB, nicht ausgeliefert — `release-paths.sh` lässt Leerzeichen nicht zu) sind beide
  in Git; mit `git rm` entfernen.
- Ein eigener Systembenutzer je Webseite statt eines gemeinsamen Webserver-Benutzers.
  Erst damit sind echte Quoten des Dateisystems möglich (`setquota`) statt der Prüfung
  in der Anwendung.
- Bei überschrittenem Traffic drosseln (Bandbreite begrenzen)
- Verwaltung von Python-Anwendungen (siehe Node.js: derselbe Weg über einen Dienst je Webseite)
- Dateimanager mit Schreibrechten bei getrennten Systembenutzern je Webseite
- Git: Submodule, flache Klone, mehrere Repositories je Webseite
- Vorschaubilder: Aufnahme hinter einem Passwortschutz
- Protokolle: Protokolle von PHP-FPM je Webseite
- PostgreSQL auf Hosting-Servern, beim Kopieren und beim Umzug
- Zertifikate widerrufen und löschen

- Erweiterungen und PHP-Versionen wieder entfernen (bisher nur installieren)
- Remi auf RHEL selbst einrichten (Debian und Ubuntu: Knopf auf der PHP-Seite)
- Der Domainname
  lässt sich noch nicht ändern, weil daran der vHost, die Zertifikate und das Dokumentenverzeichnis hängen.
- Paketierung als herunterladbares Release
- Einrichtung: Deinstallation, unbeaufsichtigte Einrichtung aus einer Antwortdatei
- Serverschutz, Rest: ständiger Virenscanner (bewusst zurückgestellt: Ressourcenbedarf; auf Abruf gibt es
  die Schadcode-Suche, ClamAV optional). ModSecurity und
  Fail2ban sind in der Prüfumgebung getestet, nicht auf einem echten Server; ebenso die Firewall-Regeln.
  Weiter offen: neue Webseiten standardmäßig isolieren (berührt Anlage, CMS-Installation und entfernte
  Knoten), verschlüsselte Sicherungen.
