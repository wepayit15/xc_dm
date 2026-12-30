-- XC_DM v086: how many months a renewal order buys (the line's plan).
ALTER TABLE `payment_orders` ADD COLUMN IF NOT EXISTS `months` tinyint(3) unsigned DEFAULT NULL;
