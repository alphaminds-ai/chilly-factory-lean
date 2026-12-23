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

/**
 * Story 148 (DEF-094): server-level LiteSpeed guard block.
 *
 * Retrieval happens before PHP, so response headers alone cannot
 * stop a cookie, query, authorization or private-path request from
 * receiving the stored guest copy. This block is prepended to the
 * test2 .htaccess by the token-gated deploy-ensure only; every
 * pre-existing WordPress and LiteSpeed rule is preserved verbatim
 * below it. Guest GET with no cookie, query or authorization to
 * public pages is untouched and stays cached.
 */
function chilly_cache_guard_block(): string {
	$env = '[E=cache-control:no-cache,E=no-lscache:1]';
	$lines = array(
		'# BEGIN Chilly Cache Guard',
		'<IfModule LiteSpeed>',
		'RewriteEngine On',
		'RewriteRule ^(index\.php/)?(login|wallet|partner|affiliate|cart|checkout|my-account|factory-dashboard|wp-admin|wp-json|wp-login\.php)(/|$) - [E=cache-control:no-cache,E=no-lscache:1,NC]',
		'RewriteCond %{REQUEST_METHOD} !^GET$',
		'RewriteRule .* - ' . $env,
		'RewriteCond %{QUERY_STRING} .',
		'RewriteRule .* - ' . $env,
		'RewriteCond %{HTTP_COOKIE} .',
		'RewriteRule .* - ' . $env,
		'RewriteCond %{HTTP_AUTHORIZATION} .',
		'RewriteRule .* - ' . $env,
		'</IfModule>',
		'# END Chilly Cache Guard',
	);
	return implode( "\n", $lines ) . "\n";
}

/**
 * Merge the guard block into existing .htaccess content.
 * Any previous guard block is removed first, so install is
 * idempotent; all other content is preserved byte for byte.
 */
function chilly_cache_guard_merge( string $existing ): ?string {
	$stripped = preg_replace(
		'/# BEGIN Chilly Cache Guard\n.*?# END Chilly Cache Guard\n/s',
		'',
		$existing
	);
	if ( ! is_string( $stripped ) ) { return null; }
	// Insert after the LiteSpeed block, before WordPress rules, so
	// the guard cache-control env is set last; prepend otherwise.
	$pos = strpos( $stripped, "# BEGIN WordPress" );
	if ( false === $pos ) {
		return chilly_cache_guard_block() . $stripped;
	}
	return substr( $stripped, 0, $pos ) . chilly_cache_guard_block()
		. substr( $stripped, $pos );
}

/**
 * Install the guard block into an .htaccess file atomically.
 * Refuses when the file is missing or unwritable: unexpected
 * server state is unknown, never silently rewritten. A backup
 * of the pre-install content is kept beside the plugin data dir
 * (deny-all) when $backup_path is given and content changes.
 */
function chilly_cache_guard_install( string $htaccess_path, ?string $backup_path = null ): bool {
	if ( is_link( $htaccess_path ) || ! is_file( $htaccess_path )
		|| ! is_writable( $htaccess_path ) ) {
		return false;
	}
	$lock_path = ( null !== $backup_path ? dirname( $backup_path ) : dirname( $htaccess_path ) )
		. '/chilly-cache-guard.lock';
	$lock = fopen( $lock_path, 'c' );
	if ( false === $lock || ! flock( $lock, LOCK_EX ) ) {
		if ( false !== $lock ) { fclose( $lock ); }
		return false;
	}
	try {
		$existing = file_get_contents( $htaccess_path );
		if ( ! is_string( $existing ) ) { return false; }
		$merged = chilly_cache_guard_merge( $existing );
		if ( null === $merged ) { return false; }
		if ( $merged === $existing ) { return true; }
		if ( null !== $backup_path && ( is_link( $backup_path )
			|| strlen( $existing ) !== file_put_contents( $backup_path, $existing, LOCK_EX ) ) ) {
			return false;
		}
		$tmp = $htaccess_path . '.chilly-tmp';
		if ( is_link( $tmp ) || file_exists( $tmp ) ) { return false; }
		if ( strlen( $merged ) !== file_put_contents( $tmp, $merged, LOCK_EX ) ) {
			if ( file_exists( $tmp ) && ! is_link( $tmp ) ) { unlink( $tmp ); }
			return false;
		}
		$perms = fileperms( $htaccess_path );
		if ( false === $perms || ! chmod( $tmp, $perms & 0777 ) ) {
			unlink( $tmp );
			return false;
		}
		if ( ! rename( $tmp, $htaccess_path ) ) {
			if ( file_exists( $tmp ) && ! is_link( $tmp ) ) { unlink( $tmp ); }
			return false;
		}
		return true;
	} finally {
		flock( $lock, LOCK_UN );
		fclose( $lock );
	}
}
