<?php
/**
 * Story 160 signed webhook: payment.confirmed completes an order once.
 *
 * @package ChillySweepRoute
 */

declare(strict_types=1);

namespace ChillySweepRoute;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** REST webhook handler. Every check fails closed. */
final class Webhook {

	public const ROUTE_NAMESPACE = 'chilly-sweeproute/v1';
	public const ROUTE_PATH      = '/webhook';

	public static function register_routes(): void {
		register_rest_route(
			self::ROUTE_NAMESPACE,
			self::ROUTE_PATH,
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'handle' ),
				'permission_callback' => '__return_true', // Signature is the auth.
			)
		);
	}

	public static function handle( \WP_REST_Request $request ): \WP_REST_Response {
		$hook_value = chilly_sweeproute_constant( 'CHILLY_SWEEPROUTE_WEBHOOK_SECRET' );
		if ( strlen( $hook_value ) < 16 ) {
			return self::reject( 'webhook_secret_missing', 500 );
		}
		$raw_body  = (string) $request->get_body();
		$signature = (string) $request->get_header( 'x-sweeproute-signature' );
		if ( ! SweepRouteCore::verify_signature( $signature, $raw_body, $hook_value, time() ) ) {
			return self::reject( 'invalid_signature', 401 );
		}
		$data = json_decode( $raw_body, true );
		if ( ! is_array( $data ) || ! is_string( $data['invoiceId'] ?? null ) ) {
			return self::reject( 'invalid_json', 400 );
		}
		$order = self::find_order( $data['invoiceId'] );
		if ( null === $order ) {
			return self::reject( 'unknown_invoice', 404 );
		}
		$expected = (string) $order->get_meta( '_chilly_sweeproute_expected_units' );
		$verdict  = SweepRouteCore::classify_webhook( $data, $data['invoiceId'], $expected );
		if ( 'ok' !== $verdict ) {
			self::note_rejection_once( $order, $verdict );
			return self::reject( $verdict, 400 );
		}
		// Already claimed? A paid order is a true duplicate (stop
		// retries); an unpaid one means the claim holder is still
		// working or failed after claiming, so ask for a retry
		// instead of telling the sender to give up.
		$claim = 'chilly_sr_evt_' . hash( 'sha256', (string) $data['eventId'] );
		if ( false !== get_option( $claim, false ) ) {
			return $order->is_paid()
				? new \WP_REST_Response(
					array(
						'status' => 'duplicate',
						'error'  => 'duplicate_event',
					),
					200
				)
				: self::reject( 'duplicate_in_progress', 503 );
		}
		// Bind to the order's current state BEFORE claiming: our
		// method, USD, payable status, unpaid, chain meta, and the
		// current total still equals the invoiced amount.
		$guard = SweepRouteCore::webhook_order_verdict(
			$order->get_payment_method(),
			$order->get_currency(),
			$order->get_status(),
			$order->is_paid(),
			(string) $order->get_meta( '_chilly_sweeproute_chain_id' ),
			SweepRouteCore::to_smallest_units( $order->get_total() ),
			$expected
		);
		if ( 'ok' !== $guard ) {
			self::note_rejection_once( $order, $guard );
			return self::reject( $guard, 400 );
		}
		// Atomic exactly-once claim: option_name is unique in the DB, so
		// concurrent duplicate deliveries cannot both win.
		if ( ! add_option( $claim, (string) $order->get_id(), '', false ) ) {
			return self::reject( 'duplicate_in_progress', 503 );
		}
		$completed = $order->payment_complete( $data['invoiceId'] );
		if ( ! $completed ) {
			// Release only our own claim so a sender retry can
			// reprocess; no success note, retryable error.
			if ( (string) get_option( $claim, '' ) === (string) $order->get_id() ) {
				delete_option( $claim );
			}
			self::note_rejection_once( $order, 'completion_failed' );
			return self::reject( 'completion_failed', 500 );
		}
		$order->add_order_note(
			sprintf(
				'SweepRoute payment.confirmed verified once (invoice %s, %s USDC smallest units, Base Sepolia 84532). Provisioning stays dry-run.',
				$data['invoiceId'],
				$expected
			)
		);
		$order->save();
		return new \WP_REST_Response( array( 'status' => 'ok' ), 200 );
	}

	/**
	 * One rejection note per order+reason, however often the sender
	 * retries. Key is bounded: reason comes from a fixed verdict set
	 * and the invoice is already bound to this order.
	 */
	private static function note_rejection_once( \WC_Order $order, string $reason ): void {
		$key = 'chilly_sr_rej_' . hash( 'sha256', $order->get_id() . '|' . $reason );
		if ( add_option( $key, (string) $order->get_id(), '', false ) ) {
			$order->add_order_note( 'SweepRoute webhook rejected: ' . $reason );
			$order->save();
		}
	}

	private static function find_order( string $invoice_id ): ?\WC_Order {
		$orders = wc_get_orders(
			array(
				'limit'      => 1,
				'meta_key'   => '_chilly_sweeproute_invoice_id',
				'meta_value' => $invoice_id,
			)
		);
		if ( ! isset( $orders[0] ) || ! $orders[0] instanceof \WC_Order ) {
			return null;
		}
		$stored = (string) $orders[0]->get_meta( '_chilly_sweeproute_invoice_id' );
		return hash_equals( $stored, $invoice_id ) ? $orders[0] : null;
	}

	private static function reject( string $code, int $status ): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'status' => 'rejected',
				'error'  => sanitize_key( $code ),
			),
			$status
		);
	}
}
