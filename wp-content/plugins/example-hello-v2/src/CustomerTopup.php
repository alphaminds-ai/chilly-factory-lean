<?php
declare(strict_types=1);
namespace ChillyLean;
require_once __DIR__ . '/Result.php';
require_once __DIR__ . '/WalletService.php';

/**
 * Story 168: customer usage summary and top-up request core, pure.
 *
 * A top-up request is not money: creating one credits
 * nothing. Only an administrator approval moves a request
 * from pending through approving to approved, and the
 * WordPress layer performs the actual wallet credit through
 * the Story 156 wallet service under a deterministic
 * idempotency key, so an approval can credit exactly once.
 * A pending request may be cancelled by its owner (or an
 * administrator) and expires seven days after creation; an
 * expired pending request can never be approved. This class
 * owns request validation, authorisation, the payload hash,
 * expiry, the allowlisted request view and DDL. No payment,
 * payout, provisioning or supplier call exists here.
 */
final class CustomerTopup {
	public const SCHEMA_VERSION = 1;

	/** Per-request cap in cents: USD 10,000 per request. */
	public const MAX_CENTS = 1000000;

	/** Days a pending request stays approvable. */
	public const EXPIRY_DAYS = 7;

	/** Top-up request states; approved, cancelled and expired are terminal. */
	/** @var array<int,string> */
	public const STATES = array( 'pending', 'approving', 'approved', 'cancelled', 'expired' );

