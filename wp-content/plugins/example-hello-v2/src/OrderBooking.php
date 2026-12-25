<?php
declare(strict_types=1);
namespace ChillyLean;
require_once __DIR__ . '/Result.php';

/**
 * Story 157: dry-run order and inventory booking core, pure.
 *
 * Reserve moves wallet money into a hold and inventory from
 * available to reserved in one transaction; capture moves the
 * hold to revenue and the quantity to sold; release returns
 * both. The WordPress layer owns transactions and row locks;
 * this class owns request validation, authorisation, journal
 * legs, state transitions, the idempotency payload hash,
 * quantity guards and DDL. No payment, provisioning or
 * supplier call exists here, and no catalogue fact is stored.
 */
final class OrderBooking {
	public const SCHEMA_VERSION = 1;

	/** Balance and single-amount cap in cents; past it is overflow. */
	public const MAX_CENTS = 1000000000000000;

	/** Single-operation quantity cap; past it is overflow. */
	public const MAX_QUANTITY = 1000000;

	/** Stored available-quantity cap per product. */
	public const MAX_INVENTORY = 1000000000;

	/** @var array<int,string> */
	public const OPERATIONS = array( 'stock', 'reserve', 'capture', 'release' );

	/** Booking states; captured and released are terminal. */
	/** @var array<int,string> */
	public const STATES = array( 'reserved', 'captured', 'released' );

	/** Roles that may book from their own wallet, never another. */
	/** @var array<int,string> */
	public const OWNER_ROLES = array( 'customer', 'chilly_reseller', 'chilly_affiliate', 'subscriber' );

	/**
	 * Validate one request before authorisation or any write.
	 * Amounts and quantities arrive untrusted: only a real
	 * integer passes, so float, string and bool values can
	 * never be coerced into cents or units on the way to
	 * storage. Capture and release take amount, product and
	 * quantity from the booking row, so the caller must send
	 * zero for them; stock sends no wallet, amount or booking.
	 *
	 * @return Result Ok carries the clean request array; err names the failure.
	 */
	public static function validateRequest( mixed $operation, mixed $wallet_user_id, mixed $product_id, mixed $quantity, mixed $amount_cents, mixed $currency, mixed $idempotency_key, mixed $booking_id ): Result {
		if ( ! is_string( $operation ) || ! in_array( $operation, self::OPERATIONS, true ) ) {
			return Result::err( 'invalid operation' );
		}
		if ( ! is_int( $wallet_user_id ) || ! is_int( $product_id )
			|| ! is_int( $quantity ) || ! is_int( $amount_cents )
			|| ! is_int( $booking_id ) ) {
			return Result::err( 'invalid amount' );
		}
		if ( 'USD' !== $currency ) {
			return Result::err( 'invalid currency' );
		}
		if ( ! is_string( $idempotency_key )
			|| 1 !== preg_match( '/^[A-Za-z0-9][A-Za-z0-9._:-]{7,127}$/', $idempotency_key ) ) {
			return Result::err( 'invalid idempotency key' );
		}
		if ( 'stock' === $operation ) {
			if ( 0 !== $wallet_user_id || $product_id <= 0
				|| 0 !== $amount_cents || 0 !== $booking_id ) {
				return Result::err( 'invalid stock request' );
			}
		} elseif ( 'reserve' === $operation ) {
			if ( $wallet_user_id <= 0 || $product_id <= 0 || 0 !== $booking_id ) {
				return Result::err( 'invalid reserve request' );
			}
			if ( $amount_cents <= 0 ) {
				return Result::err( 'invalid amount' );
			}
			if ( $amount_cents > self::MAX_CENTS ) {
				return Result::err( 'amount overflow' );
			}
		} else {
			if ( $wallet_user_id <= 0 || 0 !== $product_id
				|| 0 !== $quantity || 0 !== $amount_cents
				|| $booking_id <= 0 ) {
				return Result::err( 'invalid booking reference' );
			}
		}
		if ( 'stock' === $operation || 'reserve' === $operation ) {
			if ( $quantity <= 0 ) {
				return Result::err( 'invalid quantity' );
			}
			if ( $quantity > self::MAX_QUANTITY ) {
				return Result::err( 'quantity overflow' );
			}
		}
		return Result::ok(
			array(
				'operation'       => $operation,
				'wallet_user_id'  => $wallet_user_id,
				'product_id'      => $product_id,
				'quantity'        => $quantity,
				'amount_cents'    => $amount_cents,
				'currency'        => $currency,
				'idempotency_key' => $idempotency_key,
				'booking_id'      => $booking_id,
			)
		);
	}

