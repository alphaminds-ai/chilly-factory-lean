<?php
/** Chilly Lean block theme. Strict types, native blocks only. @package chilly_lean */
declare(strict_types=1);
if ( ! defined( 'ABSPATH' ) ) { exit; }
function chilly_lean_setup(): void {
	add_theme_support( 'wp-block-styles' );
	add_theme_support( 'editor-styles' );
	add_editor_style( 'style.css' );
	register_block_pattern_category( 'chilly', array( 'label' => __( 'Chilly', 'chilly-lean' ) ) );
}
add_action( 'after_setup_theme', 'chilly_lean_setup' );
function chilly_lean_marker(): void {
	echo '<p data-chilly-theme="chilly-lean" hidden>Chilly Lean theme</p>';
}
add_action( 'wp_footer', 'chilly_lean_marker' );
