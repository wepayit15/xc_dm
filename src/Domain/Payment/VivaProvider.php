<?php

namespace XcVm\Domain\Payment;

/**
 * Viva Wallet as MAIN uses it (XC_DM v085). The payment node opens the
 * Smart Checkout with its own keys; MAIN only:
 *  - checks a payment the node reports: Retrieve transaction
 *    (`GET {api}/checkout/v2/transactions/{id}`, OAuth client credentials)
 *    must say `statusId` F, with this order's Viva order code, amount and
 *    currency;
 *  - refunds a payment: Cancel transaction
 *    (`DELETE {www}/api/transactions/{id}?amount=..&sourceCode=..`, Basic
 *    Auth with the merchant ID and API key, which only MAIN holds).
 *
 * HTTP goes through a transport the tests replace; the real one is cURL
 * with TLS verification on and short timeouts.
 *
 * @package XC_DM_Domain_Payment
 * @license AGPL-3.0 https://www.gnu.org/licenses/agpl-3.0.html
 */
final class VivaProvider implements PaymentProvider {
	public const HOSTS = [
		'live' => ['accounts' => 'https://accounts.vivapayments.com', 'api' => 'https://api.vivapayments.com', 'www' => 'https://www.vivapayments.com'],
		'demo' => ['accounts' => 'https://demo-accounts.vivapayments.com', 'api' => 'https://demo-api.vivapayments.com', 'www' => 'https://demo.vivapayments.com'],
	];

	/** ISO 4217 numeric codes Viva answers with, for the currencies MAIN offers. */
	public const NUMERIC = ['978' => 'EUR', '826' => 'GBP', '840' => 'USD', '756' => 'CHF', '985' => 'PLN', '946' => 'RON', '203' => 'CZK', '348' => 'HUF', '752' => 'SEK', '208' => 'DKK', '578' => 'NOK', '975' => 'BGN'];

	public const TIMEOUT = 15;

	/** @var (callable(string $rMethod, string $rUrl, array $rHeaders, ?string $rBody): array{0: int, 1: string})|null */
	private static $rTransport = null;

	private ?string $rToken = null;

	/** Tests: another transport; null restores cURL. */
	public static function useTransport(?callable $rTransport): void {
		self::$rTransport = $rTransport;
	}

	public function name(): string {
		return 'viva';
	}

	private function env(): string {
		return PaymentConfig::get('viva_env') === 'live' ? 'live' : 'demo';
	}

	private function host(string $rWhich): string {
		return self::HOSTS[$this->env()][$rWhich];
	}

	/** Ready to check payments: the Smart Checkout client is set. */
	public function ready(): bool {
		return PaymentConfig::get('viva_client_id') !== '' && PaymentConfig::get('viva_client_secret') !== '';
	}

	/** Ready to refund: the merchant ID and API key are set too. */
	public function canRefund(): bool {
		return PaymentConfig::get('viva_merchant_id') !== '' && PaymentConfig::get('viva_api_key') !== '';
	}

	/** @return array{0: int, 1: string} status, body */
	private static function http(string $rMethod, string $rUrl, array $rHeaders, ?string $rBody = null): array {
		if (self::$rTransport !== null) {
			return (self::$rTransport)($rMethod, $rUrl, $rHeaders, $rBody);
		}
		$rCurl = curl_init($rUrl);
		curl_setopt_array($rCurl, [
			CURLOPT_CUSTOMREQUEST => $rMethod,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_HTTPHEADER => $rHeaders,
			CURLOPT_CONNECTTIMEOUT => 5,
			CURLOPT_TIMEOUT => self::TIMEOUT,
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
		]);
		if ($rBody !== null) {
			curl_setopt($rCurl, CURLOPT_POSTFIELDS, $rBody);
		}
		$rOut = curl_exec($rCurl);
		$rStatus = (int) curl_getinfo($rCurl, CURLINFO_HTTP_CODE);
		$rError = curl_error($rCurl);
		curl_close($rCurl);
		return $rOut === false ? [0, $rError] : [$rStatus, (string) $rOut];
	}

