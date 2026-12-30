<?php

namespace XcVm\Domain\Payment;

/**
 * A card payment provider as MAIN uses it (XC_DM v084). MAIN alone holds the
 * provider's keys: it opens the checkout for an order and, when the payment
 * node reports a payment, asks the provider itself whether that payment is
 * real, for this order and for its amount, before anything is applied.
 *
 * @package XC_DM_Domain_Payment
 * @license AGPL-3.0 https://www.gnu.org/licenses/agpl-3.0.html
 */
interface PaymentProvider {
	/** The provider's name as orders record it (`payment_orders.provider`). */
	public function name(): string;

	/** Whether its keys are set, so orders can be opened. */
	public function ready(): bool;

	/**
	 * Open a checkout for an order.
	 *
	 * @param array<string, mixed> $rOrder The `payment_orders` row.
	 * @param string $rDescription What the customer sees on the checkout.
	 * @return array{ok: bool, checkout_url?: string, provider_ref?: string, error?: string}
	 */
	public function checkout(array $rOrder, string $rDescription): array;

	/**
	 * Ask the provider about a payment the payment node reported.
	 *
	 * @param array<string, mixed> $rOrder The `payment_orders` row.
	 * @param string $rTransaction The provider's transaction id, as reported.
	 * @return array{paid: bool, provider_ref?: string, amount_cents?: int, currency?: string, error?: string}
	 *   paid only when the provider says the transaction is completed; the
	 *   reference, amount and currency are the provider's own, compared by
	 *   Payments::confirm().
	 */
	public function verify(array $rOrder, string $rTransaction): array;
}
