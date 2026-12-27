<?php
/**
 * Story 160 signed webhook: payment.complete completes an order once.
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
		if ( ! chilly_sweeproute_module_enabled( 'webhook' ) ) {
			return; // Story 162: webhook module off, no route exists.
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
		// Kill-switch decision, intended: the gateway enabled
		// flag is deliberately NOT checked here. Disabling the
		// gateway stops new checkout, process_payment and
		// deposit instructions, but a signed payment.complete
		// for an invoice the customer already paid must still
		// complete the order; stranding paid funds behind the
		// kill switch would be the worse failure. Every other
		// guard below still applies in full.
		// Story 162 drain mode is the same decision at module
		// level: the gateway module flag is not checked here
		// either, so webhook on and gateway off still completes
		// an already-paid order. The webhook module flag itself
		// is checked below: with it off, no completion endpoint
		// exists at all.
		if ( ! chilly_sweeproute_on_test2()
			|| ! chilly_sweeproute_module_enabled( 'webhook' )
		) {
			return self::reject( 'wrong_host', 404 ); // Test2 only.
		}
		$hook_value    = chilly_sweeproute_constant( 'CHILLY_SWEEPROUTE_WEBHOOK_SECRET' );
		$api_key_value = chilly_sweeproute_constant( 'CHILLY_SWEEPROUTE_API_TOKEN' );
		if ( ! SweepRouteCore::is_valid_secret_pair( $api_key_value, $hook_value ) ) {
			return self::reject( 'webhook_secret_missing', 500 );
		}
		$content_length = $request->get_header( 'content-length' );
		if ( is_string( $content_length )
			&& 1 === preg_match( '/^\d+$/', trim( $content_length ) )
			&& (int) trim( $content_length ) > SweepRouteCore::MAX_WEBHOOK_BODY_BYTES
		) {
			return self::reject( 'body_too_large', 413 );
		}
		$raw_body = (string) $request->get_body();
		if ( strlen( $raw_body ) > SweepRouteCore::MAX_WEBHOOK_BODY_BYTES ) {
			return self::reject( 'body_too_large', 413 );
		}
		$signature = (string) $request->get_header( 'x-sweeproute-signature' );
		if ( ! SweepRouteCore::verify_signature( $signature, $raw_body, $hook_value, time() ) ) {
			return self::reject( 'invalid_signature', 401 );
		}
		$data = json_decode( $raw_body, true );
		if ( ! is_array( $data ) ) {
			return self::reject( 'invalid_json', 400 );
		}
		// Inform-only node events (sweep.*, payment.expired) share
		// this route and carry no paymentId. Signature is already
		// verified above; ack a known one 200 ignored so the node
		// stops retrying. It never looks up or completes an order.
		// Unknown events stay refused 400, fail closed.
		if ( SweepRouteCore::EVENT_COMPLETE !== ( $data['event'] ?? null ) ) {
			$ack = SweepRouteCore::classify_ack_event(
				$data,
				(string) $request->get_header( 'x-sweeproute-event-id' )
			);
			if ( 'ack' !== $ack ) {
				return self::reject( $ack, 400 );
			}
			return new \WP_REST_Response(
				array(
					'status' => 'ignored',
					'event'  => $data['event'],
				),
				200
			);
		}
		if ( ! is_string( $data['paymentId'] ?? null ) ) {
			return self::reject( 'invalid_json', 400 );
		}
		// Canonical lowercase invoice id everywhere below: lookup,
		// reservation, claim key, comparisons, transaction id.
		$invoice_id = SweepRouteCore::canonical_invoice_id( $data['paymentId'] );
		if ( '' === $invoice_id ) {
			return self::reject( 'unknown_invoice', 404 );
		}
		$found = self::find_order( $invoice_id );
		if ( null === $found ) {
			return self::reject( 'unknown_invoice', 404 );
		}
		// Reload from the database, never object cache, and re-bind
		// to the invoice meta actually stored right now.
		$order = chilly_sweeproute_fresh_order( $found->get_id() );
		if ( null === $order
			|| ! SweepRouteCore::invoice_id_equals( (string) $order->get_meta( '_chilly_sweeproute_invoice_id' ), $invoice_id )
		) {
			return self::reject( 'unknown_invoice', 404 );
		}
		// Reservation ownership before any duplicate answer or
		// claim: the same invoice meta on a second order (copied
		// meta, concurrent binding loser, stale claim) must never
		// complete that order, and a paid second order must not
		// read duplicate and hide the second payment.
		$deposit = (string) $order->get_meta( '_chilly_sweeproute_deposit_address' );
		if ( ! chilly_sweeproute_invoice_deposit_reserved_for( $invoice_id, $deposit, $order->get_id() ) ) {
			self::note_rejection_once( $order, 'invoice_reservation_mismatch' );
			return self::reject( 'invoice_reservation_mismatch', 400 );
		}
		$expected = (string) $order->get_meta( '_chilly_sweeproute_expected_units' );
		$verdict  = SweepRouteCore::classify_webhook( $data, $invoice_id, $expected, (string) $request->get_header( 'x-sweeproute-event-id' ) );
		if ( 'ok' !== $verdict ) {
			self::note_rejection_once( $order, $verdict );
			return self::reject( $verdict, 400 );
		}
		$claim = 'chilly_sr_evt_' . hash( 'sha256', SweepRouteCore::EVENT_COMPLETE . ':' . $invoice_id );
		// Raw claim row straight from the database. A corrupted
		// non-string claim is a serialized string here, so the stale
		// takeover compare-and-swap below can always match and
		// replace it instead of sticking forever.
		$held_raw = self::claim_raw( $claim );
		// Duplicate semantics, regardless of any claim: only an
		// order paid with this invoice as its transaction id is a
		// duplicate (200, stop retries). Paid by another route is
		// manual review (400), never duplicate: answering duplicate
		// would hide a second payment for the same order. This
		// runs before the expiry guard, so a retry arriving after
		// the payment window still reads duplicate for an order
		// this invoice actually paid.
		$paid_state = self::paid_state( $order->get_id(), $invoice_id );
		if ( 'paid_invoice' === $paid_state ) {
			return self::duplicate_response();
		}
		if ( 'paid_other' === $paid_state ) {
			self::note_rejection_once( $order, 'paid_other_route_manual_review' );
			return self::reject( 'paid_other_route_manual_review', 400 );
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
			$verdict  = SweepRouteCore::invoice_id_equals( (string) $order->get_meta( '_chilly_sweeproute_invoice_id' ), $invoice_id )
				? SweepRouteCore::classify_webhook( $data, $invoice_id, $expected, (string) $request->get_header( 'x-sweeproute-event-id' ) )
				: 'unknown_invoice';
			$guard    = 'ok' === $verdict ? self::order_guard( $order, $expected ) : $verdict;
			if ( 'ok' !== $guard ) {
				$paid_state = self::paid_state( $order->get_id(), $invoice_id );
				if ( 'paid_invoice' === $paid_state ) {
					return self::duplicate_response(); // Claim kept.
				}
				self::release_claim( $claim, $claim_value );
				if ( 'paid_other' === $paid_state ) {
					self::note_rejection_once( $order, 'paid_other_route_manual_review' );
					return self::reject( 'paid_other_route_manual_review', 400 );
				}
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
			// Bind every written meta key by its read-back value:
			// exactly one row each for invoice, deposit, expected,
			// recipient, chain, fee terms, split, creation and
			// expiry. Any duplicate row fails the gate here,
			// before completion, instead of hiding behind the
			// one matching row get_meta returned.
			// Webhook CAS is payable-only: a failed order is
			// terminal and never resurrected by a webhook.
			$cas = chilly_sweeproute_cas_order_on_hold_result(
				$order->get_id(),
				$order->get_total(),
				chilly_sweeproute_order_bound_meta( $order ),
				array( 'pending', 'on-hold' )
			);
			if ( 'error' === $cas ) {
				// Deadlock / lock timeout / database error is
				// transient, not a state verdict: release the
				// exact claim and answer retryable 503 so the
				// sender redelivers, never a terminal 400 that
				// strands a paid order.
				self::release_claim( $claim, $claim_value );
				return self::reject( 'completion_transient', 503 );
			}
			if ( 'ok' !== $cas ) {
				$paid_state = self::paid_state( $order->get_id(), $invoice_id );
				if ( 'paid_invoice' === $paid_state ) {
					return self::duplicate_response(); // Claim kept.
				}
				self::release_claim( $claim, $claim_value );
				if ( 'paid_other' === $paid_state ) {
					self::note_rejection_once( $order, 'paid_other_route_manual_review' );
					return self::reject( 'paid_other_route_manual_review', 400 );
				}
				self::note_rejection_once( $order, 'order_not_payable' );
				return self::reject( 'order_not_payable', 400 );
			}
			$bound = chilly_sweeproute_fresh_order( $order->get_id() );
			if ( null === $bound
				|| 'on-hold' !== $bound->get_status()
				|| $bound->is_paid()
				|| null !== $bound->get_date_paid()
				|| '' !== $bound->get_transaction_id()
				|| SweepRouteCore::GATEWAY_ID !== $bound->get_payment_method()
				|| ! SweepRouteCore::invoice_id_equals( (string) $bound->get_meta( '_chilly_sweeproute_invoice_id' ), $invoice_id )
			) {
				$paid_state = self::paid_state( $order->get_id(), $invoice_id );
				if ( 'paid_invoice' === $paid_state ) {
					return self::duplicate_response(); // Claim kept.
				}
				self::release_claim( $claim, $claim_value );
				if ( 'paid_other' === $paid_state ) {
					self::note_rejection_once( $order, 'paid_other_route_manual_review' );
					return self::reject( 'paid_other_route_manual_review', 400 );
				}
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
			// Reservation re-verified at the last moment inside the
			// order lock: a stale claim holder resuming on a second
			// order sharing this invoice cannot complete it.
			$bound_deposit = (string) $order->get_meta( '_chilly_sweeproute_deposit_address' );
			if ( ! hash_equals( $deposit, $bound_deposit )
				|| ! chilly_sweeproute_invoice_deposit_reserved_for( $invoice_id, $bound_deposit, $order->get_id() )
			) {
				self::release_claim( $claim, $claim_value );
				self::note_rejection_once( $order, 'invoice_reservation_mismatch' );
				return self::reject( 'invoice_reservation_mismatch', 400 );
			}
			// Atomic completion transition: row locks (order,
			// meta, operational) held in a transaction through the
			// final payable-only CAS, payment_complete and its
			// pre-commit reverify, so an external status, total,
			// method, transaction, date_paid or bound-meta change
			// cannot land in between, and a failed order is never
			// resurrected by this webhook. Exception-safe: the
			// finally rolls back whenever the transaction is
			// still open (any throw between begin and commit),
			// so locks never leak to connection close.
			// Side-effects decision: payment_complete hooks
			// (stock, emails) fire inside the transaction, before
			// commit. Database writes roll back on failure;
			// non-database effects such as a sent email cannot
			// be recalled. Accepted for this testnet gateway:
			// completion proof is the committed database state,
			// and a redelivery after rollback reprocesses under
			// a fresh claim instead of double-completing.
			if ( ! chilly_sweeproute_begin_completion_lock( $order->get_id() ) ) {
				self::release_claim( $claim, $claim_value );
				return self::reject( 'duplicate_in_progress', 503 );
			}
			$completion_open = true;
			try {
				$paid_state = self::paid_state( $order->get_id(), $invoice_id );
				if ( 'paid_invoice' === $paid_state ) {
					chilly_sweeproute_rollback_completion_lock();
					$completion_open = false;
					return self::duplicate_response(); // Claim kept.
				}
				$cas = 'paid_other' === $paid_state
					? 'no_match'
					: chilly_sweeproute_cas_order_on_hold_result( $order->get_id(), $order->get_total(), chilly_sweeproute_order_bound_meta( $order ), array( 'pending', 'on-hold' ) );
				if ( 'ok' !== $cas ) {
					chilly_sweeproute_rollback_completion_lock();
					$completion_open = false;
					self::release_claim( $claim, $claim_value );
					if ( 'error' === $cas ) {
						// Transient database error, not a verdict:
						// retryable 503, claim already released.
						return self::reject( 'completion_transient', 503 );
					}
					self::note_rejection_once( $order, 'paid_other_route_manual_review' );
					return self::reject( 'paid_other_route_manual_review', 400 );
				}
				try {
					$completed = $order->payment_complete( $invoice_id );
				} catch ( \Throwable ) {
					$completed = false; // Verified from the database below.
				}
				// Completion is proven from a database-fresh order
				// inside the transaction, never from the return
				// value alone, plus the pre-commit reverify under
				// the meta/operational row locks: a duplicate or
				// foreign meta, transaction or date_paid row
				// inserted during completion rolls the completion
				// back instead of being committed over.
				$paid_state = self::paid_state( $order->get_id(), $invoice_id );
				$reverified = 'paid_invoice' === $paid_state
					&& self::paid_now( $order->get_id() )
					&& chilly_sweeproute_completion_reverify(
						$order->get_id(),
						$order->get_total(),
						chilly_sweeproute_order_bound_meta( $order ),
						$invoice_id
					);
				if ( $reverified ) {
					if ( ! chilly_sweeproute_commit_completion_lock() ) {
						// Commit outcome unknown. Roll back first:
						// a no-op if the commit landed, ends the
						// transaction if it did not, so the
						// re-read below is truly outside it.
						// Proven paid reads duplicate and keeps
						// the claim; proven unpaid (or paid by
						// another route) releases the exact
						// claim so a redelivery can reprocess.
						chilly_sweeproute_rollback_completion_lock();
						$completion_open = false;
						$paid_state      = self::paid_state( $order->get_id(), $invoice_id );
						if ( 'paid_invoice' === $paid_state ) {
							return self::duplicate_response(); // Claim kept.
						}
						self::release_claim( $claim, $claim_value );
						if ( 'paid_other' === $paid_state ) {
							self::note_rejection_once( $order, 'paid_other_route_manual_review' );
							return self::reject( 'paid_other_route_manual_review', 400 );
						}
						return self::reject( 'completion_transient', 503 );
					}
					$completion_open = false;
					if ( ! $completed ) {
						return self::duplicate_response();
					}
					// Audit note once, separate from completion:
					// its failure must not turn a paid,
					// exactly-once completion into a 500.
					chilly_sweeproute_add_order_note_once(
						$order,
						'webhook_verified|' . $invoice_id,
						sprintf(
							'SweepRoute payment.complete verified once (invoice %s, %s USDC smallest units, split merchant %s / operator %s / platform %s, Base Sepolia 84532, fee terms %s). Provisioning stays dry-run.',
							$invoice_id,
							$expected,
							(string) $order->get_meta( '_chilly_sweeproute_split_merchant_units' ),
							(string) $order->get_meta( '_chilly_sweeproute_split_operator_units' ),
							(string) $order->get_meta( '_chilly_sweeproute_split_platform_units' ),
							(string) wp_json_encode( $order->get_meta( '_chilly_sweeproute_fee_terms' ) )
						)
					);
					return new \WP_REST_Response( array( 'status' => 'ok' ), 200 );
				}
				chilly_sweeproute_rollback_completion_lock();
				$completion_open = false;
				self::release_claim( $claim, $claim_value );
				if ( 'paid_other' === $paid_state ) {
					self::note_rejection_once( $order, 'paid_other_route_manual_review' );
					return self::reject( 'paid_other_route_manual_review', 400 );
				}
				self::note_rejection_once( $order, 'completion_failed' );
				return self::reject( 'completion_failed', 500 );
			} finally {
				if ( $completion_open ) {
					chilly_sweeproute_rollback_completion_lock();
				}
			}
		} finally {
			chilly_sweeproute_unlock_order( $order->get_id() );
		}
	}

	/**
	 * Database-fresh paid state for one invoice: 'paid_invoice'
	 * only when paid with this invoice as transaction id,
	 * 'paid_other' when paid any other way, else 'unpaid'.
	 * Duplicate answers require 'paid_invoice', regardless of
	 * whether a claim row exists.
	 */
	private static function paid_state( int $order_id, string $invoice_id ): string {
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
		if ( ! self::paid_now( $order_id ) ) {
			return 'unpaid';
		}
		return SweepRouteCore::invoice_id_equals( $invoice_id, $transaction_id )
			? 'paid_invoice'
			: 'paid_other';
	}

	/**
	 * True only when a database-fresh load shows a paid status AND
	 * a date_paid together. Either alone is not proof of payment:
	 * a stray date_paid on a pending order must not read paid (and
	 * hide behind duplicate), and a manual paid status with no
	 * date_paid must not either.
	 */
	private static function paid_now( int $order_id ): bool {
		$fresh = chilly_sweeproute_fresh_order( $order_id );
		return null !== $fresh && $fresh->is_paid() && null !== $fresh->get_date_paid();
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
		// Every written key must be present in the read-back, and
		// expiry must be exactly creation plus the window: the CAS
		// below binds these read-backs exactly-one, so an empty or
		// inconsistent value must fail here as manual review, not
		// bind an empty row at completion time.
		$bound_meta = chilly_sweeproute_order_bound_meta( $order );
		foreach ( $bound_meta as $bound_value ) {
			if ( '' === $bound_value ) {
				return 'bound_meta_missing';
			}
		}
		$created_meta = $bound_meta['_chilly_sweeproute_invoice_created_at'];
		if ( ! hash_equals(
			(string) ( (int) $created_meta + SweepRouteCore::EXPIRY_SECONDS ),
			$bound_meta['_chilly_sweeproute_invoice_expires_at']
		) ) {
			return 'bound_meta_missing';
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
			$order->get_transaction_id(),
			(string) $order->get_meta( '_chilly_sweeproute_chain_id' ),
			SweepRouteCore::to_smallest_units( $order->get_total() ),
			$expected
		);
	}

	/** Raw claim option value from the database, null when absent.
	 * Shared with the gateway reconciliation path so both use
	 * exactly the same claim semantics. */
	public static function claim_raw( string $claim ): ?string {
		return chilly_sweeproute_claim_raw( $claim );
	}

	/** True only while the database claim row is exactly ours. */
	public static function claim_owned_now( string $claim, string $claim_value ): bool {
		return chilly_sweeproute_claim_owned_now( $claim, $claim_value );
	}

	/** Atomically insert the claim row; false when it already exists. */
	public static function acquire_claim( string $claim, string $claim_value ): bool {
		return chilly_sweeproute_acquire_claim( $claim, $claim_value );
	}

	/** Compare-and-swap a stale claim to this attempt, exact old value. */
	public static function takeover_claim( string $claim, string $old_value, string $new_value ): bool {
		return chilly_sweeproute_takeover_claim( $claim, $old_value, $new_value );
	}

	/** Release a claim only when it still holds the exact value given. */
	public static function release_claim( string $claim, string $value ): void {
		chilly_sweeproute_release_claim( $claim, $value );
	}

	/**
	 * One rejection note per order+reason, however often the sender
	 * retries. Key is bounded: reason comes from a fixed verdict set
	 * and the invoice is already bound to this order.
	 */
	private static function note_rejection_once( \WC_Order $order, string $reason ): void {
		// Audit only, end to end: the marker row is inserted before
		// the note, so a note failure after that insert must never
		// replace the rejection response with a 500. The marker
		// also means a sender retry will not re-attempt the note;
		// the rejection itself is still returned every time.
		try {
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
				chilly_sweeproute_bust_option_cache( $key );
				chilly_sweeproute_add_order_note_quietly(
					$order,
					'SweepRoute webhook rejected (manual review, order not completed): ' . $reason
				);
			}
		} catch ( \Throwable $note_error ) {
			unset( $note_error ); // Note only: rejection still returns.
		}
	}

	private static function find_order( string $invoice_id ): ?\WC_Order {
		// Canonical lookup, plus the uppercase spelling for any
		// legacy stored meta, merged and de-duplicated by order
		// id. Fetch two per spelling: the same invoice meta on
		// two orders (either case) is a duplicate binding and
		// must fail closed as unknown, never complete whichever
		// order a limit-1 query happened to return first.
		// Duplicate rows on one order are caught by the
		// exactly-one CAS before completion.
		$canonical = SweepRouteCore::canonical_invoice_id( $invoice_id );
		if ( '' === $canonical ) {
			return null;
		}
		$by_id = array();
		foreach ( array_unique( array( $canonical, '0x' . strtoupper( substr( $canonical, 2 ) ) ) ) as $spelling ) {
			$orders = wc_get_orders(
				array(
					'limit'      => 2,
					'meta_key'   => '_chilly_sweeproute_invoice_id',
					'meta_value' => $spelling,
				)
			);
			foreach ( $orders as $candidate ) {
				if ( $candidate instanceof \WC_Order
					&& SweepRouteCore::invoice_id_equals(
						$canonical,
						(string) $candidate->get_meta( '_chilly_sweeproute_invoice_id' )
					)
				) {
					$by_id[ $candidate->get_id() ] = $candidate;
				}
			}
		}
		if ( 1 !== count( $by_id ) ) {
			return null;
		}
		$values = array_values( $by_id );
		return $values[0];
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
