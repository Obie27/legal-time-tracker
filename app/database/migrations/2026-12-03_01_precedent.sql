-- One precedent-bank root folder per provider (microsoft, google). Browsing and opening are confined to it.
CREATE TABLE precedent_source (
    provider VARCHAR(20) NOT NULL PRIMARY KEY,
    drive_id VARCHAR(190) NULL,
    root_id VARCHAR(190) NOT NULL,
    root_name VARCHAR(190) NOT NULL,
    root_path VARCHAR(500) NULL,
    set_by CHAR(36) NOT NULL,
    set_at DATETIME NOT NULL,
    CONSTRAINT fk_precedent_user FOREIGN KEY (set_by) REFERENCES `user` (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- A time log can point at the precedent worked from (a reference only: no file contents are stored).
ALTER TABLE time_log
    ADD COLUMN precedent_provider VARCHAR(20) NULL,
    ADD COLUMN precedent_item_id VARCHAR(190) NULL,
    ADD COLUMN precedent_title VARCHAR(190) NULL;
