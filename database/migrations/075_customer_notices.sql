-- Warnungen an Kunden per E-Mail (Core\CustomerNotices): je Konto abschaltbar, in der zuletzt benutzten Sprache.
ALTER TABLE users ADD COLUMN notices INTEGER NOT NULL DEFAULT 1;
ALTER TABLE users ADD COLUMN locale VARCHAR(5) NOT NULL DEFAULT '';
