<?php

namespace XcVm\Domain\Payment;

use XcVm\Core\Auth\Authenticator;
use XcVm\Core\Config\SettingsManager;
use XcVm\Domain\Line\LineService;
use XcVm\Infrastructure\Database\DatabaseAware;

/**
 * Card payments (XC_DM v084): what is for sale, the orders, and what a paid
 * order does. MAIN decides everything here; the payment node (PaymentApi)
 * only asks.
 *
 * - A product is a line renewal by a package (`renew`: the package's
 *   official duration, at the product's price) or a pack of reseller
 *   credits (`credits`). Prices are in cents, in `payments_currency`.
 * - A line renews only with the product of its own package: the customer
 *   buys more of what they have; the package, bouquets and connections stay
 *   as the line has them.
 * - An order's amount is the product's price when it is opened, never a
 *   number the payment node sends. The node opens the provider's checkout
 *   for that amount with its own keys and reports the provider's order
 *   code (checkoutOpened()); a payment is accepted for that code only.
 * - A paid order is applied once: the provider confirms the payment to
 *   MAIN (PaymentProvider::verify, with MAIN's own keys) for this order's
 *   code and reference, its amount and currency;
 *   then one guarded update moves the order from `paid` to `applying`, so
 *   a payment reported twice or at once from two places extends the line
 *   once. A provider transaction pays one order only (unique `provider_tx`).
 *
 * Order states: new → pending (checkout open) → paid → applied → refunded;
 * failed (the provider refused or the target is gone, with a reason in
 * `detail`).
 *
 * @package XC_DM_Domain_Payment
 * @license AGPL-3.0 https://www.gnu.org/licenses/agpl-3.0.html
 */
final class Payments {
	use DatabaseAware;

	public const KINDS = ['renew', 'credits'];

	/** A pending order can still be confirmed this long after it was opened. */
	public const ORDER_TTL = 7 * 86400;

	/** The most a product may cost (100,000.00). */
	public const MAX_PRICE_CENTS = 10000000;

	public const CURRENCIES = ['EUR', 'GBP', 'USD', 'CHF', 'PLN', 'RON', 'CZK', 'HUF', 'SEK', 'DKK', 'NOK', 'BGN'];

	private static ?PaymentProvider $rProvider = null;

	/** Tests and step 2's provider: the provider in use; null restores the default. */
	public static function useProvider(?PaymentProvider $rProvider): void {
		self::$rProvider = $rProvider;
	}

	public static function provider(): PaymentProvider {
		if (self::$rProvider !== null) {
			return self::$rProvider;
		}
		return (string) (SettingsManager::get('payments_provider') ?: 'viva') === 'viva' ? new VivaProvider() : new NoProvider();
	}

	/** @return array{enabled: bool, currency: string} */
	public static function settings(?array $rSettings = null): array {
		$rSettings ??= SettingsManager::getAll();
		$rCurrency = strtoupper((string) ($rSettings['payments_currency'] ?? 'EUR'));
		return [
			'enabled' => !empty($rSettings['payments_enabled']),
			'currency' => in_array($rCurrency, self::CURRENCIES, true) ? $rCurrency : 'EUR',
		];
	}

	/** The Payments page's switch and currency. False when the currency is not one MAIN offers. */
	public static function saveSettings(bool $rEnabled, string $rCurrency): bool {
		$rCurrency = strtoupper(trim($rCurrency));
		if (!in_array($rCurrency, self::CURRENCIES, true)) {
			return false;
		}
		self::db()->query('UPDATE `settings` SET `payments_enabled` = ?, `payments_currency` = ?;', $rEnabled ? 1 : 0, $rCurrency);
		SettingsManager::clearCache();
		return true;
	}

	/** "12.50" for 1250. */
	public static function money(int $rCents): string {
		return number_format($rCents / 100, 2, '.', '');
	}

