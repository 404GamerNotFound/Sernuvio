-- Geschützte Verzeichnisse: Passwortschutz für einen Pfad einer Webseite.
--
-- Durchgesetzt wird er vom Webserver (auth_basic bei nginx, AuthType Basic bei
-- Apache), nicht von PHP: so ist auch geschützt, was gar kein PHP ist — ein
-- Ordner mit Bildern, eine statische Vorschau, ein Verzeichnislisting.
--
-- Die .htpasswd-Dateien liegen neben dem Dokumentenverzeichnis, nicht darin.
-- Im Dokumentenverzeichnis wären sie über den Webserver erreichbar, und der
-- Dateimanager käme heran.
CREATE TABLE IF NOT EXISTS protected_dirs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    website_id INTEGER NOT NULL REFERENCES websites(id) ON DELETE CASCADE,

    -- Pfad unterhalb des Dokumentenverzeichnisses, immer mit führendem
    -- Schrägstrich und ohne abschließenden. '/' schützt die ganze Webseite.
    path TEXT NOT NULL,

    -- Was der Browser im Anmeldefenster zeigt
    realm TEXT NOT NULL DEFAULT 'Geschützter Bereich',

    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE UNIQUE INDEX IF NOT EXISTS idx_protected_dir ON protected_dirs (website_id, path);

-- Wer sich anmelden darf. Das Passwort steht nur als Hash in der .htpasswd
-- und hier; im Klartext wird es nirgends aufbewahrt, auch nicht verschlüsselt:
-- anders als bei FTP muss Sernuvio es nie wieder anzeigen können.
CREATE TABLE IF NOT EXISTS protected_users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    dir_id INTEGER NOT NULL REFERENCES protected_dirs(id) ON DELETE CASCADE,

    username TEXT NOT NULL,
    password_hash TEXT NOT NULL,

    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE UNIQUE INDEX IF NOT EXISTS idx_protected_user ON protected_users (dir_id, username);
