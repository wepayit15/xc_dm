<?php

namespace XcVm\Public\Controllers\Admin\Ajax;

use XcVm\Core\Http\RequestManager;
use XcVm\Domain\Payment\PaymentNodes;
use XcVm\Domain\Payment\Payments;

/**
 * The Payments page's actions (Views/admin/payments.php, XC_DM v084): the
 * switch and currency, a product saved or deleted, a server made a payment
 * node or a load balancer again. Each asks for the `settings` permission and
 * a POST.
 *
 * @package XC_DM_Public_Controllers_Admin_Ajax
 * @license AGPL-3.0 https://www.gnu.org/licenses/agpl-3.0.html
 */
class PaymentAjaxController extends BaseAjaxController {
	/** action=payments_settings_save */
	public function saveSettings(): never {
		$this->guard();
		$rOk = Payments::saveSettings((bool) RequestManager::get('payments_enabled'), (string) RequestManager::get('payments_currency'));
		$this->json(['result' => $rOk, 'error' => $rOk ? null : 'payments_error_currency']);
	}

	/** action=payments_product_save */
	public function saveProduct(): never {
		$this->guard();
		[$rOk, $rError] = Payments::saveProduct(RequestManager::getAll());
		$this->json(['result' => $rOk, 'error' => $rError]);
	}

	/** action=payments_product_delete */
	public function deleteProduct(): never {
		$this->guard();
		$this->json(['result' => Payments::deleteProduct((int) RequestManager::get('id'))]);
	}

	/** action=payments_node_set */
	public function setNode(): never {
		$this->guard();
		$rError = PaymentNodes::set((int) RequestManager::get('id'), (bool) RequestManager::get('on'));
		$this->json(['result' => $rError === null, 'error' => $rError]);
	}

	private function guard(): void {
		$this->requireXhr();
		$this->gate('adv', 'settings');
		if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
			$this->fail(['error' => 'method']);
		}
	}
}
