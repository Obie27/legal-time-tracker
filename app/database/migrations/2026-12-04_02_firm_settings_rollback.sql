DROP TABLE firm_secret;
ALTER TABLE `user` DROP KEY user_firm_email, DROP COLUMN must_change_password, DROP COLUMN disabled_at, DROP COLUMN email;
ALTER TABLE firm DROP COLUMN data_key_enc, DROP COLUMN currency_symbol, DROP COLUMN timezone, DROP COLUMN storage_limit_mb,
    DROP COLUMN seat_limit, DROP COLUMN letterhead, DROP COLUMN brand_color, DROP COLUMN logo_file, DROP COLUMN display_name;
