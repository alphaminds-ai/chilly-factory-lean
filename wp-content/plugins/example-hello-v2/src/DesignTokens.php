<?php
declare(strict_types=1);
namespace ChillyLean;
require_once __DIR__ . '/Result.php';
/** Design tokens value object: only validated hex colours can exist. */
final class DesignTokens {
	private function __construct( public readonly string $accent, public readonly string $background ) {}
	public static function fromHex( string $accent, string $background ): Result {
		foreach ( array( $accent, $background ) as $hex ) {
			if ( 1 !== preg_match( '/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $hex ) ) {
				return Result::err( 'invalid hex colour' );
			}
		}
		return Result::ok( new self( strtolower( $accent ), strtolower( $background ) ) );
	}
}
