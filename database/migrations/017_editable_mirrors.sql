CREATE TABLE IF NOT EXISTS website_mirrors (
    source_id INTEGER PRIMARY KEY,
    website_id INTEGER UNIQUE REFERENCES websites(id) ON DELETE CASCADE,
    domain TEXT NOT NULL,
    last_attempt INTEGER NOT NULL DEFAULT 0,
    last_return INTEGER NOT NULL DEFAULT 0,
    return_enabled INTEGER NOT NULL DEFAULT 1,
    local_revision TEXT NOT NULL DEFAULT '',
    source_revision TEXT NOT NULL DEFAULT '',
    received_at INTEGER NOT NULL DEFAULT 0,
    local_dirty INTEGER NOT NULL DEFAULT 0,
    status TEXT NOT NULL DEFAULT 'pending'
);

ALTER TABLE website_sync_targets ADD COLUMN return_revision TEXT NOT NULL DEFAULT '';
ALTER TABLE website_sync_targets ADD COLUMN last_return INTEGER NOT NULL DEFAULT 0;
