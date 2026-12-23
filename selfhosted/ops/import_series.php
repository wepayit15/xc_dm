<?php
// XC_DM: import series from an M3U (episodes as direct-proxy VOD on one server), with
// the series metadata and season/episode numbers from Odin (exported read-only as JSONL).
// php import_series.php <m3u> <server_id> <odin_series.jsonl> <odin_eps.jsonl> [--apply]
require "/home/xc_vm/bootstrap.php";
XC_Bootstrap::boot(XC_Bootstrap::CONTEXT_CLI);
$db = \XcVm\Infrastructure\Database\DatabaseFactory::get();
[$self, $file, $sid, $fSeries, $fEps] = $argv; $sid = (int) $sid; $apply = in_array("--apply", $argv, true);
$cats = [];
$db->query("SELECT `id`, `category_name` FROM `streams_categories` WHERE `category_type` = \"series\";");
foreach ($db->get_rows() as $r) { $cats[mb_strtoupper(trim($r["category_name"]))] = (int) $r["id"]; }
$oSeries = []; foreach (file($fSeries) as $l) { $j = json_decode($l, true); $oSeries[(int) $j["id"]] = $j; }
$oEps = []; foreach (file($fEps) as $l) { $j = json_decode($l, true); $oEps[(int) $j["s"]] = $j; }
$have = [];
$db->query("SELECT `import_source_hash` FROM `streams` WHERE `type` = 5 AND `import_source_hash` IS NOT NULL;");
foreach ($db->get_rows() as $r) { $have[$r["import_source_hash"]] = true; }
$pat = "/^(.*?)[\\s._-]*[Ss](\\d{1,3})\\s*[Ee](\\d{1,4})\\b/";
$shows = []; $cur = null; $stat = ["eps" => 0, "dupe" => 0, "nocat" => 0, "odin_map" => 0, "name_map" => 0];
foreach (file($file, FILE_IGNORE_NEW_LINES) as $l) {
	$l = rtrim($l, "\r");
	if (strpos($l, "#EXTINF") === 0) {
		preg_match("/group-title=\"([^\"]*)\"/", $l, $g); preg_match("/tvg-logo=\"([^\"]*)\"/", $l, $lg); preg_match("/tvg-name=\"([^\"]*)\"/", $l, $tn);
		$cur = ["group" => trim($g[1] ?? ""), "logo" => $lg[1] ?? "", "name" => trim($tn[1] ?? substr($l, strrpos($l, ",") + 1))];
		continue;
	}
	if ($l === "" || $l[0] === "#" || !$cur || strpos($l, "/series/") === false) { $cur = null; continue; }
	$hash = md5($l);
	if (isset($have[$hash])) { $stat["dupe"]++; $cur = null; continue; }
	$have[$hash] = true;
	$cid = $cats[mb_strtoupper($cur["group"])] ?? null;
	if ($cid === null) { $stat["nocat"]++; $cur = null; continue; }
	$oid = (int) pathinfo(parse_url($l, PHP_URL_PATH) ?: "", PATHINFO_FILENAME);
	$ext = strtolower(pathinfo(parse_url($l, PHP_URL_PATH) ?: "", PATHINFO_EXTENSION)) ?: "mp4";
	preg_match($pat, $cur["name"], $m);
	if (isset($oEps[$oid]) && isset($oSeries[(int) $oEps[$oid]["se"]])) {
		$key = "o" . (int) $oEps[$oid]["se"]; $season = (int) $oEps[$oid]["sn"]; $ep = (int) $oEps[$oid]["e"]; $stat["odin_map"]++;
		if ($m) { $season = (int) $m[2]; $ep = (int) $m[3]; }
	} else {
		if (!$m) { $cur = null; continue; }
		$key = "n" . mb_strtolower(trim($m[1])) . "|" . $cid; $season = (int) $m[2]; $ep = (int) $m[3]; $stat["name_map"]++;
	}
	if (!isset($shows[$key])) {
		$shows[$key] = ["cid" => $cid, "title" => $m ? trim($m[1], " -") : $cur["name"], "odin" => $key[0] === "o" ? $oSeries[(int) substr($key, 1)] : null, "logo" => $cur["logo"], "eps" => []];
	}
	$shows[$key]["eps"][] = ["url" => $l, "hash" => $hash, "name" => $cur["name"], "logo" => $cur["logo"], "season" => $season, "ep" => $ep, "ext" => $ext];
	$stat["eps"]++; $cur = null;
}
echo "series ", count($shows), ", ", json_encode($stat), "\n";
$withMeta = count(array_filter($shows, fn($s) => $s["odin"] !== null)); echo "series with Odin metadata ", $withMeta, "\n";
if (!$apply) { exit(0); }

