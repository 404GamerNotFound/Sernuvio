# Sernuvio REST-API und MCP-Server

## Schlüssel anlegen

**Konto → API-Schlüssel**: Name, Rechte (*Nur lesen* oder *Lesen und ändern*) und Laufzeit wählen.
Der Schlüssel (`svt_<Kennung>_<Geheimnis>`) steht genau einmal da; gespeichert ist nur sein
SHA-256-Wert. Ein Schlüssel handelt als das Konto, das ihn angelegt hat, mit genau dessen Rechten:
ein Kunde sieht über die API nur seine Webseiten, Zonen und Mail-Domains, wie in der Oberfläche.
Administratoren gelten die erlaubten Netze aus den Sicherheitseinstellungen auch für Schlüssel.

## Anmeldung einer App (iOS-App)

Statt einen Schlüssel von Hand anzulegen, meldet sich eine App mit den Zugangsdaten an und
bekommt einen eigenen Schlüssel. Er erscheint auf der Kontoseite mit der Markierung *App*, läuft
nach `auth.app_token_days` (Vorgabe 90) Tagen ab und endet mit jedem Passwortwechsel. Meldet
sich dasselbe Gerät (`device_id`) erneut an, ersetzt der neue Schlüssel den alten; je Konto
bleiben höchstens zehn App-Schlüssel. Abschalten: `auth.app_login = false`.

```
GET  /api/v1/info                      → {"data": {"name": "Sernuvio", "api": 1, "app_login": true}}
POST /api/v1/auth/login
     {"email": "…", "password": "…", "code": "123456", "device_id": "UUID",
      "device_name": "iPhone von Tony", "scope": "write"}
                                       → {"data": {"token": "svt_…", "scope": "write",
                                           "expires_at": "…", "user": {"id", "name", "email", "role"}}}
DELETE /api/v1/auth/token              → Schlüssel der Anfrage löschen (Abmelden)
```

`email` nimmt auch den Benutzernamen an.

| Status | Code | Bedeutung |
|---|---|---|
| 401 | `invalid_credentials` | E-Mail oder Passwort falsch (gleiche Antwort für beides) |
| 401 | `second_factor_required` | Passwort stimmt, Zwei-Faktor-Code fehlt — erneut mit `code` senden |
| 401 | `second_factor_invalid` | Code falsch; ein Wiederherstellungscode geht ebenfalls |
| 403 | `network_blocked` | Administrator außerhalb der erlaubten Netze |
| 403 | `app_login_disabled` | Anmeldung von Apps abgeschaltet |
| 429 | `locked` | Zu viele Fehlversuche, `Retry-After` in Sekunden |

Die Sperre nach Fehlversuchen ist dieselbe wie im Browser (je Adresse und je Konto).

## Aufruf

```
GET https://panel.example.com:8443/api/v1/websites
Authorization: Bearer svt_0123456789ab_…
```

Nur über HTTPS (Ausnahme: `auth.cookie_secure = false` in der Konfiguration, etwa hinter einem
Proxy oder im WireGuard-Netz). Antworten sind JSON, entweder `{"data": …}` oder
`{"error": {"code": "…", "message": "…"}}`.

| Status | Code | Bedeutung |
|---|---|---|
| 401 | `unauthorized` | Schlüssel fehlt, ist falsch oder abgelaufen |
| 403 | `second_factor_required_for_admins` | Das Panel verlangt von Administratoren einen zweiten Faktor, das Konto hat keinen |
| 403 | `read_only_token` | Schreibender Aufruf mit einem Schlüssel „Nur lesen" |
| 403 | `forbidden` | Das Konto darf das nicht (Paket, Rolle) |
| 404 | `not_found` | Unbekannt oder nicht sichtbar — beides sieht gleich aus |
| 409 | `busy`, `unavailable`, `rejected`, `node_unavailable` | Fachlich abgelehnt, Meldung in `message` |

## Endpunkte

