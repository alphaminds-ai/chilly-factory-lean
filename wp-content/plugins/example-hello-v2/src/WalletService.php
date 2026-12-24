<?php
declare(strict_types=1);
namespace ChillyLean;
require_once __DIR__ . '/Result.php';

/**
 * Story 156: wallet service core, pure and dry-run.
 *
 * One USD prepaid wallet per user. Available balance lives in
 * chilly_wallets.balance_cents; held money moves to the
 * wallet:hold journal account until release. Every operation is
 * integer cents, one balanced double-entry journal, and the
 * WordPress layer writes balance, journal, hold, old-ledger
 * mirror and audit in one transaction under the wallet row lock.
 * This class owns request validation, authorisation, journal
 * legs, the idempotency payload hash, balance guards and DDL.
 * No payment, payout or provisioning call exists here.
 */
final class WalletService {
	public const SCHEMA_VERSION = 1;

	/** Balance and single-amount cap in cents; past it is overflow. */
	public const MAX_CENTS = 1000000000000000;

	/** @var array<int,string> */
	public const OPERATIONS = array( 'credit', 'debit', 'hold', 'release', 'refund' );

	/** Roles that may spend from their own wallet, never another. */
	/** @var array<int,string> */
	public const OWNER_ROLES = array( 'customer', 'chilly_reseller', 'chilly_affiliate', 'subscriber' );

