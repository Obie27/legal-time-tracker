-- Multi-tenant foundation: one `firm` row per law firm, firm_id on every firm-owned table, and composite foreign keys
-- (firm_id, x_id) so the database itself refuses a link from one firm's row to another firm's row.
-- All existing rows are assigned to one firm ("Demo firm", slug demo). Back up before running.
CREATE TABLE firm (
    id CHAR(36) NOT NULL PRIMARY KEY,
    slug VARCHAR(40) NOT NULL,
    name VARCHAR(190) NOT NULL,
    status ENUM('active','suspended') NOT NULL DEFAULT 'active',
    created_at DATETIME NOT NULL,
    UNIQUE KEY firm_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT INTO firm (id, slug, name, created_at) VALUES (UUID(), 'demo', 'Demo firm', UTC_TIMESTAMP());

-- 1. firm_id on every firm-owned table, filled with the one firm, then made NOT NULL.
ALTER TABLE `user` ADD COLUMN firm_id CHAR(36) NULL;
ALTER TABLE client ADD COLUMN firm_id CHAR(36) NULL;
ALTER TABLE matter ADD COLUMN firm_id CHAR(36) NULL;
ALTER TABLE invoice ADD COLUMN firm_id CHAR(36) NULL;
ALTER TABLE invoice_line ADD COLUMN firm_id CHAR(36) NULL;
ALTER TABLE bundle ADD COLUMN firm_id CHAR(36) NULL;
ALTER TABLE contract ADD COLUMN firm_id CHAR(36) NULL;
ALTER TABLE document ADD COLUMN firm_id CHAR(36) NULL;
ALTER TABLE time_log ADD COLUMN firm_id CHAR(36) NULL;
ALTER TABLE disbursement ADD COLUMN firm_id CHAR(36) NULL;
ALTER TABLE fee_schedule ADD COLUMN firm_id CHAR(36) NULL;
ALTER TABLE fee_activity ADD COLUMN firm_id CHAR(36) NULL;
ALTER TABLE fee_tier ADD COLUMN firm_id CHAR(36) NULL;
ALTER TABLE precedent_source ADD COLUMN firm_id CHAR(36) NULL;
ALTER TABLE session ADD COLUMN firm_id CHAR(36) NULL;
ALTER TABLE audit_log ADD COLUMN firm_id CHAR(36) NULL;
ALTER TABLE xero_connection ADD COLUMN firm_id CHAR(36) NULL;
ALTER TABLE xero_consent ADD COLUMN firm_id CHAR(36) NULL;
ALTER TABLE xero_ref ADD COLUMN firm_id CHAR(36) NULL;
ALTER TABLE xero_setting ADD COLUMN firm_id CHAR(36) NULL;
ALTER TABLE xero_sync ADD COLUMN firm_id CHAR(36) NULL;
ALTER TABLE xero_oauth_state ADD COLUMN firm_id CHAR(36) NULL;

UPDATE `user` SET firm_id = (SELECT id FROM firm);
UPDATE client SET firm_id = (SELECT id FROM firm);
UPDATE matter SET firm_id = (SELECT id FROM firm);
UPDATE invoice SET firm_id = (SELECT id FROM firm);
UPDATE invoice_line SET firm_id = (SELECT id FROM firm);
UPDATE bundle SET firm_id = (SELECT id FROM firm);
UPDATE contract SET firm_id = (SELECT id FROM firm);
UPDATE document SET firm_id = (SELECT id FROM firm);
UPDATE time_log SET firm_id = (SELECT id FROM firm);
UPDATE disbursement SET firm_id = (SELECT id FROM firm);
UPDATE fee_schedule SET firm_id = (SELECT id FROM firm);
UPDATE fee_activity SET firm_id = (SELECT id FROM firm);
UPDATE fee_tier SET firm_id = (SELECT id FROM firm);
UPDATE precedent_source SET firm_id = (SELECT id FROM firm);
UPDATE session SET firm_id = (SELECT id FROM firm);
UPDATE audit_log SET firm_id = (SELECT id FROM firm);
UPDATE xero_connection SET firm_id = (SELECT id FROM firm);
UPDATE xero_consent SET firm_id = (SELECT id FROM firm);
UPDATE xero_ref SET firm_id = (SELECT id FROM firm);
UPDATE xero_setting SET firm_id = (SELECT id FROM firm);
UPDATE xero_sync SET firm_id = (SELECT id FROM firm);
UPDATE xero_oauth_state SET firm_id = (SELECT id FROM firm);

ALTER TABLE `user` MODIFY firm_id CHAR(36) NOT NULL;
ALTER TABLE client MODIFY firm_id CHAR(36) NOT NULL;
ALTER TABLE matter MODIFY firm_id CHAR(36) NOT NULL;
ALTER TABLE invoice MODIFY firm_id CHAR(36) NOT NULL;
ALTER TABLE invoice_line MODIFY firm_id CHAR(36) NOT NULL;
ALTER TABLE bundle MODIFY firm_id CHAR(36) NOT NULL;
ALTER TABLE contract MODIFY firm_id CHAR(36) NOT NULL;
ALTER TABLE document MODIFY firm_id CHAR(36) NOT NULL;
ALTER TABLE time_log MODIFY firm_id CHAR(36) NOT NULL;
ALTER TABLE disbursement MODIFY firm_id CHAR(36) NOT NULL;
ALTER TABLE fee_schedule MODIFY firm_id CHAR(36) NOT NULL;
ALTER TABLE fee_activity MODIFY firm_id CHAR(36) NOT NULL;
ALTER TABLE fee_tier MODIFY firm_id CHAR(36) NOT NULL;
ALTER TABLE precedent_source MODIFY firm_id CHAR(36) NOT NULL;
ALTER TABLE session MODIFY firm_id CHAR(36) NOT NULL;
ALTER TABLE audit_log MODIFY firm_id CHAR(36) NOT NULL;
ALTER TABLE xero_connection MODIFY firm_id CHAR(36) NOT NULL;
ALTER TABLE xero_consent MODIFY firm_id CHAR(36) NOT NULL;
ALTER TABLE xero_ref MODIFY firm_id CHAR(36) NOT NULL;
ALTER TABLE xero_setting MODIFY firm_id CHAR(36) NOT NULL;
ALTER TABLE xero_sync MODIFY firm_id CHAR(36) NOT NULL;
ALTER TABLE xero_oauth_state MODIFY firm_id CHAR(36) NOT NULL;

-- 2. Drop the single-firm foreign keys and keys.
ALTER TABLE time_log DROP FOREIGN KEY fk_log_user, DROP FOREIGN KEY fk_log_matter, DROP FOREIGN KEY fk_log_document,
    DROP FOREIGN KEY fk_log_contract, DROP FOREIGN KEY fk_log_activity, DROP FOREIGN KEY fk_log_invoice;
ALTER TABLE disbursement DROP FOREIGN KEY fk_disb_matter, DROP FOREIGN KEY fk_disb_invoice;
ALTER TABLE document DROP FOREIGN KEY fk_document_matter;
ALTER TABLE contract DROP FOREIGN KEY fk_contract_matter, DROP FOREIGN KEY fk_contract_bundle, DROP FOREIGN KEY fk_contract_invoice;
ALTER TABLE bundle DROP FOREIGN KEY fk_bundle_client, DROP FOREIGN KEY fk_bundle_invoice;
ALTER TABLE invoice_line DROP FOREIGN KEY fk_line_invoice;
ALTER TABLE invoice DROP FOREIGN KEY fk_invoice_client, DROP INDEX invoice_number;
ALTER TABLE matter DROP FOREIGN KEY fk_matter_client, DROP INDEX matter_ref;
ALTER TABLE session DROP FOREIGN KEY fk_session_user;
ALTER TABLE precedent_source DROP FOREIGN KEY fk_precedent_user;
ALTER TABLE `user` DROP INDEX username;

-- 3. Per-firm keys. Every parent gets UNIQUE (firm_id, id) for the composite foreign keys to point at.
ALTER TABLE `user` ADD UNIQUE KEY user_firm_id (firm_id, id), ADD UNIQUE KEY user_firm_username (firm_id, username),
    ADD CONSTRAINT fk_user_firm FOREIGN KEY (firm_id) REFERENCES firm (id);
ALTER TABLE client ADD UNIQUE KEY client_firm_id (firm_id, id), ADD CONSTRAINT fk_client_firm FOREIGN KEY (firm_id) REFERENCES firm (id);
ALTER TABLE matter ADD UNIQUE KEY matter_firm_id (firm_id, id), ADD UNIQUE KEY matter_firm_ref (firm_id, ref),
    ADD CONSTRAINT fk_matter_firm FOREIGN KEY (firm_id) REFERENCES firm (id),
    ADD CONSTRAINT fk_matter_client_f FOREIGN KEY (firm_id, client_id) REFERENCES client (firm_id, id);
ALTER TABLE invoice ADD UNIQUE KEY invoice_firm_id (firm_id, id), ADD UNIQUE KEY invoice_firm_number (firm_id, number),
    ADD CONSTRAINT fk_invoice_firm FOREIGN KEY (firm_id) REFERENCES firm (id),
    ADD CONSTRAINT fk_invoice_client_f FOREIGN KEY (firm_id, client_id) REFERENCES client (firm_id, id);
ALTER TABLE invoice_line ADD CONSTRAINT fk_line_firm FOREIGN KEY (firm_id) REFERENCES firm (id),
    ADD CONSTRAINT fk_line_invoice_f FOREIGN KEY (firm_id, invoice_id) REFERENCES invoice (firm_id, id);
ALTER TABLE bundle ADD UNIQUE KEY bundle_firm_id (firm_id, id), ADD CONSTRAINT fk_bundle_firm FOREIGN KEY (firm_id) REFERENCES firm (id),
    ADD CONSTRAINT fk_bundle_client_f FOREIGN KEY (firm_id, client_id) REFERENCES client (firm_id, id),
    ADD CONSTRAINT fk_bundle_invoice_f FOREIGN KEY (firm_id, invoice_id) REFERENCES invoice (firm_id, id);
ALTER TABLE contract ADD UNIQUE KEY contract_firm_id (firm_id, id), ADD CONSTRAINT fk_contract_firm FOREIGN KEY (firm_id) REFERENCES firm (id),
    ADD CONSTRAINT fk_contract_matter_f FOREIGN KEY (firm_id, matter_id) REFERENCES matter (firm_id, id),
    ADD CONSTRAINT fk_contract_bundle_f FOREIGN KEY (firm_id, bundle_id) REFERENCES bundle (firm_id, id),
    ADD CONSTRAINT fk_contract_invoice_f FOREIGN KEY (firm_id, invoice_id) REFERENCES invoice (firm_id, id);
ALTER TABLE document ADD UNIQUE KEY document_firm_id (firm_id, id), ADD CONSTRAINT fk_document_firm FOREIGN KEY (firm_id) REFERENCES firm (id),
    ADD CONSTRAINT fk_document_matter_f FOREIGN KEY (firm_id, matter_id) REFERENCES matter (firm_id, id);
ALTER TABLE fee_schedule DROP PRIMARY KEY, ADD PRIMARY KEY (firm_id, id), ADD CONSTRAINT fk_feesched_firm FOREIGN KEY (firm_id) REFERENCES firm (id);
ALTER TABLE fee_activity DROP PRIMARY KEY, ADD PRIMARY KEY (firm_id, activity_key), ADD CONSTRAINT fk_feeact_firm FOREIGN KEY (firm_id) REFERENCES firm (id);
ALTER TABLE fee_tier DROP PRIMARY KEY, ADD PRIMARY KEY (firm_id, contracts), ADD CONSTRAINT fk_feetier_firm FOREIGN KEY (firm_id) REFERENCES firm (id);
ALTER TABLE time_log ADD CONSTRAINT fk_log_firm FOREIGN KEY (firm_id) REFERENCES firm (id),
    ADD CONSTRAINT fk_log_user_f FOREIGN KEY (firm_id, user_id) REFERENCES `user` (firm_id, id),
    ADD CONSTRAINT fk_log_matter_f FOREIGN KEY (firm_id, matter_id) REFERENCES matter (firm_id, id),
    ADD CONSTRAINT fk_log_document_f FOREIGN KEY (firm_id, document_id) REFERENCES document (firm_id, id),
    ADD CONSTRAINT fk_log_contract_f FOREIGN KEY (firm_id, contract_id) REFERENCES contract (firm_id, id),
    ADD CONSTRAINT fk_log_activity_f FOREIGN KEY (firm_id, activity) REFERENCES fee_activity (firm_id, activity_key),
    ADD CONSTRAINT fk_log_invoice_f FOREIGN KEY (firm_id, invoice_id) REFERENCES invoice (firm_id, id);
ALTER TABLE disbursement ADD CONSTRAINT fk_disb_firm FOREIGN KEY (firm_id) REFERENCES firm (id),
    ADD CONSTRAINT fk_disb_matter_f FOREIGN KEY (firm_id, matter_id) REFERENCES matter (firm_id, id),
    ADD CONSTRAINT fk_disb_invoice_f FOREIGN KEY (firm_id, invoice_id) REFERENCES invoice (firm_id, id);
ALTER TABLE precedent_source DROP PRIMARY KEY, ADD PRIMARY KEY (firm_id, provider), ADD CONSTRAINT fk_precedent_firm FOREIGN KEY (firm_id) REFERENCES firm (id),
    ADD CONSTRAINT fk_precedent_user_f FOREIGN KEY (firm_id, set_by) REFERENCES `user` (firm_id, id);
ALTER TABLE session ADD KEY session_firm (firm_id), ADD CONSTRAINT fk_session_firm FOREIGN KEY (firm_id) REFERENCES firm (id),
    ADD CONSTRAINT fk_session_user_f FOREIGN KEY (firm_id, user_id) REFERENCES `user` (firm_id, id);
ALTER TABLE audit_log ADD KEY audit_firm_entity (firm_id, entity, entity_id), ADD CONSTRAINT fk_audit_firm FOREIGN KEY (firm_id) REFERENCES firm (id);
ALTER TABLE xero_connection DROP PRIMARY KEY, ADD PRIMARY KEY (firm_id, id), ADD CONSTRAINT fk_xconn_firm FOREIGN KEY (firm_id) REFERENCES firm (id);
ALTER TABLE xero_consent ADD CONSTRAINT fk_xconsent_firm FOREIGN KEY (firm_id) REFERENCES firm (id);
ALTER TABLE xero_ref DROP PRIMARY KEY, ADD PRIMARY KEY (firm_id, tenant_id, kind, code), ADD CONSTRAINT fk_xref_firm FOREIGN KEY (firm_id) REFERENCES firm (id);
ALTER TABLE xero_setting DROP PRIMARY KEY, ADD PRIMARY KEY (firm_id, tenant_id, name), ADD CONSTRAINT fk_xset_firm FOREIGN KEY (firm_id) REFERENCES firm (id);
ALTER TABLE xero_sync DROP PRIMARY KEY, ADD PRIMARY KEY (firm_id, entity, local_id, tenant_id), ADD CONSTRAINT fk_xsync_firm FOREIGN KEY (firm_id) REFERENCES firm (id);
ALTER TABLE xero_oauth_state ADD CONSTRAINT fk_xstate_firm FOREIGN KEY (firm_id) REFERENCES firm (id);
