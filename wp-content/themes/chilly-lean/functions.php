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
/** Story 8: block themes do NOT auto-load style.css on the frontend.
 * Enqueue it (after plugin token styles) plus the theme toggle script. */
function chilly_lean_assets(): void {
	$version = (string) wp_get_theme()->get( 'Version' );
	wp_enqueue_style( 'chilly-lean', get_stylesheet_uri(), array(), $version );
	wp_enqueue_script(
		'chilly-lean-toggle',
		get_theme_file_uri( 'assets/theme-toggle.js' ),
		array(),
		$version,
		array( 'strategy' => 'defer', 'in_footer' => true )
	);
}
add_action( 'wp_enqueue_scripts', 'chilly_lean_assets', 20 );
/** Set data-theme before paint: stored choice wins, else system scheme. */
function chilly_lean_early_theme(): void {
	echo '<script>(function(){try{var t=localStorage.getItem("chilly-theme");'
		. 'if(t!=="dark"&&t!=="light"){t=window.matchMedia("(prefers-color-scheme: dark)").matches?"dark":"light";}'
		. 'document.documentElement.setAttribute("data-theme",t);}catch(e){}})();</script>';
}
add_action( 'wp_head', 'chilly_lean_early_theme', 1 );

function chilly_lean_marker(): void {
	echo '<p data-chilly-theme="chilly-lean" hidden>Chilly Lean theme</p>';
}
add_action( 'wp_footer', 'chilly_lean_marker' );
/**
 * Destination list derived live from published product categories.
 * Empty catalogue is an honest placeholder state, never fake rows:
 * the invalid "invented destination" state is unrepresentable here.
 */
function chilly_lean_destinations(): string {
	$empty = '<div class="chilly-empty"><strong>'
		. esc_html__( 'Plans updating — check back shortly.', 'chilly-lean' )
		. '</strong><p>'
		. esc_html__( 'Destinations appear here automatically once plans are published. Nothing is shown until real plans exist.', 'chilly-lean' )
		. '</p></div>';
	if ( ! taxonomy_exists( 'product_cat' ) ) {
		return $empty;
	}
	$terms = get_terms(
		array(
			'taxonomy'   => 'product_cat',
			'hide_empty' => true,
			'orderby'    => 'name',
			'order'      => 'ASC',
		)
	);
	if ( is_wp_error( $terms ) || array() === $terms ) {
		return $empty;
	}
	$items = '';
	foreach ( $terms as $term ) {
		$link   = get_term_link( $term );
		$items .= '<li><a href="' . esc_url( is_wp_error( $link ) ? '#' : $link ) . '">'
			. '<span>' . esc_html( $term->name ) . '</span><span aria-hidden="true">&rsaquo;</span></a></li>';
	}
	return '<ul class="chilly-dest-list">' . $items . '</ul>';
}
add_shortcode( 'chilly_destinations', 'chilly_lean_destinations' );

/**
 * Plan grid derived live from published products (3x2 card grid).
 * Empty catalogue renders the honest placeholder, never invented plans.
 */
function chilly_lean_plans(): string {
	$empty = '<div class="chilly-empty"><strong>'
		. esc_html__( 'Plans updating — check back shortly.', 'chilly-lean' )
		. '</strong><p>'
		. esc_html__( 'Plan cards appear here automatically once real plans are published, with speed, hotspot, network and validity on each card.', 'chilly-lean' )
		. '</p></div>';
	if ( ! post_type_exists( 'product' ) ) {
		return $empty;
	}
	$products = get_posts(
		array(
			'post_type'      => 'product',
			'post_status'    => 'publish',
			'posts_per_page' => 6,
			'meta_key'       => '_price',
			'orderby'        => 'meta_value_num',
			'order'          => 'ASC',
		)
	);
	if ( array() === $products ) {
		return $empty;
	}
	$items = '';
	foreach ( $products as $product ) {
		$price    = get_post_meta( $product->ID, '_price', true );
		$currency = get_post_meta( $product->ID, '_chilly_currency', true );
		$items   .= '<li><strong>' . esc_html( get_the_title( $product ) ) . '</strong>'
			. ( is_string( $price ) && '' !== $price
				? '<br>' . esc_html( ( is_string( $currency ) && '' !== $currency ? $currency . ' ' : '' ) . $price ) : '' );
		foreach ( array( '_chilly_data', '_chilly_validity', '_chilly_speed', '_chilly_network', '_chilly_fup', '_chilly_hotspot' ) as $meta_key ) {
			$meta_val = get_post_meta( $product->ID, $meta_key, true );
			if ( is_string( $meta_val ) && '' !== $meta_val ) {
				$items .= '<br>' . esc_html( $meta_val );
			}
		}
		$items .= '<br><a href="' . esc_url( (string) get_permalink( $product ) ) . '">'
			. esc_html__( 'View plan', 'chilly-lean' ) . '</a></li>';
	}
	return '<ul class="chilly-plan-grid">' . $items . '</ul>';
}
add_shortcode( 'chilly_plans', 'chilly_lean_plans' );
