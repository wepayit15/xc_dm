<?php

namespace XcVm\Domain\Import;

use XcVm\Core\Database\DatabaseHandler;

/**
 * XC_DM v094 — Import from Odin: an Odin (Xtream Codes) database backup into
 * this panel, by groups the admin chooses. Replace mode: each chosen group is
 * emptied here and filled from the backup (the core migration does the copy,
 * Cli/migration_logic.php); groups not chosen are left as they are.
 *
 * Two steps, each a background job (`console.php odin:import load|run`):
 *  - load: the backup file (.sql or .sql.gz, from MAIN_HOME/backups/import/)
 *    is restored into the scratch database xc_vm_migrate, and what it holds is
 *    counted for the page;
 *  - run: a backup of this panel first, then the migration of the chosen
 *    groups' tables, then the clean-up steps below.
 *
 * Never imported: Odin's servers. Every stream is put on this panel's MAIN
 * server; live channels and radio can be made on demand.
 *
 * The job's state is a JSON file (.state.json in the import folder) and its
 * log a text file next to it (.import.log); the page reads both.
 *
 * @package XC_DM_Domain_Import
 * @license AGPL-3.0 https://www.gnu.org/licenses/agpl-3.0.html
 */
final class OdinImport {
	/** Where backups to import are kept (uploaded or copied there by scp). */
	public const DIR = 'backups/import/';

	/** Stream types: 1 live, 2 film, 3 created channel, 4 radio, 5 episode. */
	public const LIVE_TYPES = [1, 3, 4];
	public const FILM_TYPES = [2];
	public const EPISODE_TYPES = [5];

	/**
	 * The groups the page offers: the backup's tables each takes (an Xtream
	 * Codes / Odin schema), the groups it needs, and for streams which types.
	 * `streams`, `streams_sys` and `streams_options` hold every type together:
	 * one of the stream groups imports them and the types not chosen are taken
	 * out afterwards.
	 */
	public const GROUPS = [
		'resellers'   => ['tables' => ['reg_users', 'member_groups'], 'needs' => []],
		'packages'    => ['tables' => ['packages'], 'needs' => []],
		'lines'       => ['tables' => ['users', 'user_output'], 'needs' => []],
		'devices'     => ['tables' => ['mag_devices', 'enigma2_devices'], 'needs' => ['lines']],
		'bouquets'    => ['tables' => ['bouquets'], 'needs' => []],
		'categories'  => ['tables' => ['stream_categories'], 'needs' => []],
		'live'        => ['tables' => ['streams', 'streams_sys', 'streams_options'], 'needs' => [], 'types' => self::LIVE_TYPES],
		'films'       => ['tables' => ['streams', 'streams_sys', 'streams_options'], 'needs' => [], 'types' => self::FILM_TYPES],
		'series'      => ['tables' => ['streams', 'streams_sys', 'streams_options', 'series', 'series_episodes'], 'needs' => [], 'types' => self::EPISODE_TYPES],
		'epg'         => ['tables' => ['epg', 'epg_sources'], 'needs' => []],
		'transcoding' => ['tables' => ['transcoding_profiles'], 'needs' => []],
		'rtmp'        => ['tables' => ['rtmp_ips'], 'needs' => []],
		'blocked'     => ['tables' => ['blocked_ips', 'blocked_user_agents', 'blocked_isps', 'isp_addon'], 'needs' => []],
		'tickets'     => ['tables' => ['tickets', 'tickets_replies'], 'needs' => []],
	];

	/** The options and their defaults. */
	public const OPTIONS = [
		'live_on_demand' => true,   // live channels and radio start when watched
		'keep_settings'  => true,   // this panel's name, time zone and reCAPTCHA keys stay
		'keep_admins'    => true,   // this panel's admin accounts stay next to Odin's
	];

