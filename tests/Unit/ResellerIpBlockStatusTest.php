<?php

use PHPUnit\Framework\TestCase;
use XcVm\Domain\Security\IpBlockStatus;
use XcVm\Infrastructure\Database\DatabaseFactory;
use XcVm\Tests\Support\InstallSchema;

/**
 * v081: a reseller checks one address against Blocked IPs and asks the admin
 * to unblock it (IpBlockStatus), and the event rule it is sent on.
 */
final class ResellerIpBlockStatusTest extends TestCase {
	private const NOW = 1800000000;

	private string $rDir;

	private TestDb $rDb;

	/** @var list<array{0: string, 1: string, 2: string}> */
	private array $rSent = [];

	protected function setUp(): void {
		$this->rDir = sys_get_temp_dir() . '/xcvm-unblock-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '/';
		$this->rDb = new TestDb();
		$this->rDb->exec(InstallSchema::table('blocked_ips'));
		DatabaseFactory::set($this->rDb);
		$this->rDb->query('INSERT INTO `blocked_ips` (`ip`, `notes`, `date`) VALUES (?, ?, ?)', '203.0.113.7', 'BRUTEFORCE USER ATTACK', self::NOW - 600);
		$this->rDb->query('INSERT INTO `blocked_ips` (`ip`, `notes`, `date`) VALUES (?, ?, ?)', '203.0.113.8', 'reseller X sharing, do not lift', self::NOW - 60);
	}

	protected function tearDown(): void {
		DatabaseFactory::reset();
		exec('rm -rf ' . escapeshellarg($this->rDir));
	}

	private function send(): callable {
		return function (string $rRule, string $rTitle, string $rText, int $rNow): array {
			$this->rSent[] = [$rRule, $rTitle, $rText];
			return ['Status' => 'ok'];
		};
	}

	public function testStatusOfOneAddress(): void {
		$this->assertSame(['ip' => '203.0.113.7', 'blocked' => true, 'since' => self::NOW - 600, 'reason' => 'Too many wrong line logins'], IpBlockStatus::of(' 203.0.113.7 '));
		$this->assertSame(['ip' => '198.51.100.1', 'blocked' => false, 'since' => null, 'reason' => null], IpBlockStatus::of('198.51.100.1'));
		$this->assertNull(IpBlockStatus::of('not an ip'));
		$this->assertNull(IpBlockStatus::of("203.0.113.7' OR '1'='1"));
	}

	public function testTheAdminsOwnNotesStayHidden(): void {
		$this->assertSame('Blocked by the administrator', IpBlockStatus::of('203.0.113.8')['reason']);
		$this->assertSame('Too many wrong MAG device logins', IpBlockStatus::reason('BRUTEFORCE MAC ATTACK'));
		$this->assertSame('Too many requests in a short time', IpBlockStatus::reason('FLOOD ATTACK'));
	}

	public function testARequestGoesToTheAdminWithTheResellerAndTheNote(): void {
		$rReseller = ['id' => 4, 'username' => 'resel1'];
		$this->assertSame('sent', IpBlockStatus::requestUnblock($rReseller, '203.0.113.7', "  customer   John,\nnew router ", self::NOW, $this->rDir, $this->send()));
		$this->assertSame('unblock_request', $this->rSent[0][0]);
		$this->assertSame('Unblock request: 203.0.113.7', $this->rSent[0][1]);
		$this->assertStringContainsString('Reseller resel1 asks to unblock 203.0.113.7.', $this->rSent[0][2]);
		$this->assertStringContainsString('Too many wrong line logins', $this->rSent[0][2]);
		$this->assertStringContainsString('Note: customer John, new router', $this->rSent[0][2]);
	}

	public function testRequestsAreLimited(): void {
		$rReseller = ['id' => 4, 'username' => 'resel1'];
		$this->assertSame('not_blocked', IpBlockStatus::requestUnblock($rReseller, '198.51.100.1', '', self::NOW, $this->rDir, $this->send()));
		$this->assertSame('invalid', IpBlockStatus::requestUnblock($rReseller, 'x', '', self::NOW, $this->rDir, $this->send()));
		$this->assertSame('sent', IpBlockStatus::requestUnblock($rReseller, '203.0.113.7', '', self::NOW, $this->rDir, $this->send()));
		$this->assertSame('too_soon', IpBlockStatus::requestUnblock(['id' => 5, 'username' => 'other'], '203.0.113.7', '', self::NOW + 3599, $this->rDir, $this->send()), 'an address once an hour, whoever asks');
		$this->assertSame('sent', IpBlockStatus::requestUnblock($rReseller, '203.0.113.7', '', self::NOW + 3600, $this->rDir, $this->send()));

		for ($i = 2; $i < IpBlockStatus::PER_RESELLER_DAY; $i++) {
			$this->assertSame('sent', IpBlockStatus::requestUnblock($rReseller, '203.0.113.7', '', self::NOW + 3600 * $i, $this->rDir, $this->send()));
		}
		$this->assertSame('limit', IpBlockStatus::requestUnblock($rReseller, '203.0.113.8', '', self::NOW + 3600 * 20, $this->rDir, $this->send()), '20 a day per reseller');
		$this->assertSame('sent', IpBlockStatus::requestUnblock($rReseller, '203.0.113.8', '', self::NOW + 86400 + 1, $this->rDir, $this->send()), 'the day moves on');
		$this->assertCount(21, $this->rSent);
	}

	public function testOffOrUndeliveredIsSaidAndNotCounted(): void {
		$rReseller = ['id' => 4, 'username' => 'resel1'];
		$this->assertSame('off', IpBlockStatus::requestUnblock($rReseller, '203.0.113.7', '', self::NOW, $this->rDir, static fn(): ?array => null));
		$this->assertSame('failed', IpBlockStatus::requestUnblock($rReseller, '203.0.113.7', '', self::NOW, $this->rDir, static fn(): array => ['Status' => 'Telegram answered HTTP 502']));
		$this->assertSame('failed', IpBlockStatus::requestUnblock($rReseller, '203.0.113.7', '', self::NOW, $this->rDir, static fn(): array => []), 'no channel enabled');
		$this->assertSame('sent', IpBlockStatus::requestUnblock($rReseller, '203.0.113.7', '', self::NOW, $this->rDir, $this->send()), 'a request that did not go is not counted');
	}

	public function testTheRuleIsAnEventOnByDefault(): void {
		$this->assertSame(['A reseller asks to unblock an address', null, 0, 1], \XcVm\Domain\Alert\Alerts::RULES['unblock_request']);
		$this->assertContains('unblock_request', \XcVm\Domain\Alert\Alerts::EVENTS);
	}
}
