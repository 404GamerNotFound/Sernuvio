# Öffentliche Sernuvio-Demo / Public demo

Die Demo ist eine **eigenständige, schreibgeschützte Vorschau** des Panels. Sie verwendet dessen
mitgelieferte Oberfläche, Symbole und vier Sprachen. Besucher benötigen kein Konto und können
Beispiel-Webseiten und ihre Funktionen erkunden, Formulare ausfüllen und Aktionen simulieren.
Es werden keine Angaben übertragen, wenn JavaScript aktiv ist; Formulare enthalten bewusst keine
Namen für Eingabefelder und der Server verweigert alle schreibenden HTTP-Methoden (auch ohne JavaScript).
Die Demo zeigt nur erfundene Daten, keine echten Server, Zugangsdaten, Datenbanken oder Protokolle.

## Bauen und ein-/ausschalten

Im Sernuvio-Quellverzeichnis (oder einer aktualisierten Installation):

```bash
# NEUES, noch nicht existierendes Verzeichnis wählen; kein bestehendes Panel überschreiben.
php bin/demo.php build /var/www/vhosts/demo.sernuvio.de/demo-release
```

Das Paket startet **deaktiviert**. Es benötigt PHP 8.2 oder neuer, aber weder Composer, SQLite,
einen Sernuvio-Schlüssel noch root-Helfer. Der Webserver muss ausschließlich auf den Ordner `public/`
innerhalb des erzeugten Pakets zeigen. Der übrige Ordner ist nicht öffentlich zugänglich.

```bash
php /var/www/vhosts/demo.sernuvio.de/demo-release/manage.php on
php /var/www/vhosts/demo.sernuvio.de/demo-release/manage.php status
php /var/www/vhosts/demo.sernuvio.de/demo-release/manage.php off
```

Mit `SERNUVIO_LANG=de` sind die CLI-Ausgaben auf Deutsch. Die Deaktivierung liefert HTTP 503, auch
wenn man einen direkten Link zu einer Demo-Unterseite aufruft. Die Schaltung ist wiederholbar;
sie ändert **nie** das produktive Panel. Für aktualisierte Demo-Dateien ein neues Release-Verzeichnis
bauen und den vHost erst nach einer Prüfung auf das neue `public/` umstellen. Die alte Demo kann
als Rückfall bereitliegen. Kein `install.sh`, keine Migration und kein Planer für die Demo nötig.

## Betrieb auf demo.sernuvio.de

1. Eigene Website, eigenes Zertifikat, eigener PHP-FPM-Dienst bzw. eigener isolierter Website-Benutzer.
   Die Demo darf **nicht** mit dem privilegierten Panel-Konto laufen, keinen sudo-Zugang erhalten
   und keinen Zugriff auf die Panel-Konfiguration oder `/etc/sernuvio` haben.
2. Das Paket getrennt vom produktiven Panel und dessen `storage/` ablegen. Es ist empfehlenswert,
   den Paketordner und die Aktivierungsmarke als Administrator zu besitzen und PHP nur Lesezugriff
   zu geben. Bei einem isolierten Dateisystem müssen die Dateien im erlaubten Website-Verzeichnis liegen.
3. DocumentRoot auf `.../demo-release/public` beschränken, den Bundle-Ordner selbst **nie** als
   Webroot verwenden. Ein vorhandenes `open_basedir` muss den Demo-Bundle-Ordner (mit den privaten
   Demo-Vorlagen) umfassen, ohne andere Webseiten oder das echte Panel freizugeben. Bei einer
   isolierten Sernuvio-Webseite kann dafür der Webstamm `public/` verwendet werden, während das
   Basisverzeichnis der Website das Demo-Paket enthält. Bei einem eigenen FPM-Pool den Webroot
   und die PHP-Lesebasis getrennt konfigurieren; keine Sicherheitsgrenzen pauschal deaktivieren.
4. Apache: Das Paket enthält `public/.htaccess` mit Frontcontroller-Rewrite (mod_rewrite, AllowOverride
   FileInfo bzw. dieselbe Regel im vHost; `DirectoryIndex index.php` im vHost). Bei isolierten
   Apache-Webseiten mit `AllowOverride None` muss der vHost `FallbackResource /index.php`
   oder eine gleichwertige Rewrite-Regel enthalten. nginx: die übliche Regel
   `try_files $uri $uri/ /index.php?$query_string;` in `location /`. Zusätzlich die übliche sichere
   PHP-FPM-Konfiguration der Website verwenden. Keine Alias-Regel auf das produktive Panel setzen.
5. Demo aktivieren und `https://demo.sernuvio.de/` aufrufen. Kontrollieren, dass die Demo-Warnung
   erscheint. Direkte GET-Aufrufe von `/api/v1/websites` oder `/phpmyadmin` müssen HTTP 404 liefern,
   POST/PUT/PATCH/DELETE HTTP 403. Nach `manage.php off` muss auch `/websites/1/ssl` HTTP 503 liefern.

Die Skizze der Demo ist bewusst nicht der produktive Router: Neue produktive Funktionen sind nicht
automatisch öffentlich zugänglich und müssen mit ausdrücklich erfundenen Daten unter
`resources/demo/DemoData.php` ergänzt werden. Es gibt keinen Gastzugang zum realen Panel, keinen
Terminalzugriff, keine Datei-Uploads, keine Plugins und keine API. Der Demo-Terminalreiter ist eine
statische Vorschau. Die lokale Sprache und Darstellung können Besucher ändern; es gibt keine
serverseitigen Sessions. Das Paket enthält keine Produktionskonfiguration, keine Datenbank, keine
privilegierten Helfer und keinen echten Controller.

## Test

```bash
php tests/demo.php
```

Der Test baut eine frische temporäre Demo, prüft die vier Sprachen, alle Vorschauseiten,
Aktivierung/Deaktivierung, verbotene Methoden, API-Pfade und dass keine echten Daten geladen werden.
Für einen lokalen Browser-Test auf einem Entwicklungsrechner:

```bash
php bin/demo.php build /tmp/sernuvio-demo
php /tmp/sernuvio-demo/manage.php on
php -S 127.0.0.1:8081 -t /tmp/sernuvio-demo/public
```

English: Build an isolated bundle with `php bin/demo.php build NEW_DIRECTORY`. Serve only its
`public/` directory, with a read-only dedicated PHP runtime that cannot access the production panel.
Enable or disable with `php NEW_DIRECTORY/manage.php on|off|status`. All examples are fictional,
all actions are simulated and no production services are connected.