	/** What the page counts in a loaded backup: [label key => SQL on xc_vm_migrate]. */
	public const COUNTS = [
		'resellers'   => 'SELECT COUNT(*) FROM `reg_users`',
		'packages'    => 'SELECT COUNT(*) FROM `packages`',
		'lines'       => 'SELECT COUNT(*) FROM `users`',
		'devices'     => 'SELECT (SELECT COUNT(*) FROM `mag_devices`) + (SELECT COUNT(*) FROM `enigma2_devices`)',
		'bouquets'    => 'SELECT COUNT(*) FROM `bouquets`',
		'categories'  => 'SELECT COUNT(*) FROM `stream_categories`',
		'live'        => 'SELECT COUNT(*) FROM `streams` WHERE `type` IN (1, 3, 4)',
		'films'       => 'SELECT COUNT(*) FROM `streams` WHERE `type` = 2',
		'series'      => 'SELECT COUNT(*) FROM `series`',
		'epg'         => 'SELECT COUNT(*) FROM `epg`',
		'transcoding' => 'SELECT COUNT(*) FROM `transcoding_profiles`',
		'rtmp'        => 'SELECT COUNT(*) FROM `rtmp_ips`',
		'blocked'     => 'SELECT (SELECT COUNT(*) FROM `blocked_ips`) + (SELECT COUNT(*) FROM `blocked_user_agents`)',
		'tickets'     => 'SELECT COUNT(*) FROM `tickets`',
	];

	/** Tests point the import folder elsewhere. */
	public static ?string $dirOverride = null;

	public static function dir(): string {
		return self::$dirOverride ?? MAIN_HOME . self::DIR;
	}

	// In the import folder, not TMP_PATH: cron:tmp sweeps files there that have
	// not changed for ten minutes, and the state does not change while the
	// migration runs. Dot-names: files() does not list them.
	public static function stateFile(): string {
		self::ensureDir();
		return self::dir() . '.state.json';
	}

	public static function logFile(): string {
		self::ensureDir();
		return self::dir() . '.import.log';
	}

	private static function ensureDir(): void {
		if (!is_dir(self::dir())) {
			@mkdir(self::dir(), 0750, true);
		}
	}

	/**
	 * The chosen groups, with the groups they need added, in GROUPS order;
	 * unknown names are dropped.
	 *
	 * @param string[] $rChosen
	 * @return string[]
	 */
	public static function withNeeds(array $rChosen): array {
		$rWant = [];
		foreach ($rChosen as $rGroup) {
			$rGroup = (string) $rGroup;
			if (isset(self::GROUPS[$rGroup])) {
				$rWant[$rGroup] = true;
				foreach (self::GROUPS[$rGroup]['needs'] as $rNeed) {
					$rWant[$rNeed] = true;
				}
			}
		}
		return array_values(array_filter(array_keys(self::GROUPS), static fn(string $rGroup): bool => isset($rWant[$rGroup])));
	}

	/**
	 * The backup tables the migration copies for these groups (each once).
	 * Odin's servers (`streaming_servers`, `servers`) are never among them.
	 *
	 * @param string[] $rGroups Already with their needs (withNeeds()).
	 * @return string[]
	 */
	public static function tablesFor(array $rGroups): array {
		$rTables = [];
		foreach ($rGroups as $rGroup) {
			foreach (self::GROUPS[$rGroup]['tables'] ?? [] as $rTable) {
				$rTables[$rTable] = true;
			}
		}
		unset($rTables['streaming_servers'], $rTables['servers']);
		return array_keys($rTables);
	}

	/**
	 * Stream types the import brought in but the admin did not choose (the
	 * stream tables carry every type): these are taken out after the copy.
	 *
	 * @param string[] $rGroups
	 * @return int[]
	 */
	public static function unwantedTypes(array $rGroups): array {
		$rStreams = array_intersect($rGroups, ['live', 'films', 'series']);
		if ($rStreams === []) {
			return [];
		}
		$rKeep = [0];   // type 0 rows (Odin oddities) stay with any stream group
		foreach ($rStreams as $rGroup) {
			$rKeep = array_merge($rKeep, self::GROUPS[$rGroup]['types']);
		}
		return array_values(array_diff(array_merge(self::LIVE_TYPES, self::FILM_TYPES, self::EPISODE_TYPES), $rKeep));
	}

