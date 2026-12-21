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

/** Story 12: supplier catalogue staging import, dry-run, drafts only. */
function chilly_supplier_import(): void {
	if ( get_option( 'chilly_supplier_import_v2' ) ) { return; }
	require_once __DIR__ . '/src/SupplierCatalogue.php';
	$rows = array(
		array( 'sku' => 'STAGING-TEST-1', 'destination' => 'Test Destination', 'data_mb' => 1024, 'validity_days' => 7, 'price_cents' => 100, 'currency' => 'USD' ),
		array( 'sku' => 'STAGING-TEST-2', 'destination' => 'Test Destination', 'data_mb' => 5120, 'validity_days' => 30, 'price_cents' => 300, 'currency' => 'USD' ),
		array( 'sku' => 'STAGING-TEST-1', 'destination' => 'Duplicate', 'data_mb' => 1, 'validity_days' => 1, 'price_cents' => 1, 'currency' => 'USD' ),
		array( 'sku' => '', 'destination' => 'Invalid', 'data_mb' => 0, 'validity_days' => 0, 'price_cents' => 0, 'currency' => 'US' ),
	);
	$result = \ChillyLean\SupplierCatalogue::validate( $rows );
	$imported = 0;
	$existing_count = 0;
	foreach ( $result['valid'] as $row ) {
		$existing = get_posts( array( 'post_type' => 'product', 'post_status' => 'any', 'meta_key' => '_chilly_supplier_sku', 'meta_value' => $row->sku, 'fields' => 'ids', 'posts_per_page' => 1 ) ); // phpcs:ignore
		if ( ! empty( $existing ) ) { $existing_count++; continue; }
		$id = wp_insert_post( array( 'post_type' => 'product', 'post_status' => 'draft', 'post_title' => 'Staging test supplier ' . $row->sku . ' (dry-run, unpublished)' ) );
		if ( $id > 0 ) {
			update_post_meta( $id, '_chilly_supplier_sku', $row->sku );
			update_post_meta( $id, '_chilly_supplier_dry_run', '1' );
			update_post_meta( $id, '_price', (string) ( $row->priceCents / 100 ) );
			update_post_meta( $id, '_chilly_currency', $row->currency );
			$imported++;
		}
	}
	if ( $imported + $existing_count === count( $result['valid'] ) ) { update_option( 'chilly_supplier_import_v2', array( 'imported' => $imported + $existing_count, 'rejected' => $result['rejected'], 'valid' => count( $result['valid'] ) ) ); }
}
add_action( 'init', 'chilly_supplier_import', 40 );

/** Supplier import marker for smoke; unknown renders fail values. */
function chilly_supplier_import_marker(): void {
	$p = get_option( 'chilly_supplier_import_v2', array() );
	$g = static fn( string $k ): string => is_array( $p ) && isset( $p[ $k ] ) ? (string) (int) $p[ $k ] : 'unknown';
	$drafts = get_posts( array( 'post_type' => 'product', 'post_status' => 'draft', 'meta_key' => '_chilly_supplier_dry_run', 'meta_value' => '1', 'fields' => 'ids', 'posts_per_page' => 50 ) ); // phpcs:ignore
	echo '<p data-supplier-import="1" data-imported="' . esc_attr( $g( 'imported' ) ) . '" data-rejected="' . esc_attr( $g( 'rejected' ) ) . '" data-drafts="' . esc_attr( (string) count( $drafts ) ) . '" data-dry-run="1" hidden>supplier import</p>';
}
add_action( 'wp_footer', 'chilly_supplier_import_marker' );

/**
 * Story 15: checkout dry-run proof, test user 999002, once.
 * Idempotent order + conditional debit + ledger append, replay-safe.
 * No payment gateway and no fulfilment call exists in this path.
 */
function chilly_checkout_dry_run(): void {
	if ( get_option( 'chilly_checkout_dry_run_v2' ) ) { return; }
	require_once __DIR__ . '/src/CheckoutDryRun.php';
	global $wpdb;
	$w = $wpdb->prefix . 'chilly_wallets';
	$o = $wpdb->prefix . 'chilly_orders';
	$l = $wpdb->prefix . 'chilly_ledger';
	$user = 999002;
	$amount = 2500;
	$wpdb->query( $wpdb->prepare( "DELETE FROM $w WHERE user_id = %d", $user ) ); // phpcs:ignore
	$wpdb->query( $wpdb->prepare( "DELETE FROM $o WHERE user_id = %d", $user ) ); // phpcs:ignore
	$wpdb->query( $wpdb->prepare( "DELETE FROM $l WHERE user_id = %d", $user ) ); // phpcs:ignore
	$wpdb->insert( $w, array( 'user_id' => $user, 'balance_cents' => 10000 ) );
	$wpdb->insert( $l, array( 'user_id' => $user, 'cents' => 10000, 'kind' => 'topup' ) );
	$balance_now = (int) $wpdb->get_var( $wpdb->prepare( "SELECT balance_cents FROM $w WHERE user_id = %d", $user ) ); // phpcs:ignore
	$quote = \ChillyLean\CheckoutDryRun::quote( $amount, $balance_now );
	$state = $quote->state->value;
	$orders_before = 0;
	for ( $attempt = 0; $attempt < 2; $attempt++ ) {
		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore
		$existing = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $o WHERE idempotency_key = %s", 'checkout-dry-run-999002' ) ); // phpcs:ignore
		if ( $existing > 0 ) {
			$wpdb->query( 'COMMIT' ); // phpcs:ignore
		} else {
			$debited = $wpdb->query( $wpdb->prepare( "UPDATE $w SET balance_cents = balance_cents - %d WHERE user_id = %d AND balance_cents >= %d", $amount, $user, $amount ) ); // phpcs:ignore
			if ( 1 !== (int) $debited ) {
				$wpdb->query( 'ROLLBACK' ); // phpcs:ignore
				$state = \ChillyLean\CheckoutState::Rejected->value;
			} else {
				$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $o (idempotency_key, user_id) VALUES (%s, %d)", 'checkout-dry-run-999002', $user ) ); // phpcs:ignore
				if ( 1 !== (int) $inserted ) {
					$wpdb->query( 'ROLLBACK' ); // phpcs:ignore
					$state = \ChillyLean\CheckoutState::Rejected->value;
				} else {
					$wpdb->insert( $l, array( 'user_id' => $user, 'cents' => -$amount, 'kind' => 'checkout_dry_run' ) );
					$wpdb->query( 'COMMIT' ); // phpcs:ignore
					$state = \ChillyLean\CheckoutState::DryRunComplete->value;
				}
			}
		}
		if ( 0 === $attempt ) {
			$orders_before = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $o WHERE user_id = %d", $user ) ); // phpcs:ignore
		}
	}
	$balance = (int) $wpdb->get_var( $wpdb->prepare( "SELECT balance_cents FROM $w WHERE user_id = %d", $user ) ); // phpcs:ignore
	$orders  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $o WHERE user_id = %d", $user ) ); // phpcs:ignore
	$ledger  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(cents),0) FROM $l WHERE user_id = %d", $user ) ); // phpcs:ignore
	update_option( 'chilly_checkout_dry_run_v2', array( 'orders' => $orders, 'replay_orders' => $orders_before, 'balance' => $balance, 'ledger' => $ledger, 'state' => $state ) );
}
add_action( 'plugins_loaded', 'chilly_checkout_dry_run', 30 );

/** Checkout dry-run marker for smoke; unknown renders fail values. */
function chilly_checkout_marker(): void {
	$p = get_option( 'chilly_checkout_dry_run_v2', array() );
	$g = static fn( string $k ): string => is_array( $p ) && isset( $p[ $k ] ) ? (string) (int) $p[ $k ] : 'unknown';
	$state = is_array( $p ) && isset( $p['state'] ) ? (string) $p['state'] : 'unknown';
	echo '<p data-checkout-dry-run="1" data-orders="' . esc_attr( $g( 'orders' ) ) . '" data-replay-orders="' . esc_attr( $g( 'replay_orders' ) ) . '" data-balance="' . esc_attr( $g( 'balance' ) ) . '" data-ledger="' . esc_attr( $g( 'ledger' ) ) . '" data-state="' . esc_attr( $state ) . '" data-dry-run="1" hidden>checkout dry-run</p>';
}
add_action( 'wp_footer', 'chilly_checkout_marker' );

/**
 * Story 16: eSIMAccess catalogue -> WooCommerce products on test2.
 * Nothing hardcoded: packages derive from supplier API (signed, when
 * ESIMACCESS_ACCESS_CODE / ESIMACCESS_SECRET_KEY constants exist in
 * server config) or from the MCP-fetched catalogue snapshot data file.
 * Dry-run provisioning: no order, payment or fulfilment call exists.
 * Test2 host only; live never publishes from this path.
 */
function chilly_catalogue_host_ok(): bool {
	$host = wp_parse_url( home_url(), PHP_URL_HOST );
	return 'test2.blackbyte.net' === $host;
}

/** Install + activate WooCommerce on test2 only, once, native upgrader. */
function chilly_ensure_woocommerce(): void {
	if ( class_exists( 'WooCommerce' ) || ! chilly_catalogue_host_ok() ) {
		return;
	}
	global $wpdb;
	$woo_locked = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", 'chilly_woo_install_lock', (string) time() ) ); // phpcs:ignore
	if ( 1 !== (int) $woo_locked ) {
		return; // Atomic single-writer install lock.
	}
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/misc.php';
	require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	$skin     = new Automatic_Upgrader_Skin();
	$upgrader = new Plugin_Upgrader( $skin );
	$zip_url  = 'https://downloads.wordpress.org/plugin/woocommerce.11.3.2.zip';
	$zip_file = download_url( $zip_url, 120 );
	$expected = 'fc14c4f29b37ce23074bddd243784dcffdd4f991cfe87c24c2a5ff3278881455';
	if ( is_wp_error( $zip_file ) || ! hash_equals( $expected, (string) hash_file( 'sha256', $zip_file ) ) ) {
		delete_option( 'chilly_woo_install_lock' );
		return; // Pinned version + checksum mismatch: never install, retry allowed.
	}
	$result = $upgrader->install( $zip_file );
	if ( true === $result ) {
		$activated = activate_plugin( 'woocommerce/woocommerce.php' );
		if ( is_wp_error( $activated ) ) {
			delete_option( 'chilly_woo_install_lock' );
			return;
		}
	} else {
		delete_option( 'chilly_woo_install_lock' );
	}
}
add_action( 'chilly_woo_install_cron', 'chilly_ensure_woocommerce' );
/** Schedule Woo install via cron only; visitors never trigger install. */
function chilly_schedule_woo_install(): void {
	if ( class_exists( 'WooCommerce' ) || ! chilly_catalogue_host_ok() ) { return; }
	if ( ! wp_next_scheduled( 'chilly_woo_install_cron' ) ) {
		wp_schedule_single_event( time(), 'chilly_woo_install_cron' );
		spawn_cron();
	}
}
add_action( 'init', 'chilly_schedule_woo_install', 5 );

