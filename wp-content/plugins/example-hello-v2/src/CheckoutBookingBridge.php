<?php
declare(strict_types=1);
namespace ChillyLean;
require_once __DIR__ . '/Result.php';
require_once __DIR__ . '/OrderBooking.php';

/**
 * Story 166: checkout-to-booking bridge core, pure, dry-run.
 *
 * The bridge is the one place a WooCommerce order becomes a
 * Story 157 booking. Price is derived only from a published
 * product snapshot taken at bridge time, quantity is capped,
 * currency is USD only, and the total is recomputed here as
 * unit price times quantity; the order total is only ever
 * compared against that recomputed total, never trusted.
 * Holds, captures, cancels and refunds are delegated to the
 * Story 157 booking service and the Story 165 refund, cancel
 * and revoke service under deterministic per-order keys, so
 * this story writes no balance and no journal itself and
 * calls no supplier. The WordPress layer owns the product
 * read, transactions and row locks; this class owns request
 * and snapshot validation, the state mapping, the payload
 * hash, allowlist redaction and DDL.
 *
 * Redaction is by allowlist: a result view carries only the
 * fixed bridge fields below, so secret, cost and activation
 * fields can never reach a stored record, log, customer,
 * partner, public or language-model surface through this
 * story.
 */
final class CheckoutBookingBridge {
	public const SCHEMA_VERSION = 1;

	/** Bounded quantity cap per bridged order; past it is refused. */
	public const MAX_QUANTITY = 10;

	/** The only currency the bridge accepts, product or order. */
	public const CURRENCY = 'USD';

	/** WooCommerce order states the bridge maps, nothing else. */
	/** @var array<int,string> */
	public const ORDER_STATES = array( 'pending', 'paid-fixture', 'cancelled', 'refunded' );

	/** Bridge actions derived from order states. */
	/** @var array<int,string> */
	public const ACTIONS = array( 'hold', 'capture', 'cancel', 'refund' );

	/** Booking states a bridge result may report. */
	/** @var array<int,string> */
	public const BOOKING_STATES = array( 'reserved', 'captured', 'released', 'cancelled', 'refunded' );

	/**
	 * Convert a WooCommerce decimal price string (or a whole
	 * integer) to integer cents. Anything with more than two
	 * decimal places, a sign, a thousands separator or a
	 * non-numeric shape is not a price and returns null, so a
	 * malformed stored price fails closed instead of being
	 * coerced.
	 */
	public static function priceCentsFromDecimal( mixed $price ): ?int {
		if ( is_int( $price ) ) {
			return $price >= 0 && $price <= intdiv( OrderBooking::MAX_CENTS, 100 )
				? $price * 100 : null;
		}
		if ( ! is_string( $price ) || 1 !== preg_match( '/^\d+(\.\d{1,2})?$/', $price ) ) {
			return null;
		}
		$parts = explode( '.', $price );
		$whole = ltrim( $parts[0], '0' );
		if ( strlen( $whole ) > 13 ) {
			return null;
		}
		$cents = ( '' === $whole ? 0 : (int) $whole ) * 100
			+ ( isset( $parts[1] ) ? (int) str_pad( $parts[1], 2, '0' ) : 0 );
		return $cents <= OrderBooking::MAX_CENTS ? $cents : null;
	}

