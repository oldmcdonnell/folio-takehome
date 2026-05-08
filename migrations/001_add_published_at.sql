-- Feature 1: Scheduled publishing.
--
-- NULL means "publish immediately" (default for back-compat). A non-NULL value
-- in the future blocks recipient access until that moment. We store ISO 8601
-- UTC strings ("YYYY-MM-DD HH:MM:SS") to match SQLite's datetime() default.

ALTER TABLE documents ADD COLUMN published_at TEXT NULL;

CREATE INDEX IF NOT EXISTS idx_documents_published_at
    ON documents(published_at);
