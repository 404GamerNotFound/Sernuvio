-- Der Client-Schlüssel bleibt von der Application-API getrennt und wird verschlüsselt gespeichert.
ALTER TABLE game_panel_settings ADD COLUMN client_api_key TEXT;
