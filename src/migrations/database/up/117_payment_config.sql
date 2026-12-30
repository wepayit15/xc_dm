-- XC_DM v085: the card provider's settings on MAIN (PaymentConfig): which
-- Viva environment, and the keys MAIN uses to check a payment and to refund
-- one. A table of its own, so no settings export, replica or API carries them.
CREATE TABLE IF NOT EXISTS `payment_config` (
  `name` varchar(40) NOT NULL,
  `value` text,
  `updated_at` int(11) NOT NULL DEFAULT '0',
  PRIMARY KEY (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