	/** Options from a form: each known option on or off, the defaults for those not sent. */
	public static function options(array $rPosted): array {
		$rOptions = [];
		foreach (self::OPTIONS as $rKey => $rDefault) {
			$rOptions[$rKey] = array_key_exists($rKey, $rPosted) ? (bool) $rPosted[$rKey] : $rDefault;
		}
		return $rOptions;
	}

	/**
	 * A file name a backup may have in the import folder: letters, digits and
	 * `._-`, ending .sql or .gz, no path.
	 */
	public static function safeName(string $rName): ?string {
		$rName = basename(trim($rName));
		if ($rName === '' || $rName[0] === '.' || strlen($rName) > 128 || !preg_match('/^[A-Za-z0-9._-]+\.(sql|gz)$/i', $rName)) {
			return null;
		}
		return $rName;
	}

	/** The backups in the import folder: name, size, date, newest first. */
	public static function files(): array {
		$rFiles = [];
		foreach (glob(self::dir() . '*') ?: [] as $rPath) {
			$rName = basename($rPath);
			if (is_file($rPath) && self::safeName($rName) !== null) {
				$rFiles[] = ['name' => $rName, 'size' => (int) filesize($rPath), 'time' => (int) filemtime($rPath)];
			}
		}
		usort($rFiles, static fn(array $a, array $b): int => $b['time'] <=> $a['time']);
		return $rFiles;
	}

	/**
	 * Add one piece of an upload: pieces come in order (offset = bytes so far),
	 * each under the panel's 8 MB request limit; the last renames the part file.
	 *
	 * @return array{0: bool, 1: string} ok, and the file name or the reason
	 */
	public static function appendChunk(string $rName, int $rOffset, string $rChunkPath, bool $rLast): array {
		$rSafe = self::safeName($rName);
		if ($rSafe === null) {
			return [false, 'odin_import_bad_name'];
		}
		if (!is_dir(self::dir()) && !@mkdir(self::dir(), 0750, true)) {
			return [false, 'odin_import_no_folder'];
		}
		$rPart = self::dir() . '.' . $rSafe . '.part';
		if ($rOffset === 0) {
			@unlink($rPart);
		}
		clearstatcache(true, $rPart);
		$rHave = is_file($rPart) ? (int) filesize($rPart) : 0;
		if ($rHave !== $rOffset) {
			return [false, 'odin_import_bad_offset'];
		}
		$rIn = @fopen($rChunkPath, 'rb');
		$rOut = @fopen($rPart, 'ab');
		if ($rIn === false || $rOut === false) {
			return [false, 'odin_import_write_failed'];
		}
		$rCopied = stream_copy_to_stream($rIn, $rOut);
		fclose($rIn);
		$rClosed = fclose($rOut);
		if ($rCopied === false || !$rClosed) {
			return [false, 'odin_import_write_failed'];
		}
		if ($rLast && !@rename($rPart, self::dir() . $rSafe)) {
			return [false, 'odin_import_write_failed'];
		}
		return [true, $rSafe];
	}

	// ── The job's state ───────────────────────────────────────────────

	/** The job's state: stage (idle, loading, loaded, importing, done, failed) and its details. */
	public static function state(): array {
		$rState = json_decode((string) @file_get_contents(self::stateFile()), true);
		return is_array($rState) ? $rState + ['stage' => 'idle'] : ['stage' => 'idle'];
	}

	public static function saveState(array $rState): void {
		// Owner only: it can hold this panel's admin accounts until an import finishes.
		$rTmp = self::stateFile() . '.tmp';
		$rOld = umask(0077);
		$rWritten = @file_put_contents($rTmp, json_encode($rState));
		umask($rOld);
		if ($rWritten !== false) {
			@chmod($rTmp, 0600);
			@rename($rTmp, self::stateFile());
		}
	}

