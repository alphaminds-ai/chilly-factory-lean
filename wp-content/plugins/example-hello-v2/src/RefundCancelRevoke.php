<?php
declare(strict_types=1);
namespace ChillyLean;
require_once __DIR__ . '/Result.php';
require_once __DIR__ . '/OrderBooking.php';

/**
 * Story 165: dry-run refund, cancel and revoke core, pure.
 *
 * Cancel delegates the money and inventory movement to the
 * Story 157 booking release, refund posts one balanced
 * reversal journal against the Story 157 capture, and
 * revoke changes only the Story 165 record of a Story 164
 * fixture-provisioned reference. No external payment rail,
 * supplier call, payout or real refund exists here. The
 * WordPress layer owns transactions and row locks; this
 * class owns request validation, authorisation, the
 * eligibility state machine, journal legs for refund, the
 * idempotency payload hash, allowlist redaction and DDL.
 *
 * Redaction is by allowlist: a result view carries only a
 * fixed-shape non-secret fixture reference and a fixed
 * reason code, so secret, cost and activation fields can
 * never reach a stored record, log, customer, partner,
 * public or language-model surface through this story.
 */
final class RefundCancelRevoke {
	public const SCHEMA_VERSION = 1;

	/** @var array<int,string> */
	public const OPERATIONS = array( 'cancel', 'refund', 'revoke' );

	/** Booking states after a Story 165 action is applied. */
	/** @var array<int,string> */
	public const BOOKING_STATES = array( 'reserved', 'captured', 'released', 'cancelled', 'refunded', 'revoked' );

	/**
	 * Validate one request before authorisation or any
	 * write. Ids and amounts arrive untrusted: only a real
	 * integer passes. Cancel and refund name the exact
	 * booking amount, checked against the booking row under
	 * its lock by the WordPress layer; revoke moves no
	 * money, so its amount must be zero.
	 *
	 * @return Result Ok carries the clean request array; err names the failure.
	 */
	public static function validateRequest( mixed $operation, mixed $booking_id, mixed $wallet_user_id, mixed $amount_cents, mixed $currency, mixed $idempotency_key ): Result {
		if ( ! is_string( $operation ) || ! in_array( $operation, self::OPERATIONS, true ) ) {
			return Result::err( 'invalid operation' );
		}
		if ( ! is_int( $booking_id ) || $booking_id <= 0
			|| ! is_int( $wallet_user_id ) || $wallet_user_id <= 0
			|| ! is_int( $amount_cents ) ) {
			return Result::err( 'invalid amount' );
		}
		if ( 'revoke' === $operation ) {
			if ( 0 !== $amount_cents ) {
				return Result::err( 'invalid amount' );
			}
		} else {
			if ( $amount_cents <= 0 ) {
				return Result::err( 'invalid amount' );
			}
			if ( $amount_cents > OrderBooking::MAX_CENTS ) {
				return Result::err( 'amount overflow' );
			}
		}
		if ( 'USD' !== $currency ) {
			return Result::err( 'invalid currency' );
		}
		if ( ! is_string( $idempotency_key )
			|| 1 !== preg_match( '/^[A-Za-z0-9][A-Za-z0-9._:-]{7,127}$/', $idempotency_key ) ) {
			return Result::err( 'invalid idempotency key' );
		}
		return Result::ok(
			array(
				'operation'       => $operation,
				'booking_id'      => $booking_id,
				'wallet_user_id'  => $wallet_user_id,
				'amount_cents'    => $amount_cents,
				'currency'        => $currency,
				'idempotency_key' => $idempotency_key,
			)
		);
	}

	/**
	 * Service-boundary authorisation, shared with Story
	 * 157: the wallet owner in an owner role, or an
	 * administrator with manage_options exactly true.
	 * Malformed actor data is never authorised.
	 */
	public static function authorize( mixed $actor_id, mixed $actor_roles, mixed $can_manage, int $wallet_user_id ): bool {
		return OrderBooking::authorize( $actor_id, $actor_roles, $can_manage, 'release', $wallet_user_id );
	}

	/**
	 * Deterministic Story 157 release key for one booking
	 * cancel. A retried cancel replays the first release at
	 * the booking layer instead of releasing twice, which
	 * is the crash-recovery path for a cancel that moved
	 * money before its Story 165 record was finalised.
	 */
	public static function bookingCancelKey( int $booking_id ): string {
		return 'story165-cancel-booking-' . $booking_id;
	}

