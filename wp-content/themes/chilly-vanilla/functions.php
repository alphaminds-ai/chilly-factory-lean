<?php
/**
 * Chilly Vanilla theme bootstrap.
 *
 * Presentation only. Catalogue derivation, plan cards, search,
 * login, wallet, chatbot and checkout dry-run logic stay in
 * plugins, per DESIGN.md. This file only registers the pattern
 * category, enqueues token and component styles plus the theme
 * toggle script, sets the early light or dark skin, and prints
 * the active-theme marker that staging smoke asserts.
 *
 * @package chilly_vanilla
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Register the Chilly pattern category. */
function chilly_vanilla_setup(): void {
	register_block_pattern_category(
		'chilly',
		array( 'label' => __( 'Chilly', 'chilly-vanilla' ) )
	);
	add_theme_support( 'wp-block-styles' );
	add_theme_support( 'editor-styles' );
}
add_action( 'after_setup_theme', 'chilly_vanilla_setup' );

/** Enqueue semantic tokens, components and the toggle script. */
function chilly_vanilla_assets(): void {
	// Asset version follows file change time, so a deployed CSS or
	// script change is never hidden behind a stale cached copy
	// under a fixed version query string (DEF-079).
	$base = (string) wp_get_theme()->get( 'Version' );
	$version = static function ( string $file ) use ( $base ): string {
		$path = get_theme_file_path( $file );
		$time = is_string( $path ) && file_exists( $path )
			? (string) filemtime( $path ) : '0';
		return $base . '.' . $time;
	};
	wp_enqueue_style(
		'chilly-vanilla-tokens',
		get_theme_file_uri( 'assets/tokens.css' ),
		array(),
		$version( 'assets/tokens.css' )
	);
	wp_enqueue_style(
		'chilly-vanilla-components',
		get_theme_file_uri( 'assets/components.css' ),
		array( 'chilly-vanilla-tokens' ),
		$version( 'assets/components.css' )
	);
	wp_enqueue_script(
		'chilly-vanilla-toggle',
		get_theme_file_uri( 'assets/theme-toggle.js' ),
		array(),
		$version( 'assets/theme-toggle.js' ),
		array(
			'strategy'  => 'defer',
			'in_footer' => true,
		)
	);
}
add_action( 'wp_enqueue_scripts', 'chilly_vanilla_assets', 20 );

/**
 * Set data-theme before first paint from the saved choice, else
 * the visitor system preference, else light. One source of truth:
 * html[data-theme]. No flash of the wrong skin.
 */
function chilly_vanilla_early_theme(): void {
	echo '<script>(function(){try{var t=localStorage.getItem("chilly-theme");'
		. 'if(t!=="dark"&&t!=="light"){t=window.matchMedia("(prefers-color-scheme: dark)").matches?"dark":"light";}'
		. 'document.documentElement.setAttribute("data-theme",t);}catch(e){'
		. 'document.documentElement.setAttribute("data-theme","light");}})();</script>';
}
add_action( 'wp_head', 'chilly_vanilla_early_theme', 1 );

/** Active-theme marker for staging smoke and rollback proof. */
function chilly_vanilla_marker(): void {
	echo '<p data-chilly-theme="chilly-vanilla" hidden>Chilly Vanilla theme</p>';
}
add_action( 'wp_footer', 'chilly_vanilla_marker' );
