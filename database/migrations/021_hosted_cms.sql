ALTER TABLE websites ADD COLUMN hosted_cms TEXT DEFAULT NULL CHECK (hosted_cms IN ('wordpress'));
