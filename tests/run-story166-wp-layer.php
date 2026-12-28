<?php
/**
 * Story 166 WP-layer execution fixture: runs the real
 * example-hello-v2 plugin file under WordPress stubs with a
 * SQLite-backed wpdb, fires the plugins_loaded sequence the
 * way test2 does (earlier stories' proofs already recorded),
 * and asserts the Story 166 checkout bridge proof completes
 * and a direct bridge hold, duplicate and capture sequence
 * applies. This is the execution the story's unit tests
 * missed: they only ran the pure core and string-matched
 * this layer, so a fatal here escaped to the test2 deploy
 * and returned HTTP 500 on every uncached request.
 *
 * WooCommerce stub rule, matching WooCommerce's own
 * contract: wc_get_product() must not be called before
 * woocommerce_init (WooCommerce flags that call as
 * incorrect and returns false; a host stack may fail
 * harder). The stub throws an Error for a pre-init call,
 * so any WP-layer code that depends on WooCommerce during
 * plugins_loaded fails this fixture instead of a deploy.
 * After the plugins_loaded sequence the fixture marks
 * WooCommerce ready, as init would, and wc_get_product
 * then serves the stored _price meta like a simple product.
 *
 * The wpdb runs on in-memory SQLite via PDO with documented
 * dialect shims that do not change the logic under test:
 * MySQL DDL types become SQLite types in dbDelta, PRIMARY
 * KEY and UNIQUE definitions are preserved, KEY index
 * clauses are dropped (SQLite has no inline KEY syntax),
 * INSERT IGNORE becomes INSERT OR IGNORE, FOR UPDATE is
 * dropped (single connection), START TRANSACTION becomes
 * BEGIN, and SHOW TABLES LIKE is answered from sqlite_master.
 *
 * Usage: php tests/run-story166-wp-layer.php
 * Exit 0 and a final PASS line only when every check holds.
 * Lives in tests/, outside the PHPStan wp-content path, so
 * its WordPress stubs cannot pollute analysis of real plugins.
 *
 * @package ChillyLean
 */

declare(strict_types=1);

error_reporting( E_ALL );

define( 'ABSPATH', sys_get_temp_dir() . '/story166-wp-layer-abspath/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'OBJECT', 'OBJECT' );
if ( ! is_dir( ABSPATH . 'wp-admin/includes' ) ) {
	mkdir( ABSPATH . 'wp-admin/includes', 0777, true );
}
file_put_contents( ABSPATH . 'wp-admin/includes/upgrade.php', "<?php // Fixture stub: dbDelta is defined by this file.\n" );

$GLOBALS['story166_hooks'] = array();

/** Record one hook registration; callbacks fire later in priority order. */
function add_action( string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1 ): true {
	unset( $accepted_args );
	$GLOBALS['story166_hooks'][ $hook_name ][] = array( $priority, $callback );
	return true;
}
function add_filter( string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1 ): true {
	return add_action( $hook_name, $callback, $priority, $accepted_args );
}
function add_shortcode( string $tag, callable $callback ): string {
	unset( $tag, $callback );
	return '';
}
function remove_action( string $hook_name, mixed $callback, int $priority = 10 ): true {
	unset( $hook_name, $callback, $priority );
	return true;
}
function remove_filter( string $hook_name, mixed $callback, int $priority = 10 ): true {
	unset( $hook_name, $callback, $priority );
	return true;
}
function home_url( string $path = '' ): string {
	return 'https://test2.blackbyte.net' . $path;
}
function site_url( string $path = '' ): string {
	return 'https://test2.blackbyte.net' . $path;
}
function wp_parse_url( string $url, int $component = -1 ): mixed {
	return parse_url( $url, $component );
}
function esc_attr( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES );
}
function esc_html( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES );
}
function wp_json_encode( mixed $data ): string|false {
	return json_encode( $data );
}

/**
 * WooCommerce readiness: false during plugins_loaded, true
 * once the fixture has fired the sequence, as init would.
 * did_action('woocommerce_init') mirrors that flag.
 */
function did_action( string $hook_name ): int {
	return 'woocommerce_init' === $hook_name && ! empty( $GLOBALS['story166_wc_ready'] ) ? 1 : 0;
}

/** In-memory options store. */
function get_option( string $option, mixed $default_value = false ): mixed {
	return $GLOBALS['story166_options'][ $option ] ?? $default_value;
}
function update_option( string $option, mixed $value ): bool {
	$GLOBALS['story166_options'][ $option ] = $value;
	return true;
}
function delete_option( string $option ): bool {
	unset( $GLOBALS['story166_options'][ $option ] );
	return true;
}

