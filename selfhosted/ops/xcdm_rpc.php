<?php
// XC_DM: stream start/stop on a node via the signed cluster transport (as StreamControlDispatcher), printing any error class/message. argv: start|stop stream_id server_id
define("MAIN_HOME", "/home/xc_vm/");
require_once MAIN_HOME . "vendor/autoload.php";
\XcVm\Core\Config\ConstantsInitializer::init();
\XcVm\Infrastructure\Database\DatabaseFactory::set($db = new \XcVm\Core\Database\DatabaseHandler());
$GLOBALS["db"] = $db;
$GLOBALS["rServers"] = \XcVm\Domain\Server\ServerRepository::getAll(true);
try {
	$reply = \XcVm\Core\Cluster\NodeRpc::request((int) $argv[3], ['action' => 'stream', 'function' => $argv[1], 'stream_ids' => [(int) $argv[2]]], 10);
	echo "reply: ", is_string($reply) ? substr($reply, 0, 300) : var_export($reply, true), "\n";
} catch (\Throwable $e) {
	echo get_class($e), ": ", substr(preg_replace('#https?://\S+#', '<url>', $e->getMessage()), 0, 300), " @ ", basename($e->getFile()), ":", $e->getLine(), "\n";
}
