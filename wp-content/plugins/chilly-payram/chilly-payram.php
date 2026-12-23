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
 * @package ChillyPayRam
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/src/PayRamCore.php';

use ChillyPayRam\PayRamInvoice;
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

function chilly_payram_is_dry_run(): bool {
	if ( defined( 'CHILLY_PAYRAM_DRY_RUN' ) ) {
		return (bool) constant( 'CHILLY_PAYRAM_DRY_RUN' );
	}
	$settings = chilly_payram_settings();
	return ! empty( $settings['dry_run'] );
}

/**
 * Live network calls need ALL of: enabled, dry-run off, API base and
 * key present, and the wp-config live switch Sohail sets himself
 * after confirming the PayRam API contract. Anything missing = stub.
 */
function chilly_payram_live_calls_allowed(): bool {
	$settings = chilly_payram_settings();
	return ! empty( $settings['enabled'] )
		&& ! chilly_payram_is_dry_run()
		&& defined( 'CHILLY_PAYRAM_ALLOW_LIVE_CALLS' )
		&& true === constant( 'CHILLY_PAYRAM_ALLOW_LIVE_CALLS' )
		&& '' !== chilly_payram_api_base()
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
			array( 'sanitize_callback' => 'chilly_payram_sanitize' )
		);
	}
);

/**
 * Sanitize settings. Secret fields: blank means keep the saved value
 * (values are never echoed back into the form).
 *
 * @param mixed $input Raw form input.
 * @return array<string,mixed>
 */
function chilly_payram_sanitize( mixed $input ): array {
	$old = chilly_payram_settings();
	if ( ! is_array( $input ) ) {
		return $old;
	}
	$base = isset( $input['api_base'] ) && is_string( $input['api_base'] )
		? esc_url_raw( trim( $input['api_base'] ) ) : '';
	// HTTPS only, except plain HTTP on localhost for a local testnet.
	$host = (string) wp_parse_url( $base, PHP_URL_HOST );
	if ( '' !== $base && ! str_starts_with( $base, 'https://' )
		&& ! in_array( $host, array( 'localhost', '127.0.0.1' ), true ) ) {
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
function chilly_payram_create_invoice( int $orderId, int $amountCents, string $network, int $expiresAt ): array|WP_Error {
	$invoice = PayRamInvoice::forOrder( $orderId, $amountCents, $network, $expiresAt );
	if ( null === $invoice ) {
		return new WP_Error( 'chilly_payram_invalid_invoice', 'Invalid invoice mapping.' );
	}
	if ( function_exists( 'wc_get_order' ) ) {
		$order = wc_get_order( $orderId );
		if ( false !== $order ) {
			$order->update_meta_data( '_chilly_payram_reference', $invoice->reference );
			$order->update_meta_data( '_chilly_payram_amount_cents', (string) $invoice->amountCents );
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
					'network'      => $invoice->network,
				)
			),
		)
	);
	if ( is_wp_error( $response ) ) {
		return $response; // Never log headers/body: they may carry the key.
	}
	return array(
		'reference' => $invoice->reference,
		'state'     => 'created',
	);
}

