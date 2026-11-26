-- Unterseite, deren Vorschaubild aufgenommen wird. Pfad auf der eigenen Domain, beginnt mit /.
ALTER TABLE websites ADD COLUMN screenshot_path TEXT NOT NULL DEFAULT '/';