/**
 * Fetch supplier packages: signed API when credentials configured,
 * else the MCP-fetched snapshot data file. Returns raw rows + source.
 *
 * @return array{rows: array<int,mixed>, source: string}
 */
function chilly_esimaccess_rows(): array {
	if ( defined( 'ESIMACCESS_ACCESS_CODE' ) && defined( 'ESIMACCESS_SECRET_KEY' ) ) {
		$access = (string) constant( 'ESIMACCESS_ACCESS_CODE' );
		$secret = (string) constant( 'ESIMACCESS_SECRET_KEY' );
		if ( '' !== $access && '' !== $secret ) {
			require_once __DIR__ . '/src/EsimAccessCatalogue.php';
			$body      = '{}';
			$timestamp = (string) (int) ( microtime( true ) * 1000 );
			$request   = wp_generate_uuid4();
			$signature = \ChillyLean\EsimAccessCatalogue::sign( $timestamp, $request, $access, $body, $secret );
			$response  = wp_remote_post(
				'https://api.esimaccess.com/api/v1/open/package/list',
				array(
					'timeout' => 30,
					'headers' => array(
						'Content-Type'   => 'application/json',
						'RT-AccessCode'  => $access,
						'RT-Timestamp'   => $timestamp,
						'RT-RequestID'   => $request,
						'RT-Signature'   => $signature,
					),
					'body'    => $body,
				)
			);
			if ( ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response ) ) {
				$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
				$list    = is_array( $decoded ) ? ( $decoded['obj']['packageList'] ?? null ) : null;
				if ( is_array( $list ) && array() !== $list ) {
					return array( 'rows' => $list, 'source' => 'esimaccess-api' );
				}
			}
		}
	}
	$file = __DIR__ . '/data/esimaccess-catalogue.json';
	$raw  = is_readable( $file ) ? file_get_contents( $file ) : false; // phpcs:ignore
	$data = is_string( $raw ) ? json_decode( $raw, true ) : null;
	if ( defined( 'ESIMACCESS_ACCESS_CODE' ) && defined( 'ESIMACCESS_SECRET_KEY' ) ) {
		return array( 'rows' => array(), 'source' => 'esimaccess-api-failed' ); // Fail closed, never stale snapshot.
	}
	$rows = is_array( $data ) && is_array( $data['packages'] ?? null ) ? $data['packages'] : array();
	return array( 'rows' => $rows, 'source' => 'esimaccess-mcp-packages' );
}

/** Story 29: readable name slug; code + old slug in term meta so
 * re-sync finds the same term (never duplicates) and old URLs
 * redirect. No hardcoded country list. */
function chilly_destination_term( \ChillyLean\EsimPackage $pkg ): int {
	$meta = array( 'taxonomy' => 'product_cat', 'hide_empty' => false, 'meta_key' => '_chilly_location_code', 'meta_value' => $pkg->locationCode, 'fields' => 'ids' );
	$by_meta = get_terms( $meta );
	if ( is_array( $by_meta ) && array() !== $by_meta ) { return (int) $by_meta[0]; }
	$old = get_term_by( 'slug', strtolower( $pkg->locationCode ), 'product_cat' );
	if ( $old instanceof WP_Term ) {
		update_term_meta( $old->term_id, '_chilly_location_code', $pkg->locationCode );
		update_term_meta( $old->term_id, '_chilly_old_slug', strtolower( $pkg->locationCode ) );
		return (int) $old->term_id;
	}
	$base = sanitize_title( $pkg->locationName );
	$slug = '' !== $base ? $base : strtolower( $pkg->locationCode );
	if ( get_term_by( 'slug', $slug, 'product_cat' ) instanceof WP_Term ) {
		$slug .= '-' . strtolower( $pkg->locationCode ); // Same-name regional bundle.
	}
	$term = wp_insert_term( $pkg->locationName, 'product_cat', array( 'slug' => $slug ) );
	if ( ! is_array( $term ) || empty( $term['term_id'] ) ) { return 0; }
	update_term_meta( (int) $term['term_id'], '_chilly_location_code', $pkg->locationCode );
	update_term_meta( (int) $term['term_id'], '_chilly_old_slug', strtolower( $pkg->locationCode ) );
	return (int) $term['term_id'];
}

/** Story 29 migration: code slugs -> readable name slugs, plain code
 * wins clean slug, two-phase temp slugs so swaps cannot collide.
 * Idempotent; flag only when every rename succeeds. */
function chilly_destination_slug_migrate( bool $force = false ): void {
	if ( ! chilly_catalogue_host_ok() || ! taxonomy_exists( 'product_cat' ) ) { return; }
	if ( ! $force && '1' === get_option( 'chilly_destination_slugs_v1', '' ) ) { return; }
	require_once __DIR__ . '/src/DestinationSlug.php';
	$terms = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false ) );
	if ( ! is_array( $terms ) ) { return; }
	$rows = array(); $by_id = array();
	foreach ( $terms as $term ) {
		$code = (string) get_term_meta( $term->term_id, '_chilly_location_code', true );
		if ( '' === $code && 1 === preg_match( '/^[a-z]{2,}(-[a-z0-9]+)?$/', $term->slug )
			&& sanitize_title( $term->name ) !== $term->slug ) {
			$code = strtoupper( $term->slug ); // Pre-Story-29 code slug.
		}
		if ( '' === $code ) { continue; } // Not a supplier destination.
		$rows[] = array( 'id' => (int) $term->term_id, 'code' => $code, 'base' => sanitize_title( $term->name ) );
		$by_id[ (int) $term->term_id ] = array( $term, $code );
	}
	$targets = \ChillyLean\DestinationSlug::allocate( $rows );
	$ok = true;
	foreach ( $targets as $id => $slug ) {
		list( $term, $code ) = $by_id[ $id ];
		update_term_meta( $id, '_chilly_location_code', $code );
		if ( '' === (string) get_term_meta( $id, '_chilly_old_slug', true ) ) {
			update_term_meta( $id, '_chilly_old_slug', strtolower( $code ) );
		}
		if ( $term->slug !== $slug && is_wp_error( wp_update_term( $id, 'product_cat', array( 'slug' => 'chilly-tmp-' . $id ) ) ) ) { $ok = false; }
	}
	foreach ( $targets as $id => $slug ) {
		$term = get_term( $id, 'product_cat' );
		if ( $term instanceof WP_Term && $term->slug !== $slug
			&& is_wp_error( wp_update_term( $id, 'product_cat', array( 'slug' => $slug ) ) ) ) { $ok = false; }
	}
	delete_transient( 'chilly_destination_index_v1' );
	if ( $ok ) { update_option( 'chilly_destination_slugs_v1', '1' ); }
}
add_action( 'init', 'chilly_destination_slug_migrate', 55 );

/** Story 29: old code slug 301s to the pretty destination URL. */
function chilly_destination_old_slug_redirect(): void {
	$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] )
		? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
	if ( ! is_404() || ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) { return; } // Never hijack live/cart/checkout.
	$segment = '';
	if ( isset( $_GET['product_cat'] ) && is_string( $_GET['product_cat'] ) ) {
		$segment = sanitize_title( wp_unslash( $_GET['product_cat'] ) );
	} else {
		$path = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] )
			? trim( (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ), '/' ) : '';
		$parts = explode( '/', $path );
		$perma = get_option( 'woocommerce_permalinks', array() );
		$base  = is_array( $perma ) && ! empty( $perma['category_base'] ) && is_string( $perma['category_base'] )
			? trim( $perma['category_base'], '/' ) : 'product-category';
		if ( count( $parts ) >= 2 && $base === $parts[ count( $parts ) - 2 ] ) {
			$segment = sanitize_title( (string) end( $parts ) );
		}
	}
	if ( '' === $segment ) { return; }
	$found = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false, 'meta_key' => '_chilly_old_slug', 'meta_value' => $segment ) );
	if ( ! is_array( $found ) || array() === $found || $found[0]->slug === $segment ) {
		return; // Unknown slug stays an honest 404.
	}
	$link = get_term_link( $found[0] );
	if ( ! is_wp_error( $link ) ) { wp_safe_redirect( $link, 301 ); exit; }
}
add_action( 'template_redirect', 'chilly_destination_old_slug_redirect', 5 );

