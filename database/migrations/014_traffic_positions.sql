CREATE TABLE IF NOT EXISTS website_traffic_positions (
    website_id INTEGER NOT NULL REFERENCES websites(id) ON DELETE CASCADE,
    log_path TEXT NOT NULL,
    device INTEGER NOT NULL,
    inode INTEGER NOT NULL,
    byte_offset INTEGER NOT NULL,
    revision INTEGER NOT NULL,
    PRIMARY KEY (website_id, log_path)
);