	/**
	 * Service-boundary authorisation. Stock creates inventory,
	 * so it needs an administrator actor with the manage_options
	 * capability flag exactly true. Reserve, capture and release
	 * need the wallet owner in an owner role, or an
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
		if ( 'stock' === $operation ) {
			return $is_admin;
		}
		if ( $is_admin ) {
			return true;
		}
		return $actor_id === $wallet_user_id
			&& array() !== array_intersect( $actor_roles, self::OWNER_ROLES );
	}

	/**
	 * State machine: only a reserved booking can be captured or
	 * released. Captured and released are terminal, and an
	 * unknown stored state allows nothing.
	 */
	public static function transitionAllowed( string $from_state, string $operation ): bool {
		return 'reserved' === $from_state
			&& ( 'capture' === $operation || 'release' === $operation );
	}

	/** Booking state after one applied operation. */
	public static function stateAfter( string $operation ): string {
		return match ( $operation ) {
			'reserve' => 'reserved',
			'capture' => 'captured',
			'release' => 'released',
			default => '',
		};
	}

	/** Journal kind for one operation; stock posts no journal. */
	public static function journalKind( string $operation ): string {
		return match ( $operation ) {
			'reserve' => 'hold',
			'capture' => 'capture',
			'release' => 'release',
			default => '',
		};
	}

	/**
	 * Balanced signed legs for one operation. Reserve parks the
	 * amount in wallet:hold, capture settles the hold into
	 * revenue without touching available balance, and release
	 * returns the hold to the wallet.
	 *
	 * @return array<int,array{account:string,user_id:int,org_id:int,cents:int}>
	 */
	public static function legs( string $operation, int $wallet_user_id, int $amount_cents ): array {
		return match ( $operation ) {
			'reserve' => array(
				array( 'account' => 'wallet:user', 'user_id' => $wallet_user_id, 'org_id' => 0, 'cents' => -$amount_cents ),
				array( 'account' => 'wallet:hold', 'user_id' => $wallet_user_id, 'org_id' => 0, 'cents' => $amount_cents ),
			),
			'capture' => array(
				array( 'account' => 'wallet:hold', 'user_id' => $wallet_user_id, 'org_id' => 0, 'cents' => -$amount_cents ),
				array( 'account' => 'revenue', 'user_id' => 0, 'org_id' => 0, 'cents' => $amount_cents ),
			),
			'release' => array(
				array( 'account' => 'wallet:hold', 'user_id' => $wallet_user_id, 'org_id' => 0, 'cents' => -$amount_cents ),
				array( 'account' => 'wallet:user', 'user_id' => $wallet_user_id, 'org_id' => 0, 'cents' => $amount_cents ),
			),
			default => array(),
		};
	}

	/** Signed available-balance movement for one operation. */
	public static function availableDelta( string $operation, int $amount_cents ): int {
		return match ( $operation ) {
			'reserve' => -$amount_cents,
			'release' => $amount_cents,
			default => 0,
		};
	}

	/**
	 * Canonical payload hash stored on the claim, booking and
	 * journal: any change of operation, wallet, product,
	 * quantity, amount, currency or booking under one
	 * idempotency key is a mismatch.
	 *
	 * @param array{operation:string,wallet_user_id:int,product_id:int,quantity:int,amount_cents:int,currency:string,idempotency_key:string,booking_id:int} $request Clean request.
	 */
	public static function payloadHash( array $request ): string {
		return hash(
			'sha256',
			'booking|' . $request['operation'] . '|' . $request['wallet_user_id']
			. '|' . $request['product_id'] . '|' . $request['quantity']
			. '|' . $request['amount_cents'] . '|' . $request['currency']
			. '|' . $request['booking_id']
		);
	}

	/**
	 * Inventory guard under the inventory row lock. Reserve
	 * needs available quantity at least the quantity, capture
	 * and release need reserved quantity at least the quantity,
	 * and stock and release never pass the stored cap. A
	 * corrupt stored quantity fails closed.
	 *
	 * @return Result Ok true, or err oversell, overflow or invalid inventory.
	 */
	public static function inventoryAllows( string $operation, int $available, int $reserved, int $quantity ): Result {
		if ( $available < 0 || $reserved < 0 ) {
			return Result::err( 'invalid inventory' );
		}
		if ( 'reserve' === $operation ) {
			return $quantity <= $available
				? Result::ok( true )
				: Result::err( 'oversell' );
		}
		if ( 'capture' === $operation ) {
			return $quantity <= $reserved
				? Result::ok( true )
				: Result::err( 'invalid inventory' );
		}
		if ( 'release' === $operation ) {
			if ( $quantity > $reserved ) {
				return Result::err( 'invalid inventory' );
			}
			return $available <= self::MAX_INVENTORY - $quantity
				? Result::ok( true )
				: Result::err( 'overflow' );
		}
		if ( 'stock' === $operation ) {
			return $available <= self::MAX_INVENTORY - $quantity
				? Result::ok( true )
				: Result::err( 'overflow' );
		}
		return Result::err( 'invalid operation' );
	}

