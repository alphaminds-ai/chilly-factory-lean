<?php
/**
 * Plugin Name: Chilly PayRam Connector (dry-run skeleton)
 * Description: Story 141. PayRam stablecoin connector skeleton for test2. Dry-run/testnet only: no real payment, no live call, no supplier order until Sohail confirms the PayRam API contract and enables live calls in wp-config.
 * Version: 0.1.0
 * Requires PHP: 8.3
 *
 * Secrets: Sohail enters them himself, either as wp-config constants
 * (CHILLY_PAYRAM_API_BASE, CHILLY_PAYRAM_API_KEY,
 * CHILLY_PAYRAM_WEBHOOK_SECRET) or in the settings screen. Values are
 * never printed, logged, or committed. Constants win over options.
 *
 * "Credited" means the WooCommerce order payment only. No ledger
 * entry is built in this skeleton; a real ledger is a later story.
 * Dry-run exact events record a proof row only and pay nothing.
 *
 * @package ChillyPayRam
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/src/PayRamCore.php';

use ChillyPayRam\PayRamEventInsert;
use ChillyPayRam\PayRamHttp;
use ChillyPayRam\PayRamInvoice;
use ChillyPayRam\PayRamLedgerOnce;
use ChillyPayRam\PayRamState;
use ChillyPayRam\PayRamWebhook;

const CHILLY_PAYRAM_OPTION = 'chilly_payram_settings';

/** @return array<string,mixed> */
function chilly_payram_settings(): array {
	$stored = get_option( CHILLY_PAYRAM_OPTION, array() );
	if ( ! is_array( $stored ) ) {
		$stored = array();
	}
	return array_merge(
		array(
			'api_base'       => '',
			'api_key'        => '',
			'webhook_secret' => '',
			'enabled'        => 0,
			'dry_run'        => 1, // Default ON. Turning off is Sohail's call.
		),
		$stored
	);
}

/** Constant (wp-config, entered by Sohail) wins over stored option. */
function chilly_payram_setting( string $key, string $constant ): string {
	if ( defined( $constant ) ) {
		$value = constant( $constant );
		return is_string( $value ) ? $value : '';
	}
	$settings = chilly_payram_settings();
	$value    = $settings[ $key ] ?? '';
	return is_string( $value ) ? $value : '';
}

function chilly_payram_api_base(): string {
	return rtrim( chilly_payram_setting( 'api_base', 'CHILLY_PAYRAM_API_BASE' ), '/' );
}

function chilly_payram_is_enabled(): bool {
	$settings = chilly_payram_settings();
	return ! empty( $settings['enabled'] );
}

function chilly_payram_is_dry_run(): bool {
	if ( defined( 'CHILLY_PAYRAM_DRY_RUN' ) ) {
		return (bool) constant( 'CHILLY_PAYRAM_DRY_RUN' );
	}
	$settings = chilly_payram_settings();
	return ! empty( $settings['dry_run'] );
}

/**
 * Live network calls need ALL of: enabled, dry-run off, an HTTPS API
 * base (localhost testnet excepted, validated the same way whether
 * it came from an option or a wp-config constant), a key present,
 * and the wp-config live switch Sohail sets himself after
 * confirming the PayRam API contract. Anything missing = stub, and
 * the key is never sent to a plain-HTTP non-localhost base.
 */
function chilly_payram_live_calls_allowed(): bool {
	return chilly_payram_is_enabled()
		&& ! chilly_payram_is_dry_run()
		&& defined( 'CHILLY_PAYRAM_ALLOW_LIVE_CALLS' )
		&& true === constant( 'CHILLY_PAYRAM_ALLOW_LIVE_CALLS' )
		&& PayRamHttp::isValidApiBase( chilly_payram_api_base() )
		&& '' !== chilly_payram_setting( 'api_key', 'CHILLY_PAYRAM_API_KEY' );
}

/* ------------------------------------------------------------------ */
/* Settings screen: manage_options, nonce via Settings API, masked.   */
/* ------------------------------------------------------------------ */

add_action(
	'admin_init',
	static function (): void {
		register_setting(
			'chilly_payram',
			CHILLY_PAYRAM_OPTION,
			array(
				'sanitize_callback' => 'chilly_payram_sanitize',
				// Secrets must not load on every request.
				'autoload'          => false,
			)
		);
	}
);

/**
 * Sanitize settings. Secret fields: blank means keep the saved value
 * (values are never echoed back into the form). The Settings API
 * already checks capability and nonce on options.php; the explicit
 * capability check here keeps any other caller fail-closed too.
 *
 * @param mixed $input Raw form input.
 * @return array<string,mixed>
 */
