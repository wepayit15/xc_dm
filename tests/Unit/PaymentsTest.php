<?php

use PHPUnit\Framework\TestCase;
use XcVm\Core\Auth\Authenticator;
use XcVm\Core\Config\SettingsManager;
use XcVm\Domain\Payment\LinePlan;
use XcVm\Domain\Payment\PaymentApi;
use XcVm\Domain\Payment\PaymentConfig;
use XcVm\Domain\Payment\PaymentNodes;
use XcVm\Domain\Payment\PaymentProvider;
use XcVm\Domain\Payment\Payments;
use XcVm\Domain\Payment\VivaProvider;
use XcVm\Infrastructure\Database\DatabaseFactory;
use XcVm\Tests\Support\InstallSchema;

/**
 * v084: card payments through a payment node: what MAIN sells, the orders,
 * and what the payment node may ask (PaymentApi).
 */
final class PaymentsTest extends TestCase {
	private const NOW = 1800000000;

	private TestDb $rDb;

	private string $rDir;

	/** The provider's answers: transaction id => what verify() returns. */
	public static array $rPaid = [];

	public static array $rOpened = [];

	protected function setUp(): void {
		$this->rDb = new TestDb();
		foreach (['payment_products', 'payment_orders', 'users_packages', 'lines', 'users', 'users_groups', 'servers', 'users_credits_logs', 'streams_servers', 'cluster_nodes', 'payment_config'] as $rTable) {
			$this->rDb->exec(InstallSchema::table($rTable));
		}
		DatabaseFactory::set($this->rDb);
		SettingsManager::set(['payments_enabled' => 1, 'payments_currency' => 'EUR']);
		$this->rDir = sys_get_temp_dir() . '/xcdm-pay-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '/';
		PaymentApi::useDir($this->rDir);
		PaymentConfig::reset();
		self::$rPaid = [];
		self::$rOpened = [];
		Payments::useProvider(new class implements PaymentProvider {
			public function name(): string {
				return 'test';
			}

			public function ready(): bool {
				return true;
			}

			public function checkout(array $rOrder, string $rDescription): array {
				PaymentsTest::$rOpened[] = [$rOrder['order_ref'], (int) $rOrder['amount_cents'], $rDescription];
				return ['ok' => true, 'checkout_url' => 'https://pay.example/checkout/' . $rOrder['order_ref'], 'provider_ref' => 'V' . substr($rOrder['order_ref'], 2, 8)];
			}

			public function verify(array $rOrder, string $rTransaction): array {
				return PaymentsTest::$rPaid[$rTransaction] ?? ['paid' => false];
			}
		});

		$this->rDb->query("INSERT INTO `servers` (`id`, `server_type`, `is_main`, `server_name`, `server_ip`, `payment_node`) VALUES (1, 0, 1, 'Main', '10.0.0.1', 0), (5, 0, 0, 'Pay', '10.0.0.5', 1), (6, 0, 0, 'LB', '10.0.0.6', 0)");
		$this->rDb->query("INSERT INTO `users_packages` (`id`, `package_name`, `is_official`, `official_duration`, `official_duration_in`) VALUES (1, 'TSN 1 MONTH', 1, 1, 'months'), (2, 'TSN 3 MONTHS', 1, 3, 'months'), (3, 'Trial only', 0, 0, 'days')");
		$this->rDb->query("INSERT INTO `lines` (`id`, `username`, `password`, `exp_date`, `package_id`, `enabled`, `admin_enabled`, `is_trial`) VALUES (10, 'anna', 'Secret123x', ?, 1, 1, 1, 0), (11, 'bob', 'Other456yy', ?, 2, 1, 0, 0), (12, 'carl', 'Carl789zzz', NULL, 3, 1, 1, 1)", self::NOW + 86400 * 10, self::NOW + 86400);
		$this->rDb->query("INSERT INTO `users_groups` (`group_id`, `group_name`, `is_admin`, `is_reseller`) VALUES (2, 'Resellers', 0, 1), (1, 'Admins', 1, 0)");
		$this->rDb->query("INSERT INTO `users` (`id`, `username`, `password`, `member_group_id`, `status`, `credits`) VALUES (4, 'resel1', ?, 2, 1, 5), (1, 'admin', ?, 1, 1, 0)", Authenticator::hashPassword('ResPass99'), Authenticator::hashPassword('AdmPass99'));
	}

