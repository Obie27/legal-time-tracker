CREATE TABLE fee_schedule (
    id TINYINT NOT NULL PRIMARY KEY,
    default_hourly DECIMAL(12,2) NOT NULL,
    per_page DECIMAL(12,2) NOT NULL,
    words_per_page INT NOT NULL,
    short_limit_minutes INT NOT NULL,
    flat_fee DECIMAL(12,2) NOT NULL,
    max_revision_rounds INT NOT NULL,
    vat_rate DECIMAL(5,4) NOT NULL,
    rounding ENUM('up','nearest','down') NOT NULL,
    CONSTRAINT one_schedule CHECK (id = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE fee_activity (
    activity_key VARCHAR(60) NOT NULL PRIMARY KEY,
    label VARCHAR(60) NOT NULL,
    basis ENUM('hourly','short_drafting','flat','non_billable') NOT NULL,
    active TINYINT(1) NOT NULL DEFAULT 1,
    sort INT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE fee_tier (
    contracts INT NOT NULL PRIMARY KEY,
    name VARCHAR(60) NOT NULL,
    discount VARCHAR(20) NOT NULL,
    rate DECIMAL(12,2) NOT NULL,
    months INT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
