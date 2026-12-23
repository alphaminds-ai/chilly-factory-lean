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
 * @package ChillyPayRam
 */

declare(strict_types=1);

namespace ChillyPayRam;

/** Every webhook outcome. Only Credited may credit a ledger, once. */
enum PayRamState: string {
	case Credited              = 'credited';
	case Duplicate             = 'duplicate';
	case ReviewUnderpaid       = 'review_underpaid';
	case ReviewOverpaid        = 'review_overpaid';
	case ReviewLate            = 'review_late';
	case ReviewWrongNetwork    = 'review_wrong_network';
	case ReviewUnknownInvoice  = 'review_unknown_invoice';
	case RejectedSignature     = 'rejected_signature';
	case RejectedMalformed     = 'rejected_malformed';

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
		string $currency = 'USD'
	): ?self {
		$reference = self::referenceForOrder( $orderId );
		$network   = self::normalizeNetwork( $network );
		if ( null === $reference || null === $network || $amountCents <= 0 || $expiresAt <= 0 ) {
			return null;
		}
		if ( 'USD' !== $currency ) {
			return null; // USD-only billing/settlement (standing rule).
		}
		return new self( $reference, $orderId, $amountCents, $currency, $network, $expiresAt );
	}

	/** Lowercase network slug, or null. No free-form network strings. */
	public static function normalizeNetwork( string $network ): ?string {
		$network = strtolower( trim( $network ) );
		if ( 1 !== preg_match( '/^[a-z0-9][a-z0-9-]{1,31}$/', $network ) ) {
			return null;
		}
		return $network;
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

/** Signed-webhook verification. Fails closed on every doubt. */
final class PayRamWebhook {
	public const TOLERANCE_SECONDS = 300;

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
	 * never coerced. Under/over/late/wrong-network go to review and
	 * never auto-credit.
	 *
	 * @param array<string,mixed> $event Decoded webhook payload.
	 */
	public static function classify( PayRamInvoice $invoice, array $event ): PayRamState {
		foreach ( array( 'event_id', 'reference', 'amount_cents', 'network', 'paid_at' ) as $key ) {
			if ( ! array_key_exists( $key, $event ) ) {
				return PayRamState::RejectedMalformed;
			}
		}
		if ( ! is_string( $event['event_id'] ) || '' === trim( $event['event_id'] )
			|| ! is_string( $event['reference'] )
			|| ! is_int( $event['amount_cents'] )
			|| ! is_string( $event['network'] )
			|| ! is_int( $event['paid_at'] ) ) {
			return PayRamState::RejectedMalformed;
		}
		if ( ! hash_equals( $invoice->reference, $event['reference'] ) ) {
			return PayRamState::ReviewUnknownInvoice;
		}
		$network = PayRamInvoice::normalizeNetwork( $event['network'] );
		if ( null === $network || $network !== $invoice->network ) {
			return PayRamState::ReviewWrongNetwork;
		}
		if ( $event['paid_at'] > $invoice->expiresAt ) {
			return PayRamState::ReviewLate;
		}
		if ( $event['amount_cents'] < $invoice->amountCents ) {
			return PayRamState::ReviewUnderpaid;
		}
		if ( $event['amount_cents'] > $invoice->amountCents ) {
			return PayRamState::ReviewOverpaid;
		}
		return PayRamState::Credited;
	}
}

/**
 * Credit-once ledger guard (pure model of the DB unique-key rule):
 * an event id credits at most once; replays are Duplicate and add
 * nothing. Review/rejected states never credit.
 */
final class PayRamLedgerOnce {
	/** @var array<string,true> */
	private array $seenEventIds = array();
	private int $creditedCents  = 0;

	public function apply( string $eventId, PayRamState $state, int $amountCents ): PayRamState {
		if ( '' === trim( $eventId ) ) {
			return PayRamState::RejectedMalformed;
		}
		if ( isset( $this->seenEventIds[ $eventId ] ) ) {
			return PayRamState::Duplicate;
		}
		$this->seenEventIds[ $eventId ] = true;
		if ( PayRamState::Credited === $state && $amountCents > 0 ) {
			$this->creditedCents += $amountCents;
			return PayRamState::Credited;
		}
		return $state;
	}

	public function creditedCents(): int {
		return $this->creditedCents;
	}
}
