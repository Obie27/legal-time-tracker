-- Per-firm branding, settings, seat limit, encrypted secrets, and the user fields the firm's partner manages.
ALTER TABLE firm
    ADD COLUMN display_name VARCHAR(190) NULL,
    ADD COLUMN logo_file VARCHAR(80) NULL,
    ADD COLUMN brand_color CHAR(7) NULL,
    ADD COLUMN letterhead VARCHAR(500) NULL,
    ADD COLUMN seat_limit INT NOT NULL DEFAULT 5,
    ADD COLUMN storage_limit_mb INT NOT NULL DEFAULT 2048,
    ADD COLUMN timezone VARCHAR(60) NOT NULL DEFAULT 'Africa/Johannesburg',
    ADD COLUMN currency_symbol VARCHAR(8) NOT NULL DEFAULT 'R',
    ADD COLUMN data_key_enc TEXT NULL;
UPDATE firm SET seat_limit = 10;
ALTER TABLE `user`
    ADD COLUMN email VARCHAR(190) NULL,
    ADD COLUMN disabled_at DATETIME NULL,
    ADD COLUMN must_change_password TINYINT(1) NOT NULL DEFAULT 0,
    ADD UNIQUE KEY user_firm_email (firm_id, email);
-- Drive, SSO and similar credentials, each encrypted with the firm's own data key (see core/Secrets.php).
CREATE TABLE firm_secret (
    firm_id CHAR(36) NOT NULL,
    name VARCHAR(60) NOT NULL,
    value_enc TEXT NOT NULL,
    updated_by CHAR(36) NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (firm_id, name),
    CONSTRAINT fk_secret_firm FOREIGN KEY (firm_id) REFERENCES firm (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
