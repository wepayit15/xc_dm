<?php
// XC_DM: wake the given nodes to sync their streams section now (StreamPush::changed + flush). argv: server ids.
define("MAIN_HOME", "/home/xc_vm/");
require_once MAIN_HOME . "vendor/autoload.php";
\XcVm\Core\Config\ConstantsInitializer::init();
\XcVm\Infrastructure\Database\DatabaseFactory::set($db = new \XcVm\Core\Database\DatabaseHandler());
$GLOBALS["db"] = $db;
$GLOBALS["rServers"] = \XcVm\Domain\Server\ServerRepository::getAll(true);
\XcVm\Domain\Cluster\StreamPush::changed(array_map('intval', array_slice($argv, 1)));
echo "pushed=", \XcVm\Domain\Cluster\StreamPush::flush(\XcVm\Core\Cluster\Crypto\ClusterCryptoFactory::create()), "\n";
