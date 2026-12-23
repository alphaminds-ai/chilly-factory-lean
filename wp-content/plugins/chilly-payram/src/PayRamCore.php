<?php
/**
 * PayRam connector core: pure logic, no WordPress, no network.
 *
 * Story 141. Dry-run/testnet skeleton only. The signature scheme
 * (HMAC-SHA256 over "timestamp.raw_body") and header names are a
 * design assumption that MUST be confirmed against Sohail's PayRam
 * instance documentation before any live call is enabled; the
 * plugin glue refuses live calls until that confirmation exists.
 *
 * "Credited" in this skeleton means the WooCommerce order payment
 * only (payment_complete). No ledger entry is built here; a real
 * ledger is a later story. Dry-run records proof rows only.
 *
 * @package ChillyPayRam
 */

declare(strict_types=1);

namespace ChillyPayRam;

/** Every webhook outcome. Only Credited may pay an order, once. */
enum PayRamState: string {
	case Credited              = 'credited';
	case Duplicate             = 'duplicate';
	case ReviewUnderpaid       = 'review_underpaid';
	case ReviewOverpaid        = 'review_overpaid';
	case ReviewLate            = 'review_late';
	case ReviewFuturePaidAt    = 'review_future_paid_at';
	case ReviewWrongNetwork    = 'review_wrong_network';
	case ReviewWrongCurrency   = 'review_wrong_currency';
	case ReviewWrongAsset      = 'review_wrong_token';
	case ReviewUnknownInvoice  = 'review_unknown_invoice';
	case RejectedSignature     = 'rejected_signature';
	case RejectedMalformed     = 'rejected_malformed';
	case ErrorRetry            = 'error_retry';

	public function isReview(): bool {
		return str_starts_with( $this->value, 'review_' );
	}
}

/** One checkout invoice mapped to one WooCommerce order. */
final class PayRamInvoice {
	public function __construct(
		public readonly string $reference,
		public readonly int $orderId,
		public readonly int $amountCents,
		public readonly string $currency,
		public readonly string $network,
		public readonly int $expiresAt,
		public readonly string $token = 'USDC',
	) {}

	/** Deterministic reference: one order, one invoice reference. */
	public static function referenceForOrder( int $orderId ): ?string {
		if ( $orderId <= 0 ) {
			return null;
		}
		return 'chilly-order-' . $orderId;
	}

	public static function forOrder(
		int $orderId,
		int $amountCents,
		string $network,
		int $expiresAt,
		string $currency = 'USD',
		string $token = 'USDC'
	): ?self {
		$reference = self::referenceForOrder( $orderId );
		$network   = self::normalizeNetwork( $network );
		$token     = self::normalizeToken( $token );
		if ( null === $reference || null === $network || null === $token
			|| $amountCents <= 0 || $expiresAt <= 0 ) {
			return null;
		}
		if ( 'USD' !== $currency ) {
			return null; // USD-only billing/settlement (standing rule).
		}
		return new self( $reference, $orderId, $amountCents, $currency, $network, $expiresAt, $token );
	}

	/** Lowercase network slug, or null. No free-form network strings. */
	public static function normalizeNetwork( string $network ): ?string {
		$network = strtolower( trim( $network ) );
		if ( 1 !== preg_match( '/^[a-z0-9][a-z0-9-]{1,31}$/', $network ) ) {
			return null;
		}
		return $network;
	}

	/** Uppercase token symbol (for example USDC), or null. */
	public static function normalizeToken( string $token ): ?string {
		$token = strtoupper( trim( $token ) );
		if ( 1 !== preg_match( '/^[A-Z0-9]{2,16}$/', $token ) ) {
			return null;
		}
		return $token;
	}

	/**
	 * Permanent deposit address identity: one address per account
	 * per network, reused forever, never shared across accounts.
	 */
	public static function depositAddressKey( int $accountId, string $network ): ?string {
		$network = self::normalizeNetwork( $network );
		if ( $accountId <= 0 || null === $network ) {
			return null;
		}
		return 'acct:' . $accountId . ':' . $network;
	}
}

/** Live-call transport rules: pure, so fixtures can prove them. */
final class PayRamHttp {
	/**
	 * API base must be HTTPS, wherever it came from (option or
	 * wp-config constant). Plain HTTP is allowed only on localhost
	 * for a local testnet. Embedded credentials are refused, so a
	 * key can never be sent to a look-alike host over plain HTTP.
	 */
	public static function isValidApiBase( string $base ): bool {
		$parts = parse_url( trim( $base ) );
		if ( false === $parts || ! isset( $parts['scheme'], $parts['host'] ) ) {
			return false;
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false;
		}
		$host = strtolower( trim( $parts['host'], '[]' ) );
		if ( 'https' === $parts['scheme'] ) {
			return '' !== $host;
		}
		return 'http' === $parts['scheme']
			&& in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true );
	}

	/** Only a 2xx response may be treated as success. */
	public static function isSuccessStatus( int $status ): bool {
		return $status >= 200 && $status < 300;
	}
}