	/** Whether a job is running now (its pid is alive and is ours). */
	public static function running(?array $rState = null): bool {
		$rState ??= self::state();
		$rPid = (int) ($rState['pid'] ?? 0);
		if (!in_array($rState['stage'] ?? '', ['loading', 'importing'], true)) {
			return false;
		}
		if ($rPid <= 0) {
			// Started by the page a moment ago: the job has not written its pid yet.
			return (int) ($rState['requested'] ?? 0) >= time() - 15;
		}
		$rCmd = (string) @file_get_contents('/proc/' . $rPid . '/cmdline');
		return str_contains($rCmd, 'odin:import') || str_contains($rCmd, 'XC_VM[OdinImport]');
	}

	public static function log(string $rLine): void {
		@file_put_contents(self::logFile(), date('H:i:s') . ' ' . rtrim($rLine) . "\n", FILE_APPEND);
	}

	/** The last lines of the log, for the page. */
	public static function logTail(int $rLines = 60): string {
		$rText = (string) @file_get_contents(self::logFile(), false, null, max(0, (int) @filesize(self::logFile()) - 65536));
		return implode("\n", array_slice(preg_split('/\r?\n/', rtrim($rText)) ?: [], -$rLines));
	}

	// ── Counting a loaded backup ─────────────────────────────────────

	/** Whether xc_vm_migrate holds an Odin / Xtream Codes schema (it has `reg_users` and `streaming_servers`). */
	public static function isOdinSchema(DatabaseHandler $rBackup): bool {
		$rHave = self::backupTables($rBackup);
		return isset($rHave['reg_users'], $rHave['users'], $rHave['streams']);
	}

	/** @return array<string, true> */
	public static function backupTables(DatabaseHandler $rBackup): array {
		$rHave = [];
		if ($rBackup->query('SHOW TABLES;')) {
			foreach ($rBackup->get_rows() ?: [] as $rRow) {
				$rHave[(string) reset($rRow)] = true;
			}
		}
		return $rHave;
	}

	/** What the loaded backup holds, per group (null where its tables are missing). */
	public static function counts(DatabaseHandler $rBackup): array {
		$rCounts = [];
		foreach (self::COUNTS as $rGroup => $rSql) {
			$rCounts[$rGroup] = null;
			try {
				if ($rBackup->query($rSql . ';')) {
					$rCounts[$rGroup] = (int) $rBackup->get_col();
				}
			} catch (\Throwable) {
			}
		}
		return $rCounts;
	}

	// ── Before and after the copy ────────────────────────────────────

	/** The panel settings kept with keep_settings (those the migration overwrites). */
	public static function settingsSnapshot(DatabaseHandler $db): array {
		$db->query('SELECT `server_name`, `default_timezone`, `recaptcha_v2_secret_key`, `recaptcha_v2_site_key` FROM `settings` LIMIT 1;');
		return $db->get_row() ?: [];
	}

	public static function restoreSettings(DatabaseHandler $db, array $rSnapshot): void {
		if ($rSnapshot === []) {
			return;
		}
		$db->query('UPDATE `settings` SET `server_name` = ?, `default_timezone` = ?, `recaptcha_v2_secret_key` = ?, `recaptcha_v2_site_key` = ?;', $rSnapshot['server_name'], $rSnapshot['default_timezone'], $rSnapshot['recaptcha_v2_secret_key'], $rSnapshot['recaptcha_v2_site_key']);
	}

	/** This panel's admin accounts (their group is an admin group), kept with keep_admins. */
	public static function adminSnapshot(DatabaseHandler $db): array {
		$db->query('SELECT `u`.* FROM `users` `u` JOIN `users_groups` `g` ON `g`.`group_id` = `u`.`member_group_id` WHERE `g`.`is_admin` = 1;');
		return $db->get_rows() ?: [];
	}

