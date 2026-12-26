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
		$secret = chilly_sweeproute_constant( 'CHILLY_SWEEPROUTE_WEBHOOK_SECRET' );
		if ( '' === $secret ) {
			return self::reject( 'webhook_secret_missing', 500 );
		}
		$raw_body  = (string) $request->get_body();
		$signature = (string) $request->get_header( 'x-sweeproute-signature' );
		if ( ! SweepRouteCore::verify_signature( $signature, $raw_body, $secret, time() ) ) {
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
			$order->add_order_note( 'SweepRoute webhook rejected: ' . $verdict );
			return self::reject( $verdict, 400 );
		}
		// Atomic exactly-once claim: option_name is unique in the DB, so
		// concurrent duplicate deliveries cannot both win.
		$claim = 'chilly_sr_evt_' . hash( 'sha256', (string) $data['eventId'] );
		if ( ! add_option( $claim, (string) $order->get_id(), '', 'no' ) ) {
			return new \WP_REST_Response(
				array(
					'status' => 'duplicate',
					'error'  => 'duplicate_event',
				),
				200 // Already processed; stop sender retries, never re-complete.
			);
		}
		if ( ! $order->is_paid() ) {
			$order->payment_complete( $data['invoiceId'] );
			$order->add_order_note(
				sprintf(
					'SweepRoute payment.confirmed verified once (invoice %s, %s USDC smallest units, Base Sepolia 84532). Provisioning stays dry-run.',
					$data['invoiceId'],
					$expected
				)
			);
			$order->save();
		}
		return new \WP_REST_Response( array( 'status' => 'ok' ), 200 );
	}

	private static function find_order( string $invoice_id ): ?\WC_Order {
		$orders = wc_get_orders(
			array(
				'limit'      => 1,
				'meta_key'   => '_chilly_sweeproute_invoice_id', // phpcs:ignore WordPress.DB.SlowDBQuery -- bounded lookup by unique invoice meta.
				'meta_value' => $invoice_id, // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		if ( ! is_array( $orders ) || ! isset( $orders[0] ) || ! $orders[0] instanceof \WC_Order ) {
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
