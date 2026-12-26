<?php
/**
 * Story 160 CAS database fixture: executes the real
 * chilly_sweeproute_cas_order_on_hold() SQL against a real
 * database engine, HPOS and legacy, duplicate meta included.
 *
 * Default engine is in-memory SQLite via PDO (present in the CI
 * php 8.3 setup), with three documented dialect shims that do
 * not change the logic under test: BINARY prefixes are dropped
 * (SQLite text equality is already case-sensitive), UTC_TIMESTAMP()
 * becomes CURRENT_TIMESTAMP, and table aliases are expanded to
 * table names with unqualified SET targets (SQLite grammar). When the environment provides
 * CHILLY_SR_CAS_MYSQL_DSN plus _USER and _PASS (names only here,
 * values never committed), the exact production SQL runs against
 * that MySQL/MariaDB server with no shim at all. Adding a MariaDB
 * service to CI needs a workflow change, which the sabotage gate
 * forbids without policy approval, so CI runs the SQLite proof
 * and the MySQL path stays ready for that approved change.
 * Exact approval needed: policy-approved label (Sohail/policy) to
 * edit .github/workflows/ci.yml adding a MariaDB service plus
 * CHILLY_SR_CAS_MYSQL_DSN/_USER/_PASS env for the unit step; no
 * workflow file is edited without that approval. No MySQL/MariaDB
 * or php binary exists on the builder lane, so exact-dialect
 * execution remains unproven until then; unknown is not a pass.
 *
 * Usage: php tests/run-cas-db-fixtures.php ; exit 0 only if all pass.
 * Lives in repo tests/, outside the PHPStan wp-content path, so
 * its WordPress stubs cannot pollute analysis of real plugins.
 *
 * @package ChillySweepRoute
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

/**
 * WordPress stubs: only what the plugin main file calls at load.
 * Signatures match WordPress and each stub records a call, so
 * PHPStan analysis of the rest of wp-content is not polluted by
 * narrower or side-effect-free redefinitions.
 */
function add_action( string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1 ): true {
	unset( $hook_name, $callback, $priority, $accepted_args );
	$GLOBALS['cas_fixture_calls'] = ( $GLOBALS['cas_fixture_calls'] ?? 0 ) + 1;
	return true;
}
function add_filter( string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1 ): true {
	unset( $hook_name, $callback, $priority, $accepted_args );
	$GLOBALS['cas_fixture_calls'] = ( $GLOBALS['cas_fixture_calls'] ?? 0 ) + 1;
	return true;
}
function home_url( string $path = '', ?string $scheme = null ): string {
	unset( $scheme );
	$GLOBALS['cas_fixture_calls'] = ( $GLOBALS['cas_fixture_calls'] ?? 0 ) + 1;
	return 'https://test2.blackbyte.net' . $path;
}
function wp_parse_url( string $url, int $component = -1 ): mixed {
	$GLOBALS['cas_fixture_calls'] = ( $GLOBALS['cas_fixture_calls'] ?? 0 ) + 1;
	return parse_url( $url, $component );
}
function clean_post_cache( int $post ): void {
	unset( $post );
	$GLOBALS['cas_fixture_calls'] = ( $GLOBALS['cas_fixture_calls'] ?? 0 ) + 1;
}
function wp_cache_delete( int|string $key, string $group = '', bool $force = false ): bool {
	unset( $key, $group, $force );
	$GLOBALS['cas_fixture_calls'] = ( $GLOBALS['cas_fixture_calls'] ?? 0 ) + 1;
	return true;
}
function wc_get_order( int $order_id ): WC_Order|false {
	unset( $order_id );
	$GLOBALS['cas_fixture_calls'] = ( $GLOBALS['cas_fixture_calls'] ?? 0 ) + 1;
	return false;
}
function get_current_blog_id(): int {
	$GLOBALS['cas_fixture_calls'] = ( $GLOBALS['cas_fixture_calls'] ?? 0 ) + 1;
	return 1;
}
function wp_salt( string $scheme = 'auth' ): string {
	unset( $scheme );
	$GLOBALS['cas_fixture_calls'] = ( $GLOBALS['cas_fixture_calls'] ?? 0 ) + 1;
	return 'cas-fixture-salt';
}
class WC_Order {
	public int $note_count = 0;
	public function get_id(): int {
		return 42;
	}
	public function add_order_note( string $note ): void {
		unset( $note );
		++$this->note_count;
	}
}
function maybe_serialize( mixed $data ): mixed {
	$GLOBALS['cas_fixture_calls'] = ( $GLOBALS['cas_fixture_calls'] ?? 0 ) + 1;
	return is_array( $data ) || is_object( $data ) ? serialize( $data ) : $data;
}

/**
 * Fake wpdb over PDO: prepare() inlines quoted values exactly as
 * the call sites expect, query()/get_var() execute for real.
 */
class CasFixtureWpdb {
	public string $prefix     = 'wp_';
	public string $posts      = 'wp_posts';
	public string $postmeta   = 'wp_postmeta';
	public string $options    = 'wp_options';
	public string $last_error = '';
	private PDO $pdo;
	private bool $mysql;