	/**
	 * Canonical payload hash stored on the action row: any
	 * change of operation, booking, wallet, amount, currency
	 * or actor under one idempotency key is a mismatch, so a
	 * second actor replaying the owner's key is refused
	 * instead of receiving the first result.
	 *
	 * @param array{operation:string,booking_id:int,wallet_user_id:int,amount_cents:int,currency:string,idempotency_key:string} $request Clean request.
	 */
	public static function payloadHash( array $request, int $actor_user_id ): string {
		return hash(
			'sha256',
			'refundcancel|' . $request['operation'] . '|' . $request['booking_id']
			. '|' . $request['wallet_user_id'] . '|' . $request['amount_cents']
			. '|' . $request['currency'] . '|' . $actor_user_id
		);
	}

	/**
	 * Effective booking state: an applied Story 165 cancel
	 * or refund renames the booking outcome; every other
	 * state is the Story 157 booking state unchanged.
	 *
	 * @param array<int,string> $applied_operations Operations already applied for the booking.
	 */
	public static function effectiveState( string $booking_state, array $applied_operations ): string {
		if ( in_array( 'refund', $applied_operations, true ) ) {
			return 'refunded';
		}
		if ( in_array( 'cancel', $applied_operations, true ) ) {
			return 'cancelled';
		}
		return $booking_state;
	}

	/**
	 * Eligibility state machine. Returns an empty string
	 * when the operation may proceed, or one fixed refusal
	 * reason. A provisioned booking is used: its money is
	 * never cancelled or refunded here, only revoked. A
	 * revoked booking refuses every later money operation.
	 *
	 * @param array<int,string> $applied_operations Operations already applied for the booking.
	 */
	public static function eligibility( string $operation, string $booking_state, string $provisioning_state, array $applied_operations ): string {
		$cancelled = in_array( 'cancel', $applied_operations, true );
		$refunded  = in_array( 'refund', $applied_operations, true );
		$revoked   = in_array( 'revoke', $applied_operations, true );
		if ( $refunded ) {
			return 'already_refunded';
		}
		if ( $cancelled ) {
			return 'already_cancelled';
		}
		if ( $revoked && 'revoke' !== $operation ) {
			return 'booking_revoked';
		}
		if ( 'cancel' === $operation ) {
			if ( 'released' === $booking_state ) {
				return 'already_cancelled';
			}
			if ( 'captured' === $booking_state ) {
				return 'booking_captured';
			}
			if ( 'reserved' !== $booking_state ) {
				return 'booking_not_cancellable';
			}
			return 'succeeded' === $provisioning_state ? 'booking_provisioned' : '';
		}
		if ( 'refund' === $operation ) {
			if ( 'reserved' === $booking_state ) {
				return 'booking_not_captured';
			}
			if ( 'released' === $booking_state ) {
				return 'booking_released';
			}
			if ( 'captured' !== $booking_state ) {
				return 'booking_not_refundable';
			}
			return 'succeeded' === $provisioning_state ? 'booking_provisioned' : '';
		}
		if ( 'revoke' === $operation ) {
			return 'succeeded' === $provisioning_state ? '' : 'booking_not_provisioned';
		}
		return 'invalid_operation';
	}

	/** Journal kind for one operation; only refund posts here. */
	public static function journalKind( string $operation ): string {
		return 'refund' === $operation ? 'refund' : '';
	}

	/**
	 * Balanced signed legs for a refund: the exact captured
	 * amount leaves revenue and returns to the owner wallet.
	 * Cancel legs belong to the Story 157 release and are
	 * never duplicated here.
	 *
	 * @return array<int,array{account:string,user_id:int,org_id:int,cents:int}>
	 */
	public static function legs( string $operation, int $wallet_user_id, int $amount_cents ): array {
		if ( 'refund' !== $operation ) {
			return array();
		}
		return array(
			array( 'account' => 'revenue', 'user_id' => 0, 'org_id' => 0, 'cents' => -$amount_cents ),
			array( 'account' => 'wallet:user', 'user_id' => $wallet_user_id, 'org_id' => 0, 'cents' => $amount_cents ),
		);
	}

	/** Booking state after one applied operation. */
	public static function stateAfter( string $operation ): string {
		return match ( $operation ) {
			'cancel' => 'cancelled',
			'refund' => 'refunded',
			'revoke' => 'revoked',
			default => '',
		};
	}