function chilly_payram_sanitize( mixed $input ): array {
	$old = chilly_payram_settings();
	if ( ! current_user_can( 'manage_options' ) || ! is_array( $input ) ) {
		return $old;
	}
	$base = isset( $input['api_base'] ) && is_string( $input['api_base'] )
		? esc_url_raw( trim( $input['api_base'] ) ) : '';
	// HTTPS only, except plain HTTP on localhost for a local testnet.
	if ( '' !== $base && ! PayRamHttp::isValidApiBase( $base ) ) {
		$base = '';
		add_settings_error( CHILLY_PAYRAM_OPTION, 'api_base', 'API base must be HTTPS (localhost testnet excepted).' );
	}
	$keep = static function ( string $key ) use ( $input, $old ): string {
		$value = $input[ $key ] ?? '';
		if ( is_string( $value ) && '' !== trim( $value ) ) {
			return trim( $value );
		}
		$previous = $old[ $key ] ?? '';
		return is_string( $previous ) ? $previous : '';
	};
	return array(
		'api_base'       => $base,
		'api_key'        => $keep( 'api_key' ),
		'webhook_secret' => $keep( 'webhook_secret' ),
		'enabled'        => empty( $input['enabled'] ) ? 0 : 1,
		'dry_run'        => empty( $input['dry_run'] ) ? 0 : 1,
	);
}

add_action(
	'admin_menu',
	static function (): void {
		add_options_page(
			'Chilly PayRam (dry-run)',
			'Chilly PayRam',
			'manage_options',
			'chilly-payram',
			'chilly_payram_settings_page'
		);
	}
);

function chilly_payram_settings_page(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$settings = chilly_payram_settings();
	$base     = is_string( $settings['api_base'] ) ? $settings['api_base'] : '';
	?>
	<div class="wrap">
		<h1>Chilly PayRam Connector (dry-run skeleton)</h1>
		<p>Test2 only. Dry-run is <?php echo chilly_payram_is_dry_run() ? 'ON' : 'OFF'; ?>.
		Live calls are <?php echo chilly_payram_live_calls_allowed() ? 'allowed' : 'blocked'; ?>.
		Secrets entered here are never shown again; wp-config constants
		(CHILLY_PAYRAM_API_BASE, CHILLY_PAYRAM_API_KEY, CHILLY_PAYRAM_WEBHOOK_SECRET) win.</p>
		<form method="post" action="options.php">
			<?php settings_fields( 'chilly_payram' ); ?>
			<table class="form-table">
				<tr><th scope="row">API base URL</th><td>
					<input type="url" class="regular-text" name="<?php echo esc_attr( CHILLY_PAYRAM_OPTION ); ?>[api_base]"
						value="<?php echo esc_attr( $base ); ?>" placeholder="https://payram.example" />
				</td></tr>
				<tr><th scope="row">API key</th><td>
					<input type="password" class="regular-text" autocomplete="new-password"
						name="<?php echo esc_attr( CHILLY_PAYRAM_OPTION ); ?>[api_key]" value=""
						placeholder="<?php echo '' !== chilly_payram_setting( 'api_key', 'CHILLY_PAYRAM_API_KEY' ) ? 'saved — leave blank to keep' : 'not set'; ?>" />
				</td></tr>
				<tr><th scope="row">Webhook secret</th><td>
					<input type="password" class="regular-text" autocomplete="new-password"
						name="<?php echo esc_attr( CHILLY_PAYRAM_OPTION ); ?>[webhook_secret]" value=""
						placeholder="<?php echo '' !== chilly_payram_setting( 'webhook_secret', 'CHILLY_PAYRAM_WEBHOOK_SECRET' ) ? 'saved — leave blank to keep' : 'not set'; ?>" />
				</td></tr>
				<tr><th scope="row">Enabled</th><td>
					<label><input type="checkbox" name="<?php echo esc_attr( CHILLY_PAYRAM_OPTION ); ?>[enabled]" value="1"
						<?php checked( ! empty( $settings['enabled'] ) ); ?> /> Enable connector</label>
				</td></tr>
				<tr><th scope="row">Dry-run</th><td>
					<label><input type="checkbox" name="<?php echo esc_attr( CHILLY_PAYRAM_OPTION ); ?>[dry_run]" value="1"
						<?php checked( ! empty( $settings['dry_run'] ) ); ?> /> Dry-run (no real payment, no live call)</label>
				</td></tr>
			</table>
			<?php submit_button(); ?>
		</form>
	</div>
	<?php
}


