-- The platform operator: one separate login that belongs to no firm. It can create and suspend firms and see usage, but
-- cannot read firm content unless a firm's partner grants time-limited support access (support_grant).
CREATE TABLE operator (
    id CHAR(36) NOT NULL PRIMARY KEY,
    username VARCHAR(60) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    totp_secret_enc TEXT NOT NULL,
    failed_logins INT NOT NULL DEFAULT 0,
    locked_until DATETIME NULL,
    created_at DATETIME NOT NULL,
    UNIQUE KEY operator_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE operator_session (
    token_hash CHAR(64) NOT NULL PRIMARY KEY,
    operator_id CHAR(36) NOT NULL,
    csrf CHAR(64) NOT NULL,
    created_at DATETIME NOT NULL,
    last_seen DATETIME NOT NULL,
    CONSTRAINT fk_opsession_operator FOREIGN KEY (operator_id) REFERENCES operator (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE support_grant (
    id CHAR(36) NOT NULL PRIMARY KEY,
    firm_id CHAR(36) NOT NULL,
    granted_by CHAR(36) NOT NULL,
    reason VARCHAR(500) NOT NULL,
    expires_at DATETIME NOT NULL,
    revoked_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    CONSTRAINT fk_grant_firm FOREIGN KEY (firm_id) REFERENCES firm (id),
    CONSTRAINT fk_grant_user FOREIGN KEY (firm_id, granted_by) REFERENCES `user` (firm_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
