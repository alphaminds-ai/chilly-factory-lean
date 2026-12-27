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
		// Also reachable later from My Account view-order while unpaid.
		add_action( 'woocommerce_view_order', array( $this, 'payment_instructions' ) );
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
				'description' => __( 'HTTPS operator invoice endpoint. Host must be on the allowlist (default operator node host; cloud hosts are refused).', 'chilly-sweeproute' ),
				'default'     => 'https://' . SweepRouteCore::DEFAULT_HOST . '/api/v1/invoices',
				'desc_tip'    => true,
			),
			'recipient'          => array(
				'title'       => __( 'Merchant recipient address', 'chilly-sweeproute' ),
				'type'        => 'text',
				'description' => __( 'Testnet merchant wallet on the operator project; must match it exactly. Evidence and binding only, never sent to the operator.', 'chilly-sweeproute' ),
				'default'     => '',
				'desc_tip'    => true,
			),
			'operator_collector' => array(
				'title'       => __( 'Operator collector address', 'chilly-sweeproute' ),
				'type'        => 'text',
				'description' => __( 'Testnet operator wallet on the operator tenant; must match it exactly. Evidence only, never sent to the operator.', 'chilly-sweeproute' ),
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
		// Story 162: gateway and operator_client modules must
		// both resolve on; a database setting can never enable
		// a module whose flag constant is absent or not true.
		if ( ! chilly_sweeproute_module_enabled( 'gateway' )
			|| ! chilly_sweeproute_module_enabled( 'operator_client' )
		) {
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
		// Story 162 defence in depth: even if this class was
		// loaded some other way, no outbound operator call and
		// no invoice binding happens unless the gateway and
		// operator_client modules both resolve on right now.
		if ( ! chilly_sweeproute_module_enabled( 'gateway' )
			|| ! chilly_sweeproute_module_enabled( 'operator_client' )
		) {
			return $this->fail( __( 'This payment gateway is disabled. No payment was taken.', 'chilly-sweeproute' ) );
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
		// operator orderId). Never force a paid/foreign order on-hold.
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
		if ( '' !== $order->get_transaction_id() ) {
			return $this->fail( __( 'This order already has a payment transaction recorded. No payment was taken; contact support for manual review.', 'chilly-sweeproute' ) );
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
		$api_key_value = chilly_sweeproute_constant( 'CHILLY_SWEEPROUTE_API_TOKEN' );
		$hook_value    = chilly_sweeproute_constant( 'CHILLY_SWEEPROUTE_WEBHOOK_SECRET' );
		if ( ! SweepRouteCore::is_valid_secret_pair( $api_key_value, $hook_value )
			|| ! SweepRouteCore::is_address( $recipient )
			|| ! SweepRouteCore::is_address( $operator )
			|| ! SweepRouteCore::validate_endpoint( $endpoint, chilly_sweeproute_allowed_hosts() ) ) {
			return $this->fail( __( 'Payment gateway is not configured safely.', 'chilly-sweeproute' ) );
		}
		$payload = SweepRouteCore::invoice_payload(
			$order->get_id(),
			$amount_units
		);
		if ( null === $payload ) {
			return $this->fail( __( 'Payment gateway is not configured safely.', 'chilly-sweeproute' ) );
		}
		// Retry spam rate limit: one remote invoice call per order
		// per minute, claimed atomically. A bound order inside the
		// window is served from its stored invoice state with no
		// API call and no new note; an unbound order inside the
		// window already has an attempt in flight. A stored exact
		// payment reconciles from stored state under its own
		// bounded reconcile claim: it never falls through to an
		// unbounded remote call on every retry.
		if ( ! chilly_sweeproute_acquire_remote_attempt( $order->get_id(), time() ) ) {
			if ( '' === $pre_invoice ) {
				return $this->fail( __( 'A payment attempt for this order is already in progress. Wait a minute, then check the order status before paying.', 'chilly-sweeproute' ) );
			}
			return $this->bound_retry_response( $order );
		}
		// Attempt time is taken before the remote call, so the
		// stored creation time (first bind) is never later than
		// invoice creation and the expiry window never extends.
		$attempt_time = (string) time();
		$response     = wp_safe_remote_post(
			$endpoint,
			array(
				'timeout'     => 15,
				'redirection' => 0,
				// Cap+1, never the cap itself: limiting at the cap
				// truncates an over-cap body into a decodable prefix.
				// One extra byte proves over-cap and is refused below.
				'limit_response_size' => SweepRouteCore::MAX_INVOICE_RESPONSE_BYTES + 1,
				'headers'     => array(
					'Content-Type'    => 'application/json',
					'X-API-Key'       => $api_key_value,
				),
				'body'        => wp_json_encode( $payload ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $this->fail( __( 'Unable to reach SweepRoute. No payment was taken.', 'chilly-sweeproute' ) );
		}
		$status   = (int) wp_remote_retrieve_response_code( $response );
		$raw_body = (string) wp_remote_retrieve_body( $response );
		if ( ! SweepRouteCore::invoice_response_size_ok(
			strlen( $raw_body ),
			wp_remote_retrieve_header( $response, 'content-length' )
		) ) {
			return $this->fail( __( 'SweepRoute invoice response was too large. No payment was taken.', 'chilly-sweeproute' ) );
		}
		$body = json_decode( $raw_body, true );
		if ( 409 === $status && '' !== $pre_invoice ) {
			// Operator orderId is unique per project: a bound retry
			// re-creating the same order gets a conflict, and the
			// stored invoice state is the truth. Serve it, never
			// mint or bind a second invoice for this order.
			return $this->bound_retry_response( $order );
		}
		if ( $status < 200 || $status >= 300 || ! is_array( $body ) ) {
			return $this->fail( __( 'SweepRoute invoice creation failed. No payment was taken.', 'chilly-sweeproute' ) );
		}
		$deposit = SweepRouteCore::validate_invoice_response( $body, $order->get_id(), $amount_units );
		if ( null === $deposit ) {
			return $this->fail( __( 'SweepRoute invoice did not match this order. No payment was taken.', 'chilly-sweeproute' ) );
		}
		// Atomic invoice-to-order reservation, before any meta is
		// saved, any deposit instruction is shown or reconciliation
		// can complete: the same invoice returned for, or copied
		// onto, a second order loses the insert-ignore race here
		// and fails closed, instead of only being stopped later by
		// the webhook duplicate lookup after the customer paid.
		$invoice_id = SweepRouteCore::canonical_invoice_id( (string) ( $body['payment']['id'] ?? '' ) );
		if ( ! chilly_sweeproute_reserve_invoice_deposit( $invoice_id, $deposit, $order->get_id() ) ) {
			chilly_sweeproute_add_order_note_once( $order, 'reservation|' . $invoice_id . '|' . strtolower( $deposit ), 'SweepRoute invoice or deposit address is reserved for a different order; manual review required, do not pay this invoice.' );
			return $this->fail( __( 'Payment needs manual review. Do not pay this invoice; contact support.', 'chilly-sweeproute' ) );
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
				$invoice_id,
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
				$invoice_id,
				$amount_units,
				$deposit,
				$recipient
			);
			if ( 'ok' !== $fresh_state
				|| '' !== $fresh->get_transaction_id()
				|| SweepRouteCore::GATEWAY_ID !== $fresh->get_payment_method()
				|| 'USD' !== $fresh->get_currency()
				|| null === $fresh_units
				|| ! hash_equals( $amount_units, $fresh_units )
				|| 'ok' !== $fresh_binding
				|| 'ok' !== $reload_binding
			) {
				return $this->fail( __( 'This order changed while the invoice was created, so nothing was changed. Check the order status before paying.', 'chilly-sweeproute' ) );
			}
			// Fee terms and split are settled before the CAS, so
			// every meta key written below can be bound by it.
			$fee_terms = SweepRouteCore::fee_terms( $body );
			$split     = SweepRouteCore::split_quote( $body, $amount_units );
			if ( null === $fee_terms || null === $split ) {
				return $this->fail( __( 'SweepRoute fee terms did not match this order. No payment was taken.', 'chilly-sweeproute' ) );
			}
			$invoice_status  = (string) ( $body['payment']['status'] ?? '' );
			$received_units  = (string) ( $body['payment']['receivedAmount'] ?? '' );
			$payment_verdict = SweepRouteCore::invoice_payment_verdict(
				$invoice_status,
				$received_units,
				$amount_units
			);
			if ( 'manual_review' === $payment_verdict ) {
				chilly_sweeproute_add_order_note_once( $fresh, 'manual_inconsistent|' . $invoice_id . '|' . $invoice_status . '|' . $received_units, 'SweepRoute invoice state inconsistent with received amount; manual review required, do not pay again.' );
				return $this->fail( __( 'Payment needs manual review. Do not pay again; contact support.', 'chilly-sweeproute' ) );
			}
			// Bind every written meta key in the CAS. First bind
			// (no stored invoice): zero rows for every key, so a
			// pre-existing duplicate invoice/expected/chain/
			// deposit/recipient/created/split row can never be
			// bound over and then fail the webhook CAS after the
			// customer paid. Retry or concurrent identical bind:
			// exactly one row per key, holding the read-back
			// value, and each read-back must equal this invoice.
			$fresh_meta = chilly_sweeproute_order_bound_meta( $fresh );
			if ( '' === $fresh_meta['_chilly_sweeproute_invoice_id'] ) {
				// An invoice already holding funds with no stored
				// creation time was created in an earlier unbound
				// attempt at an unknown time: never start a fresh
				// window now, and store no creation time.
				if ( 'manual_no_creation_time' === SweepRouteCore::creation_time_verdict(
					'',
					$received_units
				) ) {
					chilly_sweeproute_add_order_note_once( $fresh, 'manual_no_creation|' . $invoice_id, 'SweepRoute invoice already holds funds with no stored creation time; manual review required, do not pay again.' );
					return $this->fail( __( 'Payment needs manual review. Do not pay again; contact support.', 'chilly-sweeproute' ) );
				}
				$cas_bound = array_fill_keys( chilly_sweeproute_bound_meta_keys(), null );
			} else {
				$created_stored = $fresh_meta['_chilly_sweeproute_invoice_created_at'];
				if ( ! SweepRouteCore::invoice_id_equals( $invoice_id, $fresh_meta['_chilly_sweeproute_invoice_id'] )
					|| 0 !== strcasecmp( $deposit, $fresh_meta['_chilly_sweeproute_deposit_address'] )
					|| ! hash_equals( $amount_units, $fresh_meta['_chilly_sweeproute_expected_units'] )
					|| 0 !== strcasecmp( $recipient, $fresh_meta['_chilly_sweeproute_recipient'] )
					|| ! hash_equals( (string) SweepRouteCore::CHAIN_ID, $fresh_meta['_chilly_sweeproute_chain_id'] )
					|| ! hash_equals( (string) maybe_serialize( $fee_terms ), $fresh_meta['_chilly_sweeproute_fee_terms'] )
					|| ! hash_equals( $split['merchant'], $fresh_meta['_chilly_sweeproute_split_merchant_units'] )
					|| ! hash_equals( $split['operator'], $fresh_meta['_chilly_sweeproute_split_operator_units'] )
					|| ! hash_equals( $split['platform'], $fresh_meta['_chilly_sweeproute_split_platform_units'] )
					|| 1 !== preg_match( '/^[1-9]\d*$/', $created_stored )
					|| ! hash_equals( (string) ( (int) $created_stored + SweepRouteCore::EXPIRY_SECONDS ), $fresh_meta['_chilly_sweeproute_invoice_expires_at'] )
				) {
					return $this->fail( __( 'This order is already bound to a different SweepRoute invoice. No payment was taken.', 'chilly-sweeproute' ) );
				}
				$cas_bound = $fresh_meta;
			}
			// Customer retry is the only caller allowed to move a
			// failed order back to on-hold.
			$cas = chilly_sweeproute_cas_order_on_hold_result(
				$fresh->get_id(),
				$fresh->get_total(),
				$cas_bound,
				array( 'pending', 'on-hold', 'failed' )
			);
			if ( 'error' === $cas ) {
				return $this->fail( __( 'This order is being updated. Do not pay yet; check the order status in a minute.', 'chilly-sweeproute' ) );
			}
			if ( 'ok' !== $cas ) {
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
				|| '' !== $bound->get_transaction_id()
				|| SweepRouteCore::GATEWAY_ID !== $bound->get_payment_method()
			) {
				return $this->fail( __( 'This order changed while the invoice was created, so nothing was changed. Check the order status before paying.', 'chilly-sweeproute' ) );
			}
			// Creation time is set once, on first binding; a retry
			// returning the same invoice never extends the window.
			$created_meta = '' === $fresh_meta['_chilly_sweeproute_invoice_id']
				? $attempt_time
				: $fresh_meta['_chilly_sweeproute_invoice_created_at'];
			$expires_meta = (string) ( (int) $created_meta + SweepRouteCore::EXPIRY_SECONDS );
			$bound->update_meta_data( '_chilly_sweeproute_invoice_id', $invoice_id );
			$bound->update_meta_data( '_chilly_sweeproute_deposit_address', $deposit );
			$bound->update_meta_data( '_chilly_sweeproute_expected_units', $amount_units );
			$bound->update_meta_data( '_chilly_sweeproute_recipient', $recipient );
			$bound->update_meta_data( '_chilly_sweeproute_chain_id', (string) SweepRouteCore::CHAIN_ID );
			$bound->update_meta_data( '_chilly_sweeproute_fee_terms', $fee_terms );
			$bound->update_meta_data( '_chilly_sweeproute_split_merchant_units', $split['merchant'] );
			$bound->update_meta_data( '_chilly_sweeproute_split_operator_units', $split['operator'] );
			$bound->update_meta_data( '_chilly_sweeproute_split_platform_units', $split['platform'] );
			$bound->update_meta_data( '_chilly_sweeproute_invoice_created_at', $created_meta );
			$bound->update_meta_data( '_chilly_sweeproute_invoice_expires_at', $expires_meta );
			// Last authenticated invoice state, so a later visit to
			// the instructions page can warn instead of re-prompting
			// the full amount for an invoice already holding funds.
			$bound->update_meta_data( '_chilly_sweeproute_invoice_status', $invoice_status );
			$bound->update_meta_data( '_chilly_sweeproute_received_units', $received_units );
			$bound->save_meta_data();
			// Post-save proof, still under the lock: exactly one
			// row per written key holding exactly the written
			// value. A duplicate inserted around the save fails
			// here, before any redirect tells the customer to pay
			// or reconciliation completes the order.
			$written_meta = array(
				'_chilly_sweeproute_invoice_id'             => $invoice_id,
				'_chilly_sweeproute_deposit_address'        => $deposit,
				'_chilly_sweeproute_expected_units'         => $amount_units,
				'_chilly_sweeproute_recipient'              => $recipient,
				'_chilly_sweeproute_chain_id'               => (string) SweepRouteCore::CHAIN_ID,
				'_chilly_sweeproute_fee_terms'              => (string) maybe_serialize( $fee_terms ),
				'_chilly_sweeproute_split_merchant_units'   => $split['merchant'],
				'_chilly_sweeproute_split_operator_units'   => $split['operator'],
				'_chilly_sweeproute_split_platform_units'   => $split['platform'],
				'_chilly_sweeproute_invoice_created_at'     => $created_meta,
				'_chilly_sweeproute_invoice_expires_at'     => $expires_meta,
				'_chilly_sweeproute_invoice_status'         => $invoice_status,
				'_chilly_sweeproute_received_units'         => $received_units,
			);
			$cas = chilly_sweeproute_cas_order_on_hold_result( $bound->get_id(), $bound->get_total(), $written_meta, array( 'pending', 'on-hold', 'failed' ) );
			if ( 'error' === $cas ) {
				return $this->fail( __( 'This order is being updated. Do not pay yet; check the order status in a minute.', 'chilly-sweeproute' ) );
			}
			if ( 'ok' !== $cas ) {
				return $this->fail( __( 'This order changed while the invoice was created. Do not pay this invoice; contact support for manual review.', 'chilly-sweeproute' ) );
			}
			if ( 'paid_exact' === $payment_verdict ) {
				// Reconciliation: the authenticated invoice response
				// already proves exact receipt (validated above),
				// e.g. the webhook was missed. Complete through the
				// same exactly-once claim the webhook uses.
				return $this->reconcile_paid_invoice( $bound, $invoice_id, $amount_units, $split, $created_meta );
			}
			if ( 'awaiting' !== $payment_verdict ) {
				// Confirming (partial, exact or over): funds are
				// already received, so never re-show the full
				// amount or tell the customer to pay again. Only
				// an exact payment inside the window completes by
				// confirmation; partial, over and late payments
				// fail closed for manual review.
				chilly_sweeproute_add_order_note_once(
					$bound,
					'confirming|' . $invoice_id . '|' . $payment_verdict,
					sprintf(
						'SweepRoute invoice confirming (%s, received %s of %s smallest units); customer told not to pay again.',
						$payment_verdict,
						$received_units,
						$amount_units
					)
				);
				if ( 'confirming_exact' === $payment_verdict
					&& 'ok' === SweepRouteCore::expiry_verdict( $created_meta, time() )
				) {
					return $this->fail( __( 'Payment detected and confirming. Do not pay again; the order completes once SweepRoute confirms.', 'chilly-sweeproute' ) );
				}
				if ( 'confirming_partial' === $payment_verdict ) {
					return $this->fail( __( 'Partial payment detected. Do not pay again; contact support for manual review.', 'chilly-sweeproute' ) );
				}
				if ( 'confirming_over' === $payment_verdict ) {
					return $this->fail( __( 'Payment detected for more than the order amount. Do not pay again; contact support for manual review.', 'chilly-sweeproute' ) );
				}
				return $this->fail( __( 'Payment detected. Do not pay again; contact support for manual review.', 'chilly-sweeproute' ) );
			}
			if ( 'ok' !== SweepRouteCore::expiry_verdict( $created_meta, time() ) ) {
				return $this->fail( __( 'The payment window for this order has expired. Do not pay this invoice; place a new order or contact support for manual review.', 'chilly-sweeproute' ) );
			}
			// Audit note only, after save and post-save proof: its
			// failure must not strand a bound order behind a 500
			// instead of the redirect to payment instructions.
			chilly_sweeproute_add_order_note_once(
				$bound,
				'awaiting|' . $invoice_id,
				sprintf(
					'Awaiting SweepRoute test USDC payment (invoice %s, %s smallest units, expected split merchant %s / operator %s / platform %s, expires %s UTC).',
					$invoice_id,
					$amount_units,
					$split['merchant'],
					$split['operator'],
					$split['platform'],
					gmdate( 'Y-m-d H:i:s', (int) $created_meta + SweepRouteCore::EXPIRY_SECONDS )
				)
			);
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
	 * Stored-state answer for a rate-limited bound retry, with no
	 * remote call and no new note. Always returns a response: a
	 * stored exact payment reconciles from the stored authenticated
	 * state under a bounded reconcile claim (one attempt per
	 * minute), never by falling through to the remote invoice
	 * call on every retry.
	 *
	 * @return array<string,string>
	 */
	private function bound_retry_response( \WC_Order $order ): array {
		$invoice_id = SweepRouteCore::canonical_invoice_id( (string) $order->get_meta( '_chilly_sweeproute_invoice_id' ) );
		$deposit    = (string) $order->get_meta( '_chilly_sweeproute_deposit_address' );
		if ( '' === $invoice_id
			|| ! chilly_sweeproute_invoice_deposit_reserved_for( $invoice_id, $deposit, $order->get_id() )
		) {
			return $this->fail( __( 'Payment needs manual review. Do not pay this invoice; contact support.', 'chilly-sweeproute' ) );
		}
		$expected = (string) $order->get_meta( '_chilly_sweeproute_expected_units' );
		$created  = (string) $order->get_meta( '_chilly_sweeproute_invoice_created_at' );
		$status   = (string) $order->get_meta( '_chilly_sweeproute_invoice_status' );
		$received = (string) $order->get_meta( '_chilly_sweeproute_received_units' );
		$verdict  = '' === $status && '' === $received
			? 'awaiting'
			: SweepRouteCore::invoice_payment_verdict( $status, $received, $expected );
		if ( 'paid_exact' === $verdict ) {
			return $this->reconcile_stored_paid_exact( $order, $invoice_id, $expected, $created );
		}
		if ( 'awaiting' === $verdict
			&& 'ok' === SweepRouteCore::expiry_verdict( $created, time() )
		) {
			$woo = WC();
			if ( null !== $woo && null !== $woo->cart ) {
				$woo->cart->empty_cart();
			}
			return array(
				'result'   => 'success',
				'redirect' => $this->get_return_url( $order ),
			);
		}
		if ( 'confirming_exact' === $verdict
			&& 'ok' === SweepRouteCore::expiry_verdict( $created, time() )
		) {
			return $this->fail( __( 'Payment detected and confirming. Do not pay again; the order completes once SweepRoute confirms.', 'chilly-sweeproute' ) );
		}
		if ( 'awaiting' === $verdict ) {
			return $this->fail( __( 'The payment window for this order has expired. Do not pay this invoice; place a new order or contact support for manual review.', 'chilly-sweeproute' ) );
		}
		return $this->fail( __( 'Payment needs manual review. Do not pay again; contact support.', 'chilly-sweeproute' ) );
	}

	/**
	 * Reconcile a stored paid-exact bound order without any remote
	 * call. Consumes the bounded reconcile claim first, then runs
	 * the same locked reconciliation as the remote path from the
	 * stored split evidence. A retry inside the bound, or with
	 * incomplete stored evidence, fails closed with no remote
	 * call and no new note.
	 *
	 * @return array<string,string>
	 */
	private function reconcile_stored_paid_exact( \WC_Order $order, string $invoice_id, string $expected, string $created ): array {
		if ( ! chilly_sweeproute_acquire_reconcile_attempt( $order->get_id(), $invoice_id, time() ) ) {
			return $this->fail( __( 'Payment confirmation is already in progress. Do not pay again; check the order status in a minute.', 'chilly-sweeproute' ) );
		}
		$split = array(
			'merchant' => (string) $order->get_meta( '_chilly_sweeproute_split_merchant_units' ),
			'operator' => (string) $order->get_meta( '_chilly_sweeproute_split_operator_units' ),
			'platform' => (string) $order->get_meta( '_chilly_sweeproute_split_platform_units' ),
		);
		if ( ! SweepRouteCore::split_sum_matches( $split['merchant'], $split['operator'], $split['platform'], $expected ) ) {
			return $this->fail( __( 'Payment needs manual review. Do not pay again; contact support.', 'chilly-sweeproute' ) );
		}
		if ( ! chilly_sweeproute_lock_order( $order->get_id() ) ) {
			return $this->fail( __( 'Payment confirmation is already in progress. Do not pay again.', 'chilly-sweeproute' ) );
		}
		try {
			$fresh = chilly_sweeproute_fresh_order( $order->get_id() );
			if ( null === $fresh
				|| ! SweepRouteCore::invoice_id_equals( $invoice_id, (string) $fresh->get_meta( '_chilly_sweeproute_invoice_id' ) )
				|| 'paid_exact' !== SweepRouteCore::invoice_payment_verdict(
					(string) $fresh->get_meta( '_chilly_sweeproute_invoice_status' ),
					(string) $fresh->get_meta( '_chilly_sweeproute_received_units' ),
					$expected
				)
			) {
				return $this->fail( __( 'Payment needs manual review. Do not pay again; contact support.', 'chilly-sweeproute' ) );
			}
			return $this->reconcile_paid_invoice( $fresh, $invoice_id, $expected, $split, $created );
		} finally {
			chilly_sweeproute_unlock_order( $order->get_id() );
		}
	}

	/**
	 * Complete an order whose invoice the operator already reports
	 * confirmed/swept at the exact amount. Same claim key and
	 * checked completion as the webhook; expired or claimed
	 * orders fail closed for manual review.
	 *
	 * @param array{merchant:string,operator:string,platform:string} $split Expected split units.
	 * @return array<string,string>
	 */
	private function reconcile_paid_invoice( \WC_Order $order, string $invoice_id, string $amount_units, array $split, string $created_meta ): array {
		$invoice_id = SweepRouteCore::canonical_invoice_id( $invoice_id );
		$deposit    = (string) $order->get_meta( '_chilly_sweeproute_deposit_address' );
		// Reservation ownership first: an invoice or deposit address
		// reserved for a different order can never complete this
		// one, however the meta got here and whatever claim exists.
		if ( '' === $invoice_id
			|| ! chilly_sweeproute_invoice_deposit_reserved_for( $invoice_id, $deposit, $order->get_id() )
		) {
			chilly_sweeproute_add_order_note_once( $order, 'reconcile_reservation|' . $invoice_id . '|' . strtolower( $deposit ), 'SweepRoute invoice or deposit address is reserved for a different order; manual review required, order not auto-completed.' );
			return $this->fail( __( 'Payment needs manual review. Do not pay again; contact support.', 'chilly-sweeproute' ) );
		}
		// Duplicate semantics first, regardless of any claim: only
		// an order paid with this invoice as its transaction id is
		// a duplicate success. Paid by another route is manual
		// review, never a success redirect hiding a second payment.
		$paid_state = $this->reconcile_paid_state( $order->get_id(), $invoice_id );
		if ( 'paid_invoice' === $paid_state ) {
			return $this->reconcile_success( $order );
		}
		if ( 'paid_other' === $paid_state ) {
			chilly_sweeproute_add_order_note_once( $order, 'reconcile_paid_other|' . $invoice_id, 'SweepRoute invoice reported paid but the order was paid by another route; manual review required, order not auto-completed.' );
			return $this->fail( __( 'Payment needs manual review. Do not pay again; contact support.', 'chilly-sweeproute' ) );
		}
		if ( 'ok' !== SweepRouteCore::expiry_verdict( $created_meta, time() ) ) {
			// Expiry note once per invoice, however often the
			// customer retries: audit only, its failure must not
			// turn this manual-review refusal into a 500.
			chilly_sweeproute_add_order_note_once( $order, 'reconcile_expired|' . $invoice_id, 'SweepRoute invoice reported paid after the payment window; manual review required, order not auto-completed.' );
			return $this->fail( __( 'Payment needs manual review. Do not pay again; contact support.', 'chilly-sweeproute' ) );
		}
		$fresh = chilly_sweeproute_fresh_order( $order->get_id() );
		if ( null === $fresh || ! $this->reconcile_guard( $fresh, $invoice_id, $amount_units, $split, $created_meta ) ) {
			return $this->fail( __( 'Payment needs manual review. Do not pay again; contact support.', 'chilly-sweeproute' ) );
		}
		// Exactly-once claim by raw database CAS, the same helpers
		// the webhook uses: never cache-based add/get/delete_option.
		// The webhook claim key carries its event id, which this
		// path cannot know, so the per-order lock held by the
		// caller plus the paid/transaction-id re-checks below are
		// what serialise reconciliation against the webhook.
		$claim       = 'chilly_sr_evt_' . hash( 'sha256', SweepRouteCore::EVENT_COMPLETE . ':' . $invoice_id );
		$claim_value = SweepRouteCore::claim_value( $order->get_id(), time(), bin2hex( random_bytes( 16 ) ) );
		$held_raw    = chilly_sweeproute_claim_raw( $claim );
		if ( null === $held_raw ) {
			if ( ! chilly_sweeproute_acquire_claim( $claim, $claim_value ) ) {
				return 'paid_invoice' === $this->reconcile_paid_state( $order->get_id(), $invoice_id )
					? $this->reconcile_success( $order )
					: $this->fail( __( 'Payment confirmation is already in progress. Do not pay again.', 'chilly-sweeproute' ) );
			}
		} elseif ( SweepRouteCore::claim_is_stale( $held_raw, time() ) ) {
			if ( ! chilly_sweeproute_takeover_claim( $claim, $held_raw, $claim_value ) ) {
				return $this->fail( __( 'Payment confirmation is already in progress. Do not pay again.', 'chilly-sweeproute' ) );
			}
		} else {
			return $this->fail( __( 'Payment confirmation is already in progress. Do not pay again.', 'chilly-sweeproute' ) );
		}
		// Ownership re-verified from the raw row, then the full
		// fresh guard and paid check re-run before completion: a
		// takeover or another-route payment since claiming must
		// never be completed over.
		if ( ! chilly_sweeproute_claim_owned_now( $claim, $claim_value ) ) {
			return $this->fail( __( 'Payment confirmation is already in progress. Do not pay again.', 'chilly-sweeproute' ) );
		}
		$paid_state = $this->reconcile_paid_state( $order->get_id(), $invoice_id );
		if ( 'paid_invoice' === $paid_state ) {
			return $this->reconcile_success( $order ); // Claim kept.
		}
		if ( 'paid_other' === $paid_state ) {
			chilly_sweeproute_release_claim( $claim, $claim_value );
			chilly_sweeproute_add_order_note_once( $order, 'reconcile_paid_other|' . $invoice_id, 'SweepRoute invoice reported paid but the order was paid by another route; manual review required, order not auto-completed.' );
			return $this->fail( __( 'Payment needs manual review. Do not pay again; contact support.', 'chilly-sweeproute' ) );
		}
		$fresh = chilly_sweeproute_fresh_order( $order->get_id() );
		$cas   = null === $fresh || ! $this->reconcile_guard( $fresh, $invoice_id, $amount_units, $split, $created_meta )
			? 'no_match'
			: chilly_sweeproute_cas_order_on_hold_result( $fresh->get_id(), $fresh->get_total(), chilly_sweeproute_order_bound_meta( $fresh ), array( 'on-hold' ) );
		if ( 'error' === $cas ) {
			// Transient database error: release the exact claim
			// for a later retry, never terminal manual review.
			chilly_sweeproute_release_claim( $claim, $claim_value );
			return $this->fail( __( 'Payment confirmation is already in progress. Do not pay again; check the order status in a minute.', 'chilly-sweeproute' ) );
		}
		if ( 'ok' !== $cas ) {
			if ( 'paid_invoice' === $this->reconcile_paid_state( $order->get_id(), $invoice_id ) ) {
				return $this->reconcile_success( $order ); // Claim kept.
			}
			chilly_sweeproute_release_claim( $claim, $claim_value );
			return $this->fail( __( 'Payment needs manual review. Do not pay again; contact support.', 'chilly-sweeproute' ) );
		}
		$bound = chilly_sweeproute_fresh_order( $order->get_id() );
		if ( null === $bound || 'on-hold' !== $bound->get_status()
			|| $bound->is_paid() || null !== $bound->get_date_paid()
			|| '' !== $bound->get_transaction_id()
		) {
			if ( 'paid_invoice' === $this->reconcile_paid_state( $order->get_id(), $invoice_id ) ) {
				return $this->reconcile_success( $order ); // Claim kept.
			}
			chilly_sweeproute_release_claim( $claim, $claim_value );
			return $this->fail( __( 'Payment needs manual review. Do not pay again; contact support.', 'chilly-sweeproute' ) );
		}
		// Ownership re-verified immediately before completion; if
		// a takeover replaced our claim we must not complete and
		// must not release the new holder's claim.
		$raw_now = chilly_sweeproute_claim_raw( $claim );
		if ( null === $raw_now || ! SweepRouteCore::claim_is_owned( $raw_now, $claim_value ) ) {
			return $this->fail( __( 'Payment confirmation is already in progress. Do not pay again.', 'chilly-sweeproute' ) );
		}
		// Reservation re-verified from the raw row at the last
		// moment, against the deposit re-read exact from the
		// fresh bound order, never the value captured at entry:
		// the captured deposit can be stale, and checking its
		// reservation while the CAS binds a different fresh
		// deposit would complete an order whose actual deposit
		// is reserved for another order or not reserved at all.
		// Any change between capture and bound re-read fails
		// closed. Release only our claim, never the reservation.
		$bound_deposit   = (string) $bound->get_meta( '_chilly_sweeproute_deposit_address' );
		$reservation_raw = chilly_sweeproute_claim_raw(
			chilly_sweeproute_invoice_reservation_key( $invoice_id )
		);
		$deposit_raw     = chilly_sweeproute_claim_raw(
			chilly_sweeproute_deposit_reservation_key( $bound_deposit )
		);
		if ( ! hash_equals( $deposit, $bound_deposit )
			|| null === $reservation_raw
			|| ! hash_equals( (string) $order->get_id(), $reservation_raw )
			|| null === $deposit_raw
			|| ! hash_equals( (string) $order->get_id(), $deposit_raw )
		) {
			chilly_sweeproute_release_claim( $claim, $claim_value );
			chilly_sweeproute_add_order_note_once( $order, 'reconcile_reservation|' . $invoice_id . '|' . strtolower( $bound_deposit ), 'SweepRoute invoice or deposit address is reserved for a different order; manual review required, order not auto-completed.' );
			return $this->fail( __( 'Payment needs manual review. Do not pay again; contact support.', 'chilly-sweeproute' ) );
		}
		// Atomic completion transition: row locks (order, meta,
		// operational) held in a transaction through the final
		// CAS, payment_complete and its pre-commit reverify, so
		// an external status, total, method, transaction,
		// date_paid or bound-meta change cannot land in between.
		// The final CAS is on-hold only: a failed order is
		// terminal here and is never resurrected by
		// reconciliation. Exception-safe: the finally rolls back
		// whenever the transaction is still open (any throw
		// between begin and commit), so locks never leak.
		// Side-effects decision: payment_complete hooks (stock,
		// emails) fire inside the transaction, before commit;
		// database writes roll back on failure, non-database
		// effects such as a sent email cannot be recalled.
		// Accepted for this testnet gateway: completion proof
		// is the committed database state, and a retry after
		// rollback reprocesses under a fresh claim.
		if ( ! chilly_sweeproute_begin_completion_lock( $order->get_id() ) ) {
			chilly_sweeproute_release_claim( $claim, $claim_value );
			return $this->fail( __( 'Payment confirmation is already in progress. Do not pay again.', 'chilly-sweeproute' ) );
		}
		$completion_open = true;
		try {
			$paid_state = $this->reconcile_paid_state( $order->get_id(), $invoice_id );
			if ( 'paid_invoice' === $paid_state ) {
				chilly_sweeproute_rollback_completion_lock();
				$completion_open = false;
				return $this->reconcile_success( $order ); // Claim kept.
			}
			$cas = 'paid_other' === $paid_state
				? 'no_match'
				: chilly_sweeproute_cas_order_on_hold_result( $bound->get_id(), $bound->get_total(), chilly_sweeproute_order_bound_meta( $bound ), array( 'on-hold' ) );
			if ( 'ok' !== $cas ) {
				chilly_sweeproute_rollback_completion_lock();
				$completion_open = false;
				chilly_sweeproute_release_claim( $claim, $claim_value );
				if ( 'error' === $cas ) {
					// Transient database error, not a verdict:
					// claim released for a later retry.
					return $this->fail( __( 'Payment confirmation is already in progress. Do not pay again; check the order status in a minute.', 'chilly-sweeproute' ) );
				}
				chilly_sweeproute_add_order_note_once( $order, 'reconcile_changed|' . $invoice_id, 'SweepRoute invoice reported paid but the order changed or was paid by another route before completion; manual review required, order not auto-completed.' );
				return $this->fail( __( 'Payment needs manual review. Do not pay again; contact support.', 'chilly-sweeproute' ) );
			}
			try {
				$completed = $bound->payment_complete( $invoice_id );
			} catch ( \Throwable ) {
				$completed = false; // Verified from the database below.
			}
			unset( $completed );
			// Success is proven from a database-fresh order inside
			// the transaction, never the return value alone, plus
			// the pre-commit reverify under the meta/operational
			// row locks: a duplicate or foreign meta, transaction
			// or date_paid row inserted during completion rolls
			// the completion back instead of being committed over.
			$paid_state = $this->reconcile_paid_state( $order->get_id(), $invoice_id );
			$reverified = 'paid_invoice' === $paid_state
				&& chilly_sweeproute_completion_reverify(
					$bound->get_id(),
					$bound->get_total(),
					chilly_sweeproute_order_bound_meta( $bound ),
					$invoice_id
				);
			if ( $reverified ) {
				if ( chilly_sweeproute_commit_completion_lock() ) {
					$completion_open = false;
					chilly_sweeproute_add_order_note_once(
						$bound,
						'reconciled|' . $invoice_id,
						sprintf(
							'SweepRoute invoice reconciled as paid once (invoice %s, %s USDC smallest units, split merchant %s / operator %s / platform %s, Base Sepolia 84532). Provisioning stays dry-run.',
							$invoice_id,
							$amount_units,
							$split['merchant'],
							$split['operator'],
							$split['platform']
						)
					);
					return $this->reconcile_success( $bound );
				}
				// Commit outcome unknown. Roll back first: a
				// no-op if the commit landed, ends the
				// transaction if it did not, so the re-read
				// below is truly outside it. Proven paid keeps
				// the claim; proven unpaid releases the exact
				// claim so a later retry can reprocess.
				chilly_sweeproute_rollback_completion_lock();
				$completion_open = false;
				if ( 'paid_invoice' === $this->reconcile_paid_state( $order->get_id(), $invoice_id ) ) {
					return $this->reconcile_success( $bound ); // Claim kept.
				}
				chilly_sweeproute_release_claim( $claim, $claim_value );
				return $this->fail( __( 'Payment confirmation is already in progress. Do not pay again; check the order status in a minute.', 'chilly-sweeproute' ) );
			}
			chilly_sweeproute_rollback_completion_lock();
			$completion_open = false;
			chilly_sweeproute_release_claim( $claim, $claim_value );
			if ( 'paid_other' === $paid_state ) {
				chilly_sweeproute_add_order_note_once( $bound, 'reconcile_paid_other|' . $invoice_id, 'SweepRoute invoice reported paid but the order was paid by another route; manual review required, order not auto-completed.' );
				return $this->fail( __( 'Payment needs manual review. Do not pay again; contact support.', 'chilly-sweeproute' ) );
			}
			return $this->fail( __( 'Payment confirmation failed. Do not pay again; contact support for manual review.', 'chilly-sweeproute' ) );
		} finally {
			if ( $completion_open ) {
				chilly_sweeproute_rollback_completion_lock();
			}
		}
	}

	/**
	 * Database-fresh paid state for one invoice: 'paid_invoice'
	 * only when paid with this invoice as transaction id,
	 * 'paid_other' when paid any other way, else 'unpaid'. Paid
	 * requires a paid status AND a date_paid together: either one
	 * alone (a stray date_paid on a pending order, a manual status
	 * change with no date) is not proof of payment.
	 */
	private function reconcile_paid_state( int $order_id, string $invoice_id ): string {
		$fresh = chilly_sweeproute_fresh_order( $order_id );
		if ( null === $fresh ) {
			return 'unpaid';
		}
		$transaction_id = $fresh->get_transaction_id();
		if ( '' !== $transaction_id
			&& ! SweepRouteCore::invoice_id_equals( $invoice_id, $transaction_id )
		) {
			return 'paid_other'; // Foreign transaction, paid or not.
		}
		if ( ! $fresh->is_paid() || null === $fresh->get_date_paid() ) {
			return 'unpaid';
		}
		return SweepRouteCore::invoice_id_equals( $invoice_id, $transaction_id )
			? 'paid_invoice'
			: 'paid_other';
	}

	/**
	 * Full fresh-state guard for reconciliation.
	 *
	 * @param array{merchant:string,operator:string,platform:string} $split Expected split units.
	 */
	private function reconcile_guard( \WC_Order $order, string $invoice_id, string $amount_units, array $split, string $created_meta ): bool {
		$meta  = chilly_sweeproute_order_bound_meta( $order );
		$units = SweepRouteCore::to_smallest_units( $order->get_total() );
		return 'on-hold' === $order->get_status()
			&& ! $order->is_paid()
			&& null === $order->get_date_paid()
			&& '' === $order->get_transaction_id()
			&& SweepRouteCore::GATEWAY_ID === $order->get_payment_method()
			&& 'USD' === $order->get_currency()
			&& null !== $units
			&& hash_equals( $amount_units, $units )
			&& SweepRouteCore::invoice_id_equals( $invoice_id, $meta['_chilly_sweeproute_invoice_id'] )
			&& '' !== $meta['_chilly_sweeproute_deposit_address']
			&& hash_equals( $amount_units, $meta['_chilly_sweeproute_expected_units'] )
			&& '' !== $meta['_chilly_sweeproute_recipient']
			&& hash_equals( (string) SweepRouteCore::CHAIN_ID, $meta['_chilly_sweeproute_chain_id'] )
			&& '' !== $meta['_chilly_sweeproute_fee_terms']
			&& hash_equals( $split['merchant'], $meta['_chilly_sweeproute_split_merchant_units'] )
			&& hash_equals( $split['operator'], $meta['_chilly_sweeproute_split_operator_units'] )
			&& hash_equals( $split['platform'], $meta['_chilly_sweeproute_split_platform_units'] )
			&& hash_equals( $created_meta, $meta['_chilly_sweeproute_invoice_created_at'] )
			&& hash_equals( (string) ( (int) $created_meta + SweepRouteCore::EXPIRY_SECONDS ), $meta['_chilly_sweeproute_invoice_expires_at'] )
			&& 'ok' === SweepRouteCore::expiry_verdict( $created_meta, time() );
	}

	/** @return array<string,string> */
	private function reconcile_success( \WC_Order $order ): array {
		$woo = WC();
		if ( null !== $woo && null !== $woo->cart ) {
			$woo->cart->empty_cart();
		}
		return array(
			'result'   => 'success',
			'redirect' => $this->get_return_url( $order ),
		);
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
		$invoice_meta  = (string) $order->get_meta( '_chilly_sweeproute_invoice_id' );
		$deposit       = (string) $order->get_meta( '_chilly_sweeproute_deposit_address' );
		$units         = (string) $order->get_meta( '_chilly_sweeproute_expected_units' );
		$created_meta  = (string) $order->get_meta( '_chilly_sweeproute_invoice_created_at' );
		$status_meta   = (string) $order->get_meta( '_chilly_sweeproute_invoice_status' );
		$received_meta = (string) $order->get_meta( '_chilly_sweeproute_received_units' );
		if ( '' === $deposit && '' === $units && '' === $created_meta
			&& '' === $status_meta && '' === $received_meta
		) {
			return; // No invoice bound yet: nothing to show or warn.
		}
		// Kill switch: settings re-read fresh from the database;
		// a disabled gateway never shows the deposit address or
		// amount again, however valid the bound invoice looks.
		// (A signed webhook for an invoice already paid still
		// completes the order: see Webhook::handle.)
		chilly_sweeproute_bust_settings_cache();
		$this->init_settings();
		$this->enabled = (string) $this->get_option( 'enabled', 'no' );
		// Story 162: a gateway or operator_client module that
		// resolves off is the same kill switch as the database
		// setting: the deposit address is never shown again.
		if ( 'yes' !== $this->enabled
			|| ! chilly_sweeproute_module_enabled( 'gateway' )
			|| ! chilly_sweeproute_module_enabled( 'operator_client' )
		) {
			echo '<section class="chilly-sweeproute-instructions">';
			echo '<h2>' . esc_html__( 'Payment gateway disabled', 'chilly-sweeproute' ) . '</h2>';
			echo '<p><strong>' . esc_html__( 'Do not pay this invoice; contact support for manual review.', 'chilly-sweeproute' ) . '</strong></p>';
			echo '</section>';
			return;
		}
		if ( '' !== $order->get_transaction_id()
			|| ! chilly_sweeproute_invoice_deposit_reserved_for( $invoice_meta, $deposit, $order->get_id() )
		) {
			// Invoice meta without this order's reservation (copied
			// or duplicate binding): warning only, the deposit
			// address and amount are never shown for it.
			echo '<section class="chilly-sweeproute-instructions">';
			echo '<h2>' . esc_html__( 'Payment needs manual review', 'chilly-sweeproute' ) . '</h2>';
			echo '<p><strong>' . esc_html__( 'Do not pay this invoice; contact support for manual review.', 'chilly-sweeproute' ) . '</strong></p>';
			echo '</section>';
			return;
		}
		$expiry_ok     = 'ok' === SweepRouteCore::expiry_verdict( $created_meta, time() );
		// Last authenticated invoice state: an invoice already
		// holding funds (confirming partial, exact or over, or
		// paid but not yet completed here) shows a warning only,
		// never the deposit address or amount again.
		$verdict = '' === $status_meta && '' === $received_meta
			? 'awaiting'
			: SweepRouteCore::invoice_payment_verdict( $status_meta, $received_meta, $units );
		if ( 'awaiting' !== $verdict ) {
			echo '<section class="chilly-sweeproute-instructions">';
			echo '<h2>' . esc_html__( 'Payment detected', 'chilly-sweeproute' ) . '</h2>';
			if ( 'confirming_exact' === $verdict && $expiry_ok ) {
				echo '<p><strong>' . esc_html__( 'Payment detected and confirming. Do not pay again; the order completes once SweepRoute confirms.', 'chilly-sweeproute' ) . '</strong></p>';
			} elseif ( 'confirming_partial' === $verdict ) {
				echo '<p><strong>' . esc_html__( 'Partial payment detected. Do not pay again; contact support for manual review.', 'chilly-sweeproute' ) . '</strong></p>';
			} elseif ( 'confirming_over' === $verdict ) {
				echo '<p><strong>' . esc_html__( 'Payment detected for more than the order amount. Do not pay again; contact support for manual review.', 'chilly-sweeproute' ) . '</strong></p>';
			} else {
				echo '<p><strong>' . esc_html__( 'Payment detected. Do not pay again; contact support for manual review.', 'chilly-sweeproute' ) . '</strong></p>';
			}
			echo '</section>';
			return;
		}
		if ( ! $expiry_ok ) {
			// Expired or missing creation time: warning only, the
			// deposit address and amount are not shown again.
			echo '<section class="chilly-sweeproute-instructions">';
			echo '<h2>' . esc_html__( 'Payment window expired', 'chilly-sweeproute' ) . '</h2>';
			echo '<p><strong>' . esc_html__( 'The payment window for this invoice has expired. Do not pay it; place a new order or contact support.', 'chilly-sweeproute' ) . '</strong></p>';
			echo '</section>';
			return;
		}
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
		echo '<li>' . esc_html__( 'Pay before:', 'chilly-sweeproute' ) . ' <strong>' . esc_html( gmdate( 'Y-m-d H:i:s', (int) $created_meta + SweepRouteCore::EXPIRY_SECONDS ) ) . ' UTC</strong></li>';
		echo '</ul></section>';
	}

	/** @return array<string,string> */
	private function fail( string $message ): array {
		wc_add_notice( $message, 'error' );
		return array( 'result' => 'failure' );
	}
}
