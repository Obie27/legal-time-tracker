-- Back to a single firm. Refuses (the second INSERT hits a duplicate key) if more than one firm exists,
-- because per-firm invoice numbers, references and usernames could then clash. Export or delete the extra firms first.
CREATE TEMPORARY TABLE one_firm_only (x INT NOT NULL PRIMARY KEY);
INSERT INTO one_firm_only SELECT 1 FROM firm;
INSERT INTO one_firm_only SELECT 1 FROM firm WHERE (SELECT COUNT(*) FROM firm) > 1;
DROP TEMPORARY TABLE one_firm_only;

ALTER TABLE xero_oauth_state DROP FOREIGN KEY fk_xstate_firm, DROP COLUMN firm_id;
ALTER TABLE xero_sync DROP FOREIGN KEY fk_xsync_firm, DROP PRIMARY KEY, ADD PRIMARY KEY (entity, local_id, tenant_id), DROP COLUMN firm_id;
ALTER TABLE xero_setting DROP FOREIGN KEY fk_xset_firm, DROP PRIMARY KEY, ADD PRIMARY KEY (tenant_id, name), DROP COLUMN firm_id;
ALTER TABLE xero_ref DROP FOREIGN KEY fk_xref_firm, DROP PRIMARY KEY, ADD PRIMARY KEY (tenant_id, kind, code), DROP COLUMN firm_id;
ALTER TABLE xero_consent DROP FOREIGN KEY fk_xconsent_firm, DROP COLUMN firm_id;
ALTER TABLE xero_connection DROP FOREIGN KEY fk_xconn_firm, DROP PRIMARY KEY, ADD PRIMARY KEY (id), DROP COLUMN firm_id;
ALTER TABLE audit_log DROP FOREIGN KEY fk_audit_firm, DROP KEY audit_firm_entity, DROP COLUMN firm_id;
ALTER TABLE session DROP FOREIGN KEY fk_session_user_f, DROP FOREIGN KEY fk_session_firm, DROP KEY session_firm;
ALTER TABLE precedent_source DROP FOREIGN KEY fk_precedent_user_f, DROP FOREIGN KEY fk_precedent_firm, DROP PRIMARY KEY, ADD PRIMARY KEY (provider);
ALTER TABLE disbursement DROP FOREIGN KEY fk_disb_invoice_f, DROP FOREIGN KEY fk_disb_matter_f, DROP FOREIGN KEY fk_disb_firm;
ALTER TABLE time_log DROP FOREIGN KEY fk_log_invoice_f, DROP FOREIGN KEY fk_log_activity_f, DROP FOREIGN KEY fk_log_contract_f, DROP FOREIGN KEY fk_log_document_f,
    DROP FOREIGN KEY fk_log_matter_f, DROP FOREIGN KEY fk_log_user_f, DROP FOREIGN KEY fk_log_firm;
ALTER TABLE fee_tier DROP FOREIGN KEY fk_feetier_firm, DROP PRIMARY KEY, ADD PRIMARY KEY (contracts);
ALTER TABLE fee_activity DROP FOREIGN KEY fk_feeact_firm, DROP PRIMARY KEY, ADD PRIMARY KEY (activity_key);
ALTER TABLE fee_schedule DROP FOREIGN KEY fk_feesched_firm, DROP PRIMARY KEY, ADD PRIMARY KEY (id);
ALTER TABLE document DROP FOREIGN KEY fk_document_matter_f, DROP FOREIGN KEY fk_document_firm, DROP KEY document_firm_id;
ALTER TABLE contract DROP FOREIGN KEY fk_contract_invoice_f, DROP FOREIGN KEY fk_contract_bundle_f, DROP FOREIGN KEY fk_contract_matter_f, DROP FOREIGN KEY fk_contract_firm, DROP KEY contract_firm_id;
ALTER TABLE bundle DROP FOREIGN KEY fk_bundle_invoice_f, DROP FOREIGN KEY fk_bundle_client_f, DROP FOREIGN KEY fk_bundle_firm, DROP KEY bundle_firm_id;
ALTER TABLE invoice_line DROP FOREIGN KEY fk_line_invoice_f, DROP FOREIGN KEY fk_line_firm;
ALTER TABLE invoice DROP FOREIGN KEY fk_invoice_client_f, DROP FOREIGN KEY fk_invoice_firm, DROP KEY invoice_firm_number, DROP KEY invoice_firm_id;
ALTER TABLE matter DROP FOREIGN KEY fk_matter_client_f, DROP FOREIGN KEY fk_matter_firm, DROP KEY matter_firm_ref, DROP KEY matter_firm_id;
ALTER TABLE client DROP FOREIGN KEY fk_client_firm, DROP KEY client_firm_id;
ALTER TABLE `user` DROP FOREIGN KEY fk_user_firm, DROP KEY user_firm_username, DROP KEY user_firm_id;