	/**
	 * Put this panel's admin accounts back next to the imported ones: each
	 * whose username the import did not bring, with a new id, in the first
	 * admin group the import brought (or kept). Returns the usernames added.
	 *
	 * @return string[]
	 */
	public static function restoreAdmins(DatabaseHandler $db, array $rAdmins): array {
		if ($rAdmins === []) {
			return [];
		}
		$db->query('SELECT `group_id` FROM `users_groups` WHERE `is_admin` = 1 ORDER BY `group_id` ASC LIMIT 1;');
		$rGroup = (int) $db->get_col();
		if ($rGroup <= 0) {
			return [];
		}
		$db->query('SHOW COLUMNS FROM `users`;');
		$rColumns = array_column($db->get_rows() ?: [], 'Field');
		$rAdded = [];
		foreach ($rAdmins as $rAdmin) {
			$db->query('SELECT COUNT(*) FROM `users` WHERE `username` = ?;', $rAdmin['username']);
			if ((int) $db->get_col() > 0) {
				continue;
			}
			$rRow = array_intersect_key($rAdmin, array_flip($rColumns));
			unset($rRow['id']);
			$rRow['member_group_id'] = $rGroup;
			$rRow['owner_id'] = null;
			$rNames = array_keys($rRow);
			$db->query('INSERT INTO `users` (`' . implode('`, `', $rNames) . '`) VALUES (' . implode(', ', array_fill(0, count($rNames), '?')) . ');', ...array_values($rRow));
			$rAdded[] = (string) $rAdmin['username'];
		}
		return $rAdded;
	}

	/**
	 * Odin's built-in groups (can_delete 0: Channel Admin, Registered Users,
	 * Banned, Resellers) are not copied, and their ids mean other groups here
	 * (1 Administrators, 2 Resellers). Where their accounts go: an admin
	 * group to 1, a reseller group to 2, any other (no panel role in Odin) to
	 * 2 and disabled. [odin group id => [panel group id, disable]].
	 *
	 * @return array<int, array{0: int, 1: bool}>
	 */
	public static function builtinGroupMap(DatabaseHandler $rBackup): array {
		$rBackup->query('SELECT `group_id`, `is_admin`, `is_reseller` FROM `member_groups` WHERE `can_delete` = 0;');
		$rMap = [];
		foreach ($rBackup->get_rows() ?: [] as $rGroup) {
			if ((int) $rGroup['is_admin'] === 1) {
				$rMap[(int) $rGroup['group_id']] = [1, false];
			} elseif ((int) $rGroup['is_reseller'] === 1) {
				$rMap[(int) $rGroup['group_id']] = [2, false];
			} else {
				$rMap[(int) $rGroup['group_id']] = [2, true];
			}
		}
		return $rMap;
	}

	/**
	 * Move the imported accounts of Odin's built-in groups (builtinGroupMap)
	 * in one statement, so an account is moved once. Returns how many moved
	 * and how many were disabled.
	 *
	 * @param array<int|string, array{0: int, 1: bool}> $rMap
	 * @return array{moved: int, disabled: int}
	 */
	public static function remapGroups(DatabaseHandler $db, array $rMap): array {
		$rGroup = '';
		$rStatus = '';
		$rIds = [];
		foreach ($rMap as $rFrom => [$rTo, $rDisable]) {
			$rFrom = (int) $rFrom;
			$rIds[] = $rFrom;
			$rGroup .= ' WHEN ' . $rFrom . ' THEN ' . (int) $rTo;
			if ($rDisable) {
				$rStatus .= ' WHEN ' . $rFrom . ' THEN 0';
			}
		}
		if ($rIds === []) {
			return ['moved' => 0, 'disabled' => 0];
		}
		$rIn = implode(', ', $rIds);
		$db->query('SELECT COUNT(*) FROM `users` WHERE `member_group_id` IN (' . $rIn . ');');
		$rMoved = (int) $db->get_col();
		$rDisabled = 0;
		if ($rStatus !== '') {
			$db->query('SELECT COUNT(*) FROM `users` WHERE `member_group_id` IN (' . implode(', ', array_keys(array_filter($rMap, static fn($r) => $r[1]))) . ');');
			$rDisabled = (int) $db->get_col();
		}
		// status first: it reads the Odin group id, which the group column still holds.
		$db->query('UPDATE `users` SET `status` = CASE `member_group_id`' . ($rStatus !== '' ? $rStatus : ' WHEN -1 THEN 0') . ' ELSE `status` END, `member_group_id` = CASE `member_group_id`' . $rGroup . ' ELSE `member_group_id` END WHERE `member_group_id` IN (' . $rIn . ');');
		return ['moved' => $rMoved, 'disabled' => $rDisabled];
	}

