<?php
/**
 * Plugin Name: Chilly SweepRoute Gateway (testnet)
 * Description: Story 160. Native WooCommerce gateway for SweepRoute, test2 test merchant only, Base Sepolia test USDC. Dry-run provisioning stays on; no real money, no mainnet. Secrets are wp-config constants entered by Sohail: CHILLY_SWEEPROUTE_API_TOKEN, CHILLY_SWEEPROUTE_WEBHOOK_SECRET. Never printed or committed.
 * Version: 0.2.0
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
 * True only on test2: the home_url host must be exactly
 * 'test2.blackbyte.net' (strict comparison, never request host,
 * no case/trailing-dot tolerance). Every registration and money
 * path fails closed unless this holds.
 */
function chilly_sweeproute_on_test2(): bool {
	return 'test2.blackbyte.net' === wp_parse_url( home_url(), PHP_URL_HOST );
}

/** Drop every cache layer that can serve a stale order row/meta. */
function chilly_sweeproute_bust_order_cache( int $order_id ): void {
	clean_post_cache( $order_id );
	wp_cache_delete( $order_id, 'posts' );
	wp_cache_delete( $order_id, 'post_meta' );
	wp_cache_delete( $order_id, 'orders' );
	wp_cache_delete( $order_id, 'order_meta' );
	wp_cache_delete( $order_id, 'wc_orders' );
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
 * Reservation row key for one invoice. The invoice id is hashed so
 * the key is bounded and carries no invoice material; option_name
 * is unique in the database, which is what makes the insert below
 * an atomic invoice-to-order reservation across orders.
 */
function chilly_sweeproute_invoice_reservation_key( string $invoice_id ): string {
	return 'chilly_sr_inv_' . hash( 'sha256', $invoice_id );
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
	if ( '' === $invoice_id || $order_id <= 0 ) {
		return false;
	}
	global $wpdb;
	$key      = chilly_sweeproute_invoice_reservation_key( $invoice_id );
	$inserted = $wpdb->query(
		$wpdb->prepare(
			"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
			$key,
			(string) $order_id
		)
	);
	chilly_sweeproute_bust_option_cache( $key );
	unset( $inserted ); // Insert result is not trusted: read back raw.
	return chilly_sweeproute_invoice_reserved_for( $invoice_id, $order_id );
}

/**
 * True only while the raw reservation row names exactly this order.
 * Missing, corrupted or other-order reservations all fail closed;
 * completion paths re-verify this immediately before
 * payment_complete, so no stale claim can complete a second order.
 */
function chilly_sweeproute_invoice_reserved_for( string $invoice_id, int $order_id ): bool {
	if ( '' === $invoice_id || $order_id <= 0 ) {
		return false;
	}
	$raw = chilly_sweeproute_claim_raw( chilly_sweeproute_invoice_reservation_key( $invoice_id ) );
	return null !== $raw && hash_equals( (string) $order_id, $raw );
}

/** Seconds between remote invoice calls for one order (retry spam). */
const CHILLY_SWEEPROUTE_REMOTE_RETRY_SECONDS = 60;

/**
 * Atomically claim one remote invoice attempt for an order.
 * Insert-ignore wins the first attempt; a later attempt wins only
 * by compare-and-swap takeover once the stored attempt is at
 * least CHILLY_SWEEPROUTE_REMOTE_RETRY_SECONDS old (or corrupted).
 * Returns false while a recent attempt stands, so a retry loop
 * cannot spam the SweepRoute API or pile up order notes: the
 * caller serves the bound order from stored state instead.
 */
function chilly_sweeproute_acquire_remote_attempt( int $order_id, int $now ): bool {
	if ( $order_id <= 0 ) {
		return false;
	}
	$key = 'chilly_sr_try_' . hash( 'sha256', (string) $order_id );
	if ( chilly_sweeproute_acquire_claim( $key, (string) $now ) ) {
		return true;
	}
	$held = chilly_sweeproute_claim_raw( $key );
	if ( null === $held ) {
		return chilly_sweeproute_acquire_claim( $key, (string) $now );
	}
	if ( 1 === preg_match( '/^[1-9]\d*$/', $held )
		&& $now - (int) $held < CHILLY_SWEEPROUTE_REMOTE_RETRY_SECONDS
		&& (int) $held <= $now
	) {
		return false; // Recent attempt: rate limited.
	}
	return chilly_sweeproute_takeover_claim( $key, $held, (string) $now );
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
 * Atomic compare-and-swap status gate: move the order to on-hold in
 * one UPDATE conditioned on the order still being unpaid and
 * payable in the database right now (status pending/on-hold/failed,
 * our payment method, USD, exact total, no date_paid, and any
 * invoice meta given). HPOS (wc_orders + operational data + orders
 * meta) and legacy (posts + postmeta) are both handled. Duplicate
 * meta rows never satisfy the gate: every bound meta key must hold
 * exactly one row with exactly the bound value, and no date_paid
 * row may hold a non-empty value, so a paid or re-bound order
 * cannot hide behind one matching duplicate. A paid, cancelled,
 * refunded, foreign-method or total-changed order matches zero
 * rows and is never forced back to on-hold. Callers must not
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
 * @param array<string,string|null> $bound_meta Every written key.
 */
function chilly_sweeproute_cas_order_on_hold(
	int $order_id,
	string $total,
	array $bound_meta
): bool {
	global $wpdb;
	$prefix = $wpdb->prefix;
	$bound  = array();
	foreach ( chilly_sweeproute_bound_meta_keys() as $meta_key ) {
		if ( ! array_key_exists( $meta_key, $bound_meta ) ) {
			return false; // Unbound written key: fail closed.
		}
		$bound[ $meta_key ] = $bound_meta[ $meta_key ];
	}
	if ( count( $bound_meta ) !== count( $bound ) ) {
		return false; // Unknown key: fail closed.
	}
	if ( chilly_sweeproute_hpos_enabled() ) {
		$from   = "{$prefix}wc_orders o";
		$where  = "o.id = %d AND o.type = 'shop_order'"
			. " AND o.status IN ('wc-pending', 'wc-on-hold', 'wc-failed')"
			. " AND o.payment_method = 'chilly_sweeproute' AND o.currency = 'USD'"
			. ' AND CAST(o.total_amount AS DECIMAL(26,8)) = CAST(%s AS DECIMAL(26,8))'
			. " AND NOT EXISTS (SELECT 1 FROM {$prefix}wc_order_operational_data od"
			. ' WHERE od.order_id = o.id AND od.date_paid_gmt IS NOT NULL'
			. " AND od.date_paid_gmt <> '0000-00-00 00:00:00')";
		$params = array( $order_id, $total );
		foreach ( $bound as $meta_key => $meta_value ) {
			$where .= null === $meta_value
				? chilly_sweeproute_cas_absent_meta( "{$prefix}wc_orders_meta", 'order_id', 'o.id', $meta_key )
				: chilly_sweeproute_cas_exact_meta( "{$prefix}wc_orders_meta", 'order_id', 'o.id', $meta_key, $meta_value, $params );
		}
		// Table names come from $wpdb; every value is prepared.
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$from} SET o.status = 'wc-on-hold', o.date_updated_gmt = UTC_TIMESTAMP() WHERE {$where}", ...$params ) );
		if ( false !== $updated && $updated >= 1 ) {
			return true;
		}
		// Already on-hold in the same second: UPDATE changed nothing.
		// Succeed only if the row still matches every condition in
		// the database at this moment.
		// Table names come from $wpdb; every value is prepared.
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT o.id FROM {$from} WHERE {$where} AND o.status = 'wc-on-hold' LIMIT 1", ...$params ) );
		return null !== $found;
	}
	$from   = "{$wpdb->posts} p";
	$where  = "p.ID = %d AND p.post_type = 'shop_order'"
		. " AND p.post_status IN ('wc-pending', 'wc-on-hold', 'wc-failed')";
	$params = array( $order_id );
	$where .= chilly_sweeproute_cas_exact_meta( $wpdb->postmeta, 'post_id', 'p.ID', '_payment_method', 'chilly_sweeproute', $params );
	$where .= chilly_sweeproute_cas_exact_meta( $wpdb->postmeta, 'post_id', 'p.ID', '_order_currency', 'USD', $params );
	// Exactly one total row, holding exactly the bound total.
	$params[] = $total;
	$where   .= " AND 1 = (SELECT COUNT(*) FROM {$wpdb->postmeta} cm"
		. " WHERE cm.post_id = p.ID AND cm.meta_key = '_order_total')"
		. " AND 1 = (SELECT COUNT(*) FROM {$wpdb->postmeta} cm"
		. " WHERE cm.post_id = p.ID AND cm.meta_key = '_order_total'"
		. ' AND CAST(cm.meta_value AS DECIMAL(26,8)) = CAST(%s AS DECIMAL(26,8)))';
	// No date_paid row may hold a non-empty value: one empty row
	// must not hide a second, paid, row.
	$where .= " AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} mp"
		. " WHERE mp.post_id = p.ID AND mp.meta_key = '_date_paid'"
		. " AND mp.meta_value IS NOT NULL AND BINARY mp.meta_value <> BINARY ''"
		. " AND BINARY mp.meta_value <> BINARY '0')";
	foreach ( $bound as $meta_key => $meta_value ) {
		$where .= null === $meta_value
			? chilly_sweeproute_cas_absent_meta( $wpdb->postmeta, 'post_id', 'p.ID', $meta_key )
			: chilly_sweeproute_cas_exact_meta( $wpdb->postmeta, 'post_id', 'p.ID', $meta_key, $meta_value, $params );
	}
	// Table names come from $wpdb; every value is prepared.
	$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$from} SET p.post_status = 'wc-on-hold', p.post_modified = UTC_TIMESTAMP(), p.post_modified_gmt = UTC_TIMESTAMP() WHERE {$where}", ...$params ) );
	if ( false !== $updated && $updated >= 1 ) {
		return true;
	}
	// Table names come from $wpdb; every value is prepared.
	$found = $wpdb->get_var( $wpdb->prepare( "SELECT p.ID FROM {$from} WHERE {$where} AND p.post_status = 'wc-on-hold' LIMIT 1", ...$params ) );
	return null !== $found;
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
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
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
	require_once __DIR__ . '/src/Gateway.php';
	require_once __DIR__ . '/src/Webhook.php';
	add_filter(
		'woocommerce_payment_gateways',
		static function ( array $gateways ): array {
			$gateways[] = 'ChillySweepRoute\\Gateway';
			return $gateways;
		}
	);
	add_action( 'rest_api_init', array( 'ChillySweepRoute\\Webhook', 'register_routes' ) );
	add_action(
		'woocommerce_blocks_payment_method_type_registration',
		static function ( object $registry ): void {
			require_once __DIR__ . '/src/Blocks.php';
			$registry->register( new \ChillySweepRoute\Blocks() );
		}
	);
}
