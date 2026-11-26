-- Sicherungen je Webseite.
--
-- Eine Sicherung ist genau eine Datei: ein .tar.gz mit dem Dokumentenverzeichnis,
-- den Datenbankabzügen und einer manifest.json. Sie liegt außerhalb des Ordners
-- der Webseite, damit sie nicht in der nächsten Sicherung landet, nicht über den
-- Dateimanager erreichbar ist und einen Fehlgriff im Dokumentenverzeichnis
-- übersteht.
--
-- Zeiten sind Ortszeit des Servers, wie bei den geplanten Aufgaben.
CREATE TABLE IF NOT EXISTS backups (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    website_id INTEGER NOT NULL REFERENCES websites(id) ON DELETE CASCADE,

    -- Dateiname im Ordner der Webseite, ohne Pfad
    filename TEXT NOT NULL,

    size_bytes INTEGER NOT NULL DEFAULT 0,

    -- Was drin ist: 'files', 'databases' oder beides, durch Komma getrennt
    contents TEXT NOT NULL DEFAULT '',

    -- Namen der gesicherten Datenbanken, durch Komma getrennt
    databases TEXT NOT NULL DEFAULT '',

    -- 'manual' (Knopf in der Oberfläche) oder 'schedule' (Planer)
    source TEXT NOT NULL DEFAULT 'manual',

    created_at TEXT NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_backups_website ON backups (website_id, id DESC);

-- Laufende und vergangene Vorgänge: Sichern und Wiederherstellen.
-- Getrennt von der Liste der Dateien, damit auch ein gescheiterter Versuch
-- eine Spur hinterlässt und die Oberfläche sehen kann, dass gerade etwas läuft.
CREATE TABLE IF NOT EXISTS backup_jobs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    website_id INTEGER NOT NULL REFERENCES websites(id) ON DELETE CASCADE,

    -- Nur beim Wiederherstellen gesetzt: die Sicherung, aus der gelesen wird
    backup_id INTEGER,

    -- 'create' oder 'restore'
    action TEXT NOT NULL,

    -- Umfang: 'files', 'databases' oder beides
    scope TEXT NOT NULL DEFAULT '',

    -- Beim Wiederherstellen: Dokumentenverzeichnis vorher leeren?
    clean INTEGER NOT NULL DEFAULT 0,

    -- 'running', 'ok' oder 'failed'
    status TEXT NOT NULL DEFAULT 'running',

    source TEXT NOT NULL DEFAULT 'manual',

    started_at TEXT NOT NULL,
    finished_at TEXT,
    duration_ms INTEGER,

    -- Was dabei herauskam, in Klartext
    message TEXT NOT NULL DEFAULT ''
);

CREATE INDEX IF NOT EXISTS idx_backup_jobs_website ON backup_jobs (website_id, id DESC);

-- Zeitplan je Webseite. Bewusst keine zweite Cron-Schreibweise: täglich oder
-- wöchentlich reicht für Sicherungen, die Uhrzeit steht in der Konfiguration.
ALTER TABLE websites ADD COLUMN backup_schedule TEXT NOT NULL DEFAULT '';
ALTER TABLE websites ADD COLUMN backup_keep INTEGER NOT NULL DEFAULT 7;