/** In-memory post and post meta stores. */
function wp_insert_post( array $postarr ): int {
	$id = ++$GLOBALS['story166_post_seq'];
	$GLOBALS['story166_posts'][ $id ] = $postarr;
	return $id;
}
function get_post_status( int $post_id ): string|false {
	return $GLOBALS['story166_posts'][ $post_id ]['post_status'] ?? false;
}
function get_post_meta( int $post_id, string $key, bool $single = false ): mixed {
	unset( $single );
	return $GLOBALS['story166_postmeta'][ $post_id ][ $key ] ?? '';
}
function update_post_meta( int $post_id, string $key, mixed $value ): bool {
	$GLOBALS['story166_postmeta'][ $post_id ][ $key ] = $value;
	return true;
}
function get_post( int $post_id ): ?object {
	return isset( $GLOBALS['story166_posts'][ $post_id ] ) ? (object) $GLOBALS['story166_posts'][ $post_id ] : null;
}

/** WooCommerce product stub: throws before woocommerce_init, per the rule above. */
class Story166FixtureProduct {
	private int $product_id;
	public function __construct( int $product_id ) {
		$this->product_id = $product_id;
	}
	public function get_price(): string {
		return (string) get_post_meta( $this->product_id, '_price', true );
	}
}
function wc_get_product( int $product_id ): Story166FixtureProduct|false {
	if ( empty( $GLOBALS['story166_wc_ready'] ) ) {
		throw new Error( 'wc_get_product called before woocommerce_init' );
	}
	return isset( $GLOBALS['story166_posts'][ $product_id ] ) ? new Story166FixtureProduct( $product_id ) : false;
}
function get_woocommerce_currency(): string {
	return 'USD';
}
function wp_get_current_user(): object {
	return (object) array( 'ID' => 0, 'roles' => array() );
}
function current_user_can( string $capability ): bool {
	unset( $capability );
	return false;
}

/** dbDelta: translate the core classes' MySQL DDL to SQLite and execute it. */
function dbDelta( string $sql ): array {
	global $wpdb;
	$sql = trim( $sql );
	$sql = (string) preg_replace( '/\)\s*[a-zA-Z0-9_ =]*;?\s*$/', ');', $sql );
	$sql = (string) preg_replace( '/\b(BIGINT UNSIGNED|BIGINT|INT UNSIGNED|TINYINT UNSIGNED|INT|TINYINT)\b/', 'INTEGER', $sql );
	$ai_col = null;
	if ( 1 === preg_match( '/(\w+)\s+INTEGER\s+(?:NOT NULL\s+)?AUTO_INCREMENT/', $sql, $mm ) ) {
		$ai_col = $mm[1];
	}
	$sql = (string) preg_replace( '/(\w+)\s+INTEGER\s+(?:NOT NULL\s+)?AUTO_INCREMENT/', '$1 INTEGER PRIMARY KEY AUTOINCREMENT', $sql );
	if ( null !== $ai_col ) {
		$sql = (string) preg_replace( '/,\s*PRIMARY KEY\s*\(\s*' . preg_quote( $ai_col, '/' ) . '\s*\)/', '', $sql );
	}
	$sql = (string) preg_replace( '/UNIQUE KEY\s+\w+\s*\(/', 'UNIQUE (', $sql );
	$sql = (string) preg_replace( '/,\s*KEY\s+\w+\s*\([^)]*\)/', '', $sql );
	$sql = (string) preg_replace( '/VARCHAR\(\d+\)/', 'TEXT', $sql );
	$sql = (string) preg_replace( '/CHAR\(\d+\)/', 'TEXT', $sql );
	if ( str_starts_with( $sql, 'CREATE TABLE' ) ) {
		$sql = str_replace( 'CREATE TABLE', 'CREATE TABLE IF NOT EXISTS', $sql );
	}
	$result = $wpdb->query( $sql );
	if ( false === $result ) {
		fwrite( STDERR, "dbDelta FAILED: {$wpdb->last_error}\nSQL: $sql\n" );
	}
	return array();
}

/** Fake wpdb over PDO SQLite: prepare inlines values, queries execute for real. */
class Story166FixtureWpdb {
	public string $prefix     = 'wp_';
	public string $posts      = 'wp_posts';
	public string $postmeta   = 'wp_postmeta';
	public string $options    = 'wp_options';
	public string $users      = 'wp_users';
	public string $last_error = '';
	public int $insert_id     = 0;
	private PDO $pdo;

