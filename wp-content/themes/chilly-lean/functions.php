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
			'orderby'        => 'menu_order title',
			'order'          => 'ASC',
		)
	);
	if ( array() === $products ) {
		return $empty;
	}
	$items = '';
	foreach ( $products as $product ) {
		$price  = get_post_meta( $product->ID, '_price', true );
		$items .= '<li><strong>' . esc_html( get_the_title( $product ) ) . '</strong>'
			. ( is_string( $price ) && '' !== $price
				? '<br>' . esc_html( $price ) : '' )
			. '<br><a href="' . esc_url( (string) get_permalink( $product ) ) . '">'
			. esc_html__( 'View plan', 'chilly-lean' ) . '</a></li>';
	}
	return '<ul class="chilly-plan-grid">' . $items . '</ul>';
}
add_shortcode( 'chilly_plans', 'chilly_lean_plans' );
