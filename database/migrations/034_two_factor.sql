-- Zwei-Faktor-Anmeldung mit Authenticator-App (TOTP, RFC 6238).
--
-- totp_secret: das Geheimnis, verschlüsselt mit Crypto. NULL heißt: aus.
-- totp_last_step: der letzte benutzte Zeitschritt. Ein Code gilt nur einmal.
-- Wiederherstellungscodes stehen nur als Hash da.

ALTER TABLE users ADD COLUMN totp_secret TEXT;
ALTER TABLE users ADD COLUMN totp_last_step INTEGER NOT NULL DEFAULT 0;

CREATE TABLE IF NOT EXISTS user_recovery_codes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    code_hash TEXT NOT NULL,
    used_at TEXT
);

CREATE INDEX IF NOT EXISTS idx_recovery_codes_user ON user_recovery_codes (user_id);
