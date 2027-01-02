-- Neue Server mit einem Code aufnehmen. `code` ist verschlüsselt und verschwindet, sobald sich ein Server damit
-- gemeldet hat; geprüft wird nur gegen den Hash. `joined`: VPN und Schlüssel führt der root-Helfer sernuvio-cluster.
CREATE TABLE cluster_joins (
    id VARCHAR(16) NOT NULL PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    endpoint VARCHAR(253) NOT NULL,
    state VARCHAR(12) NOT NULL,
    secret_hash VARCHAR(64) NOT NULL,
    code TEXT NOT NULL,
    data TEXT NOT NULL,
    error TEXT NOT NULL,
    server_id INTEGER,
    expires_at INTEGER NOT NULL
);
ALTER TABLE sync_servers ADD COLUMN joined INTEGER NOT NULL DEFAULT 0;
