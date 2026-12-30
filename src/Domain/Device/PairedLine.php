<?php

namespace XcVm\Domain\Device;

use XcVm\Core\Config\SettingsManager;
use XcVm\Core\Database\QueryHelper;
use XcVm\Domain\Line\LineService;
use XcVm\Domain\Security\PasswordPolicy;
use XcVm\Infrastructure\Database\DatabaseAware;

/**
 * The app line made with a MAG or Enigma2 device (XC_DM v087): the "Also
 * create an app line" choice of the device's window, for the admin and for
 * resellers.
 *
 * The device keeps its own line, which plays only through the MAG portal
 * (MAC) or the box; the app line is an ordinary line with a username and
 * password a customer can type in an app. It is made as a copy of the
 * device's line, as the window is saving it (package, bouquets, expiry,
 * owner, countries, card price, connections), and the device is paired to
 * it: the device follows the line from then on (MagService::syncLineDevices),
 * so renewing the line renews both. The package is paid once, with the device.
 *
 * Nothing here runs when a channel starts.
 *
 * @package XC_DM_Domain_Device
 * @license AGPL-3.0 https://www.gnu.org/licenses/agpl-3.0.html
 */
final class PairedLine {
	use DatabaseAware;

	/** A device's own columns that the app line does not copy. */
	private const RESET = ['id', 'pair_id', 'play_token', 'access_token', 'last_ip', 'last_activity', 'last_activity_array', 'last_expiration_video', 'as_number', 'isp_desc', 'updated'];

	/** Whether the window asked for an app line. */
	public static function wanted(array $rData): bool {
		return !empty($rData['create_app_line']);
	}

	/**
	 * The app line's username and password from the window ("app_username",
	 * "app_password"), with the checks a line's have; an empty one is made
	 * (a 10-character username no line has, a password that meets the
	 * strong-password rule). Returns [status, username, password]: status
	 * null when they may be used, else STATUS_INVALID_USERNAME,
	 * STATUS_EXISTS_USERNAME or STATUS_INVALID_PASSWORD.
	 *
	 * @return array{0: int|null, 1: string, 2: string}
	 */
	public static function credentials(array $rData, int $rMinUsername = 0, int $rMinPassword = 0): array {
		$rSettings = SettingsManager::getAll();
		$rUser = trim((string) ($rData['app_username'] ?? ''));
		$rPass = trim((string) ($rData['app_password'] ?? ''));
		if ($rUser === '') {
			do {
				$rUser = self::random(10);
			} while (self::taken($rUser));
		} else {
			if (strlen($rUser) < $rMinUsername || strlen($rUser) > 255 || !LineService::credentialAllowed($rUser, null)) {
				return [STATUS_INVALID_USERNAME, $rUser, $rPass];
			}
			if (self::taken($rUser)) {
				return [STATUS_EXISTS_USERNAME, $rUser, $rPass];
			}
		}
		if ($rPass === '') {
			$rPass = PasswordPolicy::generate($rSettings, max(10, $rMinPassword));
		} elseif (strlen($rPass) < $rMinPassword || strlen($rPass) > 255 || !LineService::credentialAllowed($rPass, null) || !PasswordPolicy::allowed($rSettings, $rPass, $rUser)) {
			return [STATUS_INVALID_PASSWORD, $rUser, $rPass];
		}
		return [null, $rUser, $rPass];
	}

	private static function taken(string $rUsername): bool {
		self::db()->query('SELECT COUNT(*) AS `n` FROM `lines` WHERE `username` = ?;', $rUsername);
		return (int) (self::db()->get_row()['n'] ?? 0) > 0;
	}

	private static function random(int $rLength): string {
		$rChars = 'abcdefghjkmnpqrstuvwxyz23456789';
		$rOut = '';
		for ($i = 0; $i < $rLength; $i++) {
			$rOut .= $rChars[random_int(0, strlen($rChars) - 1)];
		}
		return $rOut;
	}

	/**
	 * Store the app line: a copy of the device's line as it is being saved,
	 * as an ordinary line with these credentials. Returns its id, or null.
	 *
	 * @param array<string, mixed> $rDeviceLine The device's line, as the window is saving it.
	 */
	public static function create(array $rDeviceLine, string $rUsername, string $rPassword, ?int $rNow = null): ?int {
		$rLine = $rDeviceLine;
		foreach (self::RESET as $rKey) {
			unset($rLine[$rKey]);
		}
		$rLine['username'] = $rUsername;
		$rLine['password'] = $rPassword;
		$rLine['is_mag'] = 0;
		$rLine['is_e2'] = 0;
		$rLine['pair_id'] = null;
		$rLine['created_at'] = $rNow ?? time();
		$rPrepare = QueryHelper::prepareArray($rLine);
		if (!self::db()->query('INSERT INTO `lines`(' . $rPrepare['columns'] . ') VALUES(' . $rPrepare['placeholder'] . ');', ...$rPrepare['data'])) {
			return null;
		}
		$rID = (int) self::db()->last_insert_id();
		return $rID > 0 ? $rID : null;
	}

	/** Undo an app line whose device was not saved. */
	public static function discard(?int $rID): void {
		if ($rID) {
			self::db()->query('DELETE FROM `lines` WHERE `id` = ? AND `is_mag` = 0 AND `is_e2` = 0;', $rID);
		}
	}
}