	public function __construct( PDO $pdo, bool $mysql ) {
		$this->pdo   = $pdo;
		$this->mysql = $mysql;
	}

	public function prepare( string $query, mixed ...$args ): string {
		$index = 0;
		$out   = preg_replace_callback(
			'/%[sd%]/',
			function ( array $match ) use ( $args, &$index ): string {
				if ( '%%' === $match[0] ) {
					return '%';
				}
				$value = $args[ $index++ ];
				return '%d' === $match[0]
					? (string) (int) $value
					: (string) $this->pdo->quote( (string) $value );
			},
			$query
		);
		return (string) $out;
	}

	private function dialect( string $sql ): string {
		if ( $this->mysql ) {
			return $sql; // Exact production SQL, no shim.
		}
		$sql = str_replace( 'INSERT IGNORE INTO', 'INSERT OR IGNORE INTO', $sql );
		$sql = str_replace( 'BINARY ', '', $sql );
		$sql = str_replace(
			array( 'UPDATE wp_wc_orders o SET', 'FROM wp_wc_orders o WHERE', 'UPDATE wp_posts p SET', 'FROM wp_posts p WHERE' ),
			array( 'UPDATE wp_wc_orders SET', 'FROM wp_wc_orders WHERE', 'UPDATE wp_posts SET', 'FROM wp_posts WHERE' ),
			$sql
		);
		$sql = (string) preg_replace( '/\bo\./', 'wp_wc_orders.', $sql );
		$sql = (string) preg_replace( '/\bp\./', 'wp_posts.', $sql );
		$sql = str_replace( 'UTC_TIMESTAMP()', 'CURRENT_TIMESTAMP', $sql );
		$sql = str_replace( 'DATE_ADD(CURRENT_TIMESTAMP, INTERVAL 1 SECOND)', "datetime(CURRENT_TIMESTAMP, '+1 second')", $sql );
		$sql = str_replace( ' FOR UPDATE', '', $sql );
		$sql = str_replace( 'START TRANSACTION', 'BEGIN', $sql );
		$sql = str_replace(
			array(
				'SET wp_wc_orders.status',
				'wp_wc_orders.date_updated_gmt =',
				'SET wp_posts.post_status',
				'wp_posts.post_modified_gmt =',
				'wp_posts.post_modified =',
			),
			array(
				'SET status',
				'date_updated_gmt =',
				'SET post_status',
				'post_modified_gmt =',
				'post_modified =',
			),
			$sql
		);
		return $sql;
	}

	public function query( string $sql ): int|false {
		$this->last_error = '';
		try {
			$result = $this->pdo->exec( $this->dialect( $sql ) );
		} catch ( PDOException $error ) {
			$this->last_error = $error->getMessage();
			return false;
		}
		return false === $result ? false : $result;
	}

	public function get_var( string $sql ): mixed {
		$this->last_error = '';
		try {
			$stmt = $this->pdo->query( $this->dialect( $sql ) );
		} catch ( PDOException $error ) {
			$this->last_error = $error->getMessage();
			return null;
		}
		if ( false === $stmt ) {
			return null;
		}
		$value = $stmt->fetchColumn();
		return false === $value ? null : $value;
	}

	/** @return array<int,mixed> */
	public function get_col( string $sql ): array {
		$this->last_error = '';
		try {
			$stmt = $this->pdo->query( $this->dialect( $sql ) );
		} catch ( PDOException $error ) {
			$this->last_error = $error->getMessage();
			return array();
		}
		return false === $stmt ? array() : $stmt->fetchAll( PDO::FETCH_COLUMN );
	}

	public function raw( string $sql ): void {
		$this->pdo->exec( $sql );
	}
}

$mysql_dsn = getenv( 'CHILLY_SR_CAS_MYSQL_DSN' );
$mysql     = is_string( $mysql_dsn ) && '' !== $mysql_dsn;
if ( $mysql ) {
	$pdo = new PDO(
		$mysql_dsn,
		(string) getenv( 'CHILLY_SR_CAS_MYSQL_USER' ),
		(string) getenv( 'CHILLY_SR_CAS_MYSQL_PASS' )
	);
} else {
	$pdo = new PDO( 'sqlite::memory:' );
}
$pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );

$wpdb            = new CasFixtureWpdb( $pdo, $mysql );
$GLOBALS['wpdb'] = $wpdb;

require_once __DIR__ . '/../wp-content/plugins/chilly-sweeproute/chilly-sweeproute.php';

$fail  = 0;
$check = static function ( string $name, bool $ok ) use ( &$fail ): void {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . PHP_EOL;
	if ( ! $ok ) {
		++$fail;
	}
};
echo 'cas db engine ' . ( $mysql ? 'mysql exact sql' : 'sqlite dialect shim' ) . PHP_EOL;

