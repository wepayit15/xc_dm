<?php
/**
 * XC_DM daily Odin sync (runs on MAIN): keeps movies, series and four live event
 * categories the same as Odin's lines.
 *   movies : xui_movies playlist  -> type 2, direct-proxy on server_id
 *   series : xc_dm_series playlist + player_api get_series (details) -> type 5 + streams_series
 *   live   : xui_one playlist, only the configured groups -> type 1, on-demand on server_id
 * New items are added, items Odin no longer lists are deleted. Deletes are skipped
 * for a section (and reported) when they would remove more than max_delete_ratio
 * of it, or when its list came back empty: an Odin outage must not empty the panel.
 *
 * php odin_sync.php [--apply] [--only=movies|series|live]
 * Writes a one-line summary per section to /root/vod-sync/sync.log.
 */
require "/home/xc_vm/bootstrap.php";
XC_Bootstrap::boot(XC_Bootstrap::CONTEXT_CLI);

use XcVm\Core\Events\EventDispatcher;
use XcVm\Core\Events\Stream\StreamsChangedEvent;
use XcVm\Domain\Stream\StreamRepository;

$rApply = in_array('--apply', $argv, true);
$rOnly = null;
foreach ($argv as $a) {
	if (str_starts_with($a, '--only=')) {
		$rOnly = substr($a, 7);
	}
}
$rCfg = json_decode((string) file_get_contents(__DIR__ . '/config.json'), true);
$db = \XcVm\Infrastructure\Database\DatabaseFactory::get();
$GLOBALS['rServers'] = \XcVm\Domain\Server\ServerRepository::getAll();
$rSid = (int) $rCfg['server_id'];
$rMaxRatio = (float) ($rCfg['max_delete_ratio'] ?? 0.10);
$rLog = [];

function say(string $s): void {
	echo date('H:i:s') . ' ' . $s . "\n";
}

function fetch(string $rUrl, int $rTimeout = 240): ?string {
	$ch = curl_init($rUrl);
	curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $rTimeout, CURLOPT_CONNECTTIMEOUT => 20, CURLOPT_FOLLOWLOCATION => true, CURLOPT_USERAGENT => 'XC_DM-sync']);
	$rBody = curl_exec($ch);
	$rCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
	curl_close($ch);
	return ($rBody !== false && $rCode === 200 && strlen($rBody) > 10) ? $rBody : null;
}

/**
 * A playlist with at least one item of $rKind, or null. Odin under load (its
 * busy evening hour) can answer 200 with an incomplete list: on 2026-12-28 at
 * 17:00 the movie list came back without a movie and the day's new movies were
 * not taken. A missing or empty list is fetched again after `retry_minutes`
 * (default 10), up to `retries` more times (default 3).
 */
function fetchList(string $rUrl, string $rKind, int $rTimeout = 240): ?string {
	global $rCfg;
	$rRetries = max(0, (int) ($rCfg['retries'] ?? 3));
	$rWait = max(1, (int) ($rCfg['retry_minutes'] ?? 10)) * 60;
	for ($rTry = 0; ; $rTry++) {
		$rBody = fetch($rUrl, $rTimeout);
		if ($rBody !== null) {
			foreach (parseM3u($rBody) as $i) {
				if ($i['kind'] === $rKind) {
					return $rBody;
				}
			}
		}
		if ($rTry >= $rRetries) {
			return $rBody;
		}
		say(sprintf('%s list %s, trying again in %d min (%d of %d)', $rKind, $rBody === null ? 'not reachable' : 'empty', $rWait / 60, $rTry + 1, $rRetries));
		sleep($rWait);
	}
}

/** @return array<int, array{group:string,logo:string,name:string,url:string,kind:string}> */
function parseM3u(string $rBody): array {
	$rOut = [];
	$cur = null;
	foreach (preg_split("/\r?\n/", $rBody) as $l) {
		if (str_starts_with($l, '#EXTINF')) {
			preg_match('/group-title="([^"]*)"/', $l, $g);
			preg_match('/tvg-logo="([^"]*)"/', $l, $lg);
			preg_match('/tvg-name="([^"]*)"/', $l, $tn);
			$cur = ['group' => trim($g[1] ?? ''), 'logo' => $lg[1] ?? '', 'name' => trim(($tn[1] ?? '') !== '' ? $tn[1] : substr($l, strrpos($l, ',') + 1))];
			continue;
		}
		$l = trim($l);
		if ($l === '' || $l[0] === '#' || !$cur) {
			$cur = null;
			continue;
		}
		$cur['url'] = $l;
		$cur['kind'] = str_contains($l, '/movie/') ? 'movie' : (str_contains($l, '/series/') ? 'series' : 'live');
		$rOut[] = $cur;
		$cur = null;
	}
	return $rOut;
}

