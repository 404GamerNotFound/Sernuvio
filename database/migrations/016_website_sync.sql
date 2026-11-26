CREATE TABLE IF NOT EXISTS sync_servers (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name VARCHAR(120) NOT NULL,
    address VARCHAR(45) NOT NULL,
    port INTEGER NOT NULL,
    host_key VARCHAR(80) NOT NULL,
    UNIQUE (address, port)
);

CREATE TABLE IF NOT EXISTS website_sync_targets (
    website_id INTEGER NOT NULL REFERENCES websites(id) ON DELETE CASCADE,
    server_id INTEGER NOT NULL REFERENCES sync_servers(id) ON DELETE CASCADE,
    last_attempt INTEGER NOT NULL DEFAULT 0,
    last_success INTEGER NOT NULL DEFAULT 0,
    status VARCHAR(10) NOT NULL DEFAULT 'pending',
    PRIMARY KEY (website_id, server_id)
);
