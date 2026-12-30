<?php

use PHPUnit\Framework\TestCase;
use XcVm\Core\Auth\Authenticator;
use XcVm\Core\Config\SettingsManager;
use XcVm\Domain\Payment\PaymentApi;
use XcVm\Domain\Payment\PaymentNodes;
use XcVm\Domain\Payment\PaymentProvider;
use XcVm\Domain\Payment\Payments;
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
		foreach (['payment_products', 'payment_orders', 'users_packages', 'lines', 'users', 'users_groups', 'servers', 'users_credits_logs', 'streams_servers', 'cluster_nodes'] as $rTable) {
			$this->rDb->exec(InstallSchema::table($rTable));
		}
		DatabaseFactory::set($this->rDb);
		SettingsManager::set(['payments_enabled' => 1, 'payments_currency' => 'EUR']);
		$this->rDir = sys_get_temp_dir() . '/xcdm-pay-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '/';
		PaymentApi::useDir($this->rDir);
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
		PaymentApi::useDir(null);
		DatabaseFactory::reset();
		exec('rm -rf ' . escapeshellarg($this->rDir));
	}

	private function products(): void {
		$this->assertSame([true, null], Payments::saveProduct(['kind' => 'renew', 'package_id' => 1, 'price' => '10', 'enabled' => 1]));
		$this->assertSame([true, null], Payments::saveProduct(['kind' => 'credits', 'credits' => 50, 'price' => '40,50', 'enabled' => 1]));
	}

	public function testProductsAreCheckedAndSoldAtMainsPrice(): void {
		$this->assertSame([false, 'payments_error_price'], Payments::saveProduct(['kind' => 'renew', 'package_id' => 1, 'price' => 'free']));
		$this->assertSame([false, 'payments_error_package'], Payments::saveProduct(['kind' => 'renew', 'package_id' => 3, 'price' => '5']));
		$this->assertSame([false, 'payments_error_credits'], Payments::saveProduct(['kind' => 'credits', 'credits' => 0, 'price' => '5']));
		$this->products();
		$this->assertSame([false, 'payments_error_duplicate'], Payments::saveProduct(['kind' => 'renew', 'package_id' => 1, 'price' => '12']));
		$rCat = Payments::catalogue();
		$this->assertSame('EUR', $rCat['currency']);
		$this->assertSame([['TSN 1 MONTH', 1000, '1 months'], ['50 credits', 4050, null]], array_map(static fn(array $rP): array => [$rP['name'], $rP['price_cents'], $rP['duration']], $rCat['products']));
		$this->assertSame(1250, Payments::cents('12.5'));
		$this->assertNull(Payments::cents('-3'));
	}

	public function testOnlyAPaymentNodeIsAnswered(): void {
		$this->products();
		$this->assertSame(['ok' => false, 'error' => 'NOT_PAYMENT_NODE'], PaymentApi::handle('pay_catalogue', 6, [], self::NOW));
		$this->assertTrue(PaymentApi::handle('pay_catalogue', 5, [], self::NOW)['ok']);
		SettingsManager::set(['payments_enabled' => 0]);
		$this->assertSame(['ok' => false, 'error' => 'DISABLED'], PaymentApi::handle('pay_catalogue', 5, [], self::NOW));
	}

	public function testALineLogsInAndSeesItsRenewal(): void {
		$this->products();
		$rOut = PaymentApi::handle('pay_login', 5, ['who' => 'line', 'username' => 'anna', 'password' => 'Secret123x', 'ip' => '203.0.113.4'], self::NOW);
		$this->assertTrue($rOut['ok']);
		$this->assertSame(['id' => 10, 'username' => 'anna', 'exp_date' => self::NOW + 86400 * 10, 'trial' => false, 'renewable' => true, 'product' => ['id' => 1, 'name' => 'TSN 1 MONTH', 'price_cents' => 1000, 'duration' => '1 months']], $rOut['line']);
		$this->assertArrayNotHasKey('password', $rOut['line']);
		// A banned line and a line whose package is not for sale cannot renew here.
		$this->assertFalse(PaymentApi::handle('pay_login', 5, ['who' => 'line', 'username' => 'bob', 'password' => 'Other456yy', 'ip' => '203.0.113.4'], self::NOW)['line']['renewable']);
		$this->assertFalse(PaymentApi::handle('pay_login', 5, ['who' => 'line', 'username' => 'carl', 'password' => 'Carl789zzz', 'ip' => '203.0.113.4'], self::NOW)['line']['renewable']);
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
		$rOpen = PaymentApi::handle('pay_order', 5, ['kind' => 'renew', 'product_id' => 1, 'target_id' => 10, 'ip' => '203.0.113.4'], self::NOW);
		$this->assertTrue($rOpen['ok']);
		$this->assertSame(1000, $rOpen['amount_cents']);
		$this->assertSame('EUR', $rOpen['currency']);
		$this->assertStringStartsWith('https://pay.example/checkout/XD', $rOpen['checkout_url']);
		$rRef = $rOpen['order_ref'];
		$rProviderRef = 'V' . substr($rRef, 2, 8);

		// Not paid yet: nothing happens.
		$this->assertSame('NOT_PAID', PaymentApi::handle('pay_confirm', 5, ['order_ref' => $rRef, 'transaction' => 'tx-000001'], self::NOW + 60)['error']);
		self::$rPaid['tx-000001'] = ['paid' => true, 'provider_ref' => $rProviderRef, 'amount_cents' => 1000, 'currency' => 'EUR'];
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
		$rRef = Payments::open(5, 'renew', 1, 10, '203.0.113.4', self::NOW)['order_ref'];
		self::$rPaid['tx-000002'] = ['paid' => true, 'provider_ref' => 'V' . substr($rRef, 2, 8), 'amount_cents' => 1000, 'currency' => 'EUR'];
		$this->assertSame((int) strtotime('+1 months', self::NOW), Payments::confirm(5, $rRef, 'tx-000002', self::NOW)['exp_date']);
	}

	public function testAWrongAmountOrAnotherOrdersPaymentIsRefused(): void {
		$this->products();
		$rRef = Payments::open(5, 'renew', 1, 10, '203.0.113.4', self::NOW)['order_ref'];
		self::$rPaid['tx-cheap01'] = ['paid' => true, 'provider_ref' => 'V' . substr($rRef, 2, 8), 'amount_cents' => 100, 'currency' => 'EUR'];
		$this->assertSame(['ok' => false, 'status' => 'failed', 'error' => 'MISMATCH'], PaymentApi::handle('pay_confirm', 5, ['order_ref' => $rRef, 'transaction' => 'tx-cheap01'], self::NOW));

		$rRef2 = Payments::open(5, 'renew', 1, 10, '203.0.113.4', self::NOW)['order_ref'];
		self::$rPaid['tx-other01'] = ['paid' => true, 'provider_ref' => 'Vsomeoneelse', 'amount_cents' => 1000, 'currency' => 'EUR'];
		$this->assertSame('MISMATCH', PaymentApi::handle('pay_confirm', 5, ['order_ref' => $rRef2, 'transaction' => 'tx-other01'], self::NOW)['error']);
		$this->rDb->query('SELECT `exp_date` FROM `lines` WHERE `id` = 10');
		$this->assertSame(self::NOW + 86400 * 10, (int) $this->rDb->get_row()['exp_date'], 'the line is not renewed');
	}

	public function testOneTransactionPaysOneOrder(): void {
		$this->products();
		$rA = Payments::open(5, 'renew', 1, 10, '203.0.113.4', self::NOW)['order_ref'];
		$rB = Payments::open(5, 'renew', 1, 10, '203.0.113.4', self::NOW)['order_ref'];
		self::$rPaid['tx-shared1'] = ['paid' => true, 'provider_ref' => 'V' . substr($rA, 2, 8), 'amount_cents' => 1000, 'currency' => 'EUR'];
		$this->assertTrue(Payments::confirm(5, $rA, 'tx-shared1', self::NOW)['ok']);
		self::$rPaid['tx-shared1']['provider_ref'] = 'V' . substr($rB, 2, 8);
		$this->assertSame('MISMATCH', Payments::confirm(5, $rB, 'tx-shared1', self::NOW)['reason']);
	}

	public function testAnOrderNeedsTheLinesOwnPackage(): void {
		$this->products();
		Payments::saveProduct(['kind' => 'renew', 'package_id' => 2, 'price' => '25', 'enabled' => 1]);
		$this->assertSame('NOT_RENEWABLE', PaymentApi::handle('pay_order', 5, ['kind' => 'renew', 'product_id' => 3, 'target_id' => 10, 'ip' => '203.0.113.4'], self::NOW)['error']);
		$this->assertSame('NO_PRODUCT', PaymentApi::handle('pay_order', 5, ['kind' => 'credits', 'product_id' => 1, 'target_id' => 4, 'ip' => '203.0.113.4'], self::NOW)['error']);
		$this->assertSame('BAD_REQUEST', PaymentApi::handle('pay_order', 5, ['kind' => 'renew', 'product_id' => '1', 'target_id' => 10, 'ip' => '203.0.113.4', 'amount_cents' => 1], self::NOW)['error']);
	}

	public function testResellerCreditsArePaidOnce(): void {
		$this->products();
		$rOpen = PaymentApi::handle('pay_order', 5, ['kind' => 'credits', 'product_id' => 2, 'target_id' => 4, 'ip' => '203.0.113.4'], self::NOW);
		$this->assertSame(4050, $rOpen['amount_cents']);
		self::$rPaid['tx-credit1'] = ['paid' => true, 'provider_ref' => 'V' . substr($rOpen['order_ref'], 2, 8), 'amount_cents' => 4050, 'currency' => 'EUR'];
		$this->assertTrue(Payments::confirm(5, $rOpen['order_ref'], 'tx-credit1', self::NOW)['ok']);
		$this->assertTrue(Payments::confirm(5, $rOpen['order_ref'], 'tx-credit1', self::NOW + 5)['ok']);
		$this->rDb->query('SELECT `credits` FROM `users` WHERE `id` = 4');
		$this->assertEquals(55, (float) $this->rDb->get_row()['credits']);
		$this->rDb->query('SELECT COUNT(*) AS `n` FROM `users_credits_logs` WHERE `target_id` = 4');
		$this->assertSame(1, (int) $this->rDb->get_row()['n']);
		$this->assertSame('NOT_A_RESELLER', Payments::open(5, 'credits', 2, 1, '203.0.113.4', self::NOW)['reason'], 'an admin account buys no credits');
	}

	public function testWithoutAProviderNothingOpens(): void {
		$this->products();
		Payments::useProvider(null);
		$this->assertSame('PROVIDER_NOT_READY', PaymentApi::handle('pay_order', 5, ['kind' => 'renew', 'product_id' => 1, 'target_id' => 10, 'ip' => '203.0.113.4'], self::NOW)['error']);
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
}
