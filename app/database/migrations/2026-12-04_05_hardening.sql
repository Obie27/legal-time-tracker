-- Rate limiting counters, and a hash chain on the audit log (each row stores the hash of the one before it).
CREATE TABLE rate_hit (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    bucket VARCHAR(160) NOT NULL,
    at INT NOT NULL,
    KEY rate_bucket_at (bucket, at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
ALTER TABLE audit_log ADD COLUMN prev_hash CHAR(64) NULL, ADD COLUMN row_hash CHAR(64) NULL;
