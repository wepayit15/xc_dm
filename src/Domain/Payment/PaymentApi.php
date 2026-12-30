<?php

namespace XcVm\Domain\Payment;

use XcVm\Infrastructure\Database\DatabaseAware;

/**
 * What MAIN answers a payment node (XC_DM v084): the cluster API's pay_* ops
 * (ClusterApi), for a node whose server row says `payment_node` 1. Every
 * request has already proved its node (session MAC, epoch, node state);
 * this class decides what the node may learn and do.
 *
 *  - pay_catalogue: the products for sale and the currency.
 *  - pay_login: a line (username, password) or a reseller account checks
 *    in; the answer is what the shop shows (expiry, the line's card plan
 *    and the months it may pay, or the credit packs), never a password or
 *    another line.
 *  - pay_order: open an order (Payments::open): its amount, currency and
 *    description, for the checkout the node opens with its own keys.
 *  - pay_checkout: the provider's order code for that checkout
 *    (Payments::checkoutOpened); a payment is accepted for it only.
 *  - pay_confirm: a payment reported for an order (Payments::confirm).
 *  - pay_status: the state of an order the node opened.
 *
 * Wrong logins are limited: per customer address (FAILS_PER_IP in
 * FAIL_WINDOW) and per node (FAILS_PER_NODE a minute), so a payment node,
 * even a stolen one, cannot be used to test passwords at speed.
 *
 * @package XC_DM_Domain_Payment
 * @license AGPL-3.0 https://www.gnu.org/licenses/agpl-3.0.html
 */
final class PaymentApi {
	use DatabaseAware;

	public const OPS = ['pay_catalogue', 'pay_login', 'pay_order', 'pay_checkout', 'pay_confirm', 'pay_status'];

	public const FAILS_PER_IP = 10;
	public const FAIL_WINDOW = 900;
	public const FAILS_PER_NODE = 60;

	private static ?string $rDir = null;

	/** Tests: another directory for the counts; null restores TMP_PATH. */
	public static function useDir(?string $rDir): void {
		self::$rDir = $rDir;
	}

	private static function dir(): string {
		$rDir = self::$rDir ?? ((defined('TMP_PATH') ? TMP_PATH : sys_get_temp_dir() . '/') . 'payment_fails/');
		if (!is_dir($rDir)) {
			@mkdir($rDir, 0700, true);
		}
		return $rDir;
	}

	/** Is this server a payment node? */
	public static function isPaymentNode(int $rServerID): bool {
		try {
			self::db()->query('SELECT `payment_node` FROM `servers` WHERE `id` = ?;', $rServerID);
			return !empty(self::db()->get_row()['payment_node']);
		} catch (\Throwable) {
			return false;
		}
	}

	/**
	 * Answer one op. The result is the reply's payload (ClusterApi signs and
	 * seals it); `error` names a refusal the node shows as it sees fit.
	 *
	 * @param array<string, mixed> $rP The request's payload.
	 * @return array<string, mixed>
	 */
	public static function handle(string $rOp, int $rServerID, array $rP, ?int $rNow = null): array {
		$rNow ??= time();
		if (!in_array($rOp, self::OPS, true)) {
			return ['ok' => false, 'error' => 'UNKNOWN_OP'];
		}
		if (!self::isPaymentNode($rServerID)) {
			return ['ok' => false, 'error' => 'NOT_PAYMENT_NODE'];
		}
		if (!Payments::settings()['enabled']) {
			return ['ok' => false, 'error' => 'DISABLED'];
		}
		return match ($rOp) {
			'pay_catalogue' => ['ok' => true] + Payments::catalogue(),
			'pay_login' => self::login($rServerID, $rP, $rNow),
			'pay_order' => self::order($rServerID, $rP, $rNow),
			'pay_checkout' => self::checkout($rServerID, $rP, $rNow),
			'pay_confirm' => self::confirm($rServerID, $rP, $rNow),
			'pay_status' => is_string($rP['order_ref'] ?? null) ? Payments::status($rServerID, $rP['order_ref']) : ['ok' => false, 'error' => 'BAD_REQUEST'],
		};
	}

	private static function str(array $rP, string $rKey, int $rMax): ?string {
		$rValue = $rP[$rKey] ?? null;
		return (is_string($rValue) && strlen($rValue) <= $rMax) ? $rValue : null;
	}

