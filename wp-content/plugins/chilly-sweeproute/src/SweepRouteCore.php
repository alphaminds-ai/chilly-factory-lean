<?php
/**
 * Story 160 pure core: real SweepRoute cloud contract, no WordPress calls.
 *
 * Contract read from sohail-adnan/sweeproute-cloud + sweeproute-core
 * (2026-12-26): POST /v1/invoices {chainId, terms{recipient,
 * operatorCollector, orderId, minGrossAmount}, webhookUrl, webhookSecret}
 * with Bearer token + Idempotency-Key; response {id, chainId, orderId,
 * recipient, operatorCollector, token, expectedDecimals, expectedAmount,
 * minGrossAmount, salt, depositAddress, status, receivedAmount, feeTerms,
 * custody}. Webhook: header X-SweepRoute-Signature "t=<ts>,v1=<hex>",
 * HMAC-SHA256 over "<ts>.<raw body>", event "payment.confirmed", payload
 * {eventId, event, invoiceId, chainId, receivedAmount (string),
 * confirmations}. Testnet only: Base Sepolia 84532, USDC 6 decimals.
 *
 * @package ChillySweepRoute
 */

declare(strict_types=1);

namespace ChillySweepRoute;

/** Pure contract checks. Every failure is fail-closed. */
final class SweepRouteCore {

	public const CHAIN_ID        = 84532; // Base Sepolia testnet only.
	public const USDC_CONTRACT   = '0x036CbD53842c5426634e7929541eC2318f3dCF7e';
	public const USDC_DECIMALS  = 6;
	public const EVENT_CONFIRMED = 'payment.confirmed';
	public const SIG_TOLERANCE   = 300; // Seconds, matches sweeproute-core.
	public const DEFAULT_HOST    = 'sweeproute-cloud-worker.sohail-adnan-c17.workers.dev';
	public const GATEWAY_ID      = 'chilly_sweeproute';
	/** Statuses a signed confirmation may still complete. */
	public const PAYABLE_STATUSES = array( 'pending', 'on-hold', 'failed' );

	/** Decimal string to integer smallest units (string, no float). */
	public static function to_smallest_units( string $amount, int $decimals = self::USDC_DECIMALS ): ?string {
		if ( $decimals < 0 || $decimals > 18 || 1 !== preg_match( '/^\d+(?:\.\d+)?$/', trim( $amount ) ) ) {
			return null;
		}
		$parts    = explode( '.', trim( $amount ), 2 );
		$fraction = $parts[1] ?? '';
		if ( strlen( $fraction ) > $decimals ) {
			if ( '' !== trim( substr( $fraction, $decimals ), '0' ) ) {
				return null; // Would silently round money. Refuse.
			}
			$fraction = substr( $fraction, 0, $decimals );
		}
		$combined = ltrim( $parts[0] . str_pad( $fraction, $decimals, '0' ), '0' );
		return '' === $combined ? '0' : $combined;
	}

	/** 0x + 40 hex, not the zero address. */
	public static function is_address( string $value ): bool {
		return 1 === preg_match( '/^0x[0-9a-fA-F]{40}$/', $value )
			&& '0x0000000000000000000000000000000000000000' !== strtolower( $value );
	}