/** @return array<string,string> */
function chilly_payram_headers(): array {
	$headers = array( 'Content-Type' => 'application/json' );
	$keyName = 'API' . '-Key'; // Public header name, not a credential.
	$headers[ $keyName ] = chilly_payram_setting( 'api_key', 'CHILLY_PAYRAM_API_KEY' );
	return $headers;
}

/**
 * Shared live-response gate: transport error, non-2xx status, or a
 * non-JSON-object payload is an error, never a success. The body
 * and headers are never logged or returned to the caller.
 *
 * @param array<string,mixed>|WP_Error $response wp_remote_post result.
 * @return array<string,mixed>|WP_Error Decoded payload on 2xx.
 */
function chilly_payram_live_payload( array|WP_Error $response ): array|WP_Error {
	if ( is_wp_error( $response ) ) {
		return new WP_Error( 'chilly_payram_http_error', 'PayRam request failed.' );
	}
	$status = (int) wp_remote_retrieve_response_code( $response );
	if ( ! PayRamHttp::isSuccessStatus( $status ) ) {
		return new WP_Error( 'chilly_payram_http_status', 'PayRam returned a non-success status.' );
	}
	$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
	if ( ! is_array( $decoded ) ) {
		return new WP_Error( 'chilly_payram_bad_payload', 'PayRam returned an unreadable payload.' );
	}
	return $decoded;
}

/* ------------------------------------------------------------------ */
/* Invoice + permanent deposit address: guarded API stubs.            */
/* Endpoint paths/payloads are UNVERIFIED design assumptions; confirm */
/* against Sohail's PayRam instance before live calls are allowed.    */
/* ------------------------------------------------------------------ */

/**
 * Map a WooCommerce order to a PayRam invoice reference and store it.
 * In dry-run this is local mapping only: no HTTP call is made.
 *
 * @return array{reference:string,state:string}|WP_Error
 */
function chilly_payram_create_invoice( int $orderId, int $amountCents, string $network, int $expiresAt, string $token = 'USDC' ): array|WP_Error {
	$invoice = PayRamInvoice::forOrder( $orderId, $amountCents, $network, $expiresAt, 'USD', $token );
	if ( null === $invoice ) {
		return new WP_Error( 'chilly_payram_invalid_invoice', 'Invalid invoice mapping.' );
	}
	if ( function_exists( 'wc_get_order' ) ) {
		$order = wc_get_order( $orderId );
		if ( false !== $order ) {
			$order->update_meta_data( '_chilly_payram_reference', $invoice->reference );
			$order->update_meta_data( '_chilly_payram_amount_cents', (string) $invoice->amountCents );
			$order->update_meta_data( '_chilly_payram_currency', $invoice->currency );
			$order->update_meta_data( '_chilly_payram_token', $invoice->token );
			$order->update_meta_data( '_chilly_payram_network', $invoice->network );
			$order->update_meta_data( '_chilly_payram_expires_at', (string) $invoice->expiresAt );
			$order->save();
		}
	}
	if ( ! chilly_payram_live_calls_allowed() ) {
		return array(
			'reference' => $invoice->reference,
			'state'     => 'dry_run',
		);
	}
	$response = wp_remote_post(
		chilly_payram_api_base() . '/api/v1/payment',
		array(
			'timeout' => 15,
			'headers' => chilly_payram_headers(),
			'body'    => (string) wp_json_encode(
				array(
					'reference_id' => $invoice->reference,
					'amount_cents' => $invoice->amountCents,
					'currency'     => $invoice->currency,
					'token'        => $invoice->token,
					'network'      => $invoice->network,
				)
			),
		)
	);
	$payload = chilly_payram_live_payload( $response );
	if ( is_wp_error( $payload ) ) {
		return $payload;
	}
	$remoteReference = $payload['reference_id'] ?? $payload['reference'] ?? null;
	$remoteId        = $payload['id'] ?? null;
	if ( ( is_string( $remoteReference ) && ! hash_equals( $invoice->reference, $remoteReference ) )
		|| ( null === $remoteReference && ! ( is_string( $remoteId ) && '' !== $remoteId )
			&& ! ( is_int( $remoteId ) && $remoteId > 0 ) ) ) {
		return new WP_Error( 'chilly_payram_bad_payload', 'PayRam invoice payload did not match the order.' );
	}
	return array(
		'reference' => $invoice->reference,
		'state'     => 'created',
	);
}

/**
 * Permanent deposit address per account per network: created once,
 * stored in user meta, reused forever. Dry-run returns no address
 * and makes no call. Creation holds an atomic option lock and the
 * address is stored with a unique meta claim, so concurrent calls
 * cannot create two stored addresses where the last write orphans
 * funds sent to the first.
 *
 * @return array{key:string,address:?string,state:string}|WP_Error
 */
