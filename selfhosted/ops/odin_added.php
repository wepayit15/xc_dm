<?php
/**
 * XC_DM one-time: give movies and episodes Odin's own "added" date.
 * Our copies were imported 2026-12-23..28 and carried the import time. Each one's
 * play URL ends in Odin's ID (/movie|series/u/p/ID.ext), so Odin's date is matched
 * by that ID. Series then get "last updated" = their newest episode's date.
 *
 * Input: TSV "type<TAB>odin_id<TAB>added" (type 2 movie, 5 episode), exported
 * read-only from Odin:  SELECT type, id, added FROM streams WHERE type IN (2,5)
 *
 * php odin_added.php FILE.tsv [--apply]
 */
require "/home/xc_vm/bootstrap.php";
XC_Bootstrap::boot(XC_Bootstrap::CONTEXT_CLI);

$rFile = null;
$rApply = false;
foreach (array_slice($argv, 1) as $a) {
	if ($a === '--apply') {
		$rApply = true;
	} else {
		$rFile = $a;
	}
}
if (!$rFile || !is_readable($rFile)) {
	fwrite(STDERR, "usage: php odin_added.php FILE.tsv [--apply]\n");
	exit(1);
}
$db = \XcVm\Infrastructure\Database\DatabaseFactory::get();

$rOdin = [2 => [], 5 => []];
foreach (file($rFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) {
	$p = explode("\t", $l);
	if (count($p) === 3 && isset($rOdin[(int) $p[0]]) && (int) $p[2] > 0) {
		$rOdin[(int) $p[0]][(int) $p[1]] = (int) $p[2];
	}
}

foreach ([2 => 'movies', 5 => 'episodes'] as $rType => $rName) {
	$db->query('SELECT `id`, `stream_source`, `added` FROM `streams` WHERE `type` = ?;', $rType);
	$rSet = [];
	$rHere = $rMissing = $rSame = 0;
	foreach ($db->get_rows() as $r) {
		$rHere++;
		$rUrl = (json_decode((string) $r['stream_source'], true) ?: [''])[0] ?? '';
		$rOid = preg_match('#/(\d+)\.[A-Za-z0-9]+$#', (string) parse_url((string) $rUrl, PHP_URL_PATH), $m) ? (int) $m[1] : 0;
		if (!$rOid || !isset($rOdin[$rType][$rOid])) {
			$rMissing++;
		} elseif ((int) $r['added'] === $rOdin[$rType][$rOid]) {
			$rSame++;
		} else {
			$rSet[(int) $r['id']] = $rOdin[$rType][$rOid];
		}
	}
	printf("%s: here %d, Odin date found %d (to change %d, already same %d), not on Odin %d\n", $rName, $rHere, $rHere - $rMissing, count($rSet), $rSame, $rMissing);
	if ($rApply) {
		foreach (array_chunk($rSet, 1000, true) as $rChunk) {
			$rCase = '';
			foreach ($rChunk as $rId => $rAdded) {
				$rCase .= ' WHEN ' . (int) $rId . ' THEN ' . (int) $rAdded;
			}
			$db->query('UPDATE `streams` SET `added` = CASE `id`' . $rCase . ' END WHERE `id` IN (' . implode(',', array_keys($rChunk)) . ');');
		}
	}
}

$db->query('SELECT COUNT(*) AS `n` FROM `streams_series` `s` JOIN (SELECT `e`.`series_id`, MAX(`st`.`added`) AS `newest` FROM `streams_episodes` `e` JOIN `streams` `st` ON `st`.`id` = `e`.`stream_id` GROUP BY `e`.`series_id`) `x` ON `x`.`series_id` = `s`.`id` WHERE `s`.`last_modified` <> `x`.`newest`;');
printf("series: last updated to set from newest episode: %d\n", (int) $db->get_row()['n']);
if ($rApply) {
	$db->query('UPDATE `streams_series` `s` JOIN (SELECT `e`.`series_id`, MAX(`st`.`added`) AS `newest` FROM `streams_episodes` `e` JOIN `streams` `st` ON `st`.`id` = `e`.`stream_id` GROUP BY `e`.`series_id`) `x` ON `x`.`series_id` = `s`.`id` SET `s`.`last_modified` = `x`.`newest` WHERE `s`.`last_modified` <> `x`.`newest`;');
	echo "applied\n";
} else {
	echo "dry run: add --apply to write\n";
}