	/**
	 * The one safe view for every surface. Customer,
	 * partner, public, log and language-model output all
	 * use this allowlisted shape; there is no wider view.
	 *
	 * @param array<string,mixed> $result Action result.
	 * @return array{state:string,operation:string,booking_id:int,action_id:int,journal_id:int,amount_cents:int,booking_state:string,reference:string,reason:string}
	 */
	public static function publicView( array $result ): array {
		return array(
			'state'         => is_string( $result['state'] ?? null ) ? $result['state'] : 'failed',
			'operation'     => is_string( $result['operation'] ?? null )
				&& in_array( $result['operation'], self::OPERATIONS, true ) ? $result['operation'] : '',
			'booking_id'    => is_int( $result['booking_id'] ?? null ) ? $result['booking_id'] : 0,
			'action_id'     => is_int( $result['action_id'] ?? null ) ? $result['action_id'] : 0,
			'journal_id'    => is_int( $result['journal_id'] ?? null ) ? $result['journal_id'] : 0,
			'amount_cents'  => is_int( $result['amount_cents'] ?? null ) ? $result['amount_cents'] : 0,
			'booking_state' => is_string( $result['booking_state'] ?? null )
				&& in_array( $result['booking_state'], self::BOOKING_STATES, true ) ? $result['booking_state'] : '',
			'reference'     => is_string( $result['reference'] ?? null )
				&& 1 === preg_match( '/^fixture-ref-[0-9]{1,19}$/', $result['reference'] )
				? $result['reference'] : '',
			'reason'        => is_string( $result['reason'] ?? null )
				&& 1 === preg_match( '/^[a-z_]{0,32}$/', $result['reason'] )
				? $result['reason'] : '',
		);
	}

	/**
	 * Migration DDL for dbDelta: actions and audit tables.
	 * One applied action per booking and operation and one
	 * idempotency key are unique in the database, so
	 * concurrent actions cannot double-apply. Table names
	 * are code-derived; anything else fails closed.
	 *
	 * @return array<int,string> Empty when a table name is invalid.
	 */
	public static function createSql( string $actions_table, string $audit_table, string $charset_collate ): array {
		foreach ( array( $actions_table, $audit_table ) as $table ) {
			if ( 1 !== preg_match( '/^[A-Za-z0-9_]+$/', $table ) ) {
				return array();
			}
		}
		return array(
			"CREATE TABLE $actions_table ("
			. 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
			. 'booking_id BIGINT UNSIGNED NOT NULL, '
			. 'wallet_user_id BIGINT UNSIGNED NOT NULL, '
			. "operation VARCHAR(16) NOT NULL, "
			. 'idempotency_key VARCHAR(128) NOT NULL, '
			. 'payload_hash CHAR(64) NOT NULL, '
			. "state VARCHAR(16) NOT NULL DEFAULT 'claimed', "
			. 'journal_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'amount_cents BIGINT NOT NULL DEFAULT 0, '
			. "reference VARCHAR(64) NOT NULL DEFAULT '', "
			. "reason VARCHAR(32) NOT NULL DEFAULT '', "
			. 'created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, '
			. 'updated_at DATETIME NULL DEFAULT NULL, '
			. 'PRIMARY KEY (id), '
			. 'UNIQUE KEY idempotency_key (idempotency_key), '
			. 'UNIQUE KEY booking_operation (booking_id, operation), '
			. 'KEY wallet_created (wallet_user_id, id)'
			. ") $charset_collate;",
			"CREATE TABLE $audit_table ("
			. 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
			. 'action_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'booking_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'wallet_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'actor_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. "operation VARCHAR(16) NOT NULL DEFAULT '', "
			. "event VARCHAR(16) NOT NULL, "
			. 'amount_cents BIGINT NOT NULL DEFAULT 0, '
			. 'journal_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. "reason VARCHAR(32) NOT NULL DEFAULT '', "
			. "idempotency_key VARCHAR(128) NOT NULL DEFAULT '', "
			. 'created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, '
			. 'PRIMARY KEY (id), '
			. 'KEY booking_created (booking_id, id), '
			. 'KEY action_created (action_id, id)'
			. ") $charset_collate;",
		);
	}

	/**
	 * Downgrade DDL, audit first. Used by the proof on
	 * shadow tables only; no hooked code drops the real
	 * tables, so a rollback leaves them harmless and
	 * ignored.
	 *
	 * @return array<int,string> Empty when a table name is invalid.
	 */
	public static function dropSql( string $actions_table, string $audit_table ): array {
		foreach ( array( $actions_table, $audit_table ) as $table ) {
			if ( 1 !== preg_match( '/^[A-Za-z0-9_]+$/', $table ) ) {
				return array();
			}
		}
		return array(
			"DROP TABLE IF EXISTS $audit_table",
			"DROP TABLE IF EXISTS $actions_table",
		);
	}
}