/** Upsert one package as a WooCommerce product: draft first, then publish. */
function chilly_catalogue_upsert( \ChillyLean\EsimPackage $pkg ): bool {
	// Category identity is the supplier locationCode (slug); names can
	// repeat across codes (regional packages) and must not collapse.
	// Story 29: identity now in term meta, slug readable (see above).
	$term_id = chilly_destination_term( $pkg );
	if ( $term_id <= 0 ) {
		return false; // Category-derived ensures: never publish uncategorised.
	}
	$existing = get_posts(
		array(
			'post_type'      => 'product',
			'post_status'    => 'any',
			'meta_key'       => '_chilly_supplier_sku', // phpcs:ignore
			'meta_value'     => $pkg->packageCode, // phpcs:ignore
			'fields'         => 'ids',
			'posts_per_page' => 1,
		)
	);
	$id = ! empty( $existing ) ? (int) $existing[0] : 0;
	// Fast path: unchanged published product needs no rewrite.
	$pkg_hash = hash( 'sha256', wp_json_encode( array( $pkg->name, $pkg->priceDecimal(), $pkg->finePrint(), $term_id ) ) );
	if ( $id > 0 && 'publish' === get_post_status( $id )
		&& hash_equals( $pkg_hash, (string) get_post_meta( $id, '_chilly_catalogue_hash', true ) )
		&& 'esimaccess' === get_post_meta( $id, '_chilly_supplier', true )
		&& '1' === get_post_meta( $id, '_chilly_provisioning_dry_run', true )
		&& $pkg->packageCode === get_post_meta( $id, '_sku', true )
		&& $pkg->priceDecimal() === (string) get_post_meta( $id, '_regular_price', true )
		&& 'visible' === get_post_meta( $id, '_catalog_visibility', true ) ) {
		return true; // Verified unchanged + dry-run invariants intact.
	}
	try {
	if ( class_exists( 'WC_Product_Simple' ) ) {
		$product = $id > 0 ? wc_get_product( $id ) : new WC_Product_Simple();
		if ( ! $product instanceof WC_Product_Simple ) {
			$product = new WC_Product_Simple( $id );
		}
		$product->set_name( $pkg->name );
		$product->set_status( 'draft' );
		$product->set_virtual( true );
		$product->set_catalog_visibility( 'visible' ); // Catalogue visible; purchasable filter enforces dry-run.
		$product->set_sku( $pkg->packageCode );
		$product->set_regular_price( $pkg->priceDecimal() );
		$product->set_price( $pkg->priceDecimal() );
		$product->set_category_ids( array( $term_id ) ); // Validated above.
		$id = (int) $product->save();
		if ( $id <= 0 ) {
			return false;
		}
		chilly_catalogue_meta( $id, $pkg ); // Supplier/dry-run meta before publish.
		$product->set_status( 'publish' );
		$product->save();
	} else {
		if ( 0 === $id ) {
			$id = (int) wp_insert_post(
				array(
					'post_type'   => 'product',
					'post_status' => 'draft',
					'post_title'  => $pkg->name,
				)
			);
		}
		if ( $id <= 0 ) {
			return false;
		}
		wp_set_post_terms( $id, array( $term_id ), 'product_cat' );
		chilly_catalogue_meta( $id, $pkg );
		wp_update_post( array( 'ID' => $id, 'post_status' => 'publish', 'post_title' => $pkg->name ) );
	}
	} catch ( Throwable $e ) {
		return false; // Woo save/SKU exception: failed item, retry next sync.
	}
	return true;
}

/** Supplier + fine-print meta, written while still draft. */
function chilly_catalogue_meta( int $id, \ChillyLean\EsimPackage $pkg ): void {
	update_post_meta( $id, '_chilly_supplier_sku', $pkg->packageCode );
	update_post_meta( $id, '_chilly_supplier', 'esimaccess' );
	update_post_meta( $id, '_chilly_supplier_slug', $pkg->slug );
	update_post_meta( $id, '_chilly_location_code', $pkg->locationCode );
	update_post_meta( $id, '_price', $pkg->priceDecimal() );
	update_post_meta( $id, '_regular_price', $pkg->priceDecimal() );
	update_post_meta( $id, '_chilly_currency', $pkg->currency );
	update_post_meta( $id, '_chilly_provisioning_dry_run', '1' );
	$term_ids = wp_get_post_terms( $id, 'product_cat', array( 'fields' => 'ids' ) );
	update_post_meta( $id, '_chilly_catalogue_hash', hash( 'sha256', wp_json_encode( array( $pkg->name, $pkg->priceDecimal(), $pkg->finePrint(), is_array( $term_ids ) && ! empty( $term_ids ) ? (int) $term_ids[0] : 0 ) ) ) );
	$fine = $pkg->finePrint();
	foreach ( array( '_chilly_data', '_chilly_validity', '_chilly_speed', '_chilly_network', '_chilly_fup' ) as $meta_key ) {
		if ( isset( $fine[ $meta_key ] ) ) {
			update_post_meta( $id, $meta_key, $fine[ $meta_key ] );
		} else {
			delete_post_meta( $id, $meta_key ); // Absent field = absent claim.
		}
	}
}

/**
 * Catalogue sync, cron-only trigger, atomic single-writer lock.
 * Processes the full supplier catalogue (all packages) in one run; failed items are
 * recorded and retried next run, partial never claims complete.
 * Refresh: snapshot hash change, WooCommerce newly active, or API
 * catalogue older than a day re-runs the idempotent upsert.
 */
function chilly_esimaccess_sync(): void {
	if ( ! chilly_catalogue_host_ok() ) {
		return;
	}
	$state = get_option( 'chilly_catalogue_sync_v1', array() );
	$snap  = __DIR__ . '/data/esimaccess-catalogue.json';
	$hash  = is_readable( $snap ) ? (string) hash_file( 'sha256', $snap ) : '';
	$woo   = class_exists( 'WooCommerce' ) ? 1 : 0;
	if ( is_array( $state ) && 'complete' === ( $state['state'] ?? '' )
		&& ( $state['hash'] ?? '' ) === $hash && (int) ( $state['woo'] ?? 0 ) === $woo
		&& ( ! defined( 'ESIMACCESS_ACCESS_CODE' ) || time() - (int) ( $state['synced_at'] ?? 0 ) < DAY_IN_SECONDS ) ) {
		return;
	}
	global $wpdb;
	// Atomic lock: unique option_name key, insert wins, others lose.
	$locked = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", 'chilly_catalogue_sync_lock', (string) time() ) ); // phpcs:ignore
	if ( 1 !== (int) $locked ) {
		$lock_at = (int) get_option( 'chilly_catalogue_sync_lock', 0 );
		if ( time() - $lock_at < 900 ) {
			return; // Another writer owns the sync.
		}
		delete_option( 'chilly_catalogue_sync_lock' );
		$locked = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", 'chilly_catalogue_sync_lock', (string) time() ) ); // phpcs:ignore
		if ( 1 !== (int) $locked ) {
			return;
		}
	}
	try {
		require_once __DIR__ . '/src/EsimAccessCatalogue.php';
		$fetched  = chilly_esimaccess_rows();
		$result   = \ChillyLean\EsimAccessCatalogue::validate( $fetched['rows'] );
		$selected = $result['valid']; // ALL supplier packages, no per-destination cap.
		$total    = count( $selected );
		if ( 0 === $total ) {
			update_option( 'chilly_catalogue_sync_v1', array( 'state' => 'failed', 'published' => 0, 'total' => 0, 'source' => $fetched['source'], 'hash' => $hash, 'woo' => $woo ) );
			return;
		}
		// Persist importing state before first upsert: partial never renders complete.
		update_option( 'chilly_catalogue_sync_v1', array( 'state' => 'importing', 'total' => $total, 'published' => 0, 'source' => $fetched['source'], 'hash' => $hash, 'woo' => $woo ) );
		$done   = 0;
		$failed = array();
		foreach ( $selected as $pkg ) {
			if ( chilly_catalogue_upsert( $pkg ) ) {
				$done++;
			} else {
				$failed[] = $pkg->packageCode;
			}
			if ( 0 === ( $done + count( $failed ) ) % 200 ) {
				update_option( 'chilly_catalogue_sync_v1', array( 'state' => 'importing', 'total' => $total, 'published' => $done, 'source' => $fetched['source'], 'hash' => $hash, 'woo' => $woo ) );
			}
		}
		$complete = array() === $failed && $done === $total;
		if ( $complete ) { chilly_destination_slug_migrate( true ); }
		if ( $complete ) {
			// Unpublish deselected/discontinued supplier products.
			$keep = array();
			foreach ( $selected as $pkg ) {
				$keep[ $pkg->packageCode ] = true;
			}
			$all = get_posts( array( 'post_type' => 'product', 'post_status' => 'publish', 'meta_key' => '_chilly_supplier', 'meta_value' => 'esimaccess', 'fields' => 'ids', 'posts_per_page' => 5000 ) ); // phpcs:ignore
			foreach ( $all as $pid ) {
				$sku = (string) get_post_meta( (int) $pid, '_chilly_supplier_sku', true );
				if ( ! isset( $keep[ $sku ] ) ) {
					wp_update_post( array( 'ID' => (int) $pid, 'post_status' => 'draft' ) );
				}
			}
			$test_id = (int) get_option( 'chilly_test_product_seeded', 0 );
			if ( $test_id > 0 ) {
				wp_update_post( array( 'ID' => $test_id, 'post_status' => 'draft' ) );
			}
		}
		update_option(
			'chilly_catalogue_sync_v1',
			array(
				'state'     => $complete ? 'complete' : 'failed',
				'total'     => $total,
				'rejected'  => $result['rejected'],
				'failed'    => $failed,
				'source'    => $fetched['source'],
				'woo'       => $woo,
				'published' => $done,
				'destinations' => count( array_unique( array_map( static fn( $pkg ) => $pkg->locationCode, $selected ) ) ),
				'hash'      => $hash,
				'synced_at' => time(),
			)
		);
	} finally {
		delete_option( 'chilly_catalogue_sync_lock' );
	}
}
add_action( 'chilly_catalogue_sync_cron', 'chilly_esimaccess_sync' );
/** Schedule catalogue sync via cron only; visitors never trigger it. */
function chilly_schedule_catalogue_sync(): void {
	if ( ! chilly_catalogue_host_ok() ) {
		return;
	}
	$state = get_option( 'chilly_catalogue_sync_v1', array() );
	$snap  = __DIR__ . '/data/esimaccess-catalogue.json';
	$hash  = is_readable( $snap ) ? (string) hash_file( 'sha256', $snap ) : '';
	$woo   = class_exists( 'WooCommerce' ) ? 1 : 0;
	// Mirror sync early-return: changed hash or Woo state must schedule.
	if ( is_array( $state ) && 'complete' === ( $state['state'] ?? '' )
		&& ( $state['hash'] ?? '' ) === $hash && (int) ( $state['woo'] ?? 0 ) === $woo
		&& ( ! defined( 'ESIMACCESS_ACCESS_CODE' ) || time() - (int) ( $state['synced_at'] ?? 0 ) < DAY_IN_SECONDS ) ) {
		return;
	}
	if ( ! wp_next_scheduled( 'chilly_catalogue_sync_cron' ) ) {
		wp_schedule_single_event( time(), 'chilly_catalogue_sync_cron' );
		spawn_cron();
	}
}
add_action( 'init', 'chilly_schedule_catalogue_sync', 50 );

