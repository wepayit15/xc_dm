<?php

/**
 * XC_VM core — open PHP implementation (self-hosted build).
 *
 * Replaces the closed xcvm_core PHP extension for the functions an
 * installation needs to run on its own: configuration, the database and Redis
 * connections, backup/restore and the load balancers' database grants.
 * Loaded into every PHP process through php.ini `auto_prepend_file`, so it is
 * defined before any panel code runs, exactly like an extension class.
 *
 * Not provided (the panel already guards each with method_exists()):
 *   - the module store / marketplace (panel_register, plugins_*, extensions_*,
 *     module_install, module_license)
 *   - the load-balancer side of the cluster API (config_pack, install_config,
 *     strip_db_credentials, cluster_pack, cluster_pin*): with the open agent.
 *     MAIN's side (cluster_init/info/token_issue/session/sign/lease/...) is
 *     XcVm\Core\Compat\OpenClusterCore, with no licence.
 *   - verify_branding(): the panel's own PHP attribution check runs instead.
 * license_valid()/license_check() report false: this build carries no
 * licence and makes no licence-server requests; Vateron's licensed features
 * stay off. The open fanout daemon and the open cluster core are this build's
 * own and need no licence.
 *
 * No network access other than the configured MariaDB and Redis.
 *
 * Config file: <config dir>/config.ini (mode 0600, owner xc_vm)
 *   [XC_VM]     hostname, database, port, server_id, is_lb (optional, 0/1)
 *   [Encrypted] username, password   (section name kept for compatibility; plain text)
 *   [Redis]     host, port, auth     (optional; default 127.0.0.1:6379 + bin/redis/redis.conf requirepass)
 *
 * @license AGPL-3.0 https://www.gnu.org/licenses/agpl-3.0.html
 */

