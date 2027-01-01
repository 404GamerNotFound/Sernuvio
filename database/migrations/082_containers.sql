-- Eigene Docker-Container des Administrators. Zustand und Daten führt der root-Helfer sernuvio-docker;
-- hier stehen die Einstellungen. `settings` ist verschlüsselt, weil in der Umgebung Kennwörter stehen.
CREATE TABLE containers (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name VARCHAR(40) NOT NULL,
    image VARCHAR(200) NOT NULL,
    settings TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE UNIQUE INDEX idx_containers_name ON containers (name);
