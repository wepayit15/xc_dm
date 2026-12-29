<?php

use PHPUnit\Framework\TestCase;
use XcVm\Cli\Commands\ServerInstallCommand;
use XcVm\Domain\Server\InstallKey;

/**
 * v082: MAIN's own install key (InstallKey) and the install's read-back of the
 * node (ServerInstallCommand::probeVerdict), which waits for a node that cannot
 * reach MAIN's database yet instead of calling it a configuration fault.
 */
final class InstallKeyAndProbeTest extends TestCase {
	private string $rDir;

	protected function setUp(): void {
		$this->rDir = sys_get_temp_dir() . '/xcvm-installkey-' . getmypid() . '-' . bin2hex(random_bytes(4));
	}

	protected function tearDown(): void {
		exec('rm -rf ' . escapeshellarg($this->rDir));
	}

	public function testTheKeyIsMadeOnceAndKeptPrivate(): void {
		$rCalls = [];
		$rRun = function (array $rArgv) use (&$rCalls): int {
			$rCalls[] = $rArgv;
			$rKey = end($rArgv);
			file_put_contents($rKey, "-----BEGIN OPENSSH PRIVATE KEY-----\nx\n-----END OPENSSH PRIVATE KEY-----\n");
			file_put_contents($rKey . '.pub', "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIExample xc_dm-install@main\n");
			return 0;
		};
		$this->assertNull(InstallKey::publicKey($this->rDir));
		$rLine = InstallKey::ensure($this->rDir, $rRun);
		$this->assertSame('ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIExample xc_dm-install@main', $rLine);
		$this->assertSame(['ssh-keygen', '-q', '-t', 'ed25519', '-N', ''], array_slice($rCalls[0], 0, 6), 'no passphrase: the installer runs unattended');
		$this->assertSame('0700', substr(sprintf('%o', fileperms($this->rDir)), -4));
		$this->assertSame('0600', substr(sprintf('%o', fileperms(InstallKey::privatePath($this->rDir))), -4));
		$this->assertSame($rLine, InstallKey::ensure($this->rDir, $rRun));
		$this->assertCount(1, $rCalls, 'made once, then kept');
	}

	public function testNoKeyWhenItCannotBeMadeOrIsNotAKey(): void {
		$this->assertNull(InstallKey::ensure($this->rDir, static fn(array $rArgv): int => 1));
		mkdir($this->rDir, 0700, true);
		file_put_contents(InstallKey::privatePath($this->rDir) . '.pub', "ssh-ed25519 AAAA'; rm -rf / #\n");
		$this->assertNull(InstallKey::publicKey($this->rDir), 'only a plain ssh-ed25519 line is offered to the admin');
	}

	public function testThePasteLineAddsTheKeyForRoot(): void {
		$rLine = InstallKey::pasteLine('ssh-ed25519 AAAAC3Nza xc_dm-install@main');
		$this->assertSame("mkdir -p /root/.ssh && echo 'ssh-ed25519 AAAAC3Nza xc_dm-install@main' >> /root/.ssh/authorized_keys && chmod 700 /root/.ssh && chmod 600 /root/.ssh/authorized_keys", $rLine);
	}

	public function testLoginErrorsSayWhatToDo(): void {
		$this->assertStringContainsString('no root password was given, and MAIN has no install key yet', InstallKey::loginError('', $this->rDir));
		$this->assertStringContainsString('check the root username and password', InstallKey::loginError('secret', $this->rDir));
		mkdir($this->rDir, 0700, true);
		file_put_contents(InstallKey::privatePath($this->rDir) . '.pub', "ssh-ed25519 AAAAC3Nza main\n");
		$this->assertStringContainsString("does not take MAIN's install key, and no root password was given", InstallKey::loginError('', $this->rDir));
		$this->assertStringContainsString("takes neither MAIN's install key nor the root password", InstallKey::loginError('secret', $this->rDir));
	}

	public function testTheProbeTellsAnUnreachableDatabaseFromAWrongConfiguration(): void {
		$this->assertSame('ok', ServerInstallCommand::probeVerdict("{\"server_id\":6,\"is_lb\":1,\"db\":true,\"redis\":true}\n", 6));
		$this->assertSame('db', ServerInstallCommand::probeVerdict('{"server_id":6,"is_lb":1,"db":false,"redis":true}', 6));
		$this->assertSame('redis', ServerInstallCommand::probeVerdict('{"server_id":6,"is_lb":1,"db":true,"redis":false}', 6));
		// What DE printed on 2026-12-29: the core stops at its database connect.
		$this->assertSame('db', ServerInstallCommand::probeVerdict('{"error":"MySQL: SQLSTATE[HY000] [2002] Connection timed out"}', 6));
		$this->assertSame('config', ServerInstallCommand::probeVerdict('{"server_id":7,"is_lb":1,"db":true,"redis":true}', 6));
		$this->assertSame('config', ServerInstallCommand::probeVerdict('{"server_id":6,"is_lb":0,"db":true,"redis":true}', 6));
		$this->assertSame('config', ServerInstallCommand::probeVerdict('', 6));
		$this->assertSame(6, ServerInstallCommand::PROBE_TRIES);
		$this->assertSame(30, ServerInstallCommand::PROBE_WAIT);
	}
}
