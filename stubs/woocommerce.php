<?php
/** PHPStan stubs for WooCommerce API used by catalogue sync. */
class WooCommerce {}
class WC_Product {
	public function get_meta( string $key ): mixed { return ''; }
}
class WC_Product_Simple extends WC_Product {
	public function __construct( int $id = 0 ) {}
	public function set_name( string $name ): void {}
	public function set_status( string $status ): void {}
	public function set_virtual( bool $virtual ): void {}
	public function set_catalog_visibility( string $visibility ): void {}
	public function set_sku( string $sku ): void {}
	public function set_regular_price( string $price ): void {}
	public function set_price( string $price ): void {}
	/** @param array<int,int> $ids Category ids. */
	public function set_category_ids( array $ids ): void {}
	public function save(): int { return 0; }
}
function wc_get_product( int $id ): WC_Product|false { return false; }

function is_cart(): bool {}
function is_checkout(): bool {}
