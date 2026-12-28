-- PostgreSQL je Webseite: eine Datenbank, eine gleichnamige Rolle. MySQL steht weiter in site_databases.
CREATE TABLE site_postgres (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    website_id INTEGER NOT NULL REFERENCES websites(id) ON DELETE CASCADE,
    name VARCHAR(63) NOT NULL UNIQUE,
    secret TEXT NOT NULL,
    created_at DATETIME NOT NULL
);
CREATE INDEX idx_site_postgres_website ON site_postgres (website_id);
