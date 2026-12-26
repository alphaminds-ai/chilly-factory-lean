<?php
/**
 * Story 160 classic WooCommerce gateway (testnet only).
 *
 * @package ChillySweepRoute
 */

declare(strict_types=1);

namespace ChillySweepRoute;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** SweepRoute Base Sepolia test-USDC gateway. Disabled by default. */
class Gateway extends \WC_Payment_Gateway {

	public function __construct() {
		$this->id                 = SweepRouteCore::GATEWAY_ID;
		$this->method_title       = __( 'SweepRoute (Testnet)', 'chilly-sweeproute' );
		$this->method_description = __( 'Base Sepolia test USDC via SweepRoute. Test2 test merchant only. API token and webhook secret are wp-config constants.', 'chilly-sweeproute' );
		$this->has_fields         = false;
		$this->supports           = array( 'products' );
		$this->init_form_fields();
		$this->init_settings();
		$this->enabled     = (string) $this->get_option( 'enabled', 'no' );
		$this->title       = (string) $this->get_option( 'title', __( 'USDC (Base Sepolia testnet)', 'chilly-sweeproute' ) );
		$this->description = (string) $this->get_option( 'description', __( 'Pay the exact USDC amount to the deposit address shown after checkout. Testnet only, no real money.', 'chilly-sweeproute' ) );
		add_action(
			'woocommerce_update_options_payment_gateways_' . $this->id,
			function (): void {
				$this->process_admin_options();
			}
		);
		add_action( 'woocommerce_receipt_' . $this->id, array( $this, 'payment_instructions' ) );
		add_action( 'woocommerce_thankyou_' . $this->id, array( $this, 'payment_instructions' ) );
	}

