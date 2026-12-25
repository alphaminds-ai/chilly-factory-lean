<?php
declare(strict_types=1);
namespace ChillyLean;
require_once __DIR__ . '/Result.php';

/**
 * Story 155: double-entry ledger core, pure and dry-run.
 *
 * A journal is two or more signed integer-cent legs summing to
 * exactly zero. No floats, no update, no delete: correction is a
 * new reversal journal. The WordPress layer owns transactions;
 * this class owns validation, the canonical payload hash used
 * for idempotency mismatch detection, and the migration DDL.
 */
final class DoubleEntryLedger {
	public const SCHEMA_VERSION = 1;

	/** @var array<int,string> */
	public const KINDS = array( 'topup', 'debit', 'refund', 'commission', 'correction', 'adjustment', 'hold', 'release', 'capture' );

	/** @var array<int,string> */
	public const ACCOUNTS = array(
		'wallet:user',
		'wallet:org',
		'wallet:hold',
		'payment_clearing',
		'revenue',
		'supplier_payable',
		'affiliate_payable',
		'correction',
	);

	/**
	 * Validate one journal before any database write.
	 *
	 * Legs arrive untrusted: presence and exact types are checked
	 * before any arithmetic, so a float or missing cents value can
	 * never be truncated or treated as zero on the way to storage.
	 *
	 * @param array<int,mixed> $legs Signed legs, shape enforced here.
	 * @return Result Ok carries total positive cents; err names the failure.
	 */
	public static function validate( string $kind, string $currency, array $legs, string $idempotency_key ): Result {
		if ( ! in_array( $kind, self::KINDS, true ) ) {
			return Result::err( 'invalid journal kind' );
		}
		if ( 1 !== preg_match( '/^[A-Z]{3}$/', $currency ) ) {
			return Result::err( 'invalid currency' );
		}
		if ( 1 !== preg_match( '/^[A-Za-z0-9][A-Za-z0-9._:-]{7,127}$/', $idempotency_key ) ) {
			return Result::err( 'invalid idempotency key' );
		}
		if ( count( $legs ) < 2 || count( $legs ) > 100 ) {
			return Result::err( 'journal needs two to one hundred legs' );
		}
		$sum      = 0;
		$positive = 0;
		foreach ( $legs as $leg ) {
			if ( ! is_array( $leg ) ) {
				return Result::err( 'invalid leg fields' );
			}
			if ( ! isset( $leg['account'], $leg['user_id'], $leg['org_id'], $leg['cents'] )
				|| ! is_string( $leg['account'] )
				|| ! is_int( $leg['user_id'] )
				|| ! is_int( $leg['org_id'] )
				|| ! is_int( $leg['cents'] ) ) {
				return Result::err( 'invalid leg fields' );
			}
			if ( ! in_array( $leg['account'], self::ACCOUNTS, true ) ) {
				return Result::err( 'invalid leg account' );
			}
			if ( $leg['user_id'] < 0 || $leg['org_id'] < 0 ) {
				return Result::err( 'invalid leg owner' );
			}
			if ( 0 === $leg['cents'] || $leg['cents'] > 1000000000000000 || $leg['cents'] < -1000000000000000 ) {
				return Result::err( 'leg cents out of range' );
			}
			$sum += $leg['cents'];
			if ( $leg['cents'] > 0 ) {
				$positive += $leg['cents'];
			}
		}
		if ( 0 !== $sum ) {
			return Result::err( 'journal legs do not balance' );
		}
		return Result::ok( $positive );
	}

	/**
	 * Canonical payload hash: kind, currency and legs sorted, so
	 * leg order never changes identity but any amount, user,
	 * organisation, account or currency change does.
	 *
	 * @param array<int,array{account:string,user_id:int,org_id:int,cents:int}> $legs Signed legs.
	 */
	public static function payloadHash( string $kind, string $currency, array $legs, int $reverses_journal_id ): string {
		$parts = array();
		foreach ( $legs as $leg ) {
			$parts[] = $leg['account'] . ':' . $leg['user_id'] . ':' . $leg['org_id'] . ':' . $leg['cents'];
		}
		sort( $parts, SORT_STRING );
		return hash( 'sha256', $kind . '|' . $currency . '|' . $reverses_journal_id . '|' . implode( ';', $parts ) );
	}

