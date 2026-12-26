<?php
/**
 * XC_DM one-off TMDB fill (runs on MAIN): fills the TMDB info that the Odin sync
 * leaves empty, using the panel's own TMDB client and matching rules.
 *   movies : type 2 rows with no tmdb_id in movie_properties. Keeps
 *            stream_display_name, stream_icon and the existing poster; fills
 *            tmdb_id, plot, cast, director, genre, country, runtime, rating,
 *            backdrop and trailer.
 *   series : streams_series rows missing tmdb_id, plot or trailer. Keeps title and
 *            cover (the Odin sync matches series by title + category); fills only
 *            fields that are empty.
 * Resumable: matched rows carry a tmdb_id and are not selected again; rows with no
 * match are listed in nomatch-*.txt and skipped on the next run.
 *
 * php tmdb_fill.php [--apply] [--only=movies|series] [--limit=N]
 * Log: /root/tmdb-fill/fill.log (one line per row: id | name | -> TMDB title (year) #id)
 */
require "/home/xc_vm/bootstrap.php";
XC_Bootstrap::boot(XC_Bootstrap::CONTEXT_CLI);

use XcVm\Core\Config\SettingsManager;
use XcVm\Core\Events\EventDispatcher;
use XcVm\Core\Events\Stream\StreamsChangedEvent;
use XcVm\Domain\Vod\TmdbCron;
use XcVm\Domain\Vod\TMDbService;
use XcVm\Domain\Vod\VodItemImporter;

$rApply = in_array('--apply', $argv, true);
$rOnly = null;
$rLimit = 0;
$rFrom = 0;
foreach ($argv as $a) {
	if (str_starts_with($a, '--only=')) {
		$rOnly = substr($a, 7);
	}
	if (str_starts_with($a, '--from=')) {
		$rFrom = (int) substr($a, 7);
	}
	if (str_starts_with($a, '--limit=')) {
		$rLimit = (int) substr($a, 8);
	}
}
$rDir = '/root/tmdb-fill';
$db = \XcVm\Infrastructure\Database\DatabaseFactory::get();
TMDbService::requireLibrary();
$rKey = SettingsManager::getString('tmdb_api_key');
$rLang = SettingsManager::getString('tmdb_language') ?: 'en';
$rTmdb = new \TMDB($rKey, $rLang);
// "IT - " titles are Italian: searched (and described) in Italian.
$rTmdbIt = new \TMDB($rKey, 'it');
$rMatch = new ReflectionMethod(TmdbCron::class, 'findBestMatch');
$rMatch->setAccessible(true);
$rParse = (string) SettingsManager::get('parse_type');
$rLog = fopen($rDir . '/fill.log', 'a');

function say(string $s): void {
	global $rLog;
	$l = date('Y-m-d H:i:s') . ' ' . $s;
	fwrite($rLog, $l . "\n");
	echo $l, "\n";
}

/** About 3-4 TMDB calls per item: stay well under TMDB's ~40 requests/second. */
function pace(): void {
	usleep(120000);
}

function nomatch(string $rWhat): array {
	global $rDir;
	$f = "$rDir/nomatch-$rWhat.txt";
	return is_file($f) ? array_flip(array_filter(array_map('intval', file($f)))) : [];
}

function addNomatch(string $rWhat, int $rId): void {
	global $rDir, $rApply;
	if ($rApply) {
		file_put_contents("$rDir/nomatch-$rWhat.txt", $rId . "\n", FILE_APPEND);
	}
}

/** [title to search, TMDB client]: an "IT - " tag is dropped and Italian used. */
function lang(string $rName): array {
	global $rTmdb, $rTmdbIt;
	if (preg_match('/^IT\s*[-|:]\s*(.+)$/iu', $rName, $m)) {
		return [trim($m[1]), $rTmdbIt];
	}
	return [$rName, $rTmdb];
}

/** Search TMDB the way the panel's TMDB cron does; 0 = no confident match. */
function search(string $rName, string $rType): int {
	global $rTmdb;
	[$rTitle, $rClient] = lang($rName);
	$id = searchWith($rTitle, $rType, $rClient);
	if ($id <= 0 && $rClient !== $rTmdb) {
		// Many "IT - " titles are the English title: try English too.
		$id = searchWith($rTitle, $rType, $rTmdb);
	}
	return $id;
}

