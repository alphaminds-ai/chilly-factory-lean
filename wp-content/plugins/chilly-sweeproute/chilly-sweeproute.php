<?php
/**
 * Plugin Name: Chilly SweepRoute Gateway (testnet)
 * Description: Story 160/161/162. Native WooCommerce gateway for SweepRoute, test2 test merchant only, Base Sepolia test USDC. Dry-run provisioning stays on; no real money, no mainnet. Every module is off by default and turns on only through its wp-config flag constant set to exactly boolean true. Operator-issued secrets are wp-config constants: CHILLY_SWEEPROUTE_API_TOKEN, CHILLY_SWEEPROUTE_WEBHOOK_SECRET. Never printed or committed.
 * Version: 0.3.0
 * Requires PHP: 8.3
 * WC requires at least: 8.0
 *
 * @package ChillySweepRoute
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/src/SweepRouteCore.php';

use ChillySweepRoute\SweepRouteCore;

/** Read a string wp-config constant; '' when unset. Never an option. */
function chilly_sweeproute_constant( string $name ): string {
	if ( ! defined( $name ) ) {
		return '';
	}
	$value = constant( $name );
	return is_string( $value ) ? trim( $value ) : '';
}

/**
 * Story 162 raw module flags, read only from wp-config constants.
 * Never a database option, a request value or a filter, so no
 * other plugin, admin screen or request can turn a module on.
 * An absent constant reads as null, which resolves to off.
 *
 * @return array<string,mixed> Raw flag values by module name.
 */
function chilly_sweeproute_module_flags(): array {
	$constants = array(
		'operator_client' => 'CHILLY_SWEEPROUTE_MODULE_OPERATOR_CLIENT',
		'gateway'         => 'CHILLY_SWEEPROUTE_MODULE_GATEWAY',
		'webhook'         => 'CHILLY_SWEEPROUTE_MODULE_WEBHOOK',
		'blocks'          => 'CHILLY_SWEEPROUTE_MODULE_BLOCKS',
	);
	$flags     = array();
	foreach ( $constants as $module => $constant_name ) {
		$flags[ $module ] = defined( $constant_name )
			? constant( $constant_name )
			: null;
	}
	return $flags;
}

/**
 * True only when the named module resolves on: its wp-config
 * flag constant is exactly boolean true and every dependency
 * is on too. Unknown module names are always off.
 */
function chilly_sweeproute_module_enabled( string $module ): bool {
	return SweepRouteCore::module_enabled(
		chilly_sweeproute_module_flags(),
		$module
	);
}

/**
 * True only on test2: the home_url host must be exactly
 * 'test2.blackbyte.net' (strict comparison, never request host,
 * no case/trailing-dot tolerance). Every registration and money
 * path fails closed unless this holds.
 */
function chilly_sweeproute_on_test2(): bool {
	return 'test2.blackbyte.net' === wp_parse_url( home_url(), PHP_URL_HOST );
}

/**
 * Drop every cache layer that can serve a stale order row/meta.
 *
 * WooCommerce does not cache the order object under the bare id:
 * OrderCache stores it under a prefixed key (wc_cache_<prefix>_<id>)
 * in the 'orders' group, or 'order_objects' when HPOS datastore
 * caching is on, and HPOS raw order data/meta live under prefixed
 * keys in 'orders_data'/'orders_meta'. Deleting only the bare id
 * therefore left a stale pending order in cache after the direct
 * CAS update to on-hold (test2 order 3325): the bound reload still
 * saw pending, failed closed, and no invoice meta was saved.
 * Remove through Woo's own OrderCache and data-store clear first,
 * then delete bare and prefixed keys for every known group, so a
 * fresh reload always reads the database row the CAS just wrote.
 * Cache removal only: no order state is changed here, and a cache
 * layer that is absent or throws must never break the money path
 * guards that re-read the order afterwards.
 */
function chilly_sweeproute_bust_order_cache( int $order_id ): void {
	clean_post_cache( $order_id );
	wp_cache_delete( $order_id, 'posts' );
	wp_cache_delete( $order_id, 'post_meta' );
	wp_cache_delete( $order_id, 'orders' );
	wp_cache_delete( $order_id, 'order_meta' );
	wp_cache_delete( $order_id, 'wc_orders' );
	try {
		if ( class_exists( '\Automattic\WooCommerce\Caches\OrderCache' )
			&& function_exists( 'wc_get_container' )
		) {
			wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $order_id );
		}
	} catch ( Throwable $cache_error ) {
		unset( $cache_error ); // Prefixed deletes below still run.
	}
	try {
		if ( class_exists( 'WC_Data_Store' ) ) {
			$store = WC_Data_Store::load( 'order' );
			if ( is_object( $store ) && method_exists( $store, 'clear_cached_data' ) ) {
				$store->clear_cached_data( array( $order_id ) );
			}
		}
	} catch ( Throwable $cache_error ) {
		unset( $cache_error ); // Prefixed deletes below still run.
	}
	foreach ( array( 'orders', 'order_objects', 'orders_data', 'orders_meta' ) as $group ) {
		wp_cache_delete( $order_id, $group );
		if ( class_exists( 'WC_Cache_Helper' )
			&& method_exists( 'WC_Cache_Helper', 'get_cache_prefix' )
		) {
			wp_cache_delete( WC_Cache_Helper::get_cache_prefix( $group ) . $order_id, $group );
		}
	}
}

/** Drop option caches so gateway settings re-read from the database. */
function chilly_sweeproute_bust_settings_cache(): void {
	wp_cache_delete( 'woocommerce_chilly_sweeproute_settings', 'options' );
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( 'notoptions', 'options' );
}

