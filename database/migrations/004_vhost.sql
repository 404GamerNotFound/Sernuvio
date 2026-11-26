-- Zusätzliche Hostnamen (z. B. www-Variante), durch Leerzeichen getrennt.
ALTER TABLE websites ADD COLUMN aliases TEXT NOT NULL DEFAULT '';

-- Soll Sernuvio die Webserver-Konfiguration dieser Webseite erzeugen?
-- Bestandsseiten bleiben auf 0, damit ein Upgrade keine fremde Konfiguration überschreibt.
ALTER TABLE websites ADD COLUMN vhost_managed INTEGER NOT NULL DEFAULT 0;