	/**
	 * Validate one create request before authorisation or any
	 * write. Amounts arrive untrusted: only a real integer
	 * passes, so float, string and bool amounts can never be
	 * coerced into cents on the way to storage.
	 *
	 * @return Result Ok carries the clean request array; err names the failure.
	 */
	public static function validateCreate( mixed $owner_id, mixed $amount_cents, mixed $currency, mixed $idempotency_key ): Result {
		if ( ! is_int( $owner_id ) || $owner_id <= 0 ) {
			return Result::err( 'invalid wallet user' );
		}
		if ( ! is_int( $amount_cents ) || $amount_cents <= 0 ) {
			return Result::err( 'invalid amount' );
		}
		if ( $amount_cents > self::MAX_CENTS ) {
			return Result::err( 'amount overflow' );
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
				'wallet_user_id'  => $owner_id,
				'amount_cents'    => $amount_cents,
				'currency'        => $currency,
				'idempotency_key' => $idempotency_key,
			)
		);
	}

	/** Administrator check shared by every authorisation rule. */
	private static function isAdmin( mixed $actor_id, mixed $actor_roles, mixed $can_manage ): bool {
		if ( ! is_int( $actor_id ) || $actor_id <= 0 || true !== $can_manage || ! is_array( $actor_roles ) ) {
			return false;
		}
		foreach ( $actor_roles as $role ) {
			if ( ! is_string( $role ) ) {
				return false;
			}
		}
		return in_array( 'administrator', $actor_roles, true );
	}

	/** Owner check: the actor is the wallet owner in an owner role. */
	private static function isOwner( mixed $actor_id, mixed $actor_roles, mixed $owner_id ): bool {
		if ( ! is_int( $actor_id ) || $actor_id <= 0 || ! is_int( $owner_id ) || $owner_id <= 0
			|| ! is_array( $actor_roles ) ) {
			return false;
		}
		foreach ( $actor_roles as $role ) {
			if ( ! is_string( $role ) ) {
				return false;
			}
		}
		return $actor_id === $owner_id
			&& array() !== array_intersect( $actor_roles, WalletService::OWNER_ROLES );
	}

	/**
	 * Summary authorisation: an administrator, or the wallet
	 * owner themself in an owner role. Anyone else, and every
	 * malformed actor, is forbidden.
	 */
	public static function authorizeSummary( mixed $actor_id, mixed $actor_roles, mixed $can_manage, mixed $owner_id ): bool {
		return self::isAdmin( $actor_id, $actor_roles, $can_manage )
			|| self::isOwner( $actor_id, $actor_roles, $owner_id );
	}

	/**
	 * Approval authorisation: administrator only, with the
	 * manage_options capability flag exactly true. The owner
	 * can never approve their own top-up.
	 */
	public static function authorizeApprove( mixed $actor_id, mixed $actor_roles, mixed $can_manage ): bool {
		return self::isAdmin( $actor_id, $actor_roles, $can_manage );
	}

	/**
	 * Cancel authorisation: the owner themself in an owner
	 * role, or an administrator. Anyone else is forbidden.
	 */
	public static function authorizeCancel( mixed $actor_id, mixed $actor_roles, mixed $can_manage, mixed $owner_id ): bool {
		return self::isAdmin( $actor_id, $actor_roles, $can_manage )
			|| self::isOwner( $actor_id, $actor_roles, $owner_id );
	}

	/**
	 * Canonical payload hash stored on the request: any change
	 * of owner, amount or currency under one idempotency key
	 * is a mismatch.
	 */
	public static function payloadHash( int $owner_id, int $amount_cents, string $currency ): string {
		return hash(
			'sha256',
			'topup|' . $owner_id . '|' . $amount_cents . '|' . $currency
		);
	}

	/**
	 * Expiry check on stored timestamps in the exact
	 * Y-m-d H:i:s shape: a request is expired when the
	 * current time has reached its expiry time. A malformed
	 * timestamp is never treated as expired here; the stored
	 * shape is enforced on write.
	 */
	public static function isExpired( string $expires_at, string $now ): bool {
		$shape = '/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/';
		if ( 1 !== preg_match( $shape, $expires_at ) || 1 !== preg_match( $shape, $now ) ) {
			return false;
		}
		return strcmp( $now, $expires_at ) >= 0;
	}

	/** One stored timestamp, kept only in the exact stored shape. */
	private static function timestamp( mixed $value ): string {
		return is_string( $value ) && 1 === preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/', $value )
			? $value : '';
	}

	/**
	 * The one safe request view. Only the allowlisted fields
	 * are copied out, each re-validated: an unknown stored
	 * state yields an empty state, and the payload hash, any
	 * secret, cost, activation data or email can never reach
	 * a surface through this view because they are never
	 * copied.
	 *
	 * @param array<string,mixed> $row Stored request row.
	 * @return array{id:int,wallet_user_id:int,amount_cents:int,currency:string,state:string,journal_id:int,idempotency_key:string,created_at:string,updated_at:string,expires_at:string}
	 */
	public static function requestView( array $row ): array {
		return array(
			'id'              => is_int( $row['id'] ?? null ) && $row['id'] > 0 ? $row['id'] : 0,
			'wallet_user_id'  => is_int( $row['wallet_user_id'] ?? null ) && $row['wallet_user_id'] > 0 ? $row['wallet_user_id'] : 0,
			'amount_cents'    => is_int( $row['amount_cents'] ?? null ) && $row['amount_cents'] >= 0 ? $row['amount_cents'] : 0,
			'currency'        => 'USD' === ( $row['currency'] ?? null ) ? 'USD' : '',
			'state'           => is_string( $row['state'] ?? null ) && in_array( $row['state'], self::STATES, true )
				? $row['state'] : '',
			'journal_id'      => is_int( $row['journal_id'] ?? null ) && $row['journal_id'] >= 0 ? $row['journal_id'] : 0,
			'idempotency_key' => is_string( $row['idempotency_key'] ?? null ) ? $row['idempotency_key'] : '',
			'created_at'      => self::timestamp( $row['created_at'] ?? null ),
			'updated_at'      => self::timestamp( $row['updated_at'] ?? null ),
			'expires_at'      => self::timestamp( $row['expires_at'] ?? null ),
		);
	}

	/**
	 * Migration DDL for dbDelta: the requests table and this
	 * story's own append-only audit table. Table names are
	 * code-derived; anything else fails closed with no SQL.
	 *
	 * @return array<int,string> Empty when a table name is invalid.
	 */
	public static function createSql( string $requests_table, string $audit_table, string $charset_collate ): array {
		if ( 1 !== preg_match( '/^[A-Za-z0-9_]+$/', $requests_table )
			|| 1 !== preg_match( '/^[A-Za-z0-9_]+$/', $audit_table ) ) {
			return array();
		}
		return array(
			"CREATE TABLE $requests_table ("
			. 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
			. 'wallet_user_id BIGINT UNSIGNED NOT NULL, '
			. 'amount_cents BIGINT NOT NULL, '
			. 'currency CHAR(3) NOT NULL, '
			. "state VARCHAR(16) NOT NULL DEFAULT 'pending', "
			. 'idempotency_key VARCHAR(128) NOT NULL, '
			. 'payload_hash CHAR(64) NOT NULL, '
			. 'journal_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'expires_at DATETIME NOT NULL, '
			. 'created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, '
			. 'updated_at DATETIME NULL DEFAULT NULL, '
			. 'PRIMARY KEY (id), '
			. 'UNIQUE KEY idempotency_key (idempotency_key), '
			. 'KEY wallet_state (wallet_user_id, state)'
			. ") $charset_collate;",
			"CREATE TABLE $audit_table ("
			. 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
			. 'wallet_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'actor_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'operation VARCHAR(16) NOT NULL, '
			. 'amount_cents BIGINT NOT NULL DEFAULT 0, '
			. 'state VARCHAR(16) NOT NULL, '
			. 'request_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'journal_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'idempotency_key VARCHAR(128) NOT NULL DEFAULT \'\', '
			. 'created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, '
			. 'PRIMARY KEY (id), '
			. 'KEY wallet_created (wallet_user_id, id)'
			. ") $charset_collate;",
		);
	}

	/**
	 * Downgrade DDL, audit first. Used by the proof on shadow
	 * tables only; no hooked code drops the real tables, so a
	 * code rollback leaves them harmless and ignored.
	 *
	 * @return array<int,string> Empty when a table name is invalid.
	 */
	public static function dropSql( string $requests_table, string $audit_table ): array {
		if ( 1 !== preg_match( '/^[A-Za-z0-9_]+$/', $requests_table )
			|| 1 !== preg_match( '/^[A-Za-z0-9_]+$/', $audit_table ) ) {
			return array();
		}
		return array(
			"DROP TABLE IF EXISTS $audit_table",
			"DROP TABLE IF EXISTS $requests_table",
		);
	}
}
