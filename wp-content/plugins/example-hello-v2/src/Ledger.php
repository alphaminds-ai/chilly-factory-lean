<?php
declare(strict_types=1);
namespace ChillyLean;
require_once __DIR__ . '/Result.php';
enum LedgerKind: string { case Topup = 'topup'; case Debit = 'debit'; case Correction = 'correction'; }
/** Append-only ledger: no update/delete API exists; correction is a new entry. */
final class Ledger {
	/** @var array<int,array{cents:int,kind:string}> */
	private array $entries = array();
	public function append( int $cents, string $kind ): Result {
		if ( 0 === $cents || null === LedgerKind::tryFrom( $kind ) ) {
			return Result::err( 'invalid ledger entry' );
		}
		$this->entries[] = array( 'cents' => $cents, 'kind' => $kind );
		return Result::ok( count( $this->entries ) );
	}
	public function balance(): int {
		return array_sum( array_column( $this->entries, 'cents' ) );
	}
	public function count(): int { return count( $this->entries ); }
}
