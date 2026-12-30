<?php

namespace XcVm\Domain\Payment;

use XcVm\Infrastructure\Database\DatabaseAware;

/**
 * The card provider's settings on MAIN (XC_DM v085, table `payment_config`):
 * Viva's environment and the keys MAIN uses. MAIN checks payments with the
 * Smart Checkout client (OAuth: it reads a transaction) and refunds with the
 * merchant ID and API key, which never leave MAIN. The payment node keeps
 * its own Smart Checkout keys, to open the checkout.
 *
 * Secrets are never sent back to the page: it shows whether one is set.
 *
 * @package XC_DM_Domain_Payment
 * @license AGPL-3.0 https://www.gnu.org/licenses/agpl-3.0.html
 */
final class PaymentConfig {
	use DatabaseAware;

	/** name => [secret?, pattern] */
	public const FIELDS = [
		'viva_env' => [false, '/^(demo|live)$/'],
		'viva_client_id' => [false, '/^[A-Za-z0-9._@-]{8,200}$/'],
		'viva_client_secret' => [true, '/^\S{8,200}$/'],
		'viva_merchant_id' => [false, '/^[0-9a-fA-F-]{36}$/'],
		'viva_api_key' => [true, '/^\S{4,200}$/'],
		'viva_source_code' => [false, '/^[A-Za-z0-9]{1,16}$/'],
	];

	/** @var array<string, string>|null */
	private static ?array $rCache = null;

	/** Tests: forget what was read. */
	public static function reset(): void {
		self::$rCache = null;
	}

	/** @return array<string, string> */
	public static function all(): array {
		if (self::$rCache === null) {
			self::$rCache = [];
			try {
				self::db()->query('SELECT `name`, `value` FROM `payment_config`;');
				foreach (self::db()->get_rows() ?: [] as $rRow) {
					self::$rCache[(string) $rRow['name']] = (string) $rRow['value'];
				}
			} catch (\Throwable) {
				// No table yet: nothing set.
			}
		}
		return self::$rCache;
	}

	public static function get(string $rName): string {
		return self::all()[$rName] ?? ($rName === 'viva_env' ? 'demo' : '');
	}

	/**
	 * Save what the page posted. An empty secret keeps the stored one; an
	 * empty plain field clears it. Returns the first field that does not
	 * read, or null.
	 *
	 * @param array<string, mixed> $rData
	 */
	public static function save(array $rData, ?int $rNow = null): ?string {
		$rNow ??= time();
		$rWrite = [];
		foreach (self::FIELDS as $rName => [$rSecret, $rPattern]) {
			if (!array_key_exists($rName, $rData)) {
				continue;
			}
			$rValue = trim((string) $rData[$rName]);
			if ($rValue === '') {
				if (!$rSecret) {
					$rWrite[$rName] = '';
				}
				continue;
			}
			if (!preg_match($rPattern, $rValue)) {
				return $rName;
			}
			$rWrite[$rName] = $rValue;
		}
		foreach ($rWrite as $rName => $rValue) {
			self::db()->query('INSERT INTO `payment_config` (`name`, `value`, `updated_at`) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`), `updated_at` = VALUES(`updated_at`);', $rName, $rValue, $rNow);
		}
		self::$rCache = null;
		return null;
	}

	/** What the page shows: plain values, and for a secret only whether it is set. */
	public static function forPage(): array {
		$rOut = [];
		foreach (self::FIELDS as $rName => [$rSecret]) {
			$rValue = self::get($rName);
			$rOut[$rName] = $rSecret ? ($rValue !== '') : $rValue;
		}
		return $rOut;
	}
}
