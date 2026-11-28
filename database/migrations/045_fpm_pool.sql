-- Eigener PHP-FPM-Pool je Webseite (ohne Isolation). Bei isolierten Webseiten ohne Wirkung.
ALTER TABLE websites ADD COLUMN fpm_pool INTEGER NOT NULL DEFAULT 0;