$db->query("SELECT IFNULL(MAX(`order`), 0) AS m FROM `streams`;"); $order = (int) $db->get_row()["m"];
$now = time(); $newSeries = []; $allEps = []; $n = 0;
foreach ($shows as $s) {
	$o = $s["odin"] ?? [];
	$title = trim((string) ($o["title"] ?? "")) ?: $s["title"];
	$cover = ($o["cover"] ?? "") ?: $s["logo"];
	$db->query("INSERT INTO `streams_series`(`title`, `category_id`, `cover`, `cover_big`, `genre`, `plot`, `cast`, `rating`, `director`, `release_date`, `last_modified`, `tmdb_id`, `seasons`, `episode_run_time`, `backdrop_path`, `youtube_trailer`, `tmdb_language`, `year`, `plex_uuid`, `similar`) VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \"en\", ?, \"\", \"[]\");",
		$title, json_encode([$s["cid"]]), $cover, ($o["cover_big"] ?? "") ?: $cover, $o["genre"] ?? "", $o["plot"] ?? "", $o["cast"] ?? "", (int) round((float) ($o["rating"] ?? 0)), $o["director"] ?? "", $o["release_date"] ?? "", $now, (int) ($o["tmdb_id"] ?? 0), ($o["seasons"] ?? "") ?: "[]", (int) ($o["episode_run_time"] ?? 0), ($o["backdrop_path"] ?? "") ?: "[]", $o["youtube_trailer"] ?? "",
		preg_match("/^(19|20)\\d{2}/", (string) ($o["release_date"] ?? ""), $y) ? (int) $y[0] : null);
	$seriesId = (int) $db->last_insert_id(); $newSeries[] = $seriesId;
	foreach ($s["eps"] as $e) {
		$props = ["movie_image" => $e["logo"], "cover_big" => $e["logo"], "plot" => "", "duration_secs" => 0, "duration" => "", "rating" => 0, "season" => $e["season"], "tmdb_id" => 0, "release_date" => ""];
		$order++;
		$db->query("INSERT INTO `streams`(`type`, `stream_display_name`, `stream_source`, `import_source_hash`, `movie_properties`, `read_native`, `target_container`, `order`, `added`, `direct_source`, `direct_proxy`, `movie_symlink`, `series_no`) VALUES(5, ?, ?, ?, ?, 0, ?, ?, ?, 1, 1, 0, ?);",
			$e["name"], json_encode([$e["url"]], JSON_UNESCAPED_SLASHES), $e["hash"], json_encode($props, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $e["ext"], $order, $now, $seriesId);
		$streamId = (int) $db->last_insert_id(); $allEps[] = $streamId;
		$db->query("INSERT INTO `streams_episodes`(`season_num`, `episode_num`, `series_id`, `stream_id`) VALUES(?, ?, ?, ?);", $e["season"], $e["ep"], $seriesId, $streamId);
		$db->query("INSERT INTO `streams_servers`(`stream_id`, `server_id`, `parent_id`, `on_demand`) VALUES(?, ?, NULL, 0);", $streamId, $sid);
	}
	if (++$n % 500 === 0) { echo date("H:i:s"), " series ", $n, ", episodes ", count($allEps), "\n"; }
}
echo "inserted series ", count($newSeries), ", episodes ", count($allEps), "\n";
$db->query("SELECT `id`, `bouquet_series` FROM `bouquets` WHERE `bouquet_name` = \"SERIES\" ORDER BY `id` LIMIT 1;");
if ($db->num_rows() > 0) {
	$r = $db->get_row(); $bid = (int) $r["id"];
	$all = array_values(array_unique(array_merge(json_decode($r["bouquet_series"] ?: "[]", true) ?: [], $newSeries)));
	$db->query("UPDATE `bouquets` SET `bouquet_series` = ? WHERE `id` = ?;", json_encode($all), $bid);
} else {
	$db->query("SELECT IFNULL(MAX(`bouquet_order`), 0) AS m FROM `bouquets`;"); $bo = (int) $db->get_row()["m"] + 1;
	$db->query("INSERT INTO `bouquets`(`bouquet_name`, `bouquet_channels`, `bouquet_movies`, `bouquet_radios`, `bouquet_series`, `bouquet_order`) VALUES(\"SERIES\", \"[]\", \"[]\", \"[]\", ?, ?);", json_encode($newSeries), $bo);
	$bid = (int) $db->last_insert_id();
}
echo "bouquet SERIES ", $bid, "\n";
$db->query("SELECT `id`, `bouquets` FROM `users_packages`;"); $np = 0;
foreach ($db->get_rows() as $p) {
	$b = json_decode($p["bouquets"] ?: "[]", true) ?: [];
	if (!in_array($bid, $b)) { $b[] = $bid; $db->query("UPDATE `users_packages` SET `bouquets` = ? WHERE `id` = ?;", json_encode($b), $p["id"]); $np++; }
}
echo "packages updated ", $np, "\n";
foreach (array_chunk($allEps, 1000) as $ch) { \XcVm\Core\Events\EventDispatcher::dispatch(new \XcVm\Core\Events\Stream\StreamsChangedEvent($ch)); }
echo date("H:i:s"), " change events sent for ", count($allEps), "\n";
