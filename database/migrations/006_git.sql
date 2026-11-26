-- Git-Anbindung je Webseite. Sernuvio holt von einem entfernten Repository;
-- es wird hier nicht entwickelt, es wird veröffentlicht.
--
-- Je Webseite höchstens ein Repository (UNIQUE auf website_id). Der eigentliche
-- Klon liegt im Dateisystem neben dem Dokumentenverzeichnis, hier steht nur,
-- woher er kommt und wie der Zugang aussieht.
CREATE TABLE IF NOT EXISTS git_repositories (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    website_id INTEGER NOT NULL UNIQUE REFERENCES websites(id) ON DELETE CASCADE,

    -- Adresse des Repositorys. Nur https:// und ssh, nie mit Zugangsdaten darin.
    url TEXT NOT NULL,
    branch TEXT NOT NULL DEFAULT 'main',

    -- 'none' (öffentlich), 'token' (HTTPS) oder 'key' (SSH-Deploy-Key)
    auth_mode TEXT NOT NULL DEFAULT 'none',

    -- Benutzername für den Token-Zugang, soweit der Anbieter einen braucht
    username TEXT NOT NULL DEFAULT '',

    -- Token beziehungsweise privater Schlüssel, verschlüsselt
    secret_encrypted TEXT NOT NULL DEFAULT '',

    -- Öffentlicher Teil des Deploy-Keys. Der darf jeder sehen.
    public_key TEXT NOT NULL DEFAULT '',

    -- Zielverzeichnis der Veröffentlichung. Leer heißt: Dokumentenverzeichnis.
    target_path TEXT NOT NULL DEFAULT '',

    cloned_at TEXT,
    last_commit TEXT NOT NULL DEFAULT '',
    last_deployed_at TEXT,
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE INDEX IF NOT EXISTS idx_git_website ON git_repositories (website_id);
