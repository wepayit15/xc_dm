<?php

use PHPUnit\Framework\TestCase;
use XcVm\Domain\Security\AdminLoginAlert;
use XcVm\Domain\Security\LoginGuard;
use XcVm\Domain\Security\PasswordPolicy;
use XcVm\Infrastructure\Database\DatabaseFactory;
use XcVm\Tests\Support\InstallSchema;

/**
 * v083: the line-login guard, the strong password rule and the admin login
 * alerts.
 */
final class LoginGuardAndPasswordPolicyTest extends TestCase {
	private const NOW = 1800000000;

	private string $rDir;

	protected function setUp(): void {
		$this->rDir = sys_get_temp_dir() . '/xcdm-guard-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '/';
		mkdir($this->rDir, 0700, true);
		LoginGuard::useDir($this->rDir . 'guard/');
		AdminLoginAlert::useDir($this->rDir . 'admin/');
	}

	protected function tearDown(): void {
		LoginGuard::useDir(null);
		AdminLoginAlert::useDir(null);
		DatabaseFactory::reset();
		exec('rm -rf ' . escapeshellarg($this->rDir));
	}

	private function on(array $rMore = []): array {
		return array_merge(['login_guard' => 1, 'login_guard_attempts' => 5, 'login_guard_minutes' => 60, 'live_streaming_pass' => 'k'], $rMore);
	}

	public function testOffByDefaultAndNothingIsKept(): void {
		$this->assertFalse(LoginGuard::wrong([], '203.0.113.9', 'a', 'b', self::NOW));
		$this->assertFalse(LoginGuard::refuse([], ['id' => 1], '203.0.113.9', self::NOW));
		$this->assertDirectoryDoesNotExist($this->rDir . 'guard/');
	}

	public function testAGuesserIsRefusedEvenWithTheRightLogin(): void {
		$rIP = '203.0.113.9';
		for ($i = 1; $i <= 4; $i++) {
			$this->assertFalse(LoginGuard::wrong($this->on(), $rIP, 'user' . $i, 'pw', self::NOW + $i));
		}
		$this->assertFalse(LoginGuard::refuse($this->on(), ['id' => 77], '198.51.100.4', self::NOW + 5), 'another address is not touched');
		$this->assertTrue(LoginGuard::wrong($this->on(), $rIP, 'user5', 'pw', self::NOW + 5));
		$this->assertTrue(LoginGuard::refuse($this->on(), ['id' => 42], $rIP, self::NOW + 6));
		// After the minutes it is let in again.
		$this->assertFalse(LoginGuard::refuse($this->on(), ['id' => 42], $rIP, self::NOW + 5 + 3601));
	}

	public function testTheSamePairAgainCountsOnce(): void {
		for ($i = 0; $i < 20; $i++) {
			$this->assertFalse(LoginGuard::wrong($this->on(), '203.0.113.9', 'john', 'oldpass', self::NOW + $i));
		}
		$this->assertFalse(LoginGuard::wrong($this->on(), '203.0.113.9', 'JOHN ', 'oldpass', self::NOW + 30));
	}

	public function testAnAddressTheLineUsedBeforeIsNeverRefused(): void {
		$rIP = '203.0.113.20';
		$this->assertFalse(LoginGuard::refuse($this->on(), ['id' => 5], $rIP, self::NOW));
		for ($i = 1; $i <= 6; $i++) {
			LoginGuard::wrong($this->on(), $rIP, 'guess' . $i, 'x', self::NOW + $i);
		}
		$this->assertTrue(LoginGuard::isGuesser($this->on(), $rIP, self::NOW + 10));
		$this->assertFalse(LoginGuard::refuse($this->on(), ['id' => 5], $rIP, self::NOW + 10), 'line 5 logged in from here before');
		$this->assertTrue(LoginGuard::refuse($this->on(), ['id' => 6], $rIP, self::NOW + 10));
	}

	public function testOldWrongLoginsDropOutOfTheCount(): void {
		$rIP = '203.0.113.30';
		for ($i = 1; $i <= 4; $i++) {
			LoginGuard::wrong($this->on(['login_guard_minutes' => 10]), $rIP, 'u' . $i, 'p', self::NOW);
		}
		$this->assertFalse(LoginGuard::wrong($this->on(['login_guard_minutes' => 10]), $rIP, 'u5', 'p', self::NOW + 601));
	}

	public function testSettingsAreClamped(): void {
		$this->assertSame([5, 60], LoginGuard::limits([]));
		$this->assertSame([2, 5], LoginGuard::limits(['login_guard_attempts' => 1, 'login_guard_minutes' => 2]));
		$this->assertSame([50, 1440], LoginGuard::limits(['login_guard_attempts' => 999, 'login_guard_minutes' => 99999]));
		$this->assertSame(10, PasswordPolicy::length([]));
		$this->assertSame(8, PasswordPolicy::length(['strong_password_length' => 3]));
		$this->assertSame(32, PasswordPolicy::length(['strong_password_length' => 64]));
	}

