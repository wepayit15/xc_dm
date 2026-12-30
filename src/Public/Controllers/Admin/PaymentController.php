<?php

namespace XcVm\Public\Controllers\Admin;

use XcVm\Domain\Line\PackageService;
use XcVm\Domain\Payment\PaymentConfig;
use XcVm\Domain\Payment\PaymentNodes;
use XcVm\Domain\Payment\Payments;

/**
 * PaymentController — Payments (admin/payments.php): the switch and currency,
 * the products for sale, the payment nodes and the latest orders
 * (Domain\Payment, XC_DM v084).
 *
 * Route:  GET /admin/payments → index()
 *
 * @renders Views/admin/payments.php
 *
 * @package XC_DM_Public_Controllers_Admin
 * @license AGPL-3.0 https://www.gnu.org/licenses/agpl-3.0.html
 */
class PaymentController extends BaseAdminController {
	public function index() {
		$this->requirePermission();
		$this->setTitle('Payments');
		$this->render('payments', [
			'rPaySettings' => Payments::settings(),
			'rProducts' => Payments::products(),
			'rPackages' => array_values(array_filter(PackageService::getAll() ?: [], static fn(array $rPackage): bool => (int) ($rPackage['official_duration'] ?? 0) > 0)),
			'rOrders' => Payments::orders(),
			'rTotals' => Payments::totals(),
			'rNodes' => PaymentNodes::all(),
			'rCandidates' => PaymentNodes::candidates(),
			'rProviderReady' => Payments::provider()->ready(),
			'rViva' => PaymentConfig::forPage(),
		]);
	}
}
