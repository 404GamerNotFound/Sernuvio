-- Was passiert, wenn das Traffic-Limit des Monats erreicht ist: 'none' (nichts) oder 'suspend' (anhalten).
ALTER TABLE websites ADD COLUMN traffic_action TEXT NOT NULL DEFAULT 'none';
