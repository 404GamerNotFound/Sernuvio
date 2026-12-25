-- Indizes für Tabellen, die mit der Zeit wachsen und regelmäßig ganz gelesen wurden:
-- der Traffic aller Webseiten je Tag, das Aufräumen der Fehlversuche und Stundenwerte
-- und die Suche nach hängenden Läufen, die der Planer jede Minute macht.
CREATE INDEX idx_website_traffic_date ON website_traffic (day);
CREATE INDEX idx_login_attempts_created ON login_attempts (created_at);
CREATE INDEX idx_cron_runs_status ON cron_runs (status, started_at);
CREATE INDEX idx_uptime_hours_hour ON website_uptime_hours (hour);