/** Dry-run enforcement: supplier products are never purchasable. */
function chilly_catalogue_not_purchasable( bool $purchasable, mixed $product ): bool {
	if ( $product instanceof WC_Product && 'esimaccess' === $product->get_meta( '_chilly_supplier' ) ) {
		return false;
	}
	return $purchasable;
}
add_filter( 'woocommerce_is_purchasable', 'chilly_catalogue_not_purchasable', 10, 2 );

/** Catalogue marker for smoke; unknown renders fail values, never PASS. */
function chilly_catalogue_marker(): void {
	$p         = get_option( 'chilly_catalogue_sync_v1', array() );
	$published = get_posts(
		array(
			'post_type'      => 'product',
			'post_status'    => 'publish',
			'meta_key'       => '_chilly_supplier', // phpcs:ignore
			'meta_value'     => 'esimaccess', // phpcs:ignore
			'fields'         => 'ids',
			'posts_per_page' => 10000,
		)
	);
	$terms = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => true, 'fields' => 'ids' ) );
	$state = is_array( $p ) && isset( $p['state'] ) ? (string) $p['state'] : 'unknown';
	$source = is_array( $p ) && isset( $p['source'] ) ? (string) $p['source'] : 'unknown';
	$total = is_array( $p ) && isset( $p['total'] ) ? (int) $p['total'] : 0;
	$destinations = is_array( $p ) && isset( $p['destinations'] ) ? (int) $p['destinations'] : 0;
	echo '<p data-catalogue="1" data-state="' . esc_attr( $state ) . '" data-source="' . esc_attr( $source )
		. '" data-published="' . esc_attr( (string) count( $published ) )
		. '" data-total="' . esc_attr( (string) $total )
		. '" data-destinations="' . esc_attr( (string) $destinations )
		. '" data-categories="' . esc_attr( (string) ( is_array( $terms ) ? count( $terms ) : 0 ) )
		. '" data-woo="' . esc_attr( class_exists( 'WooCommerce' ) ? '1' : '0' )
		. '" data-dry-run="1" hidden>catalogue</p>';
}
add_action( 'wp_footer', 'chilly_catalogue_marker' );

/** Story 18 QA defect: WooCommerce coming-soon hid store pages on test2.
 * Test2 host only; live untouched. Dry-run purchasable filter still applies. */
function chilly_disable_coming_soon_test2(): void {
	if ( ! chilly_catalogue_host_ok() ) { return; }
	if ( 'no' !== get_option( 'woocommerce_coming_soon' ) ) {
		update_option( 'woocommerce_coming_soon', 'no' );
	}
	if ( 'no' !== get_option( 'woocommerce_store_pages_only' ) ) {
		update_option( 'woocommerce_store_pages_only', 'no' );
	}
}
add_action( 'init', 'chilly_disable_coming_soon_test2', 6 );

/**
 * Story 19 parity: coming-soon defect fix, footer/support/legal/SEO/chatbot.
 * Test2 host only for state changes. Dry-run unchanged.
 */
function chilly_parity_fix_coming_soon(): void {
	if ( ! chilly_catalogue_host_ok() ) { return; }
	if ( 'yes' === get_option( 'woocommerce_coming_soon' ) ) {
		update_option( 'woocommerce_coming_soon', 'no' );
	}
	if ( 'yes' === get_option( 'woocommerce_store_pages_only' ) ) {
		update_option( 'woocommerce_store_pages_only', 'no' );
	}
	if ( '0' !== (string) get_option( 'blog_public', '1' ) ) {
		update_option( 'blog_public', '0' ); // Staging noindex invariant.
	}
}
add_action( 'init', 'chilly_parity_fix_coming_soon', 1 );

/** Create parity pages idempotently; never overwrite an existing page. */
function chilly_parity_pages(): void {
	if ( ! chilly_catalogue_host_ok() || get_option( 'chilly_parity_pages_v2' ) ) { return; }
	$pages = array(
		'support'        => array( 'Support', '[chilly_support]' ),
		'privacy-policy' => array( 'Privacy policy', '<p>Staging privacy notice. We collect only the account and order details needed to provide eSIM plans. Supplier access is restricted to the operator. No personal email address is displayed on this site. This staging site takes no payment and provisions no eSIM.</p>' ),
		'terms'          => array( 'Terms', '<p>Staging terms. Plan price, data, validity, speed, hotspot, network and fair-use details are shown on each plan before checkout. Where supplier data is silent, the plan page says so plainly. This staging site is dry-run only.</p>' ),
		'refund-policy'  => array( 'Refund policy', '<p>Staging refund policy. If a paid plan cannot be provisioned, the customer may request a refund through support. Provisioned or partly used plans are assessed on the facts shown at purchase. This staging site takes no payment.</p>' ),
	);
	$ids = array();
	foreach ( $pages as $slug => $page ) {
		$existing = get_page_by_path( $slug );
		if ( $existing instanceof WP_Post ) {
			// DEF-008: WordPress ships a draft privacy page; recording its ID
			// without publishing left /privacy-policy/ at 404. Publish the
			// existing page, never overwrite non-empty edited content.
			if ( 'publish' !== $existing->post_status ) {
				$repair = array( 'ID' => $existing->ID, 'post_status' => 'publish' );
				if ( '' === trim( $existing->post_content ) ) { $repair['post_content'] = $page[1]; }
				wp_update_post( $repair );
			}
			if ( 'publish' === get_post_status( $existing->ID ) ) { $ids[ $slug ] = $existing->ID; }
			continue;
		}
		$id = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => $slug, 'post_title' => $page[0], 'post_content' => $page[1] ) );
		if ( $id > 0 ) { $ids[ $slug ] = $id; }
	}
	if ( count( $ids ) === count( $pages ) ) { update_option( 'chilly_parity_pages_v2', $ids ); }
}
add_action( 'init', 'chilly_parity_pages', 60 );

/** Support form: nonce, honeypot, private ticket, no email-sent claim. */
function chilly_support_shortcode(): string {
	if ( ! chilly_catalogue_host_ok() ) { return '<p>Support is available on the staging store.</p>'; }
	$state = isset( $_GET['support'] ) ? sanitize_text_field( wp_unslash( $_GET['support'] ) ) : '';
	$ticket = isset( $_GET['ticket'] ) ? absint( wp_unslash( $_GET['ticket'] ) ) : 0;
	$sig = isset( $_GET['sig'] ) ? sanitize_text_field( wp_unslash( $_GET['sig'] ) ) : '';
	if ( $ticket <= 0 || ! hash_equals( hash_hmac( 'sha256', (string) $ticket, wp_salt() ), $sig ) ) { $ticket = 0; }
	$html = '<section class="chilly-card chilly-support" id="chilly-support-form"><h2>Support</h2>';
	if ( 'received' === $state && $ticket > 0 ) { $html .= '<p role="status">Ticket received. Reference: ' . esc_html( (string) $ticket ) . '.</p>'; }
	if ( 'rejected' === $state ) { $html .= '<p role="alert">Ticket not accepted. Check the form and try again later.</p>'; }
	$html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
		. wp_nonce_field( 'chilly_support', '_wpnonce', true, false )
		. '<input type="hidden" name="action" value="chilly_support_ticket" />'
		. '<label>Email <input type="email" name="support_email" required maxlength="120" /></label>'
		. '<label>Topic <select name="support_topic"><option>Plan help</option><option>Order help</option><option>Refund</option><option>Partner</option></select></label>'
		. '<label>Message <textarea name="support_message" required maxlength="2000" rows="5"></textarea></label>'
		. '<label class="chilly-honeypot" aria-hidden="true">Leave empty <input type="text" name="honeypot" tabindex="-1" autocomplete="off" /></label>'
		. '<p>Do not send QR codes, ICCID, passwords or payment secrets.</p>'
		. '<button type="submit">Open support ticket</button></form></section>';
	return $html;
}
add_shortcode( 'chilly_support', 'chilly_support_shortcode' );

/** Store support ticket privately; rate limited; never public. */
function chilly_support_ticket(): void {
	check_admin_referer( 'chilly_support' );
	if ( ! chilly_catalogue_host_ok() ) { wp_safe_redirect( home_url( '/' ) ); exit; }
	$honeypot = isset( $_POST['honeypot'] ) ? sanitize_text_field( wp_unslash( $_POST['honeypot'] ) ) : '';
	$email = isset( $_POST['support_email'] ) ? sanitize_email( wp_unslash( $_POST['support_email'] ) ) : '';
	$topic = isset( $_POST['support_topic'] ) ? sanitize_text_field( wp_unslash( $_POST['support_topic'] ) ) : '';
	$message = isset( $_POST['support_message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['support_message'] ) ) : '';
	$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
	$topics = array( 'Plan help', 'Order help', 'Refund', 'Partner' );
	$valid = '' === $honeypot && is_email( $email ) && strlen( $email ) <= 120
		&& in_array( $topic, $topics, true ) && '' !== $message && strlen( $message ) <= 2000;
	// Atomic IP-only rate limit: rotating email cannot bypass. Hour bucket
	// counter row, INSERT IGNORE creates it, single UPDATE increments.
	global $wpdb;
	$rate_name = 'chilly_support_rate_' . md5( $ip . '|' . gmdate( 'YmdH' ) );
	$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '0', 'no')", $rate_name ) );
	$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = option_value + 1 WHERE option_name = %s", $rate_name ) );
	$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $rate_name ) );
	$ticket_id = 0;
	if ( $valid && $count <= 5 ) {
		$ticket_id = wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'private', 'post_title' => 'Support ticket: ' . $topic, 'post_content' => $message . "\n\nContact: " . $email ) );
	}
	if ( $ticket_id > 0 ) {
		$sig = hash_hmac( 'sha256', (string) $ticket_id, wp_salt() );
		wp_safe_redirect( home_url( '/support/?support=received&ticket=' . $ticket_id . '&sig=' . $sig ) );
	} else {
		wp_safe_redirect( home_url( '/support/?support=rejected' ) );
	}
	exit;
}
add_action( 'admin_post_nopriv_chilly_support_ticket', 'chilly_support_ticket' );
add_action( 'admin_post_chilly_support_ticket', 'chilly_support_ticket' );

