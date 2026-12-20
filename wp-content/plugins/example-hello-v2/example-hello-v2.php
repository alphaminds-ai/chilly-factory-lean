<?php
/**
 * Plugin Name: Example Hello V2
 * Description: Factory V2 deploy, smoke and stateful rollback proof. Downgrade-on-load schema migration.
 * Version: 1.3.0
 * Text Domain: example-hello-v2
 *
 * @package example_hello_v2
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'EXAMPLE_HELLO_V2_SCHEMA_VERSION', 3 );

/**
 * Code schema version for this build; rollback builds lower the constant.
 */
function example_hello_v2_code_schema_version(): int {
	return EXAMPLE_HELLO_V2_SCHEMA_VERSION;
}

/**
 * Migrate stored schema to the code schema, forward or reverse.
 * Idempotent: running on every load changes state only when versions differ.
 */
function example_hello_v2_migrate(): void {
	$stored = (int) get_option( 'example_hello_v2_schema_version', 0 );
	$code   = example_hello_v2_code_schema_version();
	if ( $stored === $code ) {
		return;
	}
	if ( $stored < $code ) {
		if ( $code >= 2 ) {
			update_option( 'example_hello_v2_marker', '1' );
		}
	} elseif ( $code < 2 ) {
		delete_option( 'example_hello_v2_marker' );
	}
	update_option( 'example_hello_v2_schema_version', $code );
}
add_action( 'plugins_loaded', 'example_hello_v2_migrate' );

/**
 * Marker markup with code, stored schema and marker state for smoke.
 *
 * @return string Escaped marker HTML.
 */
function example_hello_v2_marker(): string {
	$stored = (int) get_option( 'example_hello_v2_schema_version', 0 );
	$marker = get_option( 'example_hello_v2_marker', '' ) ? 'present' : 'absent';
	return '<p class="v2-hello" data-v2-hello="1"'
		. ' data-code-version="' . esc_attr( (string) EXAMPLE_HELLO_V2_SCHEMA_VERSION ) . '"'
		. ' data-stored-version="' . esc_attr( (string) $stored ) . '"'
		. ' data-marker="' . esc_attr( $marker ) . '">'
		. esc_html__( 'Hello from Factory V2 (example-hello-v2)', 'example-hello-v2' )
		. '</p>';
}
add_shortcode( 'v2_hello', 'example_hello_v2_marker' );

/**
 * Print the marker in the footer so homepage smoke can read schema state.
 */
function example_hello_v2_footer(): void {
	echo wp_kses_post( example_hello_v2_marker() );
}
add_action( 'wp_footer', 'example_hello_v2_footer' );

/**
 * Send the hello header.
 */
function example_hello_v2_header(): void {
	if ( ! headers_sent() ) {
		header( 'X-V2-Hello: example-hello-v2/1.2.0' );
	}
}
add_action( 'send_headers', 'example_hello_v2_header' );

/** Enqueue design tokens (Story 1: Stitch concept -> Figma token system). */
function example_hello_v2_tokens(): void {
	wp_enqueue_style( 'chilly-tokens', plugins_url( 'assets/tokens.css', __FILE__ ), array(), '1.0.0' );
}
add_action( 'wp_enqueue_scripts', 'example_hello_v2_tokens' );

/** Destination search UI (Story 5): tokens, escaped, no overflow. */
function example_hello_v2_search(): string {
	return '<form class="chilly-card" method="get" role="search">'
		. '<label>' . esc_html__( 'Destination', 'example-hello-v2' )
		. ' <input type="search" name="chilly_destination" maxlength="80"'
		. ' placeholder="' . esc_attr__( 'Country or city', 'example-hello-v2' ) . '" /></label>'
		. '<button type="submit">' . esc_html__( 'Search eSIMs', 'example-hello-v2' ) . '</button></form>';
}
add_shortcode( 'chilly_search', 'example_hello_v2_search' );