	/**
	 * Negated legs for a correction journal; original untouched.
	 *
	 * @param array<int,array{account:string,user_id:int,org_id:int,cents:int}> $legs Signed legs.
	 * @return array<int,array{account:string,user_id:int,org_id:int,cents:int}>
	 */
	public static function reversalLegs( array $legs ): array {
		$out = array();
		foreach ( $legs as $leg ) {
			$leg['cents'] = -$leg['cents'];
			$out[]        = $leg;
		}
		return $out;
	}

	/**
	 * True only when the proposed legs are the exact negated
	 * multiset of the original legs: same accounts, owners and
	 * counts, every cents value negated. Order does not matter,
	 * any other difference does.
	 *
	 * @param array<int,array{account:string,user_id:int,org_id:int,cents:int}> $legs Proposed correction legs.
	 * @param array<int,array{account:string,user_id:int,org_id:int,cents:int}> $original_legs Original journal legs.
	 */
	public static function negatesLegs( array $legs, array $original_legs ): bool {
		if ( count( $legs ) !== count( $original_legs ) ) {
			return false;
		}
		$proposed = array();
		foreach ( $legs as $leg ) {
			$proposed[] = $leg['account'] . ':' . $leg['user_id'] . ':' . $leg['org_id'] . ':' . $leg['cents'];
		}
		$negated = array();
		foreach ( $original_legs as $leg ) {
			$negated[] = $leg['account'] . ':' . $leg['user_id'] . ':' . $leg['org_id'] . ':' . ( -$leg['cents'] );
		}
		sort( $proposed, SORT_STRING );
		sort( $negated, SORT_STRING );
		return $proposed === $negated;
	}

	/**
	 * Migration DDL for dbDelta. Table names are code-derived
	 * (prefix plus fixed suffix); anything else fails closed
	 * with no SQL, so a caller bug can never inject a name.
	 *
	 * @return array<int,string> Empty when a table name is invalid.
	 */
	public static function createSql( string $journals_table, string $legs_table, string $charset_collate ): array {
		if ( 1 !== preg_match( '/^[A-Za-z0-9_]+$/', $journals_table )
			|| 1 !== preg_match( '/^[A-Za-z0-9_]+$/', $legs_table ) ) {
			return array();
		}
		return array(
			"CREATE TABLE $journals_table ("
			. 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
			. 'idempotency_key VARCHAR(128) NOT NULL, '
			. 'payload_hash CHAR(64) NOT NULL, '
			. 'kind VARCHAR(32) NOT NULL, '
			. 'currency CHAR(3) NOT NULL, '
			. 'total_cents BIGINT NOT NULL, '
			. 'reverses_journal_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, '
			. 'PRIMARY KEY (id), '
			. 'UNIQUE KEY idempotency_key (idempotency_key), '
			. 'KEY reverses_journal_id (reverses_journal_id)'
			. ") $charset_collate;",
			"CREATE TABLE $legs_table ("
			. 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
			. 'journal_id BIGINT UNSIGNED NOT NULL, '
			. 'account VARCHAR(64) NOT NULL, '
			. 'user_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'org_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'cents BIGINT NOT NULL, '
			. 'PRIMARY KEY (id), '
			. 'KEY journal_id (journal_id), '
			. 'KEY account_user (account, user_id), '
			. 'KEY account_org (account, org_id)'
			. ") $charset_collate;",
		);
	}

	/**
	 * Downgrade DDL, legs first. Used by the proof on shadow
	 * tables only; no hooked code drops the real tables, so a
	 * code rollback leaves them harmless and ignored.
	 *
	 * @return array<int,string> Empty when a table name is invalid.
	 */
	public static function dropSql( string $journals_table, string $legs_table ): array {
		if ( 1 !== preg_match( '/^[A-Za-z0-9_]+$/', $journals_table )
			|| 1 !== preg_match( '/^[A-Za-z0-9_]+$/', $legs_table ) ) {
			return array();
		}
		return array(
			"DROP TABLE IF EXISTS $legs_table",
			"DROP TABLE IF EXISTS $journals_table",
		);
	}
}
