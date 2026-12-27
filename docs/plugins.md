# Plugins

Ein Plugin fügt Sernuvio Funktionen hinzu: eigene Seiten, Bereiche bei jeder Webseite, weitere CMS, Docker-Apps, geplante Aufgaben, Adressen in der REST-API und mehr. Es ist ein Ordner mit PHP-Code.

**Ein Plugin hat dieselben Rechte wie das Panel.** Es kann alle Daten lesen, auch gespeicherte Zugänge. Benutze nur Plugins, denen du vertraust. root-Rechte bekommt ein Plugin nicht.

## Benutzen

Plugins kommen nur auf dem Server dazu, nicht über den Browser. Sonst könnte ein gestohlenes Admin-Konto eigenen Code einschleusen.

```bash
sudo php /opt/sernuvio/bin/plugin.php install mein-plugin.zip
```

Danach unter **Einstellungen → Plugins** einschalten. Derselbe Befehl aktualisiert ein vorhandenes Plugin.

| Befehl | Wirkung |
|---|---|
| `install <datei.zip oder ordner>` | einspielen oder aktualisieren |
| `install demo`, `install grav` | mitgelieferte Plugins |
| `remove <kennung>` | löschen, Tabellen und Einstellungen bleiben |
| `off <kennung>`, `on <kennung>` | sperren und wieder zulassen |
| `list` | was auf dem Server liegt |

Meldet ein Plugin einen Fehler, läuft das Panel weiter; die Meldung steht unter **Einstellungen → Plugins**. Stürzt es ab, wird es übersprungen, bis du es wieder einschaltest. Kommst du gar nicht mehr ins Panel, hilft `off`.

## Eigenes Plugin

```bash
php bin/plugin.php new mein-plugin
```

```text
mein-plugin/
  plugin.json       Name, Fassung, Voraussetzungen
  plugin.php        meldet an, was das Plugin beisteuert
  src/              Klassen, Namensraum Plugin\MeinPlugin\
  templates/        Vorlagen, $plugin steht darin bereit
  lang/de.php …     Texte: return ['title' => 'Mein Plugin'];
  migrations/*.sql  eigene Tabellen, Namen plugin_mein_plugin_…
  assets/           CSS, JavaScript, Bilder
```

```json
{
    "key": "mein-plugin",
    "name": "Mein Plugin",
    "version": "1.0.0",
    "api": 1,
    "description": "Was es tut",
    "license": "MIT",
    "includes": [{ "name": "Chart.js", "license": "MIT", "url": "https://www.chartjs.org" }],
    "requires": { "sernuvio": "0.19.0", "php": "8.2", "extensions": ["curl"] }
}
```

`license` (SPDX-Kennung) und `includes` (mitgebrachte fremde Teile) erscheinen unter **Einstellungen → Verwendete Software und Lizenzen**. Ohne `license` erkennt das Panel verbreitete Lizenzen an der Datei `LICENSE`. Auch `cms()` und Docker-Apps nehmen `license` und `url` an.

```php
<?php
use Sernuvio\Plugin\Plugin;

return static function (Plugin $plugin): void {
    $plugin->menu('title');
    $plugin->page('/', static fn () => $plugin->render('start'));
};
```

`plugin.php` läuft bei jedem Seitenaufruf. Dort nur anmelden, nichts abfragen oder berechnen. Ein vollständiges Beispiel liegt unter `resources/plugins/demo`.

Zum Entwickeln auf dem eigenen Rechner `SERNUVIO_PLUGINS=/pfad/zum/ordner` und `SERNUVIO_PLUGINS_DEV=1` setzen. Auf einem Server nicht: Dort müssen die Dateien root gehören.

### Regeln

- **Ablehnen** mit `throw new Sernuvio\Plugin\Refused('Meldung')`. Diese Meldung sieht der Benutzer. Jede andere Ausnahme landet im Protokoll.
- **Ausgaben** in Vorlagen immer mit `e()` absichern, Formulare brauchen `csrf_field()`.
- **Zugriff** ist überall `admin`, solange du nichts anderes angibst. `user` heißt jedes angemeldete Konto, bei Webseiten deren Besitzer. `public` geht ohne Anmeldung.
- **Beschriftungen** sind Schlüssel aus `lang/` oder fertiger Text.
- **Zugesagt** sind nur `Sernuvio\Plugin\Plugin` und `Refused`. Klassen unter `Sernuvio\Core` können sich mit jeder Version ändern.

## Andockstellen

### Oberfläche

| Aufruf | Wofür |
|---|---|
| `menu($label, $path, $icon, $access)` | Eintrag in der Seitenleiste, unter „Plugins“ |
| `page($path, $handler, $access)` | Seite unter `/p/<kennung>/…`, `{name}` im Pfad wird zum Parameter |
| `action($path, $handler, $access, $csrf, $back)` | Formular oder Knopf (POST), auch für Webhooks |
| `websitePage($slug, $label, $show, $save, …)` | Bereich bei jeder Webseite: Kachel, Leiste und Seite |
| `websiteFact($code)` | Angabe im Kopf einer Webseite |
| `slot($name, $code)` | HTML einsetzen: `dashboard`, `website.overview`, `website.settings`, `user`, `account`, `login`, `footer` |
| `assets('a.css', 'b.js')` | eigenes CSS und JavaScript auf jeder Seite |
| `icon($name, $svg)` | eigenes Symbol |
| `settings($felder)` | Einstellungen; das Formular baut das Panel. Arten: `text`, `textarea`, `password`, `number`, `bool`, `select` |
| `feature($name, $label, $hint)` | zuschaltbare Funktion für Pakete und Konten |

