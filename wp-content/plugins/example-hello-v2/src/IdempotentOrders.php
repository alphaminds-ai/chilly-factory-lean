<?php
declare(strict_types=1);
namespace ChillyLean;
require_once __DIR__ . '/Result.php';
/**
 * Idempotent order creation, dry-run core. WordPress table must carry
 * UNIQUE KEY idempotency_key (idempotency_key) so replay inserts fail
 * at the database and the original row is returned, never a second order.
 */
final class IdempotentOrders {
	/** @var array<string,string> */
	private array $byKey = array();
	public function create( string $key, callable $make ): Result {
		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{8,128}$/', $key ) ) {
			return Result::err( 'invalid idempotency key' );
		}
		if ( isset( $this->byKey[ $key ] ) ) {
			return Result::ok( $this->byKey[ $key ] );
		}
		$order = (string) $make();
		$this->byKey[ $key ] = $order;
		return Result::ok( $order );
	}
	public static function schemaSql(): string {
		return 'CREATE TABLE wp_chilly_orders (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, idempotency_key VARCHAR(128) NOT NULL, UNIQUE KEY idempotency_key (idempotency_key))';
	}
}