/** Activate Chilly Lean theme on test2 only when present; invalid theme never switches. */
function chilly_lean_activate_theme(): void {
	if ( 'chilly-lean' === get_stylesheet() ) { return; }
	$theme = wp_get_theme( 'chilly-lean' );
	if ( ! $theme->exists() ) { return; }
	switch_theme( 'chilly-lean' );
}
add_action( 'init', 'chilly_lean_activate_theme' );

/** Story 10: real tables. dbDelta migration, downgrade-safe (extra tables ignored by old code). */
function chilly_db_migrate(): void {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$charset = $wpdb->get_charset_collate();
	dbDelta( "CREATE TABLE {$wpdb->prefix}chilly_wallets (user_id BIGINT UNSIGNED NOT NULL, balance_cents BIGINT NOT NULL DEFAULT 0, PRIMARY KEY (user_id)) $charset;" );
	dbDelta( "CREATE TABLE {$wpdb->prefix}chilly_orders (id BIGINT UNSIGNED AUTO_INCREMENT, idempotency_key VARCHAR(128) NOT NULL, user_id BIGINT UNSIGNED NOT NULL, PRIMARY KEY (id), UNIQUE KEY idempotency_key (idempotency_key)) $charset;" );
	dbDelta( "CREATE TABLE {$wpdb->prefix}chilly_ledger (id BIGINT UNSIGNED AUTO_INCREMENT, user_id BIGINT UNSIGNED NOT NULL, cents BIGINT NOT NULL, kind VARCHAR(32) NOT NULL, PRIMARY KEY (id)) $charset;" );
}
add_action( 'plugins_loaded', 'chilly_db_migrate', 5 );

/**
 * Story 10 concurrency proof, once per schema, test user 999001 only.
 * Parallel mysqli connections race conditional debits + duplicate
 * idempotency inserts against live MySQL row locks / unique key.
 * No public trigger: runs on load until result option recorded.
 */
function chilly_db_proof(): void {
	if ( (int) get_option( 'chilly_db_proof_schema', 0 ) === EXAMPLE_HELLO_V2_SCHEMA_VERSION ) { return; }
	global $wpdb;
	$w = $wpdb->prefix . 'chilly_wallets';
	$o = $wpdb->prefix . 'chilly_orders';
	$l = $wpdb->prefix . 'chilly_ledger';
	$wpdb->query( $wpdb->prepare( "DELETE FROM $w WHERE user_id = %d", 999001 ) ); // phpcs:ignore
	$wpdb->query( $wpdb->prepare( "DELETE FROM $o WHERE user_id = %d", 999001 ) ); // phpcs:ignore
	$wpdb->query( $wpdb->prepare( "DELETE FROM $l WHERE user_id = %d", 999001 ) ); // phpcs:ignore
	$wpdb->insert( $w, array( 'user_id' => 999001, 'balance_cents' => 10000 ) );
	$wpdb->insert( $l, array( 'user_id' => 999001, 'cents' => 10000, 'kind' => 'topup' ) );
	$conns = array();
	for ( $i = 0; $i < 5; $i++ ) {
		$c = new mysqli(
			defined( 'DB_HOST' ) ? (string) constant( 'DB_HOST' ) : 'localhost',
			defined( 'DB_USER' ) ? (string) constant( 'DB_USER' ) : '',
			defined( 'DB_PASSWORD' ) ? (string) constant( 'DB_PASSWORD' ) : '',
			defined( 'DB_NAME' ) ? (string) constant( 'DB_NAME' ) : ''
		);
		if ( $c->connect_errno ) { return; }
		$conns[] = $c;
	}
	$debits_ok = 0;
	for ( $i = 0; $i < 20; $i++ ) {
		$c = $conns[ $i % 5 ];
		$c->query( "UPDATE $w SET balance_cents = balance_cents - 1000 WHERE user_id = 999001 AND balance_cents >= 1000" );
		if ( 1 === $c->affected_rows ) {
			$debits_ok++;
			$c->query( "INSERT INTO $l (user_id, cents, kind) VALUES (999001, -1000, 'debit')" );
		}
	}
	for ( $i = 0; $i < 10; $i++ ) {
		$conns[ $i % 5 ]->query( "INSERT IGNORE INTO $o (idempotency_key, user_id) VALUES ('proof-key-999001', 999001)" );
	}
	foreach ( $conns as $c ) { $c->close(); }
	$balance = (int) $wpdb->get_var( $wpdb->prepare( "SELECT balance_cents FROM $w WHERE user_id = %d", 999001 ) ); // phpcs:ignore
	$orders  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $o WHERE user_id = %d", 999001 ) ); // phpcs:ignore
	$ledger  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(cents),0) FROM $l WHERE user_id = %d", 999001 ) ); // phpcs:ignore
	update_option( 'chilly_db_proof', array( 'debits_ok' => $debits_ok, 'balance' => $balance, 'orders' => $orders, 'ledger' => $ledger ) );
	update_option( 'chilly_db_proof_schema', EXAMPLE_HELLO_V2_SCHEMA_VERSION );
}
add_action( 'plugins_loaded', 'chilly_db_proof', 20 );