/** Signed-webhook verification. Fails closed on every doubt. */
final class PayRamWebhook {
	public const TOLERANCE_SECONDS = 300;
	public const MAX_BODY_BYTES    = 16384;
	public const MAX_EVENT_ID_LEN  = 128;
	public const MAX_REFERENCE_LEN = 191;

	/** Bounded event id shape, checked before any database write. */
	public static function isValidEventId( string $eventId ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/', $eventId );
	}

	/** Bounded invoice reference shape, checked before any lookup. */
	public static function isValidReference( string $reference ): bool {
		return strlen( $reference ) <= self::MAX_REFERENCE_LEN
			&& 1 === preg_match( '/^[A-Za-z0-9][A-Za-z0-9._:-]*$/', $reference );
	}

	/**
	 * Verify HMAC-SHA256 over "timestamp.raw_body".
	 * Empty secret, stale timestamp, or mismatch all reject.
	 */
	public static function verifySignature(
		string $rawBody,
		string $signatureHeader,
		string $secret,
		int $timestamp,
		int $now
	): bool {
		if ( '' === $secret || '' === $rawBody || $timestamp <= 0 ) {
			return false;
		}
		if ( strlen( $rawBody ) > self::MAX_BODY_BYTES ) {
			return false;
		}
		if ( abs( $now - $timestamp ) > self::TOLERANCE_SECONDS ) {
			return false;
		}
		$provided = strtolower( trim( $signatureHeader ) );
		if ( str_starts_with( $provided, 'sha256=' ) ) {
			$provided = substr( $provided, 7 );
		}
		if ( 1 !== preg_match( '/^[0-9a-f]{64}$/', $provided ) ) {
			return false;
		}
		$expected = hash_hmac( 'sha256', $timestamp . '.' . $rawBody, $secret );
		return hash_equals( $expected, $provided );
	}

	/**
	 * Classify a decoded webhook event against its invoice.
	 * Amounts must be integer cents: float/string/bool is malformed,
	 * never coerced. Currency and token must match the invoice
	 * exactly, so the wrong token on the right network goes to
	 * review. Under/over/late/future/wrong-network go to review and
	 * never auto-credit. A non-positive amount is review, not
	 * malformed, so it is recorded for a human instead of dropped.
	 *
	 * @param array<string,mixed> $event Decoded webhook payload.
	 */
	public static function classify( PayRamInvoice $invoice, array $event, ?int $now = null ): PayRamState {
		$now = $now ?? time();
		foreach ( array( 'event_id', 'reference', 'amount_cents', 'currency', 'token', 'network', 'paid_at' ) as $key ) {
			if ( ! array_key_exists( $key, $event ) ) {
				return PayRamState::RejectedMalformed;
			}
		}
		if ( ! is_string( $event['event_id'] ) || ! self::isValidEventId( $event['event_id'] )
			|| ! is_string( $event['reference'] ) || ! self::isValidReference( $event['reference'] )
			|| ! is_int( $event['amount_cents'] )
			|| ! is_string( $event['currency'] )
			|| ! is_string( $event['token'] )
			|| ! is_string( $event['network'] )
			|| ! is_int( $event['paid_at'] ) || $event['paid_at'] <= 0 ) {
			return PayRamState::RejectedMalformed;
		}
		if ( ! hash_equals( $invoice->reference, $event['reference'] ) ) {
			return PayRamState::ReviewUnknownInvoice;
		}
		if ( $invoice->currency !== strtoupper( trim( $event['currency'] ) ) ) {
			return PayRamState::ReviewWrongCurrency;
		}
		$asset = PayRamInvoice::normalizeToken( $event['token'] );
		if ( null === $asset || $asset !== $invoice->token ) {
			return PayRamState::ReviewWrongAsset;
		}
		$network = PayRamInvoice::normalizeNetwork( $event['network'] );
		if ( null === $network || $network !== $invoice->network ) {
			return PayRamState::ReviewWrongNetwork;
		}
		if ( $event['paid_at'] > $now + self::TOLERANCE_SECONDS ) {
			return PayRamState::ReviewFuturePaidAt;
		}
		if ( $event['paid_at'] > $invoice->expiresAt ) {
			return PayRamState::ReviewLate;
		}
		if ( $event['amount_cents'] <= 0 || $event['amount_cents'] < $invoice->amountCents ) {
			return PayRamState::ReviewUnderpaid;
		}
		if ( $event['amount_cents'] > $invoice->amountCents ) {
			return PayRamState::ReviewOverpaid;
		}
		return PayRamState::Credited;
	}
}

