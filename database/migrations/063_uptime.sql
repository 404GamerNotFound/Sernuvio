-- Erreichbarkeits-Wächter je Webseite (Core\UptimeMonitor). Alle fünf Minuten ein
-- Abruf über die öffentliche Adresse; Stand je Webseite, Stundenwerte für die
-- Verfügbarkeit der letzten 24 Stunden, 7 und 30 Tage.
CREATE TABLE IF NOT EXISTS website_uptime (
    website_id INTEGER PRIMARY KEY REFERENCES websites(id) ON DELETE CASCADE,
    enabled INTEGER NOT NULL DEFAULT 1,
    state TEXT NOT NULL DEFAULT 'unknown',
    fails INTEGER NOT NULL DEFAULT 0,
    last_check TEXT,
    last_status INTEGER NOT NULL DEFAULT 0,
    last_ms INTEGER NOT NULL DEFAULT 0,
    last_error TEXT NOT NULL DEFAULT '',
    down_since TEXT
);

CREATE TABLE IF NOT EXISTS website_uptime_hours (
    website_id INTEGER NOT NULL REFERENCES websites(id) ON DELETE CASCADE,
    hour TEXT NOT NULL,
    checks INTEGER NOT NULL DEFAULT 0,
    ok INTEGER NOT NULL DEFAULT 0,
    ms_sum INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (website_id, hour)
);
