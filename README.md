# Sernuvio (Panel)

**Beta – Im Test auf mehreren Systemen.** Es kann noch Fehler geben. Nimm zuerst einen Testserver und sichere deine Daten.

Selbst gehostete Webapp zur Hosting-Verwaltung. Sie verwaltet Webseiten, FTP- und
SSH-Zugänge samt Zuweisung an Benutzer, erzeugt die Webserver-Konfiguration je Webseite,
installiert PHP-Versionen und Erweiterungen nach, verwaltet MySQL-Datenbanken, holt
Let's-Encrypt-Zertifikate und bringt einen Dateimanager mit.

Die Oberfläche gibt es auf Deutsch, Englisch, Spanisch und Französisch, in hell und dunkel.

Für eine öffentliche Vorschau gibt es eine [isolierte Demo](docs/demo.md), die ohne Anmeldung
mit Beispieldaten läuft und Aktionen nur simuliert. Sie lässt sich per CLI ein- und ausschalten.

Projektdetails, Konventionen und der aktuelle Stand stehen in [AGENTS.md](AGENTS.md).

## Voraussetzungen

- Ein eigener Server mit Debian, Ubuntu, AlmaLinux oder Rocky Linux
- root für die Einrichtung
- Alles Weitere bringt `install.sh` mit: nginx oder Apache, PHP 8.2 oder neuer mit `pdo`,
  `pdo_sqlite` und `sodium`, PHP-FPM, MariaDB samt `mysqldump`, certbot, git, chromium, tar
  und cron

Ohne die Webserver-Verwaltung läuft Sernuvio auch auf gewöhnlichem Hosting. Die erzeugte
Konfiguration ist dann eine Vorschau zum Kopieren.

## Installation

Auf einem frischen Server reicht ein Befehl. Das Skript bereitet alles vor, was Sernuvio braucht:

```bash
git clone … /opt/sernuvio          # oder das Archiv dorthin entpacken
cd /opt/sernuvio
sudo ./install.sh
```

Lieber im Browser? `sudo ./install.sh --web` zeigt eine Adresse und einen Code. Dort klickst du dich durch und wählst
aus, was eingerichtet wird: Datenbank, DNS, Mail, Statistik, Schutz und Spieleserver. Port 8444 muss dafür
erreichbar sein und ist danach wieder zu. Auf einem eingerichteten Server zeigt derselbe Befehl zuerst eine Prüfung,
von dort aus lässt sich reparieren oder ergänzen. Der Link gilt 60 Minuten ohne Benutzung (`--web-minutes=30` ändert das).

Der Code gehört in einen **eigenen Ordner**, üblicherweise `/opt/sernuvio` — nicht nach `/root`
(dort kommt der Webserver nicht hinein) und nicht direkt nach `/var/www` (dort läge das
Basisverzeichnis der Webseiten im Projekt). Liegt er falsch, bietet das Skript an, ihn selbst zu
verschieben und von der neuen Stelle weiterzumachen; mit `--move-to=/opt/sernuvio` geht das ohne
Rückfrage.

Es fragt genau einmal, bevor es Pakete installiert, und ist **wiederholbar**: Was schon da ist,
bleibt unverändert — ein vorhandener Schlüssel wird nie neu erzeugt, eine vorhandene Konfiguration
nie überschrieben. Nach jeder Aktualisierung von Sernuvio kannst du es gefahrlos erneut starten.

**Beim Umstieg auf 0.13** erledigt dasselbe Skript den Wechsel auf den eigenen Benutzer: es legt
ihn an, richtet den eigenen FPM-Pool ein, übereignet `storage/`, Schlüssel und MySQL-Zugang, zieht
den vHost der Oberfläche auf den neuen Socket um (mit Sicherung daneben), verschiebt den Eintrag
des Planers und gibt die vorhandenen Webseiten der Gruppe des Webservers frei. Danach einmal
abmelden und neu anmelden — bestehende Sitzungen werden durch die neue Sitzungsprüfung verworfen.
Wer beim alten Aufbau bleiben will: `sudo ./install.sh --keep-web-user`.

Das Skript erledigt:

| Schritt | Was passiert |
|---|---|
| Pakete | PHP samt Erweiterungen, nginx oder Apache, PHP-FPM, MariaDB samt Client, certbot, git, chromium, tar, cron |
| Benutzer | legt den Systembenutzer `sernuvio` für die Oberfläche an und nimmt ihn in die Gruppe des Webservers auf |
| Schlüssel | legt `/etc/sernuvio/secret` an (0640, root und die Gruppe der Oberfläche) |
| Helfer | `sernuvio-apply`, `sernuvio-php`, `sernuvio-cert` und `sernuvio-discover` nach `/usr/local/sbin`, dazu die sudo-Regel (über `visudo` geprüft) und den certbot-Hook |
| Konfiguration | `/etc/sernuvio/{apply,php,cert,discover}.conf` aus den Beispielen, mit den echten Pfaden |
| Ordner | `storage/` und seine Unterordner samt Rechten, dazu das Basisverzeichnis der Webseiten (setgid, Gruppe des Webservers) |
| Datenbank | wendet alle Migrationen an |
| FPM-Pool | legt `sernuvio-panel.conf` an: die Oberfläche läuft unter ihrem eigenen Benutzer, die Webseiten bleiben im Pool des Webservers |
| Planer | trägt den Eintrag für die geplanten Aufgaben in die Crontab der Oberfläche ein |
| Oberfläche | legt einen vHost für Sernuvio selbst an und lädt den Webserver neu |
| Konto | fragt nach E-Mail und Passwort für das erste Administratorkonto |

Die wichtigsten Schalter:

