CREATE TABLE invoice (
    id CHAR(36) NOT NULL PRIMARY KEY,
    number VARCHAR(20) NOT NULL,
    client_id CHAR(36) NOT NULL,
    period CHAR(7) NOT NULL,
    status ENUM('approved','void') NOT NULL,
    vat_rate DECIMAL(5,4) NOT NULL,
    subtotal DECIMAL(12,2) NOT NULL,
    vat DECIMAL(12,2) NOT NULL,
    total DECIMAL(12,2) NOT NULL,
    created_by CHAR(36) NOT NULL,
    created_at DATETIME NOT NULL,
    voided_at DATETIME NULL,
    voided_reason VARCHAR(500) NULL,
    UNIQUE KEY invoice_number (number),
    CONSTRAINT fk_invoice_client FOREIGN KEY (client_id) REFERENCES client (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE invoice_line (
    id CHAR(36) NOT NULL PRIMARY KEY,
    invoice_id CHAR(36) NOT NULL,
    kind VARCHAR(20) NOT NULL,
    line_date DATE NOT NULL,
    description VARCHAR(500) NOT NULL,
    minutes INT NULL,
    qty DECIMAL(8,1) NULL,
    unit_price DECIMAL(12,2) NULL,
    amount DECIMAL(12,2) NOT NULL,
    original_amount DECIMAL(12,2) NOT NULL,
    override_reason VARCHAR(500) NULL,
    CONSTRAINT fk_line_invoice FOREIGN KEY (invoice_id) REFERENCES invoice (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