	protected function tearDown(): void {
		Payments::useProvider(null);
		VivaProvider::useTransport(null);
		PaymentConfig::reset();
		PaymentApi::useDir(null);
		DatabaseFactory::reset();
		exec('rm -rf ' . escapeshellarg($this->rDir));
	}

	/** Open an order and its checkout, as the node does; returns [ref, provider ref]. */
	private function opened(string $rKind, int $rProduct, int $rTarget): array {
		$rRef = Payments::open(5, $rKind, $rProduct, $rTarget, '203.0.113.4', self::NOW)['order_ref'];
		$rCode = (string) random_int(1000000000000000, 9999999999999999);
		$this->assertTrue(Payments::checkoutOpened(5, $rRef, $rCode, self::NOW)['ok']);
		return [$rRef, $rCode];
	}

	private function products(): void {
		$this->assertSame([true, null], Payments::saveProduct(['kind' => 'credits', 'credits' => 50, 'price' => '40,50', 'enabled' => 1]));
	}

	public function testCreditPacksAreCheckedAndSoldAtMainsPrice(): void {
		$this->assertSame([false, 'payments_error_price'], Payments::saveProduct(['kind' => 'credits', 'credits' => 5, 'price' => 'free']));
		$this->assertSame([false, 'payments_error_kind'], Payments::saveProduct(['kind' => 'renew', 'package_id' => 1, 'price' => '5']), 'renewals are line plans now');
		$this->assertSame([false, 'payments_error_credits'], Payments::saveProduct(['kind' => 'credits', 'credits' => 0, 'price' => '5']));
		$this->products();
		$rCat = Payments::catalogue();
		$this->assertSame('EUR', $rCat['currency']);
		$this->assertSame([['50 credits', 4050, 50]], array_map(static fn(array $rP): array => [$rP['name'], $rP['price_cents'], $rP['credits']], $rCat['products']));
		$this->assertSame(1250, Payments::cents('12.5'));
		$this->assertNull(Payments::cents('-3'));
	}

	public function testALinesOwnPlanDecidesWhatItPays(): void {
		$rDefault = LinePlan::of([], []);
		$this->assertSame(['amount_cents' => 1000, 'period' => 'month', 'own' => false], $rDefault);
		$this->assertSame([1 => 1000, 2 => 2000, 3 => 3000, 6 => 6000, 12 => 12000], LinePlan::options($rDefault));
		$rSeven = LinePlan::of(['card_amount_cents' => 700, 'card_period' => 'month'], []);
		$this->assertSame([1 => 700, 2 => 1400, 3 => 2100, 6 => 4200, 12 => 8400], LinePlan::options($rSeven));
		$rYear = LinePlan::of(['card_amount_cents' => 9000, 'card_period' => 'year'], []);
		$this->assertSame([12 => 9000], LinePlan::options($rYear), 'a yearly line pays 12 months only');
		$this->assertNull(LinePlan::price($rYear, 1));
		$this->assertSame(['amount_cents' => 1500, 'period' => 'month', 'own' => false], LinePlan::of(['card_amount_cents' => null], ['payments_default_cents' => 1500, 'payments_default_period' => 'month']));
		$this->assertSame([700, 'month'], LinePlan::fromForm('7', 'month'));
		$this->assertSame([9000, 'year'], LinePlan::fromForm('90,00', 'year'));
		$this->assertSame([null, null], LinePlan::fromForm('', 'year'));
		$this->assertNull(LinePlan::fromForm('seven', 'month'));
		$this->assertNull(LinePlan::fromForm('7', 'week'));
	}