/** Odin's own ID of a movie or episode, from its play URL (/movie|series/u/p/ID.ext). */
function odinId(string $rUrl): int {
	return preg_match('#/(\d+)\.[A-Za-z0-9]+$#', (string) parse_url($rUrl, PHP_URL_PATH), $m) ? (int) $m[1] : 0;
}

/**
 * Odin's "added" time of the day's new movies, by Odin ID: one get_vod_info each,
 * at most `added_lookups` (default 300). A movie it can't get keeps the sync time.
 */
function odinMovieAdded(array $rNew, string $rQuery): array {
	global $rCfg;
	$rOut = [];
	$rMax = (int) ($rCfg['added_lookups'] ?? 300);
	if (count($rNew) > $rMax) {
		say(sprintf('movies: %d new, more than %d: Odin added dates not looked up', count($rNew), $rMax));
		return $rOut;
	}
	foreach ($rNew as $i) {
		$rId = odinId($i['url']);
		if ($rId && ($rBody = fetch($rCfg['host'] . '/player_api.php?' . $rQuery . '&action=get_vod_info&vod_id=' . $rId, 30))) {
			$rAdded = (int) ((json_decode($rBody, true) ?: [])['movie_data']['added'] ?? 0);
			if ($rAdded > 0) {
				$rOut[$rId] = $rAdded;
			}
		}
	}
	return $rOut;
}

/**
 * Odin's "added" time of the day's new episodes, by Odin episode ID: one
 * get_series_info per series that has new episodes, at most `added_lookups`.
 * $rApi is get_series by lower-case name.
 */
function odinEpisodeAdded(array $rNew, array $rApi, string $rQuery): array {
	global $rCfg;
	$rOut = [];
	$rSeries = [];
	foreach ($rNew as $i) {
		$rSid = (int) ($rApi[mb_strtolower($i['title'])]['series_id'] ?? 0);
		if ($rSid) {
			$rSeries[$rSid] = true;
		}
	}
	$rMax = (int) ($rCfg['added_lookups'] ?? 300);
	if (count($rSeries) > $rMax) {
		say(sprintf('series: %d series with new episodes, more than %d: Odin added dates not looked up', count($rSeries), $rMax));
		return $rOut;
	}
	foreach (array_keys($rSeries) as $rSid) {
		$rBody = fetch($rCfg['host'] . '/player_api.php?' . $rQuery . '&action=get_series_info&series_id=' . $rSid, 60);
		foreach ((($rBody ? json_decode($rBody, true) : null)['episodes'] ?? []) as $rSeason) {
			foreach ((array) $rSeason as $e) {
				if ((int) ($e['id'] ?? 0) && (int) ($e['added'] ?? 0) > 0) {
					$rOut[(int) $e['id']] = (int) $e['added'];
				}
			}
		}
	}
	return $rOut;
}

function ext(string $rUrl, string $rDefault): string {
	$e = strtolower(pathinfo(parse_url($rUrl, PHP_URL_PATH) ?: '', PATHINFO_EXTENSION));
	return $e !== '' ? $e : $rDefault;
}

function categories(string $rType): array {
	global $db;
	$c = [];
	$db->query('SELECT `id`, `category_name` FROM `streams_categories` WHERE `category_type` = ?;', $rType);
	foreach ($db->get_rows() as $r) {
		$c[mb_strtoupper(trim($r['category_name']))] = (int) $r['id'];
	}
	return $c;
}

function category(string $rType, string $rName): int {
	global $db, $rApply;
	$c = categories($rType);
	$k = mb_strtoupper(trim($rName));
	if (isset($c[$k])) {
		return $c[$k];
	}
	if (!$rApply) {
		return -1;
	}
	$db->query('SELECT IFNULL(MAX(`cat_order`), 0) AS m FROM `streams_categories`;');
	$o = (int) $db->get_row()['m'] + 1;
	$db->query('INSERT INTO `streams_categories`(`category_type`, `category_name`, `parent_id`, `cat_order`, `is_adult`) VALUES(?, ?, 0, ?, ?);', $rType, $rName, $o, (int) (mb_strtoupper(trim($rName)) === 'ADULTS'));
	return (int) $db->last_insert_id();
}

