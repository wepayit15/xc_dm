<?php
// XC_DM: set one settings column the way a panel save does: the row, the settings
// cache file, and the node replica ETag cache (ReplicaEtagCache::bump, as on SettingsChangedEvent).
// argv: key value
define("MAIN_HOME", "/home/xc_vm/");
require_once MAIN_HOME . "vendor/autoload.php";
\XcVm\Core\Config\ConstantsInitializer::init();
\XcVm\Infrastructure\Database\DatabaseFactory::set($db = new \XcVm\Core\Database\DatabaseHandler());
$GLOBALS["db"] = $db;
[$k, $v] = [$argv[1] ?? "", $argv[2] ?? null];
if (!preg_match("/^[a-z0-9_]+$/", $k) || $v === null) { fwrite(STDERR, "usage: key value\n"); exit(1); }
$db->query("SELECT `$k` AS v FROM `settings` LIMIT 1;"); $old = $db->get_row()["v"] ?? null;
$db->query("UPDATE `settings` SET `$k` = ?;", $v);
\XcVm\Core\Config\SettingsManager::clearCache();
\XcVm\Core\Cluster\ReplicaEtagCache::bump();
$db->query("SELECT `$k` AS v FROM `settings` LIMIT 1;");
echo "$k: $old -> ", $db->get_row()["v"], "\n";