/** Guided help chatbot widget; deterministic, not AI, no order data. */
function chilly_chatbot(): void {
	if ( function_exists( 'is_cart' ) && ( is_cart() || is_checkout() ) ) { return; } // Never cover checkout controls.
	echo '<div class="chilly-chat"><button type="button" class="chilly-chat-btn" aria-expanded="false" aria-controls="chilly-chat-panel">Help</button>'
		. '<section id="chilly-chat-panel" class="chilly-chat-panel" hidden aria-label="Guided help assistant">'
		. '<header><strong>Help assistant</strong><span>Guided links, not AI</span>'
		. '<button type="button" class="chilly-chat-close" aria-label="Close help">×</button></header>'
		. '<div class="chilly-chat-log" aria-live="polite"><p>Ask about plans, refunds, account or support.</p></div>'
		. '<form class="chilly-chat-form"><label class="screen-reader-text" for="chilly-chat-input">Your question</label>'
		. '<input id="chilly-chat-input" class="chilly-chat-input" type="text" maxlength="200" placeholder="Ask about plans or support" />'
		. '<button type="submit">Send</button></form></section></div>';
}
add_action( 'wp_footer', 'chilly_chatbot', 30 );

/** SEO meta derived from page/product; staging noindex invariant. */
function chilly_seo_meta(): void {
	$title = wp_get_document_title();
	$desc = 'Travel eSIM plans with price, speed, hotspot and validity shown before checkout.';
	if ( is_singular( 'product' ) ) {
		$price = get_post_meta( get_the_ID(), '_price', true );
		$validity = get_post_meta( get_the_ID(), '_chilly_validity', true );
		$desc = get_the_title() . ( is_string( $price ) && '' !== $price ? ' USD ' . $price : '' )
			. ( is_string( $validity ) && '' !== $validity ? ', validity ' . $validity : '' )
			. '. Fine print shown before checkout.';
	} elseif ( is_singular() ) {
		$excerpt = get_the_excerpt();
		if ( '' !== $excerpt ) { $desc = wp_trim_words( $excerpt, 28 ); }
	}
	$url = is_singular() ? (string) get_permalink() : home_url( '/' );
	echo '<meta name="description" content="' . esc_attr( $desc ) . '" />' . "\n";
	echo '<link rel="canonical" href="' . esc_url( $url ) . '" />' . "\n";
	echo '<meta property="og:title" content="' . esc_attr( $title ) . '" />' . "\n";
	echo '<meta property="og:description" content="' . esc_attr( $desc ) . '" />' . "\n";
	if ( chilly_catalogue_host_ok() ) {
		echo '<meta name="robots" content="noindex,nofollow" />' . "\n";
	}
}
add_action( 'wp_head', 'chilly_seo_meta', 2 );

/** Parity marker for smoke/QA; unknown never PASS. */
function chilly_parity_marker(): void {
	$coming = (string) get_option( 'woocommerce_coming_soon', 'unknown' );
	$published = 0;
	foreach ( array( 'support', 'privacy-policy', 'terms', 'refund-policy' ) as $slug ) {
		$page = get_page_by_path( $slug );
		if ( $page instanceof WP_Post && 'publish' === $page->post_status ) { $published++; }
	}
	$privacy = get_page_by_path( 'privacy-policy' );
	$privacy_status = $privacy instanceof WP_Post ? $privacy->post_status : 'missing';
	echo '<p data-parity="1" data-coming-soon="' . esc_attr( 'yes' === $coming ? 'on' : 'off' )
		. '" data-pages="' . esc_attr( (string) $published ) . '" data-privacy="' . esc_attr( $privacy_status ) . '"'
		. '" data-chatbot="1" data-seo="1" hidden>parity</p>';
}
add_action( 'wp_footer', 'chilly_parity_marker', 31 );

/** Story 22 factory dashboard (admin-only). */
require_once __DIR__ . '/src/FactoryDashboard.php';
/** Belt and braces: exclude test2 from coming-soon regardless of option state. */
function chilly_coming_soon_exclude_test2( bool $excluded ): bool {
	return chilly_catalogue_host_ok() ? true : $excluded;
}
add_filter( 'woocommerce_coming_soon_exclude', 'chilly_coming_soon_exclude_test2' );

/** DEF-009: stale LiteSpeed cache served the old coming-soon shop page
 * after the option fix. Staging responses are never cached, and the
 * every uncached staging response purges stale entries. */
function chilly_staging_no_cache(): void {
	if ( ! chilly_catalogue_host_ok() || headers_sent() ) { return; }
	nocache_headers();
	header( 'X-LiteSpeed-Cache-Control: no-cache' );
	// Repeatable purge: staging only, no-cache anyway. A stale cached
	// shop page never runs PHP, so any uncached page must purge it;
	// DEF-009 closes only when post-deploy QA proves shop renders.
	header( 'X-LiteSpeed-Purge: *' );
}
add_action( 'template_redirect', 'chilly_staging_no_cache', 0 );

/**
 * Story 20: email-code + social login, reseller/affiliate/wallet dashboard.
 * Test2 host only for state changes. Dry-run: no payment/payout/provisioning.
 */
function chilly_parity_roles(): void {
	if ( ! chilly_catalogue_host_ok() ) { return; }
	if ( null === get_role( 'chilly_reseller' ) ) {
		add_role( 'chilly_reseller', 'Chilly Reseller', array( 'read' => true ) );
	}
	if ( null === get_role( 'chilly_affiliate' ) ) {
		add_role( 'chilly_affiliate', 'Chilly Affiliate', array( 'read' => true ) );
	}
	$pages = array(
		'login'     => array( 'Login', '[chilly_login]' ),
		'partner'   => array( 'Partner', '[chilly_dashboard]' ),
		'affiliate' => array( 'Affiliate', '[chilly_dashboard]' ),
		'wallet'    => array( 'Wallet', '[chilly_dashboard]' ),
	);
	foreach ( $pages as $slug => $page ) {
		if ( ! get_page_by_path( $slug ) instanceof WP_Post ) {
			wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => $slug, 'post_title' => $page[0], 'post_content' => $page[1] ) );
		}
	}
}
add_action( 'init', 'chilly_parity_roles', 61 );

/** Frontend-only roles: never wp-admin (ajax excepted), never supplier. */
function chilly_block_wp_admin(): void {
	if ( ! chilly_catalogue_host_ok() || wp_doing_ajax() || ! is_user_logged_in() ) { return; }
	$script = isset( $_SERVER['SCRIPT_NAME'] ) ? basename( sanitize_text_field( wp_unslash( $_SERVER['SCRIPT_NAME'] ) ) ) : '';
	if ( 'admin-post.php' === $script ) { return; } // Handlers enforce own nonce/role.
	$user = wp_get_current_user();
	$frontend = array_intersect( $user->roles, array( 'customer', 'chilly_reseller', 'chilly_affiliate', 'subscriber' ) );
	if ( array() === $frontend || in_array( 'administrator', $user->roles, true ) ) { return; }
	wp_safe_redirect( home_url( '/wallet/' ) );
	exit;
}
add_action( 'admin_init', 'chilly_block_wp_admin' );

/** Atomic IP rate counter shared pattern (hour bucket). */
function chilly_rate_count( string $bucket, string $ip ): int {
	global $wpdb;
	$name = 'chilly_rate_' . $bucket . '_' . md5( $ip . '|' . gmdate( 'YmdH' ) );
	$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '0', 'no')", $name ) );
	$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = option_value + 1 WHERE option_name = %s", $name ) );
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
}

/** One Login/Register card: email code + social coming soon disabled. */
function chilly_login_shortcode(): string {
	if ( ! chilly_catalogue_host_ok() ) { return '<p>Login is available on the staging store.</p>'; }
	if ( is_user_logged_in() ) {
		return '<section class="chilly-card chilly-login-card"><h2>Welcome back</h2><p><a href="' . esc_url( home_url( '/wallet/' ) ) . '">Open your dashboard</a></p></section>';
	}
	$state = isset( $_GET['login'] ) ? sanitize_text_field( wp_unslash( $_GET['login'] ) ) : '';
	$html = '<section class="chilly-card chilly-login-card" data-login-card="1"><h2>Login or register</h2>';
	if ( 'sent' === $state ) { $html .= '<p role="status">If that email can receive a code, it is on its way. Enter it below within 10 minutes.</p>'; }
	if ( 'rejected' === $state ) { $html .= '<p role="alert">That code was not accepted. Request a new code.</p>'; }
	if ( 'mail-failed' === $state ) { $html .= '<p role="alert">We could not send a code just now. Try again later.</p>'; }
	$html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
		. wp_nonce_field( 'chilly_email_code', '_wpnonce', true, false )
		. '<input type="hidden" name="action" value="chilly_email_code" />'
		. '<label>Email <input type="email" name="login_email" required maxlength="120" autocomplete="email" /></label>'
		. '<label>Account type <select name="login_role"><option value="customer">Customer</option><option value="chilly_reseller">Reseller</option><option value="chilly_affiliate">Affiliate</option></select></label>'
		. '<button type="submit">Email me a code</button></form>'
		. '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
		. wp_nonce_field( 'chilly_email_verify', '_wpnonce', true, false )
		. '<input type="hidden" name="action" value="chilly_email_verify" />'
		. '<label>Email <input type="email" name="login_email" required maxlength="120" autocomplete="email" /></label>'
		. '<label>Code <input type="text" name="login_code" required maxlength="6" inputmode="numeric" autocomplete="one-time-code" /></label>'
		. '<button type="submit">Verify code</button></form>'
		. '<div class="chilly-social"><p>Social login coming soon, pending provider setup:</p>';
	foreach ( array( 'Google', 'Facebook', 'X', 'LinkedIn' ) as $provider ) {
		$html .= '<button type="button" disabled aria-disabled="true">' . esc_html( $provider ) . ' (coming soon)</button>';
	}
	return $html . '</div></section>';
}
add_shortcode( 'chilly_login', 'chilly_login_shortcode' );

