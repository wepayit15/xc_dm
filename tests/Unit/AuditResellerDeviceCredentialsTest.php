<?php

use PHPUnit\Framework\TestCase;
use XcVm\Core\Config\ConstantsInitializer;
use XcVm\Domain\Bouquet\BouquetService;
use XcVm\Domain\Line\LineService;
use XcVm\Domain\User\ResellerAPI;
use XcVm\Domain\User\UserRepository;
use XcVm\Infrastructure\Database\DatabaseFactory;
use XcVm\Tests\Support\InstallSchema;

/**
 * A reseller edits the username and password of a MAG or Enigma device's line
 * under the group's "Change usernames" / "Change passwords", with the checks a
 * line has: the group's minimum length and a username no other line holds.
 * Without the permission, or with the fields left empty, the line keeps its
 * own. Until v077 the device forms showed them read-only and the save dropped
 * them whatever the group allowed.
 */
final class AuditResellerDeviceCredentialsTest extends TestCase {
	private const RESELLER = 5;

	private TestDb $rDb;

	/** @var array<class-string, mixed> */
	private array $rOwnDb = [];

	private mixed $rSettings;

	protected function setUp(): void {
		foreach (ConstantsInitializer::statuses() + ['SERVER_ID' => 1] as $rName => $rValue) {
			defined($rName) || define($rName, $rValue);
		}
		$this->rDb = new TestDb();
		foreach (['users', 'users_groups', 'users_packages', 'users_logs', 'users_credits_logs', 'lines', 'mag_devices', 'enigma2_devices', 'bouquets', 'signals'] as $rTable) {
			$this->rDb->exec(InstallSchema::table($rTable));
		}
		$this->rDb->exec(InstallSchema::migration('021_add_category_templates'));
		$this->rDb->exec(InstallSchema::migration('024_add_custom_data_to_lines'));
		$this->rDb->exec("INSERT INTO `users_groups` (`group_id`, `group_name`, `is_reseller`) VALUES (2, 'Resellers', 1)");
		$this->rDb->exec("INSERT INTO `users_packages` (`id`, `package_name`, `is_official`, `official_credits`, `official_duration`, `official_duration_in`, `groups`, `bouquets`, `output_formats`, `is_line`, `is_mag`, `is_e2`, `check_compatible`) VALUES (1, 'Month', 1, 10, 1, 'months', '[2]', '[]', '[1]', 1, 1, 1, 0)");
		$this->rDb->exec("INSERT INTO `users` (`id`, `username`, `member_group_id`, `credits`, `owner_id`, `override_packages`) VALUES (1, 'admin', 1, 0, 0, '[]'), (5, 'reseller', 2, 100, 0, '[]')");
		$this->rDb->exec("INSERT INTO `lines` (`id`, `member_id`, `username`, `password`, `exp_date`, `enabled`, `admin_enabled`, `bouquet`, `allowed_outputs`, `is_mag`, `is_e2`, `created_at`) VALUES (90, 1, 'taken1', 'secret', NULL, 1, 1, '[]', '[1]', 0, 0, 1700000000)");

		$GLOBALS['db'] = $this->rDb;
		DatabaseFactory::set($this->rDb);
		foreach ([BouquetService::class, LineService::class] as $rClass) {
			$rOwn = new ReflectionProperty($rClass, 'db');
			$this->rOwnDb[$rClass] = $rOwn->getValue();
			$rOwn->setValue(null, $this->rDb);
		}
		$this->rSettings = $GLOBALS['rSettings'] ?? null;
		$GLOBALS['rSettings'] = ['disable_trial' => 0];
		ResellerAPI::$rSettings = ['mag_default_type' => 0];
		ResellerAPI::$rUserInfo = UserRepository::getRegisteredUserById(self::RESELLER);
		$this->permissions(1, 1);
	}

	protected function tearDown(): void {
		foreach ($this->rOwnDb as $rClass => $rBefore) {
			(new ReflectionProperty($rClass, 'db'))->setValue(null, $rBefore);
		}
		DatabaseFactory::reset();
		ResellerAPI::$rUserInfo = [];
		ResellerAPI::$rPermissions = [];
		ResellerAPI::$rSettings = [];
		$GLOBALS['rSettings'] = $this->rSettings;
		unset($GLOBALS['db'], $GLOBALS['rUserInfo'], $GLOBALS['rPermissions']);
	}

	private function permissions(int $rUser, int $rPass): void {
		ResellerAPI::$rPermissions = [
			'create_line' => true, 'create_mag' => true, 'create_enigma' => true, 'all_reports' => [],
			'allow_change_username' => $rUser, 'allow_change_password' => $rPass, 'minimum_username_length' => 6, 'minimum_password_length' => 6,
			'allow_change_bouquets' => 0, 'allow_restrictions' => 0,
		];
		$GLOBALS['rUserInfo'] = ResellerAPI::$rUserInfo;
		$GLOBALS['rPermissions'] = ResellerAPI::$rPermissions;
	}

