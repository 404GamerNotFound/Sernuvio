CREATE TABLE IF NOT EXISTS website_servers (
    website_id INTEGER NOT NULL REFERENCES websites(id) ON DELETE CASCADE,
    server_id VARCHAR(63) NOT NULL,
    PRIMARY KEY (website_id, server_id)
);