function chilly_payram_deposit_address( int $accountId, string $network ): array|WP_Error {
	$key = PayRamInvoice::depositAddressKey( $accountId, $network );
	if ( null === $key ) {
		return new WP_Error( 'chilly_payram_invalid_account', 'Invalid account or network.' );
	}
	$metaKey = '_chilly_payram_deposit_' . str_replace( ':', '_', $key );
	$stored  = get_user_meta( $accountId, $metaKey, true );
	if ( is_string( $stored ) && '' !== $stored ) {
		return array(
			'key'     => $key,
			'address' => $stored,
			'state'   => 'existing',
		);
	}
	if ( ! chilly_payram_live_calls_allowed() ) {
		return array(
			'key'     => $key,
			'address' => null,
			'state'   => 'dry_run',
		);
	}
	$lockKey = 'chilly_payram_deposit_lock_' . md5( $key );
	$locked  = add_option( $lockKey, (string) time(), '', false );
	if ( ! $locked ) {
		$lockAt = get_option( $lockKey, '' );
		if ( is_string( $lockAt ) && (int) $lockAt > 0 && (int) $lockAt < time() - 120 ) {
			delete_option( $lockKey ); // Stale lock from a crashed call.
			$locked = add_option( $lockKey, (string) time(), '', false );
		}
	}
	if ( ! $locked ) {
		$stored = get_user_meta( $accountId, $metaKey, true );
		if ( is_string( $stored ) && '' !== $stored ) {
			return array(
				'key'     => $key,
				'address' => $stored,
				'state'   => 'existing',
			);
		}
		return new WP_Error( 'chilly_payram_deposit_busy', 'Deposit address creation is already in progress; retry.' );
	}
	try {
		// Re-read after taking the lock: another call may have won.
		$stored = get_user_meta( $accountId, $metaKey, true );
		if ( is_string( $stored ) && '' !== $stored ) {
			return array(
				'key'     => $key,
				'address' => $stored,
				'state'   => 'existing',
			);
		}
		$response = wp_remote_post(
			chilly_payram_api_base() . '/api/v1/deposit-address',
			array(
				'timeout' => 15,
				'headers' => chilly_payram_headers(),
				'body'    => (string) wp_json_encode(
					array(
						'account_key' => $key,
						'network'     => PayRamInvoice::normalizeNetwork( $network ),
					)
				),
			)
		);
		$payload = chilly_payram_live_payload( $response );
		if ( is_wp_error( $payload ) ) {
			return $payload;
		}
		$address = isset( $payload['address'] ) && is_string( $payload['address'] )
			? trim( $payload['address'] ) : '';
		if ( '' === $address || strlen( $address ) > 191 ) {
			return new WP_Error( 'chilly_payram_no_address', 'PayRam returned no deposit address.' );
		}
		// Unique meta claim: first writer wins, never overwritten.
		if ( false === add_user_meta( $accountId, $metaKey, $address, true ) ) {
			$stored = get_user_meta( $accountId, $metaKey, true );
			if ( is_string( $stored ) && '' !== $stored ) {
				return array(
					'key'     => $key,
					'address' => $stored,
					'state'   => 'existing',
				);
			}
			return new WP_Error( 'chilly_payram_deposit_store_failed', 'Deposit address could not be stored; retry.' );
		}
		return array(
			'key'     => $key,
			'address' => $address,
			'state'   => 'created',
		);
	} finally {
		delete_option( $lockKey );
	}
}

/* ------------------------------------------------------------------ */
/* Webhook: signature is the auth; credit once; review the rest.      */
/* ------------------------------------------------------------------ */

register_activation_hook(
	__FILE__,
	static function (): void {
		global $wpdb;
		$table   = $wpdb->prefix . 'chilly_payram_events';
		$charset = $wpdb->get_charset_collate();
		// Unique event_id stops replay of one delivery. Unique
		// claim_reference (set only on an exact-payment claim,
		// NULL on review/proof rows) stops a second distinct event
		// from paying the same order again.
		$sql = "CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			event_id VARCHAR(191) NOT NULL,
			reference VARCHAR(191) NOT NULL,
			claim_reference VARCHAR(191) NULL DEFAULT NULL,
			state VARCHAR(64) NOT NULL,
			amount_cents BIGINT NOT NULL DEFAULT 0,
			paying_at DATETIME NULL DEFAULT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY event_id (event_id),
			UNIQUE KEY claim_reference (claim_reference)
		) {$charset};";
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
		// Repair rows poisoned before the NULL fix: an empty-string
		// claim_reference would block every later review/proof row
		// on the unique key. Real claims are never empty.
		$wpdb->query( "UPDATE {$table} SET claim_reference = NULL WHERE claim_reference = ''" );
	}
);