| Methode | Pfad | Schreibend | Inhalt |
|---|---|---|---|
| GET | `/info` | | Ohne Schlüssel: Name und API-Stand, ob Apps sich anmelden dürfen |
| POST | `/auth/login` | | Ohne Schlüssel: Anmeldung einer App (siehe oben) |
| DELETE | `/auth/token` | | Den eigenen Schlüssel löschen (auch mit „Nur lesen“) |
| GET | `/me` | | Konto, Rolle, Rechte des Schlüssels, `timezone` (Zeiten ohne Zone sind Ortszeit des Servers), `features`, `accent` (Farbe des Themes, sonst null) |
| GET | `/plans` | | Pakete mit ihren Grenzen (nur Administratoren und Wiederverkäufer, wie alles unter `/customers`) |
| GET | `/customers`, `/customers?email=…` | | Eigene Kunden: Paket, gesperrt? Administratoren sehen alle |
| GET | `/customers/{id}` | | Ein Kunde, dazu `usage` (belegt und Grenze, 0 = keine) und `websites` |
| POST | `/customers` | ja | Kunde anlegen: `{"email": "…", "name": "…", "password": "…", "plan": "Premium 1"}`; `plan` ist Name oder Nummer. Gibt es die Adresse schon: 409 `exists` |
| POST | `/customers/{id}/{plan\|password}` | ja | Paket wechseln `{"plan": …}` oder Kennwort setzen `{"password": "…"}` |
| POST | `/customers/{id}/{suspend\|unsuspend}` | ja | Sperren (`{"reason": "…"}`) und freigeben; `notes` nennt, was nicht geklappt hat |
| POST | `/customers/{id}/login` | ja | Einmaliger Anmeldelink, eine Minute gültig: `url` |
| POST | `/customers/{id}/delete` | ja | Löschen: `{"confirm": "<E-Mail des Kontos>", "purge": true}`; mit `purge` samt Webseiten, Datenbanken, Mail-Domains und DNS-Zonen, sonst nur ohne Webseiten |
| GET | `/websites` | | Webseiten des Kontos |
| POST | `/websites` | ja | Webseite anlegen: `{"domain": "…", "customer_id": 7, "name": "…", "wordpress": {"username", "email", "password"}}`; `wordpress` und `name` können fehlen, `customer_id` lassen Kunden weg. `problem` ist nicht leer, wenn sie angelegt, aber noch nicht eingerichtet ist |
| POST | `/websites/{id}/delete` | ja | Webseite mit allem löschen: `{"confirm": "<Domain>"}` |
| GET | `/websites/{id}` | | Eine Webseite; `screenshot` ist die Aufnahmezeit des Vorschaubilds (Unixzeit) oder `null` |
| GET | `/websites/{id}/screenshot` | `size=klein` für die kleine Fassung | Das Vorschaubild als PNG, kein JSON. Kein MCP-Werkzeug |
| GET | `/websites/{id}/databases` | | Datenbanken (lokale Webseiten: nur Administratoren) |
| POST | `/websites/{id}/databases` | ja | Datenbank anlegen: `{"kind": "mysql", "name": "shop"}` (oder `sqlite`); die Antwort enthält Host, Benutzer und Kennwort. Nur bei Webseiten, die für einen Kunden angelegt wurden |
| GET | `/websites/{id}/files?path=ordner` | | Inhalt eines Ordners im Dokumentenverzeichnis |
| POST | `/websites/{id}/files` | ja | Anlegen, umbenennen, löschen, ZIP entpacken: `{"action": "create-file"\|"create-directory"\|"rename"\|"delete"\|"unzip", "path": "…", "name": "…"}`; beim Anlegen ist `path` der übergeordnete Ordner; `unzip` ersetzt Vorhandenes nur mit `"replace": true` |
| GET | `/websites/{id}/files/content?path=index.php` | | Textdatei (UTF-8) mit `content` und `hash` |
| POST | `/websites/{id}/files/content` | ja | Vorhandene Textdatei speichern: `{"path": "…", "content": "…", "hash": "…"}`; mit `hash` wird abgelehnt, wenn sie inzwischen geändert wurde |
| GET | `/websites/{id}/cache` | | Seiten-Cache: verfügbar, an/aus, Minuten |
| POST | `/websites/{id}/cache` | ja | Seiten-Cache setzen: `{"enabled": true, "minutes": 10}` |
| POST | `/websites/{id}/cache/purge` | ja | Seiten-Cache leeren |
| GET | `/websites/{id}/backups` | | Sicherungen, Zeitplan, läuft gerade eine? |
| POST | `/websites/{id}/backups` | ja | Sicherung starten; Text `{"files": true, "databases": true}` |
| POST | `/websites/{id}/backups/{backup}/restore` | ja | Sicherung einspielen; Text `{"files": true, "databases": true, "clean": false}` |
| GET | `/websites/{id}/certificate` | | Zertifikat: Zustand, Namen, Ablauf, HTTPS an?, läuft ein Auftrag (`busy`), selbst hochgeladen (`own`) |
| POST | `/websites/{id}/certificate/renew` | ja | Vorhandenes Zertifikat erneuern |
| POST | `/websites/{id}/certificate/request` | ja | Erstes Zertifikat anfordern, Text `{"email": "…"}` optional; prüft vorher die Erreichbarkeit, bei Fehlschlag `started: false` mit `checks` |
| POST | `/websites/{id}/certificate/activate` | ja | HTTPS einschalten, sobald ein passendes Zertifikat da ist |
| GET | `/websites/{id}/stats` | | Traffic der letzten 30 Tage, Summe des Monats, Erreichbarkeits-Wächter |
| POST | `/websites/{id}/uptime` | ja | Erreichbarkeits-Wächter schalten: `{"enabled": true}` |
| GET | `/websites/{id}/cron` | | Geplante Aufgaben |
| POST | `/websites/{id}/cron/{task}/run` | ja | Aufgabe jetzt ausführen |
| POST | `/websites/{id}/cron/{task}/toggle` | ja | Aufgabe anhalten oder wieder einschalten; Antwort `enabled` |
| GET | `/websites/{id}/git` | | Git-Anbindung und veröffentlichter Stand |
| POST | `/websites/{id}/git/pull` | ja | Holen und veröffentlichen |
| GET | `/websites/{id}/logs/{access\|error}?lines=100` | | Letzte Zeilen eines Protokolls |
| GET | `/vms`, `/vms/{id}` | | Virtuelle Maschinen: Größe, Zustand, Ports, Snapshots, laufender Auftrag |
| POST | `/vms/{id}/{start\|stop\|restart}` | ja | Virtuelle Maschine schalten |
| GET | `/steam`, `/steam/{id}` | | Spieleserver mit SteamCMD (nur Administratoren, sonst leer): Spiel, Zustand, Adresse, Ports, Arbeitsspeicher, laufender Auftrag samt Fortschritt |
| GET | `/steam/{id}/log` | | Letzte Ausgabe des Spiels |
| POST | `/steam/{id}/{start\|stop\|restart\|update}` | ja | Spieleserver schalten oder aktualisieren |
| POST | `/steam/{id}/command` | ja | Eine Zeile an das Spiel: `{"line": "save"}` |
| GET | `/containers` | | Docker-Container der eigenen Webseiten, für Administratoren alle des Servers: Zustand (`running`, `exited`, `loading` …), CPU, Arbeitsspeicher, `website_id` (`null` bei fremden wie Spieleservern) |
| POST | `/containers/{nummer}/{start\|stop\|restart\|update}` | ja | Eigenen Container schalten, nur Administratoren (`container-<nummer>` in `/containers`) |
| POST | `/websites/{id}/docker/{start\|stop\|restart}` | ja | Container der Webseite schalten |
| GET | `/websites/{id}/nodejs` | | Node.js-Anwendung: Einstellungen, Port, Zustand (Umgebung nur mit Namen) |
| POST | `/websites/{id}/nodejs/{start\|restart\|stop}` | ja | Node.js-Anwendung schalten |
| GET | `/websites/{id}/robots` | | robots.txt: Art, Inhalt, noindex, Prüfung |
| POST | `/websites/{id}/robots` | ja | robots.txt setzen: `{"mode": "managed"\|"site", "content": "…", "noindex": false}` |
| GET | `/websites/{id}/maintenance` | | Wartungsmodus: an/aus, eigene Adressliste |
| POST | `/websites/{id}/maintenance` | ja | Wartungsmodus setzen: `{"enabled": true, "ips": ["203.0.113.7"]}`; eine erste eigene 503-Seite entsteht beim ersten Einschalten, falls noch keine vorhanden ist |
| GET | `/wordpress` | | Alle WordPress-Installationen: Version, offene Aktualisierungen, Prüfpunkte |
| GET | `/websites/{id}/wordpress` | | WordPress einer Webseite: Plugins, Themes, Prüfpunkte (`title`, `text`, `fix` = lässt sich beheben, `warning` = vorher nachfragen), Einstellungen, Stände, laufender Vorgang |
| POST | `/websites/{id}/wordpress` | ja | Vorgang einreihen: `{"action": "wp-update", "parts": ["core","plugins","themes"], "smart": true, "slugs": []}`; weitere Vorgänge `wp-scan`, `wp-verify`, `wp-plugin-activate`/`-deactivate` (mit `slugs`), `wp-maintenance-on`/`-off`, `wp-harden` (`salts`), `wp-search-replace` (`from`, `to`), `wp-rollback` (`snapshot`), `wp-plugin-install` (`slugs`, `activate`), `wp-plugin-delete`, `wp-theme-install`, `wp-theme-activate`, `wp-theme-delete` (`slugs`), `wp-debug-off`, `wp-index-on`/`-off`, `wp-fix` (`checks`: Prüfpunkte aus `GET`; leer behebt alles Behebbare und löscht dabei auch inaktive Plugins und sperrt `xmlrpc.php`) |
| GET | `/websites/{id}/malware` | | Ergebnis der letzten Schadcode-Suche |
| POST | `/websites/{id}/malware` | ja | Schadcode-Suche starten |
| GET | `/security-audit` | | Sicherheitsprüfung als Ampel (nur Administratoren) |
| GET | `/dns/zones` | | DNS-Zonen des Kontos |
| GET | `/dns/zones/{zone}` | | Einträge einer Zone |
| POST | `/dns/zones/{zone}/records` | ja | Eintrag ergänzen: `{"type": "A", "name": "www", "content": "203.0.113.7", "ttl": 3600}` |
| POST | `/dns/zones/{zone}/records/update` | ja | Einen Wert ersetzen: `type`, `name`, `content` wie von der Zone genannt, dazu `new_content` und `ttl` (gilt für alle Werte dieses Namens und Typs) |
| POST | `/dns/zones/{zone}/records/delete` | ja | Einen Wert löschen: `type`, `name`, `content` wie von der Zone genannt |
| GET | `/dns/diagnose/{domain}` | | DNS-Diagnose: NS, Server, A/AAAA, www, MX, SPF, DKIM, DMARC, CAA mit ok/info/warn/error |
| GET | `/mail/domains` | | Mail-Domains mit Postfächern (`accounts`: Größe, Belegung, Weiterleitung, Abwesenheit) und Aliassen |
| POST | `/mail/domains/{id}/mailboxes` | ja | Postfach anlegen: `{"local_part": "info", "password": "…"}` |
| POST | `/mail/mailboxes/{id}/vacation` | ja | Abwesenheitsnotiz: `{"enabled": true, "subject": "…", "text": "…"}` |
| POST | `/mail/mailboxes/{id}/delete` | ja | Postfach löschen; Nachrichten bleiben auf dem Server |
| POST | `/mail/domains/{id}/aliases` | ja | Alias anlegen: `{"local_part": "vertrieb", "destination": "info@example.com"}` |
| POST | `/mail/aliases/{id}/delete` | ja | Alias löschen |
| GET | `/server` | | Last, Speicher, Platte, Dienste (nur Administratoren) |
| GET | `/servers` | | Alle Server des Verbunds, dieser zuerst: Rolle, Messwerte mit Zeitpunkt, Dienste, Sernuvio-Version (`version`, `null` wenn unbekannt) und in `problems`, was zu tun ist: fehlende Einrichtung, unterbrochene Verbindung samt Grund, alte Version (nur Administratoren) |
| GET | `/server/history?hours=24` | | Verlauf (Last, CPU, Speicher, Platte, Netz), höchstens 240 Punkte (nur Administratoren) |
| GET | `/server/updates` | | Anstehende Pakete, Neustart nötig, letzter Auftrag (nur Administratoren) |
| POST | `/server/updates/{check\|upgrade}` | ja | Nachsehen oder alles einspielen, im Hintergrund (nur Administratoren) |
| GET | `/server/protection` | | Gesperrte Adressen je Dienst, automatische Sicherheitsupdates (nur Administratoren) |
| POST | `/server/protection/unban` | ja | Adresse freigeben: `{"ip": "203.0.113.7"}` (nur Administratoren) |
| GET | `/server/ports` | | Offene und geschlossene Ports mit Einschätzung (nur Administratoren) |
| GET | `/alerts` | | Was gerade Aufmerksamkeit braucht: nicht erreichbar, Zertifikat läuft ab, Sicherung oder Aufgabe fehlgeschlagen, Schadcode, Dienst steht, Platte voll |
| GET | `/logs/search?q=timeout&log=all` | | In den Protokollen aller eigenen Webseiten suchen (`error`, `access` oder `all`), neueste zuerst; nur das letzte Megabyte je Datei, Webseiten auf Knoten stehen in `skipped` |
| GET | `/events?page=1` | | Ereignisprotokoll, 50 je Seite, neueste zuerst (nur Administratoren) |