if (!class_exists('XC_VM', false)) {

	final class XC_VM {

		public const IMPLEMENTATION = 'open-php';
		public const VERSION = '1.0.0';

		private static ?array $rConfig = null;
		private static string $rLastError = '';

		// ---------------------------------------------------------------- paths

		private static function configDir(): string {
			$rDir = getenv('XCVM_CONFIG_DIR');
			if (!is_string($rDir) || $rDir === '') {
				$rDir = '/home/xc_vm/config';
			}
			return rtrim($rDir, '/') . '/';
		}

		private static function configFile(): string {
			return self::configDir() . 'config.ini';
		}

		// ------------------------------------------------------------- identity

		/** The installation UUID (created on first call, config/keys/install_id, 0600). */
		public static function install_id(): string {
			$rFile = self::configDir() . 'keys/install_id';
			$rId = is_file($rFile) ? trim((string) @file_get_contents($rFile)) : '';
			if ($rId !== '') {
				return $rId;
			}
			$rBytes = random_bytes(16);
			$rBytes[6] = chr((ord($rBytes[6]) & 0x0f) | 0x40);
			$rBytes[8] = chr((ord($rBytes[8]) & 0x3f) | 0x80);
			$rId = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($rBytes), 4));
			@mkdir(dirname($rFile), 0700, true);
			self::atomicWrite($rFile, $rId . "\n", 0600);
			return $rId;
		}

		/** Whether the identity files exist, creating nothing. */
		public static function identity_present(): array {
			return [
				'install_id' => is_file(self::configDir() . 'keys/install_id'),
				'panel_sk'   => false,
			];
		}

		/** SHA-256(install_id + /etc/machine-id + hostname). */
		public static function env_fingerprint(): string {
			$rMachine = is_readable('/etc/machine-id') ? trim((string) @file_get_contents('/etc/machine-id')) : '';
			return hash('sha256', self::install_id() . $rMachine . (string) gethostname());
		}

		// --------------------------------------------------------------- config

		private static function config(): array {
			if (self::$rConfig === null) {
				$rIni = is_readable(self::configFile()) ? @parse_ini_file(self::configFile(), true, INI_SCANNER_RAW) : false;
				self::$rConfig = is_array($rIni) ? $rIni : [];
			}
			return self::$rConfig;
		}

		private static function db(): array {
			$rC = self::config();
			$rMain = $rC['XC_VM'] ?? [];
			$rCred = $rC['Encrypted'] ?? [];
			return [
				'host'     => (string) ($rMain['hostname'] ?? '127.0.0.1'),
				'database' => (string) ($rMain['database'] ?? 'xc_vm'),
				'port'     => (int) ($rMain['port'] ?? 3306),
				'username' => (string) ($rCred['username'] ?? ''),
				'password' => (string) ($rCred['password'] ?? ''),
			];
		}

		/** The `server` section: server_id and is_lb. Never returns credentials. */
		public static function config_server(): array {
			$rMain = self::config()['XC_VM'] ?? [];
			if (!isset($rMain['server_id'])) {
				return [];
			}
			return [
				'server_id' => (int) $rMain['server_id'],
				'is_lb'     => intval($rMain['is_lb'] ?? 0) ? 1 : 0,
			];
		}

		/**
		 * Write the config at install time.
		 * $data: ['hostname','database','port','server_id','is_lb','username','password', optional 'redis' => [host,port,auth]].
		 */
		public static function config_init(array $data): bool {
			$rRedis = $data['redis'] ?? null;
			$rIni = [
				'XC_VM' => [
					'hostname'  => (string) ($data['hostname'] ?? $data['host'] ?? '127.0.0.1'),
					'database'  => (string) ($data['database'] ?? 'xc_vm'),
					'port'      => (int) ($data['port'] ?? 3306),
					'server_id' => (int) ($data['server_id'] ?? 1),
					'is_lb'     => (int) (bool) ($data['is_lb'] ?? 0),
				],
				'Encrypted' => [
					'username' => (string) ($data['username'] ?? ''),
					'password' => (string) ($data['password'] ?? ''),
				],
			];
			if (is_array($rRedis)) {
				$rIni['Redis'] = ['host' => (string) ($rRedis['host'] ?? '127.0.0.1'), 'port' => (int) ($rRedis['port'] ?? 6379), 'auth' => (string) ($rRedis['auth'] ?? '')];
			}
			return self::writeConfig($rIni);
		}

		/** Update only the Redis section. */
		public static function config_set_redis(string $host, int $port, string $auth): bool {
			$rIni = self::config();
			if (!isset($rIni['XC_VM'])) {
				return false;
			}
			$rIni['Redis'] = ['host' => $host, 'port' => $port, 'auth' => $auth];
			return self::writeConfig($rIni);
		}

		/**
		 * Self-hosted legacy load balancer (no cluster API): the config.ini text for
		 * load balancer $server_id, from MAIN's own config. Its database and Redis are
		 * MAIN's, reached at $main_host; MAIN grants that node's IP with db_grant().
		 * MAIN only; false on a load balancer or when MAIN's config is incomplete.
		 * The caller writes it to the node (0600) and deletes any local copy.
		 */
		public static function config_export_lb(int $server_id, string $main_host): string|false {
			$rMain = self::config()['XC_VM'] ?? [];
			if (intval($rMain['is_lb'] ?? 0) || $server_id <= 0 || !preg_match('/^[A-Za-z0-9.:-]+$/', $main_host)) {
				self::$rLastError = 'RECORD:is_lb';
				return false;
			}
			$rDb = self::db();
			$rRedis = self::redisSettings();
			if ($rDb['username'] === '' || $rRedis['auth'] === '') {
				self::$rLastError = 'CONFIG:missing';
				return false;
			}
			$rIni = [
				'XC_VM'     => ['hostname' => $main_host, 'database' => $rDb['database'], 'port' => $rDb['port'], 'server_id' => $server_id, 'is_lb' => 1],
				'Encrypted' => ['username' => $rDb['username'], 'password' => $rDb['password']],
				'Redis'     => ['host' => $main_host, 'port' => $rRedis['port'], 'auth' => $rRedis['auth']],
			];
			$rOut = "; XC_VM load balancer configuration (self-hosted build: plain text, keep this file 0600)\n";
			foreach ($rIni as $rSection => $rValues) {
				$rOut .= "\n[" . $rSection . "]\n";
				foreach ($rValues as $rKey => $rValue) {
					$rOut .= str_pad((string) $rKey, 12) . "=   " . self::iniValue($rValue) . "\n";
				}
			}
			return $rOut;
		}

		/** On a load balancer: replace the DB password only. Refuses on MAIN. */
		public static function config_set_db(string $pass): bool {
			$rIni = self::config();
			if (empty($rIni['XC_VM']['is_lb'])) {
				self::$rLastError = 'ARG:main';
				return false;
			}
			$rIni['Encrypted']['password'] = $pass;
			return self::writeConfig($rIni);
		}

		private static function iniValue(mixed $v): string {
			if (is_int($v) || (is_string($v) && preg_match('/^\d+$/', $v))) {
				return (string) $v;
			}
			return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], (string) $v) . '"';
		}

		private static function writeConfig(array $rIni): bool {
			$rOut = "; XC_VM Configuration (self-hosted build: plain text, keep this file 0600)\n";
			foreach ($rIni as $rSection => $rValues) {
				if (!is_array($rValues)) {
					continue;
				}
				$rOut .= "\n[" . $rSection . "]\n";
				foreach ($rValues as $rKey => $rValue) {
					$rOut .= str_pad((string) $rKey, 12) . "=   " . self::iniValue($rValue) . "\n";
				}
			}
			@mkdir(self::configDir(), 0700, true);
			$rOk = self::atomicWrite(self::configFile(), $rOut, 0600);
			self::$rConfig = null;
			return $rOk;
		}

		// ------------------------------------------------------- DB and Redis

		/** A ready PDO connection; $migrate selects the xc_vm_migrate schema. */
		public static function db_connect(bool $migrate = false): \PDO|false {
			$rDb = self::db();
			if ($rDb['username'] === '') {
				self::$rLastError = 'CONFIG:missing';
				return false;
			}
			$rName = $migrate ? 'xc_vm_migrate' : $rDb['database'];
			$rDsn = 'mysql:host=' . $rDb['host'] . ';port=' . $rDb['port'] . ';dbname=' . $rName . ';charset=utf8mb4';
			return new \PDO($rDsn, $rDb['username'], $rDb['password'], [
				\PDO::ATTR_ERRMODE         => \PDO::ERRMODE_EXCEPTION,
				\PDO::ATTR_TIMEOUT         => 10,
			]);
		}

		private static function redisSettings(): array {
			$rR = self::config()['Redis'] ?? null;
			if (is_array($rR) && isset($rR['host'])) {
				return ['host' => (string) $rR['host'], 'port' => (int) ($rR['port'] ?? 6379), 'auth' => (string) ($rR['auth'] ?? '')];
			}
			// Default: local KeyDB with the requirepass from the bundled redis.conf.
			$rAuth = '';
			$rConf = '/home/xc_vm/bin/redis/redis.conf';
			if (is_readable($rConf)) {
				foreach (file($rConf, FILE_IGNORE_NEW_LINES) as $rLine) {
					if (preg_match('/^\s*requirepass\s+(\S+)/', $rLine, $m)) {
						$rAuth = $m[1];
					}
				}
			}
			return ['host' => '127.0.0.1', 'port' => 6379, 'auth' => $rAuth];
		}

		/** A ready Redis connection, or false. */
		public static function redis_connect(): \Redis|false {
			if (!class_exists('Redis')) {
				return false;
			}
			$rS = self::redisSettings();
			$rRedis = new \Redis();
			if (!@$rRedis->connect($rS['host'], $rS['port'])) {
				return false;
			}
			if ($rS['auth'] !== '' && !$rRedis->auth($rS['auth'])) {
				return false;
			}
			return $rRedis;
		}

		/** Temporary MySQL client options file (0600), removed by the caller. */
		private static function clientCnf(): string|false {
			$rDb = self::db();
			$rFile = tempnam(sys_get_temp_dir(), 'xcvm_cnf_');
			if ($rFile === false) {
				return false;
			}
			chmod($rFile, 0600);
			$rQuote = static fn(string $s): string => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $s) . '"';
			file_put_contents($rFile, "[client]\nhost=" . $rDb['host'] . "\nport=" . $rDb['port'] . "\nuser=" . $rQuote($rDb['username']) . "\npassword=" . $rQuote($rDb['password']) . "\n");
			return $rFile;
		}

		/** Dump the DB (structure, then data without $ignore_tables) into $file. */
		public static function db_dump(string $file, array $ignore_tables = []): bool {
			$rDb = self::db();
			$rCnf = self::clientCnf();
			if ($rCnf === false) {
				return false;
			}
			try {
				$rBase = 'mysqldump --defaults-extra-file=' . escapeshellarg($rCnf) . ' --single-transaction --skip-lock-tables ';
				$rName = escapeshellarg($rDb['database']);
				exec($rBase . '--no-data ' . $rName . ' > ' . escapeshellarg($file) . ' 2>/dev/null', $o, $rc1);
				$rIgnore = '';
				foreach ($ignore_tables as $rTable) {
					if (preg_match('/^[A-Za-z0-9_]+$/', (string) $rTable)) {
						$rIgnore .= ' --ignore-table=' . escapeshellarg($rDb['database'] . '.' . $rTable);
					}
				}
				exec($rBase . '--no-create-info' . $rIgnore . ' ' . $rName . ' >> ' . escapeshellarg($file) . ' 2>/dev/null', $o, $rc2);
				if ($rc1 !== 0 || $rc2 !== 0) {
					@unlink($file);
					return false;
				}
				return true;
			} finally {
				@unlink($rCnf);
			}
		}

		/** MariaDB's message when the last db_restore() failed (XC_DM v094). */
		public static ?string $lastRestoreError = null;

		/** Drop and recreate $dbname (default: the configured DB), then import $file. */
		public static function db_restore(string $file, ?string $dbname = null): bool {
			$rDb = self::db();
			$rName = $dbname ?? $rDb['database'];
			if (!preg_match('/^[A-Za-z0-9_]+$/', $rName) || !is_readable($file)) {
				return false;
			}
			$rCnf = self::clientCnf();
			if ($rCnf === false) {
				return false;
			}
			try {
				$rMysql = 'mysql --defaults-extra-file=' . escapeshellarg($rCnf);
				exec($rMysql . ' -e ' . escapeshellarg('DROP DATABASE IF EXISTS `' . $rName . '`; CREATE DATABASE `' . $rName . '`;') . ' 2>/dev/null', $o, $rc1);
				if ($rc1 !== 0) {
					return false;
				}
				// XC_DM v094: MariaDB's own message is kept for the caller to show
				// (the last lines of it; no password is in them).
				$rErr = [];
				exec($rMysql . ' ' . escapeshellarg($rName) . ' < ' . escapeshellarg($file) . ' 2>&1 >/dev/null', $rErr, $rc2);
				self::$lastRestoreError = $rc2 === 0 ? '' : trim(implode(' ', array_slice(array_filter(array_map('trim', $rErr), static fn($l) => $l !== '' && !str_starts_with($l, '----')), -3)));
				return $rc2 === 0;
			} finally {
				@unlink($rCnf);
			}
		}

		private static function validHost(string $host): bool {
			return $host !== '' && strlen($host) <= 255 && preg_match('/^[A-Za-z0-9.:%_-]+$/', $host) === 1;
		}

		/** Grant the panel's DB user access from $host (a load balancer). */
		public static function db_grant(string $host): bool {
			if (!self::validHost($host)) {
				return false;
			}
			$rDb = self::db();
			$rPdo = self::db_connect();
			if (!$rPdo) {
				return false;
			}
			$rUser = $rPdo->quote($rDb['username']);
			$rHost = $rPdo->quote($host);
			// CREATE USER / GRANT take effect at once: no FLUSH PRIVILEGES (the panel
			// user has no RELOAD privilege).
			try {
				$rPdo->exec('CREATE USER IF NOT EXISTS ' . $rUser . '@' . $rHost . ' IDENTIFIED BY ' . $rPdo->quote($rDb['password']));
				$rPdo->exec('ALTER USER ' . $rUser . '@' . $rHost . ' IDENTIFIED BY ' . $rPdo->quote($rDb['password']));
				$rPdo->exec('GRANT SELECT, INSERT, UPDATE, DELETE, DROP, ALTER ON `' . str_replace('`', '', $rDb['database']) . '`.* TO ' . $rUser . '@' . $rHost);
			} catch (\PDOException $e) {
				self::$rLastError = 'DB:' . $e->getMessage();
				return false;
			}
			return true;
		}

		/** Revoke access from $host; never MAIN's own addresses. */
		public static function db_revoke(string $host): bool {
			$rDb = self::db();
			if (!self::validHost($host) || in_array($host, ['localhost', '127.0.0.1', '::1', $rDb['host']], true)) {
				return false;
			}
			$rPdo = self::db_connect();
			if (!$rPdo) {
				return false;
			}
			try {
				$rPdo->exec('DROP USER IF EXISTS ' . $rPdo->quote($rDb['username']) . '@' . $rPdo->quote($host));
			} catch (\PDOException $e) {
				return false;
			}
			return true;
		}

		/** On MAIN: change the panel user's password everywhere it is granted, then the config. */
		public static function db_set_password(string $new): bool {
			$rIni = self::config();
			if (!empty($rIni['XC_VM']['is_lb']) || $new === '') {
				return false;
			}
			$rDb = self::db();
			$rPdo = self::db_connect();
			if (!$rPdo) {
				return false;
			}
			$rHosts = $rPdo->query('SELECT Host FROM mysql.user WHERE User = ' . $rPdo->quote($rDb['username']))->fetchAll(\PDO::FETCH_COLUMN);
			$rDone = [];
			try {
				foreach ($rHosts as $rHost) {
					$rPdo->exec('ALTER USER ' . $rPdo->quote($rDb['username']) . '@' . $rPdo->quote((string) $rHost) . ' IDENTIFIED BY ' . $rPdo->quote($new));
					$rDone[] = $rHost;
				}
				$rIni['Encrypted']['password'] = $new;
				if (!self::writeConfig($rIni)) {
					throw new \RuntimeException('config write failed');
				}
			} catch (\Throwable $e) {
				foreach ($rDone as $rHost) {
					$rPdo->exec('ALTER USER ' . $rPdo->quote($rDb['username']) . '@' . $rPdo->quote((string) $rHost) . ' IDENTIFIED BY ' . $rPdo->quote($rDb['password']));
				}
				return false;
			}
			return true;
		}

		// -------------------------------------------------------------- licence

		/** This build has no licence: licensed features (fanout, cluster tokens) stay off. */
		public static function license_valid(): bool {
			return false;
		}

		public static function license_check(): bool {
			return false;
		}

		// ------------------------------------------------- cluster API (XC_DM, open)
		// The cluster half of the core (ADR-002 API 1), in open PHP with no
		// licence: XcVm\Core\Compat\OpenClusterCore. Stage 1 serves MAIN (the
		// root, tokens, sessions, signatures, leases); the pin blob for a new
		// LB (cluster_pack / config_pack v2) comes with the open agent.

		public static function cluster_info(): array {
			return \XcVm\Core\Compat\OpenClusterCore::info();
		}

		public static function cluster_init(): array|false {
			return \XcVm\Core\Compat\OpenClusterCore::init();
		}

		public static function cluster_token_issue(array $params): array|false {
			return \XcVm\Core\Compat\OpenClusterCore::tokenIssue($params);
		}

		public static function cluster_session(string $epoch_record, string $node_uuid, bool $hard = false): array|false {
			return \XcVm\Core\Compat\OpenClusterCore::session($epoch_record, $node_uuid, $hard);
		}

		public static function cluster_node_gen(string $node_uuid, int $gen, int $min_epoch = 0): array|false {
			return \XcVm\Core\Compat\OpenClusterCore::nodeGen($node_uuid, $gen, $min_epoch);
		}

		public static function cluster_record_class(string $tag, string $payload): string|false {
			return \XcVm\Core\Compat\OpenClusterCore::recordClass($tag, $payload);
		}

		public static function cluster_sign(string $tag, string $payload): string|false {
			return \XcVm\Core\Compat\OpenClusterCore::sign($tag, $payload);
		}

		public static function cluster_lease_issue(array $params): array|false {
			return \XcVm\Core\Compat\OpenClusterCore::leaseIssue($params);
		}

		public static function cluster_seal_local(string $purpose, string $data, string $context = ''): string|false {
			return \XcVm\Core\Compat\OpenClusterCore::sealLocal($purpose, $data, $context);
		}

		public static function cluster_open_local(string $purpose, string $blob, string $context = ''): string|false {
			return \XcVm\Core\Compat\OpenClusterCore::openLocal($purpose, $blob, $context);
		}

		public static function cluster_open_sealed(string $purpose, string $sealed, string $context = ''): string|false {
			return \XcVm\Core\Compat\OpenClusterCore::openSealed($purpose, $sealed, $context);
		}

		public static function cluster_export_keys(string $passphrase): string|false {
			return \XcVm\Core\Compat\OpenClusterCore::exportKeys($passphrase);
		}

		public static function cluster_import_keys(string $bundle, string $passphrase): array|false {
			return \XcVm\Core\Compat\OpenClusterCore::importKeys($bundle, $passphrase);
		}

		/** Not yet: the pin blob for a new load balancer arrives with the open agent (stage 2). */
		public static function cluster_pack(string $target_install_id, int $version = 1): string|false {
			self::$rLastError = 'NOT_SUPPORTED';
			return false;
		}

		public static function cluster_last_error(): ?string {
			return \XcVm\Core\Compat\OpenClusterCore::lastError() ?? (self::$rLastError !== '' ? self::$rLastError : null);
		}

		// ---------------------------------------------------- module store (off)

		/** The module store is not part of this build. */
		public static function panel_register(string $api_key = ''): array {
			return ['ok' => false, 'message' => 'The module store is not available in the self-hosted build.'];
		}

		/** The module store is not part of this build. */
		public static function module_install(string $slug = '', string $version = '', ?string $api_key = null): array {
			return ['ok' => false, 'error' => 'The module store is not available in the self-hosted build.'];
		}

		public static function last_error(): string {
			return self::$rLastError;
		}

		// ----------------------------------------------------------- utilities

		private static function atomicWrite(string $rFile, string $rData, int $rMode): bool {
			$rTmp = $rFile . '.' . getmypid() . '.' . bin2hex(random_bytes(4)) . '.tmp';
			if (@file_put_contents($rTmp, $rData) === false) {
				@unlink($rTmp);
				return false;
			}
			@chmod($rTmp, $rMode);
			// Written by root (status, root crons): hand the file to the directory's owner
			// (xc_vm), as the panel reads it from PHP-FPM and the daemons as that user.
			if (function_exists('posix_geteuid') ? posix_geteuid() === 0 : getmyuid() === 0) {
				$rStat = @stat(dirname($rFile));
				if ($rStat !== false) {
					@chown($rTmp, $rStat['uid']);
					@chgrp($rTmp, $rStat['gid']);
				}
			}
			if (!@rename($rTmp, $rFile)) {
				@unlink($rTmp);
				return false;
			}
			return true;
		}
	}
}
