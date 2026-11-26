ALTER TABLE users ADD COLUMN hosting_server_id INTEGER REFERENCES sync_servers(id);
ALTER TABLE websites ADD COLUMN hosting_server_id INTEGER REFERENCES sync_servers(id);
ALTER TABLE websites ADD COLUMN hosting_key TEXT DEFAULT NULL;
CREATE UNIQUE INDEX IF NOT EXISTS idx_websites_hosting_key ON websites(hosting_key);
CREATE TABLE IF NOT EXISTS hosting_request_nonces (
    nonce TEXT PRIMARY KEY,
    expires_at INTEGER NOT NULL
);
