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

use ChillyPayRam\PayRamEventInsert;
use ChillyPayRam\PayRamHttp;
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
	'currency'     => 'USD',
	'token'        => 'USDC',
	'network'      => 'base',
	'paid_at'      => $now,
);
$check( 'exact credits', PayRamState::Credited === PayRamWebhook::classify( $invoice, $good, $now ) );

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
	$check( 'bad fixture ' . $name, PayRamState::Credited !== PayRamWebhook::classify( $invoice, $event, $now ) );
}

$check( 'wrong token review', PayRamState::ReviewWrongAsset === PayRamWebhook::classify( $invoice, array_merge( $good, array( 'token' => 'USDT' ) ), $now ) );
$check( 'wrong currency review', PayRamState::ReviewWrongCurrency === PayRamWebhook::classify( $invoice, array_merge( $good, array( 'currency' => 'EUR' ) ), $now ) );
$check( 'missing token malformed', PayRamState::RejectedMalformed === PayRamWebhook::classify( $invoice, array_diff_key( $good, array( 'token' => 1 ) ), $now ) );
$check( 'future paid_at review', PayRamState::ReviewFuturePaidAt === PayRamWebhook::classify( $invoice, array_merge( $good, array( 'paid_at' => $now + 301, 'event_id' => 'evt-future' ) ), $now ) );
$check( 'zero amount review not malformed', PayRamState::ReviewUnderpaid === PayRamWebhook::classify( $invoice, array_merge( $good, array( 'amount_cents' => 0 ) ), $now ) );
$check( 'negative amount review not malformed', PayRamState::ReviewUnderpaid === PayRamWebhook::classify( $invoice, array_merge( $good, array( 'amount_cents' => -5 ) ), $now ) );
$check( 'oversized event id malformed', PayRamState::RejectedMalformed === PayRamWebhook::classify( $invoice, array_merge( $good, array( 'event_id' => str_repeat( 'a', 129 ) ) ), $now ) );
$check( 'https api base ok', PayRamHttp::isValidApiBase( 'https://payram.example' ) );
$check( 'http api base refused', ! PayRamHttp::isValidApiBase( 'http://payram.example' ) );
$check( 'http localhost testnet ok', PayRamHttp::isValidApiBase( 'http://localhost:8080' ) );
$check( 'http lookalike localhost refused', ! PayRamHttp::isValidApiBase( 'http://localhost.example.com' ) );
$check( 'credentialed api base refused', ! PayRamHttp::isValidApiBase( 'https://user:pass@payram.example' ) );
$check( '2xx success', PayRamHttp::isSuccessStatus( 200 ) && PayRamHttp::isSuccessStatus( 204 ) );
$check( 'non-2xx never success', ! PayRamHttp::isSuccessStatus( 401 ) && ! PayRamHttp::isSuccessStatus( 500 ) && ! PayRamHttp::isSuccessStatus( 302 ) );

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
$check( 'first credit', PayRamState::Credited === $ledger->apply( 'evt-1', PayRamState::Credited, 1400, 'chilly-order-42' ) );
$check( 'replay duplicate', PayRamState::Duplicate === $ledger->apply( 'evt-1', PayRamState::Credited, 1400, 'chilly-order-42' ) );
$check( 'distinct event same order duplicate', PayRamState::Duplicate === $ledger->apply( 'evt-1b', PayRamState::Credited, 1400, 'chilly-order-42' ) );
$check( 'credited once only', 1400 === $ledger->creditedCents() );
$check(
	'review never credits',
	PayRamState::ReviewUnderpaid === $ledger->apply( 'evt-3', PayRamState::ReviewUnderpaid, 10, 'chilly-order-43' )
		&& 1400 === $ledger->creditedCents()
);
$check( 'review then corrected exact credits', PayRamState::Credited === $ledger->apply( 'evt-3', PayRamState::Credited, 1400, 'chilly-order-43' ) );

// Concurrent same-event deliveries: only the paying winner pays.
$race = new PayRamLedgerOnce();
$check( 'first delivery wins paying gate', PayRamState::Credited === $race->claim( 'evt-c', 'chilly-order-44', PayRamState::Credited, $now ) );
$check( 'concurrent same-event loser retries, never pays', PayRamState::ErrorRetry === $race->claim( 'evt-c', 'chilly-order-44', PayRamState::Credited, $now ) );
$check( 'distinct event during paying duplicate', PayRamState::Duplicate === $race->claim( 'evt-d', 'chilly-order-44', PayRamState::Credited, $now ) );
$check( 'paying winner completes once', $race->complete( 'evt-c', 'chilly-order-44', 1400 ) && 1400 === $race->creditedCents() );
$check( 'completed replay duplicate', PayRamState::Duplicate === $race->claim( 'evt-c', 'chilly-order-44', PayRamState::Credited, $now ) );

// Crash during payment: fresh paying blocks, stale paying reclaims.
$crash = new PayRamLedgerOnce();
$check( 'claim before crash', PayRamState::Credited === $crash->claim( 'evt-c', 'chilly-order-44', PayRamState::Credited, $now ) );
$check( 'fresh paying retry waits', PayRamState::ErrorRetry === $crash->claim( 'evt-c', 'chilly-order-44', PayRamState::Credited, $now + 120 ) );
$check( 'stale paying reclaim resumes', PayRamState::Credited === $crash->claim( 'evt-c', 'chilly-order-44', PayRamState::Credited, $now + 121 ) );
$check( 'reclaimed winner completes once', $crash->complete( 'evt-c', 'chilly-order-44', 1400 ) && 1400 === $crash->creditedCents() );

