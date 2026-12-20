<?php
declare(strict_types=1);
namespace ChillyLean;
require_once __DIR__ . '/Result.php';
/** Money in integer cents: negative/zero amounts unrepresentable. */
final class MoneyCents {
	private function __construct( public readonly int $cents ) {}
	public static function of( int $cents ): Result {
		return $cents > 0 ? Result::ok( new self( $cents ) ) : Result::err( 'amount must be positive' );
	}
}
enum DebitOutcome: string { case Debited = 'debited'; case Insufficient = 'insufficient'; }
/**
 * Wallet aggregate, single writer. Dry-run in-memory core; the WordPress
 * repository must use one conditional UPDATE ... WHERE balance_cents >= %d
 * and check affected rows, so racing debits cannot exceed balance.
 */
final class Wallet {
	public function __construct( private int $balanceCents ) {}
	public function balance(): int { return $this->balanceCents; }
	public function debit( MoneyCents $amount ): Result {
		if ( $amount->cents > $this->balanceCents ) {
			return Result::err( DebitOutcome::Insufficient->value );
		}
		$this->balanceCents -= $amount->cents;
		return Result::ok( DebitOutcome::Debited );
	}
	public static function conditionalDebitSql(): string {
		return 'UPDATE wp_chilly_wallets SET balance_cents = balance_cents - %d WHERE user_id = %d AND balance_cents >= %d';
	}
}