	/**
	 * Cents from what an admin typed ("12.5", "12,50", "12"), or null.
	 */
	public static function cents(mixed $rValue): ?int {
		$rValue = str_replace(',', '.', trim((string) $rValue));
		if (!preg_match('/^\d{1,6}(\.\d{1,2})?$/', $rValue)) {
			return null;
		}
		$rCents = (int) round(((float) $rValue) * 100);
		return ($rCents > 0 && $rCents <= self::MAX_PRICE_CENTS) ? $rCents : null;
	}

	// ── Products ─────────────────────────────────────────────────────────

	/**
	 * Products with their package's name and duration.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function products(bool $rEnabledOnly = false): array {
		self::db()->query('SELECT `p`.*, `k`.`package_name`, `k`.`official_duration`, `k`.`official_duration_in`, `k`.`is_official` FROM `payment_products` `p` LEFT JOIN `users_packages` `k` ON `k`.`id` = `p`.`package_id`' . ($rEnabledOnly ? ' WHERE `p`.`enabled` = 1' : '') . ' ORDER BY (`p`.`kind` = \'renew\') DESC, `p`.`sort` ASC, `p`.`id` ASC;');
		$rOut = [];
		foreach (self::db()->get_rows() ?: [] as $rRow) {
			$rRow['id'] = (int) $rRow['id'];
			$rRow['price_cents'] = (int) $rRow['price_cents'];
			$rRow['enabled'] = (int) $rRow['enabled'];
			$rRow['package_id'] = $rRow['package_id'] === null ? null : (int) $rRow['package_id'];
			$rRow['credits'] = $rRow['credits'] === null ? null : (int) $rRow['credits'];
			$rRow['sellable'] = self::sellable($rRow);
			$rOut[] = $rRow;
		}
		return $rOut;
	}

	public static function product(int $rID): ?array {
		foreach (self::products() as $rRow) {
			if ($rRow['id'] === $rID) {
				return $rRow;
			}
		}
		return null;
	}

	/** A renewal sells only while its package exists with an official duration; a credit pack while it has credits. */
	public static function sellable(array $rProduct): bool {
		if ($rProduct['kind'] === 'renew') {
			return !empty($rProduct['package_name']) && (int) ($rProduct['official_duration'] ?? 0) > 0 && self::unit((string) ($rProduct['official_duration_in'] ?? '')) !== null;
		}
		return $rProduct['kind'] === 'credits' && (int) ($rProduct['credits'] ?? 0) > 0;
	}

	/** The duration unit strtotime() is given, or null for anything else. */
	public static function unit(string $rUnit): ?string {
		$rUnit = strtolower(trim($rUnit));
		return in_array($rUnit, ['hours', 'days', 'weeks', 'months', 'years'], true) ? $rUnit : null;
	}

	/**
	 * Save a product from the Payments page. Returns [ok, error key].
	 *
	 * @return array{0: bool, 1: string|null}
	 */
	public static function saveProduct(array $rData): array {
		$rKind = (string) ($rData['kind'] ?? '');
		if (!in_array($rKind, self::KINDS, true)) {
			return [false, 'payments_error_kind'];
		}
		$rCents = self::cents($rData['price'] ?? '');
		if ($rCents === null) {
			return [false, 'payments_error_price'];
		}
		$rName = mb_substr(trim(strip_tags((string) ($rData['name'] ?? ''))), 0, 100);
		$rPackage = null;
		$rCredits = null;
		if ($rKind === 'renew') {
			$rPackage = (int) ($rData['package_id'] ?? 0);
			self::db()->query('SELECT `id`, `package_name`, `official_duration`, `official_duration_in` FROM `users_packages` WHERE `id` = ?;', $rPackage);
			$rRow = self::db()->get_row();
			if (!$rRow || (int) $rRow['official_duration'] <= 0 || self::unit((string) $rRow['official_duration_in']) === null) {
				return [false, 'payments_error_package'];
			}
			$rName = $rName !== '' ? $rName : (string) $rRow['package_name'];
		} else {
			$rCredits = (int) ($rData['credits'] ?? 0);
			if ($rCredits <= 0 || $rCredits > 1000000) {
				return [false, 'payments_error_credits'];
			}
			$rName = $rName !== '' ? $rName : $rCredits . ' credits';
		}
		$rEnabled = !empty($rData['enabled']) ? 1 : 0;
		$rSort = max(-1000, min(1000, (int) ($rData['sort'] ?? 0)));
		$rID = (int) ($rData['id'] ?? 0);
		if ($rID > 0) {
			self::db()->query('UPDATE `payment_products` SET `kind` = ?, `name` = ?, `package_id` = ?, `credits` = ?, `price_cents` = ?, `enabled` = ?, `sort` = ? WHERE `id` = ?;', $rKind, $rName, $rPackage, $rCredits, $rCents, $rEnabled, $rSort, $rID);
		} else {
			// One renewal product per package: a line renews with its package's.
			if ($rKind === 'renew') {
				self::db()->query("SELECT `id` FROM `payment_products` WHERE `kind` = 'renew' AND `package_id` = ?;", $rPackage);
				if (self::db()->get_row()) {
					return [false, 'payments_error_duplicate'];
				}
			}
			self::db()->query('INSERT INTO `payment_products` (`kind`, `name`, `package_id`, `credits`, `price_cents`, `enabled`, `sort`) VALUES (?, ?, ?, ?, ?, ?, ?);', $rKind, $rName, $rPackage, $rCredits, $rCents, $rEnabled, $rSort);
		}
		return [true, null];
	}

