-- Reverse 116_payments.sql.
DROP TABLE IF EXISTS `payment_orders`;
DROP TABLE IF EXISTS `payment_products`;
ALTER TABLE `settings` DROP COLUMN IF EXISTS `payments_provider`;
ALTER TABLE `settings` DROP COLUMN IF EXISTS `payments_currency`;
ALTER TABLE `settings` DROP COLUMN IF EXISTS `payments_enabled`;