ALTER TABLE `user` ADD UNIQUE KEY username (username);
ALTER TABLE matter ADD UNIQUE KEY matter_ref (ref), ADD CONSTRAINT fk_matter_client FOREIGN KEY (client_id) REFERENCES client (id);
ALTER TABLE invoice ADD UNIQUE KEY invoice_number (number), ADD CONSTRAINT fk_invoice_client FOREIGN KEY (client_id) REFERENCES client (id);
ALTER TABLE invoice_line ADD CONSTRAINT fk_line_invoice FOREIGN KEY (invoice_id) REFERENCES invoice (id);
ALTER TABLE bundle ADD CONSTRAINT fk_bundle_client FOREIGN KEY (client_id) REFERENCES client (id), ADD CONSTRAINT fk_bundle_invoice FOREIGN KEY (invoice_id) REFERENCES invoice (id);
ALTER TABLE contract ADD CONSTRAINT fk_contract_matter FOREIGN KEY (matter_id) REFERENCES matter (id),
    ADD CONSTRAINT fk_contract_bundle FOREIGN KEY (bundle_id) REFERENCES bundle (id), ADD CONSTRAINT fk_contract_invoice FOREIGN KEY (invoice_id) REFERENCES invoice (id);
ALTER TABLE document ADD CONSTRAINT fk_document_matter FOREIGN KEY (matter_id) REFERENCES matter (id);
ALTER TABLE disbursement ADD CONSTRAINT fk_disb_matter FOREIGN KEY (matter_id) REFERENCES matter (id), ADD CONSTRAINT fk_disb_invoice FOREIGN KEY (invoice_id) REFERENCES invoice (id);
ALTER TABLE time_log ADD CONSTRAINT fk_log_user FOREIGN KEY (user_id) REFERENCES `user` (id), ADD CONSTRAINT fk_log_matter FOREIGN KEY (matter_id) REFERENCES matter (id),
    ADD CONSTRAINT fk_log_document FOREIGN KEY (document_id) REFERENCES document (id), ADD CONSTRAINT fk_log_contract FOREIGN KEY (contract_id) REFERENCES contract (id),
    ADD CONSTRAINT fk_log_activity FOREIGN KEY (activity) REFERENCES fee_activity (activity_key), ADD CONSTRAINT fk_log_invoice FOREIGN KEY (invoice_id) REFERENCES invoice (id);
ALTER TABLE session ADD CONSTRAINT fk_session_user FOREIGN KEY (user_id) REFERENCES `user` (id);
ALTER TABLE precedent_source ADD CONSTRAINT fk_precedent_user FOREIGN KEY (set_by) REFERENCES `user` (id);

ALTER TABLE session DROP COLUMN firm_id;
ALTER TABLE precedent_source DROP COLUMN firm_id;
ALTER TABLE disbursement DROP COLUMN firm_id;
ALTER TABLE time_log DROP COLUMN firm_id;
ALTER TABLE fee_tier DROP COLUMN firm_id;
ALTER TABLE fee_activity DROP COLUMN firm_id;
ALTER TABLE fee_schedule DROP COLUMN firm_id;
ALTER TABLE document DROP COLUMN firm_id;
ALTER TABLE contract DROP COLUMN firm_id;
ALTER TABLE bundle DROP COLUMN firm_id;
ALTER TABLE invoice_line DROP COLUMN firm_id;
ALTER TABLE invoice DROP COLUMN firm_id;
ALTER TABLE matter DROP COLUMN firm_id;
ALTER TABLE client DROP COLUMN firm_id;
ALTER TABLE `user` DROP COLUMN firm_id;
DROP TABLE firm;