	public static function deleteProduct(int $rID): bool {
		return (bool) self::db()->query('DELETE FROM `payment_products` WHERE `id` = ?;', $rID);
	}

	/**
	 * What the payment node may show: the enabled, sellable products.
	 *
	 * @return array{currency: string, products: list<array<string, mixed>>}
	 */
	public static function catalogue(): array {
		$rOut = [];
		foreach (self::products(true) as $rRow) {
			if (!$rRow['sellable']) {
				continue;
			}
			$rOut[] = [
				'id' => $rRow['id'],
				'kind' => $rRow['kind'],
				'name' => (string) $rRow['name'],
				'price_cents' => $rRow['price_cents'],
				'duration' => $rRow['kind'] === 'renew' ? (int) $rRow['official_duration'] . ' ' . self::unit((string) $rRow['official_duration_in']) : null,
				'credits' => $rRow['credits'],
			];
		}
		return ['currency' => self::settings()['currency'], 'products' => $rOut];
	}

	/** The enabled renewal product of a package, or null. */
	public static function renewalFor(?int $rPackageID): ?array {
		if (!$rPackageID) {
			return null;
		}
		foreach (self::products(true) as $rRow) {
			if ($rRow['kind'] === 'renew' && $rRow['package_id'] === $rPackageID && $rRow['sellable']) {
				return $rRow;
			}
		}
		return null;
	}

	// ── Who pays ─────────────────────────────────────────────────────────

	/** A line by its username and password (exact), or null. */
	public static function lineByLogin(string $rUsername, string $rPassword): ?array {
		if ($rUsername === '' || $rPassword === '') {
			return null;
		}
		self::db()->query('SELECT `id`, `username`, `exp_date`, `package_id`, `enabled`, `admin_enabled`, `is_trial`, `is_mag`, `is_e2` FROM `lines` WHERE `username` = ? AND `password` = ? LIMIT 2;', $rUsername, $rPassword);
		$rRows = self::db()->get_rows() ?: [];
		foreach ($rRows as $rRow) {
			if (hash_equals((string) $rRow['username'], $rUsername)) {
				return $rRow;
			}
		}
		return null;
	}

	/** A reseller account (enabled, in a reseller group) by its username and password, or null. */
	public static function resellerByLogin(string $rUsername, string $rPassword): ?array {
		if ($rUsername === '' || $rPassword === '') {
			return null;
		}
		self::db()->query('SELECT `u`.`id`, `u`.`username`, `u`.`password`, `u`.`status`, `u`.`credits`, `g`.`is_reseller` FROM `users` `u` LEFT JOIN `users_groups` `g` ON `g`.`group_id` = `u`.`member_group_id` WHERE `u`.`username` = ? LIMIT 1;', $rUsername);
		$rRow = self::db()->get_row();
		if (!$rRow || !Authenticator::checkPassword($rPassword, (string) $rRow['password'])) {
			return null;
		}
		if ((int) $rRow['status'] !== 1 || empty($rRow['is_reseller'])) {
			return null;
		}
		unset($rRow['password']);
		return $rRow;
	}

