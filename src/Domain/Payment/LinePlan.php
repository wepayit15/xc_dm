<?php

namespace XcVm\Domain\Payment;

/**
 * A line's card plan (XC_DM v086): what the line pays by card. The admin sets
 * an amount and whether it is per month or per year on the line
 * (`lines.card_amount_cents`, `lines.card_period`); a line without one pays
 * the panel's default plan (settings `payments_default_cents`,
 * `payments_default_period`: 10.00 a month).
 *
 *  - month: the customer pays 1, 2, 3, 6 or 12 months, the amount times the
 *    months;
 *  - year: the customer pays 12 months, the amount.
 *
 * MAIN works the price out here every time; the payment node only names the
 * months the customer picked.
 *
 * @package XC_DM_Domain_Payment
 * @license AGPL-3.0 https://www.gnu.org/licenses/agpl-3.0.html
 */
final class LinePlan {
	public const PERIODS = ['month', 'year'];

	/** What a monthly plan may be paid for, in months. */
	public const MONTH_CHOICES = [1, 2, 3, 6, 12];

	public const DEFAULT_CENTS = 1000;

	/** @return array{amount_cents: int, period: string, own: bool} */
	public static function of(array $rLine, array $rSettings): array {
		$rCents = $rLine['card_amount_cents'] ?? null;
		$rPeriod = (string) ($rLine['card_period'] ?? '');
		if ($rCents !== null && (int) $rCents > 0 && in_array($rPeriod, self::PERIODS, true)) {
			return ['amount_cents' => (int) $rCents, 'period' => $rPeriod, 'own' => true];
		}
		$rDefault = (int) ($rSettings['payments_default_cents'] ?? self::DEFAULT_CENTS);
		$rDefaultPeriod = (string) ($rSettings['payments_default_period'] ?? 'month');
		return [
			'amount_cents' => ($rDefault > 0 && $rDefault <= Payments::MAX_PRICE_CENTS) ? $rDefault : self::DEFAULT_CENTS,
			'period' => in_array($rDefaultPeriod, self::PERIODS, true) ? $rDefaultPeriod : 'month',
			'own' => false,
		];
	}

	/**
	 * What the customer may pay: months => amount in cents.
	 *
	 * @param array{amount_cents: int, period: string} $rPlan
	 * @return array<int, int>
	 */
	public static function options(array $rPlan): array {
		if ($rPlan['period'] === 'year') {
			return [12 => (int) $rPlan['amount_cents']];
		}
		$rOut = [];
		foreach (self::MONTH_CHOICES as $rMonths) {
			$rOut[$rMonths] = (int) $rPlan['amount_cents'] * $rMonths;
		}
		return $rOut;
	}

	/** The price of these months on this plan, or null when the plan does not offer them. */
	public static function price(array $rPlan, int $rMonths): ?int {
		return self::options($rPlan)[$rMonths] ?? null;
	}

	/**
	 * A plan from what a form posted: an amount ("7", "7.50", "90,00") and a
	 * period. An empty amount is the default plan: [null, null]. Null when
	 * it does not read.
	 *
	 * @return array{0: int|null, 1: string|null}|null
	 */
	public static function fromForm(mixed $rAmount, mixed $rPeriod): ?array {
		if (trim((string) $rAmount) === '') {
			return [null, null];
		}
		$rCents = Payments::cents($rAmount);
		$rPeriod = (string) $rPeriod;
		if ($rCents === null || !in_array($rPeriod, self::PERIODS, true)) {
			return null;
		}
		return [$rCents, $rPeriod];
	}

	/** "10.00 / month", for the panel's pages. */
	public static function label(array $rPlan, string $rCurrency): string {
		return Payments::money((int) $rPlan['amount_cents']) . ' ' . $rCurrency . ' / ' . $rPlan['period'];
	}
}
