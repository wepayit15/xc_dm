<?php

namespace XcVm\Public\Controllers\Admin;

use XcVm\Core\Util\AdminHelpers;
use XcVm\Domain\Import\OdinImport;

/**
 * OdinImportController — Import from Odin (admin/odin_import.php, XC_DM v094):
 * an Odin / Xtream Codes database backup into this panel, by groups
 * (Domain\Import\OdinImport). Full admins with the `database` permission only.
 *
 * Route:  GET /admin/odin_import → index()
 *
 * @renders Views/admin/odin_import.php
 *
 * @package XC_DM_Public_Controllers_Admin
 * @license AGPL-3.0 https://www.gnu.org/licenses/agpl-3.0.html
 */
class OdinImportController extends BaseAdminController {
	public function index() {
		$this->requirePermission();
		if (empty($GLOBALS['rPermissions']['is_admin'])) {
			AdminHelpers::goHome();
			exit;
		}
		$this->setTitle('Import from Odin');
		$rState = OdinImport::state();
		$this->render('odin_import', [
			'rState' => $rState,
			'rRunning' => OdinImport::running($rState),
			'rFiles' => OdinImport::files(),
			'rDir' => OdinImport::dir(),
			'rLog' => OdinImport::logTail(),
		]);
	}
}
