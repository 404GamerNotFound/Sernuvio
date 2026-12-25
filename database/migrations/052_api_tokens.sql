-- Zugangsschlüssel für die REST-API (/api/v1) und den MCP-Server.
-- Gespeichert wird nur der SHA-256-Wert des ganzen Schlüssels; die Kennung
-- (der öffentliche Teil) dient zum Nachschlagen. Ein Schlüssel handelt immer
-- als sein Konto, mit dessen Rechten; scope 'read' erlaubt nur Lesen.
CREATE TABLE IF NOT EXISTS api_tokens (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    name TEXT NOT NULL,
    lookup TEXT NOT NULL UNIQUE,
    token_hash TEXT NOT NULL,
    scope TEXT NOT NULL DEFAULT 'read',
    expires_at TEXT,
    last_used_at TEXT,
    last_used_ip TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL
);

CREATE INDEX IF NOT EXISTS api_tokens_user ON api_tokens (user_id);