	/**
	 * Validate one request before authorisation or any write.
	 * Amounts arrive untrusted: only a real integer passes, so
	 * float, string and bool amounts can never be coerced into
	 * cents on the way to storage.
	 *
	 * @return Result Ok carries the clean request array; err names the failure.
	 */
	public static function validateRequest( mixed $operation, mixed $wallet_user_id, mixed $amount_cents, mixed $currency, mixed $idempotency_key, mixed $hold_id, mixed $reference_journal_id ): Result {
		if ( ! is_string( $operation ) || ! in_array( $operation, self::OPERATIONS, true ) ) {
			return Result::err( 'invalid operation' );
		}
		if ( ! is_int( $wallet_user_id ) || $wallet_user_id <= 0 ) {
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
		if ( ! is_int( $hold_id ) || $hold_id < 0
			|| ( 'release' === $operation ) !== ( $hold_id > 0 ) ) {
			return Result::err( 'invalid hold reference' );
		}
		if ( ! is_int( $reference_journal_id ) || $reference_journal_id < 0
			|| ( 'refund' === $operation ) !== ( $reference_journal_id > 0 ) ) {
			return Result::err( 'invalid refund reference' );
		}
		return Result::ok(
			array(
				'operation'            => $operation,
				'wallet_user_id'       => $wallet_user_id,
				'amount_cents'         => $amount_cents,
				'currency'             => $currency,
				'idempotency_key'      => $idempotency_key,
				'hold_id'              => $hold_id,
				'reference_journal_id' => $reference_journal_id,
			)
		);
	}

	/**
	 * Service-boundary authorisation. Credit and refund create
	 * wallet value, so they need an administrator actor with the
	 * manage_options capability flag exactly true. Debit, hold
	 * and release need the wallet owner in an owner role, or an
	 * administrator. Malformed actor data is never authorised.
	 */
	public static function authorize( mixed $actor_id, mixed $actor_roles, mixed $can_manage, string $operation, int $wallet_user_id ): bool {
		if ( ! is_int( $actor_id ) || $actor_id <= 0 || ! is_array( $actor_roles ) ) {
			return false;
		}
		foreach ( $actor_roles as $role ) {
			if ( ! is_string( $role ) ) {
				return false;
			}
		}
		$is_admin = true === $can_manage;
		if ( 'credit' === $operation || 'refund' === $operation ) {
			return $is_admin;
		}
		if ( $is_admin ) {
			return true;
		}
		return $actor_id === $wallet_user_id
			&& array() !== array_intersect( $actor_roles, self::OWNER_ROLES );
	}

	/** Journal kind for one operation; credit posts as topup. */
	public static function journalKind( string $operation ): string {
		return match ( $operation ) {
			'credit' => 'topup',
			'debit', 'hold', 'release', 'refund' => $operation,
			default => '',
		};
	}

	/**
	 * Balanced signed legs for one operation. The wallet:user leg
	 * is the available-balance movement; hold parks the amount in
	 * wallet:hold for the same user until release moves it back.
	 *
	 * @return array<int,array{account:string,user_id:int,org_id:int,cents:int}>
	 */
	public static function legs( string $operation, int $wallet_user_id, int $amount_cents ): array {
		$wallet = array(
			'account' => 'wallet:user',
			'user_id' => $wallet_user_id,
			'org_id'  => 0,
			'cents'   => self::availableDelta( $operation, $amount_cents ),
		);
		$counter_account = match ( $operation ) {
			'credit' => 'payment_clearing',
			'hold', 'release' => 'wallet:hold',
			default => 'revenue',
		};
		$counter_user = ( 'hold' === $operation || 'release' === $operation ) ? $wallet_user_id : 0;
		return array(
			$wallet,
			array(
				'account' => $counter_account,
				'user_id' => $counter_user,
				'org_id'  => 0,
				'cents'   => -self::availableDelta( $operation, $amount_cents ),
			),
		);
	}

	/** Signed available-balance movement for one operation. */
	public static function availableDelta( string $operation, int $amount_cents ): int {
		return match ( $operation ) {
			'credit', 'release', 'refund' => $amount_cents,
			'debit', 'hold' => -$amount_cents,
			default => 0,
		};
	}

	/**
	 * Canonical payload hash stored on the journal: any change of
	 * operation, wallet, amount, currency, hold or refund
	 * reference under one idempotency key is a mismatch.
	 *
	 * @param array{operation:string,wallet_user_id:int,amount_cents:int,currency:string,idempotency_key:string,hold_id:int,reference_journal_id:int} $request Clean request.
	 */
	public static function payloadHash( array $request ): string {
		return hash(
			'sha256',
			'wallet|' . $request['operation'] . '|' . $request['wallet_user_id']
			. '|' . $request['amount_cents'] . '|' . $request['currency']
			. '|' . $request['hold_id'] . '|' . $request['reference_journal_id']
		);
	}

	/**
	 * Balance guard under the wallet row lock. Debit and hold
	 * never take available balance below zero; credit, release
	 * and refund never pass the cap. A corrupt stored balance
	 * fails closed instead of being repaired silently.
	 *
	 * @return Result Ok true, or err insufficient, overflow or invalid balance.
	 */
	public static function balanceAllows( string $operation, int $balance_cents, int $amount_cents ): Result {
		if ( $balance_cents < 0 ) {
			return Result::err( 'invalid balance' );
		}
		if ( 'debit' === $operation || 'hold' === $operation ) {
			return $amount_cents <= $balance_cents
				? Result::ok( true )
				: Result::err( 'insufficient' );
		}
		return $balance_cents <= self::MAX_CENTS - $amount_cents
			? Result::ok( true )
			: Result::err( 'overflow' );
	}

	/**
	 * Migration DDL for dbDelta: holds and audit tables. Table
	 * names are code-derived; anything else fails closed with no
	 * SQL, so a caller bug can never inject a name.
	 *
	 * @return array<int,string> Empty when a table name is invalid.
	 */
	public static function createSql( string $holds_table, string $audit_table, string $charset_collate ): array {
		if ( 1 !== preg_match( '/^[A-Za-z0-9_]+$/', $holds_table )
			|| 1 !== preg_match( '/^[A-Za-z0-9_]+$/', $audit_table ) ) {
			return array();
		}
		return array(
			"CREATE TABLE $holds_table ("
			. 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
			. 'wallet_user_id BIGINT UNSIGNED NOT NULL, '
			. 'amount_cents BIGINT NOT NULL, '
			. 'currency CHAR(3) NOT NULL, '
			. "state VARCHAR(16) NOT NULL DEFAULT 'held', "
			. 'hold_journal_id BIGINT UNSIGNED NOT NULL, '
			. 'release_journal_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, '
			. 'released_at DATETIME NULL DEFAULT NULL, '
			. 'PRIMARY KEY (id), '
			. 'UNIQUE KEY hold_journal_id (hold_journal_id), '
			. 'KEY release_journal_id (release_journal_id), '
			. 'KEY wallet_state (wallet_user_id, state)'
			. ") $charset_collate;",
			"CREATE TABLE $audit_table ("
			. 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
			. 'wallet_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'actor_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'operation VARCHAR(16) NOT NULL, '
			. 'amount_cents BIGINT NOT NULL DEFAULT 0, '
			. 'currency CHAR(3) NOT NULL DEFAULT \'\', '
			. 'state VARCHAR(16) NOT NULL, '
			. 'journal_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'hold_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'reference_journal_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'idempotency_key VARCHAR(128) NOT NULL DEFAULT \'\', '
			. 'created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, '
			. 'PRIMARY KEY (id), '
			. 'KEY wallet_created (wallet_user_id, id), '
			. 'KEY idempotency_key (idempotency_key), '
			. 'KEY refund_reference (reference_journal_id, state)'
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
	public static function dropSql( string $holds_table, string $audit_table ): array {
		if ( 1 !== preg_match( '/^[A-Za-z0-9_]+$/', $holds_table )
			|| 1 !== preg_match( '/^[A-Za-z0-9_]+$/', $audit_table ) ) {
			return array();
		}
		return array(
			"DROP TABLE IF EXISTS $audit_table",
			"DROP TABLE IF EXISTS $holds_table",
		);
	}
}