$bound_values = array(
	'_chilly_sweeproute_invoice_id'           => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
	'_chilly_sweeproute_deposit_address'      => '0x327B543CfecbBB9D9735f802AC8F9E4318033936',
	'_chilly_sweeproute_expected_units'       => '10000000',
	'_chilly_sweeproute_recipient'            => '0x70997970C51812dc3A010C7d01b50e0d17dc79C8',
	'_chilly_sweeproute_chain_id'             => '84532',
	'_chilly_sweeproute_fee_terms'            => serialize( array( 'flatFeeUsdMicros' => 1000000 ) ),
	'_chilly_sweeproute_split_merchant_units' => '8800000',
	'_chilly_sweeproute_split_operator_units' => '100000',
	'_chilly_sweeproute_split_platform_units' => '1100000',
	'_chilly_sweeproute_invoice_created_at'   => '1800000000',
	'_chilly_sweeproute_invoice_expires_at'   => '1800003600',
	'_chilly_sweeproute_invoice_status'       => 'pending',
	'_chilly_sweeproute_received_units'       => '0',
);

$reset = static function ( bool $hpos, string $status ) use ( $wpdb, $mysql ): void {
	foreach ( array( 'wp_options', 'wp_wc_orders', 'wp_wc_order_operational_data', 'wp_wc_orders_meta', 'wp_posts', 'wp_postmeta' ) as $table ) {
		$wpdb->raw( "DROP TABLE IF EXISTS {$table}" );
	}
	$wpdb->raw( 'CREATE TABLE wp_options (option_name VARCHAR(191) UNIQUE, option_value TEXT, autoload VARCHAR(20))' );
	$wpdb->raw( 'CREATE TABLE wp_wc_orders (id INT, type VARCHAR(50), status VARCHAR(50), payment_method VARCHAR(100), currency VARCHAR(10), total_amount VARCHAR(50), transaction_id VARCHAR(255), date_updated_gmt VARCHAR(50))' );
	$wpdb->raw( 'CREATE TABLE wp_wc_order_operational_data (order_id INT, date_paid_gmt VARCHAR(50))' );
	$wpdb->raw( 'CREATE TABLE wp_wc_orders_meta (' . ( $mysql ? 'id INT AUTO_INCREMENT PRIMARY KEY' : 'id INTEGER PRIMARY KEY AUTOINCREMENT' ) . ', order_id INT, meta_key VARCHAR(255), meta_value TEXT)' );
	$wpdb->raw( 'CREATE TABLE wp_posts (ID INT, post_type VARCHAR(50), post_status VARCHAR(50), post_modified VARCHAR(50), post_modified_gmt VARCHAR(50))' );
	$wpdb->raw( 'CREATE TABLE wp_postmeta (' . ( $mysql ? 'meta_id INT AUTO_INCREMENT PRIMARY KEY' : 'meta_id INTEGER PRIMARY KEY AUTOINCREMENT' ) . ', post_id INT, meta_key VARCHAR(255), meta_value TEXT)' );
	$wpdb->raw(
		"INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('woocommerce_custom_orders_table_enabled', '"
		. ( $hpos ? 'yes' : 'no' ) . "', 'no')"
	);
	$wpdb->raw(
		"INSERT INTO wp_wc_orders (id, type, status, payment_method, currency, total_amount, transaction_id, date_updated_gmt) "
		. "VALUES (42, 'shop_order', '{$status}', 'chilly_sweeproute', 'USD', '10.00000000', '', '2026-01-01 00:00:00')"
	);
	$wpdb->raw(
		"INSERT INTO wp_posts (ID, post_type, post_status, post_modified, post_modified_gmt) "
		. "VALUES (42, 'shop_order', '{$status}', '2026-01-01 00:00:00', '2026-01-01 00:00:00')"
	);
};

$seed_meta = static function ( bool $hpos, array $rows ) use ( $wpdb, $pdo ): void {
	$table  = $hpos ? 'wp_wc_orders_meta' : 'wp_postmeta';
	$column = $hpos ? 'order_id' : 'post_id';
	foreach ( $rows as $row ) {
		$wpdb->raw(
			"INSERT INTO {$table} ({$column}, meta_key, meta_value) VALUES (42, "
			. $pdo->quote( $row[0] ) . ', ' . $pdo->quote( $row[1] ) . ')'
		);
	}
};

$seed_legacy_core = static function () use ( $seed_meta ): void {
	$seed_meta(
		false,
		array(
			array( '_payment_method', 'chilly_sweeproute' ),
			array( '_order_currency', 'USD' ),
			array( '_order_total', '10.00' ),
		)
	);
};

$seed_bound = static function ( bool $hpos ) use ( $seed_meta, $bound_values ): void {
	$rows = array();
	foreach ( $bound_values as $key => $value ) {
		$rows[] = array( $key, $value );
	}
	$seed_meta( $hpos, $rows );
};

$absent = array_fill_keys( chilly_sweeproute_bound_meta_keys(), null );

