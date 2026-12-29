<?php

namespace XcVm\Domain\Stream;

/**
 * Whether catch-up (TV archive) recordings are being written.
 *
 * The recorder (`console.php archive {id}`) appends the stream to
 * ARCHIVE_PATH/{id}/YYYY-MM-DD:HH-mm.ts, UTC, a new file each minute. The
 * streams cron starts a recorder again when it is not running, but a recorder
 * that runs and writes nothing, or that keeps dying, leaves a hole in the
 * catch-up nobody sees until a viewer rewinds into it. The node answers the
 * age of each recording (`archive_status`, ages()); MAIN's alerts flag the
 * ones too old (stopped()).
 *
 * @package XC_VM_Domain_Stream
 * @license AGPL-3.0 https://www.gnu.org/licenses/agpl-3.0.html
 */
final class ArchiveStatus {
	/** A recording older than this (seconds) has stopped: a minute's file plus margin. */
	public const MAX_AGE = 180;

	/**
	 * Seconds since each stream's recording last grew, -1 when it has none:
	 * the newest of the last three minutes' files and of the folder itself
	 * (a file created there moves the folder's time).
	 *
	 * @param list<int> $rStreamIDs
	 * @return array<int, int> stream id => age
	 */
	public static function ages(array $rStreamIDs, string $rArchivePath, int $rNow): array {
		$rOut = [];
		foreach (array_unique(array_filter($rStreamIDs, static fn($rID): bool => $rID > 0)) as $rID) {
			$rDir = rtrim($rArchivePath, '/') . '/' . $rID;
			clearstatcache(false, $rDir);
			$rNewest = is_dir($rDir) ? (int) filemtime($rDir) : 0;
			for ($i = 0; $i < 3; $i++) {
				$rFile = $rDir . '/' . gmdate('Y-m-d:H-i', $rNow - $i * 60) . '.ts';
				clearstatcache(false, $rFile);
				if (is_file($rFile)) {
					$rNewest = max($rNewest, (int) filemtime($rFile));
				}
			}
			$rOut[$rID] = $rNewest > 0 ? max(0, $rNow - $rNewest) : -1;
		}
		return $rOut;
	}

	/**
	 * The recordings that stopped: a stream the node answered for whose
	 * recording is older than MAX_AGE or missing. A stream it did not answer
	 * for (an older node, no answer) is not judged.
	 *
	 * @param array<int, string> $rLabels stream id => label
	 * @param array<int|string, mixed> $rAges stream id => age, as ages() answers
	 * @return array<string, string> stream id => label with the age
	 */
	public static function stopped(array $rLabels, array $rAges): array {
		$rOut = [];
		foreach ($rLabels as $rID => $rLabel) {
			if (!array_key_exists($rID, $rAges) || !is_numeric($rAges[$rID])) {
				continue;
			}
			$rAge = (int) $rAges[$rID];
			if ($rAge < 0) {
				$rOut[(string) $rID] = $rLabel . ': no recording';
			} elseif ($rAge > self::MAX_AGE) {
				$rOut[(string) $rID] = $rLabel . ': nothing recorded for ' . self::ago($rAge);
			}
		}
		return $rOut;
	}

	private static function ago(int $rSeconds): string {
		if ($rSeconds < 3600) {
			return intdiv($rSeconds, 60) . ' min';
		}
		if ($rSeconds < 172800) {
			return intdiv($rSeconds, 3600) . ' h ' . intdiv($rSeconds % 3600, 60) . ' min';
		}
		return intdiv($rSeconds, 86400) . ' days';
	}
}