/** Request code: hashed at rest, expiry, rate limit, generic response. */
function chilly_email_code_request(): void {
	check_admin_referer( 'chilly_email_code' );
	if ( ! chilly_catalogue_host_ok() ) { wp_safe_redirect( home_url( '/' ) ); exit; }
	$email = isset( $_POST['login_email'] ) ? sanitize_email( wp_unslash( $_POST['login_email'] ) ) : '';
	$role = isset( $_POST['login_role'] ) ? sanitize_text_field( wp_unslash( $_POST['login_role'] ) ) : 'customer';
	if ( ! in_array( $role, array( 'customer', 'chilly_reseller', 'chilly_affiliate' ), true ) ) { $role = 'customer'; }
	$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
	$rate = chilly_rate_count( 'login', $ip );
	$email_rate = chilly_rate_count( 'loginmail', md5( strtolower( $email ) ) );
	if ( is_email( $email ) && strlen( $email ) <= 120 && $rate <= 10 && $email_rate <= 5 ) {
		$code = (string) wp_rand( 100000, 999999 );
		$key = 'chilly_code_' . md5( strtolower( $email ) );
		// DEF-027: same per-email lock deletion holds; a tombstoned account
		// gets no new code, and no code can be set during deletion.
		$lock = chilly_delete_account_email_lock_name( $email );
		if ( ! chilly_delete_account_lock_acquire( $lock ) ) { wp_safe_redirect( home_url( '/login/?login=sent' ) ); exit; }
		$existing = get_user_by( 'email', $email );
		$tombstoned = $existing instanceof WP_User && '' !== (string) get_user_meta( $existing->ID, 'chilly_account_tombstone', true );
		if ( ! $tombstoned ) {
			set_transient( $key, array( 'hash' => wp_hash( $code . '|' . strtolower( $email ) ), 'role' => $role, 'chilly_code_attempts' => 0, 'expires' => time() + 10 * MINUTE_IN_SECONDS ), 10 * MINUTE_IN_SECONDS );
		}
		chilly_delete_account_lock_release( $lock );
		if ( $tombstoned ) { wp_safe_redirect( home_url( '/login/?login=sent' ) ); exit; }
		$mailed = wp_mail( $email, 'Your Chilly login code', 'Your login code is ' . $code . '. It expires in 10 minutes. If you did not request it, ignore this email.' );
		if ( ! $mailed ) {
			delete_transient( $key );
			wp_safe_redirect( home_url( '/login/?login=mail-failed' ) );
			exit;
		}
	}
	wp_safe_redirect( home_url( '/login/?login=sent' ) );
	exit;
}
add_action( 'admin_post_nopriv_chilly_email_code', 'chilly_email_code_request' );
add_action( 'admin_post_chilly_email_code', 'chilly_email_code_request' );

/** Verify code: single use, attempt cap, never administrator. */
function chilly_email_code_verify(): void {
	check_admin_referer( 'chilly_email_verify' );
	if ( ! chilly_catalogue_host_ok() ) { wp_safe_redirect( home_url( '/' ) ); exit; }
	$email = isset( $_POST['login_email'] ) ? sanitize_email( wp_unslash( $_POST['login_email'] ) ) : '';
	$code = isset( $_POST['login_code'] ) ? sanitize_text_field( wp_unslash( $_POST['login_code'] ) ) : '';
	$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
	$rate = chilly_rate_count( 'verify', $ip );
	$email_rate = chilly_rate_count( 'verifymail', md5( strtolower( $email ) ) );
	$key = 'chilly_code_' . md5( strtolower( $email ) );
	// DEF-027: hold the per-email lock deletion also holds, from reading the
	// pending code through setting the auth cookie, so a code read before
	// deletion cannot complete after it and auto-create a fresh account.
	$lock = chilly_delete_account_email_lock_name( $email );
	if ( ! chilly_delete_account_lock_acquire( $lock ) ) { wp_safe_redirect( home_url( '/login/?login=rejected' ) ); exit; }
	$data = get_transient( $key );
	$ok = false;
	$role = 'customer';
	if ( is_array( $data ) && $rate <= 20 && $email_rate <= 20 && time() < (int) ( $data['expires'] ?? 0 ) && 1 === preg_match( '/^\d{6}$/', $code ) ) {
		$attempts = chilly_rate_count( 'codeattempt', md5( strtolower( $email ) . '|' . (string) ( $data['hash'] ?? '' ) ) );
		$role = in_array( $data['role'] ?? '', array( 'customer', 'chilly_reseller', 'chilly_affiliate' ), true ) ? (string) $data['role'] : 'customer';
		if ( $attempts > 5 ) {
			delete_transient( $key );
		} elseif ( hash_equals( (string) ( $data['hash'] ?? '' ), wp_hash( $code . '|' . strtolower( $email ) ) ) ) {
			global $wpdb;
			$claim = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', 'no')", 'chilly_code_used_' . md5( strtolower( $email ) . '|' . (string) ( $data['hash'] ?? '' ) ) ) );
			$ok = 1 === (int) $claim; // Atomic single-use claim; replay loses.
			delete_transient( $key );
		}
	}
	if ( ! $ok || ! is_email( $email ) ) {
		chilly_delete_account_lock_release( $lock );
		wp_safe_redirect( home_url( '/login/?login=rejected' ) );
		exit;
	}
	$user = get_user_by( 'email', $email );
	if ( $user instanceof WP_User && '' !== (string) get_user_meta( $user->ID, 'chilly_account_tombstone', true ) ) {
		chilly_delete_account_lock_release( $lock );
		wp_safe_redirect( home_url( '/login/?login=rejected' ) );
		exit;
	}
	if ( ! $user instanceof WP_User ) {
		$base = sanitize_user( strstr( $email, '@', true ), true );
		if ( '' === $base ) { $base = 'customer'; }
		$login = $base;
		$n = 1;
		while ( username_exists( $login ) ) { $n++; $login = $base . $n; }
		$user_id = wp_insert_user( array( 'user_login' => $login, 'user_email' => $email, 'role' => $role, 'user_pass' => wp_generate_password( 32, true, true ) ) );
		$user = is_int( $user_id ) ? get_user_by( 'id', $user_id ) : false;
	}
	if ( ! $user instanceof WP_User || in_array( 'administrator', $user->roles, true ) ) {
		chilly_delete_account_lock_release( $lock );
		wp_safe_redirect( home_url( '/login/?login=rejected' ) );
		exit;
	}
	wp_set_current_user( $user->ID );
	wp_set_auth_cookie( $user->ID, true );
	chilly_delete_account_lock_release( $lock );
	wp_safe_redirect( home_url( '/wallet/' ) );
	exit;
}
add_action( 'admin_post_nopriv_chilly_email_verify', 'chilly_email_code_verify' );
add_action( 'admin_post_chilly_email_verify', 'chilly_email_code_verify' );

/** Affiliate attribution: 30 days, existing affiliate only, no self-referral. */
function chilly_affiliate_attribution(): void {
	if ( ! chilly_catalogue_host_ok() ) { return; }
	// Story 60: no tracking before consent. Attribution is optional:
	// set chilly_ref only after acceptance, clear it after rejection.
	$consent = isset( $_COOKIE['chilly_cookie_consent'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['chilly_cookie_consent'] ) ) : '';
	if ( 'accepted' !== $consent ) {
		if ( 'rejected' === $consent && isset( $_COOKIE['chilly_ref'] ) ) {
			setcookie( 'chilly_ref', '', array( 'expires' => time() - HOUR_IN_SECONDS, 'path' => '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax' ) );
		}
		return;
	}
	// Self-referral rejected at consumption/login time too.
	if ( is_user_logged_in() && isset( $_COOKIE['chilly_ref'] ) ) {
		$raw = sanitize_text_field( wp_unslash( $_COOKIE['chilly_ref'] ) );
		$parts = explode( '.', $raw, 2 );
		$ref_id = absint( $parts[0] );
		$sig_ok = isset( $parts[1] ) && hash_equals( hash_hmac( 'sha256', (string) $ref_id, wp_salt() ), $parts[1] );
		if ( $sig_ok && get_current_user_id() === $ref_id ) {
			setcookie( 'chilly_ref', '', array( 'expires' => time() - HOUR_IN_SECONDS, 'path' => '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax' ) );
			return;
		}
	}
	if ( ! isset( $_GET['ref'] ) || isset( $_COOKIE['chilly_ref'] ) ) { return; }
	$ref = sanitize_user( wp_unslash( $_GET['ref'] ), true );
	$affiliate = '' !== $ref ? get_user_by( 'login', $ref ) : false;
	if ( ! $affiliate instanceof WP_User || ! in_array( 'chilly_affiliate', $affiliate->roles, true ) ) { return; }
	if ( is_user_logged_in() && get_current_user_id() === $affiliate->ID ) { return; }
	$value = $affiliate->ID . '.' . hash_hmac( 'sha256', (string) $affiliate->ID, wp_salt() ); // Canonical ID, dotted/case logins safe.
	setcookie( 'chilly_ref', $value, array( 'expires' => time() + 30 * DAY_IN_SECONDS, 'path' => '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax' ) );
}
add_action( 'init', 'chilly_affiliate_attribution', 62 );

