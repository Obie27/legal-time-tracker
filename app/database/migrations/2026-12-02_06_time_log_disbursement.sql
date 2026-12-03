CREATE TABLE time_log (
    id CHAR(36) NOT NULL PRIMARY KEY,
    user_id CHAR(36) NOT NULL,
    matter_id CHAR(36) NOT NULL,
    document_id CHAR(36) NULL,
    contract_id CHAR(36) NULL,
    activity VARCHAR(60) NOT NULL,
    started_at DATETIME NOT NULL,
    ended_at DATETIME NULL,
    last_seen_at DATETIME NULL,
    duration_seconds INT NULL,
    words INT NULL,
    source ENUM('timer','manual') NOT NULL,
    note VARCHAR(500) NULL,
    voided_at DATETIME NULL,
    voided_reason VARCHAR(500) NULL,
    invoice_id CHAR(36) NULL,
    -- 1 while the timer is running, NULL otherwise: the unique key then allows one running timer per user (NULLs never clash).
    running TINYINT AS (IF(ended_at IS NULL AND voided_at IS NULL, 1, NULL)) PERSISTENT,
    UNIQUE KEY one_running_timer_per_user (user_id, running),
    KEY time_log_started (started_at),
    CONSTRAINT fk_log_user FOREIGN KEY (user_id) REFERENCES `user` (id),
    CONSTRAINT fk_log_matter FOREIGN KEY (matter_id) REFERENCES matter (id),
    CONSTRAINT fk_log_document FOREIGN KEY (document_id) REFERENCES document (id),
    CONSTRAINT fk_log_contract FOREIGN KEY (contract_id) REFERENCES contract (id),
    CONSTRAINT fk_log_activity FOREIGN KEY (activity) REFERENCES fee_activity (activity_key),
    CONSTRAINT fk_log_invoice FOREIGN KEY (invoice_id) REFERENCES invoice (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE disbursement (
    id CHAR(36) NOT NULL PRIMARY KEY,
    matter_id CHAR(36) NOT NULL,
    disb_date DATE NOT NULL,
    description VARCHAR(190) NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    client_approved_at DATETIME NULL,
    invoice_id CHAR(36) NULL,
    CONSTRAINT fk_disb_matter FOREIGN KEY (matter_id) REFERENCES matter (id),
    CONSTRAINT fk_disb_invoice FOREIGN KEY (invoice_id) REFERENCES invoice (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
