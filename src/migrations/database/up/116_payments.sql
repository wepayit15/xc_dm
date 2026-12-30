-- XC_DM v084: card payments through a payment node (Domain/Payment). The
-- payment node is a server enrolled like a load balancer (`payment_node` 1)
-- that streams nothing; it reaches MAIN only through the cluster API's pay_*
-- ops. Off until switched on in Payments.
ALTER TABLE `settings` ADD COLUMN IF NOT EXISTS `payments_enabled` tinyint(1) DEFAULT '0';
ALTER TABLE `settings` ADD COLUMN IF NOT EXISTS `payments_currency` char(3) DEFAULT 'EUR';
ALTER TABLE `settings` ADD COLUMN IF NOT EXISTS `payments_provider` varchar(16) DEFAULT 'viva';

CREATE TABLE IF NOT EXISTS `payment_products` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `kind` varchar(8) NOT NULL DEFAULT 'renew',
  `name` varchar(100) NOT NULL DEFAULT '',
  `package_id` int(11) DEFAULT NULL,
  `credits` int(11) DEFAULT NULL,
  `price_cents` int(10) unsigned NOT NULL DEFAULT '0',
  `enabled` tinyint(1) NOT NULL DEFAULT '1',
  `sort` int(11) NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `kind` (`kind`),
  KEY `package_id` (`package_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `payment_orders` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `order_ref` varchar(32) NOT NULL,
  `server_id` int(11) NOT NULL DEFAULT '0',
  `kind` varchar(8) NOT NULL,
  `product_id` int(11) NOT NULL,
  `line_id` int(11) DEFAULT NULL,
  `reseller_id` int(11) DEFAULT NULL,
  `amount_cents` int(10) unsigned NOT NULL,
  `currency` char(3) NOT NULL,
  `status` varchar(12) NOT NULL DEFAULT 'new',
  `provider` varchar(16) NOT NULL DEFAULT '',
  `provider_ref` varchar(64) DEFAULT NULL,
  `provider_tx` varchar(64) DEFAULT NULL,
  `customer_ip` varchar(45) DEFAULT NULL,
  `detail` varchar(255) DEFAULT NULL,
  `exp_before` int(11) DEFAULT NULL,
  `exp_after` int(11) DEFAULT NULL,
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  `applied_at` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `order_ref` (`order_ref`),
  UNIQUE KEY `provider_tx` (`provider_tx`),
  KEY `status` (`status`),
  KEY `line_id` (`line_id`),
  KEY `reseller_id` (`reseller_id`),
  KEY `created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
