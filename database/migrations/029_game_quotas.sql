ALTER TABLE plans ADD COLUMN max_games INTEGER NOT NULL DEFAULT 1;
ALTER TABLE plans ADD COLUMN max_game_memory_mb INTEGER NOT NULL DEFAULT 1024;
ALTER TABLE plans ADD COLUMN max_game_disk_mb INTEGER NOT NULL DEFAULT 3072;
ALTER TABLE plans ADD COLUMN max_game_cpu_percent INTEGER NOT NULL DEFAULT 100;

ALTER TABLE users ADD COLUMN max_games INTEGER;
ALTER TABLE users ADD COLUMN max_game_memory_mb INTEGER;
ALTER TABLE users ADD COLUMN max_game_disk_mb INTEGER;
ALTER TABLE users ADD COLUMN max_game_cpu_percent INTEGER;

ALTER TABLE game_servers ADD COLUMN owner_id INTEGER REFERENCES users(id) ON DELETE SET NULL;
ALTER TABLE game_servers ADD COLUMN ptero_uuid VARCHAR(36);
CREATE INDEX game_servers_owner ON game_servers(owner_id);
CREATE UNIQUE INDEX game_servers_uuid ON game_servers(ptero_uuid);

CREATE TABLE game_provisions (
    owner_id INTEGER PRIMARY KEY REFERENCES users(id) ON DELETE RESTRICT,
    external_id VARCHAR(64) NOT NULL UNIQUE,
    panel_url VARCHAR(255) NOT NULL,
    payload TEXT NOT NULL,
    record TEXT NOT NULL
);