	public function testOrdersArePricedFromTheLineNotTheNode(): void {
		$this->rDb->query("UPDATE `lines` SET `card_amount_cents` = 700, `card_period` = 'month' WHERE `id` = 10");
		$rOpen = PaymentApi::handle('pay_order', 5, ['kind' => 'renew', 'months' => 3, 'target_id' => 10, 'ip' => '203.0.113.4', 'amount_cents' => 1], self::NOW);
		$this->assertSame(2100, $rOpen['amount_cents']);
		$this->assertSame('Renewal: 3 months', $rOpen['description']);
		$this->assertSame('NO_PRODUCT', PaymentApi::handle('pay_order', 5, ['kind' => 'renew', 'months' => 4, 'target_id' => 10, 'ip' => '203.0.113.4'], self::NOW)['error'], 'not a choice');
		$this->rDb->query("UPDATE `lines` SET `card_amount_cents` = 9000, `card_period` = 'year' WHERE `id` = 10");
		$this->assertSame('NO_PRODUCT', PaymentApi::handle('pay_order', 5, ['kind' => 'renew', 'months' => 1, 'target_id' => 10, 'ip' => '203.0.113.4'], self::NOW)['error'], 'a yearly line pays no single month');
		$rYear = PaymentApi::handle('pay_order', 5, ['kind' => 'renew', 'months' => 12, 'target_id' => 10, 'ip' => '203.0.113.4'], self::NOW);
		$this->assertSame(9000, $rYear['amount_cents']);
		$this->assertTrue(Payments::checkoutOpened(5, $rYear['order_ref'], '7777777777777777', self::NOW)['ok']);
		self::$rPaid['tx-year01'] = ['paid' => true, 'provider_ref' => '7777777777777777', 'amount_cents' => 9000, 'currency' => 'EUR'];
		$this->assertSame((int) strtotime('+12 months', self::NOW + 86400 * 10), Payments::confirm(5, $rYear['order_ref'], 'tx-year01', self::NOW)['exp_date']);
		$this->assertSame('NOT_RENEWABLE', PaymentApi::handle('pay_order', 5, ['kind' => 'renew', 'months' => 1, 'target_id' => 11, 'ip' => '203.0.113.4'], self::NOW)['error'], 'a banned line');
	}

	public function testOnlyAPaymentNodeIsAnswered(): void {
		$this->products();
		$this->assertSame(['ok' => false, 'error' => 'NOT_PAYMENT_NODE'], PaymentApi::handle('pay_catalogue', 6, [], self::NOW));
		$this->assertTrue(PaymentApi::handle('pay_catalogue', 5, [], self::NOW)['ok']);
		SettingsManager::set(['payments_enabled' => 0]);
		$this->assertSame(['ok' => false, 'error' => 'DISABLED'], PaymentApi::handle('pay_catalogue', 5, [], self::NOW));
	}

	public function testALineLogsInAndSeesItsPlan(): void {
		$rOut = PaymentApi::handle('pay_login', 5, ['who' => 'line', 'username' => 'anna', 'password' => 'Secret123x', 'ip' => '203.0.113.4'], self::NOW);
		$this->assertTrue($rOut['ok']);
		$this->assertSame(['id' => 10, 'username' => 'anna', 'exp_date' => self::NOW + 86400 * 10, 'trial' => false, 'renewable' => true, 'plan' => ['amount_cents' => 1000, 'period' => 'month'], 'options' => [['months' => 1, 'amount_cents' => 1000], ['months' => 2, 'amount_cents' => 2000], ['months' => 3, 'amount_cents' => 3000], ['months' => 6, 'amount_cents' => 6000], ['months' => 12, 'amount_cents' => 12000]]], $rOut['line']);
		$this->assertArrayNotHasKey('password', $rOut['line']);
		// A banned line cannot renew here.
		$rBob = PaymentApi::handle('pay_login', 5, ['who' => 'line', 'username' => 'bob', 'password' => 'Other456yy', 'ip' => '203.0.113.4'], self::NOW)['line'];
		$this->assertFalse($rBob['renewable']);
		$this->assertSame([], $rBob['options']);
	}