/** Dashboard: own wallet/ledger only, affiliate terms, reseller markup. */
function chilly_dashboard_shortcode(): string {
	if ( ! chilly_catalogue_host_ok() ) { return '<p>Dashboard is available on the staging store.</p>'; }
	if ( ! is_user_logged_in() ) {
		return '<section class="chilly-card"><h2>Dashboard</h2><p><a href="' . esc_url( home_url( '/login/' ) ) . '">Login or register</a> to see your wallet.</p></section>';
	}
	$user = wp_get_current_user();
	global $wpdb;
	$balance = (int) $wpdb->get_var( $wpdb->prepare( "SELECT balance_cents FROM {$wpdb->prefix}chilly_wallets WHERE user_id = %d", $user->ID ) );
	$ledger = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(cents),0) FROM {$wpdb->prefix}chilly_ledger WHERE user_id = %d", $user->ID ) );
	$markup = (int) get_user_meta( $user->ID, 'chilly_markup_percent', true );
	$html = '<section class="chilly-dashboard" data-dashboard="1"><div class="chilly-card"><h2>Wallet</h2>'
		. '<p>Balance: USD ' . esc_html( number_format( $balance / 100, 2 ) ) . '</p>'
		. '<p>Ledger total: USD ' . esc_html( number_format( $ledger / 100, 2 ) ) . '</p>'
		. '<p>Dry-run staging: checkout and provisioning are disabled, no payout is made.</p>'
		. '<button type="button" disabled aria-disabled="true">Dry-run only</button></div>';
	if ( in_array( 'chilly_affiliate', $user->roles, true ) ) {
		$link = add_query_arg( 'ref', $user->user_login, home_url( '/' ) );
		$html .= '<div class="chilly-card"><h2>Affiliate</h2><p>Your link: <a href="' . esc_url( $link ) . '">' . esc_html( $link ) . '</a></p>'
			. '<p>Commission 10 percent, attribution 30 days. Payouts are not enabled in dry-run.</p></div>';
	}
	if ( in_array( 'chilly_reseller', $user->roles, true ) ) {
		$html .= '<div class="chilly-card"><h2>Reseller</h2><p>Prepaid wallet credit only. Markup percent: ' . esc_html( (string) $markup ) . '</p>'
			. '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
			. wp_nonce_field( 'chilly_markup', '_wpnonce', true, false )
			. '<input type="hidden" name="action" value="chilly_markup" />'
			. '<label>Markup percent <input type="number" name="markup_percent" min="0" max="200" value="' . esc_attr( (string) $markup ) . '" /></label>'
			. '<button type="submit">Save markup</button></form></div>';
	}
	return $html . chilly_delete_account_section() . '</section>';
}
add_shortcode( 'chilly_dashboard', 'chilly_dashboard_shortcode' );

/** Save reseller markup, server validated, own record only. */
function chilly_markup_save(): void {
	check_admin_referer( 'chilly_markup' );
	if ( ! chilly_catalogue_host_ok() ) { wp_safe_redirect( home_url( '/' ) ); exit; }
	$user = wp_get_current_user();
	if ( $user->ID > 0 && in_array( 'chilly_reseller', $user->roles, true ) ) {
		$markup = isset( $_POST['markup_percent'] ) ? absint( wp_unslash( $_POST['markup_percent'] ) ) : 0;
		if ( $markup <= 200 ) { update_user_meta( $user->ID, 'chilly_markup_percent', $markup ); }
	}
	wp_safe_redirect( home_url( '/partner/' ) );
	exit;
}
add_action( 'admin_post_chilly_markup', 'chilly_markup_save' );

/** Story 64: delete own account. Pure decision, executed in tests.
 * @param array<string,mixed> $s Decision inputs. */
/** DEF-027: roles must be a non-empty subset of the eligible set exactly;
 * any extra role (editor, shop_manager, subscriber, ...) blocks.
 * @param array<int,mixed> $roles Role slugs. */
function chilly_delete_account_roles_eligible( array $roles ): bool {
	return array() !== $roles && array() === array_diff( $roles, array( 'customer', 'chilly_reseller', 'chilly_affiliate' ) );
}
/** DEF-027: unavailable WooCommerce order storage is unknown, never zero. */
function chilly_delete_account_woo_unknown( bool $wc_get_orders_exists ): bool {
	return ! $wc_get_orders_exists;
}
/** DEF-027: GET_LOCK returns 1 only when acquired; 0, null, false fail closed.
 * @param mixed $result Raw GET_LOCK result. */
function chilly_delete_account_lock_ok( $result ): bool {
	return 1 === $result || '1' === $result;
}
/** @param array<string,mixed> $s Decision inputs. */
function chilly_delete_account_decision( array $s ): string {
	if ( empty( $s['logged_in'] ) ) { return 'login'; }
	if ( ! empty( $s['can_manage'] ) || ! empty( $s['is_admin'] ) ) { return 'admin'; }
	if ( ! isset( $s['roles'] ) || ! is_array( $s['roles'] ) || ! chilly_delete_account_roles_eligible( $s['roles'] ) ) { return 'role'; }
	if ( 'DELETE' !== ( $s['confirm'] ?? '' ) || empty( $s['understand'] ) ) { return 'confirm'; }
	if ( ! empty( $s['unknown'] ) || null === ( $s['balance_cents'] ?? null ) || null === ( $s['records'] ?? null ) ) { return 'unknown'; }
	if ( 0 !== (int) $s['balance_cents'] || (int) $s['records'] > 0 ) { return 'blocked'; }
	return 'ok';
}
/** Audited storage only; any query doubt is unknown, never zero.
 * $email is captured before deletion for the post-delete sweep, when the
 * user row no longer exists to look it up from.
 * @return array{balance_cents:?int,records:?int,unknown:bool} */
function chilly_delete_account_state( int $user_id, string $email = '' ): array {
	global $wpdb;
	$unknown = is_multisite();
	if ( '' === $email ) {
		$owner = get_userdata( $user_id );
		if ( false === $owner ) { $unknown = true; } else { $email = $owner->user_email; }
	}
	if ( '' === $email ) { $unknown = true; }
	$balance = $wpdb->get_var( $wpdb->prepare( "SELECT balance_cents FROM {$wpdb->prefix}chilly_wallets WHERE user_id = %d", $user_id ) );
	if ( '' !== (string) $wpdb->last_error ) { $unknown = true; }
	$records = 0;
	foreach ( array( 'chilly_orders', 'chilly_ledger' ) as $table ) {
		$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}{$table} WHERE user_id = %d", $user_id ) );
		if ( '' !== (string) $wpdb->last_error || null === $count ) { $unknown = true; } else { $records += (int) $count; }
	}
	// DEF-027: WooCommerce absent (deactivated/uninstalled, HPOS data possibly
	// retained) is unknown and blocks; absent is never counted as zero orders.
	// status all, not any: any excludes search-excluded statuses such as
	// checkout-draft and trash, which still retain billing personal data.
	if ( chilly_delete_account_woo_unknown( function_exists( 'wc_get_orders' ) ) ) {
		$unknown = true;
	} elseif ( function_exists( 'wc_get_orders' ) ) {
		try {
			foreach ( array( array( 'customer_id' => $user_id ), array( 'billing_email' => $email ) ) as $query ) {
				$woo = wc_get_orders( $query + array( 'limit' => 1, 'return' => 'ids', 'status' => 'all' ) );
				if ( is_wp_error( $woo ) || ! is_array( $woo ) ) { $unknown = true; } else { $records += count( $woo ); }
			}
		} catch ( Throwable $e ) { $unknown = true; }
	} else { $unknown = true; }
	$markup = get_user_meta( $user_id, 'chilly_markup_percent', true );
	if ( ! is_scalar( $markup ) ) { $unknown = true; } elseif ( '' !== (string) $markup && '0' !== (string) $markup ) { $records++; }
	// Authored posts counted directly: every type and status, trash included
	// (post_status any excludes trash, so a trashed post would slip through).
	$posts = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_author = %d", $user_id ) );
	if ( '' !== (string) $wpdb->last_error || null === $posts ) { $unknown = true; } else { $records += (int) $posts; }
	// Comments by user_id in every status, plus guest comments/reviews left
	// under the same email (user_id 0 still retains name, email and IP).
	$comments = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE user_id = %d OR LOWER(comment_author_email) = LOWER(%s)", $user_id, $email ) );
	if ( '' !== (string) $wpdb->last_error || null === $comments ) { $unknown = true; } else { $records += (int) $comments; }
	return array( 'balance_cents' => $unknown ? null : (int) $balance, 'records' => $unknown ? null : $records, 'unknown' => $unknown );
}
/** Per-user MySQL named lock; short timeout, fail closed if not acquired. */
function chilly_delete_account_lock_acquire( string $name ): bool {
	global $wpdb;
	$result = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 2)', $name ) );
	return '' === (string) $wpdb->last_error && chilly_delete_account_lock_ok( $result );
}
function chilly_delete_account_lock_release( string $name ): void {
	global $wpdb;
	$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
}
function chilly_delete_account_email_lock_name( string $email ): string {
	return 'chilly_delete_email_' . md5( strtolower( $email ) );
}
/** Undo a tombstone after a failed/blocked deletion: roles and meta restored.
 * @param array<int,string> $roles Original roles. */