/** Reload an order from the database, never from object cache. */
function chilly_sweeproute_fresh_order( int $order_id ): ?WC_Order {
	chilly_sweeproute_bust_order_cache( $order_id );
	$order = wc_get_order( $order_id );
	return $order instanceof WC_Order ? $order : null;
}

/**
 * Advisory lock name for one order. MySQL lock names are global to
 * the server, so a predictable name would let any other tenant or
 * local account pre-acquire it and stall our money paths. Derive
 * the name from the site secret (wp_salt) with HMAC, so only this
 * site can compute it. Bounded well under the 64-character limit.
 */
function chilly_sweeproute_order_lock_name( int $order_id ): string {
	$material = 'chilly-sweeproute-order-lock|' . get_current_blog_id() . '|' . $order_id;
	return 'chilly_sr_' . substr( hash_hmac( 'sha256', $material, wp_salt() ), 0, 48 );
}

/**
 * Per-order MySQL advisory lock serialising our own process_payment
 * and webhook completion paths for one order. Fail closed on
 * timeout; the caller must always unlock (try/finally).
 */
function chilly_sweeproute_lock_order( int $order_id ): bool {
	global $wpdb;
	$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', chilly_sweeproute_order_lock_name( $order_id ), 10 ) );
	return '1' === (string) $got;
}

/** Release the per-order advisory lock. */
function chilly_sweeproute_unlock_order( int $order_id ): void {
	global $wpdb;
	$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', chilly_sweeproute_order_lock_name( $order_id ) ) );
}

/** HPOS authoritative? Read the option row directly, never cache. */
function chilly_sweeproute_hpos_enabled(): bool {
	global $wpdb;
	$value = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
			'woocommerce_custom_orders_table_enabled'
		)
	);
	if ( 'yes' === $value ) {
		return true;
	}
	if ( 'no' === $value ) {
		return false;
	}
	return class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
		&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
}

/**
 * Every meta key this plugin writes when binding an invoice.
 * The CAS gate requires the caller to bind all of them: a key
 * left out would let duplicate or foreign rows for that key
 * survive the first bind and then fail (or worse, hide behind
 * a matching row) at webhook time, with the customer already
 * paid. Adding a written key here without binding it in both
 * callers fails the CAS closed.
 *
 * @return array<int,string>
 */
function chilly_sweeproute_bound_meta_keys(): array {
	return array(
		'_chilly_sweeproute_invoice_id',
		'_chilly_sweeproute_deposit_address',
		'_chilly_sweeproute_expected_units',
		'_chilly_sweeproute_recipient',
		'_chilly_sweeproute_chain_id',
		'_chilly_sweeproute_fee_terms',
		'_chilly_sweeproute_split_merchant_units',
		'_chilly_sweeproute_split_operator_units',
		'_chilly_sweeproute_split_platform_units',
		'_chilly_sweeproute_invoice_created_at',
		'_chilly_sweeproute_invoice_expires_at',
		'_chilly_sweeproute_invoice_status',
		'_chilly_sweeproute_received_units',
	);
}

/**
 * Bound meta as stored strings, read back from one order.
 * Array meta (fee terms) is serialized exactly as WordPress
 * stores it, so the CAS can bind the database row byte for
 * byte. Missing meta reads as ''.
 *
 * @return array<string,string>
 */
function chilly_sweeproute_order_bound_meta( WC_Order $order ): array {
	$bound = array();
	foreach ( chilly_sweeproute_bound_meta_keys() as $meta_key ) {
		$value              = $order->get_meta( $meta_key );
		$bound[ $meta_key ] = is_array( $value )
			? (string) maybe_serialize( $value )
			: (string) $value;
	}
	return $bound;
}

/**
 * Audit note that can never break the money path around it.
 * Notes are evidence only: if note storage throws after meta
 * is saved, after completion, or after a rejection marker is
 * inserted, the caller still returns its real result (redirect,
 * ok, duplicate or rejection) instead of a 500 that invites a
 * retry into a second completion.
 */
function chilly_sweeproute_add_order_note_quietly( WC_Order $order, string $note ): void {
	try {
		$order->add_order_note( $note );
	} catch ( Throwable $note_error ) {
		unset( $note_error ); // Note only: the money result stands.
	}
}

/** Raw claim option value from the database, null when absent. */
function chilly_sweeproute_claim_raw( string $claim ): ?string {
	global $wpdb;
	$value = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT option_value FROM {$wpdb->options} WHERE BINARY option_name = BINARY %s",
			$claim
		)
	);
	return is_string( $value ) ? $value : null;
}

/** Drop option caches after direct claim-row writes. */
function chilly_sweeproute_bust_option_cache( string $claim ): void {
	wp_cache_delete( $claim, 'options' );
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( 'notoptions', 'options' );
}

/**
 * Atomically insert the claim row; false when it already exists.
 * Raw INSERT IGNORE on the unique option_name, never the
 * cache-based add_option, so concurrent holders cannot both win
 * and a stale cache can never resurrect a released claim.
 */
function chilly_sweeproute_acquire_claim( string $claim, string $claim_value ): bool {
	global $wpdb;
	$inserted = $wpdb->query(
		$wpdb->prepare(
			"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
			$claim,
			$claim_value
		)
	);
	chilly_sweeproute_bust_option_cache( $claim );
	return 1 === (int) $inserted;
}

/**
 * Compare-and-swap a stale claim to this attempt. The UPDATE only
 * matches the exact raw old value byte for byte (BINARY, so a
 * case-insensitive collation or trailing-space padding can never
 * match a different claim), so exactly one takeover wins
 * and a corrupted non-string claim can always be replaced.
 */
