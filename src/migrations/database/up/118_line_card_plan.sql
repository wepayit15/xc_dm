-- XC_DM v086: a line's card plan (LinePlan): the amount it pays by card, in
-- cents, and whether that amount is per month or per year. NULL: the panel's
-- default plan (Payments page).
ALTER TABLE `lines` ADD COLUMN IF NOT EXISTS `card_amount_cents` int(10) unsigned DEFAULT NULL;
ALTER TABLE `lines` ADD COLUMN IF NOT EXISTS `card_period` varchar(5) DEFAULT NULL;