function searchWith(string $rName, string $rType, \TMDB $rTmdb): int {
	global $rMatch, $rParse;
	$rRelease = VodItemImporter::parserelease($rName, $rParse);
	$rTitle = VodItemImporter::releaseTitle($rRelease) ?: $rName;
	$rAlt = null;
	if (isset($rRelease['group'])) {
		$rAlt = $rTitle . '-' . $rRelease['group'];
	} elseif (isset($rRelease['alternative_title'])) {
		$rAlt = $rTitle . ' - ' . $rRelease['alternative_title'];
	}
	$rYear = isset($rRelease['year']) ? (string) $rRelease['year'] : null;
	try {
		return (int) $rMatch->invoke(null, $rTmdb, $rTitle, $rAlt, $rYear, $rType);
	} catch (\Throwable $e) {
		say("  search error: " . $e->getMessage());
		return 0;
	}
}

/**
 * Second check on a match: the TMDB title (local or original) must be close to
 * ours, and every number in our title (sequel numbers) must be in it too, so
 * "Terminator 2" never takes the data of "Terminator".
 */
function sameTitle(string $rName, array $rTitles): bool {
	$t = lang($rName)[0];
	$t = trim(preg_replace('/\((19|20)\d{2}\)|\b(19|20)\d{2}\s*$/', '', $t));
	$norm = fn($x) => trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtoupper((string) $x)));
	$a = $norm($t);
	preg_match_all('/\d+/', $a, $nums);
	foreach (array_filter($rTitles) as $c) {
		$b = $norm($c);
		$pct = 0;
		similar_text($a, $b, $pct);
		$numsOk = true;
		foreach ($nums[0] as $n) {
			if (!preg_match('/\b' . $n . '\b/', $b)) {
				$numsOk = false;
			}
		}
		if ($numsOk && ($pct >= 70 || $a === $b)) {
			return true;
		}
	}
	return false;
}

function names(array $rList, string $rKey, int $rMax, ?callable $rKeep = null): string {
	$r = [];
	foreach ($rList as $m) {
		if (count($r) >= $rMax) {
			break;
		}
		if ($rKeep && !$rKeep($m)) {
			continue;
		}
		if (!in_array($m[$rKey], $r, true)) {
			$r[] = $m[$rKey];
		}
	}
	return implode(', ', $r);
}

