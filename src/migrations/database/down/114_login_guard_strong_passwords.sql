-- Reverse 114_login_guard_strong_passwords.sql.
ALTER TABLE `settings` DROP COLUMN IF EXISTS `strong_password_length`;
ALTER TABLE `settings` DROP COLUMN IF EXISTS `strong_passwords`;
ALTER TABLE `settings` DROP COLUMN IF EXISTS `login_guard_minutes`;
ALTER TABLE `settings` DROP COLUMN IF EXISTS `login_guard_attempts`;
ALTER TABLE `settings` DROP COLUMN IF EXISTS `login_guard`;
