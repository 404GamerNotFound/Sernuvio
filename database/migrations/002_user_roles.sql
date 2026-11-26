-- Rollen: 'admin' verwaltet alles, 'user' sieht nur zugewiesene Zugänge.
-- Keine CHECK-Bedingung, damit die Migration auch auf MySQL läuft; geprüft wird in PHP (Role).
ALTER TABLE users ADD COLUMN role TEXT NOT NULL DEFAULT 'user';

-- Vor der Einführung von Rollen durfte jedes Konto alles. Bestehende Konten werden
-- deshalb zu Administratoren, sonst sperrt das Upgrade die vorhandenen Benutzer aus.
-- Neue Konten bekommen weiterhin die Vorgabe 'user'.
UPDATE users SET role = 'admin';
