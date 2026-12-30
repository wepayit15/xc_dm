-- Reverse 120_payment_default_plan.sql.
ALTER TABLE `settings` DROP COLUMN IF EXISTS `payments_default_period`;
ALTER TABLE `settings` DROP COLUMN IF EXISTS `payments_default_cents`;