	/** What the shop shows a line: its expiry and the renewal it can buy. */
	public static function lineView(array $rLine): array {
		$rProduct = self::renewalFor($rLine['package_id'] === null ? null : (int) $rLine['package_id']);
		$rBlocked = empty($rLine['admin_enabled']);
		return [
			'id' => (int) $rLine['id'],
			'username' => (string) $rLine['username'],
			'exp_date' => $rLine['exp_date'] === null ? null : (int) $rLine['exp_date'],
			'trial' => (bool) $rLine['is_trial'],
			'renewable' => $rProduct !== null && !$rBlocked,
			'product' => $rProduct === null || $rBlocked ? null : ['id' => $rProduct['id'], 'name' => (string) $rProduct['name'], 'price_cents' => $rProduct['price_cents'], 'duration' => (int) $rProduct['official_duration'] . ' ' . self::unit((string) $rProduct['official_duration_in'])],
		];
	}

	// ── Orders ───────────────────────────────────────────────────────────

	public static function newRef(): string {
		return 'XD' . strtoupper(bin2hex(random_bytes(10)));
	}

	public static function order(string $rRef): ?array {
		if (!preg_match('/^XD[0-9A-F]{20}$/', $rRef)) {
			return null;
		}
		self::db()->query('SELECT * FROM `payment_orders` WHERE `order_ref` = ?;', $rRef);
		return self::db()->get_row() ?: null;
	}

	/**
	 * Open an order for a line's renewal or a reseller's credits, and its
	 * checkout. The target is the one the payment node logged in a moment
	 * ago; MAIN checks it again here.
	 *
	 * @return array{ok: bool, reason?: string, order_ref?: string, checkout_url?: string, amount_cents?: int, currency?: string}
	 */
	public static function open(int $rServerID, string $rKind, int $rProductID, int $rTargetID, string $rIP, ?int $rNow = null): array {
		$rNow ??= time();
		$rSettings = self::settings();
		if (!$rSettings['enabled']) {
			return ['ok' => false, 'reason' => 'DISABLED'];
		}
		$rProvider = self::provider();
		if (!$rProvider->ready()) {
			return ['ok' => false, 'reason' => 'PROVIDER_NOT_READY'];
		}
		$rProduct = self::product($rProductID);
		if ($rProduct === null || !$rProduct['enabled'] || !$rProduct['sellable'] || $rProduct['kind'] !== $rKind) {
			return ['ok' => false, 'reason' => 'NO_PRODUCT'];
		}
		$rLine = null;
		$rReseller = null;
		if ($rKind === 'renew') {
			self::db()->query('SELECT `id`, `username`, `package_id`, `admin_enabled` FROM `lines` WHERE `id` = ?;', $rTargetID);
			$rLine = self::db()->get_row();
			if (!$rLine || empty($rLine['admin_enabled']) || (int) $rLine['package_id'] !== (int) $rProduct['package_id']) {
				return ['ok' => false, 'reason' => 'NOT_RENEWABLE'];
			}
			$rDescription = 'Renewal: ' . $rProduct['name'];
		} else {
			self::db()->query('SELECT `u`.`id`, `u`.`status`, `g`.`is_reseller` FROM `users` `u` LEFT JOIN `users_groups` `g` ON `g`.`group_id` = `u`.`member_group_id` WHERE `u`.`id` = ?;', $rTargetID);
			$rReseller = self::db()->get_row();
			if (!$rReseller || (int) $rReseller['status'] !== 1 || empty($rReseller['is_reseller'])) {
				return ['ok' => false, 'reason' => 'NOT_A_RESELLER'];
			}
			$rDescription = 'Credits: ' . $rProduct['name'];
		}
		$rRef = self::newRef();
		self::db()->query(
			'INSERT INTO `payment_orders` (`order_ref`, `server_id`, `kind`, `product_id`, `line_id`, `reseller_id`, `amount_cents`, `currency`, `status`, `provider`, `customer_ip`, `created_at`, `updated_at`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?);',
			$rRef, $rServerID, $rKind, $rProduct['id'], $rLine ? (int) $rLine['id'] : null, $rReseller ? (int) $rReseller['id'] : null, $rProduct['price_cents'], $rSettings['currency'], 'new', $rProvider->name(), filter_var($rIP, FILTER_VALIDATE_IP) ? $rIP : null, $rNow, $rNow
		);
		$rOrder = self::order($rRef);
		if ($rOrder === null) {
			return ['ok' => false, 'reason' => 'DB'];
		}
		// v085: the payment node opens the checkout with its own keys and tells
		// MAIN the provider's order code (checkoutOpened()); MAIN verifies.
		self::mark($rRef, 'pending', [], $rNow);
		return ['ok' => true, 'order_ref' => $rRef, 'amount_cents' => (int) $rOrder['amount_cents'], 'currency' => (string) $rOrder['currency'], 'description' => $rDescription];
	}

