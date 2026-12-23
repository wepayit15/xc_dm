<?php
// XC_DM: import movies from an M3U as direct-proxy VOD on one server (viewers see that server only).
// php import_movies.php <m3u> <server_id> [--apply]
require "/home/xc_vm/bootstrap.php";
XC_Bootstrap::boot(XC_Bootstrap::CONTEXT_CLI);
$db = \XcVm\Infrastructure\Database\DatabaseFactory::get();
[$self, $file, $sid] = $argv; $sid = (int) $sid; $apply = in_array("--apply", $argv, true);
$cats = [];
$db->query("SELECT `id`, `category_name` FROM `streams_categories` WHERE `category_type` = \"movie\";");
foreach ($db->get_rows() as $r) { $cats[mb_strtoupper(trim($r["category_name"]))] = (int) $r["id"]; }
$have = [];
$db->query("SELECT `import_source_hash` FROM `streams` WHERE `type` = 2 AND `import_source_hash` IS NOT NULL;");
foreach ($db->get_rows() as $r) { $have[$r["import_source_hash"]] = true; }
$items = []; $cur = null; $missingCat = []; $dupe = 0; $series = 0; $live = 0;
foreach (file($file, FILE_IGNORE_NEW_LINES) as $l) {
	$l = rtrim($l, "\r");
	if (strpos($l, "#EXTINF") === 0) {
		preg_match("/group-title=\"([^\"]*)\"/", $l, $g); preg_match("/tvg-logo=\"([^\"]*)\"/", $l, $lg);
		$cur = ["group" => trim($g[1] ?? ""), "logo" => $lg[1] ?? "", "name" => trim(substr($l, strrpos($l, ",") + 1))];
	} elseif ($l !== "" && $l[0] !== "#" && $cur) {
		if (strpos($l, "/movie/") === false) { strpos($l, "/series/") !== false ? $series++ : $live++; $cur = null; continue; }
		$hash = md5($l);
		if (isset($have[$hash])) { $dupe++; $cur = null; continue; }
		$have[$hash] = true;
		$cid = $cats[mb_strtoupper($cur["group"])] ?? null;
		if ($cid === null) { $missingCat[$cur["group"]] = ($missingCat[$cur["group"]] ?? 0) + 1; $cur = null; continue; }
		$ext = strtolower(pathinfo(parse_url($l, PHP_URL_PATH) ?: "", PATHINFO_EXTENSION)) ?: "mp4";
		$items[] = $cur + ["url" => $l, "hash" => $hash, "cid" => $cid, "ext" => $ext];
		$cur = null;
	}
}
echo "to import ", count($items), ", already imported ", $dupe, ", series skipped ", $series, ", live skipped ", $live, "\n";
echo "groups without a category: ", json_encode($missingCat), "\n";
$adultCat = $cats["ADULTS"] ?? null;
$nAdult = count(array_filter($items, fn($i) => $i["cid"] === $adultCat));
echo "adult ", $nAdult, ", other ", count($items) - $nAdult, "\n";
if (!$apply) { exit(0); }

$db->query("SELECT IFNULL(MAX(`order`), 0) AS m FROM `streams`;"); $order = (int) $db->get_row()["m"];
$now = time(); $ids = []; $adultIds = [];
foreach ($items as $i) {
	$name = $i["name"];
	$year = preg_match("/\((19|20)\d{2}\)/", $name, $ym) ? (int) trim($ym[0], "()") : null;
	$props = ["name" => $name, "o_name" => $name, "cover_big" => $i["logo"], "movie_image" => $i["logo"], "release_date" => $year ? (string) $year : "", "plot" => "", "cast" => "", "director" => "", "genre" => "", "duration_secs" => 0, "duration" => "", "rating" => 0, "backdrop_path" => [], "youtube_trailer" => ""];
	$order++;
	$db->query("INSERT INTO `streams`(`type`, `category_id`, `stream_display_name`, `stream_source`, `import_source_hash`, `stream_icon`, `movie_properties`, `read_native`, `target_container`, `order`, `added`, `direct_source`, `direct_proxy`, `movie_symlink`, `year`) VALUES(2, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, 1, 1, 0, ?);",
		json_encode([$i["cid"]]), $name, json_encode([$i["url"]], JSON_UNESCAPED_SLASHES), $i["hash"], $i["logo"], json_encode($props, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $i["ext"], $order, $now, $year);
	$id = (int) $db->last_insert_id();
	$db->query("INSERT INTO `streams_servers`(`stream_id`, `server_id`, `parent_id`, `on_demand`) VALUES(?, ?, NULL, 0);", $id, $sid);
	if ($i["cid"] === $adultCat) { $adultIds[] = $id; } else { $ids[] = $id; }
}
echo "inserted ", count($ids) + count($adultIds), "\n";
if ($adultCat) { $db->query("UPDATE `streams_categories` SET `is_adult` = 1 WHERE `id` = ?;", $adultCat); }
$bq = [];
foreach (["MOVIES" => $ids, "ADULT MOVIES" => $adultIds] as $bname => $bids) {
	$db->query("SELECT `id`, `bouquet_movies` FROM `bouquets` WHERE `bouquet_name` = ?;", $bname);
	if ($db->num_rows() > 0) {
		$r = $db->get_row(); $all = array_values(array_unique(array_merge(json_decode($r["bouquet_movies"] ?: "[]", true) ?: [], $bids)));
		$db->query("UPDATE `bouquets` SET `bouquet_movies` = ? WHERE `id` = ?;", json_encode($all), $r["id"]); $bq[$bname] = (int) $r["id"];
	} else {
		$db->query("SELECT IFNULL(MAX(`bouquet_order`), 0) AS m FROM `bouquets`;"); $bo = (int) $db->get_row()["m"] + 1;
		$db->query("INSERT INTO `bouquets`(`bouquet_name`, `bouquet_channels`, `bouquet_movies`, `bouquet_radios`, `bouquet_series`, `bouquet_order`) VALUES(?, \"[]\", ?, \"[]\", \"[]\", ?);", $bname, json_encode($bids), $bo);
		$bq[$bname] = (int) $db->last_insert_id();
	}
}
echo "bouquets ", json_encode($bq), "\n";
$db->query("SELECT `id`, `bouquets` FROM `users_packages`;"); $n = 0;
foreach ($db->get_rows() as $p) {
	$b = json_decode($p["bouquets"] ?: "[]", true) ?: []; $nb = array_values(array_unique(array_merge($b, array_values($bq))));
	if ($nb != $b) { $db->query("UPDATE `users_packages` SET `bouquets` = ? WHERE `id` = ?;", json_encode($nb), $p["id"]); $n++; }
}
echo "packages updated ", $n, "\n";
$all = array_merge($ids, $adultIds);
foreach (array_chunk($all, 500) as $ch) { \XcVm\Core\Events\EventDispatcher::dispatch(new \XcVm\Core\Events\Stream\StreamsChangedEvent($ch)); }
echo "change events sent for ", count($all), "\n";
