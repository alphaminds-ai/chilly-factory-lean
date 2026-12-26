<?php
/**
 * Story 160 WooCommerce Blocks checkout integration.
 *
 * @package ChillySweepRoute
 */

declare(strict_types=1);

namespace ChillySweepRoute;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Blocks payment method: same server gateway, no browser amount. */
class Blocks extends \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType {

	/** @var string */
	protected $name = 'chilly_sweeproute';

	public function initialize(): void {
		chilly_sweeproute_bust_settings_cache();
		$this->settings = get_option( 'woocommerce_chilly_sweeproute_settings', array() );
	}

	/** @return bool */
	public function is_active(): bool {
		// Story 162: blocks, gateway and operator_client modules
		// must all resolve on; the database setting alone can
		// never activate a module whose flag is absent or off.
		return chilly_sweeproute_on_test2()
			&& chilly_sweeproute_module_enabled( 'blocks' )
			&& chilly_sweeproute_module_enabled( 'gateway' )
			&& chilly_sweeproute_module_enabled( 'operator_client' )
			&& 'yes' === ( $this->settings['enabled'] ?? 'no' )
			&& 'USD' === get_woocommerce_currency();
	}

	/** @return array<int,string> */
	public function get_payment_method_script_handles(): array {
		wp_register_script(
			'chilly-sweeproute-blocks',
			plugins_url( '../assets/js/blocks.js', __FILE__ ),
			array( 'wc-blocks-registry', 'wp-element', 'wp-html-entities' ),
			'0.3.0',
			true
		);
		return array( 'chilly-sweeproute-blocks' );
	}

	/** @return array<string,mixed> */
	public function get_payment_method_data(): array {
		return array(
			'title'       => (string) ( $this->settings['title'] ?? 'USDC (Base Sepolia testnet)' ),
			'description' => (string) ( $this->settings['description'] ?? 'Pay the exact USDC amount to the deposit address shown after checkout. Testnet only.' ),
			'supports'    => array( 'products' ),
			'currency'    => get_woocommerce_currency(),
		);
	}
}