	/**
	 * Validate the product snapshot the WordPress layer read
	 * from the real WooCommerce product at bridge time. Only
	 * a published product with a positive integer-cent USD
	 * price may bridge; draft, unpublished, trashed and
	 * unknown products are refused before any booking, hold
	 * or journal can exist.
	 *
	 * @return Result Ok carries the clean snapshot array; err names the failure.
	 */
	public static function validateProductSnapshot( mixed $snapshot ): Result {
		if ( ! is_array( $snapshot ) ) {
			return Result::err( 'invalid product' );
		}
		$product_id  = $snapshot['product_id'] ?? null;
		$status      = $snapshot['status'] ?? null;
		$currency    = $snapshot['currency'] ?? null;
		$price_cents = $snapshot['price_cents'] ?? null;
		if ( ! is_int( $product_id ) || $product_id <= 0 || ! is_string( $status ) ) {
			return Result::err( 'invalid product' );
		}
		if ( 'publish' !== $status ) {
			return Result::err( 'product_not_published' );
		}
		if ( self::CURRENCY !== $currency ) {
			return Result::err( 'invalid currency' );
		}
		if ( ! is_int( $price_cents ) || $price_cents <= 0 ) {
			return Result::err( 'invalid price' );
		}
		if ( $price_cents > OrderBooking::MAX_CENTS ) {
			return Result::err( 'amount overflow' );
		}
		return Result::ok(
			array(
				'product_id'  => $product_id,
				'status'      => $status,
				'currency'    => $currency,
				'price_cents' => $price_cents,
			)
		);
	}

	/**
	 * Validate one bridge request before authorisation or
	 * any write. Ids, quantity and the order total arrive
	 * untrusted: only a real integer passes. Quantity is
	 * bounded by MAX_QUANTITY. The order total is validated
	 * as a shape only; its value is checked against the
	 * recomputed total by the WordPress layer.
	 *
	 * @return Result Ok carries the clean request array; err names the failure.
	 */
	public static function validateRequest( mixed $order_id, mixed $wallet_user_id, mixed $product_id, mixed $quantity, mixed $order_total_cents, mixed $order_currency, mixed $order_state ): Result {
		if ( ! is_int( $order_id ) || $order_id <= 0
			|| ! is_int( $wallet_user_id ) || $wallet_user_id <= 0
			|| ! is_int( $product_id ) || $product_id <= 0 ) {
			return Result::err( 'invalid order' );
		}
		if ( ! is_int( $quantity ) ) {
			return Result::err( 'invalid quantity' );
		}
		if ( $quantity <= 0 ) {
			return Result::err( 'invalid quantity' );
		}
		if ( $quantity > self::MAX_QUANTITY ) {
			return Result::err( 'quantity overflow' );
		}
		if ( ! is_int( $order_total_cents ) || $order_total_cents < 0 ) {
			return Result::err( 'invalid total' );
		}
		if ( $order_total_cents > OrderBooking::MAX_CENTS ) {
			return Result::err( 'amount overflow' );
		}
		if ( self::CURRENCY !== $order_currency ) {
			return Result::err( 'invalid currency' );
		}
		if ( ! is_string( $order_state ) || ! in_array( $order_state, self::ORDER_STATES, true ) ) {
			return Result::err( 'invalid order state' );
		}
		return Result::ok(
			array(
				'order_id'          => $order_id,
				'wallet_user_id'    => $wallet_user_id,
				'product_id'        => $product_id,
				'quantity'          => $quantity,
				'order_total_cents' => $order_total_cents,
				'order_currency'    => $order_currency,
				'order_state'       => $order_state,
			)
		);
	}

	/**
	 * Recompute the checkout total server-side from the
	 * derived unit price times the bounded quantity. Past
	 * the Story 157 amount cap the multiplication is refused
	 * instead of overflowing.
	 */
	public static function totalFor( int $unit_price_cents, int $quantity ): Result {
		if ( $unit_price_cents <= 0 || $quantity <= 0 || $quantity > self::MAX_QUANTITY ) {
			return Result::err( 'invalid total' );
		}
		if ( $unit_price_cents > intdiv( OrderBooking::MAX_CENTS, $quantity ) ) {
			return Result::err( 'amount overflow' );
		}
		return Result::ok( $unit_price_cents * $quantity );
	}

	/**
	 * Order state mapping, existing services only: a pending
	 * order holds through Story 157, a paid-fixture order
	 * captures through Story 157, a cancelled order cancels
	 * through Story 165, a refunded order refunds through
	 * Story 165. Any other state maps to no action.
	 */
	public static function actionForState( string $order_state ): string {
		return match ( $order_state ) {
			'pending' => 'hold',
			'paid-fixture' => 'capture',
			'cancelled' => 'cancel',
			'refunded' => 'refund',
			default => '',
		};
	}