	/**
	 * The payment node opened the provider's checkout for an order: the
	 * provider's order code is recorded once, while the order is pending.
	 * A payment is later accepted only for this code.
	 *
	 * @return array{ok: bool, reason?: string}
	 */
	public static function checkoutOpened(int $rServerID, string $rRef, string $rProviderRef, ?int $rNow = null): array {
		$rNow ??= time();
		$rOrder = self::order($rRef);
		if ($rOrder === null || (int) $rOrder['server_id'] !== $rServerID) {
			return ['ok' => false, 'reason' => 'NO_ORDER'];
		}
		if (!preg_match('/^\d{10,20}$/', $rProviderRef)) {
			return ['ok' => false, 'reason' => 'BAD_REQUEST'];
		}
		if ((string) ($rOrder['provider_ref'] ?? '') === $rProviderRef) {
			return ['ok' => true];
		}
		if ($rOrder['status'] !== 'pending' || !empty($rOrder['provider_ref'])) {
			return ['ok' => false, 'reason' => 'NOT_PENDING'];
		}
		self::db()->query("UPDATE `payment_orders` SET `provider_ref` = ?, `updated_at` = ? WHERE `order_ref` = ? AND `status` = 'pending' AND `provider_ref` IS NULL;", $rProviderRef, $rNow, $rRef);
		return self::db()->num_rows() === 1 ? ['ok' => true] : ['ok' => false, 'reason' => 'BUSY'];
	}

	/** @param array<string, mixed> $rSet */
	private static function mark(string $rRef, string $rStatus, array $rSet, int $rNow, ?string $rFrom = null): bool {
		$rCols = ['`status` = ?', '`updated_at` = ?'];
		$rArgs = [$rStatus, $rNow];
		foreach ($rSet as $rCol => $rValue) {
			$rCols[] = '`' . $rCol . '` = ?';
			$rArgs[] = $rValue;
		}
		$rWhere = '`order_ref` = ?' . ($rFrom !== null ? ' AND `status` = ?' : '');
		$rArgs[] = $rRef;
		if ($rFrom !== null) {
			$rArgs[] = $rFrom;
		}
		self::db()->query('UPDATE `payment_orders` SET ' . implode(', ', $rCols) . ' WHERE ' . $rWhere . ';', ...$rArgs);
		return self::db()->num_rows() === 1;
	}