Webseiten auf einem Hosting-Knoten werden genauso behandelt; der Hauptserver reicht die Aufrufe
über die signierte Hosting-Leitung weiter. Ausnahme: WordPress-Verwaltung und Schadcode-Suche gibt
es vorerst nur für Webseiten auf dem Hauptserver.

## Bildschirme der App

`GET /panel/<Pfad der Oberfläche>` liefert der iOS-App einen fertigen Bildschirm, `POST /panel/<Pfad>`
führt dieselbe Aktion aus wie der Knopf im Browser, mit denselben Prüfungen. Beide Routen nehmen nur
Schlüssel an, die eine App über `/auth/login` bekommen hat; ein von Hand angelegter Schlüssel erhält
403 `app_only`. Für Skripte gibt es die Endpunkte oben. Das Format ist für die App gemacht und kann
sich mit jeder Version ändern.

```json
{"title": "Aufgaben", "subtitle": "example.com", "poll": false,
 "sections": [{"title": "", "footer": "", "rows": [], "form": null}]}
```

- Zeilen (`type`): `fact` (wahlweise mit `share` von 0 bis 1 als Balken), `text`, `log`, `link`, `item`
  (mit `actions`, wahlweise `colors` als Farbmuster), `action`, `chart` (`labels`, `series` aus `label` und `values`; `text` als Ersatz).