// HPOS exactly-one clean bind passes and moves to on-hold.
$reset( true, 'wc-pending' );
$seed_bound( true );
$check( 'cas hpos exactly one all keys ok', chilly_sweeproute_cas_order_on_hold( 42, '10.00', $bound_values ) );

// HPOS duplicate identical invoice row fails closed.
$reset( true, 'wc-pending' );
$seed_bound( true );
$seed_meta( true, array( array( '_chilly_sweeproute_invoice_id', $bound_values['_chilly_sweeproute_invoice_id'] ) ) );
$check( 'cas hpos duplicate invoice identical refused', ! chilly_sweeproute_cas_order_on_hold( 42, '10.00', $bound_values ) );

// HPOS duplicate differing split row cannot hide behind matching row.
$reset( true, 'wc-pending' );
$seed_bound( true );
$seed_meta( true, array( array( '_chilly_sweeproute_split_merchant_units', '1' ) ) );
$check( 'cas hpos duplicate split differing refused', ! chilly_sweeproute_cas_order_on_hold( 42, '10.00', $bound_values ) );

// HPOS duplicate deposit and created rows fail closed.
foreach ( array( '_chilly_sweeproute_deposit_address', '_chilly_sweeproute_invoice_created_at', '_chilly_sweeproute_recipient', '_chilly_sweeproute_expected_units', '_chilly_sweeproute_chain_id' ) as $dup_key ) {
	$reset( true, 'wc-pending' );
	$seed_bound( true );
	$seed_meta( true, array( array( $dup_key, $bound_values[ $dup_key ] ) ) );
	$check( 'cas hpos duplicate ' . $dup_key . ' refused', ! chilly_sweeproute_cas_order_on_hold( 42, '10.00', $bound_values ) );
}

// HPOS missing created row fails exactly-one.
$reset( true, 'wc-pending' );
$partial = $bound_values;
unset( $partial['_chilly_sweeproute_invoice_created_at'] );
$rows = array();
foreach ( $partial as $key => $value ) {
	$rows[] = array( $key, $value );
}
$seed_meta( true, $rows );
$check( 'cas hpos missing created refused', ! chilly_sweeproute_cas_order_on_hold( 42, '10.00', $bound_values ) );

// HPOS first bind with zero rows for every key passes.
$reset( true, 'wc-pending' );
$check( 'cas hpos first bind zero rows ok', chilly_sweeproute_cas_order_on_hold( 42, '10.00', $absent ) );

// HPOS first bind over one pre-existing split row fails closed.
$reset( true, 'wc-pending' );
$seed_meta( true, array( array( '_chilly_sweeproute_split_platform_units', '1100000' ) ) );
$check( 'cas hpos first bind preexisting split refused', ! chilly_sweeproute_cas_order_on_hold( 42, '10.00', $absent ) );

// HPOS first bind over duplicate expected rows fails closed.
$reset( true, 'wc-pending' );
$seed_meta(
	true,
	array(
		array( '_chilly_sweeproute_expected_units', '10000000' ),
		array( '_chilly_sweeproute_expected_units', '10000000' ),
	)
);
$check( 'cas hpos first bind duplicate expected refused', ! chilly_sweeproute_cas_order_on_hold( 42, '10.00', $absent ) );

// HPOS wrong recipient value fails; paid operational row fails.
$reset( true, 'wc-pending' );
$seed_bound( true );
$wrong = $bound_values;
$wrong['_chilly_sweeproute_recipient'] = '0x0000000000000000000000000000000000000001';
$check( 'cas hpos wrong recipient refused', ! chilly_sweeproute_cas_order_on_hold( 42, '10.00', $wrong ) );
$reset( true, 'wc-pending' );
$seed_bound( true );
$wpdb->raw( "INSERT INTO wp_wc_order_operational_data (order_id, date_paid_gmt) VALUES (42, '2026-01-01 01:00:00')" );
$check( 'cas hpos date paid refused', ! chilly_sweeproute_cas_order_on_hold( 42, '10.00', $bound_values ) );

// Incomplete or unknown bound key set fails before SQL.
$reset( true, 'wc-pending' );
$seed_bound( true );
$incomplete = $bound_values;
unset( $incomplete['_chilly_sweeproute_deposit_address'] );
$check( 'cas unbound written key refused', ! chilly_sweeproute_cas_order_on_hold( 42, '10.00', $incomplete ) );
$unknown = $bound_values + array( '_chilly_sweeproute_unknown' => 'x' );
$check( 'cas unknown bound key refused', ! chilly_sweeproute_cas_order_on_hold( 42, '10.00', $unknown ) );

// Legacy exactly-one clean bind passes.
$reset( false, 'wc-pending' );
$seed_legacy_core();
$seed_bound( false );
$check( 'cas legacy exactly one all keys ok', chilly_sweeproute_cas_order_on_hold( 42, '10.00', $bound_values ) );

