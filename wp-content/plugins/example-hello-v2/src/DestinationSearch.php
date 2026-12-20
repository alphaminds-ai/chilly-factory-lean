<?php
declare(strict_types=1);
namespace ChillyLean;
require_once __DIR__ . '/Result.php';
/** Destination query value object: only safe search terms can exist. */
final class DestinationQuery {
	private function __construct( public readonly string $term ) {}
	public static function fromString( string $raw ): Result {
		$term = trim( preg_replace( '/\s+/', ' ', $raw ) ?? '' );
		if ( '' === $term || strlen( $term ) > 80 || 1 !== preg_match( "/^[A-Za-z0-9 .'-]+$/", $term ) ) {
			return Result::err( 'invalid destination query' );
		}
		return Result::ok( new self( $term ) );
	}
}
