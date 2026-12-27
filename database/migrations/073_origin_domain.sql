-- Domain, unter der die Webseite angelegt wurde, sobald sie anders heißt als heute. Aus ihr leiten sich weiterhin das
-- Systemkonto, seine Ordner und Dienste ab (Core\SiteIsolation::origin). NULL: nie geändert.
ALTER TABLE websites ADD COLUMN origin_domain VARCHAR(255) NULL;