	/**
	 * The payment node reports a payment for an order (the customer came back
	 * from the checkout, or the provider's notice reached the node). MAIN asks
	 * the provider, and applies the order once when the provider confirms it
	 * for this order, amount and currency.
	 *
	 * @return array{ok: bool, status: string, reason?: string, exp_date?: int|null, credits?: float}
	 */
	public static function confirm(int $rServerID, string $rRef, string $rTransaction, ?int $rNow = null): array {
		$rNow ??= time();
		$rOrder = self::order($rRef);
		if ($rOrder === null || (int) $rOrder['server_id'] !== $rServerID) {
			return ['ok' => false, 'status' => 'unknown', 'reason' => 'NO_ORDER'];
		}
		if (in_array($rOrder['status'], ['applied', 'applying'], true)) {
			return self::result($rOrder);
		}
		if (!in_array($rOrder['status'], ['pending', 'paid'], true)) {
			return ['ok' => false, 'status' => (string) $rOrder['status'], 'reason' => 'NOT_PENDING'];
		}
		if ($rOrder['status'] === 'pending') {
			if ($rNow - (int) $rOrder['created_at'] > self::ORDER_TTL) {
				return ['ok' => false, 'status' => 'pending', 'reason' => 'EXPIRED'];
			}
			if (!preg_match('/^[A-Za-z0-9_-]{6,64}$/', $rTransaction)) {
				return ['ok' => false, 'status' => 'pending', 'reason' => 'BAD_TRANSACTION'];
			}
			if (empty($rOrder['provider_ref'])) {
				return ['ok' => false, 'status' => 'pending', 'reason' => 'NO_CHECKOUT'];
			}
			$rCheck = self::provider()->verify($rOrder, $rTransaction);
			if (empty($rCheck['paid'])) {
				return ['ok' => false, 'status' => 'pending', 'reason' => 'NOT_PAID'];
			}
			$rWhy = null;
			if ((int) ($rCheck['amount_cents'] ?? -1) !== (int) $rOrder['amount_cents'] || strtoupper((string) ($rCheck['currency'] ?? '')) !== (string) $rOrder['currency']) {
				$rWhy = 'amount or currency differs from the order';
			} elseif ((string) ($rCheck['provider_ref'] ?? '') !== (string) $rOrder['provider_ref']) {
				$rWhy = 'the payment is for another order';
			} elseif (($rCheck['merchant_trns'] ?? '') !== '' && (string) $rCheck['merchant_trns'] !== $rRef) {
				$rWhy = 'the payment names another order';
			}
			if ($rWhy !== null) {
				self::mark($rRef, 'failed', ['detail' => 'verify: ' . $rWhy], $rNow, 'pending');
				return ['ok' => false, 'status' => 'failed', 'reason' => 'MISMATCH'];
			}
			try {
				$rPaid = self::mark($rRef, 'paid', ['provider_tx' => $rTransaction], $rNow, 'pending');
			} catch (\Throwable) {
				// The transaction already paid another order (unique provider_tx).
				self::mark($rRef, 'failed', ['detail' => 'verify: the transaction paid another order'], $rNow, 'pending');
				return ['ok' => false, 'status' => 'failed', 'reason' => 'MISMATCH'];
			}
			if (!$rPaid) {
				// Another report moved it first: answer what it is now.
				$rOrder = self::order($rRef) ?? $rOrder;
				return in_array($rOrder['status'], ['applied', 'applying'], true) ? self::result($rOrder) : ['ok' => false, 'status' => (string) $rOrder['status'], 'reason' => 'BUSY'];
			}
		}
		return self::apply($rRef, $rNow);
	}

