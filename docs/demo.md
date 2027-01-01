# Öffentliche Sernuvio-Demo / Public demo

Die Demo zeigt die **echten Seiten** des Panels mit erfundenen Daten: rund 600 Ansichten in vier Sprachen, als
Administrator, als Kunde und die Anmeldung. Ausgeliefert wird nur fertiges HTML. Im Paket stecken kein Code des
Panels, keine Datenbank, keine Einstellungen, kein Schlüssel und keine Helfer.

## So entsteht sie

`php bin/demo.php build NEUES_VERZEICHNIS` (30 bis 60 Sekunden):

1. Eine Kopie des Panels kommt in einen Wegwerfordner, die „Bühne“, mit erfundener Datenbank und erfundenem Server.
2. Dort läuft das Panel in eigenen Prozessen ohne Netz, ohne fremde Programme, ohne geerbte Umgebung und nur mit
   Zugriff auf diesen Ordner. Der Bau folgt jedem Link und speichert jede Seite.
3. Jede Seite wird bereinigt: keine Formularziele, keine Merkmale, kein eingebetteter Code, keine Abrufe.
   Danach wird die Bühne gelöscht.

Der Bau bricht ab, sobald eine Seite einen PHP-Fehler meldet oder die Kontrolle etwas Unerwartetes findet.

**Neue Seite im Panel:** Sie kommt von selbst mit, sobald ein Link auf sie zeigt. Fragt sie den Server oder ein Programm,
gehört die erfundene Antwort nach `resources/demo/stage/answers.php` und `patches.php`, neue Beispieldaten nach `data.json`
oder `fixtures.php`. Erlaubt sind nur erfundene Namen, die Domains `.example`, `.test` und `.invalid` und Adressen, die für Beispiele reserviert sind.

## Voraussetzungen

- **Bauen:** PHP 8.2 oder neuer auf der Kommandozeile mit `pdo_sqlite`, `sqlite3`, `sodium`, `mbstring` und `proc_open`, rund 1 GB Arbeitsspeicher.
  Mit `pcntl` geht es schneller. Gebaut wird aus dem Quellcode oder dem Quellarchiv, nicht aus einem installierten Panel.
- **Ausliefern:** nur PHP 8.2 oder neuer. Keine Datenbank, keine Erweiterungen, kein Schreibzugriff.

## Ein- und ausschalten

Das Paket startet **ausgeschaltet**.

```bash
php /pfad/zur/demo/manage.php on
php /pfad/zur/demo/manage.php status
php /pfad/zur/demo/manage.php off
```

Ausgeschaltet antwortet jede Seite mit HTTP 503. Für eine neue Fassung ein neues Verzeichnis bauen und danach umstellen.

## Betrieb

1. Eigene Webseite mit eigenem Zertifikat und eigenem, unprivilegiertem PHP-Konto. Kein sudo, kein Zugriff auf `/etc/sernuvio` oder ein Panel.
2. DocumentRoot ist ausschließlich `public/` im Paket. PHP braucht Lesezugriff auf den Paketordner (`open_basedir`), aber keinen Schreibzugriff.
3. Apache: `public/.htaccess` liegt bei. Mit `AllowOverride None` braucht der vHost `FallbackResource /index.php`.
   nginx: `try_files $uri /index.php?$query_string;`.
4. Die Seiten lassen sich im Alltag nur mit `manage.php` ausschalten, nie über eine Anfrage.

## Was sie schützt

- Nur GET und HEAD. Alles andere bekommt 403, und die gesendeten Daten werden nicht gelesen.
- Eine Anfrage wird zu einer Prüfsumme. Gibt es dazu keine Seite, kommt 404. Ein Pfad aus der Anfrage erreicht das Dateisystem nie.
- Kein Cookie, keine Sitzung, keine Anmeldung. Die Kundenansicht ist nur ein anderer Satz Seiten (`?view=customer`).
- Die Inhaltsregel (CSP) sperrt Abrufe und Formulare im Browser (`connect-src 'none'`, `form-action 'none'`). Was jemand eintippt, verlässt seinen Rechner nicht.
  Kennwortfelder nehmen nichts an, Dateien lassen sich nicht auswählen.
- Das Terminal ist nachgebaut: ein paar feste Antworten im Browser, keine Shell.
- HSTS, sobald die Seite über HTTPS läuft.

## Test

```bash
php tests/demo.php            # baut und prüft jede Seite
php tests/demo.php ORDNER     # prüft ein schon gebautes Paket (an einer Kopie)
```

Zum Ansehen: bauen, mit `manage.php on` einschalten und `php -S 127.0.0.1:8081 -t ORDNER/public` starten.

English: `php bin/demo.php build NEW_DIRECTORY` renders the real panel pages once, offline, with invented data, and stores
plain HTML only. Serve nothing but `public/`. Turn it on or off with `php NEW_DIRECTORY/manage.php on|off|status`.
