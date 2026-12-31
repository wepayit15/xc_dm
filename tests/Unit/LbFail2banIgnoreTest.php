<?php

use PHPUnit\Framework\TestCase;
use XcVm\Cli\Commands\LbInstallFlow;

/**
 * XC_DM v097 — a node's fail2ban never bans this panel's servers nor the
 * addresses MAIN's own jail never bans; nothing but addresses reaches the
 * node's shell.
 */
final class LbFail2banIgnoreTest extends TestCase {
	public function testServersAndMainsListOnlyEachOnce(): void {
		$rJail = tempnam(sys_get_temp_dir(), 'f2b');
		file_put_contents($rJail, "[DEFAULT]\nignoreip = 127.0.0.1/8 ::1 203.0.113.0/24 198.51.100.7\nbantime = -1\n");
		$rServers = [
			1 => ['server_ip' => '198.51.100.7', 'private_ip' => ''],
			2 => ['server_ip' => '192.0.2.10', 'private_ip' => '10.0.0.2'],
			3 => ['server_ip' => 'evil;rm -rf /', 'private_ip' => '10.0.0.3/99'],
		];
		$rList = LbInstallFlow::fail2banIgnore($rServers, $rJail);
		unlink($rJail);
		$this->assertSame(['198.51.100.7', '192.0.2.10', '10.0.0.2', '127.0.0.1/8', '::1', '203.0.113.0/24'], $rList);
	}

	public function testNoJailOnMainGivesTheServers(): void {
		$this->assertSame(['192.0.2.10'], LbInstallFlow::fail2banIgnore([['server_ip' => '192.0.2.10']], '/nonexistent/jail'));
	}
}