	/** Apply a paid order once (paid → applying → applied). */
	public static function apply(string $rRef, ?int $rNow = null): array {
		$rNow ??= time();
		if (!self::mark($rRef, 'applying', [], $rNow, 'paid')) {
			$rOrder = self::order($rRef);
			return $rOrder !== null && in_array($rOrder['status'], ['applied', 'applying'], true) ? self::result($rOrder) : ['ok' => false, 'status' => (string) ($rOrder['status'] ?? 'unknown'), 'reason' => 'NOT_PAID'];
		}
		$rOrder = self::order($rRef);
		$rProduct = self::product((int) $rOrder['product_id']);
		try {
			if ($rOrder['kind'] === 'renew') {
				self::db()->query('SELECT `id`, `exp_date` FROM `lines` WHERE `id` = ?;', (int) $rOrder['line_id']);
				$rLine = self::db()->get_row();
				$rUnit = $rProduct ? self::unit((string) $rProduct['official_duration_in']) : null;
				if (!$rLine || $rUnit === null || (int) $rProduct['official_duration'] <= 0) {
					// Paid, but there is nothing to renew any more: the admin refunds or applies by hand.
					self::mark($rRef, 'failed', ['detail' => 'apply: the line or its package is gone (paid: refund or renew by hand)'], $rNow, 'applying');
					return ['ok' => false, 'status' => 'failed', 'reason' => 'TARGET_GONE'];
				}
				$rBefore = $rLine['exp_date'] === null ? null : (int) $rLine['exp_date'];
				$rFrom = ($rBefore !== null && $rBefore > $rNow) ? $rBefore : $rNow;
				$rAfter = (int) strtotime('+' . (int) $rProduct['official_duration'] . ' ' . $rUnit, $rFrom);
				self::db()->query('UPDATE `lines` SET `exp_date` = ?, `is_trial` = 0 WHERE `id` = ?;', $rAfter, (int) $rLine['id']);
				self::mark($rRef, 'applied', ['exp_before' => $rBefore, 'exp_after' => $rAfter, 'applied_at' => $rNow], $rNow, 'applying');
				try {
					LineService::updateLineSignal((int) $rLine['id'], true);
				} catch (\Throwable) {
					// The cache catches up at its next run.
				}
			} else {
				$rCredits = (int) ($rProduct['credits'] ?? 0);
				if ($rCredits <= 0) {
					self::mark($rRef, 'failed', ['detail' => 'apply: the credit pack is gone (paid: refund or add by hand)'], $rNow, 'applying');
					return ['ok' => false, 'status' => 'failed', 'reason' => 'TARGET_GONE'];
				}
				self::db()->query('UPDATE `users` SET `credits` = `credits` + ? WHERE `id` = ?;', $rCredits, (int) $rOrder['reseller_id']);
				self::db()->query('INSERT INTO `users_credits_logs` (`target_id`, `admin_id`, `amount`, `date`, `reason`) VALUES (?, ?, ?, ?, ?);', (int) $rOrder['reseller_id'], 0, $rCredits, $rNow, 'Card payment ' . $rRef);
				self::mark($rRef, 'applied', ['applied_at' => $rNow], $rNow, 'applying');
			}
		} catch (\Throwable $rE) {
			// Left in `applying` for the admin (Payments → Orders), never applied twice.
			self::mark($rRef, 'applying', ['detail' => 'apply: ' . mb_substr($rE->getMessage(), 0, 200)], $rNow, 'applying');
			return ['ok' => false, 'status' => 'applying', 'reason' => 'DB'];
		}
		return self::result(self::order($rRef) ?? $rOrder);
	}

