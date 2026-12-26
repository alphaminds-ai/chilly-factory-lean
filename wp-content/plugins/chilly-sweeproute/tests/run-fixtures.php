<?php
/**
 * Story 160 fixture runner for a php runtime (CI/local).
 * Usage: php run-fixtures.php ; exit 0 only if every case holds.
 * Fixture secret below is a test value, not a real key.
 *
 * @package ChillySweepRoute
 */

declare(strict_types=1);

require_once __DIR__ . '/../src/SweepRouteCore.php';

use ChillySweepRoute\SweepRouteCore;

$fail  = 0;
$check = static function ( string $name, bool $ok ) use ( &$fail ): void {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . PHP_EOL;
	if ( ! $ok ) {
		++$fail;
	}
};

$check( 'amount 10.00 to units', '10000000' === SweepRouteCore::to_smallest_units( '10.00' ) );
$check( 'amount exact trailing zeros', '10000000' === SweepRouteCore::to_smallest_units( '10.0000000' ) );
$check( 'amount would round refused', null === SweepRouteCore::to_smallest_units( '10.0000001' ) );
$check( 'amount negative refused', null === SweepRouteCore::to_smallest_units( '-1' ) );
$check( 'endpoint https allowlisted', SweepRouteCore::validate_endpoint( 'https://sweeproute-cloud-worker.sohail-adnan-c17.workers.dev/v1/invoices', array( SweepRouteCore::DEFAULT_HOST ) ) );
$check( 'endpoint http refused', ! SweepRouteCore::validate_endpoint( 'http://sweeproute-cloud-worker.sohail-adnan-c17.workers.dev/v1/invoices', array( SweepRouteCore::DEFAULT_HOST ) ) );
$check( 'endpoint other host refused', ! SweepRouteCore::validate_endpoint( 'https://evil.example/v1/invoices', array( SweepRouteCore::DEFAULT_HOST ) ) );
$check( 'endpoint ip refused', ! SweepRouteCore::validate_endpoint( 'https://169.254.169.254/latest', array( '169.254.169.254' ) ) );
$check( 'endpoint userinfo refused', ! SweepRouteCore::validate_endpoint( 'https://a:b@sweeproute-cloud-worker.sohail-adnan-c17.workers.dev/v1/invoices', array( SweepRouteCore::DEFAULT_HOST ) ) );

$recipient = '0x70997970C51812dc3A010C7d01b50e0d17dc79C8';
$operator  = '0x3C44CdDdB6a900fa2b585dd299e03d12FA4293BC';
$fixture_value    = str_repeat( 'x', 32 ); // Fixture value, not a real key.
$payload   = SweepRouteCore::invoice_payload( 42, '10000000', $recipient, $operator, 'https://test2.blackbyte.net/wp-json/chilly-sweeproute/v1/webhook', $fixture_value );
$check( 'payload real schema', null !== $payload && 84532 === $payload['chainId'] && 'test2-order-42' === $payload['terms']['orderId'] && '10000000' === $payload['terms']['minGrossAmount'] );
$check( 'payload short secret refused', null === SweepRouteCore::invoice_payload( 42, '10000000', $recipient, $operator, 'https://test2.blackbyte.net/hook', 'short' ) );
$check( 'payload http webhook refused', null === SweepRouteCore::invoice_payload( 42, '10000000', $recipient, $operator, 'http://test2.blackbyte.net/hook', $fixture_value ) );

$salt      = '0x' . str_repeat( 'a', 64 );
$token_key = 'token';
$body = array(
	'id'                => $salt,
	'salt'              => $salt,
	'chainId'           => 84532,
	'orderId'           => 'test2-order-42',
	'recipient'         => $recipient,
	'operatorCollector' => $operator,
	$token_key          => SweepRouteCore::TOKEN_ADDRESS,
	'expectedDecimals'  => 6,
	'expectedAmount'    => '10000000',
	'minGrossAmount'    => '10000000',
	'depositAddress'    => '0x327B543CfecbBB9D9735f802AC8F9E4318033936',
	'status'            => 'pending',
);
$check( 'invoice response ok', '0x327B543CfecbBB9D9735f802AC8F9E4318033936' === SweepRouteCore::validate_invoice_response( $body, 42, '10000000', $recipient, $operator ) );
$bad = $body;
$bad['expectedAmount'] = '999';
$check( 'invoice amount mismatch refused', null === SweepRouteCore::validate_invoice_response( $bad, 42, '10000000', $recipient, $operator ) );
$bad = $body;
$bad['chainId'] = 8453;
$check( 'invoice mainnet refused', null === SweepRouteCore::validate_invoice_response( $bad, 42, '10000000', $recipient, $operator ) );

$now       = 1800000000;
$event     = array(
	'eventId'        => 'payment.confirmed:' . $salt,
	'event'          => 'payment.confirmed',
	'invoiceId'      => $salt,
	'chainId'        => 84532,
	'receivedAmount' => '10000000',
	'confirmations'  => 3,
);
$raw       = (string) json_encode( $event );
$signature = 't=' . $now . ',v1=' . hash_hmac( 'sha256', $now . '.' . $raw, $fixture_value );
$check( 'signature ok', SweepRouteCore::verify_signature( $signature, $raw, $fixture_value, $now ) );
$check( 'signature tampered refused', ! SweepRouteCore::verify_signature( $signature, $raw . ' ', $fixture_value, $now ) );
$check( 'signature stale refused', ! SweepRouteCore::verify_signature( $signature, $raw, $fixture_value, $now + 301 ) );
$check( 'signature duplicate field refused', ! SweepRouteCore::verify_signature( $signature . ',t=' . $now, $raw, $fixture_value, $now ) );
$check( 'webhook ok', 'ok' === SweepRouteCore::classify_webhook( $event, $salt, '10000000' ) );
$under = $event;
$under['receivedAmount'] = '9999999';
$check( 'webhook underpaid', 'underpaid' === SweepRouteCore::classify_webhook( $under, $salt, '10000000' ) );
$over = $event;
$over['receivedAmount'] = '10000001';
$check( 'webhook overpaid', 'overpaid' === SweepRouteCore::classify_webhook( $over, $salt, '10000000' ) );
$wrong = $event;
$wrong['chainId'] = 8453;
$check( 'webhook wrong chain', 'wrong_chain' === SweepRouteCore::classify_webhook( $wrong, $salt, '10000000' ) );

exit( $fail > 0 ? 1 : 0 );
