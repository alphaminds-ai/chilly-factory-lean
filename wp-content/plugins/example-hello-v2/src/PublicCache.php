<?php
/**
 * Story 141 pure cache-veto decision, testable without WordPress.
 *
 * @package example_hello_v2
 */

/**
 * Exact fail-closed headers sent first on every response.
 *
 * @return array<int,string>
 */
function chilly_public_cache_own_headers(): array {
	return array(
		'Cache-Control: no-cache, no-store, must-revalidate, max-age=0, private',
		'X-LiteSpeed-Cache-Control: no-cache',
	);
}

/**
 * Veto public upgrade when anything later asked for privacy.
 * Own initial fail-closed headers never veto themselves.
 *
 * @param array<int,string> $headers Sent headers.
 */
function chilly_public_cache_veto( array $headers, bool $allowed, int $status, bool $donotcache ): bool {
	if ( ! $allowed || 200 !== $status || $donotcache ) {
		return true;
	}
	$own = chilly_public_cache_own_headers();
	foreach ( $headers as $sent ) {
		if ( in_array( $sent, $own, true ) ) {
			continue;
		}
		if ( 0 === stripos( $sent, 'Set-Cookie:' )
			|| ( 0 === stripos( $sent, 'Cache-Control:' )
				&& 1 === preg_match( '/no-store|no-cache|private/i', $sent ) )
			|| ( 0 === stripos( $sent, 'X-LiteSpeed-Cache-Control:' )
				&& false !== stripos( $sent, 'no-cache' ) ) ) {
			return true;
		}
	}
	return false;
}
