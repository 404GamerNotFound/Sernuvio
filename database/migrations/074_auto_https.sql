-- HTTPS von selbst (Core\AutoCertificate). Neue Webseiten: an. Bestehende bleiben, wie sie sind: Wer eine Webseite
-- mit Absicht ohne HTTPS betreibt, soll nach einem Update nicht plötzlich eine Umleitung haben.
ALTER TABLE websites ADD COLUMN auto_ssl INTEGER NOT NULL DEFAULT 1;
ALTER TABLE websites ADD COLUMN auto_ssl_next INTEGER NOT NULL DEFAULT 0;
ALTER TABLE websites ADD COLUMN auto_ssl_tries INTEGER NOT NULL DEFAULT 0;
ALTER TABLE websites ADD COLUMN auto_ssl_note VARCHAR(255) NOT NULL DEFAULT '';
UPDATE websites SET auto_ssl = 0;
