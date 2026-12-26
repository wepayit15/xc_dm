<?php
// XC_DM: announce changed streams to the nodes (StreamVersions::bump + StreamPush::flush), as a panel save does. argv: stream ids.
define("MAIN_HOME", "/home/xc_vm/");
require_once MAIN_HOME . "vendor/autoload.php";
\XcVm\Core\Config\ConstantsInitializer::init();
\XcVm\Infrastructure\Database\DatabaseFactory::set($db = new \XcVm\Core\Database\DatabaseHandler());
$GLOBALS["db"] = $db;
$ids = array_map('intval', array_slice($argv, 1));
echo "ver=", \XcVm\Core\Cluster\StreamVersions::bump($ids, $db), "\n";
echo "pushed=", \XcVm\Domain\Cluster\StreamPush::flush(\XcVm\Core\Cluster\Crypto\ClusterCryptoFactory::create()), "\n";