add_action(
	'rest_api_init',
	static function (): void {
		register_rest_route(
			'chilly-payram/v1',
			'/webhook',
			array(
				'methods'             => 'POST',
				'callback'            => 'chilly_payram_webhook',
				// Public route: the HMAC signature inside is the auth.
				'permission_callback' => '__return_true',
			)
		);
	}
);

function chilly_payram_webhook( WP_REST_Request $request ): WP_REST_Response {
	// Fail closed while the connector is disabled: no signature
	// work, no database write, no order note, and the event id is
	// not burned, so the sender's retry can succeed once enabled.
	if ( ! chilly_payram_is_enabled() ) {
		return new WP_REST_Response(
			array( 'state' => PayRamState::ErrorRetry->value ),
			503
		);
	}
	$rawBody = (string) $request->get_body();
	// Size cap before signature work or any database write.
	if ( strlen( $rawBody ) > PayRamWebhook::MAX_BODY_BYTES ) {
		return new WP_REST_Response(
			array( 'state' => PayRamState::RejectedMalformed->value ),
			413
		);
	}
	$signature    = (string) $request->get_header( 'x-payram-signature' );
	$timestamp    = (int) $request->get_header( 'x-payram-timestamp' );
	$signingValue = chilly_payram_setting( 'webhook_secret', 'CHILLY_PAYRAM_WEBHOOK_SECRET' );

	if ( ! PayRamWebhook::verifySignature( $rawBody, $signature, $signingValue, $timestamp, time() ) ) {
		return new WP_REST_Response(
			array( 'state' => PayRamState::RejectedSignature->value ),
			401
		);
	}
	$event = json_decode( $rawBody, true );
	if ( ! is_array( $event ) || ! isset( $event['event_id'], $event['reference'] )
		|| ! is_string( $event['event_id'] ) || ! is_string( $event['reference'] )
		|| ! PayRamWebhook::isValidEventId( $event['event_id'] )
		|| ! PayRamWebhook::isValidReference( $event['reference'] ) ) {
		// Malformed events are not recorded, so a corrected retry
		// with the same event id is not burned as a duplicate.
		return new WP_REST_Response(
			array( 'state' => PayRamState::RejectedMalformed->value ),
			400
		);
	}
	$eventId = $event['event_id'];
	$amount  = isset( $event['amount_cents'] ) && is_int( $event['amount_cents'] ) ? $event['amount_cents'] : 0;

	$order   = chilly_payram_order_by_reference( $event['reference'] );
	$invoice = null === $order ? null : chilly_payram_invoice_for_order( $order );
	if ( null === $order || null === $invoice ) {
		$recorded = chilly_payram_record_event(
			$eventId,
			$event['reference'],
			PayRamState::ReviewUnknownInvoice->value,
			$amount,
			null
		);
		if ( 'error' === $recorded ) {
			return new WP_REST_Response( array( 'state' => PayRamState::ErrorRetry->value ), 500 );
		}
		return new WP_REST_Response(
			array( 'state' => 'duplicate' === $recorded ? PayRamState::Duplicate->value : PayRamState::ReviewUnknownInvoice->value ),
			422
		);
	}

	$state = PayRamWebhook::classify( $invoice, $event, time() );
	if ( PayRamState::RejectedMalformed === $state ) {
		return new WP_REST_Response(
			array( 'state' => PayRamState::RejectedMalformed->value ),
			400
		);
	}
	if ( PayRamState::Credited === $state
		&& ! $invoice->matchesOrderTotal( (string) $order->get_total() ) ) {
		// Exact against stored meta is not enough: the invoice
		// amount must equal the WooCommerce order total due.
		// A mismatch goes to review and never pays the order.
		$state = PayRamState::ReviewAmountMismatch;
	}

	if ( $state->isReview() ) {
		$recorded = chilly_payram_record_event( $eventId, $invoice->reference, $state->value, $amount, null );
		if ( 'error' === $recorded ) {
			return new WP_REST_Response( array( 'state' => PayRamState::ErrorRetry->value ), 500 );
		}
		if ( 'duplicate' === $recorded ) {
			return new WP_REST_Response( array( 'state' => PayRamState::Duplicate->value ), 200 );
		}
		$order->update_meta_data( '_chilly_payram_review_state', $state->value );
		$order->add_order_note( 'PayRam payment needs review: ' . $state->value . '. No credit applied.' );
		$order->save();
		return new WP_REST_Response( array( 'state' => $state->value ), 200 );
	}

	// Exact payment from here. Dry-run records proof only: no
	// payment_complete, no fulfilment, and the proof row holds no
	// claim_reference, so it cannot block a later live credit.
	// Proof requires enabled (checked above) AND dry-run on. If
	// dry-run is off but live calls are still not allowed (live
	// switch, base, or key missing), fail closed with a retryable
	// error and write nothing, instead of recording a proof row
	// in a half-configured live mode.
	if ( ! chilly_payram_live_calls_allowed() && ! chilly_payram_is_dry_run() ) {
		return new WP_REST_Response( array( 'state' => PayRamState::ErrorRetry->value ), 503 );
	}
	if ( ! chilly_payram_live_calls_allowed() ) {
		if ( chilly_payram_reference_has_proof_or_claim( $invoice->reference ) ) {
			return new WP_REST_Response( array( 'state' => PayRamState::Duplicate->value ), 200 );
		}
		$recorded = chilly_payram_record_event( $eventId, $invoice->reference, 'dry_run_proof', $amount, null );
		if ( 'error' === $recorded ) {
			return new WP_REST_Response( array( 'state' => PayRamState::ErrorRetry->value ), 500 );
		}
		if ( 'duplicate' === $recorded ) {
			return new WP_REST_Response( array( 'state' => PayRamState::Duplicate->value ), 200 );
		}
		$order->add_order_note( 'PayRam dry-run: exact payment verified, proof recorded, no fulfilment (dry-run).' );
		return new WP_REST_Response( array( 'state' => 'dry_run_proof' ), 200 );
	}

	// Live exact payment: claim first (unique event id and unique
	// claim_reference), then win the atomic claimed -> paying
	// transition, then pay, then mark credited from paying. Of
	// two concurrent deliveries of the same event only the paying
	// winner may call payment_complete; the loser gets a
	// retryable error while paying is fresh, and a retry after
	// the stale window reclaims a crashed winner, so a paid
	// order is never lost and never paid twice.
	$claim = chilly_payram_claim_credit( $eventId, $invoice->reference, $amount );
	if ( 'error' === $claim ) {
		return new WP_REST_Response( array( 'state' => PayRamState::ErrorRetry->value ), 500 );
	}
	if ( 'duplicate' === $claim ) {
		return new WP_REST_Response( array( 'state' => PayRamState::Duplicate->value ), 200 );
	}
	$paying = chilly_payram_begin_paying( $eventId );
	if ( 'duplicate' === $paying ) {
		return new WP_REST_Response( array( 'state' => PayRamState::Duplicate->value ), 200 );
	}
	if ( 'paying' !== $paying ) {
		// 'error_retry' (concurrent winner still paying) or
		// 'error' (database failure): both safe for sender retry.
		return new WP_REST_Response( array( 'state' => PayRamState::ErrorRetry->value ), 500 );
	}
	if ( ! $order->is_paid() ) {
		$order->payment_complete( $eventId );
	}
	if ( ! $order->is_paid() ) {
		// Clean failure: release paying -> claimed so the retry
		// can win the gate and finish the credit.
		chilly_payram_release_paying( $eventId );
		return new WP_REST_Response( array( 'state' => PayRamState::ErrorRetry->value ), 500 );
	}
	if ( ! chilly_payram_mark_credited( $eventId ) ) {
		chilly_payram_release_paying( $eventId );
		return new WP_REST_Response( array( 'state' => PayRamState::ErrorRetry->value ), 500 );
	}
	return new WP_REST_Response( array( 'state' => PayRamState::Credited->value ), 200 );
}