function chilly_sweeproute_takeover_claim( string $claim, string $old_value, string $new_value ): bool {
	global $wpdb;
	$updated = $wpdb->query(
		$wpdb->prepare(
			"UPDATE {$wpdb->options} SET option_value = %s WHERE BINARY option_name = BINARY %s AND BINARY option_value = BINARY %s",
			$new_value,
			$claim,
			$old_value
		)
	);
	if ( 1 !== (int) $updated ) {
		return false;
	}
	chilly_sweeproute_bust_option_cache( $claim );
	return true;
}

/** Release a claim only when it still holds the exact value given,
 * compared byte for byte (BINARY), never by collation. */
function chilly_sweeproute_release_claim( string $claim, string $value ): void {
	global $wpdb;
	$deleted = $wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE BINARY option_name = BINARY %s AND BINARY option_value = BINARY %s",
			$claim,
			$value
		)
	);
	if ( 1 === (int) $deleted ) {
		chilly_sweeproute_bust_option_cache( $claim );
	}
}

/** True only while the database claim row is exactly ours. */
function chilly_sweeproute_claim_owned_now( string $claim, string $claim_value ): bool {
	$raw = chilly_sweeproute_claim_raw( $claim );
	return null !== $raw && SweepRouteCore::claim_is_owned( $raw, $claim_value );
}

/**
 * Reservation row key for one invoice. The canonical (lowercase)
 * invoice id is hashed so the key is bounded, carries no invoice
 * material, and an uppercase spelling of the same invoice can
 * never reserve as a different invoice; option_name is unique in
 * the database, which is what makes the insert below an atomic
 * invoice-to-order reservation across orders.
 */
function chilly_sweeproute_invoice_reservation_key( string $invoice_id ): string {
	$canonical = SweepRouteCore::canonical_invoice_id( $invoice_id );
	return 'chilly_sr_inv_' . hash( 'sha256', '' !== $canonical ? $canonical : strtolower( $invoice_id ) );
}

/** Reservation row key for one deposit address, canonical lowercase. */
function chilly_sweeproute_deposit_reservation_key( string $deposit_address ): string {
	$canonical = SweepRouteCore::canonical_address( $deposit_address );
	return 'chilly_sr_dep_' . hash( 'sha256', '' !== $canonical ? $canonical : strtolower( $deposit_address ) );
}

/** Insert-ignore one reservation row; ownership is read back raw. */
function chilly_sweeproute_reserve_row( string $key, int $order_id ): void {
	global $wpdb;
	$wpdb->query(
		$wpdb->prepare(
			"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
			$key,
			(string) $order_id
		)
	);
	chilly_sweeproute_bust_option_cache( $key );
}

/**
 * Atomically reserve one invoice for one order, before any invoice
 * meta is saved or any deposit instruction is shown. INSERT IGNORE
 * on the unique option_name means concurrent binding of the same
 * invoice to two orders cannot both win: the loser reads back the
 * winner's order id and fails closed. A retry by the owning order
 * reads back its own id and proceeds. The reservation is never
 * released: an invoice belongs to exactly one order for life, so a
 * later duplicate binding (copied meta, upstream replay, stale
 * claim on a second order) can never complete that second order.
 */
function chilly_sweeproute_reserve_invoice( string $invoice_id, int $order_id ): bool {
	if ( '' === SweepRouteCore::canonical_invoice_id( $invoice_id ) || $order_id <= 0 ) {
		return false;
	}
	chilly_sweeproute_reserve_row( chilly_sweeproute_invoice_reservation_key( $invoice_id ), $order_id );
	return chilly_sweeproute_invoice_reserved_for( $invoice_id, $order_id );
}

/**
 * Reserve the deposit address for the same order. The deposit
 * address is the payment destination: reserving only the invoice
 * would let a second order bound to a different invoice but the
 * same deposit address collect the payment and complete on it.
 */
function chilly_sweeproute_reserve_deposit( string $deposit_address, int $order_id ): bool {
	if ( '' === SweepRouteCore::canonical_address( $deposit_address ) || $order_id <= 0 ) {
		return false;
	}
	chilly_sweeproute_reserve_row( chilly_sweeproute_deposit_reservation_key( $deposit_address ), $order_id );
	return chilly_sweeproute_deposit_reserved_for( $deposit_address, $order_id );
}

/**
 * Reserve invoice and deposit together for one order. Both rows
 * are inserted, then both ownerships are read back raw: a split
 * race (one order winning the invoice row, another the deposit
 * row) fails closed for both instead of completing either.
 */
function chilly_sweeproute_reserve_invoice_deposit( string $invoice_id, string $deposit_address, int $order_id ): bool {
	if ( '' === SweepRouteCore::canonical_invoice_id( $invoice_id )
		|| '' === SweepRouteCore::canonical_address( $deposit_address )
		|| $order_id <= 0
	) {
		return false;
	}
	chilly_sweeproute_reserve_row( chilly_sweeproute_invoice_reservation_key( $invoice_id ), $order_id );
	chilly_sweeproute_reserve_row( chilly_sweeproute_deposit_reservation_key( $deposit_address ), $order_id );
	return chilly_sweeproute_invoice_reserved_for( $invoice_id, $order_id )
		&& chilly_sweeproute_deposit_reserved_for( $deposit_address, $order_id );
}

/**
 * True only while the raw reservation row names exactly this order.
 * Missing, corrupted or other-order reservations all fail closed;
 * completion paths re-verify this immediately before
 * payment_complete, so no stale claim can complete a second order.
 */
function chilly_sweeproute_invoice_reserved_for( string $invoice_id, int $order_id ): bool {
	if ( '' === SweepRouteCore::canonical_invoice_id( $invoice_id ) || $order_id <= 0 ) {
		return false;
	}
	$raw = chilly_sweeproute_claim_raw( chilly_sweeproute_invoice_reservation_key( $invoice_id ) );
	return null !== $raw && hash_equals( (string) $order_id, $raw );
}

