<?php

use PHPUnit\Framework\TestCase;
use XcVm\Streaming\Protection\ConnectionLimiter;

/**
 * v088: a line and the MAG or Enigma2 devices paired to it share one
 * connection limit (ConnectionLimiter::pairGroup()).
 */
final class ConnectionPairGroupTest extends TestCase {
	private $rWas;

	protected function setUp(): void {
		$this->rWas = $GLOBALS['db'] ?? null;
		$rDb = new TestDb();
		$rDb->exec('CREATE TABLE `lines` (`id` INTEGER PRIMARY KEY AUTO_INCREMENT, `pair_id` int, KEY `pair_id` (`pair_id`))');
		// 84: an app line; 85 (MAG) and 86 (Enigma2) are paired to it; 90 alone.
		$rDb->query('INSERT INTO `lines` VALUES (84, NULL), (85, 84), (86, 84), (90, NULL)');
		$GLOBALS['db'] = $rDb;
	}

	protected function tearDown(): void {
		$GLOBALS['db'] = $this->rWas;
	}

	public function testALineAloneIsAlone(): void {
		$this->assertSame([90], ConnectionLimiter::pairGroup(90, null));
	}

	public function testTheAppLineCountsItsDevices(): void {
		$this->assertSame([84, 85, 86], ConnectionLimiter::pairGroup(84, null));
	}

	public function testADeviceCountsItsLineAndTheOtherDevices(): void {
		$this->assertSame([85, 84, 86], ConnectionLimiter::pairGroup(85, 84));
	}

	public function testWithoutADatabaseTheLineAndItsPair(): void {
		$GLOBALS['db'] = null;
		$this->assertSame([85, 84], ConnectionLimiter::pairGroup(85, 84));
		$this->assertSame([90], ConnectionLimiter::pairGroup(90, null));
	}
}