	/** Deterministic Story 157 reserve key for one order hold. */
	public static function bridgeKey( int $order_id ): string {
		return 'story166-bridge-order-' . $order_id;
	}

	/** Deterministic Story 157 capture key for one order. */
	public static function captureKey( int $order_id ): string {
		return 'story166-capture-order-' . $order_id;
	}

	/** Deterministic Story 165 cancel key for one order. */
	public static function cancelKey( int $order_id ): string {
		return 'story166-cancel-order-' . $order_id;
	}

	/** Deterministic Story 165 refund key for one order. */
	public static function refundKey( int $order_id ): string {
		return 'story166-refund-order-' . $order_id;
	}

	/**
	 * Service-boundary authorisation, shared with Story
	 * 157: the wallet owner in an owner role, or an
	 * administrator with manage_options exactly true.
	 * Malformed actor data is never authorised, so a guest
	 * or a different customer can never bridge an order.
	 */
	public static function authorize( mixed $actor_id, mixed $actor_roles, mixed $can_manage, int $wallet_user_id ): bool {
		return OrderBooking::authorize( $actor_id, $actor_roles, $can_manage, 'release', $wallet_user_id );
	}

	/**
	 * Canonical payload hash stored on the bridge row: any
	 * change of order, wallet, product, quantity, total,
	 * currency or actor under one order is a mismatch. The
	 * order state is deliberately excluded, because one
	 * order legitimately progresses pending, paid-fixture,
	 * cancelled or refunded against the same first payload.
	 *
	 * @param array{order_id:int,wallet_user_id:int,product_id:int,quantity:int,order_total_cents:int,order_currency:string} $request Clean request.
	 */
	public static function payloadHash( array $request, int $actor_user_id ): string {
		return hash(
			'sha256',
			'checkoutbridge|' . $request['order_id'] . '|' . $request['wallet_user_id']
			. '|' . $request['product_id'] . '|' . $request['quantity']
			. '|' . $request['order_total_cents'] . '|' . $request['order_currency']
			. '|' . $actor_user_id
		);
	}

	/**
	 * Decide what a replay does with the stored bridge row
	 * for one order, pure so the decision is unit-testable
	 * without WordPress. A crash can leave a row claimed
	 * (claimed before the Story 157 reserve, or reserved
	 * under the deterministic bridge key but never marked
	 * applied); because the reserve is idempotent by that
	 * key, a claimed row with the same payload is recovered
	 * by re-driving the reserve and finalising the row,
	 * never by refusing and never by a second hold. A
	 * racing loser re-reads the winner row and follows the
	 * same decision: applied returns the first booking,
	 * claimed recovers it. Any payload change under one
	 * order is a mismatch, and any other stored state
	 * (failed) is a terminal refusal.
	 *
	 * @return string One of new, duplicate, recover, mismatch, refuse.
	 */
	public static function replayAction( mixed $row_state, mixed $stored_hash, mixed $hash ): string {
		if ( null === $row_state ) {
			return 'new';
		}
		if ( ! is_string( $stored_hash ) || ! is_string( $hash ) || ! hash_equals( $stored_hash, $hash ) ) {
			return 'mismatch';
		}
		return match ( $row_state ) {
			'applied' => 'duplicate',
			'claimed' => 'recover',
			default => 'refuse',
		};
	}