	/** A new MAG device of the reseller: [mag_id, line id]. */
	private function newMag(): array {
		$rResult = ResellerAPI::processMAG(['package' => 1, 'mac' => '00:1A:79:00:00:01', 'parent_password' => '0000', 'sn' => '', 'stb_type' => '', 'image_version' => '', 'hw_version' => '', 'device_id' => '', 'device_id2' => '', 'ver' => '', 'reseller_notes' => '']);
		$this->assertSame(STATUS_SUCCESS, $rResult['status']);
		$this->rDb->query('SELECT `mag_id`, `user_id` FROM `mag_devices`');
		$rRow = $this->rDb->get_row();
		return [(int) $rRow['mag_id'], (int) $rRow['user_id']];
	}

	private function editMag(int $rMag, array $rCredentials): array {
		return ResellerAPI::processMAG(['edit' => (string) $rMag, 'mac' => '00:1A:79:00:00:01', 'parent_password' => '0000', 'sn' => '', 'stb_type' => '', 'image_version' => '', 'hw_version' => '', 'device_id' => '', 'device_id2' => '', 'ver' => '', 'reseller_notes' => ''] + $rCredentials);
	}

	/** @return array{0: string, 1: string} the line's username and password */
	private function credentials(int $rLine): array {
		$this->rDb->query('SELECT `username`, `password` FROM `lines` WHERE `id` = ?', $rLine);
		$rRow = $this->rDb->get_row();
		return [(string) $rRow['username'], (string) $rRow['password']];
	}

	public function testAResellerWithThePermissionsChangesAMagDevicesCredentials(): void {
		[$rMag, $rLine] = $this->newMag();
		$this->assertSame(32, strlen($this->credentials($rLine)[0]), 'a new device still gets generated credentials');

		$rResult = $this->editMag($rMag, ['username' => 'mag-customer', 'password' => 'newpass1']);

		$this->assertSame(STATUS_SUCCESS, $rResult['status']);
		$this->assertSame(['mag-customer', 'newpass1'], $this->credentials($rLine));
	}

	public function testWithoutThePermissionsTheCredentialsAreKept(): void {
		[$rMag, $rLine] = $this->newMag();
		$rBefore = $this->credentials($rLine);
		$this->permissions(0, 0);

		$rResult = $this->editMag($rMag, ['username' => 'mag-customer', 'password' => 'newpass1']);

		$this->assertSame(STATUS_SUCCESS, $rResult['status']);
		$this->assertSame($rBefore, $this->credentials($rLine));
	}

	public function testEmptyFieldsKeepTheCredentials(): void {
		[$rMag, $rLine] = $this->newMag();
		$rBefore = $this->credentials($rLine);

		$this->assertSame(STATUS_SUCCESS, $this->editMag($rMag, ['username' => '', 'password' => ''])['status']);
		$this->assertSame($rBefore, $this->credentials($rLine));
	}

	public function testAUsernameAnotherLineHoldsIsRefused(): void {
		[$rMag, $rLine] = $this->newMag();
		$rBefore = $this->credentials($rLine);

		$this->assertSame(STATUS_EXISTS_USERNAME, $this->editMag($rMag, ['username' => 'taken1'])['status']);
		$this->assertSame($rBefore, $this->credentials($rLine));
	}

	public function testCredentialsShorterThanTheGroupsMinimumAreRefused(): void {
		[$rMag, $rLine] = $this->newMag();
		$rBefore = $this->credentials($rLine);

		$this->assertSame(STATUS_INVALID_USERNAME, $this->editMag($rMag, ['username' => 'abc'])['status']);
		$this->assertSame(STATUS_INVALID_PASSWORD, $this->editMag($rMag, ['password' => 'abc'])['status']);
		$this->assertSame(STATUS_INVALID_USERNAME, $this->editMag($rMag, ['username' => 'with/slash'])['status'], 'a playback address cannot carry a slash');
		$this->assertSame($rBefore, $this->credentials($rLine));
	}

	public function testAResellerChangesAnEnigmaDevicesCredentials(): void {
		$rEnigma = ['mac' => '00:1A:79:00:00:02', 'modem_mac' => '', 'local_ip' => '', 'enigma_version' => '', 'cpu' => '', 'lversion' => '', 'token' => '', 'reseller_notes' => ''];
		$this->assertSame(STATUS_SUCCESS, ResellerAPI::processEnigma(['package' => 1] + $rEnigma)['status']);
		$this->rDb->query('SELECT `device_id`, `user_id` FROM `enigma2_devices`');
		$rRow = $this->rDb->get_row();

		$rResult = ResellerAPI::processEnigma(['edit' => (string) $rRow['device_id'], 'username' => 'e2-customer', 'password' => 'newpass2'] + $rEnigma);

		$this->assertSame(STATUS_SUCCESS, $rResult['status']);
		$this->assertSame(['e2-customer', 'newpass2'], $this->credentials((int) $rRow['user_id']));
	}
}
