-- Spieleserver mit SteamCMD. Ports, Dienste und Zustand führt der root-Helfer sernuvio-steam;
-- hier stehen die Einstellungen. `settings` ist verschlüsselt, weil Kennwörter darin stehen.
CREATE TABLE steam_servers (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name VARCHAR(60) NOT NULL,
    game VARCHAR(30) NOT NULL,
    memory_mb INTEGER NOT NULL,
    cpu INTEGER NOT NULL DEFAULT 0,
    settings TEXT NOT NULL,
    -- 1: Löschen ist beauftragt. Die Zeile verschwindet, sobald es den Server nicht mehr gibt
    deleting INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
