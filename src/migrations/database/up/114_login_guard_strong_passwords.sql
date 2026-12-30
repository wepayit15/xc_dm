-- XC_DM v083: the line-login guard (LoginGuard) and the strong password rule
-- (PasswordPolicy). Both are off until switched on in Settings → Security.
ALTER TABLE `settings` ADD COLUMN IF NOT EXISTS `login_guard` tinyint(1) DEFAULT '0';
ALTER TABLE `settings` ADD COLUMN IF NOT EXISTS `login_guard_attempts` smallint(5) unsigned DEFAULT '5';
ALTER TABLE `settings` ADD COLUMN IF NOT EXISTS `login_guard_minutes` smallint(5) unsigned DEFAULT '60';
ALTER TABLE `settings` ADD COLUMN IF NOT EXISTS `strong_passwords` tinyint(1) DEFAULT '0';
ALTER TABLE `settings` ADD COLUMN IF NOT EXISTS `strong_password_length` tinyint(3) unsigned DEFAULT '10';