/** True only while the raw deposit reservation names this order. */
function chilly_sweeproute_deposit_reserved_for( string $deposit_address, int $order_id ): bool {
	if ( '' === SweepRouteCore::canonical_address( $deposit_address ) || $order_id <= 0 ) {
		return false;
	}
	$raw = chilly_sweeproute_claim_raw( chilly_sweeproute_deposit_reservation_key( $deposit_address ) );
	return null !== $raw && hash_equals( (string) $order_id, $raw );
}

/** True only while invoice and deposit are both reserved here. */
function chilly_sweeproute_invoice_deposit_reserved_for( string $invoice_id, string $deposit_address, int $order_id ): bool {
	return chilly_sweeproute_invoice_reserved_for( $invoice_id, $order_id )
		&& chilly_sweeproute_deposit_reserved_for( $deposit_address, $order_id );
}

/** Seconds between remote invoice calls for one order (retry spam). */
const CHILLY_SWEEPROUTE_REMOTE_RETRY_SECONDS = 60;
/** Seconds between stored paid-exact reconciliation attempts. */
const CHILLY_SWEEPROUTE_RECONCILE_RETRY_SECONDS = 60;
/**
 * Clock-skew allowance for attempt timestamps. A stored attempt
 * up to this far in the future is a skewed peer clock, not a
 * corrupted marker: it rate-limits like a recent attempt instead
 * of being taken over, or skewed servers would take each other's
 * attempts over in turn and spam the remote API. Farther future
 * than this is corrupted and replaceable, so it cannot block the
 * order forever.
 */
const CHILLY_SWEEPROUTE_ATTEMPT_SKEW_SECONDS = 300;

/**
 * Atomically claim one bounded attempt under a key. Insert-ignore
 * wins the first attempt; a later attempt wins only by
 * compare-and-swap takeover once the stored attempt is at least
 * $window_seconds old (or corrupted / implausibly far future).
 * Returns false while a recent or near-future (clock-skewed)
 * attempt stands, so a retry loop cannot spam the SweepRoute API,
 * reconciliation or order notes.
 */
function chilly_sweeproute_acquire_bounded_attempt( string $key, int $now, int $window_seconds ): bool {
	if ( chilly_sweeproute_acquire_claim( $key, (string) $now ) ) {
		return true;
	}
	$held = chilly_sweeproute_claim_raw( $key );
	if ( null === $held ) {
		return chilly_sweeproute_acquire_claim( $key, (string) $now );
	}
	if ( 1 === preg_match( '/^[1-9]\d*$/', $held ) ) {
		$age = $now - (int) $held;
		if ( $age >= 0 && $age < $window_seconds ) {
			return false; // Recent attempt: rate limited.
		}
		if ( $age < 0 && -$age <= CHILLY_SWEEPROUTE_ATTEMPT_SKEW_SECONDS ) {
			return false; // Future within clock skew: rate limited.
		}
	}
	return chilly_sweeproute_takeover_claim( $key, $held, (string) $now );
}

/** Claim one remote invoice attempt for an order (one per minute). */
function chilly_sweeproute_acquire_remote_attempt( int $order_id, int $now ): bool {
	if ( $order_id <= 0 ) {
		return false;
	}
	$key = 'chilly_sr_try_' . hash( 'sha256', (string) $order_id );
	return chilly_sweeproute_acquire_bounded_attempt( $key, $now, CHILLY_SWEEPROUTE_REMOTE_RETRY_SECONDS );
}

/**
 * Claim one stored paid-exact reconciliation attempt. A bound
 * order whose stored state already proves exact payment must
 * consume this bounded claim before reconciling, never fall
 * through to an unbounded remote call on every retry.
 */
function chilly_sweeproute_acquire_reconcile_attempt( int $order_id, string $invoice_id, int $now ): bool {
	$canonical = SweepRouteCore::canonical_invoice_id( $invoice_id );
	if ( $order_id <= 0 || '' === $canonical ) {
		return false;
	}
	$key = 'chilly_sr_rec_' . hash( 'sha256', $order_id . '|' . $canonical );
	return chilly_sweeproute_acquire_bounded_attempt( $key, $now, CHILLY_SWEEPROUTE_RECONCILE_RETRY_SECONDS );
}

/**
 * Add an audit note at most once per key material, however often
 * a retry runs. The marker row is inserted first (insert-ignore
 * on the unique option_name); only the winner adds the note, and
 * a note failure never breaks the money path around it.
 */
function chilly_sweeproute_add_order_note_once( WC_Order $order, string $key_material, string $note ): void {
	try {
		$key = 'chilly_sr_note_' . hash( 'sha256', $order->get_id() . '|' . $key_material );
		if ( chilly_sweeproute_acquire_claim( $key, (string) $order->get_id() ) ) {
			chilly_sweeproute_add_order_note_quietly( $order, $note );
		}
	} catch ( Throwable $note_error ) {
		unset( $note_error ); // Note only: the money result stands.
	}
}

/**
 * SQL fragment requiring exactly one meta row for a key, holding
 * exactly the bound value. A LEFT JOIN plus equality would pass
 * when duplicate rows exist and any one of them matches, so a
 * second differing invoice/expected/chain (or method/currency)
 * row could hide behind the matching one. Counting every row for
 * the key fails closed on any duplicate, identical or not. Table,
 * column and key are internal constants; the value is appended to
 * $params and bound through $wpdb->prepare by the caller.
 *
 * @param array<int,int|string> $params Prepared values, in order.
 */