	public function testWrongLoginsAreLimited(): void {
		for ($i = 0; $i < PaymentApi::FAILS_PER_IP; $i++) {
			$this->assertSame('AUTH_FAILED', PaymentApi::handle('pay_login', 5, ['who' => 'line', 'username' => 'anna', 'password' => 'guess' . $i, 'ip' => '203.0.113.9'], self::NOW)['error']);
		}
		$this->assertSame('LIMIT', PaymentApi::handle('pay_login', 5, ['who' => 'line', 'username' => 'anna', 'password' => 'Secret123x', 'ip' => '203.0.113.9'], self::NOW)['error']);
		$this->assertTrue(PaymentApi::handle('pay_login', 5, ['who' => 'line', 'username' => 'anna', 'password' => 'Secret123x', 'ip' => '203.0.113.10'], self::NOW)['ok'], 'another address');
		$this->assertTrue(PaymentApi::handle('pay_login', 5, ['who' => 'line', 'username' => 'anna', 'password' => 'Secret123x', 'ip' => '203.0.113.9'], self::NOW + PaymentApi::FAIL_WINDOW + 1)['ok'], 'after the window');
		$this->assertSame('BAD_REQUEST', PaymentApi::handle('pay_login', 5, ['who' => 'line', 'username' => 'anna', 'password' => 'x', 'ip' => 'nope'], self::NOW)['error']);
	}

	public function testAResellerLogsInButNotAnAdmin(): void {
		$this->products();
		$rOut = PaymentApi::handle('pay_login', 5, ['who' => 'reseller', 'username' => 'resel1', 'password' => 'ResPass99', 'ip' => '203.0.113.4'], self::NOW);
		$this->assertTrue($rOut['ok']);
		$this->assertSame(4, $rOut['reseller']['id']);
		$this->assertSame(['50 credits'], array_column($rOut['packs'], 'name'));
		$this->assertSame('AUTH_FAILED', PaymentApi::handle('pay_login', 5, ['who' => 'reseller', 'username' => 'admin', 'password' => 'AdmPass99', 'ip' => '203.0.113.4'], self::NOW)['error']);
	}

	public function testARenewalIsPaidAndAppliedOnce(): void {
		$this->products();
		$rOpen = PaymentApi::handle('pay_order', 5, ['kind' => 'renew', 'months' => 1, 'target_id' => 10, 'ip' => '203.0.113.4'], self::NOW);
		$this->assertTrue($rOpen['ok']);
		$this->assertSame(1000, $rOpen['amount_cents']);
		$this->assertSame('EUR', $rOpen['currency']);
		$this->assertSame('Renewal: 1 month', $rOpen['description']);
		$rRef = $rOpen['order_ref'];
		$rProviderRef = '1234567890123456';
		// No payment is taken before the node says which checkout it opened.
		$this->assertSame('NO_CHECKOUT', PaymentApi::handle('pay_confirm', 5, ['order_ref' => $rRef, 'transaction' => 'tx-000001'], self::NOW + 30)['error']);
		$this->assertSame(['ok' => true], PaymentApi::handle('pay_checkout', 5, ['order_ref' => $rRef, 'provider_ref' => 1234567890123456], self::NOW + 40));
		$this->assertSame(['ok' => true], PaymentApi::handle('pay_checkout', 5, ['order_ref' => $rRef, 'provider_ref' => '1234567890123456'], self::NOW + 41), 'the same again');
		$this->assertSame('NOT_PENDING', PaymentApi::handle('pay_checkout', 5, ['order_ref' => $rRef, 'provider_ref' => '9999999999999999'], self::NOW + 42)['error'], 'never another code');

		// Not paid yet: nothing happens.
		$this->assertSame('NOT_PAID', PaymentApi::handle('pay_confirm', 5, ['order_ref' => $rRef, 'transaction' => 'tx-000001'], self::NOW + 60)['error']);
		self::$rPaid['tx-000001'] = ['paid' => true, 'provider_ref' => $rProviderRef, 'merchant_trns' => $rRef, 'amount_cents' => 1000, 'currency' => 'EUR'];
		$rDone = PaymentApi::handle('pay_confirm', 5, ['order_ref' => $rRef, 'transaction' => 'tx-000001'], self::NOW + 120);
		$rExpected = (int) strtotime('+1 months', self::NOW + 86400 * 10);
		$this->assertSame(['ok' => true, 'status' => 'applied', 'kind' => 'renew', 'amount_cents' => 1000, 'currency' => 'EUR', 'exp_date' => $rExpected], $rDone);
		// Reported again (the return page and the provider's notice): once only.
		$this->assertSame($rDone, PaymentApi::handle('pay_confirm', 5, ['order_ref' => $rRef, 'transaction' => 'tx-000001'], self::NOW + 130));
		$this->rDb->query('SELECT `exp_date` FROM `lines` WHERE `id` = 10');
		$this->assertSame($rExpected, (int) $this->rDb->get_row()['exp_date']);
		$this->assertSame($rDone, PaymentApi::handle('pay_status', 5, ['order_ref' => $rRef], self::NOW + 140));
		// Another node does not see it.
		$this->assertFalse(Payments::status(6, $rRef)['ok']);
	}

