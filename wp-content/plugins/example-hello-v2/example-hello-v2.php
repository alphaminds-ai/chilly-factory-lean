<?php
/**
 * Plugin Name: Example Hello V2
 * Description: Factory V2 deploy, smoke and stateful rollback proof. Downgrade-on-load schema migration.
 * Version: 1.2.0
 * Text Domain: example-hello-v2
 *
 * @package example_hello_v2
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'EXAMPLE_HELLO_V2_SCHEMA_VERSION', 2 );

/**
 * Code schema version for this build; rollback builds lower the constant.
 */
function example_hello_v2_code_schema_version(): int {
	return EXAMPLE_HELLO_V2_SCHEMA_VERSION;
}

/**
 * Migrate stored schema to the code schema, forward or reverse.
 * Idempotent: running on every load changes state only when versions differ.
 */
function example_hello_v2_migrate(): void {
	$stored = (int) get_option( 'example_hello_v2_schema_version', 0 );
	$code   = example_hello_v2_code_schema_version();
	if ( $stored === $code ) {
		return;
	}
	if ( $stored < $code ) {
		if ( $code >= 2 ) {
			update_option( 'example_hello_v2_marker', '1' );
		}
	} elseif ( $code < 2 ) {
		delete_option( 'example_hello_v2_marker' );
	}
	update_option( 'example_hello_v2_schema_version', $code );
}
add_action( 'plugins_loaded', 'example_hello_v2_migrate' );

/**
 * Marker markup with code, stored schema and marker state for smoke.
 *
 * @return string Escaped marker HTML.
 */
function example_hello_v2_marker(): string {
	$stored = (int) get_option( 'example_hello_v2_schema_version', 0 );
	$marker = get_option( 'example_hello_v2_marker', '' ) ? 'present' : 'absent';
	return '<p class="v2-hello" data-v2-hello="1"'
		. ' data-code-version="' . esc_attr( (string) EXAMPLE_HELLO_V2_SCHEMA_VERSION ) . '"'
		. ' data-stored-version="' . esc_attr( (string) $stored ) . '"'
		. ' data-marker="' . esc_attr( $marker ) . '">'
		. esc_html__( 'Hello from Factory V2 (example-hello-v2)', 'example-hello-v2' )
		. '</p>';
}
add_shortcode( 'v2_hello', 'example_hello_v2_marker' );

/**
 * Print the marker in the footer so homepage smoke can read schema state.
 */
function example_hello_v2_footer(): void {
	echo wp_kses_post( example_hello_v2_marker() );
}
add_action( 'wp_footer', 'example_hello_v2_footer' );

/**
 * Send the hello header.
 */
function example_hello_v2_header(): void {
	if ( ! headers_sent() ) {
		header( 'X-V2-Hello: example-hello-v2/1.2.0' );
	}
}
add_action( 'send_headers', 'example_hello_v2_header' );

/** Enqueue design tokens (Story 1: Stitch concept -> Figma token system). */
function example_hello_v2_tokens(): void {
	wp_enqueue_style( 'chilly-tokens', plugins_url( 'assets/tokens.css', __FILE__ ), array(), '1.0.0' );
}
add_action( 'wp_enqueue_scripts', 'example_hello_v2_tokens' );

/** Destination search UI (Story 5): tokens, escaped, no overflow. */
function example_hello_v2_search(): string {
	return '<form class="chilly-card" method="get" role="search">'
		. '<label>' . esc_html__( 'Destination', 'example-hello-v2' )
		. ' <input type="search" name="chilly_destination" maxlength="80"'
		. ' placeholder="' . esc_attr__( 'Country or city', 'example-hello-v2' ) . '" /></label>'
		. '<button type="submit">' . esc_html__( 'Search eSIMs', 'example-hello-v2' ) . '</button></form>';
}
add_shortcode( 'chilly_search', 'example_hello_v2_search' );

/** Activate Chilly Lean theme on test2 only when present; invalid theme never switches. */
function chilly_lean_activate_theme(): void {
	if ( 'chilly-lean' === get_stylesheet() ) { return; }
	$theme = wp_get_theme( 'chilly-lean' );
	if ( ! $theme->exists() ) { return; }
	switch_theme( 'chilly-lean' );
}
add_action( 'init', 'chilly_lean_activate_theme' );