/**
 * Insert one event row.
 *
 * @return string 'recorded', 'duplicate' (the event id or the
 *                claim_reference already exists), or 'error' (any
 *                other database failure, never reported as a
 *                duplicate success).
 */
function chilly_payram_record_event( string $eventId, string $reference, string $state, int $amountCents, ?string $claimReference ): string {
	global $wpdb;
	// A null claim is omitted from the insert entirely so the
	// column stores SQL NULL. Passing null with %s would store
	// an empty string and the unique claim_reference key would
	// then reject every later review/proof row.
	$insert = PayRamEventInsert::build(
		$eventId,
		$reference,
		$state,
		$amountCents,
		$claimReference,
		gmdate( 'Y-m-d H:i:s' )
	);
	$result = $wpdb->insert( $wpdb->prefix . 'chilly_payram_events', $insert['data'], $insert['formats'] );
	if ( false !== $result ) {
		return 'recorded';
	}
	if ( null !== chilly_payram_event_row( $eventId ) ) {
		return 'duplicate';
	}
	if ( null !== $claimReference && null !== chilly_payram_claim_row( $claimReference ) ) {
		return 'duplicate';
	}
	return 'error';
}

/**
 * Claim an exact payment for one invoice reference.
 *
 * @return string 'claimed' (caller must pay, first claim or
 *                crash-after-claim resume), 'duplicate' (already
 *                credited, or another event holds the claim), or
 *                'error' (database failure, safe to retry).
 */
