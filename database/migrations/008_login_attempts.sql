-- Fehlgeschlagene Anmeldungen, für das Rate-Limit.
--
-- Nur Fehlversuche landen hier, und sie werden nach dem Zeitfenster wieder
-- weggeräumt. Es ist kein Protokoll, sondern ein Zähler mit Verfallsdatum.
CREATE TABLE IF NOT EXISTS login_attempts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,

    -- Absender der Anfrage, soweit bekannt
    ip TEXT NOT NULL DEFAULT '',

    -- Kleingeschriebene E-Mail aus dem Formular. Auch wenn es das Konto nicht
    -- gibt: sonst ließe sich die Sperre je Konto umgehen, indem man rät.
    email TEXT NOT NULL DEFAULT '',

    created_at TEXT NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_login_attempts_ip ON login_attempts (ip, created_at);
CREATE INDEX IF NOT EXISTS idx_login_attempts_email ON login_attempts (email, created_at);
