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
 * written with save_meta_data() only. An empty meta argument means
 * that meta is not bound yet and is not required to match.
 */
function chilly_sweeproute_cas_order_on_hold(
	int $order_id,
	string $total,
	string $meta_invoice_id,
	string $meta_expected_units,
	string $meta_chain_id
): bool {
	global $wpdb;
	$prefix = $wpdb->prefix;
	$bound  = array(
		'_chilly_sweeproute_invoice_id'     => $meta_invoice_id,
		'_chilly_sweeproute_expected_units' => $meta_expected_units,
		'_chilly_sweeproute_chain_id'       => $meta_chain_id,
	);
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
			if ( '' !== $meta_value ) {
				$where .= chilly_sweeproute_cas_exact_meta(
					"{$prefix}wc_orders_meta",
					'order_id',
					'o.id',
					$meta_key,
					$meta_value,
					$params
				);
			}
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
		if ( '' !== $meta_value ) {
			$where .= chilly_sweeproute_cas_exact_meta( $wpdb->postmeta, 'post_id', 'p.ID', $meta_key, $meta_value, $params );
		}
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