	/** An OAuth access token for the Smart Checkout client, or null with the reason in $rWhy. */
	public function token(?string &$rWhy = null): ?string {
		if ($this->rToken !== null) {
			return $this->rToken;
		}
		if (!$this->ready()) {
			$rWhy = 'the Smart Checkout client ID and secret are not set';
			return null;
		}
		[$rStatus, $rBody] = self::http('POST', $this->host('accounts') . '/connect/token', [
			'Authorization: Basic ' . base64_encode(PaymentConfig::get('viva_client_id') . ':' . PaymentConfig::get('viva_client_secret')),
			'Content-Type: application/x-www-form-urlencoded',
		], 'grant_type=client_credentials');
		$rDoc = json_decode($rBody, true);
		if ($rStatus !== 200 || !is_array($rDoc) || empty($rDoc['access_token'])) {
			$rWhy = 'Viva refused the client (HTTP ' . $rStatus . ')';
			return null;
		}
		return $this->rToken = (string) $rDoc['access_token'];
	}

	public function checkout(array $rOrder, string $rDescription): array {
		// The payment node opens the checkout with its own keys (v085).
		return ['ok' => false, 'error' => 'OPENED_BY_NODE'];
	}

	public function verify(array $rOrder, string $rTransaction): array {
		if (!preg_match('/^[0-9a-fA-F-]{36}$/', $rTransaction)) {
			return ['paid' => false, 'error' => 'not a Viva transaction id'];
		}
		$rToken = $this->token($rWhy);
		if ($rToken === null) {
			return ['paid' => false, 'error' => $rWhy];
		}
		[$rStatus, $rBody] = self::http('GET', $this->host('api') . '/checkout/v2/transactions/' . rawurlencode($rTransaction), ['Authorization: Bearer ' . $rToken, 'Accept: application/json']);
		$rDoc = json_decode($rBody, true);
		if ($rStatus !== 200 || !is_array($rDoc)) {
			return ['paid' => false, 'error' => 'Viva did not find the transaction (HTTP ' . $rStatus . ')'];
		}
		$rNumeric = (string) ($rDoc['currencyCode'] ?? '');
		return [
			'paid' => ($rDoc['statusId'] ?? null) === 'F',
			'provider_ref' => (string) ($rDoc['orderCode'] ?? ''),
			'amount_cents' => isset($rDoc['amount']) && is_numeric($rDoc['amount']) ? (int) round(((float) $rDoc['amount']) * 100) : -1,
			'currency' => self::NUMERIC[$rNumeric] ?? $rNumeric,
			'merchant_trns' => (string) ($rDoc['merchantTrns'] ?? ''),
		];
	}

	/**
	 * Refund a paid order in full. Null when Viva accepted it, else why not.
	 *
	 * @param array<string, mixed> $rOrder
	 */
	public function refund(array $rOrder): ?string {
		if (!$this->canRefund()) {
			return 'the merchant ID and API key are not set';
		}
		$rTx = (string) ($rOrder['provider_tx'] ?? '');
		if (!preg_match('/^[0-9a-fA-F-]{36}$/', $rTx)) {
			return 'the order has no Viva transaction';
		}
		$rQuery = 'amount=' . (int) $rOrder['amount_cents'];
		if (PaymentConfig::get('viva_source_code') !== '') {
			$rQuery .= '&sourceCode=' . rawurlencode(PaymentConfig::get('viva_source_code'));
		}
		[$rStatus, $rBody] = self::http('DELETE', $this->host('www') . '/api/transactions/' . rawurlencode($rTx) . '/?' . $rQuery, [
			'Authorization: Basic ' . base64_encode(PaymentConfig::get('viva_merchant_id') . ':' . PaymentConfig::get('viva_api_key')),
			'Accept: application/json',
		]);
		$rDoc = json_decode($rBody, true);
		if ($rStatus === 200 && is_array($rDoc) && (int) ($rDoc['ErrorCode'] ?? 0) === 0 && ($rDoc['StatusId'] ?? 'F') === 'F') {
			return null;
		}
		$rText = is_array($rDoc) ? (string) ($rDoc['ErrorText'] ?? $rDoc['message'] ?? '') : '';
		return 'Viva refused the refund (HTTP ' . $rStatus . ($rText !== '' ? ': ' . mb_substr($rText, 0, 120) : '') . ')';
	}
}