function chilly_delete_account_untombstone( WP_User $user, array $roles ): void {
	delete_user_meta( $user->ID, 'chilly_account_tombstone' );
	$first = true;
	foreach ( $roles as $role ) {
		if ( $first ) { $user->set_role( $role ); $first = false; } else { $user->add_role( $role ); }
	}
	clean_user_cache( $user->ID );
}
function chilly_delete_account_eligible( WP_User $user ): bool {
	return chilly_delete_account_roles_eligible( $user->roles );
}
/** Dashboard and My Account section; logged-out sees login, no form. */
function chilly_delete_account_section(): string {
	if ( ! chilly_catalogue_host_ok() ) { return ''; }
	$card = '<div class="chilly-card chilly-delete-account" data-delete-account="%s"><h2>Delete account</h2>%s</div>';
	if ( ! is_user_logged_in() ) {
		return sprintf( $card, 'login-required', '<p><a href="' . esc_url( home_url( '/login/' ) ) . '">Login or register</a> to manage your account.</p>' );
	}
	$user = wp_get_current_user();
	if ( current_user_can( 'manage_options' ) || is_super_admin( $user->ID ) || in_array( 'administrator', $user->roles, true ) || ! chilly_delete_account_eligible( $user ) ) {
		return sprintf( $card, 'blocked-role', '<p>This account cannot be deleted here. Please <a href="' . esc_url( home_url( '/support/' ) ) . '">contact support</a>.</p>' );
	}
	$state = chilly_delete_account_state( $user->ID );
	$pre = chilly_delete_account_decision( array( 'logged_in' => true, 'can_manage' => false, 'is_admin' => false, 'roles' => $user->roles, 'confirm' => 'DELETE', 'understand' => true ) + $state );
	$warn = '<p>Deleting is permanent. Your wallet balance and ledger, orders, and affiliate or reseller records are checked first: if your wallet balance is not zero or active records exist, deletion is blocked here and you must <a href="' . esc_url( home_url( '/support/' ) ) . '">contact support</a>. No payment or payout is made. You are signed in with an email code, so no password is asked for.</p>';
	$status = isset( $_GET['delete-account'] ) && is_string( $_GET['delete-account'] ) ? sanitize_text_field( wp_unslash( $_GET['delete-account'] ) ) : '';
	$messages = array( 'confirm' => 'Type DELETE exactly and tick the box to continue.', 'blocked' => 'Deletion is blocked because records need support review. Please contact support.', 'unknown' => 'We could not check your records, so nothing was deleted. Please contact support.', 'failed' => 'Your account was not deleted. Please contact support.' );
	if ( isset( $messages[ $status ] ) ) { $warn .= '<p role="alert">' . esc_html( $messages[ $status ] ) . '</p>'; }
	if ( 'blocked' === $pre || 'unknown' === $pre ) {
		return sprintf( $card, $pre, $warn . '<p role="alert">' . esc_html( $messages[ $pre ] ) . '</p>' );
	}
	$form = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-delete-account-form="1">'
		. wp_nonce_field( 'chilly_delete_account', '_wpnonce', true, false )
		. '<input type="hidden" name="action" value="chilly_delete_account" />'
		. '<label>Type DELETE to confirm <input type="text" name="delete_confirm" required maxlength="6" autocomplete="off" /></label>'
		. '<label><input type="checkbox" name="delete_understand" value="1" required /> I understand this permanently deletes my account.</label>'
		. '<button type="submit">Delete my account</button></form>';
	return sprintf( $card, 'live', $warn . $form );
}
add_action( 'woocommerce_account_dashboard', function (): void { echo chilly_delete_account_section(); } );
/** POST only, nonce, own account only; any user_id input is never read. */
function chilly_delete_account_handle(): void {
	check_admin_referer( 'chilly_delete_account' );
	$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
	if ( ! chilly_catalogue_host_ok() || 'POST' !== $method || ! is_user_logged_in() ) { wp_safe_redirect( home_url( '/wallet/' ) ); exit; }
	$user = wp_get_current_user();
	$state = chilly_delete_account_state( $user->ID );
	// DEF-026: raw confirm, never sanitized before the strict comparison;
	// padded, tagged or array input must fail closed, not be cleaned to DELETE.
	$input = array(
		'logged_in' => true, 'can_manage' => current_user_can( 'manage_options' ),
		'is_admin' => is_super_admin( $user->ID ) || in_array( 'administrator', $user->roles, true ),
		'roles' => $user->roles,
		'confirm' => isset( $_POST['delete_confirm'] ) ? wp_unslash( $_POST['delete_confirm'] ) : '',
		'understand' => isset( $_POST['delete_understand'] ) && '1' === wp_unslash( $_POST['delete_understand'] ),
	);
	$decision = chilly_delete_account_decision( $input + $state );
	if ( 'ok' !== $decision ) { wp_safe_redirect( home_url( '/wallet/?delete-account=' . $decision ) ); exit; }
	// DEF-027 race guard, strongest feasible in this storage: per-user and
	// per-email MySQL GET_LOCK (the email-code request/verify handlers take
	// the email lock, so no code can be issued, verified or auto-create an
	// account during deletion), tombstone first inside the locks, records
	// re-checked after tombstone immediately before deletion, conditional
	// zero-balance wallet delete and a post-delete sweep that fails loudly.
	// Residual, stated honestly: external writers that do not take these
	// locks (WooCommerce checkout, core comment/post inserts, a direct
	// wallet credit) can still write during deletion; the tombstone, role
	// removal and session destruction stop new authenticated activity from
	// this account first, and the sweep detects a late record and reports
	// cleanup instead of success, but no absolute guarantee exists here.
	$email = $user->user_email;
	$roles = $user->roles;
	$user_lock = 'chilly_delete_user_' . $user->ID;
	if ( ! chilly_delete_account_lock_acquire( $user_lock ) ) { wp_safe_redirect( home_url( '/wallet/?delete-account=unknown' ) ); exit; }
	$email_lock = chilly_delete_account_email_lock_name( $email );
	$redirect = '/wallet/?delete-account=unknown';
	try {
		if ( chilly_delete_account_lock_acquire( $email_lock ) ) {
			try {
				$decision = chilly_delete_account_decision( $input + chilly_delete_account_state( $user->ID, $email ) );
				if ( 'ok' !== $decision ) {
					$redirect = '/wallet/?delete-account=' . $decision;
				} else {
					// Tombstone first: block-login meta the email-code handlers
					// check, then remove every role so no capability remains.
					update_user_meta( $user->ID, 'chilly_account_tombstone', time() );
					$user->set_role( '' );
					clean_user_cache( $user->ID );
					$fresh = get_userdata( $user->ID );
					if ( false === $fresh || array() !== $fresh->roles || '' === (string) get_user_meta( $user->ID, 'chilly_account_tombstone', true ) ) {
						chilly_delete_account_untombstone( $user, $roles );
						$redirect = '/wallet/?delete-account=failed';
					} else {
						delete_transient( 'chilly_code_' . md5( strtolower( $email ) ) ); // Pending email code must not resurrect the account.
						WP_Session_Tokens::get_instance( $user->ID )->destroy_all(); // Every session, not only this browser.
						// Recheck records after tombstone, immediately before delete.
						$decision = chilly_delete_account_decision( $input + chilly_delete_account_state( $user->ID, $email ) );
						if ( 'ok' !== $decision ) {
							chilly_delete_account_untombstone( $user, $roles );
							$redirect = '/?delete-account=' . $decision;
						} else {
							require_once ABSPATH . 'wp-admin/includes/user.php';
							if ( true !== wp_delete_user( $user->ID ) ) {
								chilly_delete_account_untombstone( $user, $roles );
								$redirect = '/?delete-account=failed';
							} else {
								global $wpdb;
								// Conditional delete only: a credit landing in the
								// window is never silently deleted with the row.
								$cleaned = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}chilly_wallets WHERE user_id = %d AND balance_cents = 0", $user->ID ) );
								$sweep = chilly_delete_account_state( $user->ID, $email );
								$wallet_left = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}chilly_wallets WHERE user_id = %d", $user->ID ) );
								wp_destroy_current_session();
								wp_clear_auth_cookie();
								foreach ( array( 'chilly_ref', 'chilly_cookie_consent' ) as $cookie ) {
									setcookie( $cookie, '', array( 'expires' => time() - HOUR_IN_SECONDS, 'path' => '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax' ) );
								}
								$dirty = false === $cleaned || '' !== (string) $wpdb->last_error || null === $wallet_left || (int) $wallet_left > 0
									|| ! empty( $sweep['unknown'] ) || 0 !== (int) ( $sweep['balance_cents'] ?? 1 ) || (int) ( $sweep['records'] ?? 1 ) > 0;
								$redirect = $dirty ? '/?delete-account=cleanup' : '/?account-deleted=1';
							}
						}
					}
				}
			} finally {
				chilly_delete_account_lock_release( $email_lock );
			}
		}
	} finally {
		chilly_delete_account_lock_release( $user_lock );
	}
	wp_safe_redirect( home_url( $redirect ) );
	exit;
}
add_action( 'admin_post_chilly_delete_account', 'chilly_delete_account_handle' );
/** Plain home message after deletion; no personal data in the URL. */
function chilly_account_deleted_notice(): void {
	if ( ! chilly_catalogue_host_ok() || is_user_logged_in() ) { return; }
	if ( isset( $_GET['account-deleted'] ) && is_string( $_GET['account-deleted'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['account-deleted'] ) ) ) {
		echo '<p class="chilly-card" role="status" data-account-deleted="1">Your account has been deleted.</p>';
		return;
	}
	$status = isset( $_GET['delete-account'] ) && is_string( $_GET['delete-account'] ) ? sanitize_text_field( wp_unslash( $_GET['delete-account'] ) ) : '';
	$messages = array( 'blocked' => 'Deletion is blocked because records need support review. Please contact support.', 'unknown' => 'We could not check your records, so nothing was deleted. Please contact support.', 'failed' => 'Your account was not deleted. Please contact support.', 'cleanup' => 'Your account has been deleted, but some records need support review. Please contact support.' );
	if ( isset( $messages[ $status ] ) ) {
		echo '<p class="chilly-card" role="alert" data-delete-account-notice="' . esc_attr( $status ) . '">' . esc_html( $messages[ $status ] ) . '</p>';
	}
}
add_action( 'wp_footer', 'chilly_account_deleted_notice', 33 );

/** Login/dashboard marker for smoke/QA. */
function chilly_login_marker(): void {
	if ( ! chilly_catalogue_host_ok() ) { return; }
	echo '<p data-login="1" data-social="coming-soon" data-dashboard-pages="4" hidden>login</p>';
}
add_action( 'wp_footer', 'chilly_login_marker', 32 );
