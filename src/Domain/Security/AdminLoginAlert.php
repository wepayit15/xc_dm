<?php

namespace XcVm\Domain\Security;

use XcVm\Core\Util\GeoIP;
use XcVm\Domain\Alert\Alerts;
use XcVm\Infrastructure\Database\DatabaseAware;

/**
 * Admin login alerts (XC_DM v083), sent on the alert channels by two event
 * rules the Alerts page switches:
 *  - `admin_login`: an administrator's password was accepted from a network
 *    (IPv4 /24, IPv6 /48) the account has not logged in from in 90 days;
 *  - `admin_failed`: wrong admin logins keep coming, at least FAILED_MIN in
 *    FAILED_WINDOW, told at most once in that time.
 *
 * The networks an account used are read from its earlier accepted logins
 * (login_logs, SUCCESS rows) plus a small file of its own per account in
 * TMP_PATH/admin_networks/, so a login is told the first time only even where
 * login logs are not saved. Messages go after the login answer has been sent.
 *
 * @package XC_DM_Domain_Security
 * @license AGPL-3.0 https://www.gnu.org/licenses/agpl-3.0.html
 */
final class AdminLoginAlert {
	use DatabaseAware;

	public const KNOWN_DAYS = 90;
	public const FAILED_WINDOW = 900;
	public const FAILED_MIN = 5;

	private static ?string $rDir = null;

	/** Tests: another directory; null restores TMP_PATH. */
	public static function useDir(?string $rDir): void {
		self::$rDir = $rDir;
	}

	private static function dir(): ?string {
		$rDir = self::$rDir ?? (defined('TMP_PATH') ? TMP_PATH . 'admin_networks/' : null);
		if ($rDir !== null && !is_dir($rDir)) {
			@mkdir($rDir, 0750, true);
		}
		return ($rDir !== null && is_dir($rDir)) ? $rDir : null;
	}

