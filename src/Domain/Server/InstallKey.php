<?php

namespace XcVm\Domain\Server;

/**
 * MAIN's own SSH key for installing and enrolling servers (XC_DM v082).
 *
 * The panel logged in to a new server with its root password only, so a server
 * with password logins switched off (key-only SSH, as after the 2026-12-29
 * break-in) could not be installed, reinstalled or enrolled from the panel.
 * MAIN now keeps one key pair of its own, made on first use, in
 * CONFIG_PATH/ssh/ (0700, files 0600, owned by the panel user that runs the
 * installer). The admin puts the public half on a server once, with the line
 * pasteLine() gives; from then on the installer logs in with the key, and the
 * root password is needed only for a server that does not have it.
 *
 * @package XC_DM_Domain_Server
 * @license AGPL-3.0 https://www.gnu.org/licenses/agpl-3.0.html
 */
final class InstallKey {
	public const FILE = 'install_ed25519';

	public static function dir(): string {
		// Without CONFIG_PATH (a bare API test) there is no key folder: no key.
		return (defined('CONFIG_PATH') ? CONFIG_PATH : '/nonexistent/') . 'ssh/';
	}

	public static function privatePath(?string $rDir = null): string {
		return rtrim($rDir ?? self::dir(), '/') . '/' . self::FILE;
	}

	/** The public key line, or null when MAIN has none yet. */
	public static function publicKey(?string $rDir = null): ?string {
		$rPub = self::privatePath($rDir) . '.pub';
		$rLine = is_readable($rPub) ? trim((string) file_get_contents($rPub)) : '';
		return preg_match('#^ssh-ed25519 [A-Za-z0-9+/=]+( \S+)?$#', $rLine) ? $rLine : null;
	}

	/**
	 * The public key line, made first when MAIN has none: an Ed25519 pair
	 * without a passphrase (the installer runs unattended), readable only by
	 * the panel user. Null when it cannot be made.
	 *
	 * @param callable(list<string>): int|null $rRun runs ssh-keygen; tests pass their own
	 */
	public static function ensure(?string $rDir = null, ?callable $rRun = null): ?string {
		$rLine = self::publicKey($rDir);
		if ($rLine !== null && is_readable(self::privatePath($rDir))) {
			return $rLine;
		}
		$rDir = rtrim($rDir ?? self::dir(), '/');
		if (!is_dir($rDir) && !@mkdir($rDir, 0700, true) && !is_dir($rDir)) {
			return null;
		}
		@chmod($rDir, 0700);
		$rKey = self::privatePath($rDir);
		@unlink($rKey);
		@unlink($rKey . '.pub');
		$rHost = preg_replace('/[^A-Za-z0-9.-]/', '', (string) (gethostname() ?: 'main')) ?: 'main';
		$rArgv = ['ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-C', 'xc_dm-install@' . $rHost, '-f', $rKey];
		$rCode = ($rRun ?? [self::class, 'run'])($rArgv);
		if ($rCode !== 0 || !is_file($rKey)) {
			return null;
		}
		@chmod($rKey, 0600);
		@chmod($rKey . '.pub', 0600);
		return self::publicKey($rDir);
	}

	/** The line the admin runs once, as root, on a server so MAIN can log in with its key. */
	public static function pasteLine(string $rPublicKey): string {
		return 'mkdir -p /root/.ssh && echo ' . escapeshellarg($rPublicKey) . ' >> /root/.ssh/authorized_keys && chmod 700 /root/.ssh && chmod 600 /root/.ssh/authorized_keys';
	}

	/**
	 * Log in on an open SSH connection: with MAIN's key when it has one, else
	 * (or when the server does not take it) with the password, when one is
	 * given. Answers how it logged in, or null.
	 *
	 * @param resource $rConn
	 * @return 'key'|'password'|null
	 */
	public static function login($rConn, string $rUsername, string $rPassword, ?string $rDir = null): ?string {
		$rKey = self::privatePath($rDir);
		if (self::publicKey($rDir) !== null && is_readable($rKey) && @ssh2_auth_pubkey_file($rConn, $rUsername, $rKey . '.pub', $rKey, '')) {
			return 'key';
		}
		if ($rPassword !== '' && @ssh2_auth_password($rConn, $rUsername, $rPassword)) {
			return 'password';
		}
		return null;
	}

	/** Why a login failed, for the install log. */
	public static function loginError(string $rPassword, ?string $rDir = null): string {
		$rHasKey = self::publicKey($rDir) !== null;
		if ($rHasKey && $rPassword === '') {
			return "the server does not take MAIN's install key, and no root password was given: put MAIN's key on the server (Servers > Install Load Balancer shows the line to run there) or give the root password";
		}
		if ($rHasKey) {
			return "the server takes neither MAIN's install key nor the root password: check the password, or put MAIN's key on the server";
		}
		return $rPassword === '' ? 'no root password was given, and MAIN has no install key yet' : 'check the root username and password';
	}

	/** @param list<string> $rArgv */
	private static function run(array $rArgv): int {
		$rProc = @proc_open($rArgv, [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $rPipes);
		return is_resource($rProc) ? proc_close($rProc) : 1;
	}
}
