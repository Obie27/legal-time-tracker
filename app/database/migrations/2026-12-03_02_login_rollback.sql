DROP TABLE session;
ALTER TABLE `user` DROP COLUMN username, DROP COLUMN password_hash, DROP COLUMN failed_logins, DROP COLUMN locked_until;