// Legacy duplicate chain row fails closed.
$reset( false, 'wc-pending' );
$seed_legacy_core();
$seed_bound( false );
$seed_meta( false, array( array( '_chilly_sweeproute_chain_id', '84532' ) ) );
$check( 'cas legacy duplicate chain refused', ! chilly_sweeproute_cas_order_on_hold( 42, '10.00', $bound_values ) );

// Legacy first bind zero rows passes; pre-existing recipient fails.
$reset( false, 'wc-pending' );
$seed_legacy_core();
$check( 'cas legacy first bind zero rows ok', chilly_sweeproute_cas_order_on_hold( 42, '10.00', $absent ) );
$reset( false, 'wc-pending' );
$seed_legacy_core();
$seed_meta( false, array( array( '_chilly_sweeproute_recipient', $bound_values['_chilly_sweeproute_recipient'] ) ) );
$check( 'cas legacy first bind preexisting recipient refused', ! chilly_sweeproute_cas_order_on_hold( 42, '10.00', $absent ) );

// Legacy duplicate payment method and total rows fail closed.
$reset( false, 'wc-pending' );
$seed_legacy_core();
$seed_bound( false );
$seed_meta( false, array( array( '_payment_method', 'chilly_sweeproute' ) ) );
$check( 'cas legacy duplicate payment method refused', ! chilly_sweeproute_cas_order_on_hold( 42, '10.00', $bound_values ) );
$reset( false, 'wc-pending' );
$seed_legacy_core();
$seed_bound( false );
$seed_meta( false, array( array( '_order_total', '10.00' ) ) );
$check( 'cas legacy duplicate total refused', ! chilly_sweeproute_cas_order_on_hold( 42, '10.00', $bound_values ) );

// Legacy empty date_paid duplicate cannot hide a paid row.
$reset( false, 'wc-pending' );
$seed_legacy_core();
$seed_bound( false );
$seed_meta(
	false,
	array(
		array( '_date_paid', '' ),
		array( '_date_paid', '1800000000' ),
	)
);
$check( 'cas legacy date paid duplicate refused', ! chilly_sweeproute_cas_order_on_hold( 42, '10.00', $bound_values ) );

// Already on-hold clean order still passes the re-check select.
$reset( true, 'wc-on-hold' );
$seed_bound( true );
$check( 'cas hpos already on hold ok', chilly_sweeproute_cas_order_on_hold( 42, '10.00', $bound_values ) );