	public function testAnExpiredLineRenewsFromToday(): void {
		$this->products();
		$this->rDb->query('UPDATE `lines` SET `exp_date` = ? WHERE `id` = 10', self::NOW - 86400 * 30);
		[$rRef, $rCode] = $this->opened('renew', 1, 10);
		self::$rPaid['tx-000002'] = ['paid' => true, 'provider_ref' => $rCode, 'amount_cents' => 1000, 'currency' => 'EUR'];
		$this->assertSame((int) strtotime('+1 months', self::NOW), Payments::confirm(5, $rRef, 'tx-000002', self::NOW)['exp_date']);
	}

	public function testAWrongAmountOrAnotherOrdersPaymentIsRefused(): void {
		$this->products();
		[$rRef, $rCode] = $this->opened('renew', 1, 10);
		self::$rPaid['tx-cheap01'] = ['paid' => true, 'provider_ref' => $rCode, 'amount_cents' => 100, 'currency' => 'EUR'];
		$this->assertSame(['ok' => false, 'status' => 'failed', 'error' => 'MISMATCH'], PaymentApi::handle('pay_confirm', 5, ['order_ref' => $rRef, 'transaction' => 'tx-cheap01'], self::NOW));

		[$rRef2] = $this->opened('renew', 1, 10);
		self::$rPaid['tx-other01'] = ['paid' => true, 'provider_ref' => 'Vsomeoneelse', 'amount_cents' => 1000, 'currency' => 'EUR'];
		$this->assertSame('MISMATCH', PaymentApi::handle('pay_confirm', 5, ['order_ref' => $rRef2, 'transaction' => 'tx-other01'], self::NOW)['error']);
		$this->rDb->query('SELECT `exp_date` FROM `lines` WHERE `id` = 10');
		$this->assertSame(self::NOW + 86400 * 10, (int) $this->rDb->get_row()['exp_date'], 'the line is not renewed');
	}

	public function testOneTransactionPaysOneOrder(): void {
		$this->products();
		[$rA, $rCodeA] = $this->opened('renew', 1, 10);
		[$rB, $rCodeB] = $this->opened('renew', 1, 10);
		self::$rPaid['tx-shared1'] = ['paid' => true, 'provider_ref' => $rCodeA, 'amount_cents' => 1000, 'currency' => 'EUR'];
		$this->assertTrue(Payments::confirm(5, $rA, 'tx-shared1', self::NOW)['ok']);
		self::$rPaid['tx-shared1']['provider_ref'] = $rCodeB;
		$this->assertSame('MISMATCH', Payments::confirm(5, $rB, 'tx-shared1', self::NOW)['reason']);
	}


	public function testResellerCreditsArePaidOnce(): void {
		$this->products();
		$rOpen = PaymentApi::handle('pay_order', 5, ['kind' => 'credits', 'product_id' => 1, 'target_id' => 4, 'ip' => '203.0.113.4'], self::NOW);
		$this->assertSame(4050, $rOpen['amount_cents']);
		$this->assertTrue(Payments::checkoutOpened(5, $rOpen['order_ref'], '5555555555555555', self::NOW)['ok']);
		self::$rPaid['tx-credit1'] = ['paid' => true, 'provider_ref' => '5555555555555555', 'amount_cents' => 4050, 'currency' => 'EUR'];
		$this->assertTrue(Payments::confirm(5, $rOpen['order_ref'], 'tx-credit1', self::NOW)['ok']);
		$this->assertTrue(Payments::confirm(5, $rOpen['order_ref'], 'tx-credit1', self::NOW + 5)['ok']);
		$this->rDb->query('SELECT `credits` FROM `users` WHERE `id` = 4');
		$this->assertEquals(55, (float) $this->rDb->get_row()['credits']);
		$this->rDb->query('SELECT COUNT(*) AS `n` FROM `users_credits_logs` WHERE `target_id` = 4');
		$this->assertSame(1, (int) $this->rDb->get_row()['n']);
		$this->assertSame('NOT_A_RESELLER', Payments::open(5, 'credits', 1, 1, '203.0.113.4', self::NOW)['reason'], 'an admin account buys no credits');
	}

