-- Angemeldete Sitzungen je Konto.
--
-- Die Sitzung selbst liegt weiter bei PHP. Diese Tabelle hält je Anmeldung
-- einen Eintrag: den Hash des Tokens, das die Sitzung trägt, dazu Adresse,
-- Browser und Zeiten. Fehlt der Eintrag, ist die Sitzung beendet. Den
-- Klartext des Tokens gibt es nur in der Sitzung, nie in dieser Tabelle.
--
-- Bestehende Sitzungen haben noch keinen Eintrag und werden deshalb einmalig
-- abgemeldet.

CREATE TABLE IF NOT EXISTS user_sessions (
    id TEXT PRIMARY KEY,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    ip TEXT NOT NULL DEFAULT '',
    user_agent TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    last_seen_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE INDEX IF NOT EXISTS idx_user_sessions_user ON user_sessions (user_id);