	/** Where the panel's own streams of types not chosen wait while the migration runs. */
	public const KEEP_TABLES = ['streams' => '_odin_keep_streams', 'streams_servers' => '_odin_keep_streams_servers', 'streams_options' => '_odin_keep_streams_options'];

	/**
	 * The migration empties `streams`, `streams_servers` and `streams_options`
	 * whole when any stream group is imported. The panel's streams of the
	 * types not chosen are kept aside and put back (an unticked group is not
	 * touched). No stream group chosen: those tables are not touched at all.
	 *
	 * @param string[] $rGroups
	 * @return int[]
	 */
	public static function keepTypes(array $rGroups): array {
		$rStreams = array_intersect($rGroups, ['live', 'films', 'series']);
		if ($rStreams === []) {
			return [];
		}
		$rChosen = [];
		foreach ($rStreams as $rGroup) {
			$rChosen = array_merge($rChosen, self::GROUPS[$rGroup]['types']);
		}
		return array_values(array_diff(array_merge(self::LIVE_TYPES, self::FILM_TYPES, self::EPISODE_TYPES), $rChosen));
	}

	/** Whether the kept streams are waiting (an earlier attempt kept them). */
	public static function streamsKept(DatabaseHandler $db): bool {
		$db->query('SELECT COUNT(*) FROM `information_schema`.`tables` WHERE `table_schema` = DATABASE() AND `table_name` = ?;', self::KEEP_TABLES['streams']);
		return (int) $db->get_col() > 0;
	}

	/** Copy the panel's streams of these types, with their server rows and options, aside. Returns how many. */
	public static function keepStreams(DatabaseHandler $db, array $rTypes): int {
		self::dropKept($db);
		$rTypes = array_values(array_filter(array_map('intval', $rTypes)));
		$rIn = $rTypes === [] ? '0' : implode(', ', $rTypes);
		foreach (self::KEEP_TABLES as $rTable => $rKeep) {
			$db->query('CREATE TABLE `' . $rKeep . '` LIKE `' . $rTable . '`;');
		}
		$db->query('INSERT INTO `' . self::KEEP_TABLES['streams'] . '` SELECT * FROM `streams` WHERE `type` IN (' . $rIn . ');');
		$db->query('INSERT INTO `' . self::KEEP_TABLES['streams_servers'] . '` SELECT `ss`.* FROM `streams_servers` `ss` JOIN `streams` `s` ON `s`.`id` = `ss`.`stream_id` WHERE `s`.`type` IN (' . $rIn . ');');
		$db->query('INSERT INTO `' . self::KEEP_TABLES['streams_options'] . '` SELECT `so`.* FROM `streams_options` `so` JOIN `streams` `s` ON `s`.`id` = `so`.`stream_id` WHERE `s`.`type` IN (' . $rIn . ');');
		$db->query('SELECT COUNT(*) FROM `' . self::KEEP_TABLES['streams'] . '`;');
		return (int) $db->get_col();
	}

