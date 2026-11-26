CREATE TABLE IF NOT EXISTS users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    email TEXT NOT NULL UNIQUE,
    name TEXT NOT NULL,
    password_hash TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS websites (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    domain TEXT NOT NULL UNIQUE,
    document_root TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

-- FTP- und SSH-Zugänge gehören zu genau einer Webseite. Das Passwort ist verschlüsselt.
CREATE TABLE IF NOT EXISTS access_credentials (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    website_id INTEGER NOT NULL REFERENCES websites(id) ON DELETE CASCADE,
    type TEXT NOT NULL CHECK (type IN ('ftp', 'ssh')),
    host TEXT NOT NULL,
    port INTEGER NOT NULL,
    username TEXT NOT NULL,
    secret_encrypted TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

-- Zuordnung: welcher Benutzer darf welchen Zugang nutzen
CREATE TABLE IF NOT EXISTS user_website_access (
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    access_credential_id INTEGER NOT NULL REFERENCES access_credentials(id) ON DELETE CASCADE,
    PRIMARY KEY (user_id, access_credential_id)
);
