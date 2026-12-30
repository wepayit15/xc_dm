<?php

namespace XcVm\Domain\Security;

use XcVm\Core\Util\AtomicFile;

/**
 * Line-login guard (XC_DM v083, setting `login_guard`, off by default).
 *
 * An address that tries several different wrong username/password pairs in
 * `login_guard_minutes` becomes a guesser for that long. A guesser's logins to
 * the client APIs (player_api, get.php, xmltv and the other API endpoints) are
 * all answered "wrong login", the right one too, so a botnet never learns that
 * it found a working line. Streams (live/movie/series playback) are not
 * touched by this guard.
 *
 * An address a line has already logged in from before it became a guesser is
 * never refused for that line (a family, a hotel behind one address): each
 * accepted login leaves a small mark (`known_<digest>`), kept 90 days.
 *
 * The same wrong pair again counts once (an app retrying a saved password).
 * Counts and marks are files in FLOOD_TMP_PATH/guard/ on the server that
 * answered; the tmp cron purges the stale ones (purge()).
 *
 * @package XC_DM_Domain_Security
 * @license AGPL-3.0 https://www.gnu.org/licenses/agpl-3.0.html
 */
final class LoginGuard {
	public const DEFAULT_ATTEMPTS = 5;
	public const DEFAULT_MINUTES = 60;

	/** Bounds of the two settings (the save clamps to them). */
	public const ATTEMPTS_RANGE = [2, 50];
	public const MINUTES_RANGE = [5, 1440];

	/** How long an address stays known for a line after its last accepted login. */
	public const KNOWN_DAYS = 90;

	/** A known mark is refreshed at most this often. */
	private const KNOWN_REFRESH = 86400;

	/** Different pairs kept in one count at most. */
	private const MAX_KEPT = 200;

	private static ?string $rDir = null;

	/** Tests: another directory; null restores FLOOD_TMP_PATH. */
	public static function useDir(?string $rDir): void {
		self::$rDir = $rDir;
	}

	private static function dir(): ?string {
		// Its own folder: the tmp cron sweeps FLOOD_TMP_PATH's files after ten minutes, not its folders.
		$rDir = self::$rDir ?? (defined('FLOOD_TMP_PATH') ? FLOOD_TMP_PATH . 'guard/' : null);
		if ($rDir === null) {
			return null;
		}
		if (!is_dir($rDir)) {
			@mkdir($rDir, 0755, true);
		}
		return is_dir($rDir) ? $rDir : null;
	}

	public static function enabled(array $rSettings): bool {
		return !empty($rSettings['login_guard']);
	}

	/** @return array{0: int, 1: int} attempts, minutes */
	public static function limits(array $rSettings): array {
		return [
			self::clamp($rSettings['login_guard_attempts'] ?? null, self::DEFAULT_ATTEMPTS, self::ATTEMPTS_RANGE),
			self::clamp($rSettings['login_guard_minutes'] ?? null, self::DEFAULT_MINUTES, self::MINUTES_RANGE),
		];
	}

	/** @param array{0: int, 1: int} $rRange */
	public static function clamp(mixed $rValue, int $rDefault, array $rRange): int {
		if ($rValue === null || $rValue === '' || !is_numeric($rValue) || (int) $rValue <= 0) {
			return $rDefault;
		}
		return max($rRange[0], min($rRange[1], (int) $rValue));
	}

	private static function ipKey(string $rIP): string {
		return substr(hash('sha256', 'xc_dm guard|' . $rIP), 0, 32);
	}

