<?php

namespace XcVm\Domain\Security;

use XcVm\Domain\Alert\Alerts;
use XcVm\Infrastructure\Database\DatabaseAware;

/**
 * Whether one address is in the panel's Blocked IPs, as a reseller may see it,
 * and a reseller's request to the admin to unblock it (XC_DM v081).
 *
 * A reseller asks about one address at a time and never sees the list. An
 * automatic block shows its kind; a block the admin added by hand shows only
 * that the admin added it, so the admin's own notes stay with the admin.
 *
 * An unblock request goes to the admin's alert channels (rule
 * `unblock_request`): an address once an hour, a reseller 20 times a day.
 *
 * @package XC_DM_Domain_Security
 * @license AGPL-3.0 https://www.gnu.org/licenses/agpl-3.0.html
 */
final class IpBlockStatus {
	use DatabaseAware;

	/** The reasons BruteforceGuard writes, as a reseller reads them. */
	public const REASONS = [
		'BRUTEFORCE MAC ATTACK' => 'Too many wrong MAG device logins',
		'BRUTEFORCE USER ATTACK' => 'Too many wrong line logins',
		'BRUTEFORCE MAC BLACKLIST' => 'Used a blacklisted MAG device',
		'FLOOD ATTACK' => 'Too many requests in a short time',
	];

	/** One request per address in this many seconds. */
	public const PER_IP_SECONDS = 3600;

	/** Requests per reseller in a day. */
	public const PER_RESELLER_DAY = 20;

	/** The longest note a reseller can add. */
	public const NOTE_MAX = 200;

	/** The reseller's reading of a block's notes. */
	public static function reason(string $rNotes): string {
		return self::REASONS[strtoupper(trim($rNotes))] ?? 'Blocked by the administrator';
	}

	/**
	 * The address as the panel holds it: null when it is not an IP address.
	 *
	 * @return array{ip: string, blocked: bool, since: int|null, reason: string|null}|null
	 */
	public static function of(string $rIP): ?array {
		$rIP = trim($rIP);
		if (filter_var($rIP, FILTER_VALIDATE_IP) === false) {
			return null;
		}
		$db = self::db();
		if (!$db->query('SELECT `notes`, `date` FROM `blocked_ips` WHERE `ip` = ? ORDER BY `id` DESC LIMIT 1;', $rIP)) {
			return null;
		}
		$rRow = $db->get_row();
		if (!is_array($rRow) || $rRow === []) {
			return ['ip' => $rIP, 'blocked' => false, 'since' => null, 'reason' => null];
		}
		return ['ip' => $rIP, 'blocked' => true, 'since' => (int) $rRow['date'] ?: null, 'reason' => self::reason((string) $rRow['notes'])];
	}

	/**
	 * A reseller asks the admin to unblock an address. The answer is one of
	 * `sent`, `invalid`, `not_blocked`, `too_soon`, `limit`, `off` (the alert
	 * type is switched off) or `failed` (no channel took it).
	 *
	 * @param array{id: int|string, username: string} $rReseller
	 */
	public static function requestUnblock(array $rReseller, string $rIP, string $rNote, int $rNow, string $rDir, ?callable $rSend = null): string {
		$rStatus = self::of($rIP);
		if ($rStatus === null) {
			return 'invalid';
		}
		if (!$rStatus['blocked']) {
			return 'not_blocked';
		}
		if (!is_dir($rDir) && !@mkdir($rDir, 0750, true) && !is_dir($rDir)) {
			return 'failed';
		}
		$rLock = @fopen(rtrim($rDir, '/') . '/.lock', 'c');
		if ($rLock === false || !flock($rLock, LOCK_EX)) {
			return 'failed';
		}
		try {
			$rIPFile = rtrim($rDir, '/') . '/ip_' . hash('sha256', $rStatus['ip']);
			clearstatcache(true, $rIPFile);
			if (is_file($rIPFile) && $rNow - (int) filemtime($rIPFile) < self::PER_IP_SECONDS) {
				return 'too_soon';
			}
			$rResellerFile = rtrim($rDir, '/') . '/reseller_' . (int) $rReseller['id'] . '.json';
			$rTimes = array_values(array_filter(
				array_map('intval', (array) (json_decode((string) @file_get_contents($rResellerFile), true) ?: [])),
				static fn(int $rTime): bool => $rNow - $rTime < 86400,
			));
			if (count($rTimes) >= self::PER_RESELLER_DAY) {
				return 'limit';
			}

			$rNote = trim(preg_replace('/\s+/u', ' ', $rNote) ?? '');
			$rNote = function_exists('mb_substr') ? mb_substr($rNote, 0, self::NOTE_MAX) : substr($rNote, 0, self::NOTE_MAX);
			$rText = 'Reseller ' . $rReseller['username'] . ' asks to unblock ' . $rStatus['ip'] . '.'
				. "\nBlocked " . ($rStatus['since'] ? gmdate('Y-m-d H:i', $rStatus['since']) . ' UTC' : '(date unknown)') . ': ' . $rStatus['reason'] . '.'
				. ($rNote !== '' ? "\nNote: " . $rNote : '')
				. "\nUnblock it in Blocked IPs if it is a customer.";
			$rAnswer = ($rSend ?? [Alerts::class, 'notify'])('unblock_request', 'Unblock request: ' . $rStatus['ip'], $rText, $rNow);
			if ($rAnswer === null) {
				return 'off';
			}
			if (!in_array('ok', $rAnswer, true)) {
				return 'failed';
			}
			touch($rIPFile, $rNow);
			$rTimes[] = $rNow;
			file_put_contents($rResellerFile, json_encode($rTimes), LOCK_EX);
			return 'sent';
		} finally {
			flock($rLock, LOCK_UN);
			fclose($rLock);
		}
	}
}
