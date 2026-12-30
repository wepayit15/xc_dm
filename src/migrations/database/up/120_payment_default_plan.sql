-- XC_DM v086: the card plan of a line without one of its own (10.00 a month).
ALTER TABLE `settings` ADD COLUMN IF NOT EXISTS `payments_default_cents` int(10) unsigned DEFAULT '1000';
ALTER TABLE `settings` ADD COLUMN IF NOT EXISTS `payments_default_period` varchar(5) DEFAULT 'month';