- `tabs` (wahlweise): Umschalter über dem Bildschirm, je Eintrag `label`, `path`, `selected`.
- Aktion: `label`, `path`, `kind` (`post` oder `download`), `values`, `fields`, `confirm`, `style`.
- Feld (`type`): `text`, `secure`, `number`, `toggle`, `select`, `multi`, `multiline`, `code`,
  `code_multiline`, `email`, `url`, `file`, `color` (`#rrggbb`; `own_<name>` daneben schaltet die Farbe ein).
- `poll: true` heißt: Es läuft etwas, alle fünf Sekunden neu laden.
- Antwort auf eine Aktion: `message`, dazu wahlweise `url` (im Browser öffnen), `screen` (einmal
  anzeigen, etwa Verbindungsdaten) und `website_id`. Eine Ablehnung kommt als 409 `rejected`.
- Dateien gehen als `multipart/form-data` hinauf und als Datei mit `Content-Disposition` herunter.

## Terminal und Push in der App

Diese Routen nehmen nur Schlüssel einer angemeldeten App an und haben kein MCP-Werkzeug.

- `GET /terminal` nennt, was sich öffnen lässt, und ob dieses Gerät freigegeben ist (`allowed`). Freigegeben wird
  es im Browser unter *Mein Konto* mit dem eigenen Passwort. Ohne Freigabe antworten die übrigen Routen mit 403
  `terminal_locked`, auch mitten in einer Sitzung.
