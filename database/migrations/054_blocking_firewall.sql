-- IP- und Bot-Sperre je Webseite: drei Listen bekannter User-Agents zum Zuschalten
-- (Angriffswerkzeuge, SEO-Crawler, KI-Crawler) und eigene gesperrte Adressen/Netze,
-- eines je Zeile in normalisierter Form (AdminNetworks::normalize).
CREATE TABLE IF NOT EXISTS website_blocking (
    website_id INTEGER PRIMARY KEY REFERENCES websites(id) ON DELETE CASCADE,
    block_tools INTEGER NOT NULL DEFAULT 0,
    block_seo INTEGER NOT NULL DEFAULT 0,
    block_ai INTEGER NOT NULL DEFAULT 0,
    ips TEXT NOT NULL DEFAULT '',
    updated_at TEXT NOT NULL
);

-- Eigene Firewall-Regeln des Servers. Was hier steht, setzt sernuvio-firewall als
-- Gesamtzustand um; Regeln ohne die Marke von Sernuvio fasst der Helfer nicht an.
CREATE TABLE IF NOT EXISTS firewall_rules (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    action TEXT NOT NULL,
    source TEXT NOT NULL,
    ports TEXT NOT NULL DEFAULT '',
    proto TEXT NOT NULL DEFAULT 'tcp',
    service TEXT NOT NULL DEFAULT 'custom',
    note TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL
);
