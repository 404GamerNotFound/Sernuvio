-- Node.js-Anwendungen je Webseite (nur isolierte Webseiten).
-- Eine Zeile je Webseite. enabled = 1 heißt: der Dienst soll laufen, und der
-- Webserver reicht die Anfragen an 127.0.0.1:port weiter. Die Umgebungsvariablen
-- liegen verschlüsselt (Crypto), weil darin Zugangsdaten stehen.
CREATE TABLE IF NOT EXISTS node_apps (
    website_id INTEGER PRIMARY KEY REFERENCES websites(id) ON DELETE CASCADE,
    app_dir TEXT NOT NULL DEFAULT '',
    mode TEXT NOT NULL DEFAULT 'file',
    entry TEXT NOT NULL DEFAULT 'server.js',
    script TEXT NOT NULL DEFAULT 'start',
    port INTEGER NOT NULL UNIQUE,
    memory INTEGER NOT NULL DEFAULT 512,
    env TEXT NOT NULL DEFAULT '',
    enabled INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);
