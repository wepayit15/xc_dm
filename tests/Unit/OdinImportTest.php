<?php

use PHPUnit\Framework\TestCase;
use XcVm\Domain\Import\OdinImport;

/**
 * XC_DM v094 — Import from Odin (Domain\Import\OdinImport): which tables a
 * choice of groups migrates, the stream types left out, the upload in pieces,
 * and the steps after the copy (streams on MAIN, on demand, bouquets tidied).
 */
final class OdinImportTest extends TestCase {
	private string $rDir;

	protected function setUp(): void {
		$this->rDir = sys_get_temp_dir() . '/xcvm-odin-import-' . bin2hex(random_bytes(4)) . '/';
		OdinImport::$dirOverride = $this->rDir;
	}

	protected function tearDown(): void {
		OdinImport::$dirOverride = null;
		foreach (glob($this->rDir . '{,.}*', GLOB_BRACE) ?: [] as $rFile) {
			if (is_file($rFile)) {
				unlink($rFile);
			}
		}
		@rmdir($this->rDir);
	}

	public function testDevicesBringTheirLinesAndUnknownGroupsAreDropped(): void {
		$this->assertSame(['lines', 'devices'], OdinImport::withNeeds(['devices', 'nonsense']));
		$this->assertSame(['resellers', 'live'], OdinImport::withNeeds(['live', 'resellers']), 'in the page\'s order');
	}

	public function testOdinsServersAreNeverMigrated(): void {
		$rAll = OdinImport::tablesFor(array_keys(OdinImport::GROUPS));

		$this->assertNotContains('streaming_servers', $rAll);
		$this->assertNotContains('servers', $rAll);
		$this->assertSame(count($rAll), count(array_unique($rAll)), 'each table once');
		$this->assertSame(['users', 'user_output', 'mag_devices', 'enigma2_devices'], OdinImport::tablesFor(OdinImport::withNeeds(['devices'])));
	}

	public function testStreamTypesNotChosenAreLeftOut(): void {
		$this->assertSame([], OdinImport::unwantedTypes(['lines']), 'no stream group: no stream tables at all');
		$this->assertSame([2, 5], OdinImport::unwantedTypes(['live']));
		$this->assertSame([1, 3, 4], OdinImport::unwantedTypes(['films', 'series']));
		$this->assertSame([], OdinImport::unwantedTypes(['live', 'films', 'series']));
	}

	public function testOptionsTakeTheirDefaultsWhenNotSent(): void {
		$this->assertSame(['live_on_demand' => true, 'keep_settings' => true, 'keep_admins' => true], OdinImport::options([]));
		$this->assertSame(['live_on_demand' => false, 'keep_settings' => true, 'keep_admins' => false], OdinImport::options(['live_on_demand' => '', 'keep_admins' => false, 'other' => 1]));
	}

	public function testOnlyPlainBackupNamesAreAccepted(): void {
		$this->assertSame('backup_2026-12-31_07_13_51.gz', OdinImport::safeName('backup_2026-12-31_07_13_51.gz'));
		$this->assertSame('odin.sql', OdinImport::safeName('/tmp/x/odin.sql'), 'no path: the name only');
		foreach (['../../etc/passwd', 'odin.php', '.hidden.sql', 'with space.sql', '', 'odin.sql.zip'] as $rBad) {
			$this->assertNull(OdinImport::safeName($rBad), $rBad);
		}
	}

	public function testABackupArrivesInPiecesInOrder(): void {
		$rPiece = tempnam(sys_get_temp_dir(), 'piece');
		file_put_contents($rPiece, 'CREATE TABLE a;');
		$this->assertSame([true, 'odin.sql'], OdinImport::appendChunk('odin.sql', 0, $rPiece, false));
		$this->assertSame([false, 'odin_import_bad_offset'], OdinImport::appendChunk('odin.sql', 3, $rPiece, false), 'a piece out of order is refused');
		file_put_contents($rPiece, "\nINSERT;");
		$this->assertSame([true, 'odin.sql'], OdinImport::appendChunk('odin.sql', 15, $rPiece, true));
		unlink($rPiece);

		$this->assertSame("CREATE TABLE a;\nINSERT;", file_get_contents($this->rDir . 'odin.sql'));
		$this->assertSame(['odin.sql'], array_column(OdinImport::files(), 'name'), 'the part file is gone and not listed');
	}