	/**
	 * Put the kept streams back as they were (their servers, on demand and
	 * options). A kept stream whose id an imported one now has is not put
	 * back (counted as clashed). Null when nothing was kept.
	 *
	 * @return array{kept: int, clashed: int}|null
	 */
	public static function restoreStreams(DatabaseHandler $db): ?array {
		if (!self::streamsKept($db)) {
			return null;
		}
		[$rStreams, $rServers, $rOptions] = array_values(self::KEEP_TABLES);
		$db->query('SELECT COUNT(*) FROM `' . $rStreams . '` `k` JOIN `streams` `s` ON `s`.`id` = `k`.`id`;');
		$rClashed = (int) $db->get_col();
		if ($rClashed > 0) {
			$db->query('DELETE `k` FROM `' . $rStreams . '` `k` JOIN `streams` `s` ON `s`.`id` = `k`.`id`;');
		}
		$db->query('INSERT INTO `streams` SELECT * FROM `' . $rStreams . '`;');
		// Server rows and options get new row ids: the imported rows may hold the old ones.
		foreach ([$rServers => ['streams_servers', 'server_stream_id'], $rOptions => ['streams_options', 'id']] as $rKeep => [$rTable, $rKey]) {
			$db->query('SHOW COLUMNS FROM `' . $rTable . '`;');
			$rColumns = array_values(array_filter(array_column($db->get_rows() ?: [], 'Field'), static fn($rField): bool => $rField !== $rKey));
			$rList = '`' . implode('`, `', $rColumns) . '`';
			$db->query('INSERT INTO `' . $rTable . '` (' . $rList . ') SELECT ' . '`k`.' . implode(', `k`.', array_map(static fn($c) => '`' . $c . '`', $rColumns)) . ' FROM `' . $rKeep . '` `k` JOIN `' . $rStreams . '` `ks` ON `ks`.`id` = `k`.`stream_id`;');
		}
		$db->query('SELECT COUNT(*) FROM `' . $rStreams . '`;');
		$rKept = (int) $db->get_col();
		self::dropKept($db);
		return ['kept' => $rKept, 'clashed' => $rClashed];
	}

	public static function dropKept(DatabaseHandler $db): void {
		foreach (self::KEEP_TABLES as $rKeep) {
			$db->query('DROP TABLE IF EXISTS `' . $rKeep . '`;');
		}
	}

	/** This panel's MAIN server (its id), where every stream goes. */
	public static function mainServer(DatabaseHandler $db): int {
		$db->query('SELECT `id` FROM `servers` WHERE `is_main` = 1 ORDER BY `id` ASC LIMIT 1;');
		$rId = (int) $db->get_col();
		return $rId > 0 ? $rId : (defined('SERVER_ID') ? (int) SERVER_ID : 1);
	}

	/** Take out the streams of types not chosen, with their server rows and options. Returns how many went. */
	public static function dropTypes(DatabaseHandler $db, array $rTypes): int {
		$rTypes = array_values(array_filter(array_map('intval', $rTypes)));
		if ($rTypes === []) {
			return 0;
		}
		$rIn = implode(', ', $rTypes);
		$db->query('DELETE `ss` FROM `streams_servers` `ss` JOIN `streams` `s` ON `s`.`id` = `ss`.`stream_id` WHERE `s`.`type` IN (' . $rIn . ');');
		$db->query('DELETE `so` FROM `streams_options` `so` JOIN `streams` `s` ON `s`.`id` = `so`.`stream_id` WHERE `s`.`type` IN (' . $rIn . ');');
		$db->query('SELECT COUNT(*) FROM `streams` WHERE `type` IN (' . $rIn . ');');
		$rCount = (int) $db->get_col();
		$db->query('DELETE FROM `streams` WHERE `type` IN (' . $rIn . ');');
		return $rCount;
	}