	/**
	 * The one safe view for every surface. Customer,
	 * partner, public, log and language-model output all
	 * use this allowlisted shape; there is no wider view.
	 * It records order id, product id, quantity, derived
	 * unit price, total and booking id, and nothing else.
	 *
	 * @param array<string,mixed> $result Bridge result.
	 * @return array{state:string,action:string,order_id:int,product_id:int,quantity:int,unit_price_cents:int,total_cents:int,booking_id:int,booking_state:string,reason:string}
	 */
	public static function publicView( array $result ): array {
		return array(
			'state'           => is_string( $result['state'] ?? null ) ? $result['state'] : 'failed',
			'action'          => is_string( $result['action'] ?? null )
				&& in_array( $result['action'], self::ACTIONS, true ) ? $result['action'] : '',
			'order_id'        => is_int( $result['order_id'] ?? null ) ? $result['order_id'] : 0,
			'product_id'      => is_int( $result['product_id'] ?? null ) ? $result['product_id'] : 0,
			'quantity'        => is_int( $result['quantity'] ?? null ) ? $result['quantity'] : 0,
			'unit_price_cents' => is_int( $result['unit_price_cents'] ?? null ) ? $result['unit_price_cents'] : 0,
			'total_cents'     => is_int( $result['total_cents'] ?? null ) ? $result['total_cents'] : 0,
			'booking_id'      => is_int( $result['booking_id'] ?? null ) ? $result['booking_id'] : 0,
			'booking_state'   => is_string( $result['booking_state'] ?? null )
				&& in_array( $result['booking_state'], self::BOOKING_STATES, true ) ? $result['booking_state'] : '',
			'reason'          => is_string( $result['reason'] ?? null )
				&& 1 === preg_match( '/^[a-z_]{0,32}$/', $result['reason'] )
				? $result['reason'] : '',
		);
	}

	/**
	 * Migration DDL for dbDelta: bridges and audit tables.
	 * One bridge row per WooCommerce order is unique in the
	 * database, so concurrent checkouts cannot create a
	 * second hold for the same order. Table names are
	 * code-derived; anything else fails closed.
	 *
	 * @return array<int,string> Empty when a table name is invalid.
	 */
	public static function createSql( string $bridges_table, string $audit_table, string $charset_collate ): array {
		foreach ( array( $bridges_table, $audit_table ) as $table ) {
			if ( 1 !== preg_match( '/^[A-Za-z0-9_]+$/', $table ) ) {
				return array();
			}
		}
		return array(
			"CREATE TABLE $bridges_table ("
			. 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
			. 'order_id BIGINT UNSIGNED NOT NULL, '
			. 'booking_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'wallet_user_id BIGINT UNSIGNED NOT NULL, '
			. 'product_id BIGINT UNSIGNED NOT NULL, '
			. 'quantity BIGINT NOT NULL DEFAULT 0, '
			. 'unit_price_cents BIGINT NOT NULL DEFAULT 0, '
			. 'total_cents BIGINT NOT NULL DEFAULT 0, '
			. 'currency CHAR(3) NOT NULL, '
			. 'payload_hash CHAR(64) NOT NULL, '
			. "state VARCHAR(16) NOT NULL DEFAULT 'claimed', "
			. 'created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, '
			. 'updated_at DATETIME NULL DEFAULT NULL, '
			. 'PRIMARY KEY (id), '
			. 'UNIQUE KEY order_id (order_id), '
			. 'KEY wallet_created (wallet_user_id, id)'
			. ") $charset_collate;",
			"CREATE TABLE $audit_table ("
			. 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
			. 'bridge_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'order_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'product_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'quantity BIGINT NOT NULL DEFAULT 0, '
			. 'unit_price_cents BIGINT NOT NULL DEFAULT 0, '
			. 'total_cents BIGINT NOT NULL DEFAULT 0, '
			. 'booking_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'wallet_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'actor_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. "action VARCHAR(16) NOT NULL DEFAULT '', "
			. "event VARCHAR(16) NOT NULL, "
			. "reason VARCHAR(32) NOT NULL DEFAULT '', "
			. 'created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, '
			. 'PRIMARY KEY (id), '
			. 'KEY order_created (order_id, id), '
			. 'KEY bridge_created (bridge_id, id)'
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
	public static function dropSql( string $bridges_table, string $audit_table ): array {
		foreach ( array( $bridges_table, $audit_table ) as $table ) {
			if ( 1 !== preg_match( '/^[A-Za-z0-9_]+$/', $table ) ) {
				return array();
			}
		}
		return array(
			"DROP TABLE IF EXISTS $audit_table",
			"DROP TABLE IF EXISTS $bridges_table",
		);
	}
}
