# Oberflächentests

Playwright bedient das echte Panel im Browser: echte Anmeldung, echte Formulare, eigene Datenbank. Der Server dahinter ist erfunden (die Bühne der
Demo, siehe `demo.md`): kein Netz, keine Programme, keine echten Daten. Jede der drei Gruppen bekommt ihr eigenes Panel, am Ende ist alles wieder weg.

```bash
cd tests/ui
PLAYWRIGHT_SKIP_BROWSER_DOWNLOAD=1 npm ci     # einmal; benutzt das installierte Chrome
npx playwright test                           # alles
npx playwright test --project=ablauf --ui     # eine Gruppe, zum Zusehen
npx playwright show-report                    # Bericht mit Bildern
```

| Gruppe | Was sie prüft |
|---|---|
| `seiten` | Jede über Links erreichbare Seite als Administrator, Kunde und ohne Anmeldung, am Rechner (hell) und am Handy (dunkel): Fehler von PHP und JavaScript, tote Links, fehlende Übersetzungen, doppelte Kennungen, zu breite Seiten, Kontrast und Bedienbarkeit (axe) |
| `ablauf` | Was Menschen tun: anmelden, zweiter Faktor, Dateien bearbeiten, Aufgaben, Benutzer, Container, Einstellungen, dazu jeder Dialog und jedes Menü einmal offen |
| `formulare` | Jedes Formular bösartig, leer und wie vorbelegt: kein Absturz, und nirgends taucht eingeschleustes HTML auf |

Neue Seiten und Formulare prüfen `seiten` und `formulare` von selbst. Für eine neue Funktion gehört ein Ablauf in `ablauf.spec.js`.

**Nicht geprüft** wird, was ein root-Helfer wirklich tut. Dafür gibt es `tests/*.sh` und `tests/real.sh`.
