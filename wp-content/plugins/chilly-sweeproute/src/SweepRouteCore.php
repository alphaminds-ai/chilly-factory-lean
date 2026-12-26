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
	/**
	 * Statuses a signed confirmation may still complete. Failed,
	 * cancelled and refunded are terminal: a late webhook for them
	 * fails closed for manual review and never resurrects them.
	 */
	public const PAYABLE_STATUSES = array( 'pending', 'on-hold' );
	/**
	 * Bounded testnet payment window, 60 minutes from invoice
	 * creation. The cloud invoice has no expiry field, so creation
	 * time is stored on the order and a confirmation after the
	 * window fails closed for manual review.
	 */
	public const EXPIRY_SECONDS = 3600;
	/**
	 * Confirmations sanity floor. The cloud watcher sends
	 * payment.confirmed only at its per-invoice required depth;
	 * that threshold is not exposed in the webhook or invoice
	 * response, so no higher value can be checked here.
	 */
	public const MIN_CONFIRMATIONS = 1;
	/** A webhook claim older than this may be taken over (holder died). */
	public const CLAIM_TTL_SECONDS = 300;
	/** Webhook payload cap: the signed event is a few hundred bytes. */
	public const MAX_WEBHOOK_BODY_BYTES = 16384;
	/** Invoice response cap: fee terms included, still tiny. */
	public const MAX_INVOICE_RESPONSE_BYTES = 65536;

	/**
	 * Invoice response size verdict. The transport limit must be
	 * cap+1 (see Gateway): limiting at exactly the cap truncates
	 * an over-cap body to cap bytes, and a valid-JSON prefix plus
	 * padding would then decode and be accepted. With cap+1, any
	 * body over the cap arrives at cap+1 bytes and is refused
	 * here, never decoded truncated. A declared Content-Length
	 * over the cap is refused even when the delivered body is
	 * shorter (truncated or lying peer); a malformed or repeated
	 * header is refused too. No header (chunked) is fine: the
	 * cap+1 transport limit still bounds the delivered body.
	 * Content-Length is not compared for equality: a compressed
	 * body legitimately differs from its delivered length.
	 */
	public static function invoice_response_size_ok( int $body_bytes, mixed $content_length ): bool {
		if ( $body_bytes < 0 || $body_bytes > self::MAX_INVOICE_RESPONSE_BYTES ) {
			return false;
		}
		if ( null === $content_length || '' === $content_length ) {
			return true;
		}
		if ( is_int( $content_length ) ) {
			return $content_length >= 0 && $content_length <= self::MAX_INVOICE_RESPONSE_BYTES;
		}
		if ( ! is_string( $content_length ) || 1 !== preg_match( '/^\d+$/', trim( $content_length ) ) ) {
			return false;
		}
		$declared = ltrim( trim( $content_length ), '0' );
		$cap      = (string) self::MAX_INVOICE_RESPONSE_BYTES;
		return strlen( $declared ) < strlen( $cap )
			|| ( strlen( $declared ) === strlen( $cap ) && strcmp( $declared, $cap ) <= 0 );
	}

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
	 * Canonical invoice id: lowercase 0x + 64 hex, or '' when the
	 * value is not an invoice id at all. Invoice ids are hex, so
	 * case carries no meaning: every hash, reservation key, claim
	 * key, note key and comparison must use this form, or the same
	 * invoice in uppercase would reserve, claim and bind as a
	 * different invoice on a second order.
	 */
	public static function canonical_invoice_id( string $value ): string {
		return 1 === preg_match( '/^0x[0-9a-fA-F]{64}$/', $value )
			? strtolower( $value )
			: '';
	}

	/** True only when both values are the same invoice id, any case. */
	public static function invoice_id_equals( string $a, string $b ): bool {
		$canonical_a = self::canonical_invoice_id( $a );
		$canonical_b = self::canonical_invoice_id( $b );
		return '' !== $canonical_a && hash_equals( $canonical_a, $canonical_b );
	}

	/** Canonical deposit/recipient address: lowercase, '' if invalid. */
	public static function canonical_address( string $value ): string {
		return self::is_address( $value ) ? strtolower( $value ) : '';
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
			|| '' === self::canonical_invoice_id( $id )
			|| ! self::invoice_id_equals( $id, (string) ( $body['salt'] ?? '' ) )
			|| ! self::is_address( $deposit )
			|| ! in_array( (string) ( $body['status'] ?? '' ), array( 'pending', 'confirming', 'confirmed', 'swept' ), true )
			|| 'none' !== ( $body['custody'] ?? null )
			|| ! is_string( $body['receivedAmount'] ?? null )
			|| 1 !== preg_match( '/^\d+$/', (string) $body['receivedAmount'] )
			|| ( in_array( (string) $body['status'], array( 'confirmed', 'swept' ), true )
				&& $amount_units !== (string) $body['receivedAmount'] )
			|| null === self::split_quote( $body, $amount_units )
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
	 * Expected split from invoice feeTerms, integer micro units.
	 * The invoice response carries fee terms only (flatFeeUsdMicros,
	 * platformFeeBps, operatorFeeBps, policyEpoch, policySource in
	 * sweeproute-cloud responses.rs), no split amounts, so amounts
	 * use sweeproute-core / SweepFactory ceiling arithmetic:
	 * platform = flat micros (6-decimal token: micros are units)
	 * + ceil(amount * platformBps / 10000); operator =
	 * ceil(amount * operatorBps / 10000); merchant = remainder.
	 * Zero-fee terms and fees seizing the whole amount refuse.
	 *
	 * @param array<string,mixed> $body Decoded invoice response.
	 * @return array{merchant:string,operator:string,platform:string}|null
	 */
	public static function split_quote( array $body, string $amount_units ): ?array {
		$terms = self::fee_terms( $body );
		if ( null === $terms || 1 !== preg_match( '/^[1-9]\d*$/', $amount_units ) ) {
			return null;
		}
		$flat     = (int) $terms['flatFeeUsdMicros'];
		$platform = (int) $terms['platformFeeBps'];
		$operator = (int) $terms['operatorFeeBps'];
		if ( $operator < 1 || ( 0 === $flat && 0 === $platform ) ) {
			return null; // Collector always set: zero-fee terms never sweep.
		}
		$platform_units = self::add_units( (string) $flat, self::ceil_bps_fee( $amount_units, $platform ) );
		$operator_units = self::ceil_bps_fee( $amount_units, $operator );
		$fees           = self::add_units( $platform_units, $operator_units );
		if ( self::compare_units( $fees, $amount_units ) >= 0 ) {
			return null;
		}
		$merchant = self::sub_units( $amount_units, $fees );
		if ( ! self::split_sum_matches( $merchant, $operator_units, $platform_units, $amount_units ) ) {
			return null;
		}
		return array(
			'merchant' => $merchant,
			'operator' => $operator_units,
			'platform' => $platform_units,
		);
	}

	/** True only when merchant + operator + platform equals expected. */
	public static function split_sum_matches( string $merchant, string $operator, string $platform, string $expected ): bool {
		foreach ( array( $merchant, $operator, $platform, $expected ) as $value ) {
			if ( 1 !== preg_match( '/^(0|[1-9]\d*)$/', $value ) ) {
				return false;
			}
		}
		return hash_equals( $expected, self::add_units( self::add_units( $merchant, $operator ), $platform ) );
	}

	/**
	 * Expiry verdict for a stored invoice creation timestamp.
	 * Missing/malformed time fails closed: an order bound before
	 * expiry tracking cannot auto-complete.
	 */
	public static function expiry_verdict( string $created_meta, int $now ): string {
		if ( '' === $created_meta ) {
			return 'invoice_time_missing';
		}
		if ( 1 !== preg_match( '/^[1-9]\d*$/', $created_meta ) ) {
			return 'invoice_time_invalid';
		}
		$created = (int) $created_meta;
		if ( $created > $now + self::SIG_TOLERANCE ) {
			return 'invoice_time_invalid';
		}
		return $now <= $created + self::EXPIRY_SECONDS ? 'ok' : 'invoice_expired';
	}

	/**
	 * Payment state of an authenticated invoice response, branched
	 * on receivedAmount against the exact expected units. In the
	 * cloud contract confirming means received > 0 (partial, exact
	 * awaiting confirmations, or overpaid): every confirming state
	 * must stop the customer paying again, never re-show the full
	 * amount. Inconsistent states (pending with funds received,
	 * confirming with none, confirmed/swept not exact, malformed
	 * amounts) fail closed as manual_review.
	 */
	public static function invoice_payment_verdict( string $status, string $received_units, string $expected_units ): string {
		if ( 1 !== preg_match( '/^\d+$/', $received_units )
			|| 1 !== preg_match( '/^[1-9]\d*$/', $expected_units )
		) {
			return 'manual_review';
		}
		$received = ltrim( $received_units, '0' );
		$received = '' === $received ? '0' : $received;
		$compare  = self::compare_units( $received, $expected_units );
		if ( 'pending' === $status ) {
			return '0' === $received ? 'awaiting' : 'manual_review';
		}
		if ( 'confirming' === $status ) {
			if ( '0' === $received ) {
				return 'manual_review';
			}
			if ( $compare < 0 ) {
				return 'confirming_partial';
			}
			return 0 === $compare ? 'confirming_exact' : 'confirming_over';
		}
		if ( 'confirmed' === $status || 'swept' === $status ) {
			return 0 === $compare ? 'paid_exact' : 'manual_review';
		}
		return 'manual_review';
	}

	/**
	 * Whether the stored invoice creation time may be set from this
	 * attempt. The attempt time is recorded before the remote
	 * invoice call, so the expiry window starts no later than
	 * invoice creation. A stored time is never extended. But an
	 * invoice that already holds funds (received > 0) with no
	 * stored creation time was created in an earlier attempt that
	 * never bound, at an unknown time: setting a fresh window now
	 * would let it auto-complete arbitrarily late, so it goes to
	 * manual review and no creation time is stored, on this or
	 * any later retry.
	 */
	public static function creation_time_verdict( string $stored_created, string $received_units ): string {
		if ( '' !== $stored_created ) {
			return 'keep_stored';
		}
		if ( 1 !== preg_match( '/^\d+$/', $received_units )
			|| '' !== trim( $received_units, '0' )
		) {
			return 'manual_no_creation_time';
		}
		return 'set_attempt_time';
	}

	private static function ceil_bps_fee( string $amount_units, int $bps ): string {
		if ( 0 === $bps || '0' === $amount_units ) {
			return '0';
		}
		list( $quotient, $remainder ) = self::divmod_small( self::mul_small( $amount_units, $bps ), 10000 );
		return 0 === $remainder ? $quotient : self::add_units( $quotient, '1' );
	}

	private static function compare_units( string $a, string $b ): int {
		$a = ltrim( $a, '0' );
		$b = ltrim( $b, '0' );
		if ( strlen( $a ) !== strlen( $b ) ) {
			return strlen( $a ) < strlen( $b ) ? -1 : 1;
		}
		return strcmp( $a, $b ) <=> 0;
	}

	private static function add_units( string $a, string $b ): string {
		$i     = strlen( $a ) - 1;
		$j     = strlen( $b ) - 1;
		$carry = 0;
		$out   = '';
		while ( $i >= 0 || $j >= 0 || $carry > 0 ) {
			$sum   = $carry + ( $i >= 0 ? (int) $a[ $i-- ] : 0 ) + ( $j >= 0 ? (int) $b[ $j-- ] : 0 );
			$out   = ( $sum % 10 ) . $out;
			$carry = intdiv( $sum, 10 );
		}
		$out = ltrim( $out, '0' );
		return '' === $out ? '0' : $out;
	}

	/** Subtract b from a; caller guarantees a >= b. */
	private static function sub_units( string $a, string $b ): string {
		$i      = strlen( $a ) - 1;
		$j      = strlen( $b ) - 1;
		$borrow = 0;
		$out    = '';
		while ( $i >= 0 ) {
			$digit = (int) $a[ $i-- ] - $borrow - ( $j >= 0 ? (int) $b[ $j-- ] : 0 );
			if ( $digit < 0 ) {
				$digit += 10;
				$borrow = 1;
			} else {
				$borrow = 0;
			}
			$out = $digit . $out;
		}
		$out = ltrim( $out, '0' );
		return '' === $out ? '0' : $out;
	}

	private static function mul_small( string $a, int $factor ): string {
		$carry = 0;
		$out   = '';
		for ( $i = strlen( $a ) - 1; $i >= 0; $i-- ) {
			$product = (int) $a[ $i ] * $factor + $carry;
			$out     = ( $product % 10 ) . $out;
			$carry   = intdiv( $product, 10 );
		}
		while ( $carry > 0 ) {
			$out   = ( $carry % 10 ) . $out;
			$carry = intdiv( $carry, 10 );
		}
		$out = ltrim( $out, '0' );
		return '' === $out ? '0' : $out;
	}

	/** @return array{0:string,1:int} Quotient and remainder. */
	private static function divmod_small( string $a, int $divisor ): array {
		$remainder = 0;
		$out       = '';
		for ( $i = 0, $len = strlen( $a ); $i < $len; $i++ ) {
			$current   = $remainder * 10 + (int) $a[ $i ];
			$out      .= (string) intdiv( $current, $divisor );
			$remainder = $current % $divisor;
		}
		$out = ltrim( $out, '0' );
		return array( '' === $out ? '0' : $out, $remainder );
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
		if ( ! is_string( $data['invoiceId'] ?? null )
			|| ! self::invoice_id_equals( $invoice_id, $data['invoiceId'] )
		) {
			return 'unknown_invoice';
		}
		// Event id suffix is the invoice id in any hex case; the
		// claim key is always hashed from the canonical form.
		$event_id = $data['eventId'] ?? null;
		if ( ! is_string( $event_id )
			|| ! str_starts_with( $event_id, self::EVENT_CONFIRMED . ':' )
			|| ! self::invoice_id_equals(
				$invoice_id,
				substr( $event_id, strlen( self::EVENT_CONFIRMED ) + 1 )
			)
		) {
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
		if ( ! is_int( $data['confirmations'] ?? null ) || $data['confirmations'] < self::MIN_CONFIRMATIONS ) {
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
		string $transaction_id,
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
		if ( '' !== $transaction_id ) {
			return 'transaction_id_present';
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
		if ( '' !== $existing_invoice_id && ! self::invoice_id_equals( $existing_invoice_id, $new_invoice_id ) ) {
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
			$fresh_is_new = self::invoice_id_equals( $new_invoice_id, $fresh_invoice_id )
				&& hash_equals( $new_expected_units, $fresh_expected_units )
				&& 0 === strcasecmp( $new_deposit, $fresh_deposit )
				&& 0 === strcasecmp( $new_recipient, $fresh_recipient );
			return ( $fresh_empty || $fresh_is_new ) ? 'ok' : 'invoice_binding_mismatch';
		}
		// Retry: fresh meta must be byte-identical to pre-remote meta
		// (deposit/recipient case-insensitive, as addresses are), and
		// that stored invoice must still be the returned invoice.
		if ( ! self::invoice_id_equals( $pre_invoice_id, $fresh_invoice_id )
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