function chilly_sweeproute_cas_exact_meta(
	string $table,
	string $id_column,
	string $owner_expr,
	string $meta_key,
	string $value,
	array &$params
): string {
	$params[] = $value;
	return " AND 1 = (SELECT COUNT(*) FROM {$table} cm"
		. " WHERE cm.{$id_column} = {$owner_expr} AND cm.meta_key = '{$meta_key}')"
		. " AND 1 = (SELECT COUNT(*) FROM {$table} cm"
		. " WHERE cm.{$id_column} = {$owner_expr} AND cm.meta_key = '{$meta_key}'"
		. ' AND BINARY cm.meta_value = BINARY %s)';
}

/**
 * SQL fragment requiring zero meta rows for a key (first bind).
 * Any pre-existing row, even one holding the value about to be
 * written, fails closed: binding over it could leave a duplicate
 * the webhook CAS would later reject after the customer paid.
 */
function chilly_sweeproute_cas_absent_meta(
	string $table,
	string $id_column,
	string $owner_expr,
	string $meta_key
): string {
	return " AND 0 = (SELECT COUNT(*) FROM {$table} cm"
		. " WHERE cm.{$id_column} = {$owner_expr} AND cm.meta_key = '{$meta_key}')";
}

/**
 * Canonical HPOS total string: wc_orders.total_amount is
 * DECIMAL(26,8), whose character form always carries eight
 * fraction digits. Padding the bound total to that exact form
 * (zeros only, never rounding) lets the CAS compare byte for
 * byte instead of CAST AS DECIMAL, which would round a stored
 * or bound value past eight digits into a match. Null when the
 * total is malformed or would need rounding.
 */
function chilly_sweeproute_hpos_total_string( string $total ): ?string {
	if ( 1 !== preg_match( '/^\d+(?:\.\d+)?$/', $total ) ) {
		return null;
	}
	$parts    = explode( '.', $total, 2 );
	$fraction = $parts[1] ?? '';
	if ( strlen( $fraction ) > 8 ) {
		if ( '' !== trim( substr( $fraction, 8 ), '0' ) ) {
			return null;
		}
		$fraction = substr( $fraction, 0, 8 );
	}
	return $parts[0] . '.' . str_pad( $fraction, 8, '0' );
}

/**
 * Atomic compare-and-swap status gate: move the order to on-hold in
 * one UPDATE conditioned on the order still being unpaid in the
 * database right now, in one of the caller's allowed statuses,
 * our payment method, USD, byte-exact total, no date_paid, an
 * empty transaction_id, and any invoice meta given. HPOS
 * (wc_orders + operational data + orders meta) and legacy (posts
 * + postmeta) are both handled, with BINARY comparisons so a
 * case-insensitive collation can never match a different status,
 * method, currency or total. Duplicate meta rows never satisfy
 * the gate: every bound meta key must hold exactly one row with
 * exactly the bound value, and no date_paid or transaction_id row
 * may hold a non-empty value, so a paid or re-bound order cannot
 * hide behind one matching duplicate.
 *
 * Allowed statuses are per caller, never a blanket set: only an
 * explicit customer retry in process_payment may pass 'failed'
 * (WooCommerce retry of a failed order); webhook and
 * reconciliation pass payable statuses only, so an external actor
 * failing the order between guard and CAS can never be
 * resurrected to on-hold and completed by them. The secure
 * default is pending/on-hold.
 *
 * The UPDATE always writes: date_updated_gmt toggles between now
 * and now+1s, so it differs from the stored value on every match
 * and a matching row always counts as updated. There is no
 * fallback SELECT proof: success is exactly one atomically
 * transitioned row, never a non-atomic read that a concurrent
 * change could invalidate before completion. Callers must not
 * overwrite status afterwards with a stale order object; meta is
 * written with save_meta_data() only.
 *
 * $bound_meta must name every key in
 * chilly_sweeproute_bound_meta_keys(), no more and no fewer:
 * a null value requires zero rows for that key (first bind, so
 * no pre-existing or duplicate row can be bound over and then
 * fail the webhook CAS after the customer paid), and a string
 * value requires exactly one row holding exactly that value
 * (retry and webhook, binding the read-back deposit, recipient,
 * chain, fee terms, split, creation and expiry rows too).
 * An incomplete or unknown key set fails closed before any SQL.
 *
 * Returns 'ok' (exactly the transition landed), 'no_match'
 * (zero rows: the order state is not the bound state, a
 * terminal answer for this attempt) or 'error' (the UPDATE
 * itself failed, e.g. deadlock or lock wait timeout: transient,
 * the caller must release its claim and answer retryable 503,
 * never a terminal 400/manual-review that strands a paid
 * order). Invalid caller input is 'no_match', never 'error'.
 *
 * @param array<string,string|null> $bound_meta Every written key.
 * @param array<int,string> $allowed_statuses Unprefixed statuses.
 */
