-- Von Sernuvio angelegte MySQL-Datenbanken, jeweils einer Webseite zugeordnet.
-- Die Datenbank selbst liegt im MySQL-Server; hier steht nur, wem sie gehört.
CREATE TABLE IF NOT EXISTS site_databases (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    website_id INTEGER NOT NULL REFERENCES websites(id) ON DELETE CASCADE,
    name TEXT NOT NULL UNIQUE,
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

-- Datenbankbenutzer. Jeder bekommt Rechte ausschließlich auf die Datenbank,
-- zu der er hier eingetragen ist. Das Passwort liegt verschlüsselt.
CREATE TABLE IF NOT EXISTS database_users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    site_database_id INTEGER NOT NULL REFERENCES site_databases(id) ON DELETE CASCADE,
    username TEXT NOT NULL,
    host TEXT NOT NULL DEFAULT 'localhost',
    secret_encrypted TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE UNIQUE INDEX IF NOT EXISTS idx_database_user ON database_users (username, host);
CREATE INDEX IF NOT EXISTS idx_database_website ON site_databases (website_id);