	private static function login(int $rServerID, array $rP, int $rNow): array {
		$rWho = self::str($rP, 'who', 16);
		$rUser = self::str($rP, 'username', 255);
		$rPass = self::str($rP, 'password', 255);
		$rIP = self::str($rP, 'ip', 45);
		if (!in_array($rWho, ['line', 'reseller'], true) || $rUser === null || $rPass === null || $rIP === null || !filter_var($rIP, FILTER_VALIDATE_IP)) {
			return ['ok' => false, 'error' => 'BAD_REQUEST'];
		}
		if (self::fails('ip_' . hash('sha256', $rIP), self::FAIL_WINDOW, false, $rNow) >= self::FAILS_PER_IP || self::fails('node_' . $rServerID, 60, false, $rNow) >= self::FAILS_PER_NODE) {
			return ['ok' => false, 'error' => 'LIMIT'];
		}
		if ($rWho === 'line') {
			$rLine = Payments::lineByLogin(trim($rUser), $rPass);
			if ($rLine !== null) {
				return ['ok' => true, 'who' => 'line', 'line' => Payments::lineView($rLine)];
			}
		} else {
			$rReseller = Payments::resellerByLogin(trim($rUser), $rPass);
			if ($rReseller !== null) {
				$rPacks = array_values(array_filter(Payments::catalogue()['products'], static fn(array $rProduct): bool => $rProduct['kind'] === 'credits'));
				return ['ok' => true, 'who' => 'reseller', 'reseller' => ['id' => (int) $rReseller['id'], 'username' => (string) $rReseller['username'], 'credits' => (float) $rReseller['credits']], 'packs' => $rPacks];
			}
		}
		self::fails('ip_' . hash('sha256', $rIP), self::FAIL_WINDOW, true, $rNow);
		self::fails('node_' . $rServerID, 60, true, $rNow);
		return ['ok' => false, 'error' => 'AUTH_FAILED'];
	}

	private static function order(int $rServerID, array $rP, int $rNow): array {
		$rKind = self::str($rP, 'kind', 16);
		// A renewal names the months the customer picked; a credit pack its product.
		$rChoice = $rKind === 'renew' ? ($rP['months'] ?? null) : ($rP['product_id'] ?? null);
		$rTarget = $rP['target_id'] ?? null;
		$rIP = self::str($rP, 'ip', 45);
		if (!in_array($rKind, Payments::KINDS, true) || !is_int($rChoice) || !is_int($rTarget) || $rIP === null) {
			return ['ok' => false, 'error' => 'BAD_REQUEST'];
		}
		$rOut = Payments::open($rServerID, $rKind, $rChoice, $rTarget, $rIP, $rNow);
		return $rOut['ok'] ? $rOut : ['ok' => false, 'error' => $rOut['reason'] ?? 'REFUSED'];
	}

	private static function checkout(int $rServerID, array $rP, int $rNow): array {
		$rRef = self::str($rP, 'order_ref', 32);
		$rCode = $rP['provider_ref'] ?? null;
		$rCode = is_int($rCode) ? (string) $rCode : $rCode;
		if ($rRef === null || !is_string($rCode) || strlen($rCode) > 20) {
			return ['ok' => false, 'error' => 'BAD_REQUEST'];
		}
		$rOut = Payments::checkoutOpened($rServerID, $rRef, $rCode, $rNow);
		return $rOut['ok'] ? $rOut : ['ok' => false, 'error' => $rOut['reason'] ?? 'REFUSED'];
	}

	private static function confirm(int $rServerID, array $rP, int $rNow): array {
		$rRef = self::str($rP, 'order_ref', 32);
		$rTx = self::str($rP, 'transaction', 64);
		if ($rRef === null || $rTx === null) {
			return ['ok' => false, 'error' => 'BAD_REQUEST'];
		}
		$rOut = Payments::confirm($rServerID, $rRef, $rTx, $rNow);
		if (!$rOut['ok'] && isset($rOut['reason'])) {
			$rOut['error'] = $rOut['reason'];
			unset($rOut['reason']);
		}
		return $rOut;
	}

	/**
	 * Failed logins counted under a key in a window (a file of times, under
	 * a lock); one more first when $rAdd.
	 */
	private static function fails(string $rKey, int $rWindow, bool $rAdd, int $rNow): int {
		$rFP = @fopen(self::dir() . $rKey, 'c+');
		if ($rFP === false) {
			return 0;
		}
		try {
			flock($rFP, LOCK_EX);
			$rTimes = array_filter(array_map('intval', preg_split('/\s+/', trim((string) stream_get_contents($rFP))) ?: []), static fn(int $rTime): bool => $rTime > $rNow - $rWindow);
			if ($rAdd) {
				$rTimes[] = $rNow;
				$rTimes = array_slice($rTimes, -500);
				ftruncate($rFP, 0);
				rewind($rFP);
				fwrite($rFP, implode(' ', $rTimes));
			}
			return count($rTimes);
		} finally {
			fclose($rFP);
		}
	}
}