	/**
	 * Every stream on this panel's MAIN server, once: Odin's rows name Odin's
	 * servers, which are not imported. A live channel or radio stream with no
	 * row gets one. With $rOnDemand, live channels and radio are on demand
	 * (a created channel cannot be).
	 *
	 * @return array{moved: int, added: int, on_demand: int}
	 */
	public static function streamsToMain(DatabaseHandler $db, int $rMain, bool $rOnDemand): array {
		// One row per stream: the lowest server_stream_id stays.
		$db->query('DELETE `a` FROM `streams_servers` `a` JOIN `streams_servers` `b` ON `a`.`stream_id` = `b`.`stream_id` AND `a`.`server_stream_id` > `b`.`server_stream_id`;');
		$db->query('SELECT COUNT(*) FROM `streams_servers` WHERE `server_id` IS NULL OR `server_id` <> ?;', $rMain);
		$rMoved = (int) $db->get_col();
		$db->query('UPDATE `streams_servers` SET `server_id` = ?, `parent_id` = NULL, `pid` = NULL, `monitor_pid` = NULL, `stream_status` = 0 WHERE `server_id` IS NULL OR `server_id` <> ?;', $rMain, $rMain);
		$db->query('SELECT COUNT(*) FROM `streams` `s` WHERE `s`.`type` IN (1, 3, 4) AND NOT EXISTS (SELECT 1 FROM `streams_servers` `ss` WHERE `ss`.`stream_id` = `s`.`id`);');
		$rAdded = (int) $db->get_col();
		$db->query('INSERT INTO `streams_servers` (`stream_id`, `server_id`, `parent_id`, `on_demand`, `stream_status`) SELECT `s`.`id`, ?, NULL, 0, 0 FROM `streams` `s` WHERE `s`.`type` IN (1, 3, 4) AND NOT EXISTS (SELECT 1 FROM `streams_servers` `ss` WHERE `ss`.`stream_id` = `s`.`id`);', $rMain);
		$rOn = 0;
		if ($rOnDemand) {
			$db->query('UPDATE `streams_servers` `ss` JOIN `streams` `s` ON `s`.`id` = `ss`.`stream_id` SET `ss`.`on_demand` = 1 WHERE `s`.`type` IN (1, 4);');
			$db->query('SELECT COUNT(*) FROM `streams_servers` `ss` JOIN `streams` `s` ON `s`.`id` = `ss`.`stream_id` WHERE `s`.`type` IN (1, 4) AND `ss`.`on_demand` = 1;');
			$rOn = (int) $db->get_col();
		}
		return ['moved' => $rMoved, 'added' => $rAdded, 'on_demand' => $rOn];
	}

	/**
	 * Take the ids of streams and series that are not here out of the
	 * bouquets (after types were dropped). Returns the bouquets changed.
	 */
	public static function tidyBouquets(DatabaseHandler $db): int {
		$db->query('SELECT `id` FROM `streams`;');
		$rStreams = array_flip(array_map('intval', array_column($db->get_rows() ?: [], 'id')));
		$db->query('SELECT `id` FROM `streams_series`;');
		$rSeries = array_flip(array_map('intval', array_column($db->get_rows() ?: [], 'id')));
		$db->query('SELECT `id`, `bouquet_channels`, `bouquet_movies`, `bouquet_radios`, `bouquet_series` FROM `bouquets`;');
		$rChanged = 0;
		foreach ($db->get_rows() ?: [] as $rBouquet) {
			$rNew = [];
			foreach (['bouquet_channels' => $rStreams, 'bouquet_movies' => $rStreams, 'bouquet_radios' => $rStreams, 'bouquet_series' => $rSeries] as $rColumn => $rHave) {
				$rIds = json_decode((string) $rBouquet[$rColumn], true);
				$rIds = is_array($rIds) ? $rIds : [];
				$rKeep = array_values(array_filter($rIds, static fn($rId): bool => isset($rHave[(int) $rId])));
				$rNew[$rColumn] = json_encode(array_map('intval', $rKeep));
				if (count($rKeep) !== count($rIds)) {
					$rNew['changed'] = true;
				}
			}
			if (!empty($rNew['changed'])) {
				$db->query('UPDATE `bouquets` SET `bouquet_channels` = ?, `bouquet_movies` = ?, `bouquet_radios` = ?, `bouquet_series` = ? WHERE `id` = ?;', $rNew['bouquet_channels'], $rNew['bouquet_movies'], $rNew['bouquet_radios'], $rNew['bouquet_series'], $rBouquet['id']);
				$rChanged++;
			}
		}
		return $rChanged;
	}
}