	public function testWithoutAProviderNothingOpens(): void {
		$this->products();
		Payments::useProvider(null);
		$this->assertSame('PROVIDER_NOT_READY', PaymentApi::handle('pay_order', 5, ['kind' => 'renew', 'months' => 1, 'target_id' => 10, 'ip' => '203.0.113.4'], self::NOW)['error']);
	}

	public function testAServerWithStreamsCannotBecomeAPaymentNode(): void {
		$this->rDb->query('INSERT INTO `streams_servers` (`stream_id`, `server_id`) VALUES (1, 6)');
		$this->assertSame('payments_error_node_streams', PaymentNodes::set(6, true));
		$this->assertSame('payments_error_node', PaymentNodes::set(1, true), 'not MAIN');
		$this->assertSame([], PaymentNodes::candidates());
		$this->rDb->query('DELETE FROM `streams_servers`');
		$this->assertSame(['LB'], array_column(PaymentNodes::candidates(), 'server_name'));
		$this->assertNull(PaymentNodes::set(6, true));
		$this->assertSame(['Pay', 'LB'], array_column(PaymentNodes::all(), 'server_name'));
	}

	/** Viva as MAIN sees it: a fake transport, with the calls it got. */
	private function viva(array $rTransaction, array &$rCalls, int $rRefundStatus = 200): void {
		PaymentConfig::save(['viva_env' => 'demo', 'viva_client_id' => 'client.apps.vivapayments.com', 'viva_client_secret' => 'secret-123', 'viva_merchant_id' => '11111111-2222-3333-4444-555555555555', 'viva_api_key' => 'apikey', 'viva_source_code' => '1234']);
		Payments::useProvider(null);
		VivaProvider::useTransport(static function (string $rMethod, string $rUrl, array $rHeaders, ?string $rBody) use ($rTransaction, &$rCalls, $rRefundStatus): array {
			$rCalls[] = $rMethod . ' ' . $rUrl;
			if (str_ends_with($rUrl, '/connect/token')) {
				return [200, json_encode(['access_token' => 'tok', 'expires_in' => 3600])];
			}
			if ($rMethod === 'GET') {
				return [200, json_encode($rTransaction)];
			}
			return [$rRefundStatus, json_encode(['ErrorCode' => $rRefundStatus === 200 ? 0 : 403, 'StatusId' => 'F', 'ErrorText' => 'refused'])];
		});
	}

	public function testVivaConfirmsThePaymentToMainItself(): void {
		$this->products();
		[$rRef, $rCode] = $this->opened('renew', 1, 10);
		$rCalls = [];
		$rTx = '252b950e-27f2-4300-ada1-4dedd7c17904';
		$this->viva(['statusId' => 'F', 'amount' => 10.00, 'orderCode' => (int) $rCode, 'currencyCode' => '978', 'merchantTrns' => $rRef], $rCalls);
		$rOut = Payments::confirm(5, $rRef, $rTx, self::NOW + 60);
		$this->assertTrue($rOut['ok']);
		$this->assertSame(['POST https://demo-accounts.vivapayments.com/connect/token', 'GET https://demo-api.vivapayments.com/checkout/v2/transactions/' . $rTx], $rCalls);

		// Refunded: the renewal is taken back, as the line still has the expiry the order set.
		$rCalls = [];
		$this->viva([], $rCalls);
		[$rOk, $rNote] = Payments::refund($rRef, 1, self::NOW + 120);
		$this->assertTrue($rOk, $rNote);
		$this->assertStringContainsString('taken back', $rNote);
		$this->assertSame(['DELETE https://demo.vivapayments.com/api/transactions/' . $rTx . '/?amount=1000&sourceCode=1234'], $rCalls);
		$this->rDb->query('SELECT `exp_date` FROM `lines` WHERE `id` = 10');
		$this->assertSame(self::NOW + 86400 * 10, (int) $this->rDb->get_row()['exp_date']);
		$this->assertSame('refunded', Payments::order($rRef)['status']);
		$this->assertSame([false, 'payments_refund_not_paid'], Payments::refund($rRef, 1, self::NOW + 130), 'once only');
	}

