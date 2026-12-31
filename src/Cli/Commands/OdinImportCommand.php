<?php

namespace XcVm\Cli\Commands;

use XcVm\Cli\CommandInterface;
use XcVm\Core\Backup\BackupService;
use XcVm\Core\Cluster\StreamVersions;
use XcVm\Core\Config\SettingsManager;
use XcVm\Core\Database\DatabaseHandler;
use XcVm\Domain\Import\OdinImport;
use XcVm\Infrastructure\Database\DatabaseAware;

/**
 * XC_DM v094 — the Import from Odin page's background job (Domain\Import\OdinImport).
 *
 *   console.php odin:import load   restore the chosen backup into xc_vm_migrate and count it
 *   console.php odin:import run    back up this panel, migrate the chosen groups, tidy up
 *
 * What to do comes from the job's state file (the page writes it); progress
 * goes to the job's log. Started by the page as the panel's user (xc_vm).
 *
 * @package XC_DM_Cli_Commands
 * @license AGPL-3.0 https://www.gnu.org/licenses/agpl-3.0.html
 */
class OdinImportCommand implements CommandInterface {
	use DatabaseAware;

	public function getName(): string {
		return 'odin:import';
	}

	public function getDescription(): string {
		return 'Import from Odin: load a backup (load) or import the chosen groups (run)';
	}

	public function execute(array $rArgs): int {
		$rStep = (string) ($rArgs[0] ?? '');
		if (!in_array($rStep, ['load', 'run'], true)) {
			echo "Usage: console.php odin:import load|run (started by the Import from Odin page)\n";
			return 1;
		}
		cli_set_process_title('XC_VM[OdinImport]');
		$rState = OdinImport::state();
		$rState['pid'] = getmypid();
		$rState['stage'] = $rStep === 'load' ? 'loading' : 'importing';
		$rState['started'] = time();
		unset($rState['error']);
		OdinImport::saveState($rState);
		try {
			$rOk = $rStep === 'load' ? $this->load($rState) : $this->run($rState);
		} catch (\Throwable $e) {
			OdinImport::log('Stopped: ' . $e->getMessage());
			$rState['error'] = $e->getMessage();
			$rOk = false;
		}
		$rState['pid'] = 0;
		$rState['finished'] = time();
		$rState['stage'] = $rOk ? ($rStep === 'load' ? 'loaded' : 'done') : 'failed';
		$rState['failed_step'] = $rOk ? null : $rStep;
		OdinImport::saveState($rState);
		return $rOk ? 0 : 1;
	}

	/** Restore the backup into xc_vm_migrate (without database switches or object owners) and count what it holds. */
	private function load(array &$rState): bool {
		@unlink(OdinImport::logFile());
		$rName = OdinImport::safeName((string) ($rState['file'] ?? ''));
		$rFile = $rName === null ? '' : OdinImport::dir() . $rName;
		if ($rName === null || !is_file($rFile)) {
			throw new \RuntimeException('The backup file is not in ' . OdinImport::dir());
		}
		if ($this->migrationRunning()) {
			throw new \RuntimeException('A migration is running.');
		}
		OdinImport::log('Loading ' . $rName . ' (' . round(filesize($rFile) / 1048576) . ' MB).');
		// A .gz backup is read through zlib: no unpacked copy beside the copy for the restore.
		$rSource = str_ends_with(strtolower($rName), '.gz') ? 'compress.zlib://' . $rFile : $rFile;
		$rCopy = OdinImport::dir() . '.restore.sql';
		$rDropped = ToolsCommand::stripDatabaseSwitches($rSource, $rCopy);
		if ($rDropped === null) {
			@unlink($rCopy);
			throw new \RuntimeException('Could not read the backup or write the copy for the restore (is the disk full, or the .gz damaged?).');
		}
		OdinImport::log('Copy ready (' . round(filesize($rCopy) / 1048576) . ' MB); restoring into the migration database. A large backup takes a few minutes.');
		$db = self::db();
		$db->close_mysql();   // the copy can take longer than a connection may idle
		$db->db_connect();
		$db->query('DROP DATABASE IF EXISTS `xc_vm_migrate`;');
		$db->query('CREATE DATABASE IF NOT EXISTS `xc_vm_migrate`;');
		$rRestored = (bool) \XC_VM::db_restore($rCopy, 'xc_vm_migrate');
		@unlink($rCopy);
		if (!$rRestored) {
			throw new \RuntimeException('The restore failed. MariaDB said: ' . ((string) (\XC_VM::$lastRestoreError ?? '') ?: 'nothing'));
		}
		$odb = new DatabaseHandler(migrate: true);
		try {
			if (!OdinImport::isOdinSchema($odb)) {
				throw new \RuntimeException('This backup is not an Odin / Xtream Codes database (it has no reg_users, users and streams tables).');
			}
			// Odin's logs and statistics (MigrateCommand::LEGACY_JUNK, odin_blocker
			// among them with millions of rows) are never imported: dropped here,
			// or the migration's recovery copy of the source pages through them
			// for an hour. The backup file itself stays in the import folder.
			// admin_settings stays: the migration reads Odin's reCAPTCHA keys from it.
			$rJunk = array_values(array_diff(array_intersect(MigrateCommand::LEGACY_JUNK, array_keys(OdinImport::backupTables($odb))), ['admin_settings']));
			foreach ($rJunk as $rTable) {
				$odb->query('DROP TABLE IF EXISTS `' . $rTable . '`;');
			}
			if ($rJunk !== []) {
				OdinImport::log('Left out Odin\'s logs and statistics: ' . implode(', ', $rJunk) . '.');
			}
			$rState['counts'] = OdinImport::counts($odb);
			$rState['tables'] = count(OdinImport::backupTables($odb));
		} finally {
			$odb->close_mysql();
		}
		OdinImport::log('Loaded: ' . $rState['tables'] . ' tables. Choose what to import.');
		return true;
	}

