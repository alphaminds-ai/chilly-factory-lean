<?php
declare(strict_types=1);
namespace ChillyLean;
require_once __DIR__ . '/Result.php';
require_once __DIR__ . '/OrderBooking.php';

/**
 * Story 164: dry-run provisioning worker core, pure.
 *
 * The worker claims a captured or reserved booking exactly
 * once, calls the fixture supplier adapter only, and records
 * one provisioning attempt per booking. No live supplier
 * call, key, order, QR, email, payment or wallet movement
 * exists here: provisioning never debits, so a timeout or
 * malformed fixture can never debit twice. The WordPress
 * layer owns transactions, row locks and the claim lease;
 * this class owns request validation, authorisation, the
 * attempt state machine, the fixture adapter, allowlist
 * redaction and DDL.
 *
 * Redaction is by allowlist: the fixture payload may carry
 * secret, cost and activation fields, but only a fixed
 * non-secret reference and a fixed reason code are ever
 * copied out, so no stored record, log, customer, partner,
 * public or language-model view can contain them.
 */
final class ProvisioningWorker {
	public const SCHEMA_VERSION = 1;

	/** Bounded retries: at most this many claims per booking. */
	public const MAX_ATTEMPTS = 3;

	/** A claimed attempt older than this may be reclaimed. */
	public const LEASE_SECONDS = 120;

	/** Attempt states; succeeded, failed and dead-letter end. */
	/** @var array<int,string> */
	public const STATES = array( 'pending', 'claimed', 'succeeded', 'failed', 'retryable', 'dead-letter' );

	/** Fixture scenarios; the adapter has no live mode. */
	/** @var array<int,string> */
	public const SCENARIOS = array( 'success', 'timeout', 'malformed' );

	/** Booking states the worker may claim. */
	/** @var array<int,string> */
	public const ELIGIBLE_BOOKING_STATES = array( 'reserved', 'captured' );

	/**
	 * Validate one worker request before authorisation or any
	 * write. Ids arrive untrusted: only a real positive
	 * integer passes, and the fixture scenario is allowlisted,
	 * so no caller can name a live supplier or a new mode.
	 *
	 * @return Result Ok carries the clean request array; err names the failure.
	 */
	public static function validateRequest( mixed $booking_id, mixed $wallet_user_id, mixed $scenario ): Result {
		if ( ! is_int( $booking_id ) || $booking_id <= 0
			|| ! is_int( $wallet_user_id ) || $wallet_user_id <= 0 ) {
			return Result::err( 'invalid booking reference' );
		}
		if ( ! is_string( $scenario ) || ! in_array( $scenario, self::SCENARIOS, true ) ) {
			return Result::err( 'invalid fixture scenario' );
		}
		return Result::ok(
			array(
				'booking_id'     => $booking_id,
				'wallet_user_id' => $wallet_user_id,
				'scenario'       => $scenario,
			)
		);
	}

	/**
	 * Service-boundary authorisation, shared with Story 157:
	 * the wallet owner in an owner role, or an administrator
	 * with manage_options exactly true. The booking owner
	 * must also equal the named wallet; the WordPress layer
	 * checks that under the booking row lock.
	 */
	public static function authorize( mixed $actor_id, mixed $actor_roles, mixed $can_manage, int $wallet_user_id ): bool {
		return OrderBooking::authorize( $actor_id, $actor_roles, $can_manage, 'provision', $wallet_user_id );
	}

	/**
	 * One idempotency key per booking, derived from the
	 * booking id only. Every duplicate or replayed worker run
	 * for the same booking therefore names the same attempt,
	 * whatever fixture scenario it carries.
	 */
	public static function idempotencyKey( int $booking_id ): string {
		return 'provisioning-booking-' . $booking_id;
	}

	/** Canonical payload hash stored on the attempt row. */
	public static function payloadHash( int $booking_id, int $wallet_user_id ): string {
		return hash( 'sha256', 'provisioning|' . $booking_id . '|' . $wallet_user_id );
	}

	/**
	 * Only a reserved or captured booking may be claimed.
	 * Released, cancelled and unknown states are refused, so
	 * a future cancelled state fails closed by default.
	 */
	public static function bookingEligible( string $booking_state ): bool {
		return in_array( $booking_state, self::ELIGIBLE_BOOKING_STATES, true );
	}

	/** Fixed refusal reason for an ineligible booking state. */
	public static function bookingRefusalReason( string $booking_state ): string {
		return match ( $booking_state ) {
			'released' => 'booking_released',
			'cancelled' => 'booking_cancelled',
			default => 'booking_not_eligible',
		};
	}

