-- Single sign-on per firm (OpenID Connect with the firm's own Microsoft or Google account). The client secret is stored
-- encrypted in firm_secret. Users are matched by verified email within the firm, then remembered by the provider's subject id.
ALTER TABLE firm
    ADD COLUMN sso_provider ENUM('none','microsoft','google') NOT NULL DEFAULT 'none',
    ADD COLUMN sso_client_id VARCHAR(190) NULL,
    ADD COLUMN sso_tenant VARCHAR(100) NULL,
    ADD COLUMN sso_enforced TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN sso_verified_at DATETIME NULL;
ALTER TABLE `user`
    ADD COLUMN sso_subject VARCHAR(190) NULL,
    ADD UNIQUE KEY user_firm_sso (firm_id, sso_subject);
CREATE TABLE sso_state (
    state CHAR(48) NOT NULL PRIMARY KEY,
    firm_id CHAR(36) NOT NULL,
    nonce CHAR(32) NOT NULL,
    expires_at DATETIME NOT NULL,
    CONSTRAINT fk_ssostate_firm FOREIGN KEY (firm_id) REFERENCES firm (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
