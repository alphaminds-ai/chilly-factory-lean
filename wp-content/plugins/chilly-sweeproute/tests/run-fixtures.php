<?php
/**
 * Story 161 operator fixture runner for a php runtime (CI/local).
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
$check( 'endpoint https allowlisted', SweepRouteCore::validate_endpoint( 'https://operator-testnet.blackbyte.net/api/v1/invoices', array( SweepRouteCore::DEFAULT_HOST ) ) );
$check( 'endpoint http refused', ! SweepRouteCore::validate_endpoint( 'http://operator-testnet.blackbyte.net/api/v1/invoices', array( SweepRouteCore::DEFAULT_HOST ) ) );
$check( 'endpoint other host refused', ! SweepRouteCore::validate_endpoint( 'https://evil.example/api/v1/invoices', array( SweepRouteCore::DEFAULT_HOST ) ) );
$check( 'endpoint ip refused', ! SweepRouteCore::validate_endpoint( 'https://169.254.169.254/latest', array( '169.254.169.254' ) ) );
$check( 'endpoint cloud worker refused even allowlisted', ! SweepRouteCore::validate_endpoint( 'https://sweeproute-cloud-worker.sohail-adnan-c17.workers.dev/api/v1/invoices', array( 'sweeproute-cloud-worker.sohail-adnan-c17.workers.dev' ) ) );
$check( 'endpoint cloud custom domain refused even allowlisted', ! SweepRouteCore::validate_endpoint( 'https://sweeproute-testnet.blackbyte.net/api/v1/invoices', array( 'sweeproute-testnet.blackbyte.net' ) ) );
$check( 'endpoint userinfo refused', ! SweepRouteCore::validate_endpoint( 'https://a:b@operator-testnet.blackbyte.net/api/v1/invoices', array( SweepRouteCore::DEFAULT_HOST ) ) );

$recipient = '0x70997970C51812dc3A010C7d01b50e0d17dc79C8';
$operator  = '0x3C44CdDdB6a900fa2b585dd299e03d12FA4293BC';
$fixture_value    = str_repeat( 'x', 32 ); // Fixture value, not a real key.
$payload   = SweepRouteCore::invoice_payload( 42, '10000000' );
$check( 'payload real schema', null !== $payload && 84532 === $payload['chainId'] && 'test2-order-42' === $payload['orderId'] && '10000000' === $payload['baseAmount'] && 60 === $payload['expiresMinutes'] );
$check( 'payload zero amount refused', null === SweepRouteCore::invoice_payload( 42, '0' ) );
$check( 'payload bad order refused', null === SweepRouteCore::invoice_payload( 0, '10000000' ) );

$salt      = '11111111-2222-4333-8444-555555555555';
$body = array(
	'payment' => array(
		'id'             => $salt,
		'chainId'        => 84532,
		'orderId'        => 'test2-order-42',
		'tokenAddress'   => SweepRouteCore::USDC_CONTRACT,
		'tokenDecimals'  => 6,
		'baseAmount'     => '10000000',
		'expectedAmount' => '10000000',
		'depositAddress' => '0x327B543CfecbBB9D9735f802AC8F9E4318033936',
		'status'         => 'pending',
		'receivedAmount' => '0',
		'feePayerMode'   => 'merchant_absorbs',
		'platformFee'    => '1100000',
		'operatorFee'    => '100000',
		'netAmount'      => '8800000',
	),
	'checkoutUrl' => '/#checkout/' . $salt,
);
$check( 'invoice response ok', '0x327B543CfecbBB9D9735f802AC8F9E4318033936' === SweepRouteCore::validate_invoice_response( $body, 42, '10000000' ) );
$bad = $body;
$bad['payment']['expectedAmount'] = '999';
$check( 'invoice amount mismatch refused', null === SweepRouteCore::validate_invoice_response( $bad, 42, '10000000' ) );
$bad = $body;
$bad['payment']['chainId'] = 8453;
$check( 'invoice mainnet refused', null === SweepRouteCore::validate_invoice_response( $bad, 42, '10000000' ) );
$cap = SweepRouteCore::MAX_INVOICE_RESPONSE_BYTES;
$check( 'invoice response at cap ok', SweepRouteCore::invoice_response_size_ok( $cap, (string) $cap ) );
$check( 'invoice response cap plus one refused', ! SweepRouteCore::invoice_response_size_ok( $cap + 1, null ) );
$check( 'invoice response content length over cap refused', ! SweepRouteCore::invoice_response_size_ok( 10, (string) ( $cap + 1 ) ) );
$check( 'invoice response content length huge refused', ! SweepRouteCore::invoice_response_size_ok( 10, '99999999999999999999' ) );
$check( 'invoice response content length garbage refused', ! SweepRouteCore::invoice_response_size_ok( 10, '12x' ) );
$check( 'invoice response content length repeated refused', ! SweepRouteCore::invoice_response_size_ok( 10, array( '10', '10' ) ) );
$check( 'invoice response no content length ok', SweepRouteCore::invoice_response_size_ok( 10, null ) );

$now       = 1800000000;
$event     = array(
	'eventId'        => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee',
	'event'          => 'payment.complete',
	'paymentId'      => $salt,
	'chainId'        => 84532,
	'receivedAmount' => '10000000',
	'confirmations'  => 3,
	'tokenAddress'   => SweepRouteCore::USDC_CONTRACT,
	'tokenDecimals'  => 6,
);
$raw       = (string) json_encode( $event );
$signature = 't=' . $now . ',v1=' . hash_hmac( 'sha256', $now . '.' . $raw, $fixture_value );
$check( 'signature ok', SweepRouteCore::verify_signature( $signature, $raw, $fixture_value, $now ) );
$check( 'signature tampered refused', ! SweepRouteCore::verify_signature( $signature, $raw . ' ', $fixture_value, $now ) );
$check( 'signature stale refused', ! SweepRouteCore::verify_signature( $signature, $raw, $fixture_value, $now + 301 ) );
$check( 'signature duplicate field refused', ! SweepRouteCore::verify_signature( $signature . ',t=' . $now, $raw, $fixture_value, $now ) );
$check( 'webhook ok', 'ok' === SweepRouteCore::classify_webhook( $event, $salt, '10000000', $event['eventId'] ) );
// Non-completion node events: signed sweep/expired notices carry no
// paymentId (sweep) and must ack 200 ignored, never 400, never complete.
foreach ( array( 'sweep.submitted', 'sweep.confirmed', 'sweep.failed', 'payment.expired' ) as $ack_event ) {
	$ack = array( 'eventId' => $event['eventId'], 'event' => $ack_event, 'batchId' => $salt );
	$check( 'webhook ack ' . $ack_event, 'ack' === SweepRouteCore::classify_ack_event( $ack, $event['eventId'] ) );
}
$ack = array( 'eventId' => $event['eventId'], 'event' => 'sweep.unknown' );
$check( 'webhook unknown event refused', 'unsupported_event' === SweepRouteCore::classify_ack_event( $ack, $event['eventId'] ) );
$ack = array( 'eventId' => $event['eventId'], 'event' => 'payment.complete' );
$check( 'webhook complete is not ack', 'unsupported_event' === SweepRouteCore::classify_ack_event( $ack, $event['eventId'] ) );
$ack = array( 'eventId' => $event['eventId'], 'event' => 'sweep.confirmed' );
$check( 'webhook ack header mismatch refused', 'bad_event_id' === SweepRouteCore::classify_ack_event( $ack, 'bbbbbbbb-cccc-4ddd-8eee-ffffffffffff' ) );
$ack = array( 'event' => 'sweep.confirmed' );
$check( 'webhook ack missing event id refused', 'bad_event_id' === SweepRouteCore::classify_ack_event( $ack, $event['eventId'] ) );
$under = $event;
$under['receivedAmount'] = '9999999';
$check( 'webhook underpaid', 'underpaid' === SweepRouteCore::classify_webhook( $under, $salt, '10000000', $under['eventId'] ) );
$over = $event;
$over['receivedAmount'] = '10000001';
$check( 'webhook overpaid', 'overpaid' === SweepRouteCore::classify_webhook( $over, $salt, '10000000', $over['eventId'] ) );
$wrong = $event;
$wrong['chainId'] = 8453;
$coin = $event;
$coin['tokenAddress'] = '0x000000000000000000000000000000000000dEaD';
$check( 'webhook wrong coin refused', 'wrong_token' === SweepRouteCore::classify_webhook( $coin, $salt, '10000000', $coin['eventId'] ) );
$coin = $event;
unset( $coin['tokenAddress'] );
$check( 'webhook missing coin refused', 'wrong_token' === SweepRouteCore::classify_webhook( $coin, $salt, '10000000', $coin['eventId'] ) );
$coin = $event;
$coin['tokenDecimals'] = 18;
$check( 'webhook wrong token decimals refused', 'wrong_token' === SweepRouteCore::classify_webhook( $coin, $salt, '10000000', $coin['eventId'] ) );
$check( 'webhook header event id mismatch refused', 'bad_event_id' === SweepRouteCore::classify_webhook( $event, $salt, '10000000', 'bbbbbbbb-cccc-4ddd-8eee-ffffffffffff' ) );
$check( 'webhook header event id missing refused', 'bad_event_id' === SweepRouteCore::classify_webhook( $event, $salt, '10000000', '' ) );
$check( 'webhook wrong chain', 'wrong_chain' === SweepRouteCore::classify_webhook( $wrong, $salt, '10000000', $wrong['eventId'] ) );

// Security repair: confirmations int >= 1, secret >= 16 on verify.
$conf = $event;
$conf['confirmations'] = 0;
$check( 'webhook confirmations zero refused', 'bad_confirmations' === SweepRouteCore::classify_webhook( $conf, $salt, '10000000', $conf['eventId'] ) );
$conf = $event;
unset( $conf['confirmations'] );
$check( 'webhook confirmations missing refused', 'bad_confirmations' === SweepRouteCore::classify_webhook( $conf, $salt, '10000000', $conf['eventId'] ) );
$conf = $event;
$conf['confirmations'] = '3';
$check( 'webhook confirmations string refused', 'bad_confirmations' === SweepRouteCore::classify_webhook( $conf, $salt, '10000000', $conf['eventId'] ) );
$short_sig = 't=' . $now . ',v1=' . hash_hmac( 'sha256', $now . '.' . $raw, 'short' );
$check( 'signature short secret refused', ! SweepRouteCore::verify_signature( $short_sig, $raw, 'short', $now ) );

// Security repair HIGH: webhook binds to current order state.
// Args: method, currency, status, is_paid, has_date_paid, chain meta, current units, expected units.
$guard = static fn ( string $m, string $c, string $s, bool $p, string $chain, ?string $cur, string $exp, bool $dp = false, string $txn = '' ): string =>
	SweepRouteCore::webhook_order_verdict( $m, $c, $s, $p, $dp, $txn, $chain, $cur, $exp );
$check( 'webhook guard payable ok', 'ok' === $guard( 'chilly_sweeproute', 'USD', 'on-hold', false, '84532', '10000000', '10000000' ) );
$check( 'webhook guard pending ok', 'ok' === $guard( 'chilly_sweeproute', 'USD', 'pending', false, '84532', '10000000', '10000000' ) );
$check( 'webhook guard failed refused no resurrection', 'order_not_payable' === $guard( 'chilly_sweeproute', 'USD', 'failed', false, '84532', '10000000', '10000000' ) );
$check( 'webhook guard wrong method', 'wrong_payment_method' === $guard( 'cod', 'USD', 'on-hold', false, '84532', '10000000', '10000000' ) );
$check( 'webhook guard wrong currency', 'wrong_currency' === $guard( 'chilly_sweeproute', 'EUR', 'on-hold', false, '84532', '10000000', '10000000' ) );
$check( 'webhook guard completed refused', 'order_not_payable' === $guard( 'chilly_sweeproute', 'USD', 'completed', true, '84532', '10000000', '10000000' ) );
$check( 'webhook guard processing refused', 'order_not_payable' === $guard( 'chilly_sweeproute', 'USD', 'processing', true, '84532', '10000000', '10000000' ) );
$check( 'webhook guard cancelled refused', 'order_not_payable' === $guard( 'chilly_sweeproute', 'USD', 'cancelled', false, '84532', '10000000', '10000000' ) );
$check( 'webhook guard refunded refused', 'order_not_payable' === $guard( 'chilly_sweeproute', 'USD', 'refunded', false, '84532', '10000000', '10000000' ) );
$check( 'webhook guard paid flag refused', 'order_not_payable' === $guard( 'chilly_sweeproute', 'USD', 'pending', true, '84532', '10000000', '10000000' ) );
$check( 'webhook guard wrong chain meta', 'wrong_chain_meta' === $guard( 'chilly_sweeproute', 'USD', 'on-hold', false, '8453', '10000000', '10000000' ) );
$check( 'webhook guard missing chain meta', 'wrong_chain_meta' === $guard( 'chilly_sweeproute', 'USD', 'on-hold', false, '', '10000000', '10000000' ) );
$check( 'webhook guard total changed refused', 'order_total_mismatch' === $guard( 'chilly_sweeproute', 'USD', 'on-hold', false, '84532', '12000000', '10000000' ) );
$check( 'webhook guard total unparseable refused', 'order_total_mismatch' === $guard( 'chilly_sweeproute', 'USD', 'on-hold', false, '84532', null, '10000000' ) );
$check( 'webhook guard expected malformed refused', 'order_total_mismatch' === $guard( 'chilly_sweeproute', 'USD', 'on-hold', false, '84532', '10000000', '' ) );

// Security repair MEDIUM: process_payment order-state guard.
// Args: needs_payment, is_paid, status, method, existing invoice id, has_date_paid.
$pguard = static fn ( bool $needs, bool $paid, string $s, string $m, string $inv, bool $dp = false ): string =>
	SweepRouteCore::process_payment_verdict( $needs, $paid, $dp, $s, $m, $inv );
$check( 'process guard needs payment ok', 'ok' === $pguard( true, false, 'pending', 'chilly_sweeproute', '' ) );
$check( 'process guard failed retry ok', 'ok' === $pguard( true, false, 'failed', 'chilly_sweeproute', $salt ) );
$check( 'process guard on-hold own invoice ok', 'ok' === $pguard( false, false, 'on-hold', 'chilly_sweeproute', $salt ) );
$check( 'process guard processing refused', 'already_paid' === $pguard( false, true, 'processing', 'chilly_sweeproute', $salt ) );
$check( 'process guard completed refused', 'already_paid' === $pguard( false, true, 'completed', 'chilly_sweeproute', $salt ) );
$check( 'process guard cancelled refused', 'order_not_payable' === $pguard( false, false, 'cancelled', 'chilly_sweeproute', '' ) );
$check( 'process guard paid refused', 'already_paid' === $pguard( true, true, 'pending', 'chilly_sweeproute', '' ) );
$check( 'process guard on-hold foreign refused', 'wrong_payment_method' === $pguard( false, false, 'on-hold', 'cod', '' ) );
$check( 'process guard on-hold no invoice refused', 'order_not_payable' === $pguard( false, false, 'on-hold', 'chilly_sweeproute', '' ) );
$check( 'process guard on-hold malformed invoice refused', 'order_not_payable' === $pguard( false, false, 'on-hold', 'chilly_sweeproute', 'not-an-invoice' ) );


// Repair: date_paid blocks both guards even when is_paid is false.
$check( 'webhook guard date paid refused', 'order_not_payable' === $guard( 'chilly_sweeproute', 'USD', 'on-hold', false, '84532', '10000000', '10000000', true ) );
$check( 'process guard date paid refused', 'already_paid' === $pguard( true, false, 'pending', 'chilly_sweeproute', '', true ) );
$check( 'process guard needs payment foreign refused', 'wrong_payment_method' === $pguard( true, false, 'pending', 'cod', '' ) );
$check( 'process guard cancelled after invoice refused', 'order_not_payable' === $pguard( false, false, 'cancelled', 'chilly_sweeproute', $salt ) );

// Repair: retry binding to the stored invoice.
$deposit_addr = '0x327B543CfecbBB9D9735f802AC8F9E4318033936';
$bind = static fn ( string $ei, string $ee, string $ed, string $er, string $ni, string $ne, string $nd, string $nr ): string =>
	SweepRouteCore::retry_binding_verdict( $ei, $ee, $ed, $er, $ni, $ne, $nd, $nr );
$check( 'retry binding first attempt ok', 'ok' === $bind( '', '', '', '', $salt, '10000000', $deposit_addr, $recipient ) );
$check( 'retry binding same invoice ok', 'ok' === $bind( $salt, '10000000', $deposit_addr, $recipient, $salt, '10000000', strtolower( $deposit_addr ), strtolower( $recipient ) ) );
$check( 'retry binding invoice changed refused', 'invoice_binding_mismatch' === $bind( $salt, '10000000', $deposit_addr, $recipient, '0x' . str_repeat( 'b', 64 ), '10000000', $deposit_addr, $recipient ) );
$check( 'retry binding expected changed refused', 'invoice_binding_mismatch' === $bind( $salt, '10000000', $deposit_addr, $recipient, $salt, '12000000', $deposit_addr, $recipient ) );
$check( 'retry binding deposit changed refused', 'invoice_binding_mismatch' === $bind( $salt, '10000000', $deposit_addr, $recipient, $salt, '10000000', $recipient, $recipient ) );
$check( 'retry binding recipient changed refused', 'invoice_binding_mismatch' === $bind( $salt, '10000000', $deposit_addr, $recipient, $salt, '10000000', $deposit_addr, $operator ) );

// Repair: webhook claim timestamp, unique attempt, stale takeover.
$attempt_a = str_repeat( 'a', 32 );
$attempt_b = str_repeat( 'b', 32 );
$claim_a   = SweepRouteCore::claim_value( 42, $now, $attempt_a );
$claim_b   = SweepRouteCore::claim_value( 42, $now, $attempt_b );
$check( 'claim value unique per attempt', $claim_a !== $claim_b );
$check( 'claim fresh not stale', ! SweepRouteCore::claim_is_stale( $claim_a, $now + 10 ) );
$check( 'claim stale at ttl', SweepRouteCore::claim_is_stale( $claim_a, $now + SweepRouteCore::CLAIM_TTL_SECONDS ) );
$check( 'claim legacy value stale', SweepRouteCore::claim_is_stale( '42', $now ) );
$check( 'claim malformed stale', SweepRouteCore::claim_is_stale( '42|soon|nope', $now ) );
$check( 'claim far future stale', SweepRouteCore::claim_is_stale( $claim_a, $now - SweepRouteCore::CLAIM_TTL_SECONDS ) );

// Repair: deposit instructions reachable on order-received page:
// on-hold is a payable/instruction status, never order-pay only.
$instruction_status = static fn ( string $s ): bool => in_array( $s, SweepRouteCore::PAYABLE_STATUSES, true );
$check( 'instructions status on-hold reachable', $instruction_status( 'on-hold' ) && ! $instruction_status( 'cancelled' ) );

// Repair 10: test2 host gate, pinned paths, fee terms evidence.
$check( 'test2 host exact ok', SweepRouteCore::is_test2_host( 'test2.blackbyte.net' ) );
$check( 'test2 host live refused', ! SweepRouteCore::is_test2_host( 'chilly.red' ) );
$check( 'test2 host subdomain refused', ! SweepRouteCore::is_test2_host( 'evil.test2.blackbyte.net' ) );
$check( 'endpoint wrong path refused', ! SweepRouteCore::validate_endpoint( 'https://operator-testnet.blackbyte.net/api/projects', array( SweepRouteCore::DEFAULT_HOST ) ) );
$check( 'endpoint query refused', ! SweepRouteCore::validate_endpoint( 'https://operator-testnet.blackbyte.net/api/v1/invoices?x=1', array( SweepRouteCore::DEFAULT_HOST ) ) );
$check( 'webhook url exact ok', SweepRouteCore::validate_webhook_url( 'https://test2.blackbyte.net/wp-json/chilly-sweeproute/v1/webhook' ) );
$check( 'webhook url localhost refused', ! SweepRouteCore::validate_webhook_url( 'https://localhost/wp-json/chilly-sweeproute/v1/webhook' ) );
$check( 'webhook url live refused', ! SweepRouteCore::validate_webhook_url( 'https://chilly.red/wp-json/chilly-sweeproute/v1/webhook' ) );
$check( 'webhook url wrong path refused', ! SweepRouteCore::validate_webhook_url( 'https://test2.blackbyte.net/hook' ) );
$check( 'payload malformed amount refused', null === SweepRouteCore::invoice_payload( 42, '10.5' ) );
$bad = $body;
$bad['payment']['feePayerMode'] = 'customer_pays';
$check( 'invoice customer pays refused', null === SweepRouteCore::validate_invoice_response( $bad, 42, '10000000' ) );
$bad = $body;
$bad['payment']['platformFee'] = '1100001';
$check( 'invoice split mismatch refused', null === SweepRouteCore::validate_invoice_response( $bad, 42, '10000000' ) );
$bad = $body;
unset( $bad['payment']['netAmount'] );
$check( 'invoice split missing refused', null === SweepRouteCore::validate_invoice_response( $bad, 42, '10000000' ) );
$check( 'fee terms evidence parsed', '1100000' === ( SweepRouteCore::fee_terms( $body )['platformFee'] ?? null ) );

// Repair: exact test2 host gate, wrong hosts fail closed. Strict
// string equality: no case folding, trailing dot or whitespace.
$check( 'test2 host wrong host refused', ! SweepRouteCore::is_test2_host( 'example.com' ) );
$check( 'test2 host uppercase refused', ! SweepRouteCore::is_test2_host( 'TEST2.BLACKBYTE.NET' ) );
$check( 'test2 host trailing dot refused', ! SweepRouteCore::is_test2_host( 'test2.blackbyte.net.' ) );
$check( 'test2 host whitespace refused', ! SweepRouteCore::is_test2_host( ' test2.blackbyte.net' ) );
$check( 'test2 host empty refused', ! SweepRouteCore::is_test2_host( '' ) );
$check( 'test2 host suffix refused', ! SweepRouteCore::is_test2_host( 'test2.blackbyte.net.evil.example' ) );
$check( 'test2 host port refused', ! SweepRouteCore::is_test2_host( 'test2.blackbyte.net:443' ) );
$check( 'webhook url wrong host refused', ! SweepRouteCore::validate_webhook_url( 'https://example.com/wp-json/chilly-sweeproute/v1/webhook' ) );
$check( 'payload negative amount refused', null === SweepRouteCore::invoice_payload( 42, '-5' ) );

// Repair: post-remote reload binding (invoice meta swapped/deleted
// during the remote call must fail closed, never silently rebind).
$other_invoice = '99999999-8888-4777-8666-555555555555';
$reload = static fn ( string $pi, string $pe, string $pd, string $pr, string $fi, string $fe, string $fd, string $fr ): string =>
	SweepRouteCore::reload_binding_verdict( $pi, $pe, $pd, $pr, $fi, $fe, $fd, $fr, $salt, '10000000', $deposit_addr, $recipient );
$check( 'reload binding first attempt empty ok', 'ok' === $reload( '', '', '', '', '', '', '', '' ) );
$check( 'reload binding first attempt concurrent same ok', 'ok' === $reload( '', '', '', '', $salt, '10000000', $deposit_addr, $recipient ) );
$check( 'reload binding first attempt foreign invoice refused', 'invoice_binding_mismatch' === $reload( '', '', '', '', $other_invoice, '10000000', $deposit_addr, $recipient ) );
$check( 'reload binding retry unchanged ok', 'ok' === $reload( $salt, '10000000', $deposit_addr, $recipient, $salt, '10000000', $deposit_addr, $recipient ) );
$check( 'reload binding invoice swapped refused', 'invoice_binding_mismatch' === $reload( $salt, '10000000', $deposit_addr, $recipient, $other_invoice, '10000000', $deposit_addr, $recipient ) );
$check( 'reload binding invoice deleted refused', 'invoice_binding_mismatch' === $reload( $salt, '10000000', $deposit_addr, $recipient, '', '', '', '' ) );
$check( 'reload binding expected swapped refused', 'invoice_binding_mismatch' === $reload( $salt, '10000000', $deposit_addr, $recipient, $salt, '12000000', $deposit_addr, $recipient ) );
$check( 'reload binding deposit swapped refused', 'invoice_binding_mismatch' === $reload( $salt, '10000000', $deposit_addr, $recipient, $salt, '10000000', $recipient, $recipient ) );

// Repair: claim ownership re-verified from the raw database value;
// a stale holder after takeover is never the owner, and a corrupted
// non-string (serialized) stored claim is never owned either.
$check( 'claim owned exact ok', SweepRouteCore::claim_is_owned( $claim_a, $claim_a ) );
$check( 'claim owned takeover refused', ! SweepRouteCore::claim_is_owned( $claim_b, $claim_a ) );
$check( 'claim owned missing refused', ! SweepRouteCore::claim_is_owned( '', $claim_a ) );
$check( 'claim owned serialized refused', ! SweepRouteCore::claim_is_owned( 'a:0:{}', $claim_a ) );
$check( 'claim serialized stale takeoverable', SweepRouteCore::claim_is_stale( 'a:0:{}', $now ) );


// Repair: expiry window, split evidence, swept reconciliation.
$check( 'expiry inside window ok', 'ok' === SweepRouteCore::expiry_verdict( (string) $now, $now + 3600 ) );
$check( 'expiry after window refused', 'invoice_expired' === SweepRouteCore::expiry_verdict( (string) $now, $now + 3601 ) );
$check( 'expiry missing time refused', 'invoice_time_missing' === SweepRouteCore::expiry_verdict( '', $now ) );
$check( 'expiry malformed time refused', 'invoice_time_invalid' === SweepRouteCore::expiry_verdict( 'soon', $now ) );
$check( 'expiry future time refused', 'invoice_time_invalid' === SweepRouteCore::expiry_verdict( (string) ( $now + 301 ), $now ) );
$split = SweepRouteCore::split_quote( $body, '10000000' );
$check( 'split golden merchant operator platform', null !== $split && '8800000' === $split['merchant'] && '100000' === $split['operator'] && '1100000' === $split['platform'] );
$check( 'split sum exact', SweepRouteCore::split_sum_matches( '8800000', '100000', '1100000', '10000000' ) );
$check( 'split sum mismatch refused', ! SweepRouteCore::split_sum_matches( '8800000', '100000', '1100001', '10000000' ) );
$check( 'split sum malformed refused', ! SweepRouteCore::split_sum_matches( '', '100000', '1100000', '10000000' ) );
$ceil_body = $body;
$ceil_body['payment']['platformFee'] = '101';
$ceil_body['payment']['operatorFee'] = '101';
$ceil_body['payment']['netAmount'] = '9799';
$ceil_split = SweepRouteCore::split_quote( $ceil_body, '10001' );
$check( 'split ceiling bps fee', null !== $ceil_split && '101' === $ceil_split['platform'] && '101' === $ceil_split['operator'] && '9799' === $ceil_split['merchant'] );
$zero_body = $body;
$zero_body['payment']['netAmount'] = '0';
$check( 'split zero operator fee refused', null === SweepRouteCore::split_quote( $zero_body, '10000000' ) );
$zero_body = $body;
$zero_body['payment']['platformFee'] = '0';
$check( 'split zero platform fee refused', null === SweepRouteCore::split_quote( $zero_body, '10000000' ) );
$seize_body = $body;
$check( 'split fees seize amount refused', null === SweepRouteCore::split_quote( $seize_body, '1000000' ) );
$swept = $body;
$swept['payment']['status'] = 'complete';
$swept['payment']['receivedAmount'] = '10000000';
$check( 'invoice complete exact accepted', null !== SweepRouteCore::validate_invoice_response( $swept, 42, '10000000' ) );
$swept['payment']['receivedAmount'] = '9999999';
$check( 'invoice complete short refused', null === SweepRouteCore::validate_invoice_response( $swept, 42, '10000000' ) );
$confirmed = $body;
$confirmed['payment']['status'] = 'complete';
$confirmed['payment']['receivedAmount'] = '0';
$check( 'invoice complete unpaid refused', null === SweepRouteCore::validate_invoice_response( $confirmed, 42, '10000000' ) );

// Repair: invoice payment state and creation-time verdicts.
$check( 'invoice pending zero awaiting', 'awaiting' === SweepRouteCore::invoice_payment_verdict( 'pending', '0', '10000000' ) );
$check( 'invoice pending funded manual', 'manual_review' === SweepRouteCore::invoice_payment_verdict( 'pending', '1', '10000000' ) );
$check( 'invoice confirming partial', 'confirming_partial' === SweepRouteCore::invoice_payment_verdict( 'confirming', '5000000', '10000000' ) );
$check( 'invoice confirming exact', 'confirming_exact' === SweepRouteCore::invoice_payment_verdict( 'confirming', '10000000', '10000000' ) );
$check( 'invoice confirming over', 'confirming_over' === SweepRouteCore::invoice_payment_verdict( 'confirming', '10000001', '10000000' ) );
$check( 'invoice confirming zero manual', 'manual_review' === SweepRouteCore::invoice_payment_verdict( 'confirming', '0', '10000000' ) );
$check( 'invoice complete exact paid', 'paid_exact' === SweepRouteCore::invoice_payment_verdict( 'complete', '10000000', '10000000' ) );
$check( 'invoice complete short manual', 'manual_review' === SweepRouteCore::invoice_payment_verdict( 'complete', '9999999', '10000000' ) );
$check( 'invoice unknown status manual', 'manual_review' === SweepRouteCore::invoice_payment_verdict( 'expired', '0', '10000000' ) );
$check( 'creation stored kept', 'keep_stored' === SweepRouteCore::creation_time_verdict( '1800000000', '10000000' ) );
$check( 'creation first attempt zero set', 'set_attempt_time' === SweepRouteCore::creation_time_verdict( '', '0' ) );
$check( 'creation funded unbound manual', 'manual_no_creation_time' === SweepRouteCore::creation_time_verdict( '', '1' ) );


// Repair: canonical invoice id (uppercase hex is the same invoice).
$upper_salt = strtoupper( $salt );
$check( 'canonical invoice uppercase lowered', $salt === SweepRouteCore::canonical_invoice_id( $upper_salt ) );
$check( 'canonical invoice invalid empty', '' === SweepRouteCore::canonical_invoice_id( 'not-a-uuid' ) );
$check( 'invoice id equals any case', SweepRouteCore::invoice_id_equals( $salt, $upper_salt ) );
$check( 'invoice id equals different refused', ! SweepRouteCore::invoice_id_equals( $salt, $other_invoice ) );
$check( 'invoice id equals invalid refused', ! SweepRouteCore::invoice_id_equals( '', '' ) );
$upper_body = $body;
$upper_body['payment']['id'] = $upper_salt;
$check( 'invoice response uppercase id ok', null !== SweepRouteCore::validate_invoice_response( $upper_body, 42, '10000000' ) );
$upper_event = $event;
$upper_event['paymentId'] = $upper_salt;
$check( 'webhook uppercase invoice ok', 'ok' === SweepRouteCore::classify_webhook( $upper_event, $salt, '10000000', $upper_event['eventId'] ) );
$check( 'retry binding uppercase invoice ok', 'ok' === $bind( $upper_salt, '10000000', $deposit_addr, $recipient, $salt, '10000000', $deposit_addr, $recipient ) );
$check( 'reload binding uppercase invoice ok', 'ok' === $reload( $upper_salt, '10000000', $deposit_addr, $recipient, $salt, '10000000', $deposit_addr, $recipient ) );
$check( 'webhook guard transaction present refused', 'transaction_id_present' === $guard( 'chilly_sweeproute', 'USD', 'on-hold', false, '84532', '10000000', '10000000', false, 'foreign-txn' ) );

// Story 162: modular flags. Off by default, exactly boolean true
// enables, dependencies enforced, webhook may drain alone.
$mods = static fn ( array $flags ): array => SweepRouteCore::modules_from( $flags );
$all_on = array(
	'operator_client' => true,
	'gateway'         => true,
	'webhook'         => true,
	'blocks'          => true,
);
$all_off = array(
	'operator_client' => false,
	'gateway'         => false,
	'webhook'         => false,
	'blocks'          => false,
);
$check( 'modules off profile', $all_off === $mods( array() ) );
$minimal = $all_on;
$minimal['blocks'] = false;
$check( 'modules minimal profile', $minimal === $mods( array( 'operator_client' => true, 'gateway' => true, 'webhook' => true ) ) );
$check( 'modules all profile', $all_on === $mods( $all_on ) );
$one_off = $all_on;
$one_off['gateway'] = false;
$one_off['blocks']  = false;
$check( 'modules gateway off removes blocks', $one_off === $mods( array_merge( $all_on, array( 'gateway' => false ) ) ) );
$one_off = $all_on;
$one_off['operator_client'] = false;
$one_off['gateway']         = false;
$one_off['blocks']          = false;
$check( 'modules operator off removes gateway and blocks', $one_off === $mods( array_merge( $all_on, array( 'operator_client' => false ) ) ) );
$one_off = $all_on;
$one_off['webhook'] = false;
$check( 'modules webhook off alone', $one_off === $mods( array_merge( $all_on, array( 'webhook' => false ) ) ) );
$check( 'modules blocks off alone', $minimal === $mods( array_merge( $all_on, array( 'blocks' => false ) ) ) );
$drain = $all_off;
$drain['webhook'] = true;
$check( 'modules webhook drain alone', $drain === $mods( array( 'webhook' => true ) ) );
$operator_only = $all_off;
$operator_only['operator_client'] = true;
$check( 'modules blocks without gateway refused', $operator_only === $mods( array( 'operator_client' => true, 'blocks' => true ) ) );
$check( 'modules gateway without operator refused', $all_off === $mods( array( 'gateway' => true ) ) );
$check( 'modules string flag refused', $all_off === $mods( array( 'operator_client' => 'yes', 'gateway' => 1, 'webhook' => 'true', 'blocks' => 1 ) ) );
$check( 'modules unknown module off', ! SweepRouteCore::module_enabled( $all_on, 'nope' ) && ! SweepRouteCore::module_enabled( array(), 'gateway' ) );
$check( 'modules unknown flag key ignored', $all_off === $mods( array( 'everything' => true ) ) );

// SR-PAY-08: API token and webhook secret are separate secrets.
$check( 'secret pair api token short refused', ! SweepRouteCore::is_valid_secret_pair( 'short', str_repeat( 'x', 16 ) ) );
$check( 'secret pair api token empty refused', ! SweepRouteCore::is_valid_secret_pair( '', str_repeat( 'x', 16 ) ) );
$check( 'secret pair webhook secret short refused', ! SweepRouteCore::is_valid_secret_pair( str_repeat( 'y', 32 ), 'short' ) );
$check( 'secret pair same value refused', ! SweepRouteCore::is_valid_secret_pair( str_repeat( 'x', 16 ), str_repeat( 'x', 16 ) ) );
$check( 'secret pair distinct long accepted', SweepRouteCore::is_valid_secret_pair( str_repeat( 'y', 32 ), str_repeat( 'x', 16 ) ) );

exit( $fail > 0 ? 1 : 0 );
