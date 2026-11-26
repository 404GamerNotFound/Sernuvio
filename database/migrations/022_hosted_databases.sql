CREATE TABLE hosted_database_requests (
    website_id INTEGER NOT NULL REFERENCES websites(id) ON DELETE CASCADE,
    kind TEXT NOT NULL CHECK (kind IN ('mysql', 'sqlite')),
    name TEXT NOT NULL,
    resource TEXT NOT NULL,
    PRIMARY KEY (website_id, kind, name)
);
