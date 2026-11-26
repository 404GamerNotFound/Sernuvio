-- composer install nach jedem Veröffentlichen einer Git-Webseite. 0 = aus.
ALTER TABLE git_repositories ADD COLUMN composer_after_deploy INTEGER NOT NULL DEFAULT 0;
