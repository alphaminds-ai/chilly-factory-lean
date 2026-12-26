<?php
/** PHPStan stubs for WooCommerce Blocks payment API (Story 160). */
namespace Automattic\WooCommerce\Blocks\Payments\Integrations;

abstract class AbstractPaymentMethodType {
	/** @var string */
	protected $name = '';
	/** @var array<string,mixed> */
	protected $settings = array();
	abstract public function initialize();
	/** @return bool */
	abstract public function is_active();
	/** @return array<int,string> */
	abstract public function get_payment_method_script_handles();
	/** @return array<string,mixed> */
	public function get_payment_method_data(): array { return array(); }
}