/** Deletes are allowed unless the list is empty or they would take more than the ratio. */
function deletesAllowed(int $rWant, int $rHave, int $rGone, string $rWhat): bool {
	global $rMaxRatio, $rLog;
	if ($rWant === 0) {
		$rLog[] = "$rWhat: Odin list empty, nothing deleted";
		return false;
	}
	if ($rHave > 0 && $rGone > max(5, (int) floor($rHave * $rMaxRatio))) {
		$rLog[] = "$rWhat: $rGone of $rHave would be deleted (over " . ($rMaxRatio * 100) . "%), deletes skipped";
		return false;
	}
	return true;
}

function bouquetAdd(int $rBid, string $rField, array $rIDs): void {
	global $db;
	if (!$rIDs) {
		return;
	}
	$db->query("SELECT `$rField` FROM `bouquets` WHERE `id` = ?;", $rBid);
	if ($db->num_rows() === 0) {
		return;
	}
	$all = json_decode($db->get_row()[$rField] ?: '[]', true) ?: [];
	$all = array_values(array_unique(array_merge(array_map('intval', $all), $rIDs)));
	$db->query("UPDATE `bouquets` SET `$rField` = ? WHERE `id` = ?;", json_encode($all), $rBid);
}

function bouquetId(string $rName): int {
	global $db;
	$db->query('SELECT `id` FROM `bouquets` WHERE `bouquet_name` = ? ORDER BY `id` LIMIT 1;', $rName);
	return $db->num_rows() ? (int) $db->get_row()['id'] : 0;
}

function changed(array $rIDs): void {
	foreach (array_chunk($rIDs, 1000) as $ch) {
		EventDispatcher::dispatch(new StreamsChangedEvent($ch));
	}
}

// ─── Movies ───────────────────────────────────────────────────────────────
function syncMovies(): void {
	global $db, $rCfg, $rApply, $rSid, $rLog;
	$c = $rCfg['movies'];
	$rBody = fetchList($rCfg['host'] . '/get.php?username=' . urlencode($c['user']) . '&password=' . urlencode($c['pass']) . '&type=m3u_plus&output=mpegts', 'movie');
	if ($rBody === null) {
		$rLog[] = 'movies: playlist not reachable, nothing changed';
		return;
	}
	$want = [];
	foreach (parseM3u($rBody) as $i) {
		if ($i['kind'] === 'movie') {
			$want[md5($i['url'])] = $i;
		}
	}
	$have = [];
	$db->query('SELECT `id`, `import_source_hash` FROM `streams` WHERE `type` = 2 AND `direct_proxy` = 1 AND `import_source_hash` IS NOT NULL;');
	foreach ($db->get_rows() as $r) {
		$have[$r['import_source_hash']] = (int) $r['id'];
	}
	$new = array_diff_key($want, $have);
	$gone = array_diff_key($have, $want);
	$del = deletesAllowed(count($want), count($have), count($gone), 'movies');
	$added = [];
	if ($rApply) {
		$adult = 0;
		$db->query('SELECT IFNULL(MAX(`order`), 0) AS m FROM `streams`;');
		$order = (int) $db->get_row()['m'];
		$bMovies = bouquetId('MOVIES');
		$bAdult = bouquetId('ADULT MOVIES');
		$toMovies = $toAdult = [];
		$odinAdded = $new ? odinMovieAdded($new, 'username=' . urlencode($c['user']) . '&password=' . urlencode($c['pass'])) : [];
		foreach ($new as $h => $i) {
			$cid = category('movie', $i['group'] ?: 'OTHERS');
			$year = preg_match('/\((19|20)\d{2}\)/', $i['name'], $ym) ? (int) trim($ym[0], '()') : null;
			$props = ['name' => $i['name'], 'o_name' => $i['name'], 'cover_big' => $i['logo'], 'movie_image' => $i['logo'], 'release_date' => $year ? (string) $year : '', 'plot' => '', 'cast' => '', 'director' => '', 'genre' => '', 'duration_secs' => 0, 'duration' => '', 'rating' => 0, 'backdrop_path' => [], 'youtube_trailer' => ''];
			$db->query('INSERT INTO `streams`(`type`, `category_id`, `stream_display_name`, `stream_source`, `import_source_hash`, `stream_icon`, `movie_properties`, `read_native`, `target_container`, `order`, `added`, `direct_source`, `direct_proxy`, `movie_symlink`, `year`) VALUES(2, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, 1, 1, 0, ?);',
				json_encode([$cid]), $i['name'], json_encode([$i['url']], JSON_UNESCAPED_SLASHES), $h, $i['logo'], json_encode($props, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), ext($i['url'], 'mp4'), ++$order, $odinAdded[odinId($i['url'])] ?? time(), $year);
			$id = (int) $db->last_insert_id();
			$db->query('INSERT INTO `streams_servers`(`stream_id`, `server_id`, `parent_id`, `on_demand`) VALUES(?, ?, NULL, 0);', $id, $rSid);
			$added[] = $id;
			if (mb_strtoupper($i['group']) === 'ADULTS') {
				$toAdult[] = $id;
			} else {
				$toMovies[] = $id;
			}
		}
		if ($bMovies) {
			bouquetAdd($bMovies, 'bouquet_movies', $toMovies);
		}
		if ($bAdult) {
			bouquetAdd($bAdult, 'bouquet_movies', $toAdult);
		}
		changed($added);
		if ($del && $gone) {
			StreamRepository::deleteStreams(array_values($gone));
		}
	}
	$rLog[] = sprintf('movies: Odin %d, here %d, added %d, deleted %d', count($want), count($have), count($new), $del ? count($gone) : 0);
}