	/** Back up this panel, migrate the chosen groups' tables, then put streams on MAIN and tidy up. */
	private function run(array &$rState): bool {
		$rGroups = OdinImport::withNeeds((array) ($rState['groups'] ?? []));
		$rOptions = OdinImport::options((array) ($rState['options'] ?? []));
		if ($rGroups === []) {
			throw new \RuntimeException('No group was chosen.');
		}
		if ($this->migrationRunning()) {
			throw new \RuntimeException('A migration is running.');
		}
		if (file_exists(TMP_PATH . '.migration.cleanup')) {
			throw new \RuntimeException('An earlier migration was interrupted during its clean-up; see ' . TMP_PATH . '.migration.cleanup.');
		}
		// The migration ends by saving the backup's other tables there: checked
		// first, not after the copy (a folder left by a migration run as root).
		$rModules = MAIN_HOME . 'Modules/migration/';
		if (is_dir($rModules) ? !is_writable($rModules) : !is_writable(MAIN_HOME . 'Modules/')) {
			throw new \RuntimeException('The panel cannot write ' . $rModules . ' (made by root?). Run as root: chown -R xc_vm:xc_vm ' . $rModules);
		}
		$db = self::db();
		$db->query("SELECT COUNT(*) FROM `information_schema`.`tables` WHERE `table_schema` = 'xc_vm_migrate';");
		if ((int) $db->get_col() === 0) {
			throw new \RuntimeException('The migration database is empty: load the backup again.');
		}
		OdinImport::log('Importing: ' . implode(', ', $rGroups) . '.');

		OdinImport::log('Backing up this panel first.');
		$rBackup = BackupService::dumpFor($db, 'pre_odin_import');
		if ($rBackup === null) {
			throw new \RuntimeException('The backup of this panel failed: nothing was imported.');
		}
		$rState['panel_backup'] = basename($rBackup);
		OdinImport::log('Panel backup: ' . basename($rBackup) . ' (Backups page).');

		// What is kept is taken before the first attempt and remembered until an
		// import finishes: a retry after a stop must not keep what the stopped
		// attempt had already brought from Odin.
		$rKeep = (array) ($rState['keep'] ?? []);
		$rKeep['settings'] ??= OdinImport::settingsSnapshot($db);
		$rKeep['admins'] ??= OdinImport::adminSnapshot($db);
		// The panel's streams of types not ticked: the migration empties the
		// stream tables whole, so they are kept aside (once: a retry keeps
		// what the first attempt kept) and put back after it.
		$rKeepTypes = OdinImport::keepTypes($rGroups);
		if ($rKeepTypes !== [] && empty($rKeep['streams'])) {
			$rKept = OdinImport::keepStreams($db, $rKeepTypes);
			$rKeep['streams'] = true;
			OdinImport::log('Keeping this panel\'s ' . number_format($rKept) . ' streams of the types not ticked.');
		}
		$rState['keep'] = $rKeep;
		OdinImport::saveState($rState);
		$rSettings = $rOptions['keep_settings'] ? $rKeep['settings'] : [];
		$rAdmins = $rOptions['keep_admins'] && in_array('resellers', $rGroups, true) ? $rKeep['admins'] : [];

		// Odin's built-in groups are not copied: where their accounts go is read
		// from the backup now (the migration empties it) and kept for a retry.
		if (in_array('resellers', $rGroups, true) && !isset($rKeep['group_map'])) {
			$rKeep['group_map'] = OdinImport::builtinGroupMap(new DatabaseHandler(migrate: true));
			$rState['keep'] = $rKeep;
			OdinImport::saveState($rState);
		}

		// The core migration, for exactly these tables.
		file_put_contents(TMP_PATH . '.migration.options', json_encode(OdinImport::tablesFor($rGroups)));
		@unlink(TMP_PATH . '.migration.status');
		$rOk = $this->migrate();
		@unlink(TMP_PATH . '.migration.options');
		if (!$rOk) {
			throw new \RuntimeException('The migration stopped (see the lines above). This panel\'s backup ' . basename($rBackup) . ' can be restored from the Backups page.');
		}
		// The panel's connections idle out after 60 s (init_connect): the migration took longer.
		$db = self::db();
		$db->close_mysql();
		$db->db_connect();

		OdinImport::log('Tidying up.');
		$rDropped = OdinImport::dropTypes($db, OdinImport::unwantedTypes($rGroups));
		if ($rDropped > 0) {
			OdinImport::log('Left out ' . number_format($rDropped) . ' streams of types not chosen.');
		}
		if (array_intersect($rGroups, ['live', 'films', 'series']) !== []) {
			$rMain = OdinImport::mainServer($db);
			$rMoved = OdinImport::streamsToMain($db, $rMain, $rOptions['live_on_demand']);
			OdinImport::log('Streams on this MAIN server: ' . number_format($rMoved['moved']) . ' moved from Odin\'s servers, ' . number_format($rMoved['added']) . ' live given a server' . ($rOptions['live_on_demand'] ? ', ' . number_format($rMoved['on_demand']) . ' live and radio on demand' : '') . '.');
		}
		if (!empty($rKeep['streams'])) {
			$rBack = OdinImport::restoreStreams($db);
			unset($rKeep['streams'], $rState['keep']['streams']);
			OdinImport::saveState($rState);
			if ($rBack !== null) {
				OdinImport::log('Put back this panel\'s ' . number_format($rBack['kept']) . ' streams of the types not ticked, on their servers as before' . ($rBack['clashed'] > 0 ? '; ' . number_format($rBack['clashed']) . ' had the id of an imported stream and were not put back (in the panel backup)' : '') . '.');
				if (!StreamVersions::seedHolders($db) || StreamVersions::reset($db) <= 0) {
					OdinImport::log('Warning: stream versions could not be updated; load balancers pick the streams up at their next full check.');
				}
			}
		}
		if (in_array('bouquets', $rGroups, true) || $rDropped > 0) {
			$rTidied = OdinImport::tidyBouquets($db);
			if ($rTidied > 0) {
				OdinImport::log($rTidied . ' bouquets no longer list streams that were not imported.');
			}
		}
		if (!empty($rKeep['group_map'])) {
			$rMoved = OdinImport::remapGroups($db, (array) $rKeep['group_map']);
			if ($rMoved['moved'] > 0) {
				OdinImport::log('Accounts of Odin\'s built-in groups: ' . number_format($rMoved['moved']) . ' put in Administrators or Resellers' . ($rMoved['disabled'] > 0 ? ', ' . number_format($rMoved['disabled']) . ' of them disabled (Registered Users or Banned in Odin: no panel role there)' : '') . '.');
			}
		}
		if ($rSettings !== []) {
			OdinImport::restoreSettings($db, $rSettings);
			OdinImport::log('Kept this panel\'s name, time zone and reCAPTCHA keys.');
		}
		if ($rAdmins !== []) {
			$rAdded = OdinImport::restoreAdmins($db, $rAdmins);
			OdinImport::log($rAdded === [] ? 'This panel\'s admin accounts: Odin has accounts of the same names; Odin\'s are kept.' : 'Kept this panel\'s admin accounts: ' . implode(', ', $rAdded) . '.');
		}
		SettingsManager::clearCache();
		unset($rState['keep']);
		OdinImport::log('Done. Review the settings and the servers\' streams before letting customers in.');
		return true;
	}

	/** Run `console.php migrate`, its output into the job's log; true when it finished well. */
	private function migrate(): bool {
		$rProcess = proc_open([PHP_BIN, MAIN_HOME . 'console.php', 'migrate'], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $rPipes, MAIN_HOME);
		if (!is_resource($rProcess)) {
			OdinImport::log('Could not start the migration.');
			return false;
		}
		while (($rLine = fgets($rPipes[1])) !== false) {
			$rLine = trim($rLine);
			if ($rLine !== '') {
				OdinImport::log($rLine);
			}
		}
		fclose($rPipes[1]);
		$rCode = proc_close($rProcess);
		return $rCode === 0 && (int) @file_get_contents(TMP_PATH . '.migration.status') === 2;
	}

	private function migrationRunning(): bool {
		$rPid = (int) @file_get_contents(TMP_PATH . '.migration.pid');
		return $rPid > 0 && MigrateCommand::isRunning($rPid);
	}
}
