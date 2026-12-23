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
	case ReviewAmountMismatch  = 'review_amount_mismatch';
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
	 * Parse a WooCommerce order-total decimal string to integer
	 * cents with string math only (no float money math). Accepts
	 * "14", "14.5", "14.50" and trailing zeros past two decimals
	 * ("14.500"); rejects signs, commas, exponents, empty strings,
	 * and any fraction that is not an exact cent amount
	 * ("14.005"), so an unrepresentable total fails closed to
	 * review instead of being rounded into a credit.
	 */
	public static function centsFromDecimalString( string $total ): ?int {
		$total = trim( $total );
		if ( 1 !== preg_match( '/^(\d+)(?:\.(\d+))?$/', $total, $matches ) ) {
			return null;
		}
		$whole = ltrim( $matches[1], '0' );
		if ( strlen( $whole ) > 15 ) {
			return null; // Would overflow integer cents.
		}
		$fraction = $matches[2] ?? '';
		if ( strlen( $fraction ) > 2
			&& '' !== trim( substr( $fraction, 2 ), '0' ) ) {
			return null; // Not an exact cent amount.
		}
		$cents = (int) ( '' === $whole ? '0' : $whole ) * 100;
		$cents += (int) str_pad( substr( $fraction, 0, 2 ), 2, '0' );
		return $cents;
	}

	/**
	 * The invoice amount must equal the WooCommerce order total
	 * due, not only the amount stored in order meta. A mapping
	 * whose amount differs from the order total never credits.
	 */
	public function matchesOrderTotal( string $orderTotal ): bool {
		$dueCents = self::centsFromDecimalString( $orderTotal );
		return null !== $dueCents && $dueCents === $this->amountCents;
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
 * Event-row insert payload for $wpdb->insert.
 *
 * claim_reference is OMITTED entirely when null so the column
 * takes its NULL default. Passing null with a %s format would be
 * stored by WordPress as an empty string, and the unique key on
 * claim_reference would then reject every later review/proof row
 * as a duplicate of ''. Review and dry-run proof rows therefore
 * carry no claim_reference key at all; only an exact-payment
 * claim sets it (once per invoice reference).
 */
final class PayRamEventInsert {
	/**
	 * @return array{data:array<string,string|int>,formats:array<int,string>}
	 */
	public static function build(
		string $eventId,
		string $reference,
		string $state,
		int $amountCents,
		?string $claimReference,
		string $createdAt
	): array {
		$data    = array(
			'event_id'     => $eventId,
			'reference'    => $reference,
			'state'        => $state,
			'amount_cents' => $amountCents,
			'created_at'   => $createdAt,
		);
		$formats = array( '%s', '%s', '%s', '%d', '%s' );
		if ( null !== $claimReference ) {
			$data['claim_reference'] = $claimReference;
			$formats[]               = '%s';
		}
		return array(
			'data'    => $data,
			'formats' => $formats,
		);
	}
}

/**
 * Credit-once claim guard (pure model of the DB rules):
 *
 * - Once per event id AND once per invoice reference: a second,
 *   distinct exact event for an already-credited reference is
 *   Duplicate and credits nothing.
 * - Claim first, pay second, complete third. The claimed -> paying
 *   transition is the atomic winner gate (a conditional UPDATE in
 *   the DB): of two concurrent deliveries of the same event, only
 *   the one that wins claimed -> paying may call payment_complete;
 *   the loser gets ErrorRetry while paying is fresh, so the sender
 *   retries instead of the order being paid twice.
 * - A paying row older than PAYING_STALE_SECONDS is reclaimable by
 *   a retry of the same event, so a crash during payment_complete
 *   does not lose a paid order. A winner that fails cleanly
 *   releases paying -> claimed so an immediate retry can resume.
 * - Only the paying winner may complete (mark credited).
 * - Malformed/rejected events are never recorded, so a corrected
 *   retry with the same event id can still credit. Review events
 *   are recorded, but a later exact event with the same id may
 *   upgrade the review row to a claim; a credited row never
 *   downgrades.
 */
final class PayRamLedgerOnce {
	public const PAYING_STALE_SECONDS = 120;

	/** @var array<string,array{reference:string,status:string,paying_at:?int}> */
	private array $events = array();
	/** @var array<string,true> */
	private array $creditedReferences = array();
	private int $creditedCents        = 0;

	/**
	 * Claim an event and win the paying gate. Returns Credited
	 * only when the caller is the single winner that must pay the
	 * order (first claim, released-claim resume, or stale-paying
	 * reclaim), ErrorRetry when a concurrent delivery already
	 * holds a fresh paying row, Duplicate when nothing more may
	 * happen, or the review / malformed state itself.
	 */
	public function claim( string $eventId, string $reference, PayRamState $state, ?int $now = null ): PayRamState {
		$now = $now ?? time();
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
			if ( 'paying' === $existing['status'] ) {
				if ( $existing['reference'] !== $reference
					|| PayRamState::Credited !== $state ) {
					return PayRamState::Duplicate;
				}
				$payingAt = $existing['paying_at'];
				if ( null !== $payingAt && $now - $payingAt <= self::PAYING_STALE_SECONDS ) {
					// Concurrent duplicate: another delivery is
					// paying right now. Retry later, never pay twice.
					return PayRamState::ErrorRetry;
				}
				// Stale paying (crash during payment): reclaim.
				$this->events[ $eventId ]['paying_at'] = $now;
				return PayRamState::Credited;
			}
			if ( 'claimed' === $existing['status'] ) {
				// Released or crash-before-paying resume.
				if ( $existing['reference'] !== $reference
					|| PayRamState::Credited !== $state ) {
					return PayRamState::Duplicate;
				}
				$this->events[ $eventId ]['status']    = 'paying';
				$this->events[ $eventId ]['paying_at'] = $now;
				return PayRamState::Credited;
			}
			// Review row: only an exact corrected event upgrades it.
			if ( PayRamState::Credited !== $state ) {
				return PayRamState::Duplicate;
			}
			if ( $this->referenceHeld( $reference ) ) {
				return PayRamState::Duplicate;
			}
			$this->events[ $eventId ] = array(
				'reference' => $reference,
				'status'    => 'paying',
				'paying_at' => $now,
			);
			return PayRamState::Credited;
		}
		if ( PayRamState::Credited === $state ) {
			if ( $this->referenceHeld( $reference ) ) {
				return PayRamState::Duplicate;
			}
			$this->events[ $eventId ] = array(
				'reference' => $reference,
				'status'    => 'paying',
				'paying_at' => $now,
			);
			return PayRamState::Credited;
		}
		$this->events[ $eventId ] = array(
			'reference' => $reference,
			'status'    => 'review',
			'paying_at' => null,
		);
		return $state;
	}

	/** Another event already holds this reference's credit. */
	private function referenceHeld( string $reference ): bool {
		if ( isset( $this->creditedReferences[ $reference ] ) ) {
			return true;
		}
		foreach ( $this->events as $row ) {
			if ( $row['reference'] === $reference
				&& in_array( $row['status'], array( 'claimed', 'paying', 'credited' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Release a paying row back to claimed after a clean failure,
	 * so an immediate retry can win the gate again. False means
	 * nothing changed (not the paying winner).
	 */
	public function release( string $eventId, string $reference ): bool {
		$existing = $this->events[ $eventId ] ?? null;
		if ( null === $existing || 'paying' !== $existing['status']
			|| $existing['reference'] !== $reference ) {
			return false;
		}
		$this->events[ $eventId ]['status']    = 'claimed';
		$this->events[ $eventId ]['paying_at'] = null;
		return true;
	}

	/** Mark the paying winner credited. False means nothing changed. */
	public function complete( string $eventId, string $reference, int $amountCents ): bool {
		$existing = $this->events[ $eventId ] ?? null;
		if ( null === $existing || 'paying' !== $existing['status']
			|| $existing['reference'] !== $reference || $amountCents <= 0
			|| isset( $this->creditedReferences[ $reference ] ) ) {
			return false;
		}
		$this->events[ $eventId ]['status']    = 'credited';
		$this->events[ $eventId ]['paying_at'] = null;
		$this->creditedReferences[ $reference ] = true;
		$this->creditedCents                   += $amountCents;
		return true;
	}

	/** Claim and complete in one step (simple callers and fixtures). */
	public function apply( string $eventId, PayRamState $state, int $amountCents, string $reference = '', ?int $now = null ): PayRamState {
		if ( '' === $reference ) {
			$reference = $eventId;
		}
		$claimed = $this->claim( $eventId, $reference, $state, $now );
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
