<?php

namespace XcVm\Domain\Payment;

/**
 * The provider while none is set up: no checkout opens and no payment is
 * taken as paid.
 *
 * @package XC_DM_Domain_Payment
 * @license AGPL-3.0 https://www.gnu.org/licenses/agpl-3.0.html
 */
final class NoProvider implements PaymentProvider {
	public function name(): string {
		return 'none';
	}

	public function ready(): bool {
		return false;
	}

	public function checkout(array $rOrder, string $rDescription): array {
		return ['ok' => false, 'error' => 'PROVIDER_NOT_READY'];
	}

	public function verify(array $rOrder, string $rTransaction): array {
		return ['paid' => false, 'error' => 'PROVIDER_NOT_READY'];
	}
}