// ─── Movies ───────────────────────────────────────────────────────────────
function fillMovies(): void {
	global $db, $rApply, $rLimit, $rFrom;
	$skip = nomatch('movies');
	$db->query('SELECT `id`, `stream_display_name`, `movie_properties`, `year` FROM `streams` WHERE `type` = 2 AND (`movie_properties` IS NULL OR `movie_properties` NOT LIKE \'%"tmdb_id"%\') ORDER BY `id` ASC;');
	$rows = array_values(array_filter($db->get_rows(), fn($r) => !isset($skip[(int) $r['id']]) && (int) $r['id'] >= $rFrom));
	if ($rLimit) {
		$rows = array_slice($rows, 0, $rLimit);
	}
	say(sprintf('movies: %d to fill (%d skipped as no match before)%s', count($rows), count($skip), $rApply ? '' : ' [DRY RUN]'));
	$n = $ok = $miss = 0;
	$changed = [];
	foreach ($rows as $r) {
		$n++;
		$id = (int) $r['id'];
		$name = (string) $r['stream_display_name'];
		$tid = search($name, 'movie');
		pace();
		if ($tid <= 0) {
			$miss++;
			say("movie $id | $name | no match");
			addNomatch('movies', $id);
			continue;
		}
		$rClient = lang($name)[1];
		try {
			$m = $rClient->getMovie($tid);
			$d = json_decode($m->getJSON(), true);
			$trailer = empty($d['title']) ? '' : (string) $m->getTrailer();
			if (!empty($d['title']) && $trailer === '' && $rClient !== $GLOBALS['rTmdb']) {
				$trailer = (string) $GLOBALS['rTmdb']->getMovie($tid)->getTrailer();
			}
		} catch (\Throwable $e) {
			say("movie $id | $name | TMDB error " . $e->getMessage());
			continue;
		}
		pace();
		if (empty($d['title'])) {
			// Error answer (rate limit, network): leave the row for the next run.
			say("movie $id | $name | empty TMDB answer, left for later");
			sleep(2);
			continue;
		}
		$titles = [$d['title'] ?? '', $d['original_title'] ?? ''];
		if ($rClient !== $GLOBALS['rTmdb'] && !sameTitle($name, $titles)) {
			// Matched by the English title: compare with TMDB's English title.
			$titles[] = json_decode($GLOBALS['rTmdb']->getMovie($tid)->getJSON(), true)['title'] ?? '';
		}
		if (!sameTitle($name, $titles)) {
			$miss++;
			say("movie $id | $name | rejected TMDB match: {$d['title']} (" . substr((string) ($d['release_date'] ?? ''), 0, 4) . ") #$tid");
			addNomatch('movies', $id);
			continue;
		}
		$old = json_decode((string) $r['movie_properties'], true) ?: [];
		$poster = (string) ($old['movie_image'] ?? '');
		if ($poster === '' || !preg_match('#\.(jpe?g|png|webp)$#i', $poster)) {
			// Odin's poster is kept; only an empty or broken one is replaced.
			$poster = $d['poster_path'] ? 'https://image.tmdb.org/t/p/w600_and_h900_bestv2' . $d['poster_path'] : $poster;
		}
		$bg = $d['backdrop_path'] ? ['https://image.tmdb.org/t/p/w1280' . $d['backdrop_path']] : [];
		$sec = intval($d['runtime'] ?? 0) * 60;
		$cast = names($d['credits']['cast'] ?? [], 'name', 5);
		$dir = names($d['credits']['crew'] ?? [], 'name', 5, fn($c) => ($c['department'] ?? '') === 'Directing' || ($c['known_for_department'] ?? '') === 'Directing');
		$props = [
			'kinopoisk_url' => 'https://www.themoviedb.org/movie/' . $d['id'],
			'tmdb_id' => $d['id'],
			'name' => $name,
			'o_name' => $d['original_title'] ?? $name,
			'cover_big' => $poster,
			'movie_image' => $poster,
			'release_date' => $d['release_date'] ?? ($old['release_date'] ?? ''),
			'episode_run_time' => $d['runtime'] ?? 0,
			'youtube_trailer' => $trailer,
			'director' => $dir,
			'actors' => $cast,
			'cast' => $cast,
			'description' => $d['overview'] ?? '',
			'plot' => $d['overview'] ?? '',
			'age' => '',
			'mpaa_rating' => '',
			'rating_count_kinopoisk' => 0,
			'country' => $d['production_countries'][0]['name'] ?? '',
			'genre' => names($d['genres'] ?? [], 'name', 3),
			'backdrop_path' => $bg,
			'duration_secs' => $sec,
			'duration' => sprintf('%02d:%02d:%02d', $sec / 3600, ($sec / 60) % 60, $sec % 60),
			'video' => [],
			'audio' => [],
			'bitrate' => 0,
			'rating' => $d['vote_average'] ?? 0,
		];
		$year = $r['year'] ?: (preg_match('/^\d{4}/', (string) ($d['release_date'] ?? ''), $y) ? (int) $y[0] : null);
		$ok++;
		say(sprintf('movie %d | %s | -> %s (%s) #%d%s', $id, $name, $d['title'], substr((string) ($d['release_date'] ?? ''), 0, 4), $d['id'], $trailer ? ' trailer' : ''));
		if ($rApply) {
			$db->query('UPDATE `streams` SET `movie_properties` = ?, `year` = ?, `rating` = ? WHERE `id` = ?;', json_encode($props, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $year, (float) ($d['vote_average'] ?? 0), $id);
			$changed[] = $id;
			if (count($changed) >= 500) {
				EventDispatcher::dispatch(new StreamsChangedEvent($changed));
				$changed = [];
			}
		}
		if ($n % 200 == 0) {
			say("movies progress: $n done, $ok filled, $miss no match");
		}
	}
	if ($changed) {
		EventDispatcher::dispatch(new StreamsChangedEvent($changed));
	}
	say("movies: $n checked, $ok filled, $miss no match");
}

// ─── Series ───────────────────────────────────────────────────────────────
function fillSeries(): void {
	global $db, $rApply, $rLimit, $rFrom;
	$skip = nomatch('series');
	$db->query('SELECT * FROM `streams_series` WHERE `tmdb_id` IS NULL OR `tmdb_id` = 0 OR `plot` IS NULL OR `plot` = \'\' OR `youtube_trailer` IS NULL OR `youtube_trailer` = \'\' ORDER BY `id` ASC;');
	$rows = array_values(array_filter($db->get_rows(), fn($r) => !isset($skip[(int) $r['id']]) && (int) $r['id'] >= $rFrom));
	if ($rLimit) {
		$rows = array_slice($rows, 0, $rLimit);
	}
	say(sprintf('series: %d to check (%d skipped as no match before)%s', count($rows), count($skip), $rApply ? '' : ' [DRY RUN]'));
	$n = $ok = $miss = 0;
	foreach ($rows as $r) {
		$n++;
		$id = (int) $r['id'];
		$title = (string) $r['title'];
		$tid = (int) $r['tmdb_id'];
		$found = false;
		if ($tid <= 0) {
			$tid = search($title, 'tv');
			$found = true;
			pace();
		}
		if ($tid <= 0) {
			$miss++;
			say("series $id | $title | no match");
			addNomatch('series', $id);
			continue;
		}
		try {
			$d = json_decode(lang($title)[1]->getTVShow($tid)->getJSON(), true);
		} catch (\Throwable $e) {
			say("series $id | $title | TMDB error " . $e->getMessage());
			continue;
		}
		pace();
		if (empty($d['id']) || empty($d['name'])) {
			say("series $id | $title | empty TMDB answer, left for later");
			sleep(2);
			continue;
		}
		$titles = [$d['name'] ?? '', $d['original_name'] ?? ''];
		if ($found && lang($title)[1] !== $GLOBALS['rTmdb'] && !sameTitle($title, $titles)) {
			$titles[] = json_decode($GLOBALS['rTmdb']->getTVShow($tid)->getJSON(), true)['name'] ?? '';
		}
		if ($found && !sameTitle($title, $titles)) {
			$miss++;
			say("series $id | $title | rejected TMDB match: {$d['name']} #$tid");
			addNomatch('series', $id);
			continue;
		}
		$set = [];
		$empty = fn($k) => !isset($r[$k]) || trim((string) $r[$k]) === '' || (string) $r[$k] === '0' || (string) $r[$k] === '[]';
		if ($found) {
			$set['tmdb_id'] = (int) $d['id'];
		}
		if ($empty('plot') && !empty($d['overview'])) {
			$set['plot'] = $d['overview'];
		}
		if ($empty('youtube_trailer')) {
			$t = (string) TMDbService::getSeriesTrailer((int) $d['id'], lang($title)[1] === $GLOBALS['rTmdbIt'] ? 'it' : null);
			if ($t === '' && lang($title)[1] === $GLOBALS['rTmdbIt']) {
				$t = (string) TMDbService::getSeriesTrailer((int) $d['id'], 'en');
			}
			pace();
			if ($t !== '') {
				$set['youtube_trailer'] = $t;
			}
		}
		if ($empty('cast') && ($c = names($d['credits']['cast'] ?? [], 'name', 5)) !== '') {
			$set['cast'] = $c;
		}
		if ($empty('director') && ($c = names($d['credits']['crew'] ?? [], 'name', 5, fn($m) => ($m['department'] ?? '') === 'Directing' || ($m['known_for_department'] ?? '') === 'Directing')) !== '') {
			$set['director'] = $c;
		}
		if ($empty('genre') && ($c = names($d['genres'] ?? [], 'name', 3)) !== '') {
			$set['genre'] = $c;
		}
		if ($empty('rating') && !empty($d['vote_average'])) {
			$set['rating'] = (int) round((float) $d['vote_average']);
		}
		if ($empty('release_date') && !empty($d['first_air_date'])) {
			$set['release_date'] = $d['first_air_date'];
		}
		if ($empty('episode_run_time') && !empty($d['episode_run_time'][0])) {
			$set['episode_run_time'] = (int) $d['episode_run_time'][0];
		}
		if ($empty('backdrop_path') && !empty($d['backdrop_path'])) {
			$set['backdrop_path'] = json_encode(['https://image.tmdb.org/t/p/w1280' . $d['backdrop_path']], JSON_UNESCAPED_SLASHES);
		}
		if ($empty('cover') && !empty($d['poster_path'])) {
			$set['cover'] = $set['cover_big'] = 'https://image.tmdb.org/t/p/w600_and_h900_bestv2' . $d['poster_path'];
		}
		$ok++;
		say(sprintf('series %d | %s | -> %s (%s) #%d | %s', $id, $title, $d['name'], substr((string) ($d['first_air_date'] ?? ''), 0, 4), $d['id'], $set ? implode(',', array_keys($set)) : 'nothing new'));
		if ($rApply && $set) {
			$set['last_modified'] = time();
			$cols = implode(', ', array_map(fn($k) => "`$k` = ?", array_keys($set)));
			$db->query("UPDATE `streams_series` SET $cols WHERE `id` = ?;", ...array_merge(array_values($set), [$id]));
		}
		if ($n % 200 == 0) {
			say("series progress: $n done, $ok matched, $miss no match");
		}
	}
	say("series: $n checked, $ok matched, $miss no match");
}

if (!$rOnly || $rOnly === 'movies') {
	fillMovies();
}
if (!$rOnly || $rOnly === 'series') {
	fillSeries();
}
