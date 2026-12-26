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
		if ( ! chilly_sweeproute_on_test2() ) {
			return self::reject( 'wrong_host', 404 ); // Test2 only.
		}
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
		$claim = 'chilly_sr_evt_' . hash( 'sha256', (string) $data['eventId'] );
		$held       = get_option( $claim, false );
		$held_value = is_string( $held ) ? $held : '';
		// A paid order with a claim is a true duplicate: stop retries.
		if ( false !== $held && ( $order->is_paid() || null !== $order->get_date_paid() ) ) {
			return new \WP_REST_Response(
				array(
					'status' => 'duplicate',
					'error'  => 'duplicate_event',
				),
				200
			);
		}
		// Bind to the order's current state BEFORE claiming: our
		// method, USD, payable status, unpaid (no date_paid), chain
		// meta, and the current total still equals the invoiced
		// amount. This runs even when a claim exists, so a terminal
		// state (cancelled, refunded, foreign method) is a reachable
		// 400 rejection, never a permanent 503 behind a dead claim.
		$guard = self::order_guard( $order, $expected );
		if ( 'ok' !== $guard ) {
			if ( false !== $held && SweepRouteCore::claim_is_stale( $held_value, time() ) ) {
				self::release_claim( $claim, $held_value );
			}
			self::note_rejection_once( $order, $guard );
			return self::reject( $guard, 400 );
		}
		// Atomic exactly-once claim: option_name is unique in the DB,
		// so concurrent duplicate deliveries cannot both win. The
		// value carries a timestamp and a unique per-attempt random
		// part, so only the holder can release it and a claim whose
		// holder died can be taken over once it is stale.
		$attempt     = bin2hex( random_bytes( 16 ) );
		$claim_value = SweepRouteCore::claim_value( $order->get_id(), time(), $attempt );
		if ( false === $held ) {
			if ( ! add_option( $claim, $claim_value, '', false ) ) {
				return self::reject( 'duplicate_in_progress', 503 );
			}
		} elseif ( SweepRouteCore::claim_is_stale( $held_value, time() ) ) {
			// Bounded stale takeover, compare-and-swap on the exact
			// old value so two recovering deliveries cannot both win.
			if ( ! self::takeover_claim( $claim, $held_value, $claim_value ) ) {
				return self::reject( 'duplicate_in_progress', 503 );
			}
		} else {
			// Fresh claim: the holder may still be completing.
			return self::reject( 'duplicate_in_progress', 503 );
		}
		// Re-load and re-run the full guard after claiming (and after
		// any takeover): state may have changed while claiming.
		$fresh = wc_get_order( $order->get_id() );
		if ( ! $fresh instanceof \WC_Order ) {
			self::release_claim( $claim, $claim_value );
			return self::reject( 'unknown_invoice', 404 );
		}
		$order    = $fresh;
		$expected = (string) $order->get_meta( '_chilly_sweeproute_expected_units' );
		$verdict  = SweepRouteCore::classify_webhook( $data, $data['invoiceId'], $expected );
		$guard    = 'ok' === $verdict ? self::order_guard( $order, $expected ) : $verdict;
		if ( 'ok' !== $guard ) {
			if ( $order->is_paid() || null !== $order->get_date_paid() ) {
				return new \WP_REST_Response(
					array(
						'status' => 'duplicate',
						'error'  => 'duplicate_event',
					),
					200
				);
			}
			self::release_claim( $claim, $claim_value );
			self::note_rejection_once( $order, $guard );
			return self::reject( $guard, 400 );
		}
		try {
			$completed = $order->payment_complete( $data['invoiceId'] );
			if ( $completed ) {
				$order->add_order_note(
					sprintf(
						'SweepRoute payment.confirmed verified once (invoice %s, %s USDC smallest units, Base Sepolia 84532, fee terms %s). Provisioning stays dry-run.',
						$data['invoiceId'],
						$expected,
						(string) wp_json_encode( $order->get_meta( '_chilly_sweeproute_fee_terms' ) )
					)
				);
				$order->save();
			}
		} catch ( \Throwable ) {
			// A fatal in completion must not strand the claim: release
			// it when a fresh load shows the order still unpaid, so a
			// sender retry can reprocess. If it did get paid, keep the
			// claim and the retry reads as a duplicate.
			self::release_claim_if_unpaid( $claim, $claim_value, $order->get_id() );
			self::note_rejection_once( $order, 'completion_failed' );
			return self::reject( 'completion_failed', 500 );
		}
		if ( ! $completed ) {
			self::release_claim_if_unpaid( $claim, $claim_value, $order->get_id() );
			self::note_rejection_once( $order, 'completion_failed' );
			return self::reject( 'completion_failed', 500 );
		}
		return new \WP_REST_Response( array( 'status' => 'ok' ), 200 );
	}

	/** Full current-state guard for one order. Returns 'ok' or a reason. */
	private static function order_guard( \WC_Order $order, string $expected ): string {
		return SweepRouteCore::webhook_order_verdict(
			$order->get_payment_method(),
			$order->get_currency(),
			$order->get_status(),
			$order->is_paid(),
			null !== $order->get_date_paid(),
			(string) $order->get_meta( '_chilly_sweeproute_chain_id' ),
			SweepRouteCore::to_smallest_units( $order->get_total() ),
			$expected
		);
	}

	/**
	 * Compare-and-swap a stale claim to this attempt. The UPDATE only
	 * matches the exact old value, so exactly one takeover wins.
	 */
	private static function takeover_claim( string $claim, string $old_value, string $new_value ): bool {
		global $wpdb;
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
				$new_value,
				$claim,
				$old_value
			)
		);
		if ( 1 !== (int) $updated ) {
			return false;
		}
		wp_cache_delete( $claim, 'options' );
		return true;
	}

	/** Release a claim only when it still holds the exact value given. */
	private static function release_claim( string $claim, string $value ): void {
		global $wpdb;
		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
				$claim,
				$value
			)
		);
		if ( 1 === (int) $deleted ) {
			wp_cache_delete( $claim, 'options' );
		}
	}

	/** Release our claim after a failed completion, unless now paid. */
	private static function release_claim_if_unpaid( string $claim, string $value, int $order_id ): void {
		$fresh = wc_get_order( $order_id );
		if ( $fresh instanceof \WC_Order && ( $fresh->is_paid() || null !== $fresh->get_date_paid() ) ) {
			return;
		}
		self::release_claim( $claim, $value );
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