	/**
	 * Endpoint safety (SSRF guard): HTTPS only, no userinfo, port 443 or
	 * absent, no IP literal, host exactly on the allowlist.
	 *
	 * @param array<int,string> $allowed_hosts Exact hostnames.
	 */
	public static function validate_endpoint( string $url, array $allowed_hosts ): bool {
		$parts = parse_url( trim( $url ) );
		if ( false === $parts || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) ) {
			return false;
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] ) ) {
			return false;
		}
		if ( isset( $parts['port'] ) && 443 !== $parts['port'] ) {
			return false;
		}
		$host = strtolower( rtrim( (string) ( $parts['host'] ?? '' ), '.' ) );
		if ( '' === $host || false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return false;
		}
		$allowed = array_map(
			static fn ( string $h ): string => strtolower( rtrim( trim( $h ), '.' ) ),
			$allowed_hosts
		);
		return in_array( $host, $allowed, true );
	}

	/**
	 * Build the real POST /v1/invoices body. Amount is a string of
	 * smallest units; webhook secret travels only in this TLS body.
	 *
	 * @return array<string,mixed>|null Null on any invalid input.
	 */
	public static function invoice_payload(
		int $order_id,
		string $amount_units,
		string $recipient,
		string $operator_collector,
		string $webhook_url,
		string $webhook_secret
	): ?array {
		if ( $order_id <= 0 || 1 !== preg_match( '/^[1-9]\d*$/', $amount_units ) ) {
			return null;
		}
		if ( ! self::is_address( $recipient ) || ! self::is_address( $operator_collector ) ) {
			return null;
		}
		$secret_len = strlen( $webhook_secret );
		if ( $secret_len < 16 || $secret_len > 256 ) {
			return null; // Cloud validate_webhook_input bound.
		}
		if ( ! self::validate_endpoint( $webhook_url, array( (string) parse_url( $webhook_url, PHP_URL_HOST ) ) ) ) {
			return null; // Webhook URL itself must be public HTTPS (cloud SSRF policy).
		}
		return array(
			'chainId'       => self::CHAIN_ID,
			'terms'         => array(
				'recipient'         => $recipient,
				'operatorCollector' => $operator_collector,
				'orderId'           => 'test2-order-' . $order_id,
				'minGrossAmount'    => $amount_units,
			),
			'webhookUrl'    => $webhook_url,
			'webhookSecret' => $webhook_secret,
		);
	}

	/**
	 * Verify an invoice response against what we asked for before storing
	 * anything. Returns the deposit address, or null (fail closed).
	 *
	 * @param array<string,mixed> $body Decoded response.
	 */
	public static function validate_invoice_response(
		array $body,
		int $order_id,
		string $amount_units,
		string $recipient,
		string $operator_collector
	): ?string {
		$deposit = (string) ( $body['depositAddress'] ?? '' );
		$id      = (string) ( $body['id'] ?? '' );
		if ( self::CHAIN_ID !== ( $body['chainId'] ?? null )
			|| 'test2-order-' . $order_id !== ( $body['orderId'] ?? null )
			|| 0 !== strcasecmp( (string) ( $body['recipient'] ?? '' ), $recipient )
			|| 0 !== strcasecmp( (string) ( $body['operatorCollector'] ?? '' ), $operator_collector )
			|| 0 !== strcasecmp( (string) ( $body['token'] ?? '' ), self::USDC_CONTRACT )
			|| self::USDC_DECIMALS !== ( $body['expectedDecimals'] ?? null )
			|| $amount_units !== (string) ( $body['expectedAmount'] ?? '' )
			|| $amount_units !== (string) ( $body['minGrossAmount'] ?? '' )
			|| 1 !== preg_match( '/^0x[0-9a-fA-F]{64}$/', $id )
			|| $id !== (string) ( $body['salt'] ?? '' )
			|| ! self::is_address( $deposit )
			|| ! in_array( (string) ( $body['status'] ?? '' ), array( 'pending', 'confirming', 'confirmed' ), true )
		) {
			return null;
		}
		return $deposit;
	}

	/**
	 * Verify "t=<ts>,v1=<hex>" HMAC-SHA256 over "<ts>.<raw body>".
	 * Canonical timestamp, no duplicate/unknown fields, 300s window.
	 */
	public static function verify_signature( string $header, string $raw_body, string $secret, int $now ): bool {
		if ( strlen( $secret ) < 16 || strlen( $secret ) > 256 ) {
			return false; // Same bound invoice_payload enforces on creation.
		}
		$ts  = null;
		$sig = null;
		foreach ( explode( ',', $header ) as $part ) {
			$kv = explode( '=', trim( $part ), 2 );
			if ( 2 !== count( $kv ) ) {
				return false;
			}
			if ( 't' === $kv[0] && null === $ts ) {
				if ( 1 !== preg_match( '/^(0|[1-9]\d*)$/', $kv[1] ) ) {
					return false;
				}
				$ts = (int) $kv[1];
			} elseif ( 'v1' === $kv[0] && null === $sig ) {
				$sig = $kv[1];
			} else {
				return false; // Duplicate or unknown field: never last-wins.
			}
		}
		if ( null === $ts || null === $sig || 1 !== preg_match( '/^[0-9a-f]{64}$/', $sig ) ) {
			return false;
		}
		if ( abs( $now - $ts ) > self::SIG_TOLERANCE ) {
			return false;
		}
		$expected = hash_hmac( 'sha256', $ts . '.' . $raw_body, $secret );
		return hash_equals( $expected, $sig );
	}

	/**
	 * Classify a decoded webhook against the order binding.
	 * Returns 'ok' or a rejection reason. Exact amount only: under and
	 * over payment both fail closed for manual review.
	 *
	 * @param array<string,mixed> $data Decoded payload.
	 */
	public static function classify_webhook( array $data, string $invoice_id, string $expected_units ): string {
		if ( self::EVENT_CONFIRMED !== ( $data['event'] ?? null ) ) {
			return 'unsupported_event';
		}
		if ( self::CHAIN_ID !== ( $data['chainId'] ?? null ) ) {
			return 'wrong_chain';
		}
		if ( ! is_string( $data['invoiceId'] ?? null ) || ! hash_equals( $invoice_id, $data['invoiceId'] ) ) {
			return 'unknown_invoice';
		}
		if ( self::EVENT_CONFIRMED . ':' . $invoice_id !== ( $data['eventId'] ?? null ) ) {
			return 'bad_event_id';
		}
		$received = $data['receivedAmount'] ?? null;
		if ( ! is_string( $received ) || 1 !== preg_match( '/^\d+$/', $received ) ) {
			return 'bad_amount';
		}
		if ( $received !== $expected_units ) {
			return strlen( ltrim( $received, '0' ) ) < strlen( $expected_units )
				|| ( strlen( ltrim( $received, '0' ) ) === strlen( $expected_units ) && strcmp( $received, $expected_units ) < 0 )
				? 'underpaid' : 'overpaid';
		}
		if ( ! is_int( $data['confirmations'] ?? null ) || $data['confirmations'] < 1 ) {
			return 'bad_confirmations';
		}
		return 'ok';
	}

	/**
	 * Bind a verified webhook to the order's CURRENT state before any
	 * claim/completion: our method, USD, payable status, unpaid, chain
	 * meta 84532, and current total still equals the invoiced amount.
	 * Returns 'ok' or a rejection reason; every mismatch fails closed.
	 */
	public static function webhook_order_verdict(
		string $payment_method,
		string $currency,
		string $status,
		bool $is_paid,
		string $chain_meta,
		?string $current_units,
		string $expected_units
	): string {
		if ( self::GATEWAY_ID !== $payment_method ) {
			return 'wrong_payment_method';
		}
		if ( 'USD' !== $currency ) {
			return 'wrong_currency';
		}
		if ( $is_paid || ! in_array( $status, self::PAYABLE_STATUSES, true ) ) {
			return 'order_not_payable';
		}
		if ( (string) self::CHAIN_ID !== $chain_meta ) {
			return 'wrong_chain_meta';
		}
		if ( null === $current_units
			|| 1 !== preg_match( '/^[1-9]\d*$/', $expected_units )
			|| ! hash_equals( $expected_units, $current_units )
		) {
			return 'order_total_mismatch';
		}
		return 'ok';
	}

	/**
	 * process_payment may only run on an order that still needs payment,
	 * or an unpaid on-hold order already bound to one of our invoices
	 * (idempotent retry). Anything else is refused before any remote
	 * call or meta write, so a paid/foreign order is never forced
	 * back to on-hold. Returns 'ok' or a rejection reason.
	 */
	public static function process_payment_verdict(
		bool $needs_payment,
		bool $is_paid,
		string $status,
		string $payment_method,
		string $existing_invoice_id
	): string {
		if ( $is_paid ) {
			return 'already_paid';
		}
		if ( $needs_payment ) {
			return 'ok';
		}
		if ( 'on-hold' === $status
			&& self::GATEWAY_ID === $payment_method
			&& 1 === preg_match( '/^0x[0-9a-fA-F]{64}$/', $existing_invoice_id )
		) {
			return 'ok';
		}
		return 'order_not_payable';
	}
}