// Clean failure releases paying -> claimed; complete needs paying.
$release = new PayRamLedgerOnce();
$check( 'release fixture claim', PayRamState::Credited === $release->claim( 'evt-r', 'chilly-order-46', PayRamState::Credited, $now ) );
$check( 'winner releases after failure', $release->release( 'evt-r', 'chilly-order-46' ) );
$check( 'claimed cannot complete, only paying', ! $release->complete( 'evt-r', 'chilly-order-46', 1400 ) && 0 === $release->creditedCents() );
$check( 'released claim resumes immediately', PayRamState::Credited === $release->claim( 'evt-r', 'chilly-order-46', PayRamState::Credited, $now ) );
$check( 'resumed winner completes', $release->complete( 'evt-r', 'chilly-order-46', 1400 ) );

$retry = new PayRamLedgerOnce();
$check( 'malformed not recorded', PayRamState::RejectedMalformed === $retry->claim( 'evt-m', 'chilly-order-45', PayRamState::RejectedMalformed ) );
$check( 'malformed then corrected credits', PayRamState::Credited === $retry->apply( 'evt-m', PayRamState::Credited, 1400, 'chilly-order-45' ) );

// Repair round 2, defect 1: null claim omitted, never ''.
$reviewInsert = PayRamEventInsert::build( 'evt-x1', 'chilly-order-42', 'review_underpaid', 10, null, '2027-01-15 00:00:00' );
$check( 'null claim_reference omitted from insert', ! array_key_exists( 'claim_reference', $reviewInsert['data'] ) );
$check( 'insert formats match data count', count( $reviewInsert['data'] ) === count( $reviewInsert['formats'] ) );
$claimInsert = PayRamEventInsert::build( 'evt-x2', 'chilly-order-42', 'claimed', 1400, 'chilly-order-42', '2027-01-15 00:00:00' );
$check( 'exact claim sets claim_reference', 'chilly-order-42' === ( $claimInsert['data']['claim_reference'] ?? null ) );
// WP-integration-style fixture: simulate $wpdb %s formatting (null
// becomes '') plus the unique claim_reference key, proving two
// review/proof rows insert with the omitted-column payload and
// would collide with the old null-with-%s payload.
$fakeInsert = static function ( array $rows, array $insert ): ?array {
	$row = $insert['data'];
	$row['claim_reference'] = $row['claim_reference'] ?? null; // DB NULL default.
	foreach ( $rows as $existing ) {
		if ( $existing['event_id'] === $row['event_id'] ) {
			return null;
		}
		if ( null !== $row['claim_reference'] && $existing['claim_reference'] === $row['claim_reference'] ) {
			return null; // Unique key; NULLs never collide.
		}
	}
	$rows[] = $row;
	return $rows;
};
$rows = $fakeInsert( array(), $reviewInsert );
$rows = null === $rows ? null : $fakeInsert( $rows, PayRamEventInsert::build( 'evt-x3', 'chilly-order-43', 'dry_run_proof', 1400, null, '2027-01-15 00:00:00' ) );
$check( 'two null-claim rows both insert', null !== $rows && 2 === count( $rows ) );
$oldStyle = array(
	'data'    => array( 'event_id' => 'evt-old', 'claim_reference' => '' ),
	'formats' => array( '%s', '%s' ),
);
$poisoned = $fakeInsert( array( array( 'event_id' => 'evt-first', 'claim_reference' => '' ) ), $oldStyle );
$check( 'empty-string claim would collide (old bug)', null === $poisoned );

// Repair round 2, defect 3: invoice amount vs order total due.
$check( 'order total exact match', $invoice->matchesOrderTotal( '14.00' ) );
$check( 'order total integer string match', $invoice->matchesOrderTotal( '14' ) && 1400 === PayRamInvoice::centsFromDecimalString( '14' ) );
$check( 'order total one decimal', 1450 === PayRamInvoice::centsFromDecimalString( '14.5' ) );
$check( 'order total trailing zeros', 1450 === PayRamInvoice::centsFromDecimalString( '14.500' ) && 1400 === PayRamInvoice::centsFromDecimalString( '14.000' ) );
$check( 'mismatched order total never matches', ! $invoice->matchesOrderTotal( '15.00' ) && ! $invoice->matchesOrderTotal( '13.99' ) );
$check( 'sub-cent total rejected, not rounded', null === PayRamInvoice::centsFromDecimalString( '14.005' ) );
$check( 'negative total rejected', null === PayRamInvoice::centsFromDecimalString( '-14.00' ) );
$check( 'comma total rejected', null === PayRamInvoice::centsFromDecimalString( '1,400.00' ) );
$check( 'empty total rejected', null === PayRamInvoice::centsFromDecimalString( '' ) );
$check( 'amount mismatch is review state', PayRamState::ReviewAmountMismatch->isReview() );

exit( 0 === $fail ? 0 : 1 );
