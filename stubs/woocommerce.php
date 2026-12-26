<?php
/** PHPStan stubs for WooCommerce API used by catalogue sync. */
class WooCommerce { public ?WC_Cart $cart = null; }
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
	public function get_date_paid(): ?WC_DateTime { return null; }
	public function needs_payment(): bool { return false; }
	public function get_status(): string { return ''; }
	public function get_payment_method(): string { return ''; }
	public function get_total(): string { return '0.00'; }
	public function get_currency(): string { return 'USD'; }
	public function get_transaction_id(): string { return ''; }
	public function update_status( string $status, string $note = '' ): bool { return true; }
	public function get_checkout_payment_url( bool $on_checkout = false ): string { return ''; }
	public function save(): int { return 0; }
	public function save_meta_data(): void {}
}
function wc_get_order( int $id ): WC_Order|false { return false; }

/** Story 160: SweepRoute gateway API surface. */
class WC_Payment_Gateway {
	public string $id = '';
	public string $method_title = '';
	public string $method_description = '';
	public bool $has_fields = false;
	/** @var array<int,string> */
	public array $supports = array();
	/** @var array<string,mixed> */
	public array $form_fields = array();
	public string $enabled = 'no';
	public string $title = '';
	public string $description = '';
	public function init_settings(): void {}
	public function process_admin_options(): bool { return true; }
	public function get_option( string $key, mixed $default = null ): mixed { return $default; }
	public function get_return_url( ?WC_Order $order = null ): string { return ''; }
}
class WC_DateTime {}
class WC_Cart { public function empty_cart(): void {} }
class WC_Session {}
function WC(): ?WooCommerce { return null; }
/** @param array<string,mixed> $args @return array<int,WC_Order> */
function wc_get_orders( array $args ): array { return array(); }
function wc_add_notice( string $message, string $type = 'success' ): void {}
