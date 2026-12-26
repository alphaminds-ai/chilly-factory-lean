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
	/** Only host this testnet gateway may ever run on. */
	public const TEST2_HOST      = 'test2.blackbyte.net';
	public const WEBHOOK_PATH    = '/wp-json/chilly-sweeproute/v1/webhook';
	/** Statuses a signed confirmation may still complete. */
	public const PAYABLE_STATUSES = array( 'pending', 'on-hold', 'failed' );
	/** A webhook claim older than this may be taken over (holder died). */
	public const CLAIM_TTL_SECONDS = 300;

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
	 * True only for the exact test2 host string: no case folding, no
	 * trailing-dot or whitespace tolerance, never request-host input.
	 * Anything else fails closed.
	 */
	public static function is_test2_host( string $host ): bool {
		return 'test2.blackbyte.net' === $host;
	}

	/**
	 * Endpoint safety (SSRF guard): HTTPS only, no userinfo, port 443 or
	 * absent, no IP literal, host exactly on the allowlist, path pinned
	 * to /v1/invoices with no query, so the bearer token and webhook
	 * secret can only ever go to the real invoice route.
	 *
	 * @param array<int,string> $allowed_hosts Exact hostnames.
	 */
	public static function validate_endpoint( string $url, array $allowed_hosts ): bool {
		$parts = parse_url( trim( $url ) );
		if ( false === $parts || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) ) {
			return false;
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] )
			|| isset( $parts['query'] ) || '/v1/invoices' !== ( $parts['path'] ?? '' ) ) {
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
	 * Webhook destination pin: HTTPS, exact test2 host, exact webhook
	 * path, no userinfo/query/fragment, port 443 or absent. No
	 * tautological self-allowlist: localhost/internal hosts refuse.
	 */
	public static function validate_webhook_url( string $url ): bool {
		$parts = parse_url( trim( $url ) );
		if ( false === $parts || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) ) {
			return false;
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] )
			|| isset( $parts['query'] ) || self::WEBHOOK_PATH !== ( $parts['path'] ?? '' ) ) {
			return false;
		}
		if ( isset( $parts['port'] ) && 443 !== $parts['port'] ) {
			return false;
		}
		return self::is_test2_host( (string) ( $parts['host'] ?? '' ) );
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
		if ( ! self::validate_webhook_url( $webhook_url ) ) {
			return null; // Only the exact test2 webhook route may receive it.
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
			|| 'none' !== ( $body['custody'] ?? null )
			|| ! is_string( $body['receivedAmount'] ?? null )
			|| 1 !== preg_match( '/^\d+$/', (string) $body['receivedAmount'] )
			|| null === self::fee_terms( $body )
		) {
			return null;
		}
		return $deposit;
	}

	/**
	 * Fee terms from an invoice response, bounded by the SweepRoute
	 * caps (flat <= 1.00 USD micros, platform <= 100 bps, operator
	 * <= 1500 bps). Stored as split evidence; the split itself is
	 * executed and proven SweepRoute-side at sweep time.
	 *
	 * @param array<string,mixed> $body Decoded response.
	 * @return array<string,int|string>|null
	 */
	public static function fee_terms( array $body ): ?array {
		$fee = $body['feeTerms'] ?? null;
		if ( ! is_array( $fee )
			|| ! is_int( $fee['flatFeeUsdMicros'] ?? null )
			|| ! is_int( $fee['platformFeeBps'] ?? null )
			|| ! is_int( $fee['operatorFeeBps'] ?? null )
			|| ! is_int( $fee['policyEpoch'] ?? null )
			|| ! in_array( $fee['policySource'] ?? null, array( 'stored', 'default' ), true )
			|| $fee['flatFeeUsdMicros'] < 0 || $fee['flatFeeUsdMicros'] > 1000000
			|| $fee['platformFeeBps'] < 0 || $fee['platformFeeBps'] > 100
			|| $fee['operatorFeeBps'] < 0 || $fee['operatorFeeBps'] > 1500
			|| $fee['policyEpoch'] < 0
		) {
			return null;
		}
		return array(
			'flatFeeUsdMicros' => $fee['flatFeeUsdMicros'],
			'platformFeeBps'   => $fee['platformFeeBps'],
			'operatorFeeBps'   => $fee['operatorFeeBps'],
			'policyEpoch'      => $fee['policyEpoch'],
			'policySource'     => $fee['policySource'],
		);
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
		bool $has_date_paid,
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
		if ( $is_paid || $has_date_paid || ! in_array( $status, self::PAYABLE_STATUSES, true ) ) {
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
		bool $has_date_paid,
		string $status,
		string $payment_method,
		string $existing_invoice_id
	): string {
		if ( $is_paid || $has_date_paid ) {
			return 'already_paid';
		}
		if ( self::GATEWAY_ID !== $payment_method ) {
			return 'wrong_payment_method';
		}
		if ( $needs_payment ) {
			return 'ok';
		}
		if ( 'on-hold' === $status
			&& 1 === preg_match( '/^0x[0-9a-fA-F]{64}$/', $existing_invoice_id )
		) {
			return 'ok';
		}
		return 'order_not_payable';
	}

	/**
	 * A retry must stay bound to the invoice already stored on the
	 * order: any existing expected amount, deposit address, recipient
	 * or invoice id that differs from the new values fails closed
	 * instead of silently rebinding the order to another invoice.
	 * Empty existing values (first attempt) bind freely.
	 */
	public static function retry_binding_verdict(
		string $existing_invoice_id,
		string $existing_expected_units,
		string $existing_deposit,
		string $existing_recipient,
		string $new_invoice_id,
		string $new_expected_units,
		string $new_deposit,
		string $new_recipient
	): string {
		if ( '' !== $existing_invoice_id && ! hash_equals( $existing_invoice_id, $new_invoice_id ) ) {
			return 'invoice_binding_mismatch';
		}
		if ( '' !== $existing_expected_units && ! hash_equals( $existing_expected_units, $new_expected_units ) ) {
			return 'invoice_binding_mismatch';
		}
		if ( '' !== $existing_deposit && 0 !== strcasecmp( $existing_deposit, $new_deposit ) ) {
			return 'invoice_binding_mismatch';
		}
		if ( '' !== $existing_recipient && 0 !== strcasecmp( $existing_recipient, $new_recipient ) ) {
			return 'invoice_binding_mismatch';
		}
		return 'ok';
	}

	/**
	 * Webhook claim value: order id, claim timestamp and a unique
	 * per-attempt random part, so only the holder can release it and
	 * a later delivery can tell a live claim from a dead holder.
	 */
	public static function claim_value( int $order_id, int $now, string $attempt ): string {
		return $order_id . '|' . $now . '|' . $attempt;
	}

	/**
	 * True when a stored claim may be taken over: malformed or legacy
	 * (pre-timestamp) values, and claims at least CLAIM_TTL_SECONDS
	 * old. A fresh claim means the holder may still be completing.
	 */
	public static function claim_is_stale( string $value, int $now ): bool {
		$parts = explode( '|', $value );
		if ( 3 !== count( $parts )
			|| 1 !== preg_match( '/^[1-9]\d*$/', $parts[0] )
			|| 1 !== preg_match( '/^(0|[1-9]\d*)$/', $parts[1] )
			|| 1 !== preg_match( '/^[0-9a-f]{32}$/', $parts[2] )
		) {
			return true;
		}
		$age = $now - (int) $parts[1];
		return $age >= self::CLAIM_TTL_SECONDS || $age <= -self::CLAIM_TTL_SECONDS;
	}

	/**
	 * Post-remote reload binding: the invoice meta found on the fresh
	 * order must be exactly what was there before the remote call, or
	 * (first attempt, nothing stored before) exactly the invoice the
	 * remote call just returned. Meta deleted or swapped during the
	 * remote call fails closed instead of silently rebinding.
	 */
	public static function reload_binding_verdict(
		string $pre_invoice_id,
		string $pre_expected_units,
		string $pre_deposit,
		string $pre_recipient,
		string $fresh_invoice_id,
		string $fresh_expected_units,
		string $fresh_deposit,
		string $fresh_recipient,
		string $new_invoice_id,
		string $new_expected_units,
		string $new_deposit,
		string $new_recipient
	): string {
		if ( '' === $pre_invoice_id && '' === $pre_expected_units
			&& '' === $pre_deposit && '' === $pre_recipient
		) {
			// First attempt: fresh meta is either still empty or the
			// exact invoice a concurrent identical attempt stored.
			$fresh_empty = '' === $fresh_invoice_id && '' === $fresh_expected_units
				&& '' === $fresh_deposit && '' === $fresh_recipient;
			$fresh_is_new = hash_equals( $new_invoice_id, $fresh_invoice_id )
				&& hash_equals( $new_expected_units, $fresh_expected_units )
				&& 0 === strcasecmp( $new_deposit, $fresh_deposit )
				&& 0 === strcasecmp( $new_recipient, $fresh_recipient );
			return ( $fresh_empty || $fresh_is_new ) ? 'ok' : 'invoice_binding_mismatch';
		}
		// Retry: fresh meta must be byte-identical to pre-remote meta
		// (deposit/recipient case-insensitive, as addresses are), and
		// that stored invoice must still be the returned invoice.
		if ( ! hash_equals( $pre_invoice_id, $fresh_invoice_id )
			|| ! hash_equals( $pre_expected_units, $fresh_expected_units )
			|| 0 !== strcasecmp( $pre_deposit, $fresh_deposit )
			|| 0 !== strcasecmp( $pre_recipient, $fresh_recipient )
		) {
			return 'invoice_binding_mismatch';
		}
		return self::retry_binding_verdict(
			$fresh_invoice_id,
			$fresh_expected_units,
			$fresh_deposit,
			$fresh_recipient,
			$new_invoice_id,
			$new_expected_units,
			$new_deposit,
			$new_recipient
		);
	}

	/**
	 * Claim ownership: the raw option value currently in the database
	 * must be byte-identical to this attempt's claim value. A stale
	 * holder resuming after a takeover, a missing row, or a corrupted
	 * non-string (serialized) stored value is never the owner.
	 */
	public static function claim_is_owned( string $stored_raw, string $claim_value ): bool {
		return '' !== $claim_value && hash_equals( $claim_value, $stored_raw );
	}
}
