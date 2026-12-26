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
		if ( ! chilly_sweeproute_on_test2() ) {
			return; // Test2 only: never register on any other host.
		}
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
		$found = self::find_order( $data['invoiceId'] );
		if ( null === $found ) {
			return self::reject( 'unknown_invoice', 404 );
		}
		// Reload from the database, never object cache, and re-bind
		// to the invoice meta actually stored right now.
		$order = chilly_sweeproute_fresh_order( $found->get_id() );
		if ( null === $order
			|| ! hash_equals( (string) $order->get_meta( '_chilly_sweeproute_invoice_id' ), $data['invoiceId'] )
		) {
			return self::reject( 'unknown_invoice', 404 );
		}
		$expected = (string) $order->get_meta( '_chilly_sweeproute_expected_units' );
		$verdict  = SweepRouteCore::classify_webhook( $data, $data['invoiceId'], $expected );
		if ( 'ok' !== $verdict ) {
			self::note_rejection_once( $order, $verdict );
			return self::reject( $verdict, 400 );
		}
		$claim = 'chilly_sr_evt_' . hash( 'sha256', (string) $data['eventId'] );
		// Raw claim row straight from the database. A corrupted
		// non-string claim is a serialized string here, so the stale
		// takeover compare-and-swap below can always match and
		// replace it instead of sticking forever.
		$held_raw = self::claim_raw( $claim );
		// A paid order with a claim is a true duplicate: stop retries.
		if ( null !== $held_raw && ( $order->is_paid() || null !== $order->get_date_paid() ) ) {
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
			if ( null !== $held_raw && SweepRouteCore::claim_is_stale( $held_raw, time() ) ) {
				self::release_claim( $claim, $held_raw );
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
		if ( null === $held_raw ) {
			if ( ! self::acquire_claim( $claim, $claim_value ) ) {
				return self::reject( 'duplicate_in_progress', 503 );
			}
		} elseif ( SweepRouteCore::claim_is_stale( $held_raw, time() ) ) {
			// Bounded stale takeover, compare-and-swap on the exact
			// raw old value so two recovering deliveries cannot both
			// win, and a corrupted non-string claim can be replaced.
			if ( ! self::takeover_claim( $claim, $held_raw, $claim_value ) ) {
				return self::reject( 'duplicate_in_progress', 503 );
			}
		} else {
			// Fresh claim: the holder may still be completing.
			return self::reject( 'duplicate_in_progress', 503 );
		}
		// Serialise against process_payment and other webhook
		// deliveries for this order. A stale holder that resumes
		// after a takeover must re-verify claim ownership from the
		// database inside this lock before completing, so the two
		// holders can never both complete the order.
		if ( ! chilly_sweeproute_lock_order( $order->get_id() ) ) {
			self::release_claim( $claim, $claim_value );
			return self::reject( 'duplicate_in_progress', 503 );
		}
		try {
			// Re-load from the database (caches busted) and re-run
			// the full guard after claiming/takeover: state may have
			// changed while claiming.
			$fresh = chilly_sweeproute_fresh_order( $order->get_id() );
			if ( null === $fresh ) {
				self::release_claim( $claim, $claim_value );
				return self::reject( 'unknown_invoice', 404 );
			}
			$order    = $fresh;
			$expected = (string) $order->get_meta( '_chilly_sweeproute_expected_units' );
			$verdict  = hash_equals( (string) $order->get_meta( '_chilly_sweeproute_invoice_id' ), $data['invoiceId'] )
				? SweepRouteCore::classify_webhook( $data, $data['invoiceId'], $expected )
				: 'unknown_invoice';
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
			// Claim ownership re-verified from the database: if a
			// takeover replaced our claim while we were stalled, we
			// are no longer the holder and must not complete (and
			// must not release the new holder's claim). 503 makes
			// the sender retry; the retry reads duplicate once the
			// real holder completes, or reprocesses if it released.
			if ( ! self::claim_owned_now( $claim, $claim_value ) ) {
				return self::reject( 'duplicate_in_progress', 503 );
			}
			// Atomic database completion gate: one compare-and-swap
			// UPDATE to on-hold conditioned on unpaid/payable, our
			// method, USD, exact total and the exact invoice meta.
			// A paid/cancelled/total-changed order matches zero rows
			// and is never completed from a stale object.
			$cas = chilly_sweeproute_cas_order_on_hold(
				$order->get_id(),
				$order->get_total(),
				$data['invoiceId'],
				$expected,
				(string) SweepRouteCore::CHAIN_ID
			);
			if ( ! $cas ) {
				$reloaded = chilly_sweeproute_fresh_order( $order->get_id() );
				if ( null !== $reloaded && ( $reloaded->is_paid() || null !== $reloaded->get_date_paid() ) ) {
					return new \WP_REST_Response(
						array(
							'status' => 'duplicate',
							'error'  => 'duplicate_event',
						),
						200
					);
				}
				self::release_claim( $claim, $claim_value );
				self::note_rejection_once( $order, 'order_not_payable' );
				return self::reject( 'order_not_payable', 400 );
			}
			$bound = chilly_sweeproute_fresh_order( $order->get_id() );
			if ( null === $bound
				|| 'on-hold' !== $bound->get_status()
				|| $bound->is_paid()
				|| null !== $bound->get_date_paid()
				|| SweepRouteCore::GATEWAY_ID !== $bound->get_payment_method()
				|| ! hash_equals( (string) $bound->get_meta( '_chilly_sweeproute_invoice_id' ), $data['invoiceId'] )
			) {
				if ( null !== $bound && ( $bound->is_paid() || null !== $bound->get_date_paid() ) ) {
					return new \WP_REST_Response(
						array(
							'status' => 'duplicate',
							'error'  => 'duplicate_event',
						),
						200
					);
				}
				self::release_claim( $claim, $claim_value );
				self::note_rejection_once( $order, 'completion_failed' );
				return self::reject( 'completion_failed', 500 );
			}
			$order = $bound;
			// Ownership re-verified from the raw database row
			// immediately before payment_complete, the last moment.
			$raw_now = self::claim_raw( $claim );
			if ( null === $raw_now || ! SweepRouteCore::claim_is_owned( $raw_now, $claim_value ) ) {
				return self::reject( 'duplicate_in_progress', 503 );
			}
			$completed = false;
			try {
				$completed = $order->payment_complete( $data['invoiceId'] );
			} catch ( \Throwable ) {
				// Completion may still have landed before the throw:
				// a database-fresh paid order is a duplicate (200,
				// claim kept), never a 500 the sender retries into a
				// second completion attempt. Still unpaid: release
				// the claim so a sender retry can reprocess.
				if ( self::paid_now( $order->get_id() ) ) {
					return self::duplicate_response();
				}
				self::release_claim( $claim, $claim_value );
				self::note_rejection_once( $order, 'completion_failed' );
				return self::reject( 'completion_failed', 500 );
			}
			if ( ! $completed ) {
				if ( self::paid_now( $order->get_id() ) ) {
					return self::duplicate_response();
				}
				self::release_claim( $claim, $claim_value );
				self::note_rejection_once( $order, 'completion_failed' );
				return self::reject( 'completion_failed', 500 );
			}
			// The audit note is separate from completion: its failure
			// must not turn a paid, exactly-once completion into a
			// 500. The claim stays held, this delivery returns ok,
			// and any sender retry reads as duplicate above.
			try {
				$order->add_order_note(
					sprintf(
						'SweepRoute payment.confirmed verified once (invoice %s, %s USDC smallest units, split merchant %s / operator %s / platform %s, Base Sepolia 84532, fee terms %s). Provisioning stays dry-run.',
						$data['invoiceId'],
						$expected,
						(string) $order->get_meta( '_chilly_sweeproute_split_merchant_units' ),
						(string) $order->get_meta( '_chilly_sweeproute_split_operator_units' ),
						(string) $order->get_meta( '_chilly_sweeproute_split_platform_units' ),
						(string) wp_json_encode( $order->get_meta( '_chilly_sweeproute_fee_terms' ) )
					)
				);
			} catch ( \Throwable $note_error ) {
				// Note only: completion and claim already stand.
				unset( $note_error );
			}
			return new \WP_REST_Response( array( 'status' => 'ok' ), 200 );
		} finally {
			chilly_sweeproute_unlock_order( $order->get_id() );
		}
	}

	/** True when a database-fresh load shows the order paid. */
	private static function paid_now( int $order_id ): bool {
		$fresh = chilly_sweeproute_fresh_order( $order_id );
		return null !== $fresh && ( $fresh->is_paid() || null !== $fresh->get_date_paid() );
	}

	/** Exactly-once duplicate: stop sender retries, claim kept. */
	private static function duplicate_response(): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'status' => 'duplicate',
				'error'  => 'duplicate_event',
			),
			200
		);
	}

	/** Full current-state guard for one order. Returns 'ok' or a reason. */
	private static function order_guard( \WC_Order $order, string $expected ): string {
		$expiry = SweepRouteCore::expiry_verdict(
			(string) $order->get_meta( '_chilly_sweeproute_invoice_created_at' ),
			time()
		);
		if ( 'ok' !== $expiry ) {
			return $expiry; // Late/missing-time: manual review, no resurrection.
		}
		if ( ! SweepRouteCore::split_sum_matches(
			(string) $order->get_meta( '_chilly_sweeproute_split_merchant_units' ),
			(string) $order->get_meta( '_chilly_sweeproute_split_operator_units' ),
			(string) $order->get_meta( '_chilly_sweeproute_split_platform_units' ),
			$expected
		) ) {
			return 'split_evidence_mismatch';
		}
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

	/** Raw claim option value from the database, null when absent. */
	private static function claim_raw( string $claim ): ?string {
		global $wpdb;
		$value = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
				$claim
			)
		);
		return is_string( $value ) ? $value : null;
	}

	/** True only while the database claim row is exactly ours. */
	private static function claim_owned_now( string $claim, string $claim_value ): bool {
		$raw = self::claim_raw( $claim );
		return null !== $raw && SweepRouteCore::claim_is_owned( $raw, $claim_value );
	}

	/** Atomically insert the claim row; false when it already exists. */
	private static function acquire_claim( string $claim, string $claim_value ): bool {
		global $wpdb;
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				$claim,
				$claim_value
			)
		);
		self::bust_option_cache( $claim );
		return 1 === (int) $inserted;
	}

	/**
	 * Compare-and-swap a stale claim to this attempt. The UPDATE only
	 * matches the exact raw old value, so exactly one takeover wins
	 * and a corrupted non-string claim can always be replaced.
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
		self::bust_option_cache( $claim );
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
			self::bust_option_cache( $claim );
		}
	}

	/** Drop option caches after direct claim-row writes. */
	private static function bust_option_cache( string $claim ): void {
		wp_cache_delete( $claim, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * One rejection note per order+reason, however often the sender
	 * retries. Key is bounded: reason comes from a fixed verdict set
	 * and the invoice is already bound to this order.
	 */
	private static function note_rejection_once( \WC_Order $order, string $reason ): void {
		global $wpdb;
		$key      = 'chilly_sr_rej_' . hash( 'sha256', $order->get_id() . '|' . $reason );
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				$key,
				(string) $order->get_id()
			)
		);
		if ( 1 === (int) $inserted ) {
			self::bust_option_cache( $key );
			$order->add_order_note( 'SweepRoute webhook rejected (manual review, order not completed): ' . $reason );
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
