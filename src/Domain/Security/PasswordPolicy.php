<?php

namespace XcVm\Domain\Security;

use XcVm\Infrastructure\Database\DatabaseAware;

/**
 * Strong passwords (XC_DM v083, setting `strong_passwords`, off by default).
 *
 * On, every new or changed password of a line (admin forms, reseller forms,
 * the APIs) and of an admin or reseller account must:
 *  - be at least `strong_password_length` characters (8-32, default 10);
 *  - hold letters and digits, not only one kind;
 *  - not be or contain the username, and not be a common password.
 *
 * A password that is not changed is kept as it is, so no line stops working:
 * the weak ones are listed for the admin (weakLines()).
 *
 * @package XC_DM_Domain_Security
 * @license AGPL-3.0 https://www.gnu.org/licenses/agpl-3.0.html
 */
final class PasswordPolicy {
	use DatabaseAware;

	public const DEFAULT_LENGTH = 10;
	public const LENGTH_RANGE = [8, 32];

	/** Common passwords and the words they are built from (compared without case, digits and symbols around them). */
	private const COMMON = [
		'password', 'passw0rd', 'qwerty', 'qwertz', 'azerty', 'asdf', 'zxcv', 'abc', 'abcd', 'abcdef', 'letmein', 'welcome', 'admin',
		'administrator', 'root', 'user', 'test', 'guest', 'iptv', 'stb', 'mag', 'smart', 'smarters', 'xtream', 'tivi', 'tv', 'line',
		'login', 'pass', 'secret', 'master', 'dragon', 'monkey', 'football', 'iloveyou', 'sunshine', 'princess', 'changeme', 'default',
	];

	public static function enabled(array $rSettings): bool {
		return !empty($rSettings['strong_passwords']);
	}

	public static function length(array $rSettings): int {
		$rValue = $rSettings['strong_password_length'] ?? null;
		if ($rValue === null || $rValue === '' || !is_numeric($rValue) || (int) $rValue <= 0) {
			return self::DEFAULT_LENGTH;
		}
		return max(self::LENGTH_RANGE[0], min(self::LENGTH_RANGE[1], (int) $rValue));
	}

	/**
	 * Why this password is weak (a short English reason), or null when it
	 * meets the rule. The rule is not asked whether it is switched on.
	 */
	public static function problem(string $rPassword, string $rUsername, int $rLength): ?string {
		if (mb_strlen($rPassword) < $rLength) {
			return 'shorter than ' . $rLength . ' characters';
		}
		if (!preg_match('/\p{L}/u', $rPassword) || !preg_match('/\d/', $rPassword)) {
			return 'not letters and digits mixed';
		}
		$rLower = mb_strtolower($rPassword);
		$rUser = mb_strtolower(trim($rUsername));
		if ($rUser !== '' && mb_strlen($rUser) >= 3 && (str_contains($rLower, $rUser) || str_contains($rUser, $rLower))) {
			return 'contains the username';
		}
		$rCore = preg_replace('/[^\p{L}]+/u', '', $rLower);
		if ($rCore === '' || in_array($rCore, self::COMMON, true) || preg_match('/^(.)\1+$/u', $rCore) || self::sequence($rLower)) {
			return 'a common password';
		}
		return null;
	}

	/** 12345678, abcdefgh, 98765432: one step up or down all along. */
	private static function sequence(string $rLower): bool {
		$rChars = preg_split('//u', $rLower, -1, PREG_SPLIT_NO_EMPTY);
		if (count($rChars) < 4) {
			return false;
		}
		$rStep = mb_ord($rChars[1]) - mb_ord($rChars[0]);
		if (abs($rStep) !== 1) {
			return false;
		}
		for ($i = 2; $i < count($rChars); $i++) {
			if (mb_ord($rChars[$i]) - mb_ord($rChars[$i - 1]) !== $rStep) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether a password may be saved: the rule is off, the password is the one
	 * stored now (kept, not changed), or it meets the rule.
	 */
	public static function allowed(array $rSettings, mixed $rPassword, mixed $rUsername, mixed $rStored = null): bool {
		if (!self::enabled($rSettings)) {
			return true;
		}
		if ($rStored !== null && (string) $rPassword === (string) $rStored) {
			return true;
		}
		return self::problem((string) $rPassword, (string) $rUsername, self::length($rSettings)) === null;
	}

	/** The rule in one sentence, for the forms' error message. */
	public static function describe(array $rSettings): string {
		return 'The password must be at least ' . self::length($rSettings) . ' characters, mix letters and digits, not contain the username and not be a common password. It cannot contain a slash (/).';
	}

	/** A random password that meets the rule at its length (generated when a form leaves it empty). */
	public static function generate(array $rSettings, int $rMinimum = 10): string {
		$rLength = max($rMinimum, self::enabled($rSettings) ? self::length($rSettings) : 0);
		$rLetters = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ';
		$rAll = '23456789' . $rLetters;
		do {
			$rOut = '';
			for ($i = 0; $i < $rLength; $i++) {
				$rOut .= $rAll[random_int(0, strlen($rAll) - 1)];
			}
		} while (!preg_match('/[a-zA-Z]/', $rOut) || !preg_match('/\d/', $rOut));
		return $rOut;
	}

	/**
	 * The panel's app lines whose password breaks the rule at this length
	 * (MAG and Enigma2 devices left out: nobody types theirs).
	 *
	 * @return list<array{id: int, username: string, reason: string}>
	 */
	public static function scan(int $rLength): array {
		self::db()->query('SELECT `id`, `username`, `password` FROM `lines` WHERE `is_mag` = 0 AND `is_e2` = 0 ORDER BY `id` ASC;');
		return self::weakLines(self::db()->get_rows(), $rLength);
	}

	/**
	 * App lines (not MAG or Enigma2 devices) whose password breaks the rule.
	 *
	 * @param list<array{id: int|string, username: string, password: string}> $rLines
	 * @return list<array{id: int, username: string, reason: string}>
	 */
	public static function weakLines(array $rLines, int $rLength): array {
		$rOut = [];
		foreach ($rLines as $rLine) {
			$rWhy = self::problem((string) $rLine['password'], (string) $rLine['username'], $rLength);
			if ($rWhy !== null) {
				$rOut[] = ['id' => (int) $rLine['id'], 'username' => (string) $rLine['username'], 'reason' => $rWhy];
			}
		}
		return $rOut;
	}
}