```bash
sudo ./install.sh --web                      # im Browser zum Durchklicken, mit Mail, Spieleservern usw.
sudo ./install.sh --lang=de                  # Ausgaben auf Deutsch (Vorgabe: Englisch, die Wahl wird gemerkt)
sudo ./install.sh --yes                      # ohne Rückfragen
sudo ./install.sh --with-ftp                 # dazu SFTP und FTP für Webseiten mit ProFTPD (Debian und Ubuntu)
sudo ./install.sh --with-steam               # dazu Spieleserver mit SteamCMD, ohne Pterodactyl (Debian und Ubuntu, x86-64)
sudo ./install.sh --with-vms                 # dazu virtuelle Maschinen mit Incus (Debian ab 13, Ubuntu ab 24.04)
sudo sernuvio-vm --iso=/pfad/windows.iso     # Windows Server aufnehmen, statt die ISO-Datei im Panel hochzuladen
sudo ./install.sh --no-packages              # fehlende Pakete nur benennen
sudo ./install.sh --panel-host=panel.meine.de  # Oberfläche über einen Hostnamen statt über einen Port
sudo ./install.sh --panel-port=8443          # Port der Oberfläche (Vorgabe)
sudo ./install.sh --panel-http               # ohne HTTPS, nur hinter einem Proxy sinnvoll
sudo ./install.sh --webserver=apache         # statt nginx
sudo ./install.sh --help                     # alle Schalter
```

Zwei Dinge, die das Skript bewusst **nicht** tut: Es legt den Projektordner nicht an einen anderen
Ort, und es gibt dem Webserver-Benutzer keine Schreibrechte auf den Code. Liegt Sernuvio an einer
Stelle, die der Webserver-Benutzer nicht lesen kann (etwa unter `/root`), bricht es gleich zu
Beginn mit diesem Hinweis ab.

Nach dem Lauf steht die Oberfläche unter `https://<server>:8443/`. Das Zertifikat stellt das Skript
selbst aus, der Browser warnt deshalb einmal; den Fingerabdruck zum Abgleich zeigt es am Ende an.
Für ein Zertifikat ohne Warnung legst du in Sernuvio eine Webseite mit einem echten Hostnamen für
die Oberfläche an, holst dort ein Zertifikat und trägst es in `/etc/sernuvio/panel/` ein.

Steht schon ein Proxy davor, der die Verschlüsselung übernimmt, nimmt `--panel-http` die
Verschlüsselung wieder heraus.

### Nachsehen, ob alles passt

```bash
sudo php bin/doctor.php          # alle Punkte
sudo php bin/doctor.php --quiet  # nur das, was fehlt
```

Als root gestartet, prüft Doctor unter dem eingerichteten Panel-Benutzer.
Dieselben Punkte zeigt die Oberfläche unter **System**. Solange das Installationsskript nicht
gelaufen ist oder ein zwingender Punkt fehlt, steht auf jeder Seite ein Hinweis darauf.

### Von Hand statt mit dem Skript

```bash
composer dump-autoload

# Schlüssel für die Verschlüsselung der Zugangsdaten, mindestens 32 Zeichen.
# Entweder als Umgebungsvariable des Webserver-Prozesses …
export SERNUVIO_SECRET="$(openssl rand -base64 32)"
# … oder als Datei, die Sernuvio von selbst liest:
sudo install -o root -g www-data -m 0640 /dev/null /etc/sernuvio/secret
openssl rand -base64 36 | sudo tee /etc/sernuvio/secret > /dev/null

php bin/migrate.php
php bin/create-user.php admin@example.com "Administrator" "ein-sicheres-passwort" admin
```

Es gibt bewusst **kein** Standard-Login. Das erste Konto legst du mit `bin/create-user.php` an;
ohne Rollenangabe wird es ein Administrator.

Weitere Konten legst du danach in der Oberfläche unter „Benutzer" an. Administratoren verwalten
alles, normale Benutzer sehen nur die Zugänge, die ihnen zugewiesen wurden. Falls du dich einmal
aussperrst:

```bash
php bin/set-role.php deine@email.de admin
```

## Lizenz

**© 2026 Tony Brüser-Moore**

Sernuvio ist freie Software unter der [GNU Affero General Public License, Version 3](LICENSE) (AGPL-3.0). Du darfst es kostenlos nutzen,
auch gewerblich, ändern und weitergeben. Ein Schlüssel oder ein Konto ist nicht nötig, jede Installation ist unbegrenzt.

Lässt du andere über das Netz mit einer **veränderten** Fassung arbeiten, musst du ihnen deren Quellcode anbieten. Trage dazu deine Adresse in
`config/app.php` unter `source_url` ein; die Oberfläche verlinkt sie für alle Benutzer.

**Namensnennung (Zusatzbedingung nach Abschnitt 7 b der AGPL-3.0):** Urheber ist Tony Brüser-Moore. Der Hinweis „© 2026 Tony Brüser-Moore“ und die
Datei [NOTICE](NOTICE) müssen in jeder Fassung erhalten bleiben, auch in veränderten, und der Hinweis in der Oberfläche sichtbar sein.

Die Software kommt ohne Gewährleistung (Abschnitte 15 bis 17 der Lizenz). Sie wird unentgeltlich und außerhalb einer Geschäftstätigkeit
entwickelt und bereitgestellt.