	/**
	 * Attempt state machine. Pending and retryable may be
	 * claimed; claimed may succeed, fail, become retryable
	 * or dead-letter, and may be reclaimed only after its
	 * lease expires (crash recovery, checked by the caller
	 * with leaseExpired). Terminal states allow nothing.
	 */
	public static function transitionAllowed( string $from_state, string $to_state ): bool {
		return match ( $from_state ) {
			'pending', 'retryable' => 'claimed' === $to_state,
			'claimed' => in_array( $to_state, array( 'claimed', 'succeeded', 'failed', 'retryable', 'dead-letter' ), true ),
			default => false,
		};
	}

	/** Terminal attempt states replay their first result. */
	public static function isTerminal( string $state ): bool {
		return in_array( $state, array( 'succeeded', 'failed', 'dead-letter' ), true );
	}

	/** A claim lease has expired, so recovery may reclaim. */
	public static function leaseExpired( int $claimed_at, int $now ): bool {
		return $claimed_at > 0 && $now - $claimed_at >= self::LEASE_SECONDS;
	}

	/**
	 * State after a fixture outcome at one attempt count.
	 * Success succeeds; a malformed payload fails at once
	 * because replaying the same shape cannot heal it; a
	 * timeout is retryable until the bounded attempt count
	 * is spent, then dead-letter. Unknown outcomes fail.
	 */
	public static function stateAfterOutcome( string $outcome, int $attempt_count ): string {
		return match ( $outcome ) {
			'succeeded' => 'succeeded',
			'timeout' => $attempt_count >= self::MAX_ATTEMPTS ? 'dead-letter' : 'retryable',
			default => 'failed',
		};
	}

	/** Fixed reason code for one fixture outcome and state. */
	public static function reasonFor( string $outcome, string $state ): string {
		if ( 'succeeded' === $state ) {
			return '';
		}
		if ( 'dead-letter' === $state ) {
			return 'retry_bound_exhausted';
		}
		return 'timeout' === $outcome ? 'fixture_timeout' : 'fixture_malformed';
	}

	/**
	 * Fixture supplier adapter, dry-run only. Returns a
	 * synthetic payload per scenario; the success payload
	 * deliberately carries secret, cost and activation
	 * marker fields so redaction is provable. No network,
	 * key, order, QR or email exists behind this adapter.
	 *
	 * @return array<string,mixed> Raw synthetic fixture payload.
	 */
	public static function fixtureProvision( string $scenario, int $booking_id ): array {
		return match ( $scenario ) {
			'success' => array(
				'status'           => 'ok',
				'reference'        => 'fixture-ref-' . $booking_id,
				'secretKey'        => 'syn-p1',
				'wholesaleCost'    => 111,
				'activationCode'   => 'syn-p2',
				'meta'             => array(
					'cost'              => 'syn-p3',
					'activation_secret' => 'syn-p4',
				),
			),
			'timeout' => array(
				'error'     => 'timeout',
				'secretKey' => 'syn-p5',
			),
			default => array(
				'status'         => 'ok',
				'reference'      => array( 'not-a-string' ),
				'activationCode' => 'syn-p6',
			),
		};
	}

	/**
	 * Interpret one fixture payload by allowlist. Only a
	 * fixed-shape non-secret reference is copied out of a
	 * success payload; a timeout marker is a timeout; every
	 * other shape is malformed. Supplier text is never
	 * echoed, because it could carry a secret.
	 *
	 * @param mixed $payload Raw fixture payload.
	 * @return array{outcome:string,reference:string} Outcome and safe reference.
	 */
	public static function interpretFixture( mixed $payload ): array {
		if ( ! is_array( $payload ) ) {
			return array( 'outcome' => 'malformed', 'reference' => '' );
		}
		if ( array_key_exists( 'error', $payload ) ) {
			$outcome = 'timeout' === $payload['error'] ? 'timeout' : 'malformed';
			return array( 'outcome' => $outcome, 'reference' => '' );
		}
		$reference = $payload['reference'] ?? null;
		if ( 'ok' !== ( $payload['status'] ?? null )
			|| ! is_string( $reference )
			|| 1 !== preg_match( '/^fixture-ref-[0-9]{1,19}$/', $reference ) ) {
			return array( 'outcome' => 'malformed', 'reference' => '' );
		}
		return array( 'outcome' => 'succeeded', 'reference' => $reference );
	}