/**
 * Credit-once claim guard (pure model of the DB rules):
 *
 * - Once per event id AND once per invoice reference: a second,
 *   distinct exact event for an already-credited reference is
 *   Duplicate and credits nothing.
 * - Claim first, complete second: a crash after claim leaves the
 *   event pending, and a retry of the same event resumes the
 *   credit instead of being dropped as a duplicate.
 * - Malformed/rejected events are never recorded, so a corrected
 *   retry with the same event id can still credit. Review events
 *   are recorded, but a later exact event with the same id may
 *   upgrade the review row to a claim; a credited row never
 *   downgrades.
 */
final class PayRamLedgerOnce {
	/** @var array<string,array{reference:string,status:string}> */
	private array $events = array();
	/** @var array<string,true> */
	private array $creditedReferences = array();
	private int $creditedCents        = 0;

	/**
	 * Claim an event for processing. Returns Credited when the
	 * caller must pay the order (first claim or crash resume),
	 * Duplicate when nothing more may happen, or the review /
	 * malformed state itself.
	 */
	public function claim( string $eventId, string $reference, PayRamState $state ): PayRamState {
		if ( ! PayRamWebhook::isValidEventId( $eventId )
			|| ! PayRamWebhook::isValidReference( $reference ) ) {
			return PayRamState::RejectedMalformed;
		}
		if ( PayRamState::RejectedMalformed === $state
			|| PayRamState::RejectedSignature === $state ) {
			return $state; // Not recorded: the id is not burned.
		}
		$existing = $this->events[ $eventId ] ?? null;
		if ( null !== $existing ) {
			if ( 'credited' === $existing['status'] ) {
				return PayRamState::Duplicate;
			}
			if ( 'claimed' === $existing['status'] ) {
				// Crash-after-claim resume for the same invoice.
				return $existing['reference'] === $reference
					&& PayRamState::Credited === $state
					? PayRamState::Credited
					: PayRamState::Duplicate;
			}
			// Review row: only an exact corrected event upgrades it.
			if ( PayRamState::Credited !== $state ) {
				return PayRamState::Duplicate;
			}
			if ( isset( $this->creditedReferences[ $reference ] ) ) {
				return PayRamState::Duplicate;
			}
			$this->events[ $eventId ] = array(
				'reference' => $reference,
				'status'    => 'claimed',
			);
			return PayRamState::Credited;
		}
		if ( PayRamState::Credited === $state ) {
			if ( isset( $this->creditedReferences[ $reference ] ) ) {
				return PayRamState::Duplicate;
			}
			foreach ( $this->events as $row ) {
				if ( $row['reference'] === $reference && 'claimed' === $row['status'] ) {
					return PayRamState::Duplicate;
				}
			}
			$this->events[ $eventId ] = array(
				'reference' => $reference,
				'status'    => 'claimed',
			);
			return PayRamState::Credited;
		}
		$this->events[ $eventId ] = array(
			'reference' => $reference,
			'status'    => 'review',
		);
		return $state;
	}

	/** Mark a claimed event credited. False means nothing changed. */
	public function complete( string $eventId, string $reference, int $amountCents ): bool {
		$existing = $this->events[ $eventId ] ?? null;
		if ( null === $existing || 'claimed' !== $existing['status']
			|| $existing['reference'] !== $reference || $amountCents <= 0
			|| isset( $this->creditedReferences[ $reference ] ) ) {
			return false;
		}
		$this->events[ $eventId ]['status']    = 'credited';
		$this->creditedReferences[ $reference ] = true;
		$this->creditedCents                   += $amountCents;
		return true;
	}

	/** Claim and complete in one step (simple callers and fixtures). */
	public function apply( string $eventId, PayRamState $state, int $amountCents, string $reference = '' ): PayRamState {
		if ( '' === $reference ) {
			$reference = $eventId;
		}
		$claimed = $this->claim( $eventId, $reference, $state );
		if ( PayRamState::Credited !== $claimed ) {
			return $claimed;
		}
		return $this->complete( $eventId, $reference, $amountCents )
			? PayRamState::Credited
			: PayRamState::Duplicate;
	}

	public function creditedCents(): int {
		return $this->creditedCents;
	}
}
