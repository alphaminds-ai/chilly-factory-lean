<?php
declare(strict_types=1);
namespace ChillyLean;
/** Checkout states; dry-run terminal state cannot reach payment. */
enum CheckoutState: string {
	case Quoted = 'quoted';
	case Reserved = 'reserved';
	case DryRunComplete = 'dry_run_complete';
	case Rejected = 'rejected';
}
/** Dry-run checkout core: quote only, no payment, no fulfilment call. */
final class CheckoutDryRun {
	public function __construct( public readonly CheckoutState $state, public readonly int $amountCents ) {}
	public static function quote( int $amountCents, int $balanceCents ): self {
		if ( $amountCents <= 0 || $amountCents > $balanceCents ) {
			return new self( CheckoutState::Rejected, max( 0, $amountCents ) );
		}
		return new self( CheckoutState::Quoted, $amountCents );
	}
}