function chilly_sweeproute_cas_order_on_hold_result(
	int $order_id,
	string $total,
	array $bound_meta,
	array $allowed_statuses = array( 'pending', 'on-hold' )
): string {
	global $wpdb;
	$prefix = $wpdb->prefix;
	$bound  = array();
	foreach ( chilly_sweeproute_bound_meta_keys() as $meta_key ) {
		if ( ! array_key_exists( $meta_key, $bound_meta ) ) {
			return 'no_match'; // Unbound written key: fail closed.
		}
		$bound[ $meta_key ] = $bound_meta[ $meta_key ];
	}
	if ( count( $bound_meta ) !== count( $bound ) ) {
		return 'no_match'; // Unknown key: fail closed.
	}
	// Whitelist only: caller values can never reach SQL as text.
	$status_sql = array();
	foreach ( $allowed_statuses as $allowed_status ) {
		if ( ! in_array( $allowed_status, array( 'pending', 'on-hold', 'failed' ), true ) ) {
			return 'no_match';
		}
		$status_sql[] = "'wc-" . $allowed_status . "'";
	}
	if ( array() === $status_sql ) {
		return 'no_match';
	}
	$status_in = implode( ', ', array_unique( $status_sql ) );
	if ( chilly_sweeproute_hpos_enabled() ) {
		$hpos_total = chilly_sweeproute_hpos_total_string( $total );
		if ( null === $hpos_total ) {
			return 'no_match';
		}
		$from   = "{$prefix}wc_orders o";
		$where  = "o.id = %d AND BINARY o.type = BINARY 'shop_order'"
			. " AND BINARY o.status IN ({$status_in})"
			. " AND BINARY o.payment_method = BINARY 'chilly_sweeproute'"
			. " AND BINARY o.currency = BINARY 'USD'"
			. ' AND BINARY CAST(o.total_amount AS CHAR) = BINARY %s'
			. " AND o.transaction_id IS NOT NULL AND BINARY o.transaction_id = BINARY ''"
			. " AND NOT EXISTS (SELECT 1 FROM {$prefix}wc_order_operational_data od"
			. ' WHERE od.order_id = o.id AND od.date_paid_gmt IS NOT NULL'
			. " AND od.date_paid_gmt <> '0000-00-00 00:00:00')";
		$params = array( $order_id, $hpos_total );
		foreach ( $bound as $meta_key => $meta_value ) {
			$where .= null === $meta_value
				? chilly_sweeproute_cas_absent_meta( "{$prefix}wc_orders_meta", 'order_id', 'o.id', $meta_key )
				: chilly_sweeproute_cas_exact_meta( "{$prefix}wc_orders_meta", 'order_id', 'o.id', $meta_key, $meta_value, $params );
		}
		// Table names come from $wpdb; every value is prepared.
		// The toggled timestamp makes every match a real write.
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$from} SET o.status = 'wc-on-hold', o.date_updated_gmt = CASE WHEN o.date_updated_gmt = UTC_TIMESTAMP() THEN DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 SECOND) ELSE UTC_TIMESTAMP() END WHERE {$where}", ...$params ) );
		return false === $updated || '' !== (string) $wpdb->last_error ? 'error' : ( $updated >= 1 ? 'ok' : 'no_match' );
	}
	$from   = "{$wpdb->posts} p";
	$where  = "p.ID = %d AND BINARY p.post_type = BINARY 'shop_order'"
		. " AND BINARY p.post_status IN ({$status_in})";
	$params = array( $order_id );
	$where .= chilly_sweeproute_cas_exact_meta( $wpdb->postmeta, 'post_id', 'p.ID', '_payment_method', 'chilly_sweeproute', $params );
	$where .= chilly_sweeproute_cas_exact_meta( $wpdb->postmeta, 'post_id', 'p.ID', '_order_currency', 'USD', $params );
	// Exactly one total row, holding exactly the bound total,
	// byte for byte: no DECIMAL cast rounding a different total
	// into a match.
	$where .= chilly_sweeproute_cas_exact_meta( $wpdb->postmeta, 'post_id', 'p.ID', '_order_total', $total, $params );
	// No date_paid row may hold a non-empty value: one empty row
	// must not hide a second, paid, row.
	$where .= " AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} mp"
		. " WHERE mp.post_id = p.ID AND mp.meta_key = '_date_paid'"
		. " AND mp.meta_value IS NOT NULL AND BINARY mp.meta_value <> BINARY ''"
		. " AND BINARY mp.meta_value <> BINARY '0')";
	// Empty transaction_id bound too: any non-empty row (a foreign
	// payment already recorded) fails the gate, however unpaid
	// the status still looks.
	$where .= " AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} mp"
		. " WHERE mp.post_id = p.ID AND mp.meta_key = '_transaction_id'"
		. " AND mp.meta_value IS NOT NULL AND BINARY mp.meta_value <> BINARY '')";
	foreach ( $bound as $meta_key => $meta_value ) {
		$where .= null === $meta_value
			? chilly_sweeproute_cas_absent_meta( $wpdb->postmeta, 'post_id', 'p.ID', $meta_key )
			: chilly_sweeproute_cas_exact_meta( $wpdb->postmeta, 'post_id', 'p.ID', $meta_key, $meta_value, $params );
	}
	// Table names come from $wpdb; every value is prepared.
	$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$from} SET p.post_status = 'wc-on-hold', p.post_modified = CASE WHEN p.post_modified_gmt = UTC_TIMESTAMP() THEN DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 SECOND) ELSE UTC_TIMESTAMP() END, p.post_modified_gmt = CASE WHEN p.post_modified_gmt = UTC_TIMESTAMP() THEN DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 SECOND) ELSE UTC_TIMESTAMP() END WHERE {$where}", ...$params ) );
	return false === $updated || '' !== (string) $wpdb->last_error ? 'error' : ( $updated >= 1 ? 'ok' : 'no_match' );
}


/**
 * Boolean CAS gate for callers that cannot act on the
 * transient/terminal distinction; completion paths use the
 * result variant so a deadlock is a retryable 503 with the
 * claim released, not a terminal rejection.
 *
 * @param array<string,string|null> $bound_meta Every written key.
 * @param array<int,string> $allowed_statuses Unprefixed statuses.
 */
function chilly_sweeproute_cas_order_on_hold(
	int $order_id,
	string $total,
	array $bound_meta,
	array $allowed_statuses = array( 'pending', 'on-hold' )
): bool {
	return 'ok' === chilly_sweeproute_cas_order_on_hold_result( $order_id, $total, $bound_meta, $allowed_statuses );
}
/**
 * Lock every row a locking SELECT matches; false on any database
 * error (deadlock victim, lock wait timeout, missing table), so
 * the caller rolls back and fails closed instead of completing
 * over a row it does not actually hold.
 */
