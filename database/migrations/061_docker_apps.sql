-- Ein Docker-Container je isolierter Webseite, hinter dem Webserver (Core\DockerApps).
-- Welche Images laufen dürfen, steht nicht hier, sondern root-eigen in
-- /etc/sernuvio/docker.ini; der Helfer sernuvio-docker prüft selbst.
--   port           Port auf 127.0.0.1, aus dem Bereich, den sich Node.js und Docker teilen
--   internal_port  Port im Container
CREATE TABLE IF NOT EXISTS docker_apps (
    website_id INTEGER PRIMARY KEY REFERENCES websites(id) ON DELETE CASCADE,
    image TEXT NOT NULL,
    internal_port INTEGER NOT NULL DEFAULT 8080,
    port INTEGER NOT NULL UNIQUE,
    memory INTEGER NOT NULL DEFAULT 256,
    cpus REAL NOT NULL DEFAULT 0.5,
    env TEXT NOT NULL DEFAULT '',
    enabled INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);