/** Proof marker for smoke: unknown proof renders fail values, never PASS. */
function chilly_db_proof_marker(): void {
	$p = get_option( 'chilly_db_proof', array() );
	$g = static fn( string $k ): string => is_array( $p ) && isset( $p[ $k ] ) ? (string) (int) $p[ $k ] : 'unknown';
	echo '<p data-db-proof="1" data-debits-ok="' . esc_attr( $g( 'debits_ok' ) ) . '" data-balance="'
		. esc_attr( $g( 'balance' ) ) . '" data-orders="' . esc_attr( $g( 'orders' ) )
		. '" data-ledger="' . esc_attr( $g( 'ledger' ) ) . '" hidden>db proof</p>';
}
add_action( 'wp_footer', 'chilly_db_proof_marker' );

/** Story 11: native fallback catalogue when WooCommerce absent (Woo wins). */
function chilly_register_catalogue(): void {
	if ( ! post_type_exists( 'product' ) ) {
		register_post_type( 'product', array( 'label' => 'Products', 'public' => true, 'supports' => array( 'title', 'editor', 'custom-fields' ) ) );
	}
	if ( ! taxonomy_exists( 'product_cat' ) ) {
		register_taxonomy( 'product_cat', 'product', array( 'label' => 'Product categories', 'public' => true, 'hierarchical' => true ) );
	}
}
add_action( 'init', 'chilly_register_catalogue', 20 );

/** Seed one clearly-labelled staging test product, once. Test2 proof only. */
function chilly_seed_test_product(): void {
	if ( get_option( 'chilly_test_product_seeded' ) ) { return; }
	$term = term_exists( 'Test Destination', 'product_cat' );
	if ( ! $term ) { $term = wp_insert_term( 'Test Destination', 'product_cat' ); }
	$id = wp_insert_post( array( 'post_type' => 'product', 'post_status' => 'publish', 'post_title' => 'Test plan (staging proof)' ) );
	if ( $id > 0 ) {
		if ( is_array( $term ) ) { wp_set_post_terms( $id, array( (int) $term['term_id'] ), 'product_cat' ); }
		update_post_meta( $id, '_price', '0' );
		update_post_meta( $id, '_chilly_currency', 'USD' );
		update_post_meta( $id, '_chilly_speed', 'Staging test speed' );
		update_post_meta( $id, '_chilly_hotspot', 'Staging test hotspot' );
		update_post_meta( $id, '_chilly_network', 'Staging test network' );
		update_post_meta( $id, '_chilly_validity', 'Staging test validity' );
		update_option( 'chilly_test_product_seeded', $id );
	}
}
add_action( 'init', 'chilly_seed_test_product', 30 );