	/**
	 * Refund a paid order in full through the provider (Payments page), and
	 * undo what it gave where that is still safe: a renewal whose line still
	 * has the expiry the order set goes back to the expiry before it; a
	 * credit pack is taken back while the reseller still holds the credits.
	 * Returns [ok, what happened or why not].
	 *
	 * @return array{0: bool, 1: string}
	 */
	public static function refund(string $rRef, int $rAdminID, ?int $rNow = null): array {
		$rNow ??= time();
		$rOrder = self::order($rRef);
		if ($rOrder === null || !in_array($rOrder['status'], ['applied', 'failed'], true) || empty($rOrder['provider_tx'])) {
			return [false, 'payments_refund_not_paid'];
		}
		$rProvider = self::provider();
		if (!$rProvider instanceof VivaProvider) {
			return [false, 'payments_refund_no_provider'];
		}
		$rWhy = $rProvider->refund($rOrder);
		if ($rWhy !== null) {
			self::mark($rRef, (string) $rOrder['status'], ['detail' => 'refund: ' . mb_substr($rWhy, 0, 200)], $rNow);
			return [false, $rWhy];
		}
		$rNote = 'refunded by admin #' . $rAdminID;
		if ($rOrder['status'] === 'applied' && $rOrder['kind'] === 'renew' && $rOrder['exp_after'] !== null) {
			self::db()->query('UPDATE `lines` SET `exp_date` = ? WHERE `id` = ? AND `exp_date` = ?;', $rOrder['exp_before'] === null ? $rNow : min((int) $rOrder['exp_before'], (int) $rOrder['exp_after']), (int) $rOrder['line_id'], (int) $rOrder['exp_after']);
			$rNote .= self::db()->num_rows() === 1 ? '; the renewal was taken back' : '; the line changed since, so its expiry was left as it is';
			try {
				LineService::updateLineSignal((int) $rOrder['line_id'], true);
			} catch (\Throwable) {
			}
		} elseif ($rOrder['status'] === 'applied' && $rOrder['kind'] === 'credits') {
			$rProduct = self::product((int) $rOrder['product_id']);
			$rCredits = (int) ($rProduct['credits'] ?? 0);
			self::db()->query('UPDATE `users` SET `credits` = `credits` - ? WHERE `id` = ? AND `credits` >= ?;', $rCredits, (int) $rOrder['reseller_id'], $rCredits);
			if ($rCredits > 0 && self::db()->num_rows() === 1) {
				self::db()->query('INSERT INTO `users_credits_logs` (`target_id`, `admin_id`, `amount`, `date`, `reason`) VALUES (?, ?, ?, ?, ?);', (int) $rOrder['reseller_id'], $rAdminID, -$rCredits, $rNow, 'Refund of card payment ' . $rRef);
				$rNote .= '; the credits were taken back';
			} else {
				$rNote .= '; the reseller has spent the credits, so none were taken back';
			}
		}
		self::mark($rRef, 'refunded', ['detail' => mb_substr($rNote, 0, 255)], $rNow);
		return [true, $rNote];
	}

	/** What the payment node learns of an order. */
	public static function result(array $rOrder): array {
		$rOut = ['ok' => $rOrder['status'] === 'applied', 'status' => (string) $rOrder['status'], 'kind' => (string) $rOrder['kind'], 'amount_cents' => (int) $rOrder['amount_cents'], 'currency' => (string) $rOrder['currency']];
		if ($rOrder['kind'] === 'renew') {
			$rOut['exp_date'] = $rOrder['exp_after'] === null ? null : (int) $rOrder['exp_after'];
		}
		return $rOut;
	}

	/** An order's state for the node that opened it. */
	public static function status(int $rServerID, string $rRef): array {
		$rOrder = self::order($rRef);
		if ($rOrder === null || (int) $rOrder['server_id'] !== $rServerID) {
			return ['ok' => false, 'status' => 'unknown', 'reason' => 'NO_ORDER'];
		}
		return self::result($rOrder);
	}

	/**
	 * The latest orders for the Payments page.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function orders(int $rLimit = 200): array {
		self::db()->query('SELECT `o`.*, `l`.`username` AS `line_username`, `u`.`username` AS `reseller_username`, `p`.`name` AS `product_name` FROM `payment_orders` `o` LEFT JOIN `lines` `l` ON `l`.`id` = `o`.`line_id` LEFT JOIN `users` `u` ON `u`.`id` = `o`.`reseller_id` LEFT JOIN `payment_products` `p` ON `p`.`id` = `o`.`product_id` ORDER BY `o`.`id` DESC LIMIT ' . max(1, min(1000, $rLimit)) . ';');
		return self::db()->get_rows() ?: [];
	}

	/** Paid orders today and in the last 30 days, in cents. @return array{today: int, month: int} */
	public static function totals(?int $rNow = null): array {
		$rNow ??= time();
		self::db()->query("SELECT SUM(CASE WHEN `applied_at` >= ? THEN `amount_cents` ELSE 0 END) AS `today`, SUM(`amount_cents`) AS `month` FROM `payment_orders` WHERE `status` = 'applied' AND `applied_at` >= ?;", (int) strtotime('today', $rNow), $rNow - 30 * 86400);
		$rRow = self::db()->get_row() ?: [];
		return ['today' => (int) ($rRow['today'] ?? 0), 'month' => (int) ($rRow['month'] ?? 0)];
	}
}
