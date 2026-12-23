<?php
/**
 * Story 147: pure reseller store rules. No WordPress calls here.
 *
 * @package example_hello_v2
 */

declare(strict_types=1);

namespace ChillyLean;

/** Immutable validation and pricing rules for one reseller store. */
final class ResellerStore {
	/** Slug: 3-40 chars, lowercase letters, numbers, single hyphens. */
	public static function slugOk( string $slug ): bool {
		return 1 === preg_match( '/^[a-z0-9][a-z0-9-]{1,38}[a-z0-9]$/', $slug )
			&& ! str_contains( $slug, '--' );
	}

	/** Reserved slugs can never become a store. */
	public static function slugReserved( string $slug ): bool {
		return in_array(
			$slug,
			array( 'admin', 'api', 'cart', 'checkout', 'destinations', 'login', 'partner', 'shop', 'store', 'wallet', 'wp-admin' ),
			true
		);
	}

	/** Cosmetic colour only: one hex colour, nothing else. */
	public static function colorOk( string $color ): bool {
		return 1 === preg_match( '/^#[0-9a-fA-F]{6}$/', $color );
	}

	/** Logo rule (Sohail 2026-12-22): PNG or WEBP only, https URL. */
	public static function logoOk( string $url ): bool {
		if ( '' === $url ) {
			return true;
		}
		$parts = parse_url( $url );
		if ( ! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? '' ) || empty( $parts['host'] ) ) {
			return false;
		}
		$path = strtolower( (string) ( $parts['path'] ?? '' ) );
		return str_ends_with( $path, '.png' ) || str_ends_with( $path, '.webp' );
	}

	/** Markup percent bounds, same as the existing partner form. */
	public static function markupOk( int $markup ): bool {
		return $markup >= 0 && $markup <= 200;
	}

	/**
	 * Store price in integer cents, rounded up so a store never
	 * sells below the published base price. No float money math
	 * beyond the one bounded multiplication, checked by caller
	 * range: base cents and markup are both non-negative ints.
	 */
	public static function priceCents( int $base_cents, int $markup_percent ): int {
		if ( $base_cents < 0 || ! self::markupOk( $markup_percent ) ) {
			return -1;
		}
		$numerator = $base_cents * ( 100 + $markup_percent );
		return intdiv( $numerator + 99, 100 );
	}
}
