-- Reverse 118_line_card_plan.sql.
ALTER TABLE `lines` DROP COLUMN IF EXISTS `card_period`;
ALTER TABLE `lines` DROP COLUMN IF EXISTS `card_amount_cents`;
