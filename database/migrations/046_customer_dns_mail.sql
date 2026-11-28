-- Eigentum an DNS-Zonen und Mail-Domains (0 = vom Administrator angelegt), Spamfilter je Domain,
-- Weiterleitung ganzer Domains und Abwesenheitsnotiz je Postfach.
CREATE TABLE dns_zones (
    zone TEXT PRIMARY KEY,
    owner_id INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
ALTER TABLE mail_domains ADD COLUMN spam_filter INTEGER NOT NULL DEFAULT 1;
ALTER TABLE mail_domains ADD COLUMN forward_to TEXT NOT NULL DEFAULT '';
ALTER TABLE mail_accounts ADD COLUMN vacation_text TEXT NOT NULL DEFAULT '';
