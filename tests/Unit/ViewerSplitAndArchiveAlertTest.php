<?php

use PHPUnit\Framework\TestCase;
use XcVm\Core\Config\SettingsManager;
use XcVm\Domain\Stream\ArchiveStatus;
use XcVm\Public\Controllers\Admin\DashboardController;
use XcVm\Tests\Support\InstallSchema;

/**
 * v080: the dashboard's live / VOD split (DashboardController::viewerSplit)
 * and the catch-up recording check behind the `archive` alert
 * (ArchiveStatus::ages on the node, ArchiveStatus::stopped on MAIN).
 */
final class ViewerSplitAndArchiveAlertTest extends TestCase {
	private const NOW = 1800000000;

	private string $rDir;

	protected function setUp(): void {
		$this->rDir = sys_get_temp_dir() . '/xcvm-archive-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '/';
		mkdir($this->rDir);
	}

	protected function tearDown(): void {
		SettingsManager::set([]);
		exec('rm -rf ' . escapeshellarg($this->rDir));
	}

	public function testSplitCountsLiveAndVodConnectionsAndLines(): void {
		$rDb = new TestDb();
		foreach (['lines_live', 'streams'] as $rTable) {
			$rDb->exec(InstallSchema::table($rTable));
		}
		// 1 live channel, 2 movie, 3 created channel, 4 radio, 5 episode.
		foreach ([[10, 1], [20, 2], [30, 3], [40, 4], [50, 5]] as [$rID, $rType]) {
			$rDb->query('INSERT INTO `streams` (`id`, `type`, `stream_display_name`) VALUES (?, ?, ?)', $rID, $rType, 'S' . $rID);
		}
		// [user, server, stream, ended]
		foreach ([[1, 1, 10, 0], [1, 1, 10, 0], [2, 1, 30, 0], [3, 2, 40, 0], [2, 2, 20, 0], [4, 1, 50, 0], [5, 1, 20, 1]] as [$rUser, $rServer, $rStream, $rEnded]) {
			$rDb->query('INSERT INTO `lines_live` (`user_id`, `server_id`, `stream_id`, `hls_end`) VALUES (?, ?, ?, ?)', $rUser, $rServer, $rStream, $rEnded);
		}
		SettingsManager::set(['redis_handler' => 0]);

		$this->assertSame(['live_connections' => 4, 'live_users' => 3, 'vod_connections' => 2, 'vod_users' => 2], DashboardController::viewerSplit($rDb), 'line 2 watches both and counts in both; the ended one is not counted');
		$this->assertSame(['live_connections' => 3, 'live_users' => 2, 'vod_connections' => 1, 'vod_users' => 1], DashboardController::viewerSplit($rDb, 1), 'one server');
		$this->assertSame(['live_connections' => 0, 'live_users' => 0, 'vod_connections' => 0, 'vod_users' => 0], DashboardController::viewerSplit($rDb, 9), 'a server nobody watches');
	}

	public function testAgeOfARecordingFromItsLastMinutesAndFolder(): void {
		$rMinute = gmdate('Y-m-d:H-i', self::NOW);
		$rOld = gmdate('Y-m-d:H-i', self::NOW - 3600);
		// 7: writing this minute; 8: last file an hour old; 9: no folder.
		mkdir($this->rDir . '7');
		touch($this->rDir . '7/' . $rMinute . '.ts', self::NOW - 5);
		touch($this->rDir . '7', self::NOW - 50);
		mkdir($this->rDir . '8');
		touch($this->rDir . '8/' . $rOld . '.ts', self::NOW - 3540);
		touch($this->rDir . '8', self::NOW - 3600);

		// 8's last file is not among the last three minutes': its folder's time
		// (when that file was made) answers, at most a minute older than its last write.
		$this->assertSame([7 => 5, 8 => 3600, 9 => -1], ArchiveStatus::ages([7, 8, 9, 0, 7], $this->rDir, self::NOW));
	}

	public function testStoppedRecordingsAreThoseTooOldOrMissing(): void {
		$rLabels = [7 => 'RAI 1 (DE)', 8 => 'Canale 5 (DE)', 9 => 'Rete 4 (DE)', 11 => 'Italia 1 (DE)'];
		$rAges = ['7' => 5, '8' => 3540, '9' => -1];

		$this->assertSame(['8' => 'Canale 5 (DE): nothing recorded for 59 min', '9' => 'Rete 4 (DE): no recording'], ArchiveStatus::stopped($rLabels, $rAges), 'the stream the node did not answer for is not judged');
		$this->assertSame([], ArchiveStatus::stopped($rLabels, ['7' => ArchiveStatus::MAX_AGE]), 'up to MAX_AGE is still recording');
		$this->assertSame(['7' => 'RAI 1 (DE): nothing recorded for 2 h 5 min'], ArchiveStatus::stopped([7 => 'RAI 1 (DE)'], [7 => 7500]));
	}

	public function testTheArchiveRuleIsOnByDefaultAndTheNodeAnswersIt(): void {
		$this->assertSame(['Catch-up is not recording', null, 10, 1], \XcVm\Domain\Alert\Alerts::RULES['archive']);
		$this->assertContains('archive_status', \XcVm\Core\Cluster\NodeRpc::ACTIONS);
	}
}
