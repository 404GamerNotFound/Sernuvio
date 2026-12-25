-- Wartungsmodus je Webseite (Core\MaintenanceMode). enabled schaltet eine eigene
-- 503-Seite für alle Besucher scharf; ips sind Adressen oder Netze, die die Webseite
-- währenddessen trotzdem normal sehen (eigene Prüfung vor der Veröffentlichung).
-- Anders als website_robots (die vorhandene IP-/Bot-Sperre) ist das die Umkehrung:
-- dort sperrt eine Liste bestimmte Adressen aus, hier lässt eine Liste bestimmte
-- Adressen weiterhin herein, während alle anderen die Wartungsseite sehen.
CREATE TABLE IF NOT EXISTS website_maintenance (
    website_id INTEGER PRIMARY KEY REFERENCES websites(id) ON DELETE CASCADE,
    enabled INTEGER NOT NULL DEFAULT 0,
    ips TEXT NOT NULL DEFAULT '',
    updated_at TEXT NOT NULL
);