Der Quellcode jeder veröffentlichten Version liegt unter [sernuvio.de/quellcode](https://sernuvio.de/quellcode).

### Was das Panel an sernuvio.de überträgt

Es fragt nach neuen Versionen und meldet einmal in der Stunde, dass es läuft: zufällige Kennung, Version, Betriebssystem, PHP-Version, Webserver, Zahl der Server im Verbund und
(ab 0.30) wie viele Webseiten, Spieleserver und virtuelle Maschinen es verwaltet, nur als Anzahl. Keine Domains, keine Kundendaten. Abschalten geht bei der Einrichtung (`--without-usage-report`), unter **Einstellungen → Betrieb → Allgemein** oder mit
`php bin/settings.php --set usage_report.enabled=0`. Der Eintrag auf sernuvio.de wird dann gelöscht.

Alle verwendeten Programme samt Lizenzen, Themes und Plugins stehen im Panel unter **Einstellungen → Verwendete Software und Lizenzen**.

Mitgeliefert werden Bootstrap, Bootstrap Icons und xterm.js, alle unter der MIT-Lizenz. Das Matomo-Plugin in `deploy/matomo-plugin/` steht unter
der GPL ab Version 3.

## Sicherheitslücken

Bitte nicht als öffentliches Issue melden, sondern per E-Mail an die Adresse im [Impressum von sernuvio.de](https://sernuvio.de/impressum).

## Webserver-Verwaltung einrichten

> Das Installationsskript erledigt diesen Abschnitt bereits. Hier steht, was es tut —
> zum Nachvollziehen oder für den Fall, dass du es von Hand machen willst.

Sernuvio schreibt nie selbst in die Webserver-Konfiguration. Es legt den erzeugten vHost in
`storage/vhosts/` ab; ein kleiner Helfer übernimmt ihn als root, testet ihn und lädt den Dienst
neu. Der Helfer nimmt keine Argumente entgegen, damit die sudo-Regel so eng wie möglich bleibt.

```bash
# 1. Helfer installieren
sudo install -o root -g root -m 0755 deploy/sernuvio-apply /usr/local/sbin/sernuvio-apply

# 2. Seine Konfiguration anlegen und auf die eigenen Pfade anpassen
sudo install -d -o root -g root -m 0755 /etc/sernuvio
sudo install -o root -g root -m 0644 deploy/apply.conf.example /etc/sernuvio/apply.conf
sudo nano /etc/sernuvio/apply.conf

# 3. PHP-Helfer und seine Positivliste installieren
sudo install -o root -g root -m 0755 deploy/sernuvio-php /usr/local/sbin/sernuvio-php
sudo install -o root -g root -m 0644 deploy/php.conf.example /etc/sernuvio/php.conf
sudo nano /etc/sernuvio/php.conf

# 4. Zertifikatshelfer, seine Konfiguration und den Erneuerungs-Hook
sudo install -o root -g root -m 0755 deploy/sernuvio-cert /usr/local/sbin/sernuvio-cert
sudo install -o root -g root -m 0644 deploy/cert.conf.example /etc/sernuvio/cert.conf
sudo nano /etc/sernuvio/cert.conf
sudo install -d -o root -g root -m 0755 /etc/letsencrypt/renewal-hooks/deploy
sudo install -o root -g root -m 0755 deploy/sernuvio-cert-hook \
  /etc/letsencrypt/renewal-hooks/deploy/sernuvio

# 5. Regel für den tatsächlichen Panel-Benutzer erzeugen und prüfen
panel_user=sernuvio
sudo_rule=$(mktemp)
sed "s/^@PANEL_USER@ /$panel_user /" deploy/sernuvio.sudoers > "$sudo_rule"
sudo visudo -cf "$sudo_rule" && sudo install -o root -g root -m 0440 "$sudo_rule" /etc/sudoers.d/sernuvio
rm -f "$sudo_rule"

# 6. Berechtigungen prüfen
sudo php bin/doctor.php --quiet
```

Die Vorgabedatei legt auch fest, dass fehlende Dokumentenverzeichnisse unterhalb von
`document_root_base` angelegt und dem Webserver-Benutzer übereignet werden. Nur dort — Pfade
außerhalb werden übersprungen.

Danach in `config/app.php` den Abschnitt `hosting` anpassen: `vhost_root`, `webserver`
(`nginx` oder `apache`) und, falls dein Server kein IPv6 hat, `ipv6 => false`.

In der Oberfläche schaltest du pro Webseite unter **Einstellungen** die Verwaltung ein. Im Tab
**Webserver** siehst du die erzeugte Konfiguration, legst sie ab und wendest sie an.

## HTTPS mit Let's Encrypt

Unter **Webseite → SSL** siehst du den Zustand des Zertifikats, forderst eines an und schaltest
HTTPS ein. Der Ablauf hat eine feste Reihenfolge, weil Let's Encrypt die Domain über HTTP aufruft,
um sie zu prüfen:

1. Webseite anlegen. Das Dokumentenverzeichnis entsteht dabei.
2. Unter **Einstellungen** die Verwaltung der Webserver-Konfiguration einschalten, dann unter
   **Webserver** ablegen und anwenden. Die Seite ist jetzt über HTTP erreichbar.
3. Unter **SSL** auf „Zertifikat anfordern". Das läuft im Hintergrund; das Protokoll steht darunter.
4. Danach auf „SSL einschalten und anwenden". Sernuvio schaltet SSL ein, erzeugt die Konfiguration
   neu und wendet sie an. Ab jetzt leitet der Server von HTTP auf HTTPS um.

Solange Schritt 1 und 2 nicht erledigt sind, ist der Knopf gesperrt und die Oberfläche sagt, was
noch fehlt.

**Erneuerung** läuft automatisch über den Zeitplan, den certbot selbst mitbringt. Der mitgelieferte
Hook lädt danach den Webserver neu und frischt die Anzeige auf. Über „Jetzt erneuern" lässt sich
das jederzeit von Hand anstoßen.

Zum Ausprobieren ohne Mengenbegrenzung: In `/etc/sernuvio/cert.conf` `staging = 1` setzen. Die
Zertifikate sind dann nicht vertrauenswürdig, der Ablauf ist aber derselbe.

### Von selbst

Neue Webseiten bekommen Zertifikat und HTTPS von selbst, sobald ihre Domain auf den Server zeigt. Warum es noch
wartet, steht unter **SSL**; dort lässt es sich auch abschalten. Webseiten aus der Zeit vor 0.35 schaltest du dort ein.

## PHP-Versionen und Erweiterungen

Unter **Einstellungen → PHP** siehst du, welche PHP-Versionen und Erweiterungen auf dem Server
liegen, und kannst nachinstallieren. Die Installation läuft im Hintergrund; der Fortschritt steht
im Protokoll des Auftrags.

Maßgeblich ist die Positivliste in `/etc/sernuvio/php.conf`. Was dort nicht steht, lässt sich über
die Oberfläche nicht installieren — auch dann nicht, wenn es in `config/app.php` aufgeführt ist.
Der Auftrag überträgt nur Version und Name der Erweiterung; die Paketnamen setzt der Helfer selbst
zusammen.

Damit mehrere PHP-Versionen überhaupt verfügbar sind, braucht der Server die passende Paketquelle:
auf Debian und Ubuntu die Quelle von Ondřej Surý, auf AlmaLinux und Rocky das Remi-Repository.
Diese richtest du einmalig selbst ein; Sernuvio ändert keine Paketquellen.

Deinstallieren ist über die Oberfläche bewusst nicht möglich und bleibt der Kommandozeile
vorbehalten.

## Datenbanken

Lege in MySQL ein eigenes Konto für Sernuvio an — **nicht** root:

```sql
CREATE USER 'sernuvio'@'localhost' IDENTIFIED BY 'ein-langes-passwort';
GRANT ALL PRIVILEGES ON *.* TO 'sernuvio'@'localhost' WITH GRANT OPTION;
FLUSH PRIVILEGES;
```

Das Passwort gehört in die Umgebung, nicht in den Code:

```bash
export SERNUVIO_MYSQL_PASSWORD="ein-langes-passwort"
```

Danach legst du unter **Webseite → Datenbanken** Datenbanken an. Zu jeder Datenbank entsteht ein
Benutzer, der Rechte **nur auf diese eine Datenbank** hat. Weitere Benutzer lassen sich ergänzen,
etwa ein zweiter für eine andere Anwendung. Passwörter werden erzeugt und verschlüsselt abgelegt;
unter „Verbindungsdaten" siehst du sie samt fertigem DSN und den tatsächlich vergebenen Rechten.

Eine Webseite mit Datenbanken lässt sich nicht löschen — die Datenbanken müssen zuerst einzeln
gelöscht werden, damit keine Daten unbemerkt verschwinden.

## Was beim Anlegen einer Webseite passiert

1. Der Eintrag entsteht, das Dokumentenverzeichnis wird aus der Domain abgeleitet.
2. Sernuvio versucht, das Verzeichnis selbst anzulegen, samt schlichter Platzhalterseite. Das
   gelingt nur, wenn der Webserver-Benutzer unterhalb von `vhost_root` schreiben darf.
3. Gelingt es nicht, siehst du einen Hinweis. Das Verzeichnis entsteht dann, sobald du die
   Webserver-Konfiguration anwendest — der Helfer legt es als root an und übereignet es.

Die Webserver-Konfiguration wird beim Anlegen nur **erzeugt**, nicht angewendet. Das bleiben zwei
bewusste Schritte unter **Webseite → Webserver**: „Ablegen" und „Anwenden". So wird eine neue
Webseite nie versehentlich sofort live geschaltet.

### PostgreSQL

`sudo ./install.sh --with-postgres` richtet PostgreSQL ein (auch in der Einrichtung im Browser wählbar). Danach steht unter **Webseite → Datenbanken** eine zweite Karte. Jede
Datenbank bekommt einen eigenen Benutzer, der nur dort hineindarf. Exportieren und Einspielen gehen mit einfachen SQL-Dateien aus `pg_dump`.

## E-Mail

- **Umziehen:** Unter **Mail → Postfach → Alte Mails übernehmen** holt Sernuvio alle Ordner vom bisherigen Anbieter. Erst Postfach anlegen und übernehmen, dann den MX-Eintrag umstellen, dann noch
  einmal übernehmen: Es kommt nur dazu, was in der Zwischenzeit dort ankam.
- **Kalender und Kontakte** gehören zu jedem Postfach, sobald die Webseite der Domain HTTPS hat. Auf dem iPhone reicht das Einrichtungsprofil; in Thunderbird, DAVx⁵ und anderen gibt man die Domain,
  die Adresse und das Kennwort an.
- **Mailinglisten:** Eine Adresse, viele Empfänger. Wer schreiben darf, stellt man je Liste ein. Abmelden kann sich jeder selbst.

## Zweiter Nameserver und DNSSEC

Fällt der einzige Nameserver aus, sind alle Domains weg. Ein zweiter braucht nur einen kleinen Server mit Debian oder Ubuntu:

```bash
scp deploy/dns-secondary.sh root@ZWEITER-SERVER:
```

```bash
sudo bash dns-secondary.sh --primary=ADRESSE-DIESES-SERVERS --name=ns2.example.com
```

Danach im Panel unter **DNS → Weitere Nameserver** eintragen und beim Registrar zu den Nameservern der Domain hinzufügen. **DNSSEC** schaltet man je Zone ein und gibt den angezeigten DS-Eintrag beim
Registrar an. Vor dem Ausschalten muss er dort wieder weg.

## Feste Grenzen je Webseite

Pakete und einzelne Webseiten können Prozessor, Arbeitsspeicher und Speicherplatz begrenzen. Das gilt für getrennte Webseiten. Den Speicherplatz setzt das Dateisystem durch, auf vorhandenen Servern
nach `sudo ./install.sh --with-disk-quota` (nur ext4).

## Kunden über die API und WHMCS

Konten anlegen, sperren und löschen geht über die REST-API ([docs/api.md](docs/api.md)). Für WHMCS liegt ein fertiges Modul bei: [docs/whmcs.md](docs/whmcs.md).

## Dateimanager

Unter **Webseite → Dateien** blätterst du durch das Dokumentenverzeichnis, lädst hoch, legst
Ordner und Dateien an, bearbeitest Textdateien, benennst um und löschst. Der Zugriff ist strikt
auf das Dokumentenverzeichnis begrenzt; Verknüpfungen, die nach außen zeigen, werden markiert und
lassen sich nicht öffnen.

Gearbeitet wird mit den Rechten des Webserver-Benutzers. Gehört ihm das Verzeichnis nicht, siehst
du einen Hinweis und kannst nur lesen und herunterladen. Damit Schreiben funktioniert:

```bash
sudo chown -R www-data:www-data /var/www/vhosts/example.com/httpdocs
```

### Sicherheitshinweise

- Die Oberfläche läuft seit 0.13 unter einem **eigenen Systembenutzer** (`sernuvio`) mit eigenem
  PHP-FPM-Pool, die Webseiten weiter unter dem Benutzer des Webservers. Dadurch kommt der Code
  einer gehosteten Webseite nicht an den Schlüssel, die Datenbank und den Ablageordner der
  Anwendung. Prüfen lässt sich das unter **Einstellungen → System** beim Punkt *Eigener Benutzer*.
- Der Anwendungscode darf dem Webserver-Benutzer **nicht gehören**. Sonst könnte ein übernommenes
  Administratorkonto die Konfiguration ändern und über den Helfer root erreichen.
- Ein Administratorkonto in Sernuvio ist auf einem solchen Server faktisch gleichwertig mit root:
  es kann Webserver-Konfiguration schreiben und Pakete installieren. Vergib die Rolle sparsam.
- Halte die Positivliste in `/etc/sernuvio/php.conf` so kurz wie möglich. Sie ist die Grenze
  dessen, was über die Oberfläche auf den Server kommen kann.
- Das MySQL-Konto von Sernuvio darf alles im Datenbankserver. Gib ihm ein langes Passwort und
  lass es sich nur von `localhost` verbinden.
- Der Dateimanager erreicht alles, was im Dokumentenverzeichnis der Gruppe des Webservers gehört.
  Lege dort nichts ab, was nicht zur Webseite gehört.
- Die PHP-Grenzen je Webseite (`.user.ini`) sind eine Betriebseinstellung, keine Schranke: solange
  alle Webseiten denselben FPM-Pool teilen, kann eine Webseite sie in einem Unterordner selbst
  wieder anheben. Dicht wird das erst mit einem eigenen Pool je Webseite.
- Der Dokumentenroot des Webservers zeigt auf `public/`; der Rest des Projekts darf nicht
  öffentlich erreichbar sein.
- Ein Git-Zugang ist ein Zugang zu deinem Quellcode. Nimm für Token und Deploy-Keys immer nur
  Lesezugriff und immer nur für das eine Repository.
- Geplante Aufgaben laufen mit den Rechten der Oberfläche. Ein Skript im Dokumentenverzeichnis
  kann alles, was der Webserver kann — genau wie dasselbe Skript, im Browser aufgerufen.
- Für die Vorschaubilder rendert ein Browser die Seiten deiner Kunden. Lass seine Sandbox an,
  wo es geht.

## Konten, Passwörter, Anmeldung

Jeder ändert sein eigenes Passwort über das Menü oben rechts unter **Mein Konto** — mit Eingabe des
bisherigen. Dort lässt sich auch der angezeigte Name ändern; die E-Mail bleibt, sie ist die Kennung
für die Anmeldung.

Hat jemand sein Passwort vergessen, setzt ein Administrator es auf der Benutzerseite zurück. Der
Kontoinhaber wird dabei **nicht** benachrichtigt — sag ihm das neue Passwort auf einem anderen Weg.

Mindestens zehn Zeichen, nicht die eigene E-Mail, zweimal gleich eingegeben. Sonderzeichen werden
nicht erzwungen: Länge hilft mehr.

**Gegen Durchprobieren** zählt Sernuvio Fehlversuche — fünf je Konto und zwanzig je Absenderadresse
in einem Fenster von 15 Minuten. Danach ist für dieses Konto beziehungsweise von dieser Adresse aus
Ruhe, bis das Fenster abgelaufen ist. Es gibt nichts zu entsperren, und eine erfolgreiche Anmeldung
setzt die Zähler zurück. Die Werte stehen im Abschnitt `auth` der Konfiguration.

Steht Sernuvio hinter einem Proxy, trägt `auth.trust_forwarded_for` die echte Absenderadresse nach.
Schalte das nur ein, wenn der Proxy den Kopf wirklich setzt — sonst kann sich jeder eine Adresse
ausdenken und die Sperre je Adresse umgehen.

## Protokolle

Unter **Webseite → Protokolle** liest du mit, was auf der Webseite passiert: Zugriffe und Fehler,
jeweils in einer eigenen Ansicht. Neue Zeilen erscheinen von selbst, ohne dass die Seite neu lädt —
Scrollstand, Filter und Auswahl bleiben dabei erhalten. Mit dem Schalter **Laufend** hältst du das
an, etwa um in Ruhe etwas zu lesen; beim Fortsetzen wird nachgeholt.

Dazu gibt es einen Filter, einen Umschalter für den Zeilenumbruch und einen Knopf zum Leeren.
Zeilen, die nach einem Fehler aussehen (`[crit]`, `[error]`, `Fatal error`, HTTP 5xx), werden rot
hervorgehoben, Warnungen und HTTP 4xx gelb.

Die Dateien liegen je Webseite in einem eigenen Ordner:

```
/var/log/sernuvio/example.com/access.log
/var/log/sernuvio/example.com/error.log
```

Der Ordner gehört root, Sernuvio darf ihn lesen, die Webseiten nicht. Bis 0.24 lagen die Protokolle
neben dem Dokumentenverzeichnis; der Umzug geschieht nach dem Update von selbst.

**Für Webseiten, die es schon vor dieser Version gab**, schreibt der Webserver noch nach
`/var/log`. Einmal unter **Webserver → Konfiguration erzeugen** und **Anwenden** genügt, danach
landen die Protokolle am neuen Ort.

**Gedreht** werden sie von logrotate: wöchentlich, acht Stück, komprimiert. Den Eintrag legt das
Installationsskript an (`/etc/logrotate.d/sernuvio`). Sernuvio selbst löscht keine Protokolle.

## Vorschaubilder der Webseiten

In der Übersicht und auf der Detailseite zeigt Sernuvio, wie die Webseite gerade aussieht.
Aufgenommen wird mit einem Browser auf deinem eigenen Server:

```bash
sudo apt install chromium          # Debian/Ubuntu
sudo dnf install chromium          # RHEL/AlmaLinux/Rocky
```

Fehlt er, zeigt Sernuvio einen Platzhalter und auf der Detailseite den passenden Befehl. Es geht
kein Bild und keine Domain an einen Dienst im Netz.

Aufgefrischt wird auf zwei Wegen: mit dem Knopf **Neu aufnehmen** und automatisch durch den Planer,
der je Minute höchstens ein Bild erneuert, das älter als sieben Tage ist. Beides braucht denselben
Crontab-Eintrag wie die geplanten Aufgaben.

Die Bilder liegen in `storage/screenshots/` und damit außerhalb des Webroots. Ausgeliefert werden
sie nur an angemeldete Benutzer, die die jeweilige Webseite auch sonst sehen dürfen.

Antwortet eine Webseite nicht, wird **kein** Bild abgelegt — statt einer englischen Browser-Fehlerseite
als Vorschau steht dann der Grund unter dem Platzhalter, etwa „Could not resolve host". Liefert die
Seite dagegen einen Fehler der Anwendung, wird der aufgenommen: auch das ist der Zustand der Seite.

Zwei Stellschrauben, falls nötig: `screenshots.no_sandbox` für Systeme, auf denen Chromium mit
seiner eigenen Sandbox nicht startet (etwa in manchen Containern), und `screenshots.timeout` für
langsame Seiten.

## Geplante Aufgaben

Unter **Webseite → Aufgaben** legst du an, was regelmäßig laufen soll. Sernuvio plant selbst,
deshalb braucht es dafür genau einen Eintrag in der System-Crontab des Webserver-Benutzers:

```bash
sudo crontab -u www-data -e
```

```
* * * * * /usr/bin/php /pfad/zu/sernuvio/bin/scheduler.php
```

Die Zeile steht auch in der Oberfläche zum Kopieren, solange sie fehlt. Ob sie läuft, erkennt
Sernuvio daran, dass der Planer bei jedem Takt ein Lebenszeichen hinterlässt; bleibt das aus,
erscheint oben im Tab ein deutlicher Hinweis.

**Zwei Arten von Aufgaben:**

| Art | Wofür | Beispiel |
|---|---|---|
| PHP-Skript | der übliche Fall: Laravel, WordPress, Shopsysteme | `cron/taeglich.php` mit Argumenten `schedule:run` |
| Adresse abrufen | alles, was schon einen Web-Cron mitbringt | `/cron.php?key=…` |

Eine freie Befehlszeile gibt es bewusst nicht. Ein Skript läuft mit der PHP-Version der Webseite,
im Verzeichnis der Datei, und muss im Dokumentenverzeichnis liegen. Eine Adresse muss zur eigenen
Domain gehören — damit lässt sich über die Oberfläche kein fremder und kein interner Dienst
abrufen.

**Zeitplan** in der Schreibweise von cron, fünf Felder:

```
Minute  Stunde  Tag  Monat  Wochentag
0       3       *    *      *          jede Nacht um 3 Uhr
*/15    *       *    *      *          alle 15 Minuten
0       4       *    *      1          montags um 4 Uhr
0       5       1    *      *          am Ersten jedes Monats um 5 Uhr
```

Für die gängigen Fälle gibt es Vorlagen neben dem Feld. Unter jeder Aufgabe steht, wann sie das
nächste Mal läuft — das ist die verlässlichere Probe als das Lesen der Sterne. Die Zeitzone steht
im Kopf des Tabs; gemeint ist immer die Ortszeit des Servers.

**Zu jedem Lauf** gibt es einen Eintrag im Verlauf mit Ausgabe, Dauer und Rückgabewert. Ein Lauf,
der länger als `cron.timeout` dauert (voreingestellt fünf Minuten), wird abgebrochen und als
solcher vermerkt. Solange eine Aufgabe läuft, wird sie nicht noch einmal gestartet.

**Lief der Planer eine Weile nicht** — Server aus, Wartung —, holt er beim nächsten Takt nach, was
fällig war: je Aufgabe einmal, und nur innerhalb der letzten `cron.catch_up_minutes`. So steht
nach einem Ausfall nicht plötzlich ein Stapel Läufe an.

Aufgaben lassen sich anhalten, ohne sie zu verlieren, und mit einem Knopf sofort ausführen. Der
Tab steht auch Benutzern offen, die der Webseite zugeordnet sind: wer eine PHP-Datei hochladen
darf, darf sie auch nach Zeitplan starten.

## Leistung

Unter **Leistung** (im Menü links) steht, wie es dem Server geht: CPU, Lastmittel, Arbeitsspeicher,
Auslagerung, Platte und Netzdurchsatz — oben als Momentaufnahme, darunter als Verlauf über eine
Stunde, einen Tag, eine Woche oder dreißig Tage. Dazu kommt, ob Webserver, PHP-FPM, Datenbank und
cron laufen.

Gemessen wird aus `/proc`, ohne Zusatzprogramme und ohne Sonderrechte. Die Werte für den Verlauf
schreibt derselbe Planer, der auch die geplanten Aufgaben startet — die Zeile in der System-Crontab
muss also stehen. Wie oft gemessen wird, steht in `monitor.sample_minutes` (Vorgabe: alle fünf
Minuten); mit **Jetzt messen** geht es sofort los. Alte Messwerte fallen nach `monitor.keep_days`
weg, der Traffic je Tag bleibt länger.

**Traffic je Webseite** wird aus dem Zugriffsprotokoll gezählt, das der vHost ohnehin schreibt:
ausgehende Bytes und Anfragen, getrennt nach Tag. Gezählt wird fortlaufend — Sernuvio merkt sich,
bis wohin es gelesen hat, und nimmt beim nächsten Mal nur das Neue. Auch wenn logrotate die Datei
wechselt, geht dabei nichts verloren. Die Zahlen stehen auf der Leistungsseite und im Reiter
**Verbrauch** jeder Webseite.

Auf einem System ohne `/proc` (etwa macOS) bleiben die Serverwerte leer; der Traffic wird trotzdem
gezählt.

## Quoten

Im Reiter **Verbrauch** einer Webseite steht, wie viel sie belegt — und als Administrator setzt du
dort die Grenzen:

| Grenze | Wird geprüft beim |
|---|---|
| Speicherplatz | Hochladen und Speichern im Dateimanager |
| Größe der Datenbanken | Anzeige (nicht blockierend) |
| Traffic im Monat | Anzeige (nicht blockierend) |
| Anzahl Datenbanken | Anlegen einer Datenbank |
| Anzahl Zugänge | Anlegen eines FTP- oder SSH-Zugangs |
| Anzahl Aufgaben | Anlegen einer geplanten Aufgabe |

**0 heißt: keine Grenze.** Ist eine Grenze erreicht, sagt Sernuvio das beim nächsten Versuch
deutlich und tut nichts — beim Hochladen wird vorher gerechnet, damit nicht die Hälfte der Dateien
landet und der Rest an der Grenze scheitert. Eine Datei kleiner zu speichern geht auch dann noch,
wenn die Quote schon voll ist.

**Was Sernuvio nicht kann:** FTP und SSH gehen an der Oberfläche vorbei, dort greift keine Grenze.
Echte Quoten vom Dateisystem brauchen einen eigenen Systembenutzer je Webseite; den gibt es noch
nicht. Gemessen wird trotzdem das ganze Verzeichnis, die Anzeige stimmt also auch dann. Traffic
lässt sich ohnehin nicht blocken — der Webserver liefert aus, bevor Sernuvio davon erfährt; die
Überschreitung wird angezeigt, nicht verhindert.

Der Platz wird im Hintergrund gemessen, je Planerlauf eine Webseite (`quotas.measure_after_minutes`,
Vorgabe eine Stunde). Mit **Neu messen** geht es sofort. In der Webseitenliste steht ein Balken je
Webseite, sobald eine Grenze für den Speicherplatz gesetzt ist.

## Bestehende Webseiten übernehmen

Läuft auf dem Server schon etwas, musst du es nicht abtippen. Unter **Webseiten → Bestehende
suchen** fragt Sernuvio den Webserver, welche Webseiten er gerade ausliefert, und zeigt alle, die
es hier noch nicht gibt — mit Dokumentenverzeichnis, weiteren Hostnamen, erkannter PHP-Version und
ob für die Domain schon Verschlüsselung eingerichtet ist.

Gefragt wird der Webserver selbst (`apachectl -S` beziehungsweise `nginx -T`), nicht das
Dateisystem. Das ist Absicht: ein Ordner unter `/var/www` kann eine Leiche von vorgestern sein, ein
aktiver vHost ist eine Webseite.

Je Zeile entscheidest du, ob Sernuvio auch die **Webserver-Konfiguration** übernehmen soll:

- **Schalter aus** (Vorgabe): die vorhandene Konfiguration bleibt, wie sie ist. Sernuvio verwaltet
  Dateien, Datenbanken, Aufgaben, Sicherungen und Protokolle — rührt den vHost aber nicht an.
- **Schalter an**: Sernuvio erzeugt den Server-Block neu. Das passiert nicht sofort, sondern erst,
  wenn du es im Reiter *Webserver* anwendest. Dabei wird die bisherige Datei ersetzt — eigene
  Weiterleitungen oder Sonderregeln darin sind dann weg.

Beim Installieren läuft dieselbe Erkennung einmal durch; `--no-import-websites` überspringt sie.
Auf der Kommandozeile geht es auch von Hand:

```bash
sudo apache2ctl -S 2>&1 | sudo -u www-data php bin/import-websites.php apache --dry-run
```

Dazu gehört ein vierter privilegierter Helfer (`sernuvio-discover`), den das Installationsskript
mit anlegt. Er darf genau zwei Dinge: den Webserver nach seinen vHosts fragen und die Antwort
ausgeben.

## Geschützte Verzeichnisse

Unter **Webseite → Schutz** stellst du ein Verzeichnis unter Passwortschutz. Gefragt wird vom
Webserver, bevor er irgendetwas ausliefert — das gilt also auch für Bilder, PDFs und
Verzeichnislisten, nicht nur für PHP.

Du gibst den Pfad an (`/intern`, unterhalb des Dokumentenverzeichnisses; ein einzelner `/` schützt
die ganze Webseite), den Text, den der Browser im Anmeldefenster zeigt, und den ersten Benutzer.
Weitere Benutzer kommen über **Benutzer** dazu, Passwörter lassen sich dort neu setzen.

Die Passwortdateien liegen neben dem Dokumentenverzeichnis in `<webseite>/auth/` — dort kommt
weder der Webserver noch der Dateimanager heran. Die Passwörter stehen nur als Hash darin und
lassen sich nicht wieder anzeigen; verloren heißt neu setzen.

Jede Änderung schreibt die Webserver-Konfiguration neu und wendet sie an. Deshalb ist der Bereich
Administratoren vorbehalten. Entfernst du den letzten Benutzer, hebt Sernuvio den Schutz ganz auf —
ein Verzeichnis, in das niemand mehr hineinkommt, hilft niemandem.

## PHP-Einstellungen je Webseite

Im Reiter **Einstellungen** einer Webseite stehen unter *PHP-Einstellungen* die Werte, die man am
häufigsten ändern will: `memory_limit`, `upload_max_filesize`, `post_max_size`,
`max_execution_time`, `max_input_time`, `max_input_vars`, `display_errors` und `date.timezone`.
Leer lassen heißt: es gilt, was der Server vorgibt.

Sernuvio schreibt daraus eine `.user.ini` ins Dokumentenverzeichnis. Zwei Dinge dazu:

- **Es wirkt nicht sofort.** PHP liest die Datei nur alle paar Minuten neu (`user_ini.cache_ttl`,
  Vorgabe 300 Sekunden).
- **Nicht alles geht.** `disable_functions`, `open_basedir` und Ähnliches kann nur der FPM-Pool
  setzen, nicht eine `.user.ini`. Das kommt, wenn jede Webseite ihren eigenen Pool bekommt.

Geplante Aufgaben laufen mit denselben Werten — sonst hätte dasselbe Skript im Browser 256 MB und
nach Zeitplan 128 MB zur Verfügung.

## Sicherungen

Unter **Webseite → Sicherungen** legst du eine Sicherung an, lädst sie herunter oder spielst sie
wieder ein. Eine Sicherung ist genau eine Datei: ein `.tar.gz` mit dem Dokumentenverzeichnis, den
Abzügen aller Datenbanken der Webseite und einer `manifest.json`, in der Herkunft und Zeitpunkt
stehen. Du kannst sie überall auspacken, auch ohne Sernuvio.

Die Archive liegen in `storage/backups/` und damit **außerhalb** des Ordners der Webseite. Das ist
Absicht: sonst landete jede Sicherung in der nächsten, der Dateimanager käme heran, und ein
versehentlich geleertes Dokumentenverzeichnis nähme die Sicherungen gleich mit.

**Was gebraucht wird:** `tar` und `mysqldump` (auf MariaDB-Systemen heißt es oft `mariadb-dump`).
Das Installationsskript bringt beides mit; fehlt etwas, sagt es die Systemprüfung und der Knopf
bleibt gesperrt.

**Zeitgesteuert sichern:** stell im selben Tab `Täglich` oder `Wöchentlich` ein und wie viele
Sicherungen aufbewahrt werden sollen. Gesichert wird ab 3 Uhr nachts (`backups.hour`), und zwar
über denselben Planer wie die geplanten Aufgaben — die Zeile in der System-Crontab muss also
stehen. War der Server um drei Uhr aus, wird am selben Tag nachgeholt. Ältere Sicherungen fallen
weg, sobald die Aufbewahrung überschritten ist.

**Einspielen** überschreibt den laufenden Stand, deshalb fragt Sernuvio vorher nach:

- **Dateien** werden über den Bestand gelegt. Was seit der Sicherung dazukam, bleibt liegen — es
  sei denn, du setzt den Haken bei *Dokumentenverzeichnis vorher leeren*.
- **Datenbanken** werden vollständig ersetzt. Eingespielt wird nur in Datenbanken, die heute noch
  zu dieser Webseite gehören; alles andere im Archiv wird übersprungen und im Verlauf vermerkt.

Sichern und Einspielen laufen im Hintergrund, weil beides bei einer großen Webseite dauern kann.
Der Tab frischt sich dabei selbst auf, und im Verlauf darunter steht, was geschehen ist. Je
Webseite läuft immer nur ein Vorgang.

**Nur für Administratoren.** Im Archiv stecken die Dateien *und* die Datenbanken der Webseite —
anders als beim Dateimanager oder den Aufgaben bekommen zugeordnete Benutzer diesen Tab nicht zu
sehen.

## Sicherung des ganzen Servers

Unter **Einstellungen → Sicherung des ganzen Servers** sicherst du Panel, Webseiten, Datenbanken, Mails, DNS-Zonen und
Zertifikate jede Nacht verschlüsselt auf einen anderen Server (SFTP), in einen S3-Speicher oder auf eine zweite Platte.

Lade danach die **Wiederherstellungsdatei** herunter und bewahre sie außerhalb des Servers auf. Ohne sie lässt sich die
Sicherung nicht entschlüsseln. So holst du alles auf einen neuen Server:

```bash
sudo ./install.sh --web                                   # Sernuvio dort neu einrichten
sudo sernuvio-serverbackup --restore=/pfad/zur/datei.json
```

Nicht dabei sind virtuelle Maschinen, Spieleserver und Webseiten auf anderen Servern des Verbunds.

## Git

Unter **Webseite → Git** verbindest du ein entferntes Repository, holst es und veröffentlichst es
im Dokumentenverzeichnis. Sernuvio ist dabei kein Arbeitsplatz: es wird nur geholt, nie committet
und nie gepusht.

Der Klon liegt als nacktes Repository im `storage/` des Panels:

```
storage/git-clones/<nummer>/repo.git         der Klon
/var/www/vhosts/example.com/httpdocs         die veröffentlichten Dateien, ohne .git
```

Dass dort kein `.git` landet, ist Absicht: bei Apache wäre ein solches Verzeichnis über das Netz
lesbar, und darin steht die gesamte Geschichte des Projekts.

**Ablauf**

1. Adresse und Branch eintragen, Zugang wählen, speichern.
2. *Zugang prüfen* antwortet sofort, ohne etwas anzulegen, und zeigt die vorhandenen Branches.
3. *Repository holen* klont und veröffentlicht gleich. Danach heißt derselbe Knopf
   *Jetzt aktualisieren* und holt neue Commits und veröffentlicht sie.
4. Wer genauer hinsehen will, trennt beides: *Nur holen*, Verlauf ansehen, dann *Veröffentlichen*.

**Zugang**, je Repository wählbar:

| Variante | Wofür | Was du eintragen musst |
|---|---|---|
| Öffentliches Repository | offene Projekte | nichts |
| Token über HTTPS | private Projekte | Token mit Lesezugriff, bei GitLab zusätzlich den Benutzernamen |
| Deploy-Key über SSH | private Projekte | Sernuvio erzeugt das Schlüsselpaar, du trägst den öffentlichen Teil beim Anbieter als Deploy-Key ein |

Token und privater Schlüssel liegen verschlüsselt in der Datenbank und werden nie wieder angezeigt.
Sie landen weder in der Adresse noch in `.git/config` noch in der Prozessliste. Einen eigenen
privaten Schlüssel kannst du statt des erzeugten einfügen — er darf keine Passphrase haben, sonst
ließe er sich unbeaufsichtigt nicht nutzen.

**Was beim Veröffentlichen mit vorhandenen Dateien passiert**

Geschrieben werden die Dateien aus dem Repository. Was seit der letzten Veröffentlichung im
Repository gelöscht wurde, verschwindet auch im Ziel. Alles andere bleibt liegen: hochgeladene
Dateien, `.env`, erzeugte Ordner. Ein `rm -rf` auf das Dokumentenverzeichnis findet nicht statt.

**Voraussetzungen auf dem Server**

```bash
sudo apt install git            # Debian/Ubuntu
sudo dnf install git            # RHEL
sudo apt install openssh-client # nur für Deploy-Keys
```

Git läuft mit den Rechten des Webserver-Benutzers, genau wie der Dateimanager — kein sudo und kein
Helfer. Ihm müssen daher der Ordner der Webseite und das Zielverzeichnis gehören:

```bash
sudo chown -R www-data:www-data /var/www/vhosts/example.com
```

**Automatisch aktualisieren**, falls gewünscht, über einen Cronjob des Webserver-Benutzers:

```bash
*/10 * * * * www-data cd /pfad/zu/sernuvio && php bin/git-worker.php --update-all
```

Mit `--update-all` holt und veröffentlicht der Arbeiter reihum jedes verbundene Repository. Was
noch nie geholt wurde, lässt er in Ruhe: das erste Holen bleibt eine bewusste Entscheidung in der
Oberfläche. Ohne den Schalter arbeitet er nur ab, was dort angestoßen wurde.

**Submodule** werden nicht geholt. Ein Submodul kann auf einen anderen Transport zeigen; das bleibt
bewusst außen vor.

## Starten

```bash
php -S localhost:8000 -t public
```

Dann `http://localhost:8000` öffnen.

## Aktualisieren

Nach dem Einspielen einer neuen Version:

```bash
sudo ./install.sh --yes --no-packages
```

Das Skript wendet die offenen Migrationen an, legt neu hinzugekommene Ordner an und rührt alles
andere nicht an. Wer lieber einzeln vorgeht:

```bash
composer dump-autoload
php bin/migrate.php
```

`bin/migrate.php` wendet nur die noch offenen Migrationen an und kann gefahrlos mehrfach laufen.
Vorhandene Daten bleiben erhalten. Konten aus einer Version ohne Rollen werden zu Administratoren,
weil sie vorher ebenfalls alles durften. Bestehende Webseiten bleiben auf „nicht verwaltet", damit
ein Upgrade keine von Hand gepflegte Webserver-Konfiguration überschreibt.
