<?php

use PHPUnit\Framework\TestCase;
use XcVm\Cli\Commands\MigrateCommand;
use XcVm\Cli\Commands\MigrationGuard;

/**
 * XC_DM v094: an Xtream Codes / Odin backup has `reg_users` and
 * `streaming_servers`, not the other panels' `members` or `servers`, which the
 * table list also names. The migration steps only the tables the backup has: a
 * step that read a missing table failed its query, and MigrationGuard stopped
 * the whole migration right after the first step.
 */
final class MigratePresentTablesTest extends TestCase {
	public function testOnlyTheTablesTheBackupHasAreMigrated(): void {
		$rBackup = new TestDb();
		foreach (['reg_users', 'users', 'streams', 'streaming_servers', 'streams_sys', 'user_activity'] as $rTable) {
			$rBackup->exec('CREATE TABLE `' . $rTable . '` (`id` int PRIMARY KEY);');
		}

		$rTables = MigrateCommand::presentTables(new MigrationGuard(), $rBackup, MigrateCommand::XC_TABLES);

		$this->assertSame(['reg_users', 'users', 'streaming_servers', 'streams', 'streams_sys'], $rTables, 'in the list\'s order, without members, servers, groups, categories or stream_servers');
	}

	public function testAChoiceFromTheSetupPageKeepsOnlyWhatTheBackupHas(): void {
		$rBackup = new TestDb();
		$rBackup->exec('CREATE TABLE `streams` (`id` int PRIMARY KEY);');

		$this->assertSame(['streams'], MigrateCommand::presentTables(new MigrationGuard(), $rBackup, ['members', 'streams']));
	}

	public function testAnEmptyBackupHasNothingToMigrate(): void {
		$this->assertSame([], MigrateCommand::presentTables(new MigrationGuard(), new TestDb(), MigrateCommand::XC_TABLES));
	}
}
