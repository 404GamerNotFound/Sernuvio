-- Mail-Extras: Catch-All je Domain und Betreff der Abwesenheitsnotiz.
-- spam_filter, forward_to und vacation_text kamen schon mit 046.
ALTER TABLE mail_domains ADD COLUMN catch_all TEXT NOT NULL DEFAULT '';
ALTER TABLE mail_accounts ADD COLUMN vacation_subject TEXT NOT NULL DEFAULT '';
