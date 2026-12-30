<?php

namespace XcVm\Domain\Payment;

use XcVm\Infrastructure\Database\DatabaseAware;

/**
 * Which servers are payment nodes (XC_DM v084, `servers.payment_node`).
 *
 * A payment node is installed and enrolled as a load balancer is, and streams
 * nothing: a server becomes one only while no stream is on it, it is left
 * out of the stream forms' server lists (ServerRepository::getStreamingSimple),
 * and only it may use the cluster API's pay_* ops (PaymentApi).
 *
 * @package XC_DM_Domain_Payment
 * @license AGPL-3.0 https://www.gnu.org/licenses/agpl-3.0.html
 */
final class PaymentNodes {
	use DatabaseAware;

	/** @return list<array<string, mixed>> the payment nodes, with their cluster state */
	public static function all(): array {
		self::db()->query('SELECT `s`.`id`, `s`.`server_name`, `s`.`server_ip`, `s`.`status`, `s`.`last_check_ago`, `n`.`state` AS `cluster_state`, `n`.`mode` AS `cluster_mode` FROM `servers` `s` LEFT JOIN `cluster_nodes` `n` ON `n`.`server_id` = `s`.`id` WHERE `s`.`payment_node` = 1 ORDER BY `s`.`id` ASC;');
		return self::db()->get_rows() ?: [];
	}

	/** @return list<array<string, mixed>> load balancers that could become one: no stream on them */
	public static function candidates(): array {
		self::db()->query('SELECT `s`.`id`, `s`.`server_name`, `s`.`server_ip` FROM `servers` `s` WHERE `s`.`server_type` = 0 AND `s`.`is_main` = 0 AND `s`.`payment_node` = 0 AND NOT EXISTS (SELECT 1 FROM `streams_servers` `ss` WHERE `ss`.`server_id` = `s`.`id`) ORDER BY `s`.`id` ASC;');
		return self::db()->get_rows() ?: [];
	}

	/**
	 * Make a server a payment node, or a load balancer again. Returns the
	 * error key, or null when done.
	 */
	public static function set(int $rServerID, bool $rOn): ?string {
		self::db()->query('SELECT `id`, `server_type`, `is_main`, `payment_node` FROM `servers` WHERE `id` = ?;', $rServerID);
		$rRow = self::db()->get_row();
		if (!$rRow || (int) $rRow['server_type'] !== 0 || !empty($rRow['is_main'])) {
			return 'payments_error_node';
		}
		if ($rOn) {
			self::db()->query('SELECT COUNT(*) AS `n` FROM `streams_servers` WHERE `server_id` = ?;', $rServerID);
			if ((int) (self::db()->get_row()['n'] ?? 0) > 0) {
				return 'payments_error_node_streams';
			}
		}
		self::db()->query('UPDATE `servers` SET `payment_node` = ? WHERE `id` = ?;', $rOn ? 1 : 0, $rServerID);
		return null;
	}
}
