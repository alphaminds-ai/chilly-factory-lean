<?php
declare(strict_types=1);
namespace ChillyLean;
require_once __DIR__ . '/Result.php';
/** One supplier catalogue row; invalid rows are unrepresentable. */
final class SupplierRow {
	private function __construct(
		public readonly string $sku,
		public readonly string $destination,
		public readonly int $dataMb,
		public readonly int $validityDays,
		public readonly int $priceCents,
		public readonly string $currency,
	) {}
	/** @param array<string,mixed> $row Raw supplier row. */
	public static function fromArray( array $row ): Result {
		$sku  = is_string( $row['sku'] ?? null ) ? trim( $row['sku'] ) : '';
		$dest = is_string( $row['destination'] ?? null ) ? trim( $row['destination'] ) : '';
		$data = is_int( $row['data_mb'] ?? null ) ? $row['data_mb'] : 0;
		$days = is_int( $row['validity_days'] ?? null ) ? $row['validity_days'] : 0;
		$price = is_int( $row['price_cents'] ?? null ) ? $row['price_cents'] : 0;
		$cur  = is_string( $row['currency'] ?? null ) ? strtoupper( trim( $row['currency'] ) ) : '';
		if ( '' === $sku || '' === $dest || $data <= 0 || $days <= 0 || $price <= 0 || 1 !== preg_match( '/^[A-Z]{3}$/', $cur ) ) {
			return Result::err( 'invalid supplier row' );
		}
		return Result::ok( new self( $sku, $dest, $data, $days, $price, $cur ) );
	}
}
/** Dry-run catalogue validation: duplicates rejected, nothing published. */
final class SupplierCatalogue {
	/**
	 * @param array<int,array<string,mixed>> $rows Raw rows.
	 * @return array{valid: array<int,SupplierRow>, rejected: int}
	 */
	public static function validate( array $rows ): array {
		$valid = array();
		$seen  = array();
		$rejected = 0;
		foreach ( $rows as $row ) {
			$r = SupplierRow::fromArray( $row );
			if ( ! $r->isOk() ) { $rejected++; continue; }
			/** @var SupplierRow $v */
			$v = $r->value();
			if ( isset( $seen[ $v->sku ] ) ) { $rejected++; continue; } // duplicate sku
			$seen[ $v->sku ] = true;
			$valid[] = $v;
		}
		return array( 'valid' => $valid, 'rejected' => $rejected );
	}
}
