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
	wp_enqueue_script( 'chilly-lean-chatbot', get_theme_file_uri( 'assets/chatbot.js' ), array(), $version, array( 'strategy' => 'defer', 'in_footer' => true ) );
	wp_enqueue_script( 'chilly-lean-destination', get_theme_file_uri( 'assets/destination.js' ), array(), $version, array( 'strategy' => 'defer', 'in_footer' => true ) );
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

/**
 * Story 18 destination page: plan rows derived live from published
 * WooCommerce products in the queried product_cat term. Nothing
 * hardcoded; absent supplier facts are stated plainly, never invented.
 * Dry-run: checkout button disabled, no purchase path.
 */
function chilly_lean_destination(): string {
	$empty = '<div class="chilly-empty" data-destination-page="empty"><strong>'
		. esc_html__( 'Plans updating — check back shortly.', 'chilly-lean' )
		. '</strong><p>' . esc_html__( 'No published plans for this destination yet. Nothing is shown until real plans exist.', 'chilly-lean' ) . '</p></div>';
	$term = get_queried_object();
	if ( ! $term instanceof WP_Term || 'product_cat' !== $term->taxonomy || ! post_type_exists( 'product' ) ) {
		return $empty;
	}
	$products = get_posts( array(
		'post_type' => 'product', 'post_status' => 'publish', 'posts_per_page' => 100,
		'meta_key' => '_price', 'orderby' => 'meta_value_num', 'order' => 'ASC',
		'tax_query' => array( array( 'taxonomy' => 'product_cat', 'field' => 'term_id', 'terms' => array( $term->term_id ) ) ),
	) );
	$crumb = '<nav class="chilly-breadcrumb" aria-label="Breadcrumb"><a href="' . esc_url( home_url( '/' ) ) . '">'
		. esc_html__( 'Home', 'chilly-lean' ) . '</a> &rsaquo; <a href="' . esc_url( home_url( '/shop/' ) ) . '">'
		. esc_html__( 'Destinations', 'chilly-lean' ) . '</a> &rsaquo; <span aria-current="page">'
		. esc_html( $term->name ) . '</span></nav>';
	$head = '<h1 class="chilly-dest-title">' . esc_html( $term->name ) . ' eSIM plans</h1>';
	if ( array() === $products ) {
		return '<section class="chilly-destination" data-destination-page="empty">' . $crumb . $head . $empty . '</section>';
	}
	$rows = ''; $first_label = '';
	foreach ( $products as $i => $product ) {
		$price = get_post_meta( $product->ID, '_price', true );
		$currency = get_post_meta( $product->ID, '_chilly_currency', true );
		$label = ( is_string( $currency ) && '' !== $currency ? $currency . ' ' : '' )
			. ( is_string( $price ) && '' !== $price ? number_format( (float) $price, 2 ) : '' );
		if ( 0 === $i ) { $first_label = $label; }
		$fine = '';
		foreach ( array(
			'_chilly_data' => __( 'Data', 'chilly-lean' ),
			'_chilly_validity' => __( 'Validity', 'chilly-lean' ),
			'_chilly_speed' => __( 'Speed', 'chilly-lean' ),
			'_chilly_fup' => __( 'Fair use', 'chilly-lean' ),
			'_chilly_network' => __( 'Network', 'chilly-lean' ),
			'_chilly_hotspot' => __( 'Hotspot', 'chilly-lean' ),
			'_chilly_activation' => __( 'Activation', 'chilly-lean' ),
		) as $key => $name ) {
			$val = get_post_meta( $product->ID, $key, true );
			$fine .= '<span class="chilly-fine-item"><strong>' . esc_html( $name ) . ':</strong> '
				. esc_html( is_string( $val ) && '' !== $val ? $val : __( 'not provided by supplier', 'chilly-lean' ) ) . '</span>';
		}
		$rows .= '<label class="chilly-plan-row"><input type="radio" name="chilly-plan" value="'
			. esc_attr( (string) $product->ID ) . '" data-price-label="' . esc_attr( $label ) . '"'
			. ( 0 === $i ? ' checked' : '' ) . ' /><span class="chilly-plan-main"><strong>'
			. esc_html( get_the_title( $product ) ) . '</strong><span class="chilly-plan-fine">' . $fine
			. '</span></span><span class="chilly-plan-price">' . esc_html( $label ) . '</span></label>';
	}
	return '<section class="chilly-destination" data-destination-page="live" data-plan-count="'
		. esc_attr( (string) count( $products ) ) . '">' . $crumb . $head
		. '<p class="chilly-dest-sub">' . esc_html__( 'Every fact below comes from the published plan. Fine print is shown before checkout.', 'chilly-lean' ) . '</p>'
		. '<form class="chilly-plan-form">' . $rows
		. '<div class="chilly-checkout-bar"><span>' . esc_html__( 'Selected plan', 'chilly-lean' )
		. ': <strong class="chilly-selected-price">' . esc_html( $first_label ) . '</strong></span>'
		. '<button type="button" class="chilly-checkout-btn" disabled aria-disabled="true" data-dry-run="1">'
		. esc_html__( 'Checkout (dry-run)', 'chilly-lean' ) . '</button></div>'
		. '<p class="chilly-dryrun-note">' . esc_html__( 'Dry-run staging: no payment or provisioning is taken.', 'chilly-lean' ) . '</p></form></section>';
}
add_shortcode( 'chilly_destination', 'chilly_lean_destination' );