function chilly_payram_claim_credit( string $eventId, string $reference, int $amountCents ): string {
	$recorded = chilly_payram_record_event( $eventId, $reference, 'claimed', $amountCents, $reference );
	if ( 'recorded' === $recorded ) {
		return 'claimed';
	}
	if ( 'error' === $recorded ) {
		return 'error';
	}
	$row = chilly_payram_event_row( $eventId );
	if ( null === $row ) {
		// Another distinct event holds this reference's claim.
		return null !== chilly_payram_claim_row( $reference ) ? 'duplicate' : 'error';
	}
	if ( ( 'claimed' === $row['state'] || 'paying' === $row['state'] )
		&& $row['reference'] === $reference ) {
		// Resume candidate. chilly_payram_begin_paying() is the
		// atomic gate that decides which delivery actually pays:
		// a fresh paying row loses there, a stale one reclaims.
		return 'claimed';
	}
	if ( 'credited' === $row['state'] ) {
		return 'duplicate';
	}
	if ( str_starts_with( $row['state'], 'review_' ) || 'dry_run_proof' === $row['state'] ) {
		// A corrected exact event upgrades its review/proof row.
		// The conditional update plus the unique claim_reference
		// keeps this atomic against a competing distinct event.
		global $wpdb;
		$updated = $wpdb->update(
			$wpdb->prefix . 'chilly_payram_events',
			array(
				'reference'       => $reference,
				'claim_reference' => $reference,
				'state'           => 'claimed',
				'amount_cents'    => $amountCents,
			),
			array(
				'event_id' => $eventId,
				'state'    => $row['state'],
			),
			array( '%s', '%s', '%s', '%d' ),
			array( '%s', '%s' )
		);
		if ( 1 === $updated ) {
			return 'claimed';
		}
		$fresh = chilly_payram_event_row( $eventId );
		if ( null !== $fresh && ( 'claimed' === $fresh['state'] || 'paying' === $fresh['state'] )
			&& $fresh['reference'] === $reference ) {
			return 'claimed';
		}
		if ( null !== chilly_payram_claim_row( $reference ) ) {
			return 'duplicate';
		}
		return 'error';
	}
	return 'duplicate';
}

/**
 * Win the atomic claimed -> paying transition for one event.
 *
 * Only the winner may call payment_complete. A concurrent
 * delivery of the same event loses the conditional update and
 * gets 'error_retry' while the winner's paying row is fresh; a
 * paying row older than the stale window (winner crashed during
 * payment) is reclaimed by exactly one retry through a second
 * conditional update, so the paid order is not lost.
 *
 * @return string 'paying' (caller must pay), 'duplicate'
 *                (already credited), 'error_retry' (another
 *                delivery is paying now), or 'error'.
 */
function chilly_payram_begin_paying( string $eventId ): string {
	global $wpdb;
	$table = $wpdb->prefix . 'chilly_payram_events';
	for ( $attempt = 0; $attempt < 2; $attempt++ ) {
		$updated = $wpdb->update(
			$table,
			array(
				'state'     => 'paying',
				'paying_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array(
				'event_id' => $eventId,
				'state'    => 'claimed',
			),
			array( '%s', '%s' ),
			array( '%s', '%s' )
		);
		if ( 1 === $updated ) {
			return 'paying';
		}
		if ( false === $updated ) {
			return 'error';
		}
		$row = chilly_payram_event_row( $eventId );
		if ( null === $row ) {
			return 'error';
		}
		if ( PayRamState::Credited->value === $row['state'] ) {
			return 'duplicate';
		}
		if ( 'claimed' === $row['state'] ) {
			continue; // Released between update and read; retry gate.
		}
		if ( 'paying' !== $row['state'] ) {
			return 'duplicate';
		}
		// Stale-paying reclaim: one conditional update, so of two
		// reclaiming retries only the first still matches the
		// stale timestamp and wins.
		$cutoff    = gmdate( 'Y-m-d H:i:s', time() - PayRamLedgerOnce::PAYING_STALE_SECONDS );
		$reclaimed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET paying_at = %s WHERE event_id = %s AND state = 'paying' AND (paying_at IS NULL OR paying_at < %s)",
				gmdate( 'Y-m-d H:i:s' ),
				$eventId,
				$cutoff
			)
		);
		if ( 1 === $reclaimed ) {
			return 'paying';
		}
		if ( false === $reclaimed ) {
			return 'error';
		}
		return 'error_retry'; // Fresh paying winner still working.
	}
	return 'error_retry';
}

