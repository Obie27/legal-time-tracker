CREATE TABLE xero_connection (
    id TINYINT NOT NULL PRIMARY KEY,
    tenant_id VARCHAR(64) NULL,
    tenant_name VARCHAR(190) NULL,
    access_enc TEXT NULL,
    refresh_enc TEXT NULL,
    access_expires_at DATETIME NULL,
    refresh_expires_at DATETIME NULL,
    status ENUM('connected','needs_reconnect','disconnected') NOT NULL,
    last_error VARCHAR(500) NULL,
    CONSTRAINT xero_connection_single CHECK (id = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE xero_consent (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id CHAR(36) NOT NULL,
    version INT NOT NULL,
    at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE xero_ref (
    tenant_id VARCHAR(64) NOT NULL,
    kind VARCHAR(20) NOT NULL,
    code VARCHAR(60) NOT NULL,
    name VARCHAR(190) NOT NULL,
    rate DECIMAL(6,2) NULL,
    PRIMARY KEY (tenant_id, kind, code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE xero_setting (
    tenant_id VARCHAR(64) NOT NULL,
    name VARCHAR(40) NOT NULL,
    value VARCHAR(190) NOT NULL,
    PRIMARY KEY (tenant_id, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE xero_sync (
    entity ENUM('contact','invoice') NOT NULL,
    local_id CHAR(36) NOT NULL,
    tenant_id VARCHAR(64) NOT NULL,
    xero_id VARCHAR(64) NULL,
    xero_total DECIMAL(12,2) NULL,
    status ENUM('sent','flagged','error') NOT NULL,
    last_error VARCHAR(500) NULL,
    sent_at DATETIME NOT NULL,
    PRIMARY KEY (entity, local_id, tenant_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE xero_oauth_state (
    state CHAR(48) NOT NULL PRIMARY KEY,
    user_id CHAR(36) NOT NULL,
    expires_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