// Invoice reservation: atomic insert-ignore across orders. First
// order wins, its retry still wins, a second order sharing the
// same invoice loses and can never verify ownership, so neither
// reconciliation nor a stale webhook claim can complete it.
$reset( true, 'wc-pending' );
$invoice = $bound_values['_chilly_sweeproute_invoice_id'];
$check( 'reservation first order wins', chilly_sweeproute_reserve_invoice( $invoice, 42 ) );
$check( 'reservation same order retry ok', chilly_sweeproute_reserve_invoice( $invoice, 42 ) );
$check( 'reservation second order refused', ! chilly_sweeproute_reserve_invoice( $invoice, 43 ) );
$check( 'reservation owner verified', chilly_sweeproute_invoice_reserved_for( $invoice, 42 ) );
$check( 'reservation second order not owner', ! chilly_sweeproute_invoice_reserved_for( $invoice, 43 ) );
$check( 'reservation missing refused', ! chilly_sweeproute_invoice_reserved_for( 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', 42 ) );
$check( 'reservation empty invoice refused', ! chilly_sweeproute_reserve_invoice( '', 42 ) );
$check( 'reservation legacy hex invoice refused', ! chilly_sweeproute_reserve_invoice( '0x' . str_repeat( 'e', 64 ), 42 ) );
$wpdb->raw(
	"INSERT INTO wp_options (option_name, option_value, autoload) VALUES ("
	. $pdo->quote( chilly_sweeproute_invoice_reservation_key( 'cccccccc-cccc-4ccc-8ccc-cccccccccccc' ) )
	. ", 'not-an-order', 'no')"
);
$check( 'reservation corrupted value refused', ! chilly_sweeproute_reserve_invoice( 'cccccccc-cccc-4ccc-8ccc-cccccccccccc', 42 ) );

// Claim comparison is byte-exact (BINARY in production SQL; the
// SQLite shim strips BINARY and its text equality is already
// case-sensitive): a wrong-case old value can neither take over
// nor release a claim, the exact value can.
$reset( true, 'wc-pending' );
$claim_key   = 'chilly_sr_evt_' . hash( 'sha256', 'fixture-event' );
$claim_value = '42|1800000000|' . str_repeat( 'ab', 16 );
$check( 'claim acquire ok', chilly_sweeproute_acquire_claim( $claim_key, $claim_value ) );
$check( 'claim takeover wrong case refused', ! chilly_sweeproute_takeover_claim( $claim_key, strtoupper( $claim_value ), '42|1800000061|' . str_repeat( 'cd', 16 ) ) );
chilly_sweeproute_release_claim( $claim_key, strtoupper( $claim_value ) );
$check( 'claim release wrong case refused', $claim_value === chilly_sweeproute_claim_raw( $claim_key ) );
$check( 'claim takeover exact ok', chilly_sweeproute_takeover_claim( $claim_key, $claim_value, '42|1800000061|' . str_repeat( 'cd', 16 ) ) );
chilly_sweeproute_release_claim( $claim_key, '42|1800000061|' . str_repeat( 'cd', 16 ) );
$check( 'claim release exact ok', null === chilly_sweeproute_claim_raw( $claim_key ) );

// Remote-attempt rate limit: first wins, retry inside the window
// loses, retry after the window wins by takeover, corrupted
// marker is replaceable.
$reset( true, 'wc-pending' );
$check( 'remote attempt first ok', chilly_sweeproute_acquire_remote_attempt( 42, 1800000000 ) );
$check( 'remote attempt inside window refused', ! chilly_sweeproute_acquire_remote_attempt( 42, 1800000010 ) );
$check( 'remote attempt after window ok', chilly_sweeproute_acquire_remote_attempt( 42, 1800000061 ) );
$check( 'remote attempt second window refused', ! chilly_sweeproute_acquire_remote_attempt( 42, 1800000070 ) );
$wpdb->raw(
	"INSERT INTO wp_options (option_name, option_value, autoload) VALUES ("
	. $pdo->quote( 'chilly_sr_try_' . hash( 'sha256', '99' ) ) . ", 'junk', 'no')"
);
$check( 'remote attempt corrupted marker replaced', chilly_sweeproute_acquire_remote_attempt( 99, 1800000000 ) );

// Awaiting note once: same key material notes once however often
// the retry runs; a different key notes again.
$reset( true, 'wc-pending' );
$note_order = new WC_Order();
chilly_sweeproute_add_order_note_once( $note_order, 'awaiting|inv1', 'Awaiting payment.' );
chilly_sweeproute_add_order_note_once( $note_order, 'awaiting|inv1', 'Awaiting payment.' );
$check( 'awaiting note once', 1 === $note_order->note_count );
chilly_sweeproute_add_order_note_once( $note_order, 'awaiting|inv2', 'Awaiting payment.' );
$check( 'awaiting note new invoice again', 2 === $note_order->note_count );


// Repair: per-caller CAS statuses. Failed is terminal for
// webhook (pending/on-hold) and reconcile (on-hold only); only
// the customer-retry set may move failed back to on-hold.
$reset( true, 'wc-failed' );
$seed_bound( true );
$check( 'cas hpos failed webhook set refused', ! chilly_sweeproute_cas_order_on_hold( 42, '10.00', $bound_values, array( 'pending', 'on-hold' ) ) );
$check( 'cas hpos failed default set refused', ! chilly_sweeproute_cas_order_on_hold( 42, '10.00', $bound_values ) );
$check( 'cas hpos failed reconcile set refused', ! chilly_sweeproute_cas_order_on_hold( 42, '10.00', $bound_values, array( 'on-hold' ) ) );
$check( 'cas hpos failed customer retry set ok', chilly_sweeproute_cas_order_on_hold( 42, '10.00', $bound_values, array( 'pending', 'on-hold', 'failed' ) ) );
$reset( true, 'wc-pending' );
$seed_bound( true );
$check( 'cas hpos pending reconcile set refused', ! chilly_sweeproute_cas_order_on_hold( 42, '10.00', $bound_values, array( 'on-hold' ) ) );
$check( 'cas unknown status refused', ! chilly_sweeproute_cas_order_on_hold( 42, '10.00', $bound_values, array( 'completed' ) ) );
$check( 'cas empty status set refused', ! chilly_sweeproute_cas_order_on_hold( 42, '10.00', $bound_values, array() ) );
$reset( false, 'wc-failed' );
$seed_legacy_core();
$seed_bound( false );
$check( 'cas legacy failed webhook set refused', ! chilly_sweeproute_cas_order_on_hold( 42, '10.00', $bound_values, array( 'pending', 'on-hold' ) ) );
$check( 'cas legacy failed customer retry set ok', chilly_sweeproute_cas_order_on_hold( 42, '10.00', $bound_values, array( 'pending', 'on-hold', 'failed' ) ) );

// Repair: empty transaction_id bound in CAS, both stores.
$reset( true, 'wc-on-hold' );
$seed_bound( true );
$wpdb->raw( "UPDATE wp_wc_orders SET transaction_id = 'foreign-txn' WHERE id = 42" );
$check( 'cas hpos transaction present refused', ! chilly_sweeproute_cas_order_on_hold( 42, '10.00', $bound_values, array( 'on-hold' ) ) );
$reset( false, 'wc-on-hold' );
$seed_legacy_core();
$seed_bound( false );
$seed_meta( false, array( array( '_transaction_id', '' ), array( '_transaction_id', 'foreign-txn' ) ) );
$check( 'cas legacy transaction present refused', ! chilly_sweeproute_cas_order_on_hold( 42, '10.00', $bound_values, array( 'on-hold' ) ) );
$reset( false, 'wc-on-hold' );
$seed_legacy_core();
$seed_bound( false );
$seed_meta( false, array( array( '_transaction_id', '' ) ) );
$check( 'cas legacy transaction empty ok', chilly_sweeproute_cas_order_on_hold( 42, '10.00', $bound_values, array( 'on-hold' ) ) );

// Repair: byte-exact total, BINARY status/method/currency.
$reset( true, 'wc-pending' );
$seed_bound( true );
$check( 'cas hpos total rounding refused', ! chilly_sweeproute_cas_order_on_hold( 42, '10.000000001', $bound_values ) );
$check( 'cas hpos total different refused', ! chilly_sweeproute_cas_order_on_hold( 42, '10.01', $bound_values ) );
$wpdb->raw( "UPDATE wp_wc_orders SET currency = 'usd' WHERE id = 42" );
$check( 'cas hpos currency case refused', ! chilly_sweeproute_cas_order_on_hold( 42, '10.00', $bound_values ) );
$reset( true, 'wc-pending' );
$seed_bound( true );
$wpdb->raw( "UPDATE wp_wc_orders SET payment_method = 'CHILLY_SWEEPROUTE' WHERE id = 42" );
$check( 'cas hpos method case refused', ! chilly_sweeproute_cas_order_on_hold( 42, '10.00', $bound_values ) );
$reset( true, 'WC-PENDING' );
$seed_bound( true );
$check( 'cas hpos status case refused', ! chilly_sweeproute_cas_order_on_hold( 42, '10.00', $bound_values ) );
$reset( false, 'wc-pending' );
$seed_meta( false, array( array( '_payment_method', 'chilly_sweeproute' ), array( '_order_currency', 'USD' ), array( '_order_total', '10.000' ) ) );
$seed_bound( false );
$check( 'cas legacy total byte exact refused', ! chilly_sweeproute_cas_order_on_hold( 42, '10.00', $bound_values ) );

// Repair: canonical reservation keys, deposit reservation.
$reset( true, 'wc-pending' );
$upper_invoice = 'AAAAAAAA-AAAA-4AAA-8AAA-AAAAAAAAAAAA';
$check( 'reservation uppercase first wins', chilly_sweeproute_reserve_invoice( $upper_invoice, 42 ) );
$check( 'reservation lowercase same order ok', chilly_sweeproute_reserve_invoice( $invoice, 42 ) );
$check( 'reservation lowercase second order refused', ! chilly_sweeproute_reserve_invoice( $invoice, 43 ) );
$check( 'reservation key canonical same', chilly_sweeproute_invoice_reservation_key( $upper_invoice ) === chilly_sweeproute_invoice_reservation_key( $invoice ) );
$deposit_addr = $bound_values['_chilly_sweeproute_deposit_address'];
$upper_deposit = '0x' . strtoupper( substr( $deposit_addr, 2 ) );
$check( 'deposit reservation first wins', chilly_sweeproute_reserve_deposit( $upper_deposit, 42 ) );
$check( 'deposit reservation lowercase same order ok', chilly_sweeproute_reserve_deposit( strtolower( $deposit_addr ), 42 ) );
$check( 'deposit reservation second order refused', ! chilly_sweeproute_reserve_deposit( $deposit_addr, 43 ) );
$check( 'deposit reserved owner verified', chilly_sweeproute_deposit_reserved_for( $upper_deposit, 42 ) );
$check( 'invoice deposit combined second refused', ! chilly_sweeproute_reserve_invoice_deposit( 'dddddddd-dddd-4ddd-8ddd-dddddddddddd', $deposit_addr, 43 ) );
$check( 'invoice deposit combined owner ok', chilly_sweeproute_reserve_invoice_deposit( $upper_invoice, $upper_deposit, 42 ) );

// Repair: future attempt timestamp within clock skew rate-limits,
// far future is corrupted and replaceable; reconcile attempt is
// bounded and canonical.
$reset( true, 'wc-pending' );
$wpdb->raw(
	"INSERT INTO wp_options (option_name, option_value, autoload) VALUES ("
	. $pdo->quote( 'chilly_sr_try_' . hash( 'sha256', '42' ) ) . ", '1800000120', 'no')"
);
$check( 'remote attempt future skew refused', ! chilly_sweeproute_acquire_remote_attempt( 42, 1800000000 ) );
$wpdb->raw(
	"INSERT INTO wp_options (option_name, option_value, autoload) VALUES ("
	. $pdo->quote( 'chilly_sr_try_' . hash( 'sha256', '43' ) ) . ", '1800010000', 'no')"
);
$check( 'remote attempt far future replaced', chilly_sweeproute_acquire_remote_attempt( 43, 1800000000 ) );
$check( 'reconcile attempt first ok', chilly_sweeproute_acquire_reconcile_attempt( 42, $invoice, 1800000000 ) );
$check( 'reconcile attempt inside window refused', ! chilly_sweeproute_acquire_reconcile_attempt( 42, $upper_invoice, 1800000010 ) );
$check( 'reconcile attempt after window ok', chilly_sweeproute_acquire_reconcile_attempt( 42, $invoice, 1800000061 ) );

// Repair: completion lock transaction begin/commit/rollback.
$reset( true, 'wc-on-hold' );
$check( 'completion lock begin ok', chilly_sweeproute_begin_completion_lock( 42 ) );
$check( 'completion lock commit ok', chilly_sweeproute_commit_completion_lock() );
$check( 'completion lock begin again ok', chilly_sweeproute_begin_completion_lock( 42 ) );
chilly_sweeproute_rollback_completion_lock();
$check( 'completion lock missing order refused', ! chilly_sweeproute_begin_completion_lock( 999 ) );

// Repair: completion lock also locks meta + operational rows
// (SQL executed here; lock blocking itself needs MySQL), and
// the pre-commit reverify proves the completed bound state.
$reset( true, 'wc-on-hold' );
$seed_bound( true );
$wpdb->raw( "INSERT INTO wp_wc_order_operational_data (order_id, date_paid_gmt) VALUES (42, NULL)" );
$check( 'completion lock hpos meta operational begin ok', chilly_sweeproute_begin_completion_lock( 42 ) );
$check( 'completion lock hpos meta operational commit ok', chilly_sweeproute_commit_completion_lock() );
$reset( false, 'wc-on-hold' );
$seed_legacy_core();
$seed_bound( false );
$check( 'completion lock legacy postmeta begin ok', chilly_sweeproute_begin_completion_lock( 42 ) );
chilly_sweeproute_rollback_completion_lock();

$reset( true, 'wc-processing' );
$seed_bound( true );
$wpdb->raw( "UPDATE wp_wc_orders SET transaction_id = '{$invoice}' WHERE id = 42" );
$wpdb->raw( "INSERT INTO wp_wc_order_operational_data (order_id, date_paid_gmt) VALUES (42, '2026-01-01 00:00:00')" );
$check( 'completion reverify hpos ok', chilly_sweeproute_completion_reverify( 42, '10.00', $bound_values, $invoice ) );
$seed_meta( true, array( array( '_chilly_sweeproute_invoice_id', $invoice ) ) );
$check( 'completion reverify hpos duplicate bound refused', ! chilly_sweeproute_completion_reverify( 42, '10.00', $bound_values, $invoice ) );
$reset( true, 'wc-processing' );
$seed_bound( true );
$wpdb->raw( "UPDATE wp_wc_orders SET transaction_id = '{$invoice}' WHERE id = 42" );
$check( 'completion reverify hpos no date paid refused', ! chilly_sweeproute_completion_reverify( 42, '10.00', $bound_values, $invoice ) );

$reset( false, 'wc-processing' );
$seed_legacy_core();
$seed_bound( false );
$seed_meta( false, array( array( '_transaction_id', $invoice ), array( '_date_paid', '1800000000' ) ) );
$check( 'completion reverify legacy ok', chilly_sweeproute_completion_reverify( 42, '10.00', $bound_values, $invoice ) );
$seed_meta( false, array( array( '_date_paid', '1800009999' ) ) );
$check( 'completion reverify legacy foreign date paid refused', ! chilly_sweeproute_completion_reverify( 42, '10.00', $bound_values, $invoice ) );
$reset( false, 'wc-processing' );
$seed_legacy_core();
$seed_bound( false );
$seed_meta( false, array( array( '_transaction_id', $invoice ), array( '_transaction_id', 'foreign-txn' ), array( '_date_paid', '1800000000' ) ) );
$check( 'completion reverify legacy foreign transaction refused', ! chilly_sweeproute_completion_reverify( 42, '10.00', $bound_values, $invoice ) );
$reset( false, 'wc-processing' );
$seed_legacy_core();
$seed_bound( false );
$seed_meta( false, array( array( '_transaction_id', $invoice ), array( '_date_paid', '1800000000' ), array( '_order_total', '99.00' ) ) );
$check( 'completion reverify legacy duplicate total refused', ! chilly_sweeproute_completion_reverify( 42, '10.00', $bound_values, $invoice ) );

// Repair: CAS database error is transient 'error', distinct
// from zero-row 'no_match', so callers answer 503 not 400.
$reset( true, 'wc-on-hold' );
$seed_bound( true );
$check( 'cas result no match distinct', 'no_match' === chilly_sweeproute_cas_order_on_hold_result( 42, '99.00', $bound_values ) );
$wpdb->raw( 'DROP TABLE wp_wc_orders_meta' );
$check( 'cas result db error distinct', 'error' === chilly_sweeproute_cas_order_on_hold_result( 42, '10.00', $bound_values ) );
$check( 'cas bool wrapper db error false', ! chilly_sweeproute_cas_order_on_hold( 42, '10.00', $bound_values ) );

echo 0 === $fail ? 'CAS DB FIXTURES PASS' . PHP_EOL : "CAS DB FIXTURES FAIL {$fail}" . PHP_EOL;
exit( 0 === $fail ? 0 : 1 );