/**
 * Permanent deposit address per account per network: created once,
 * stored in user meta, reused forever. Dry-run returns no address
 * and makes no call.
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
	if ( is_wp_error( $response ) ) {
		return $response;
	}
	$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
	$address = is_array( $decoded ) && isset( $decoded['address'] ) && is_string( $decoded['address'] )
		? $decoded['address'] : '';
	if ( '' === $address ) {
		return new WP_Error( 'chilly_payram_no_address', 'PayRam returned no deposit address.' );
	}
	update_user_meta( $accountId, $metaKey, $address );
	return array(
		'key'     => $key,
		'address' => $address,
		'state'   => 'created',
	);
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
		// Unique event_id is the credit-once guarantee under retries
		// and concurrent duplicate deliveries.
		$sql = "CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			event_id VARCHAR(191) NOT NULL,
			reference VARCHAR(191) NOT NULL,
			state VARCHAR(64) NOT NULL,
			amount_cents BIGINT NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY event_id (event_id)
		) {$charset};";
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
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
	$rawBody   = (string) $request->get_body();
	$signature = (string) $request->get_header( 'x-payram-signature' );
	$timestamp = (int) $request->get_header( 'x-payram-timestamp' );
	$signingValue    = chilly_payram_setting( 'webhook_secret', 'CHILLY_PAYRAM_WEBHOOK_SECRET' );

	if ( ! PayRamWebhook::verifySignature( $rawBody, $signature, $signingValue, $timestamp, time() ) ) {
		return new WP_REST_Response(
			array( 'state' => PayRamState::RejectedSignature->value ),
			401
		);
	}
	$event = json_decode( $rawBody, true );
	if ( ! is_array( $event ) || ! isset( $event['event_id'], $event['reference'] )
		|| ! is_string( $event['event_id'] ) || ! is_string( $event['reference'] ) ) {
		return new WP_REST_Response(
			array( 'state' => PayRamState::RejectedMalformed->value ),
			400
		);
	}

	$order   = chilly_payram_order_by_reference( $event['reference'] );
	$invoice = null === $order ? null : chilly_payram_invoice_for_order( $order );
	if ( null === $order || null === $invoice ) {
		chilly_payram_record_event( $event['event_id'], $event['reference'], PayRamState::ReviewUnknownInvoice, 0 );
		return new WP_REST_Response(
			array( 'state' => PayRamState::ReviewUnknownInvoice->value ),
			422
		);
	}

	$state  = PayRamWebhook::classify( $invoice, $event );
	$amount = isset( $event['amount_cents'] ) && is_int( $event['amount_cents'] ) ? $event['amount_cents'] : 0;

	// Record first, credit second: if the unique insert loses the
	// race, this delivery is a duplicate and credits nothing.
	if ( ! chilly_payram_record_event( $event['event_id'], $invoice->reference, $state, $amount ) ) {
		return new WP_REST_Response(
			array( 'state' => PayRamState::Duplicate->value ),
			200
		);
	}

	if ( PayRamState::Credited === $state ) {
		if ( chilly_payram_live_calls_allowed() ) {
			$order->payment_complete( $event['event_id'] );
		} else {
			// Dry-run: proof recorded, order NOT paid, nothing fulfilled.
			$order->add_order_note( 'PayRam dry-run: exact payment verified, no fulfilment (dry-run).' );
		}
	} elseif ( $state->isReview() ) {
		$order->update_meta_data( '_chilly_payram_review_state', $state->value );
		$order->add_order_note( 'PayRam payment needs review: ' . $state->value . '. No credit applied.' );
		$order->save();
	}

	return new WP_REST_Response( array( 'state' => $state->value ), 200 );
}

/** Insert one event row; false means the event id already exists. */
function chilly_payram_record_event( string $eventId, string $reference, PayRamState $state, int $amountCents ): bool {
	global $wpdb;
	$result = $wpdb->insert(
		$wpdb->prefix . 'chilly_payram_events',
		array(
			'event_id'     => $eventId,
			'reference'    => $reference,
			'state'        => $state->value,
			'amount_cents' => $amountCents,
			'created_at'   => gmdate( 'Y-m-d H:i:s' ),
		),
		array( '%s', '%s', '%s', '%d', '%s' )
	);
	return false !== $result;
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
	$amount  = $order->get_meta( '_chilly_payram_amount_cents' );
	$network = $order->get_meta( '_chilly_payram_network' );
	$expires = $order->get_meta( '_chilly_payram_expires_at' );
	if ( ! is_string( $amount ) || ! is_string( $network ) || ! is_string( $expires ) ) {
		return null;
	}
	return PayRamInvoice::forOrder( $order->get_id(), (int) $amount, $network, (int) $expires );
}
