-- ModSecurity je Webseite. off = aus, detect = nur protokollieren (keine Blockierung).
ALTER TABLE websites ADD COLUMN waf_mode TEXT NOT NULL DEFAULT 'off';
