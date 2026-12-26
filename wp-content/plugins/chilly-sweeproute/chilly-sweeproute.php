<?php
/**
 * Plugin Name: Chilly SweepRoute Gateway (testnet)
 * Description: Story 160. Native WooCommerce gateway for SweepRoute, test2 test merchant only, Base Sepolia test USDC. Dry-run provisioning stays on; no real money, no mainnet. Secrets are wp-config constants entered by Sohail: CHILLY_SWEEPROUTE_API_TOKEN, CHILLY_SWEEPROUTE_WEBHOOK_SECRET. Never printed or committed.
 * Version: 0.2.0
 * Requires PHP: 8.3
 * WC requires at least: 8.0
 *
 * @package ChillySweepRoute
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/src/SweepRouteCore.php';

use ChillySweepRoute\SweepRouteCore;

/** Read a string wp-config constant; '' when unset. Never an option. */
function chilly_sweeproute_constant( string $name ): string {
	if ( ! defined( $name ) ) {
		return '';
	}
	$value = constant( $name );
	return is_string( $value ) ? trim( $value ) : '';
}

/** True only on test2 (home_url host, never request host). */
function chilly_sweeproute_on_test2(): bool {
	return SweepRouteCore::is_test2_host( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
}

/** @return array<int,string> Exact endpoint host allowlist. */
function chilly_sweeproute_allowed_hosts(): array {
	$override = chilly_sweeproute_constant( 'CHILLY_SWEEPROUTE_ALLOWED_HOST' );
	return '' !== $override ? array( $override ) : array( SweepRouteCore::DEFAULT_HOST );
}

add_action(
	'before_woocommerce_init',
	static function (): void {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

add_action( 'plugins_loaded', 'chilly_sweeproute_init' );
/** Register gateway, webhook route and Blocks integration. */
function chilly_sweeproute_init(): void {
	if ( ! chilly_sweeproute_on_test2() ) {
		return; // Test2 only: never register on live or any other host.
	}
	if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
		return;
	}
	require_once __DIR__ . '/src/Gateway.php';
	require_once __DIR__ . '/src/Webhook.php';
	add_filter(
		'woocommerce_payment_gateways',
		static function ( array $gateways ): array {
			$gateways[] = 'ChillySweepRoute\\Gateway';
			return $gateways;
		}
	);
	add_action( 'rest_api_init', array( 'ChillySweepRoute\\Webhook', 'register_routes' ) );
	add_action(
		'woocommerce_blocks_payment_method_type_registration',
		static function ( object $registry ): void {
			require_once __DIR__ . '/src/Blocks.php';
			$registry->register( new \ChillySweepRoute\Blocks() );
		}
	);
}