	/**
	 * A wrong login from this address. Returns true when the address is now a
	 * guesser (it was, or this attempt made it one).
	 */
	public static function wrong(array $rSettings, string $rIP, string $rUsername, ?string $rPassword, ?int $rNow = null): bool {
		if (!self::enabled($rSettings) || !filter_var($rIP, FILTER_VALIDATE_IP) || ($rDir = self::dir()) === null) {
			return false;
		}
		$rNow ??= time();
		[$rAttempts, $rMinutes] = self::limits($rSettings);
		$rWindow = $rMinutes * 60;
		$rKey = self::ipKey($rIP);
		$rFile = $rDir . 'guard_' . $rKey;
		// The pair is kept only as a digest, keyed with the panel's own secret.
		$rSecret = ($rSettings['live_streaming_pass'] ?? '') . '|' . (defined('OPENSSL_EXTRA') ? OPENSSL_EXTRA : '');
		$rDigest = substr(hash_hmac('sha256', 'xc_dm guard pair|' . mb_strtolower(trim($rUsername)) . '|' . (string) $rPassword, $rSecret), 0, 16);

		$rRow = @json_decode((string) @file_get_contents($rFile), true);
		$rSeen = is_array($rRow['seen'] ?? null) ? $rRow['seen'] : [];
		$rSeen = array_filter($rSeen, static fn($rTime): bool => is_int($rTime) && $rNow - $rTime < $rWindow);
		$rSeen[$rDigest] = $rNow;
		if (count($rSeen) > self::MAX_KEPT) {
			arsort($rSeen);
			$rSeen = array_slice($rSeen, 0, self::MAX_KEPT, true);
		}
		AtomicFile::write($rFile, (string) json_encode(['seen' => $rSeen]));

		if (count($rSeen) >= $rAttempts) {
			AtomicFile::write($rDir . 'guesser_' . $rKey, (string) ($rNow + $rWindow));
			return true;
		}
		return self::isGuesser($rSettings, $rIP, $rNow);
	}

	public static function isGuesser(array $rSettings, string $rIP, ?int $rNow = null): bool {
		if (!self::enabled($rSettings) || ($rDir = self::dir()) === null) {
			return false;
		}
		$rFile = $rDir . 'guesser_' . self::ipKey($rIP);
		$rUntil = @file_get_contents($rFile);
		if ($rUntil === false) {
			return false;
		}
		if ((int) $rUntil > ($rNow ?? time())) {
			return true;
		}
		@unlink($rFile);
		return false;
	}

	private static function knownFile(string $rDir, int $rLineID, string $rIP): string {
		return $rDir . 'known_' . substr(hash('sha256', 'xc_dm known|' . $rLineID . '|' . $rIP), 0, 32);
	}

	public static function known(int $rLineID, string $rIP, ?int $rNow = null): bool {
		if (($rDir = self::dir()) === null) {
			return false;
		}
		$rTime = @filemtime(self::knownFile($rDir, $rLineID, $rIP));
		return $rTime !== false && ($rNow ?? time()) - $rTime < self::KNOWN_DAYS * 86400;
	}

	/**
	 * The client API accepted the right login of a line: whether to answer it
	 * as a wrong one instead. False (the login stands) when the guard is off,
	 * the address is no guesser, or it is known for this line; an accepted
	 * login marks the address as known.
	 */
	public static function refuse(array $rSettings, array $rUserInfo, string $rIP, ?int $rNow = null): bool {
		if (!self::enabled($rSettings) || empty($rUserInfo['id']) || !filter_var($rIP, FILTER_VALIDATE_IP) || ($rDir = self::dir()) === null) {
			return false;
		}
		$rNow ??= time();
		$rLineID = (int) $rUserInfo['id'];
		if (self::isGuesser($rSettings, $rIP, $rNow) && !self::known($rLineID, $rIP, $rNow)) {
			return true;
		}
		$rKnown = self::knownFile($rDir, $rLineID, $rIP);
		$rTime = @filemtime($rKnown);
		if ($rTime === false || $rNow - $rTime >= self::KNOWN_REFRESH) {
			@touch($rKnown, $rNow);
		}
		return false;
	}

	/** Stale counts, guesser marks and known marks (TmpCronJob). */
	public static function purge(?int $rNow = null): int {
		$rDir = self::$rDir ?? (defined('FLOOD_TMP_PATH') ? FLOOD_TMP_PATH . 'guard/' : null);
		if ($rDir === null || !is_dir($rDir)) {
			return 0;
		}
		$rNow ??= time();
		$rGone = 0;
		foreach (glob($rDir . '{guard_,guesser_,known_}*', GLOB_BRACE) ?: [] as $rFile) {
			$rAge = $rNow - (int) @filemtime($rFile);
			$rMax = str_contains(basename($rFile), 'known_') ? self::KNOWN_DAYS * 86400 : 86400 * 2;
			if ($rAge > $rMax && @unlink($rFile)) {
				$rGone++;
			}
		}
		return $rGone;
	}
}