// ─── Series ───────────────────────────────────────────────────────────────
function syncSeries(): void {
	global $db, $rCfg, $rApply, $rSid, $rLog;
	$c = $rCfg['series'];
	$q = 'username=' . urlencode($c['user']) . '&password=' . urlencode($c['pass']);
	$rBody = fetchList($rCfg['host'] . '/get.php?' . $q . '&type=m3u_plus&output=mpegts', 'series', 600);
	if ($rBody === null) {
		$rLog[] = 'series: playlist not reachable, nothing changed';
		return;
	}
	$want = [];
	foreach (parseM3u($rBody) as $i) {
		if ($i['kind'] === 'series' && preg_match('/^(.*?)[\s._-]*[Ss](\d{1,3})\s*[Ee](\d{1,4})\b/', $i['name'], $m)) {
			$i['title'] = trim($m[1], " -");
			$i['season'] = (int) $m[2];
			$i['ep'] = (int) $m[3];
			$want[md5($i['url'])] = $i;
		}
	}
	unset($rBody);
	$have = [];
	$db->query('SELECT `id`, `import_source_hash` FROM `streams` WHERE `type` = 5 AND `direct_proxy` = 1 AND `import_source_hash` IS NOT NULL;');
	foreach ($db->get_rows() as $r) {
		$have[$r['import_source_hash']] = (int) $r['id'];
	}
	$new = array_diff_key($want, $have);
	$gone = array_diff_key($have, $want);
	$del = deletesAllowed(count($want), count($have), count($gone), 'series episodes');
	$newSeries = 0;
	$emptied = 0;
	if ($rApply) {
		$added = [];
		$newSeriesIds = [];
		if ($new) {
			// Odin's details for every series (one call), by title.
			$api = [];
			$rApi = fetch($rCfg['host'] . '/player_api.php?' . $q . '&action=get_series', 300);
			foreach (($rApi ? (json_decode($rApi, true) ?: []) : []) as $s) {
				$api[mb_strtolower(trim((string) $s['name']))] = $s;
			}
			// The series here, by title and category.
			$here = [];
			$db->query('SELECT `id`, `title`, `category_id` FROM `streams_series`;');
			foreach ($db->get_rows() as $r) {
				$cid = (int) ((json_decode($r['category_id'] ?: '[]', true) ?: [0])[0] ?? 0);
				$here[mb_strtolower(trim($r['title'])) . '|' . $cid] = (int) $r['id'];
			}
			$odinAdded = odinEpisodeAdded($new, $api, $q);
			$db->query('SELECT IFNULL(MAX(`order`), 0) AS m FROM `streams`;');
			$order = (int) $db->get_row()['m'];
			foreach ($new as $h => $i) {
				$epAdded = $odinAdded[odinId($i['url'])] ?? time();
				$cid = category('series', $i['group'] ?: 'OTHERS');
				$key = mb_strtolower($i['title']) . '|' . $cid;
				if (!isset($here[$key])) {
					$o = $api[mb_strtolower($i['title'])] ?? [];
					$cover = ($o['cover'] ?? '') ?: $i['logo'];
					$bd = $o['backdrop_path'] ?? [];
					$db->query('INSERT INTO `streams_series`(`title`, `category_id`, `cover`, `cover_big`, `genre`, `plot`, `cast`, `rating`, `director`, `release_date`, `last_modified`, `tmdb_id`, `seasons`, `episode_run_time`, `backdrop_path`, `youtube_trailer`, `tmdb_language`, `year`, `plex_uuid`, `similar`) VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, "[]", ?, ?, ?, "en", ?, "", "[]");',
						trim((string) ($o['name'] ?? '')) ?: $i['title'], json_encode([$cid]), $cover, $cover, $o['genre'] ?? '', $o['plot'] ?? '', $o['cast'] ?? '', (int) round((float) ($o['rating'] ?? 0)), $o['director'] ?? '', $o['releaseDate'] ?? '', 0, (int) ($o['episode_run_time'] ?? 0), json_encode(is_array($bd) ? $bd : [], JSON_UNESCAPED_SLASHES), $o['youtube_trailer'] ?? '', preg_match('/^(19|20)\d{2}/', (string) ($o['releaseDate'] ?? ''), $y) ? (int) $y[0] : null);
					$here[$key] = (int) $db->last_insert_id();
					$newSeriesIds[] = $here[$key];
					$newSeries++;
				}
				$seriesId = $here[$key];
				$props = ['movie_image' => $i['logo'], 'cover_big' => $i['logo'], 'plot' => '', 'duration_secs' => 0, 'duration' => '', 'rating' => 0, 'season' => $i['season'], 'tmdb_id' => 0, 'release_date' => ''];
				$db->query('INSERT INTO `streams`(`type`, `stream_display_name`, `stream_source`, `import_source_hash`, `movie_properties`, `read_native`, `target_container`, `order`, `added`, `direct_source`, `direct_proxy`, `movie_symlink`, `series_no`) VALUES(5, ?, ?, ?, ?, 0, ?, ?, ?, 1, 1, 0, ?);',
					$i['name'], json_encode([$i['url']], JSON_UNESCAPED_SLASHES), $h, json_encode($props, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), ext($i['url'], 'mp4'), ++$order, $epAdded, $seriesId);
				$id = (int) $db->last_insert_id();
				$db->query('INSERT INTO `streams_episodes`(`season_num`, `episode_num`, `series_id`, `stream_id`) VALUES(?, ?, ?, ?);', $i['season'], $i['ep'], $seriesId, $id);
				$db->query('INSERT INTO `streams_servers`(`stream_id`, `server_id`, `parent_id`, `on_demand`) VALUES(?, ?, NULL, 0);', $id, $rSid);
				$db->query('UPDATE `streams_series` SET `last_modified` = GREATEST(`last_modified`, ?) WHERE `id` = ?;', $epAdded, $seriesId);
				$added[] = $id;
			}
			$b = bouquetId('SERIES');
			if ($b) {
				bouquetAdd($b, 'bouquet_series', $newSeriesIds);
			}
			changed($added);
		}
		if ($del && $gone) {
			StreamRepository::deleteStreams(array_values($gone));
			// A series left with no episode goes too.
			$db->query('SELECT `s`.`id` FROM `streams_series` `s` LEFT JOIN `streams_episodes` `e` ON `e`.`series_id` = `s`.`id` WHERE `e`.`id` IS NULL;');
			$empty = array_map(fn($r) => (int) $r['id'], $db->get_rows());
			if ($empty) {
				\XcVm\Domain\Vod\SeriesService::deleteSeriesByIds($empty);
				$emptied = count($empty);
			}
		}
	}
	$rLog[] = sprintf('series: Odin %d episodes, here %d, added %d (new series %d), deleted %d (series emptied %d)', count($want), count($have), count($new), $newSeries, $del ? count($gone) : 0, $emptied);
}

