-- Messwerte für die Leistungsanzeige.
--
-- Der Planer schreibt alle paar Minuten eine Zeile mit dem Zustand des Servers.
-- Daraus werden die Kurven. Alte Zeilen fallen nach monitor.keep_days weg —
-- eine Zeitreihendatenbank ist das hier nicht und soll es nicht werden.
--
-- Zeiten sind Ortszeit des Servers, wie überall sonst auch.
CREATE TABLE IF NOT EXISTS metric_samples (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    taken_at TEXT NOT NULL,

    -- Lastmittel, wie /proc/loadavg sie liefert
    load1 REAL,
    load5 REAL,
    load15 REAL,
    cores INTEGER,

    -- Auslastung seit der vorigen Messung, in Prozent über alle Kerne
    cpu_percent REAL,

    -- Arbeitsspeicher in Bytes. "used" ist belegt ohne Puffer und Cache,
    -- also das, was wirklich fehlt, nicht die Zahl aus "free".
    mem_total INTEGER,
    mem_used INTEGER,
    mem_cached INTEGER,
    swap_total INTEGER,
    swap_used INTEGER,

    -- Platte, auf der die Webseiten liegen
    disk_total INTEGER,
    disk_used INTEGER,

    -- Durchsatz in Bytes je Sekunde seit der vorigen Messung
    net_rx INTEGER,
    net_tx INTEGER,

    processes INTEGER,
    uptime INTEGER
);

CREATE INDEX IF NOT EXISTS idx_metric_samples_time ON metric_samples (taken_at);

-- Traffic und Anfragen je Webseite und Tag.
--
-- Gezählt wird fortlaufend aus dem Zugriffsprotokoll: der Sammler merkt sich,
-- bis wohin er gelesen hat, und addiert nur das Neue. Dadurch kostet das
-- Zählen nichts, auch wenn das Protokoll groß ist, und ein Wechsel der Datei
-- durch logrotate wird bemerkt.
CREATE TABLE IF NOT EXISTS website_traffic (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    website_id INTEGER NOT NULL REFERENCES websites(id) ON DELETE CASCADE,

    -- Tag als YYYY-MM-DD
    day TEXT NOT NULL,

    -- Ausgehende Bytes, Anfragen, davon Antworten ab 400
    bytes INTEGER NOT NULL DEFAULT 0,
    requests INTEGER NOT NULL DEFAULT 0,
    errors INTEGER NOT NULL DEFAULT 0,

    updated_at TEXT NOT NULL
);

CREATE UNIQUE INDEX IF NOT EXISTS idx_website_traffic_day ON website_traffic (website_id, day);