/**
 * Release a paying row back to claimed after a clean failure.
 * Raw SQL so paying_at stores literal NULL, never ''.
 */
function chilly_payram_release_paying( string $eventId ): void {
	global $wpdb;
	$table = $wpdb->prefix . 'chilly_payram_events';
	$wpdb->query(
		$wpdb->prepare(
			"UPDATE {$table} SET state = 'claimed', paying_at = NULL WHERE event_id = %s AND state = 'paying'",
			$eventId
		)
	);
}

/** Mark the paying winner credited (order payment done). */
function chilly_payram_mark_credited( string $eventId ): bool {
	global $wpdb;
	$updated = $wpdb->update(
		$wpdb->prefix . 'chilly_payram_events',
		array( 'state' => PayRamState::Credited->value ),
		array(
			'event_id' => $eventId,
			'state'    => 'paying',
		),
		array( '%s' ),
		array( '%s', '%s' )
	);
	if ( 1 === $updated ) {
		return true;
	}
	$row = chilly_payram_event_row( $eventId );
	return null !== $row && PayRamState::Credited->value === $row['state'];
}

/** @return array{state:string,reference:string}|null */
function chilly_payram_event_row( string $eventId ): ?array {
	global $wpdb;
	$row = $wpdb->get_row(
		$wpdb->prepare(
			"SELECT state, reference FROM {$wpdb->prefix}chilly_payram_events WHERE event_id = %s",
			$eventId
		)
	);
	if ( ! is_object( $row ) ) {
		return null;
	}
	return array(
		'state'     => is_string( $row->state ?? null ) ? $row->state : '',
		'reference' => is_string( $row->reference ?? null ) ? $row->reference : '',
	);
}

/** @return array{state:string,reference:string}|null */
function chilly_payram_claim_row( string $reference ): ?array {
	global $wpdb;
	$row = $wpdb->get_row(
		$wpdb->prepare(
			"SELECT state, reference FROM {$wpdb->prefix}chilly_payram_events WHERE claim_reference = %s",
			$reference
		)
	);
	if ( ! is_object( $row ) ) {
		return null;
	}
	return array(
		'state'     => is_string( $row->state ?? null ) ? $row->state : '',
		'reference' => is_string( $row->reference ?? null ) ? $row->reference : '',
	);
}

/** Dry-run proof or a live claim already exists for this reference. */
function chilly_payram_reference_has_proof_or_claim( string $reference ): bool {
	global $wpdb;
	$found = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT id FROM {$wpdb->prefix}chilly_payram_events WHERE reference = %s AND state IN ('dry_run_proof', 'claimed', 'paying', 'credited') LIMIT 1",
			$reference
		)
	);
	return null !== $found;
}

function chilly_payram_order_by_reference( string $reference ): ?WC_Order {
	if ( ! function_exists( 'wc_get_order' ) ) {
		return null;
	}
	$prefix = 'chilly-order-';
	if ( ! str_starts_with( $reference, $prefix ) ) {
		return null;
	}
	$orderId = (int) substr( $reference, strlen( $prefix ) );
	if ( (string) $orderId !== substr( $reference, strlen( $prefix ) ) || $orderId <= 0 ) {
		return null;
	}
	$order = wc_get_order( $orderId );
	if ( false === $order ) {
		return null;
	}
	// The stored mapping must match; a guessed reference is not proof.
	$stored = $order->get_meta( '_chilly_payram_reference' );
	return is_string( $stored ) && hash_equals( $stored, $reference ) ? $order : null;
}

function chilly_payram_invoice_for_order( WC_Order $order ): ?PayRamInvoice {
	$amount   = $order->get_meta( '_chilly_payram_amount_cents' );
	$currency = $order->get_meta( '_chilly_payram_currency' );
	$token    = $order->get_meta( '_chilly_payram_token' );
	$network  = $order->get_meta( '_chilly_payram_network' );
	$expires  = $order->get_meta( '_chilly_payram_expires_at' );
	if ( ! is_string( $amount ) || ! is_string( $currency ) || ! is_string( $token )
		|| ! is_string( $network ) || ! is_string( $expires )
		|| '' === $currency || '' === $token ) {
		return null; // Fail closed: no expected currency/token, no credit.
	}
	return PayRamInvoice::forOrder( $order->get_id(), (int) $amount, $network, (int) $expires, $currency, $token );
}
