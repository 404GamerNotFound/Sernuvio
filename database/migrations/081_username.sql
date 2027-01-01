-- Anmeldung mit einem Benutzernamen statt der E-Mail-Adresse. Immer klein geschrieben, nie mit @. NULL: keiner vergeben.
ALTER TABLE users ADD COLUMN username VARCHAR(32) NULL;
CREATE UNIQUE INDEX idx_users_username ON users (username);
