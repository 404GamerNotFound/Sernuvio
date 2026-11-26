-- Spieleserver über eine Pterodactyl-Installation, die Sernuvio per API steuert.
-- Pterodactyl selbst ist ein eigener Dienst (Panel plus Wings auf den Spielhosts);
-- Sernuvio speichert nur die Verbindung und die Spieleserver, die es angelegt hat.

-- Eine Zeile (id = 1). Der API-Schlüssel steht verschlüsselt über Crypto::encrypt().
CREATE TABLE IF NOT EXISTS game_panel_settings (
    id INTEGER PRIMARY KEY CHECK (id = 1),
    enabled INTEGER NOT NULL DEFAULT 0,
    base_url TEXT NOT NULL DEFAULT '',
    api_key TEXT NOT NULL DEFAULT '',
    owner_user_id INTEGER NOT NULL DEFAULT 1,
    location_id INTEGER NOT NULL DEFAULT 0,
    port_range TEXT NOT NULL DEFAULT '25565-25665',
    updated_at TEXT
);

INSERT OR IGNORE INTO game_panel_settings (id) VALUES (1);

-- Die Spieleserver, die über Sernuvio angelegt wurden. Der Status kommt
-- nicht aus dieser Tabelle, sondern weiterhin aus dem Pterodactyl-Panel.
CREATE TABLE IF NOT EXISTS game_servers (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    ptero_server_id INTEGER NOT NULL UNIQUE,
    identifier TEXT NOT NULL,
    name TEXT NOT NULL,
    egg_id INTEGER NOT NULL,
    egg_name TEXT NOT NULL DEFAULT '',
    memory_mb INTEGER NOT NULL,
    disk_mb INTEGER NOT NULL,
    cpu_percent INTEGER NOT NULL,
    created_by INTEGER,
    created_at TEXT NOT NULL
);