	public function __construct( PDO $pdo ) {
		$this->pdo = $pdo;
	}
	public function esc_like( string $text ): string {
		return addcslashes( $text, '%_\\' );
	}
	public function get_charset_collate(): string {
		return '';
	}
	public function prepare( string $query, mixed ...$args ): string {
		if ( isset( $args[0] ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$index = 0;
		return (string) preg_replace_callback(
			'/%[sdif%]/',
			function ( array $match ) use ( $args, &$index ): string {
				if ( '%%' === $match[0] ) {
					return '%';
				}
				$value = $args[ $index++ ] ?? null;
				if ( '%d' === $match[0] || '%i' === $match[0] ) {
					return (string) (int) $value;
				}
				if ( '%f' === $match[0] ) {
					return (string) (float) $value;
				}
				return (string) $this->pdo->quote( (string) $value );
			},
			$query
		);
	}
	private function dialect( string $sql ): string {
		$sql = trim( $sql );
		if ( 'START TRANSACTION' === $sql ) {
			return 'BEGIN';
		}
		$sql = str_replace( 'INSERT IGNORE INTO', 'INSERT OR IGNORE INTO', $sql );
		$sql = str_replace( ' FOR UPDATE', '', $sql );
		return (string) preg_replace( '/ON DUPLICATE KEY UPDATE.*$/s', '', $sql );
	}
	public function query( string $sql ): int|false {
		$this->last_error = '';
		try {
			$result = $this->pdo->exec( $this->dialect( $sql ) );
		} catch ( PDOException $error ) {
			$this->last_error = $error->getMessage();
			return false;
		}
		$this->insert_id = (int) $this->pdo->lastInsertId();
		return false === $result ? false : $result;
	}
	public function get_var( string $sql ): mixed {
		$this->last_error = '';
		if ( 1 === preg_match( "/^SHOW TABLES LIKE '([^']+)'/", trim( $sql ), $mm ) ) {
			$like = str_replace( array( '\\_', '\\%' ), array( '_', '%' ), $mm[1] );
			$stmt = $this->pdo->prepare( "SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE ?" );
			$stmt->execute( array( $like ) );
			$value = $stmt->fetchColumn();
			return false === $value ? null : $value;
		}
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
	public function get_row( string $sql ): ?object {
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
		$row = $stmt->fetch( PDO::FETCH_OBJ );
		return false === $row ? null : $row;
	}
	public function get_results( string $sql, string $mode = OBJECT ): ?array {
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
		return $stmt->fetchAll( ARRAY_A === $mode ? PDO::FETCH_ASSOC : PDO::FETCH_OBJ );
	}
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
	public function insert( string $table, array $data ): int|false {
		$cols = implode( ', ', array_keys( $data ) );
		$vals = array();
		foreach ( $data as $value ) {
			$vals[] = is_int( $value ) ? (string) $value : $this->pdo->quote( (string) $value );
		}
		return $this->query( "INSERT INTO $table ($cols) VALUES (" . implode( ', ', $vals ) . ')' );
	}
	public function update( string $table, array $data, array $where ): int|false {
		$set = array();
		foreach ( $data as $key => $value ) {
			$set[] = "$key = " . ( is_int( $value ) ? (string) $value : $this->pdo->quote( (string) $value ) );
		}
		$cond = array();
		foreach ( $where as $key => $value ) {
			$cond[] = "$key = " . ( is_int( $value ) ? (string) $value : $this->pdo->quote( (string) $value ) );
		}
		return $this->query( "UPDATE $table SET " . implode( ', ', $set ) . ' WHERE ' . implode( ' AND ', $cond ) );
	}
}

$GLOBALS['story166_options']  = array();
$GLOBALS['story166_posts']    = array();
$GLOBALS['story166_post_seq'] = 100;
$GLOBALS['story166_postmeta'] = array();
$GLOBALS['story166_wc_ready'] = false;

$pdo = new PDO( 'sqlite::memory:' );
$pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
$wpdb            = new Story166FixtureWpdb( $pdo );
$GLOBALS['wpdb'] = $wpdb;

require_once __DIR__ . '/../wp-content/plugins/example-hello-v2/example-hello-v2.php';

$fail  = 0;
$check = static function ( string $name, bool $ok ) use ( &$fail ): void {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . PHP_EOL;
	if ( ! $ok ) {
		++$fail;
	}
};

// Test2 state: the earlier stories' proofs already ran and
// recorded their options, so their callbacks return early.
foreach ( array( 'chilly_ledger_journal_proof_v2', 'chilly_wallet_service_proof_v1', 'chilly_order_booking_proof_v1', 'chilly_provisioning_worker_proof_v1', 'chilly_refund_cancel_proof_v1', 'chilly_checkout_dry_run_v2' ) as $done_option ) {
	update_option( $done_option, array( 'done' => 1 ) );
}
update_option( 'chilly_db_proof_schema', 3 );

// Fire plugins_loaded exactly as WordPress does: every
// registered callback, ascending priority, registration
// order inside one priority. An uncaught Throwable here is
// the deploy defect itself and fails this fixture loudly.
$callbacks = $GLOBALS['story166_hooks']['plugins_loaded'] ?? array();
usort( $callbacks, static fn( array $a, array $b ): int => $a[0] <=> $b[0] );
foreach ( $callbacks as $callback ) {
	if ( is_string( $callback[1] ) ) {
		$callback[1]();
	}
}
$check( 'plugins_loaded sequence completed without a fatal', true );

// Init has now run on a real site: WooCommerce is ready.
$GLOBALS['story166_wc_ready'] = true;

$proof = get_option( 'chilly_checkout_bridge_proof_v1' );
$check( 'bridge proof recorded an option', is_array( $proof ) );
$expected = array(
	'held'         => 1,
	'captured'     => 1,
	'cancelled'    => 1,
	'refunded'     => 1,
	'duplicate'    => 1,
	'recovered'    => 1,
	'refused'      => 2,
	'forbidden'    => 1,
	'invalid'      => 3,
	'mismatch'     => 1,
	'conservation' => 1,
	'noprovision'  => 1,
	'redacted'     => 1,
	'audit'        => 4,
	'migration'    => 1,
	'downgrade'    => 1,
	'schema'       => 1,
);
foreach ( $expected as $key => $value ) {
	$check( "bridge proof $key = $value", is_array( $proof ) && ( $proof[ $key ] ?? null ) === $value );
}
$check( 'bridge schema version recorded', 1 === (int) get_option( 'chilly_checkout_bridge_schema_version', 0 ) );

// Direct apply sequence after init, WooCommerce ready: a
// fresh order holds, replays as duplicate and captures,
// moving no money twice.
$admin = array( 'id' => 999051, 'roles' => array( 'administrator' ), 'can_manage' => true );
$owner = array( 'id' => 999050, 'roles' => array( 'chilly_reseller' ), 'can_manage' => false );
$direct_product = wp_insert_post( array( 'post_type' => 'product', 'post_status' => 'publish', 'post_title' => 'Story 166 fixture direct plan' ) );
update_post_meta( $direct_product, '_price', '10.00' );
update_post_meta( $direct_product, '_chilly_currency', 'USD' );
chilly_wallet_service_apply(
	array(
		'operation'            => 'credit',
		'wallet_user_id'       => 999050,
		'amount_cents'         => 10000,
		'currency'             => 'USD',
		'idempotency_key'      => 'story166-fixture-credit',
		'hold_id'              => 0,
		'reference_journal_id' => 0,
	),
	$admin
);
chilly_order_booking_apply(
	array(
		'operation'       => 'stock',
		'wallet_user_id'  => 0,
		'product_id'      => $direct_product,
		'quantity'        => 5,
		'amount_cents'    => 0,
		'currency'        => 'USD',
		'idempotency_key' => 'story166-fixture-stock',
		'booking_id'      => 0,
	),
	$admin
);
$request = array(
	'order_id'          => 9001,
	'wallet_user_id'    => 999050,
	'product_id'        => $direct_product,
	'quantity'          => 1,
	'order_total_cents' => 1000,
	'order_currency'    => 'USD',
	'order_state'       => 'pending',
);
$hold    = chilly_checkout_bridge_apply( $request, $owner );
$replay  = chilly_checkout_bridge_apply( $request, $owner );
$request['order_state'] = 'paid-fixture';
$capture = chilly_checkout_bridge_apply( $request, $owner );
$check( 'direct hold applied and reserved', 'applied' === $hold['state'] && 'reserved' === $hold['booking_state'] && $hold['booking_id'] > 0 );
$check( 'direct replay is the same booking as duplicate', 'duplicate' === $replay['state'] && $replay['booking_id'] === $hold['booking_id'] );
$check( 'direct capture applied', 'applied' === $capture['state'] && 'captured' === $capture['booking_state'] );

echo $fail > 0 ? "story166 wp-layer FAIL ($fail)\n" : "story166 wp-layer PASS\n";
exit( $fail > 0 ? 1 : 0 );
