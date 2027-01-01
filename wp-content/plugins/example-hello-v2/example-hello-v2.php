<?php
/**
 * Plugin Name: Example Hello V2
 * Description: Factory V2 deploy, smoke and stateful rollback proof. Downgrade-on-load schema migration.
 * Version: 1.4.0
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
	return '<p class="v2-hello" data-v2-hello="1" hidden'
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

/**
 * Activate Chilly Vanilla once, on the test2 host only (Story 116
 * repair). Host gate is the exact test2 host from the site URL, so
 * this plugin reaching live or another staging host can never
 * switch that site's theme. The done option makes activation
 * one-time: a manual rollback to chilly-lean is never undone by a
 * later request. A theme with errors never switches, and the done
 * option is not set, so a fixed theme can still activate once.
 */
function chilly_vanilla_activate_theme(): void {
	if ( get_option( 'chilly_vanilla_activation_done_v1' ) ) { return; }
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) { return; }
	if ( 'chilly-vanilla' === get_stylesheet() ) {
		update_option( 'chilly_vanilla_activation_done_v1', '1', false );
		return;
	}
	$theme = wp_get_theme( 'chilly-vanilla' );
	if ( ! $theme->exists() || $theme->errors() ) { return; }
	switch_theme( 'chilly-vanilla' );
	if ( 'chilly-vanilla' === get_stylesheet() ) {
		update_option( 'chilly_vanilla_activation_done_v1', '1', false );
	}
}
add_action( 'init', 'chilly_vanilla_activate_theme' );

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
 * Story 155: double-entry journals + legs beside the old
 * single-entry chilly_ledger. Old ledger, wallet and store
 * simulation are unchanged and keep reading the old table, so
 * nothing double counts. No backfill, no bridge writes yet.
 * Test2 host only, dry-run ON, no public trigger.
 *
 * @return array{0:string,1:string} Journals and legs table names.
 */
function chilly_ledger_journal_tables(): array {
	global $wpdb;
	return array( $wpdb->prefix . 'chilly_ledger_journals', $wpdb->prefix . 'chilly_ledger_legs' );
}

/** Versioned, idempotent migration; repeat loads change nothing. */
function chilly_ledger_journal_migrate(): void {
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) { return; }
	require_once __DIR__ . '/src/DoubleEntryLedger.php';
	global $wpdb;
	list( $journals, $legs ) = chilly_ledger_journal_tables();
	$exists      = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $journals ) ) );
	$legs_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $legs ) ) );
	if ( $journals === $exists && $legs === $legs_exists
		&& \ChillyLean\DoubleEntryLedger::SCHEMA_VERSION === (int) get_option( 'chilly_ledger_schema_version', 0 ) ) {
		return;
	}
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$sql = \ChillyLean\DoubleEntryLedger::createSql( $journals, $legs, $wpdb->get_charset_collate() );
	if ( 2 !== count( $sql ) ) { return; }
	foreach ( $sql as $statement ) {
		dbDelta( $statement );
	}
	$journals_ok = $journals === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $journals ) ) );
	$legs_ok     = $legs === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $legs ) ) );
	if ( $journals_ok && $legs_ok ) {
		update_option( 'chilly_ledger_schema_version', \ChillyLean\DoubleEntryLedger::SCHEMA_VERSION );
	}
}
add_action( 'plugins_loaded', 'chilly_ledger_journal_migrate', 6 );

/**
 * Post one balanced journal, internal code only.
 *
 * Replay with the same payload returns duplicate and the first
 * journal id. Replay with any payload difference (amount, user,
 * organisation, account, currency, kind) returns mismatch and
 * writes nothing. A failed leg rolls back the whole journal.
 * Append-only: correction is a new reversal journal, enforced
 * inside the posting transaction with the original row locked:
 * kind correction exactly when a journal is reversed, original
 * must exist, legs must exactly negate it in its currency, and
 * it must not already be reversed (an exact replay of the same
 * correction still returns duplicate, never a second reversal).
 *
 * @param array<int,mixed> $legs Signed legs, shape enforced by validate.
 * @return array{state:string,journal_id:int}
 */
function chilly_ledger_post_journal( string $kind, string $currency, array $legs, string $idempotency_key, int $reverses_journal_id = 0 ): array {
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) {
		return array( 'state' => 'failed', 'journal_id' => 0 );
	}
	require_once __DIR__ . '/src/DoubleEntryLedger.php';
	$valid = \ChillyLean\DoubleEntryLedger::validate( $kind, $currency, $legs, $idempotency_key );
	if ( ! $valid->isOk() || $reverses_journal_id < 0 ) {
		return array( 'state' => 'invalid', 'journal_id' => 0 );
	}
	// Validate passed, so every field is present and exactly
	// typed; rebuild clean legs so nothing untyped reaches SQL.
	$clean_legs = array();
	foreach ( $legs as $leg ) {
		if ( ! is_array( $leg ) ) { continue; }
		$clean_legs[] = array(
			'account' => (string) $leg['account'],
			'user_id' => (int) $leg['user_id'],
			'org_id'  => (int) $leg['org_id'],
			'cents'   => (int) $leg['cents'],
		);
	}
	$hash = \ChillyLean\DoubleEntryLedger::payloadHash( $kind, $currency, $clean_legs, $reverses_journal_id );
	global $wpdb;
	list( $journals, $legs_table ) = chilly_ledger_journal_tables();
	if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
		return array( 'state' => 'failed', 'journal_id' => 0 );
	}
	if ( ( 'correction' === $kind ) !== ( $reverses_journal_id > 0 ) ) {
		$wpdb->query( 'ROLLBACK' );
		return array( 'state' => 'invalid', 'journal_id' => 0 );
	}
	if ( $reverses_journal_id > 0 ) {
		// Lock the original row first: concurrent corrections of
		// the same journal serialise here, and the checks below
		// then read the latest committed state.
		$original = $wpdb->get_row( $wpdb->prepare( "SELECT id, currency FROM $journals WHERE id = %d FOR UPDATE", $reverses_journal_id ) );
		if ( null === $original || $currency !== (string) $original->currency ) {
			$wpdb->query( 'ROLLBACK' );
			return array( 'state' => 'invalid', 'journal_id' => 0 );
		}
		$existing = $wpdb->get_row( $wpdb->prepare( "SELECT id, idempotency_key, payload_hash FROM $journals WHERE reverses_journal_id = %d FOR UPDATE", $reverses_journal_id ) );
		$is_replay = null !== $existing
			&& $idempotency_key === (string) $existing->idempotency_key
			&& hash_equals( (string) $existing->payload_hash, $hash );
		if ( null !== $existing && ! $is_replay ) {
			$wpdb->query( 'ROLLBACK' );
			return array( 'state' => 'invalid', 'journal_id' => 0 );
		}
		$original_rows = $wpdb->get_results( $wpdb->prepare( "SELECT account, user_id, org_id, cents FROM $legs_table WHERE journal_id = %d", $reverses_journal_id ), ARRAY_A );
		$original_legs = array();
		if ( is_array( $original_rows ) ) {
			foreach ( $original_rows as $row ) {
				$original_legs[] = array(
					'account' => (string) $row['account'],
					'user_id' => (int) $row['user_id'],
					'org_id'  => (int) $row['org_id'],
					'cents'   => (int) $row['cents'],
				);
			}
		}
		if ( ! \ChillyLean\DoubleEntryLedger::negatesLegs( $clean_legs, $original_legs ) ) {
			$wpdb->query( 'ROLLBACK' );
			return array( 'state' => 'invalid', 'journal_id' => 0 );
		}
	}
	$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $journals (idempotency_key, payload_hash, kind, currency, total_cents, reverses_journal_id) VALUES (%s, %s, %s, %s, %d, %d)", $idempotency_key, $hash, $kind, $currency, (int) $valid->value(), $reverses_journal_id ) );
	if ( 1 !== (int) $inserted ) {
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, payload_hash FROM $journals WHERE idempotency_key = %s", $idempotency_key ) );
		$wpdb->query( 'ROLLBACK' );
		if ( null === $row ) {
			return array( 'state' => 'failed', 'journal_id' => 0 );
		}
		$same = hash_equals( (string) $row->payload_hash, $hash );
		return array(
			'state'      => $same ? 'duplicate' : 'mismatch',
			'journal_id' => $same ? (int) $row->id : 0,
		);
	}
	$journal_id = (int) $wpdb->insert_id;
	foreach ( $clean_legs as $leg ) {
		$leg_inserted = $wpdb->query( $wpdb->prepare( "INSERT INTO $legs_table (journal_id, account, user_id, org_id, cents) VALUES (%d, %s, %d, %d, %d)", $journal_id, $leg['account'], $leg['user_id'], $leg['org_id'], $leg['cents'] ) );
		if ( 1 !== (int) $leg_inserted ) {
			$wpdb->query( 'ROLLBACK' );
			return array( 'state' => 'failed', 'journal_id' => 0 );
		}
	}
	if ( false === $wpdb->query( 'COMMIT' ) ) {
		return array( 'state' => 'failed', 'journal_id' => 0 );
	}
	return array( 'state' => 'posted', 'journal_id' => $journal_id );
}

/**
 * Story 155 proof, once, test2 only, throwaway user 999003.
 * Balanced post, replay, mismatch replays, unbalanced reject,
 * transaction rollback, correction reversal, migration repeat,
 * downgrade shadow drop and parallel unique-key claim. No real
 * money: proof journals only, old ledger and wallet untouched.
 */
function chilly_ledger_journal_proof(): void {
	if ( get_option( 'chilly_ledger_journal_proof_v2' ) ) { return; }
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) { return; }
	require_once __DIR__ . '/src/DoubleEntryLedger.php';
	global $wpdb;
	list( $journals, $legs_table ) = chilly_ledger_journal_tables();
	$user  = 999003;
	$legs  = array(
		array( 'account' => 'wallet:user', 'user_id' => $user, 'org_id' => 0, 'cents' => -2500 ),
		array( 'account' => 'revenue', 'user_id' => 0, 'org_id' => 0, 'cents' => 2500 ),
	);
	$first   = chilly_ledger_post_journal( 'debit', 'USD', $legs, 'story155-proof-journal' );
	$replay  = chilly_ledger_post_journal( 'debit', 'USD', $legs, 'story155-proof-journal' );
	$balanced = ( 'posted' === $first['state'] || 'duplicate' === $first['state'] ) && $first['journal_id'] > 0 ? 1 : 0;
	$journal_id = $first['journal_id'];
	$leg_count  = $journal_id > 0
		? (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $legs_table WHERE journal_id = %d", $journal_id ) )
		: 0;
	$replay_ok = 'duplicate' === $replay['state'] && $replay['journal_id'] === $journal_id && 2 === $leg_count ? 1 : 0;
	$mismatch_legs = array(
		// Amount differs.
		array(
			array( 'account' => 'wallet:user', 'user_id' => $user, 'org_id' => 0, 'cents' => -2600 ),
			array( 'account' => 'revenue', 'user_id' => 0, 'org_id' => 0, 'cents' => 2600 ),
		),
		// User differs.
		array(
			array( 'account' => 'wallet:user', 'user_id' => 999004, 'org_id' => 0, 'cents' => -2500 ),
			array( 'account' => 'revenue', 'user_id' => 0, 'org_id' => 0, 'cents' => 2500 ),
		),
		// Organisation differs.
		array(
			array( 'account' => 'wallet:org', 'user_id' => 0, 'org_id' => 77, 'cents' => -2500 ),
			array( 'account' => 'revenue', 'user_id' => 0, 'org_id' => 0, 'cents' => 2500 ),
		),
	);
	$mismatches = 0;
	foreach ( $mismatch_legs as $bad ) {
		if ( 'mismatch' === chilly_ledger_post_journal( 'debit', 'USD', $bad, 'story155-proof-journal' )['state'] ) {
			$mismatches++;
		}
	}
	// Currency differs.
	if ( 'mismatch' === chilly_ledger_post_journal( 'debit', 'EUR', $legs, 'story155-proof-journal' )['state'] ) {
		$mismatches++;
	}
	$unbalanced = chilly_ledger_post_journal(
		'debit',
		'USD',
		array(
			array( 'account' => 'wallet:user', 'user_id' => $user, 'org_id' => 0, 'cents' => -2500 ),
			array( 'account' => 'revenue', 'user_id' => 0, 'org_id' => 0, 'cents' => 2400 ),
		),
		'story155-proof-unbalanced'
	);
	$unbalanced_rows = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $journals WHERE idempotency_key = %s", 'story155-proof-unbalanced' ) );
	$unbalanced_ok   = 'invalid' === $unbalanced['state'] && 0 === $unbalanced_rows ? 1 : 0;
	// Failed leg rolls back the whole journal: same transaction
	// shape as posting, second leg violates NOT NULL on purpose.
	$wpdb->query( 'START TRANSACTION' );
	$rollback_inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $journals (idempotency_key, payload_hash, kind, currency, total_cents, reverses_journal_id) VALUES (%s, %s, %s, %s, %d, %d)", 'story155-proof-rollback', str_repeat( '0', 64 ), 'debit', 'USD', 100, 0 ) );
	$rollback_id = (int) $wpdb->insert_id;
	if ( $rollback_id > 0 ) {
		$wpdb->query( $wpdb->prepare( "INSERT INTO $legs_table (journal_id, account, user_id, org_id, cents) VALUES (%d, %s, %d, %d, %d)", $rollback_id, 'revenue', 0, 0, 100 ) );
		$suppress = $wpdb->suppress_errors( true );
		$wpdb->query( "INSERT INTO $legs_table (journal_id, account, user_id, org_id, cents) VALUES (NULL, 'wallet:user', $user, 0, -100)" );
		$wpdb->suppress_errors( $suppress );
	}
	$wpdb->query( 'ROLLBACK' );
	$rollback_rows = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $journals WHERE idempotency_key = %s", 'story155-proof-rollback' ) );
	$rollback_ok   = 0 === $rollback_rows ? 1 : 0;
	// Correction is a new reversal journal; original unchanged.
	$correction = chilly_ledger_post_journal(
		'correction',
		'USD',
		\ChillyLean\DoubleEntryLedger::reversalLegs( $legs ),
		'story155-proof-correction',
		$journal_id
	);
	$wallet_net = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(cents),0) FROM $legs_table WHERE account = %s AND user_id = %d", 'wallet:user', $user ) );
	$correction_ok = ( 'posted' === $correction['state'] || 'duplicate' === $correction['state'] ) && 0 === $wallet_net && 2 === $leg_count ? 1 : 0;
	// Float or missing leg fields are invalid and write nothing:
	// 60.5 + 40.5 - 101 balances as floats but must never store
	// truncated to an unbalanced 60 + 40 - 101.
	$float_post = chilly_ledger_post_journal(
		'debit',
		'USD',
		array(
			array( 'account' => 'wallet:user', 'user_id' => $user, 'org_id' => 0, 'cents' => 60.5 ),
			array( 'account' => 'revenue', 'user_id' => 0, 'org_id' => 0, 'cents' => 40.5 ),
			array( 'account' => 'payment_clearing', 'user_id' => 0, 'org_id' => 0, 'cents' => -101 ),
		),
		'story155-proof-float'
	);
	$missing_post = chilly_ledger_post_journal(
		'debit',
		'USD',
		array(
			array( 'account' => 'wallet:user', 'user_id' => $user, 'org_id' => 0, 'cents' => -2500 ),
			array( 'account' => 'revenue', 'user_id' => 0, 'org_id' => 0 ),
		),
		'story155-proof-missing'
	);
	$type_rows = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $journals WHERE idempotency_key IN (%s, %s)", 'story155-proof-float', 'story155-proof-missing' ) );
	$types_ok  = 'invalid' === $float_post['state'] && 'invalid' === $missing_post['state'] && 0 === $type_rows ? 1 : 0;
	// Correction rejections, each invalid and writing nothing:
	// nonexistent original, double reversal, non-negating legs
	// against a fresh unreversed journal, and kind inconsistency
	// in both directions.
	$second      = chilly_ledger_post_journal(
		'debit',
		'USD',
		array(
			array( 'account' => 'wallet:user', 'user_id' => 999005, 'org_id' => 0, 'cents' => -1000 ),
			array( 'account' => 'revenue', 'user_id' => 0, 'org_id' => 0, 'cents' => 1000 ),
		),
		'story155-proof-second'
	);
	$second_id   = $second['journal_id'];
	$missing_id  = (int) $wpdb->get_var( "SELECT COALESCE(MAX(id),0) FROM $journals" ) + 999999;
	$rejects     = array(
		chilly_ledger_post_journal( 'correction', 'USD', \ChillyLean\DoubleEntryLedger::reversalLegs( $legs ), 'story155-proof-reject-nonexistent', $missing_id ),
		chilly_ledger_post_journal( 'correction', 'USD', \ChillyLean\DoubleEntryLedger::reversalLegs( $legs ), 'story155-proof-reject-double', $journal_id ),
		chilly_ledger_post_journal(
			'correction',
			'USD',
			array(
				array( 'account' => 'wallet:user', 'user_id' => 999005, 'org_id' => 0, 'cents' => 900 ),
				array( 'account' => 'revenue', 'user_id' => 0, 'org_id' => 0, 'cents' => -900 ),
			),
			'story155-proof-reject-wrong-legs',
			$second_id
		),
		chilly_ledger_post_journal( 'debit', 'USD', \ChillyLean\DoubleEntryLedger::reversalLegs( $legs ), 'story155-proof-reject-kind', $second_id ),
		chilly_ledger_post_journal( 'correction', 'USD', \ChillyLean\DoubleEntryLedger::reversalLegs( $legs ), 'story155-proof-reject-no-original', 0 ),
	);
	$reject_count = 0;
	foreach ( $rejects as $reject ) {
		if ( 'invalid' === $reject['state'] && 0 === $reject['journal_id'] ) {
			$reject_count++;
		}
	}
	$reject_rows = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $journals WHERE idempotency_key IN (%s, %s, %s, %s, %s)", 'story155-proof-reject-nonexistent', 'story155-proof-reject-double', 'story155-proof-reject-wrong-legs', 'story155-proof-reject-kind', 'story155-proof-reject-no-original' ) );
	if ( 0 !== $reject_rows || $second_id <= 0 ) {
		$reject_count = 0;
	}
	// Migration repeat changes nothing.
	$before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $journals" );
	chilly_ledger_journal_migrate();
	chilly_ledger_journal_migrate();
	$after        = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $journals" );
	$migration_ok = $before === $after
		&& \ChillyLean\DoubleEntryLedger::SCHEMA_VERSION === (int) get_option( 'chilly_ledger_schema_version', 0 ) ? 1 : 0;
	// Downgrade proof on shadow tables from the same DDL, plus
	// parallel claim: one open transaction holds the unique key,
	// a second connection claiming it must wait and time out,
	// then see duplicate after commit. Shadow only, dropped after.
	$shadow_journals = $wpdb->prefix . 'chilly_ledger_journals_shadow155';
	$shadow_legs     = $wpdb->prefix . 'chilly_ledger_legs_shadow155';
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	foreach ( \ChillyLean\DoubleEntryLedger::dropSql( $shadow_journals, $shadow_legs ) as $statement ) {
		$wpdb->query( $statement );
	}
	foreach ( \ChillyLean\DoubleEntryLedger::createSql( $shadow_journals, $shadow_legs, $wpdb->get_charset_collate() ) as $statement ) {
		dbDelta( $statement );
	}
	$parallel_ok = 0;
	try {
		$conn_a = new mysqli(
			defined( 'DB_HOST' ) ? (string) constant( 'DB_HOST' ) : 'localhost',
			defined( 'DB_USER' ) ? (string) constant( 'DB_USER' ) : '',
			defined( 'DB_PASSWORD' ) ? (string) constant( 'DB_PASSWORD' ) : '',
			defined( 'DB_NAME' ) ? (string) constant( 'DB_NAME' ) : ''
		);
		$conn_b = new mysqli(
			defined( 'DB_HOST' ) ? (string) constant( 'DB_HOST' ) : 'localhost',
			defined( 'DB_USER' ) ? (string) constant( 'DB_USER' ) : '',
			defined( 'DB_PASSWORD' ) ? (string) constant( 'DB_PASSWORD' ) : '',
			defined( 'DB_NAME' ) ? (string) constant( 'DB_NAME' ) : ''
		);
		if ( ! $conn_a->connect_errno && ! $conn_b->connect_errno ) {
			$claim = "INSERT IGNORE INTO $shadow_journals (idempotency_key, payload_hash, kind, currency, total_cents, reverses_journal_id) VALUES ('story155-proof-parallel', '" . str_repeat( 'a', 64 ) . "', 'debit', 'USD', 100, 0)";
			$conn_a->query( 'START TRANSACTION' );
			$conn_a->query( $claim );
			$conn_b->query( 'SET SESSION innodb_lock_wait_timeout = 2' );
			// PHP 8.1+ mysqli throws on lock wait timeout by default;
			// either signal means the parallel claim was blocked.
			try {
				$blocked = false === $conn_b->query( $claim );
			} catch ( mysqli_sql_exception $blocked_error ) {
				$blocked = true;
			}
			$conn_a->query( 'COMMIT' );
			$conn_b->query( $claim );
			$parallel_ok = $blocked && 0 === $conn_b->affected_rows ? 1 : 0;
		}
		$conn_a->close();
		$conn_b->close();
	} catch ( mysqli_sql_exception $parallel_error ) {
		$parallel_ok = 0;
	}
	foreach ( \ChillyLean\DoubleEntryLedger::dropSql( $shadow_journals, $shadow_legs ) as $statement ) {
		$wpdb->query( $statement );
	}
	$shadow_gone  = null === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $shadow_journals ) ) );
	$downgrade_ok = $shadow_gone ? 1 : 0;
	if ( 1 !== $balanced ) { return; }
	update_option(
		'chilly_ledger_journal_proof_v2',
		array(
			'balanced'   => $balanced,
			'replay'     => $replay_ok,
			'mismatches' => $mismatches,
			'unbalanced' => $unbalanced_ok,
			'rollback'   => $rollback_ok,
			'correction' => $correction_ok,
			'types'      => $types_ok,
			'rejects'    => $reject_count,
			'migration'  => $migration_ok,
			'downgrade'  => $downgrade_ok,
			'parallel'   => $parallel_ok,
			'schema'     => (int) get_option( 'chilly_ledger_schema_version', 0 ),
		)
	);
}
add_action( 'plugins_loaded', 'chilly_ledger_journal_proof', 25 );

/** Story 155 proof marker for smoke; unknown renders fail values. */
function chilly_ledger_journal_marker(): void {
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) { return; }
	$p = get_option( 'chilly_ledger_journal_proof_v2', array() );
	$g = static fn( string $k ): string => is_array( $p ) && isset( $p[ $k ] ) ? (string) (int) $p[ $k ] : 'unknown';
	echo '<p data-ledger-journal-proof="1" data-balanced="' . esc_attr( $g( 'balanced' ) )
		. '" data-replay="' . esc_attr( $g( 'replay' ) )
		. '" data-mismatches="' . esc_attr( $g( 'mismatches' ) )
		. '" data-unbalanced="' . esc_attr( $g( 'unbalanced' ) )
		. '" data-rollback="' . esc_attr( $g( 'rollback' ) )
		. '" data-correction="' . esc_attr( $g( 'correction' ) )
		. '" data-types="' . esc_attr( $g( 'types' ) )
		. '" data-rejects="' . esc_attr( $g( 'rejects' ) )
		. '" data-migration="' . esc_attr( $g( 'migration' ) )
		. '" data-downgrade="' . esc_attr( $g( 'downgrade' ) )
		. '" data-parallel="' . esc_attr( $g( 'parallel' ) )
		. '" data-schema="' . esc_attr( $g( 'schema' ) )
		. '" data-dry-run="1" hidden>ledger journal proof</p>';
}
add_action( 'wp_footer', 'chilly_ledger_journal_marker', 31 );

/**
 * Story 156: wallet service on the Story 155 journal. Available
 * balance in chilly_wallets, held money in wallet:hold plus a
 * holds row, append-only audit per outcome. One transaction per
 * applied operation: conditional balance update, balanced
 * journal and legs, hold change, old-ledger mirror (dashboard
 * and admin reconciliation keep agreeing; journal and old
 * ledger are never summed together) and audit row. Test2 host
 * only, dry-run ON, no public trigger, no payment or payout.
 *
 * @return array{0:string,1:string} Holds and audit table names.
 */
function chilly_wallet_service_tables(): array {
	global $wpdb;
	return array( $wpdb->prefix . 'chilly_wallet_holds', $wpdb->prefix . 'chilly_wallet_audit' );
}

/** Versioned, idempotent migration; repeat loads change nothing. */
function chilly_wallet_service_migrate(): void {
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) { return; }
	require_once __DIR__ . '/src/WalletService.php';
	global $wpdb;
	list( $holds, $audit_table ) = chilly_wallet_service_tables();
	$holds_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $holds ) ) );
	$audit_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $audit_table ) ) );
	if ( $holds === $holds_exists && $audit_table === $audit_exists
		&& \ChillyLean\WalletService::SCHEMA_VERSION === (int) get_option( 'chilly_wallet_schema_version', 0 ) ) {
		return;
	}
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$sql = \ChillyLean\WalletService::createSql( $holds, $audit_table, $wpdb->get_charset_collate() );
	if ( 2 !== count( $sql ) ) { return; }
	foreach ( $sql as $statement ) {
		dbDelta( $statement );
	}
	$holds_ok = $holds === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $holds ) ) );
	$audit_ok = $audit_table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $audit_table ) ) );
	if ( $holds_ok && $audit_ok ) {
		update_option( 'chilly_wallet_schema_version', \ChillyLean\WalletService::SCHEMA_VERSION );
	}
}
add_action( 'plugins_loaded', 'chilly_wallet_service_migrate', 7 );

/**
 * Append one audit row. Audit is insert-only: no update or
 * delete path exists. Returns false when the row did not land,
 * so callers fail closed instead of moving money unaudited.
 */
function chilly_wallet_service_audit( int $wallet_user_id, int $actor_user_id, string $operation, int $amount_cents, string $currency, string $state, int $journal_id, int $hold_id, int $reference_journal_id, string $idempotency_key ): bool {
	global $wpdb;
	list( $holds, $audit_table ) = chilly_wallet_service_tables();
	unset( $holds );
	$inserted = $wpdb->query(
		$wpdb->prepare(
			"INSERT INTO $audit_table (wallet_user_id, actor_user_id, operation, amount_cents, currency, state, journal_id, hold_id, reference_journal_id, idempotency_key) VALUES (%d, %d, %s, %d, %s, %s, %d, %d, %d, %s)",
			$wallet_user_id,
			$actor_user_id,
			$operation,
			$amount_cents,
			$currency,
			$state,
			$journal_id,
			$hold_id,
			$reference_journal_id,
			$idempotency_key
		)
	);
	return 1 === (int) $inserted;
}

/**
 * Audit one rejected outcome and build its result. Balance is
 * -1 (unknown or not disclosed) on every rejection.
 *
 * @return array{state:string,journal_id:int,hold_id:int,balance_cents:int}
 */
function chilly_wallet_service_reject( int $wallet_user_id, int $actor_user_id, string $operation, int $amount_cents, string $currency, string $state, int $hold_id, int $reference_journal_id, string $idempotency_key ): array {
	$audited = chilly_wallet_service_audit( $wallet_user_id, $actor_user_id, $operation, $amount_cents, $currency, $state, 0, $hold_id, $reference_journal_id, $idempotency_key );
	return array(
		'state'         => $audited ? $state : 'failed',
		'journal_id'    => 0,
		'hold_id'       => 0,
		'balance_cents' => -1,
	);
}

/**
 * Build a duplicate-replay result: first journal and hold ids,
 * current available balance, one duplicate audit row. No money
 * moves on a replay.
 *
 * @return array{state:string,journal_id:int,hold_id:int,balance_cents:int}
 */
function chilly_wallet_service_duplicate( int $wallet_user_id, int $actor_user_id, string $operation, int $amount_cents, int $journal_id, int $reference_journal_id, string $idempotency_key ): array {
	global $wpdb;
	list( $holds, $audit_table ) = chilly_wallet_service_tables();
	unset( $audit_table );
	$hold_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $holds WHERE hold_journal_id = %d OR release_journal_id = %d", $journal_id, $journal_id ) );
	$balance = $wpdb->get_var( $wpdb->prepare( "SELECT balance_cents FROM {$wpdb->prefix}chilly_wallets WHERE user_id = %d", $wallet_user_id ) );
	$audited = chilly_wallet_service_audit( $wallet_user_id, $actor_user_id, $operation, $amount_cents, 'USD', 'duplicate', $journal_id, $hold_id, $reference_journal_id, $idempotency_key );
	return array(
		'state'         => $audited ? 'duplicate' : 'failed',
		'journal_id'    => $journal_id,
		'hold_id'       => $hold_id,
		'balance_cents' => null === $balance ? -1 : (int) $balance,
	);
}

/**
 * Apply one wallet operation, internal code only.
 *
 * Request keys: operation, wallet_user_id, amount_cents,
 * currency, idempotency_key, hold_id, reference_journal_id.
 * Actor keys: id, roles, can_manage. The wallet row lock
 * serialises racing operations on one wallet; the unique
 * journal idempotency key settles cross-wallet key races, with
 * the loser's balance change rolled back. Replay returns
 * duplicate, replay with a different payload returns mismatch,
 * and neither moves money.
 *
 * @param array<string,mixed> $request Untrusted request, shape enforced here.
 * @param array<string,mixed> $actor Actor from the service boundary.
 * @return array{state:string,journal_id:int,hold_id:int,balance_cents:int}
 */
function chilly_wallet_service_apply( array $request, array $actor ): array {
	$failed = array(
		'state'         => 'failed',
		'journal_id'    => 0,
		'hold_id'       => 0,
		'balance_cents' => -1,
	);
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) {
		return $failed;
	}
	require_once __DIR__ . '/src/WalletService.php';
	require_once __DIR__ . '/src/DoubleEntryLedger.php';
	$raw_operation = $request['operation'] ?? null;
	$raw_wallet    = $request['wallet_user_id'] ?? null;
	$raw_amount    = $request['amount_cents'] ?? null;
	$raw_currency  = $request['currency'] ?? null;
	$raw_key       = $request['idempotency_key'] ?? null;
	$raw_hold      = $request['hold_id'] ?? 0;
	$raw_reference = $request['reference_journal_id'] ?? 0;
	$actor_id      = isset( $actor['id'] ) && is_int( $actor['id'] ) ? $actor['id'] : 0;
	$audit_op      = is_string( $raw_operation ) && in_array( $raw_operation, \ChillyLean\WalletService::OPERATIONS, true ) ? $raw_operation : 'invalid';
	$audit_wallet  = is_int( $raw_wallet ) && $raw_wallet > 0 ? $raw_wallet : 0;
	$audit_amount  = is_int( $raw_amount ) ? $raw_amount : 0;
	$audit_key     = is_string( $raw_key ) && 1 === preg_match( '/^[A-Za-z0-9][A-Za-z0-9._:-]{7,127}$/', $raw_key ) ? $raw_key : '';
	$audit_hold    = is_int( $raw_hold ) && $raw_hold > 0 ? $raw_hold : 0;
	$audit_ref     = is_int( $raw_reference ) && $raw_reference > 0 ? $raw_reference : 0;
	$valid         = \ChillyLean\WalletService::validateRequest( $raw_operation, $raw_wallet, $raw_amount, $raw_currency, $raw_key, $raw_hold, $raw_reference );
	if ( ! $valid->isOk() ) {
		$state = 'amount overflow' === $valid->error() ? 'overflow' : 'invalid';
		return chilly_wallet_service_reject( $audit_wallet, $actor_id, $audit_op, $audit_amount, 'USD' === $raw_currency ? 'USD' : '', $state, $audit_hold, $audit_ref, $audit_key );
	}
	$clean          = $valid->value();
	$operation      = (string) $clean['operation'];
	$wallet_user_id = (int) $clean['wallet_user_id'];
	$amount_cents   = (int) $clean['amount_cents'];
	$currency       = (string) $clean['currency'];
	$key            = (string) $clean['idempotency_key'];
	$hold_id        = (int) $clean['hold_id'];
	$reference_id   = (int) $clean['reference_journal_id'];
	if ( ! \ChillyLean\WalletService::authorize( $actor['id'] ?? null, $actor['roles'] ?? null, $actor['can_manage'] ?? null, $operation, $wallet_user_id ) ) {
		return chilly_wallet_service_reject( $wallet_user_id, $actor_id, $operation, $amount_cents, $currency, 'forbidden', $hold_id, $reference_id, $key );
	}
	$kind = \ChillyLean\WalletService::journalKind( $operation );
	$legs = \ChillyLean\WalletService::legs( $operation, $wallet_user_id, $amount_cents );
	if ( '' === $kind || ! \ChillyLean\DoubleEntryLedger::validate( $kind, $currency, $legs, $key )->isOk() ) {
		return chilly_wallet_service_reject( $wallet_user_id, $actor_id, $operation, $amount_cents, $currency, 'invalid', $hold_id, $reference_id, $key );
	}
	$hash  = \ChillyLean\WalletService::payloadHash( $clean );
	$delta = \ChillyLean\WalletService::availableDelta( $operation, $amount_cents );
	global $wpdb;
	$wallets    = $wpdb->prefix . 'chilly_wallets';
	$old_ledger = $wpdb->prefix . 'chilly_ledger';
	list( $journals, $legs_table ) = chilly_ledger_journal_tables();
	list( $holds, $audit_table ) = chilly_wallet_service_tables();
	if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
		return chilly_wallet_service_reject( $wallet_user_id, $actor_id, $operation, $amount_cents, $currency, 'failed', $hold_id, $reference_id, $key );
	}
	$wallet_row = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $wallets (user_id, balance_cents) VALUES (%d, 0)", $wallet_user_id ) );
	$balance    = false === $wallet_row ? null : $wpdb->get_var( $wpdb->prepare( "SELECT balance_cents FROM $wallets WHERE user_id = %d FOR UPDATE", $wallet_user_id ) );
	if ( null === $balance ) {
		$wpdb->query( 'ROLLBACK' );
		return chilly_wallet_service_reject( $wallet_user_id, $actor_id, $operation, $amount_cents, $currency, 'failed', $hold_id, $reference_id, $key );
	}
	$balance_cents = (int) $balance;
	$existing      = $wpdb->get_row( $wpdb->prepare( "SELECT id, payload_hash FROM $journals WHERE idempotency_key = %s", $key ) );
	if ( null !== $existing ) {
		$same       = hash_equals( (string) $existing->payload_hash, $hash );
		$journal_id = (int) $existing->id;
		$wpdb->query( 'ROLLBACK' );
		if ( $same ) {
			return chilly_wallet_service_duplicate( $wallet_user_id, $actor_id, $operation, $amount_cents, $journal_id, $reference_id, $key );
		}
		return chilly_wallet_service_reject( $wallet_user_id, $actor_id, $operation, $amount_cents, $currency, 'mismatch', $hold_id, $reference_id, $key );
	}
	if ( 'release' === $operation ) {
		$hold = $wpdb->get_row( $wpdb->prepare( "SELECT wallet_user_id, amount_cents, currency, state FROM $holds WHERE id = %d FOR UPDATE", $hold_id ) );
		if ( null === $hold || $wallet_user_id !== (int) $hold->wallet_user_id
			|| $amount_cents !== (int) $hold->amount_cents || 'USD' !== (string) $hold->currency
			|| 'held' !== (string) $hold->state ) {
			$wpdb->query( 'ROLLBACK' );
			return chilly_wallet_service_reject( $wallet_user_id, $actor_id, $operation, $amount_cents, $currency, 'invalid', $hold_id, $reference_id, $key );
		}
	}
	if ( 'refund' === $operation ) {
		$original = $wpdb->get_row( $wpdb->prepare( "SELECT kind, currency, total_cents FROM $journals WHERE id = %d", $reference_id ) );
		$leg      = $wpdb->get_var( $wpdb->prepare( "SELECT cents FROM $legs_table WHERE journal_id = %d AND account = %s AND user_id = %d", $reference_id, 'wallet:user', $wallet_user_id ) );
		$prior    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(amount_cents),0) FROM $audit_table WHERE operation = 'refund' AND state = 'applied' AND reference_journal_id = %d", $reference_id ) );
		if ( null === $original || 'debit' !== (string) $original->kind
			|| 'USD' !== (string) $original->currency || null === $leg
			|| -(int) $original->total_cents !== (int) $leg
			|| $amount_cents > (int) $original->total_cents
			|| $prior > (int) $original->total_cents - $amount_cents ) {
			$wpdb->query( 'ROLLBACK' );
			return chilly_wallet_service_reject( $wallet_user_id, $actor_id, $operation, $amount_cents, $currency, 'invalid', $hold_id, $reference_id, $key );
		}
	}
	$allowed = \ChillyLean\WalletService::balanceAllows( $operation, $balance_cents, $amount_cents );
	if ( ! $allowed->isOk() ) {
		$state = 'insufficient' === $allowed->error() ? 'insufficient' : ( 'overflow' === $allowed->error() ? 'overflow' : 'failed' );
		$wpdb->query( 'ROLLBACK' );
		return chilly_wallet_service_reject( $wallet_user_id, $actor_id, $operation, $amount_cents, $currency, $state, $hold_id, $reference_id, $key );
	}
	if ( $delta < 0 ) {
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE $wallets SET balance_cents = balance_cents - %d WHERE user_id = %d AND balance_cents >= %d", $amount_cents, $wallet_user_id, $amount_cents ) );
	} else {
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE $wallets SET balance_cents = balance_cents + %d WHERE user_id = %d AND balance_cents <= %d", $amount_cents, $wallet_user_id, \ChillyLean\WalletService::MAX_CENTS - $amount_cents ) );
	}
	if ( 1 !== (int) $updated ) {
		$wpdb->query( 'ROLLBACK' );
		return chilly_wallet_service_reject( $wallet_user_id, $actor_id, $operation, $amount_cents, $currency, 'failed', $hold_id, $reference_id, $key );
	}
	$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $journals (idempotency_key, payload_hash, kind, currency, total_cents, reverses_journal_id) VALUES (%s, %s, %s, %s, %d, 0)", $key, $hash, $kind, $currency, $amount_cents ) );
	if ( 1 !== (int) $inserted ) {
		// Cross-wallet race on one key: the unique journal key
		// settled it, rollback undoes this balance change.
		$wpdb->query( 'ROLLBACK' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, payload_hash FROM $journals WHERE idempotency_key = %s", $key ) );
		if ( null !== $row && hash_equals( (string) $row->payload_hash, $hash ) ) {
			return chilly_wallet_service_duplicate( $wallet_user_id, $actor_id, $operation, $amount_cents, (int) $row->id, $reference_id, $key );
		}
		if ( null !== $row ) {
			return chilly_wallet_service_reject( $wallet_user_id, $actor_id, $operation, $amount_cents, $currency, 'mismatch', $hold_id, $reference_id, $key );
		}
		return chilly_wallet_service_reject( $wallet_user_id, $actor_id, $operation, $amount_cents, $currency, 'failed', $hold_id, $reference_id, $key );
	}
	$journal_id    = (int) $wpdb->insert_id;
	$effective_hold = $hold_id;
	$writes_ok     = $journal_id > 0;
	if ( $writes_ok ) {
		foreach ( $legs as $leg ) {
			$leg_inserted = $wpdb->query( $wpdb->prepare( "INSERT INTO $legs_table (journal_id, account, user_id, org_id, cents) VALUES (%d, %s, %d, %d, %d)", $journal_id, $leg['account'], $leg['user_id'], $leg['org_id'], $leg['cents'] ) );
			if ( 1 !== (int) $leg_inserted ) {
				$writes_ok = false;
				break;
			}
		}
	}
	if ( $writes_ok && 'hold' === $operation ) {
		$hold_inserted = $wpdb->query( $wpdb->prepare( "INSERT INTO $holds (wallet_user_id, amount_cents, currency, state, hold_journal_id) VALUES (%d, %d, %s, 'held', %d)", $wallet_user_id, $amount_cents, $currency, $journal_id ) );
		$writes_ok     = 1 === (int) $hold_inserted;
		$effective_hold = $writes_ok ? (int) $wpdb->insert_id : 0;
	}
	if ( $writes_ok && 'release' === $operation ) {
		$released  = $wpdb->query( $wpdb->prepare( "UPDATE $holds SET state = 'released', release_journal_id = %d, released_at = CURRENT_TIMESTAMP WHERE id = %d AND state = 'held'", $journal_id, $hold_id ) );
		$writes_ok = 1 === (int) $released;
	}
	if ( $writes_ok ) {
		$mirrored  = $wpdb->insert(
			$old_ledger,
			array(
				'user_id' => $wallet_user_id,
				'cents'   => $delta,
				'kind'    => 'wallet_' . $operation,
			)
		);
		$writes_ok = 1 === (int) $mirrored;
	}
	if ( $writes_ok ) {
		$writes_ok = chilly_wallet_service_audit( $wallet_user_id, $actor_id, $operation, $amount_cents, $currency, 'applied', $journal_id, $effective_hold, $reference_id, $key );
	}
	if ( ! $writes_ok ) {
		$wpdb->query( 'ROLLBACK' );
		return chilly_wallet_service_reject( $wallet_user_id, $actor_id, $operation, $amount_cents, $currency, 'failed', $hold_id, $reference_id, $key );
	}
	if ( false === $wpdb->query( 'COMMIT' ) ) {
		// Outcome unknown; replaying the same key resolves it as
		// duplicate or applies it once, never twice.
		return chilly_wallet_service_reject( $wallet_user_id, $actor_id, $operation, $amount_cents, $currency, 'failed', $hold_id, $reference_id, $key );
	}
	return array(
		'state'         => 'applied',
		'journal_id'    => $journal_id,
		'hold_id'       => $effective_hold,
		'balance_cents' => $balance_cents + $delta,
	);
}

/**
 * WordPress boundary: the actor comes from the current user
 * and capability, never from request data.
 *
 * @param array<string,mixed> $request Untrusted request, shape enforced by apply.
 * @return array{state:string,journal_id:int,hold_id:int,balance_cents:int}
 */
function chilly_wallet_service_apply_current_user( array $request ): array {
	$user  = wp_get_current_user();
	$actor = array(
		'id'         => (int) $user->ID,
		'roles'      => $user->roles,
		'can_manage' => current_user_can( 'manage_options' ),
	);
	return chilly_wallet_service_apply( $request, $actor );
}

/**
 * Story 156 proof, once, test2 only, throwaway wallet 999006.
 * Full credit, debit, hold, release, refund cycle back to zero,
 * duplicate and mismatch replay, insufficient while held,
 * forbidden actors, float, string and bool amounts, double
 * release, over-refund, overflow, wallet row lock race,
 * migration repeat and downgrade shadow drop. Dry-run records
 * only: no payment, payout or provisioning call exists.
 */
function chilly_wallet_service_proof(): void {
	if ( get_option( 'chilly_wallet_service_proof_v1' ) ) { return; }
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) { return; }
	require_once __DIR__ . '/src/WalletService.php';
	global $wpdb;
	list( $holds, $audit_table ) = chilly_wallet_service_tables();
	list( $journals, $legs_table ) = chilly_ledger_journal_tables();
	unset( $journals );
	$user  = 999006;
	$admin = array( 'id' => 999007, 'roles' => array( 'administrator' ), 'can_manage' => true );
	$owner = array( 'id' => $user, 'roles' => array( 'chilly_reseller' ), 'can_manage' => false );
	$other = array( 'id' => 999008, 'roles' => array( 'chilly_reseller' ), 'can_manage' => false );
	$anon  = array( 'id' => 0, 'roles' => array(), 'can_manage' => false );
	$make  = static function ( string $operation, mixed $amount_cents, string $key, int $hold_id = 0, int $reference_id = 0 ) use ( $user ): array {
		return array(
			'operation'            => $operation,
			'wallet_user_id'       => $user,
			'amount_cents'         => $amount_cents,
			'currency'             => 'USD',
			'idempotency_key'      => $key,
			'hold_id'              => $hold_id,
			'reference_journal_id' => $reference_id,
		);
	};
	$applied_states = array( 'applied', 'duplicate' );
	$credit  = chilly_wallet_service_apply( $make( 'credit', 10000, 'story156-proof-credit' ), $admin );
	$debit   = chilly_wallet_service_apply( $make( 'debit', 2500, 'story156-proof-debit' ), $owner );
	$hold    = chilly_wallet_service_apply( $make( 'hold', 2000, 'story156-proof-hold' ), $owner );
	$insufficient_result = chilly_wallet_service_apply( $make( 'debit', 6000, 'story156-proof-insufficient' ), $owner );
	$release = chilly_wallet_service_apply( $make( 'release', 2000, 'story156-proof-release', $hold['hold_id'] ), $owner );
	$refund  = chilly_wallet_service_apply( $make( 'refund', 1000, 'story156-proof-refund', 0, $debit['journal_id'] ), $admin );
	$final   = chilly_wallet_service_apply( $make( 'debit', 8500, 'story156-proof-final-debit' ), $owner );
	$applied = 0;
	foreach ( array( $credit, $debit, $hold, $release, $refund, $final ) as $result ) {
		if ( in_array( $result['state'], $applied_states, true ) && $result['journal_id'] > 0 ) {
			$applied++;
		}
	}
	$insufficient = 'insufficient' === $insufficient_result['state'] ? 1 : 0;
	$replay       = chilly_wallet_service_apply( $make( 'credit', 10000, 'story156-proof-credit' ), $admin );
	$duplicate    = 'duplicate' === $replay['state'] && $replay['journal_id'] === $credit['journal_id'] ? 1 : 0;
	$mismatch_result = chilly_wallet_service_apply( $make( 'credit', 10001, 'story156-proof-credit' ), $admin );
	$mismatch     = 'mismatch' === $mismatch_result['state'] ? 1 : 0;
	$forbidden    = 0;
	$forbidden_results = array(
		chilly_wallet_service_apply( $make( 'debit', 100, 'story156-proof-forbidden-other' ), $other ),
		chilly_wallet_service_apply( $make( 'credit', 100, 'story156-proof-forbidden-credit' ), $owner ),
		chilly_wallet_service_apply( $make( 'debit', 100, 'story156-proof-forbidden-anon' ), $anon ),
	);
	foreach ( $forbidden_results as $result ) {
		if ( 'forbidden' === $result['state'] ) {
			$forbidden++;
		}
	}
	$invalid = 0;
	$invalid_results = array(
		chilly_wallet_service_apply(
			array(
				'operation'            => 'credit',
				'wallet_user_id'       => $user,
				'amount_cents' => 10.5,
				'currency'             => 'USD',
				'idempotency_key'      => 'story156-proof-float',
				'hold_id'              => 0,
				'reference_journal_id' => 0,
			),
			$admin
		),
		chilly_wallet_service_apply(
			array(
				'operation'            => 'credit',
				'wallet_user_id'       => $user,
				'amount_cents' => '100',
				'currency'             => 'USD',
				'idempotency_key'      => 'story156-proof-string',
				'hold_id'              => 0,
				'reference_journal_id' => 0,
			),
			$admin
		),
		chilly_wallet_service_apply(
			array(
				'operation'            => 'credit',
				'wallet_user_id'       => $user,
				'amount_cents' => true,
				'currency'             => 'USD',
				'idempotency_key'      => 'story156-proof-bool',
				'hold_id'              => 0,
				'reference_journal_id' => 0,
			),
			$admin
		),
		chilly_wallet_service_apply( $make( 'release', 2000, 'story156-proof-release-again', $hold['hold_id'] ), $owner ),
		chilly_wallet_service_apply( $make( 'refund', 2000, 'story156-proof-refund-over', 0, $debit['journal_id'] ), $admin ),
	);
	foreach ( $invalid_results as $result ) {
		if ( 'invalid' === $result['state'] ) {
			$invalid++;
		}
	}
	$balance_now    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT balance_cents FROM {$wpdb->prefix}chilly_wallets WHERE user_id = %d", $user ) );
	$overflow_amount = \ChillyLean\WalletService::MAX_CENTS - max( $balance_now, 0 ) + 1;
	$overflow       = 0;
	$overflow_results = array(
		chilly_wallet_service_apply( $make( 'credit', \ChillyLean\WalletService::MAX_CENTS + 1, 'story156-proof-overflow-amount' ), $admin ),
		chilly_wallet_service_apply( $make( 'credit', $overflow_amount, 'story156-proof-overflow-balance' ), $admin ),
	);
	foreach ( $overflow_results as $result ) {
		if ( 'overflow' === $result['state'] ) {
			$overflow++;
		}
	}
	// Race proof (story156-proof-race): one connection holds the
	// wallet row lock the service takes first, a second claiming
	// the same row must wait and time out, then succeed after
	// commit. Racing debits therefore serialise on this row.
	$race_ok = 0;
	try {
		$conn_a = new mysqli(
			defined( 'DB_HOST' ) ? (string) constant( 'DB_HOST' ) : 'localhost',
			defined( 'DB_USER' ) ? (string) constant( 'DB_USER' ) : '',
			defined( 'DB_PASSWORD' ) ? (string) constant( 'DB_PASSWORD' ) : '',
			defined( 'DB_NAME' ) ? (string) constant( 'DB_NAME' ) : ''
		);
		$conn_b = new mysqli(
			defined( 'DB_HOST' ) ? (string) constant( 'DB_HOST' ) : 'localhost',
			defined( 'DB_USER' ) ? (string) constant( 'DB_USER' ) : '',
			defined( 'DB_PASSWORD' ) ? (string) constant( 'DB_PASSWORD' ) : '',
			defined( 'DB_NAME' ) ? (string) constant( 'DB_NAME' ) : ''
		);
		if ( ! $conn_a->connect_errno && ! $conn_b->connect_errno ) {
			$wallets_table = $wpdb->prefix . 'chilly_wallets';
			$claim         = "SELECT balance_cents FROM $wallets_table WHERE user_id = $user FOR UPDATE";
			$conn_a->query( 'START TRANSACTION' );
			$conn_a->query( $claim );
			$conn_b->query( 'SET SESSION innodb_lock_wait_timeout = 2' );
			$conn_b->query( 'START TRANSACTION' );
			try {
				$blocked = false === $conn_b->query( $claim );
			} catch ( mysqli_sql_exception $blocked_error ) {
				$blocked = true;
			}
			$conn_b->query( 'ROLLBACK' );
			$conn_a->query( 'COMMIT' );
			$conn_b->query( 'START TRANSACTION' );
			$after   = $conn_b->query( $claim );
			$race_ok = $blocked && false !== $after ? 1 : 0;
			$conn_b->query( 'ROLLBACK' );
		}
		$conn_a->close();
		$conn_b->close();
	} catch ( mysqli_sql_exception $race_error ) {
		$race_ok = 0;
	}
	// Migration repeat changes nothing.
	$before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $audit_table" );
	chilly_wallet_service_migrate();
	chilly_wallet_service_migrate();
	$after        = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $audit_table" );
	$migration_ok = $before === $after
		&& \ChillyLean\WalletService::SCHEMA_VERSION === (int) get_option( 'chilly_wallet_schema_version', 0 ) ? 1 : 0;
	// Downgrade proof on shadow tables from the same DDL.
	$shadow_holds = $wpdb->prefix . 'chilly_wallet_holds_shadow156';
	$shadow_audit = $wpdb->prefix . 'chilly_wallet_audit_shadow156';
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	foreach ( \ChillyLean\WalletService::dropSql( $shadow_holds, $shadow_audit ) as $statement ) {
		$wpdb->query( $statement );
	}
	foreach ( \ChillyLean\WalletService::createSql( $shadow_holds, $shadow_audit, $wpdb->get_charset_collate() ) as $statement ) {
		dbDelta( $statement );
	}
	foreach ( \ChillyLean\WalletService::dropSql( $shadow_holds, $shadow_audit ) as $statement ) {
		$wpdb->query( $statement );
	}
	$shadow_gone  = null === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $shadow_holds ) ) );
	$downgrade_ok = $shadow_gone ? 1 : 0;
	$balance      = (int) $wpdb->get_var( $wpdb->prepare( "SELECT balance_cents FROM {$wpdb->prefix}chilly_wallets WHERE user_id = %d", $user ) );
	$held         = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(amount_cents),0) FROM $holds WHERE wallet_user_id = %d AND state = 'held'", $user ) );
	$old_sum      = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(cents),0) FROM {$wpdb->prefix}chilly_ledger WHERE user_id = %d", $user ) );
	$journal_sum  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(cents),0) FROM $legs_table WHERE account = %s AND user_id = %d", 'wallet:user', $user ) );
	$audit_applied = (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(*) FROM $audit_table WHERE state = 'applied' AND idempotency_key IN (%s, %s, %s, %s, %s, %s)",
			'story156-proof-credit',
			'story156-proof-debit',
			'story156-proof-hold',
			'story156-proof-release',
			'story156-proof-refund',
			'story156-proof-final-debit'
		)
	);
	if ( 6 !== $applied || 1 !== $duplicate || 1 !== $mismatch || 1 !== $insufficient
		|| 3 !== $forbidden || 5 !== $invalid || 2 !== $overflow || 1 !== $race_ok
		|| 1 !== $migration_ok || 1 !== $downgrade_ok || 0 !== $balance || 0 !== $held
		|| 0 !== $old_sum || 0 !== $journal_sum || 6 !== $audit_applied ) {
		return;
	}
	update_option(
		'chilly_wallet_service_proof_v1',
		array(
			'applied'      => $applied,
			'duplicate'    => $duplicate,
			'mismatch'     => $mismatch,
			'insufficient' => $insufficient,
			'forbidden'  => $forbidden,
			'invalid'    => $invalid,
			'overflow'     => $overflow,
			'race'         => $race_ok,
			'audit'        => $audit_applied,
			'migration'    => $migration_ok,
			'downgrade'    => $downgrade_ok,
			'balance'      => $balance,
			'held'         => $held,
			'schema'       => (int) get_option( 'chilly_wallet_schema_version', 0 ),
		)
	);
}
add_action( 'plugins_loaded', 'chilly_wallet_service_proof', 26 );

/** Story 156 proof marker for smoke; unknown renders fail values. */
function chilly_wallet_service_marker(): void {
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) { return; }
	$p = get_option( 'chilly_wallet_service_proof_v1', array() );
	$g = static fn( string $k ): string => is_array( $p ) && isset( $p[ $k ] ) ? (string) (int) $p[ $k ] : 'unknown';
	echo '<p data-wallet-service-proof="1" data-applied="' . esc_attr( $g( 'applied' ) )
		. '" data-duplicate="' . esc_attr( $g( 'duplicate' ) )
		. '" data-mismatch="' . esc_attr( $g( 'mismatch' ) )
		. '" data-insufficient="' . esc_attr( $g( 'insufficient' ) )
		. '" data-forbidden="' . esc_attr( $g( 'forbidden' ) )
		. '" data-invalid="' . esc_attr( $g( 'invalid' ) )
		. '" data-overflow="' . esc_attr( $g( 'overflow' ) )
		. '" data-race="' . esc_attr( $g( 'race' ) )
		. '" data-audit="' . esc_attr( $g( 'audit' ) )
		. '" data-migration="' . esc_attr( $g( 'migration' ) )
		. '" data-downgrade="' . esc_attr( $g( 'downgrade' ) )
		. '" data-balance="' . esc_attr( $g( 'balance' ) )
		. '" data-held="' . esc_attr( $g( 'held' ) )
		. '" data-schema="' . esc_attr( $g( 'schema' ) )
		. '" data-dry-run="1" hidden>wallet service proof</p>';
}
add_action( 'wp_footer', 'chilly_wallet_service_marker', 33 );

/**
 * Story 157: dry-run order and inventory booking on the Story
 * 155 journal and Story 156 wallet. Reserve holds wallet money
 * and inventory, capture settles the hold into revenue and the
 * quantity into sold, release returns both. One transaction
 * per applied operation: conditional wallet and inventory
 * updates, balanced journal and legs, hold and booking state,
 * old-ledger mirror where available balance moves, idempotency
 * claim and audit row. Test2 host only, dry-run ON, no public
 * trigger, no payment, provisioning or supplier call.
 *
 * @return array{0:string,1:string,2:string,3:string} Inventory, bookings, claims and audit table names.
 */
function chilly_order_booking_tables(): array {
	global $wpdb;
	return array(
		$wpdb->prefix . 'chilly_booking_inventory',
		$wpdb->prefix . 'chilly_booking_orders',
		$wpdb->prefix . 'chilly_booking_claims',
		$wpdb->prefix . 'chilly_booking_audit',
	);
}

/** Versioned, idempotent migration; repeat loads change nothing. */
function chilly_order_booking_migrate(): void {
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) { return; }
	require_once __DIR__ . '/src/OrderBooking.php';
	global $wpdb;
	list( $inventory, $bookings, $claims, $audit_table ) = chilly_order_booking_tables();
	$exists = array();
	foreach ( array( $inventory, $bookings, $claims, $audit_table ) as $table ) {
		$exists[] = $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}
	if ( ! in_array( false, $exists, true )
		&& \ChillyLean\OrderBooking::SCHEMA_VERSION === (int) get_option( 'chilly_booking_schema_version', 0 ) ) {
		return;
	}
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$sql = \ChillyLean\OrderBooking::createSql( $inventory, $bookings, $claims, $audit_table, $wpdb->get_charset_collate() );
	if ( 4 !== count( $sql ) ) { return; }
	foreach ( $sql as $statement ) {
		dbDelta( $statement );
	}
	$ok = true;
	foreach ( array( $inventory, $bookings, $claims, $audit_table ) as $table ) {
		$ok = $ok && $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}
	if ( $ok ) {
		update_option( 'chilly_booking_schema_version', \ChillyLean\OrderBooking::SCHEMA_VERSION );
	}
}
add_action( 'plugins_loaded', 'chilly_order_booking_migrate', 8 );

/**
 * Append one audit row. Audit is insert-only: no update or
 * delete path exists. Returns false when the row did not land,
 * so callers fail closed instead of booking unaudited.
 */
function chilly_order_booking_audit( int $booking_id, int $wallet_user_id, int $actor_user_id, string $operation, int $product_id, int $quantity, int $amount_cents, string $state, int $journal_id, int $hold_id, string $idempotency_key ): bool {
	global $wpdb;
	list( $inventory, $bookings, $claims, $audit_table ) = chilly_order_booking_tables();
	unset( $inventory, $bookings, $claims );
	$inserted = $wpdb->query(
		$wpdb->prepare(
			"INSERT INTO $audit_table (booking_id, wallet_user_id, actor_user_id, operation, product_id, quantity, amount_cents, currency, state, journal_id, hold_id, idempotency_key) VALUES (%d, %d, %d, %s, %d, %d, %d, 'USD', %s, %d, %d, %s)",
			$booking_id,
			$wallet_user_id,
			$actor_user_id,
			$operation,
			$product_id,
			$quantity,
			$amount_cents,
			$state,
			$journal_id,
			$hold_id,
			$idempotency_key
		)
	);
	return 1 === (int) $inserted;
}

/**
 * Audit one rejected outcome and build its result. Balance and
 * available quantity are -1 (unknown or not disclosed) on
 * every rejection, and no booking row is created by a refusal.
 *
 * @return array{state:string,booking_id:int,journal_id:int,hold_id:int,balance_cents:int,available_quantity:int,booking_state:string}
 */
function chilly_order_booking_reject( int $booking_id, int $wallet_user_id, int $actor_user_id, string $operation, int $product_id, int $quantity, int $amount_cents, string $state, int $hold_id, string $idempotency_key ): array {
	$audited = chilly_order_booking_audit( $booking_id, $wallet_user_id, $actor_user_id, $operation, $product_id, $quantity, $amount_cents, $state, 0, $hold_id, $idempotency_key );
	return array(
		'state'              => $audited ? $state : 'failed',
		'booking_id'         => 0,
		'journal_id'         => 0,
		'hold_id'            => 0,
		'balance_cents'      => -1,
		'available_quantity' => -1,
		'booking_state'      => '',
	);
}

/**
 * Build a duplicate-replay result from the first claim: first
 * booking and journal ids, current balance, available quantity
 * and booking state, one duplicate audit row. Nothing moves
 * on a replay.
 *
 * @return array{state:string,booking_id:int,journal_id:int,hold_id:int,balance_cents:int,available_quantity:int,booking_state:string}
 */
function chilly_order_booking_duplicate( int $booking_id, int $wallet_user_id, int $actor_user_id, string $operation, int $product_id, int $quantity, int $amount_cents, int $journal_id, string $idempotency_key ): array {
	global $wpdb;
	list( $inventory, $bookings, $claims, $audit_table ) = chilly_order_booking_tables();
	unset( $claims, $audit_table );
	$hold_id       = 0;
	$booking_state = '';
	if ( $booking_id > 0 ) {
		$booking = $wpdb->get_row( $wpdb->prepare( "SELECT product_id, quantity, amount_cents, state, hold_id FROM $bookings WHERE id = %d", $booking_id ) );
		if ( null !== $booking ) {
			$product_id    = (int) $booking->product_id;
			$quantity      = (int) $booking->quantity;
			$amount_cents  = (int) $booking->amount_cents;
			$booking_state = (string) $booking->state;
			$hold_id       = (int) $booking->hold_id;
		}
	}
	$balance   = $wallet_user_id > 0
		? $wpdb->get_var( $wpdb->prepare( "SELECT balance_cents FROM {$wpdb->prefix}chilly_wallets WHERE user_id = %d", $wallet_user_id ) )
		: null;
	$available = $product_id > 0
		? $wpdb->get_var( $wpdb->prepare( "SELECT available_quantity FROM $inventory WHERE product_id = %d", $product_id ) )
		: null;
	$audited   = chilly_order_booking_audit( $booking_id, $wallet_user_id, $actor_user_id, $operation, $product_id, $quantity, $amount_cents, 'duplicate', $journal_id, $hold_id, $idempotency_key );
	return array(
		'state'              => $audited ? 'duplicate' : 'failed',
		'booking_id'         => $booking_id,
		'journal_id'         => $journal_id,
		'hold_id'            => $hold_id,
		'balance_cents'      => null === $balance ? -1 : (int) $balance,
		'available_quantity' => null === $available ? -1 : (int) $available,
		'booking_state'      => $booking_state,
	);
}

/**
 * Apply one booking operation, internal code only.
 *
 * Request keys: operation, wallet_user_id, product_id,
 * quantity, amount_cents, currency, idempotency_key,
 * booking_id. Actor keys: id, roles, can_manage. Lock order is
 * always wallet row, then inventory row, then booking row,
 * then hold row, so racing reserve, capture and release
 * operations serialise without deadlock; stock takes only the
 * inventory row. Unique claim, booking and journal keys settle
 * cross-wallet key races, with the loser's changes rolled
 * back. Replay returns duplicate, replay with a different
 * payload returns mismatch, and neither moves money or stock.
 *
 * @param array<string,mixed> $request Untrusted request, shape enforced here.
 * @param array<string,mixed> $actor Actor from the service boundary.
 * @return array{state:string,booking_id:int,journal_id:int,hold_id:int,balance_cents:int,available_quantity:int,booking_state:string}
 */
function chilly_order_booking_apply( array $request, array $actor ): array {
	$failed = array(
		'state'              => 'failed',
		'booking_id'         => 0,
		'journal_id'         => 0,
		'hold_id'            => 0,
		'balance_cents'      => -1,
		'available_quantity' => -1,
		'booking_state'      => '',
	);
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) {
		return $failed;
	}
	require_once __DIR__ . '/src/OrderBooking.php';
	require_once __DIR__ . '/src/WalletService.php';
	require_once __DIR__ . '/src/DoubleEntryLedger.php';
	$raw_operation = $request['operation'] ?? null;
	$raw_wallet    = $request['wallet_user_id'] ?? null;
	$raw_product   = $request['product_id'] ?? null;
	$raw_quantity  = $request['quantity'] ?? null;
	$raw_amount    = $request['amount_cents'] ?? null;
	$raw_currency  = $request['currency'] ?? null;
	$raw_key       = $request['idempotency_key'] ?? null;
	$raw_booking   = $request['booking_id'] ?? 0;
	$actor_id      = isset( $actor['id'] ) && is_int( $actor['id'] ) ? $actor['id'] : 0;
	$audit_op      = is_string( $raw_operation ) && in_array( $raw_operation, \ChillyLean\OrderBooking::OPERATIONS, true ) ? $raw_operation : 'invalid';
	$audit_wallet  = is_int( $raw_wallet ) && $raw_wallet > 0 ? $raw_wallet : 0;
	$audit_product = is_int( $raw_product ) && $raw_product > 0 ? $raw_product : 0;
	$audit_qty     = is_int( $raw_quantity ) ? $raw_quantity : 0;
	$audit_amount  = is_int( $raw_amount ) ? $raw_amount : 0;
	$audit_booking = is_int( $raw_booking ) && $raw_booking > 0 ? $raw_booking : 0;
	$audit_key     = is_string( $raw_key ) && 1 === preg_match( '/^[A-Za-z0-9][A-Za-z0-9._:-]{7,127}$/', $raw_key ) ? $raw_key : '';
	$valid         = \ChillyLean\OrderBooking::validateRequest( $raw_operation, $raw_wallet, $raw_product, $raw_quantity, $raw_amount, $raw_currency, $raw_key, $raw_booking );
	if ( ! $valid->isOk() ) {
		$state = in_array( $valid->error(), array( 'amount overflow', 'quantity overflow' ), true ) ? 'overflow' : 'invalid';
		return chilly_order_booking_reject( $audit_booking, $audit_wallet, $actor_id, $audit_op, $audit_product, $audit_qty, $audit_amount, $state, 0, $audit_key );
	}
	$clean          = $valid->value();
	$operation      = (string) $clean['operation'];
	$wallet_user_id = (int) $clean['wallet_user_id'];
	$product_id     = (int) $clean['product_id'];
	$quantity       = (int) $clean['quantity'];
	$amount_cents   = (int) $clean['amount_cents'];
	$key            = (string) $clean['idempotency_key'];
	$booking_id     = (int) $clean['booking_id'];
	if ( ! \ChillyLean\OrderBooking::authorize( $actor['id'] ?? null, $actor['roles'] ?? null, $actor['can_manage'] ?? null, $operation, $wallet_user_id ) ) {
		return chilly_order_booking_reject( $booking_id, $wallet_user_id, $actor_id, $operation, $product_id, $quantity, $amount_cents, 'forbidden', 0, $key );
	}
	$hash = \ChillyLean\OrderBooking::payloadHash( $clean );
	global $wpdb;
	$wallets    = $wpdb->prefix . 'chilly_wallets';
	$old_ledger = $wpdb->prefix . 'chilly_ledger';
	list( $journals, $legs_table ) = chilly_ledger_journal_tables();
	list( $holds, $wallet_audit ) = chilly_wallet_service_tables();
	unset( $wallet_audit );
	list( $inventory, $bookings, $claims, $audit_table ) = chilly_order_booking_tables();
	unset( $audit_table );
	// Capture and release learn the product from the booking
	// before locking; every field is re-read under the locks.
	if ( 'capture' === $operation || 'release' === $operation ) {
		$peek = $wpdb->get_row( $wpdb->prepare( "SELECT product_id FROM $bookings WHERE id = %d", $booking_id ) );
		if ( null === $peek ) {
			return chilly_order_booking_reject( $booking_id, $wallet_user_id, $actor_id, $operation, 0, 0, 0, 'invalid', 0, $key );
		}
		$product_id = (int) $peek->product_id;
	}
	if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
		return chilly_order_booking_reject( $booking_id, $wallet_user_id, $actor_id, $operation, $product_id, $quantity, $amount_cents, 'failed', 0, $key );
	}
	$balance_cents = -1;
	if ( 'stock' !== $operation ) {
		$wallet_row = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $wallets (user_id, balance_cents) VALUES (%d, 0)", $wallet_user_id ) );
		$balance    = false === $wallet_row ? null : $wpdb->get_var( $wpdb->prepare( "SELECT balance_cents FROM $wallets WHERE user_id = %d FOR UPDATE", $wallet_user_id ) );
		if ( null === $balance ) {
			$wpdb->query( 'ROLLBACK' );
			return chilly_order_booking_reject( $booking_id, $wallet_user_id, $actor_id, $operation, $product_id, $quantity, $amount_cents, 'failed', 0, $key );
		}
		$balance_cents = (int) $balance;
		$claim         = $wpdb->get_row( $wpdb->prepare( "SELECT payload_hash, booking_id, journal_id FROM $claims WHERE idempotency_key = %s", $key ) );
		if ( null !== $claim ) {
			$same = hash_equals( (string) $claim->payload_hash, $hash );
			$wpdb->query( 'ROLLBACK' );
			if ( $same ) {
				return chilly_order_booking_duplicate( (int) $claim->booking_id, $wallet_user_id, $actor_id, $operation, $product_id, $quantity, $amount_cents, (int) $claim->journal_id, $key );
			}
			return chilly_order_booking_reject( $booking_id, $wallet_user_id, $actor_id, $operation, $product_id, $quantity, $amount_cents, 'mismatch', 0, $key );
		}
	}
	$inventory_row = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $inventory (product_id, available_quantity, reserved_quantity, sold_quantity) VALUES (%d, 0, 0, 0)", $product_id ) );
	$stock_row     = false === $inventory_row ? null : $wpdb->get_row( $wpdb->prepare( "SELECT available_quantity, reserved_quantity, sold_quantity FROM $inventory WHERE product_id = %d FOR UPDATE", $product_id ) );
	if ( null === $stock_row ) {
		$wpdb->query( 'ROLLBACK' );
		return chilly_order_booking_reject( $booking_id, $wallet_user_id, $actor_id, $operation, $product_id, $quantity, $amount_cents, 'failed', 0, $key );
	}
	$available = (int) $stock_row->available_quantity;
	$reserved  = (int) $stock_row->reserved_quantity;
	if ( 'stock' === $operation ) {
		$claim = $wpdb->get_row( $wpdb->prepare( "SELECT payload_hash, booking_id, journal_id FROM $claims WHERE idempotency_key = %s", $key ) );
		if ( null !== $claim ) {
			$same = hash_equals( (string) $claim->payload_hash, $hash );
			$wpdb->query( 'ROLLBACK' );
			if ( $same ) {
				return chilly_order_booking_duplicate( (int) $claim->booking_id, $wallet_user_id, $actor_id, $operation, $product_id, $quantity, $amount_cents, (int) $claim->journal_id, $key );
			}
			return chilly_order_booking_reject( $booking_id, $wallet_user_id, $actor_id, $operation, $product_id, $quantity, $amount_cents, 'mismatch', 0, $key );
		}
	}
	$hold_id = 0;
	if ( 'capture' === $operation || 'release' === $operation ) {
		$booking = $wpdb->get_row( $wpdb->prepare( "SELECT wallet_user_id, product_id, quantity, amount_cents, currency, state, hold_id FROM $bookings WHERE id = %d FOR UPDATE", $booking_id ) );
		if ( null === $booking || $wallet_user_id !== (int) $booking->wallet_user_id
			|| $product_id !== (int) $booking->product_id || 'USD' !== (string) $booking->currency
			|| ! \ChillyLean\OrderBooking::transitionAllowed( (string) $booking->state, $operation ) ) {
			$wpdb->query( 'ROLLBACK' );
			return chilly_order_booking_reject( $booking_id, $wallet_user_id, $actor_id, $operation, $product_id, $quantity, $amount_cents, 'invalid', 0, $key );
		}
		$quantity     = (int) $booking->quantity;
		$amount_cents = (int) $booking->amount_cents;
		$hold_id      = (int) $booking->hold_id;
		$hold         = $wpdb->get_row( $wpdb->prepare( "SELECT wallet_user_id, amount_cents, currency, state FROM $holds WHERE id = %d FOR UPDATE", $hold_id ) );
		if ( null === $hold || $wallet_user_id !== (int) $hold->wallet_user_id
			|| $amount_cents !== (int) $hold->amount_cents || 'USD' !== (string) $hold->currency
			|| 'booked' !== (string) $hold->state ) {
			$wpdb->query( 'ROLLBACK' );
			return chilly_order_booking_reject( $booking_id, $wallet_user_id, $actor_id, $operation, $product_id, $quantity, $amount_cents, 'invalid', $hold_id, $key );
		}
	}
	$inventory_allowed = \ChillyLean\OrderBooking::inventoryAllows( $operation, $available, $reserved, $quantity );
	if ( ! $inventory_allowed->isOk() ) {
		$state = 'oversell' === $inventory_allowed->error() ? 'oversell'
			: ( 'overflow' === $inventory_allowed->error() ? 'overflow' : 'failed' );
		$wpdb->query( 'ROLLBACK' );
		return chilly_order_booking_reject( $booking_id, $wallet_user_id, $actor_id, $operation, $product_id, $quantity, $amount_cents, $state, $hold_id, $key );
	}
	if ( 'reserve' === $operation || 'release' === $operation ) {
		$wallet_op = 'reserve' === $operation ? 'hold' : 'release';
		$allowed   = \ChillyLean\WalletService::balanceAllows( $wallet_op, $balance_cents, $amount_cents );
		if ( ! $allowed->isOk() ) {
			$state = 'insufficient' === $allowed->error() ? 'insufficient'
				: ( 'overflow' === $allowed->error() ? 'overflow' : 'failed' );
			$wpdb->query( 'ROLLBACK' );
			return chilly_order_booking_reject( $booking_id, $wallet_user_id, $actor_id, $operation, $product_id, $quantity, $amount_cents, $state, $hold_id, $key );
		}
	}
	$kind = \ChillyLean\OrderBooking::journalKind( $operation );
	$legs = \ChillyLean\OrderBooking::legs( $operation, $wallet_user_id, $amount_cents );
	if ( 'stock' !== $operation
		&& ( '' === $kind || ! \ChillyLean\DoubleEntryLedger::validate( $kind, 'USD', $legs, $key )->isOk() ) ) {
		$wpdb->query( 'ROLLBACK' );
		return chilly_order_booking_reject( $booking_id, $wallet_user_id, $actor_id, $operation, $product_id, $quantity, $amount_cents, 'invalid', $hold_id, $key );
	}
	$max_inventory = \ChillyLean\OrderBooking::MAX_INVENTORY;
	if ( 'stock' === $operation ) {
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE $inventory SET available_quantity = available_quantity + %d WHERE product_id = %d AND available_quantity <= %d", $quantity, $product_id, $max_inventory - $quantity ) );
	} elseif ( 'reserve' === $operation ) {
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE $wallets SET balance_cents = balance_cents - %d WHERE user_id = %d AND balance_cents >= %d", $amount_cents, $wallet_user_id, $amount_cents ) );
		if ( 1 === (int) $updated ) {
			$updated = $wpdb->query( $wpdb->prepare( "UPDATE $inventory SET available_quantity = available_quantity - %d, reserved_quantity = reserved_quantity + %d WHERE product_id = %d AND available_quantity >= %d", $quantity, $quantity, $product_id, $quantity ) );
		}
	} elseif ( 'capture' === $operation ) {
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE $inventory SET reserved_quantity = reserved_quantity - %d, sold_quantity = sold_quantity + %d WHERE product_id = %d AND reserved_quantity >= %d", $quantity, $quantity, $product_id, $quantity ) );
	} else {
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE $wallets SET balance_cents = balance_cents + %d WHERE user_id = %d AND balance_cents <= %d", $amount_cents, $wallet_user_id, \ChillyLean\WalletService::MAX_CENTS - $amount_cents ) );
		if ( 1 === (int) $updated ) {
			$updated = $wpdb->query( $wpdb->prepare( "UPDATE $inventory SET reserved_quantity = reserved_quantity - %d, available_quantity = available_quantity + %d WHERE product_id = %d AND reserved_quantity >= %d AND available_quantity <= %d", $quantity, $quantity, $product_id, $quantity, $max_inventory - $quantity ) );
		}
	}
	if ( 1 !== (int) $updated ) {
		$wpdb->query( 'ROLLBACK' );
		return chilly_order_booking_reject( $booking_id, $wallet_user_id, $actor_id, $operation, $product_id, $quantity, $amount_cents, 'failed', $hold_id, $key );
	}
	$journal_id = 0;
	$writes_ok  = true;
	if ( 'stock' !== $operation ) {
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $journals (idempotency_key, payload_hash, kind, currency, total_cents, reverses_journal_id) VALUES (%s, %s, %s, 'USD', %d, 0)", $key, $hash, $kind, $amount_cents ) );
		if ( 1 !== (int) $inserted ) {
			// Cross-wallet race on one key: a unique key settled
			// it, rollback undoes balance and inventory changes.
			$wpdb->query( 'ROLLBACK' );
			$claim = $wpdb->get_row( $wpdb->prepare( "SELECT payload_hash, booking_id, journal_id FROM $claims WHERE idempotency_key = %s", $key ) );
			if ( null !== $claim && hash_equals( (string) $claim->payload_hash, $hash ) ) {
				return chilly_order_booking_duplicate( (int) $claim->booking_id, $wallet_user_id, $actor_id, $operation, $product_id, $quantity, $amount_cents, (int) $claim->journal_id, $key );
			}
			if ( null !== $claim ) {
				return chilly_order_booking_reject( $booking_id, $wallet_user_id, $actor_id, $operation, $product_id, $quantity, $amount_cents, 'mismatch', $hold_id, $key );
			}
			$journal = $wpdb->get_row( $wpdb->prepare( "SELECT id FROM $journals WHERE idempotency_key = %s", $key ) );
			return chilly_order_booking_reject( $booking_id, $wallet_user_id, $actor_id, $operation, $product_id, $quantity, $amount_cents, null !== $journal ? 'mismatch' : 'failed', $hold_id, $key );
		}
		$journal_id = (int) $wpdb->insert_id;
		$writes_ok  = $journal_id > 0;
		if ( $writes_ok ) {
			foreach ( $legs as $leg ) {
				$leg_inserted = $wpdb->query( $wpdb->prepare( "INSERT INTO $legs_table (journal_id, account, user_id, org_id, cents) VALUES (%d, %s, %d, %d, %d)", $journal_id, $leg['account'], $leg['user_id'], $leg['org_id'], $leg['cents'] ) );
				if ( 1 !== (int) $leg_inserted ) {
					$writes_ok = false;
					break;
				}
			}
		}
	}
	if ( $writes_ok && 'reserve' === $operation ) {
		$hold_inserted = $wpdb->query( $wpdb->prepare( "INSERT INTO $holds (wallet_user_id, amount_cents, currency, state, hold_journal_id) VALUES (%d, %d, 'USD', 'booked', %d)", $wallet_user_id, $amount_cents, $journal_id ) );
		$writes_ok     = 1 === (int) $hold_inserted;
		$hold_id       = $writes_ok ? (int) $wpdb->insert_id : 0;
	}
	if ( $writes_ok && 'capture' === $operation ) {
		$captured  = $wpdb->query( $wpdb->prepare( "UPDATE $holds SET state = 'captured' WHERE id = %d AND state = 'booked'", $hold_id ) );
		$writes_ok = 1 === (int) $captured;
	}
	if ( $writes_ok && 'release' === $operation ) {
		$released  = $wpdb->query( $wpdb->prepare( "UPDATE $holds SET state = 'released', release_journal_id = %d, released_at = CURRENT_TIMESTAMP WHERE id = %d AND state = 'booked'", $journal_id, $hold_id ) );
		$writes_ok = 1 === (int) $released;
	}
	if ( $writes_ok && 'reserve' === $operation ) {
		$booking_inserted = $wpdb->query( $wpdb->prepare( "INSERT INTO $bookings (idempotency_key, payload_hash, wallet_user_id, product_id, quantity, amount_cents, currency, state, hold_id, reserve_journal_id) VALUES (%s, %s, %d, %d, %d, %d, 'USD', 'reserved', %d, %d)", $key, $hash, $wallet_user_id, $product_id, $quantity, $amount_cents, $hold_id, $journal_id ) );
		$writes_ok        = 1 === (int) $booking_inserted;
		$booking_id       = $writes_ok ? (int) $wpdb->insert_id : 0;
	}
	if ( $writes_ok && 'capture' === $operation ) {
		$booking_updated = $wpdb->query( $wpdb->prepare( "UPDATE $bookings SET state = 'captured', capture_journal_id = %d, updated_at = CURRENT_TIMESTAMP WHERE id = %d AND state = 'reserved'", $journal_id, $booking_id ) );
		$writes_ok       = 1 === (int) $booking_updated;
	}
	if ( $writes_ok && 'release' === $operation ) {
		$booking_updated = $wpdb->query( $wpdb->prepare( "UPDATE $bookings SET state = 'released', release_journal_id = %d, updated_at = CURRENT_TIMESTAMP WHERE id = %d AND state = 'reserved'", $journal_id, $booking_id ) );
		$writes_ok       = 1 === (int) $booking_updated;
	}
	$delta = \ChillyLean\OrderBooking::availableDelta( $operation, $amount_cents );
	if ( $writes_ok && 0 !== $delta ) {
		$mirrored  = $wpdb->insert(
			$old_ledger,
			array(
				'user_id' => $wallet_user_id,
				'cents'   => $delta,
				'kind'    => 'booking_' . $operation,
			)
		);
		$writes_ok = 1 === (int) $mirrored;
	}
	if ( $writes_ok ) {
		$claimed   = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $claims (idempotency_key, payload_hash, operation, wallet_user_id, product_id, booking_id, journal_id) VALUES (%s, %s, %s, %d, %d, %d, %d)", $key, $hash, $operation, $wallet_user_id, $product_id, $booking_id, $journal_id ) );
		$writes_ok = 1 === (int) $claimed;
		if ( ! $writes_ok ) {
			$wpdb->query( 'ROLLBACK' );
			$claim = $wpdb->get_row( $wpdb->prepare( "SELECT payload_hash, booking_id, journal_id FROM $claims WHERE idempotency_key = %s", $key ) );
			if ( null !== $claim && hash_equals( (string) $claim->payload_hash, $hash ) ) {
				return chilly_order_booking_duplicate( (int) $claim->booking_id, $wallet_user_id, $actor_id, $operation, $product_id, $quantity, $amount_cents, (int) $claim->journal_id, $key );
			}
			return chilly_order_booking_reject( $booking_id, $wallet_user_id, $actor_id, $operation, $product_id, $quantity, $amount_cents, null !== $claim ? 'mismatch' : 'failed', $hold_id, $key );
		}
	}
	if ( $writes_ok ) {
		$writes_ok = chilly_order_booking_audit( $booking_id, $wallet_user_id, $actor_id, $operation, $product_id, $quantity, $amount_cents, 'applied', $journal_id, $hold_id, $key );
	}
	if ( ! $writes_ok ) {
		$wpdb->query( 'ROLLBACK' );
		return chilly_order_booking_reject( $booking_id, $wallet_user_id, $actor_id, $operation, $product_id, $quantity, $amount_cents, 'failed', $hold_id, $key );
	}
	if ( false === $wpdb->query( 'COMMIT' ) ) {
		// Outcome unknown; replaying the same key resolves it as
		// duplicate or applies it once, never twice.
		return chilly_order_booking_reject( $booking_id, $wallet_user_id, $actor_id, $operation, $product_id, $quantity, $amount_cents, 'failed', $hold_id, $key );
	}
	$available_after = match ( $operation ) {
		'stock', 'release' => $available + $quantity,
		'reserve' => $available - $quantity,
		default => $available,
	};
	return array(
		'state'              => 'applied',
		'booking_id'         => $booking_id,
		'journal_id'         => $journal_id,
		'hold_id'            => $hold_id,
		'balance_cents'      => 'stock' === $operation ? -1 : $balance_cents + $delta,
		'available_quantity' => $available_after,
		'booking_state'      => \ChillyLean\OrderBooking::stateAfter( $operation ),
	);
}

/**
 * WordPress boundary: the actor comes from the current user
 * and capability, never from request data.
 *
 * @param array<string,mixed> $request Untrusted request, shape enforced by apply.
 * @return array{state:string,booking_id:int,journal_id:int,hold_id:int,balance_cents:int,available_quantity:int,booking_state:string}
 */
function chilly_order_booking_apply_current_user( array $request ): array {
	$user  = wp_get_current_user();
	$actor = array(
		'id'         => (int) $user->ID,
		'roles'      => $user->roles,
		'can_manage' => current_user_can( 'manage_options' ),
	);
	return chilly_order_booking_apply( $request, $actor );
}

/**
 * Story 157 proof, once, test2 only, throwaway wallet 999010
 * and inventory product 999013. Stock, reserve, capture and
 * release cycle, duplicate and mismatch replay, oversell and
 * insufficient refusals, terminal transition refusals,
 * forbidden actors, float, string and bool amounts, bad
 * quantities, overflow, inventory row lock race, migration
 * repeat and downgrade shadow drop. Dry-run records only: no
 * payment, provisioning or supplier call exists.
 */
function chilly_order_booking_proof(): void {
	if ( get_option( 'chilly_order_booking_proof_v1' ) ) { return; }
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) { return; }
	require_once __DIR__ . '/src/OrderBooking.php';
	global $wpdb;
	list( $inventory, $bookings, $claims, $audit_table ) = chilly_order_booking_tables();
	unset( $claims );
	list( $journals, $legs_table ) = chilly_ledger_journal_tables();
	unset( $journals );
	list( $holds, $wallet_audit ) = chilly_wallet_service_tables();
	unset( $wallet_audit );
	$user    = 999010;
	$product = 999013;
	$admin   = array( 'id' => 999011, 'roles' => array( 'administrator' ), 'can_manage' => true );
	$owner   = array( 'id' => $user, 'roles' => array( 'chilly_reseller' ), 'can_manage' => false );
	$other   = array( 'id' => 999012, 'roles' => array( 'chilly_reseller' ), 'can_manage' => false );
	$anon    = array( 'id' => 0, 'roles' => array(), 'can_manage' => false );
	$make    = static function ( string $operation, mixed $quantity, mixed $amount_cents, string $key, int $booking_id = 0 ) use ( $user, $product ): array {
		return array(
			'operation'       => $operation,
			'wallet_user_id'  => 'stock' === $operation ? 0 : $user,
			'product_id'      => ( 'capture' === $operation || 'release' === $operation ) ? 0 : $product,
			'quantity'        => $quantity,
			'amount_cents'    => $amount_cents,
			'currency'        => 'USD',
			'idempotency_key' => $key,
			'booking_id'      => $booking_id,
		);
	};
	$credit = chilly_wallet_service_apply(
		array(
			'operation'            => 'credit',
			'wallet_user_id'       => $user,
			'amount_cents'         => 10000,
			'currency'             => 'USD',
			'idempotency_key'      => 'story157-proof-credit',
			'hold_id'              => 0,
			'reference_journal_id' => 0,
		),
		$admin
	);
	$applied_states = array( 'applied', 'duplicate' );
	$stock   = chilly_order_booking_apply( $make( 'stock', 3, 0, 'story157-proof-stock' ), $admin );
	$reserve = chilly_order_booking_apply( $make( 'reserve', 2, 3000, 'story157-proof-reserve' ), $owner );
	$booking_id = $reserve['booking_id'];
	$oversell_result     = chilly_order_booking_apply( $make( 'reserve', 2, 100, 'story157-proof-oversell' ), $owner );
	$insufficient_result = chilly_order_booking_apply( $make( 'reserve', 1, 8000, 'story157-proof-insufficient' ), $owner );
	$capture = chilly_order_booking_apply( $make( 'capture', 0, 0, 'story157-proof-capture', $booking_id ), $owner );
	$reserve_two = chilly_order_booking_apply( $make( 'reserve', 1, 2000, 'story157-proof-reserve-two' ), $owner );
	$booking_two = $reserve_two['booking_id'];
	$release = chilly_order_booking_apply( $make( 'release', 0, 0, 'story157-proof-release', $booking_two ), $owner );
	$applied = 0;
	foreach ( array( $stock, $reserve, $capture, $reserve_two, $release ) as $result ) {
		if ( in_array( $result['state'], $applied_states, true ) ) {
			$applied++;
		}
	}
	$credit_ok    = in_array( $credit['state'], $applied_states, true ) ? 1 : 0;
	$oversell     = 'oversell' === $oversell_result['state'] ? 1 : 0;
	$insufficient = 'insufficient' === $insufficient_result['state'] ? 1 : 0;
	$duplicate    = 0;
	$duplicate_results = array(
		chilly_order_booking_apply( $make( 'stock', 3, 0, 'story157-proof-stock' ), $admin ),
		chilly_order_booking_apply( $make( 'reserve', 2, 3000, 'story157-proof-reserve' ), $owner ),
		chilly_order_booking_apply( $make( 'capture', 0, 0, 'story157-proof-capture', $booking_id ), $owner ),
		chilly_order_booking_apply( $make( 'release', 0, 0, 'story157-proof-release', $booking_two ), $owner ),
	);
	foreach ( $duplicate_results as $result ) {
		if ( 'duplicate' === $result['state'] ) {
			$duplicate++;
		}
	}
	$mismatch = 0;
	$mismatch_results = array(
		chilly_order_booking_apply( $make( 'stock', 4, 0, 'story157-proof-stock' ), $admin ),
		chilly_order_booking_apply( $make( 'reserve', 2, 3001, 'story157-proof-reserve' ), $owner ),
	);
	foreach ( $mismatch_results as $result ) {
		if ( 'mismatch' === $result['state'] ) {
			$mismatch++;
		}
	}
	$transitions = 0;
	$transition_results = array(
		chilly_order_booking_apply( $make( 'capture', 0, 0, 'story157-proof-capture-again', $booking_id ), $owner ),
		chilly_order_booking_apply( $make( 'release', 0, 0, 'story157-proof-release-captured', $booking_id ), $owner ),
		chilly_order_booking_apply( $make( 'release', 0, 0, 'story157-proof-release-again', $booking_two ), $owner ),
		chilly_order_booking_apply( $make( 'capture', 0, 0, 'story157-proof-capture-released', $booking_two ), $owner ),
	);
	foreach ( $transition_results as $result ) {
		if ( 'invalid' === $result['state'] ) {
			$transitions++;
		}
	}
	$forbidden = 0;
	$forbidden_results = array(
		chilly_order_booking_apply( $make( 'reserve', 1, 100, 'story157-proof-forbidden-other' ), $other ),
		chilly_order_booking_apply( $make( 'stock', 1, 0, 'story157-proof-forbidden-stock' ), $owner ),
		chilly_order_booking_apply( $make( 'capture', 0, 0, 'story157-proof-forbidden-anon', $booking_id ), $anon ),
	);
	foreach ( $forbidden_results as $result ) {
		if ( 'forbidden' === $result['state'] ) {
			$forbidden++;
		}
	}
	$invalid = 0;
	$invalid_results = array(
		chilly_order_booking_apply( $make( 'reserve', 1, 10.5, 'story157-proof-float' ), $owner ),
		chilly_order_booking_apply( $make( 'reserve', 1, '100', 'story157-proof-string' ), $owner ),
		chilly_order_booking_apply( $make( 'reserve', 1, true, 'story157-proof-bool' ), $owner ),
		chilly_order_booking_apply( $make( 'reserve', 1, 0, 'story157-proof-zero-amount' ), $owner ),
		chilly_order_booking_apply( $make( 'reserve', 0, 100, 'story157-proof-zero-quantity' ), $owner ),
		chilly_order_booking_apply( $make( 'reserve', -1, 100, 'story157-proof-negative-quantity' ), $owner ),
	);
	foreach ( $invalid_results as $result ) {
		if ( 'invalid' === $result['state'] ) {
			$invalid++;
		}
	}
	$overflow = 0;
	$overflow_results = array(
		chilly_order_booking_apply( $make( 'reserve', 1, \ChillyLean\OrderBooking::MAX_CENTS + 1, 'story157-proof-overflow-amount' ), $owner ),
		chilly_order_booking_apply( $make( 'reserve', \ChillyLean\OrderBooking::MAX_QUANTITY + 1, 100, 'story157-proof-overflow-quantity' ), $owner ),
	);
	foreach ( $overflow_results as $result ) {
		if ( 'overflow' === $result['state'] ) {
			$overflow++;
		}
	}
	// Race proof (story157-proof-race): one connection holds the
	// inventory row lock the service takes before reserving, a
	// second claiming the same row must wait and time out, then
	// succeed after commit. Racing reserves therefore serialise
	// on this row and cannot oversell.
	$race_ok = 0;
	try {
		$conn_a = new mysqli(
			defined( 'DB_HOST' ) ? (string) constant( 'DB_HOST' ) : 'localhost',
			defined( 'DB_USER' ) ? (string) constant( 'DB_USER' ) : '',
			defined( 'DB_PASSWORD' ) ? (string) constant( 'DB_PASSWORD' ) : '',
			defined( 'DB_NAME' ) ? (string) constant( 'DB_NAME' ) : ''
		);
		$conn_b = new mysqli(
			defined( 'DB_HOST' ) ? (string) constant( 'DB_HOST' ) : 'localhost',
			defined( 'DB_USER' ) ? (string) constant( 'DB_USER' ) : '',
			defined( 'DB_PASSWORD' ) ? (string) constant( 'DB_PASSWORD' ) : '',
			defined( 'DB_NAME' ) ? (string) constant( 'DB_NAME' ) : ''
		);
		if ( ! $conn_a->connect_errno && ! $conn_b->connect_errno ) {
			$claim = "SELECT available_quantity FROM $inventory WHERE product_id = $product FOR UPDATE";
			$conn_a->query( 'START TRANSACTION' );
			$conn_a->query( $claim );
			$conn_b->query( 'SET SESSION innodb_lock_wait_timeout = 2' );
			$conn_b->query( 'START TRANSACTION' );
			try {
				$blocked = false === $conn_b->query( $claim );
			} catch ( mysqli_sql_exception $blocked_error ) {
				$blocked = true;
			}
			$conn_b->query( 'ROLLBACK' );
			$conn_a->query( 'COMMIT' );
			$conn_b->query( 'START TRANSACTION' );
			$after   = $conn_b->query( $claim );
			$race_ok = $blocked && false !== $after ? 1 : 0;
			$conn_b->query( 'ROLLBACK' );
		}
		$conn_a->close();
		$conn_b->close();
	} catch ( mysqli_sql_exception $race_error ) {
		$race_ok = 0;
	}
	// Migration repeat changes nothing.
	$before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $audit_table" );
	chilly_order_booking_migrate();
	chilly_order_booking_migrate();
	$after        = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $audit_table" );
	$migration_ok = $before === $after
		&& \ChillyLean\OrderBooking::SCHEMA_VERSION === (int) get_option( 'chilly_booking_schema_version', 0 ) ? 1 : 0;
	// Downgrade proof on shadow tables from the same DDL.
	$shadow_inventory = $wpdb->prefix . 'chilly_booking_inventory_shadow157';
	$shadow_bookings  = $wpdb->prefix . 'chilly_booking_orders_shadow157';
	$shadow_claims    = $wpdb->prefix . 'chilly_booking_claims_shadow157';
	$shadow_audit     = $wpdb->prefix . 'chilly_booking_audit_shadow157';
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	foreach ( \ChillyLean\OrderBooking::dropSql( $shadow_inventory, $shadow_bookings, $shadow_claims, $shadow_audit ) as $statement ) {
		$wpdb->query( $statement );
	}
	foreach ( \ChillyLean\OrderBooking::createSql( $shadow_inventory, $shadow_bookings, $shadow_claims, $shadow_audit, $wpdb->get_charset_collate() ) as $statement ) {
		dbDelta( $statement );
	}
	foreach ( \ChillyLean\OrderBooking::dropSql( $shadow_inventory, $shadow_bookings, $shadow_claims, $shadow_audit ) as $statement ) {
		$wpdb->query( $statement );
	}
	$shadow_gone  = null === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $shadow_bookings ) ) );
	$downgrade_ok = $shadow_gone ? 1 : 0;
	$balance      = (int) $wpdb->get_var( $wpdb->prepare( "SELECT balance_cents FROM {$wpdb->prefix}chilly_wallets WHERE user_id = %d", $user ) );
	$held         = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(amount_cents),0) FROM $holds WHERE wallet_user_id = %d AND state IN ('held', 'booked')", $user ) );
	$old_sum      = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(cents),0) FROM {$wpdb->prefix}chilly_ledger WHERE user_id = %d", $user ) );
	$journal_sum  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(cents),0) FROM $legs_table WHERE account = %s AND user_id = %d", 'wallet:user', $user ) );
	$stock_final  = $wpdb->get_row( $wpdb->prepare( "SELECT available_quantity, reserved_quantity, sold_quantity FROM $inventory WHERE product_id = %d", $product ) );
	$available    = null === $stock_final ? -1 : (int) $stock_final->available_quantity;
	$reserved_qty = null === $stock_final ? -1 : (int) $stock_final->reserved_quantity;
	$sold_qty     = null === $stock_final ? -1 : (int) $stock_final->sold_quantity;
	$booking_rows = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $bookings WHERE wallet_user_id = %d", $user ) );
	$audit_applied = (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(*) FROM $audit_table WHERE state = 'applied' AND idempotency_key IN (%s, %s, %s, %s, %s)",
			'story157-proof-stock',
			'story157-proof-reserve',
			'story157-proof-capture',
			'story157-proof-reserve-two',
			'story157-proof-release'
		)
	);
	if ( 1 !== $credit_ok || 5 !== $applied || 4 !== $duplicate || 2 !== $mismatch
		|| 1 !== $oversell || 1 !== $insufficient || 4 !== $transitions
		|| 3 !== $forbidden || 6 !== $invalid || 2 !== $overflow || 1 !== $race_ok
		|| 1 !== $migration_ok || 1 !== $downgrade_ok || 7000 !== $balance || 0 !== $held
		|| 7000 !== $old_sum || 7000 !== $journal_sum || 1 !== $available
		|| 0 !== $reserved_qty || 2 !== $sold_qty || 2 !== $booking_rows
		|| 5 !== $audit_applied ) {
		return;
	}
	update_option(
		'chilly_order_booking_proof_v1',
		array(
			'applied'      => $applied,
			'duplicate'    => $duplicate,
			'mismatch'     => $mismatch,
			'oversell'     => $oversell,
			'insufficient' => $insufficient,
			'transitions'  => $transitions,
			'forbidden'    => $forbidden,
			'invalid'      => $invalid,
			'overflow'     => $overflow,
			'race'         => $race_ok,
			'audit'        => $audit_applied,
			'migration'    => $migration_ok,
			'downgrade'    => $downgrade_ok,
			'balance'      => $balance,
			'held'         => $held,
			'available'    => $available,
			'reserved'     => $reserved_qty,
			'sold'         => $sold_qty,
			'schema'       => (int) get_option( 'chilly_booking_schema_version', 0 ),
		)
	);
}
add_action( 'plugins_loaded', 'chilly_order_booking_proof', 27 );

/** Story 157 proof marker for smoke; unknown renders fail values. */
function chilly_order_booking_marker(): void {
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) { return; }
	$p = get_option( 'chilly_order_booking_proof_v1', array() );
	$g = static fn( string $k ): string => is_array( $p ) && isset( $p[ $k ] ) ? (string) (int) $p[ $k ] : 'unknown';
	echo '<p data-order-booking-proof="1" data-applied="' . esc_attr( $g( 'applied' ) )
		. '" data-duplicate="' . esc_attr( $g( 'duplicate' ) )
		. '" data-mismatch="' . esc_attr( $g( 'mismatch' ) )
		. '" data-oversell="' . esc_attr( $g( 'oversell' ) )
		. '" data-insufficient="' . esc_attr( $g( 'insufficient' ) )
		. '" data-transitions="' . esc_attr( $g( 'transitions' ) )
		. '" data-forbidden="' . esc_attr( $g( 'forbidden' ) )
		. '" data-invalid="' . esc_attr( $g( 'invalid' ) )
		. '" data-overflow="' . esc_attr( $g( 'overflow' ) )
		. '" data-race="' . esc_attr( $g( 'race' ) )
		. '" data-audit="' . esc_attr( $g( 'audit' ) )
		. '" data-migration="' . esc_attr( $g( 'migration' ) )
		. '" data-downgrade="' . esc_attr( $g( 'downgrade' ) )
		. '" data-balance="' . esc_attr( $g( 'balance' ) )
		. '" data-held="' . esc_attr( $g( 'held' ) )
		. '" data-available="' . esc_attr( $g( 'available' ) )
		. '" data-reserved="' . esc_attr( $g( 'reserved' ) )
		. '" data-sold="' . esc_attr( $g( 'sold' ) )
		. '" data-schema="' . esc_attr( $g( 'schema' ) )
		. '" data-dry-run="1" hidden>order booking proof</p>';
}
add_action( 'wp_footer', 'chilly_order_booking_marker', 34 );

/**
 * Story 164: dry-run provisioning worker on the Story 157
 * booking. It claims a captured or reserved booking exactly
 * once, calls the fixture supplier adapter only, and records
 * one attempt per booking: pending, claimed, succeeded,
 * failed, retryable, dead-letter. The claim commits before
 * the fixture call, so a crash leaves a recoverable claimed
 * attempt; the attempt count fences completion, so a stale
 * worker can never overwrite a recovery. No wallet, journal
 * or ledger write exists here, so provisioning never debits
 * and a timeout or malformed fixture never debits again.
 * Test2 host only, dry-run ON, no public trigger, no live
 * supplier call, key, order, QR or email.
 *
 * @return array{0:string,1:string} Attempts and audit table names.
 */
function chilly_provisioning_worker_tables(): array {
	global $wpdb;
	return array(
		$wpdb->prefix . 'chilly_provisioning_attempts',
		$wpdb->prefix . 'chilly_provisioning_audit',
	);
}

/** Versioned, idempotent migration; repeat loads change nothing. */
function chilly_provisioning_worker_migrate(): void {
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) { return; }
	require_once __DIR__ . '/src/ProvisioningWorker.php';
	global $wpdb;
	list( $attempts, $audit_table ) = chilly_provisioning_worker_tables();
	$exists = array();
	foreach ( array( $attempts, $audit_table ) as $table ) {
		$exists[] = $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}
	if ( ! in_array( false, $exists, true )
		&& \ChillyLean\ProvisioningWorker::SCHEMA_VERSION === (int) get_option( 'chilly_provisioning_schema_version', 0 ) ) {
		return;
	}
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$sql = \ChillyLean\ProvisioningWorker::createSql( $attempts, $audit_table, $wpdb->get_charset_collate() );
	if ( 2 !== count( $sql ) ) { return; }
	foreach ( $sql as $statement ) {
		dbDelta( $statement );
	}
	$ok = true;
	foreach ( array( $attempts, $audit_table ) as $table ) {
		$ok = $ok && $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}
	if ( $ok ) {
		update_option( 'chilly_provisioning_schema_version', \ChillyLean\ProvisioningWorker::SCHEMA_VERSION );
	}
}
add_action( 'plugins_loaded', 'chilly_provisioning_worker_migrate', 9 );

/**
 * Append one audit row. Audit is insert-only: no update or
 * delete path exists, and only allowlisted fields are
 * stored, never a fixture payload. Returns false when the
 * row did not land, so callers fail closed.
 *
 * @param array{attempt_id:int,booking_id:int,wallet_user_id:int,actor_user_id:int,event:string,state:string,attempt_count:int,reason:string,idempotency_key:string} $row Audit fields.
 */
function chilly_provisioning_worker_audit( array $row ): bool {
	global $wpdb;
	list( $attempts, $audit_table ) = chilly_provisioning_worker_tables();
	unset( $attempts );
	$inserted = $wpdb->query(
		$wpdb->prepare(
			"INSERT INTO $audit_table (attempt_id, booking_id, wallet_user_id, actor_user_id, event, state, attempt_count, reason, idempotency_key) VALUES (%d, %d, %d, %d, %s, %s, %d, %s, %s)",
			$row['attempt_id'],
			$row['booking_id'],
			$row['wallet_user_id'],
			$row['actor_user_id'],
			$row['event'],
			$row['state'],
			$row['attempt_count'],
			$row['reason'],
			$row['idempotency_key']
		)
	);
	return 1 === (int) $inserted;
}

/**
 * Build one allowlisted worker result. Every return path
 * goes through the core public view, so secret, cost and
 * activation fields cannot reach any caller surface.
 *
 * @return array{state:string,attempt_state:string,booking_id:int,attempt_id:int,attempt_count:int,reference:string,reason:string}
 */
function chilly_provisioning_worker_result( string $state, string $attempt_state, int $booking_id, int $attempt_id, int $attempt_count, string $reference, string $reason ): array {
	require_once __DIR__ . '/src/ProvisioningWorker.php';
	return \ChillyLean\ProvisioningWorker::publicView(
		array(
			'state'         => $state,
			'attempt_state' => $attempt_state,
			'booking_id'    => $booking_id,
			'attempt_id'    => $attempt_id,
			'attempt_count' => $attempt_count,
			'reference'     => $reference,
			'reason'        => $reason,
		)
	);
}

/**
 * Audit one refused outcome and build its result. No
 * attempt is created or claimed by a refusal, and no
 * reference is disclosed on a refusal.
 *
 * @return array{state:string,attempt_state:string,booking_id:int,attempt_id:int,attempt_count:int,reference:string,reason:string}
 */
function chilly_provisioning_worker_reject( string $state, int $booking_id, int $wallet_user_id, int $actor_user_id, string $reason ): array {
	require_once __DIR__ . '/src/ProvisioningWorker.php';
	$key     = $booking_id > 0 ? \ChillyLean\ProvisioningWorker::idempotencyKey( $booking_id ) : '';
	$audited = chilly_provisioning_worker_audit(
		array(
			'attempt_id'      => 0,
			'booking_id'      => $booking_id,
			'wallet_user_id'  => $wallet_user_id,
			'actor_user_id'   => $actor_user_id,
			'event'           => $state,
			'state'           => '',
			'attempt_count'   => 0,
			'reason'          => $reason,
			'idempotency_key' => $key,
		)
	);
	return chilly_provisioning_worker_result( $audited ? $state : 'failed', '', $booking_id, 0, 0, '', $reason );
}

/**
 * Audit one duplicate run and return the first attempt
 * result unchanged. The fixture adapter is not called
 * again and nothing is provisioned twice.
 *
 * @return array{state:string,attempt_state:string,booking_id:int,attempt_id:int,attempt_count:int,reference:string,reason:string}
 */
function chilly_provisioning_worker_duplicate( int $booking_id, int $wallet_user_id, int $actor_user_id, int $attempt_id, string $attempt_state, int $attempt_count, string $reference, string $reason ): array {
	require_once __DIR__ . '/src/ProvisioningWorker.php';
	$audited = chilly_provisioning_worker_audit(
		array(
			'attempt_id'      => $attempt_id,
			'booking_id'      => $booking_id,
			'wallet_user_id'  => $wallet_user_id,
			'actor_user_id'   => $actor_user_id,
			'event'           => 'duplicate',
			'state'           => $attempt_state,
			'attempt_count'   => $attempt_count,
			'reason'          => $reason,
			'idempotency_key' => \ChillyLean\ProvisioningWorker::idempotencyKey( $booking_id ),
		)
	);
	return chilly_provisioning_worker_result(
		$audited ? 'duplicate' : 'failed',
		$attempt_state,
		$booking_id,
		$attempt_id,
		$attempt_count,
		'succeeded' === $attempt_state ? $reference : '',
		$reason
	);
}

/**
 * Run one transaction control statement. Zero affected
 * rows is success for START TRANSACTION and COMMIT, so
 * only an exact false from wpdb is failure.
 */
function chilly_provisioning_worker_tx( string $sql ): bool {
	global $wpdb;
	return false !== $wpdb->query( $sql );
}

/**
 * Run the dry-run provisioning worker once, internal code
 * only. Request keys: booking_id, wallet_user_id, scenario
 * (fixture allowlist). Actor keys: id, roles, can_manage.
 * Lock order is booking row, then attempt row, so duplicate
 * and concurrent runs serialise on the booking and the
 * unique booking and idempotency keys settle any race the
 * locks cannot see. The claim commits before the fixture
 * call; completion is fenced by the attempt count.
 *
 * @param array<string,mixed> $request Untrusted request, shape enforced here.
 * @param array<string,mixed> $actor Actor from the service boundary.
 * @return array{state:string,attempt_state:string,booking_id:int,attempt_id:int,attempt_count:int,reference:string,reason:string}
 */
function chilly_provisioning_worker_run( array $request, array $actor ): array {
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) {
		return chilly_provisioning_worker_result( 'failed', '', 0, 0, 0, '', 'host_not_allowed' );
	}
	require_once __DIR__ . '/src/ProvisioningWorker.php';
	$raw_booking  = $request['booking_id'] ?? null;
	$raw_wallet   = $request['wallet_user_id'] ?? null;
	$raw_scenario = $request['scenario'] ?? null;
	$actor_id     = isset( $actor['id'] ) && is_int( $actor['id'] ) ? $actor['id'] : 0;
	$audit_booking = is_int( $raw_booking ) && $raw_booking > 0 ? $raw_booking : 0;
	$audit_wallet  = is_int( $raw_wallet ) && $raw_wallet > 0 ? $raw_wallet : 0;
	$valid = \ChillyLean\ProvisioningWorker::validateRequest( $raw_booking, $raw_wallet, $raw_scenario );
	if ( ! $valid->isOk() ) {
		return chilly_provisioning_worker_reject( 'invalid', $audit_booking, $audit_wallet, $actor_id, 'invalid_request' );
	}
	$clean          = $valid->value();
	$booking_id     = (int) $clean['booking_id'];
	$wallet_user_id = (int) $clean['wallet_user_id'];
	$scenario       = (string) $clean['scenario'];
	if ( ! \ChillyLean\ProvisioningWorker::authorize( $actor['id'] ?? null, $actor['roles'] ?? null, $actor['can_manage'] ?? null, $wallet_user_id ) ) {
		return chilly_provisioning_worker_reject( 'forbidden', $booking_id, $wallet_user_id, $actor_id, 'wrong_owner' );
	}
	global $wpdb;
	list( $inventory, $bookings, $booking_claims, $booking_audit ) = chilly_order_booking_tables();
	unset( $inventory, $booking_claims, $booking_audit );
	list( $attempts, $audit_table ) = chilly_provisioning_worker_tables();
	unset( $audit_table );
	$key  = \ChillyLean\ProvisioningWorker::idempotencyKey( $booking_id );
	$hash = \ChillyLean\ProvisioningWorker::payloadHash( $booking_id, $wallet_user_id );
	if ( ! chilly_provisioning_worker_tx( 'START TRANSACTION' ) ) {
		return chilly_provisioning_worker_reject( 'failed', $booking_id, $wallet_user_id, $actor_id, 'claim_failed' );
	}
	$booking = $wpdb->get_row( $wpdb->prepare( "SELECT wallet_user_id, state FROM $bookings WHERE id = %d FOR UPDATE", $booking_id ) );
	if ( null === $booking ) {
		chilly_provisioning_worker_tx( 'ROLLBACK' );
		return chilly_provisioning_worker_reject( 'invalid', $booking_id, $wallet_user_id, $actor_id, 'booking_not_found' );
	}
	if ( $wallet_user_id !== (int) $booking->wallet_user_id ) {
		chilly_provisioning_worker_tx( 'ROLLBACK' );
		return chilly_provisioning_worker_reject( 'forbidden', $booking_id, $wallet_user_id, $actor_id, 'wrong_owner' );
	}
	$attempt = $wpdb->get_row(
		$wpdb->prepare(
			"SELECT id, wallet_user_id, idempotency_key, payload_hash, state, attempt_count, reference, reason, UNIX_TIMESTAMP(claimed_at) AS claimed_ts, UNIX_TIMESTAMP(NOW()) AS now_ts FROM $attempts WHERE booking_id = %d FOR UPDATE",
			$booking_id
		)
	);
	$attempt_id    = null === $attempt ? 0 : (int) $attempt->id;
	$attempt_state = null === $attempt ? 'pending' : (string) $attempt->state;
	$attempt_count = null === $attempt ? 0 : (int) $attempt->attempt_count;
	if ( null !== $attempt
		&& ( $wallet_user_id !== (int) $attempt->wallet_user_id
			|| $key !== (string) $attempt->idempotency_key
			|| ! hash_equals( (string) $attempt->payload_hash, $hash ) ) ) {
		chilly_provisioning_worker_tx( 'ROLLBACK' );
		return chilly_provisioning_worker_reject( 'mismatch', $booking_id, $wallet_user_id, $actor_id, 'attempt_mismatch' );
	}
	if ( null !== $attempt && \ChillyLean\ProvisioningWorker::isTerminal( $attempt_state ) ) {
		$reference = (string) $attempt->reference;
		$reason    = (string) $attempt->reason;
		chilly_provisioning_worker_tx( 'ROLLBACK' );
		return chilly_provisioning_worker_duplicate( $booking_id, $wallet_user_id, $actor_id, $attempt_id, $attempt_state, $attempt_count, $reference, $reason );
	}
	$recovered = false;
	if ( null !== $attempt && 'claimed' === $attempt_state ) {
		$claimed_ts = null === $attempt->claimed_ts ? 0 : (int) $attempt->claimed_ts;
		if ( ! \ChillyLean\ProvisioningWorker::leaseExpired( $claimed_ts, (int) $attempt->now_ts ) ) {
			chilly_provisioning_worker_tx( 'ROLLBACK' );
			return chilly_provisioning_worker_duplicate( $booking_id, $wallet_user_id, $actor_id, $attempt_id, 'claimed', $attempt_count, '', 'claim_in_progress' );
		}
		$recovered = true;
	}
	if ( ! \ChillyLean\ProvisioningWorker::bookingEligible( (string) $booking->state ) ) {
		$reason = \ChillyLean\ProvisioningWorker::bookingRefusalReason( (string) $booking->state );
		chilly_provisioning_worker_tx( 'ROLLBACK' );
		return chilly_provisioning_worker_reject( 'refused', $booking_id, $wallet_user_id, $actor_id, $reason );
	}
	if ( ! \ChillyLean\ProvisioningWorker::transitionAllowed( $attempt_state, 'claimed' ) ) {
		chilly_provisioning_worker_tx( 'ROLLBACK' );
		return chilly_provisioning_worker_reject( 'failed', $booking_id, $wallet_user_id, $actor_id, 'invalid_transition' );
	}
	if ( $attempt_count >= \ChillyLean\ProvisioningWorker::MAX_ATTEMPTS ) {
		// The bounded retry count is spent, for example a
		// crash on the final claim: dead-letter, no new call.
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE $attempts SET state = 'dead-letter', reason = 'retry_bound_exhausted', updated_at = NOW() WHERE id = %d AND state = %s AND attempt_count = %d", $attempt_id, $attempt_state, $attempt_count ) );
		$audited = 1 === (int) $updated && chilly_provisioning_worker_audit(
			array(
				'attempt_id'      => $attempt_id,
				'booking_id'      => $booking_id,
				'wallet_user_id'  => $wallet_user_id,
				'actor_user_id'   => $actor_id,
				'event'           => 'dead-letter',
				'state'           => 'dead-letter',
				'attempt_count'   => $attempt_count,
				'reason'          => 'retry_bound_exhausted',
				'idempotency_key' => $key,
			)
		);
		if ( ! $audited || ! chilly_provisioning_worker_tx( 'COMMIT' ) ) {
			chilly_provisioning_worker_tx( 'ROLLBACK' );
			return chilly_provisioning_worker_reject( 'failed', $booking_id, $wallet_user_id, $actor_id, 'claim_failed' );
		}
		return chilly_provisioning_worker_result( 'dead-letter', 'dead-letter', $booking_id, $attempt_id, $attempt_count, '', 'retry_bound_exhausted' );
	}
	if ( null === $attempt ) {
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO $attempts (booking_id, wallet_user_id, idempotency_key, payload_hash, state, attempt_count) VALUES (%d, %d, %s, %s, 'pending', 0)",
				$booking_id,
				$wallet_user_id,
				$key,
				$hash
			)
		);
		if ( 1 !== (int) $inserted ) {
			chilly_provisioning_worker_tx( 'ROLLBACK' );
			return chilly_provisioning_worker_reject( 'failed', $booking_id, $wallet_user_id, $actor_id, 'claim_failed' );
		}
		$attempt_id = (int) $wpdb->insert_id;
	}
	$generation = $attempt_count + 1;
	$claimed    = $wpdb->query(
		$wpdb->prepare(
			"UPDATE $attempts SET state = 'claimed', attempt_count = %d, fixture_scenario = %s, reference = '', reason = '', claimed_at = NOW(), updated_at = NOW() WHERE id = %d AND state = %s AND attempt_count = %d",
			$generation,
			$scenario,
			$attempt_id,
			$attempt_state,
			$attempt_count
		)
	);
	$audited = 1 === (int) $claimed && chilly_provisioning_worker_audit(
		array(
			'attempt_id'      => $attempt_id,
			'booking_id'      => $booking_id,
			'wallet_user_id'  => $wallet_user_id,
			'actor_user_id'   => $actor_id,
			'event'           => $recovered ? 'recovered' : 'claimed',
			'state'           => 'claimed',
			'attempt_count'   => $generation,
			'reason'          => '',
			'idempotency_key' => $key,
		)
	);
	if ( ! $audited || ! chilly_provisioning_worker_tx( 'COMMIT' ) ) {
		chilly_provisioning_worker_tx( 'ROLLBACK' );
		return chilly_provisioning_worker_reject( 'failed', $booking_id, $wallet_user_id, $actor_id, 'claim_failed' );
	}
	// Claim is durable before the fixture call. A crash here
	// leaves a claimed attempt that lease recovery reclaims;
	// the fixture adapter is the only supplier surface.
	$payload = \ChillyLean\ProvisioningWorker::fixtureProvision( $scenario, $booking_id );
	$outcome = \ChillyLean\ProvisioningWorker::interpretFixture( $payload );
	unset( $payload );
	$final_state = \ChillyLean\ProvisioningWorker::stateAfterOutcome( $outcome['outcome'], $generation );
	$reason      = \ChillyLean\ProvisioningWorker::reasonFor( $outcome['outcome'], $final_state );
	$reference   = 'succeeded' === $final_state ? $outcome['reference'] : '';
	if ( ! \ChillyLean\ProvisioningWorker::transitionAllowed( 'claimed', $final_state ) ) {
		return chilly_provisioning_worker_result( 'claimed', 'claimed', $booking_id, $attempt_id, $generation, '', 'invalid_transition' );
	}
	return chilly_provisioning_worker_complete( $booking_id, $wallet_user_id, $actor_id, $attempt_id, $generation, $final_state, $reason, $reference, $key );
}


/**
 * Complete one claimed attempt, fenced by the attempt
 * count. A stale worker whose lease was recovered returns
 * the recovery result as duplicate instead of overwriting
 * it. Failure leaves the attempt claimed for lease
 * recovery; nothing is provisioned twice.
 *
 * @return array{state:string,attempt_state:string,booking_id:int,attempt_id:int,attempt_count:int,reference:string,reason:string}
 */
function chilly_provisioning_worker_complete( int $booking_id, int $wallet_user_id, int $actor_id, int $attempt_id, int $generation, string $final_state, string $reason, string $reference, string $key ): array {
	global $wpdb;
	list( $attempts, $audit_table ) = chilly_provisioning_worker_tables();
	unset( $audit_table );
	if ( ! chilly_provisioning_worker_tx( 'START TRANSACTION' ) ) {
		// Attempt stays claimed; lease recovery resolves it.
		return chilly_provisioning_worker_result( 'claimed', 'claimed', $booking_id, $attempt_id, $generation, '', 'completion_failed' );
	}
	$current   = $wpdb->get_row( $wpdb->prepare( "SELECT state, attempt_count, reference, reason FROM $attempts WHERE id = %d FOR UPDATE", $attempt_id ) );
	$completed = null !== $current && 'claimed' === (string) $current->state && $generation === (int) $current->attempt_count
		? $wpdb->query(
			$wpdb->prepare(
				"UPDATE $attempts SET state = %s, reference = %s, reason = %s, updated_at = NOW() WHERE id = %d AND state = 'claimed' AND attempt_count = %d",
				$final_state,
				$reference,
				$reason,
				$attempt_id,
				$generation
			)
		)
		: 0;
	$audited = 1 === (int) $completed && chilly_provisioning_worker_audit(
		array(
			'attempt_id'      => $attempt_id,
			'booking_id'      => $booking_id,
			'wallet_user_id'  => $wallet_user_id,
			'actor_user_id'   => $actor_id,
			'event'           => $final_state,
			'state'           => $final_state,
			'attempt_count'   => $generation,
			'reason'          => $reason,
			'idempotency_key' => $key,
		)
	);
	if ( ! $audited ) {
		chilly_provisioning_worker_tx( 'ROLLBACK' );
		if ( null !== $current && ! ( 'claimed' === (string) $current->state && $generation === (int) $current->attempt_count ) ) {
			// A recovery already finished this booking; this
			// stale worker returns that first result instead.
			return chilly_provisioning_worker_duplicate( $booking_id, $wallet_user_id, $actor_id, $attempt_id, (string) $current->state, (int) $current->attempt_count, (string) $current->reference, (string) $current->reason );
		}
		return chilly_provisioning_worker_result( 'claimed', 'claimed', $booking_id, $attempt_id, $generation, '', 'completion_failed' );
	}
	if ( ! chilly_provisioning_worker_tx( 'COMMIT' ) ) {
		return chilly_provisioning_worker_result( 'claimed', 'claimed', $booking_id, $attempt_id, $generation, '', 'completion_failed' );
	}
	return chilly_provisioning_worker_result( $final_state, $final_state, $booking_id, $attempt_id, $generation, $reference, $reason );
}

/**
 * WordPress boundary: the actor comes from the current user
 * and capability, never from request data.
 *
 * @param array<string,mixed> $request Untrusted request, shape enforced by run.
 * @return array{state:string,attempt_state:string,booking_id:int,attempt_id:int,attempt_count:int,reference:string,reason:string}
 */
function chilly_provisioning_worker_run_current_user( array $request ): array {
	$user  = wp_get_current_user();
	$actor = array(
		'id'         => (int) $user->ID,
		'roles'      => $user->roles,
		'can_manage' => current_user_can( 'manage_options' ),
	);
	return chilly_provisioning_worker_run( $request, $actor );
}

/**
 * Story 164 proof, once, test2 only, throwaway wallet
 * 999020 and inventory product 999023. Success and replay,
 * timeout retries to dead-letter, malformed failure,
 * released and cancelled refusal, wrong-owner refusal,
 * claimed duplicate, crash-after-claim recovery, admin run,
 * booking row lock race, secret, cost and activation
 * redaction, no wallet debit, migration repeat and
 * downgrade shadow drop. Fixture proof only: no live
 * supplier call, order, QR or email exists.
 */
function chilly_provisioning_worker_proof(): void {
	if ( get_option( 'chilly_provisioning_worker_proof_v1' ) ) { return; }
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) { return; }
	require_once __DIR__ . '/src/ProvisioningWorker.php';
	global $wpdb;
	list( $inventory, $bookings, $booking_claims, $booking_audit ) = chilly_order_booking_tables();
	unset( $inventory, $booking_claims, $booking_audit );
	list( $attempts, $audit_table ) = chilly_provisioning_worker_tables();
	list( $journals, $legs_table ) = chilly_ledger_journal_tables();
	unset( $journals );
	$user    = 999020;
	$product = 999023;
	$admin   = array( 'id' => 999021, 'roles' => array( 'administrator' ), 'can_manage' => true );
	$owner   = array( 'id' => $user, 'roles' => array( 'chilly_reseller' ), 'can_manage' => false );
	$other   = array( 'id' => 999022, 'roles' => array( 'chilly_reseller' ), 'can_manage' => false );
	$book    = static function ( string $operation, int $quantity, int $amount_cents, string $key, int $booking_id = 0 ) use ( $user, $product ): array {
		return array(
			'operation'       => $operation,
			'wallet_user_id'  => 'stock' === $operation ? 0 : $user,
			'product_id'      => ( 'capture' === $operation || 'release' === $operation ) ? 0 : $product,
			'quantity'        => $quantity,
			'amount_cents'    => $amount_cents,
			'currency'        => 'USD',
			'idempotency_key' => $key,
			'booking_id'      => $booking_id,
		);
	};
	$run = static function ( int $booking_id, string $scenario, array $actor ) use ( $user ): array {
		return chilly_provisioning_worker_run(
			array(
				'booking_id'     => $booking_id,
				'wallet_user_id' => $user,
				'scenario'       => $scenario,
			),
			$actor
		);
	};
	chilly_wallet_service_apply(
		array(
			'operation'            => 'credit',
			'wallet_user_id'       => $user,
			'amount_cents'         => 100000,
			'currency'             => 'USD',
			'idempotency_key'      => 'story164-proof-credit',
			'hold_id'              => 0,
			'reference_journal_id' => 0,
		),
		$admin
	);
	chilly_order_booking_apply( $book( 'stock', 10, 0, 'story164-proof-stock' ), $admin );
	$reserve_one   = chilly_order_booking_apply( $book( 'reserve', 1, 1000, 'story164-proof-reserve-one' ), $owner );
	$booking_one   = $reserve_one['booking_id'];
	chilly_order_booking_apply( $book( 'capture', 0, 0, 'story164-proof-capture-one', $booking_one ), $owner );
	$reserve_two   = chilly_order_booking_apply( $book( 'reserve', 1, 1000, 'story164-proof-reserve-two' ), $owner );
	$booking_two   = $reserve_two['booking_id'];
	$reserve_three = chilly_order_booking_apply( $book( 'reserve', 1, 1000, 'story164-proof-reserve-three' ), $owner );
	$booking_three = $reserve_three['booking_id'];
	$reserve_four  = chilly_order_booking_apply( $book( 'reserve', 1, 1000, 'story164-proof-reserve-four' ), $owner );
	$booking_four  = $reserve_four['booking_id'];
	chilly_order_booking_apply( $book( 'release', 0, 0, 'story164-proof-release-four', $booking_four ), $owner );
	$reserve_five  = chilly_order_booking_apply( $book( 'reserve', 1, 1000, 'story164-proof-reserve-five' ), $owner );
	$booking_five  = $reserve_five['booking_id'];
	$reserve_six   = chilly_order_booking_apply( $book( 'reserve', 1, 1000, 'story164-proof-reserve-six' ), $owner );
	$booking_six   = $reserve_six['booking_id'];
	$reserve_seven = chilly_order_booking_apply( $book( 'reserve', 1, 1000, 'story164-proof-reserve-seven' ), $owner );
	$booking_seven = $reserve_seven['booking_id'];
	// No cancelled booking state exists yet; simulate one on
	// the throwaway booking so refusal is proved, not assumed.
	$wpdb->query( $wpdb->prepare( "UPDATE $bookings SET state = 'cancelled' WHERE id = %d", $booking_seven ) );
	if ( min( $booking_one, $booking_two, $booking_three, $booking_four, $booking_five, $booking_six, $booking_seven ) <= 0 ) {
		return;
	}
	$balance_before = (int) $wpdb->get_var( $wpdb->prepare( "SELECT balance_cents FROM {$wpdb->prefix}chilly_wallets WHERE user_id = %d", $user ) );
	$journal_before = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $legs_table WHERE user_id = %d", $user ) );
	$success        = $run( $booking_one, 'success', $owner );
	$replay         = $run( $booking_one, 'success', $owner );
	$wrong_owner    = $run( $booking_one, 'success', $other );
	$timeout_one    = $run( $booking_two, 'timeout', $owner );
	$timeout_two    = $run( $booking_two, 'timeout', $owner );
	$timeout_three  = $run( $booking_two, 'timeout', $owner );
	$dead_replay    = $run( $booking_two, 'success', $owner );
	$malformed      = $run( $booking_three, 'malformed', $owner );
	$failed_replay  = $run( $booking_three, 'success', $owner );
	$released       = $run( $booking_four, 'success', $owner );
	$cancelled      = $run( $booking_seven, 'success', $owner );
	$crash_timeout  = $run( $booking_five, 'timeout', $owner );
	// Simulate a worker that claimed then crashed: claimed
	// state, one more attempt, lease still running, then a
	// duplicate run, then the lease expires and recovery runs.
	$wpdb->query( $wpdb->prepare( "UPDATE $attempts SET state = 'claimed', attempt_count = 2, claimed_at = NOW() WHERE booking_id = %d", $booking_five ) );
	$claimed_duplicate = $run( $booking_five, 'success', $owner );
	$wpdb->query( $wpdb->prepare( "UPDATE $attempts SET claimed_at = DATE_SUB(NOW(), INTERVAL 1 DAY) WHERE booking_id = %d", $booking_five ) );
	$recovered_run     = $run( $booking_five, 'success', $owner );
	$admin_run         = $run( $booking_six, 'success', $admin );
	$balance_after     = (int) $wpdb->get_var( $wpdb->prepare( "SELECT balance_cents FROM {$wpdb->prefix}chilly_wallets WHERE user_id = %d", $user ) );
	$journal_after     = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $legs_table WHERE user_id = %d", $user ) );
	// Race proof (story164-proof-race): one connection holds
	// the booking row lock the worker takes before claiming,
	// a second claiming the same row must wait and time out,
	// then succeed after commit. Duplicate worker runs
	// therefore serialise and cannot double-provision.
	$race_ok = 0;
	try {
		$conn_a = new mysqli(
			defined( 'DB_HOST' ) ? (string) constant( 'DB_HOST' ) : 'localhost',
			defined( 'DB_USER' ) ? (string) constant( 'DB_USER' ) : '',
			defined( 'DB_PASSWORD' ) ? (string) constant( 'DB_PASSWORD' ) : '',
			defined( 'DB_NAME' ) ? (string) constant( 'DB_NAME' ) : ''
		);
		$conn_b = new mysqli(
			defined( 'DB_HOST' ) ? (string) constant( 'DB_HOST' ) : 'localhost',
			defined( 'DB_USER' ) ? (string) constant( 'DB_USER' ) : '',
			defined( 'DB_PASSWORD' ) ? (string) constant( 'DB_PASSWORD' ) : '',
			defined( 'DB_NAME' ) ? (string) constant( 'DB_NAME' ) : ''
		);
		if ( ! $conn_a->connect_errno && ! $conn_b->connect_errno ) {
			$claim = "SELECT state FROM $bookings WHERE id = $booking_one FOR UPDATE";
			$conn_a->query( 'START TRANSACTION' );
			$conn_a->query( $claim );
			$conn_b->query( 'SET SESSION innodb_lock_wait_timeout = 2' );
			$conn_b->query( 'START TRANSACTION' );
			try {
				$blocked = false === $conn_b->query( $claim );
			} catch ( mysqli_sql_exception $blocked_error ) {
				$blocked = true;
			}
			$conn_b->query( 'ROLLBACK' );
			$conn_a->query( 'COMMIT' );
			$conn_b->query( 'START TRANSACTION' );
			$after   = $conn_b->query( $claim );
			$race_ok = $blocked && false !== $after ? 1 : 0;
			$conn_b->query( 'ROLLBACK' );
		}
		$conn_a->close();
		$conn_b->close();
	} catch ( mysqli_sql_exception $race_error ) {
		$race_ok = 0;
	}
	// Redaction proof: marker values and field names from the
	// success fixture are absent from the stored attempt, the
	// audit trail and every returned result.
	$stored_attempt = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $attempts WHERE booking_id = %d", $booking_one ), ARRAY_A );
	$stored_audit   = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $audit_table WHERE booking_id = %d", $booking_one ), ARRAY_A );
	$surfaces       = (string) wp_json_encode( array( $stored_attempt, $stored_audit, $success, $replay ) );
	$redacted       = 1;
	foreach ( array( 'syn-p1', 'syn-p2', 'syn-p3', 'syn-p4', 'secretKey', 'wholesaleCost', 'activationCode', 'activation_secret' ) as $needle ) {
		if ( false !== strpos( $surfaces, $needle ) ) {
			$redacted = 0;
		}
	}
	// Migration repeat changes nothing.
	$before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $audit_table" );
	chilly_provisioning_worker_migrate();
	chilly_provisioning_worker_migrate();
	$after        = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $audit_table" );
	$migration_ok = $before === $after
		&& \ChillyLean\ProvisioningWorker::SCHEMA_VERSION === (int) get_option( 'chilly_provisioning_schema_version', 0 ) ? 1 : 0;
	// Downgrade proof on shadow tables from the same DDL.
	$shadow_attempts = $wpdb->prefix . 'chilly_provisioning_attempts_shadow164';
	$shadow_audit    = $wpdb->prefix . 'chilly_provisioning_audit_shadow164';
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	foreach ( \ChillyLean\ProvisioningWorker::dropSql( $shadow_attempts, $shadow_audit ) as $statement ) {
		$wpdb->query( $statement );
	}
	foreach ( \ChillyLean\ProvisioningWorker::createSql( $shadow_attempts, $shadow_audit, $wpdb->get_charset_collate() ) as $statement ) {
		dbDelta( $statement );
	}
	foreach ( \ChillyLean\ProvisioningWorker::dropSql( $shadow_attempts, $shadow_audit ) as $statement ) {
		$wpdb->query( $statement );
	}
	$shadow_gone  = null === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $shadow_attempts ) ) );
	$downgrade_ok = $shadow_gone ? 1 : 0;
	$attempt_rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT booking_id, state, attempt_count, reference FROM $attempts WHERE booking_id IN (%d, %d, %d, %d, %d, %d, %d)",
			$booking_one,
			$booking_two,
			$booking_three,
			$booking_four,
			$booking_five,
			$booking_six,
			$booking_seven
		)
	);
	$by_booking   = array();
	foreach ( $attempt_rows as $row ) {
		$by_booking[ (int) $row->booking_id ] = $row;
	}
	$admin_audit = (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(*) FROM $audit_table WHERE booking_id = %d AND actor_user_id = %d AND event = 'succeeded'",
			$booking_six,
			999021
		)
	);
	$succeeded  = ( 'succeeded' === $success['state'] && 'succeeded' === $recovered_run['state'] && 'succeeded' === $admin_run['state'] ) ? 3 : 0;
	$duplicate  = 0;
	foreach ( array( $replay, $dead_replay, $failed_replay, $claimed_duplicate ) as $result ) {
		if ( 'duplicate' === $result['state'] ) {
			$duplicate++;
		}
	}
	$retryable  = ( 'retryable' === $timeout_one['state'] && 'retryable' === $timeout_two['state'] && 'retryable' === $crash_timeout['state'] ) ? 3 : 0;
	$deadletter = 'dead-letter' === $timeout_three['state'] ? 1 : 0;
	$failed     = 'failed' === $malformed['state'] ? 1 : 0;
	$refused    = ( 'refused' === $released['state'] && 'refused' === $cancelled['state'] ) ? 2 : 0;
	$forbidden  = 'forbidden' === $wrong_owner['state'] ? 1 : 0;
	$recovered  = 'succeeded' === $recovered_run['state'] && 3 === $recovered_run['attempt_count'] ? 1 : 0;
	$nodebit    = $balance_before === $balance_after && $journal_before === $journal_after ? 1 : 0;
	$audit_ok   = 1 === $admin_audit ? 1 : 0;
	$rows_ok    = isset( $by_booking[ $booking_one ], $by_booking[ $booking_two ], $by_booking[ $booking_three ], $by_booking[ $booking_five ], $by_booking[ $booking_six ] )
		&& ! isset( $by_booking[ $booking_four ] ) && ! isset( $by_booking[ $booking_seven ] )
		&& 'succeeded' === (string) $by_booking[ $booking_one ]->state && 1 === (int) $by_booking[ $booking_one ]->attempt_count
		&& 'fixture-ref-' . $booking_one === (string) $by_booking[ $booking_one ]->reference
		&& $success['reference'] === $replay['reference']
		&& 'dead-letter' === (string) $by_booking[ $booking_two ]->state && 3 === (int) $by_booking[ $booking_two ]->attempt_count
		&& 'failed' === (string) $by_booking[ $booking_three ]->state && 1 === (int) $by_booking[ $booking_three ]->attempt_count
		&& 'succeeded' === (string) $by_booking[ $booking_five ]->state && 3 === (int) $by_booking[ $booking_five ]->attempt_count
		? 1 : 0;
	if ( 3 !== $succeeded || 4 !== $duplicate || 3 !== $retryable || 1 !== $deadletter
		|| 1 !== $failed || 2 !== $refused || 1 !== $forbidden || 1 !== $recovered
		|| 1 !== $race_ok || 1 !== $redacted || 1 !== $nodebit || 1 !== $audit_ok
		|| 1 !== $rows_ok || 1 !== $migration_ok || 1 !== $downgrade_ok ) {
		return;
	}
	update_option(
		'chilly_provisioning_worker_proof_v1',
		array(
			'succeeded'  => $succeeded,
			'duplicate'  => $duplicate,
			'retryable'  => $retryable,
			'deadletter' => $deadletter,
			'failed'     => $failed,
			'refused'    => $refused,
			'forbidden'  => $forbidden,
			'recovered'  => $recovered,
			'race'       => $race_ok,
			'redacted'   => $redacted,
			'nodebit'    => $nodebit,
			'audit'      => $audit_ok,
			'migration'  => $migration_ok,
			'downgrade'  => $downgrade_ok,
			'schema'     => (int) get_option( 'chilly_provisioning_schema_version', 0 ),
		)
	);
}
add_action( 'plugins_loaded', 'chilly_provisioning_worker_proof', 28 );

/** Story 164 proof marker for smoke; unknown renders fail values. */
function chilly_provisioning_worker_marker(): void {
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) { return; }
	$p = get_option( 'chilly_provisioning_worker_proof_v1', array() );
	$g = static fn( string $k ): string => is_array( $p ) && isset( $p[ $k ] ) ? (string) (int) $p[ $k ] : 'unknown';
	echo '<p data-provisioning-worker-proof="1" data-succeeded="' . esc_attr( $g( 'succeeded' ) )
		. '" data-duplicate="' . esc_attr( $g( 'duplicate' ) )
		. '" data-retryable="' . esc_attr( $g( 'retryable' ) )
		. '" data-deadletter="' . esc_attr( $g( 'deadletter' ) )
		. '" data-failed="' . esc_attr( $g( 'failed' ) )
		. '" data-refused="' . esc_attr( $g( 'refused' ) )
		. '" data-forbidden="' . esc_attr( $g( 'forbidden' ) )
		. '" data-recovered="' . esc_attr( $g( 'recovered' ) )
		. '" data-race="' . esc_attr( $g( 'race' ) )
		. '" data-redacted="' . esc_attr( $g( 'redacted' ) )
		. '" data-nodebit="' . esc_attr( $g( 'nodebit' ) )
		. '" data-audit="' . esc_attr( $g( 'audit' ) )
		. '" data-migration="' . esc_attr( $g( 'migration' ) )
		. '" data-downgrade="' . esc_attr( $g( 'downgrade' ) )
		. '" data-schema="' . esc_attr( $g( 'schema' ) )
		. '" data-dry-run="1" hidden>provisioning worker proof</p>';
}
add_action( 'wp_footer', 'chilly_provisioning_worker_marker', 35 );

/**
 * Story 165: dry-run refund, cancel and revoke on the Story
 * 157 booking, Story 156 wallet, Story 155 journal and
 * Story 164 provisioning attempt. Cancel delegates the hold
 * and inventory release to the Story 157 booking service
 * under a deterministic key, so its money logic is never
 * duplicated; refund posts one balanced reversal journal
 * and credits the owner wallet in one transaction; revoke
 * records state only for a fixture-provisioned reference
 * and calls no supplier. Test2 host only, dry-run ON, no
 * public trigger, no external payment rail, payout or real
 * refund.
 *
 * @return array{0:string,1:string} Actions and audit table names.
 */
function chilly_refund_cancel_tables(): array {
	global $wpdb;
	return array(
		$wpdb->prefix . 'chilly_refund_actions',
		$wpdb->prefix . 'chilly_refund_audit',
	);
}

/** Versioned, idempotent migration; repeat loads change nothing. */
function chilly_refund_cancel_migrate(): void {
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) { return; }
	require_once __DIR__ . '/src/RefundCancelRevoke.php';
	global $wpdb;
	list( $actions, $audit_table ) = chilly_refund_cancel_tables();
	$exists = array();
	foreach ( array( $actions, $audit_table ) as $table ) {
		$exists[] = $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}
	if ( ! in_array( false, $exists, true )
		&& \ChillyLean\RefundCancelRevoke::SCHEMA_VERSION === (int) get_option( 'chilly_refund_schema_version', 0 ) ) {
		return;
	}
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$sql = \ChillyLean\RefundCancelRevoke::createSql( $actions, $audit_table, $wpdb->get_charset_collate() );
	if ( 2 !== count( $sql ) ) { return; }
	foreach ( $sql as $statement ) {
		dbDelta( $statement );
	}
	$ok = true;
	foreach ( array( $actions, $audit_table ) as $table ) {
		$ok = $ok && $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}
	if ( $ok ) {
		update_option( 'chilly_refund_schema_version', \ChillyLean\RefundCancelRevoke::SCHEMA_VERSION );
	}
}
add_action( 'plugins_loaded', 'chilly_refund_cancel_migrate', 10 );

/**
 * Append one audit row. Audit is insert-only: no update or
 * delete path exists, and only allowlisted fields are
 * stored. Returns false when the row did not land, so
 * callers fail closed instead of acting unaudited.
 *
 * @param array{action_id:int,booking_id:int,wallet_user_id:int,actor_user_id:int,operation:string,event:string,amount_cents:int,journal_id:int,reason:string,idempotency_key:string} $row Audit fields.
 */
function chilly_refund_cancel_audit( array $row ): bool {
	global $wpdb;
	list( $actions, $audit_table ) = chilly_refund_cancel_tables();
	unset( $actions );
	$inserted = $wpdb->query(
		$wpdb->prepare(
			"INSERT INTO $audit_table (action_id, booking_id, wallet_user_id, actor_user_id, operation, event, amount_cents, journal_id, reason, idempotency_key) VALUES (%d, %d, %d, %d, %s, %s, %d, %d, %s, %s)",
			$row['action_id'],
			$row['booking_id'],
			$row['wallet_user_id'],
			$row['actor_user_id'],
			$row['operation'],
			$row['event'],
			$row['amount_cents'],
			$row['journal_id'],
			$row['reason'],
			$row['idempotency_key']
		)
	);
	return 1 === (int) $inserted;
}

/**
 * Build one allowlisted action result. Every return path
 * goes through the core public view, so secret, cost and
 * activation fields cannot reach any caller surface.
 *
 * @return array{state:string,operation:string,booking_id:int,action_id:int,journal_id:int,amount_cents:int,booking_state:string,reference:string,reason:string}
 */
function chilly_refund_cancel_result( string $state, string $operation, int $booking_id, int $action_id, int $journal_id, int $amount_cents, string $booking_state, string $reference, string $reason ): array {
	require_once __DIR__ . '/src/RefundCancelRevoke.php';
	return \ChillyLean\RefundCancelRevoke::publicView(
		array(
			'state'         => $state,
			'operation'     => $operation,
			'booking_id'    => $booking_id,
			'action_id'     => $action_id,
			'journal_id'    => $journal_id,
			'amount_cents'  => $amount_cents,
			'booking_state' => $booking_state,
			'reference'     => $reference,
			'reason'        => $reason,
		)
	);
}

/**
 * Audit one refused outcome and build its result. A
 * refusal creates no action row and moves no money.
 *
 * @return array{state:string,operation:string,booking_id:int,action_id:int,journal_id:int,amount_cents:int,booking_state:string,reference:string,reason:string}
 */
function chilly_refund_cancel_reject( string $state, string $operation, int $booking_id, int $wallet_user_id, int $actor_user_id, int $amount_cents, string $idempotency_key, string $reason ): array {
	$audited = chilly_refund_cancel_audit(
		array(
			'action_id'       => 0,
			'booking_id'      => $booking_id,
			'wallet_user_id'  => $wallet_user_id,
			'actor_user_id'   => $actor_user_id,
			'operation'       => $operation,
			'event'           => $state,
			'amount_cents'    => $amount_cents,
			'journal_id'       => 0,
			'reason'          => $reason,
			'idempotency_key' => $idempotency_key,
		)
	);
	return chilly_refund_cancel_result( $audited ? $state : 'failed', $operation, $booking_id, 0, 0, $amount_cents, '', '', $reason );
}

/**
 * Audit one duplicate replay and return the first action
 * result unchanged. No money moves and no state changes
 * on a replay; a duplicate revoke is safe by contract.
 *
 * @param object $row First action row for the booking and operation.
 * @return array{state:string,operation:string,booking_id:int,action_id:int,journal_id:int,amount_cents:int,booking_state:string,reference:string,reason:string}
 */
function chilly_refund_cancel_duplicate( object $row, int $wallet_user_id, int $actor_user_id ): array {
	require_once __DIR__ . '/src/RefundCancelRevoke.php';
	$operation = (string) $row->operation;
	if ( 'applied' !== (string) $row->state ) {
		// Only an applied first action can be replayed; a
		// claimed or refused row is never dressed as a result.
		return chilly_refund_cancel_reject( 'failed', $operation, (int) $row->booking_id, $wallet_user_id, $actor_user_id, (int) $row->amount_cents, (string) $row->idempotency_key, 'claim_not_applied' );
	}
	$audited   = chilly_refund_cancel_audit(
		array(
			'action_id'       => (int) $row->id,
			'booking_id'      => (int) $row->booking_id,
			'wallet_user_id'  => $wallet_user_id,
			'actor_user_id'   => $actor_user_id,
			'operation'       => $operation,
			'event'           => 'duplicate',
			'amount_cents'    => (int) $row->amount_cents,
			'journal_id'       => (int) $row->journal_id,
			'reason'          => '',
			'idempotency_key' => (string) $row->idempotency_key,
		)
	);
	return chilly_refund_cancel_result(
		$audited ? 'duplicate' : 'failed',
		$operation,
		(int) $row->booking_id,
		(int) $row->id,
		(int) $row->journal_id,
		(int) $row->amount_cents,
		\ChillyLean\RefundCancelRevoke::stateAfter( $operation ),
		'revoke' === $operation ? (string) $row->reference : '',
		''
	);
}

/**
 * Read the booking, its provisioning attempt and its
 * applied Story 165 actions without locking. Callers that
 * move money re-read what they need under row locks.
 *
 * @return array{booking:?object,provisioning_state:string,provisioning_reference:string,applied:array<int,string>,actions:array<string,object>}
 */
function chilly_refund_cancel_context( int $booking_id ): array {
	global $wpdb;
	list( $inventory, $bookings, $booking_claims, $booking_audit ) = chilly_order_booking_tables();
	unset( $inventory, $booking_claims, $booking_audit );
	list( $attempts, $provisioning_audit ) = chilly_provisioning_worker_tables();
	unset( $provisioning_audit );
	list( $actions, $audit_table ) = chilly_refund_cancel_tables();
	unset( $audit_table );
	$booking = $wpdb->get_row( $wpdb->prepare( "SELECT wallet_user_id, product_id, quantity, amount_cents, currency, state, hold_id, capture_journal_id, release_journal_id FROM $bookings WHERE id = %d", $booking_id ) );
	$attempt = $wpdb->get_row( $wpdb->prepare( "SELECT state, reference FROM $attempts WHERE booking_id = %d", $booking_id ) );
	$rows    = $wpdb->get_results( $wpdb->prepare( "SELECT id, booking_id, wallet_user_id, operation, idempotency_key, payload_hash, state, journal_id, amount_cents, reference, reason FROM $actions WHERE booking_id = %d", $booking_id ) );
	$applied = array();
	$by_op   = array();
	foreach ( (array) $rows as $row ) {
		$by_op[ (string) $row->operation ] = $row;
		if ( 'applied' === (string) $row->state ) {
			$applied[] = (string) $row->operation;
		}
	}
	return array(
		'booking'                => $booking,
		'provisioning_state'     => null === $attempt ? '' : (string) $attempt->state,
		'provisioning_reference' => null === $attempt ? '' : (string) $attempt->reference,
		'applied'                => $applied,
		'actions'                => $by_op,
	);
}

/**
 * Cancel one unused reserved booking. The hold and
 * inventory release is delegated to the Story 157 booking
 * service under a deterministic per-booking key, claimed
 * in the Story 165 action table before the delegation, so
 * a crash between the release and the record finalises on
 * retry instead of releasing twice.
 *
 * @param array{operation:string,booking_id:int,wallet_user_id:int,amount_cents:int,currency:string,idempotency_key:string} $clean Clean request.
 * @param array<string,mixed> $actor Actor from the service boundary.
 * @return array{state:string,operation:string,booking_id:int,action_id:int,journal_id:int,amount_cents:int,booking_state:string,reference:string,reason:string}
 */
function chilly_refund_cancel_cancel( array $clean, array $actor ): array {
	require_once __DIR__ . '/src/RefundCancelRevoke.php';
	$booking_id     = (int) $clean['booking_id'];
	$wallet_user_id = (int) $clean['wallet_user_id'];
	$amount_cents   = (int) $clean['amount_cents'];
	$key            = (string) $clean['idempotency_key'];
	$actor_id       = isset( $actor['id'] ) && is_int( $actor['id'] ) ? $actor['id'] : 0;
	$hash           = \ChillyLean\RefundCancelRevoke::payloadHash( $clean, $actor_id );
	global $wpdb;
	list( $actions, $audit_table ) = chilly_refund_cancel_tables();
	unset( $audit_table );
	$claim = $wpdb->get_row( $wpdb->prepare( "SELECT id, booking_id, wallet_user_id, operation, idempotency_key, payload_hash, state, journal_id, amount_cents, reference, reason FROM $actions WHERE idempotency_key = %s", $key ) );
	if ( null !== $claim && ! hash_equals( (string) $claim->payload_hash, $hash ) ) {
		return chilly_refund_cancel_reject( 'mismatch', 'cancel', $booking_id, $wallet_user_id, $actor_id, $amount_cents, $key, 'payload_mismatch' );
	}
	if ( null !== $claim && 'applied' === (string) $claim->state ) {
		return chilly_refund_cancel_duplicate( $claim, $wallet_user_id, $actor_id );
	}
	$context = chilly_refund_cancel_context( $booking_id );
	$booking = $context['booking'];
	if ( null === $booking ) {
		return chilly_refund_cancel_reject( 'invalid', 'cancel', $booking_id, $wallet_user_id, $actor_id, $amount_cents, $key, 'booking_not_found' );
	}
	if ( $wallet_user_id !== (int) $booking->wallet_user_id ) {
		return chilly_refund_cancel_reject( 'forbidden', 'cancel', $booking_id, $wallet_user_id, $actor_id, $amount_cents, $key, 'wrong_owner' );
	}
	if ( $amount_cents !== (int) $booking->amount_cents || 'USD' !== (string) $booking->currency ) {
		return chilly_refund_cancel_reject( 'mismatch', 'cancel', $booking_id, $wallet_user_id, $actor_id, $amount_cents, $key, 'amount_mismatch' );
	}
	if ( null !== $claim && 'claimed' === (string) $claim->state && 'released' === (string) $booking->state ) {
		// Crash recovery: an earlier run claimed this
		// cancel and the delegated release succeeded, but
		// the run died before finalising the action row.
		// The booking claim under the deterministic key is
		// the proof: finalise from it, never release again
		// and never refuse a release that already happened.
		list( $recovery_inventory, $recovery_bookings, $booking_claims, $recovery_audit ) = chilly_order_booking_tables();
		unset( $recovery_inventory, $recovery_bookings, $recovery_audit );
		$booking_claim = $wpdb->get_row( $wpdb->prepare( "SELECT booking_id, journal_id FROM $booking_claims WHERE idempotency_key = %s", \ChillyLean\RefundCancelRevoke::bookingCancelKey( $booking_id ) ) );
		if ( null !== $booking_claim && $booking_id === (int) $booking_claim->booking_id && (int) $booking_claim->journal_id > 0 ) {
			$journal_id = (int) $booking_claim->journal_id;
			$updated    = $wpdb->query( $wpdb->prepare( "UPDATE $actions SET state = 'applied', journal_id = %d, updated_at = CURRENT_TIMESTAMP WHERE id = %d AND state = 'claimed'", $journal_id, (int) $claim->id ) );
			if ( 1 !== (int) $updated ) {
				$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, booking_id, wallet_user_id, operation, idempotency_key, payload_hash, state, journal_id, amount_cents, reference, reason FROM $actions WHERE id = %d", (int) $claim->id ) );
				if ( null !== $row && 'applied' === (string) $row->state ) {
					return chilly_refund_cancel_duplicate( $row, $wallet_user_id, $actor_id );
				}
				return chilly_refund_cancel_reject( 'failed', 'cancel', $booking_id, $wallet_user_id, $actor_id, $amount_cents, $key, 'claim_failed' );
			}
			$audited = chilly_refund_cancel_audit(
				array(
					'action_id'       => (int) $claim->id,
					'booking_id'      => $booking_id,
					'wallet_user_id'  => $wallet_user_id,
					'actor_user_id'   => $actor_id,
					'operation'       => 'cancel',
					'event'           => 'applied',
					'amount_cents'    => $amount_cents,
					'journal_id'      => $journal_id,
					'reason'          => '',
					'idempotency_key' => $key,
				)
			);
			return chilly_refund_cancel_result( $audited ? 'applied' : 'failed', 'cancel', $booking_id, (int) $claim->id, $journal_id, $amount_cents, 'cancelled', '', '' );
		}
	}
	$reason = \ChillyLean\RefundCancelRevoke::eligibility( 'cancel', (string) $booking->state, $context['provisioning_state'], $context['applied'] );
	if ( '' !== $reason ) {
		if ( null !== $claim && 'claimed' === (string) $claim->state ) {
			$wpdb->query( $wpdb->prepare( "UPDATE $actions SET state = 'refused', reason = %s, updated_at = CURRENT_TIMESTAMP WHERE id = %d AND state = 'claimed'", $reason, (int) $claim->id ) );
		}
		return chilly_refund_cancel_reject( 'refused', 'cancel', $booking_id, $wallet_user_id, $actor_id, $amount_cents, $key, $reason );
	}
	$action_id = null === $claim ? 0 : (int) $claim->id;
	if ( 0 === $action_id ) {
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $actions (booking_id, wallet_user_id, operation, idempotency_key, payload_hash, state, amount_cents) VALUES (%d, %d, 'cancel', %s, %s, 'claimed', %d)", $booking_id, $wallet_user_id, $key, $hash, $amount_cents ) );
		if ( 1 === (int) $inserted ) {
			$action_id = (int) $wpdb->insert_id;
			chilly_refund_cancel_audit(
				array(
					'action_id'       => $action_id,
					'booking_id'      => $booking_id,
					'wallet_user_id'  => $wallet_user_id,
					'actor_user_id'   => $actor_id,
					'operation'       => 'cancel',
					'event'           => 'claimed',
					'amount_cents'    => $amount_cents,
					'journal_id'       => 0,
					'reason'          => '',
					'idempotency_key' => $key,
				)
			);
		} else {
			// A racing cancel settled the unique keys first:
			// replay, refuse or recover from its row instead.
			$context = chilly_refund_cancel_context( $booking_id );
			$row     = $context['actions']['cancel'] ?? null;
			if ( null !== $row && 'applied' === (string) $row->state ) {
				return chilly_refund_cancel_duplicate( $row, $wallet_user_id, $actor_id );
			}
			if ( null !== $row && 'refused' === (string) $row->state ) {
				return chilly_refund_cancel_reject( 'refused', 'cancel', $booking_id, $wallet_user_id, $actor_id, $amount_cents, $key, (string) $row->reason );
			}
			if ( null === $row ) {
				return chilly_refund_cancel_reject( 'failed', 'cancel', $booking_id, $wallet_user_id, $actor_id, $amount_cents, $key, 'claim_failed' );
			}
			$action_id = (int) $row->id;
		}
	}
	// Locked recheck immediately before delegating: the
	// booking and attempt rows are read under the same
	// locks the worker takes, so a provisioning completion
	// that landed after the first read cannot be missed.
	// The delegation itself runs in the booking service
	// transaction right after this commit.
	list( $lock_inventory, $lock_bookings, $lock_claims, $lock_audit ) = chilly_order_booking_tables();
	unset( $lock_inventory, $lock_claims, $lock_audit );
	list( $lock_attempts, $lock_provisioning_audit ) = chilly_provisioning_worker_tables();
	unset( $lock_provisioning_audit );
	if ( ! chilly_provisioning_worker_tx( 'START TRANSACTION' ) ) {
		return chilly_refund_cancel_reject( 'failed', 'cancel', $booking_id, $wallet_user_id, $actor_id, $amount_cents, $key, 'claim_failed' );
	}
	$locked_booking = $wpdb->get_row( $wpdb->prepare( "SELECT wallet_user_id, amount_cents, currency, state FROM $lock_bookings WHERE id = %d FOR UPDATE", $booking_id ) );
	$locked_attempt = null === $locked_booking ? null : $wpdb->get_row( $wpdb->prepare( "SELECT state FROM $lock_attempts WHERE booking_id = %d FOR UPDATE", $booking_id ) );
	$locked_rows    = null === $locked_booking ? array() : $wpdb->get_results( $wpdb->prepare( "SELECT operation FROM $actions WHERE booking_id = %d AND state = 'applied'", $booking_id ) );
	$locked_applied = array();
	foreach ( (array) $locked_rows as $locked_row ) {
		$locked_applied[] = (string) $locked_row->operation;
	}
	$locked_reason = null === $locked_booking ? 'booking_not_found'
		: \ChillyLean\RefundCancelRevoke::eligibility( 'cancel', (string) $locked_booking->state, null === $locked_attempt ? '' : (string) $locked_attempt->state, $locked_applied );
	chilly_provisioning_worker_tx( 'ROLLBACK' );
	if ( '' !== $locked_reason ) {
		$wpdb->query( $wpdb->prepare( "UPDATE $actions SET state = 'refused', reason = %s, updated_at = CURRENT_TIMESTAMP WHERE id = %d AND state = 'claimed'", $locked_reason, $action_id ) );
		return chilly_refund_cancel_reject( 'refused', 'cancel', $booking_id, $wallet_user_id, $actor_id, $amount_cents, $key, $locked_reason );
	}
	$release = chilly_order_booking_apply(
		array(
			'operation'       => 'release',
			'wallet_user_id'  => $wallet_user_id,
			'product_id'      => 0,
			'quantity'        => 0,
			'amount_cents'    => 0,
			'currency'        => 'USD',
			'idempotency_key' => \ChillyLean\RefundCancelRevoke::bookingCancelKey( $booking_id ),
			'booking_id'      => $booking_id,
		),
		$actor
	);
	if ( in_array( $release['state'], array( 'applied', 'duplicate' ), true ) && $release['journal_id'] > 0 ) {
		$journal_id = (int) $release['journal_id'];
		$updated    = $wpdb->query( $wpdb->prepare( "UPDATE $actions SET state = 'applied', journal_id = %d, updated_at = CURRENT_TIMESTAMP WHERE id = %d AND state = 'claimed'", $journal_id, $action_id ) );
		if ( 1 !== (int) $updated ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, booking_id, wallet_user_id, operation, idempotency_key, payload_hash, state, journal_id, amount_cents, reference, reason FROM $actions WHERE id = %d", $action_id ) );
			if ( null !== $row && 'applied' === (string) $row->state ) {
				return chilly_refund_cancel_duplicate( $row, $wallet_user_id, $actor_id );
			}
			return chilly_refund_cancel_reject( 'failed', 'cancel', $booking_id, $wallet_user_id, $actor_id, $amount_cents, $key, 'claim_failed' );
		}
		$audited = chilly_refund_cancel_audit(
			array(
				'action_id'       => $action_id,
				'booking_id'      => $booking_id,
				'wallet_user_id'  => $wallet_user_id,
				'actor_user_id'   => $actor_id,
				'operation'       => 'cancel',
				'event'           => 'applied',
				'amount_cents'    => $amount_cents,
				'journal_id'      => $journal_id,
				'reason'          => '',
				'idempotency_key' => $key,
			)
		);
		return chilly_refund_cancel_result( $audited ? 'applied' : 'failed', 'cancel', $booking_id, $action_id, $journal_id, $amount_cents, 'cancelled', '', '' );
	}
	// The booking layer refused: re-read the state and name
	// the refusal from the state machine, never from the
	// delegated result text.
	$context = chilly_refund_cancel_context( $booking_id );
	$reason  = null === $context['booking'] ? 'booking_not_found'
		: \ChillyLean\RefundCancelRevoke::eligibility( 'cancel', (string) $context['booking']->state, $context['provisioning_state'], $context['applied'] );
	if ( '' === $reason ) {
		$reason = 'booking_not_cancellable';
	}
	$wpdb->query( $wpdb->prepare( "UPDATE $actions SET state = 'refused', reason = %s, updated_at = CURRENT_TIMESTAMP WHERE id = %d AND state = 'claimed'", $reason, $action_id ) );
	return chilly_refund_cancel_reject( 'refused', 'cancel', $booking_id, $wallet_user_id, $actor_id, $amount_cents, $key, $reason );
}

/**
 * Refund one captured booking in a single transaction:
 * wallet row lock, booking row lock, conditional wallet
 * credit, one balanced reversal journal naming the
 * capture journal it reverses, old-ledger mirror, booking
 * state, action row and audit row. No external rail.
 *
 * @param array{operation:string,booking_id:int,wallet_user_id:int,amount_cents:int,currency:string,idempotency_key:string} $clean Clean request.
 * @param array<string,mixed> $actor Actor from the service boundary.
 * @return array{state:string,operation:string,booking_id:int,action_id:int,journal_id:int,amount_cents:int,booking_state:string,reference:string,reason:string}
 */
function chilly_refund_cancel_refund( array $clean, array $actor ): array {
	require_once __DIR__ . '/src/RefundCancelRevoke.php';
	require_once __DIR__ . '/src/WalletService.php';
	require_once __DIR__ . '/src/DoubleEntryLedger.php';
	$booking_id     = (int) $clean['booking_id'];
	$wallet_user_id = (int) $clean['wallet_user_id'];
	$amount_cents   = (int) $clean['amount_cents'];
	$key            = (string) $clean['idempotency_key'];
	$actor_id       = isset( $actor['id'] ) && is_int( $actor['id'] ) ? $actor['id'] : 0;
	$hash           = \ChillyLean\RefundCancelRevoke::payloadHash( $clean, $actor_id );
	$legs           = \ChillyLean\RefundCancelRevoke::legs( 'refund', $wallet_user_id, $amount_cents );
	if ( ! \ChillyLean\DoubleEntryLedger::validate( 'refund', 'USD', $legs, $key )->isOk() ) {
		return chilly_refund_cancel_reject( 'invalid', 'refund', $booking_id, $wallet_user_id, $actor_id, $amount_cents, $key, 'invalid_request' );
	}
	global $wpdb;
	$wallets    = $wpdb->prefix . 'chilly_wallets';
	$old_ledger = $wpdb->prefix . 'chilly_ledger';
	list( $journals, $legs_table ) = chilly_ledger_journal_tables();
	list( $inventory, $bookings, $booking_claims, $booking_audit ) = chilly_order_booking_tables();
	unset( $inventory, $booking_claims, $booking_audit );
	list( $attempts, $provisioning_audit ) = chilly_provisioning_worker_tables();
	unset( $provisioning_audit );
	list( $actions, $audit_table ) = chilly_refund_cancel_tables();
	unset( $audit_table );
	if ( ! chilly_provisioning_worker_tx( 'START TRANSACTION' ) ) {
		return chilly_refund_cancel_reject( 'failed', 'refund', $booking_id, $wallet_user_id, $actor_id, $amount_cents, $key, 'claim_failed' );
	}
	$wallet_row = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $wallets (user_id, balance_cents) VALUES (%d, 0)", $wallet_user_id ) );
	$balance    = false === $wallet_row ? null : $wpdb->get_var( $wpdb->prepare( "SELECT balance_cents FROM $wallets WHERE user_id = %d FOR UPDATE", $wallet_user_id ) );
	$booking    = null === $balance ? null : $wpdb->get_row( $wpdb->prepare( "SELECT wallet_user_id, amount_cents, currency, state, capture_journal_id FROM $bookings WHERE id = %d FOR UPDATE", $booking_id ) );
	if ( null === $balance || null === $booking ) {
		chilly_provisioning_worker_tx( 'ROLLBACK' );
		return chilly_refund_cancel_reject( 'invalid', 'refund', $booking_id, $wallet_user_id, $actor_id, $amount_cents, $key, 'booking_not_found' );
	}
	if ( $wallet_user_id !== (int) $booking->wallet_user_id ) {
		chilly_provisioning_worker_tx( 'ROLLBACK' );
		return chilly_refund_cancel_reject( 'forbidden', 'refund', $booking_id, $wallet_user_id, $actor_id, $amount_cents, $key, 'wrong_owner' );
	}
	if ( $amount_cents !== (int) $booking->amount_cents || 'USD' !== (string) $booking->currency ) {
		chilly_provisioning_worker_tx( 'ROLLBACK' );
		return chilly_refund_cancel_reject( 'mismatch', 'refund', $booking_id, $wallet_user_id, $actor_id, $amount_cents, $key, 'amount_mismatch' );
	}
	// Idempotency first: a replay of this key returns the
	// first result before any guard runs, because the
	// first refund's own reversal journal would otherwise
	// trip the reversal guard on its own replay.
	$claim = $wpdb->get_row( $wpdb->prepare( "SELECT id, booking_id, wallet_user_id, operation, idempotency_key, payload_hash, state, journal_id, amount_cents, reference, reason FROM $actions WHERE idempotency_key = %s FOR UPDATE", $key ) );
	if ( null !== $claim && ! hash_equals( (string) $claim->payload_hash, $hash ) ) {
		chilly_provisioning_worker_tx( 'ROLLBACK' );
		return chilly_refund_cancel_reject( 'mismatch', 'refund', $booking_id, $wallet_user_id, $actor_id, $amount_cents, $key, 'payload_mismatch' );
	}
	if ( null !== $claim && 'applied' === (string) $claim->state ) {
		chilly_provisioning_worker_tx( 'ROLLBACK' );
		return chilly_refund_cancel_duplicate( $claim, $wallet_user_id, $actor_id );
	}
	// Reversal guard for a genuinely new refund: the named
	// capture journal must exist, be a USD capture for
	// exactly this amount, and not already be reversed by
	// a refund or correction. A captured booking whose
	// capture was corrected away is never credited against
	// a journal that is not there.
	$capture_id = (int) $booking->capture_journal_id;
	$capture    = $capture_id > 0 ? $wpdb->get_row( $wpdb->prepare( "SELECT kind, currency, total_cents FROM $journals WHERE id = %d", $capture_id ) ) : null;
	$reversals  = $capture_id > 0 ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $journals WHERE reverses_journal_id = %d AND kind IN ('refund', 'correction')", $capture_id ) ) : 0;
	if ( null === $capture || 'capture' !== (string) $capture->kind
		|| 'USD' !== (string) $capture->currency
		|| $amount_cents !== (int) $capture->total_cents || $reversals > 0 ) {
		chilly_provisioning_worker_tx( 'ROLLBACK' );
		return chilly_refund_cancel_reject( 'refused', 'refund', $booking_id, $wallet_user_id, $actor_id, $amount_cents, $key, 'capture_not_reversible' );
	}
	$attempt = $wpdb->get_row( $wpdb->prepare( "SELECT state FROM $attempts WHERE booking_id = %d FOR UPDATE", $booking_id ) );
	$applied_rows = $wpdb->get_results( $wpdb->prepare( "SELECT operation FROM $actions WHERE booking_id = %d AND state = 'applied'", $booking_id ) );
	$applied = array();
	foreach ( (array) $applied_rows as $applied_row ) {
		$applied[] = (string) $applied_row->operation;
	}
	$reason = \ChillyLean\RefundCancelRevoke::eligibility( 'refund', (string) $booking->state, null === $attempt ? '' : (string) $attempt->state, $applied );
	if ( '' !== $reason ) {
		chilly_provisioning_worker_tx( 'ROLLBACK' );
		return chilly_refund_cancel_reject( 'refused', 'refund', $booking_id, $wallet_user_id, $actor_id, $amount_cents, $key, $reason );
	}
	$balance_cents = (int) $balance;
	$allowed       = \ChillyLean\WalletService::balanceAllows( 'refund', $balance_cents, $amount_cents );
	if ( ! $allowed->isOk() ) {
		chilly_provisioning_worker_tx( 'ROLLBACK' );
		return chilly_refund_cancel_reject( 'overflow', 'refund', $booking_id, $wallet_user_id, $actor_id, $amount_cents, $key, 'amount_overflow' );
	}
	$updated = $wpdb->query( $wpdb->prepare( "UPDATE $wallets SET balance_cents = balance_cents + %d WHERE user_id = %d AND balance_cents <= %d", $amount_cents, $wallet_user_id, \ChillyLean\WalletService::MAX_CENTS - $amount_cents ) );
	if ( 1 !== (int) $updated ) {
		chilly_provisioning_worker_tx( 'ROLLBACK' );
		return chilly_refund_cancel_reject( 'failed', 'refund', $booking_id, $wallet_user_id, $actor_id, $amount_cents, $key, 'claim_failed' );
	}
	$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $journals (idempotency_key, payload_hash, kind, currency, total_cents, reverses_journal_id) VALUES (%s, %s, 'refund', 'USD', %d, %d)", $key, $hash, $amount_cents, $capture_id ) );
	if ( 1 !== (int) $inserted ) {
		chilly_provisioning_worker_tx( 'ROLLBACK' );
		$journal = $wpdb->get_row( $wpdb->prepare( "SELECT id FROM $journals WHERE idempotency_key = %s", $key ) );
		return chilly_refund_cancel_reject( null !== $journal ? 'mismatch' : 'failed', 'refund', $booking_id, $wallet_user_id, $actor_id, $amount_cents, $key, null !== $journal ? 'payload_mismatch' : 'claim_failed' );
	}
	$journal_id = (int) $wpdb->insert_id;
	$writes_ok  = $journal_id > 0;
	if ( $writes_ok ) {
		foreach ( $legs as $leg ) {
			$leg_inserted = $wpdb->query( $wpdb->prepare( "INSERT INTO $legs_table (journal_id, account, user_id, org_id, cents) VALUES (%d, %s, %d, %d, %d)", $journal_id, $leg['account'], $leg['user_id'], $leg['org_id'], $leg['cents'] ) );
			if ( 1 !== (int) $leg_inserted ) {
				$writes_ok = false;
				break;
			}
		}
	}
	if ( $writes_ok ) {
		$booking_updated = $wpdb->query( $wpdb->prepare( "UPDATE $bookings SET state = 'refunded', updated_at = CURRENT_TIMESTAMP WHERE id = %d AND state = 'captured'", $booking_id ) );
		$writes_ok       = 1 === (int) $booking_updated;
	}
	if ( $writes_ok ) {
		$mirrored  = $wpdb->insert(
			$old_ledger,
			array(
				'user_id' => $wallet_user_id,
				'cents'   => $amount_cents,
				'kind'    => 'booking_refund',
			)
		);
		$writes_ok = 1 === (int) $mirrored;
	}
	$action_id = 0;
	if ( $writes_ok ) {
		$action_inserted = $wpdb->query( $wpdb->prepare( "INSERT INTO $actions (booking_id, wallet_user_id, operation, idempotency_key, payload_hash, state, journal_id, amount_cents) VALUES (%d, %d, 'refund', %s, %s, 'applied', %d, %d)", $booking_id, $wallet_user_id, $key, $hash, $journal_id, $amount_cents ) );
		$writes_ok       = 1 === (int) $action_inserted;
		$action_id       = $writes_ok ? (int) $wpdb->insert_id : 0;
	}
	if ( $writes_ok ) {
		$writes_ok = chilly_refund_cancel_audit(
			array(
				'action_id'       => $action_id,
				'booking_id'      => $booking_id,
				'wallet_user_id'  => $wallet_user_id,
				'actor_user_id'   => $actor_id,
				'operation'       => 'refund',
				'event'           => 'applied',
				'amount_cents'    => $amount_cents,
				'journal_id'      => $journal_id,
				'reason'          => '',
				'idempotency_key' => $key,
			)
		);
	}
	if ( ! $writes_ok || ! chilly_provisioning_worker_tx( 'COMMIT' ) ) {
		chilly_provisioning_worker_tx( 'ROLLBACK' );
		return chilly_refund_cancel_reject( 'failed', 'refund', $booking_id, $wallet_user_id, $actor_id, $amount_cents, $key, 'claim_failed' );
	}
	return chilly_refund_cancel_result( 'applied', 'refund', $booking_id, $action_id, $journal_id, $amount_cents, 'refunded', '', '' );
}

/**
 * Revoke one fixture-provisioned reference. State only:
 * the Story 165 action record becomes the revocation
 * record, the Story 164 attempt row is never rewritten,
 * no supplier is called and no money moves. A duplicate
 * revoke is safe and replays the first record.
 *
 * @param array{operation:string,booking_id:int,wallet_user_id:int,amount_cents:int,currency:string,idempotency_key:string} $clean Clean request.
 * @param array<string,mixed> $actor Actor from the service boundary.
 * @return array{state:string,operation:string,booking_id:int,action_id:int,journal_id:int,amount_cents:int,booking_state:string,reference:string,reason:string}
 */
function chilly_refund_cancel_revoke( array $clean, array $actor ): array {
	require_once __DIR__ . '/src/RefundCancelRevoke.php';
	$booking_id     = (int) $clean['booking_id'];
	$wallet_user_id = (int) $clean['wallet_user_id'];
	$key            = (string) $clean['idempotency_key'];
	$actor_id       = isset( $actor['id'] ) && is_int( $actor['id'] ) ? $actor['id'] : 0;
	$hash           = \ChillyLean\RefundCancelRevoke::payloadHash( $clean, $actor_id );
	global $wpdb;
	list( $inventory, $bookings, $booking_claims, $booking_audit ) = chilly_order_booking_tables();
	unset( $inventory, $booking_claims, $booking_audit );
	list( $attempts, $provisioning_audit ) = chilly_provisioning_worker_tables();
	unset( $provisioning_audit );
	list( $actions, $audit_table ) = chilly_refund_cancel_tables();
	unset( $audit_table );
	if ( ! chilly_provisioning_worker_tx( 'START TRANSACTION' ) ) {
		return chilly_refund_cancel_reject( 'failed', 'revoke', $booking_id, $wallet_user_id, $actor_id, 0, $key, 'claim_failed' );
	}
	$booking = $wpdb->get_row( $wpdb->prepare( "SELECT wallet_user_id, state FROM $bookings WHERE id = %d FOR UPDATE", $booking_id ) );
	if ( null === $booking ) {
		chilly_provisioning_worker_tx( 'ROLLBACK' );
		return chilly_refund_cancel_reject( 'invalid', 'revoke', $booking_id, $wallet_user_id, $actor_id, 0, $key, 'booking_not_found' );
	}
	if ( $wallet_user_id !== (int) $booking->wallet_user_id ) {
		chilly_provisioning_worker_tx( 'ROLLBACK' );
		return chilly_refund_cancel_reject( 'forbidden', 'revoke', $booking_id, $wallet_user_id, $actor_id, 0, $key, 'wrong_owner' );
	}
	$attempt = $wpdb->get_row( $wpdb->prepare( "SELECT state, reference FROM $attempts WHERE booking_id = %d FOR UPDATE", $booking_id ) );
	$claim   = $wpdb->get_row( $wpdb->prepare( "SELECT id, booking_id, wallet_user_id, operation, idempotency_key, payload_hash, state, journal_id, amount_cents, reference, reason FROM $actions WHERE idempotency_key = %s FOR UPDATE", $key ) );
	if ( null !== $claim && ! hash_equals( (string) $claim->payload_hash, $hash ) ) {
		chilly_provisioning_worker_tx( 'ROLLBACK' );
		return chilly_refund_cancel_reject( 'mismatch', 'revoke', $booking_id, $wallet_user_id, $actor_id, 0, $key, 'payload_mismatch' );
	}
	if ( null !== $claim && 'applied' === (string) $claim->state ) {
		chilly_provisioning_worker_tx( 'ROLLBACK' );
		return chilly_refund_cancel_duplicate( $claim, $wallet_user_id, $actor_id );
	}
	$applied_rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, booking_id, wallet_user_id, operation, idempotency_key, payload_hash, state, journal_id, amount_cents, reference, reason FROM $actions WHERE booking_id = %d AND state = 'applied'", $booking_id ) );
	$applied = array();
	$first_revoke = null;
	foreach ( (array) $applied_rows as $applied_row ) {
		$applied[] = (string) $applied_row->operation;
		if ( 'revoke' === (string) $applied_row->operation ) {
			$first_revoke = $applied_row;
		}
	}
	if ( null !== $first_revoke ) {
		chilly_provisioning_worker_tx( 'ROLLBACK' );
		return chilly_refund_cancel_duplicate( $first_revoke, $wallet_user_id, $actor_id );
	}
	$reason = \ChillyLean\RefundCancelRevoke::eligibility( 'revoke', (string) $booking->state, null === $attempt ? '' : (string) $attempt->state, $applied );
	if ( '' !== $reason ) {
		chilly_provisioning_worker_tx( 'ROLLBACK' );
		return chilly_refund_cancel_reject( 'refused', 'revoke', $booking_id, $wallet_user_id, $actor_id, 0, $key, $reason );
	}
	$reference       = null === $attempt ? '' : (string) $attempt->reference;
	$action_inserted = $wpdb->query( $wpdb->prepare( "INSERT INTO $actions (booking_id, wallet_user_id, operation, idempotency_key, payload_hash, state, journal_id, amount_cents, reference) VALUES (%d, %d, 'revoke', %s, %s, 'applied', 0, 0, %s)", $booking_id, $wallet_user_id, $key, $hash, $reference ) );
	$action_id       = 1 === (int) $action_inserted ? (int) $wpdb->insert_id : 0;
	$audited         = $action_id > 0 && chilly_refund_cancel_audit(
		array(
			'action_id'       => $action_id,
			'booking_id'      => $booking_id,
			'wallet_user_id'  => $wallet_user_id,
			'actor_user_id'   => $actor_id,
			'operation'       => 'revoke',
			'event'           => 'applied',
			'amount_cents'    => 0,
			'journal_id'      => 0,
			'reason'          => '',
			'idempotency_key' => $key,
		)
	);
	if ( ! $audited || ! chilly_provisioning_worker_tx( 'COMMIT' ) ) {
		chilly_provisioning_worker_tx( 'ROLLBACK' );
		return chilly_refund_cancel_reject( 'failed', 'revoke', $booking_id, $wallet_user_id, $actor_id, 0, $key, 'claim_failed' );
	}
	return chilly_refund_cancel_result( 'applied', 'revoke', $booking_id, $action_id, 0, 0, 'revoked', $reference, '' );
}

/**
 * Apply one refund, cancel or revoke action, internal
 * code only. Request keys: operation, booking_id,
 * wallet_user_id, amount_cents, currency, idempotency_key.
 * Actor keys: id, roles, can_manage.
 *
 * @param array<string,mixed> $request Untrusted request, shape enforced here.
 * @param array<string,mixed> $actor Actor from the service boundary.
 * @return array{state:string,operation:string,booking_id:int,action_id:int,journal_id:int,amount_cents:int,booking_state:string,reference:string,reason:string}
 */
function chilly_refund_cancel_apply( array $request, array $actor ): array {
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) {
		return chilly_refund_cancel_result( 'failed', '', 0, 0, 0, 0, '', '', 'host_not_allowed' );
	}
	require_once __DIR__ . '/src/RefundCancelRevoke.php';
	$raw_operation = $request['operation'] ?? null;
	$raw_booking   = $request['booking_id'] ?? null;
	$raw_wallet    = $request['wallet_user_id'] ?? null;
	$raw_amount    = $request['amount_cents'] ?? null;
	$raw_currency  = $request['currency'] ?? null;
	$raw_key       = $request['idempotency_key'] ?? null;
	$actor_id      = isset( $actor['id'] ) && is_int( $actor['id'] ) ? $actor['id'] : 0;
	$audit_op      = is_string( $raw_operation ) && in_array( $raw_operation, \ChillyLean\RefundCancelRevoke::OPERATIONS, true ) ? $raw_operation : '';
	$audit_booking = is_int( $raw_booking ) && $raw_booking > 0 ? $raw_booking : 0;
	$audit_wallet  = is_int( $raw_wallet ) && $raw_wallet > 0 ? $raw_wallet : 0;
	$audit_amount  = is_int( $raw_amount ) ? $raw_amount : 0;
	$audit_key     = is_string( $raw_key ) && 1 === preg_match( '/^[A-Za-z0-9][A-Za-z0-9._:-]{7,127}$/', $raw_key ) ? $raw_key : '';
	$valid         = \ChillyLean\RefundCancelRevoke::validateRequest( $raw_operation, $raw_booking, $raw_wallet, $raw_amount, $raw_currency, $raw_key );
	if ( ! $valid->isOk() ) {
		$state = 'amount overflow' === $valid->error() ? 'overflow' : 'invalid';
		return chilly_refund_cancel_reject( $state, $audit_op, $audit_booking, $audit_wallet, $actor_id, $audit_amount, $audit_key, 'invalid_request' );
	}
	$clean = $valid->value();
	if ( ! \ChillyLean\RefundCancelRevoke::authorize( $actor['id'] ?? null, $actor['roles'] ?? null, $actor['can_manage'] ?? null, (int) $clean['wallet_user_id'] ) ) {
		return chilly_refund_cancel_reject( 'forbidden', (string) $clean['operation'], (int) $clean['booking_id'], (int) $clean['wallet_user_id'], $actor_id, (int) $clean['amount_cents'], (string) $clean['idempotency_key'], 'wrong_owner' );
	}
	return match ( (string) $clean['operation'] ) {
		'cancel' => chilly_refund_cancel_cancel( $clean, $actor ),
		'refund' => chilly_refund_cancel_refund( $clean, $actor ),
		'revoke' => chilly_refund_cancel_revoke( $clean, $actor ),
		default => chilly_refund_cancel_reject( 'invalid', (string) $clean['operation'], (int) $clean['booking_id'], (int) $clean['wallet_user_id'], $actor_id, (int) $clean['amount_cents'], (string) $clean['idempotency_key'], 'invalid_request' ),
	};
}

/**
 * WordPress boundary: the actor comes from the current
 * user and capability, never from request data.
 *
 * @param array<string,mixed> $request Untrusted request, shape enforced by apply.
 * @return array{state:string,operation:string,booking_id:int,action_id:int,journal_id:int,amount_cents:int,booking_state:string,reference:string,reason:string}
 */
function chilly_refund_cancel_apply_current_user( array $request ): array {
	$user  = wp_get_current_user();
	$actor = array(
		'id'         => (int) $user->ID,
		'roles'      => $user->roles,
		'can_manage' => current_user_can( 'manage_options' ),
	);
	return chilly_refund_cancel_apply( $request, $actor );
}

/**
 * Story 165 proof, once, test2 only, throwaway wallet
 * 999030 and inventory product 999033. Cancel of a reserved
 * booking, refund of a captured booking, revoke of a
 * fixture-provisioned booking, duplicate replays, mismatch
 * and amount refusals, wrong-owner refusal, provisioned,
 * used, released and not-captured refusals, invalid shapes,
 * unknown booking, money conservation across wallet,
 * journal and old ledger, booking row lock race, secret,
 * cost and activation redaction, migration repeat and
 * downgrade shadow drop. Dry-run records only: no real
 * refund, payment, payout, provisioning or supplier call.
 */
function chilly_refund_cancel_proof(): void {
	if ( get_option( 'chilly_refund_cancel_proof_v1' ) ) { return; }
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) { return; }
	require_once __DIR__ . '/src/RefundCancelRevoke.php';
	global $wpdb;
	list( $inventory, $bookings, $booking_claims, $booking_audit ) = chilly_order_booking_tables();
	unset( $inventory, $booking_claims, $booking_audit );
	list( $attempts, $provisioning_audit ) = chilly_provisioning_worker_tables();
	unset( $provisioning_audit );
	list( $actions, $audit_table ) = chilly_refund_cancel_tables();
	list( $journals, $legs_table ) = chilly_ledger_journal_tables();
	unset( $journals );
	$user    = 999030;
	$product = 999033;
	$admin   = array( 'id' => 999031, 'roles' => array( 'administrator' ), 'can_manage' => true );
	$owner   = array( 'id' => $user, 'roles' => array( 'chilly_reseller' ), 'can_manage' => false );
	$other   = array( 'id' => 999032, 'roles' => array( 'chilly_reseller' ), 'can_manage' => false );
	$book    = static function ( string $operation, int $quantity, int $amount_cents, string $key, int $booking_id = 0 ) use ( $user, $product ): array {
		return array(
			'operation'       => $operation,
			'wallet_user_id'  => 'stock' === $operation ? 0 : $user,
			'product_id'      => ( 'capture' === $operation || 'release' === $operation ) ? 0 : $product,
			'quantity'        => $quantity,
			'amount_cents'    => $amount_cents,
			'currency'        => 'USD',
			'idempotency_key' => $key,
			'booking_id'      => $booking_id,
		);
	};
	$rc = static function ( string $operation, int $booking_id, mixed $amount_cents, array $actor, string $key, string $currency = 'USD' ) use ( $user ): array {
		return chilly_refund_cancel_apply(
			array(
				'operation'       => $operation,
				'booking_id'      => $booking_id,
				'wallet_user_id'  => $user,
				'amount_cents'    => $amount_cents,
				'currency'        => $currency,
				'idempotency_key' => $key,
			),
			$actor
		);
	};
	chilly_wallet_service_apply(
		array(
			'operation'            => 'credit',
			'wallet_user_id'       => $user,
			'amount_cents'         => 100000,
			'currency'             => 'USD',
			'idempotency_key'      => 'story165-proof-credit',
			'hold_id'              => 0,
			'reference_journal_id' => 0,
		),
		$admin
	);
	chilly_order_booking_apply( $book( 'stock', 10, 0, 'story165-proof-stock' ), $admin );
	$reserve_one   = chilly_order_booking_apply( $book( 'reserve', 1, 1000, 'story165-proof-reserve-one' ), $owner );
	$booking_one   = $reserve_one['booking_id'];
	$reserve_two   = chilly_order_booking_apply( $book( 'reserve', 1, 1000, 'story165-proof-reserve-two' ), $owner );
	$booking_two   = $reserve_two['booking_id'];
	chilly_order_booking_apply( $book( 'capture', 0, 0, 'story165-proof-capture-two', $booking_two ), $owner );
	$reserve_three = chilly_order_booking_apply( $book( 'reserve', 1, 1000, 'story165-proof-reserve-three' ), $owner );
	$booking_three = $reserve_three['booking_id'];
	chilly_order_booking_apply( $book( 'capture', 0, 0, 'story165-proof-capture-three', $booking_three ), $owner );
	$provisioned   = chilly_provisioning_worker_run(
		array(
			'booking_id'     => $booking_three,
			'wallet_user_id' => $user,
			'scenario'       => 'success',
		),
		$owner
	);
	$reserve_four  = chilly_order_booking_apply( $book( 'reserve', 1, 1000, 'story165-proof-reserve-four' ), $owner );
	$booking_four  = $reserve_four['booking_id'];
	$reserve_five  = chilly_order_booking_apply( $book( 'reserve', 1, 1000, 'story165-proof-reserve-five' ), $owner );
	$booking_five  = $reserve_five['booking_id'];
	chilly_order_booking_apply( $book( 'release', 0, 0, 'story165-proof-release-five', $booking_five ), $owner );
	$reserve_six   = chilly_order_booking_apply( $book( 'reserve', 1, 1000, 'story165-proof-reserve-six' ), $owner );
	$booking_six   = $reserve_six['booking_id'];
	if ( min( $booking_one, $booking_two, $booking_three, $booking_four, $booking_five, $booking_six ) <= 0
		|| 'succeeded' !== $provisioned['state'] ) {
		return;
	}
	// Simulate a cancel that claimed, delegated the release
	// and then crashed before finalising its action row:
	// the claim row is written by hand, the release runs
	// under the deterministic booking key, and the retry
	// must finalise as applied, never refuse or re-release.
	$hash_six = \ChillyLean\RefundCancelRevoke::payloadHash(
		array(
			'operation'       => 'cancel',
			'booking_id'      => $booking_six,
			'wallet_user_id'  => $user,
			'amount_cents'    => 1000,
			'currency'        => 'USD',
			'idempotency_key' => 'story165-proof-cancel-six',
		),
		$user
	);
	$wpdb->query( $wpdb->prepare( "INSERT INTO $actions (booking_id, wallet_user_id, operation, idempotency_key, payload_hash, state, amount_cents) VALUES (%d, %d, 'cancel', 'story165-proof-cancel-six', %s, 'claimed', 1000)", $booking_six, $user, $hash_six ) );
	chilly_order_booking_apply(
		array(
			'operation'       => 'release',
			'wallet_user_id'  => $user,
			'product_id'      => 0,
			'quantity'        => 0,
			'amount_cents'    => 0,
			'currency'        => 'USD',
			'idempotency_key' => \ChillyLean\RefundCancelRevoke::bookingCancelKey( $booking_six ),
			'booking_id'      => $booking_six,
		),
		$owner
	);
	$cancel_recovered = $rc( 'cancel', $booking_six, 1000, $owner, 'story165-proof-cancel-six' );
	$cancel_one        = $rc( 'cancel', $booking_one, 1000, $owner, 'story165-proof-cancel-one' );
	$cancel_dup        = $rc( 'cancel', $booking_one, 1000, $owner, 'story165-proof-cancel-one' );
	$cancel_again      = $rc( 'cancel', $booking_one, 1000, $owner, 'story165-proof-cancel-again' );
	$cancel_key_reuse  = $rc( 'cancel', $booking_one, 2000, $owner, 'story165-proof-cancel-one' );
	$refund_two        = $rc( 'refund', $booking_two, 1000, $owner, 'story165-proof-refund-two' );
	$refund_dup        = $rc( 'refund', $booking_two, 1000, $owner, 'story165-proof-refund-two' );
	$refund_again      = $rc( 'refund', $booking_two, 1000, $owner, 'story165-proof-refund-again' );
	$refund_provisioned = $rc( 'refund', $booking_three, 1000, $owner, 'story165-proof-refund-three' );
	$revoke_three      = $rc( 'revoke', $booking_three, 0, $owner, 'story165-proof-revoke-three' );
	$revoke_dup        = $rc( 'revoke', $booking_three, 0, $owner, 'story165-proof-revoke-three' );
	$revoke_again      = $rc( 'revoke', $booking_three, 0, $owner, 'story165-proof-revoke-again' );
	$cancel_revoked    = $rc( 'cancel', $booking_three, 1000, $owner, 'story165-proof-cancel-three' );
	$refund_reserved   = $rc( 'refund', $booking_four, 1000, $owner, 'story165-proof-refund-four' );
	$cancel_other      = $rc( 'cancel', $booking_four, 1000, $other, 'story165-proof-cancel-other' );
	$cancel_amount     = $rc( 'cancel', $booking_four, 999, $owner, 'story165-proof-cancel-amount' );
	$cancel_currency   = $rc( 'cancel', $booking_four, 1000, $owner, 'story165-proof-cancel-currency', 'EUR' );
	$cancel_float      = $rc( 'cancel', $booking_four, 10.5, $owner, 'story165-proof-cancel-float' );
	$cancel_released   = $rc( 'cancel', $booking_five, 1000, $owner, 'story165-proof-cancel-five' );
	$cancel_unknown    = $rc( 'cancel', 999999999, 1000, $owner, 'story165-proof-cancel-unknown' );
	$balance           = (int) $wpdb->get_var( $wpdb->prepare( "SELECT balance_cents FROM {$wpdb->prefix}chilly_wallets WHERE user_id = %d", $user ) );
	$journal_sum       = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(cents),0) FROM $legs_table WHERE account = %s AND user_id = %d", 'wallet:user', $user ) );
	$old_sum           = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(cents),0) FROM {$wpdb->prefix}chilly_ledger WHERE user_id = %d", $user ) );
	// Race proof (story165-proof-race): one connection holds
	// the booking row lock the refund and revoke paths take
	// first, a second claiming the same row must wait and
	// time out, then succeed after commit. Racing actions
	// therefore serialise on this row.
	$race_ok = 0;
	try {
		$conn_a = new mysqli(
			defined( 'DB_HOST' ) ? (string) constant( 'DB_HOST' ) : 'localhost',
			defined( 'DB_USER' ) ? (string) constant( 'DB_USER' ) : '',
			defined( 'DB_PASSWORD' ) ? (string) constant( 'DB_PASSWORD' ) : '',
			defined( 'DB_NAME' ) ? (string) constant( 'DB_NAME' ) : ''
		);
		$conn_b = new mysqli(
			defined( 'DB_HOST' ) ? (string) constant( 'DB_HOST' ) : 'localhost',
			defined( 'DB_USER' ) ? (string) constant( 'DB_USER' ) : '',
			defined( 'DB_PASSWORD' ) ? (string) constant( 'DB_PASSWORD' ) : '',
			defined( 'DB_NAME' ) ? (string) constant( 'DB_NAME' ) : ''
		);
		if ( ! $conn_a->connect_errno && ! $conn_b->connect_errno ) {
			$claim = "SELECT state FROM $bookings WHERE id = $booking_four FOR UPDATE";
			$conn_a->query( 'START TRANSACTION' );
			$conn_a->query( $claim );
			$conn_b->query( 'SET SESSION innodb_lock_wait_timeout = 2' );
			$conn_b->query( 'START TRANSACTION' );
			try {
				$blocked = false === $conn_b->query( $claim );
			} catch ( mysqli_sql_exception $blocked_error ) {
				$blocked = true;
			}
			$conn_b->query( 'ROLLBACK' );
			$conn_a->query( 'COMMIT' );
			$conn_b->query( 'START TRANSACTION' );
			$after   = $conn_b->query( $claim );
			$race_ok = $blocked && false !== $after ? 1 : 0;
			$conn_b->query( 'ROLLBACK' );
		}
		$conn_a->close();
		$conn_b->close();
	} catch ( mysqli_sql_exception $race_error ) {
		$race_ok = 0;
	}
	// Redaction proof: secret, cost and activation markers
	// and field names are absent from the stored action and
	// audit rows and from every returned result.
	$stored_actions = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $actions WHERE booking_id IN (%d, %d, %d)", $booking_one, $booking_two, $booking_three ), ARRAY_A );
	$stored_audit   = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $audit_table WHERE booking_id IN (%d, %d, %d)", $booking_one, $booking_two, $booking_three ), ARRAY_A );
	$surfaces       = (string) wp_json_encode( array( $stored_actions, $stored_audit, $refund_two, $revoke_three ) );
	$redacted       = 1;
	foreach ( array( 'syn-p1', 'syn-p2', 'syn-p3', 'syn-p4', 'secretKey', 'wholesaleCost', 'activationCode', 'activation_secret' ) as $needle ) {
		if ( false !== strpos( $surfaces, $needle ) ) {
			$redacted = 0;
		}
	}
	// Migration repeat changes nothing.
	$before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $audit_table" );
	chilly_refund_cancel_migrate();
	chilly_refund_cancel_migrate();
	$after        = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $audit_table" );
	$migration_ok = $before === $after
		&& \ChillyLean\RefundCancelRevoke::SCHEMA_VERSION === (int) get_option( 'chilly_refund_schema_version', 0 ) ? 1 : 0;
	// Downgrade proof on shadow tables from the same DDL.
	$shadow_actions = $wpdb->prefix . 'chilly_refund_actions_shadow165';
	$shadow_audit   = $wpdb->prefix . 'chilly_refund_audit_shadow165';
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	foreach ( \ChillyLean\RefundCancelRevoke::dropSql( $shadow_actions, $shadow_audit ) as $statement ) {
		$wpdb->query( $statement );
	}
	foreach ( \ChillyLean\RefundCancelRevoke::createSql( $shadow_actions, $shadow_audit, $wpdb->get_charset_collate() ) as $statement ) {
		dbDelta( $statement );
	}
	foreach ( \ChillyLean\RefundCancelRevoke::dropSql( $shadow_actions, $shadow_audit ) as $statement ) {
		$wpdb->query( $statement );
	}
	$shadow_gone  = null === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $shadow_actions ) ) );
	$downgrade_ok = $shadow_gone ? 1 : 0;
	$audit_applied = (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(*) FROM $audit_table WHERE event = 'applied' AND booking_id IN (%d, %d, %d)",
			$booking_one,
			$booking_two,
			$booking_three
		)
	);
	$cancelled    = 'applied' === $cancel_one['state'] && 'cancelled' === $cancel_one['booking_state'] ? 1 : 0;
	$refunded     = 'applied' === $refund_two['state'] && 'refunded' === $refund_two['booking_state'] && $refund_two['journal_id'] > 0 ? 1 : 0;
	$revoked      = 'applied' === $revoke_three['state'] && 'revoked' === $revoke_three['booking_state']
		&& 'fixture-ref-' . $booking_three === $revoke_three['reference'] ? 1 : 0;
	$duplicate    = 0;
	foreach ( array( $cancel_dup, $refund_dup, $revoke_dup, $revoke_again ) as $result ) {
		if ( 'duplicate' === $result['state'] ) {
			$duplicate++;
		}
	}
	$refused = 0;
	foreach ( array( $cancel_again, $refund_again, $refund_provisioned, $cancel_revoked, $refund_reserved, $cancel_released ) as $result ) {
		if ( 'refused' === $result['state'] ) {
			$refused++;
		}
	}
	$forbidden    = 'forbidden' === $cancel_other['state'] ? 1 : 0;
	$invalid      = 0;
	foreach ( array( $cancel_currency, $cancel_float, $cancel_unknown ) as $result ) {
		if ( 'invalid' === $result['state'] ) {
			$invalid++;
		}
	}
	$mismatch     = ( 'mismatch' === $cancel_key_reuse['state'] && 'mismatch' === $cancel_amount['state'] ) ? 2 : 0;
	$conservation = ( 98000 === $balance && 98000 === $journal_sum && 98000 === $old_sum ) ? 1 : 0;
	$audit_ok     = 3 === $audit_applied ? 1 : 0;
	$recovered    = 'applied' === $cancel_recovered['state'] && 'cancelled' === $cancel_recovered['booking_state']
		&& $cancel_recovered['journal_id'] > 0 ? 1 : 0;
	if ( 1 !== $cancelled || 1 !== $refunded || 1 !== $revoked || 4 !== $duplicate
		|| 6 !== $refused || 1 !== $forbidden || 3 !== $invalid || 2 !== $mismatch
		|| 1 !== $conservation || 1 !== $race_ok || 1 !== $redacted || 1 !== $audit_ok
		|| 1 !== $recovered || 1 !== $migration_ok || 1 !== $downgrade_ok ) {
		return;
	}
	update_option(
		'chilly_refund_cancel_proof_v1',
		array(
			'cancelled'    => $cancelled,
			'refunded'     => $refunded,
			'revoked'      => $revoked,
			'duplicate'    => $duplicate,
			'refused'      => $refused,
			'forbidden'    => $forbidden,
			'invalid'      => $invalid,
			'mismatch'     => $mismatch,
			'conservation' => $conservation,
			'race'         => $race_ok,
			'redacted'     => $redacted,
			'recovered'   => $recovered,
			'audit'        => $audit_applied,
			'migration'    => $migration_ok,
			'downgrade'    => $downgrade_ok,
			'schema'       => (int) get_option( 'chilly_refund_schema_version', 0 ),
		)
	);
}
add_action( 'plugins_loaded', 'chilly_refund_cancel_proof', 29 );

/** Story 165 proof marker for smoke; unknown renders fail values. */
function chilly_refund_cancel_marker(): void {
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) { return; }
	$p = get_option( 'chilly_refund_cancel_proof_v1', array() );
	$g = static fn( string $k ): string => is_array( $p ) && isset( $p[ $k ] ) ? (string) (int) $p[ $k ] : 'unknown';
	echo '<p data-refund-cancel-proof="1" data-cancelled="' . esc_attr( $g( 'cancelled' ) )
		. '" data-refunded="' . esc_attr( $g( 'refunded' ) )
		. '" data-revoked="' . esc_attr( $g( 'revoked' ) )
		. '" data-duplicate="' . esc_attr( $g( 'duplicate' ) )
		. '" data-refused="' . esc_attr( $g( 'refused' ) )
		. '" data-forbidden="' . esc_attr( $g( 'forbidden' ) )
		. '" data-invalid="' . esc_attr( $g( 'invalid' ) )
		. '" data-mismatch="' . esc_attr( $g( 'mismatch' ) )
		. '" data-conservation="' . esc_attr( $g( 'conservation' ) )
		. '" data-race="' . esc_attr( $g( 'race' ) )
		. '" data-redacted="' . esc_attr( $g( 'redacted' ) )
		. '" data-recovered="' . esc_attr( $g( 'recovered' ) )
		. '" data-audit="' . esc_attr( $g( 'audit' ) )
		. '" data-migration="' . esc_attr( $g( 'migration' ) )
		. '" data-downgrade="' . esc_attr( $g( 'downgrade' ) )
		. '" data-schema="' . esc_attr( $g( 'schema' ) )
		. '" data-dry-run="1" hidden>refund cancel revoke proof</p>';
}
add_action( 'wp_footer', 'chilly_refund_cancel_marker', 36 );

/**
 * Story 166: dry-run checkout-to-booking bridge on the
 * Story 155 journal, Story 156 wallet, Story 157 booking,
 * Story 164 provisioning worker and Story 165 refund,
 * cancel and revoke services. Price is derived only from
 * the published WooCommerce product at bridge time, the
 * total is recomputed server-side, and exactly one Story
 * 157 hold exists per WooCommerce order. Holds and
 * captures delegate to Story 157, cancels and refunds to
 * Story 165; this layer writes no balance and no journal
 * itself, triggers no provisioning beyond the Story 164
 * dry-run queue state its contract allows, and calls no
 * supplier. Test2 host only, dry-run ON, no public
 * trigger, no real payment.
 *
 * @return array{0:string,1:string} Bridges and audit table names.
 */
function chilly_checkout_bridge_tables(): array {
	global $wpdb;
	return array(
		$wpdb->prefix . 'chilly_checkout_bridges',
		$wpdb->prefix . 'chilly_checkout_bridge_audit',
	);
}

/** Versioned, idempotent migration; repeat loads change nothing. */
function chilly_checkout_bridge_migrate(): void {
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) { return; }
	require_once __DIR__ . '/src/CheckoutBookingBridge.php';
	global $wpdb;
	list( $bridges, $audit_table ) = chilly_checkout_bridge_tables();
	$exists = array();
	foreach ( array( $bridges, $audit_table ) as $table ) {
		$exists[] = $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}
	if ( ! in_array( false, $exists, true )
		&& \ChillyLean\CheckoutBookingBridge::SCHEMA_VERSION === (int) get_option( 'chilly_checkout_bridge_schema_version', 0 ) ) {
		return;
	}
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$sql = \ChillyLean\CheckoutBookingBridge::createSql( $bridges, $audit_table, $wpdb->get_charset_collate() );
	if ( 2 !== count( $sql ) ) { return; }
	foreach ( $sql as $statement ) {
		dbDelta( $statement );
	}
	$ok = true;
	foreach ( array( $bridges, $audit_table ) as $table ) {
		$ok = $ok && $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}
	if ( $ok ) {
		update_option( 'chilly_checkout_bridge_schema_version', \ChillyLean\CheckoutBookingBridge::SCHEMA_VERSION );
	}
}
add_action( 'plugins_loaded', 'chilly_checkout_bridge_migrate', 10 );

/**
 * Append one audit row. Audit is insert-only: no update or
 * delete path exists, and only allowlisted fields are
 * stored: order id, product id, quantity, derived unit
 * price, total, booking id and actor. Returns false when
 * the row did not land, so callers fail closed instead of
 * acting unaudited.
 *
 * @param array{bridge_id:int,order_id:int,product_id:int,quantity:int,unit_price_cents:int,total_cents:int,booking_id:int,wallet_user_id:int,actor_user_id:int,action:string,event:string,reason:string} $row Audit fields.
 */
function chilly_checkout_bridge_audit( array $row ): bool {
	global $wpdb;
	list( $bridges, $audit_table ) = chilly_checkout_bridge_tables();
	unset( $bridges );
	$inserted = $wpdb->query(
		$wpdb->prepare(
			"INSERT INTO $audit_table (bridge_id, order_id, product_id, quantity, unit_price_cents, total_cents, booking_id, wallet_user_id, actor_user_id, action, event, reason) VALUES (%d, %d, %d, %d, %d, %d, %d, %d, %d, %s, %s, %s)",
			$row['bridge_id'],
			$row['order_id'],
			$row['product_id'],
			$row['quantity'],
			$row['unit_price_cents'],
			$row['total_cents'],
			$row['booking_id'],
			$row['wallet_user_id'],
			$row['actor_user_id'],
			$row['action'],
			$row['event'],
			$row['reason']
		)
	);
	return 1 === (int) $inserted;
}

/**
 * Build one allowlisted bridge result. Every return path
 * goes through the core public view, so secret, cost and
 * activation fields cannot reach any caller surface.
 *
 * @return array{state:string,action:string,order_id:int,product_id:int,quantity:int,unit_price_cents:int,total_cents:int,booking_id:int,booking_state:string,reason:string}
 */
function chilly_checkout_bridge_result( string $state, string $action, int $order_id, int $product_id, int $quantity, int $unit_price_cents, int $total_cents, int $booking_id, string $booking_state, string $reason ): array {
	require_once __DIR__ . '/src/CheckoutBookingBridge.php';
	return \ChillyLean\CheckoutBookingBridge::publicView(
		array(
			'state'            => $state,
			'action'           => $action,
			'order_id'         => $order_id,
			'product_id'       => $product_id,
			'quantity'         => $quantity,
			'unit_price_cents' => $unit_price_cents,
			'total_cents'      => $total_cents,
			'booking_id'       => $booking_id,
			'booking_state'    => $booking_state,
			'reason'           => $reason,
		)
	);
}

/**
 * Audit one refused outcome and build its result. A
 * refusal creates no bridge row, no booking, no hold and
 * no journal entry.
 *
 * @return array{state:string,action:string,order_id:int,product_id:int,quantity:int,unit_price_cents:int,total_cents:int,booking_id:int,booking_state:string,reason:string}
 */
function chilly_checkout_bridge_reject( string $state, string $action, int $order_id, int $product_id, int $quantity, int $unit_price_cents, int $total_cents, int $booking_id, int $wallet_user_id, int $actor_user_id, string $reason ): array {
	$audited = chilly_checkout_bridge_audit(
		array(
			'bridge_id'        => 0,
			'order_id'         => $order_id,
			'product_id'       => $product_id,
			'quantity'         => $quantity,
			'unit_price_cents' => $unit_price_cents,
			'total_cents'      => $total_cents,
			'booking_id'       => $booking_id,
			'wallet_user_id'   => $wallet_user_id,
			'actor_user_id'    => $actor_user_id,
			'action'           => $action,
			'event'            => $state,
			'reason'           => $reason,
		)
	);
	return chilly_checkout_bridge_result( $audited ? $state : 'failed', $action, $order_id, $product_id, $quantity, $unit_price_cents, $total_cents, $booking_id, '', $reason );
}

/**
 * Read the product snapshot from the real WooCommerce
 * product at bridge time: post status, stored price and
 * currency. Nothing is cached from an earlier read, and
 * no catalogue fact beyond the snapshot reaches the core.
 * Returns null only when the product does not exist.
 *
 * @return array{product_id:int,status:string,currency:string,price_cents:?int}|null
 */
function chilly_checkout_bridge_product_snapshot( int $product_id ): ?array {
	require_once __DIR__ . '/src/CheckoutBookingBridge.php';
	$status = get_post_status( $product_id );
	if ( false === $status ) {
		return null;
	}
	$price = null;
	// WooCommerce is only safe to ask after woocommerce_init:
	// this snapshot also runs from the plugins_loaded proof,
	// before WooCommerce has registered its post types and
	// taxonomies, and WooCommerce itself flags a wc_get_product
	// call there as incorrect. Before init the stored _price
	// meta is the snapshot source; it is the same value
	// WC_Product::get_price() reads for a simple product.
	if ( function_exists( 'wc_get_product' ) && did_action( 'woocommerce_init' ) ) {
		$product = wc_get_product( $product_id );
		if ( $product ) {
			$price = $product->get_price();
		}
	}
	if ( null === $price || '' === $price ) {
		$price = get_post_meta( $product_id, '_price', true );
	}
	$currency = get_post_meta( $product_id, '_chilly_currency', true );
	if ( ! is_string( $currency ) || '' === $currency ) {
		$currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '';
	}
	return array(
		'product_id'  => $product_id,
		'status'      => (string) $status,
		'currency'    => $currency,
		'price_cents' => \ChillyLean\CheckoutBookingBridge::priceCentsFromDecimal( $price ),
	);
}

/** Read one Story 157 booking row, or null when unknown. */
function chilly_checkout_bridge_booking( int $booking_id ): ?object {
	global $wpdb;
	list( $inventory, $bookings, $claims, $audit_table ) = chilly_order_booking_tables();
	unset( $inventory, $claims, $audit_table );
	return $wpdb->get_row( $wpdb->prepare( "SELECT wallet_user_id, product_id, quantity, amount_cents, currency, state FROM $bookings WHERE id = %d", $booking_id ) );
}

/**
 * Audit one duplicate replay and return the first booking
 * unchanged. No second hold, journal or debit is created.
 *
 * @param object $row First bridge row for the order.
 * @return array{state:string,action:string,order_id:int,product_id:int,quantity:int,unit_price_cents:int,total_cents:int,booking_id:int,booking_state:string,reason:string}
 */
function chilly_checkout_bridge_duplicate( object $row, int $actor_user_id ): array {
	$booking       = chilly_checkout_bridge_booking( (int) $row->booking_id );
	$booking_state = null === $booking ? '' : (string) $booking->state;
	$audited       = chilly_checkout_bridge_audit(
		array(
			'bridge_id'        => (int) $row->id,
			'order_id'         => (int) $row->order_id,
			'product_id'       => (int) $row->product_id,
			'quantity'         => (int) $row->quantity,
			'unit_price_cents' => (int) $row->unit_price_cents,
			'total_cents'      => (int) $row->total_cents,
			'booking_id'       => (int) $row->booking_id,
			'wallet_user_id'   => (int) $row->wallet_user_id,
			'actor_user_id'    => $actor_user_id,
			'action'           => 'hold',
			'event'            => 'duplicate',
			'reason'           => '',
		)
	);
	return chilly_checkout_bridge_result( $audited ? 'duplicate' : 'failed', 'hold', (int) $row->order_id, (int) $row->product_id, (int) $row->quantity, (int) $row->unit_price_cents, (int) $row->total_cents, (int) $row->booking_id, $booking_state, '' );
}

/**
 * Recover one claimed-but-not-applied bridge row, Story
 * 165 crash-retry pattern. An earlier run claimed the row
 * and then died either before the Story 157 reserve ran
 * or after the reserve succeeded but before this row was
 * marked applied. The Story 157 reserve is idempotent
 * under the deterministic bridge key, so re-driving it
 * returns the first booking (applied the first time,
 * duplicate after a crash-after-reserve) and never
 * creates a second hold, journal or debit. The row is
 * then finalised as applied under a claimed-state guard;
 * if a racing winner finalised it first, its applied row
 * is served instead. A reserve that genuinely fails
 * marks the claimed row failed, exactly as a first
 * attempt would, and refuses as booking_failed.
 *
 * @param object $row Claimed bridge row for the order.
 * @param array<string,mixed> $actor Actor from the service boundary.
 * @return array{state:string,action:string,order_id:int,product_id:int,quantity:int,unit_price_cents:int,total_cents:int,booking_id:int,booking_state:string,reason:string}
 */
function chilly_checkout_bridge_recover( object $row, array $actor, string $action ): array {
	require_once __DIR__ . '/src/CheckoutBookingBridge.php';
	global $wpdb;
	list( $bridges, $audit_table ) = chilly_checkout_bridge_tables();
	unset( $audit_table );
	$actor_id = isset( $actor['id'] ) && is_int( $actor['id'] ) ? $actor['id'] : 0;
	$reserve  = chilly_order_booking_apply(
		array(
			'operation'       => 'reserve',
			'wallet_user_id'  => (int) $row->wallet_user_id,
			'product_id'      => (int) $row->product_id,
			'quantity'        => (int) $row->quantity,
			'amount_cents'    => (int) $row->total_cents,
			'currency'        => 'USD',
			'idempotency_key' => \ChillyLean\CheckoutBookingBridge::bridgeKey( (int) $row->order_id ),
			'booking_id'      => 0,
		),
		$actor
	);
	$booking_id = (int) $reserve['booking_id'];
	if ( $booking_id <= 0 || ! in_array( (string) $reserve['state'], array( 'applied', 'duplicate' ), true ) ) {
		$wpdb->query( $wpdb->prepare( "UPDATE $bridges SET state = 'failed', updated_at = CURRENT_TIMESTAMP WHERE id = %d AND state = 'claimed'", (int) $row->id ) );
		return chilly_checkout_bridge_reject( 'failed', $action, (int) $row->order_id, (int) $row->product_id, (int) $row->quantity, (int) $row->unit_price_cents, (int) $row->total_cents, 0, (int) $row->wallet_user_id, $actor_id, 'booking_failed' );
	}
	$updated = $wpdb->query( $wpdb->prepare( "UPDATE $bridges SET booking_id = %d, state = 'applied', updated_at = CURRENT_TIMESTAMP WHERE id = %d AND state = 'claimed'", $booking_id, (int) $row->id ) );
	if ( 1 !== (int) $updated ) {
		// A racing winner finalised the row first; serve
		// its applied row when it names the same booking.
		$fresh = $wpdb->get_row( $wpdb->prepare( "SELECT id, order_id, booking_id, wallet_user_id, product_id, quantity, unit_price_cents, total_cents, payload_hash, state FROM $bridges WHERE id = %d", (int) $row->id ) );
		if ( null === $fresh || 'applied' !== (string) $fresh->state || $booking_id !== (int) $fresh->booking_id ) {
			return chilly_checkout_bridge_reject( 'failed', $action, (int) $row->order_id, (int) $row->product_id, (int) $row->quantity, (int) $row->unit_price_cents, (int) $row->total_cents, 0, (int) $row->wallet_user_id, $actor_id, 'claim_failed' );
		}
		$row = $fresh;
	} else {
		$row = (object) array(
			'id'               => (int) $row->id,
			'order_id'         => (int) $row->order_id,
			'booking_id'       => $booking_id,
			'wallet_user_id'   => (int) $row->wallet_user_id,
			'product_id'       => (int) $row->product_id,
			'quantity'         => (int) $row->quantity,
			'unit_price_cents' => (int) $row->unit_price_cents,
			'total_cents'      => (int) $row->total_cents,
		);
	}
	$audited = chilly_checkout_bridge_audit(
		array(
			'bridge_id'        => (int) $row->id,
			'order_id'         => (int) $row->order_id,
			'product_id'       => (int) $row->product_id,
			'quantity'         => (int) $row->quantity,
			'unit_price_cents' => (int) $row->unit_price_cents,
			'total_cents'      => (int) $row->total_cents,
			'booking_id'       => $booking_id,
			'wallet_user_id'   => (int) $row->wallet_user_id,
			'actor_user_id'    => $actor_id,
			'action'           => 'hold',
			'event'            => 'applied',
			'reason'           => '',
		)
	);
	if ( ! $audited ) {
		return chilly_checkout_bridge_result( 'failed', 'hold', (int) $row->order_id, (int) $row->product_id, (int) $row->quantity, (int) $row->unit_price_cents, (int) $row->total_cents, $booking_id, 'reserved', 'audit_failed' );
	}
	return match ( $action ) {
		'hold' => chilly_checkout_bridge_result( 'applied', 'hold', (int) $row->order_id, (int) $row->product_id, (int) $row->quantity, (int) $row->unit_price_cents, (int) $row->total_cents, $booking_id, 'reserved', '' ),
		'capture' => chilly_checkout_bridge_capture( $row, $actor ),
		'cancel' => chilly_checkout_bridge_refund_cancel( $row, $actor, 'cancel' ),
		'refund' => chilly_checkout_bridge_refund_cancel( $row, $actor, 'refund' ),
		default => chilly_checkout_bridge_reject( 'invalid', $action, (int) $row->order_id, (int) $row->product_id, (int) $row->quantity, (int) $row->unit_price_cents, (int) $row->total_cents, $booking_id, (int) $row->wallet_user_id, $actor_id, 'invalid_request' ),
	};
}

/**
 * Capture the bridged booking through Story 157 under the
 * deterministic per-order capture key. A replay of the
 * capture returns the booking service duplicate and moves
 * nothing again.
 *
 * @param object $row Applied bridge row for the order.
 * @param array<string,mixed> $actor Actor from the service boundary.
 * @return array{state:string,action:string,order_id:int,product_id:int,quantity:int,unit_price_cents:int,total_cents:int,booking_id:int,booking_state:string,reason:string}
 */
function chilly_checkout_bridge_capture( object $row, array $actor ): array {
	require_once __DIR__ . '/src/CheckoutBookingBridge.php';
	$actor_id = isset( $actor['id'] ) && is_int( $actor['id'] ) ? $actor['id'] : 0;
	$result   = chilly_order_booking_apply(
		array(
			'operation'       => 'capture',
			'wallet_user_id'  => (int) $row->wallet_user_id,
			'product_id'      => 0,
			'quantity'        => 0,
			'amount_cents'    => 0,
			'currency'        => 'USD',
			'idempotency_key' => \ChillyLean\CheckoutBookingBridge::captureKey( (int) $row->order_id ),
			'booking_id'      => (int) $row->booking_id,
		),
		$actor
	);
	$state = (string) $result['state'];
	if ( 'applied' !== $state && 'duplicate' !== $state ) {
		$booking = chilly_checkout_bridge_booking( (int) $row->booking_id );
		chilly_checkout_bridge_audit(
			array(
				'bridge_id'        => (int) $row->id,
				'order_id'         => (int) $row->order_id,
				'product_id'       => (int) $row->product_id,
				'quantity'         => (int) $row->quantity,
				'unit_price_cents' => (int) $row->unit_price_cents,
				'total_cents'      => (int) $row->total_cents,
				'booking_id'       => (int) $row->booking_id,
				'wallet_user_id'   => (int) $row->wallet_user_id,
				'actor_user_id'    => $actor_id,
				'action'           => 'capture',
				'event'            => $state,
				'reason'           => 'capture_failed',
			)
		);
		return chilly_checkout_bridge_result( $state, 'capture', (int) $row->order_id, (int) $row->product_id, (int) $row->quantity, (int) $row->unit_price_cents, (int) $row->total_cents, (int) $row->booking_id, null === $booking ? '' : (string) $booking->state, 'capture_failed' );
	}
	$audited = chilly_checkout_bridge_audit(
		array(
			'bridge_id'        => (int) $row->id,
			'order_id'         => (int) $row->order_id,
			'product_id'       => (int) $row->product_id,
			'quantity'         => (int) $row->quantity,
			'unit_price_cents' => (int) $row->unit_price_cents,
			'total_cents'      => (int) $row->total_cents,
			'booking_id'       => (int) $row->booking_id,
			'wallet_user_id'   => (int) $row->wallet_user_id,
			'actor_user_id'    => $actor_id,
			'action'           => 'capture',
			'event'            => $state,
			'reason'           => '',
		)
	);
	return chilly_checkout_bridge_result( $audited ? $state : 'failed', 'capture', (int) $row->order_id, (int) $row->product_id, (int) $row->quantity, (int) $row->unit_price_cents, (int) $row->total_cents, (int) $row->booking_id, 'captured', '' );
}

/**
 * Run one Story 165 action (cancel or refund) for the
 * bridged booking under the deterministic per-order key,
 * for the exact booking amount read from the booking row.
 * The Story 165 result state and reason pass through
 * unchanged, so a cancel after capture keeps the Story
 * 165 refusal shape and a refund of a reserved booking is
 * refused as not captured. No balance or journal is
 * written here.
 *
 * @param object $row Applied bridge row for the order.
 * @param array<string,mixed> $actor Actor from the service boundary.
 * @return array{state:string,action:string,order_id:int,product_id:int,quantity:int,unit_price_cents:int,total_cents:int,booking_id:int,booking_state:string,reason:string}
 */
function chilly_checkout_bridge_refund_cancel( object $row, array $actor, string $action ): array {
	require_once __DIR__ . '/src/CheckoutBookingBridge.php';
	$actor_id = isset( $actor['id'] ) && is_int( $actor['id'] ) ? $actor['id'] : 0;
	$booking  = chilly_checkout_bridge_booking( (int) $row->booking_id );
	if ( null === $booking ) {
		return chilly_checkout_bridge_reject( 'failed', $action, (int) $row->order_id, (int) $row->product_id, (int) $row->quantity, (int) $row->unit_price_cents, (int) $row->total_cents, (int) $row->booking_id, (int) $row->wallet_user_id, $actor_id, 'booking_not_found' );
	}
	$operation = 'cancel' === $action ? 'cancel' : 'refund';
	$key       = 'cancel' === $action
		? \ChillyLean\CheckoutBookingBridge::cancelKey( (int) $row->order_id )
		: \ChillyLean\CheckoutBookingBridge::refundKey( (int) $row->order_id );
	$result    = chilly_refund_cancel_apply(
		array(
			'operation'       => $operation,
			'booking_id'      => (int) $row->booking_id,
			'wallet_user_id'  => (int) $row->wallet_user_id,
			'amount_cents'    => (int) $booking->amount_cents,
			'currency'        => 'USD',
			'idempotency_key' => $key,
		),
		$actor
	);
	$state  = (string) $result['state'];
	$reason = (string) $result['reason'];
	$event  = in_array( $state, array( 'applied', 'duplicate', 'refused', 'forbidden', 'invalid', 'mismatch', 'overflow', 'failed' ), true ) ? $state : 'failed';
	$audited = chilly_checkout_bridge_audit(
		array(
			'bridge_id'        => (int) $row->id,
			'order_id'         => (int) $row->order_id,
			'product_id'       => (int) $row->product_id,
			'quantity'         => (int) $row->quantity,
			'unit_price_cents' => (int) $row->unit_price_cents,
			'total_cents'      => (int) $row->total_cents,
			'booking_id'       => (int) $row->booking_id,
			'wallet_user_id'   => (int) $row->wallet_user_id,
			'actor_user_id'    => $actor_id,
			'action'           => $action,
			'event'            => $event,
			'reason'           => $reason,
		)
	);
	$booking_state = '';
	if ( 'applied' === $state || 'duplicate' === $state ) {
		$booking_state = 'cancel' === $action ? 'cancelled' : 'refunded';
	}
	return chilly_checkout_bridge_result( $audited ? $state : 'failed', $action, (int) $row->order_id, (int) $row->product_id, (int) $row->quantity, (int) $row->unit_price_cents, (int) $row->total_cents, (int) $row->booking_id, $booking_state, $reason );
}

/**
 * Apply one checkout-to-booking bridge request, internal
 * code only.
 *
 * Request keys: order_id, wallet_user_id, product_id,
 * quantity, order_total_cents, order_currency, order_state.
 * Actor keys: id, roles, can_manage. The wallet is the
 * order owner: guest and customer orders bind to that
 * owner only, and the actor must be that owner or an
 * administrator. One bridge row per order is claimed
 * before the Story 157 reserve runs under the
 * deterministic bridge key, so a replay returns the first
 * booking and never creates a second hold.
 *
 * @param array<string,mixed> $request Untrusted request, shape enforced here.
 * @param array<string,mixed> $actor Actor from the service boundary.
 * @return array{state:string,action:string,order_id:int,product_id:int,quantity:int,unit_price_cents:int,total_cents:int,booking_id:int,booking_state:string,reason:string}
 */
function chilly_checkout_bridge_apply( array $request, array $actor ): array {
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) {
		return chilly_checkout_bridge_result( 'failed', '', 0, 0, 0, 0, 0, 0, '', 'host_not_allowed' );
	}
	require_once __DIR__ . '/src/CheckoutBookingBridge.php';
	$raw_order    = $request['order_id'] ?? null;
	$raw_wallet   = $request['wallet_user_id'] ?? null;
	$raw_product  = $request['product_id'] ?? null;
	$raw_quantity = $request['quantity'] ?? null;
	$raw_total    = $request['order_total_cents'] ?? null;
	$raw_currency = $request['order_currency'] ?? null;
	$raw_state    = $request['order_state'] ?? null;
	$actor_id     = isset( $actor['id'] ) && is_int( $actor['id'] ) ? $actor['id'] : 0;
	$audit_order  = is_int( $raw_order ) && $raw_order > 0 ? $raw_order : 0;
	$audit_wallet = is_int( $raw_wallet ) && $raw_wallet > 0 ? $raw_wallet : 0;
	$audit_product = is_int( $raw_product ) && $raw_product > 0 ? $raw_product : 0;
	$audit_qty    = is_int( $raw_quantity ) ? $raw_quantity : 0;
	$audit_total  = is_int( $raw_total ) ? $raw_total : 0;
	$audit_action = is_string( $raw_state ) ? \ChillyLean\CheckoutBookingBridge::actionForState( $raw_state ) : '';
	$valid        = \ChillyLean\CheckoutBookingBridge::validateRequest( $raw_order, $raw_wallet, $raw_product, $raw_quantity, $raw_total, $raw_currency, $raw_state );
	if ( ! $valid->isOk() ) {
		$state = in_array( $valid->error(), array( 'amount overflow', 'quantity overflow' ), true ) ? 'overflow' : 'invalid';
		return chilly_checkout_bridge_reject( $state, $audit_action, $audit_order, $audit_product, $audit_qty, 0, $audit_total, 0, $audit_wallet, $actor_id, 'invalid_request' );
	}
	$clean          = $valid->value();
	$order_id       = (int) $clean['order_id'];
	$wallet_user_id = (int) $clean['wallet_user_id'];
	$product_id     = (int) $clean['product_id'];
	$quantity       = (int) $clean['quantity'];
	$order_total    = (int) $clean['order_total_cents'];
	$action         = \ChillyLean\CheckoutBookingBridge::actionForState( (string) $clean['order_state'] );
	if ( ! \ChillyLean\CheckoutBookingBridge::authorize( $actor['id'] ?? null, $actor['roles'] ?? null, $actor['can_manage'] ?? null, $wallet_user_id ) ) {
		return chilly_checkout_bridge_reject( 'forbidden', $action, $order_id, $product_id, $quantity, 0, $order_total, 0, $wallet_user_id, $actor_id, 'wrong_owner' );
	}
	$hash = \ChillyLean\CheckoutBookingBridge::payloadHash( $clean, $actor_id );
	global $wpdb;
	list( $bridges, $audit_table ) = chilly_checkout_bridge_tables();
	unset( $audit_table );
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, order_id, booking_id, wallet_user_id, product_id, quantity, unit_price_cents, total_cents, payload_hash, state FROM $bridges WHERE order_id = %d", $order_id ) );
	if ( null !== $row ) {
		$decision = \ChillyLean\CheckoutBookingBridge::replayAction( (string) $row->state, (string) $row->payload_hash, $hash );
		if ( 'mismatch' === $decision ) {
			return chilly_checkout_bridge_reject( 'mismatch', $action, $order_id, (int) $row->product_id, (int) $row->quantity, (int) $row->unit_price_cents, (int) $row->total_cents, (int) $row->booking_id, $wallet_user_id, $actor_id, 'payload_mismatch' );
		}
		if ( 'recover' === $decision ) {
			// Claimed but never finalised: an earlier run
			// died around the reserve. Re-drive the
			// deterministic Story 157 key and finalise the
			// row instead of bricking the order.
			return chilly_checkout_bridge_recover( $row, $actor, $action );
		}
		if ( 'duplicate' !== $decision ) {
			return chilly_checkout_bridge_reject( 'failed', $action, $order_id, (int) $row->product_id, (int) $row->quantity, (int) $row->unit_price_cents, (int) $row->total_cents, (int) $row->booking_id, $wallet_user_id, $actor_id, 'claim_not_applied' );
		}
		return match ( $action ) {
			'hold' => chilly_checkout_bridge_duplicate( $row, $actor_id ),
			'capture' => chilly_checkout_bridge_capture( $row, $actor ),
			'cancel' => chilly_checkout_bridge_refund_cancel( $row, $actor, 'cancel' ),
			'refund' => chilly_checkout_bridge_refund_cancel( $row, $actor, 'refund' ),
			default => chilly_checkout_bridge_reject( 'invalid', $action, $order_id, $product_id, $quantity, 0, $order_total, 0, $wallet_user_id, $actor_id, 'invalid_request' ),
		};
	}
	if ( 'cancel' === $action || 'refund' === $action ) {
		// No booking exists for this order, so there is
		// nothing to cancel or refund through Story 165.
		return chilly_checkout_bridge_reject( 'invalid', $action, $order_id, $product_id, $quantity, 0, $order_total, 0, $wallet_user_id, $actor_id, 'booking_not_found' );
	}
	$snapshot = chilly_checkout_bridge_product_snapshot( $product_id );
	if ( null === $snapshot ) {
		return chilly_checkout_bridge_reject( 'refused', $action, $order_id, $product_id, $quantity, 0, $order_total, 0, $wallet_user_id, $actor_id, 'product_not_found' );
	}
	$product = \ChillyLean\CheckoutBookingBridge::validateProductSnapshot( $snapshot );
	if ( ! $product->isOk() ) {
		$error  = (string) $product->error();
		$state  = 'product_not_published' === $error ? 'refused' : ( 'amount overflow' === $error ? 'overflow' : 'invalid' );
		$reason = str_replace( ' ', '_', $error );
		return chilly_checkout_bridge_reject( $state, $action, $order_id, $product_id, $quantity, 0, $order_total, 0, $wallet_user_id, $actor_id, $reason );
	}
	$unit_price = (int) $product->value()['price_cents'];
	$total      = \ChillyLean\CheckoutBookingBridge::totalFor( $unit_price, $quantity );
	if ( ! $total->isOk() ) {
		return chilly_checkout_bridge_reject( 'overflow', $action, $order_id, $product_id, $quantity, $unit_price, $order_total, 0, $wallet_user_id, $actor_id, 'amount_overflow' );
	}
	$total_cents = (int) $total->value();
	if ( $total_cents !== $order_total ) {
		return chilly_checkout_bridge_reject( 'mismatch', $action, $order_id, $product_id, $quantity, $unit_price, $total_cents, 0, $wallet_user_id, $actor_id, 'total_mismatch' );
	}
	$claimed = $wpdb->query(
		$wpdb->prepare(
			"INSERT INTO $bridges (order_id, booking_id, wallet_user_id, product_id, quantity, unit_price_cents, total_cents, currency, payload_hash, state) VALUES (%d, 0, %d, %d, %d, %d, %d, 'USD', %s, 'claimed')",
			$order_id,
			$wallet_user_id,
			$product_id,
			$quantity,
			$unit_price,
			$total_cents,
			$hash
		)
	);
	if ( 1 !== (int) $claimed ) {
		// A racing checkout claimed the order first. The
		// core replay decision governs its row: applied
		// returns the first booking, claimed recovers it
		// by re-driving the deterministic reserve key (the
		// winner may still be between claim and finalise),
		// a different payload is a mismatch, anything else
		// fails closed.
		$row      = $wpdb->get_row( $wpdb->prepare( "SELECT id, order_id, booking_id, wallet_user_id, product_id, quantity, unit_price_cents, total_cents, payload_hash, state FROM $bridges WHERE order_id = %d", $order_id ) );
		$decision = null === $row ? 'refuse' : \ChillyLean\CheckoutBookingBridge::replayAction( (string) $row->state, (string) $row->payload_hash, $hash );
		if ( null !== $row && 'duplicate' === $decision ) {
			return chilly_checkout_bridge_duplicate( $row, $actor_id );
		}
		if ( null !== $row && 'recover' === $decision ) {
			return chilly_checkout_bridge_recover( $row, $actor, $action );
		}
		if ( null !== $row && 'mismatch' === $decision ) {
			return chilly_checkout_bridge_reject( 'mismatch', $action, $order_id, (int) $row->product_id, (int) $row->quantity, (int) $row->unit_price_cents, (int) $row->total_cents, (int) $row->booking_id, $wallet_user_id, $actor_id, 'payload_mismatch' );
		}
		return chilly_checkout_bridge_reject( 'failed', $action, $order_id, $product_id, $quantity, $unit_price, $total_cents, 0, $wallet_user_id, $actor_id, 'claim_failed' );
	}
	$bridge_id = (int) $wpdb->insert_id;
	$reserve   = chilly_order_booking_apply(
		array(
			'operation'       => 'reserve',
			'wallet_user_id'  => $wallet_user_id,
			'product_id'      => $product_id,
			'quantity'        => $quantity,
			'amount_cents'    => $total_cents,
			'currency'        => 'USD',
			'idempotency_key' => \ChillyLean\CheckoutBookingBridge::bridgeKey( $order_id ),
			'booking_id'      => 0,
		),
		$actor
	);
	$booking_id = (int) $reserve['booking_id'];
	if ( $booking_id <= 0 || ! in_array( (string) $reserve['state'], array( 'applied', 'duplicate' ), true ) ) {
		$wpdb->query( $wpdb->prepare( "UPDATE $bridges SET state = 'failed', updated_at = CURRENT_TIMESTAMP WHERE id = %d", $bridge_id ) );
		return chilly_checkout_bridge_reject( 'failed', $action, $order_id, $product_id, $quantity, $unit_price, $total_cents, 0, $wallet_user_id, $actor_id, 'booking_failed' );
	}
	$wpdb->query( $wpdb->prepare( "UPDATE $bridges SET booking_id = %d, state = 'applied', updated_at = CURRENT_TIMESTAMP WHERE id = %d", $booking_id, $bridge_id ) );
	$audited = chilly_checkout_bridge_audit(
		array(
			'bridge_id'        => $bridge_id,
			'order_id'         => $order_id,
			'product_id'       => $product_id,
			'quantity'         => $quantity,
			'unit_price_cents' => $unit_price,
			'total_cents'      => $total_cents,
			'booking_id'       => $booking_id,
			'wallet_user_id'   => $wallet_user_id,
			'actor_user_id'    => $actor_id,
			'action'           => 'hold',
			'event'            => 'applied',
			'reason'           => '',
		)
	);
	if ( ! $audited ) {
		return chilly_checkout_bridge_result( 'failed', 'hold', $order_id, $product_id, $quantity, $unit_price, $total_cents, $booking_id, 'reserved', 'audit_failed' );
	}
	if ( 'hold' === $action ) {
		return chilly_checkout_bridge_result( 'applied', 'hold', $order_id, $product_id, $quantity, $unit_price, $total_cents, $booking_id, 'reserved', '' );
	}
	$row = (object) array(
		'id'               => $bridge_id,
		'order_id'         => $order_id,
		'booking_id'       => $booking_id,
		'wallet_user_id'   => $wallet_user_id,
		'product_id'       => $product_id,
		'quantity'         => $quantity,
		'unit_price_cents' => $unit_price,
		'total_cents'      => $total_cents,
	);
	return chilly_checkout_bridge_capture( $row, $actor );
}

/**
 * WordPress boundary: the actor comes from the current
 * user and capability, never from request data.
 *
 * @param array<string,mixed> $request Untrusted request, shape enforced by apply.
 * @return array{state:string,action:string,order_id:int,product_id:int,quantity:int,unit_price_cents:int,total_cents:int,booking_id:int,booking_state:string,reason:string}
 */
function chilly_checkout_bridge_apply_current_user( array $request ): array {
	$user  = wp_get_current_user();
	$actor = array(
		'id'         => (int) $user->ID,
		'roles'      => $user->roles,
		'can_manage' => current_user_can( 'manage_options' ),
	);
	return chilly_checkout_bridge_apply( $request, $actor );
}

/**
 * Story 166 proof, once, test2 only, throwaway wallet
 * 999040 and throwaway proof products created for this
 * proof. Hold from a published product, duplicate replay,
 * paid-fixture capture, cancelled-after-capture refusal,
 * cancel of a reserved booking, refund of a captured
 * booking, draft product, over-cap quantity, total
 * mismatch, non-USD product and order refusals, wrong
 * owner refusal, money conservation across wallet, journal
 * and old ledger, no provisioning attempt created by the
 * bridge, secret, cost and activation redaction, migration
 * repeat and downgrade shadow drop. Dry-run records only:
 * no real payment, provisioning or supplier call.
 */
function chilly_checkout_bridge_proof(): void {
	if ( get_option( 'chilly_checkout_bridge_proof_v1' ) ) { return; }
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) { return; }
	try {
		chilly_checkout_bridge_proof_run();
	} catch ( \Throwable $error ) {
		unset( $error );
		// A proof failure must never fatal a request: the
		// proof runs on plugins_loaded, so an uncaught
		// Throwable would repeat on every uncached request
		// and take the whole site down (the Story 166
		// deploy defect). Record a failed proof instead:
		// the marker and smoke show fail values and the
		// story stays not Done, but the site stays up.
		update_option(
			'chilly_checkout_bridge_proof_v1',
			array(
				'held'         => 0,
				'captured'     => 0,
				'cancelled'    => 0,
				'refunded'     => 0,
				'duplicate'    => 0,
				'recovered'    => 0,
				'refused'      => 0,
				'forbidden'    => 0,
				'invalid'      => 0,
				'mismatch'     => 0,
				'conservation' => 0,
				'noprovision'  => 0,
				'redacted'     => 0,
				'audit'        => 0,
				'migration'    => 0,
				'downgrade'    => 0,
				'schema'       => (int) get_option( 'chilly_checkout_bridge_schema_version', 0 ),
			)
		);
	}
}

/** Story 166 proof body; the wrapper above owns the failure guard. */
function chilly_checkout_bridge_proof_run(): void {
	require_once __DIR__ . '/src/CheckoutBookingBridge.php';
	global $wpdb;
	list( $bridges, $audit_table ) = chilly_checkout_bridge_tables();
	list( $attempts, $provisioning_audit ) = chilly_provisioning_worker_tables();
	unset( $provisioning_audit );
	list( $journals, $legs_table ) = chilly_ledger_journal_tables();
	unset( $journals );
	$user    = 999040;
	$admin   = array( 'id' => 999041, 'roles' => array( 'administrator' ), 'can_manage' => true );
	$owner   = array( 'id' => $user, 'roles' => array( 'chilly_reseller' ), 'can_manage' => false );
	$other   = array( 'id' => 999042, 'roles' => array( 'chilly_reseller' ), 'can_manage' => false );
	$product = wp_insert_post( array( 'post_type' => 'product', 'post_status' => 'publish', 'post_title' => 'Story 166 proof plan (staging)' ) );
	$draft   = wp_insert_post( array( 'post_type' => 'product', 'post_status' => 'draft', 'post_title' => 'Story 166 proof draft (staging)' ) );
	$eur     = wp_insert_post( array( 'post_type' => 'product', 'post_status' => 'publish', 'post_title' => 'Story 166 proof EUR plan (staging)' ) );
	if ( $product <= 0 || $draft <= 0 || $eur <= 0 ) {
		return;
	}
	foreach ( array( $product, $draft ) as $proof_product ) {
		update_post_meta( $proof_product, '_price', '10.00' );
		update_post_meta( $proof_product, '_chilly_currency', 'USD' );
	}
	update_post_meta( $eur, '_price', '10.00' );
	update_post_meta( $eur, '_chilly_currency', 'EUR' );
	$bridge = static function ( int $order_id, int $product_id, mixed $quantity, mixed $total, string $state, array $actor, string $currency = 'USD' ) use ( $user ): array {
		return chilly_checkout_bridge_apply(
			array(
				'order_id'          => $order_id,
				'wallet_user_id'    => $user,
				'product_id'        => $product_id,
				'quantity'          => $quantity,
				'order_total_cents' => $total,
				'order_currency'    => $currency,
				'order_state'       => $state,
			),
			$actor
		);
	};
	chilly_wallet_service_apply(
		array(
			'operation'            => 'credit',
			'wallet_user_id'       => $user,
			'amount_cents'         => 100000,
			'currency'             => 'USD',
			'idempotency_key'      => 'story166-proof-credit',
			'hold_id'              => 0,
			'reference_journal_id' => 0,
		),
		$admin
	);
	chilly_order_booking_apply(
		array(
			'operation'       => 'stock',
			'wallet_user_id'  => 0,
			'product_id'      => $product,
			'quantity'        => 20,
			'amount_cents'    => 0,
			'currency'        => 'USD',
			'idempotency_key' => 'story166-proof-stock',
			'booking_id'      => 0,
		),
		$admin
	);
	$hold_one     = $bridge( 7001, $product, 2, 2000, 'pending', $owner );
	$booking_one  = $hold_one['booking_id'];
	$hold_dup     = $bridge( 7001, $product, 2, 2000, 'pending', $owner );
	$capture_one  = $bridge( 7001, $product, 2, 2000, 'paid-fixture', $owner );
	$cancel_after = $bridge( 7001, $product, 2, 2000, 'cancelled', $owner );
	$hold_two     = $bridge( 7002, $product, 1, 1000, 'pending', $owner );
	$booking_two  = $hold_two['booking_id'];
	$cancel_two   = $bridge( 7002, $product, 1, 1000, 'cancelled', $owner );
	$hold_three   = $bridge( 7003, $product, 1, 1000, 'pending', $owner );
	$booking_three = $hold_three['booking_id'];
	$capture_three = $bridge( 7003, $product, 1, 1000, 'paid-fixture', $owner );
	$refund_three = $bridge( 7003, $product, 1, 1000, 'refunded', $owner );
	$draft_order  = $bridge( 7004, $draft, 1, 1000, 'pending', $owner );
	$over_cap     = $bridge( 7005, $product, 11, 11000, 'pending', $owner );
	$mismatch     = $bridge( 7006, $product, 1, 1999, 'pending', $owner );
	$non_usd      = $bridge( 7007, $eur, 1, 1000, 'pending', $owner );
	$wrong_owner  = $bridge( 7008, $product, 1, 1000, 'pending', $other );
	$hold_eight   = $bridge( 7008, $product, 1, 1000, 'pending', $owner );
	$booking_eight = $hold_eight['booking_id'];
	$order_eur    = $bridge( 7009, $product, 1, 1000, 'pending', $owner, 'EUR' );
	// Crash recovery, window one: a bridge row claimed for
	// order 7010, then the process died before the Story
	// 157 reserve ran (booking_id still 0). The replay
	// must re-drive the deterministic bridge key, finalise
	// the row and return the first booking, not refuse.
	$hash_ten = \ChillyLean\CheckoutBookingBridge::payloadHash(
		array(
			'order_id'          => 7010,
			'wallet_user_id'    => $user,
			'product_id'        => $product,
			'quantity'          => 1,
			'order_total_cents' => 1000,
			'order_currency'    => 'USD',
		),
		$user
	);
	$wpdb->query(
		$wpdb->prepare(
			"INSERT INTO $bridges (order_id, booking_id, wallet_user_id, product_id, quantity, unit_price_cents, total_cents, currency, payload_hash, state) VALUES (%d, 0, %d, %d, 1, 1000, 1000, 'USD', %s, 'claimed')",
			7010,
			$user,
			$product,
			$hash_ten
		)
	);
	$recovered_one   = $bridge( 7010, $product, 1, 1000, 'pending', $owner );
	$booking_ten     = $recovered_one['booking_id'];
	$cancel_ten      = $bridge( 7010, $product, 1, 1000, 'cancelled', $owner );
	// Crash recovery, window two: order 7011 was reserved
	// under the bridge key, then the process died before
	// the bridge row was marked applied. Rewinding the row
	// to claimed with booking_id 0 simulates that crash;
	// the replay must return the same first booking and
	// finalise the row, with no second hold.
	$hold_eleven     = $bridge( 7011, $product, 1, 1000, 'pending', $owner );
	$booking_eleven  = $hold_eleven['booking_id'];
	$wpdb->query( $wpdb->prepare( "UPDATE $bridges SET booking_id = 0, state = 'claimed' WHERE order_id = %d", 7011 ) );
	$recovered_two   = $bridge( 7011, $product, 1, 1000, 'pending', $owner );
	$cancel_eleven   = $bridge( 7011, $product, 1, 1000, 'cancelled', $owner );
	if ( min( $booking_one, $booking_two, $booking_three, $booking_eight, $booking_ten, $booking_eleven ) <= 0 ) {
		return;
	}
	$balance     = (int) $wpdb->get_var( $wpdb->prepare( "SELECT balance_cents FROM {$wpdb->prefix}chilly_wallets WHERE user_id = %d", $user ) );
	$journal_sum = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(cents),0) FROM $legs_table WHERE account = %s AND user_id = %d", 'wallet:user', $user ) );
	$old_sum     = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(cents),0) FROM {$wpdb->prefix}chilly_ledger WHERE user_id = %d", $user ) );
	$attempts_made = (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(*) FROM $attempts WHERE booking_id IN (%d, %d, %d, %d, %d, %d)",
			$booking_one,
			$booking_two,
			$booking_three,
			$booking_eight,
			$booking_ten,
			$booking_eleven
		)
	);
	$refused_rows = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $bridges WHERE order_id IN (7004, 7005, 7006, 7007, 7009)" );
	$audit_applied = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $audit_table WHERE event = 'applied' AND action = 'hold' AND order_id IN (7001, 7002, 7003, 7008)" );
	// Redaction proof: secret, cost and activation markers
	// and field names are absent from the stored bridge and
	// audit rows and from every returned result.
	$stored_bridges = $wpdb->get_results( "SELECT * FROM $bridges WHERE order_id IN (7001, 7002, 7003, 7008)", ARRAY_A );
	$stored_audit   = $wpdb->get_results( "SELECT * FROM $audit_table WHERE order_id IN (7001, 7002, 7003, 7008)", ARRAY_A );
	$surfaces       = (string) wp_json_encode( array( $stored_bridges, $stored_audit, $hold_one, $capture_one, $refund_three ) );
	$redacted       = 1;
	foreach ( array( 'syn-p1', 'syn-p2', 'syn-p3', 'syn-p4', 'secretKey', 'wholesaleCost', 'activationCode', 'activation_secret' ) as $needle ) {
		if ( false !== strpos( $surfaces, $needle ) ) {
			$redacted = 0;
		}
	}
	// Migration repeat changes nothing.
	$before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $audit_table" );
	chilly_checkout_bridge_migrate();
	chilly_checkout_bridge_migrate();
	$after        = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $audit_table" );
	$migration_ok = $before === $after
		&& \ChillyLean\CheckoutBookingBridge::SCHEMA_VERSION === (int) get_option( 'chilly_checkout_bridge_schema_version', 0 ) ? 1 : 0;
	// Downgrade proof on shadow tables from the same DDL.
	$shadow_bridges = $wpdb->prefix . 'chilly_checkout_bridges_shadow166';
	$shadow_audit   = $wpdb->prefix . 'chilly_checkout_bridge_audit_shadow166';
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	foreach ( \ChillyLean\CheckoutBookingBridge::dropSql( $shadow_bridges, $shadow_audit ) as $statement ) {
		$wpdb->query( $statement );
	}
	foreach ( \ChillyLean\CheckoutBookingBridge::createSql( $shadow_bridges, $shadow_audit, $wpdb->get_charset_collate() ) as $statement ) {
		dbDelta( $statement );
	}
	foreach ( \ChillyLean\CheckoutBookingBridge::dropSql( $shadow_bridges, $shadow_audit ) as $statement ) {
		$wpdb->query( $statement );
	}
	$shadow_gone  = null === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $shadow_bridges ) ) );
	$downgrade_ok = $shadow_gone ? 1 : 0;
	$held         = 'applied' === $hold_one['state'] && 'reserved' === $hold_one['booking_state']
		&& 1000 === $hold_one['unit_price_cents'] && 2000 === $hold_one['total_cents'] ? 1 : 0;
	$captured     = 'applied' === $capture_one['state'] && 'captured' === $capture_one['booking_state']
		&& 'applied' === $capture_three['state'] && 'captured' === $capture_three['booking_state'] ? 1 : 0;
	$cancelled    = 'applied' === $cancel_two['state'] && 'cancelled' === $cancel_two['booking_state'] ? 1 : 0;
	$refunded     = 'applied' === $refund_three['state'] && 'refunded' === $refund_three['booking_state'] ? 1 : 0;
	$duplicate    = 'duplicate' === $hold_dup['state'] && $hold_dup['booking_id'] === $booking_one ? 1 : 0;
	$recovered    = 'applied' === $recovered_one['state'] && $booking_ten > 0
		&& 'cancelled' === $cancel_ten['booking_state']
		&& $booking_eleven === $recovered_two['booking_id']
		&& in_array( $recovered_two['state'], array( 'applied', 'duplicate' ), true )
		&& 'cancelled' === $cancel_eleven['booking_state'] ? 1 : 0;
	$refused      = 0;
	foreach ( array( $cancel_after, $draft_order ) as $result ) {
		if ( 'refused' === $result['state'] ) {
			$refused++;
		}
	}
	$refused      = 2 === $refused && 'booking_captured' === $cancel_after['reason']
		&& 'product_not_published' === $draft_order['reason'] && 0 === $refused_rows ? 2 : 0;
	$forbidden    = 'forbidden' === $wrong_owner['state'] ? 1 : 0;
	$invalid      = 0;
	foreach ( array( $over_cap, $non_usd, $order_eur ) as $result ) {
		if ( 'invalid' === $result['state'] || 'overflow' === $result['state'] ) {
			$invalid++;
		}
	}
	$mismatch_ok  = 'mismatch' === $mismatch['state'] && 'total_mismatch' === $mismatch['reason'] ? 1 : 0;
	$conservation = ( 97000 === $balance && 97000 === $journal_sum && 97000 === $old_sum ) ? 1 : 0;
	$noprovision  = 0 === $attempts_made ? 1 : 0;
	$audit_ok     = 4 === $audit_applied ? 1 : 0;
	if ( 1 !== $held || 1 !== $captured || 1 !== $cancelled || 1 !== $refunded || 1 !== $duplicate || 1 !== $recovered
		|| 2 !== $refused || 1 !== $forbidden || 3 !== $invalid || 1 !== $mismatch_ok
		|| 1 !== $conservation || 1 !== $noprovision || 1 !== $redacted || 1 !== $audit_ok
		|| 1 !== $migration_ok || 1 !== $downgrade_ok ) {
		return;
	}
	update_option(
		'chilly_checkout_bridge_proof_v1',
		array(
			'held'         => $held,
			'captured'     => $captured,
			'cancelled'    => $cancelled,
			'refunded'     => $refunded,
			'duplicate'    => $duplicate,
			'recovered'   => $recovered,
			'refused'      => $refused,
			'forbidden'    => $forbidden,
			'invalid'      => $invalid,
			'mismatch'     => $mismatch_ok,
			'conservation' => $conservation,
			'noprovision'  => $noprovision,
			'redacted'     => $redacted,
			'audit'        => $audit_applied,
			'migration'    => $migration_ok,
			'downgrade'    => $downgrade_ok,
			'schema'       => (int) get_option( 'chilly_checkout_bridge_schema_version', 0 ),
		)
	);
}
add_action( 'plugins_loaded', 'chilly_checkout_bridge_proof', 30 );

/** Story 166 proof marker for smoke; unknown renders fail values. */
function chilly_checkout_bridge_marker(): void {
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) { return; }
	$p = get_option( 'chilly_checkout_bridge_proof_v1', array() );
	$g = static fn( string $k ): string => is_array( $p ) && isset( $p[ $k ] ) ? (string) (int) $p[ $k ] : 'unknown';
	echo '<p data-checkout-bridge-proof="1" data-held="' . esc_attr( $g( 'held' ) )
		. '" data-captured="' . esc_attr( $g( 'captured' ) )
		. '" data-cancelled="' . esc_attr( $g( 'cancelled' ) )
		. '" data-refunded="' . esc_attr( $g( 'refunded' ) )
		. '" data-duplicate="' . esc_attr( $g( 'duplicate' ) )
		. '" data-recovered="' . esc_attr( $g( 'recovered' ) )
		. '" data-refused="' . esc_attr( $g( 'refused' ) )
		. '" data-forbidden="' . esc_attr( $g( 'forbidden' ) )
		. '" data-invalid="' . esc_attr( $g( 'invalid' ) )
		. '" data-mismatch="' . esc_attr( $g( 'mismatch' ) )
		. '" data-conservation="' . esc_attr( $g( 'conservation' ) )
		. '" data-noprovision="' . esc_attr( $g( 'noprovision' ) )
		. '" data-redacted="' . esc_attr( $g( 'redacted' ) )
		. '" data-audit="' . esc_attr( $g( 'audit' ) )
		. '" data-migration="' . esc_attr( $g( 'migration' ) )
		. '" data-downgrade="' . esc_attr( $g( 'downgrade' ) )
		. '" data-schema="' . esc_attr( $g( 'schema' ) )
		. '" data-dry-run="1" hidden>checkout booking bridge proof</p>';
}
add_action( 'wp_footer', 'chilly_checkout_bridge_marker', 37 );

/**
 * Story 167: admin-only, read-only failed-work queue on the
 * Story 164 provisioning attempts, the Story 165 refund,
 * cancel and revoke actions and this story's own append-only
 * view audit table. The queue reads the source tables and
 * never writes to them; the only write is one audit row per
 * administrator view. No retry, requeue, refund, cancel or
 * any other action exists here, and there is no public
 * trigger: no REST route, no AJAX, no form. Test2 host only,
 * dry-run ON, no real payment, provisioning or supplier call.
 *
 * @return array{0:string,1:string,2:string} Attempts, actions and queue audit table names.
 */
function chilly_failed_queue_tables(): array {
	global $wpdb;
	list( $attempts, $provisioning_audit ) = chilly_provisioning_worker_tables();
	unset( $provisioning_audit );
	list( $actions, $refund_audit ) = chilly_refund_cancel_tables();
	unset( $refund_audit );
	return array(
		$attempts,
		$actions,
		$wpdb->prefix . 'chilly_failed_queue_audit',
	);
}

/** Versioned, idempotent migration; repeat loads change nothing. */
function chilly_failed_queue_migrate(): void {
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) { return; }
	require_once __DIR__ . '/src/AdminFailedQueue.php';
	global $wpdb;
	list( $attempts, $actions, $audit_table ) = chilly_failed_queue_tables();
	unset( $attempts, $actions );
	$exists = $audit_table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $audit_table ) ) );
	if ( $exists
		&& \ChillyLean\AdminFailedQueue::SCHEMA_VERSION === (int) get_option( 'chilly_failed_queue_schema_version', 0 ) ) {
		return;
	}
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$sql = \ChillyLean\AdminFailedQueue::createSql( $audit_table, $wpdb->get_charset_collate() );
	if ( 1 !== count( $sql ) ) { return; }
	foreach ( $sql as $statement ) {
		dbDelta( $statement );
	}
	if ( $audit_table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $audit_table ) ) ) ) {
		update_option( 'chilly_failed_queue_schema_version', \ChillyLean\AdminFailedQueue::SCHEMA_VERSION );
	}
}
add_action( 'plugins_loaded', 'chilly_failed_queue_migrate', 11 );

/**
 * Append one view audit row. Audit is insert-only: no update
 * or delete path exists, and only allowlisted fields are
 * stored: actor id, the filters used, the page viewed and
 * the total the view saw. Returns false when the row did
 * not land, so a view fails closed instead of going
 * unaudited.
 *
 * @param array{actor_user_id:int,filter_type:string,filter_status:string,page:int,per_page:int,total:int} $row Audit fields.
 */
function chilly_failed_queue_audit( array $row ): bool {
	global $wpdb;
	list( $attempts, $actions, $audit_table ) = chilly_failed_queue_tables();
	unset( $attempts, $actions );
	$inserted = $wpdb->query(
		$wpdb->prepare(
			"INSERT INTO $audit_table (actor_user_id, filter_type, filter_status, page, per_page, total) VALUES (%d, %s, %s, %d, %d, %d)",
			$row['actor_user_id'],
			$row['filter_type'],
			$row['filter_status'],
			$row['page'],
			$row['per_page'],
			$row['total']
		)
	);
	return 1 === (int) $inserted;
}

/**
 * Read the queue for one actor. Internal code only.
 *
 * Filter keys: type, status, page, per_page. Actor keys:
 * id, roles, can_manage. Only an administrator passes; the
 * owner of a row, a customer, a partner or reseller and an
 * anonymous actor are all forbidden and append no audit.
 * A successful view reads the Story 164 attempts in the
 * failed, dead-letter and retryable states and the Story
 * 165 actions in the refused and failed states, maps every
 * row through the allowlisted core item view, filters,
 * orders and paginates in the core, then appends exactly
 * one audit view row. The source tables are never written.
 * Reconciliation has no clean read in the Story 155 ledger,
 * so its count is reported unavailable and it contributes
 * no items, exactly as the core states.
 *
 * @param array<string,mixed> $filters Untrusted filters, shape enforced here.
 * @param array<string,mixed> $actor Actor from the service boundary.
 * @return array{state:string,items:array<int,array<string,mixed>>,total:int,page:int,per_page:int,total_pages:int,reconciliation_available:int,reconciliation_count:?int}
 */
function chilly_failed_queue_view( array $filters, array $actor ): array {
	$empty = array(
		'state'                    => 'failed',
		'items'                    => array(),
		'total'                    => 0,
		'page'                     => 1,
		'per_page'                 => \ChillyLean\AdminFailedQueue::DEFAULT_PER_PAGE,
		'total_pages'              => 1,
		'reconciliation_available' => 0,
		'reconciliation_count'     => null,
	);
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) {
		return $empty;
	}
	require_once __DIR__ . '/src/AdminFailedQueue.php';
	$actor_id = isset( $actor['id'] ) && is_int( $actor['id'] ) ? $actor['id'] : 0;
	if ( ! \ChillyLean\AdminFailedQueue::authorize( $actor['id'] ?? null, $actor['roles'] ?? null, $actor['can_manage'] ?? null, ) ) {
		$empty['state'] = 'forbidden';
		return $empty;
	}
	$valid = \ChillyLean\AdminFailedQueue::validateFilters(
		$filters['type'] ?? '',
		$filters['status'] ?? '',
		$filters['page'] ?? 1,
		$filters['per_page'] ?? \ChillyLean\AdminFailedQueue::DEFAULT_PER_PAGE
	);
	if ( ! $valid->isOk() ) {
		$empty['state'] = 'invalid';
		return $empty;
	}
	$clean = $valid->value();
	global $wpdb;
	list( $attempts, $actions, $audit_table ) = chilly_failed_queue_tables();
	unset( $audit_table );
	$items = array();
	if ( '' === $clean['type'] || 'provisioning' === $clean['type'] ) {
		$rows = $wpdb->get_results( "SELECT id, booking_id, wallet_user_id, state, reason, attempt_count, created_at, updated_at FROM $attempts WHERE state IN ('failed', 'dead-letter', 'retryable')" );
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$items[] = \ChillyLean\AdminFailedQueue::itemView(
				array(
					'id'            => (int) $row->id,
					'booking_id'    => (int) $row->booking_id,
					'owner_id'      => (int) $row->wallet_user_id,
					'state'         => (string) $row->state,
					'reason'        => (string) $row->reason,
					'attempt_count' => (int) $row->attempt_count,
					'created_at'    => (string) $row->created_at,
					'updated_at'    => (string) $row->updated_at,
				),
				'provisioning'
			);
		}
	}
	if ( '' === $clean['type'] || 'refund-cancel-revoke' === $clean['type'] ) {
		$rows = $wpdb->get_results( "SELECT id, booking_id, wallet_user_id, state, reason, created_at, updated_at FROM $actions WHERE state IN ('refused', 'failed')" );
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$items[] = \ChillyLean\AdminFailedQueue::itemView(
				array(
					'id'            => (int) $row->id,
					'booking_id'    => (int) $row->booking_id,
					'owner_id'      => (int) $row->wallet_user_id,
					'state'         => (string) $row->state,
					'reason'        => (string) $row->reason,
					'attempt_count' => null,
					'created_at'    => (string) $row->created_at,
					'updated_at'    => (string) $row->updated_at,
				),
				'refund-cancel-revoke'
			);
		}
	}
	$page        = \ChillyLean\AdminFailedQueue::queuePage( $items, $clean );
	$reconcile   = \ChillyLean\AdminFailedQueue::reconciliationStatus();
	$audited     = chilly_failed_queue_audit(
		array(
			'actor_user_id' => $actor_id,
			'filter_type'   => (string) $clean['type'],
			'filter_status' => (string) $clean['status'],
			'page'          => $page['page'],
			'per_page'      => $page['per_page'],
			'total'         => $page['total'],
		)
	);
	if ( ! $audited ) {
		return $empty;
	}
	return array(
		'state'                    => 'ok',
		'items'                    => $page['items'],
		'total'                    => $page['total'],
		'page'                     => $page['page'],
		'per_page'                 => $page['per_page'],
		'total_pages'              => $page['total_pages'],
		'reconciliation_available' => $reconcile['available'] ? 1 : 0,
		'reconciliation_count'     => $reconcile['count'],
	);
}

/**
 * WordPress boundary: the actor comes from the current
 * user and capability, never from request data.
 *
 * @param array<string,mixed> $filters Untrusted filters, shape enforced by view.
 * @return array{state:string,items:array<int,array<string,mixed>>,total:int,page:int,per_page:int,total_pages:int,reconciliation_available:int,reconciliation_count:?int}
 */
function chilly_failed_queue_view_current_user( array $filters ): array {
	$user  = wp_get_current_user();
	$actor = array(
		'id'         => (int) $user->ID,
		'roles'      => $user->roles,
		'can_manage' => current_user_can( 'manage_options' ),
	);
	return chilly_failed_queue_view( $filters, $actor );
}

/**
 * Story 167 proof, once, test2 only, throwaway wallet
 * 999050 and fixture rows seeded for this proof. An
 * administrator view lists the seeded failed, dead-letter
 * and retryable Story 164 attempts and the seeded refused
 * Story 165 actions; every proof count is scoped to those
 * seeded fixture booking ids, because earlier stories'
 * proofs left queue rows of their own in the same tables,
 * so a global total could never pass on test2; type and status
 * filters and clamped pagination are proven against those
 * rows; an owner and an anonymous actor are refused; a
 * stored free-text reason is never echoed; the source
 * tables are unchanged after every view while this story's
 * audit table gains exactly one row per administrator view;
 * reconciliation stays unavailable; migration repeat and
 * downgrade shadow drop are proven.
 *
 * Failure-safe (Story 166 lesson): the wrapper guards the
 * whole proof, a failure records diagnostics in the proof
 * record and never breaks the site, and a failed record
 * does not block a retry: only a record with complete = 1
 * makes later loads skip the proof.
 */
function chilly_failed_queue_proof(): void {
	$recorded = get_option( 'chilly_failed_queue_proof_v1' );
	if ( is_array( $recorded ) && 1 === (int) ( $recorded['complete'] ?? 0 ) ) { return; }
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) { return; }
	try {
		chilly_failed_queue_proof_run();
	} catch ( \Throwable $error ) {
		// A proof failure must never fatal a request: the
		// proof runs on plugins_loaded, so an uncaught
		// Throwable would repeat on every uncached request
		// and take the whole site down. Record a failed,
		// retryable proof with diagnostics instead: the
		// marker and smoke show fail values and the story
		// stays not Done, but the site stays up and the
		// next load retries the proof.
		$diagnostics = (string) preg_replace( '/[^A-Za-z0-9 _.:-]/', '', get_class( $error ) . ': ' . $error->getMessage() );
		update_option(
			'chilly_failed_queue_proof_v1',
			array(
				'complete'       => 0,
				'diagnostics'    => substr( $diagnostics, 0, 200 ),
				'total'          => 0,
				'provisioning'   => 0,
				'refund'         => 0,
				'filtered'       => 0,
				'page'           => 0,
				'forbidden'      => 0,
				'redacted'       => 0,
				'unchanged'      => 0,
				'audit'          => 0,
				'reconciliation' => 0,
				'migration'      => 0,
				'downgrade'      => 0,
				'schema'         => (int) get_option( 'chilly_failed_queue_schema_version', 0 ),
			)
		);
	}
}

/** Story 167 proof body; the wrapper above owns the failure guard. */
function chilly_failed_queue_proof_run(): void {
	require_once __DIR__ . '/src/AdminFailedQueue.php';
	require_once __DIR__ . '/src/ProvisioningWorker.php';
	global $wpdb;
	list( $attempts, $actions, $audit_table ) = chilly_failed_queue_tables();
	$user  = 999050;
	$admin = array( 'id' => 999051, 'roles' => array( 'administrator' ), 'can_manage' => true );
	$owner = array( 'id' => $user, 'roles' => array( 'chilly_reseller' ), 'can_manage' => false );
	$anon  = array( 'id' => 0, 'roles' => array(), 'can_manage' => false );
	// Seed fixture rows: three queue states plus one
	// succeeded attempt and one applied action that must
	// never appear, and one failed attempt whose stored
	// reason is free text that must never be echoed.
	$seed_attempt = static function ( int $booking_id, string $state, int $count, string $reason, string $created ) use ( $wpdb, $attempts, $user ): void {
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO $attempts (booking_id, wallet_user_id, idempotency_key, payload_hash, state, attempt_count, fixture_scenario, reference, reason, created_at, updated_at) VALUES (%d, %d, %s, %s, %s, %d, 'timeout', '', %s, %s, %s)",
				$booking_id,
				$user,
				'story167-proof-attempt-' . $booking_id,
				\ChillyLean\ProvisioningWorker::payloadHash( $booking_id, $user ),
				$state,
				$count,
				$reason,
				$created,
				$created
			)
		);
	};
	$seed_attempt( 9101, 'failed', 1, 'fixture_malformed', '2026-12-29 01:00:00' );
	$seed_attempt( 9102, 'dead-letter', 3, 'retry_bound_exhausted', '2026-12-29 02:00:00' );
	$seed_attempt( 9103, 'retryable', 1, 'fixture_timeout', '2026-12-29 03:00:00' );
	$seed_attempt( 9104, 'succeeded', 1, '', '2026-12-29 04:00:00' );
	$seed_attempt( 9105, 'failed', 2, 'syn-p1-free-text', '2026-12-29 05:00:00' );
	$seed_action = static function ( int $booking_id, string $operation, string $state, string $reason, string $created ) use ( $wpdb, $actions, $user ): void {
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO $actions (booking_id, wallet_user_id, operation, idempotency_key, payload_hash, state, journal_id, amount_cents, reference, reason, created_at, updated_at) VALUES (%d, %d, %s, %s, %s, %s, 0, 1000, '', %s, %s, %s)",
				$booking_id,
				$user,
				$operation,
				'story167-proof-action-' . $booking_id,
				hash( 'sha256', 'story167-proof|' . $booking_id ),
				$state,
				$reason,
				$created,
				$created
			)
		);
	};
	$seed_action( 9201, 'cancel', 'refused', 'already_cancelled', '2026-12-29 01:30:00' );
	$seed_action( 9202, 'refund', 'refused', 'booking_not_captured', '2026-12-29 02:30:00' );
	$seed_action( 9203, 'cancel', 'applied', '', '2026-12-29 03:30:00' );
	$source_snapshot = static function () use ( $wpdb, $attempts, $actions ): string {
		$attempt_rows = $wpdb->get_results( "SELECT id, booking_id, state, reason, attempt_count FROM $attempts WHERE booking_id IN (9101, 9102, 9103, 9104, 9105)", ARRAY_A );
		$action_rows  = $wpdb->get_results( "SELECT id, booking_id, state, reason FROM $actions WHERE booking_id IN (9201, 9202, 9203)", ARRAY_A );
		return (string) wp_json_encode( array( $attempt_rows, $action_rows ) );
	};
	$before        = $source_snapshot();
	$audit_before  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $audit_table WHERE actor_user_id = %d", $admin['id'] ) );
	$all           = chilly_failed_queue_view( array( 'per_page' => 50 ), $admin );
	$prov          = chilly_failed_queue_view( array( 'type' => 'provisioning', 'per_page' => 50 ), $admin );
	$failed        = chilly_failed_queue_view( array( 'status' => 'failed', 'per_page' => 50 ), $admin );
	$refund_view   = chilly_failed_queue_view( array( 'type' => 'refund-cancel-revoke', 'status' => 'refused', 'per_page' => 50 ), $admin );
	$paged         = chilly_failed_queue_view( array( 'per_page' => 2, 'page' => 99 ), $admin );
	$owner_view    = chilly_failed_queue_view( array(), $owner );
	$anon_view     = chilly_failed_queue_view( array(), $anon );
	$after         = $source_snapshot();
	$audit_after   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $audit_table WHERE actor_user_id = %d", $admin['id'] ) );
	// Scoped counts (Story 166 lesson): the queue views read
	// the whole source tables, and earlier stories' proofs
	// permanently left queue rows in those same tables (for
	// example Story 164's dead-letter and failed attempts),
	// so a global total can never match this proof's fixture
	// counts on test2. Every count below is therefore scoped
	// to this proof's own seeded fixture booking ids, exactly
	// as the Story 166 proof scopes its counts by booking id.
	$fixture_attempt_bookings = array( 9101, 9102, 9103, 9105 );
	$fixture_action_bookings  = array( 9201, 9202 );
	$fixture_bookings         = array( 9101, 9102, 9103, 9105, 9201, 9202 );
	$scoped_items             = static function ( array $view, array $booking_ids ): array {
		$kept = array();
		foreach ( $view['items'] as $item ) {
			if ( in_array( (int) $item['booking_id'], $booking_ids, true ) ) {
				$kept[] = $item;
			}
		}
		return $kept;
	};
	$scoped_bookings = static function ( array $view, array $booking_ids ) use ( $scoped_items ): array {
		$ids = array();
		foreach ( $scoped_items( $view, $booking_ids ) as $item ) {
			$ids[] = (int) $item['booking_id'];
		}
		sort( $ids );
		return $ids;
	};
	$total_scoped   = count( $scoped_items( $all, $fixture_bookings ) );
	$prov_scoped    = count( $scoped_items( $prov, $fixture_attempt_bookings ) );
	$refund_scoped  = count( $scoped_items( $refund_view, $fixture_action_bookings ) );
	$failed_scoped  = count( $scoped_items( $failed, $fixture_bookings ) );
	$total_ok       = 'ok' === $all['state'] && 6 === $total_scoped
		&& $fixture_bookings === $scoped_bookings( $all, $fixture_bookings ) ? 1 : 0;
	$prov_ok        = 'ok' === $prov['state'] && 4 === $prov_scoped
		&& $fixture_attempt_bookings === $scoped_bookings( $prov, $fixture_attempt_bookings ) ? 1 : 0;
	$refund_ok      = 'ok' === $refund_view['state'] && 2 === $refund_scoped
		&& $fixture_action_bookings === $scoped_bookings( $refund_view, $fixture_action_bookings ) ? 1 : 0;
	$filtered_ok    = 'ok' === $failed['state'] && 2 === $failed_scoped
		&& array( 9101, 9105 ) === $scoped_bookings( $failed, $fixture_bookings ) ? 1 : 0;
	// Pagination is proven on the scoped fixture items, so
	// pre-existing rows cannot shift the page count either.
	$scoped_filters = \ChillyLean\AdminFailedQueue::validateFilters( '', '', 99, 2 );
	$scoped_page    = $scoped_filters->isOk()
		? \ChillyLean\AdminFailedQueue::queuePage( $scoped_items( $all, $fixture_bookings ), $scoped_filters->value() )
		: array( 'page' => 0, 'total_pages' => 0, 'items' => array() );
	$paged_ok       = 'ok' === $paged['state'] && 3 === $scoped_page['page'] && 3 === $scoped_page['total_pages'] && 2 === count( $scoped_page['items'] ) ? 1 : 0;
	$forbidden_ok  = 'forbidden' === $owner_view['state'] && 'forbidden' === $anon_view['state']
		&& array() === $owner_view['items'] && array() === $anon_view['items'] ? 1 : 0;
	// Redaction proof: the poisoned stored reason, the
	// secret, cost and activation markers and every
	// forbidden field name are absent from every view.
	$surfaces = (string) wp_json_encode( array( $all, $prov, $failed, $refund_view, $paged ) );
	$redacted = 1;
	foreach ( array( 'syn-p1', 'syn-p2', 'secret', 'cost', 'activation', 'payload', 'email' ) as $needle ) {
		if ( false !== stripos( $surfaces, $needle ) ) {
			$redacted = 0;
		}
	}
	$unchanged_ok = $before === $after && '' !== $before ? 1 : 0;
	$audit_delta  = $audit_after - $audit_before;
	$audit_ok     = 5 === $audit_delta ? 1 : 0;
	$reconcile_ok = 0 === $all['reconciliation_available'] && null === $all['reconciliation_count'] ? 1 : 0;
	// Migration repeat changes nothing.
	$audit_rows_before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $audit_table" );
	chilly_failed_queue_migrate();
	chilly_failed_queue_migrate();
	$audit_rows_after = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $audit_table" );
	$migration_ok     = $audit_rows_before === $audit_rows_after
		&& \ChillyLean\AdminFailedQueue::SCHEMA_VERSION === (int) get_option( 'chilly_failed_queue_schema_version', 0 ) ? 1 : 0;
	// Downgrade proof on a shadow table from the same DDL.
	$shadow_audit = $wpdb->prefix . 'chilly_failed_queue_audit_shadow167';
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	foreach ( \ChillyLean\AdminFailedQueue::dropSql( $shadow_audit ) as $statement ) {
		$wpdb->query( $statement );
	}
	foreach ( \ChillyLean\AdminFailedQueue::createSql( $shadow_audit, $wpdb->get_charset_collate() ) as $statement ) {
		dbDelta( $statement );
	}
	foreach ( \ChillyLean\AdminFailedQueue::dropSql( $shadow_audit ) as $statement ) {
		$wpdb->query( $statement );
	}
	$downgrade_ok = null === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $shadow_audit ) ) ) ? 1 : 0;
	if ( 1 !== $total_ok || 1 !== $prov_ok || 1 !== $refund_ok || 1 !== $filtered_ok || 1 !== $paged_ok
		|| 1 !== $forbidden_ok || 1 !== $redacted || 1 !== $unchanged_ok || 1 !== $audit_ok
		|| 1 !== $reconcile_ok || 1 !== $migration_ok || 1 !== $downgrade_ok ) {
		// A failed check records diagnostics too, not only a
		// Throwable: the record names every check that failed,
		// stays complete = 0 so the proof stays retryable, and
		// carries the scoped values the checks actually saw.
		$failed_checks = array();
		foreach ( array(
			'total'          => $total_ok,
			'provisioning'   => $prov_ok,
			'refund'         => $refund_ok,
			'filtered'       => $filtered_ok,
			'page'           => $paged_ok,
			'forbidden'      => $forbidden_ok,
			'redacted'       => $redacted,
			'unchanged'      => $unchanged_ok,
			'audit'          => $audit_ok,
			'reconciliation' => $reconcile_ok,
			'migration'      => $migration_ok,
			'downgrade'      => $downgrade_ok,
		) as $check_name => $check_ok ) {
			if ( 1 !== $check_ok ) {
				$failed_checks[] = $check_name;
			}
		}
		$diagnostics = (string) preg_replace( '/[^A-Za-z0-9 _.:-]/', '', 'check failed: ' . implode( ', ', $failed_checks ) );
		update_option(
			'chilly_failed_queue_proof_v1',
			array(
				'complete'       => 0,
				'diagnostics'    => substr( $diagnostics, 0, 200 ),
				'total'          => $total_scoped,
				'provisioning'   => $prov_scoped,
				'refund'         => $refund_scoped,
				'filtered'       => $failed_scoped,
				'page'           => $scoped_page['page'],
				'forbidden'      => $forbidden_ok ? 2 : 0,
				'redacted'       => $redacted,
				'unchanged'      => $unchanged_ok,
				'audit'          => $audit_delta,
				'reconciliation' => $reconcile_ok,
				'migration'      => $migration_ok,
				'downgrade'      => $downgrade_ok,
				'schema'         => (int) get_option( 'chilly_failed_queue_schema_version', 0 ),
			)
		);
		return;
	}
	update_option(
		'chilly_failed_queue_proof_v1',
		array(
			'complete'       => 1,
			'diagnostics'    => '',
			'total'          => $total_scoped,
			'provisioning'   => $prov_scoped,
			'refund'         => $refund_scoped,
			'filtered'       => $failed_scoped,
			'page'           => $scoped_page['page'],
			'forbidden'      => 2,
			'redacted'       => $redacted,
			'unchanged'      => $unchanged_ok,
			'audit'          => $audit_delta,
			'reconciliation' => $reconcile_ok,
			'migration'      => $migration_ok,
			'downgrade'      => $downgrade_ok,
			'schema'         => (int) get_option( 'chilly_failed_queue_schema_version', 0 ),
		)
	);
}
add_action( 'plugins_loaded', 'chilly_failed_queue_proof', 31 );

/** Story 167 proof marker for smoke; unknown renders fail values. */
function chilly_failed_queue_marker(): void {
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) { return; }
	$p = get_option( 'chilly_failed_queue_proof_v1', array() );
	$g = static fn( string $k ): string => is_array( $p ) && isset( $p[ $k ] ) ? (string) (int) $p[ $k ] : 'unknown';
	echo '<p data-failed-queue-proof="1" data-complete="' . esc_attr( $g( 'complete' ) )
		. '" data-total="' . esc_attr( $g( 'total' ) )
		. '" data-provisioning="' . esc_attr( $g( 'provisioning' ) )
		. '" data-refund="' . esc_attr( $g( 'refund' ) )
		. '" data-filtered="' . esc_attr( $g( 'filtered' ) )
		. '" data-page="' . esc_attr( $g( 'page' ) )
		. '" data-forbidden="' . esc_attr( $g( 'forbidden' ) )
		. '" data-redacted="' . esc_attr( $g( 'redacted' ) )
		. '" data-unchanged="' . esc_attr( $g( 'unchanged' ) )
		. '" data-audit="' . esc_attr( $g( 'audit' ) )
		. '" data-reconciliation="' . esc_attr( $g( 'reconciliation' ) )
		. '" data-migration="' . esc_attr( $g( 'migration' ) )
		. '" data-downgrade="' . esc_attr( $g( 'downgrade' ) )
		. '" data-schema="' . esc_attr( $g( 'schema' ) )
		. '" data-dry-run="1" hidden>admin failed queue proof</p>';
}
add_action( 'wp_footer', 'chilly_failed_queue_marker', 38 );

/**
 * Story 168: customer usage summary and top-up requests on
 * the Story 156 wallet and the Story 157 booking orders.
 * Creating a request credits nothing; only an administrator
 * approval credits the wallet, exactly once, through the
 * wallet service under a deterministic idempotency key. A
 * pending request may be cancelled by its owner or an
 * administrator and expires after seven days. The only
 * boundary is the internal service functions and their
 * current-user wrappers: no REST route, no AJAX, no form.
 * Test2 host only, dry-run ON, no real payment, payout,
 * provisioning or supplier call.
 *
 * @return array{0:string,1:string} Requests and audit table names.
 */
function chilly_topup_tables(): array {
	global $wpdb;
	return array( $wpdb->prefix . 'chilly_topup_requests', $wpdb->prefix . 'chilly_topup_audit' );
}

/** Versioned, idempotent migration; repeat loads change nothing. */
function chilly_topup_migrate(): void {
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) { return; }
	require_once __DIR__ . '/src/CustomerTopup.php';
	global $wpdb;
	list( $requests, $audit_table ) = chilly_topup_tables();
	$requests_exists = $requests === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $requests ) ) );
	$audit_exists    = $audit_table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $audit_table ) ) );
	if ( $requests_exists && $audit_exists
		&& \ChillyLean\CustomerTopup::SCHEMA_VERSION === (int) get_option( 'chilly_topup_schema_version', 0 ) ) {
		return;
	}
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$sql = \ChillyLean\CustomerTopup::createSql( $requests, $audit_table, $wpdb->get_charset_collate() );
	if ( 2 !== count( $sql ) ) { return; }
	foreach ( $sql as $statement ) {
		dbDelta( $statement );
	}
	$requests_ok = $requests === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $requests ) ) );
	$audit_ok    = $audit_table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $audit_table ) ) );
	if ( $requests_ok && $audit_ok ) {
		update_option( 'chilly_topup_schema_version', \ChillyLean\CustomerTopup::SCHEMA_VERSION );
	}
}
add_action( 'plugins_loaded', 'chilly_topup_migrate', 12 );

/**
 * Append one audit row. Audit is insert-only: no update or
 * delete path exists. Returns false when the row did not
 * land, so callers fail closed instead of acting unaudited.
 */
function chilly_topup_audit( int $wallet_user_id, int $actor_user_id, string $operation, int $amount_cents, string $state, int $request_id, int $journal_id, string $idempotency_key ): bool {
	global $wpdb;
	list( $requests, $audit_table ) = chilly_topup_tables();
	unset( $requests );
	$inserted = $wpdb->query(
		$wpdb->prepare(
			"INSERT INTO $audit_table (wallet_user_id, actor_user_id, operation, amount_cents, state, request_id, journal_id, idempotency_key) VALUES (%d, %d, %s, %d, %s, %d, %d, %s)",
			$wallet_user_id,
			$actor_user_id,
			$operation,
			$amount_cents,
			$state,
			$request_id,
			$journal_id,
			$idempotency_key
		)
	);
	return 1 === (int) $inserted;
}

/** Load one stored request row by id, or null. */
function chilly_topup_load( int $request_id ): ?object {
	global $wpdb;
	list( $requests, $audit_table ) = chilly_topup_tables();
	unset( $audit_table );
	return $wpdb->get_row( $wpdb->prepare( "SELECT id, wallet_user_id, amount_cents, currency, state, idempotency_key, payload_hash, journal_id, expires_at, created_at, updated_at FROM $requests WHERE id = %d", $request_id ) );
}

/** Load one stored request row by idempotency key, or null. */
function chilly_topup_load_by_key( string $idempotency_key ): ?object {
	global $wpdb;
	list( $requests, $audit_table ) = chilly_topup_tables();
	unset( $audit_table );
	return $wpdb->get_row( $wpdb->prepare( "SELECT id, wallet_user_id, amount_cents, currency, state, idempotency_key, payload_hash, journal_id, expires_at, created_at, updated_at FROM $requests WHERE idempotency_key = %s", $idempotency_key ) );
}

/**
 * Allowlisted view of one stored request row, with stored
 * values cast back to the types the core view validates.
 *
 * @return array{id:int,wallet_user_id:int,amount_cents:int,currency:string,state:string,journal_id:int,idempotency_key:string,created_at:string,updated_at:string,expires_at:string}
 */
function chilly_topup_view_of( object $row ): array {
	require_once __DIR__ . '/src/CustomerTopup.php';
	return \ChillyLean\CustomerTopup::requestView(
		array(
			'id'              => (int) $row->id,
			'wallet_user_id'  => (int) $row->wallet_user_id,
			'amount_cents'    => (int) $row->amount_cents,
			'currency'        => (string) $row->currency,
			'state'           => (string) $row->state,
			'journal_id'      => (int) $row->journal_id,
			'idempotency_key' => (string) $row->idempotency_key,
			'created_at'      => (string) $row->created_at,
			'updated_at'      => (string) ( $row->updated_at ?? '' ),
			'expires_at'      => (string) $row->expires_at,
		)
	);
}

/**
 * View of a reloaded request row, or the fallback view
 * when the row no longer loads.
 *
 * @param array<string,mixed> $fallback Fallback view.
 * @return array<string,mixed>
 */
function chilly_topup_view_after( ?object $after, array $fallback ): array {
	return null === $after ? $fallback : chilly_topup_view_of( $after );
}

/** Stored state of a reloaded request row; empty when it no longer loads. */
function chilly_topup_state_of( ?object $row ): string {
	return null === $row ? '' : (string) $row->state;
}

/** Current available wallet balance for one user; 0 when no wallet row exists. */
function chilly_topup_balance( int $wallet_user_id ): int {
	global $wpdb;
	$balance = $wpdb->get_var( $wpdb->prepare( "SELECT balance_cents FROM {$wpdb->prefix}chilly_wallets WHERE user_id = %d", $wallet_user_id ) );
	return null === $balance ? 0 : (int) $balance;
}

/**
 * Read one customer's usage summary. Internal code only.
 *
 * Actor keys: id, roles, can_manage. An administrator or
 * the wallet owner themself may read it; anyone else is
 * forbidden and sees only zeroed fields. Balance comes from
 * the Story 156 wallet row, held money is the sum of held
 * wallet holds, and captured usage is the count and sum of
 * captured Story 157 booking orders. Reads append no audit.
 *
 * @param array<string,mixed> $actor Actor from the service boundary.
 * @return array{state:string,balance_cents:int,held_cents:int,captured_count:int,captured_cents:int}
 */
function chilly_topup_summary( int $owner_id, array $actor ): array {
	$zeroed = array(
		'state'          => 'failed',
		'balance_cents'  => 0,
		'held_cents'     => 0,
		'captured_count' => 0,
		'captured_cents' => 0,
	);
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) {
		return $zeroed;
	}
	require_once __DIR__ . '/src/CustomerTopup.php';
	if ( ! \ChillyLean\CustomerTopup::authorizeSummary( $actor['id'] ?? null, $actor['roles'] ?? null, $actor['can_manage'] ?? null, $owner_id ) ) {
		$zeroed['state'] = 'forbidden';
		return $zeroed;
	}
	global $wpdb;
	list( $holds, $wallet_audit ) = chilly_wallet_service_tables();
	unset( $wallet_audit );
	list( $inventory, $bookings, $claims, $booking_audit ) = chilly_order_booking_tables();
	unset( $inventory, $claims, $booking_audit );
	$held     = $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(amount_cents),0) FROM $holds WHERE wallet_user_id = %d AND state = 'held'", $owner_id ) );
	$captured = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS captured_count, COALESCE(SUM(amount_cents),0) AS captured_cents FROM $bookings WHERE wallet_user_id = %d AND state = 'captured'", $owner_id ) );
	return array(
		'state'          => 'ok',
		'balance_cents'  => chilly_topup_balance( $owner_id ),
		'held_cents'     => (int) $held,
		'captured_count' => is_object( $captured ) ? (int) $captured->captured_count : 0,
		'captured_cents' => is_object( $captured ) ? (int) $captured->captured_cents : 0,
	);
}

/**
 * Create one top-up request. Internal code only.
 *
 * Request keys: wallet_user_id, amount_cents, currency,
 * idempotency_key. Actor keys: id, roles, can_manage. Only
 * the wallet owner themself may create a request for their
 * own wallet: an administrator creating for someone else is
 * forbidden, because administrators only approve. Creating
 * credits nothing. The unique idempotency key settles
 * replays: the same key with the same payload returns the
 * first request as a duplicate, and the same key with a
 * different payload is a mismatch. Every outcome is audited.
 *
 * @param array<string,mixed> $request Untrusted request, shape enforced here.
 * @param array<string,mixed> $actor Actor from the service boundary.
 * @return array{state:string,request:array<string,mixed>}
 */
function chilly_topup_create( array $request, array $actor ): array {
	$failed = array( 'state' => 'failed', 'request' => array() );
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) {
		return $failed;
	}
	require_once __DIR__ . '/src/CustomerTopup.php';
	$raw_wallet = $request['wallet_user_id'] ?? null;
	$raw_amount = $request['amount_cents'] ?? null;
	$raw_key    = $request['idempotency_key'] ?? null;
	$actor_id   = isset( $actor['id'] ) && is_int( $actor['id'] ) ? $actor['id'] : 0;
	$audit_wallet = is_int( $raw_wallet ) && $raw_wallet > 0 ? $raw_wallet : 0;
	$audit_amount = is_int( $raw_amount ) ? $raw_amount : 0;
	$audit_key    = is_string( $raw_key ) && 1 === preg_match( '/^[A-Za-z0-9][A-Za-z0-9._:-]{7,127}$/', $raw_key ) ? $raw_key : '';
	$valid = \ChillyLean\CustomerTopup::validateCreate( $raw_wallet, $raw_amount, $request['currency'] ?? null, $raw_key );
	if ( ! $valid->isOk() ) {
		$audited = chilly_topup_audit( $audit_wallet, $actor_id, 'create', $audit_amount, 'invalid', 0, 0, $audit_key );
		return array( 'state' => $audited ? 'invalid' : 'failed', 'request' => array() );
	}
	$clean          = $valid->value();
	$wallet_user_id = (int) $clean['wallet_user_id'];
	$amount_cents   = (int) $clean['amount_cents'];
	$currency       = (string) $clean['currency'];
	$key            = (string) $clean['idempotency_key'];
	$is_owner       = isset( $actor['id'] ) && is_int( $actor['id'] ) && $actor['id'] === $wallet_user_id;
	if ( ! $is_owner
		|| ! \ChillyLean\CustomerTopup::authorizeSummary( $actor['id'] ?? null, $actor['roles'] ?? null, $actor['can_manage'] ?? null, $wallet_user_id ) ) {
		$audited = chilly_topup_audit( $wallet_user_id, $actor_id, 'create', $amount_cents, 'forbidden', 0, 0, $key );
		return array( 'state' => $audited ? 'forbidden' : 'failed', 'request' => array() );
	}
	$hash      = \ChillyLean\CustomerTopup::payloadHash( $wallet_user_id, $amount_cents, $currency );
	$expires_at = gmdate( 'Y-m-d H:i:s', time() + \ChillyLean\CustomerTopup::EXPIRY_DAYS * 86400 );
	global $wpdb;
	list( $requests, $audit_table ) = chilly_topup_tables();
	unset( $audit_table );
	$inserted = $wpdb->query(
		$wpdb->prepare(
			"INSERT IGNORE INTO $requests (wallet_user_id, amount_cents, currency, state, idempotency_key, payload_hash, journal_id, expires_at) VALUES (%d, %d, %s, 'pending', %s, %s, 0, %s)",
			$wallet_user_id,
			$amount_cents,
			$currency,
			$key,
			$hash,
			$expires_at
		)
	);
	if ( 1 !== (int) $inserted ) {
		$existing = chilly_topup_load_by_key( $key );
		if ( null === $existing ) {
			return $failed;
		}
		$existing_id = (int) $existing->id;
		if ( hash_equals( (string) $existing->payload_hash, $hash ) ) {
			$audited = chilly_topup_audit( $wallet_user_id, $actor_id, 'create', $amount_cents, 'duplicate', $existing_id, (int) $existing->journal_id, $key );
			return array( 'state' => $audited ? 'duplicate' : 'failed', 'request' => chilly_topup_view_of( $existing ) );
		}
		$audited = chilly_topup_audit( $wallet_user_id, $actor_id, 'create', $amount_cents, 'mismatch', $existing_id, (int) $existing->journal_id, $key );
		return array( 'state' => $audited ? 'mismatch' : 'failed', 'request' => array() );
	}
	$request_id = (int) $wpdb->insert_id;
	$row        = chilly_topup_load( $request_id );
	$audited    = chilly_topup_audit( $wallet_user_id, $actor_id, 'create', $amount_cents, 'pending', $request_id, 0, $key );
	if ( ! $audited ) {
		return $failed;
	}
	return array(
		'state'   => 'pending',
		'request' => null !== $row ? chilly_topup_view_of( $row ) : array(
			'id'              => $request_id,
			'wallet_user_id'  => $wallet_user_id,
			'amount_cents'    => $amount_cents,
			'currency'        => $currency,
			'state'           => 'pending',
			'journal_id'      => 0,
			'idempotency_key' => $key,
			'created_at'      => '',
			'updated_at'      => '',
			'expires_at'      => $expires_at,
		),
	);
}

/**
 * Cancel one pending top-up request. Internal code only.
 *
 * Only the owner themself or an administrator may cancel.
 * The conditional update settles races: only a request
 * still pending can become cancelled, and every other
 * stored state is refused. Every outcome is audited.
 *
 * @param array<string,mixed> $actor Actor from the service boundary.
 * @return array{state:string,request:array<string,mixed>}
 */
function chilly_topup_cancel( int $request_id, array $actor ): array {
	$failed = array( 'state' => 'failed', 'request' => array() );
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) {
		return $failed;
	}
	require_once __DIR__ . '/src/CustomerTopup.php';
	$actor_id = isset( $actor['id'] ) && is_int( $actor['id'] ) ? $actor['id'] : 0;
	$row      = $request_id > 0 ? chilly_topup_load( $request_id ) : null;
	if ( null === $row ) {
		$audited = chilly_topup_audit( 0, $actor_id, 'cancel', 0, 'invalid', $request_id > 0 ? $request_id : 0, 0, '' );
		return array( 'state' => $audited ? 'invalid' : 'failed', 'request' => array() );
	}
	$owner_id     = (int) $row->wallet_user_id;
	$amount_cents = (int) $row->amount_cents;
	$key          = (string) $row->idempotency_key;
	if ( ! \ChillyLean\CustomerTopup::authorizeCancel( $actor['id'] ?? null, $actor['roles'] ?? null, $actor['can_manage'] ?? null, $owner_id ) ) {
		$audited = chilly_topup_audit( $owner_id, $actor_id, 'cancel', $amount_cents, 'forbidden', $request_id, (int) $row->journal_id, $key );
		return array( 'state' => $audited ? 'forbidden' : 'failed', 'request' => chilly_topup_view_of( $row ) );
	}
	global $wpdb;
	list( $requests, $audit_table ) = chilly_topup_tables();
	unset( $audit_table );
	$updated = $wpdb->query( $wpdb->prepare( "UPDATE $requests SET state = 'cancelled' WHERE id = %d AND state = 'pending'", $request_id ) );
	$after   = chilly_topup_load( $request_id );
	$view    = chilly_topup_view_after( $after, chilly_topup_view_of( $row ) );
	if ( 1 === (int) $updated ) {
		$audited = chilly_topup_audit( $owner_id, $actor_id, 'cancel', $amount_cents, 'cancelled', $request_id, (int) $row->journal_id, $key );
		return array( 'state' => $audited ? 'cancelled' : 'failed', 'request' => $view );
	}
	$audited = chilly_topup_audit( $owner_id, $actor_id, 'cancel', $amount_cents, 'refused', $request_id, (int) $row->journal_id, $key );
	return array( 'state' => $audited ? 'refused' : 'failed', 'request' => $view );
}

/**
 * Approve one pending top-up request. Internal code only.
 *
 * Administrator only: the owner can never approve their own
 * top-up. An already approved request returns duplicate and
 * credits nothing again; a cancelled or expired request is
 * refused; a request already being approved elsewhere
 * fails. A pending request past its expiry is first moved
 * to expired and refused. The claim update moves pending
 * to approving, then the wallet is credited through
 * chilly_wallet_service_apply under the deterministic key
 * story168-topup-<request id>: an applied or duplicate
 * credit settles the request as approved with that journal
 * id, and any other credit outcome moves the request back
 * to pending and fails, so a later approval can retry.
 *
 * @param array<string,mixed> $actor Actor from the service boundary.
 * @return array{state:string,request:array<string,mixed>,journal_id:int,balance_cents:int}
 */
function chilly_topup_approve( int $request_id, array $actor ): array {
	$failed = array( 'state' => 'failed', 'request' => array(), 'journal_id' => 0, 'balance_cents' => -1 );
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) {
		return $failed;
	}
	require_once __DIR__ . '/src/CustomerTopup.php';
	$actor_id = isset( $actor['id'] ) && is_int( $actor['id'] ) ? $actor['id'] : 0;
	$row      = $request_id > 0 ? chilly_topup_load( $request_id ) : null;
	if ( null === $row ) {
		$audited = chilly_topup_audit( 0, $actor_id, 'approve', 0, 'invalid', $request_id > 0 ? $request_id : 0, 0, '' );
		$failed['state'] = $audited ? 'invalid' : 'failed';
		return $failed;
	}
	$owner_id     = (int) $row->wallet_user_id;
	$amount_cents = (int) $row->amount_cents;
	$key          = (string) $row->idempotency_key;
	$view         = chilly_topup_view_of( $row );
	if ( ! \ChillyLean\CustomerTopup::authorizeApprove( $actor['id'] ?? null, $actor['roles'] ?? null, $actor['can_manage'] ?? null ) ) {
		$audited = chilly_topup_audit( $owner_id, $actor_id, 'approve', $amount_cents, 'forbidden', $request_id, (int) $row->journal_id, $key );
		return array( 'state' => $audited ? 'forbidden' : 'failed', 'request' => $view, 'journal_id' => 0, 'balance_cents' => -1 );
	}
	$state = (string) $row->state;
	if ( 'approved' === $state ) {
		$audited = chilly_topup_audit( $owner_id, $actor_id, 'approve', $amount_cents, 'duplicate', $request_id, (int) $row->journal_id, $key );
		return array( 'state' => $audited ? 'duplicate' : 'failed', 'request' => $view, 'journal_id' => (int) $row->journal_id, 'balance_cents' => chilly_topup_balance( $owner_id ) );
	}
	if ( 'cancelled' === $state || 'expired' === $state ) {
		$audited = chilly_topup_audit( $owner_id, $actor_id, 'approve', $amount_cents, 'refused', $request_id, (int) $row->journal_id, $key );
		return array( 'state' => $audited ? 'refused' : 'failed', 'request' => $view, 'journal_id' => 0, 'balance_cents' => -1 );
	}
	if ( 'approving' === $state ) {
		$audited = chilly_topup_audit( $owner_id, $actor_id, 'approve', $amount_cents, 'failed', $request_id, (int) $row->journal_id, $key );
		return array( 'state' => $audited ? 'failed' : 'failed', 'request' => $view, 'journal_id' => 0, 'balance_cents' => -1 );
	}
	if ( 'pending' !== $state ) {
		$audited = chilly_topup_audit( $owner_id, $actor_id, 'approve', $amount_cents, 'refused', $request_id, (int) $row->journal_id, $key );
		return array( 'state' => $audited ? 'refused' : 'failed', 'request' => $view, 'journal_id' => 0, 'balance_cents' => -1 );
	}
	global $wpdb;
	list( $requests, $audit_table ) = chilly_topup_tables();
	unset( $audit_table );
	if ( \ChillyLean\CustomerTopup::isExpired( (string) $row->expires_at, gmdate( 'Y-m-d H:i:s' ) ) ) {
		$wpdb->query( $wpdb->prepare( "UPDATE $requests SET state = 'expired' WHERE id = %d AND state = 'pending'", $request_id ) );
		$audited = chilly_topup_audit( $owner_id, $actor_id, 'approve', $amount_cents, 'expired', $request_id, 0, $key );
		$after   = chilly_topup_load( $request_id );
		return array( 'state' => $audited ? 'refused' : 'failed', 'request' => chilly_topup_view_after( $after, $view ), 'journal_id' => 0, 'balance_cents' => -1 );
	}
	$claimed = $wpdb->query( $wpdb->prepare( "UPDATE $requests SET state = 'approving' WHERE id = %d AND state = 'pending'", $request_id ) );
	if ( 1 !== (int) $claimed ) {
		$after       = chilly_topup_load( $request_id );
		$after_state = chilly_topup_state_of( $after );
		if ( 'approved' === $after_state ) {
			$audited = chilly_topup_audit( $owner_id, $actor_id, 'approve', $amount_cents, 'duplicate', $request_id, (int) $after->journal_id, $key );
			return array( 'state' => $audited ? 'duplicate' : 'failed', 'request' => chilly_topup_view_of( $after ), 'journal_id' => (int) $after->journal_id, 'balance_cents' => chilly_topup_balance( $owner_id ) );
		}
		$audited = chilly_topup_audit( $owner_id, $actor_id, 'approve', $amount_cents, 'refused', $request_id, (int) $row->journal_id, $key );
		return array( 'state' => $audited ? 'refused' : 'failed', 'request' => chilly_topup_view_after( $after, $view ), 'journal_id' => 0, 'balance_cents' => -1 );
	}
	$credit = chilly_wallet_service_apply(
		array(
			'operation'            => 'credit',
			'wallet_user_id'       => $owner_id,
			'amount_cents'         => $amount_cents,
			'currency'             => 'USD',
			'idempotency_key'      => 'story168-topup-' . $request_id,
			'hold_id'              => 0,
			'reference_journal_id' => 0,
		),
		$actor
	);
	if ( 'applied' === $credit['state'] || 'duplicate' === $credit['state'] ) {
		$journal_id = (int) $credit['journal_id'];
		$wpdb->query( $wpdb->prepare( "UPDATE $requests SET state = 'approved', journal_id = %d WHERE id = %d AND state = 'approving'", $journal_id, $request_id ) );
		$audited = chilly_topup_audit( $owner_id, $actor_id, 'approve', $amount_cents, 'approved', $request_id, $journal_id, $key );
		$after   = chilly_topup_load( $request_id );
		return array(
			'state'         => $audited ? 'approved' : 'failed',
			'request'       => chilly_topup_view_after( $after, $view ),
			'journal_id'    => $journal_id,
			'balance_cents' => (int) $credit['balance_cents'],
		);
	}
	$wpdb->query( $wpdb->prepare( "UPDATE $requests SET state = 'pending' WHERE id = %d AND state = 'approving'", $request_id ) );
	$audited = chilly_topup_audit( $owner_id, $actor_id, 'approve', $amount_cents, 'failed', $request_id, 0, $key );
	$after   = chilly_topup_load( $request_id );
	return array( 'state' => 'failed', 'request' => chilly_topup_view_after( $after, $view ), 'journal_id' => 0, 'balance_cents' => -1 );
}

/**
 * WordPress boundary helpers: the actor comes from the
 * current user and capability, never from request data.
 *
 * @return array{state:string,balance_cents:int,held_cents:int,captured_count:int,captured_cents:int}
 */
function chilly_topup_summary_current_user( int $owner_id ): array {
	$user  = wp_get_current_user();
	$actor = array(
		'id'         => (int) $user->ID,
		'roles'      => $user->roles,
		'can_manage' => current_user_can( 'manage_options' ),
	);
	return chilly_topup_summary( $owner_id, $actor );
}

/**
 * @param array<string,mixed> $request Untrusted request, shape enforced by create.
 * @return array{state:string,request:array<string,mixed>}
 */
function chilly_topup_create_current_user( array $request ): array {
	$user  = wp_get_current_user();
	$actor = array(
		'id'         => (int) $user->ID,
		'roles'      => $user->roles,
		'can_manage' => current_user_can( 'manage_options' ),
	);
	return chilly_topup_create( $request, $actor );
}

/** @return array{state:string,request:array<string,mixed>} */
function chilly_topup_cancel_current_user( int $request_id ): array {
	$user  = wp_get_current_user();
	$actor = array(
		'id'         => (int) $user->ID,
		'roles'      => $user->roles,
		'can_manage' => current_user_can( 'manage_options' ),
	);
	return chilly_topup_cancel( $request_id, $actor );
}

/** @return array{state:string,request:array<string,mixed>,journal_id:int,balance_cents:int} */
function chilly_topup_approve_current_user( int $request_id ): array {
	$user  = wp_get_current_user();
	$actor = array(
		'id'         => (int) $user->ID,
		'roles'      => $user->roles,
		'can_manage' => current_user_can( 'manage_options' ),
	);
	return chilly_topup_approve( $request_id, $actor );
}

/**
 * Story 168 proof, once, test2 only, throwaway wallet
 * 999060, administrator 999061 and other customer 999062.
 * The wallet is seeded through the real wallet service
 * (credit 10000, hold 2000) and two captured booking rows
 * are inserted directly, so the summary must read balance
 * 8000, held 2000 and captured 2 / 4500. A created request
 * credits nothing until an administrator approves it, the
 * approval credits exactly once, a cancel settles a second
 * request, an expired pending request is refused and moved
 * to expired, and every outcome for the fixture wallet is
 * audited: the expected audit delta is 16, derived as
 * create pending 1, duplicate 1, mismatch 1, invalid 4,
 * approve forbidden 1, approve approved 1, approve
 * duplicate 1, second create 1, cancel forbidden 1, cancel
 * cancelled 1, cancel refused 1, approve-after-cancel
 * refused 1 and expired approve 1.
 *
 * Failure-safe (Story 166 lesson): the wrapper guards the
 * whole proof, a failure records diagnostics in the proof
 * record and never breaks the site, and a failed record
 * does not block a retry: only a record with complete = 1
 * makes later loads skip the proof.
 */
function chilly_topup_proof(): void {
	$recorded = get_option( 'chilly_topup_proof_v1' );
	if ( is_array( $recorded ) && 1 === (int) ( $recorded['complete'] ?? 0 ) ) { return; }
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) { return; }
	try {
		chilly_topup_proof_run();
	} catch ( \Throwable $error ) {
		$diagnostics = (string) preg_replace( '/[^A-Za-z0-9 _.:-]/', '', get_class( $error ) . ': ' . $error->getMessage() );
		update_option(
			'chilly_topup_proof_v1',
			array(
				'complete'         => 0,
				'diagnostics'      => substr( $diagnostics, 0, 200 ),
				'summary'          => 0,
				'balance'          => 0,
				'held'             => 0,
				'captured_count'   => 0,
				'captured_cents'   => 0,
				'created'          => 0,
				'duplicate'        => 0,
				'mismatch'         => 0,
				'invalid'          => 0,
				'forbidden'        => 0,
				'approved_balance' => 0,
				'approve_duplicate' => 0,
				'cancelled'        => 0,
				'refused'          => 0,
				'expired'          => 0,
				'redacted'         => 0,
				'audit'            => 0,
				'migration'        => 0,
				'downgrade'        => 0,
				'schema'           => (int) get_option( 'chilly_topup_schema_version', 0 ),
			)
		);
	}
}

/** Story 168 proof body; the wrapper above owns the failure guard. */
function chilly_topup_proof_run(): void {
	require_once __DIR__ . '/src/CustomerTopup.php';
	global $wpdb;
	list( $requests, $audit_table ) = chilly_topup_tables();
	list( $inventory, $bookings, $claims, $booking_audit ) = chilly_order_booking_tables();
	unset( $inventory, $claims, $booking_audit );
	$user  = 999060;
	$admin = array( 'id' => 999061, 'roles' => array( 'administrator' ), 'can_manage' => true );
	$owner = array( 'id' => $user, 'roles' => array( 'customer' ), 'can_manage' => false );
	$other = array( 'id' => 999062, 'roles' => array( 'customer' ), 'can_manage' => false );
	$anon  = array( 'id' => 0, 'roles' => array(), 'can_manage' => false );
	$audit_before = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $audit_table WHERE wallet_user_id = %d", $user ) );
	// Seed through the real wallet service: a 10000 credit by
	// the administrator and a 2000 hold by the owner leave
	// balance 8000 with 2000 held.
	$seed_credit = chilly_wallet_service_apply(
		array( 'operation' => 'credit', 'wallet_user_id' => $user, 'amount_cents' => 10000, 'currency' => 'USD', 'idempotency_key' => 'story168-proof-seed-credit', 'hold_id' => 0, 'reference_journal_id' => 0 ),
		$admin
	);
	$seed_hold = chilly_wallet_service_apply(
		array( 'operation' => 'hold', 'wallet_user_id' => $user, 'amount_cents' => 2000, 'currency' => 'USD', 'idempotency_key' => 'story168-proof-seed-hold', 'hold_id' => 0, 'reference_journal_id' => 0 ),
		$owner
	);
	unset( $seed_credit, $seed_hold );
	// Two captured booking rows, inserted directly with the
	// Story 157 booking shape; no booking operation runs.
	foreach ( array( array( 1, 3000 ), array( 2, 1500 ) ) as $booking_seed ) {
		$wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO $bookings (idempotency_key, payload_hash, wallet_user_id, product_id, quantity, amount_cents, currency, state, hold_id, reserve_journal_id, capture_journal_id, release_journal_id) VALUES (%s, %s, %d, 1, 1, %d, 'USD', 'captured', 0, 0, 0, 0)",
				'story168-proof-booking-' . $booking_seed[0],
				hash( 'sha256', 'story168-proof|booking-' . $booking_seed[0] ),
				$user,
				$booking_seed[1]
			)
		);
	}
	$summary_owner = chilly_topup_summary( $user, $owner );
	$summary_other = chilly_topup_summary( $user, $other );
	$summary_anon  = chilly_topup_summary( $user, $anon );
	$summary_ok = 'ok' === $summary_owner['state'] && 8000 === $summary_owner['balance_cents']
		&& 2000 === $summary_owner['held_cents'] && 2 === $summary_owner['captured_count']
		&& 4500 === $summary_owner['captured_cents'] ? 1 : 0;
	$forbidden_count = 0;
	if ( 'forbidden' === $summary_other['state'] && 0 === $summary_other['balance_cents'] ) { ++$forbidden_count; }
	if ( 'forbidden' === $summary_anon['state'] && 0 === $summary_anon['balance_cents'] ) { ++$forbidden_count; }
	$make_request = static fn( int $amount, string $key ): array => array(
		'wallet_user_id'  => $user,
		'amount_cents'    => $amount,
		'currency'        => 'USD',
		'idempotency_key' => $key,
	);
	$create1  = chilly_topup_create( $make_request( 5000, 'story168-proof-topup-1' ), $owner );
	$request1_id = (int) ( $create1['request']['id'] ?? 0 );
	$created_ok = 'pending' === $create1['state'] && $request1_id > 0 && 8000 === chilly_topup_balance( $user ) ? 1 : 0;
	$duplicate_create = chilly_topup_create( $make_request( 5000, 'story168-proof-topup-1' ), $owner );
	$rows_for_key1 = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $requests WHERE idempotency_key = %s", 'story168-proof-topup-1' ) );
	$duplicate_ok = 'duplicate' === $duplicate_create['state'] && 1 === $rows_for_key1
		&& $request1_id === (int) ( $duplicate_create['request']['id'] ?? 0 ) ? 1 : 0;
	$mismatch_create = chilly_topup_create( $make_request( 5001, 'story168-proof-topup-1' ), $owner );
	$mismatch_ok = 'mismatch' === $mismatch_create['state'] ? 1 : 0;
	$invalid_results = array(
		chilly_topup_create( $make_request( 0, 'story168-proof-invalid-1' ), $owner ),
		chilly_topup_create( $make_request( -5, 'story168-proof-invalid-2' ), $owner ),
		chilly_topup_create( array( 'wallet_user_id' => $user, 'amount_cents' => 10.5, 'currency' => 'USD', 'idempotency_key' => 'story168-proof-invalid-3' ), $owner ),
		chilly_topup_create( $make_request( \ChillyLean\CustomerTopup::MAX_CENTS + 1, 'story168-proof-invalid-4' ), $owner ),
	);
	$invalid_count = 0;
	foreach ( $invalid_results as $invalid_result ) {
		if ( 'invalid' === $invalid_result['state'] ) { ++$invalid_count; }
	}
	$approve_by_owner = chilly_topup_approve( $request1_id, $owner );
	if ( 'forbidden' === $approve_by_owner['state'] ) { ++$forbidden_count; }
	$approve1 = chilly_topup_approve( $request1_id, $admin );
	$approved_balance = chilly_topup_balance( $user );
	$approved_ok = 'approved' === $approve1['state'] && (int) $approve1['journal_id'] > 0 && 13000 === $approved_balance ? 1 : 0;
	$approve_again = chilly_topup_approve( $request1_id, $admin );
	$approve_duplicate_ok = 'duplicate' === $approve_again['state'] && 13000 === chilly_topup_balance( $user ) ? 1 : 0;
	$create2 = chilly_topup_create( $make_request( 3000, 'story168-proof-topup-2' ), $owner );
	$request2_id = (int) ( $create2['request']['id'] ?? 0 );
	$cancel_by_other = chilly_topup_cancel( $request2_id, $other );
	if ( 'forbidden' === $cancel_by_other['state'] ) { ++$forbidden_count; }
	$cancel_by_owner = chilly_topup_cancel( $request2_id, $owner );
	$cancelled_ok = 'cancelled' === $cancel_by_owner['state'] ? 1 : 0;
	$refused_count = 0;
	$cancel_again = chilly_topup_cancel( $request2_id, $owner );
	if ( 'refused' === $cancel_again['state'] ) { ++$refused_count; }
	$approve_after_cancel = chilly_topup_approve( $request2_id, $admin );
	if ( 'refused' === $approve_after_cancel['state'] ) { ++$refused_count; }
	$balance_after_cancel = chilly_topup_balance( $user );
	// Expired fixture: a pending request whose expiry is in
	// the past must be refused and stored as expired.
	$wpdb->query(
		$wpdb->prepare(
			"INSERT IGNORE INTO $requests (wallet_user_id, amount_cents, currency, state, idempotency_key, payload_hash, journal_id, expires_at) VALUES (%d, 1000, 'USD', 'pending', %s, %s, 0, '2020-01-01 00:00:00')",
			$user,
			'story168-proof-topup-expired',
			\ChillyLean\CustomerTopup::payloadHash( $user, 1000, 'USD' )
		)
	);
	$expired_row = chilly_topup_load_by_key( 'story168-proof-topup-expired' );
	$expired_id  = null !== $expired_row ? (int) $expired_row->id : 0;
	$approve_expired = chilly_topup_approve( $expired_id, $admin );
	$expired_stored  = $wpdb->get_var( $wpdb->prepare( "SELECT state FROM $requests WHERE id = %d", $expired_id ) );
	$expired_ok = 'refused' === $approve_expired['state'] && 'expired' === (string) $expired_stored ? 1 : 0;
	// Redaction proof: no forbidden marker or field name
	// appears in any returned surface.
	$surfaces = (string) wp_json_encode( array( $summary_owner, $summary_other, $summary_anon, $create1, $duplicate_create, $mismatch_create, $invalid_results, $approve_by_owner, $approve1, $approve_again, $create2, $cancel_by_other, $cancel_by_owner, $cancel_again, $approve_after_cancel, $approve_expired ) );
	$redacted = 1;
	foreach ( array( 'syn-p1', 'secret', 'cost', 'activation', 'payload_hash', 'email' ) as $needle ) {
		if ( false !== stripos( $surfaces, $needle ) ) {
			$redacted = 0;
		}
	}
	$audit_after = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $audit_table WHERE wallet_user_id = %d", $user ) );
	$audit_delta = $audit_after - $audit_before;
	$audit_ok    = 16 === $audit_delta ? 1 : 0;
	// Migration repeat changes nothing.
	$rows_before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $requests" ) + (int) $wpdb->get_var( "SELECT COUNT(*) FROM $audit_table" );
	chilly_topup_migrate();
	chilly_topup_migrate();
	$rows_after = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $requests" ) + (int) $wpdb->get_var( "SELECT COUNT(*) FROM $audit_table" );
	$migration_ok = $rows_before === $rows_after
		&& \ChillyLean\CustomerTopup::SCHEMA_VERSION === (int) get_option( 'chilly_topup_schema_version', 0 ) ? 1 : 0;
	// Downgrade proof on shadow tables from the same DDL.
	$shadow_requests = $wpdb->prefix . 'chilly_topup_requests_shadow168';
	$shadow_audit    = $wpdb->prefix . 'chilly_topup_audit_shadow168';
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	foreach ( \ChillyLean\CustomerTopup::dropSql( $shadow_requests, $shadow_audit ) as $statement ) {
		$wpdb->query( $statement );
	}
	foreach ( \ChillyLean\CustomerTopup::createSql( $shadow_requests, $shadow_audit, $wpdb->get_charset_collate() ) as $statement ) {
		dbDelta( $statement );
	}
	foreach ( \ChillyLean\CustomerTopup::dropSql( $shadow_requests, $shadow_audit ) as $statement ) {
		$wpdb->query( $statement );
	}
	$downgrade_ok = null === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $shadow_requests ) ) )
		&& null === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $shadow_audit ) ) ) ? 1 : 0;
	$record = array(
		'complete'          => 1,
		'diagnostics'       => '',
		'summary'           => $summary_ok,
		'balance'           => (int) $summary_owner['balance_cents'],
		'held'              => (int) $summary_owner['held_cents'],
		'captured_count'    => (int) $summary_owner['captured_count'],
		'captured_cents'    => (int) $summary_owner['captured_cents'],
		'created'           => $created_ok,
		'duplicate'         => $duplicate_ok,
		'mismatch'          => $mismatch_ok,
		'invalid'           => $invalid_count,
		'forbidden'         => $forbidden_count,
		'approved_balance'  => $approved_balance,
		'approve_duplicate' => $approve_duplicate_ok,
		'cancelled'         => $cancelled_ok,
		'refused'           => $refused_count,
		'expired'           => $expired_ok,
		'redacted'          => $redacted,
		'audit'             => $audit_delta,
		'migration'         => $migration_ok,
		'downgrade'         => $downgrade_ok,
		'schema'            => (int) get_option( 'chilly_topup_schema_version', 0 ),
	);
	if ( 1 !== $summary_ok || 1 !== $created_ok || 1 !== $duplicate_ok || 1 !== $mismatch_ok
		|| 4 !== $invalid_count || 4 !== $forbidden_count || 1 !== $approved_ok
		|| 13000 !== $approved_balance || 1 !== $approve_duplicate_ok || 1 !== $cancelled_ok
		|| 2 !== $refused_count || 13000 !== $balance_after_cancel || 1 !== $expired_ok
		|| 1 !== $redacted || 1 !== $audit_ok || 1 !== $migration_ok || 1 !== $downgrade_ok ) {
		$failed_checks = array();
		foreach ( array(
			'summary'           => $summary_ok,
			'created'           => $created_ok,
			'duplicate'         => $duplicate_ok,
			'mismatch'          => $mismatch_ok,
			'invalid'           => 4 === $invalid_count ? 1 : 0,
			'forbidden'         => 4 === $forbidden_count ? 1 : 0,
			'approved'          => $approved_ok,
			'approve_duplicate' => $approve_duplicate_ok,
			'cancelled'         => $cancelled_ok,
			'refused'           => 2 === $refused_count && 13000 === $balance_after_cancel ? 1 : 0,
			'expired'           => $expired_ok,
			'redacted'          => $redacted,
			'audit'             => $audit_ok,
			'migration'         => $migration_ok,
			'downgrade'         => $downgrade_ok,
		) as $check_name => $check_ok ) {
			if ( 1 !== $check_ok ) {
				$failed_checks[] = $check_name;
			}
		}
		$diagnostics = (string) preg_replace( '/[^A-Za-z0-9 _.:-]/', '', 'check failed: ' . implode( ', ', $failed_checks ) );
		$record['complete']    = 0;
		$record['diagnostics'] = substr( $diagnostics, 0, 200 );
		update_option( 'chilly_topup_proof_v1', $record );
		return;
	}
	update_option( 'chilly_topup_proof_v1', $record );
}
add_action( 'plugins_loaded', 'chilly_topup_proof', 32 );

/** Story 168 proof marker for smoke; unknown renders fail values. */
function chilly_topup_marker(): void {
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) { return; }
	$p = get_option( 'chilly_topup_proof_v1', array() );
	$g = static fn( string $k ): string => is_array( $p ) && isset( $p[ $k ] ) ? (string) (int) $p[ $k ] : 'unknown';
	echo '<p data-topup-proof="1" data-complete="' . esc_attr( $g( 'complete' ) )
		. '" data-summary="' . esc_attr( $g( 'summary' ) )
		. '" data-balance="' . esc_attr( $g( 'balance' ) )
		. '" data-held="' . esc_attr( $g( 'held' ) )
		. '" data-captured-count="' . esc_attr( $g( 'captured_count' ) )
		. '" data-captured-cents="' . esc_attr( $g( 'captured_cents' ) )
		. '" data-created="' . esc_attr( $g( 'created' ) )
		. '" data-duplicate="' . esc_attr( $g( 'duplicate' ) )
		. '" data-mismatch="' . esc_attr( $g( 'mismatch' ) )
		. '" data-invalid="' . esc_attr( $g( 'invalid' ) )
		. '" data-forbidden="' . esc_attr( $g( 'forbidden' ) )
		. '" data-approved-balance="' . esc_attr( $g( 'approved_balance' ) )
		. '" data-approve-duplicate="' . esc_attr( $g( 'approve_duplicate' ) )
		. '" data-cancelled="' . esc_attr( $g( 'cancelled' ) )
		. '" data-refused="' . esc_attr( $g( 'refused' ) )
		. '" data-expired="' . esc_attr( $g( 'expired' ) )
		. '" data-redacted="' . esc_attr( $g( 'redacted' ) )
		. '" data-audit="' . esc_attr( $g( 'audit' ) )
		. '" data-migration="' . esc_attr( $g( 'migration' ) )
		. '" data-downgrade="' . esc_attr( $g( 'downgrade' ) )
		. '" data-schema="' . esc_attr( $g( 'schema' ) )
		. '" data-dry-run="1" hidden>customer topup proof</p>';
}
add_action( 'wp_footer', 'chilly_topup_marker', 39 );

/**
 * Story 169: partner API keys and CSV price preview on the
 * Story 147 reseller store. A partner (chilly_reseller
 * role) creates API keys for their own store only; the
 * secret is generated here with random_bytes, returned
 * exactly once in the successful create result, and only
 * its sha256 hash and a visible prefix are stored, so no
 * later reveal can ever succeed. The CSV preview prices
 * the partner's own published catalogue through
 * ResellerStore::priceCents and a download is generated
 * only after a one-time consent recorded for that owner
 * and catalogue fingerprint. The only boundary is the
 * internal service functions and their current-user
 * wrappers: no REST route, no AJAX, no form. Test2 host
 * only, dry-run ON, no real payment, payout, provisioning
 * or supplier call.
 *
 * @return array{0:string,1:string,2:string} Keys, audit and consent table names.
 */
function chilly_partner_keys_tables(): array {
	global $wpdb;
	return array( $wpdb->prefix . 'chilly_partner_keys', $wpdb->prefix . 'chilly_partner_keys_audit', $wpdb->prefix . 'chilly_partner_csv_consents' );
}

/** Versioned, idempotent migration; repeat loads change nothing. */
function chilly_partner_keys_migrate(): void {
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) { return; }
	require_once __DIR__ . '/src/PartnerApiKeys.php';
	global $wpdb;
	list( $keys, $audit_table, $consent_table ) = chilly_partner_keys_tables();
	$exists = static function ( string $table ) use ( $wpdb ): bool {
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	};
	if ( $exists( $keys ) && $exists( $audit_table ) && $exists( $consent_table )
		&& \ChillyLean\PartnerApiKeys::SCHEMA_VERSION === (int) get_option( 'chilly_partner_keys_schema_version', 0 ) ) {
		return;
	}
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$sql = \ChillyLean\PartnerApiKeys::createSql( $keys, $audit_table, $consent_table, $wpdb->get_charset_collate() );
	if ( 3 !== count( $sql ) ) { return; }
	foreach ( $sql as $statement ) {
		dbDelta( $statement );
	}
	if ( $exists( $keys ) && $exists( $audit_table ) && $exists( $consent_table ) ) {
		update_option( 'chilly_partner_keys_schema_version', \ChillyLean\PartnerApiKeys::SCHEMA_VERSION );
	}
}
add_action( 'plugins_loaded', 'chilly_partner_keys_migrate', 12 );

/**
 * Append one audit row. Audit is insert-only and carries
 * allowlist fields only: owner, actor, key id, operation,
 * state and the row timestamp. No secret, hash, label,
 * payload or catalogue data is ever written here. Returns
 * false when the row did not land, so callers fail closed
 * instead of acting unaudited.
 */
function chilly_partner_keys_audit( int $owner_user_id, int $actor_user_id, int $key_id, string $operation, string $state ): bool {
	global $wpdb;
	list( $keys, $audit_table, $consent_table ) = chilly_partner_keys_tables();
	unset( $keys, $consent_table );
	$inserted = $wpdb->query(
		$wpdb->prepare(
			"INSERT INTO $audit_table (owner_user_id, actor_user_id, key_id, operation, state) VALUES (%d, %d, %d, %s, %s)",
			$owner_user_id,
			$actor_user_id,
			$key_id,
			$operation,
			$state
		)
	);
	return 1 === (int) $inserted;
}

/**
 * Actor id from a service-boundary actor array; 0 when malformed.
 *
 * @param array<string,mixed> $actor Actor from the service boundary.
 */
function chilly_partner_keys_actor_id( array $actor ): int {
	return isset( $actor['id'] ) && is_int( $actor['id'] ) ? $actor['id'] : 0;
}

/**
 * Whether a service result carries a secret field. A
 * create result carries one exactly once; a reveal result
 * must never carry one.
 *
 * @param array<string,mixed> $result Service result.
 */
function chilly_partner_keys_result_has_secret( array $result ): bool {
	return isset( $result['secret'] );
}

/** Load one stored key row by id, or null. */
function chilly_partner_keys_load( int $key_id ): ?object {
	global $wpdb;
	list( $keys, $audit_table, $consent_table ) = chilly_partner_keys_tables();
	unset( $audit_table, $consent_table );
	return $wpdb->get_row( $wpdb->prepare( "SELECT id, owner_user_id, label, prefix, secret_hash, state, idempotency_key, payload_hash, created_at, revoked_at, last_used_at FROM $keys WHERE id = %d", $key_id ) );
}

/** Load one stored key row by idempotency key, or null. */
function chilly_partner_keys_load_by_idempotency( string $idempotency_key ): ?object {
	global $wpdb;
	list( $keys, $audit_table, $consent_table ) = chilly_partner_keys_tables();
	unset( $audit_table, $consent_table );
	return $wpdb->get_row( $wpdb->prepare( "SELECT id, owner_user_id, label, prefix, secret_hash, state, idempotency_key, payload_hash, created_at, revoked_at, last_used_at FROM $keys WHERE idempotency_key = %s", $idempotency_key ) );
}

/** Load one stored key row by visible prefix, or null. */
function chilly_partner_keys_load_by_prefix( string $prefix ): ?object {
	global $wpdb;
	list( $keys, $audit_table, $consent_table ) = chilly_partner_keys_tables();
	unset( $audit_table, $consent_table );
	return $wpdb->get_row( $wpdb->prepare( "SELECT id, owner_user_id, label, prefix, secret_hash, state, idempotency_key, payload_hash, created_at, revoked_at, last_used_at FROM $keys WHERE prefix = %s", $prefix ) );
}

/**
 * Allowlisted metadata view of one stored key row, with
 * stored values cast back to the types the core view
 * validates. The hash is never part of the view.
 *
 * @return array{id:int,owner_user_id:int,label:string,prefix:string,state:string,created_at:string,revoked_at:string,last_used_at:string}
 */
function chilly_partner_keys_view_of( object $row ): array {
	require_once __DIR__ . '/src/PartnerApiKeys.php';
	return \ChillyLean\PartnerApiKeys::keyView(
		array(
			'id'            => (int) $row->id,
			'owner_user_id' => (int) $row->owner_user_id,
			'label'         => (string) $row->label,
			'prefix'        => (string) $row->prefix,
			'state'         => (string) $row->state,
			'created_at'    => (string) $row->created_at,
			'revoked_at'    => (string) ( $row->revoked_at ?? '' ),
			'last_used_at'  => (string) ( $row->last_used_at ?? '' ),
		)
	);
}

/**
 * View of a reloaded key row, or the fallback view when
 * the row no longer loads.
 *
 * @param array<string,mixed> $fallback Fallback view.
 * @return array<string,mixed>
 */
function chilly_partner_keys_view_after( ?object $after, array $fallback ): array {
	return null === $after ? $fallback : chilly_partner_keys_view_of( $after );
}

/**
 * Create one partner API key. Internal code only.
 *
 * Request keys: owner_user_id, label, idempotency_key.
 * Actor keys: id, roles, can_manage. Only the partner
 * owner themself in the chilly_reseller role may create a
 * key; an administrator creating for someone else is
 * forbidden. The secret is generated here with
 * random_bytes; only its sha256 hash and visible prefix
 * are stored, and the secret itself is returned exactly
 * once, in this successful create result only. The unique
 * idempotency key settles replays: the same key with the
 * same payload returns the first key as a duplicate with
 * metadata only and no secret, and the same key with a
 * different payload is a mismatch. Every outcome is
 * audited.
 *
 * @param array<string,mixed> $request Untrusted request, shape enforced here.
 * @param array<string,mixed> $actor Actor from the service boundary.
 * @return array{state:string,key:array<string,mixed>,secret?:string}
 */
function chilly_partner_keys_create( array $request, array $actor ): array {
	$failed = array( 'state' => 'failed', 'key' => array() );
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) {
		return $failed;
	}
	require_once __DIR__ . '/src/PartnerApiKeys.php';
	$actor_id   = chilly_partner_keys_actor_id( $actor );
	$raw_owner  = $request['owner_user_id'] ?? null;
	$audit_owner = is_int( $raw_owner ) && $raw_owner > 0 ? $raw_owner : 0;
	$valid = \ChillyLean\PartnerApiKeys::validateCreate( $raw_owner, $request['label'] ?? null, $request['idempotency_key'] ?? null );
	if ( ! $valid->isOk() ) {
		$audited = chilly_partner_keys_audit( $audit_owner, $actor_id, 0, 'create', 'invalid' );
		return array( 'state' => $audited ? 'invalid' : 'failed', 'key' => array() );
	}
	$clean    = $valid->value();
	$owner_id = (int) $clean['owner_user_id'];
	$label    = (string) $clean['label'];
	$key      = (string) $clean['idempotency_key'];
	if ( ! \ChillyLean\PartnerApiKeys::authorizeCreate( $actor['id'] ?? null, $actor['roles'] ?? null, $actor['can_manage'] ?? null, $owner_id ) ) {
		$audited = chilly_partner_keys_audit( $owner_id, $actor_id, 0, 'create', 'forbidden' );
		return array( 'state' => $audited ? 'forbidden' : 'failed', 'key' => array() );
	}
	$hash    = \ChillyLean\PartnerApiKeys::payloadHash( $owner_id, $label );
	$prefix  = 'chk_' . bin2hex( random_bytes( 4 ) );
	$secret  = $prefix . bin2hex( random_bytes( 24 ) );
	global $wpdb;
	list( $keys, $audit_table, $consent_table ) = chilly_partner_keys_tables();
	unset( $audit_table, $consent_table );
	$inserted = $wpdb->query(
		$wpdb->prepare(
			"INSERT IGNORE INTO $keys (owner_user_id, label, prefix, secret_hash, state, idempotency_key, payload_hash) VALUES (%d, %s, %s, %s, 'active', %s, %s)",
			$owner_id,
			$label,
			$prefix,
			\ChillyLean\PartnerApiKeys::secretHash( $secret ),
			$key,
			$hash
		)
	);
	if ( 1 !== (int) $inserted ) {
		$existing = chilly_partner_keys_load_by_idempotency( $key );
		if ( null === $existing ) {
			return $failed;
		}
		$existing_id = (int) $existing->id;
		if ( hash_equals( (string) $existing->payload_hash, $hash ) ) {
			$audited = chilly_partner_keys_audit( $owner_id, $actor_id, $existing_id, 'create', 'duplicate' );
			return array( 'state' => $audited ? 'duplicate' : 'failed', 'key' => chilly_partner_keys_view_of( $existing ) );
		}
		$audited = chilly_partner_keys_audit( $owner_id, $actor_id, $existing_id, 'create', 'mismatch' );
		return array( 'state' => $audited ? 'mismatch' : 'failed', 'key' => array() );
	}
	$key_id  = (int) $wpdb->insert_id;
	$row     = chilly_partner_keys_load( $key_id );
	$audited = chilly_partner_keys_audit( $owner_id, $actor_id, $key_id, 'create', 'active' );
	if ( ! $audited ) {
		return $failed;
	}
	return array(
		'state'  => 'created',
		'key'    => null !== $row ? chilly_partner_keys_view_of( $row ) : array(
			'id'            => $key_id,
			'owner_user_id' => $owner_id,
			'label'         => $label,
			'prefix'        => $prefix,
			'state'         => 'active',
			'created_at'    => '',
			'revoked_at'    => '',
			'last_used_at'  => '',
		),
		'secret' => $secret,
	);
}

/**
 * Reveal one partner API key secret. Internal code only.
 *
 * Always refused, for every actor, including the owner:
 * no plaintext secret is stored anywhere, so there is
 * nothing to reveal after creation. The refused attempt
 * is audited. Metadata is returned only to an actor who
 * may list that owner's keys.
 *
 * @param array<string,mixed> $actor Actor from the service boundary.
 * @return array{state:string,key:array<string,mixed>}
 */
function chilly_partner_keys_reveal( int $key_id, array $actor ): array {
	$failed = array( 'state' => 'failed', 'key' => array() );
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) {
		return $failed;
	}
	require_once __DIR__ . '/src/PartnerApiKeys.php';
	$actor_id = chilly_partner_keys_actor_id( $actor );
	$row      = $key_id > 0 ? chilly_partner_keys_load( $key_id ) : null;
	$owner_id = null !== $row ? (int) $row->owner_user_id : 0;
	$audited  = chilly_partner_keys_audit( $owner_id, $actor_id, $key_id > 0 ? $key_id : 0, 'reveal', 'refused' );
	if ( ! $audited ) {
		return $failed;
	}
	$view = null !== $row
		&& \ChillyLean\PartnerApiKeys::authorizeList( $actor['id'] ?? null, $actor['roles'] ?? null, $actor['can_manage'] ?? null, $owner_id )
		? chilly_partner_keys_view_of( $row ) : array();
	return array( 'state' => 'refused', 'key' => $view );
}

/**
 * List one partner's keys, metadata only. Internal code
 * only. The partner owner themself, or an administrator
 * viewing a named owner, may list; the result never
 * contains a secret or a hash. Listing appends no audit.
 *
 * @param array<string,mixed> $actor Actor from the service boundary.
 * @return array{state:string,keys:array<int,array<string,mixed>>}
 */
function chilly_partner_keys_list( int $owner_id, array $actor ): array {
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) {
		return array( 'state' => 'failed', 'keys' => array() );
	}
	require_once __DIR__ . '/src/PartnerApiKeys.php';
	if ( ! \ChillyLean\PartnerApiKeys::authorizeList( $actor['id'] ?? null, $actor['roles'] ?? null, $actor['can_manage'] ?? null, $owner_id ) ) {
		return array( 'state' => 'forbidden', 'keys' => array() );
	}
	global $wpdb;
	list( $keys, $audit_table, $consent_table ) = chilly_partner_keys_tables();
	unset( $audit_table, $consent_table );
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, owner_user_id, label, prefix, secret_hash, state, idempotency_key, payload_hash, created_at, revoked_at, last_used_at FROM $keys WHERE owner_user_id = %d ORDER BY id ASC", $owner_id ) );
	$views = array();
	if ( is_array( $rows ) ) {
		foreach ( $rows as $row ) {
			$views[] = chilly_partner_keys_view_of( $row );
		}
	}
	return array( 'state' => 'ok', 'keys' => $views );
}

/**
 * Revoke one partner API key. Internal code only.
 *
 * Only the partner owner themself may revoke; an
 * administrator is metadata-only here, so an administrator
 * revoke is forbidden. The conditional update settles
 * races: only a still active key can become revoked, and
 * a repeat revoke is refused. Every outcome is audited.
 *
 * @param array<string,mixed> $actor Actor from the service boundary.
 * @return array{state:string,key:array<string,mixed>}
 */
function chilly_partner_keys_revoke( int $key_id, array $actor ): array {
	$failed = array( 'state' => 'failed', 'key' => array() );
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) {
		return $failed;
	}
	require_once __DIR__ . '/src/PartnerApiKeys.php';
	$actor_id = chilly_partner_keys_actor_id( $actor );
	$row      = $key_id > 0 ? chilly_partner_keys_load( $key_id ) : null;
	if ( null === $row ) {
		$audited = chilly_partner_keys_audit( 0, $actor_id, $key_id > 0 ? $key_id : 0, 'revoke', 'invalid' );
		return array( 'state' => $audited ? 'invalid' : 'failed', 'key' => array() );
	}
	$owner_id = (int) $row->owner_user_id;
	if ( ! \ChillyLean\PartnerApiKeys::authorizeRevoke( $actor['id'] ?? null, $actor['roles'] ?? null, $actor['can_manage'] ?? null, $owner_id ) ) {
		$audited = chilly_partner_keys_audit( $owner_id, $actor_id, $key_id, 'revoke', 'forbidden' );
		return array( 'state' => $audited ? 'forbidden' : 'failed', 'key' => array() );
	}
	global $wpdb;
	list( $keys, $audit_table, $consent_table ) = chilly_partner_keys_tables();
	unset( $audit_table, $consent_table );
	$updated = $wpdb->query( $wpdb->prepare( "UPDATE $keys SET state = 'revoked', revoked_at = %s WHERE id = %d AND state = 'active'", gmdate( 'Y-m-d H:i:s' ), $key_id ) );
	$after   = chilly_partner_keys_load( $key_id );
	$view    = chilly_partner_keys_view_after( $after, chilly_partner_keys_view_of( $row ) );
	if ( 1 === (int) $updated ) {
		$audited = chilly_partner_keys_audit( $owner_id, $actor_id, $key_id, 'revoke', 'revoked' );
		return array( 'state' => $audited ? 'revoked' : 'failed', 'key' => $view );
	}
	$audited = chilly_partner_keys_audit( $owner_id, $actor_id, $key_id, 'revoke', 'refused' );
	return array( 'state' => $audited ? 'refused' : 'failed', 'key' => $view );
}

/**
 * Verify one presented partner API key secret. Internal
 * code only: no public endpoint calls this in this story.
 *
 * The secret is parsed by the core, the key is found by
 * its visible prefix, and the presented hash is compared
 * with hash_equals against the stored hash. Only an
 * active key verifies; a revoked key or a wrong secret
 * fails. A successful verify stamps last_used_at. Every
 * outcome is audited, with no secret or hash recorded.
 *
 * @param array<string,mixed> $actor Actor from the service boundary.
 * @return array{state:string,key:array<string,mixed>}
 */
function chilly_partner_keys_verify( mixed $secret, array $actor ): array {
	$failed = array( 'state' => 'failed', 'key' => array() );
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) {
		return $failed;
	}
	require_once __DIR__ . '/src/PartnerApiKeys.php';
	$actor_id = chilly_partner_keys_actor_id( $actor );
	$parsed   = \ChillyLean\PartnerApiKeys::parseSecret( $secret );
	if ( ! $parsed->isOk() ) {
		$audited = chilly_partner_keys_audit( 0, $actor_id, 0, 'verify', 'invalid' );
		return array( 'state' => $audited ? 'invalid' : 'failed', 'key' => array() );
	}
	$clean  = $parsed->value();
	$row    = chilly_partner_keys_load_by_prefix( (string) $clean['prefix'] );
	if ( null === $row ) {
		$audited = chilly_partner_keys_audit( 0, $actor_id, 0, 'verify', 'failed' );
		return array( 'state' => $audited ? 'failed' : 'failed', 'key' => array() );
	}
	$key_id   = (int) $row->id;
	$owner_id = (int) $row->owner_user_id;
	if ( ! \ChillyLean\PartnerApiKeys::authorizeVerify( $actor['id'] ?? null, $actor['roles'] ?? null, $actor['can_manage'] ?? null, $owner_id ) ) {
		$audited = chilly_partner_keys_audit( $owner_id, $actor_id, $key_id, 'verify', 'forbidden' );
		return array( 'state' => $audited ? 'forbidden' : 'failed', 'key' => array() );
	}
	if ( ! hash_equals( (string) $row->secret_hash, (string) $clean['hash'] ) ) {
		$audited = chilly_partner_keys_audit( $owner_id, $actor_id, $key_id, 'verify', 'failed' );
		return array( 'state' => $audited ? 'failed' : 'failed', 'key' => array() );
	}
	if ( 'active' !== (string) $row->state ) {
		$audited = chilly_partner_keys_audit( $owner_id, $actor_id, $key_id, 'verify', 'refused' );
		return array( 'state' => $audited ? 'refused' : 'failed', 'key' => array() );
	}
	global $wpdb;
	list( $keys, $audit_table, $consent_table ) = chilly_partner_keys_tables();
	unset( $audit_table, $consent_table );
	$stamped = $wpdb->query( $wpdb->prepare( "UPDATE $keys SET last_used_at = %s WHERE id = %d AND state = 'active'", gmdate( 'Y-m-d H:i:s' ), $key_id ) );
	if ( 1 !== (int) $stamped ) {
		$audited = chilly_partner_keys_audit( $owner_id, $actor_id, $key_id, 'verify', 'refused' );
		return array( 'state' => $audited ? 'refused' : 'failed', 'key' => array() );
	}
	$audited = chilly_partner_keys_audit( $owner_id, $actor_id, $key_id, 'verify', 'verified' );
	$after   = chilly_partner_keys_load( $key_id );
	return array(
		'state' => $audited ? 'verified' : 'failed',
		'key'   => null !== $after ? chilly_partner_keys_view_of( $after ) : chilly_partner_keys_view_of( $row ),
	);
}

/**
 * Preview one partner CSV export. Internal code only.
 *
 * Rows arrive from the catalogue gathering layer (the
 * current-user wrapper reads the partner's own published
 * catalogue and markup); the core validates and prices
 * every row through ResellerStore. A successful preview
 * records a one-time consent for this owner and the exact
 * catalogue fingerprint, and returns the consent token
 * once: no download exists before this step. Every
 * outcome is audited.
 *
 * @param array<int,mixed> $rows Raw catalogue rows from the gathering layer.
 * @param array<string,mixed> $actor Actor from the service boundary.
 * @return array{state:string,row_count:int,rows:array<int,array<string,mixed>>,fingerprint:string,consent_token:string}
 */
function chilly_partner_csv_preview( int $owner_id, array $rows, mixed $markup_percent, array $actor ): array {
	$failed = array( 'state' => 'failed', 'row_count' => 0, 'rows' => array(), 'fingerprint' => '', 'consent_token' => '' );
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) {
		return $failed;
	}
	require_once __DIR__ . '/src/PartnerApiKeys.php';
	$actor_id = chilly_partner_keys_actor_id( $actor );
	if ( ! \ChillyLean\PartnerApiKeys::authorizeCsv( $actor['id'] ?? null, $actor['roles'] ?? null, $actor['can_manage'] ?? null, $owner_id ) ) {
		$audited = chilly_partner_keys_audit( $owner_id > 0 ? $owner_id : 0, $actor_id, 0, 'preview', 'forbidden' );
		return array( 'state' => $audited ? 'forbidden' : 'failed', 'row_count' => 0, 'rows' => array(), 'fingerprint' => '', 'consent_token' => '' );
	}
	$preview = \ChillyLean\PartnerApiKeys::buildPreview( $rows, $markup_percent );
	if ( ! $preview->isOk() ) {
		$audited = chilly_partner_keys_audit( $owner_id, $actor_id, 0, 'preview', 'invalid' );
		return array( 'state' => $audited ? 'invalid' : 'failed', 'row_count' => 0, 'rows' => array(), 'fingerprint' => '', 'consent_token' => '' );
	}
	$clean       = $preview->value();
	$fingerprint = (string) $clean['fingerprint'];
	$token       = hash( 'sha256', 'partnercsv-consent|' . $owner_id . '|' . $fingerprint . '|' . bin2hex( random_bytes( 16 ) ) );
	global $wpdb;
	list( $keys, $audit_table, $consent_table ) = chilly_partner_keys_tables();
	unset( $keys, $audit_table );
	$inserted = $wpdb->query(
		$wpdb->prepare(
			"INSERT INTO $consent_table (owner_user_id, fingerprint, token_hash, state) VALUES (%d, %s, %s, 'granted')",
			$owner_id,
			$fingerprint,
			hash( 'sha256', $token )
		)
	);
	if ( 1 !== (int) $inserted ) {
		return $failed;
	}
	$audited = chilly_partner_keys_audit( $owner_id, $actor_id, 0, 'preview', 'previewed' );
	if ( ! $audited ) {
		return $failed;
	}
	return array(
		'state'         => 'preview',
		'row_count'     => (int) $clean['row_count'],
		'rows'          => $clean['rows'],
		'fingerprint'   => $fingerprint,
		'consent_token' => $token,
	);
}

/** Load one stored consent row by token hash, or null. */
function chilly_partner_csv_load_consent( string $token_hash ): ?object {
	global $wpdb;
	list( $keys, $audit_table, $consent_table ) = chilly_partner_keys_tables();
	unset( $keys, $audit_table );
	return $wpdb->get_row( $wpdb->prepare( "SELECT id, owner_user_id, fingerprint, token_hash, state, created_at, used_at FROM $consent_table WHERE token_hash = %s", $token_hash ) );
}

/**
 * Download one partner CSV export. Internal code only.
 *
 * A download is generated only from a granted consent
 * recorded by a preview for this owner: the catalogue is
 * rebuilt and re-fingerprinted at download time, and any
 * change since the preview, a missing or unknown token,
 * or a replay of an already consumed consent is refused
 * and a new preview is required. The consent is consumed
 * by a conditional update before the CSV is built, so it
 * can never download twice. The CSV itself is built by
 * the core from allowlist columns only. Every outcome is
 * audited.
 *
 * @param array<int,mixed> $rows Raw catalogue rows from the gathering layer.
 * @param array<string,mixed> $actor Actor from the service boundary.
 * @return array{state:string,row_count:int,csv:string}
 */
function chilly_partner_csv_download( int $owner_id, array $rows, mixed $markup_percent, mixed $consent_token, array $actor ): array {
	$failed = array( 'state' => 'failed', 'row_count' => 0, 'csv' => '' );
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) {
		return $failed;
	}
	require_once __DIR__ . '/src/PartnerApiKeys.php';
	$actor_id = chilly_partner_keys_actor_id( $actor );
	if ( ! \ChillyLean\PartnerApiKeys::authorizeCsv( $actor['id'] ?? null, $actor['roles'] ?? null, $actor['can_manage'] ?? null, $owner_id ) ) {
		$audited = chilly_partner_keys_audit( $owner_id > 0 ? $owner_id : 0, $actor_id, 0, 'download', 'forbidden' );
		return array( 'state' => $audited ? 'forbidden' : 'failed', 'row_count' => 0, 'csv' => '' );
	}
	$preview = \ChillyLean\PartnerApiKeys::buildPreview( $rows, $markup_percent );
	if ( ! $preview->isOk() ) {
		$audited = chilly_partner_keys_audit( $owner_id, $actor_id, 0, 'download', 'invalid' );
		return array( 'state' => $audited ? 'invalid' : 'failed', 'row_count' => 0, 'csv' => '' );
	}
	$refuse = static function () use ( $owner_id, $actor_id ): array {
		$audited = chilly_partner_keys_audit( $owner_id, $actor_id, 0, 'download', 'refused' );
		return array( 'state' => $audited ? 'refused' : 'failed', 'row_count' => 0, 'csv' => '' );
	};
	if ( ! is_string( $consent_token ) || '' === $consent_token ) {
		return $refuse();
	}
	$consent = chilly_partner_csv_load_consent( hash( 'sha256', $consent_token ) );
	if ( null === $consent || (int) $consent->owner_user_id !== $owner_id ) {
		return $refuse();
	}
	$fingerprint = (string) $preview->value()['fingerprint'];
	if ( ! hash_equals( (string) $consent->fingerprint, $fingerprint ) ) {
		return $refuse();
	}
	if ( 'granted' !== (string) $consent->state ) {
		return $refuse();
	}
	global $wpdb;
	list( $keys, $audit_table, $consent_table ) = chilly_partner_keys_tables();
	unset( $keys, $audit_table );
	$consumed = $wpdb->query( $wpdb->prepare( "UPDATE $consent_table SET state = 'consumed', used_at = %s WHERE id = %d AND state = 'granted'", gmdate( 'Y-m-d H:i:s' ), (int) $consent->id ) );
	if ( 1 !== (int) $consumed ) {
		return $refuse();
	}
	$csv = \ChillyLean\PartnerApiKeys::buildCsv( $rows, $markup_percent );
	if ( ! $csv->isOk() ) {
		return $refuse();
	}
	$audited = chilly_partner_keys_audit( $owner_id, $actor_id, 0, 'download', 'downloaded' );
	return array(
		'state'     => $audited ? 'downloaded' : 'failed',
		'row_count' => (int) $preview->value()['row_count'],
		'csv'       => (string) $csv->value(),
	);
}

/**
 * Gather one partner's own catalogue rows for the CSV
 * services: published WooCommerce products only, through
 * the existing chilly_store_catalogue query (which never
 * reads supplier cost or key meta), with the owner's
 * markup from the chilly_markup_percent user meta, the
 * same source Story 147 uses.
 *
 * @return array{0:array<int,array<string,mixed>>,1:int} Rows and markup percent.
 */
function chilly_partner_csv_catalogue( int $owner_id ): array {
	$markup = (int) get_user_meta( $owner_id, 'chilly_markup_percent', true );
	$rows   = array();
	foreach ( chilly_store_catalogue( 100 ) as $item ) {
		$rows[] = array(
			'product_id'  => (int) $item['product_id'],
			'destination' => (string) $item['destination'],
			'plan'        => (string) $item['plan'],
			'base_cents'  => (int) $item['base_cents'],
			'currency'    => 'USD',
		);
	}
	return array( $rows, $markup );
}

/**
 * WordPress boundary helpers: the actor comes from the
 * current user and capability, never from request data.
 *
 * @param array<string,mixed> $request Untrusted request, shape enforced by create.
 * @return array{state:string,key:array<string,mixed>,secret?:string}
 */
function chilly_partner_keys_create_current_user( array $request ): array {
	$user  = wp_get_current_user();
	$actor = array(
		'id'         => (int) $user->ID,
		'roles'      => $user->roles,
		'can_manage' => current_user_can( 'manage_options' ),
	);
	return chilly_partner_keys_create( $request, $actor );
}

/** @return array{state:string,keys:array<int,array<string,mixed>>} */
function chilly_partner_keys_list_current_user( int $owner_id ): array {
	$user  = wp_get_current_user();
	$actor = array(
		'id'         => (int) $user->ID,
		'roles'      => $user->roles,
		'can_manage' => current_user_can( 'manage_options' ),
	);
	return chilly_partner_keys_list( $owner_id, $actor );
}

/** @return array{state:string,key:array<string,mixed>} */
function chilly_partner_keys_reveal_current_user( int $key_id ): array {
	$user  = wp_get_current_user();
	$actor = array(
		'id'         => (int) $user->ID,
		'roles'      => $user->roles,
		'can_manage' => current_user_can( 'manage_options' ),
	);
	return chilly_partner_keys_reveal( $key_id, $actor );
}

/** @return array{state:string,key:array<string,mixed>} */
function chilly_partner_keys_revoke_current_user( int $key_id ): array {
	$user  = wp_get_current_user();
	$actor = array(
		'id'         => (int) $user->ID,
		'roles'      => $user->roles,
		'can_manage' => current_user_can( 'manage_options' ),
	);
	return chilly_partner_keys_revoke( $key_id, $actor );
}

/** @return array{state:string,key:array<string,mixed>} */
function chilly_partner_keys_verify_current_user( mixed $secret ): array {
	$user  = wp_get_current_user();
	$actor = array(
		'id'         => (int) $user->ID,
		'roles'      => $user->roles,
		'can_manage' => current_user_can( 'manage_options' ),
	);
	return chilly_partner_keys_verify( $secret, $actor );
}

/** @return array{state:string,row_count:int,rows:array<int,array<string,mixed>>,fingerprint:string,consent_token:string} */
function chilly_partner_csv_preview_current_user( int $owner_id ): array {
	$user  = wp_get_current_user();
	$actor = array(
		'id'         => (int) $user->ID,
		'roles'      => $user->roles,
		'can_manage' => current_user_can( 'manage_options' ),
	);
	list( $rows, $markup ) = chilly_partner_csv_catalogue( $owner_id );
	return chilly_partner_csv_preview( $owner_id, $rows, $markup, $actor );
}

/** @return array{state:string,row_count:int,csv:string} */
function chilly_partner_csv_download_current_user( int $owner_id, mixed $consent_token ): array {
	$user  = wp_get_current_user();
	$actor = array(
		'id'         => (int) $user->ID,
		'roles'      => $user->roles,
		'can_manage' => current_user_can( 'manage_options' ),
	);
	list( $rows, $markup ) = chilly_partner_csv_catalogue( $owner_id );
	return chilly_partner_csv_download( $owner_id, $rows, $markup, $consent_token, $actor );
}

/**
 * Story 169 proof, once, test2 only, throwaway partner
 * 999070, other partner 999071, administrator 999072 and
 * customer 999073. A key is created by the partner owner
 * and its secret is returned once; a duplicate replay and
 * two reveal attempts return no secret; list is isolated
 * to the owner with administrator metadata access; a
 * verify succeeds while the key is active, the owner
 * revokes it, and a verify after revoke is refused. The
 * CSV preview covers two fixture catalogue rows priced at
 * markup 10 (1100 and 2200 cents through
 * ResellerStore::priceCents); a download needs the
 * preview consent, a replayed consent fails, and a
 * download after the catalogue changed since preview is
 * refused. Every audited outcome for the fixture owner is
 * counted: the expected audit delta is 25, derived row
 * by row in execution order as create active 1, create
 * duplicate 1, create mismatch 1, create invalid 1,
 * create forbidden 3 (another partner, an administrator
 * and an anonymous actor creating for this owner; the
 * customer-self forbidden create audits under the
 * customer, not this owner), reveal refused 2, verify
 * failed 1 (the wrong secret), verify verified 1, verify
 * forbidden 1 (another partner), revoke forbidden 3
 * (another partner, an administrator and an anonymous
 * actor), revoke revoked 1, revoke refused 1 (the repeat
 * revoke), verify refused 1 (the verify after revoke),
 * preview previewed 2 (the first preview and the second
 * preview taken before the changed-catalogue download),
 * preview forbidden 1 (another partner), download
 * refused 3 (no consent, replayed consent, changed
 * fingerprint) and download downloaded 1. That is
 * 7 create + 2 reveal + 4 verify + 5 revoke + 3 preview
 * + 4 download = 25. Listing appends no audit.
 *
 * Failure-safe (Story 166 lesson): the wrapper guards the
 * whole proof, a failure records diagnostics in the proof
 * record and never breaks the site, and a failed record
 * does not block a retry: only a record with complete = 1
 * makes later loads skip the proof.
 */
function chilly_partner_keys_proof(): void {
	$recorded = get_option( 'chilly_partner_keys_proof_v1' );
	if ( is_array( $recorded ) && 1 === (int) ( $recorded['complete'] ?? 0 ) ) { return; }
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) { return; }
	try {
		chilly_partner_keys_proof_run();
	} catch ( \Throwable $error ) {
		$diagnostics = (string) preg_replace( '/[^A-Za-z0-9 _.:-]/', '', get_class( $error ) . ': ' . $error->getMessage() );
		update_option(
			'chilly_partner_keys_proof_v1',
			array(
				'complete'         => 0,
				'diagnostics'      => substr( $diagnostics, 0, 200 ),
				'created'          => 0,
				'secret_once'      => 0,
				'duplicate'        => 0,
				'mismatch'         => 0,
				'invalid'          => 0,
				'forbidden'        => 0,
				'reveal'           => 0,
				'list'             => 0,
				'verify'           => 0,
				'revoked'          => 0,
				'csv_rows'         => 0,
				'preview'          => 0,
				'consent_required' => 0,
				'download'         => 0,
				'replay'           => 0,
				'fingerprint'      => 0,
				'redacted'         => 0,
				'audit'            => 0,
				'migration'        => 0,
				'downgrade'        => 0,
				'schema'           => (int) get_option( 'chilly_partner_keys_schema_version', 0 ),
			)
		);
	}
}

/** Story 169 proof body; the wrapper above owns the failure guard. */
function chilly_partner_keys_proof_run(): void {
	require_once __DIR__ . '/src/PartnerApiKeys.php';
	global $wpdb;
	list( $keys, $audit_table, $consent_table ) = chilly_partner_keys_tables();
	unset( $consent_table );
	$user     = 999070;
	$owner    = array( 'id' => $user, 'roles' => array( 'chilly_reseller' ), 'can_manage' => false );
	$other    = array( 'id' => 999071, 'roles' => array( 'chilly_reseller' ), 'can_manage' => false );
	$admin    = array( 'id' => 999072, 'roles' => array( 'administrator' ), 'can_manage' => true );
	$customer = array( 'id' => 999073, 'roles' => array( 'customer' ), 'can_manage' => false );
	$anon     = array( 'id' => 0, 'roles' => array(), 'can_manage' => false );
	$audit_before = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $audit_table WHERE owner_user_id = %d", $user ) );
	$make_key = static fn( int $owner_id, string $label, string $idem ): array => array(
		'owner_user_id'   => $owner_id,
		'label'           => $label,
		'idempotency_key' => $idem,
	);
	// Create: the secret comes back exactly once, here.
	$create1 = chilly_partner_keys_create( $make_key( $user, 'Proof key', 'story169-proof-key-1' ), $owner );
	$key1_id = (int) ( $create1['key']['id'] ?? 0 );
	$secret  = (string) ( $create1['secret'] ?? '' );
	$stored  = $key1_id > 0 ? chilly_partner_keys_load( $key1_id ) : null;
	$created_ok = 'created' === $create1['state'] && $key1_id > 0 ? 1 : 0;
	$secret_once_ok = 1 === $created_ok && '' !== $secret
		&& \ChillyLean\PartnerApiKeys::parseSecret( $secret )->isOk()
		&& null !== $stored
		&& hash_equals( (string) $stored->secret_hash, hash( 'sha256', $secret ) )
		&& (string) $stored->prefix === (string) ( $create1['key']['prefix'] ?? '' )
		&& (string) $stored->prefix === \ChillyLean\PartnerApiKeys::prefixOf( $secret ) ? 1 : 0;
	$stored_hash = null !== $stored ? (string) $stored->secret_hash : '';
	// Replay with the same payload: duplicate, metadata only.
	$duplicate_create = chilly_partner_keys_create( $make_key( $user, 'Proof key', 'story169-proof-key-1' ), $owner );
	$rows_for_key1 = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $keys WHERE idempotency_key = %s", 'story169-proof-key-1' ) );
	$duplicate_ok = 'duplicate' === $duplicate_create['state'] && 1 === $rows_for_key1
		&& $key1_id === (int) ( $duplicate_create['key']['id'] ?? 0 )
		&& ! isset( $duplicate_create['secret'] ) ? 1 : 0;
	// Same key, different label: mismatch, no secret.
	$mismatch_create = chilly_partner_keys_create( $make_key( $user, 'Other label', 'story169-proof-key-1' ), $owner );
	$mismatch_ok = 'mismatch' === $mismatch_create['state'] && ! isset( $mismatch_create['secret'] ) ? 1 : 0;
	// One invalid create: an empty label never passes.
	$invalid_create = chilly_partner_keys_create( $make_key( $user, '', 'story169-proof-invalid-1' ), $owner );
	$invalid_count = 'invalid' === $invalid_create['state'] ? 1 : 0;
	// Forbidden creates: another partner, an administrator
	// and an anonymous actor for this owner, plus a customer
	// creating for themself in the wrong role.
	$forbidden_count = 0;
	foreach ( array(
		chilly_partner_keys_create( $make_key( $user, 'Proof key', 'story169-proof-forbidden-1' ), $other ),
		chilly_partner_keys_create( $make_key( $user, 'Proof key', 'story169-proof-forbidden-2' ), $admin ),
		chilly_partner_keys_create( $make_key( $user, 'Proof key', 'story169-proof-forbidden-3' ), $anon ),
		chilly_partner_keys_create( $make_key( 999073, 'Proof key', 'story169-proof-forbidden-4' ), $customer ),
	) as $forbidden_result ) {
		if ( 'forbidden' === $forbidden_result['state'] ) { ++$forbidden_count; }
	}
	// Double reveal: both attempts refused, no secret ever.
	$reveal1 = chilly_partner_keys_reveal( $key1_id, $owner );
	$reveal2 = chilly_partner_keys_reveal( $key1_id, $owner );
	$reveal_ok = 'refused' === $reveal1['state'] && 'refused' === $reveal2['state']
		&& ! chilly_partner_keys_result_has_secret( $reveal1 ) && ! chilly_partner_keys_result_has_secret( $reveal2 ) ? 1 : 0;
	// List isolation: the owner and an administrator see
	// metadata; another partner and a customer are refused.
	$list_owner = chilly_partner_keys_list( $user, $owner );
	$list_other = chilly_partner_keys_list( $user, $other );
	$list_admin = chilly_partner_keys_list( $user, $admin );
	$list_customer = chilly_partner_keys_list( 999073, $customer );
	$list_ok = 'ok' === $list_owner['state'] && 1 === count( $list_owner['keys'] )
		&& $key1_id === (int) ( $list_owner['keys'][0]['id'] ?? 0 )
		&& 'forbidden' === $list_other['state'] && array() === $list_other['keys']
		&& 'ok' === $list_admin['state'] && 1 === count( $list_admin['keys'] )
		&& 'forbidden' === $list_customer['state'] ? 1 : 0;
	// Verify: a wrong secret fails, the real secret verifies
	// and stamps last_used_at, another partner is forbidden.
	$wrong_secret = substr( $secret, 0, -1 ) . ( str_ends_with( $secret, 'a' ) ? 'b' : 'a' );
	$verify_wrong = chilly_partner_keys_verify( $wrong_secret, $owner );
	$verify_ok_result = chilly_partner_keys_verify( $secret, $owner );
	$verify_other = chilly_partner_keys_verify( $secret, $other );
	if ( 'forbidden' === $verify_other['state'] ) { ++$forbidden_count; }
	$verify_ok = 'failed' === $verify_wrong['state']
		&& 'verified' === $verify_ok_result['state']
		&& '' !== (string) ( $verify_ok_result['key']['last_used_at'] ?? '' ) ? 1 : 0;
	// Revoke: another partner, an administrator and an
	// anonymous actor are forbidden and receive an empty
	// key, the owner revokes, a repeat is refused and
	// the revoked key no longer verifies.
	$revoke_other = chilly_partner_keys_revoke( $key1_id, $other );
	if ( 'forbidden' === $revoke_other['state'] ) { ++$forbidden_count; }
	$revoke_admin = chilly_partner_keys_revoke( $key1_id, $admin );
	if ( 'forbidden' === $revoke_admin['state'] ) { ++$forbidden_count; }
	$revoke_anon = chilly_partner_keys_revoke( $key1_id, $anon );
	if ( 'forbidden' === $revoke_anon['state'] ) { ++$forbidden_count; }
	$revoke_owner = chilly_partner_keys_revoke( $key1_id, $owner );
	$revoke_again = chilly_partner_keys_revoke( $key1_id, $owner );
	$verify_revoked = chilly_partner_keys_verify( $secret, $owner );
	$revoked_ok = 'revoked' === $revoke_owner['state'] && 'refused' === $revoke_again['state']
		&& 'refused' === $verify_revoked['state']
		&& 'forbidden' === $revoke_other['state'] && array() === $revoke_other['key']
		&& 'forbidden' === $revoke_admin['state'] && array() === $revoke_admin['key']
		&& 'forbidden' === $revoke_anon['state'] && array() === $revoke_anon['key'] ? 1 : 0;
	// CSV: two fixture catalogue rows at markup 10, priced
	// by ResellerStore::priceCents to 1100 and 2200. The
	// second plan name starts with an equals sign so the
	// spreadsheet formula guard is exercised.
	$csv_rows = array(
		array( 'product_id' => 501, 'destination' => 'Japan', 'plan' => 'Japan 5GB 30 days', 'base_cents' => 1000, 'currency' => 'USD' ),
		array( 'product_id' => 502, 'destination' => 'France', 'plan' => '=SUM(A1:A2) promo', 'base_cents' => 2000, 'currency' => 'USD' ),
	);
	$preview1 = chilly_partner_csv_preview( $user, $csv_rows, 10, $owner );
	$preview_ok = 'preview' === $preview1['state'] && 2 === (int) $preview1['row_count']
		&& 1100 === (int) ( $preview1['rows'][0]['price_cents'] ?? 0 )
		&& 2200 === (int) ( $preview1['rows'][1]['price_cents'] ?? 0 )
		&& '' !== (string) $preview1['consent_token'] ? 1 : 0;
	$csv_row_count = (int) $preview1['row_count'];
	$preview_other = chilly_partner_csv_preview( $user, $csv_rows, 10, $other );
	if ( 'forbidden' === $preview_other['state'] ) { ++$forbidden_count; }
	// No download without a real consent.
	$download_no_consent = chilly_partner_csv_download( $user, $csv_rows, 10, 'story169-bogus-token', $owner );
	$consent_required_ok = 'refused' === $download_no_consent['state'] && '' === $download_no_consent['csv'] ? 1 : 0;
	// Download after consent: own rows only, allowlist
	// columns, formula guard applied, no supplier markers.
	$token1 = (string) $preview1['consent_token'];
	$download1 = chilly_partner_csv_download( $user, $csv_rows, 10, $token1, $owner );
	$csv_text = (string) $download1['csv'];
	$download_ok = 'downloaded' === $download1['state'] && 2 === (int) $download1['row_count']
		&& str_starts_with( $csv_text, "product_id,destination,plan,price_cents,currency\n" )
		&& str_contains( $csv_text, "501,Japan,Japan 5GB 30 days,1100,USD\n" )
		&& str_contains( $csv_text, "'=SUM(A1:A2) promo,2200,USD" )
		&& ! str_contains( $csv_text, 'base_cents' )
		&& ! str_contains( $csv_text, 'supplier' ) ? 1 : 0;
	// A replayed consent can never download twice.
	$download_replay = chilly_partner_csv_download( $user, $csv_rows, 10, $token1, $owner );
	$replay_ok = 'refused' === $download_replay['state'] && '' === $download_replay['csv'] ? 1 : 0;
	// A changed catalogue since preview refuses the
	// download and requires a new preview.
	$preview2 = chilly_partner_csv_preview( $user, $csv_rows, 10, $owner );
	$changed_rows = $csv_rows;
	$changed_rows[0]['plan'] = 'Japan 10GB 30 days';
	$download_changed = chilly_partner_csv_download( $user, $changed_rows, 10, (string) $preview2['consent_token'], $owner );
	$fingerprint_ok = 'preview' === $preview2['state'] && 'refused' === $download_changed['state']
		&& '' === $download_changed['csv'] ? 1 : 0;
	// Redaction proof: no secret, hash or forbidden field
	// appears in any returned surface after creation.
	$surfaces = (string) wp_json_encode( array( $duplicate_create, $mismatch_create, $reveal1, $reveal2, $list_owner, $list_admin, $verify_ok_result, $revoke_other, $revoke_admin, $revoke_anon, $revoke_owner, $preview1, $download1 ) );
	$redacted = 1;
	foreach ( array( $secret, $stored_hash, 'secret_hash', 'payload_hash', 'supplier', 'activation', 'base_cents' ) as $needle ) {
		if ( '' !== $needle && false !== stripos( $surfaces, $needle ) ) {
			$redacted = 0;
		}
	}
	$audit_after = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $audit_table WHERE owner_user_id = %d", $user ) );
	$audit_delta = $audit_after - $audit_before;
	$audit_ok    = 25 === $audit_delta ? 1 : 0;
	// Migration repeat changes nothing.
	list( $keys_again, $audit_again, $consent_again ) = chilly_partner_keys_tables();
	unset( $keys_again, $audit_again, $consent_again );
	$rows_before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $keys" ) + (int) $wpdb->get_var( "SELECT COUNT(*) FROM $audit_table" );
	chilly_partner_keys_migrate();
	chilly_partner_keys_migrate();
	$rows_after = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $keys" ) + (int) $wpdb->get_var( "SELECT COUNT(*) FROM $audit_table" );
	$migration_ok = $rows_before === $rows_after
		&& \ChillyLean\PartnerApiKeys::SCHEMA_VERSION === (int) get_option( 'chilly_partner_keys_schema_version', 0 ) ? 1 : 0;
	// Downgrade proof on shadow tables from the same DDL.
	$shadow_keys    = $wpdb->prefix . 'chilly_partner_keys_shadow169';
	$shadow_audit   = $wpdb->prefix . 'chilly_partner_keys_audit_shadow169';
	$shadow_consent = $wpdb->prefix . 'chilly_partner_csv_consents_shadow169';
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	foreach ( \ChillyLean\PartnerApiKeys::dropSql( $shadow_keys, $shadow_audit, $shadow_consent ) as $statement ) {
		$wpdb->query( $statement );
	}
	foreach ( \ChillyLean\PartnerApiKeys::createSql( $shadow_keys, $shadow_audit, $shadow_consent, $wpdb->get_charset_collate() ) as $statement ) {
		dbDelta( $statement );
	}
	foreach ( \ChillyLean\PartnerApiKeys::dropSql( $shadow_keys, $shadow_audit, $shadow_consent ) as $statement ) {
		$wpdb->query( $statement );
	}
	$downgrade_ok = null === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $shadow_keys ) ) )
		&& null === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $shadow_audit ) ) )
		&& null === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $shadow_consent ) ) ) ? 1 : 0;
	$record = array(
		'complete'         => 1,
		'diagnostics'      => '',
		'created'          => $created_ok,
		'secret_once'      => $secret_once_ok,
		'duplicate'        => $duplicate_ok,
		'mismatch'         => $mismatch_ok,
		'invalid'          => $invalid_count,
		'forbidden'        => $forbidden_count,
		'reveal'           => $reveal_ok,
		'list'             => $list_ok,
		'verify'           => $verify_ok,
		'revoked'          => $revoked_ok,
		'csv_rows'         => $csv_row_count,
		'preview'          => $preview_ok,
		'consent_required' => $consent_required_ok,
		'download'         => $download_ok,
		'replay'           => $replay_ok,
		'fingerprint'      => $fingerprint_ok,
		'redacted'         => $redacted,
		'audit'            => $audit_delta,
		'migration'        => $migration_ok,
		'downgrade'        => $downgrade_ok,
		'schema'           => (int) get_option( 'chilly_partner_keys_schema_version', 0 ),
	);
	if ( 1 !== $created_ok || 1 !== $secret_once_ok || 1 !== $duplicate_ok || 1 !== $mismatch_ok
		|| 1 !== $invalid_count || 9 !== $forbidden_count || 1 !== $reveal_ok
		|| 1 !== $list_ok || 1 !== $verify_ok || 1 !== $revoked_ok
		|| 2 !== $csv_row_count || 1 !== $preview_ok || 1 !== $consent_required_ok
		|| 1 !== $download_ok || 1 !== $replay_ok || 1 !== $fingerprint_ok
		|| 1 !== $redacted || 1 !== $audit_ok || 1 !== $migration_ok || 1 !== $downgrade_ok ) {
		$failed_checks = array();
		foreach ( array(
			'created'          => $created_ok,
			'secret_once'      => $secret_once_ok,
			'duplicate'        => $duplicate_ok,
			'mismatch'         => $mismatch_ok,
			'invalid'          => 1 === $invalid_count ? 1 : 0,
			'forbidden'        => 9 === $forbidden_count ? 1 : 0,
			'reveal'           => $reveal_ok,
			'list'             => $list_ok,
			'verify'           => $verify_ok,
			'revoked'          => $revoked_ok,
			'csv_rows'         => 2 === $csv_row_count ? 1 : 0,
			'preview'          => $preview_ok,
			'consent_required' => $consent_required_ok,
			'download'         => $download_ok,
			'replay'           => $replay_ok,
			'fingerprint'      => $fingerprint_ok,
			'redacted'         => $redacted,
			'audit'            => $audit_ok,
			'migration'        => $migration_ok,
			'downgrade'        => $downgrade_ok,
		) as $check_name => $check_ok ) {
			if ( 1 !== $check_ok ) {
				$failed_checks[] = $check_name;
			}
		}
		$diagnostics = (string) preg_replace( '/[^A-Za-z0-9 _.:-]/', '', 'check failed: ' . implode( ', ', $failed_checks ) );
		$record['complete']    = 0;
		$record['diagnostics'] = substr( $diagnostics, 0, 200 );
		update_option( 'chilly_partner_keys_proof_v1', $record );
		return;
	}
	update_option( 'chilly_partner_keys_proof_v1', $record );
}
add_action( 'plugins_loaded', 'chilly_partner_keys_proof', 33 );

/** Story 169 proof marker for smoke; unknown renders fail values. */
function chilly_partner_keys_marker(): void {
	if ( ! function_exists( 'chilly_catalogue_host_ok' ) || ! chilly_catalogue_host_ok() ) { return; }
	$p = get_option( 'chilly_partner_keys_proof_v1', array() );
	$g = static fn( string $k ): string => is_array( $p ) && isset( $p[ $k ] ) ? (string) (int) $p[ $k ] : 'unknown';
	echo '<p data-partner-keys-proof="1" data-complete="' . esc_attr( $g( 'complete' ) )
		. '" data-created="' . esc_attr( $g( 'created' ) )
		. '" data-secret-once="' . esc_attr( $g( 'secret_once' ) )
		. '" data-duplicate="' . esc_attr( $g( 'duplicate' ) )
		. '" data-mismatch="' . esc_attr( $g( 'mismatch' ) )
		. '" data-invalid="' . esc_attr( $g( 'invalid' ) )
		. '" data-forbidden="' . esc_attr( $g( 'forbidden' ) )
		. '" data-reveal="' . esc_attr( $g( 'reveal' ) )
		. '" data-list="' . esc_attr( $g( 'list' ) )
		. '" data-verify="' . esc_attr( $g( 'verify' ) )
		. '" data-revoked="' . esc_attr( $g( 'revoked' ) )
		. '" data-csv-rows="' . esc_attr( $g( 'csv_rows' ) )
		. '" data-preview="' . esc_attr( $g( 'preview' ) )
		. '" data-consent-required="' . esc_attr( $g( 'consent_required' ) )
		. '" data-download="' . esc_attr( $g( 'download' ) )
		. '" data-replay="' . esc_attr( $g( 'replay' ) )
		. '" data-fingerprint="' . esc_attr( $g( 'fingerprint' ) )
		. '" data-redacted="' . esc_attr( $g( 'redacted' ) )
		. '" data-audit="' . esc_attr( $g( 'audit' ) )
		. '" data-migration="' . esc_attr( $g( 'migration' ) )
		. '" data-downgrade="' . esc_attr( $g( 'downgrade' ) )
		. '" data-schema="' . esc_attr( $g( 'schema' ) )
		. '" data-dry-run="1" hidden>partner keys proof</p>';
}
add_action( 'wp_footer', 'chilly_partner_keys_marker', 40 );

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

/** Story 92: activate the separate chatbot plugin on test2 only, so
 * its dry-run preview renders after deploy. Other hosts untouched;
 * the chatbot itself stays disabled and dry-run by default. */
function chilly_ensure_chatbot_plugin(): void {
	if ( ! chilly_catalogue_host_ok()
		|| ! file_exists( WP_PLUGIN_DIR . '/chilly-chatbot/chilly-chatbot.php' ) ) {
		return;
	}
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	if ( ! is_plugin_active( 'chilly-chatbot/chilly-chatbot.php' ) ) {
		activate_plugin( 'chilly-chatbot/chilly-chatbot.php' );
	}
}
add_action( 'init', 'chilly_ensure_chatbot_plugin', 6 );
/** Activate autocomplete plugin on test2 only. */
function chilly_ensure_autocomplete_plugin(): void {
	if ( ! chilly_catalogue_host_ok() || ! file_exists( WP_PLUGIN_DIR . '/chilly-autocomplete/chilly-autocomplete.php' ) ) { return; }
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	if ( ! is_plugin_active( 'chilly-autocomplete/chilly-autocomplete.php' ) ) { activate_plugin( 'chilly-autocomplete/chilly-autocomplete.php' ); }
}
add_action( 'init', 'chilly_ensure_autocomplete_plugin', 6 );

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

/**
 * Story 29 migration: code slugs -> readable name slugs, plain code
 * wins clean slug, two-phase temp slugs so swaps cannot collide.
 * Idempotent; flag only when every rename succeeds. Story 71: when
 * the sync writer calls this, its heartbeat runs through both rename
 * phases (previously heartbeat-free, so a slow migration could look
 * like a dead writer and be reconciled mid-sync); a lost heartbeat
 * aborts the migration for the new writer to redo.
 *
 * @param null|callable(): bool $heartbeat Sync lock heartbeat, if any.
 */
function chilly_destination_slug_migrate( bool $force = false, ?callable $heartbeat = null ): void {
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
		if ( null !== $heartbeat && ! $heartbeat() ) { return; } // Lock lost.
		list( $term, $code ) = $by_id[ $id ];
		update_term_meta( $id, '_chilly_location_code', $code );
		if ( '' === (string) get_term_meta( $id, '_chilly_old_slug', true ) ) {
			update_term_meta( $id, '_chilly_old_slug', strtolower( $code ) );
		}
		if ( $term->slug !== $slug && is_wp_error( wp_update_term( $id, 'product_cat', array( 'slug' => 'chilly-tmp-' . $id ) ) ) ) { $ok = false; }
	}
	foreach ( $targets as $id => $slug ) {
		if ( null !== $heartbeat && ! $heartbeat() ) { return; } // Lock lost.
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
 * Story 70: live catalogue counts, derived from the database on
 * every read. Destinations are supplier destination categories
 * (term meta location code) holding at least one published supplier
 * product; categories are all such destination categories. The
 * stored option never supplies destinations: an interrupted sync
 * used to leave destinations missing and the marker rendered 0
 * beside 226 live categories.
 *
 * @return array{published: int|null, destinations: int|null, categories: int|null}
 */
function chilly_catalogue_live_counts_nullable(): array {
	global $wpdb;
	// Story 76 rewrite (DEF-037): capture the database error after
	// EACH query. A later successful query clears last_error, so one
	// check at the end can mask an unreadable count as zero. An
	// unreadable count is null (unknown), never zero.
	$published = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = %s AND pm.meta_value = %s WHERE p.post_type = %s AND p.post_status = %s", '_chilly_supplier', 'esimaccess', 'product', 'publish' ) );
	$published_ok = '' === chilly_db_last_error() && null !== $published && is_numeric( $published );
	$categories = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT tt.term_id) FROM {$wpdb->term_taxonomy} tt INNER JOIN {$wpdb->termmeta} tm ON tm.term_id = tt.term_id AND tm.meta_key = %s WHERE tt.taxonomy = %s", '_chilly_location_code', 'product_cat' ) );
	$categories_ok = '' === chilly_db_last_error() && null !== $categories && is_numeric( $categories );
	$destinations = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT tt.term_id) FROM {$wpdb->term_taxonomy} tt INNER JOIN {$wpdb->termmeta} tm ON tm.term_id = tt.term_id AND tm.meta_key = %s INNER JOIN {$wpdb->term_relationships} tr ON tr.term_taxonomy_id = tt.term_taxonomy_id INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id AND p.post_type = %s AND p.post_status = %s INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = %s AND pm.meta_value = %s WHERE tt.taxonomy = %s", '_chilly_location_code', 'product', 'publish', '_chilly_supplier', 'esimaccess', 'product_cat' ) );
	$destinations_ok = '' === chilly_db_last_error() && null !== $destinations && is_numeric( $destinations );
	return array(
		'published'    => $published_ok ? (int) $published : null,
		'destinations' => $destinations_ok ? (int) $destinations : null,
		'categories'   => $categories_ok ? (int) $categories : null,
	);
}

/**
 * Integer wrapper for existing callers; unknown reads as 0 here.
 * Backup manifest uses the nullable counts directly.
 *
 * @return array{published: int, destinations: int, categories: int}
 */
function chilly_catalogue_live_counts(): array {
	$counts = chilly_catalogue_live_counts_nullable();
	return array(
		'published'    => (int) ( $counts['published'] ?? 0 ),
		'destinations' => (int) ( $counts['destinations'] ?? 0 ),
		'categories'   => (int) ( $counts['categories'] ?? 0 ),
	);
}

/**
 * Story 70: stored sync record plus truthfully derived state.
 * Complete requires the finished flag and consistent live counts;
 * anything else is importing (active lock only), failed,
 * incomplete with a reason, or unknown. Never fake complete.
 *
 * @return array{stored: array<string,mixed>, state: string, reason: string, finished: bool, published: int, total: int, destinations: int, categories: int, lock_at: int, lock_active: bool, lock_age: int}
 */
function chilly_catalogue_derived( bool $fresh = false ): array {
	static $cache = null;
	if ( null !== $cache && ! $fresh ) {
		return $cache;
	}
	require_once __DIR__ . '/src/EsimAccessCatalogue.php';
	$stored = get_option( 'chilly_catalogue_sync_v1', array() );
	$stored = is_array( $stored ) ? $stored : array();
	$counts = chilly_catalogue_live_counts();
	$lock_at = (int) get_option( 'chilly_catalogue_sync_lock', 0 );
	// Story 71: heartbeat age 0-179s is a live writer; absent, stale
	// or future-dated proves no live writer (see lockActive).
	$lock_active = \ChillyLean\EsimAccessCatalogue::lockActive( $lock_at, time() );
	$derived = \ChillyLean\EsimAccessCatalogue::deriveState(
		isset( $stored['state'] ) ? (string) $stored['state'] : 'unknown',
		1 === (int) ( $stored['finished'] ?? 0 ),
		$counts['published'],
		isset( $stored['total'] ) ? (int) $stored['total'] : 0,
		$counts['destinations'],
		$counts['categories'],
		$lock_active
	);
	$cache = array(
		'stored'       => $stored,
		'state'        => $derived['state'],
		'reason'       => $derived['reason'],
		'finished'     => $derived['finished'],
		'published'    => $counts['published'],
		'total'        => isset( $stored['total'] ) ? (int) $stored['total'] : 0,
		'destinations' => $counts['destinations'],
		'categories'   => $counts['categories'],
		'lock_at'      => $lock_at,
		'lock_active'  => $lock_active,
		'lock_age'     => $lock_at > 0 ? time() - $lock_at : -1,
	);
	return $cache;
}

/**
 * Story 71 helper audit: raw option value straight from the options
 * table, bypassing the object cache, for compare-and-swap writes.
 * Null means the option row does not exist.
 */
function chilly_catalogue_option_raw( string $name ): ?string {
	global $wpdb;
	$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ); // phpcs:ignore
	return is_string( $raw ) ? $raw : null;
}

/** Story 71: drop cached option copies after a direct-table write. */
function chilly_catalogue_option_cache_clear( string $name ): void {
	wp_cache_delete( $name, 'options' );
	wp_cache_delete( 'alloptions', 'options' );
}

/**
 * Story 71 compare-and-swap option write: the row is updated only
 * while it still holds the exact raw value the caller read (or, when
 * that read found no row, inserted only if still absent). A writer
 * that changed the value in between wins; the caller aborts and
 * never overwrites a live import record. Returns true when written.
 *
 * @param mixed $value New option value (serialized as WordPress does).
 */
function chilly_catalogue_cas_option( string $name, ?string $old_raw, mixed $value ): bool {
	global $wpdb;
	$new_raw = maybe_serialize( $value );
	if ( null === $old_raw ) {
		$written = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $new_raw ) ); // phpcs:ignore
	} else {
		$written = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $new_raw, $name, $old_raw ) ); // phpcs:ignore
	}
	if ( 1 !== (int) $written ) {
		return false;
	}
	chilly_catalogue_option_cache_clear( $name );
	return true;
}

/**
 * Story 71 compare-and-delete: remove an option row only while it
 * still holds the exact value read, so a stale lock clear can never
 * delete a live writer's heartbeat that replaced it in the window.
 */
function chilly_catalogue_delete_option_if( string $name, string $expected_raw ): bool {
	global $wpdb;
	$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $expected_raw ) ); // phpcs:ignore
	if ( 1 !== (int) $deleted ) {
		return false;
	}
	chilly_catalogue_option_cache_clear( $name );
	return true;
}

/**
 * Story 71 sync heartbeat: refresh the lock at most every 30
 * seconds, compare-and-swap from the value this writer last wrote.
 * False means ownership was lost (a stale takeover replaced the
 * lock while this writer stalled); the writer must stop writing
 * catalogue state instead of resurrecting or stealing the lock.
 */
function chilly_catalogue_heartbeat( int &$last_beat ): bool {
	$now = time();
	if ( $now - $last_beat < 30 ) {
		return true; // Still inside the 180 second active window.
	}
	if ( ! chilly_catalogue_cas_option( 'chilly_catalogue_sync_lock', (string) $last_beat, (string) $now ) ) {
		return false;
	}
	$last_beat = $now;
	return true;
}

/**
 * Story 71 per-package content proof for promotion: every current
 * supplier package must already exist published with the exact
 * catalogue hash, supplier, SKU, price, visibility and dry-run
 * invariants the sync fast path checks. Counts and provenance alone
 * never prove this (same-total snapshot change, writer died before
 * the upserts, stale content beside matching counts). The caller
 * also requires published equals total, so an extra published
 * supplier product beside every verified package cannot hide.
 */
function chilly_catalogue_content_verified( int $total ): bool {
	if ( $total <= 0 ) {
		return false;
	}
	require_once __DIR__ . '/src/EsimAccessCatalogue.php';
	$fetched  = chilly_esimaccess_rows();
	$result   = \ChillyLean\EsimAccessCatalogue::validate( $fetched['rows'] );
	$selected = $result['valid'];
	if ( count( $selected ) !== $total ) {
		return false; // Supplier rows no longer match the stored total.
	}
	$existing = chilly_catalogue_existing_map();
	foreach ( $selected as $pkg ) {
		$term_id  = $existing['terms'][ $pkg->locationCode ] ?? 0;
		$have     = $existing['products'][ $pkg->packageCode ] ?? null;
		$pkg_hash = hash( 'sha256', wp_json_encode( array( $pkg->name, $pkg->priceDecimal(), $pkg->finePrint(), $term_id ) ) );
		if ( $term_id <= 0 || null === $have || 'publish' !== ( $have['status'] ?? '' )
			|| ! hash_equals( $pkg_hash, (string) ( $have['_chilly_catalogue_hash'] ?? '' ) )
			|| 'esimaccess' !== ( $have['_chilly_supplier'] ?? '' )
			|| '1' !== ( $have['_chilly_provisioning_dry_run'] ?? '' )
			|| $pkg->packageCode !== ( $have['_sku'] ?? '' )
			|| $pkg->priceDecimal() !== (string) ( $have['_regular_price'] ?? '' )
			|| 'visible' !== ( $have['_catalog_visibility'] ?? '' ) ) {
			return false; // Stale or missing content: never fake complete.
		}
	}
	return true;
}

/**
 * Story 70/71 reconcile on init, test2 only, idempotent. A writer
 * killed after the upserts but before the final finished write
 * (smoke 50870083685) left importing, finished 0, beside complete
 * counts; with a stale or absent heartbeat, matching provenance
 * AND per-package content proof, the truthful record is complete
 * with finished 1. A recent heartbeat is a genuinely running
 * import: never touched, never faked complete. Other stale
 * importing or inconsistent complete records demote to honest
 * incomplete so the scheduler runs the verifying re-sync.
 *
 * Unauthenticated write guard: visitors never write catalogue
 * state. Reconcile writes only in cron (the scheduler spawns it
 * after a visitor request, and the sync itself is cron-only) or
 * for an administrator. Lock clear and state write are
 * compare-and-swap against the exact raw values re-read just
 * before writing, so a writer starting in the window keeps its
 * live lock and importing record and reconcile aborts.
 */
function chilly_catalogue_reconcile(): void {
	if ( ! chilly_catalogue_host_ok() ) {
		return;
	}
	if ( ! wp_doing_cron() && ! current_user_can( 'manage_options' ) ) {
		return; // Unauthenticated visitor: read-only, never a write.
	}
	$d = chilly_catalogue_derived( true );
	if ( $d['lock_active'] ) {
		return; // Active import: honest importing, never demoted/promoted.
	}
	require_once __DIR__ . '/src/EsimAccessCatalogue.php';
	$stored_state    = isset( $d['stored']['state'] ) ? (string) $d['stored']['state'] : 'unknown';
	$finished        = 1 === (int) ( $d['stored']['finished'] ?? 0 );
	$counts_complete = \ChillyLean\EsimAccessCatalogue::countsComplete( $d['published'], $d['total'], $d['destinations'], $d['categories'] );
	// Already truthful, or a state reconcile never touches
	// (incomplete is honest and the verifying re-sync owns repair;
	// failed, unknown and pending never promote): return before
	// hashing the snapshot or verifying content on repeat requests.
	if ( ( 'complete' === $stored_state && $finished && $counts_complete )
		|| ! in_array( $stored_state, array( 'importing', 'complete' ), true ) ) {
		return;
	}
	$provenance       = false;
	$content_verified = false;
	if ( $counts_complete ) {
		// Promotion candidate only: provenance first, then the
		// per-package content proof counts alone cannot give.
		$snap      = __DIR__ . '/data/esimaccess-catalogue.json';
		$snap_hash = is_readable( $snap ) ? (string) hash_file( 'sha256', $snap ) : '';
		$provenance = '' !== $snap_hash
			&& isset( $d['stored']['hash'] ) && hash_equals( $snap_hash, (string) $d['stored']['hash'] )
			&& (int) ( $d['stored']['woo'] ?? -1 ) === ( class_exists( 'WooCommerce' ) ? 1 : 0 );
		if ( $provenance ) {
			$content_verified = chilly_catalogue_content_verified( $d['total'] );
		}
	}
	$action = \ChillyLean\EsimAccessCatalogue::reconcileAction(
		$stored_state,
		$finished,
		$d['published'],
		$d['total'],
		$d['destinations'],
		$d['categories'],
		$d['lock_active'],
		$provenance,
		$content_verified
	);
	if ( 'none' === $action ) {
		return;
	}
	// Race guard: re-read the raw lock and state immediately before
	// writing and abort on any change since the derived read. A
	// writer that started meanwhile owns both rows now.
	$lock_raw  = chilly_catalogue_option_raw( 'chilly_catalogue_sync_lock' );
	$state_raw = chilly_catalogue_option_raw( 'chilly_catalogue_sync_v1' );
	if ( (int) ( $lock_raw ?? 0 ) !== $d['lock_at']
		|| ( null !== $lock_raw && \ChillyLean\EsimAccessCatalogue::lockActive( (int) $lock_raw, time() ) ) ) {
		return;
	}
	$stored_now = null !== $state_raw ? maybe_unserialize( $state_raw ) : array();
	if ( ! is_array( $stored_now ) || $stored_now !== $d['stored'] ) {
		return;
	}
	if ( null !== $lock_raw && ! chilly_catalogue_delete_option_if( 'chilly_catalogue_sync_lock', $lock_raw ) ) {
		return; // Lock changed under us: the live writer keeps it.
	}
	$stored = $d['stored'];
	if ( 'promote-complete' === $action ) {
		$stored['state'] = 'complete';
		$stored['reason'] = 'ok';
		$stored['finished'] = 1;
		$stored['synced_at'] = time(); // Content verified per package now.
	} else {
		$stored['state'] = 'incomplete';
		$stored['reason'] = $counts_complete && $provenance && ! $content_verified ? 'content-mismatch' : $d['reason'];
		$stored['finished'] = 0;
	}
	$stored['published']     = $d['published'];
	$stored['destinations']  = $d['destinations'];
	$stored['categories']    = $d['categories'];
	$stored['reconciled_at'] = time();
	$stored['updated_at']    = time();
	if ( ! chilly_catalogue_cas_option( 'chilly_catalogue_sync_v1', $state_raw, $stored ) ) {
		return; // State changed under us: the writer's record stands.
	}
	chilly_catalogue_derived( true ); // Marker/scheduler see truth now.
}
add_action( 'init', 'chilly_catalogue_reconcile', 49 );

/**
 * Story 70: bulk map of existing supplier products so a verifying
 * re-sync skips unchanged packages in memory. The per-package term,
 * post and meta queries made a full re-check slow enough to be
 * killed before the final state write, leaving importing stuck.
 *
 * @return array{products: array<string,array<string,string>>, terms: array<string,int>}
 */
function chilly_catalogue_existing_map(): array {
	global $wpdb;
	$products = array();
	$chosen   = array(); // Supplier SKU => the one post id judged.
	$rows     = $wpdb->get_results( $wpdb->prepare( "SELECT p.ID AS post_id, p.post_status AS status, sku.meta_value AS supplier_sku FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} sku ON sku.post_id = p.ID AND sku.meta_key = %s WHERE p.post_type = %s", '_chilly_supplier_sku', 'product' ), ARRAY_A );
	if ( is_array( $rows ) ) {
		foreach ( $rows as $row ) {
			$sku = (string) $row['supplier_sku'];
			// Duplicate SKU posts: judge exactly one post, the
			// published one when present, so meta from a draft
			// duplicate can never merge onto (or mask) the live
			// product in content verification or the fast path.
			if ( ! isset( $products[ $sku ] ) || 'publish' === (string) $row['status'] ) {
				$products[ $sku ] = array( 'status' => (string) $row['status'] );
				$chosen[ $sku ]   = (int) $row['post_id'];
			}
		}
	}
	$meta_rows = $wpdb->get_results( $wpdb->prepare( "SELECT sku.post_id AS post_id, sku.meta_value AS supplier_sku, pm.meta_key AS meta_key, pm.meta_value AS meta_value FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->postmeta} sku ON sku.post_id = pm.post_id AND sku.meta_key = %s WHERE pm.meta_key IN (%s,%s,%s,%s,%s,%s,%s)", '_chilly_supplier_sku', '_chilly_supplier_sku', '_chilly_catalogue_hash', '_chilly_supplier', '_chilly_provisioning_dry_run', '_sku', '_regular_price', '_catalog_visibility' ), ARRAY_A );
	if ( is_array( $meta_rows ) ) {
		foreach ( $meta_rows as $row ) {
			$sku = (string) $row['supplier_sku'];
			if ( isset( $products[ $sku ] ) && ( $chosen[ $sku ] ?? 0 ) === (int) $row['post_id'] ) {
				$products[ $sku ][ (string) $row['meta_key'] ] = (string) $row['meta_value'];
			}
		}
	}
	$terms     = array();
	$term_rows = $wpdb->get_results( $wpdb->prepare( "SELECT tm.meta_value AS code, tt.term_id AS term_id FROM {$wpdb->termmeta} tm INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = tm.term_id AND tt.taxonomy = %s WHERE tm.meta_key = %s", 'product_cat', '_chilly_location_code' ), ARRAY_A );
	if ( is_array( $term_rows ) ) {
		foreach ( $term_rows as $row ) {
			$terms[ (string) $row['code'] ] = (int) $row['term_id'];
		}
	}
	return array( 'products' => $products, 'terms' => $terms );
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
	// Story 70: stored complete alone never skips repair; the derived
	// state must also be complete (finished flag, counts consistent).
	if ( is_array( $state ) && 'complete' === ( $state['state'] ?? '' )
		&& 'complete' === chilly_catalogue_derived()['state']
		&& ( $state['hash'] ?? '' ) === $hash && (int) ( $state['woo'] ?? 0 ) === $woo
		&& ( ! defined( 'ESIMACCESS_ACCESS_CODE' ) || time() - (int) ( $state['synced_at'] ?? 0 ) < DAY_IN_SECONDS ) ) {
		return;
	}
	global $wpdb;
	require_once __DIR__ . '/src/EsimAccessCatalogue.php';
	// Atomic lock: unique option_name key, insert wins, others lose.
	// Story 71: a stale lock is taken over by compare-and-delete of
	// the exact value read, never an unconditional delete that could
	// remove a live writer's heartbeat inserted in the window; the
	// shared lockActive rule also frees a future-dated lock.
	$last_beat = time();
	$locked    = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", 'chilly_catalogue_sync_lock', (string) $last_beat ) ); // phpcs:ignore
	if ( 1 !== (int) $locked ) {
		$lock_raw = chilly_catalogue_option_raw( 'chilly_catalogue_sync_lock' );
		if ( null !== $lock_raw && \ChillyLean\EsimAccessCatalogue::lockActive( (int) $lock_raw, time() ) ) {
			return; // Another writer owns the sync.
		}
		if ( null !== $lock_raw && ! chilly_catalogue_delete_option_if( 'chilly_catalogue_sync_lock', $lock_raw ) ) {
			return; // Lock changed under us: its new owner keeps it.
		}
		$last_beat = time();
		$locked    = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", 'chilly_catalogue_sync_lock', (string) $last_beat ) ); // phpcs:ignore
		if ( 1 !== (int) $locked ) {
			return;
		}
	}
	$heartbeat = static function () use ( &$last_beat ): bool {
		return chilly_catalogue_heartbeat( $last_beat );
	};
	try {
		$fetched  = chilly_esimaccess_rows();
		$result   = \ChillyLean\EsimAccessCatalogue::validate( $fetched['rows'] );
		$selected = $result['valid']; // ALL supplier packages, no per-destination cap.
		$total    = count( $selected );
		if ( ! $heartbeat() ) {
			return; // Lock lost while fetching: write nothing.
		}
		if ( 0 === $total ) {
			update_option( 'chilly_catalogue_sync_v1', array( 'state' => 'failed', 'reason' => 'import-failed', 'finished' => 0, 'published' => 0, 'total' => 0, 'source' => $fetched['source'], 'hash' => $hash, 'woo' => $woo, 'attempted_at' => time(), 'synced_at' => time() ) );
			return;
		}
		// Persist importing state before first upsert: partial never renders complete.
		$started_at = time();
		$importing = array( 'state' => 'importing', 'reason' => 'importing', 'finished' => 0, 'total' => $total, 'published' => 0, 'source' => $fetched['source'], 'hash' => $hash, 'woo' => $woo, 'attempted_at' => $started_at, 'updated_at' => $started_at );
		update_option( 'chilly_catalogue_sync_v1', $importing );
		$done      = 0;
		$failed    = array();
		$lock_lost = false;
		$existing  = chilly_catalogue_existing_map();
		if ( ! $heartbeat() ) {
			return; // Lock lost building the map: write nothing more.
		}
		foreach ( $selected as $pkg ) {
			// Story 70 bulk fast path: unchanged published product,
			// verified against the same invariants as the upsert fast
			// path, needs no per-package queries or rewrite.
			$term_id = $existing['terms'][ $pkg->locationCode ] ?? 0;
			$have = $existing['products'][ $pkg->packageCode ] ?? null;
			$pkg_hash = hash( 'sha256', wp_json_encode( array( $pkg->name, $pkg->priceDecimal(), $pkg->finePrint(), $term_id ) ) );
			if ( $term_id > 0 && null !== $have && 'publish' === ( $have['status'] ?? '' )
				&& hash_equals( $pkg_hash, (string) ( $have['_chilly_catalogue_hash'] ?? '' ) )
				&& 'esimaccess' === ( $have['_chilly_supplier'] ?? '' )
				&& '1' === ( $have['_chilly_provisioning_dry_run'] ?? '' )
				&& $pkg->packageCode === ( $have['_sku'] ?? '' )
				&& $pkg->priceDecimal() === (string) ( $have['_regular_price'] ?? '' )
				&& 'visible' === ( $have['_catalog_visibility'] ?? '' ) ) {
				$done++;
			} elseif ( chilly_catalogue_upsert( $pkg ) ) {
				$done++;
			} else {
				$failed[] = $pkg->packageCode;
			}
			if ( 0 === ( $done + count( $failed ) ) % 200 || time() - $last_beat >= 30 ) {
				// Heartbeat: a live writer refreshes its lock by
				// compare-and-swap, so a lock older than 180 seconds
				// is provably stale and a lost lock stops this writer.
				if ( ! $heartbeat() ) {
					$lock_lost = true;
					break;
				}
				$importing['published']  = $done;
				$importing['updated_at'] = $last_beat;
				update_option( 'chilly_catalogue_sync_v1', $importing );
			}
		}
		$complete = ! $lock_lost && array() === $failed && $done === $total;
		// Story 71: heartbeat through slug migration and unpublish,
		// the previously heartbeat-free phases a slow writer could
		// be reconciled or taken over in the middle of.
		if ( $complete && $heartbeat() ) { chilly_destination_slug_migrate( true, $heartbeat ); }
		if ( $complete && ! $heartbeat() ) { $lock_lost = true; $complete = false; }
		if ( $complete ) {
			// Unpublish deselected/discontinued supplier products.
			$keep = array();
			foreach ( $selected as $pkg ) {
				$keep[ $pkg->packageCode ] = true;
			}
			$all = get_posts( array( 'post_type' => 'product', 'post_status' => 'publish', 'meta_key' => '_chilly_supplier', 'meta_value' => 'esimaccess', 'fields' => 'ids', 'posts_per_page' => 5000 ) ); // phpcs:ignore
			foreach ( $all as $pid ) {
				if ( ! $heartbeat() ) { $lock_lost = true; $complete = false; break; }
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
		// Story 70: final state must agree with live counts, not only
		// with the loop tally. Destinations and categories are the
		// live derived counts; finished is set only for complete.
		if ( $lock_lost || ! $heartbeat() ) {
			return; // New writer owns the catalogue: write nothing.
		}
		$live = chilly_catalogue_live_counts();
		$complete = $complete && $live['published'] === $total && $live['destinations'] > 0 && $live['categories'] >= $live['destinations'];
		update_option(
			'chilly_catalogue_sync_v1',
			array(
				'state'        => $complete ? 'complete' : 'failed',
				'reason'       => $complete ? 'ok' : ( array() !== $failed ? 'import-failed' : 'counts-inconsistent' ),
				'finished'     => $complete ? 1 : 0,
				'total'        => $total,
				'rejected'     => $result['rejected'],
				'failed'       => $failed,
				'source'       => $fetched['source'],
				'woo'          => $woo,
				'published'    => $live['published'],
				'destinations' => $live['destinations'],
				'categories'   => $live['categories'],
				'hash'         => $hash,
				'attempted_at' => $started_at,
				'updated_at'   => time(),
				'synced_at'    => time(),
			)
		);
		chilly_public_cache_purge();
	} finally {
		// Compare-and-delete only this writer's own heartbeat value:
		// a stalled writer must never delete its successor's lock.
		chilly_catalogue_delete_option_if( 'chilly_catalogue_sync_lock', (string) $last_beat );
	}
}
add_action( 'chilly_catalogue_sync_cron', 'chilly_esimaccess_sync' );
/** Schedule catalogue sync via cron only; visitors never trigger it. */
function chilly_schedule_catalogue_sync(): void {
	if ( ! chilly_catalogue_host_ok() ) {
		return;
	}
	// Story 79 DEF-040: a live import already owns the catalogue.
	// Never schedule or spawn another sync from visitor requests
	// while its heartbeat lock is active; queued duplicate syncs
	// and spawn_cron hammering overlapped QA/deploy, slowed the
	// import past smoke timeout and caused transient 500s. A
	// stale lock still schedules the repairing re-sync below.
	if ( chilly_catalogue_derived()['lock_active'] ) {
		return;
	}
	$state = get_option( 'chilly_catalogue_sync_v1', array() );
	$state = is_array( $state ) ? $state : array();
	$snap  = __DIR__ . '/data/esimaccess-catalogue.json';
	$hash  = is_readable( $snap ) ? (string) hash_file( 'sha256', $snap ) : '';
	$woo   = class_exists( 'WooCommerce' ) ? 1 : 0;
	// Mirror sync early-return: changed hash or Woo state must schedule.
	// Story 70: derived complete only; a stored complete record with
	// inconsistent live counts schedules the repairing re-sync.
	if ( 'complete' === ( $state['state'] ?? '' )
		&& 'complete' === chilly_catalogue_derived()['state']
		&& ( $state['hash'] ?? '' ) === $hash && (int) ( $state['woo'] ?? 0 ) === $woo
		&& ( ! defined( 'ESIMACCESS_ACCESS_CODE' ) || time() - (int) ( $state['synced_at'] ?? 0 ) < DAY_IN_SECONDS ) ) {
		return;
	}
	// Bounded retry: a failed or reconciled-incomplete attempt waits
	// 60 seconds before the next sync, never a per-visitor hammer.
	$attempted_at = max( (int) ( $state['attempted_at'] ?? 0 ), 'failed' === ( $state['state'] ?? '' ) ? (int) ( $state['synced_at'] ?? 0 ) : 0 );
	if ( $attempted_at > 0 && time() - $attempted_at < 60
		&& in_array( (string) ( $state['state'] ?? '' ), array( 'failed', 'incomplete' ), true ) ) {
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

/**
 * Catalogue marker for smoke; unknown renders fail values, never
 * PASS. Story 70: state, published, destinations and categories
 * all derive live (see chilly_catalogue_derived); the stored
 * option supplies only total, source and the finished flag.
 */
function chilly_catalogue_marker(): void {
	$d = chilly_catalogue_derived();
	$source = isset( $d['stored']['source'] ) ? (string) $d['stored']['source'] : 'unknown';
	echo '<p data-catalogue="1" data-state="' . esc_attr( $d['state'] ) . '" data-reason="' . esc_attr( $d['reason'] )
		. '" data-finished="' . esc_attr( $d['finished'] ? '1' : '0' ) . '" data-source="' . esc_attr( $source )
		. '" data-published="' . esc_attr( (string) $d['published'] )
		. '" data-total="' . esc_attr( (string) $d['total'] )
		. '" data-destinations="' . esc_attr( (string) $d['destinations'] )
		. '" data-categories="' . esc_attr( (string) $d['categories'] )
		. '" data-lock-active="' . esc_attr( $d['lock_active'] ? '1' : '0' )
		. '" data-lock-age="' . esc_attr( (string) $d['lock_age'] )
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
	if ( ! chilly_catalogue_host_ok() || get_option( 'chilly_parity_pages_v3' ) ) { return; }
	$pages = array(
		'about'          => array( 'About', '<div data-about-esim="about"><p>Chilly is a travel eSIM store. You choose a destination, compare the plans shown for it, and read each plan fine print before checkout. The fine print states the data, validity, speed, hotspot, network and fair-use details the supplier provides. Where the supplier data is silent, the plan page says so plainly, and unknown is never promised.</p><p>This is a staging site in dry-run mode. It takes no payment and provisions no eSIM, so nothing here is a live offer yet.</p><p>New to eSIM? Read <a href="/what-is-esim/">what an eSIM is</a>, check <a href="/compatibility/">whether your phone can use one</a>, browse <a href="/shop/">destinations</a>, or ask through <a href="/support/">help and support</a>.</p></div>' ),
		'what-is-esim'   => array( 'What is an eSIM?', '<div data-about-esim="what-is-esim"><p>An eSIM is a SIM built into your phone. There is no physical card to insert or swap. Instead, the plan is added to the phone as a digital profile.</p><h2>How it is added</h2><p>In general, you scan a QR code with your phone, or type the setup details into your phone settings, and then turn the new plan on for mobile data. The exact steps depend on your phone, so follow the <a href="/install/">install guide</a> for your device. First <a href="/compatibility/">check that your phone can use an eSIM</a>, because not every phone can.</p><h2>What decides what you get</h2><p>The plan fine print decides the data amount, how many days it stays valid, whether hotspot sharing is allowed, and any fair-use or speed limits. If a plan page does not state something, treat it as unknown. Unknown is never promised.</p><p>This is a staging site in dry-run mode. It takes no payment and provisions no eSIM.</p><p>Browse <a href="/shop/">destinations</a>, read the <a href="/install/">install guide</a>, or ask through <a href="/support/">help and support</a>.</p></div>' ),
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
	if ( count( $ids ) === count( $pages ) ) { update_option( 'chilly_parity_pages_v3', $ids ); }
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
		. '<input type="hidden" name="support_source" value="support" />'
		. '<label class="chilly-honeypot" aria-hidden="true">Leave empty <input type="text" name="honeypot" tabindex="-1" autocomplete="off" /></label>'
		. '<p>Do not send QR codes, ICCID, passwords or payment secrets.</p>'
		. '<label class="chilly-consent"><input type="checkbox" name="support_consent" value="1" required /> I agree to create a support ticket with the email and message above.</label>'
		. '<button type="submit">Open support ticket</button></form></section>';
	return $html;
}
add_shortcode( 'chilly_support', 'chilly_support_shortcode' );

/**
 * Typed read of the database error. PHPStan narrows $wpdb->last_error
 * to '' after the first check and does not invalidate that narrowing
 * across wpdb calls, so re-reading the property directly looks like
 * dead code (CI 50888509320). This accessor returns string and reads
 * the property fresh on every call, so each check stays live.
 *
 * @phpstan-impure
 */
function chilly_db_last_error(): string {
	global $wpdb;
	return (string) $wpdb->last_error;
}

/**
 * Story 66 (DEF-026): support rate counters expire. The hour bucket is
 * readable in the row name so cleanup can tell old rows from current
 * ones; the IP stays hashed, never raw. Current and previous hour
 * buckets are kept, so a request finishing at an hour boundary is
 * never deleted under itself.
 */
function chilly_support_rate_name( string $ip ): string {
	$bucket = gmdate( 'YmdH' );
	return 'chilly_support_rate_' . $bucket . '_' . md5( $ip . '|' . $bucket );
}

/** Atomic shared counter, 5 per hour per IP. Unknown storage fails closed. */
function chilly_support_rate_count( string $ip ): int {
	global $wpdb;
	$name = chilly_support_rate_name( $ip );
	$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '0', 'no')", $name ) );
	// Check each write before the next query can clear last_error: a failed
	// write on an existing row must fail closed, not read back a stale count.
	if ( false === $inserted || '' !== chilly_db_last_error() ) { return 6; }
	// A corrupt stored value goes over the limit, never resets to a free pass.
	$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = CASE WHEN option_value REGEXP '^[0-9]+$' THEN option_value + 1 ELSE 6 END WHERE option_name = %s", $name ) );
	if ( false === $updated || 1 !== (int) $updated || '' !== chilly_db_last_error() ) { return 6; }
	$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
	if ( null === $value || '' !== chilly_db_last_error() || ! is_numeric( $value ) ) { return 6; }
	return (int) $value;
}

/**
 * Delete expired, old-format and corrupt support counter rows, at most
 * 100 per run, oldest first. Bounded on purpose: a backlog drains over
 * hourly runs instead of one unbounded delete.
 */
function chilly_support_rate_cleanup(): void {
	global $wpdb;
	$cutoff = 'chilly_support_rate_' . gmdate( 'YmdH', time() - HOUR_IN_SECONDS );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND ( option_name < %s OR option_name NOT REGEXP %s ) ORDER BY option_name LIMIT 100", $wpdb->esc_like( 'chilly_support_rate_' ) . '%', $cutoff, '^chilly_support_rate_20[0-9]{8}_[0-9a-f]{32}$' ) );
}
add_action( 'chilly_support_rate_cleanup_cron', 'chilly_support_rate_cleanup' );

/** Hourly WP-Cron cleanup; visitors never pay for it on submit. */
function chilly_schedule_support_rate_cleanup(): void {
	if ( ! wp_next_scheduled( 'chilly_support_rate_cleanup_cron' ) ) {
		wp_schedule_event( time(), 'hourly', 'chilly_support_rate_cleanup_cron' );
	}
}
add_action( 'init', 'chilly_schedule_support_rate_cleanup', 5 );

/** Store support ticket privately; rate limited; never public. */
function chilly_support_ticket(): void {
	check_admin_referer( 'chilly_support' );
	if ( ! chilly_catalogue_host_ok() ) { wp_safe_redirect( home_url( '/' ) ); exit; }
	$honeypot = isset( $_POST['honeypot'] ) ? sanitize_text_field( wp_unslash( $_POST['honeypot'] ) ) : '';
	$email = isset( $_POST['support_email'] ) ? sanitize_email( wp_unslash( $_POST['support_email'] ) ) : '';
	$topic = isset( $_POST['support_topic'] ) ? sanitize_text_field( wp_unslash( $_POST['support_topic'] ) ) : '';
	$message = isset( $_POST['support_message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['support_message'] ) ) : '';
	$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
	// Story 74 (DEF-035): explicit consent, enforced server-side, and an
	// allowlisted source. Source is recorded only; it cannot change the
	// shared rate limit below or attach anything the user did not type.
	$consent = isset( $_POST['support_consent'] ) ? sanitize_text_field( wp_unslash( $_POST['support_consent'] ) ) : '';
	$source = isset( $_POST['support_source'] ) ? sanitize_text_field( wp_unslash( $_POST['support_source'] ) ) : 'support';
	if ( ! in_array( $source, array( 'support', 'chatbot', 'refund' ), true ) ) { $source = 'support'; }
	$topics = array( 'Plan help', 'Order help', 'Refund', 'Partner' );
	// Story 86 (DEF-047): structured refund request.
	// Request only: no order lookup, no refund is approved or paid
	// here, and this dry-run site takes no payment to refund.
	$order_ref = isset( $_POST['refund_order_ref'] ) ? sanitize_text_field( wp_unslash( $_POST['refund_order_ref'] ) ) : '';
	$reason = isset( $_POST['refund_reason'] ) ? sanitize_text_field( wp_unslash( $_POST['refund_reason'] ) ) : '';
	$reasons = array( 'Plan could not be provisioned', 'Plan did not work', 'Bought by mistake', 'Other' );
	$refund_valid = 'refund' !== $source || ( 'Refund' === $topic
		&& in_array( $reason, $reasons, true )
		&& 1 === preg_match( '/^[A-Za-z0-9-]{0,40}$/', $order_ref ) );
	$valid = '' === $honeypot && '1' === $consent && is_email( $email ) && strlen( $email ) <= 120
		&& in_array( $topic, $topics, true ) && '' !== $message && strlen( $message ) <= 2000
		&& $refund_valid;
	// Atomic IP-only rate limit: rotating email cannot bypass.
	$count = chilly_support_rate_count( $ip );
	$ticket_id = 0;
	if ( $valid && $count <= 5 ) {
		$extra = 'refund' === $source ? "\nRefund reason: " . $reason . "\nOrder reference: " . ( '' !== $order_ref ? $order_ref : 'not provided' ) : '';
		$ticket_id = wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'private', 'post_title' => 'Support ticket: ' . $topic, 'post_content' => $message . $extra . "\n\nContact: " . $email . "\nConsent: yes\nSource: " . $source ) );
	}
	if ( $ticket_id > 0 ) {
		// Story 75 (DEF-036): explicit status/category so the admin
		// inbox filter is exact; legacy tickets derive pending.
		add_post_meta( $ticket_id, '_chilly_ticket_status', 'pending', true );
		add_post_meta( $ticket_id, '_chilly_ticket_category', 'refund' === $source ? 'refund' : 'general', true );
		$sig = hash_hmac( 'sha256', (string) $ticket_id, wp_salt() );
		$back = 'refund' === $source ? '/refund-policy/' : '/support/';
		wp_safe_redirect( home_url( $back . '?support=received&ticket=' . $ticket_id . '&sig=' . $sig ) );
	} else {
		$back = 'refund' === $source ? '/refund-policy/' : '/support/';
		wp_safe_redirect( home_url( $back . '?support=rejected' ) );
	}
	exit;
}
add_action( 'admin_post_nopriv_chilly_support_ticket', 'chilly_support_ticket' );
add_action( 'admin_post_chilly_support_ticket', 'chilly_support_ticket' );

/**
 * Story 86 (DEF-047): refund request form on the refund
 * policy page. Reuses the support handler, nonce, honeypot, private
 * ticket store and shared rate counter. A request is assessed by
 * support; nothing here approves or pays a refund.
 */
function chilly_refund_request_panel( string $content ): string {
	if ( ! chilly_catalogue_host_ok() || ! is_main_query() || ! in_the_loop() || ! is_page( 'refund-policy' ) ) {
		return $content;
	}
	static $done = false;
	if ( $done ) { return $content; }
	$done = true;
	$state = isset( $_GET['support'] ) ? sanitize_text_field( wp_unslash( $_GET['support'] ) ) : '';
	$ticket = isset( $_GET['ticket'] ) ? absint( wp_unslash( $_GET['ticket'] ) ) : 0;
	$sig = isset( $_GET['sig'] ) ? sanitize_text_field( wp_unslash( $_GET['sig'] ) ) : '';
	if ( $ticket <= 0 || ! hash_equals( hash_hmac( 'sha256', (string) $ticket, wp_salt() ), $sig ) ) { $ticket = 0; }
	$html = '<section class="chilly-card chilly-refund-request" data-refund-request="1"><h2>Request a refund</h2>'
		. '<p>This form sends a request to support for assessment. It does not approve or pay a refund. This staging site is dry-run and takes no payment, so there is no payment here to refund.</p>';
	if ( 'received' === $state && $ticket > 0 ) { $html .= '<p role="status">Refund request received. Reference: ' . esc_html( (string) $ticket ) . '.</p>'; }
	if ( 'rejected' === $state ) { $html .= '<p role="alert">Request not accepted. Check the form and try again later.</p>'; }
	$html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
		. wp_nonce_field( 'chilly_support', '_wpnonce', true, false )
		. '<input type="hidden" name="action" value="chilly_support_ticket" />'
		. '<input type="hidden" name="support_source" value="refund" />'
		. '<input type="hidden" name="support_topic" value="Refund" />'
		. '<label>Email <input type="email" name="support_email" required maxlength="120" autocomplete="email" /></label>'
		. '<label>Order reference (if you have one) <input type="text" name="refund_order_ref" maxlength="40" pattern="[A-Za-z0-9-]*" autocomplete="off" /></label>'
		. '<label>Reason <select name="refund_reason" required><option value="">Choose a reason</option><option>Plan could not be provisioned</option><option>Plan did not work</option><option>Bought by mistake</option><option>Other</option></select></label>'
		. '<label>Message <textarea name="support_message" required maxlength="2000" rows="5"></textarea></label>'
		. '<label class="chilly-honeypot" aria-hidden="true">Leave empty <input type="text" name="honeypot" tabindex="-1" autocomplete="off" /></label>'
		. '<p>Do not send QR codes, ICCID, passwords or payment secrets.</p>'
		. '<label class="chilly-consent"><input type="checkbox" name="support_consent" value="1" required /> I agree to create a support ticket with the email and message above.</label>'
		. '<button type="submit">Send refund request</button></form></section>';
	return $content . $html;
}
add_filter( 'the_content', 'chilly_refund_request_panel' );


/** Guided help chatbot widget; deterministic, not AI, no order data. */
function chilly_chatbot(): void {
	if ( function_exists( 'is_cart' ) && ( is_cart() || is_checkout() ) ) { return; } // Never cover checkout controls.
	// Story 74 (DEF-035): handoff reuses the support handler, nonce,
	// honeypot, private store and shared rate counter. No account,
	// order or page data is attached; topic and message are prefilled
	// in the browser from the user's own question and stay editable.
	$handoff = '';
	if ( chilly_catalogue_host_ok() ) {
		$handoff = '<div class="chilly-chat-handoff"><button type="button" class="chilly-chat-handoff-btn" aria-expanded="false" aria-controls="chilly-chat-handoff-form">Create a support ticket</button>'
			. '<form id="chilly-chat-handoff-form" class="chilly-chat-handoff-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" hidden>'
			. wp_nonce_field( 'chilly_support', '_wpnonce', true, false )
			. '<input type="hidden" name="action" value="chilly_support_ticket" />'
			. '<input type="hidden" name="support_source" value="chatbot" />'
			. '<p>This guided helper is not AI. Check the topic and message, then send them as a support ticket. Only what you type here is sent.</p>'
			. '<label>Email <input type="email" name="support_email" required maxlength="120" autocomplete="email" /></label>'
			. '<label>Topic <select name="support_topic"><option>Plan help</option><option>Order help</option><option>Refund</option><option>Partner</option></select></label>'
			. '<label>Message <textarea name="support_message" required maxlength="2000" rows="4"></textarea></label>'
			. '<label class="chilly-honeypot" aria-hidden="true">Leave empty <input type="text" name="honeypot" tabindex="-1" autocomplete="off" /></label>'
			. '<p>Do not send QR codes, ICCID, passwords or payment secrets.</p>'
			. '<label class="chilly-consent"><input type="checkbox" name="support_consent" value="1" required /> I agree to create a support ticket with the email and message above.</label>'
			. '<button type="submit">Open support ticket</button></form></div>';
	}
	echo '<div class="chilly-chat"><button type="button" class="chilly-chat-btn" aria-expanded="false" aria-controls="chilly-chat-panel">Help</button>'
		. '<section id="chilly-chat-panel" class="chilly-chat-panel" hidden aria-label="Guided help assistant">'
		. '<header><strong>Help assistant</strong><span>Guided links, not AI</span>'
		. '<button type="button" class="chilly-chat-close" aria-label="Close help">×</button></header>'
		. '<div class="chilly-chat-log" aria-live="polite"><p>Ask about plans, refunds, account or support.</p></div>'
		. '<form class="chilly-chat-form"><label class="screen-reader-text" for="chilly-chat-input">Your question</label>'
		. '<input id="chilly-chat-input" class="chilly-chat-input" type="text" maxlength="200" placeholder="Ask about plans or support" />'
		. '<button type="submit">Send</button></form>'
		. $handoff . '</section></div>';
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

/**
 * Story 67 (DEF-027): honest structured data. WooCommerce native
 * Product markup maps stock to InStock even when the dry-run filter
 * makes a supplier product not purchasable, so availability derives
 * from is_purchasable, never stock alone. No invented rating, review,
 * logo or address.
 *
 * @return array<string,string>|null Null when price/currency unproven.
 */
function chilly_product_offer( WC_Product $product ): ?array {
	if ( 'publish' !== $product->get_status() ) { return null; }
	$price    = $product->get_price();
	$currency = get_post_meta( $product->get_id(), '_chilly_currency', true );
	if ( ! is_string( $currency ) || '' === $currency ) {
		$currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '';
	}
	if ( ! is_numeric( $price ) || 'USD' !== $currency ) { return null; }
	$available = $product->is_purchasable() && $product->is_in_stock();
	return array(
		'@type' => 'Offer', 'url' => (string) get_permalink( $product->get_id() ),
		'price' => number_format( (float) $price, 2, '.', '' ), 'priceCurrency' => 'USD',
		'availability' => 'https://schema.org/' . ( $available ? 'InStock' : 'OutOfStock' ),
	);
}

/** @return array<string,mixed> Product derived live from the product. */
function chilly_product_schema( WC_Product $product ): array {
	$schema = array( '@type' => 'Product', 'name' => $product->get_name(),
		'url' => (string) get_permalink( $product->get_id() ) );
	$offer  = chilly_product_offer( $product );
	if ( null !== $offer ) { $schema['offers'] = array( $offer ); }
	return $schema;
}

/**
 * Correct Woo native Product markup in place: one Product node, and
 * it never claims InStock, a rating or a review we cannot prove.
 *
 * @param array<string,mixed> $markup  Woo native markup.
 * @param mixed               $product Product object.
 * @return array<string,mixed>
 */
function chilly_woo_product_schema( array $markup, mixed $product ): array {
	if ( ! $product instanceof WC_Product ) { return $markup; }
	unset( $markup['aggregateRating'], $markup['review'] );
	$schema = chilly_product_schema( $product );
	$markup['name'] = $schema['name'];
	$markup['url']  = $schema['url'];
	if ( isset( $schema['offers'] ) ) { $markup['offers'] = $schema['offers']; }
	else { unset( $markup['offers'] ); }
	return $markup;
}
add_filter( 'woocommerce_structured_data_product', 'chilly_woo_product_schema', 10, 2 );

/**
 * Home Organization/WebSite, destination BreadcrumbList/ItemList.
 * SearchAction only because /?s=...&post_type=product is the real,
 * QA-proven search URL. Organization is name and url only.
 */
function chilly_structured_data(): void {
	$graph = array();
	if ( is_front_page() && '' !== get_bloginfo( 'name' ) ) {
		$name    = get_bloginfo( 'name' );
		$graph[] = array( '@type' => 'Organization', 'name' => $name, 'url' => home_url( '/' ) );
		$graph[] = array( '@type' => 'WebSite', 'name' => $name, 'url' => home_url( '/' ),
			'potentialAction' => array( '@type' => 'SearchAction',
				'target' => home_url( '/?s={search_term_string}&post_type=product' ),
				'query-input' => 'required name=search_term_string' ) );
	}
	if ( is_singular( 'product' ) ) {
		$product = wc_get_product( get_the_ID() );
		if ( $product instanceof WC_Product ) {
			$graph[] = chilly_product_schema( $product );
		}
	}
	$term = get_queried_object();
	if ( is_tax( 'product_cat' ) && $term instanceof WP_Term ) {
		$term_url = get_term_link( $term );
		$graph[]  = array( '@type' => 'BreadcrumbList', 'itemListElement' => array(
			array( '@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => home_url( '/' ) ),
			array( '@type' => 'ListItem', 'position' => 2, 'name' => 'Destinations', 'item' => home_url( '/shop/' ) ),
			array( '@type' => 'ListItem', 'position' => 3, 'name' => $term->name,
				'item' => is_string( $term_url ) ? $term_url : home_url( '/' ) ),
		) );
		$ids = get_posts( array( 'post_type' => 'product', 'post_status' => 'publish',
			'posts_per_page' => -1,
			'no_found_rows'  => true, 'fields' => 'ids', 'meta_key' => '_price',
			'meta_query' => array( array( 'key' => '_price', 'value' => '', 'compare' => '!=' ) ),
			'orderby' => 'meta_value_num', 'order' => 'ASC',
			'tax_query' => array( array( 'taxonomy' => 'product_cat', 'field' => 'term_id',
				'terms' => chilly_vanilla_destination_term_ids( $term ),
				'include_children' => false ) ) ) );
		$items = array();
		foreach ( $ids as $id ) {
			$product = wc_get_product( (int) $id );
			if ( $product instanceof WC_Product && 'publish' === $product->get_status() ) {
				$items[] = array( '@type' => 'ListItem', 'position' => count( $items ) + 1,
					'item' => chilly_product_schema( $product ) );
			}
		}
		if ( array() !== $items ) {
			$graph[] = array( '@type' => 'ItemList', 'name' => $term->name . ' eSIM plans',
				'itemListElement' => $items );
		}
	}
	if ( array() === $graph ) { return; }
	$json = wp_json_encode( array( '@context' => 'https://schema.org', '@graph' => $graph ),
		JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
	if ( is_string( $json ) ) {
		echo '<script type="application/ld+json">' . $json . '</script>' . "\n";
	}
}
add_action( 'wp_head', 'chilly_structured_data', 3 );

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

require_once __DIR__ . '/src/PublicCache.php';
/**
 * Story 141 (DEF-088): guest public pages may page-cache; every
 * personal or stateful response stays no-store. Allowlist only:
 * guest GET, no query, no cookie, no authorization header, front
 * page, /destinations/, shop archive, product category, single
 * product. Language, currency and theme are browser-applied, so
 * guest HTML is identical for every guest. Purge-all on successful deploy-ensure, catalogue sync
 * completion and service-banner save (DEF-009 stale page
 * protection without private visits wiping public cache).
 */
/** Non-empty server header check; empty auth vars are not auth. */
function chilly_server_header_present( string $key ): bool {
	return isset( $_SERVER[ $key ] ) && is_string( $_SERVER[ $key ] )
		&& '' !== trim( sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) ) );
}
function chilly_public_cache_allowed(): bool {
	$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] )
		? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
	if ( 'GET' !== $method || array() !== $_GET || array() !== $_COOKIE
		|| chilly_server_header_present( 'HTTP_AUTHORIZATION' )
		|| chilly_server_header_present( 'REDIRECT_HTTP_AUTHORIZATION' )
		|| chilly_server_header_present( 'PHP_AUTH_USER' )
		|| chilly_server_header_present( 'HTTP_COOKIE' )
		|| is_user_logged_in() || is_admin() || wp_doing_ajax()
		|| ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || is_search()
		|| is_feed() || is_embed() ) {
		return false;
	}
	$path = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] )
		? trim( (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ), '/' ) : '';
	if ( 'destinations' === $path ) { return true; }
	if ( is_404() ) { return false; }
	return is_front_page() || is_post_type_archive( 'product' )
		|| is_tax( 'product_cat' ) || is_singular( 'product' );
}
function chilly_private_cache_headers(): void {
	nocache_headers();
	header( 'Cache-Control: no-cache, no-store, must-revalidate, max-age=0, private' );
	header( 'X-LiteSpeed-Cache-Control: no-cache' );
}
function chilly_staging_cache_headers(): void {
	if ( ! chilly_catalogue_host_ok() || headers_sent() ) { return; }
	// Fail closed first: every response starts explicit no-store.
	// A guest public candidate may upgrade only after the whole
	// head rendered with no cookie or nocache veto.
	chilly_private_cache_headers();
	// Chunk size 0 for every template response: default chunk
	// flush would send headers before the shutdown re-assert on
	// large pages (DEF-089, DEF-094).
	ob_start( null, 0 );
	if ( chilly_public_cache_allowed() ) {
		$GLOBALS['chilly_public_cache_candidate'] = true;
		header( 'X-Chilly-Cache: candidate' );
	} else {
		// Story 148: tell LiteSpeed Cache plugin itself, so its
		// late public header never stores a private page.
		do_action( 'litespeed_control_set_nocache', 'chilly private' );
	}
}
add_action( 'template_redirect', 'chilly_staging_cache_headers', 0 );
/** Final cache decision at wp_head, candidate buffer held. */
function chilly_public_cache_final_headers(): void {
	if ( empty( $GLOBALS['chilly_public_cache_candidate'] )
		|| ! chilly_catalogue_host_ok() ) { return; }
	if ( headers_sent() ) { return; }
	$veto = chilly_public_cache_veto(
		headers_list(), chilly_public_cache_allowed(), http_response_code(),
		defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE );
	if ( $veto ) {
		$GLOBALS['chilly_public_cache_final'] = 'private';
		header( 'X-Chilly-Cache: veto' );
		chilly_private_cache_headers();
		do_action( 'litespeed_control_set_nocache', 'chilly veto' );
		return;
	}
	$GLOBALS['chilly_public_cache_final'] = 'public';
	header_remove( 'Pragma' );
	header( 'Cache-Control: public, max-age=60, s-maxage=300, stale-while-revalidate=600' );
	header( 'Expires: ' . gmdate( 'D, d M Y H:i:s', time() + 60 ) . ' GMT' );
	header( 'X-LiteSpeed-Cache-Control: public,max-age=300' );
	header( 'X-Chilly-Cache: public' );
}
add_action( 'wp_head', 'chilly_public_cache_final_headers', 999 );
/**
 * Story 148 (DEF-094): shutdown re-assert, last word on headers.
 * LiteSpeed Cache plugin emits its own public cache-control late;
 * without this it can override our no-cache instruction and store
 * guest copies of private pages. Public only when the wp_head
 * decision already said public; everything else private.
 */
function chilly_cache_shutdown_headers(): void {
	if ( ! chilly_catalogue_host_ok() || headers_sent() ) { return; }
	// Re-run the veto: a Set-Cookie, private header, status
	// change or DONOTCACHEPAGE after wp_head must stay private.
	$still_public = 'public' === ( $GLOBALS['chilly_public_cache_final'] ?? '' )
		&& ! chilly_public_cache_veto(
			headers_list(), chilly_public_cache_allowed(),
			http_response_code(),
			defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE );
	if ( $still_public ) {
		header_remove( 'Pragma' );
		header( 'Cache-Control: public, max-age=60, s-maxage=300, stale-while-revalidate=600' );
		header( 'X-LiteSpeed-Cache-Control: public,max-age=300' );
		header( 'X-Chilly-Cache: public' );
		return;
	}
	chilly_private_cache_headers();
	do_action( 'litespeed_control_set_nocache', 'chilly shutdown' );
}
// Priority 0: before wp_ob_end_flush_all (shutdown 1) flushes
// the buffer and sends headers (DEF-094 reviewer finding).
add_action( 'shutdown', 'chilly_cache_shutdown_headers', 0 );
/** Purge guest public cache after content-changing events. */
function chilly_public_cache_purge(): void {
	if ( chilly_catalogue_host_ok() && ! headers_sent() ) {
		header( 'X-LiteSpeed-Purge: *' );
	}
}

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

/**
 * Story 73 (DEF-033): login rate counters expire, like support
 * (Story 66). The hour bucket is readable first in the row name so
 * cleanup can tell old rows from current ones for all five buckets
 * with one cutoff; the identifier (IP, or email and code already
 * hashed by the caller) stays hashed, never raw. Current and
 * previous hour buckets are kept, so a request finishing at an hour
 * boundary is never deleted under itself.
 */
function chilly_rate_name( string $bucket, string $identifier ): string {
	$hour = gmdate( 'YmdH' );
	return 'chilly_rate_' . $hour . '_' . $bucket . '_' . md5( $identifier . '|' . $hour );
}

/**
 * Atomic login rate counter. Limits live at the callers (login 10,
 * loginmail 5, verify 20, verifymail 20, codeattempt over 5); 21 is
 * over every one of them, so unknown bucket, corrupt value and
 * unknown storage all fail closed instead of a free pass.
 */
function chilly_rate_count( string $bucket, string $identifier ): int {
	global $wpdb;
	if ( ! in_array( $bucket, array( 'login', 'loginmail', 'verify', 'verifymail', 'codeattempt' ), true ) ) { return 21; }
	$name = chilly_rate_name( $bucket, $identifier );
	$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '0', 'no')", $name ) );
	// Check each write before the next query can clear last_error: a failed
	// write on an existing row must fail closed, not read back a stale count.
	if ( false === $inserted || '' !== chilly_db_last_error() ) { return 21; }
	// A corrupt stored value goes over the limit, never resets to a free pass.
	$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = CASE WHEN option_value REGEXP '^[0-9]+$' THEN option_value + 1 ELSE 21 END WHERE option_name = %s", $name ) );
	if ( false === $updated || 1 !== (int) $updated || '' !== chilly_db_last_error() ) { return 21; }
	$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
	if ( null === $value || '' !== chilly_db_last_error() || ! is_numeric( $value ) ) { return 21; }
	return (int) $value;
}

/**
 * Delete expired, old-format and corrupt login counter rows, at most
 * 100 per run, oldest first. Bounded on purpose: a backlog drains
 * over hourly runs instead of one unbounded delete. The prefix scope
 * never touches support counters or single-use code claim rows.
 */
function chilly_rate_cleanup(): void {
	global $wpdb;
	$cutoff = 'chilly_rate_' . gmdate( 'YmdH', time() - HOUR_IN_SECONDS );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND ( option_name < %s OR option_name NOT REGEXP %s ) ORDER BY option_name LIMIT 100", $wpdb->esc_like( 'chilly_rate_' ) . '%', $cutoff, '^chilly_rate_20[0-9]{8}_(login|loginmail|verify|verifymail|codeattempt)_[0-9a-f]{32}$' ) );
}
add_action( 'chilly_rate_cleanup_cron', 'chilly_rate_cleanup' );

/** Hourly WP-Cron cleanup; visitors never pay for it on submit. */
function chilly_schedule_rate_cleanup(): void {
	if ( ! wp_next_scheduled( 'chilly_rate_cleanup_cron' ) ) {
		wp_schedule_event( time(), 'hourly', 'chilly_rate_cleanup_cron' );
	}
}
add_action( 'init', 'chilly_schedule_rate_cleanup', 5 );

/** Unified login (Story 126): one email field, one Get code
 * button, then code entry only. No account type selection ever;
 * server-side account roles decide dashboard scope. New users
 * auto-register as customer, existing roles are preserved. No
 * social buttons until a provider is configured. */
function chilly_login_email_cookie(): string {
	$raw = isset( $_COOKIE['chilly_login_email'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['chilly_login_email'] ) ) : '';
	$parts = explode( '|', $raw, 2 );
	if ( 2 !== count( $parts ) || ! is_email( $parts[0] ) ) { return ''; }
	return hash_equals( hash_hmac( 'sha256', strtolower( $parts[0] ), wp_salt() ), $parts[1] ) ? $parts[0] : '';
}
function chilly_login_shortcode(): string {
	if ( ! chilly_catalogue_host_ok() ) { return '<p>Login is available on the staging store.</p>'; }
	if ( is_user_logged_in() ) {
		return '<section class="chilly-card chilly-login-card"><h2>Welcome back</h2><p><a href="' . esc_url( home_url( '/wallet/' ) ) . '">Open your dashboard</a></p></section>';
	}
	$state = isset( $_GET['login'] ) ? sanitize_text_field( wp_unslash( $_GET['login'] ) ) : '';
	$html = '<section class="chilly-card chilly-login-card" data-login-card="1"><h2>Login or register</h2>';
	if ( 'sent' === $state ) {
		$email = chilly_login_email_cookie();
		$html .= '<p role="status">If that email can receive a code, it is on its way. Enter it below within 10 minutes.</p>'
			. '<form class="chilly-login-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
			. wp_nonce_field( 'chilly_email_verify', '_wpnonce', true, false )
			. '<input type="hidden" name="action" value="chilly_email_verify" />'
			. '<input type="hidden" name="login_email" value="' . esc_attr( $email ) . '" />'
			. '<label>Code <input type="text" name="login_code" required maxlength="6" inputmode="numeric" autocomplete="one-time-code" /></label>'
			. '<button type="submit">Verify code</button></form>'
			. '<p><a href="' . esc_url( home_url( '/login/' ) ) . '">Use a different email</a></p>';
		return $html . '</section>';
	}
	if ( 'rejected' === $state ) { $html .= '<p role="alert">That code was not accepted. Request a new code.</p>'; }
	if ( 'mail-failed' === $state ) { $html .= '<p role="alert">We could not send a code just now. Try again later.</p>'; }
	$html .= '<form class="chilly-login-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
		. wp_nonce_field( 'chilly_email_code', '_wpnonce', true, false )
		. '<input type="hidden" name="action" value="chilly_email_code" />'
		. '<label>Email <input type="email" name="login_email" required maxlength="120" autocomplete="email" /></label>'
		. '<button type="submit">Get code</button></form>';
	return $html . '</section>';
}
add_shortcode( 'chilly_login', 'chilly_login_shortcode' );

/** Request code: hashed at rest, expiry, rate limit, generic response. */
function chilly_email_code_request(): void {
	check_admin_referer( 'chilly_email_code' );
	if ( ! chilly_catalogue_host_ok() ) { wp_safe_redirect( home_url( '/' ) ); exit; }
	$email = isset( $_POST['login_email'] ) ? sanitize_email( wp_unslash( $_POST['login_email'] ) ) : '';
	$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
	$rate = chilly_rate_count( 'login', $ip );
	$email_rate = chilly_rate_count( 'loginmail', md5( strtolower( $email ) ) );
	if ( is_email( $email ) && strlen( $email ) <= 120 && $rate <= 10 && $email_rate <= 5 ) {
		$code = (string) wp_rand( 100000, 999999 );
		$key = 'chilly_code_' . md5( strtolower( $email ) );
		set_transient( $key, array( 'hash' => wp_hash( $code . '|' . strtolower( $email ) ), 'chilly_code_attempts' => 0, 'expires' => time() + 10 * MINUTE_IN_SECONDS ), 10 * MINUTE_IN_SECONDS );
		$mailed = wp_mail( $email, 'Your Chilly login code', 'Your login code is ' . $code . '. It expires in 10 minutes. If you did not request it, ignore this email.' );
		if ( $mailed ) {
			setcookie( 'chilly_login_email', $email . '|' . hash_hmac( 'sha256', strtolower( $email ), wp_salt() ), array( 'expires' => time() + 10 * MINUTE_IN_SECONDS, 'path' => '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax' ) );
		}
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
	if ( '' === $email ) { $email = chilly_login_email_cookie(); }
	$code = isset( $_POST['login_code'] ) ? sanitize_text_field( wp_unslash( $_POST['login_code'] ) ) : '';
	$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
	$rate = chilly_rate_count( 'verify', $ip );
	$email_rate = chilly_rate_count( 'verifymail', md5( strtolower( $email ) ) );
	$key = 'chilly_code_' . md5( strtolower( $email ) );
	$data = get_transient( $key );
	$ok = false;
	if ( is_array( $data ) && $rate <= 20 && $email_rate <= 20 && time() < (int) ( $data['expires'] ?? 0 ) && 1 === preg_match( '/^\d{6}$/', $code ) ) {
		$attempts = chilly_rate_count( 'codeattempt', md5( strtolower( $email ) . '|' . (string) ( $data['hash'] ?? '' ) ) );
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
		wp_safe_redirect( home_url( '/login/?login=rejected' ) );
		exit;
	}
	$user = get_user_by( 'email', $email );
	if ( ! $user instanceof WP_User ) {
		$base = sanitize_user( strstr( $email, '@', true ), true );
		if ( '' === $base ) { $base = 'customer'; }
		$login = $base;
		$n = 1;
		while ( username_exists( $login ) ) { $n++; $login = $base . $n; }
		$user_id = wp_insert_user( array( 'user_login' => $login, 'user_email' => $email, 'role' => 'customer', 'user_pass' => wp_generate_password( 32, true, true ) ) );
		$user = is_int( $user_id ) ? get_user_by( 'id', $user_id ) : false;
	}
	if ( ! $user instanceof WP_User || in_array( 'administrator', $user->roles, true ) ) {
		wp_safe_redirect( home_url( '/login/?login=rejected' ) );
		exit;
	}
	wp_set_current_user( $user->ID );
	wp_set_auth_cookie( $user->ID, true );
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
			. '<button type="submit">Save markup</button></form></div>'
			. chilly_store_form_html( $user->ID );
	}
	return $html . '</section>';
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

/**
 * Story 147: smallest safe reseller store provisioning, test2 only.
 * One store per reseller, unique slug claimed atomically in options,
 * cosmetic colour only, PNG/WEBP logo URL only, catalogue derived
 * live from published products, prices = published price + reseller
 * markup in integer cents. No supplier cost, key or meta is ever
 * rendered. Checkout stays dry-run disabled. Simulated orders debit
 * the prepaid wallet conditionally and append one ledger row, once
 * per idempotency key; no payment or provisioning call exists.
 */
function chilly_store_owner_id( string $slug ): int {
	$owner = get_option( 'chilly_store_slug_' . $slug, 0 );
	return is_numeric( $owner ) ? (int) $owner : 0;
}

/** @return array{name:string,slug:string,color:string,logo:string,status:string} */
function chilly_store_of( int $user_id ): array {
	$g = static fn( string $k ): string => (string) get_user_meta( $user_id, 'chilly_store_' . $k, true );
	return array(
		'name'   => $g( 'name' ),
		'slug'   => $g( 'slug' ),
		'color'  => $g( 'color' ),
		'logo'   => $g( 'logo' ),
		'status' => $g( 'status' ),
	);
}

function chilly_store_pages(): void {
	if ( ! chilly_catalogue_host_ok() ) { return; }
	add_rewrite_rule( '^store/([a-z0-9-]+)/?$', 'index.php?pagename=store&chilly_store=$matches[1]', 'top' );
	if ( ! get_page_by_path( 'store' ) instanceof WP_Post ) {
		wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'store', 'post_title' => 'Store', 'post_content' => '[chilly_store]' ) );
	}
	if ( '149' !== (string) get_option( 'chilly_store_rewrite_v', '' ) ) {
		// Hard flush: soft flush left /store/SLUG/ at 404 on test2
		// (Story 147 simulation proof, 2026-12-23).
		flush_rewrite_rules( true );
		update_option( 'chilly_store_rewrite_v', '149', false );
	}
}
add_action( 'init', 'chilly_store_pages', 63 );
add_filter( 'query_vars', static fn( array $vars ): array => array_merge( $vars, array( 'chilly_store' ) ) );

/** Partner store form, appended to the reseller dashboard card. */
function chilly_store_form_html( int $user_id ): string {
	$store  = chilly_store_of( $user_id );
	$state  = isset( $_GET['store'] ) ? sanitize_key( wp_unslash( $_GET['store'] ) ) : '';
	$notes  = array(
		'saved'    => 'Store saved. Your storefront is live on this test site in dry-run mode.',
		'slug'     => 'That store address is taken or not allowed. Choose another.',
		'logo'     => 'Logo must be an https PNG or WEBP image. SVG and JPG are not allowed.',
		'invalid'  => 'Check the store name, address and colour, then try again.',
		'simulated' => 'Dry-run order simulated. Wallet and ledger updated once. No payment or eSIM was made.',
		'funds'    => 'Simulation stopped: prepaid wallet balance is too low. No debit was made.',
		'duplicate' => 'That simulation was already recorded. No second debit was made.',
		'busy'     => 'Another store save is in progress. Wait a few seconds and try again.',
	);
	$html = '<div class="chilly-card" data-reseller-store="1"><h2>Your store</h2>';
	if ( isset( $notes[ $state ] ) ) {
		$html .= '<p role="status">' . esc_html( $notes[ $state ] ) . '</p>';
	}
	if ( '' !== $store['slug'] ) {
		$url   = home_url( '/store/?chilly_store=' . $store['slug'] );
		$html .= '<p>Storefront: <a href="' . esc_url( $url ) . '">' . esc_html( $url ) . '</a></p>';
	}
	$html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
		. wp_nonce_field( 'chilly_store_save', '_wpnonce', true, false )
		. '<input type="hidden" name="action" value="chilly_store_save" />'
		. '<label>Store name <input type="text" name="store_name" required maxlength="60" value="' . esc_attr( $store['name'] ) . '" /></label>'
		. '<label>Store address <input type="text" name="store_slug" required maxlength="40" pattern="[a-z0-9-]+" value="' . esc_attr( $store['slug'] ) . '" /></label>'
		. '<label>Brand colour <input type="color" name="store_color" value="' . esc_attr( '' !== $store['color'] ? $store['color'] : '#0b7285' ) . '" /></label>'
		. '<label>Logo image address (PNG or WEBP only) <input type="url" name="store_logo" maxlength="300" value="' . esc_attr( $store['logo'] ) . '" /></label>'
		. '<button type="submit">Save store</button></form>'
		. '<p>Cosmetic colour and logo only. Plans and prices come from the published catalogue plus your markup. Dry-run: checkout and provisioning stay disabled.</p></div>';
	return $html;
}

/** Save own store only; slug claim is atomic and never stolen. */
function chilly_store_save(): void {
	check_admin_referer( 'chilly_store_save' );
	if ( ! chilly_catalogue_host_ok() ) { wp_safe_redirect( home_url( '/' ) ); exit; }
	require_once __DIR__ . '/src/ResellerStore.php';
	$user = wp_get_current_user();
	$back = home_url( '/partner/' );
	if ( $user->ID <= 0 || ! in_array( 'chilly_reseller', $user->roles, true ) ) {
		wp_safe_redirect( $back . '?store=invalid' ); exit;
	}
	$name  = isset( $_POST['store_name'] ) ? sanitize_text_field( wp_unslash( $_POST['store_name'] ) ) : '';
	$slug  = isset( $_POST['store_slug'] ) ? sanitize_title( wp_unslash( $_POST['store_slug'] ) ) : '';
	$color = isset( $_POST['store_color'] ) ? sanitize_text_field( wp_unslash( $_POST['store_color'] ) ) : '';
	$logo  = isset( $_POST['store_logo'] ) ? esc_url_raw( wp_unslash( $_POST['store_logo'] ) ) : '';
	if ( strlen( $logo ) > 300 ) { wp_safe_redirect( $back . '?store=logo' ); exit; }
	if ( '' === $name || strlen( $name ) > 60 || ! \ChillyLean\ResellerStore::slugOk( $slug )
		|| \ChillyLean\ResellerStore::slugReserved( $slug ) || ! \ChillyLean\ResellerStore::colorOk( $color ) ) {
		wp_safe_redirect( $back . '?store=invalid' ); exit;
	}
	if ( ! \ChillyLean\ResellerStore::logoOk( $logo ) ) {
		wp_safe_redirect( $back . '?store=logo' ); exit;
	}
	global $wpdb;
	// Serialize saves per user so concurrent slugs cannot orphan
	// claims. MySQL advisory lock: connection-scoped, released by
	// the server when this request ends, so a rejected save can
	// never leave a stale lock row behind (Story 150 simulation:
	// options lock stayed busy after a rejected slug steal).
	$lock_name = 'chilly_store_' . $user->ID;
	$got_lock  = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock_name ) );
	if ( '1' !== (string) $got_lock ) {
		wp_safe_redirect( $back . '?store=busy' ); exit;
	}
	try {
		$old = chilly_store_of( $user->ID );
		$claimed = $wpdb->query( $wpdb->prepare(
			"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
			'chilly_store_slug_' . $slug,
			(string) $user->ID
		) );
		wp_cache_delete( 'chilly_store_slug_' . $slug, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		if ( chilly_store_owner_id( $slug ) !== $user->ID ) {
			wp_safe_redirect( $back . '?store=slug' ); exit;
		}
		foreach ( array( 'name' => $name, 'slug' => $slug, 'color' => strtolower( $color ), 'logo' => $logo, 'status' => 'active' ) as $k => $v ) {
			update_user_meta( $user->ID, 'chilly_store_' . $k, $v );
		}
		// Release every other slug claim this user still holds.
		$held = $wpdb->get_col( $wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value = %s",
			$wpdb->esc_like( 'chilly_store_slug_' ) . '%',
			(string) $user->ID
		) );
		if ( is_array( $held ) ) {
			foreach ( $held as $option_name ) {
				if ( 'chilly_store_slug_' . $slug !== $option_name ) {
					$wpdb->query( $wpdb->prepare(
						"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
						(string) $option_name,
						(string) $user->ID
					) );
					wp_cache_delete( (string) $option_name, 'options' );
				}
			}
		}
	} finally {
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
	}
	wp_safe_redirect( $back . '?store=saved' ); exit;
}
add_action( 'admin_post_chilly_store_save', 'chilly_store_save' );

/**
 * Published catalogue for one store: destination categories with a
 * published product, cheapest published plan per destination.
 * Supplier meta is never read for display.
 *
 * @return array<int,array{destination:string,plan:string,base_cents:int,product_id:int}>
 */
function chilly_store_catalogue( int $limit = 12 ): array {
	global $wpdb;
	$rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT t.name AS destination, p.ID AS product_id, p.post_title AS plan,
			CAST(pm.meta_value AS DECIMAL(12,2)) AS price
		 FROM {$wpdb->posts} p
		 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_price'
		 INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID
		 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_cat'
		 INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
		 WHERE p.post_type = 'product' AND p.post_status = 'publish'
		 AND pm.meta_value REGEXP '^[0-9]+(\\.[0-9]{1,2})?$'
		 ORDER BY t.name ASC, price ASC LIMIT %d",
		$limit * 40
	), ARRAY_A );
	$out = array();
	if ( is_array( $rows ) ) {
		foreach ( $rows as $row ) {
			$dest = (string) $row['destination'];
			if ( isset( $out[ $dest ] ) ) { continue; }
			$out[ $dest ] = array(
				'destination' => $dest,
				'plan'        => (string) $row['plan'],
				'base_cents'  => (int) round( (float) $row['price'] * 100 ),
				'product_id'  => (int) $row['product_id'],
			);
			if ( count( $out ) >= $limit ) { break; }
		}
	}
	return array_values( $out );
}

/** Public storefront: one store, its colour, logo, markup prices. */
function chilly_store_shortcode(): string {
	if ( ! chilly_catalogue_host_ok() ) { return '<p>Stores are available on the staging store.</p>'; }
	require_once __DIR__ . '/src/ResellerStore.php';
	$slug  = sanitize_title( (string) get_query_var( 'chilly_store' ) );
	$owner = '' !== $slug ? chilly_store_owner_id( $slug ) : 0;
	$store = $owner > 0 ? chilly_store_of( $owner ) : array( 'name' => '', 'slug' => '', 'color' => '', 'logo' => '', 'status' => '' );
	if ( $owner <= 0 || $store['slug'] !== $slug || 'active' !== $store['status'] ) {
		return '<section class="chilly-card" data-store-missing="1"><h2>Store not found</h2><p>Check the store address, or browse <a href="' . esc_url( home_url( '/destinations/' ) ) . '">all destinations</a>.</p></section>';
	}
	$markup = (int) get_user_meta( $owner, 'chilly_markup_percent', true );
	$color  = \ChillyLean\ResellerStore::colorOk( $store['color'] ) ? $store['color'] : '#0b7285';
	$html   = '<section class="chilly-store" data-store="' . esc_attr( $slug ) . '" style="--chilly-store-accent:' . esc_attr( $color ) . '">'
		. '<div class="chilly-card" style="border-top:6px solid ' . esc_attr( $color ) . '">';
	if ( '' !== $store['logo'] && \ChillyLean\ResellerStore::logoOk( $store['logo'] ) ) {
		$html .= '<img src="' . esc_url( $store['logo'] ) . '" alt="' . esc_attr( $store['name'] ) . ' logo" width="160" height="64" style="max-width:160px;height:auto" />';
	}
	$html .= '<h2>' . esc_html( $store['name'] ) . '</h2>'
		. '<p>Travel eSIM plans. Prices in USD. Dry-run test store: checkout and provisioning are disabled, no payment is taken.</p></div>'
		. '<div class="chilly-store-grid" style="display:grid;gap:16px;grid-template-columns:repeat(auto-fit,minmax(min(260px,100%),1fr))">';
	foreach ( chilly_store_catalogue() as $item ) {
		$cents = \ChillyLean\ResellerStore::priceCents( $item['base_cents'], $markup );
		$html .= '<article class="chilly-card" data-store-plan="1"><h3>' . esc_html( $item['destination'] ) . '</h3>'
			. '<p>' . esc_html( $item['plan'] ) . '</p>'
			. '<p><strong>USD ' . esc_html( number_format( $cents / 100, 2 ) ) . '</strong></p>'
			. '<p><a href="' . esc_url( home_url( '/checkout/?chilly-dry-run=1&store=' . $slug ) ) . '">Checkout (dry-run disabled)</a></p></article>';
	}
	$html .= '</div>';
	if ( get_current_user_id() === $owner ) {
		$items = chilly_store_catalogue( 1 );
		if ( array() !== $items ) {
			$first = $items[0];
			$cents = \ChillyLean\ResellerStore::priceCents( $first['base_cents'], $markup );
			$html .= '<div class="chilly-card" data-store-simulate="1"><h3>Simulate one dry-run order</h3>'
				. '<p>' . esc_html( $first['destination'] ) . ' — ' . esc_html( $first['plan'] ) . ' — USD ' . esc_html( number_format( $cents / 100, 2 ) )
				. ' from your prepaid wallet. Simulation only: no payment, no eSIM.</p>'
				. '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
				. wp_nonce_field( 'chilly_store_simulate', '_wpnonce', true, false )
				. '<input type="hidden" name="action" value="chilly_store_simulate" />'
				. '<input type="hidden" name="product_id" value="' . esc_attr( (string) $first['product_id'] ) . '" />'
				. '<input type="hidden" name="sim_token" value="' . esc_attr( wp_generate_password( 32, false ) ) . '" />'
				. '<button type="submit">Simulate dry-run order</button></form></div>';
		}
	}
	return $html . '</section>';
}
add_shortcode( 'chilly_store', 'chilly_store_shortcode' );

/**
 * Simulate one store order against the owner's prepaid wallet.
 * Server recomputes price from the published product and own
 * markup; the browser amount is never trusted. Conditional debit,
 * one order row, one ledger row, idempotent per simulation key.
 */
function chilly_store_simulate(): void {
	check_admin_referer( 'chilly_store_simulate' );
	if ( ! chilly_catalogue_host_ok() ) { wp_safe_redirect( home_url( '/' ) ); exit; }
	require_once __DIR__ . '/src/ResellerStore.php';
	$user = wp_get_current_user();
	$back = home_url( '/partner/' );
	if ( $user->ID <= 0 || ! in_array( 'chilly_reseller', $user->roles, true ) ) {
		wp_safe_redirect( $back . '?store=invalid' ); exit;
	}
	$store      = chilly_store_of( $user->ID );
	$product_id = isset( $_POST['product_id'] ) ? absint( wp_unslash( $_POST['product_id'] ) ) : 0;
	$price_raw  = (string) get_post_meta( $product_id, '_price', true );
	$published  = 'product' === get_post_type( $product_id ) && 'publish' === get_post_status( $product_id );
	if ( '' === $store['slug'] || ! $published || 1 !== preg_match( '/^[0-9]+(\.[0-9]{1,2})?$/', $price_raw ) ) {
		wp_safe_redirect( $back . '?store=invalid' ); exit;
	}
	$markup = (int) get_user_meta( $user->ID, 'chilly_markup_percent', true );
	$cents  = \ChillyLean\ResellerStore::priceCents( (int) round( (float) $price_raw * 100 ), $markup );
	if ( $cents <= 0 ) { wp_safe_redirect( $back . '?store=invalid' ); exit; }
	global $wpdb;
	$w   = $wpdb->prefix . 'chilly_wallets';
	$o   = $wpdb->prefix . 'chilly_orders';
	$l   = $wpdb->prefix . 'chilly_ledger';
	if ( chilly_store_owner_id( $store['slug'] ) !== $user->ID ) {
		wp_safe_redirect( $back . '?store=slug' ); exit;
	}
	$sim_token = isset( $_POST['sim_token'] ) ? sanitize_text_field( wp_unslash( $_POST['sim_token'] ) ) : '';
	if ( 1 !== preg_match( '/^[A-Za-z0-9]{32}$/', $sim_token ) ) {
		wp_safe_redirect( $back . '?store=invalid' ); exit;
	}
	// Bound to this submission, never the clock: replay collides,
	// a new intentional simulation renders a fresh token.
	$key = 'store-sim-' . $user->ID . '-' . hash( 'sha256', $sim_token );
	$wpdb->query( 'START TRANSACTION' );
	$existing = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $o WHERE idempotency_key = %s", $key ) );
	if ( $existing > 0 ) {
		$wpdb->query( 'COMMIT' );
		wp_safe_redirect( $back . '?store=duplicate' ); exit;
	}
	$debited = $wpdb->query( $wpdb->prepare( "UPDATE $w SET balance_cents = balance_cents - %d WHERE user_id = %d AND balance_cents >= %d", $cents, $user->ID, $cents ) );
	if ( 1 !== (int) $debited ) {
		$wpdb->query( 'ROLLBACK' );
		wp_safe_redirect( $back . '?store=funds' ); exit;
	}
	$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $o (idempotency_key, user_id) VALUES (%s, %d)", $key, $user->ID ) );
	if ( 1 !== (int) $inserted ) {
		$wpdb->query( 'ROLLBACK' );
		wp_safe_redirect( $back . '?store=duplicate' ); exit;
	}
	$ledgered = $wpdb->insert( $l, array( 'user_id' => $user->ID, 'cents' => -$cents, 'kind' => 'store_simulation' ) );
	if ( 1 !== (int) $ledgered ) {
		$wpdb->query( 'ROLLBACK' );
		wp_safe_redirect( $back . '?store=invalid' ); exit;
	}
	$wpdb->query( 'COMMIT' );
	wp_safe_redirect( $back . '?store=simulated' ); exit;
}
add_action( 'admin_post_chilly_store_simulate', 'chilly_store_simulate' );

/** Login/dashboard marker for smoke/QA. */
function chilly_login_marker(): void {
	if ( ! chilly_catalogue_host_ok() ) { return; }
	echo '<p data-login="1" data-social="none-configured" data-dashboard-pages="4" hidden>login</p>';
}
add_action( 'wp_footer', 'chilly_login_marker', 32 );

/**
 * Story 94 (DEF-055): coupon dry-run check, Saily 32/55.
 * Native WooCommerce coupons need a real WooCommerce cart and
 * change totals; this dry-run staging site has neither a real
 * cart nor payment, so the check answers honestly and changes
 * nothing. Recognised codes come only from the admin option
 * below or the chilly_coupon_dry_run_codes filter. No code and
 * no discount is hardcoded, no submitted code is stored or
 * echoed, and no cart, order or coupon record is written. The
 * form posts like support and login, then redirects back with
 * only a fixed state word.
 */

/** Pure: normalise one raw code, or empty when not a string. */
function chilly_coupon_dry_run_normalize( mixed $raw ): string {
	return is_string( $raw ) ? strtoupper( trim( $raw ) ) : '';
}

/** Pure: well-formed means 3-32 of letters, numbers, - or _. */
function chilly_coupon_dry_run_well_formed( string $code ): bool {
	return 1 === preg_match( '/^[A-Z0-9][A-Z0-9_-]{2,31}$/', $code );
}

/**
 * Pure: keep only well-formed codes, deduped, capped at 50.
 *
 * @param mixed $raw Raw option or filter value.
 * @return array<int,string> Normalised codes.
 */
function chilly_coupon_dry_run_sanitize_codes( mixed $raw ): array {
	$codes = array();
	if ( is_array( $raw ) ) {
		foreach ( $raw as $item ) {
			$code = chilly_coupon_dry_run_normalize( $item );
			if ( chilly_coupon_dry_run_well_formed( $code ) && ! in_array( $code, $codes, true ) ) {
				$codes[] = $code;
			}
		}
	}
	return array_slice( $codes, 0, 50 );
}

/**
 * Configured dry-run codes: admin option, then filter.
 *
 * @return array<int,string> Normalised codes, never rendered
 * to visitors.
 */
function chilly_coupon_dry_run_codes(): array {
	$stored = get_option( 'chilly_coupon_dry_run_codes', array() );
	return chilly_coupon_dry_run_sanitize_codes(
		apply_filters( 'chilly_coupon_dry_run_codes', $stored )
	);
}

/**
 * Pure decision: invalid-format, unknown or recognised-dry-run.
 *
 * @param mixed             $raw   Submitted code.
 * @param array<int,string> $codes Configured codes.
 */
function chilly_coupon_dry_run_decision( mixed $raw, array $codes ): string {
	$code = chilly_coupon_dry_run_normalize( $raw );
	if ( ! chilly_coupon_dry_run_well_formed( $code ) ) {
		return 'invalid-format';
	}
	foreach ( $codes as $known ) {
		if ( hash_equals( $known, $code ) ) {
			return 'recognised-dry-run';
		}
	}
	return 'unknown';
}

/** Honest visitor wording per state; never echoes the code. */
function chilly_coupon_dry_run_message( string $state ): string {
	if ( 'invalid-format' === $state ) {
		return 'That code format is not valid. Use 3 to 32 letters, numbers, hyphens or underscores. No discount has been applied and your total is unchanged.';
	}
	if ( 'recognised-dry-run' === $state ) {
		return 'Code recognised for dry-run checking only. No discount has been applied, there is no payment change, and your total is unchanged on this staging site.';
	}
	if ( 'rate-limited' === $state ) {
		return 'Too many coupon checks. Try again later. No discount has been applied and your total is unchanged.';
	}
	return 'That code is not recognised. No discount has been applied and your total is unchanged.';
}

/**
 * Atomic coupon check counter, own prefix so login and support
 * limits stay exactly as they were. Unknown storage, a corrupt
 * value or a failed write returns 21, over the limit of 20.
 */
function chilly_coupon_rate_count( string $ip ): int {
	global $wpdb;
	$bucket = gmdate( 'YmdH' );
	$name   = 'chilly_coupon_rate_' . $bucket . '_' . md5( $ip . '|' . $bucket );
	$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '0', 'no')", $name ) );
	if ( false === $inserted || '' !== chilly_db_last_error() ) { return 21; }
	$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = CASE WHEN option_value REGEXP '^[0-9]+$' THEN option_value + 1 ELSE 21 END WHERE option_name = %s", $name ) );
	if ( false === $updated || 1 !== (int) $updated || '' !== chilly_db_last_error() ) { return 21; }
	$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
	if ( null === $value || '' !== chilly_db_last_error() || ! is_numeric( $value ) ) { return 21; }
	return (int) $value;
}

/** Delete expired coupon counter rows, bounded like support. */
function chilly_coupon_rate_cleanup(): void {
	global $wpdb;
	$cutoff = 'chilly_coupon_rate_' . gmdate( 'YmdH', time() - HOUR_IN_SECONDS );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND ( option_name < %s OR option_name NOT REGEXP %s ) ORDER BY option_name LIMIT 100", $wpdb->esc_like( 'chilly_coupon_rate_' ) . '%', $cutoff, '^chilly_coupon_rate_20[0-9]{8}_[0-9a-f]{32}$' ) );
}
add_action( 'chilly_coupon_rate_cleanup_cron', 'chilly_coupon_rate_cleanup' );

function chilly_schedule_coupon_rate_cleanup(): void {
	if ( ! wp_next_scheduled( 'chilly_coupon_rate_cleanup_cron' ) ) {
		wp_schedule_event( time(), 'hourly', 'chilly_coupon_rate_cleanup_cron' );
	}
}
add_action( 'init', 'chilly_schedule_coupon_rate_cleanup', 5 );

/**
 * Check handler: nonce, test2 only, 20 per hour per address.
 * Redirects back to cart or checkout with only the fixed
 * state word; the submitted code never travels or is stored.
 */
function chilly_coupon_dry_run_check(): void {
	check_admin_referer( 'chilly_coupon_dry_run' );
	$return = isset( $_POST['chilly_coupon_return'] ) && is_string( $_POST['chilly_coupon_return'] ) ? sanitize_text_field( wp_unslash( $_POST['chilly_coupon_return'] ) ) : 'cart';
	$back   = 'checkout' === $return ? '/checkout/?chilly-dry-run=1&coupon_state=' : '/cart/?coupon_state=';
	if ( ! chilly_catalogue_host_ok() ) {
		wp_safe_redirect( home_url( $back . 'unknown' ) );
		exit;
	}
	$ip = isset( $_SERVER['REMOTE_ADDR'] ) && is_string( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
	if ( chilly_coupon_rate_count( $ip ) > 20 ) {
		wp_safe_redirect( home_url( $back . 'rate-limited' ) );
		exit;
	}
	$raw   = isset( $_POST['chilly_coupon_code'] ) && is_string( $_POST['chilly_coupon_code'] ) ? sanitize_text_field( wp_unslash( $_POST['chilly_coupon_code'] ) ) : '';
	$state = chilly_coupon_dry_run_decision( $raw, chilly_coupon_dry_run_codes() );
	wp_safe_redirect( home_url( $back . $state ) );
	exit;
}
add_action( 'admin_post_chilly_coupon_dry_run_check', 'chilly_coupon_dry_run_check' );
add_action( 'admin_post_nopriv_chilly_coupon_dry_run_check', 'chilly_coupon_dry_run_check' );

/** Pure: only a manage_options admin on test2 may view or save. */
function chilly_coupon_dry_run_admin_decision( bool $can_manage, bool $host_ok ): string {
	return $can_manage && $host_ok ? 'show' : 'forbidden';
}

function chilly_coupon_dry_run_menu(): void {
	add_menu_page( 'Coupon dry-run', 'Coupon dry-run', 'manage_options', 'chilly-coupon-dry-run', 'chilly_coupon_dry_run_render', 'dashicons-tickets-alt', 29 );
}
add_action( 'admin_menu', 'chilly_coupon_dry_run_menu' );

function chilly_coupon_dry_run_render(): void {
	if ( 'show' !== chilly_coupon_dry_run_admin_decision( current_user_can( 'manage_options' ), chilly_catalogue_host_ok() ) ) {
		wp_die( esc_html__( 'Forbidden.', 'chilly-lean' ), '', array( 'response' => 403 ) );
	}
	$codes = chilly_coupon_dry_run_sanitize_codes( get_option( 'chilly_coupon_dry_run_codes', array() ) );
	$saved = isset( $_GET['coupon_dry_run'] ) && is_string( $_GET['coupon_dry_run'] ) ? sanitize_text_field( wp_unslash( $_GET['coupon_dry_run'] ) ) : '';
	echo '<div class="wrap" data-coupon-dry-run-admin="status"><h1>' . esc_html__( 'Coupon dry-run codes', 'chilly-lean' ) . '</h1>';
	echo '<p>' . esc_html__( 'One code per line, 50 at most. Checking a code gives no discount in dry-run: it never changes a total or payment on this staging site. Codes are never shown to visitors. Leave empty and every well-formed code answers not recognised.', 'chilly-lean' ) . '</p>';
	if ( 'saved' === $saved ) {
		echo '<p data-coupon-dry-run-saved="1">' . esc_html__( 'Saved.', 'chilly-lean' ) . '</p>';
	}
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	echo wp_nonce_field( 'chilly_coupon_dry_run_save', '_wpnonce', true, false );
	echo '<input type="hidden" name="action" value="chilly_coupon_dry_run_save" />';
	echo '<p><label>' . esc_html__( 'Dry-run codes, one per line', 'chilly-lean' ) . '<br /><textarea name="coupon_codes" rows="6" cols="40" maxlength="1650">' . esc_textarea( implode( "\n", $codes ) ) . '</textarea></label></p>';
	echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Save codes', 'chilly-lean' ) . '</button></p></form></div>';
}

function chilly_coupon_dry_run_save(): void {
	check_admin_referer( 'chilly_coupon_dry_run_save' );
	if ( 'show' !== chilly_coupon_dry_run_admin_decision( current_user_can( 'manage_options' ), chilly_catalogue_host_ok() ) ) {
		wp_die( esc_html__( 'Forbidden.', 'chilly-lean' ), '', array( 'response' => 403 ) );
	}
	$raw   = isset( $_POST['coupon_codes'] ) && is_string( $_POST['coupon_codes'] ) ? sanitize_textarea_field( wp_unslash( $_POST['coupon_codes'] ) ) : '';
	$lines = preg_split( '/\r\n|\r|\n/', $raw );
	update_option( 'chilly_coupon_dry_run_codes', chilly_coupon_dry_run_sanitize_codes( false === $lines ? array() : $lines ), false );
	wp_safe_redirect( admin_url( 'admin.php?page=chilly-coupon-dry-run&coupon_dry_run=saved' ) );
	exit;
}
add_action( 'admin_post_chilly_coupon_dry_run_save', 'chilly_coupon_dry_run_save' );

/**
 * Story 65: delete-account request (not instant deletion).
 * Story 64 self-service deletion was discarded: no check-then-delete race
 * guarantee exists against external writers. This only records a request
 * as a private support ticket in the existing ticket storage for support
 * to verify and act on. Nothing is deleted here.
 */

/**
 * Pure decision: exact confirm, role subset, duplicate, rate.
 *
 * @param string[] $roles Current user roles.
 */
function chilly_delete_request_decision( bool $logged_in, array $roles, bool $can_manage, mixed $confirm, mixed $understand, bool $already, bool $rate_ok ): string {
	if ( ! $logged_in ) { return 'logged-out'; }
	$allowed = array( 'customer', 'chilly_reseller', 'chilly_affiliate' );
	if ( $can_manage || array() === $roles || array() !== array_diff( $roles, $allowed ) ) { return 'contact-support'; }
	if ( $already ) { return 'already-requested'; }
	if ( 'DELETE REQUEST' !== $confirm || '1' !== $understand ) { return 'bad-confirm'; }
	if ( ! $rate_ok ) { return 'rate-limited'; }
	return 'create';
}

/** Claim row name for one pending request per user (id only, no email). */
function chilly_delete_request_claim_name( int $user_id ): string {
	return 'chilly_delete_request_' . $user_id;
}

/** True when a claim row exists; null when storage state is unknown. */
function chilly_delete_request_already( int $user_id ): ?bool {
	global $wpdb;
	$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", chilly_delete_request_claim_name( $user_id ) ) );
	if ( '' !== (string) $wpdb->last_error ) { return null; }
	return null !== $value;
}

/** Reuse the existing support rate counter: same bucket, 5 per hour. */
function chilly_delete_request_rate_count( string $ip ): int {
	return chilly_support_rate_count( $ip );
}

/** My Account section: request form, already message, or contact support. */
function chilly_delete_request_section(): void {
	if ( ! chilly_catalogue_host_ok() || ! is_user_logged_in() ) { return; }
	$user = wp_get_current_user();
	$already = chilly_delete_request_already( $user->ID );
	$decision = chilly_delete_request_decision( true, $user->roles, current_user_can( 'manage_options' ), 'DELETE REQUEST', '1', true === $already, true );
	$state = isset( $_GET['delete_request'] ) ? sanitize_text_field( wp_unslash( $_GET['delete_request'] ) ) : '';
	$marker = 'create' === $decision && null !== $already ? 'form' : ( 'create' === $decision ? 'already-requested' : $decision );
	echo '<section class="chilly-card chilly-delete-request" data-delete-request="' . esc_attr( $marker ) . '"><h2>' . esc_html__( 'Delete your account', 'chilly-lean' ) . '</h2>';
	if ( 'contact-support' === $decision ) {
		echo '<p>' . esc_html__( 'Account deletion for this account is handled by support. Please contact support and they will help you.', 'chilly-lean' ) . '</p>'
			. '<p><a class="chilly-delete-request-link" href="' . esc_url( home_url( '/support/' ) ) . '">' . esc_html__( 'Contact support', 'chilly-lean' ) . '</a></p></section>';
		return;
	}
	echo '<p>' . esc_html__( 'Your account is not deleted instantly when you send this request. Support will first check who you are and check your records, wallet and orders. Support will then delete the account or explain what is stopping it. Support will reply to you; we do not promise a time here.', 'chilly-lean' ) . '</p>';
	if ( 'received' === $state ) { echo '<p role="status">' . esc_html__( 'Request received. Your account is still open. Support will reply to you.', 'chilly-lean' ) . '</p>'; }
	if ( 'rejected' === $state ) { echo '<p role="alert">' . esc_html__( 'Request not accepted. Check the form and try again later. Nothing was deleted.', 'chilly-lean' ) . '</p>'; }
	if ( 'already-requested' === $decision || 'already' === $state || null === $already ) {
		echo '<p role="status">' . esc_html__( 'You have already requested account deletion, so no new request was created. Your account is still open until support replies. If you need help with that request, contact support.', 'chilly-lean' ) . '</p>'
			. '<p><a class="chilly-delete-request-link" href="' . esc_url( home_url( '/support/' ) ) . '">' . esc_html__( 'Contact support', 'chilly-lean' ) . '</a></p></section>';
		return;
	}
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
		. wp_nonce_field( 'chilly_delete_request', '_wpnonce', true, false )
		. '<input type="hidden" name="action" value="chilly_delete_request" />'
		. '<label>' . esc_html__( 'Type DELETE REQUEST to confirm', 'chilly-lean' ) . ' <input type="text" name="delete_confirm" required maxlength="32" autocomplete="off" /></label>'
		. '<label class="chilly-delete-request-check"><input type="checkbox" name="delete_understand" value="1" required /> '
		. esc_html__( 'I understand support must check my account first, and my account stays open until support replies.', 'chilly-lean' ) . '</label>'
		. '<button type="submit">' . esc_html__( 'Request account deletion', 'chilly-lean' ) . '</button></form></section>';
}
add_action( 'woocommerce_account_dashboard', 'chilly_delete_request_section', 20 );

/** Record one pending delete-account support ticket; deletes nothing. */
function chilly_delete_request_submit(): void {
	$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
	if ( 'POST' !== $method ) { wp_safe_redirect( home_url( '/my-account/?delete_request=rejected' ) ); exit; }
	check_admin_referer( 'chilly_delete_request' );
	if ( ! chilly_catalogue_host_ok() ) { wp_safe_redirect( home_url( '/' ) ); exit; }
	$user = wp_get_current_user();
	$confirm = isset( $_POST['delete_confirm'] ) && is_string( $_POST['delete_confirm'] ) ? wp_unslash( $_POST['delete_confirm'] ) : null;
	$understand = isset( $_POST['delete_understand'] ) && is_string( $_POST['delete_understand'] ) ? wp_unslash( $_POST['delete_understand'] ) : null;
	$already = $user->ID > 0 ? chilly_delete_request_already( $user->ID ) : false;
	if ( null === $already ) { wp_safe_redirect( home_url( '/my-account/?delete_request=rejected' ) ); exit; }
	$decision = chilly_delete_request_decision( $user->ID > 0, $user->roles, current_user_can( 'manage_options' ), $confirm, $understand, $already, true );
	if ( 'create' === $decision ) {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
		$decision = chilly_delete_request_decision( true, $user->roles, false, $confirm, $understand, false, chilly_delete_request_rate_count( $ip ) <= 5 );
	}
	if ( 'already-requested' === $decision ) { wp_safe_redirect( home_url( '/my-account/?delete_request=already' ) ); exit; }
	if ( 'create' !== $decision ) { wp_safe_redirect( home_url( '/my-account/?delete_request=rejected' ) ); exit; }
	global $wpdb;
	$claim_name = chilly_delete_request_claim_name( $user->ID );
	$claim_value = wp_unique_id( 'claim-' );
	$claimed = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $claim_name, $claim_value ) );
	if ( false === $claimed || '' !== (string) $wpdb->last_error ) { wp_safe_redirect( home_url( '/my-account/?delete_request=rejected' ) ); exit; }
	if ( 1 !== (int) $claimed ) { wp_safe_redirect( home_url( '/my-account/?delete_request=already' ) ); exit; }
	$ticket_id = wp_insert_post( array(
		'post_type' => 'post', 'post_status' => 'private', 'post_author' => $user->ID,
		'post_title' => 'Support ticket: Delete account request',
		'post_content' => "Delete account request. Support to verify identity, records, wallet and orders, then delete or explain the block.\n\nCategory: delete-account\nUser ID: " . $user->ID . "\nContact: " . $user->user_email,
	), true );
	if ( is_wp_error( $ticket_id ) ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $claim_name, $claim_value ) );
		wp_safe_redirect( home_url( '/my-account/?delete_request=rejected' ) ); exit;
	}
	add_post_meta( (int) $ticket_id, '_chilly_ticket_category', 'delete-account', true );
	add_post_meta( (int) $ticket_id, '_chilly_ticket_status', 'pending', true );
	add_post_meta( (int) $ticket_id, '_chilly_ticket_user_id', $user->ID, true );
	$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", (string) $ticket_id, $claim_name, $claim_value ) );
	wp_safe_redirect( home_url( '/my-account/?delete_request=received' ) );
	exit;
}
add_action( 'admin_post_chilly_delete_request', 'chilly_delete_request_submit' );

/** Story 125: marketing email choice. Default No. Saving sends no email. */
function chilly_marketing_email_choice( int $user_id ): string {
	$saved = get_user_meta( $user_id, 'chilly_marketing_email_opt_in', true );
	return 'yes' === $saved ? 'yes' : 'no';
}
function chilly_marketing_email_section(): void {
	if ( ! chilly_catalogue_host_ok() || ! is_user_logged_in() || ! current_user_can( 'read' ) ) { return; }
	$user = wp_get_current_user();
	if ( $user->ID <= 0 ) { return; }
	$choice = chilly_marketing_email_choice( $user->ID );
	$state = isset( $_GET['marketing_email'] ) && is_string( $_GET['marketing_email'] ) ? sanitize_text_field( wp_unslash( $_GET['marketing_email'] ) ) : '';
	echo '<section class="chilly-card chilly-marketing-email" data-marketing-email="' . esc_attr( $choice ) . '"><h2>' . esc_html__( 'Marketing email', 'chilly-lean' ) . '</h2>';
	echo '<p>' . esc_html__( 'Choose if we may send you marketing email about offers and news. Saving this choice does not send you an email. Order, login and other needed email will still be sent.', 'chilly-lean' ) . '</p>';
	if ( 'saved' === $state ) { echo '<p role="status">' . esc_html__( 'Your marketing email choice is saved.', 'chilly-lean' ) . '</p>'; }
	if ( 'rejected' === $state ) { echo '<p role="alert">' . esc_html__( 'Your choice was not saved. Please try again.', 'chilly-lean' ) . '</p>'; }
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
		. wp_nonce_field( 'chilly_marketing_email', '_wpnonce', true, false )
		. '<input type="hidden" name="action" value="chilly_marketing_email" />'
		. '<fieldset class="chilly-marketing-email-choices"><legend>' . esc_html__( 'Send me marketing email?', 'chilly-lean' ) . '</legend>'
		. '<label><input type="radio" name="marketing_email" value="yes"' . checked( $choice, 'yes', false ) . ' /> ' . esc_html__( 'Yes', 'chilly-lean' ) . '</label>'
		. '<label><input type="radio" name="marketing_email" value="no"' . checked( $choice, 'no', false ) . ' /> ' . esc_html__( 'No', 'chilly-lean' ) . '</label>'
		. '</fieldset><button type="submit">' . esc_html__( 'Save choice', 'chilly-lean' ) . '</button></form></section>';
}
add_action( 'woocommerce_account_dashboard', 'chilly_marketing_email_section', 15 );
function chilly_marketing_email_save(): void {
	$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
	if ( 'POST' !== $method ) { wp_safe_redirect( home_url( '/my-account/?marketing_email=rejected' ) ); exit; }
	check_admin_referer( 'chilly_marketing_email' );
	if ( ! chilly_catalogue_host_ok() || ! is_user_logged_in() || ! current_user_can( 'read' ) ) { wp_safe_redirect( home_url( '/my-account/?marketing_email=rejected' ) ); exit; }
	$user = wp_get_current_user();
	if ( $user->ID <= 0 ) { wp_safe_redirect( home_url( '/my-account/?marketing_email=rejected' ) ); exit; }
	$raw = isset( $_POST['marketing_email'] ) && is_string( $_POST['marketing_email'] ) ? sanitize_text_field( wp_unslash( $_POST['marketing_email'] ) ) : '';
	if ( 'yes' !== $raw && 'no' !== $raw ) { wp_safe_redirect( home_url( '/my-account/?marketing_email=rejected' ) ); exit; }
	update_user_meta( $user->ID, 'chilly_marketing_email_opt_in', $raw );
	wp_safe_redirect( home_url( '/my-account/?marketing_email=saved' ) );
	exit;
}
add_action( 'admin_post_chilly_marketing_email', 'chilly_marketing_email_save' );

/**
 * Story 116: vanilla theme data gaps, in the plugin where they belong.
 *
 * The parked chilly-lean theme carried destination derivation, plan
 * cards and search in its functions file. The vanilla theme is
 * presentation only, so those proven gaps move here, written fresh:
 * destinations deduplicated by name with plan count and least
 * published price, destination plans with a truthful All, Unlimited
 * and Fixed toggle, plan fine print, destination search and the
 * /destinations/ route. Everything derives from published
 * WooCommerce products and categories. Nothing is hardcoded, absent
 * supplier facts say so plainly, and dry-run is unchanged: no
 * payment, no provisioning, no order path is added here.
 */

/**
 * Destination index from published products, one row per
 * destination name. Same-name categories are grouped: plans is
 * the distinct published product count across every same-name
 * category, term_ids lists them all, and slug/url point at the
 * shortest-slug category. The destination page renders exactly
 * that same set, so a card count always matches its linked page.
 *
 * @return array<int,array{name:string,slug:string,url:string,plans:int,min_price:float,term_ids:array<int,int>}>
 */
function chilly_vanilla_destination_index(): array {
	if ( ! taxonomy_exists( 'product_cat' ) || ! post_type_exists( 'product' ) ) {
		return array();
	}
	$cached = get_transient( 'chilly_vanilla_destination_index_v2' );
	if ( is_array( $cached ) ) {
		/** @var array<int,array{name:string,slug:string,url:string,plans:int,min_price:float,term_ids:array<int,int>}> $cached */
		return $cached;
	}
	global $wpdb;
	$rows  = $wpdb->get_results(
		"SELECT MIN(t.name) AS name,
		 SUBSTRING_INDEX(GROUP_CONCAT(t.slug ORDER BY LENGTH(t.slug) ASC, t.slug ASC), ',', 1) AS slug,
		 GROUP_CONCAT(DISTINCT tt.term_id) AS term_ids,
		 COUNT(DISTINCT p.ID) AS plans, MIN(CAST(pm.meta_value AS DECIMAL(12,4))) AS min_price
		 FROM {$wpdb->terms} t
		 JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id AND tt.taxonomy = 'product_cat'
		 JOIN {$wpdb->term_relationships} tr ON tr.term_taxonomy_id = tt.term_taxonomy_id
		 JOIN {$wpdb->posts} p ON p.ID = tr.object_id AND p.post_type = 'product' AND p.post_status = 'publish'
		 JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_price' AND pm.meta_value <> ''
		 GROUP BY LOWER(TRIM(t.name)) ORDER BY name ASC"
	);
	$index = array();
	if ( is_array( $rows ) ) {
		foreach ( $rows as $row ) {
			$link = get_term_link( (string) $row->slug, 'product_cat' );
			if ( is_wp_error( $link ) ) {
				continue;
			}
			$index[] = array(
				'name'      => (string) $row->name,
				'slug'      => (string) $row->slug,
				'url'       => $link,
				'plans'     => (int) $row->plans,
				'min_price' => round( (float) $row->min_price, 2 ),
				'term_ids'  => array_values( array_filter( array_map( 'intval', explode( ',', (string) $row->term_ids ) ) ) ),
			);
		}
	}
	set_transient( 'chilly_vanilla_destination_index_v2', $index, HOUR_IN_SECONDS );
	return $index;
}

/** Flush the destination index when catalogue data changes. */
function chilly_vanilla_destination_index_flush(): void {
	delete_transient( 'chilly_vanilla_destination_index_v2' );
	delete_transient( 'chilly_vanilla_destination_index_v1' );
}
add_action( 'save_post_product', 'chilly_vanilla_destination_index_flush' );
add_action( 'deleted_post', 'chilly_vanilla_destination_index_flush' );
add_action( 'edited_product_cat', 'chilly_vanilla_destination_index_flush' );
add_action( 'created_product_cat', 'chilly_vanilla_destination_index_flush' );
add_action( 'deleted_product_cat', 'chilly_vanilla_destination_index_flush' );

/**
 * Destinations deduplicated by name. The index query already
 * groups same-name categories with a distinct plan count; this
 * keeps one row per name as the single entry point for cards,
 * search and the destination page term set.
 *
 * @return array<int,array{name:string,slug:string,url:string,plans:int,min_price:float,term_ids:array<int,int>}>
 */
function chilly_vanilla_destinations_deduped(): array {
	$by_name = array();
	foreach ( chilly_vanilla_destination_index() as $dest ) {
		$key = strtolower( trim( $dest['name'] ) );
		if ( ! isset( $by_name[ $key ] ) ) {
			$by_name[ $key ] = $dest;
		}
	}
	return array_values( $by_name );
}

/**
 * Every category id sharing the queried term's destination name,
 * so the destination page renders the exact set its card counted.
 *
 * @return array<int,int>
 */
function chilly_vanilla_destination_term_ids( WP_Term $term ): array {
	$key = strtolower( trim( $term->name ) );
	foreach ( chilly_vanilla_destinations_deduped() as $dest ) {
		if ( strtolower( trim( $dest['name'] ) ) === $key && array() !== $dest['term_ids'] ) {
			return $dest['term_ids'];
		}
	}
	return array( (int) $term->term_id );
}

/** Two-letter country code from the WooCommerce list, or empty. */
function chilly_vanilla_country_code( string $name, string $slug ): string {
	$countries = array();
	if ( function_exists( 'WC' ) && WC() && isset( WC()->countries ) ) {
		$list = WC()->countries->get_countries();
		if ( is_array( $list ) ) {
			$countries = $list;
		}
	}
	$norm   = static function ( string $value ): string {
		if ( function_exists( 'remove_accents' ) ) {
			$value = remove_accents( $value );
		}
		$value = strtolower( $value );
		$value = (string) preg_replace( '/[^a-z0-9]+/', ' ', $value );
		return trim( (string) preg_replace( '/\s+/', ' ', $value ) );
	};
	$wanted = $norm( $name );
	foreach ( $countries as $code => $country ) {
		if ( is_string( $country ) && $wanted === $norm( $country ) ) {
			return strtoupper( (string) $code );
		}
	}
	$aliases = array(
		'turkey'        => 'TR',
		'united states' => 'US',
		'south korea'   => 'KR',
		'north korea'   => 'KP',
		'bonaire' => 'BQ', 'brunei darussalam' => 'BN',
		'china mainland' => 'CN', 'cote d ivoire' => 'CI',
		'curacao' => 'CW', 'democratic republic of the congo' => 'CD',
		'french saint martin' => 'MF', 'hong kong china' => 'HK',
		'macao china' => 'MO', 'republic of the congo' => 'CG',
		'saint barthelemy' => 'BL', 'united kingdom' => 'GB',
		'vatican city' => 'VA',
	);
	if ( isset( $aliases[ $wanted ] ) && isset( $countries[ $aliases[ $wanted ] ] ) ) {
		return $aliases[ $wanted ];
	}
	$slug_code = strtoupper( trim( $slug ) );
	if ( 2 === strlen( $slug_code ) && isset( $countries[ $slug_code ] ) ) {
		return $slug_code;
	}
	return '';
}

/** Accessible flag, or an honest globe when the country is unknown. */
function chilly_vanilla_flag_html( string $name, string $slug ): string {
	$code = chilly_vanilla_country_code( $name, $slug );
	if ( '' === $code ) {
		return '<span class="chilly-flag chilly-flag-unknown" role="img" aria-label="'
			. esc_attr__( 'Regional or unknown destination, no country flag', 'example-hello-v2' )
			. '" data-country-code="">&#127760;</span>';
	}
	$flag = '';
	foreach ( str_split( $code ) as $letter ) {
		$flag .= mb_chr( 0x1F1E6 + ord( $letter ) - 65, 'UTF-8' );
	}
	return '<span class="chilly-flag" role="img" aria-label="'
		. esc_attr( sprintf( __( 'Flag of %s', 'example-hello-v2' ), $name ) )
		. '" data-country-code="' . esc_attr( $code ) . '"><span aria-hidden="true">'
		. esc_html( $flag ) . '</span><span class="chilly-flag-code">'
		. esc_html( $code ) . '</span></span>';
}

/** Honest empty state, never invented rows. */
function chilly_vanilla_empty_plans(): string {
	return '<div class="chilly-empty"><strong>'
		. esc_html__( 'Plans updating — check back shortly.', 'example-hello-v2' )
		. '</strong><p>'
		. esc_html__( 'Destinations appear here automatically once plans are published. Nothing is shown until real plans exist.', 'example-hello-v2' )
		. '</p></div>';
}

/**
 * Destination cards. Popular shows at most eight, most plans first,
 * then Show all. Full list carries filter and sort controls.
 */
function chilly_vanilla_destinations( bool $popular = false ): string {
	$entries = chilly_vanilla_destinations_deduped();
	if ( array() === $entries ) {
		return chilly_vanilla_empty_plans();
	}
	if ( $popular ) {
		usort(
			$entries,
			static fn( array $a, array $b ): int =>
				( $b['plans'] <=> $a['plans'] ) ?: strcasecmp( $a['name'], $b['name'] )
		);
		$entries = array_slice( $entries, 0, 8 );
	} else {
		usort(
			$entries,
			static fn( array $a, array $b ): int => strcasecmp( $a['name'], $b['name'] )
		);
	}
	$items = '';
	foreach ( $entries as $entry ) {
		$price = number_format( $entry['min_price'], 2 );
		$items .= '<li data-dest-name="' . esc_attr( $entry['name'] )
			. '" data-dest-plans="' . esc_attr( (string) $entry['plans'] )
			. '" data-dest-min-price-usd="' . esc_attr( (string) $entry['min_price'] ) . '"><a href="'
			. esc_url( $entry['url'] ) . '">' . chilly_vanilla_flag_html( $entry['name'], $entry['slug'] )
			. '<span class="chilly-dest-main"><span class="chilly-dest-name">'
			. esc_html( $entry['name'] ) . '</span><span class="chilly-dest-meta">'
			. esc_html( $entry['plans'] . ' ' . ( 1 === $entry['plans'] ? __( 'plan', 'example-hello-v2' ) : __( 'plans', 'example-hello-v2' ) ) )
			. ' &middot; ' . esc_html__( 'from', 'example-hello-v2' )
			. ' <span data-chilly-price-usd="' . esc_attr( (string) $entry['min_price'] ) . '">USD '
			. esc_html( $price ) . '</span></span></span>'
			. '<span aria-hidden="true">&rsaquo;</span></a></li>';
	}
	if ( $popular ) {
		return '<div class="chilly-dest-wrap chilly-popular" data-popular-destinations="live">'
			. '<ul class="chilly-dest-list">' . $items . '</ul>'
			. '<p class="chilly-show-all-wrap"><a class="chilly-show-all" href="'
			. esc_url( home_url( '/destinations/' ) ) . '">'
			. esc_html__( 'Show all destinations', 'example-hello-v2' ) . '</a></p></div>';
	}
	static $n = 0;
	++$n;
	$total    = count( $entries );
	$controls = '<div class="chilly-dest-controls" data-destination-sort-filter="live">'
		. '<label for="chilly-dest-filter-' . $n . '">' . esc_html__( 'Filter destinations', 'example-hello-v2' )
		. '<input id="chilly-dest-filter-' . $n . '" class="chilly-dest-filter" type="search" '
		. 'placeholder="' . esc_attr__( 'Type a destination name', 'example-hello-v2' )
		. '" autocomplete="off" maxlength="80" /></label>'
		. '<label for="chilly-dest-sort-' . $n . '">' . esc_html__( 'Sort destinations', 'example-hello-v2' )
		. '<select id="chilly-dest-sort-' . $n . '" class="chilly-dest-sort">'
		. '<option value="name">' . esc_html__( 'Name A-Z', 'example-hello-v2' ) . '</option>'
		. '<option value="price">' . esc_html__( 'Lowest price first', 'example-hello-v2' ) . '</option>'
		. '<option value="plans">' . esc_html__( 'Most plans first', 'example-hello-v2' ) . '</option>'
		. '</select></label>'
		. '<p class="chilly-dest-status" role="status" aria-live="polite" data-status-template="'
		. esc_attr__( '%1$s of %2$s destinations', 'example-hello-v2' ) . '">'
		. esc_html( sprintf( __( '%1$s of %2$s destinations', 'example-hello-v2' ), $total, $total ) ) . '</p></div>';
	return  '<div class="chilly-dest-wrap" data-all-destinations="live"><h2>' . esc_html__( 'All destinations', 'example-hello-v2' ) . '</h2>' . $controls
		. '<ul class="chilly-dest-list">' . $items . '</ul>'
		. '<p class="chilly-dest-empty chilly-empty" hidden>'
		. esc_html__( 'No destinations match your filter. Clear the filter to see every destination.', 'example-hello-v2' )
		. '</p></div>';
}

/** Shortcode wrapper, attributes never reach the bool parameter. */
function chilly_vanilla_destinations_shortcode(): string {
	return chilly_vanilla_destinations();
}
add_shortcode( 'chilly_destinations', 'chilly_vanilla_destinations_shortcode' );

/** Home popular destinations, at most eight. */
function chilly_vanilla_popular_destinations(): string {
	return chilly_vanilla_destinations( true );
}
add_shortcode( 'chilly_popular_destinations', 'chilly_vanilla_popular_destinations' );

/** Full destinations list at /destinations/, no database page needed. */
function chilly_vanilla_destinations_page(): void {
	$path = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] )
		? trim( (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ), '/' ) : '';
	if ( 'destinations' !== $path ) {
		return;
	}
	$header = do_blocks( '<!-- wp:template-part {"slug":"header","tagName":"header"} /-->' );
	$footer = do_blocks( '<!-- wp:template-part {"slug":"footer","tagName":"footer"} /-->' );
	status_header( 200 );
	echo '<!DOCTYPE html><html ' . get_language_attributes() . '><head><meta charset="'
		. esc_attr( get_bloginfo( 'charset' ) ) . '"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'
		. esc_html__( 'All destinations', 'example-hello-v2' ) . ' | ' . esc_html( get_bloginfo( 'name' ) ) . '</title>';
	wp_head();
	echo '</head><body>' . $header;
	echo '<main id="chilly-main" tabindex="-1" class="chilly-section chilly-all-destinations">'
		. '<h1>' . esc_html__( 'All destinations', 'example-hello-v2' ) . '</h1>'
		. '<p class="chilly-dest-sub">' . esc_html__( 'Every destination with published plans, once each, with the lowest published price. Pick one to see its plans.', 'example-hello-v2' ) . '</p>'
		. chilly_vanilla_search_form()
		. chilly_vanilla_destinations()
		. '</main>';
	echo $footer;
	wp_footer();
	echo '</body></html>';
	exit;
}
add_action( 'template_redirect', 'chilly_vanilla_destinations_page' );

/** Pill destination search form. Submit resolves server-side. */
function chilly_vanilla_search_form(): string {
	static $n = 0;
	++$n;
	return '<form class="chilly-search" method="get" role="search" action="' . esc_url( home_url( '/' ) )
		. '" toolname="search_destinations" tooldescription="Search published eSIM destinations by name or country code. Read-only navigation search." toolautosubmit>'
		. '<div class="chilly-search-pill"><label class="screen-reader-text" for="chilly-search-input-' . $n . '">'
		. esc_html__( 'Where are you travelling?', 'example-hello-v2' ) . '</label>'
		. '<input id="chilly-search-input-' . $n . '" class="chilly-search-input" type="search" name="chilly_destination" '
		. 'placeholder="' . esc_attr__( 'Where are you travelling?', 'example-hello-v2' ) . '" autocomplete="off" maxlength="80" '
		. 'role="combobox" aria-expanded="false" aria-controls="chilly-autocomplete-' . $n . '" aria-autocomplete="list" '
		. 'toolparamdescription="Destination name or two-letter country code" />'
		. '<button class="chilly-search-btn" type="submit">' . esc_html__( 'Search', 'example-hello-v2' ) . '</button></div>'
		. '<ul id="chilly-autocomplete-' . $n . '" class="chilly-autocomplete" role="listbox" hidden></ul>'
		. '<p class="screen-reader-text chilly-autocomplete-status" role="status" aria-live="polite"></p></form>';
}
add_shortcode( 'chilly_destination_search', 'chilly_vanilla_search_form' );

/** Search submit: exact or partial destination, else filtered list. */
function chilly_vanilla_search_redirect(): void {
	if ( ! isset( $_GET['chilly_destination'] ) || ! is_string( $_GET['chilly_destination'] ) ) {
		return;
	}
	$query = sanitize_text_field( wp_unslash( $_GET['chilly_destination'] ) );
	if ( '' === $query ) {
		return;
	}
	$entries = chilly_vanilla_destinations_deduped();
	foreach ( $entries as $dest ) {
		if ( 0 === strcasecmp( $dest['name'], $query ) ) {
			wp_safe_redirect( $dest['url'] );
			exit;
		}
	}
	foreach ( $entries as $dest ) {
		if ( false !== stripos( $dest['name'], $query ) ) {
			wp_safe_redirect( $dest['url'] );
			exit;
		}
	}
	wp_safe_redirect( add_query_arg( 'chilly_destination', $query, home_url( '/destinations/' ) ) );
	exit;
}
add_action( 'template_redirect', 'chilly_vanilla_search_redirect', 5 );

/**
 * Plan type from published title and meta only. Unlimited when the
 * title says Unlimited, or a one-day plan with fair-use meta (daily
 * allowance, then fair-use speed). Everything else is Fixed.
 */
function chilly_vanilla_plan_type( string $title, string $validity, string $fup ): string {
	if ( false !== stripos( $title, 'unlimited' ) ) {
		return 'unlimited';
	}
	if ( 1 === preg_match( '/^\s*1\s*day/i', $validity ) && '' !== trim( $fup ) ) {
		return 'unlimited';
	}
	return 'fixed';
}

/**
 * Plan fine print from published meta, absent facts stated
 * plainly. Plain form is carried into the dry-run cart so fine
 * print repeats in cart and checkout before any checkout path.
 */
function chilly_vanilla_fine_print( int $product_id, bool $plain = false ): string {
	$fields = array(
		'_chilly_data'       => __( 'Data', 'example-hello-v2' ),
		'_chilly_validity'   => __( 'Validity', 'example-hello-v2' ),
		'_chilly_speed'      => __( 'Speed', 'example-hello-v2' ),
		'_chilly_fup'        => __( 'Fair use', 'example-hello-v2' ),
		'_chilly_network'    => __( 'Network', 'example-hello-v2' ),
		'_chilly_hotspot'    => __( 'Hotspot', 'example-hello-v2' ),
		'_chilly_activation' => __( 'Activation', 'example-hello-v2' ),
	);
	$parts = array();
	foreach ( $fields as $key => $label ) {
		$val     = get_post_meta( $product_id, $key, true );
		$val     = is_string( $val ) && '' !== trim( $val ) ? trim( $val ) : __( 'not provided by supplier', 'example-hello-v2' );
		$parts[] = $plain ? $label . ': ' . $val
			: '<span class="chilly-fine-item"><strong>' . esc_html( $label ) . ':</strong> ' . esc_html( $val ) . '</span>';
	}
	return $plain ? implode( ' · ', $parts )
		: '<span class="chilly-plan-fine">' . implode( '', $parts ) . '</span>';
}

/** Fine print shortcode for the single product template. */
function chilly_vanilla_plan_fine_print_shortcode(): string {
	$product_id = get_the_ID();
	if ( ! $product_id ) {
		return '';
	}
	return '<div class="chilly-product-fineprint"><h2>'
		. esc_html__( 'Plan fine print', 'example-hello-v2' ) . '</h2>'
		. chilly_vanilla_fine_print( (int) $product_id ) . '</div>';
}
add_shortcode( 'chilly_plan_fine_print', 'chilly_vanilla_plan_fine_print_shortcode' );


/** One-day plan from published validity meta only. */
function chilly_vanilla_one_day( mixed $validity ): bool {
	return is_string( $validity ) && 1 === preg_match( '/^\s*1\s*day/i', $validity );
}

/**
 * Checkout bar shared by destination and single-product pages:
 * selected price, days selector for one-day plans, travellers
 * selector, add to cart, view cart and dry-run checkout (disabled).
 * Dry-run unchanged: the cart lives in the browser only, no
 * payment, order or provisioning path exists here.
 */
function chilly_vanilla_checkout_bar( string $first_label, string $first_price, bool $first_one_day ): string {
	$days       = '<span class="chilly-days-selector"' . ( $first_one_day ? '' : ' hidden' ) . '>'
		. '<span class="chilly-days-label">' . esc_html__( 'Days', 'example-hello-v2' ) . '</span>'
		. '<button type="button" class="chilly-days-minus" aria-label="' . esc_attr__( 'Remove one day', 'example-hello-v2' ) . '">&minus;</button>'
		. '<input class="chilly-days-input" type="number" min="1" max="30" step="1" value="1" aria-label="' . esc_attr__( 'Number of days', 'example-hello-v2' ) . '" />'
		. '<button type="button" class="chilly-days-plus" aria-label="' . esc_attr__( 'Add one day', 'example-hello-v2' ) . '">+</button></span>';
	$travellers = '<span class="chilly-travellers-selector">'
		. '<span class="chilly-travellers-label">' . esc_html__( 'Travellers', 'example-hello-v2' ) . '</span>'
		. '<button type="button" class="chilly-travellers-minus" aria-label="' . esc_attr__( 'Remove one traveller', 'example-hello-v2' ) . '">&minus;</button>'
		. '<input class="chilly-travellers-input" type="number" min="1" max="10" step="1" value="1" aria-label="' . esc_attr__( 'Number of travellers', 'example-hello-v2' ) . '" />'
		. '<button type="button" class="chilly-travellers-plus" aria-label="' . esc_attr__( 'Add one traveller', 'example-hello-v2' ) . '">+</button></span>';
	return '<div class="chilly-checkout-bar"><span>' . esc_html__( 'Selected plan', 'example-hello-v2' )
		. ': <strong class="chilly-selected-price" data-chilly-price-usd="' . esc_attr( $first_price ) . '">' . esc_html( $first_label ) . '</strong>'
		. ' <span class="chilly-price-breakdown"></span></span>' . $days . $travellers
		. '<button type="button" class="chilly-add-to-cart">' . esc_html__( 'Add to cart', 'example-hello-v2' ) . '</button>'
		. '<a class="chilly-view-cart" href="' . esc_url( home_url( '/cart/' ) ) . '">' . esc_html__( 'View cart', 'example-hello-v2' ) . '</a>'
		. '<span class="chilly-added-note" role="status"></span>'
		. '<button type="button" class="chilly-checkout-btn" disabled aria-disabled="true" data-dry-run="1">'
		. esc_html__( 'Checkout (dry-run)', 'example-hello-v2' ) . '</button></div>'
		. '<p class="chilly-dryrun-note">' . esc_html__( 'Dry-run staging: adding to cart takes no payment and provisions no eSIM.', 'example-hello-v2' ) . '</p>';
}

/**
 * Selectable plan radio carrying only published plan facts for
 * the browser dry-run cart. Escaped at every attribute.
 */
function chilly_vanilla_plan_radio( WP_Post $product, string $destination, bool $checked ): string {
	$price    = get_post_meta( $product->ID, '_price', true );
	$currency = get_post_meta( $product->ID, '_chilly_currency', true );
	$validity = get_post_meta( $product->ID, '_chilly_validity', true );
	$label    = ( is_string( $currency ) && '' !== $currency ? $currency . ' ' : 'USD ' )
		. ( is_string( $price ) && '' !== $price ? number_format( (float) $price, 2 ) : '' );
	return '<input type="radio" name="chilly-plan" value="' . esc_attr( (string) $product->ID )
		. '" data-price-label="' . esc_attr( $label )
		. '" data-price-usd="' . esc_attr( is_string( $price ) ? (string) (float) $price : '0' )
		. '" data-one-day="' . ( chilly_vanilla_one_day( $validity ) ? '1' : '0' )
		. '" data-plan-title="' . esc_attr( get_the_title( $product ) )
		. '" data-destination="' . esc_attr( $destination )
		. '" data-fine-print="' . esc_attr( chilly_vanilla_fine_print( (int) $product->ID, true ) ) . '"'
		. ( $checked ? ' checked' : '' ) . ' />';
}

/**
 * Single-product purchase form: the same days, travellers,
 * selected price, add to cart and dry-run checkout bar as the
 * destination page, for the queried published product only.
 */
function chilly_vanilla_plan_purchase(): string {
	$product_id = get_the_ID();
	if ( ! $product_id || 'product' !== get_post_type( $product_id ) || 'publish' !== get_post_status( $product_id ) ) {
		return '';
	}
	$product = get_post( $product_id );
	if ( ! $product instanceof WP_Post ) {
		return '';
	}
	$terms       = get_the_terms( $product_id, 'product_cat' );
	$destination = is_array( $terms ) && isset( $terms[0] ) ? $terms[0]->name : '';
	$price       = get_post_meta( $product_id, '_price', true );
	$currency    = get_post_meta( $product_id, '_chilly_currency', true );
	$validity    = get_post_meta( $product_id, '_chilly_validity', true );
	$label       = ( is_string( $currency ) && '' !== $currency ? $currency . ' ' : 'USD ' )
		. ( is_string( $price ) && '' !== $price ? number_format( (float) $price, 2 ) : '' );
	return '<form class="chilly-plan-form chilly-single-purchase" data-plan-purchase="1">'
		. '<div class="chilly-plan-row" data-plan-type="' . esc_attr( chilly_vanilla_plan_type( get_the_title( $product ), is_string( $validity ) ? $validity : '', is_string( get_post_meta( $product_id, '_chilly_fup', true ) ) ? get_post_meta( $product_id, '_chilly_fup', true ) : '' ) ) . '">'
		. '<label class="chilly-plan-select">' . chilly_vanilla_plan_radio( $product, $destination, true )
		. '<span>' . esc_html__( 'Select this plan', 'example-hello-v2' ) . '</span></label></div>'
		. chilly_vanilla_checkout_bar( $label, is_string( $price ) ? (string) (float) $price : '0', chilly_vanilla_one_day( $validity ) )
		. '</form>';
}
add_shortcode( 'chilly_plan_purchase', 'chilly_vanilla_plan_purchase' );

/** Theme toggle button for the native header part. */
function chilly_vanilla_theme_toggle(): string {
	return '<button type="button" class="chilly-theme-toggle" aria-pressed="false" aria-label="'
		. esc_attr__( 'Switch to dark mode', 'example-hello-v2' ) . '">&#9790;</button>';
}
add_shortcode( 'chilly_theme_toggle', 'chilly_vanilla_theme_toggle' );

/** Cart link with dry-run basket count for the header part. */
function chilly_vanilla_cart_link(): string {
	return '<a class="chilly-cart-link" href="' . esc_url( home_url( '/cart/' ) ) . '">'
		. esc_html__( 'Cart', 'example-hello-v2' )
		. ' <span class="chilly-cart-count" hidden>0</span></a>';
}
add_shortcode( 'chilly_cart_link', 'chilly_vanilla_cart_link' );

/** Configurable language and currency scope. One approved
 * configuration filter; final scope is Sohail's choice. Only
 * currencies with verified prices are enabled. Others are shown
 * disabled with the reason, never converted from an unproven
 * rate and never a USD value under another currency label. */
/** @return array{languages: array<string,string>, currencies: array<string,array{symbol:string,verified:bool}>} */
function chilly_locale_config(): array {
	$config = apply_filters( 'chilly_locale_config', array(
		'languages' => array( 'en' => '🇬🇧 English', 'ar' => '🇦🇪 العربية', 'hi' => '🇮🇳 हिन्दी', 'es' => '🇪🇸 Español' ),
		'currencies' => array( 'USD' => array( 'symbol' => '$', 'verified' => true ), 'AED' => array( 'symbol' => 'د.إ', 'verified' => false ), 'EUR' => array( 'symbol' => '€', 'verified' => false ), 'GBP' => array( 'symbol' => '£', 'verified' => false ), 'INR' => array( 'symbol' => '₹', 'verified' => false ) ),
	) );
	return is_array( $config ) ? $config : array( 'languages' => array( 'en' => '🇬🇧 English' ), 'currencies' => array( 'USD' => array( 'symbol' => '$', 'verified' => true ) ) );
}
function chilly_locale_controls(): string {
	$config = chilly_locale_config();
	$lang = '<label class="chilly-locale-label" for="chilly-language"><span class="screen-reader-text">Language</span>'
		. '<select id="chilly-language" class="chilly-language-select" aria-label="Language">';
	foreach ( $config['languages'] as $code => $name ) {
		$lang .= '<option value="' . esc_attr( (string) $code ) . '">' . esc_html( (string) $name ) . '</option>';
	}
	$lang .= '</select></label>';
	$cur = '<label class="chilly-locale-label" for="chilly-currency"><span class="screen-reader-text">Currency</span>'
		. '<select id="chilly-currency" class="chilly-currency-select" aria-label="Currency">';
	foreach ( $config['currencies'] as $code => $cur_config ) {
		$verified = ! empty( $cur_config['verified'] );
		$symbol = (string) $cur_config['symbol'];
		$cur .= '<option value="' . esc_attr( (string) $code ) . '"'
			. ( $verified ? '' : ' disabled title="Verified prices in this currency are not available yet"' )
			. '>' . esc_html( ( '' !== $symbol ? $symbol . ' ' : '' ) . (string) $code . ( $verified ? '' : ' (soon)' ) ) . '</option>';
	}
	$cur .= '</select></label>';
	return '<span class="chilly-locale-controls">' . $lang . $cur . '</span>';
}
add_shortcode( 'chilly_locale_controls', 'chilly_locale_controls' );

/**
 * Purchase script, vanilla theme only: the parked chilly-lean
 * theme carries its own destination script, and loading both
 * would double-bind add to cart after a rollback.
 */
function chilly_vanilla_purchase_assets(): void {
	if ( 'chilly-vanilla' !== get_stylesheet() ) {
		return;
	}
	wp_enqueue_script(
		'chilly-vanilla-purchase',
		plugins_url( 'assets/purchase.js', __FILE__ ),
		array(),
		'1.0.0',
		array(
			'strategy'  => 'defer',
			'in_footer' => true,
		)
	);
}
add_action( 'wp_enqueue_scripts', 'chilly_vanilla_purchase_assets' );

/** Guided help script, vanilla theme only (lean theme has its own). */
function chilly_vanilla_guided_help_assets(): void {
	if ( 'chilly-vanilla' !== get_stylesheet() ) {
		return;
	}
	wp_enqueue_script( 'chilly-help-search', plugins_url( 'assets/help-search.js', __FILE__ ), array(), '1', array( 'strategy' => 'defer', 'in_footer' => true ) );
	wp_enqueue_script(
		'chilly-guided-help',
		plugins_url( 'assets/guided-help.js', __FILE__ ),
		array(),
		'1.0.0',
		array( 'strategy' => 'defer', 'in_footer' => true )
	);
}
add_action( 'wp_enqueue_scripts', 'chilly_vanilla_guided_help_assets' );

/**
 * Dry-run cart and checkout panels, vanilla theme only. The cart
 * lives only in the browser; products stay not purchasable, no
 * WooCommerce order, payment or provisioning is created. Coupon
 * check and terms tick-box never enable payment in dry-run.
 */
function chilly_vanilla_cart_checkout_panel( string $content ): string {
	static $done = false;
	if ( $done || 'chilly-vanilla' !== get_stylesheet() || ! is_main_query() || ! in_the_loop() ) {
		return $content;
	}
	$is_cart_page     = function_exists( 'is_cart' ) && is_cart();
	$is_checkout_page = function_exists( 'is_checkout' ) && is_checkout();
	if ( ! $is_cart_page && ! $is_checkout_page ) {
		return $content;
	}
	$done  = true;
	$kind  = $is_checkout_page ? 'checkout' : 'cart';
	$panel = '<section class="' . ( $is_checkout_page ? 'chilly-dryrun-checkout' : 'chilly-dryrun-cart' )
		. '" data-dryrun-panel="' . $kind . '"><h2>'
		. esc_html( $is_checkout_page ? __( 'Checkout summary (dry-run)', 'example-hello-v2' ) : __( 'Your cart (dry-run)', 'example-hello-v2' ) ) . '</h2>'
		. '<div class="chilly-cart-items"></div>'
		. '<p class="chilly-cart-empty">' . esc_html__( 'Your cart is empty.', 'example-hello-v2' )
		. ' <a href="' . esc_url( home_url( '/destinations/' ) ) . '">' . esc_html__( 'Browse destinations', 'example-hello-v2' ) . '</a></p>'
		. '<p class="chilly-cart-total-row">' . esc_html__( 'Total', 'example-hello-v2' )
		. ': <strong class="chilly-cart-total">USD 0.00</strong></p>';
	$coupon_state   = isset( $_GET['coupon_state'] ) && is_string( $_GET['coupon_state'] ) ? sanitize_text_field( wp_unslash( $_GET['coupon_state'] ) ) : 'idle';
	if ( ! in_array( $coupon_state, array( 'invalid-format', 'unknown', 'recognised-dry-run', 'rate-limited' ), true ) ) {
		$coupon_state = 'idle';
	}
	$coupon_message = 'idle' !== $coupon_state && function_exists( 'chilly_coupon_dry_run_message' ) ? chilly_coupon_dry_run_message( $coupon_state ) : '';
	$panel         .= '<form class="chilly-coupon-dry-run" data-coupon-dry-run="1" method="post" action="'
		. esc_url( admin_url( 'admin-post.php' ) ) . '">'
		. wp_nonce_field( 'chilly_coupon_dry_run', '_wpnonce', true, false )
		. '<input type="hidden" name="action" value="chilly_coupon_dry_run_check" />'
		. '<input type="hidden" name="chilly_coupon_return" value="' . $kind . '" />'
		. '<label for="chilly-coupon-code-' . $kind . '">' . esc_html__( 'Coupon code (dry-run check)', 'example-hello-v2' ) . '</label>'
		. '<input id="chilly-coupon-code-' . $kind . '" class="chilly-coupon-code" type="text" name="chilly_coupon_code" maxlength="32" autocomplete="off" autocapitalize="characters" spellcheck="false" aria-describedby="chilly-coupon-note-' . $kind . '" />'
		. '<button type="submit" class="chilly-coupon-check">' . esc_html__( 'Check code (dry-run)', 'example-hello-v2' ) . '</button>'
		. '<p class="chilly-coupon-note" id="chilly-coupon-note-' . $kind . '">'
		. esc_html__( 'Dry-run check only: checking a code does not change your total or payment on this staging site.', 'example-hello-v2' ) . '</p>'
		. '<p class="chilly-coupon-status" data-coupon-state="' . esc_attr( $coupon_state ) . '" aria-live="polite">'
		. esc_html( $coupon_message ) . '</p></form>';
	if ( $is_cart_page ) {
		$panel .= '<p class="chilly-cart-actions"><button type="button" class="chilly-clear-cart">'
			. esc_html__( 'Clear cart', 'example-hello-v2' ) . '</button> '
			. '<a class="chilly-go-checkout" href="' . esc_url( home_url( '/checkout/?chilly-dry-run=1' ) ) . '">'
			. esc_html__( 'Go to checkout', 'example-hello-v2' ) . '</a></p>';
	} else {
		$panel .= '<label class="chilly-terms-consent" data-terms-consent="1">'
			. '<input type="checkbox" name="chilly_terms_accept" value="1" required aria-describedby="chilly-terms-note" /> '
			. esc_html__( 'I have read and agree to the', 'example-hello-v2' ) . ' '
			. '<a href="' . esc_url( home_url( '/terms/' ) ) . '">' . esc_html__( 'Terms', 'example-hello-v2' ) . '</a> '
			. esc_html__( 'and', 'example-hello-v2' ) . ' '
			. '<a href="' . esc_url( home_url( '/refund-policy/' ) ) . '">' . esc_html__( 'Refund policy', 'example-hello-v2' ) . '</a>.'
			. '</label>'
			. '<p class="chilly-terms-note" id="chilly-terms-note" data-terms-state="unticked" aria-live="polite">'
			. esc_html__( 'Tick the box to confirm you accept the terms. Payment stays disabled on this dry-run staging site either way.', 'example-hello-v2' ) . '</p>'
			. '<p><button type="button" class="chilly-pay-btn" disabled aria-disabled="true" data-dry-run="1">'
			. esc_html__( 'Pay (dry-run disabled)', 'example-hello-v2' ) . '</button></p>'
			. '<p class="chilly-dryrun-note">' . esc_html__( 'Dry-run staging: no payment is taken, no eSIM is provisioned and no order is created.', 'example-hello-v2' ) . '</p>';
	}
	return $panel . '</section>';
}
add_filter( 'the_content', 'chilly_vanilla_cart_checkout_panel' );

/** Let the dry-run checkout summary render though the Woo cart is empty. */
function chilly_vanilla_dryrun_checkout_no_redirect( bool $redirect ): bool {
	if ( 'chilly-vanilla' !== get_stylesheet() ) {
		return $redirect;
	}
	return isset( $_GET['chilly-dry-run'] ) ? false : $redirect;
}
add_filter( 'woocommerce_checkout_redirect_empty_cart', 'chilly_vanilla_dryrun_checkout_no_redirect' );

/**
 * Destination plans: one selectable card per published plan in
 * every same-name category (the exact set the destination card
 * counted, no page cap), price and details inside its own card,
 * toggle counts from the same classification as the cards, then
 * the shared checkout bar: days, travellers, selected price, add
 * to cart, view cart and dry-run checkout (disabled).
 */
function chilly_vanilla_destination(): string {
	$term = get_queried_object();
	if ( ! $term instanceof WP_Term || 'product_cat' !== $term->taxonomy || ! post_type_exists( 'product' ) ) {
		return chilly_vanilla_empty_plans();
	}
	$products = get_posts(
		array(
			'post_type'      => 'product',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'no_found_rows'  => true,
			'meta_key'       => '_price',
			'meta_query'     => array( array( 'key' => '_price', 'value' => '', 'compare' => '!=' ) ),
			'orderby'        => 'meta_value_num',
			'order'          => 'ASC',
			'tax_query'      => array(
				array(
					'taxonomy'         => 'product_cat',
					'field'            => 'term_id',
					'terms'            => chilly_vanilla_destination_term_ids( $term ),
					'include_children' => false,
				),
			),
		)
	);
	$crumb = '<nav class="chilly-breadcrumb" aria-label="Breadcrumb"><a href="' . esc_url( home_url( '/' ) ) . '">'
		. esc_html__( 'Home', 'example-hello-v2' ) . '</a> &rsaquo; <a href="' . esc_url( home_url( '/destinations/' ) ) . '">'
		. esc_html__( 'Destinations', 'example-hello-v2' ) . '</a> &rsaquo; <span aria-current="page">'
		. esc_html( $term->name ) . '</span></nav>';
	$head  = '<h1 class="chilly-dest-title">' . chilly_vanilla_flag_html( $term->name, $term->slug ) . ' '
		. esc_html( $term->name ) . ' ' . esc_html__( 'eSIM plans', 'example-hello-v2' ) . '</h1>';
	if ( array() === $products ) {
		return '<section class="chilly-destination" data-destination-page="empty">' . $crumb . $head
			. chilly_vanilla_empty_plans() . '</section>';
	}
	$counts = array(
		'all'       => count( $products ),
		'unlimited' => 0,
		'fixed'     => 0,
	);
	$types  = array();
	foreach ( $products as $i => $product ) {
		$validity      = get_post_meta( $product->ID, '_chilly_validity', true );
		$fup           = get_post_meta( $product->ID, '_chilly_fup', true );
		$types[ $i ]   = chilly_vanilla_plan_type(
			get_the_title( $product ),
			is_string( $validity ) ? $validity : '',
			is_string( $fup ) ? $fup : ''
		);
		$counts[ $types[ $i ] ]++;
	}
	$toggle = '<div class="chilly-plan-toggle" role="group" aria-label="'
		. esc_attr__( 'Plan type', 'example-hello-v2' ) . '">';
	foreach (
		array(
			'all'       => __( 'All plans', 'example-hello-v2' ),
			'unlimited' => __( 'Unlimited', 'example-hello-v2' ),
			'fixed'     => __( 'Fixed', 'example-hello-v2' ),
		) as $filter => $label
	) {
		$toggle .= '<button type="button" class="chilly-data-toggle-btn" data-filter="' . esc_attr( $filter ) . '" data-plan-filter="' . esc_attr( $filter )
			. '" aria-pressed="' . ( 'all' === $filter ? 'true' : 'false' ) . '">'
			. esc_html( $label ) . ' (' . esc_html( (string) $counts[ $filter ] ) . ')</button>';
	}
	$toggle .= '</div><p class="chilly-unlimited-note">'
		. esc_html__( 'Unlimited includes daily plans that continue at the fair-use speed shown on each plan after the daily allowance.', 'example-hello-v2' )
		. '</p>';
	$cards          = '';
	$first_label    = '';
	$first_price    = '0';
	$first_one_day  = false;
	foreach ( $products as $i => $product ) {
		$price    = get_post_meta( $product->ID, '_price', true );
		$currency = get_post_meta( $product->ID, '_chilly_currency', true );
		$data     = get_post_meta( $product->ID, '_chilly_data', true );
		$validity = get_post_meta( $product->ID, '_chilly_validity', true );
		$label    = ( is_string( $currency ) && '' !== $currency ? $currency . ' ' : 'USD ' )
			. ( is_string( $price ) && '' !== $price ? number_format( (float) $price, 2 ) : '' );
		$meta     = array();
		if ( is_string( $data ) && '' !== trim( $data ) ) {
			$meta[] = trim( $data );
		}
		if ( is_string( $validity ) && '' !== trim( $validity ) ) {
			$meta[] = trim( $validity ) . ' ' . __( 'validity', 'example-hello-v2' );
		}
		if ( 0 === $i ) {
			$first_label   = $label;
			$first_price   = is_string( $price ) ? (string) (float) $price : '0';
			$first_one_day = chilly_vanilla_one_day( $validity );
		}
		$cards .= '<li class="chilly-plan-card chilly-plan-row" data-plan-type="' . esc_attr( $types[ $i ] ) . '">'
			. '<label class="chilly-plan-select">' . chilly_vanilla_plan_radio( $product, $term->name, 0 === $i )
			. '<span>' . esc_html__( 'Select plan', 'example-hello-v2' ) . '</span></label>'
			. '<div class="chilly-plan-main"><span class="chilly-plan-name">'
			. esc_html( get_the_title( $product ) ) . '</span>'
			. ( array() === $meta ? '' : '<span class="chilly-plan-meta">' . esc_html( implode( ' · ', $meta ) ) . '</span>' )
			. '<details class="chilly-plan-details"><summary>'
			. esc_html__( 'Plan details', 'example-hello-v2' ) . '</summary>'
			. chilly_vanilla_fine_print( (int) $product->ID ) . '</details></div>'
			. '<div class="chilly-plan-price-wrap"><span class="chilly-plan-price" data-chilly-price-usd="'
			. esc_attr( is_string( $price ) ? (string) (float) $price : '0' ) . '">' . esc_html( $label ) . '</span>'
			. '<a class="chilly-plan-view" href="' . esc_url( (string) get_permalink( $product ) ) . '">'
			. esc_html__( 'View plan', 'example-hello-v2' ) . '</a></div></li>';
	}
	return '<section class="chilly-destination" data-destination-page="live" data-plan-count="'
		. esc_attr( (string) count( $products ) ) . '" data-plan-picker="1">' . $crumb . $head
		. '<p class="chilly-dest-sub">' . esc_html__( 'Every fact below comes from the published plan. Fine print is shown before checkout.', 'example-hello-v2' ) . ' <a href="' . esc_url( home_url( '/compatibility/' ) ) . '">' . esc_html__( 'Check phone compatibility', 'example-hello-v2' ) . '</a></p>'
		. $toggle
		. '<form class="chilly-plan-form"><ul class="chilly-plan-grid">' . $cards . '</ul>'
		. '<p class="chilly-plan-empty chilly-no-matching-plans chilly-empty" hidden>'
		. esc_html__( 'No plans of this type for this destination yet. Choose All plans to see every published plan.', 'example-hello-v2' )
		. '</p>'
		. chilly_vanilla_checkout_bar( $first_label, $first_price, $first_one_day )
		. '</form></section>';
}
add_shortcode( 'chilly_destination', 'chilly_vanilla_destination' );
add_shortcode( 'chilly_plan_picker', 'chilly_vanilla_destination' );

/** Story 124: compatibility and cookie pages in vanilla theme. */
function chilly_vanilla_compatibility(): string {
	$cards = array(
		array( __( '1. Is your phone carrier-unlocked?', 'example-hello-v2' ),
			__( 'An eSIM from Chilly only works in a carrier-unlocked phone. If your phone is locked to one carrier, another carrier eSIM will not activate. Ask your carrier whether your phone is unlocked, or test with a SIM from a different carrier. Paying off the phone does not always unlock it automatically.', 'example-hello-v2' ) ),
		array( __( '2. Does your phone support eSIM?', 'example-hello-v2' ),
			__( 'Open Settings and search for eSIM. On iPhone, look under Mobile Data or Cellular for Add eSIM. On Android, look under Network, Connections or SIMs for Add eSIM; the exact menu varies by brand. If there is no Add eSIM option anywhere, your phone probably does not support eSIM.', 'example-hello-v2' ) ),
		array( __( '3. Dial *#06# and look for an EID', 'example-hello-v2' ),
			__( 'Open the phone dialler and dial *#06#. If the screen lists an EID number as well as the IMEI, that is a strong sign the phone has eSIM hardware. If no EID is listed, go back to the settings check in step 2. Do not share your EID or IMEI with anyone — Chilly never asks for them.', 'example-hello-v2' ) ),
		array( __( 'General brand and model guidance', 'example-hello-v2' ),
			__( 'As general guidance only: many iPhone models from the XS and XR generation onwards, many Google Pixel models from the Pixel 3 generation onwards, and many recent Samsung Galaxy S, Note and Z models include eSIM. This is not a complete device list and not a guarantee: region and carrier variants differ, and some models sold in some countries have no eSIM. Always check the manufacturer or your carrier for your exact model before buying.', 'example-hello-v2' ) ),
	);
	$html = '<section class="chilly-compat" data-compatibility-check="live">'
		. '<h1>' . esc_html__( 'Check your phone before you buy', 'example-hello-v2' ) . '</h1>'
		. '<p class="chilly-compat-sub">' . esc_html__( 'Two things decide whether a Chilly eSIM can work on your phone: it must be carrier-unlocked, and it must support eSIM. These three checks take a minute and need no account.', 'example-hello-v2' ) . '</p><div class="chilly-compat-grid">';
	foreach ( $cards as $card ) {
		$code = str_contains( $card[0], '*#06#' ) ? '<p class="chilly-compat-code" aria-label="Dial star, hash, zero, six, hash">*#06#</p>' : '';
		$html .= '<article class="chilly-compat-card"><h2>' . esc_html( $card[0] ) . '</h2>' . $code . '<p>' . esc_html( $card[1] ) . '</p></article>';
	}
	$html .= '</div><div class="chilly-compat-unknown"><h2>' . esc_html__( 'Still not sure? The honest answer is unknown.', 'example-hello-v2' ) . '</h2><p>'
		. esc_html__( 'We cannot check your exact phone from this website, and this page collects nothing from you: there is no form and nothing is sent or stored. If any check above is unclear, treat compatibility as unknown and ask the manufacturer or your carrier before buying, rather than guessing.', 'example-hello-v2' )
		. '</p><p><a class="chilly-compat-cta" href="' . esc_url( home_url( '/shop/' ) ) . '">' . esc_html__( 'Browse destinations', 'example-hello-v2' ) . '</a></p></div></section>';
	return $html;
}
add_shortcode( 'chilly_compatibility', 'chilly_vanilla_compatibility' );
/** Story 57: serve /compatibility/ from the theme, no DB page needed. */
function chilly_vanilla_compatibility_page(): void {
	$path = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] )
		? trim( (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ), '/' ) : '';
	if ( 'compatibility' !== $path || 'chilly-vanilla' !== get_stylesheet() ) { return; }
	// Render the parts before wp_head(): rendering enqueues block
	// script modules (navigation imports @wordpress/interactivity),
	// and wp_head prints the import map for modules enqueued by
	// then. Rendering after wp_head left the module unresolvable.
	$header = do_blocks( '<!-- wp:template-part {"slug":"header"} /-->' );
	$footer = do_blocks( '<!-- wp:template-part {"slug":"footer"} /-->' );
	status_header( 200 );
	echo '<!DOCTYPE html><html ' . get_language_attributes() . '><head><meta charset="'
		. esc_attr( get_bloginfo( 'charset' ) ) . '"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'
		. esc_html__( 'Phone compatibility check', 'example-hello-v2' ) . ' | ' . esc_html( get_bloginfo( 'name' ) ) . '</title>';
	wp_head();
	echo '</head><body>';
	echo $header;
	echo '<main class="chilly-section">' . chilly_vanilla_compatibility() . '</main>';
	echo $footer;
	wp_footer();
	echo '</body></html>';
	exit;
}
add_action( 'template_redirect', 'chilly_vanilla_compatibility_page' );
function chilly_vanilla_cookies(): string {
	$rows = array(
		array( 'chilly_cookie_consent', __( 'Necessary. Remembers your accept or reject choice for 180 days.', 'example-hello-v2' ) ),
		array( __( 'WordPress login and shop session cookies', 'example-hello-v2' ), __( 'Necessary. Set only when you sign in or use the basket, so the shop knows it is you.', 'example-hello-v2' ) ),
		array( 'chilly_ref', __( 'Optional, affiliate attribution for 30 days. Set only after you accept optional cookies and arrive through an affiliate link; rejecting clears it.', 'example-hello-v2' ) ),
		array( 'chilly-theme, chilly-currency, chilly-language, chilly-dryrun-cart', __( 'Functional browser storage on your device, set only by your own choices (theme, currency, language, dry-run basket). Not sent to us as tracking.', 'example-hello-v2' ) ),
	);
	$html = '<section class="chilly-cookies" data-cookie-page="live"><h1>'
		. esc_html__( 'Cookies and browser storage', 'example-hello-v2' ) . '</h1><p>'
		. esc_html__( 'No analytics or advertising cookies are currently used, and no optional tracking runs before you accept. If that ever changes, this page will name it first and it will still wait for your acceptance.', 'example-hello-v2' )
		. '</p><p role="status" data-cookie-status></p><div class="chilly-cookie-actions">'
		. '<button type="button" class="chilly-cookie-btn" data-cookie-choice="accepted">' . esc_html__( 'Accept optional', 'example-hello-v2' ) . '</button>'
		. '<button type="button" class="chilly-cookie-btn" data-cookie-choice="rejected">' . esc_html__( 'Reject optional', 'example-hello-v2' ) . '</button></div><ul class="chilly-cookie-list">';
	foreach ( $rows as $row ) {
		$html .= '<li><strong>' . esc_html( $row[0] ) . '</strong> — ' . esc_html( $row[1] ) . '</li>';
	}
	return $html . '</ul><p><a href="' . esc_url( home_url( '/privacy-policy/' ) ) . '">'
		. esc_html__( 'Privacy policy', 'example-hello-v2' ) . '</a></p></section>';
}
add_shortcode( 'chilly_cookies', 'chilly_vanilla_cookies' );
/** Story 60: serve /cookies/ from the theme, no DB page needed. */
function chilly_vanilla_cookies_page(): void {
	$path = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] )
		? trim( (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ), '/' ) : '';
	if ( 'cookies' !== $path || 'chilly-vanilla' !== get_stylesheet() ) { return; }
	$header = do_blocks( '<!-- wp:template-part {"slug":"header"} /-->' );
	$footer = do_blocks( '<!-- wp:template-part {"slug":"footer"} /-->' );
	status_header( 200 );
	echo '<!DOCTYPE html><html ' . get_language_attributes() . '><head><meta charset="'
		. esc_attr( get_bloginfo( 'charset' ) ) . '"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'
		. esc_html__( 'Cookies', 'example-hello-v2' ) . ' | ' . esc_html( get_bloginfo( 'name' ) ) . '</title>';
	wp_head();
	echo '</head><body>' . $header;
	echo '<main class="chilly-section">' . chilly_vanilla_cookies() . chilly_legal_version_line( 'unknown' ) . '</main>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in chilly_legal_version_line.
	echo $footer;
	wp_footer();
	echo '</body></html>';
	exit;
}
add_action( 'template_redirect', 'chilly_vanilla_cookies_page' );

/** Story 124: cookie settings reopen button, vanilla only. */
function chilly_vanilla_cookie_settings_button(): void {
	if ( 'chilly-vanilla' !== get_stylesheet() ) { return; }
	echo '<button type="button" class="chilly-cookie-settings" data-cookie-settings>'
		. esc_html__( 'Cookie settings', 'example-hello-v2' ) . '</button>';
}
add_action( 'wp_footer', 'chilly_vanilla_cookie_settings_button' );

/** Story 124: install, hotspot, guides, help search in vanilla. */
function chilly_vanilla_install_guides(): string {
	$sections = array(
		array( __( 'Before you start', 'example-hello-v2' ), 'ul', array(
			__( 'Your phone must be carrier-unlocked and must support eSIM. If you are not sure, check first and treat an unclear answer as unknown.', 'example-hello-v2' ),
			__( 'Keep your install details private. Do not share your EID, IMEI or QR code with anyone.', 'example-hello-v2' ),
			__( 'Menu names vary by maker, model and software version. If the wording on your phone differs, look for an Add eSIM option in the mobile or SIM settings.', 'example-hello-v2' ),
		) ),
		array( __( 'Install on iPhone', 'example-hello-v2' ), 'ol', array(
			__( 'Open Settings, then Mobile Data or Cellular. The name varies.', 'example-hello-v2' ),
			__( 'Tap Add eSIM.', 'example-hello-v2' ),
			__( 'Scan the QR code if one is provided, or enter the details manually if manual details are provided.', 'example-hello-v2' ),
			__( 'Follow the steps on the screen, then give the new line a clear label, for example Travel.', 'example-hello-v2' ),
		) ),
		array( __( 'Install on Android', 'example-hello-v2' ), 'ol', array(
			__( 'Open Settings, then Network or Connections. The name varies by maker.', 'example-hello-v2' ),
			__( 'Open SIMs or SIM manager, then tap Add eSIM. The wording varies by maker.', 'example-hello-v2' ),
			__( 'Scan the QR code if one is provided, or enter the details manually if manual details are provided.', 'example-hello-v2' ),
			__( 'Follow the steps on the screen, then give the new line a clear label, for example Travel.', 'example-hello-v2' ),
		) ),
		array( __( 'After you install', 'example-hello-v2' ), 'ul', array(
			__( 'Choose the new line for mobile data when you want to use the plan.', 'example-hello-v2' ),
			__( 'Turn on data roaming for the new line only if the fine print for your plan says to. Not every plan needs the same setting, so check the fine print rather than guessing.', 'example-hello-v2' ),
			__( 'Check the fine print for when the plan starts and how long it lasts. This guide cannot state that for your plan.', 'example-hello-v2' ),
		) ),
		array( __( 'No signal? Try these checks', 'example-hello-v2' ), 'ul', array(
			__( 'Restart the phone.', 'example-hello-v2' ),
			__( 'Check the new line is turned on and is the line chosen for mobile data.', 'example-hello-v2' ),
			__( 'Check the plan validity and activation wording in the fine print.', 'example-hello-v2' ),
			__( 'Check the phone is still carrier-unlocked and supports eSIM.', 'example-hello-v2' ),
			__( 'If it still does not work, contact support. Never send your EID, IMEI or QR code.', 'example-hello-v2' ),
		) ),
	);
	$html = '<section class="chilly-install" data-install-guides="live"><h1>'
		. esc_html__( 'Install your eSIM', 'example-hello-v2' ) . '</h1>'
		. '<p class="chilly-install-note">' . esc_html__( 'On this test site today, checkout is a dry-run: no payment is taken, no eSIM is provisioned and no QR code is delivered yet. This guide explains the general steps you will use when a plan is delivered to you. It does not promise how delivery will happen.', 'example-hello-v2' ) . '</p>';
	foreach ( $sections as $index => $section ) {
		$html .= '<h2>' . esc_html( $section[0] ) . '</h2><' . $section[1] . ' class="chilly-install-list">';
		foreach ( $section[2] as $item ) {
			$html .= '<li>' . esc_html( $item ) . '</li>';
		}
		$html .= '</' . $section[1] . '>';
		if ( 0 === $index ) {
			$html .= '<p><a class="chilly-install-link" href="' . esc_url( home_url( '/compatibility/' ) ) . '">'
				. esc_html__( 'Check phone compatibility', 'example-hello-v2' ) . '</a></p>';
		}
	}
	return $html . '<p><a class="chilly-install-link" href="' . esc_url( home_url( '/support/' ) ) . '">'
		. esc_html__( 'Contact support', 'example-hello-v2' ) . '</a></p></section>';
}
add_shortcode( 'chilly_install_guides', 'chilly_vanilla_install_guides' );
/** Story 63: serve /install/ from the theme, no DB page needed. */
function chilly_vanilla_install_page(): void {
	$path = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] )
		? trim( (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ), '/' ) : '';
	if ( 'install' !== $path || 'chilly-vanilla' !== get_stylesheet() ) { return; }
	// Header/footer parts first, as on /compatibility/ (Story 59).
	$header = do_blocks( '<!-- wp:template-part {"slug":"header"} /-->' );
	$footer = do_blocks( '<!-- wp:template-part {"slug":"footer"} /-->' );
	status_header( 200 );
	echo '<!DOCTYPE html><html ' . get_language_attributes() . '><head><meta charset="'
		. esc_attr( get_bloginfo( 'charset' ) ) . '"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'
		. esc_html__( 'Install your eSIM', 'example-hello-v2' ) . ' | ' . esc_html( get_bloginfo( 'name' ) ) . '</title>';
	wp_head();
	echo '</head><body>' . $header;
	echo '<main class="chilly-section">' . chilly_vanilla_install_guides() . '</main>';
	echo $footer;
	wp_footer();
	echo '</body></html>';
	exit;
}
add_action( 'template_redirect', 'chilly_vanilla_install_page' );
function chilly_vanilla_hotspot_guide(): string {
	$sections = array(
		array( __( 'First check your plan', 'example-hello-v2' ), array(
			__( 'Hotspot sharing depends on your plan. Check the hotspot line in the fine print before you buy and before you travel.', 'example-hello-v2' ),
			__( 'If the fine print says hotspot is not provided by the supplier, treat that as unknown. Do not assume sharing will work.', 'example-hello-v2' ),
			__( 'Sharing uses your plan data faster. A daily limit or fair-use speed in the fine print still applies while sharing.', 'example-hello-v2' ),
		) ),
		array( __( 'Turn on hotspot sharing', 'example-hello-v2' ), array(
			__( 'Make sure the travel eSIM line is turned on and is the line chosen for mobile data.', 'example-hello-v2' ),
			__( 'Open Settings and look for Personal Hotspot, Hotspot or Tethering. The name varies by maker and model.', 'example-hello-v2' ),
			__( 'Set a strong hotspot password that you do not use anywhere else, then turn sharing on.', 'example-hello-v2' ),
			__( 'Connect the other device to your hotspot name and enter that password. Turn sharing off when you finish to save battery and data.', 'example-hello-v2' ),
		) ),
		array( __( 'Keep your own number with dual SIM', 'example-hello-v2' ), array(
			__( 'Keep your home line on for calls and text messages if you need your own number, and choose the travel eSIM line for mobile data.', 'example-hello-v2' ),
			__( 'Give each line a clear label, for example Home and Travel, so you can see which line is doing what.', 'example-hello-v2' ),
			__( 'Your home carrier may charge for roaming calls, texts or data. Check your home plan before you travel; this guide cannot state those charges.', 'example-hello-v2' ),
			__( 'If you do not need your home line while travelling, you may turn it off. Some phones and plans behave differently, so check your phone settings first.', 'example-hello-v2' ),
		) ),
	);
	$html = '<section class="chilly-install" data-hotspot-guide="live"><h1>'
		. esc_html__( 'Hotspot and dual SIM guide', 'example-hello-v2' ) . '</h1>'
		. '<p class="chilly-install-note">' . esc_html__( 'General steps only. Menu names vary by phone, and whether hotspot sharing is allowed depends on your plan fine print.', 'example-hello-v2' ) . '</p>';
	foreach ( $sections as $section ) {
		$html .= '<h2>' . esc_html( $section[0] ) . '</h2><ul class="chilly-install-list">';
		foreach ( $section[1] as $item ) {
			$html .= '<li>' . esc_html( $item ) . '</li>';
		}
		$html .= '</ul>';
	}
	return $html . '<p><a class="chilly-install-link" href="' . esc_url( home_url( '/install/' ) ) . '">'
		. esc_html__( 'Install your eSIM', 'example-hello-v2' ) . '</a> <a class="chilly-install-link" href="' . esc_url( home_url( '/support/' ) ) . '">'
		. esc_html__( 'Contact support', 'example-hello-v2' ) . '</a></p></section>';
}
add_shortcode( 'chilly_hotspot_guide', 'chilly_vanilla_hotspot_guide' );
/** Story 82: serve /hotspot-guide/ from the theme, no DB page. */
function chilly_vanilla_hotspot_page(): void {
	$path = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] )
		? trim( (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ), '/' ) : '';
	if ( 'hotspot-guide' !== $path || 'chilly-vanilla' !== get_stylesheet() ) { return; }
	$header = do_blocks( '<!-- wp:template-part {"slug":"header"} /-->' );
	$footer = do_blocks( '<!-- wp:template-part {"slug":"footer"} /-->' );
	status_header( 200 );
	echo '<!DOCTYPE html><html ' . get_language_attributes() . '><head><meta charset="'
		. esc_attr( get_bloginfo( 'charset' ) ) . '"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'
		. esc_html__( 'Hotspot and dual SIM guide', 'example-hello-v2' ) . ' | ' . esc_html( get_bloginfo( 'name' ) ) . '</title>';
	wp_head();
	echo '</head><body>' . $header;
	echo '<main class="chilly-section">' . chilly_vanilla_hotspot_guide() . '</main>';
	echo $footer;
	wp_footer();
	echo '</body></html>';
	exit;
}
add_action( 'template_redirect', 'chilly_vanilla_hotspot_page' );


/**
 * Story 105 (DEF-066): guides index. Links only guides that
 * already exist; no blog article or fact is invented.
 */
function chilly_vanilla_guides_index(): string {
	$guides = array(
		array( __( 'What is an eSIM?', 'example-hello-v2' ), '/what-is-esim/', __( 'A SIM built into your phone, with no physical card to insert.', 'example-hello-v2' ) ),
		array( __( 'Phone compatibility check', 'example-hello-v2' ), '/compatibility/', __( 'Check your phone is carrier-unlocked and supports eSIM before you buy.', 'example-hello-v2' ) ),
		array( __( 'Install your eSIM', 'example-hello-v2' ), '/install/', __( 'General iPhone and Android steps to add an eSIM.', 'example-hello-v2' ) ),
		array( __( 'Hotspot and dual SIM guide', 'example-hello-v2' ), '/hotspot-guide/', __( 'Share data if your plan allows it, and keep your own number.', 'example-hello-v2' ) ),
	);
	$html = '<section class="chilly-install" data-guides-index="live"><h1>'
		. esc_html__( 'Guides', 'example-hello-v2' ) . '</h1><p class="chilly-install-note">'
		. esc_html__( 'Start here. Each guide below already exists on this site. This is a staging site in dry-run mode: it takes no payment and provisions no eSIM. The plan fine print decides data, validity, hotspot and fair-use limits; unknown is never promised.', 'example-hello-v2' )
		. '</p><ul class="chilly-help-list">';
	foreach ( $guides as $guide ) {
		$html .= '<li><a href="' . esc_url( home_url( $guide[1] ) ) . '"><strong>'
			. esc_html( $guide[0] ) . '</strong><span>' . esc_html( $guide[2] ) . '</span></a></li>';
	}
	return $html . '</ul><p><a class="chilly-install-link" href="' . esc_url( home_url( '/support/' ) ) . '">'
		. esc_html__( 'Still stuck? Contact support', 'example-hello-v2' ) . '</a></p></section>';
}
add_shortcode( 'chilly_guides_index', 'chilly_vanilla_guides_index' );
/** Story 105: serve /guides/ from the theme, no DB page. */
function chilly_vanilla_guides_page(): void {
	$path = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] )
		? trim( (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ), '/' ) : '';
	if ( 'guides' !== $path || 'chilly-vanilla' !== get_stylesheet() ) { return; }
	$header = do_blocks( '<!-- wp:template-part {"slug":"header"} /-->' );
	$footer = do_blocks( '<!-- wp:template-part {"slug":"footer"} /-->' );
	status_header( 200 );
	echo '<!DOCTYPE html><html ' . get_language_attributes() . '><head><meta charset="'
		. esc_attr( get_bloginfo( 'charset' ) ) . '"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'
		. esc_html__( 'Guides', 'example-hello-v2' ) . ' | ' . esc_html( get_bloginfo( 'name' ) ) . '</title>';
	wp_head();
	echo '</head><body>' . $header;
	echo '<main class="chilly-section">' . chilly_vanilla_guides_index() . '</main>';
	echo $footer;
	wp_footer();
	echo '</body></html>';
	exit;
}
add_action( 'template_redirect', 'chilly_vanilla_guides_page' );
function chilly_vanilla_help_search(): string {
	$topics = array(
		array( __( 'Phone compatibility check', 'example-hello-v2' ), '/compatibility/', __( 'Check your phone is carrier-unlocked and supports eSIM before you buy.', 'example-hello-v2' ), 'phone esim unlocked eid imei carrier device' ),
		array( __( 'Install your eSIM', 'example-hello-v2' ), '/install/', __( 'General iPhone and Android steps to add an eSIM, plus what to check if there is no signal.', 'example-hello-v2' ), 'install setup qr scan iphone android add esim signal roaming' ),
		array( __( 'Hotspot and dual SIM guide', 'example-hello-v2' ), '/hotspot-guide/', __( 'Share data if your plan allows it, and keep your own number on a second line.', 'example-hello-v2' ), 'hotspot tethering share dual sim second line own number wifi' ),
		array( __( 'Cookies and cookie settings', 'example-hello-v2' ), '/cookies/', __( 'See the cookies this site uses and accept or reject optional cookies.', 'example-hello-v2' ), 'cookie consent tracking storage accept reject settings' ),
		array( __( 'Refund policy', 'example-hello-v2' ), '/refund-policy/', __( 'Read when a refund may be requested through support.', 'example-hello-v2' ), 'refund return money back cancel' ),
		array( __( 'Terms', 'example-hello-v2' ), '/terms/', __( 'Read the staging terms shown before checkout.', 'example-hello-v2' ), 'terms legal conditions rules' ),
		array( __( 'Privacy policy', 'example-hello-v2' ), '/privacy-policy/', __( 'Read what account and order details are collected and why.', 'example-hello-v2' ), 'privacy personal data legal' ),
		array( __( 'Common questions and guided help', 'example-hello-v2' ), '/#faq', __( 'Read common questions, or use the guided Help assistant button on any page. Guided links, not AI.', 'example-hello-v2' ), 'faq questions chatbot assistant help' ),
		array( __( 'Find a destination plan', 'example-hello-v2' ), '/shop/', __( 'Browse and search destinations. Price and plan details are shown on each plan.', 'example-hello-v2' ), 'destination country plan search browse data esim' ),
		array( __( 'Account and login', 'example-hello-v2' ), '/login/', __( 'Sign in or register with an email code to see your account.', 'example-hello-v2' ), 'account login sign in register email code' ),
		array( __( 'Cart and checkout (dry-run)', 'example-hello-v2' ), '/cart/', __( 'Staging dry-run: no payment is taken, no eSIM is provisioned and no order is created.', 'example-hello-v2' ), 'cart basket checkout pay payment order dry-run' ),
		array( __( 'Open a support ticket', 'example-hello-v2' ), '/support/#chilly-support-form', __( 'Use the support form on this page if no topic above answers your question.', 'example-hello-v2' ), 'support ticket contact message form help' ),
	);
	$html = '<section class="chilly-help-search" data-help-search="live"><h2>'
		. esc_html__( 'Search help topics', 'example-hello-v2' ) . '</h2><p>'
		. esc_html__( 'Search only the help pages that exist on this site. If nothing matches, open a support ticket below.', 'example-hello-v2' )
		. '</p><div class="chilly-help-controls"><label for="chilly-help-input">'
		. esc_html__( 'Search help', 'example-hello-v2' ) . '</label><input id="chilly-help-input"'
		. ' class="chilly-help-input" type="search" autocomplete="off" maxlength="80" placeholder="'
		. esc_attr__( 'Try refund, cookies or phone', 'example-hello-v2' ) . '" />'
		. '<button type="button" class="chilly-help-clear" data-help-clear hidden>'
		. esc_html__( 'Clear search', 'example-hello-v2' ) . '</button></div>'
		. '<p class="chilly-help-count" data-help-count role="status" aria-live="polite"></p>'
		. '<ul class="chilly-help-list">';
	foreach ( $topics as $topic ) {
		$search = strtolower( $topic[0] . ' ' . $topic[2] . ' ' . $topic[3] );
		$html  .= '<li data-help-topic data-search="' . esc_attr( $search ) . '"><a href="'
			. esc_url( home_url( $topic[1] ) ) . '"><strong>' . esc_html( $topic[0] )
			. '</strong><span>' . esc_html( $topic[2] ) . '</span></a></li>';
	}
	return $html . '</ul><p class="chilly-help-empty" data-help-empty hidden>'
		. esc_html__( 'No help topic matches your search. Try a shorter word, or', 'example-hello-v2' )
		. ' <a href="' . esc_url( home_url( '/support/#chilly-support-form' ) ) . '">'
		. esc_html__( 'open a support ticket', 'example-hello-v2' ) . '</a>.</p></section>';
}
add_shortcode( 'chilly_help_search', 'chilly_vanilla_help_search' );
/** Story 62: show help search above the existing support form only. */
function chilly_vanilla_help_search_on_support( string $content ): string {
	static $done = false;
	if ( $done || 'chilly-vanilla' !== get_stylesheet() || ! is_main_query() || ! in_the_loop() || ! is_page( 'support' ) ) {
		return $content;
	}
	$done = true;
	return chilly_vanilla_help_search() . $content;
}
add_filter( 'the_content', 'chilly_vanilla_help_search_on_support' );

/**
 * Story 75 (DEF-036): support operations admin view, helper-only.
 * Audit (main 3237647): tickets are private posts titled
 * "Support ticket: {topic}"; only delete-account tickets carried
 * status/category/user meta, there was no admin inbox to work them,
 * and the delete-request claim row was never cleared, so one request
 * blocked that user forever. This adds an admin-only inbox with a
 * status filter and a resolve action. Resolving sends no email,
 * deletes no account, and clears a delete-request claim only by
 * compare-and-delete when the claim value is exactly this ticket id,
 * so a newer or foreign claim can never be removed by mistake.
 */

/** Pure: status filter allowlist; anything unknown narrows to pending. */
function chilly_support_ops_status_filter( mixed $raw ): string {
	return is_string( $raw ) && in_array( $raw, array( 'pending', 'resolved', 'all' ), true ) ? $raw : 'pending';
}

/** Pure: only an explicit resolved meta counts; legacy tickets are pending. */
function chilly_support_ops_ticket_status( mixed $meta ): string {
	return 'resolved' === $meta ? 'resolved' : 'pending';
}

/** Pure: a ticket is a private post with the support title prefix. */
function chilly_support_ops_is_ticket( string $post_type, string $post_status, string $title ): bool {
	return 'post' === $post_type && 'private' === $post_status && str_starts_with( $title, 'Support ticket:' );
}

/** Pure: resolve decision; forbidden and not-ticket fail closed. */
function chilly_support_ops_resolve_decision( bool $can_manage, bool $host_ok, bool $is_ticket, string $status ): string {
	if ( ! $can_manage || ! $host_ok ) { return 'forbidden'; }
	if ( ! $is_ticket ) { return 'not-ticket'; }
	return 'resolved' === $status ? 'already-resolved' : 'resolve';
}

/** Pure: a claim is clearable only when it points at exactly this ticket. */
function chilly_support_ops_claim_clearable( mixed $claim_value, int $ticket_id ): bool {
	return $ticket_id > 0 && is_string( $claim_value ) && (string) $ticket_id === $claim_value;
}

/** Pure: audit note carries ids and time only, never contact details. */
function chilly_support_ops_audit_note( int $admin_id, string $when, string $claim_outcome ): string {
	return 'Resolved by admin #' . $admin_id . ' at ' . $when . ' UTC; claim: ' . $claim_outcome . '; no email sent by this action.';
}

/** Register the inbox for administrators on the test2 host only. */
function chilly_support_ops_menu(): void {
	if ( ! chilly_catalogue_host_ok() ) { return; }
	add_menu_page( 'Support inbox', 'Support inbox', 'manage_options', 'chilly-support-inbox', 'chilly_support_ops_render', 'dashicons-email-alt', 26 );
}
add_action( 'admin_menu', 'chilly_support_ops_menu' );

/** Admin-only inbox: list, status filter, resolve form per ticket. */
function chilly_support_ops_render(): void {
	if ( ! chilly_catalogue_host_ok() || ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Not allowed.', 'chilly-lean' ), '', array( 'response' => 403 ) );
	}
	$filter = chilly_support_ops_status_filter( isset( $_GET['ticket_status'] ) && is_string( $_GET['ticket_status'] ) ? sanitize_text_field( wp_unslash( $_GET['ticket_status'] ) ) : null );
	$state = isset( $_GET['support_ops'] ) && is_string( $_GET['support_ops'] ) ? sanitize_text_field( wp_unslash( $_GET['support_ops'] ) ) : '';
	$args = array( 'post_type' => 'post', 'post_status' => 'private', 'posts_per_page' => 50, 'orderby' => 'date', 'order' => 'DESC', 'fields' => 'ids' );
	if ( 'resolved' === $filter ) {
		$args['meta_query'] = array( array( 'key' => '_chilly_ticket_status', 'value' => 'resolved' ) );
	} elseif ( 'pending' === $filter ) {
		$args['meta_query'] = array( 'relation' => 'OR', array( 'key' => '_chilly_ticket_status', 'compare' => 'NOT EXISTS' ), array( 'key' => '_chilly_ticket_status', 'value' => 'resolved', 'compare' => '!=' ) );
	}
	$tickets = array();
	foreach ( get_posts( $args ) as $ticket_id ) {
		$found = get_post( (int) $ticket_id );
		if ( $found instanceof WP_Post && chilly_support_ops_is_ticket( $found->post_type, $found->post_status, $found->post_title ) ) { $tickets[] = $found; }
	}
	echo '<div class="wrap" data-support-ops="inbox"><h1>' . esc_html__( 'Support inbox', 'chilly-lean' ) . '</h1>';
	echo '<p>' . esc_html__( 'Private tickets only. Resolving sends no email and deletes no account. Resolving a delete-account request clears its claim only when the claim points at that ticket, so the user can request again if needed.', 'chilly-lean' ) . '</p>';
	if ( in_array( $state, array( 'resolved', 'already-resolved', 'resolved-claim-kept', 'rejected' ), true ) ) {
		echo '<p role="status">' . esc_html( 'State: ' . $state ) . '</p>';
	}
	echo '<form method="get"><input type="hidden" name="page" value="chilly-support-inbox" /><label>' . esc_html__( 'Status', 'chilly-lean' ) . ' <select name="ticket_status">';
	foreach ( array( 'pending', 'resolved', 'all' ) as $option ) {
		echo '<option value="' . esc_attr( $option ) . '"' . selected( $filter, $option, false ) . '>' . esc_html( $option ) . '</option>';
	}
	echo '</select></label> <button type="submit" class="button">' . esc_html__( 'Filter', 'chilly-lean' ) . '</button></form>';
	echo '<table class="widefat striped"><thead><tr><th>Ticket</th><th>Date</th><th>Topic</th><th>Category</th><th>Status</th><th>Audit</th><th>Action</th></tr></thead><tbody>';
	if ( array() === $tickets ) {
		echo '<tr><td colspan="7">' . esc_html__( 'No tickets in this view.', 'chilly-lean' ) . '</td></tr>';
	}
	foreach ( $tickets as $ticket ) {
		$status = chilly_support_ops_ticket_status( get_post_meta( $ticket->ID, '_chilly_ticket_status', true ) );
		$category = get_post_meta( $ticket->ID, '_chilly_ticket_category', true );
		$audit = get_post_meta( $ticket->ID, '_chilly_ticket_audit', false );
		$last_audit = is_array( $audit ) && array() !== $audit ? (string) end( $audit ) : '';
		// List shows topic and ids only; contact details stay in the ticket.
		echo '<tr><td>#' . esc_html( (string) $ticket->ID ) . '</td><td>' . esc_html( $ticket->post_date ) . '</td><td>' . esc_html( $ticket->post_title ) . '</td><td>' . esc_html( is_string( $category ) && '' !== $category ? $category : 'general' ) . '</td><td>' . esc_html( $status ) . '</td><td>' . esc_html( $last_audit ) . '</td><td>';
		if ( 'pending' === $status ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
				. wp_nonce_field( 'chilly_support_ops_resolve_' . $ticket->ID, '_wpnonce', true, false )
				. '<input type="hidden" name="action" value="chilly_support_ops_resolve" />'
				. '<input type="hidden" name="ticket_id" value="' . esc_attr( (string) $ticket->ID ) . '" />'
				. '<button type="submit" class="button">' . esc_html__( 'Resolve', 'chilly-lean' ) . '</button></form>';
		}
		echo '</td></tr>';
	}
	echo '</tbody></table></div>';
}

/** Resolve one ticket; audit first, then compare-and-delete the claim. */
function chilly_support_ops_resolve(): void {
	$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
	$ticket_id = isset( $_POST['ticket_id'] ) ? absint( wp_unslash( $_POST['ticket_id'] ) ) : 0;
	if ( 'POST' !== $method || $ticket_id <= 0 ) { wp_die( esc_html__( 'Not allowed.', 'chilly-lean' ), '', array( 'response' => 403 ) ); }
	check_admin_referer( 'chilly_support_ops_resolve_' . $ticket_id );
	$ticket = get_post( $ticket_id );
	$is_ticket = $ticket instanceof WP_Post && chilly_support_ops_is_ticket( $ticket->post_type, $ticket->post_status, $ticket->post_title );
	$status = chilly_support_ops_ticket_status( get_post_meta( $ticket_id, '_chilly_ticket_status', true ) );
	$decision = chilly_support_ops_resolve_decision( current_user_can( 'manage_options' ), chilly_catalogue_host_ok(), $is_ticket, $status );
	if ( 'forbidden' === $decision || 'not-ticket' === $decision ) {
		wp_die( esc_html__( 'Not allowed.', 'chilly-lean' ), '', array( 'response' => 403 ) );
	}
	$category = get_post_meta( $ticket_id, '_chilly_ticket_category', true );
	$user_id = (int) get_post_meta( $ticket_id, '_chilly_ticket_user_id', true );
	$claim_outcome = 'none';
	$state = 'already-resolved';
	if ( 'resolve' === $decision ) {
		// Mark resolved before touching the claim: if claim clearing
		// fails, a repeat resolve retries it; the reverse order could
		// free the user to duplicate a still-pending request.
		update_post_meta( $ticket_id, '_chilly_ticket_status', 'resolved' );
		$state = 'resolved';
	}
	if ( 'delete-account' === $category && $user_id > 0 ) {
		global $wpdb;
		$claim_name = chilly_delete_request_claim_name( $user_id );
		$claim_value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $claim_name ) );
		if ( '' !== chilly_db_last_error() ) {
			$claim_outcome = 'unknown-kept';
			$state = 'resolved-claim-kept';
		} elseif ( null === $claim_value ) {
			$claim_outcome = 'already-clear';
		} elseif ( chilly_support_ops_claim_clearable( $claim_value, $ticket_id ) ) {
			$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $claim_name, (string) $ticket_id ) );
			if ( 1 === (int) $deleted && '' === chilly_db_last_error() ) {
				$claim_outcome = 'cleared';
			} else {
				$claim_outcome = 'unknown-kept';
				$state = 'resolved-claim-kept';
			}
		} else {
			// Claim points elsewhere (newer or foreign): never remove it.
			$claim_outcome = 'mismatch-kept';
			$state = 'resolved-claim-kept';
		}
	}
	if ( 'resolve' === $decision || 'none' !== $claim_outcome ) {
		add_post_meta( $ticket_id, '_chilly_ticket_audit', chilly_support_ops_audit_note( get_current_user_id(), gmdate( 'Y-m-d H:i:s' ), $claim_outcome ) );
	}
	wp_safe_redirect( admin_url( 'admin.php?page=chilly-support-inbox&support_ops=' . $state ) );
	exit;
}
add_action( 'admin_post_chilly_support_ops_resolve', 'chilly_support_ops_resolve' );

/**
 * Story 76 (DEF-037): backup restore readiness admin view, helper-only.
 * Audit (main 7f68e4e): no backup, restore or export code or docs
 * exist in this repo and no last-backup time is recorded anywhere,
 * so readiness was unknowable and a restore drill had no checklist.
 * This adds an admin-only dry-run status page: last backup stays
 * unknown, the export manifest carries counts only, and the restore
 * drill is written steps for a staging clone. It makes no backup,
 * downloads nothing and restores nothing.
 */

/** Pure: the readiness page shows only for an admin on the test2 host. */
function chilly_backup_readiness_decision( bool $can_manage, bool $host_ok ): string {
	return $can_manage && $host_ok ? 'show' : 'forbidden';
}

/**
 * Pure: last backup is unknown. Nothing on this site records a backup
 * time, so no date is shown and unknown never reads as ready.
 *
 * @return array{status: string, detail: string}
 */
function chilly_backup_last_backup(): array {
	return array(
		'status' => 'unknown',
		'detail' => 'No backup time is recorded by this site. Check the hosting panel backup list by hand and record what you find outside this page.',
	);
}

/**
 * Pure: manifest counts are allowlisted keys with non-negative integer
 * values only. Anything else, including any extra key a caller adds,
 * becomes unknown or is dropped, so personal data and secret values
 * cannot ride along in the manifest.
 *
 * @param array<string, mixed> $raw Raw count values by key.
 * @return array<string, int|null>
 */
function chilly_backup_manifest_counts( array $raw ): array {
	$counts = array();
	foreach ( array( 'catalogue_published', 'catalogue_destinations', 'catalogue_categories', 'users_total', 'dry_run_orders_total' ) as $key ) {
		$value          = $raw[ $key ] ?? null;
		$counts[ $key ] = is_int( $value ) && $value >= 0 ? $value : null;
	}
	return $counts;
}

/**
 * Pure: readiness checklist. Every item is unknown or manual; this
 * page checks nothing off by itself and nothing here is a PASS.
 *
 * @return array<int, array{item: string, state: string}>
 */
function chilly_backup_checklist(): array {
	return array(
		array( 'item' => 'A recent backup exists in the hosting panel (files and database)', 'state' => 'unknown' ),
		array( 'item' => 'The backup is stored away from this hosting account', 'state' => 'unknown' ),
		array( 'item' => 'Manifest counts on this page were noted before the drill', 'state' => 'manual' ),
		array( 'item' => 'Restore drill was done on a staging clone, never over the live site', 'state' => 'manual' ),
		array( 'item' => 'Catalogue, user and order counts on the clone match the manifest', 'state' => 'manual' ),
		array( 'item' => 'Login, search, cart and dry-run checkout were verified on the clone', 'state' => 'manual' ),
		array( 'item' => 'Keys and passwords were rotated after any real restore', 'state' => 'manual' ),
	);
}

/**
 * Pure: restore drill steps, dry-run wording only. The drill runs on
 * a staging clone by hand in the hosting panel; this page performs
 * no step and no step overwrites the live site.
 *
 * @return string[]
 */
function chilly_backup_restore_drill_steps(): array {
	return array(
		'Note the manifest counts and the time on this page.',
		'In the hosting panel, pick the newest backup and restore it into a separate staging clone with its own database.',
		'Point the clone at its own address and keep search engines and payments off.',
		'Compare catalogue, user and order counts on the clone with the manifest; a mismatch or an unknown count stops the drill.',
		'Check login, destination search, cart and dry-run checkout on the clone.',
		'Write down what was restored, when, and every mismatch found; unknown stays unknown.',
		'Remove the clone when the drill is finished. Never restore over the live site as a drill.',
	);
}

/**
 * Live manifest counts, read only. Catalogue counts reuse the Story 70
 * live counts, users use the core counter, orders count the dry-run
 * order table. A storage error makes that count unknown, never zero.
 *
 * @return array<string, int|null>
 */
function chilly_backup_manifest(): array {
	global $wpdb;
	$catalogue = chilly_catalogue_live_counts_nullable();
	$users = count_users();
	$users_ok = '' === chilly_db_last_error() && $users['total_users'] >= 0;
	$orders = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}chilly_orders WHERE id > %d", 0 ) );
	$orders_ok = '' === chilly_db_last_error() && null !== $orders && is_numeric( $orders );
	return chilly_backup_manifest_counts(
		array(
			'catalogue_published'    => $catalogue['published'],
			'catalogue_destinations' => $catalogue['destinations'],
			'catalogue_categories'   => $catalogue['categories'],
			'users_total'            => $users_ok ? $users['total_users'] : null,
			'dry_run_orders_total'   => $orders_ok ? (int) $orders : null,
		)
	);
}

/** Register the readiness page for administrators on the test2 host only. */
function chilly_backup_readiness_menu(): void {
	if ( ! chilly_catalogue_host_ok() ) { return; }
	add_menu_page( 'Backup readiness', 'Backup readiness', 'manage_options', 'chilly-backup-readiness', 'chilly_backup_readiness_render', 'dashicons-backup', 27 );
}
add_action( 'admin_menu', 'chilly_backup_readiness_menu' );

/** Admin-only status, manifest counts, checklist and drill steps. */
function chilly_backup_readiness_render(): void {
	if ( 'show' !== chilly_backup_readiness_decision( current_user_can( 'manage_options' ), chilly_catalogue_host_ok() ) ) {
		wp_die( esc_html__( 'Not allowed.', 'chilly-lean' ), '', array( 'response' => 403 ) );
	}
	$last = chilly_backup_last_backup();
	$counts = chilly_backup_manifest();
	$labels = array(
		'catalogue_published'    => 'Catalogue published products',
		'catalogue_destinations' => 'Catalogue destinations',
		'catalogue_categories'   => 'Catalogue categories',
		'users_total'            => 'Users total',
		'dry_run_orders_total'   => 'Dry-run orders total',
	);
	$manifest = array(
		'generated_at_utc' => gmdate( 'Y-m-d H:i:s' ),
		'last_backup'      => $last['status'],
		'dry_run'          => true,
		'counts'           => $counts,
	);
	$json = wp_json_encode( $manifest, JSON_PRETTY_PRINT );
	echo '<div class="wrap" data-backup-readiness="status"><h1>' . esc_html__( 'Backup readiness', 'chilly-lean' ) . '</h1>';
	echo '<p>' . esc_html__( 'Dry-run only. This page makes no backup, downloads nothing and restores nothing. The manifest below carries counts only, no personal data and no secret values.', 'chilly-lean' ) . '</p>';
	echo '<h2>' . esc_html__( 'Last backup', 'chilly-lean' ) . '</h2>';
	echo '<p data-last-backup="' . esc_attr( $last['status'] ) . '">' . esc_html( 'Last backup: ' . $last['status'] . '. ' . $last['detail'] ) . '</p>';
	echo '<h2>' . esc_html__( 'Export manifest (counts only)', 'chilly-lean' ) . '</h2>';
	echo '<table class="widefat striped"><thead><tr><th>Count</th><th>Value</th></tr></thead><tbody>';
	foreach ( $labels as $key => $label ) {
		$value = $counts[ $key ] ?? null;
		echo '<tr><td>' . esc_html( $label ) . '</td><td>' . esc_html( null === $value ? 'unknown' : (string) $value ) . '</td></tr>';
	}
	echo '</tbody></table>';
	echo '<p>' . esc_html__( 'Copy this manifest by hand if you need it. A null count means unknown, never zero. There is no download on this page.', 'chilly-lean' ) . '</p>';
	echo '<pre data-backup-manifest="counts">' . esc_html( is_string( $json ) ? $json : 'unknown' ) . '</pre>';
	echo '<h2>' . esc_html__( 'Readiness checklist', 'chilly-lean' ) . '</h2><ul>';
	foreach ( chilly_backup_checklist() as $row ) {
		echo '<li>' . esc_html( $row['item'] . ' (' . $row['state'] . ')' ) . '</li>';
	}
	echo '</ul><h2>' . esc_html__( 'Restore drill steps', 'chilly-lean' ) . '</h2><ol>';
	foreach ( chilly_backup_restore_drill_steps() as $step ) {
		echo '<li>' . esc_html( $step ) . '</li>';
	}
	echo '</ol></div>';
}

/**
 * Story 80 (DEF-041): service problem banner, admin-set only.
 * Off by default. No incident is invented: visitors see a banner
 * only when an admin on test2 saved honest text and turned it on.
 * Dismissal is session-only storage keyed by the text hash, so a
 * new message shows again. No cookie and no tracking; no
 * money path is touched.
 *
 * @return array{enabled:bool,text:string} Normalised banner state.
 */
function chilly_service_banner_normalize( mixed $raw ): array {
	$enabled = is_array( $raw ) && ( true === ( $raw['enabled'] ?? null ) || '1' === ( $raw['enabled'] ?? null ) );
	$text    = is_array( $raw ) && is_string( $raw['text'] ?? null ) ? sanitize_text_field( $raw['text'] ) : '';
	$text    = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 280 ) : substr( $text, 0, 280 );
	return array( 'enabled' => $enabled && '' !== $text, 'text' => $text );
}

/** Pure: only a manage_options admin on test2 may view or save. */
function chilly_service_banner_decision( bool $can_manage, bool $host_ok ): string {
	return $can_manage && $host_ok ? 'show' : 'forbidden';
}

/**
 * Current banner state from the single stored option.
 *
 * @return array{enabled:bool,text:string} Normalised banner state.
 */
function chilly_service_banner_state(): array {
	return chilly_service_banner_normalize( get_option( 'chilly_service_banner', array() ) );
}

function chilly_service_banner_menu(): void {
	add_menu_page( 'Service banner', 'Service banner', 'manage_options', 'chilly-service-banner', 'chilly_service_banner_render', 'dashicons-megaphone', 28 );
}
add_action( 'admin_menu', 'chilly_service_banner_menu' );

function chilly_service_banner_render(): void {
	if ( 'show' !== chilly_service_banner_decision( current_user_can( 'manage_options' ), chilly_catalogue_host_ok() ) ) {
		wp_die( esc_html__( 'Forbidden.', 'chilly-lean' ), '', array( 'response' => 403 ) );
	}
	$state = chilly_service_banner_state();
	$saved = isset( $_GET['service_banner'] ) && is_string( $_GET['service_banner'] ) ? sanitize_text_field( wp_unslash( $_GET['service_banner'] ) ) : '';
	echo '<div class="wrap" data-service-banner-admin="status"><h1>' . esc_html__( 'Service banner', 'chilly-lean' ) . '</h1>';
	echo '<p>' . esc_html__( 'Off by default. Only turn this on for a real service problem, with honest words a visitor can act on. Never invent an incident.', 'chilly-lean' ) . '</p>';
	if ( 'saved' === $saved ) {
		echo '<p data-service-banner-saved="1">' . esc_html__( 'Saved.', 'chilly-lean' ) . '</p>';
	}
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	echo wp_nonce_field( 'chilly_service_banner_save', '_wpnonce', true, false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- nonce field markup.
	echo '<input type="hidden" name="action" value="chilly_service_banner_save" />';
	echo '<p><label><input type="checkbox" name="banner_enabled" value="1"' . checked( $state['enabled'], true, false ) . ' /> ' . esc_html__( 'Show the banner to visitors', 'chilly-lean' ) . '</label></p>';
	echo '<p><label>' . esc_html__( 'Banner text (280 characters maximum)', 'chilly-lean' ) . '<br /><textarea name="banner_text" rows="3" cols="70" maxlength="280">' . esc_textarea( $state['text'] ) . '</textarea></label></p>';
	echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Save banner', 'chilly-lean' ) . '</button></p></form></div>';
}

function chilly_service_banner_save(): void {
	check_admin_referer( 'chilly_service_banner_save' );
	if ( 'show' !== chilly_service_banner_decision( current_user_can( 'manage_options' ), chilly_catalogue_host_ok() ) ) {
		wp_die( esc_html__( 'Forbidden.', 'chilly-lean' ), '', array( 'response' => 403 ) );
	}
	$raw = array(
		'enabled' => isset( $_POST['banner_enabled'] ) && is_string( $_POST['banner_enabled'] ) ? sanitize_text_field( wp_unslash( $_POST['banner_enabled'] ) ) : '',
		'text'    => isset( $_POST['banner_text'] ) && is_string( $_POST['banner_text'] ) ? sanitize_text_field( wp_unslash( $_POST['banner_text'] ) ) : '',
	);
	update_option( 'chilly_service_banner', chilly_service_banner_normalize( $raw ), false );
	chilly_public_cache_purge();
	wp_safe_redirect( admin_url( 'admin.php?page=chilly-service-banner&service_banner=saved' ) );
	exit;
}
add_action( 'admin_post_chilly_service_banner_save', 'chilly_service_banner_save' );

/** Visitor banner: truthful off marker, or the admin text with dismiss. */
function chilly_service_banner_footer(): void {
	if ( ! chilly_catalogue_host_ok() ) {
		return;
	}
	$state = chilly_service_banner_state();
	if ( ! $state['enabled'] ) {
		echo '<span hidden data-service-banner="off"></span>';
		return;
	}
	$key = 'chilly-banner-' . substr( wp_hash( $state['text'] ), 0, 16 );
	echo '<div data-service-banner="on" role="status" aria-live="polite" style="position:fixed;inset:0 0 auto 0;z-index:9999;display:flex;gap:12px;align-items:center;justify-content:center;flex-wrap:wrap;padding:10px 16px;background:#111;color:#fff;border-bottom:3px solid #f5c518;font-size:15px;line-height:1.4;text-align:center;box-sizing:border-box;max-width:100vw">';
	echo '<span style="overflow-wrap:anywhere">' . esc_html( $state['text'] ) . '</span>';
	echo '<button type="button" data-service-banner-dismiss="1" aria-label="' . esc_attr__( 'Dismiss service message', 'chilly-lean' ) . '" style="min-width:44px;min-height:44px;padding:8px 14px;background:#fff;color:#111;border:0;border-radius:999px;cursor:pointer">' . esc_html__( 'Dismiss', 'chilly-lean' ) . '</button></div>';
	echo '<script>(function(){var b=document.querySelector("[data-service-banner=on]");if(!b)return;var k=' . wp_json_encode( $key ) . ';try{if(sessionStorage.getItem(k)){b.hidden=true;}}catch(e){}var d=b.querySelector("[data-service-banner-dismiss]");if(d){d.addEventListener("click",function(){b.hidden=true;try{sessionStorage.setItem(k,"1");}catch(e){}});}})();</script>';
}
add_action( 'wp_footer', 'chilly_service_banner_footer', 1 );

/**
 * Story 81 (DEF-042): legal pages show version and date.
 * Terms, privacy and refund pages carried no visible version or
 * last-updated date. The date is the page record's own modified
 * date, never invented; a missing or malformed date reads
 * unknown. The cookies page has no page record, so its date is
 * unknown, stated plainly. No legal wording is changed.
 */
function chilly_legal_version_date( mixed $raw ): string {
	return is_string( $raw ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $raw ) ? $raw : 'unknown';
}

/** Pure: only the named legal slugs on test2 get the line. */
function chilly_legal_version_applies( string $slug, bool $host_ok ): bool {
	return $host_ok && in_array( $slug, array( 'terms', 'privacy-policy', 'refund-policy', 'cookies' ), true );
}

function chilly_legal_version_line( string $date ): string {
	$date = chilly_legal_version_date( $date );
	return '<p data-legal-version="staging-1" data-legal-updated="' . esc_attr( $date ) . '">'
		. esc_html( 'Version staging-1. Last updated: ' . $date . '.' ) . '</p>';
}

function chilly_legal_version_content( string $content ): string {
	if ( ! is_main_query() || ! in_the_loop() || ! is_page() ) {
		return $content;
	}
	$slug = (string) get_post_field( 'post_name', get_the_ID() );
	if ( ! chilly_legal_version_applies( $slug, chilly_catalogue_host_ok() ) || str_contains( $content, 'data-legal-version' ) ) {
		return $content;
	}
	return $content . chilly_legal_version_line( (string) get_the_modified_date( 'Y-m-d' ) );
}
add_filter( 'the_content', 'chilly_legal_version_content', 20 );

/** Cookies page is a shortcode with no page record: date unknown. */
function chilly_legal_version_cookies( string $output, string $tag ): string {
	if ( 'chilly_cookies' !== $tag || ! chilly_legal_version_applies( 'cookies', chilly_catalogue_host_ok() ) ) {
		return $output;
	}
	return str_contains( $output, 'data-legal-version' ) ? $output : $output . chilly_legal_version_line( 'unknown' );
}
add_filter( 'do_shortcode_tag', 'chilly_legal_version_cookies', 20, 2 );

/**
 * Story 83 (DEF-044): Bug Hunter user-enumeration repair.
 * Anonymous GET /wp-json/wp/v2/users returned 200 with the admin
 * username, slug and Gravatar hash, /?author=1 redirected to the
 * author archive, and generator meta named exact versions.
 * Anonymous visitors get no user routes, author archives answer
 * 404, avatars render nothing, generator meta is removed.
 * Signed-in users keep normal access; nothing is deleted.
 */
/**
 * @param array<string,mixed> $endpoints Registered REST routes.
 * @return array<string,mixed> Routes with user routes removed for anonymous visitors.
 */
function chilly_user_enum_rest_endpoints( array $endpoints ): array {
	if ( is_user_logged_in() ) {
		return $endpoints;
	}
	foreach ( array_keys( $endpoints ) as $route ) {
		if ( str_starts_with( (string) $route, '/wp/v2/users' ) ) {
			unset( $endpoints[ $route ] );
		}
	}
	return $endpoints;
}
add_filter( 'rest_endpoints', 'chilly_user_enum_rest_endpoints' );

function chilly_user_enum_author_404(): void {
	if ( ! is_author() ) {
		return;
	}
	global $wp_query;
	$wp_query->set_404();
	status_header( 404 );
	nocache_headers();
}
add_action( 'template_redirect', 'chilly_user_enum_author_404', 1 );

/** Gravatar stays off: no avatar markup, no hash leaves the site. */
function chilly_user_enum_no_avatar(): string {
	return '';
}
add_filter( 'get_avatar', 'chilly_user_enum_no_avatar' );
add_filter( 'get_avatar_url', 'chilly_user_enum_no_avatar' );

remove_action( 'wp_head', 'wp_generator' );
add_filter( 'woocommerce_generator_tag', 'chilly_user_enum_no_avatar' );

/** Story 83 repair: oEmbed, users sitemap and feed residuals. */
/**
 * @param array<string,mixed> $data oEmbed response data.
 * @return array<string,mixed> Data without author fields.
 */
function chilly_user_enum_oembed( array $data ): array {
	unset( $data['author_name'], $data['author_url'] );
	return $data;
}
add_filter( 'oembed_response_data', 'chilly_user_enum_oembed' );

function chilly_user_enum_no_users_sitemap( mixed $provider, string $name ): mixed {
	return 'users' === $name ? false : $provider;
}
add_filter( 'wp_sitemaps_add_provider', 'chilly_user_enum_no_users_sitemap', 10, 2 );

add_filter( 'the_generator', 'chilly_user_enum_no_avatar' );

/**
 * @param array<string,mixed> $args Avatar data arguments.
 * @return array<string,mixed> Arguments with no avatar found.
 */
function chilly_user_enum_avatar_data( array $args ): array {
	$args['found_avatar'] = false;
	$args['url']          = '';
	return $args;
}
add_filter( 'get_avatar_data', 'chilly_user_enum_avatar_data' );

/**
 * Story 84 (DEF-045): default WordPress content was published.
 * Bug Hunter found /hello-world/, /sample-page/ and
 * /category/uncategorized/ answering 200 on test2. Exact default
 * slug plus title only is moved to draft, once, on test2; the
 * default category archive answers 404. Nothing is deleted and
 * edited content with a different title is never touched.
 */
function chilly_default_content_is_default( string $slug, string $title ): bool {
	return ( 'hello-world' === $slug && 'Hello world!' === $title )
		|| ( 'sample-page' === $slug && 'Sample Page' === $title );
}

function chilly_default_content_draft(): void {
	if ( ! chilly_catalogue_host_ok() || get_option( 'chilly_default_content_v1' ) ) {
		return;
	}
	foreach ( array( 'hello-world', 'sample-page' ) as $slug ) {
		$post = get_page_by_path( $slug, OBJECT, array( 'post', 'page' ) );
		if ( $post instanceof WP_Post && 'publish' === $post->post_status
			&& chilly_default_content_is_default( $slug, $post->post_title ) ) {
			wp_update_post( array( 'ID' => $post->ID, 'post_status' => 'draft' ) );
		}
	}
	update_option( 'chilly_default_content_v1', 1, false );
}
add_action( 'init', 'chilly_default_content_draft', 65 );

function chilly_default_category_404(): void {
	if ( ! is_category( 'uncategorized' ) ) {
		return;
	}
	global $wp_query;
	$wp_query->set_404();
	status_header( 404 );
	nocache_headers();
}
add_action( 'template_redirect', 'chilly_default_category_404', 1 );




/** Story 154: admin operations dashboard first slice, test2 only. */
/** Pure: integer cents to USD label, no float money math. */
function chilly_ops_cents_label( int $cents ): string {
	$sign = $cents < 0 ? '-' : '';
	$abs  = abs( $cents );
	return $sign . 'USD ' . intdiv( $abs, 100 ) . '.' . str_pad( (string) ( $abs % 100 ), 2, '0', STR_PAD_LEFT );
}

/** Pure: reconciliation verdict from wallet and ledger totals. */
function chilly_ops_reconcile_state( int $wallet_cents, int $ledger_cents, int $mismatch_users, bool $query_ok = true ): string {
	if ( ! $query_ok ) {
		return 'unknown';
	}
	if ( $mismatch_users > 0 || $wallet_cents !== $ledger_cents ) {
		return 'mismatch';
	}
	return 'matched';
}

/** Pure: catalogue state allowlist, unknown stays unknown. */
function chilly_ops_catalogue_state( string $raw ): string {
	return in_array( $raw, array( 'complete', 'importing', 'failed', 'incomplete' ), true ) ? $raw : 'unknown';
}

function chilly_ops_menu(): void {
	if ( ! chilly_catalogue_host_ok() ) {
		return;
	}
	add_menu_page( 'Chilly Ops', 'Chilly Ops', 'manage_options', 'chilly-ops', 'chilly_ops_render', 'dashicons-chart-area', 27 );
}
add_action( 'admin_menu', 'chilly_ops_menu' );

/** Read-only ops screen. Refresh form carries a nonce. */
function chilly_ops_render(): void {
	if ( ! chilly_catalogue_host_ok() || ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Chilly Ops is admin-only on the test site.', 'example-hello-v2' ), '', array( 'response' => 403 ) );
	}
	if ( isset( $_GET['chilly_ops_refresh'] ) ) {
		check_admin_referer( 'chilly_ops_refresh' );
	}
	global $wpdb;
	$ledger_table = $wpdb->prefix . 'chilly_ledger';
	$wallet_table = $wpdb->prefix . 'chilly_wallets';
	$ledger = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS entries, COALESCE(SUM(cents),0) AS total, COALESCE(SUM(CASE WHEN cents > 0 THEN cents ELSE 0 END),0) AS credits, COALESCE(SUM(CASE WHEN cents < 0 THEN cents ELSE 0 END),0) AS debits, COUNT(DISTINCT user_id) AS users FROM %i", $ledger_table ), ARRAY_A );
	$query_ok = is_array( $ledger ) && '' === (string) $wpdb->last_error;
	$wallet = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS wallets, COALESCE(SUM(balance_cents),0) AS total FROM %i", $wallet_table ), ARRAY_A );
	$query_ok = $query_ok && is_array( $wallet ) && '' === (string) $wpdb->last_error;
	$mismatch = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM (SELECT user_id FROM %i UNION SELECT user_id FROM %i) u LEFT JOIN %i w ON w.user_id = u.user_id LEFT JOIN (SELECT user_id, SUM(cents) AS total FROM %i GROUP BY user_id) l ON l.user_id = u.user_id WHERE COALESCE(w.balance_cents, 0) <> COALESCE(l.total, 0)", $wallet_table, $ledger_table, $wallet_table, $ledger_table ) );
	$query_ok = $query_ok && '' === (string) $wpdb->last_error;
	$audit = $wpdb->get_results( $wpdb->prepare( "SELECT id, user_id, cents, kind FROM %i ORDER BY id DESC LIMIT 10", $ledger_table ), ARRAY_A );
	$query_ok = $query_ok && is_array( $audit ) && '' === (string) $wpdb->last_error;
	$ledger_total = (int) ( $ledger['total'] ?? 0 );
	$wallet_total = (int) ( $wallet['total'] ?? 0 );
	$state = chilly_ops_reconcile_state( $wallet_total, $ledger_total, $mismatch, $query_ok );
	$catalogue = chilly_catalogue_derived();
	$cat_state = chilly_ops_catalogue_state( $catalogue['state'] );
	echo '<div class="wrap" data-chilly-ops="1"><h1>Chilly Ops</h1>';
	echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '">'
		. '<input type="hidden" name="page" value="chilly-ops" />'
		. wp_nonce_field( 'chilly_ops_refresh', '_wpnonce', true, false )
		. '<button type="submit" name="chilly_ops_refresh" value="1" class="button">Refresh</button></form>';
	echo '<section data-ops-section="dry-run"><h2>Dry-run status</h2>'
		. '<p>Dry-run ON. Payment, provisioning, payout and refund are disabled on this test site.</p></section>';
	echo '<section data-ops-section="provisioning"><h2>Failed provisioning queue</h2>'
		. '<p>State: unknown. No provisioning queue is connected yet, so no count is claimed.</p></section>';
	echo '<section data-ops-section="ledger"><h2>Ledger reconciliation</h2>';
	if ( $query_ok ) {
		echo '<p>State: ' . esc_html( $state ) . '. Wallet total: ' . esc_html( chilly_ops_cents_label( $wallet_total ) )
			. '. Ledger total: ' . esc_html( chilly_ops_cents_label( $ledger_total ) )
			. '. Entries: ' . esc_html( (string) (int) ( $ledger['entries'] ?? 0 ) )
			. '. Credits: ' . esc_html( chilly_ops_cents_label( (int) ( $ledger['credits'] ?? 0 ) ) )
			. '. Debits: ' . esc_html( chilly_ops_cents_label( (int) ( $ledger['debits'] ?? 0 ) ) )
			. '. Wallets: ' . esc_html( (string) (int) ( $wallet['wallets'] ?? 0 ) )
			. '. Mismatch users: ' . esc_html( (string) $mismatch ) . '.</p></section>';
	} else {
		echo '<p>State: unknown. Ledger values are unknown because a database query failed. No zero value is claimed.</p></section>';
	}
	echo '<section data-ops-section="audit"><h2>Recent ledger audit</h2><table class="widefat striped"><thead><tr><th>Entry</th><th>User</th><th>Amount</th><th>Kind</th></tr></thead><tbody>';
	if ( is_array( $audit ) && array() !== $audit ) {
		foreach ( $audit as $row ) {
			echo '<tr><td>' . esc_html( (string) (int) ( $row['id'] ?? 0 ) ) . '</td><td>'
				. esc_html( (string) (int) ( $row['user_id'] ?? 0 ) ) . '</td><td>'
				. esc_html( chilly_ops_cents_label( (int) ( $row['cents'] ?? 0 ) ) ) . '</td><td>'
				. esc_html( sanitize_key( (string) ( $row['kind'] ?? 'unknown' ) ) ) . '</td></tr>';
		}
	} else {
		echo $query_ok ? '<tr><td colspan="4">No ledger entries yet.</td></tr>' : '<tr><td colspan="4">Ledger audit unknown because a database query failed.</td></tr>';
	}
	echo '</tbody></table></section>';
	echo '<section data-ops-section="supplier"><h2>Supplier balance</h2>'
		. '<p>State: unknown, not connected. No supplier key or cost is shown here.</p></section>';
	echo '<section data-ops-section="catalogue"><h2>Catalogue sync</h2>'
		. '<p>State: ' . esc_html( $cat_state ) . '. Published plans: ' . esc_html( (string) $catalogue['published'] )
		. '. Destinations: ' . esc_html( (string) $catalogue['destinations'] )
		. '. Total expected: ' . esc_html( (string) $catalogue['total'] ) . '.</p></section>';
	echo '<section data-ops-section="zero-total"><h2>Zero-total approvals</h2>'
		. '<p>State: unknown. No zero-total approval queue is connected yet, so no approval action exists here.</p></section>';
	echo '</div>';
}
