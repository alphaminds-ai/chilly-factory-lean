<?php
/**
 * Story 161 pure core: operator-only SweepRoute contract, no WordPress calls.
 *
 * Sohail 2026-12-27: test2 talks only to the self-hosted operator
 * node container, never to the Cloudflare Worker/backend directly.
 * Contract read from sohail-adnan/sweeproute-node: POST
 * /api/v1/invoices {chainId, orderId, baseAmount, expiresMinutes}
 * with X-API-Key (operator-issued merchant key); response
 * {payment {id, chainId, tokenAddress, tokenDecimals,
 * depositAddress, orderId, baseAmount, expectedAmount,
 * receivedAmount, platformFee, operatorFee, netAmount,
 * feePayerMode, status, confirmations}, checkoutUrl}. Webhook:
 * header X-SweepRoute-Signature "t=<ts>,v1=<hex>", HMAC-SHA256
 * over "<ts>.<raw body>", event "payment.complete", payload
 * {eventId, event, paymentId, chainId, tokenAddress,
 * tokenDecimals, receivedAmount (string), confirmations}. Testnet only: Base Sepolia 84532, USDC 6 decimals.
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
	public const EVENT_COMPLETE  = 'payment.complete';
	/**
	 * Node events that only inform, never complete an order. The
	 * operator node sends these to the same webhook route; sweep
	 * payloads carry batchId, not paymentId. A signed one is acked
	 * 200 ignored so the node stops retrying. Anything not listed
	 * here and not payment.complete stays refused 400.
	 */
	public const ACK_EVENTS = array(
		'sweep.submitted',
		'sweep.confirmed',
		'sweep.failed',
		'payment.expired',
	);
	public const SIG_TOLERANCE   = 300; // Seconds, matches sweeproute-core.
	public const DEFAULT_HOST    = 'operator-testnet.blackbyte.net';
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
	 * creation. The operator invoice expiry is set by expiresMinutes; creation, so creation
	 * time is stored on the order and a confirmation after the
	 * window fails closed for manual review.
	 */
	public const EXPIRY_SECONDS = 3600;
	/**
	 * Confirmations sanity floor. The operator watcher sends
	 * payment.complete only at its per-invoice required depth;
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
	 * Story 162 modular flags, resolved purely. A module is on
	 * only when its flag value is exactly boolean true; absent,
	 * false, a string, a number or any other value means off, so
	 * the shipped default with no flags set is every module off.
	 * Dependencies are enforced here and cannot be overridden by
	 * flags: gateway requires operator_client, blocks requires
	 * gateway and operator_client. Webhook may run alone so an
	 * already-bound paid order can still complete while new
	 * checkout is disabled (drain mode). Unknown flag keys are
	 * ignored and never turn anything on.
	 *
	 * @param array<string,mixed> $flags Raw flag values by module.
	 * @return array<string,bool> Resolved on/off per known module.
	 */
	public static function modules_from( array $flags ): array {
		$operator_client = true === ( $flags['operator_client'] ?? null );
		$gateway         = $operator_client && true === ( $flags['gateway'] ?? null );
		$webhook         = true === ( $flags['webhook'] ?? null );
		$blocks          = $gateway && true === ( $flags['blocks'] ?? null );
		return array(
			'operator_client' => $operator_client,
			'gateway'         => $gateway,
			'webhook'         => $webhook,
			'blocks'          => $blocks,
		);
	}

	/**
	 * True only when the named known module resolves on. An
	 * unknown module name is always off.
	 *
	 * @param array<string,mixed> $flags Raw flag values by module.
	 */
	public static function module_enabled( array $flags, string $module ): bool {
		$modules = self::modules_from( $flags );
		return true === ( $modules[ $module ] ?? null );
	}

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
	 * Canonical invoice id: lowercase operator payment uuid, or ''
	 * when the value is not a uuid. Case carries no meaning: every
	 * hash, reservation key, claim key, note key and comparison
	 * must use this form.
	 */
	public static function canonical_invoice_id( string $value ): string {
		return 1 === preg_match( '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $value )
			? strtolower( $value )
			: '';
	}

	/** True only when both values are the same invoice id, any case. */
	public static function invoice_id_equals( string $a, string $b ): bool {
		$canonical_a = self::canonical_invoice_id( $a );
		$canonical_b = self::canonical_invoice_id( $b );
		return '' !== $canonical_a && hash_equals( $canonical_a, $canonical_b );
	}

	/**
	 * SR-PAY-08: API token and webhook secret are separate secrets.
	 * Both must be present and long enough, and the same value in
	 * both constants fails closed, so key separation cannot be
	 * silently lost by configuration. Webhook bound matches
	 * verify_signature (16 to 256 chars).
	 */
	public static function is_valid_secret_pair( string $api_token, string $webhook_secret ): bool {
		if ( strlen( $api_token ) < 16
			|| strlen( $webhook_secret ) < 16
			|| strlen( $webhook_secret ) > 256
		) {
			return false;
		}
		return ! hash_equals( $api_token, $webhook_secret );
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
			|| isset( $parts['query'] ) || '/api/v1/invoices' !== ( $parts['path'] ?? '' ) ) {
			return false;
		}
		if ( isset( $parts['port'] ) && 443 !== $parts['port'] ) {
			return false;
		}
		$host = strtolower( rtrim( (string) ( $parts['host'] ?? '' ), '.' ) );
		if ( '' === $host || false !== filter_var( $host, FILTER_VALIDATE_IP )
			|| self::is_cloud_host( $host ) ) {
			return false; // Never cloud-direct, even if allowlisted.
		}
		$allowed = array_map(
			static fn ( string $h ): string => strtolower( rtrim( trim( $h ), '.' ) ),
			$allowed_hosts
		);
		return in_array( $host, $allowed, true );
	}

	/**
	 * Cloud/backend hosts are never merchant-facing: the Cloudflare
	 * Worker and its custom domain are refused even when an admin
	 * allowlists them by mistake. Test2 talks to the operator only.
	 */
	public static function is_cloud_host( string $candidate ): bool {
		$candidate = strtolower( rtrim( trim( $candidate ), '.' ) );
		return str_ends_with( $candidate, '.workers.dev' )
			|| 'workers.dev' === $candidate
			|| 'sweeproute-testnet.blackbyte.net' === $candidate;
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
	 * Build the operator POST /api/v1/invoices body. Recipient,
	 * operator collector, fee mode and webhook URL/secret live on
	 * the operator project and are never sent by the merchant app.
	 *
	 * @return array<string,mixed>|null Null on any invalid input.
	 */
	public static function invoice_payload(
		int $order_id,
		string $amount_units
	): ?array {
		if ( $order_id <= 0 || 1 !== preg_match( '/^[1-9]\d*$/', $amount_units ) ) {
			return null;
		}
		return array(
			'chainId'        => self::CHAIN_ID,
			'orderId'        => 'test2-order-' . $order_id,
			'baseAmount'     => $amount_units,
			'expiresMinutes' => intdiv( self::EXPIRY_SECONDS, 60 ),
		);
	}

	/**
	 * Operator payment object from a response, or null.
	 *
	 * @param array<array-key,mixed> $body Decoded response.
	 * @return array<array-key,mixed>|null
	 */
	public static function payment_object( array $body ): ?array {
		$payment = $body['payment'] ?? null;
		return is_array( $payment ) ? $payment : null;
	}

	/**
	 * Verify an operator invoice response against what we asked for
	 * before storing anything. Returns the deposit address, or null
	 * (fail closed). Merchant-absorbs only: expectedAmount must
	 * equal the order total, and the split must sum to it exactly.
	 *
	 * @param array<string,mixed> $body Decoded response.
	 */
	public static function validate_invoice_response(
		array $body,
		int $order_id,
		string $amount_units
	): ?string {
		$payment = self::payment_object( $body );
		if ( null === $payment ) {
			return null;
		}
		$deposit = (string) ( $payment['depositAddress'] ?? '' );
		if ( self::CHAIN_ID !== ( $payment['chainId'] ?? null )
			|| 'test2-order-' . $order_id !== ( $payment['orderId'] ?? null )
			|| 0 !== strcasecmp( (string) ( $payment['tokenAddress'] ?? '' ), self::USDC_CONTRACT )
			|| self::USDC_DECIMALS !== ( $payment['tokenDecimals'] ?? null )
			|| $amount_units !== (string) ( $payment['baseAmount'] ?? '' )
			|| $amount_units !== (string) ( $payment['expectedAmount'] ?? '' )
			|| 'merchant_absorbs' !== ( $payment['feePayerMode'] ?? null )
			|| '' === self::canonical_invoice_id( (string) ( $payment['id'] ?? '' ) )
			|| ! self::is_address( $deposit )
			|| ! in_array( (string) ( $payment['status'] ?? '' ), array( 'pending', 'confirming', 'complete' ), true )
			|| ! is_string( $payment['receivedAmount'] ?? null )
			|| 1 !== preg_match( '/^\d+$/', (string) $payment['receivedAmount'] )
			|| ( 'complete' === (string) $payment['status']
				&& $amount_units !== (string) $payment['receivedAmount'] )
			|| null === self::split_quote( $body, $amount_units )
		) {
			return null;
		}
		return $deposit;
	}

	/**
	 * Split evidence from an operator invoice response: the exact
	 * platformFee / operatorFee / netAmount smallest units the
	 * operator quoted, stored on the order. Bounded: every part is
	 * a non-negative integer string, merchant net is positive, and
	 * the platform share is positive (flat fee always applies).
	 *
	 * @param array<string,mixed> $body Decoded invoice response.
	 * @return array<string,string>|null
	 */
	public static function fee_terms( array $body ): ?array {
		$payment = self::payment_object( $body );
		if ( null === $payment ) {
			return null;
		}
		$terms = array(
			'platformFee' => (string) ( $payment['platformFee'] ?? '' ),
			'operatorFee' => (string) ( $payment['operatorFee'] ?? '' ),
			'netAmount'   => (string) ( $payment['netAmount'] ?? '' ),
		);
		foreach ( $terms as $value ) {
			if ( 1 !== preg_match( '/^(0|[1-9]\d*)$/', $value ) ) {
				return null;
			}
		}
		if ( '0' === $terms['netAmount'] || '0' === $terms['platformFee'] ) {
			return null;
		}
		return $terms;
	}

	/**
	 * Expected split from the operator response, integer smallest
	 * units: merchant netAmount, operator operatorFee, platform
	 * platformFee. The parts must sum to the expected amount
	 * exactly or the invoice is refused.
	 *
	 * @param array<string,mixed> $body Decoded invoice response.
	 * @return array{merchant:string,operator:string,platform:string}|null
	 */
	public static function split_quote( array $body, string $amount_units ): ?array {
		$terms = self::fee_terms( $body );
		if ( null === $terms || 1 !== preg_match( '/^[1-9]\d*$/', $amount_units ) ) {
			return null;
		}
		$split = array(
			'merchant' => $terms['netAmount'],
			'operator' => $terms['operatorFee'],
			'platform' => $terms['platformFee'],
		);
		if ( ! self::split_sum_matches( $split['merchant'], $split['operator'], $split['platform'], $amount_units ) ) {
			return null;
		}
		return $split;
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
	 * operator contract confirming means received > 0 (partial, exact
	 * awaiting confirmations, or overpaid): every confirming state
	 * must stop the customer paying again, never re-show the full
	 * amount. Inconsistent states (pending with funds received,
	 * confirming with none, complete not exact, malformed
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
		if ( 'complete' === $status ) {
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

	/**
	 * Verify "t=<ts>,v1=<hex>" HMAC-SHA256 over "<ts>.<raw body>".
	 * Canonical timestamp, no duplicate/unknown fields, 300s window.
	 */
	public static function verify_signature( string $header, string $raw_body, string $secret, int $now ): bool {
		if ( strlen( $secret ) < 16 || strlen( $secret ) > 256 ) {
			return false; // Operator webhook secret bound.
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
	 * Classify a non-completion webhook. Returns 'ack' only for a
	 * known inform-only event whose eventId matches the delivery
	 * header; the caller must already have verified the signature.
	 * Ack never touches an order. Unknown events and payment.complete
	 * return 'unsupported_event' here (complete has its own path).
	 *
	 * @param array<string,mixed> $data Decoded payload.
	 */
	public static function classify_ack_event( array $data, string $header_event_id ): string {
		if ( ! is_string( $data['event'] ?? null )
			|| ! in_array( $data['event'], self::ACK_EVENTS, true )
		) {
			return 'unsupported_event';
		}
		$event_id = $data['eventId'] ?? null;
		if ( ! is_string( $event_id )
			|| '' === self::canonical_invoice_id( $event_id )
			|| ! hash_equals( self::canonical_invoice_id( $event_id ), self::canonical_invoice_id( $header_event_id ) )
		) {
			return 'bad_event_id';
		}
		return 'ack';
	}

	/**
	 * Classify a decoded webhook against the order binding.
	 * Returns 'ok' or a rejection reason. Exact amount only: under and
	 * over payment both fail closed for manual review.
	 *
	 * @param array<string,mixed> $data Decoded payload.
	 */
	public static function classify_webhook( array $data, string $invoice_id, string $expected_units, string $header_event_id ): string {
		if ( self::EVENT_COMPLETE !== ( $data['event'] ?? null ) ) {
			return 'unsupported_event';
		}
		if ( self::CHAIN_ID !== ( $data['chainId'] ?? null ) ) {
			return 'wrong_chain';
		}
		if ( ! is_string( $data['paymentId'] ?? null )
			|| ! self::invoice_id_equals( $invoice_id, $data['paymentId'] )
		) {
			return 'unknown_invoice';
		}
		// Operator event id is its own delivery uuid; the claim key
		// is hashed from the canonical payment id, so a redelivery
		// with a fresh event id still cannot complete twice.
		$event_id = $data['eventId'] ?? null;
		if ( ! is_string( $event_id )
			|| '' === self::canonical_invoice_id( $event_id )
			|| ! hash_equals( self::canonical_invoice_id( $event_id ), self::canonical_invoice_id( $header_event_id ) )
		) {
			return 'bad_event_id';
		}
		// Coin check (SR-PAY-05): exact token contract and decimals,
		// so an amount in another coin can never complete the order.
		if ( ! is_string( $data['tokenAddress'] ?? null )
			|| 0 !== strcasecmp( $data['tokenAddress'], self::USDC_CONTRACT )
			|| self::USDC_DECIMALS !== ( $data['tokenDecimals'] ?? null )
		) {
			return 'wrong_token';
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
			&& '' !== self::canonical_invoice_id( $existing_invoice_id )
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