// ─── Live: the configured event categories ───────────────────────────────
function syncLive(): void {
	global $db, $rCfg, $rApply, $rSid, $rLog;
	$c = $rCfg['live'];
	$rBody = fetchList($rCfg['host'] . '/get.php?username=' . urlencode($c['user']) . '&password=' . urlencode($c['pass']) . '&type=m3u_plus&output=mpegts', 'live', 600);
	if ($rBody === null) {
		$rLog[] = 'live: playlist not reachable, nothing changed';
		return;
	}
	$byGroup = [];
	foreach (parseM3u($rBody) as $i) {
		if ($i['kind'] === 'live' && in_array($i['group'], $c['groups'], true)) {
			$byGroup[$i['group']][] = $i;
		}
	}
	unset($rBody);
	foreach ($c['groups'] as $g) {
		$want = $byGroup[$g] ?? [];
		$cid = category('live', $g);
		$have = [];
		if ($cid > 0) {
			$db->query('SELECT `id`, `stream_display_name` FROM `streams` WHERE `type` = 1 AND JSON_CONTAINS(`category_id`, ?);', (string) $cid);
			foreach ($db->get_rows() as $r) {
				$have[trim($r['stream_display_name'])][] = (int) $r['id'];
			}
		}
		$wantNames = [];
		foreach ($want as $i) {
			$wantNames[$i['name']] = $i;
		}
		$new = array_diff_key($wantNames, $have);
		$goneIds = [];
		foreach (array_diff_key($have, $wantNames) as $ids) {
			array_push($goneIds, ...$ids);
		}
		$del = deletesAllowed(count($wantNames), array_sum(array_map('count', $have)), count($goneIds), "live $g");
		// Bouquets that already hold this category's channels get the new ones.
		$bouquets = [];
		if ($have) {
			$some = array_merge(...array_values($have));
			$db->query('SELECT `id`, `bouquet_channels` FROM `bouquets`;');
			foreach ($db->get_rows() as $b) {
				$ch = array_map('intval', json_decode($b['bouquet_channels'] ?: '[]', true) ?: []);
				if (array_intersect($ch, $some)) {
					$bouquets[] = (int) $b['id'];
				}
			}
		}
		if ($rApply) {
			$added = [];
			$db->query('SELECT IFNULL(MAX(`order`), 0) AS m FROM `streams`;');
			$order = (int) $db->get_row()['m'];
			foreach ($new as $i) {
				$db->query('INSERT INTO `streams`(`type`, `category_id`, `stream_display_name`, `stream_source`, `stream_icon`, `read_native`, `target_container`, `order`, `added`, `direct_source`, `direct_proxy`, `gen_timestamps`, `allow_record`, `tv_archive_duration`, `custom_sid`, `notes`) VALUES(1, ?, ?, ?, ?, 0, "ts", ?, ?, 0, 0, 1, 0, 0, "", ?);',
					json_encode([$cid]), $i['name'], json_encode([$i['url']], JSON_UNESCAPED_SLASHES), $i['logo'], ++$order, time(), 'odin-sync');
				$id = (int) $db->last_insert_id();
				$db->query('INSERT INTO `streams_servers`(`stream_id`, `server_id`, `parent_id`, `on_demand`) VALUES(?, ?, NULL, 1);', $id, $rSid);
				$added[] = $id;
			}
			foreach ($bouquets as $b) {
				bouquetAdd($b, 'bouquet_channels', $added);
			}
			changed($added);
			if ($del && $goneIds) {
				// Stop them where they run, then delete.
				$db->query('SELECT DISTINCT `server_id` FROM `streams_servers` WHERE `stream_id` IN (' . implode(',', $goneIds) . ');');
				foreach ($db->get_rows() as $s) {
					\XcVm\Domain\Stream\StreamServerChange::stopOn($goneIds, (int) $s['server_id']);
				}
				StreamRepository::deleteStreams($goneIds);
			}
		}
		$rLog[] = sprintf('live %s: Odin %d, here %d, added %d, deleted %d', $g, count($wantNames), array_sum(array_map('count', $have)), count($new), $del ? count($goneIds) : 0);
	}
}

$t = microtime(true);
foreach (['movies' => 'syncMovies', 'series' => 'syncSeries', 'live' => 'syncLive'] as $k => $fn) {
	if ($rOnly === null || $rOnly === $k) {
		try {
			$fn();
		} catch (\Throwable $e) {
			$rLog[] = "$k: error " . get_class($e) . ': ' . $e->getMessage();
		}
	}
}
$line = date('Y-m-d H:i') . ($rApply ? '' : ' (dry run)') . ' | ' . implode(' | ', $rLog) . sprintf(' | %.0fs', microtime(true) - $t);
echo $line, "\n";
if ($rApply) {
	file_put_contents(__DIR__ . '/sync.log', $line . "\n", FILE_APPEND);
}
