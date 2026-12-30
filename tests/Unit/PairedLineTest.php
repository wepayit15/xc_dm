<?php

use PHPUnit\Framework\TestCase;
use XcVm\Core\Config\SettingsManager;
use XcVm\Domain\Device\PairedLine;
use XcVm\Infrastructure\Database\DatabaseFactory;
use XcVm\Tests\Support\InstallSchema;

/**
 * v087: the app line made with a MAG or Enigma2 device (PairedLine).
 */
final class PairedLineTest extends TestCase {
	private TestDb $rDb;

	protected function setUp(): void {
		$this->rDb = new TestDb();
		$this->rDb->exec(InstallSchema::table('lines'));
		DatabaseFactory::set($this->rDb);
		SettingsManager::set(['strong_passwords' => 0]);
		$this->rDb->query("INSERT INTO `lines` (`id`, `username`, `password`) VALUES (1, 'taken', 'whatever1')");
	}

	protected function tearDown(): void {
		DatabaseFactory::reset();
	}

	public function testOnlyWhenAskedFor(): void {
		$this->assertFalse(PairedLine::wanted([]));
		$this->assertFalse(PairedLine::wanted(['create_app_line' => '']));
		$this->assertTrue(PairedLine::wanted(['create_app_line' => '1']));
	}

	public function testEmptyCredentialsAreMade(): void {
		[$rBad, $rUser, $rPass] = PairedLine::credentials([]);
		$this->assertNull($rBad);
		$this->assertMatchesRegularExpression('/^[a-z0-9]{10}$/', $rUser);
		$this->assertSame(10, strlen($rPass));
		$this->assertMatchesRegularExpression('/[A-Za-z]/', $rPass);
		$this->assertMatchesRegularExpression('/\d/', $rPass);
	}

	public function testTypedCredentialsAreChecked(): void {
		$this->assertSame([null, 'joe123', 'Pass1234x'], PairedLine::credentials(['app_username' => ' joe123 ', 'app_password' => 'Pass1234x']));
		$this->assertSame(STATUS_EXISTS_USERNAME, PairedLine::credentials(['app_username' => 'taken'])[0]);
		$this->assertSame(STATUS_INVALID_USERNAME, PairedLine::credentials(['app_username' => 'a/b'])[0]);
		$this->assertSame(STATUS_INVALID_PASSWORD, PairedLine::credentials(['app_username' => 'joe123', 'app_password' => 'a/b'])[0]);
		$this->assertSame(STATUS_INVALID_USERNAME, PairedLine::credentials(['app_username' => 'ab'], 4)[0], "the reseller group's minimum");
		SettingsManager::set(['strong_passwords' => 1, 'strong_password_length' => 10]);
		$this->assertSame(STATUS_INVALID_PASSWORD, PairedLine::credentials(['app_username' => 'joe123', 'app_password' => '12345678'])[0], 'the strong-password rule');
		$this->assertSame(10, strlen(PairedLine::credentials(['app_username' => 'joe123'])[2]));
	}

	public function testTheAppLineIsACopyOfTheDevicesLine(): void {
		$rDevice = ['id' => 50, 'member_id' => 7, 'username' => str_repeat('x', 32), 'password' => str_repeat('y', 32), 'exp_date' => 1900000000, 'bouquet' => '[1,2,3]', 'package_id' => 2, 'max_connections' => 1, 'is_mag' => 1, 'is_e2' => 0, 'pair_id' => 9, 'play_token' => 'tok', 'forced_country' => 'MT', 'card_amount_cents' => 700, 'card_period' => 'month', 'enabled' => 1, 'admin_enabled' => 1];
		$rID = PairedLine::create($rDevice, 'joe123', 'Pass1234x', 1800000000);
		$this->assertNotNull($rID);
		$this->assertNotSame(50, $rID);
		$this->rDb->query('SELECT * FROM `lines` WHERE `id` = ?', $rID);
		$rLine = $this->rDb->get_row();
		$this->assertSame('joe123', $rLine['username']);
		$this->assertSame('Pass1234x', $rLine['password']);
		$this->assertSame(0, (int) $rLine['is_mag'], 'an ordinary line');
		$this->assertNull($rLine['pair_id']);
		$this->assertSame('', (string) ($rLine['play_token'] ?? ''));
		foreach (['member_id' => 7, 'exp_date' => 1900000000, 'package_id' => 2, 'max_connections' => 1, 'card_amount_cents' => 700] as $rCol => $rValue) {
			$this->assertSame($rValue, (int) $rLine[$rCol], $rCol);
		}
		$this->assertSame('[1,2,3]', $rLine['bouquet']);
		$this->assertSame('MT', $rLine['forced_country']);
		$this->assertSame(1800000000, (int) $rLine['created_at']);

		PairedLine::discard($rID);
		$this->rDb->query('SELECT COUNT(*) AS `n` FROM `lines` WHERE `id` = ?', $rID);
		$this->assertSame(0, (int) $this->rDb->get_row()['n']);
	}
}