function chilly_sweeproute_lock_rows( string $sql ): bool {
	global $wpdb;
	$wpdb->get_col( $sql );
	return '' === (string) $wpdb->last_error;
}

/**
 * Begin the atomic completion transition: a transaction holding
 * row locks (SELECT ... FOR UPDATE) on every row the final CAS
 * and payment_complete depend on, held through payment_complete
 * and its pre-commit reverify. Locking only wc_orders/posts was
 * not enough: legacy total/currency/method/transaction/date_paid
 * and every bound invoice key live in postmeta, HPOS bound keys
 * live in wc_orders_meta and HPOS date_paid lives in
 * wc_order_operational_data, none of which the order-row lock
 * blocks. An external writer changing any of those rows now
 * either lands before these locks (the final CAS, a current
 * read, then fails on the changed value) or blocks until commit
 * or rollback (linearised after completion, never overwritten
 * by it, and never overwriting it mid-transition). All meta
 * rows for the order are locked, not only the known keys, in
 * meta_key/id order: the scan also gap-locks the order's meta
 * index range under repeatable read, and the pre-commit
 * reverify below catches an inserted duplicate even where gap
 * locks are not held. The caller must commit or roll back
 * exactly once. Same-connection writes by payment_complete
 * proceed under the locks.
 */
function chilly_sweeproute_begin_completion_lock( int $order_id ): bool {
	global $wpdb;
	if ( $order_id <= 0 || false === $wpdb->query( 'START TRANSACTION' ) ) {
		return false;
	}
	$prefix = $wpdb->prefix;
	$hpos   = chilly_sweeproute_hpos_enabled();
	if ( $hpos ) {
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT o.id FROM {$prefix}wc_orders o WHERE o.id = %d FOR UPDATE", $order_id ) );
	} else {
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p WHERE p.ID = %d FOR UPDATE", $order_id ) );
	}
	if ( null === $found || '' !== (string) $wpdb->last_error ) {
		$wpdb->query( 'ROLLBACK' );
		return false;
	}
	if ( $hpos ) {
		$locked = chilly_sweeproute_lock_rows(
			$wpdb->prepare( "SELECT id FROM {$prefix}wc_orders_meta WHERE order_id = %d ORDER BY meta_key, id FOR UPDATE", $order_id )
		) && chilly_sweeproute_lock_rows(
			$wpdb->prepare( "SELECT order_id FROM {$prefix}wc_order_operational_data WHERE order_id = %d FOR UPDATE", $order_id )
		);
	} else {
		$locked = chilly_sweeproute_lock_rows(
			$wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d ORDER BY meta_key, meta_id FOR UPDATE", $order_id )
		);
	}
	if ( ! $locked ) {
		$wpdb->query( 'ROLLBACK' );
		return false;
	}
	return true;
}

/**
 * Pre-commit reverify, inside the completion transaction after
 * payment_complete: a locking current read (FOR UPDATE, so no
 * snapshot can hide a concurrent insert) proving the completed
 * order still carries exactly the bound state. Paid status,
 * our method, USD, byte-exact total, this invoice as the only
 * transaction id, a real date_paid (HPOS operational row;
 * legacy _date_paid rows all holding one non-empty value) and
 * exactly one row per bound meta key holding exactly the bound
 * value. Any duplicate or foreign row inserted during
 * completion, in a gap the row locks did not cover, fails here
 * and the caller rolls the completion back instead of
 * committing over it. $bound_meta must name every written key
 * with its string value, as for the CAS; anything else fails
 * closed before any SQL.
 *
 * @param array<string,string|null> $bound_meta Every written key.
 */
