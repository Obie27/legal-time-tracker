CREATE TABLE `user` (
    id CHAR(36) NOT NULL PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    role ENUM('fee_earner','billing_admin','partner') NOT NULL,
    hourly_rate DECIMAL(12,2) NOT NULL DEFAULT 1750.00
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE client (
    id CHAR(36) NOT NULL PRIMARY KEY,
    name VARCHAR(190) NOT NULL,
    email VARCHAR(190) NULL,
    vat_number VARCHAR(40) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE matter (
    id CHAR(36) NOT NULL PRIMARY KEY,
    client_id CHAR(36) NOT NULL,
    ref VARCHAR(40) NOT NULL,
    title VARCHAR(190) NOT NULL,
    UNIQUE KEY matter_ref (ref),
    CONSTRAINT fk_matter_client FOREIGN KEY (client_id) REFERENCES client (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
