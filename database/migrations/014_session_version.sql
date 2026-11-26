-- Sitzungen beim Passwortwechsel entwerten.
--
-- Bisher lief eine bereits offene Sitzung weiter, auch nachdem das Passwort
-- geändert wurde. Für den Fall, für den ein Administrator das Passwort
-- zurücksetzt — ein übernommenes Konto —, war das genau der falsche Weg:
-- der Griff, mit dem man den Zugriff beendet, beendete ihn nicht.
--
-- Die Zählung steht beim Konto. Jede Sitzung merkt sich den Stand, mit dem
-- sie angemeldet wurde; stimmt er nicht mehr, ist sie hinfällig. Bestehende
-- Sitzungen kennen den Stand noch nicht und werden dadurch einmalig
-- abgemeldet — eine Anmeldung, dafür kein Konto, das offen bleibt.

ALTER TABLE users ADD COLUMN session_version INTEGER NOT NULL DEFAULT 1;