	/**
	 * The one safe view for every surface. Customer, partner,
	 * public, log and language-model output all use this
	 * allowlisted shape; there is no wider internal view.
	 *
	 * @param array<string,mixed> $result Worker result.
	 * @return array{state:string,attempt_state:string,booking_id:int,attempt_id:int,attempt_count:int,reference:string,reason:string}
	 */
	public static function publicView( array $result ): array {
		return array(
			'state'         => is_string( $result['state'] ?? null ) ? $result['state'] : 'failed',
			'attempt_state' => is_string( $result['attempt_state'] ?? null ) ? $result['attempt_state'] : '',
			'booking_id'    => is_int( $result['booking_id'] ?? null ) ? $result['booking_id'] : 0,
			'attempt_id'    => is_int( $result['attempt_id'] ?? null ) ? $result['attempt_id'] : 0,
			'attempt_count' => is_int( $result['attempt_count'] ?? null ) ? $result['attempt_count'] : 0,
			'reference'     => is_string( $result['reference'] ?? null )
				&& 1 === preg_match( '/^fixture-ref-[0-9]{1,19}$/', $result['reference'] )
				? $result['reference'] : '',
			'reason'        => is_string( $result['reason'] ?? null )
				&& 1 === preg_match( '/^[a-z_]{0,32}$/', $result['reason'] )
				? $result['reason'] : '',
		);
	}

	/**
	 * Migration DDL for dbDelta: attempts and audit tables.
	 * One attempt row per booking and one idempotency key
	 * per booking are unique in the database, so concurrent
	 * worker runs cannot create a second attempt. Table
	 * names are code-derived; anything else fails closed.
	 *
	 * @return array<int,string> Empty when a table name is invalid.
	 */
	public static function createSql( string $attempts_table, string $audit_table, string $charset_collate ): array {
		foreach ( array( $attempts_table, $audit_table ) as $table ) {
			if ( 1 !== preg_match( '/^[A-Za-z0-9_]+$/', $table ) ) {
				return array();
			}
		}
		return array(
			"CREATE TABLE $attempts_table ("
			. 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
			. 'booking_id BIGINT UNSIGNED NOT NULL, '
			. 'wallet_user_id BIGINT UNSIGNED NOT NULL, '
			. 'idempotency_key VARCHAR(128) NOT NULL, '
			. 'payload_hash CHAR(64) NOT NULL, '
			. "state VARCHAR(16) NOT NULL DEFAULT 'pending', "
			. 'attempt_count BIGINT NOT NULL DEFAULT 0, '
			. "fixture_scenario VARCHAR(16) NOT NULL DEFAULT '', "
			. "reference VARCHAR(64) NOT NULL DEFAULT '', "
			. "reason VARCHAR(32) NOT NULL DEFAULT '', "
			. 'claimed_at DATETIME NULL DEFAULT NULL, '
			. 'created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, '
			. 'updated_at DATETIME NULL DEFAULT NULL, '
			. 'PRIMARY KEY (id), '
			. 'UNIQUE KEY booking_id (booking_id), '
			. 'UNIQUE KEY idempotency_key (idempotency_key), '
			. 'KEY state_claimed (state, claimed_at)'
			. ") $charset_collate;",
			"CREATE TABLE $audit_table ("
			. 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
			. 'attempt_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'booking_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'wallet_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'actor_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'event VARCHAR(32) NOT NULL, '
			. "state VARCHAR(16) NOT NULL DEFAULT '', "
			. 'attempt_count BIGINT NOT NULL DEFAULT 0, '
			. "reason VARCHAR(32) NOT NULL DEFAULT '', "
			. "idempotency_key VARCHAR(128) NOT NULL DEFAULT '', "
			. 'created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, '
			. 'PRIMARY KEY (id), '
			. 'KEY booking_created (booking_id, id), '
			. 'KEY attempt_created (attempt_id, id)'
			. ") $charset_collate;",
		);
	}

	/**
	 * Downgrade DDL, audit first. Used by the proof on
	 * shadow tables only; no hooked code drops the real
	 * tables, so a rollback leaves them harmless and ignored.
	 *
	 * @return array<int,string> Empty when a table name is invalid.
	 */
	public static function dropSql( string $attempts_table, string $audit_table ): array {
		foreach ( array( $attempts_table, $audit_table ) as $table ) {
			if ( 1 !== preg_match( '/^[A-Za-z0-9_]+$/', $table ) ) {
				return array();
			}
		}
		return array(
			"DROP TABLE IF EXISTS $audit_table",
			"DROP TABLE IF EXISTS $attempts_table",
		);
	}
}