- `POST /terminal/open` mit `{"website_id": 3}` oder `{"server": 0}` (nur Administratoren, 0 ist dieser Server), dazu
  `columns` und `rows`; Antwort `token`. Danach `GET /terminal/{token}/output?since=0` (`data` als Base64, `offset`,
  `closed`, `reason`), `POST /terminal/{token}/input` mit `{"data": "<Base64>"}` und `POST /terminal/{token}/close`.
- `GET /push` sagt, ob ein Versanddienst eingetragen ist. `POST /push/register` meldet das Gerät an (`device`, `secret`,
  `sandbox`, `label`), `POST /push/remove` ab. Jede Mitteilung ist mit `secret` verschlüsselt (AES-256-GCM).

## Shops

Für WHMCS gibt es ein fertiges Modul, siehe [whmcs.md](whmcs.md).

## Home Assistant

Die Integration [ha-sernuvio](https://github.com/404GamerNotFound/ha-sernuvio) zeigt Webseiten, Container, virtuelle Maschinen und Server in Home Assistant. Sie
benutzt nur diese API und einen von Hand angelegten Schlüssel.

## MCP-Server (Claude und andere KI-Assistenten)

`bin/sernuvio-mcp.php` ist ein MCP-Server mit Transport *stdio*. Er läuft auf dem Rechner des
Assistenten, nicht auf dem Server, und spricht nur die REST-API an. Voraussetzung: PHP ab 8.1.
Die Datei lässt sich einzeln kopieren.

Eintrag in `claude_desktop_config.json` (Claude Desktop, *Einstellungen → Entwickler*):

```json
{
  "mcpServers": {
    "sernuvio": {
      "command": "php",
      "args": ["/Pfad/zu/sernuvio-mcp.php"],
      "env": {
        "SERNUVIO_URL": "https://panel.example.com:8443",
        "SERNUVIO_TOKEN": "svt_…"
      }
    }
  }
}
```

Das Zertifikat, das `install.sh` für das Panel selbst ausstellt, kennt der eigene Rechner nicht.
Dann entweder das Zertifikat ablegen und `SERNUVIO_CA_FILE` darauf zeigen lassen (die Datei liegt
auf dem Server unter `/etc/sernuvio/panel/cert.pem`), oder — nur im eigenen Netz —
`"SERNUVIO_INSECURE": "1"` setzen.

Werkzeuge: `whoami`, `list_websites`, `get_website`, `list_databases`, `list_files`, `read_file`, `write_file`, `change_files`, `get_page_cache`, `set_page_cache`, `purge_page_cache`, `list_backups`,
`create_backup`, `restore_backup`, `get_certificate`, `renew_certificate`, `request_certificate`, `activate_https`, `get_website_stats`, `set_uptime_monitoring`, `server_history`, `list_events`, `search_logs`, `list_alerts`, `list_cron_tasks`, `run_cron_task`, `toggle_cron_task`, `get_git_status`,
`git_pull`, `list_vms`, `control_vm`, `list_steam_servers`, `get_steam_log`, `control_steam_server`, `list_containers`, `control_container`, `get_nodejs_app`, `control_nodejs_app`, `get_robots_txt`, `set_robots_txt`, `get_maintenance_mode`, `set_maintenance_mode`, `list_wordpress`, `get_wordpress`, `run_wordpress_task`,
`get_malware_scan`, `start_malware_scan`, `security_audit`, `read_log`, `list_dns_zones`, `get_dns_zone`, `diagnose_dns`, `add_dns_record`, `update_dns_record`, `delete_dns_record`, `list_mail_domains`, `add_mail_alias`, `delete_mail_alias`, `delete_mailbox`, `set_vacation_reply`, `server_status`, `list_servers`, `get_server_updates`, `run_server_update`, `get_server_protection`, `unban_address`, `list_open_ports`.
Postfächer legt der MCP-Server nicht an, damit kein Passwort durch den Assistenten läuft.
Schreibende Werkzeuge sind als solche gekennzeichnet (`readOnlyHint: false`); mit einem Schlüssel
„Nur lesen" lehnt die API sie ab. Für einen Assistenten ist ein Schlüssel „Nur lesen" der
empfohlene Anfang.

## Plugins

Eingeschaltete Plugins können eigene Adressen unter `/api/v1/plugins/<kennung>/…` anbieten. Schlüssel, Rechte und Antworten sind dieselben wie oben, siehe `docs/plugins.md`.