	public function testPasswordRule(): void {
		$this->assertSame('shorter than 10 characters', PasswordPolicy::problem('ab12cd34', 'john', 10));
		$this->assertSame('not letters and digits mixed', PasswordPolicy::problem('1234567890', 'john', 10));
		$this->assertSame('not letters and digits mixed', PasswordPolicy::problem('abcdefghijk', 'john', 10));
		$this->assertSame('contains the username', PasswordPolicy::problem('john2024abc', 'John', 10));
		$this->assertSame('a common password', PasswordPolicy::problem('password1234', 'john', 10));
		$this->assertSame('a common password', PasswordPolicy::problem('Iptv12345678', 'john', 10));
		$this->assertSame('a common password', PasswordPolicy::problem('qwerty123456', 'john', 10));
		$this->assertNull(PasswordPolicy::problem('k7Hq2mXp9a', 'john', 10));
	}

	public function testAKeptPasswordIsAllowedAndTheRuleCanBeOff(): void {
		$rOn = ['strong_passwords' => 1];
		$this->assertTrue(PasswordPolicy::allowed([], '1234', 'john'));
		$this->assertFalse(PasswordPolicy::allowed($rOn, '1234', 'john'));
		$this->assertTrue(PasswordPolicy::allowed($rOn, '1234', 'john', '1234'), 'unchanged: kept');
		$this->assertFalse(PasswordPolicy::allowed($rOn, '12345', 'john', '1234'));
	}

	public function testGeneratedPasswordsMeetTheRule(): void {
		$rOn = ['strong_passwords' => 1, 'strong_password_length' => 14];
		for ($i = 0; $i < 300; $i++) {
			$rPass = PasswordPolicy::generate($rOn);
			$this->assertSame(14, strlen($rPass));
			$this->assertNull(PasswordPolicy::problem($rPass, 'someuser', 14));
		}
		$this->assertSame(32, strlen(PasswordPolicy::generate($rOn, 32)));
		$this->assertSame(10, strlen(PasswordPolicy::generate([])));
	}

	public function testWeakLinesAreListed(): void {
		$rLines = [
			['id' => 1, 'username' => 'anna', 'password' => '12345678'],
			['id' => 2, 'username' => 'bob', 'password' => 'Xk29fhq7Lp'],
			['id' => 3, 'username' => 'carl', 'password' => 'carl123456'],
		];
		$this->assertSame([
			['id' => 1, 'username' => 'anna', 'reason' => 'shorter than 10 characters'],
			['id' => 3, 'username' => 'carl', 'reason' => 'contains the username'],
		], PasswordPolicy::weakLines($rLines, 10));
	}

	public function testAdminNetworks(): void {
		$this->assertSame('203.0.113.0/24', AdminLoginAlert::network('203.0.113.77'));
		$this->assertSame('2001:0db8:0001::/48', AdminLoginAlert::network('2001:db8:1:2::5'));
		$this->assertNull(AdminLoginAlert::network('nope'));
	}

	public function testAnAdminLoginIsToldOncePerNewNetwork(): void {
		$rDb = new TestDb();
		$rDb->exec(InstallSchema::table('login_logs'));
		DatabaseFactory::set($rDb);
		$rDb->query("INSERT INTO `login_logs` (`type`, `user_id`, `status`, `login_ip`, `date`) VALUES ('ADMIN', 1, 'SUCCESS', '198.51.100.10', ?)", self::NOW - 86400);
		$rUser = ['id' => 1, 'username' => 'sathobby'];

		$this->assertNull(AdminLoginAlert::accepted($rUser, '198.51.100.99', self::NOW, false), 'same /24 as an earlier login');
		$rText = AdminLoginAlert::accepted($rUser, '203.0.113.5', self::NOW, false);
		$this->assertStringContainsString('sathobby logged in to the admin panel from 203.0.113.5', (string) $rText);
		$this->assertNull(AdminLoginAlert::accepted($rUser, '203.0.113.6', self::NOW + 60, false), 'remembered');
		$this->assertNotNull(AdminLoginAlert::accepted($rUser, '203.0.113.6', self::NOW + 91 * 86400, false), 'forgotten after 90 days');
	}

	public function testWrongAdminLoginsAreToldGroupedAndRarely(): void {
		$rDb = new TestDb();
		$rDb->exec(InstallSchema::table('login_logs'));
		DatabaseFactory::set($rDb);
		for ($i = 0; $i < 4; $i++) {
			$rDb->query("INSERT INTO `login_logs` (`type`, `user_id`, `status`, `login_ip`, `date`) VALUES ('ADMIN', 0, 'INVALID_LOGIN', '203.0.113.50', ?)", self::NOW - 60);
		}
		$this->assertNull(AdminLoginAlert::failed(self::NOW, false), 'four is not enough');
		$rDb->query("INSERT INTO `login_logs` (`type`, `user_id`, `status`, `login_ip`, `date`) VALUES ('ADMIN', 0, 'INVALID_LOGIN', '198.51.100.3', ?)", self::NOW - 30);
		$this->assertSame('5 wrong admin logins in the last 15 minutes from 2 addresses: 203.0.113.50 ×4, 198.51.100.3 ×1.', AdminLoginAlert::failed(self::NOW, false));
		$this->assertNull(AdminLoginAlert::failed(self::NOW + 60, false), 'once in 15 minutes');
	}
}