	public function testStreamsGoToMainOnceAndLiveIsOnDemand(): void {
		$db = $this->streamDb();
		// stream 1 (live) on two Odin servers, 2 (film) on one, 3 (live) on none, 4 (radio), 5 (created channel)
		$db->exec("INSERT INTO `streams` VALUES (1, 1), (2, 2), (3, 1), (4, 4), (5, 3);");
		$db->exec("INSERT INTO `streams_servers` (`server_stream_id`, `stream_id`, `server_id`, `parent_id`, `on_demand`) VALUES (10, 1, 84, 96, 0), (11, 1, 96, NULL, 1), (12, 2, 85, NULL, 0), (13, 4, 84, NULL, 0), (14, 5, 96, NULL, 0);");

		$rDone = OdinImport::streamsToMain($db, 1, true);

		$this->assertSame(['moved' => 4, 'added' => 1, 'on_demand' => 3], $rDone);
		$db->query('SELECT `stream_id`, `server_id`, `parent_id`, `on_demand` FROM `streams_servers` ORDER BY `stream_id`;');
		$this->assertSame([[1, 1, null, 1], [2, 1, null, 0], [3, 1, null, 1], [4, 1, null, 1], [5, 1, null, 0]], array_map(static fn(array $r): array => [(int) $r['stream_id'], (int) $r['server_id'], $r['parent_id'], (int) $r['on_demand']], $db->get_rows()));
	}

	public function testTypesNotChosenGoWithTheirRowsAndBouquetsForgetThem(): void {
		$db = $this->streamDb();
		$db->exec("INSERT INTO `streams` VALUES (1, 1), (2, 2), (3, 5);");
		$db->exec("INSERT INTO `streams_servers` (`server_stream_id`, `stream_id`, `server_id`, `parent_id`, `on_demand`) VALUES (10, 1, 1, NULL, 0), (11, 2, 1, NULL, 0), (12, 3, 1, NULL, 0);");
		$db->exec("INSERT INTO `streams_series` VALUES (7);");
		$db->exec("INSERT INTO `bouquets` VALUES (1, '[1,2,99]', '[2]', '[]', '[7,8]'), (2, '[1]', '[]', '[]', '[7]');");

		$this->assertSame(2, OdinImport::dropTypes($db, [2, 5]));
		$this->assertSame(1, OdinImport::tidyBouquets($db), 'only the bouquet that listed missing ids changes');

		$db->query('SELECT `bouquet_channels`, `bouquet_movies`, `bouquet_series` FROM `bouquets` WHERE `id` = 1;');
		$this->assertSame(['bouquet_channels' => '[1]', 'bouquet_movies' => '[]', 'bouquet_series' => '[7]'], $db->get_row());
		$db->query('SELECT COUNT(*) FROM `streams_servers`;');
		$this->assertSame(1, (int) $db->get_col());
	}

	private function streamDb(): TestDb {
		$db = new TestDb();
		$db->exec('CREATE TABLE `streams` (`id` int PRIMARY KEY, `type` int);');
		$db->exec('CREATE TABLE `streams_servers` (`server_stream_id` int AUTO_INCREMENT PRIMARY KEY, `stream_id` int, `server_id` int, `parent_id` int NULL, `pid` int NULL, `monitor_pid` int NULL, `stream_status` int DEFAULT 0, `on_demand` int DEFAULT 0);');
		$db->exec('CREATE TABLE `streams_options` (`id` int AUTO_INCREMENT PRIMARY KEY, `stream_id` int);');
		$db->exec('CREATE TABLE `streams_series` (`id` int PRIMARY KEY);');
		$db->exec('CREATE TABLE `bouquets` (`id` int PRIMARY KEY, `bouquet_channels` text, `bouquet_movies` text, `bouquet_radios` text, `bouquet_series` text);');
		return $db;
	}
}