	/** The network an address belongs to: x.y.z.0/24, or the first 48 bits of an IPv6 address. */
	public static function network(string $rIP): ?string {
		if (filter_var($rIP, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
			$rParts = explode('.', $rIP);
			return $rParts[0] . '.' . $rParts[1] . '.' . $rParts[2] . '.0/24';
		}
		if (filter_var($rIP, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
			$rHex = bin2hex((string) inet_pton($rIP));
			return implode(':', str_split(substr($rHex, 0, 12), 4)) . '::/48';
		}
		return null;
	}

	/**
	 * The account's known networks (network => last seen), from the file and
	 * the login log.
	 *
	 * @return array<string, int>
	 */
	public static function known(int $rUserID, int $rNow): array {
		$rKnown = [];
		$rDir = self::dir();
		if ($rDir !== null) {
			$rRow = @json_decode((string) @file_get_contents($rDir . $rUserID . '.json'), true);
			foreach (is_array($rRow) ? $rRow : [] as $rNet => $rTime) {
				if (is_string($rNet) && is_int($rTime)) {
					$rKnown[$rNet] = $rTime;
				}
			}
		}
		try {
			self::db()->query("SELECT `login_ip`, MAX(`date`) AS `last` FROM `login_logs` WHERE `user_id` = ? AND `status` = 'SUCCESS' AND `date` > ? GROUP BY `login_ip`;", $rUserID, $rNow - self::KNOWN_DAYS * 86400);
			foreach (self::db()->get_rows() ?: [] as $rLog) {
				$rNet = self::network((string) $rLog['login_ip']);
				if ($rNet !== null) {
					$rKnown[$rNet] = max($rKnown[$rNet] ?? 0, (int) $rLog['last']);
				}
			}
		} catch (\Throwable) {
		}
		return array_filter($rKnown, static fn(int $rTime): bool => $rNow - $rTime < self::KNOWN_DAYS * 86400);
	}

	/** Who an address belongs to, in a few words (country, provider), or ''. */
	public static function describe(string $rIP): string {
		try {
			$rGeo = GeoIP::getCountry($rIP);
			$rCountry = is_array($rGeo) ? (string) ($rGeo['country']['names']['en'] ?? $rGeo['country']['iso_code'] ?? '') : '';
			$rIsp = GeoIP::getISP($rIP);
			$rISP = is_array($rIsp) ? (string) ($rIsp['isp']['isp'] ?? $rIsp['isp'] ?? $rIsp['autonomous_system_organization'] ?? '') : '';
			$rISP = is_string($rISP) ? $rISP : '';
		} catch (\Throwable) {
			return '';
		}
		return implode(', ', array_filter([$rISP, $rCountry]));
	}

	/**
	 * An administrator's password was accepted. Returns the message that
	 * would be sent (null: a known network), and sends it unless $rSend is
	 * false. The network is remembered either way.
	 */
	public static function accepted(array $rUser, string $rIP, ?int $rNow = null, bool $rSend = true): ?string {
		$rNow ??= time();
		$rUserID = (int) ($rUser['id'] ?? 0);
		$rNet = self::network($rIP);
		if ($rUserID <= 0 || $rNet === null) {
			return null;
		}
		$rKnown = self::known($rUserID, $rNow);
		$rNew = !isset($rKnown[$rNet]);
		$rKnown[$rNet] = $rNow;
		$rDir = self::dir();
		if ($rDir !== null) {
			@file_put_contents($rDir . $rUserID . '.json', (string) json_encode($rKnown), LOCK_EX);
		}
		if (!$rNew) {
			return null;
		}
		$rWho = self::describe($rIP);
		$rText = (string) ($rUser['username'] ?? ('#' . $rUserID)) . ' logged in to the admin panel from ' . $rIP . ($rWho !== '' ? ' (' . $rWho . ')' : '') . ', a network this account has not used in ' . self::KNOWN_DAYS . ' days.'
			. "\nIf this was not you, change the password and check Logs → Login Logs.";
		if ($rSend) {
			self::later('admin_login', 'Admin login from a new network', $rText, $rNow);
		}
		return $rText;
	}

	/**
	 * An admin login was refused. When FAILED_MIN or more came in the last
	 * FAILED_WINDOW and none was told in that time, returns the message (and
	 * sends it unless $rSend is false); else null.
	 */
	public static function failed(?int $rNow = null, bool $rSend = true): ?string {
		$rNow ??= time();
		$rDir = self::dir();
		$rMark = $rDir !== null ? $rDir . 'failed_told' : null;
		if ($rMark !== null && $rNow - (int) @file_get_contents($rMark) < self::FAILED_WINDOW) {
			return null;
		}
		try {
			self::db()->query("SELECT `login_ip`, COUNT(*) AS `n` FROM `login_logs` WHERE `type` = 'ADMIN' AND `status` IN ('INVALID_LOGIN', 'INVALID_2FA') AND `date` > ? GROUP BY `login_ip` ORDER BY `n` DESC;", $rNow - self::FAILED_WINDOW);
			$rRows = self::db()->get_rows() ?: [];
		} catch (\Throwable) {
			return null;
		}
		$rTotal = array_sum(array_map(static fn(array $rRow): int => (int) $rRow['n'], $rRows));
		if ($rTotal < self::FAILED_MIN) {
			return null;
		}
		if ($rMark !== null) {
			@file_put_contents($rMark, (string) $rNow, LOCK_EX);
		}
		$rTop = array_map(static fn(array $rRow): string => $rRow['login_ip'] . ' ×' . (int) $rRow['n'], array_slice($rRows, 0, 5));
		$rText = $rTotal . ' wrong admin logins in the last ' . intdiv(self::FAILED_WINDOW, 60) . ' minutes from ' . count($rRows) . ' address' . (count($rRows) === 1 ? '' : 'es') . ': ' . implode(', ', $rTop) . '.';
		if ($rSend) {
			self::later('admin_failed', 'Wrong admin logins', $rText, $rNow);
		}
		return $rText;
	}

	/** Send after the answer has gone, so a slow channel never holds a login up. */
	private static function later(string $rRule, string $rTitle, string $rText, int $rNow): void {
		register_shutdown_function(static function () use ($rRule, $rTitle, $rText, $rNow): void {
			if (session_status() === PHP_SESSION_ACTIVE) {
				session_write_close();
			}
			if (function_exists('fastcgi_finish_request')) {
				fastcgi_finish_request();
			}
			try {
				Alerts::notify($rRule, $rTitle, $rText, $rNow);
			} catch (\Throwable) {
			}
		});
	}
}
