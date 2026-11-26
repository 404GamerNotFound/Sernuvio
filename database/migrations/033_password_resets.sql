-- Passwort zurücksetzen per E-Mail.
--
-- Je angeforderter Link ein Eintrag. Gespeichert wird nur der Hash des Schlüssels,
-- der im Link steht. Ein Eintrag gilt eine Stunde und nur einmal.

CREATE TABLE IF NOT EXISTS password_resets (
    token_hash TEXT PRIMARY KEY,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    used_at TEXT
);

CREATE INDEX IF NOT EXISTS idx_password_resets_user ON password_resets (user_id, created_at);
