<?php

namespace XcVm\Public\Controllers\Admin\Ajax;

use XcVm\Core\Http\RequestManager;
use XcVm\Core\Localization\Translator;
use XcVm\Domain\Payment\PaymentConfig;
use XcVm\Domain\Payment\PaymentNodes;
use XcVm\Domain\Payment\Payments;
use XcVm\Domain\Payment\VivaProvider;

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
		$rError = Payments::saveSettings((bool) RequestManager::get('payments_enabled'), (string) RequestManager::get('payments_currency'), RequestManager::get('payments_default_amount'), RequestManager::get('payments_default_period'));
		$this->json(['result' => $rError === null, 'error' => $rError]);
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

	/** action=payments_viva_save: Viva's environment and MAIN's keys (an empty secret keeps the stored one). */
	public function saveViva(): never {
		$this->guard();
		$rBad = PaymentConfig::save(RequestManager::getAll());
		$this->json(['result' => $rBad === null, 'error' => $rBad === null ? null : 'payments_error_viva_field', 'field' => $rBad]);
	}

	/** action=payments_viva_test: whether Viva accepts MAIN's Smart Checkout client. */
	public function testViva(): never {
		$this->guard();
		$rWhy = null;
		$rToken = (new VivaProvider())->token($rWhy);
		$this->json($rToken !== null ? ['result' => true] : ['result' => false, 'error' => 'payments_viva_test_failed', 'detail' => $rWhy]);
	}

	/** action=payments_refund: refund a paid order and take back what it gave where safe. */
	public function refund(): never {
		$this->guard();
		[$rOk, $rWhat] = Payments::refund((string) RequestManager::get('order_ref'), (int) ($GLOBALS['rUserInfo']['id'] ?? 0));
		$this->json(['result' => $rOk, 'detail' => str_starts_with($rWhat, 'payments_') ? Translator::get($rWhat) : $rWhat]);
	}

	private function guard(): void {
		$this->requireXhr();
		$this->gate('adv', 'settings');
		if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
			$this->fail(['error' => 'method']);
		}
	}
}
