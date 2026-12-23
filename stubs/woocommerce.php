<?php
/** PHPStan stubs for WooCommerce API used by catalogue sync. */
class WooCommerce {}
class WC_Product {
	public function get_meta( string $key ): mixed { return ''; }
	public function get_id(): int { return 0; }
	public function get_name(): string { return ''; }
	public function get_price(): string { return ''; }
	public function get_status(): string { return ''; }
	public function is_purchasable(): bool { return false; }
	public function is_in_stock(): bool { return false; }
}
function get_woocommerce_currency(): string { return 'USD'; }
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

/** Story 141: PayRam connector order API surface. */
class WC_Order {
	public function get_id(): int { return 0; }
	public function get_meta( string $key ): mixed { return ''; }
	public function update_meta_data( string $key, mixed $value ): void {}
	public function add_order_note( string $note ): int { return 0; }
	public function payment_complete( string $transaction_id = '' ): bool { return false; }
	public function is_paid(): bool { return false; }
	public function get_total(): string { return '0.00'; }
	public function save(): int { return 0; }
}
function wc_get_order( int $id ): WC_Order|false { return false; }
