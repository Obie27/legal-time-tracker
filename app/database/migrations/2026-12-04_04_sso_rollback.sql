DROP TABLE sso_state;
ALTER TABLE `user` DROP KEY user_firm_sso, DROP COLUMN sso_subject;
ALTER TABLE firm DROP COLUMN sso_verified_at, DROP COLUMN sso_enforced, DROP COLUMN sso_tenant, DROP COLUMN sso_client_id, DROP COLUMN sso_provider;