	/**
	 * Migration DDL for dbDelta: inventory, bookings, claims and
	 * audit tables. Table names are code-derived; anything else
	 * fails closed with no SQL, so a caller bug can never
	 * inject a name.
	 *
	 * @return array<int,string> Empty when a table name is invalid.
	 */
	public static function createSql( string $inventory_table, string $bookings_table, string $claims_table, string $audit_table, string $charset_collate ): array {
		foreach ( array( $inventory_table, $bookings_table, $claims_table, $audit_table ) as $table ) {
			if ( 1 !== preg_match( '/^[A-Za-z0-9_]+$/', $table ) ) {
				return array();
			}
		}
		return array(
			"CREATE TABLE $inventory_table ("
			. 'product_id BIGINT UNSIGNED NOT NULL, '
			. 'available_quantity BIGINT NOT NULL DEFAULT 0, '
			. 'reserved_quantity BIGINT NOT NULL DEFAULT 0, '
			. 'sold_quantity BIGINT NOT NULL DEFAULT 0, '
			. 'PRIMARY KEY (product_id)'
			. ") $charset_collate;",
			"CREATE TABLE $bookings_table ("
			. 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
			. 'idempotency_key VARCHAR(128) NOT NULL, '
			. 'payload_hash CHAR(64) NOT NULL, '
			. 'wallet_user_id BIGINT UNSIGNED NOT NULL, '
			. 'product_id BIGINT UNSIGNED NOT NULL, '
			. 'quantity BIGINT NOT NULL, '
			. 'amount_cents BIGINT NOT NULL, '
			. 'currency CHAR(3) NOT NULL, '
			. "state VARCHAR(16) NOT NULL DEFAULT 'reserved', "
			. 'hold_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'reserve_journal_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'capture_journal_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'release_journal_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, '
			. 'updated_at DATETIME NULL DEFAULT NULL, '
			. 'PRIMARY KEY (id), '
			. 'UNIQUE KEY idempotency_key (idempotency_key), '
			. 'KEY wallet_state (wallet_user_id, state), '
			. 'KEY product_state (product_id, state)'
			. ") $charset_collate;",
			"CREATE TABLE $claims_table ("
			. 'idempotency_key VARCHAR(128) NOT NULL, '
			. 'payload_hash CHAR(64) NOT NULL, '
			. 'operation VARCHAR(16) NOT NULL, '
			. 'wallet_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'product_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'booking_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'journal_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, '
			. 'PRIMARY KEY (idempotency_key)'
			. ") $charset_collate;",
			"CREATE TABLE $audit_table ("
			. 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
			. 'booking_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'wallet_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'actor_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'operation VARCHAR(16) NOT NULL, '
			. 'product_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'quantity BIGINT NOT NULL DEFAULT 0, '
			. 'amount_cents BIGINT NOT NULL DEFAULT 0, '
			. 'currency CHAR(3) NOT NULL DEFAULT \'\', '
			. 'state VARCHAR(16) NOT NULL, '
			. 'journal_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'hold_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'idempotency_key VARCHAR(128) NOT NULL DEFAULT \'\', '
			. 'created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, '
			. 'PRIMARY KEY (id), '
			. 'KEY wallet_created (wallet_user_id, id), '
			. 'KEY booking_created (booking_id, id), '
			. 'KEY idempotency_key (idempotency_key)'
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
	public static function dropSql( string $inventory_table, string $bookings_table, string $claims_table, string $audit_table ): array {
		foreach ( array( $inventory_table, $bookings_table, $claims_table, $audit_table ) as $table ) {
			if ( 1 !== preg_match( '/^[A-Za-z0-9_]+$/', $table ) ) {
				return array();
			}
		}
		return array(
			"DROP TABLE IF EXISTS $audit_table",
			"DROP TABLE IF EXISTS $claims_table",
			"DROP TABLE IF EXISTS $bookings_table",
			"DROP TABLE IF EXISTS $inventory_table",
		);
	}
}