	public function testVivaSayingNotFinishedOrAnotherOrderIsNoPayment(): void {
		$this->products();
		[$rRef, $rCode] = $this->opened('renew', 1, 10);
		$rTx = '252b950e-27f2-4300-ada1-4dedd7c17904';
		$rCalls = [];
		$this->viva(['statusId' => 'E', 'amount' => 10.00, 'orderCode' => (int) $rCode, 'currencyCode' => '978'], $rCalls);
		$this->assertSame('NOT_PAID', Payments::confirm(5, $rRef, $rTx, self::NOW)['reason']);
		$this->viva(['statusId' => 'F', 'amount' => 10.00, 'orderCode' => (int) $rCode, 'currencyCode' => '826'], $rCalls);
		$this->assertSame('MISMATCH', Payments::confirm(5, $rRef, $rTx, self::NOW)['reason'], 'pounds, not euros');
		[$rRef2, $rCode2] = $this->opened('renew', 1, 10);
		$this->viva(['statusId' => 'F', 'amount' => 10.00, 'orderCode' => (int) $rCode2, 'currencyCode' => '978', 'merchantTrns' => 'XD00000000000000000000'], $rCalls);
		$this->assertSame('MISMATCH', Payments::confirm(5, $rRef2, $rTx, self::NOW)['reason'], 'names another order');
		$this->assertSame(['ok' => false, 'status' => 'pending', 'reason' => 'NOT_PAID'], Payments::confirm(5, $this->opened('renew', 1, 10)[0], 'not-a-guid', self::NOW));
	}

	public function testARefusedRefundChangesNothing(): void {
		$this->products();
		[$rRef, $rCode] = $this->opened('renew', 1, 10);
		$rCalls = [];
		$this->viva(['statusId' => 'F', 'amount' => 10.00, 'orderCode' => (int) $rCode, 'currencyCode' => '978'], $rCalls);
		$this->assertTrue(Payments::confirm(5, $rRef, '252b950e-27f2-4300-ada1-4dedd7c17904', self::NOW)['ok']);
		$this->viva([], $rCalls, 403);
		[$rOk] = Payments::refund($rRef, 1, self::NOW + 10);
		$this->assertFalse($rOk);
		$this->assertSame('applied', Payments::order($rRef)['status']);
		$this->rDb->query('SELECT `exp_date` FROM `lines` WHERE `id` = 10');
		$this->assertSame((int) strtotime('+1 months', self::NOW + 86400 * 10), (int) $this->rDb->get_row()['exp_date']);
	}

	public function testSecretsAreNeverShownBack(): void {
		$this->assertNull(PaymentConfig::save(['viva_client_id' => 'client.apps.vivapayments.com', 'viva_client_secret' => 'secret-123', 'viva_api_key' => 'k3y-value']));
		$this->assertNull(PaymentConfig::save(['viva_client_secret' => '', 'viva_api_key' => '']), 'empty keeps them');
		$rPage = PaymentConfig::forPage();
		$this->assertTrue($rPage['viva_client_secret']);
		$this->assertTrue($rPage['viva_api_key']);
		$this->assertSame('client.apps.vivapayments.com', $rPage['viva_client_id']);
		$this->assertSame('secret-123', PaymentConfig::get('viva_client_secret'));
		$this->assertSame('viva_merchant_id', PaymentConfig::save(['viva_merchant_id' => 'not a guid']));
		$this->assertSame('demo', PaymentConfig::get('viva_env'));
	}
}