### Abläufe

| Aufruf | Wofür |
|---|---|
| `on($event, $code)` | auf Ereignisse reagieren |
| `filter($name, $code)` | Werte verändern: `menu`, `notification`, `backup.exclude` |
| `schedule($name, $cron, $code)` | regelmäßige Aufgabe |
| `command($name, $code)` | Befehl: `php bin/plugin.php run <kennung> <name>` |
| `api($method, $path, $code, $access)` | REST-API unter `/api/v1/plugins/<kennung>/…` |
| `check($label, $code)` | Punkt in der Systemprüfung |
| `alerts($code)` | Hinweise unter „Braucht Aufmerksamkeit“, auch in der App |
| `notifier($code)` | weiterer Weg für Meldungen, etwa ein Chat |

Ereignisse vorher, mit `Refused` abzulehnen: `website.creating` (`domain`, `name`, `cms`, `user`) und `website.deleting` (`website`).
Ereignisse danach: `backup.finished`, `cron.finished`, `git.deployed`, `cms.installed`, `vhost.applied`. Dazu kommt jeder Eintrag des Ereignisprotokolls unter seinem Namen, zum Beispiel `login_ok`, `login_failed`, `website_created`, `website_deleted`, `user_created`, `database_created`, `certificate_requested`; mit `target`, `detail` und `user`. `*` bekommt alles.

### Hosting

| Aufruf | Wofür |
|---|---|
| `cms($key, $angaben)` | weiteres CMS bei „Webseite anlegen“ |
| `githubRelease($repository, $muster)` | neueste Fassung samt Prüfsumme von GitHub |
| `dns($code)` | Einträge für jede neue DNS-Zone |
| `denyPaths($code)` | Pfade, die der Webserver nie ausliefert |
| `paymentGateway($code)` | Zahlungsanbieter |
| `"docker"` in `plugin.json` | fertige Docker-App |

### Hilfen

`key()`, `name()`, `version()`, `path()`, `storage()`, `db()`, `log()`, `audit()`, `t()`, `label()`, `url()`, `websiteUrl()`, `asset()`, `render()`, `partial()`, `flash()`, `setting()`, `saveSetting()`, `fields()`, `allows()`, `website()`, `websites()`, `http()`, `notify()`.

## Ein weiteres CMS

```php
$plugin->cms('grav', [
    'name' => 'Grav',
    'login' => '/admin',
    'php' => '8.3',
    'database' => false,
    'detect' => 'system/defines.php',
    'release' => fn () => $plugin->githubRelease('getgrav/grav', '/^grav-admin-v[\d.]+\.zip$/') + ['folder' => 'grav-admin'],
    'configure' => fn (array $data): array => ['user/config/site.yaml' => '…'],
    'install' => 'install.php',
    'deny' => ['logs', 'cache'],
]);
```

1. `release` nennt Fassung, Adresse und SHA-256-Prüfsumme einer ZIP-Datei. Passt die Prüfsumme nicht, wird nichts ausgepackt.
2. `configure` liefert Dateien, die vor der Installation entstehen, etwa die Konfiguration. `$data` enthält `name`, `domain`, `username`, `email`, `password` und `database` (`name`, `user`, `password`, `host`, `port`).
3. `install.php` läuft im PHP der Webseite, nicht im Panel, und liefert eine Funktion `(array $data, string $root): void`. Dieselben Angaben wie oben. Eine Ausnahme bricht ab, dann wird alles wieder entfernt.
4. `deny` sperrt Pfade im Webserver, `deny_in` zusammen mit `deny_ext` einzelne Endungen in Ordnern. `detect` sagt, woran man das CMS später erkennt.

Grenzen: ZIP bis 200 MB, `index.php` im obersten Ordner, nur für Webseiten auf dem Hauptserver und nur für Administratoren.

## Eine Docker-App

```json
"docker": {
    "gitea": {
        "name": "Gitea",
        "image": "gitea/gitea:1-rootless",
        "port": 3000,
        "memory": 512,
        "https": true,
        "data": "/var/lib/gitea",
        "tmpfs": ["/run:rw,nosuid,size=16m"],
        "env": { "GITEA__server__ROOT_URL": "{url}" },
        "description": "app.gitea",
        "after": "app.gitea_after"
    }
}
```

Mit dem Einspielen als root ist das Image freigegeben. Der Container läuft ohne root, ohne Sonderrechte und mit schreibgeschütztem Dateisystem; das Image muss das vertragen. `{url}` und `{domain}` werden ersetzt.

## Was Plugins nicht können

- Befehle als root ausführen
- beliebige Zeilen in die Webserver-Konfiguration schreiben, nur Pfade sperren
- eigene Bildschirme in der iOS-App
- Webseiten auf anderen Servern im Verbund bedienen
