<?php
/**
 * Story 141 bad-fixture runner for a php runtime (CI/local).
 * Usage: php run-fixtures.php ; exit 0 only if every case holds.
 * Fixture value below is a test value, not a real key.
 *
 * @package ChillyPayRam
 */

declare(strict_types=1);

require_once __DIR__ . '/../src/PayRamCore.php';

use ChillyPayRam\PayRamInvoice;
use ChillyPayRam\PayRamLedgerOnce;
use ChillyPayRam\PayRamState;
use ChillyPayRam\PayRamWebhook;

$now     = 1800000000;
$fixtureValue = 'fixture-value-not-a-real-key';
$invoice = PayRamInvoice::forOrder( 42, 1400, 'base', $now + 900 );
$fail    = 0;
$check   = static function ( string $name, bool $ok ) use ( &$fail ): void {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . PHP_EOL;
	if ( ! $ok ) {
		++$fail;
	}
};

$check( 'invoice built', null !== $invoice );
if ( null === $invoice ) {
	exit( 1 );
}
$check( 'reference deterministic', 'chilly-order-42' === $invoice->reference );
$check( 'bad order id rejected', null === PayRamInvoice::referenceForOrder( 0 ) );
$check( 'non-USD rejected', null === PayRamInvoice::forOrder( 42, 1400, 'base', $now, 'EUR' ) );
$check( 'deposit key per account+network', 'acct:7:base' === PayRamInvoice::depositAddressKey( 7, 'BASE' ) );
$check( 'deposit key bad network', null === PayRamInvoice::depositAddressKey( 7, 'base net!' ) );

$good = array(
	'event_id'     => 'evt-1',
	'reference'    => 'chilly-order-42',
	'amount_cents' => 1400,
	'network'      => 'base',
	'paid_at'      => $now,
);
$check( 'exact credits', PayRamState::Credited === PayRamWebhook::classify( $invoice, $good ) );

$bad = array(
	'underpaid'       => array_merge( $good, array( 'amount_cents' => 1399 ) ),
	'overpaid'        => array_merge( $good, array( 'amount_cents' => 1401 ) ),
	'late'            => array_merge( $good, array( 'paid_at' => $now + 901 ) ),
	'wrong_network'   => array_merge( $good, array( 'network' => 'tron' ) ),
	'unknown_invoice' => array_merge( $good, array( 'reference' => 'chilly-order-99' ) ),
	'float_amount'    => array_merge( $good, array( 'amount_cents' => 14.0 ) ),
	'string_amount'   => array_merge( $good, array( 'amount_cents' => '1400' ) ),
	'bool_amount'     => array_merge( $good, array( 'amount_cents' => true ) ),
	'missing_fields'  => array( 'event_id' => 'evt-2' ),
);
foreach ( $bad as $name => $event ) {
	$check( 'bad fixture ' . $name, PayRamState::Credited !== PayRamWebhook::classify( $invoice, $event ) );
}

$body = (string) json_encode( $good );
$sig  = hash_hmac( 'sha256', $now . '.' . $body, $fixtureValue );
$check( 'good signature', PayRamWebhook::verifySignature( $body, $sig, $fixtureValue, $now, $now ) );
$check( 'sha256= prefix', PayRamWebhook::verifySignature( $body, 'sha256=' . $sig, $fixtureValue, $now, $now ) );
$check( 'wrong secret rejected', ! PayRamWebhook::verifySignature( $body, $sig, 'wrong', $now, $now ) );
$check( 'empty secret fails closed', ! PayRamWebhook::verifySignature( $body, $sig, '', $now, $now ) );
$check( 'stale timestamp rejected', ! PayRamWebhook::verifySignature( $body, $sig, $fixtureValue, $now - 301, $now ) );
$check( 'tampered body rejected', ! PayRamWebhook::verifySignature( $body . ' ', $sig, $fixtureValue, $now, $now ) );
$check( 'garbage signature rejected', ! PayRamWebhook::verifySignature( $body, 'not-hex', $fixtureValue, $now, $now ) );

$ledger = new PayRamLedgerOnce();
$check( 'first credit', PayRamState::Credited === $ledger->apply( 'evt-1', PayRamState::Credited, 1400 ) );
$check( 'replay duplicate', PayRamState::Duplicate === $ledger->apply( 'evt-1', PayRamState::Credited, 1400 ) );
$check( 'credited once only', 1400 === $ledger->creditedCents() );
$check(
	'review never credits',
	PayRamState::ReviewUnderpaid === $ledger->apply( 'evt-3', PayRamState::ReviewUnderpaid, 10 )
		&& 1400 === $ledger->creditedCents()
);

exit( 0 === $fail ? 0 : 1 );
