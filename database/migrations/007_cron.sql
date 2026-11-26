-- Geplante Aufgaben je Webseite.
--
-- Sernuvio plant selbst: ein einziger Eintrag in der System-Crontab ruft
-- bin/scheduler.php auf, alles Weitere steht hier. Dadurch gibt es zu jedem
-- Lauf einen Verlauf mit Ausgabe, Dauer und Rückgabewert.
--
-- Zeiten: Zeitpläne und alle Zeitstempel in dieser Tabelle sind Ortszeit des
-- Servers, nicht UTC. Wer "3 Uhr nachts" einträgt, meint drei Uhr nachts.
CREATE TABLE IF NOT EXISTS cron_tasks (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    website_id INTEGER NOT NULL REFERENCES websites(id) ON DELETE CASCADE,

    name TEXT NOT NULL,

    -- 'script' (PHP-Datei im Dokumentenverzeichnis) oder 'url' (Adresse der Webseite)
    type TEXT NOT NULL DEFAULT 'script',

    -- Bei 'script' ein Pfad unterhalb des Dokumentenverzeichnisses,
    -- bei 'url' ein Pfad wie /cron.php?key=… oder die vollständige Adresse.
    target TEXT NOT NULL,

    -- Nur bei 'script': Argumente, durch Leerzeichen getrennt. Keine Shell.
    arguments TEXT NOT NULL DEFAULT '',

    -- Fünf Felder in der Schreibweise von cron
    schedule TEXT NOT NULL,

    enabled INTEGER NOT NULL DEFAULT 1,

    -- Gesetzt, solange ein Lauf dieser Aufgabe läuft. Verhindert, dass sich
    -- ein langsamer Lauf mit dem nächsten überholt.
    running_since TEXT,

    last_run_at TEXT,
    last_status TEXT NOT NULL DEFAULT '',
    last_exit_code INTEGER,
    last_duration_ms INTEGER,

    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE INDEX IF NOT EXISTS idx_cron_tasks_website ON cron_tasks (website_id);
CREATE INDEX IF NOT EXISTS idx_cron_tasks_enabled ON cron_tasks (enabled);

-- Verlauf. Wird beschnitten, es bleiben die jüngsten Läufe je Aufgabe.
CREATE TABLE IF NOT EXISTS cron_runs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    task_id INTEGER NOT NULL REFERENCES cron_tasks(id) ON DELETE CASCADE,

    started_at TEXT NOT NULL,
    finished_at TEXT,

    -- 'running', 'ok', 'failed' oder 'timeout'
    status TEXT NOT NULL DEFAULT 'running',

    exit_code INTEGER,
    duration_ms INTEGER,
    output TEXT NOT NULL DEFAULT '',

    -- 'schedule' (vom Planer) oder 'manual' (Knopf in der Oberfläche)
    source TEXT NOT NULL DEFAULT 'schedule'
);

CREATE INDEX IF NOT EXISTS idx_cron_runs_task ON cron_runs (task_id, id DESC);
