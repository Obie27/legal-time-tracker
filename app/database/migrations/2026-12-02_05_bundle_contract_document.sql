CREATE TABLE bundle (
    id CHAR(36) NOT NULL PRIMARY KEY,
    client_id CHAR(36) NOT NULL,
    contracts_total INT NOT NULL,
    price DECIMAL(12,2) NOT NULL,
    purchased_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL,
    invoice_id CHAR(36) NULL,
    CONSTRAINT fk_bundle_client FOREIGN KEY (client_id) REFERENCES client (id),
    CONSTRAINT fk_bundle_invoice FOREIGN KEY (invoice_id) REFERENCES invoice (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE contract (
    id CHAR(36) NOT NULL PRIMARY KEY,
    matter_id CHAR(36) NOT NULL,
    title VARCHAR(190) NOT NULL,
    fee DECIMAL(12,2) NOT NULL,
    revision_rounds INT NOT NULL DEFAULT 0,
    hourly_notice_at DATETIME NULL,
    hourly_notice_by CHAR(36) NULL,
    bundle_id CHAR(36) NULL,
    invoice_id CHAR(36) NULL,
    created_at DATETIME NOT NULL,
    CONSTRAINT fk_contract_matter FOREIGN KEY (matter_id) REFERENCES matter (id),
    CONSTRAINT fk_contract_bundle FOREIGN KEY (bundle_id) REFERENCES bundle (id),
    CONSTRAINT fk_contract_invoice FOREIGN KEY (invoice_id) REFERENCES invoice (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE document (
    id CHAR(36) NOT NULL PRIMARY KEY,
    matter_id CHAR(36) NOT NULL,
    title VARCHAR(190) NOT NULL,
    stored_name VARCHAR(80) NOT NULL,
    size_bytes INT NOT NULL,
    uploaded_by CHAR(36) NOT NULL,
    uploaded_at DATETIME NOT NULL,
    CONSTRAINT fk_document_matter FOREIGN KEY (matter_id) REFERENCES matter (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
