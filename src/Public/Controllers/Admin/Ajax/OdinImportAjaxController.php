<?php

namespace XcVm\Public\Controllers\Admin\Ajax;

use XcVm\Core\Http\RequestManager;
use XcVm\Domain\Import\OdinImport;

/**
 * The Import from Odin page's actions (Views/admin/odin_import.php, XC_DM v094):
 * a backup uploaded in pieces, loaded into the migration database, imported by
 * groups, and the job's progress. Full admins with the `database` permission,
 * by POST.
 *
 * @package XC_DM_Public_Controllers_Admin_Ajax
 * @license AGPL-3.0 https://www.gnu.org/licenses/agpl-3.0.html
 */
class OdinImportAjaxController extends BaseAjaxController {
	/** action=odin_import_upload: one piece of a backup (under the panel's 8 MB request limit). */
	public function upload(): never {
		$this->guard();
		$rChunk = $_FILES['chunk']['tmp_name'] ?? '';
		if (!is_string($rChunk) || $rChunk === '' || !is_uploaded_file($rChunk)) {
			$this->json(['result' => false, 'error' => 'odin_import_upload_failed']);
		}
		if (OdinImport::running()) {
			$this->json(['result' => false, 'error' => 'odin_import_busy']);
		}
		[$rOk, $rWhat] = OdinImport::appendChunk((string) RequestManager::get('name'), (int) RequestManager::get('offset'), $rChunk, (bool) RequestManager::get('last'));
		$this->json($rOk ? ['result' => true, 'name' => $rWhat] : ['result' => false, 'error' => $rWhat]);
	}

	/** action=odin_import_load: restore the chosen backup into the migration database, in the background. */
	public function load(): never {
		$this->guard();
		$rName = OdinImport::safeName((string) RequestManager::get('file'));
		if ($rName === null || !is_file(OdinImport::dir() . $rName)) {
			$this->json(['result' => false, 'error' => 'odin_import_no_file']);
		}
		$this->start('load', array_filter(['stage' => 'loading', 'file' => $rName, 'keep' => OdinImport::state()['keep'] ?? null], static fn($v) => $v !== null));
	}

	/** action=odin_import_run: import the chosen groups from the loaded backup, in the background. */
	public function run(): never {
		$this->guard();
		$rState = OdinImport::state();
		if (($rState['stage'] ?? '') !== 'loaded' && !(($rState['stage'] ?? '') === 'failed' && ($rState['failed_step'] ?? '') === 'run')) {
			$this->json(['result' => false, 'error' => 'odin_import_not_loaded']);
		}
		$rGroups = OdinImport::withNeeds((array) (RequestManager::get('groups') ?? []));
		if ($rGroups === []) {
			$this->json(['result' => false, 'error' => 'odin_import_no_groups']);
		}
		$rPosted = [];
		foreach (array_keys(OdinImport::OPTIONS) as $rKey) {
			$rPosted[$rKey] = (bool) RequestManager::get($rKey);
		}
		// `keep`: what an earlier, stopped attempt took before it touched anything.
		$this->start('run', array_filter(['stage' => 'importing', 'file' => $rState['file'] ?? '', 'counts' => $rState['counts'] ?? [], 'groups' => $rGroups, 'options' => OdinImport::options($rPosted), 'keep' => $rState['keep'] ?? null], static fn($v) => $v !== null));
	}

	/** action=odin_import_status: the job's stage and the end of its log. */
	public function status(): never {
		$this->guard(false);
		$rState = OdinImport::state();
		$this->json(['result' => true, 'stage' => $rState['stage'] ?? 'idle', 'running' => OdinImport::running($rState), 'error' => $rState['error'] ?? null, 'counts' => $rState['counts'] ?? null, 'panel_backup' => $rState['panel_backup'] ?? null, 'log' => OdinImport::logTail()]);
	}

	private function start(string $rStep, array $rState): never {
		if (OdinImport::running()) {
			$this->json(['result' => false, 'error' => 'odin_import_busy']);
		}
		OdinImport::saveState($rState + ['requested' => time()]);
		shell_exec(escapeshellarg(PHP_BIN) . ' ' . escapeshellarg(MAIN_HOME . 'console.php') . ' odin:import ' . $rStep . ' > /dev/null 2>&1 &');
		$this->json(['result' => true]);
	}

	private function guard(bool $rPost = true): void {
		$this->requireXhr();
		$this->gate('adv', 'database');
		if (empty($GLOBALS['rPermissions']['is_admin'])) {
			$this->fail(['error' => 'permission']);
		}
		if ($rPost && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
			$this->fail(['error' => 'method']);
		}
	}
}
