-- XC_DM v084: which server is a payment node (PaymentNodes): it streams nothing
-- and only it may use the cluster API's pay_* ops.
ALTER TABLE `servers` ADD COLUMN IF NOT EXISTS `payment_node` tinyint(1) NOT NULL DEFAULT '0';