	/** Settings. Secrets are intentionally absent (constants only). */
	public function init_form_fields(): void {
		$this->form_fields = array(
			'enabled'            => array(
				'title'   => __( 'Enable/Disable', 'chilly-sweeproute' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable SweepRoute testnet gateway', 'chilly-sweeproute' ),
				'default' => 'no',
			),
			'title'              => array(
				'title'   => __( 'Title', 'chilly-sweeproute' ),
				'type'    => 'text',
				'default' => __( 'USDC (Base Sepolia testnet)', 'chilly-sweeproute' ),
			),
			'description'        => array(
				'title'   => __( 'Description', 'chilly-sweeproute' ),
				'type'    => 'textarea',
				'default' => __( 'Pay the exact USDC amount to the deposit address shown after checkout. Testnet only, no real money.', 'chilly-sweeproute' ),
			),
			'endpoint_url'       => array(
				'title'       => __( 'SweepRoute endpoint', 'chilly-sweeproute' ),
				'type'        => 'url',
				'description' => __( 'HTTPS invoice endpoint. Host must be on the allowlist (default cloud Worker host).', 'chilly-sweeproute' ),
				'default'     => 'https://' . SweepRouteCore::DEFAULT_HOST . '/v1/invoices',
				'desc_tip'    => true,
			),
			'recipient'          => array(
				'title'       => __( 'Merchant recipient address', 'chilly-sweeproute' ),
				'type'        => 'text',
				'description' => __( 'Testnet merchant wallet that receives the merchant share.', 'chilly-sweeproute' ),
				'default'     => '',
				'desc_tip'    => true,
			),
			'operator_collector' => array(
				'title'       => __( 'Operator collector address', 'chilly-sweeproute' ),
				'type'        => 'text',
				'description' => __( 'Testnet operator wallet that receives the operator share.', 'chilly-sweeproute' ),
				'default'     => '',
				'desc_tip'    => true,
			),
		);
	}

	/** Test2 host only, enabled in the database, USD orders only. */
	public function is_available(): bool {
		if ( ! chilly_sweeproute_on_test2() ) {
			return false;
		}
		chilly_sweeproute_bust_settings_cache();
		$this->init_settings();
		$this->enabled = (string) $this->get_option( 'enabled', 'no' );
		return 'yes' === $this->enabled && 'USD' === get_woocommerce_currency();
	}

	/**
	 * Create one SweepRoute invoice, hold the order, send the customer
	 * to the order-received (thank-you) page, where the thankyou hook
	 * shows the deposit instructions for the unpaid on-hold order.
	 * This is the WooCommerce offline-gateway pattern (like bank
	 * transfer): the order-pay page only serves orders that still
	 * need payment (pending/failed), so an on-hold order sent there
	 * would show "cannot pay" and never reach the instructions.
	 * Never paid here; only the signed webhook completes the order.
	 *
	 * @param int $order_id WooCommerce order id.
	 * @return array<string,string>
	 */
	public function process_payment( $order_id ): array {
		if ( ! chilly_sweeproute_on_test2() ) {
			return $this->fail( __( 'This payment gateway runs on the test2 test merchant only. No payment was taken.', 'chilly-sweeproute' ) );
		}
		// Enabled state and order state re-read from the database,
		// never from object cache, before any remote call.
		chilly_sweeproute_bust_settings_cache();
		$this->init_settings();
		$this->enabled = (string) $this->get_option( 'enabled', 'no' );
		if ( 'yes' !== $this->enabled ) {
			return $this->fail( __( 'This payment gateway is disabled. No payment was taken.', 'chilly-sweeproute' ) );
		}
		$order = chilly_sweeproute_fresh_order( (int) $order_id );
		if ( null === $order ) {
			return $this->fail( __( 'Order not found.', 'chilly-sweeproute' ) );
		}
		// Order-state guard before any remote call or meta write: only
		// an order that needs payment, or an unpaid on-hold order
		// already bound to our invoice (idempotent retry, same
		// Idempotency-Key). Never force a paid/foreign order on-hold.
		$state = SweepRouteCore::process_payment_verdict(
			$order->needs_payment(),
			$order->is_paid(),
			null !== $order->get_date_paid(),
			$order->get_status(),
			$order->get_payment_method(),
			(string) $order->get_meta( '_chilly_sweeproute_invoice_id' )
		);
		if ( 'ok' !== $state ) {
			return $this->fail( __( 'This order cannot be paid with SweepRoute in its current state. No payment was taken.', 'chilly-sweeproute' ) );
		}
		if ( 'USD' !== $order->get_currency() ) {
			return $this->fail( __( 'This gateway accepts USD orders only.', 'chilly-sweeproute' ) );
		}
		$amount_units = SweepRouteCore::to_smallest_units( $order->get_total() );
		if ( null === $amount_units || '0' === $amount_units ) {
			return $this->fail( __( 'Invalid order total for USDC conversion.', 'chilly-sweeproute' ) );
		}
		$endpoint  = trim( (string) $this->get_option( 'endpoint_url', '' ) );
		$recipient = trim( (string) $this->get_option( 'recipient', '' ) );
		$operator  = trim( (string) $this->get_option( 'operator_collector', '' ) );
		// Invoice meta as stored before the remote call. The
		// post-remote reload must find exactly this (or, on a first
		// attempt, exactly the returned invoice): meta deleted or
		// swapped during the remote call fails closed, never rebinds.
		$pre_invoice   = (string) $order->get_meta( '_chilly_sweeproute_invoice_id' );
		$pre_expected  = (string) $order->get_meta( '_chilly_sweeproute_expected_units' );
		$pre_deposit   = (string) $order->get_meta( '_chilly_sweeproute_deposit_address' );
		$pre_recipient = (string) $order->get_meta( '_chilly_sweeproute_recipient' );
		// Retry binding, before any remote call: a stored expected
		// amount or recipient that no longer matches this order or
		// the configured recipient fails closed, never rebinds.
		$binding = SweepRouteCore::retry_binding_verdict(
			$pre_invoice,
			$pre_expected,
			$pre_deposit,
			$pre_recipient,
			$pre_invoice,
			$amount_units,
			$pre_deposit,
			$recipient
		);
		if ( 'ok' !== $binding ) {
			return $this->fail( __( 'This order is already bound to a different SweepRoute invoice. No payment was taken.', 'chilly-sweeproute' ) );
		}
		$bearer_value = chilly_sweeproute_constant( 'CHILLY_SWEEPROUTE_API_TOKEN' );
		$hook_value    = chilly_sweeproute_constant( 'CHILLY_SWEEPROUTE_WEBHOOK_SECRET' );
		if ( '' === $bearer_value || ! SweepRouteCore::validate_endpoint( $endpoint, chilly_sweeproute_allowed_hosts() ) ) {
			return $this->fail( __( 'Payment gateway is not configured safely.', 'chilly-sweeproute' ) );
		}
		$payload = SweepRouteCore::invoice_payload(
			$order->get_id(),
			$amount_units,
			$recipient,
			$operator,
			rest_url( Webhook::ROUTE_NAMESPACE . Webhook::ROUTE_PATH ),
			$hook_value
		);
		if ( null === $payload ) {
			return $this->fail( __( 'Payment gateway is not configured safely.', 'chilly-sweeproute' ) );
		}
		$response = wp_safe_remote_post(
			$endpoint,
			array(
				'timeout'     => 15,
				'redirection' => 0,
				'headers'     => array(
					'Content-Type'    => 'application/json',
					'Authorization'   => 'Bearer ' . $bearer_value,
					'Idempotency-Key' => 'chilly-sweeproute-order-' . $order->get_id(),
				),
				'body'        => wp_json_encode( $payload ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $this->fail( __( 'Unable to reach SweepRoute. No payment was taken.', 'chilly-sweeproute' ) );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( $status < 200 || $status >= 300 || ! is_array( $body ) ) {
			return $this->fail( __( 'SweepRoute invoice creation failed. No payment was taken.', 'chilly-sweeproute' ) );
		}
		$deposit = SweepRouteCore::validate_invoice_response( $body, $order->get_id(), $amount_units, $recipient, $operator );
		if ( null === $deposit ) {
			return $this->fail( __( 'SweepRoute invoice did not match this order. No payment was taken.', 'chilly-sweeproute' ) );
		}
		// Race guard: the remote call above can take seconds, during
		// which the signed webhook may complete the order or the
		// order may be cancelled. Serialise against our webhook with
		// the per-order advisory lock, bust every order/settings
		// cache, re-run every guard on the database-fresh order, then
		// move to on-hold with one atomic database compare-and-swap
		// conditioned on unpaid/payable. Status is never written
		// back from a stale order object, so a paid or cancelled
		// order can never be forced back to on-hold.
		if ( ! chilly_sweeproute_lock_order( $order->get_id() ) ) {
			return $this->fail( __( 'This order is being updated. Check the order status before paying.', 'chilly-sweeproute' ) );
		}
		try {
			if ( ! chilly_sweeproute_on_test2() ) {
				return $this->fail( __( 'This payment gateway runs on the test2 test merchant only. No payment was taken.', 'chilly-sweeproute' ) );
			}
			chilly_sweeproute_bust_settings_cache();
			$this->init_settings();
			$this->enabled = (string) $this->get_option( 'enabled', 'no' );
			if ( 'yes' !== $this->enabled ) {
				return $this->fail( __( 'This payment gateway is disabled. No payment was taken.', 'chilly-sweeproute' ) );
			}
			$fresh = chilly_sweeproute_fresh_order( $order->get_id() );
			if ( null === $fresh ) {
				return $this->fail( __( 'Order not found.', 'chilly-sweeproute' ) );
			}
			$fresh_state = SweepRouteCore::process_payment_verdict(
				$fresh->needs_payment(),
				$fresh->is_paid(),
				null !== $fresh->get_date_paid(),
				$fresh->get_status(),
				$fresh->get_payment_method(),
				(string) $fresh->get_meta( '_chilly_sweeproute_invoice_id' )
			);
			$fresh_units   = SweepRouteCore::to_smallest_units( $fresh->get_total() );
			$fresh_binding = SweepRouteCore::retry_binding_verdict(
				(string) $fresh->get_meta( '_chilly_sweeproute_invoice_id' ),
				(string) $fresh->get_meta( '_chilly_sweeproute_expected_units' ),
				(string) $fresh->get_meta( '_chilly_sweeproute_deposit_address' ),
				(string) $fresh->get_meta( '_chilly_sweeproute_recipient' ),
				(string) $body['id'],
				$amount_units,
				$deposit,
				$recipient
			);
			$reload_binding = SweepRouteCore::reload_binding_verdict(
				$pre_invoice,
				$pre_expected,
				$pre_deposit,
				$pre_recipient,
				(string) $fresh->get_meta( '_chilly_sweeproute_invoice_id' ),
				(string) $fresh->get_meta( '_chilly_sweeproute_expected_units' ),
				(string) $fresh->get_meta( '_chilly_sweeproute_deposit_address' ),
				(string) $fresh->get_meta( '_chilly_sweeproute_recipient' ),
				(string) $body['id'],
				$amount_units,
				$deposit,
				$recipient
			);
			if ( 'ok' !== $fresh_state
				|| SweepRouteCore::GATEWAY_ID !== $fresh->get_payment_method()
				|| 'USD' !== $fresh->get_currency()
				|| null === $fresh_units
				|| ! hash_equals( $amount_units, $fresh_units )
				|| 'ok' !== $fresh_binding
				|| 'ok' !== $reload_binding
			) {
				return $this->fail( __( 'This order changed while the invoice was created, so nothing was changed. Check the order status before paying.', 'chilly-sweeproute' ) );
			}
			$cas = chilly_sweeproute_cas_order_on_hold(
				$fresh->get_id(),
				$fresh->get_total(),
				$pre_invoice,
				$pre_expected,
				'' !== $pre_invoice ? (string) SweepRouteCore::CHAIN_ID : ''
			);
			if ( ! $cas ) {
				return $this->fail( __( 'This order changed while the invoice was created, so nothing was changed. Check the order status before paying.', 'chilly-sweeproute' ) );
			}
			// Reload after the CAS and write meta only (save_meta_data
			// never writes status), so nothing here can overwrite a
			// status another actor set after the CAS.
			$bound = chilly_sweeproute_fresh_order( $fresh->get_id() );
			if ( null === $bound
				|| 'on-hold' !== $bound->get_status()
				|| $bound->is_paid()
				|| null !== $bound->get_date_paid()
				|| SweepRouteCore::GATEWAY_ID !== $bound->get_payment_method()
			) {
				return $this->fail( __( 'This order changed while the invoice was created, so nothing was changed. Check the order status before paying.', 'chilly-sweeproute' ) );
			}
			$bound->update_meta_data( '_chilly_sweeproute_invoice_id', (string) $body['id'] );
			$bound->update_meta_data( '_chilly_sweeproute_deposit_address', $deposit );
			$bound->update_meta_data( '_chilly_sweeproute_expected_units', $amount_units );
			$bound->update_meta_data( '_chilly_sweeproute_recipient', $recipient );
			$bound->update_meta_data( '_chilly_sweeproute_chain_id', (string) SweepRouteCore::CHAIN_ID );
			$fee_terms = SweepRouteCore::fee_terms( $body );
			if ( null !== $fee_terms ) {
				$bound->update_meta_data( '_chilly_sweeproute_fee_terms', $fee_terms );
			}
			$bound->save_meta_data();
			$bound->add_order_note( __( 'Awaiting SweepRoute test USDC payment.', 'chilly-sweeproute' ) );
			$woo = WC();
			if ( null !== $woo && null !== $woo->cart ) {
				$woo->cart->empty_cart();
			}
			return array(
				'result'   => 'success',
				'redirect' => $this->get_return_url( $bound ),
			);
		} finally {
			chilly_sweeproute_unlock_order( $order->get_id() );
		}
	}

	/**
	 * Deposit instructions on the order-received (thank-you) page,
	 * which process_payment redirects to. Shown
	 * only while unpaid; the order is not complete until the signed
	 * webhook confirms exact payment.
	 *
	 * @param int $order_id WooCommerce order id.
	 */
	public function payment_instructions( $order_id ): void {
		if ( ! chilly_sweeproute_on_test2() ) {
			return;
		}
		$order = chilly_sweeproute_fresh_order( (int) $order_id );
		if ( null === $order || $order->is_paid()
			|| null !== $order->get_date_paid()
			|| SweepRouteCore::GATEWAY_ID !== $order->get_payment_method()
			|| ! in_array( $order->get_status(), SweepRouteCore::PAYABLE_STATUSES, true )
		) {
			return;
		}
		$deposit = (string) $order->get_meta( '_chilly_sweeproute_deposit_address' );
		$units   = (string) $order->get_meta( '_chilly_sweeproute_expected_units' );
		if ( '' === $deposit || '' === $units ) {
			return;
		}
		$padded = str_pad( $units, 7, '0', STR_PAD_LEFT );
		$amount = rtrim( rtrim( substr( $padded, 0, -6 ) . '.' . substr( $padded, -6 ), '0' ), '.' );
		echo '<section class="chilly-sweeproute-instructions">';
		echo '<h2>' . esc_html__( 'Pay with test USDC', 'chilly-sweeproute' ) . '</h2>';
		echo '<p>' . esc_html__( 'Send exactly this amount. The order completes only after SweepRoute confirms payment by signed webhook.', 'chilly-sweeproute' ) . '</p>';
		echo '<ul>';
		echo '<li>' . esc_html__( 'Amount:', 'chilly-sweeproute' ) . ' <strong>' . esc_html( $amount ) . ' USDC</strong></li>';
		echo '<li>' . esc_html__( 'Network:', 'chilly-sweeproute' ) . ' <strong>Base Sepolia (chain 84532, testnet)</strong></li>';
		echo '<li>' . esc_html__( 'Deposit address:', 'chilly-sweeproute' ) . ' <code>' . esc_html( $deposit ) . '</code></li>';
		echo '</ul></section>';
	}

	/** @return array<string,string> */
	private function fail( string $message ): array {
		wc_add_notice( $message, 'error' );
		return array( 'result' => 'failure' );
	}
}
