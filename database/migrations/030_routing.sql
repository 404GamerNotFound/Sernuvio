-- Weiterleitungen und Hotlink-Schutz je Webseite.
--
-- Beides wird im Webserver umgesetzt (nginx-Blöcke bzw. Apache-Regeln) und
-- steht deshalb in der erzeugten Konfiguration, nicht in PHP. So greift es
-- auch für Dateien, die PHP gar nicht sehen würde.

-- Weiterleitungen: alles unterhalb eines Pfades wird an eine Adresse geschickt.
CREATE TABLE IF NOT EXISTS website_redirects (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    website_id INTEGER NOT NULL REFERENCES websites(id) ON DELETE CASCADE,

    -- Pfad unterhalb des Dokumentenverzeichnisses, mit führendem Schrägstrich
    source_path TEXT NOT NULL,

    -- Vollständige Adresse mit http:// oder https://
    target_url TEXT NOT NULL,

    -- 301, 302, 307 oder 308
    status_code INTEGER NOT NULL DEFAULT 301,

    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE UNIQUE INDEX IF NOT EXISTS idx_website_redirect ON website_redirects (website_id, source_path);

-- Hotlink-Schutz: Bilder, Videos und PDFs nur für die eigenen Hosts und die
-- hier eingetragenen Hosts ausliefern. Eine Zeile je Webseite, höchstens.
CREATE TABLE IF NOT EXISTS website_hotlink (
    website_id INTEGER PRIMARY KEY REFERENCES websites(id) ON DELETE CASCADE,
    enabled INTEGER NOT NULL DEFAULT 0,

    -- Zusätzlich erlaubte Hosts, durch Leerzeichen oder Komma getrennt.
    -- "*.beispiel.de" erlaubt auch alle Unterdomains.
    allowed_hosts TEXT NOT NULL DEFAULT '',

    updated_at TEXT NOT NULL DEFAULT (datetime('now'))
);