function chilly_sweeproute_completion_reverify(
	int $order_id,
	string $total,
	array $bound_meta,
	string $invoice_id
): bool {
	global $wpdb;
	if ( $order_id <= 0 || '' === $invoice_id ) {
		return false;
	}
	$bound = array();
	foreach ( chilly_sweeproute_bound_meta_keys() as $meta_key ) {
		if ( ! array_key_exists( $meta_key, $bound_meta ) || null === $bound_meta[ $meta_key ] ) {
			return false; // Unbound written key: fail closed.
		}
		$bound[ $meta_key ] = $bound_meta[ $meta_key ];
	}
	if ( count( $bound_meta ) !== count( $bound ) ) {
		return false; // Unknown key: fail closed.
	}
	$prefix = $wpdb->prefix;
	if ( chilly_sweeproute_hpos_enabled() ) {
		$hpos_total = chilly_sweeproute_hpos_total_string( $total );
		if ( null === $hpos_total ) {
			return false;
		}
		$where  = "o.id = %d AND BINARY o.type = BINARY 'shop_order'"
			. " AND BINARY o.status IN ('wc-processing', 'wc-completed')"
			. " AND BINARY o.payment_method = BINARY 'chilly_sweeproute'"
			. " AND BINARY o.currency = BINARY 'USD'"
			. ' AND BINARY CAST(o.total_amount AS CHAR) = BINARY %s'
			. ' AND BINARY o.transaction_id = BINARY %s'
			. " AND EXISTS (SELECT 1 FROM {$prefix}wc_order_operational_data od"
			. ' WHERE od.order_id = o.id AND od.date_paid_gmt IS NOT NULL'
			. " AND od.date_paid_gmt <> '0000-00-00 00:00:00')";
		$params = array( $order_id, $hpos_total, $invoice_id );
		foreach ( $bound as $meta_key => $meta_value ) {
			$where .= chilly_sweeproute_cas_exact_meta( "{$prefix}wc_orders_meta", 'order_id', 'o.id', $meta_key, $meta_value, $params );
		}
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT o.id FROM {$prefix}wc_orders o WHERE {$where} FOR UPDATE", ...$params ) );
		return null !== $found && '' === (string) $wpdb->last_error;
	}
	$where  = "p.ID = %d AND BINARY p.post_type = BINARY 'shop_order'"
		. " AND BINARY p.post_status IN ('wc-processing', 'wc-completed')";
	$params = array( $order_id );
	$where .= chilly_sweeproute_cas_exact_meta( $wpdb->postmeta, 'post_id', 'p.ID', '_payment_method', 'chilly_sweeproute', $params );
	$where .= chilly_sweeproute_cas_exact_meta( $wpdb->postmeta, 'post_id', 'p.ID', '_order_currency', 'USD', $params );
	$where .= chilly_sweeproute_cas_exact_meta( $wpdb->postmeta, 'post_id', 'p.ID', '_order_total', $total, $params );
	// This invoice is the only transaction id: at least one row
	// holds it and no row holds anything else, null included.
	$where   .= " AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} mp"
		. " WHERE mp.post_id = p.ID AND mp.meta_key = '_transaction_id'"
		. ' AND BINARY mp.meta_value = BINARY %s)'
		. " AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} mp"
		. " WHERE mp.post_id = p.ID AND mp.meta_key = '_transaction_id'"
		. ' AND (mp.meta_value IS NULL OR BINARY mp.meta_value <> BINARY %s))';
	$params[] = $invoice_id;
	$params[] = $invoice_id;
	// One real date_paid: every _date_paid row holds the same
	// non-empty, non-zero value payment_complete wrote; an
	// inserted empty or foreign date row fails the reverify.
	$where .= " AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} mp"
		. " WHERE mp.post_id = p.ID AND mp.meta_key = '_date_paid'"
		. " AND mp.meta_value IS NOT NULL AND BINARY mp.meta_value <> BINARY ''"
		. " AND BINARY mp.meta_value <> BINARY '0')"
		. " AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} mp"
		. " WHERE mp.post_id = p.ID AND mp.meta_key = '_date_paid'"
		. " AND (mp.meta_value IS NULL OR BINARY mp.meta_value = BINARY ''"
		. " OR BINARY mp.meta_value = BINARY '0'))"
		. " AND 1 = (SELECT COUNT(DISTINCT mp.meta_value) FROM {$wpdb->postmeta} mp"
		. " WHERE mp.post_id = p.ID AND mp.meta_key = '_date_paid')";
	foreach ( $bound as $meta_key => $meta_value ) {
		$where .= chilly_sweeproute_cas_exact_meta( $wpdb->postmeta, 'post_id', 'p.ID', $meta_key, $meta_value, $params );
	}
	$found = $wpdb->get_var( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p WHERE {$where} FOR UPDATE", ...$params ) );
	return null !== $found && '' === (string) $wpdb->last_error;
}

/** Commit the completion transition; false when commit failed. */
function chilly_sweeproute_commit_completion_lock(): bool {
	global $wpdb;
	return false !== $wpdb->query( 'COMMIT' );
}

/** Roll back the completion transition (nothing landed). */
function chilly_sweeproute_rollback_completion_lock(): void {
	global $wpdb;
	$wpdb->query( 'ROLLBACK' );
}

/** @return array<int,string> Exact endpoint host allowlist. */
function chilly_sweeproute_allowed_hosts(): array {
	$override = chilly_sweeproute_constant( 'CHILLY_SWEEPROUTE_ALLOWED_HOST' );
	return '' !== $override ? array( $override ) : array( SweepRouteCore::DEFAULT_HOST );
}

add_action(
	'before_woocommerce_init',
	static function (): void {
		if ( ! chilly_sweeproute_on_test2() ) {
			return; // Test2 only: declare/register nothing elsewhere.
		}
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			// Story 162: declare only what an enabled module uses.
			// Blocks compatibility needs the blocks module; order
			// table compatibility needs gateway or webhook.
			if ( chilly_sweeproute_module_enabled( 'blocks' ) ) {
				\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
			}
			if ( chilly_sweeproute_module_enabled( 'gateway' )
				|| chilly_sweeproute_module_enabled( 'webhook' )
			) {
				\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			}
		}
	}
);

add_action( 'plugins_loaded', 'chilly_sweeproute_init' );
/** Register gateway, webhook route and Blocks integration. */
function chilly_sweeproute_init(): void {
	if ( ! chilly_sweeproute_on_test2() ) {
		return; // Test2 only: never register on live or any other host.
	}
	if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
		return;
	}
	// Story 162: a module that is off is not loaded and not
	// registered. With no flag constants set, nothing below runs
	// and the plugin is inert. The webhook module may run alone
	// (drain mode) while the gateway module is off.
	if ( chilly_sweeproute_module_enabled( 'gateway' ) ) {
		require_once __DIR__ . '/src/Gateway.php';
		add_filter(
			'woocommerce_payment_gateways',
			static function ( array $gateways ): array {
				$gateways[] = 'ChillySweepRoute\\Gateway';
				return $gateways;
			}
		);
	}
	if ( chilly_sweeproute_module_enabled( 'webhook' ) ) {
		require_once __DIR__ . '/src/Webhook.php';
		add_action( 'rest_api_init', array( 'ChillySweepRoute\\Webhook', 'register_routes' ) );
	}
	if ( chilly_sweeproute_module_enabled( 'blocks' ) ) {
		add_action(
			'woocommerce_blocks_payment_method_type_registration',
			static function ( object $registry ): void {
				require_once __DIR__ . '/src/Blocks.php';
				$registry->register( new \ChillySweepRoute\Blocks() );
			}
		);
	}
}
