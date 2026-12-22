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
/**
 * Cache-bust version for theme assets (DEF-009 stale-cache class).
 * The static theme Version never changes across deploys, so CDNs,
 * LiteSpeed and browsers kept serving the previous style.css (smoke
 * run 50782091372: deployed pill markup, radius 0 from stale CSS).
 * Version by the newest filemtime across the enqueued style/scripts
 * so any asset change yields a new ?ver= URL; fall back to the theme
 * Version only when no asset file can be stat'ed.
 */
function chilly_lean_asset_version(): string {
	$theme_version = (string) wp_get_theme()->get( 'Version' );
	$latest        = 0;
	foreach ( array( 'style.css', 'assets/theme-toggle.js', 'assets/chatbot.js', 'assets/search-header.js', 'assets/destination.js', 'assets/cookie-consent.js', 'assets/help-search.js' ) as $relative ) {
		$path = get_theme_file_path( $relative );
		if ( is_file( $path ) ) {
			$mtime = filemtime( $path );
			if ( false !== $mtime && $mtime > $latest ) {
				$latest = $mtime;
			}
		}
	}
	if ( 0 === $latest ) {
		return $theme_version;
	}
	return '' !== $theme_version ? $theme_version . '.' . $latest : (string) $latest;
}
/** Story 8: block themes do NOT auto-load style.css on the frontend.
 * Enqueue it (after plugin token styles) plus the theme toggle script. */
function chilly_lean_assets(): void {
	$version = chilly_lean_asset_version();
	wp_enqueue_style( 'chilly-lean', get_stylesheet_uri(), array(), $version );
	wp_enqueue_script(
		'chilly-lean-toggle',
		get_theme_file_uri( 'assets/theme-toggle.js' ),
		array(),
		$version,
		array( 'strategy' => 'defer', 'in_footer' => true )
	);
	wp_enqueue_script( 'chilly-lean-chatbot', get_theme_file_uri( 'assets/chatbot.js' ), array(), $version, array( 'strategy' => 'defer', 'in_footer' => true ) );
	wp_enqueue_script( 'chilly-lean-search-header', get_theme_file_uri( 'assets/search-header.js' ), array(), $version, array( 'strategy' => 'defer', 'in_footer' => true ) );
	wp_enqueue_script( 'chilly-lean-destination', get_theme_file_uri( 'assets/destination.js' ), array(), $version, array( 'strategy' => 'defer', 'in_footer' => true ) );
	wp_enqueue_script( 'chilly-lean-cookie-consent', get_theme_file_uri( 'assets/cookie-consent.js' ), array(), $version, array( 'strategy' => 'defer', 'in_footer' => true ) );
	wp_enqueue_script( 'chilly-lean-help-search', get_theme_file_uri( 'assets/help-search.js' ), array(), $version, array( 'strategy' => 'defer', 'in_footer' => true ) );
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
 * Story 106 (DEF-067): country flag derived from the
 * WooCommerce country list matched by category name, with a
 * two-letter slug fallback only if that code is in the list.
 * Regional or unknown destinations get an honest globe
 * marker; no flag is invented and no image is loaded.
 */
function chilly_lean_country_code( string $name, string $slug = '' ): string {
	$countries = array();
	if ( function_exists( 'WC' ) && WC() && isset( WC()->countries ) ) {
		$list = WC()->countries->get_countries();
		if ( is_array( $list ) ) { $countries = $list; }
	}
	// Story 107 (DEF-068): supplier names differ from
	// WooCommerce names in accents, apostrophes, punctuation,
	// parenthetical parts and extra words (Brunei Darussalam,
	// China mainland). Normalise both sides the same way.
	$norm = static function ( string $value ): string {
		if ( function_exists( 'remove_accents' ) ) { $value = remove_accents( $value ); }
		$value = (string) preg_replace( '/\p{Mn}+/u', '', $value );
		$value = strtr( $value, array( '’' => "'", '‘' => "'", 'ô' => 'o', 'ç' => 'c', 'ã' => 'a', 'å' => 'a', 'é' => 'e', 'ü' => 'u', 'Å' => 'a', 'Ô' => 'o', 'Ç' => 'c', 'Ã' => 'a', 'É' => 'e', 'Ü' => 'u' ) );
		$value = strtolower( $value );
		$value = (string) preg_replace( '/[^a-z0-9]+/', ' ', $value );
		return trim( (string) preg_replace( '/\s+/', ' ', $value ) );
	};
	$wanted = $norm( $name );
	// Exact normalised match first, so colliding names such
	// as Virgin Islands (British) and Virgin Islands (U.S.)
	// can never steal each other's flag.
	foreach ( $countries as $code => $country ) {
		if ( is_string( $country ) && $wanted === $norm( $country ) ) {
			return strtoupper( (string) $code );
		}
	}
	// Prefix match only when exactly one country fits, so an
	// ambiguous name stays honestly unknown.
	$fits = array();
	foreach ( $countries as $code => $country ) {
		if ( ! is_string( $country ) ) { continue; }
		$plain = $norm( $country );
		if ( str_starts_with( $wanted, $plain . ' ' )
			|| str_starts_with( $plain, $wanted . ' ' ) ) {
			$fits[] = strtoupper( (string) $code );
		}
	}
	if ( 1 === count( $fits ) ) { return $fits[0]; }
	// Supplier aliases with no shared wording; the code must
	// still exist in the WooCommerce list.
	$aliases = array(
		'turkey' => 'TR',
		'democratic republic of the congo' => 'CD',
		'republic of the congo' => 'CG',
		'french saint martin' => 'MF',
		'north korea' => 'KP',
		'south korea' => 'KR',
		'virgin islands us' => 'VI',
		'united states' => 'US',
		'cote d ivoire' => 'CI',
		'curacao' => 'CW',
		'saint barthelemy' => 'BL',
	);
	if ( isset( $aliases[ $wanted ] ) && isset( $countries[ $aliases[ $wanted ] ] ) ) {
		return $aliases[ $wanted ];
	}
	$slug_code = strtoupper( trim( $slug ) );
	if ( 2 === strlen( $slug_code ) && isset( $countries[ $slug_code ] ) ) {
		return $slug_code;
	}
	return '';
}
/** Flag emoji from a two-letter code; empty when unknown. */
function chilly_lean_flag_emoji( string $code ): string {
	if ( 2 !== strlen( $code ) ) { return ''; }
	$flag = '';
	foreach ( str_split( strtoupper( $code ) ) as $letter ) {
		$flag .= mb_chr( 0x1F1E6 + ord( $letter ) - 65, 'UTF-8' );
	}
	return $flag;
}
/** Accessible flag with visible code badge as fallback. */
function chilly_lean_flag_html( string $name, string $slug = '' ): string {
	$code = chilly_lean_country_code( $name, $slug );
	if ( '' === $code ) {
		return '<span class="chilly-flag chilly-flag-unknown" role="img" aria-label="'
			. esc_attr__( 'Regional or unknown destination, no country flag', 'chilly-lean' )
			. '" data-country-code="">&#127760;</span>';
	}
	return '<span class="chilly-flag" role="img" aria-label="'
		. esc_attr( sprintf( __( 'Flag of %s', 'chilly-lean' ), $name ) )
		. '" data-country-code="' . esc_attr( $code ) . '"><span aria-hidden="true">'
		. esc_html( chilly_lean_flag_emoji( $code ) ) . '</span><span class="chilly-flag-code">'
		. esc_html( $code ) . '</span></span>';
}

/**
 * Destination list derived live from published product categories.
 * Empty catalogue is an honest placeholder state, never fake rows:
 * the invalid "invented destination" state is unrepresentable here.
 */
function chilly_lean_destinations( bool $popular = false ): string {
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
	// Story 101 (DEF-062): one card per country. Duplicate
	// categories for the same country merge into one entry with
	// the least published price and the total plan count; the
	// plain country page (shortest slug) is the link target.
	$by_country = array();
	foreach ( chilly_lean_destination_index() as $dest ) {
		$key  = strtolower( trim( $dest['name'] ) );
		$slug = (string) ( $dest['slug'] ?? '' );
		if ( ! isset( $by_country[ $key ] ) ) {
			$by_country[ $key ] = array(
				'name'  => $dest['name'],
				'url'   => $dest['url'],
				'slug'  => $slug,
				'plans' => 0,
				'price' => null,
			);
		}
		$by_country[ $key ]['plans'] += (int) $dest['plans'];
		$price = (float) $dest['minPriceUsd'];
		if ( null === $by_country[ $key ]['price'] || $price < $by_country[ $key ]['price'] ) {
			$by_country[ $key ]['price'] = $price;
		}
		if ( '' !== $slug && strlen( $slug ) < strlen( (string) $by_country[ $key ]['slug'] ) ) {
			$by_country[ $key ]['slug'] = $slug;
			$by_country[ $key ]['url']  = $dest['url'];
		}
	}
	foreach ( $terms as $term ) {
		$key = strtolower( trim( $term->name ) );
		if ( isset( $by_country[ $key ] ) ) {
			continue;
		}
		$link = get_term_link( $term );
		$by_country[ $key ] = array(
			'name'  => $term->name,
			'url'   => is_wp_error( $link ) ? '#' : $link,
			'slug'  => $term->slug,
			'plans' => 0,
			'price' => null,
		);
	}
	$entries = array_values( $by_country );
	if ( $popular ) {
		// Most plans first, then name: a stable, data-only order.
		usort(
			$entries,
			static fn( array $a, array $b ): int =>
				( $b['plans'] <=> $a['plans'] ) ?: strcasecmp( $a['name'], $b['name'] )
		);
		$entries = array_slice( $entries, 0, 8 );
	} else {
		usort(
			$entries,
			static fn( array $a, array $b ): int => strcasecmp( $a['name'], $b['name'] )
		);
	}
	$items = '';
	foreach ( $entries as $entry ) {
		$plans = (int) $entry['plans'];
		$price = null === $entry['price'] ? '' : (string) $entry['price'];
		$meta  = null === $entry['price'] ? '' : '<span class="chilly-dest-meta">'
			. esc_html( $plans . ' ' . ( 1 === $plans ? __( 'plan', 'chilly-lean' ) : __( 'plans', 'chilly-lean' ) ) )
			. ' &middot; ' . esc_html__( 'from', 'chilly-lean' )
			. ' <span data-chilly-price-usd="' . esc_attr( $price ) . '">USD '
			. esc_html( number_format( (float) $price, 2 ) ) . '</span></span>';
		$items .= '<li data-dest-name="' . esc_attr( $entry['name'] )
			. '" data-dest-plans="' . esc_attr( (string) $plans )
			. '" data-dest-min-price-usd="' . esc_attr( $price ) . '"><a href="'
			. esc_url( $entry['url'] ) . '">' . chilly_lean_flag_html( $entry['name'], $entry['slug'] )
			. '<span class="chilly-dest-main"><span class="chilly-dest-name">'
			. esc_html( $entry['name'] ) . '</span>' . $meta . '</span>'
			. '<span aria-hidden="true">&rsaquo;</span></a></li>';
	}
	if ( $popular ) {
		return '<div class="chilly-dest-wrap chilly-popular" data-popular-destinations="live">'
			. '<ul class="chilly-dest-list">' . $items . '</ul>'
			. '<p class="chilly-show-all-wrap"><a class="chilly-show-all" href="'
			. esc_url( home_url( '/destinations/' ) ) . '">'
			. esc_html__( 'Show all destinations', 'chilly-lean' ) . '</a></p></div>';
	}
	static $n = 0;
	++$n;
	$total    = count( $entries );
	$controls = '<div class="chilly-dest-controls" data-destination-sort-filter="live">'
		. '<label for="chilly-dest-filter-' . $n . '">' . esc_html__( 'Filter destinations', 'chilly-lean' )
		. '<input id="chilly-dest-filter-' . $n . '" class="chilly-dest-filter" type="search" '
		. 'placeholder="' . esc_attr__( 'Type a destination name', 'chilly-lean' )
		. '" autocomplete="off" maxlength="80" /></label>'
		. '<label for="chilly-dest-sort-' . $n . '">' . esc_html__( 'Sort destinations', 'chilly-lean' )
		. '<select id="chilly-dest-sort-' . $n . '" class="chilly-dest-sort">'
		. '<option value="name">' . esc_html__( 'Name A-Z', 'chilly-lean' ) . '</option>'
		. '<option value="price">' . esc_html__( 'Lowest price first', 'chilly-lean' ) . '</option>'
		. '<option value="plans">' . esc_html__( 'Most plans first', 'chilly-lean' ) . '</option>'
		. '</select></label>'
		. '<p class="chilly-dest-status" role="status" aria-live="polite" data-status-template="'
		. esc_attr__( '%1$s of %2$s destinations', 'chilly-lean' ) . '">'
		. esc_html( sprintf( __( '%1$s of %2$s destinations', 'chilly-lean' ), $total, $total ) ) . '</p></div>';
	return '<div class="chilly-dest-wrap" data-all-destinations="live">' . $controls
		. '<ul class="chilly-dest-list">' . $items . '</ul>'
		. '<p class="chilly-dest-empty chilly-empty" hidden>'
		. esc_html__( 'No destinations match your filter. Clear the filter to see every destination.', 'chilly-lean' )
		. '</p></div>';
}
/** Shortcode wrapper: WordPress passes attributes as an array,
 * which must never reach the bool parameter above (TypeError). */
function chilly_lean_destinations_shortcode(): string {
	return chilly_lean_destinations();
}
add_shortcode( 'chilly_destinations', 'chilly_lean_destinations_shortcode' );
/** Story 101: home popular destinations, at most eight. */
function chilly_lean_popular_destinations(): string {
	return chilly_lean_destinations( true );
}
add_shortcode( 'chilly_popular_destinations', 'chilly_lean_popular_destinations' );
/** Story 101: full destinations list at /destinations/, no DB page. */
function chilly_lean_destinations_page(): void {
	$path = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] )
		? trim( (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ), '/' ) : '';
	if ( 'destinations' !== $path ) { return; }
	$header = do_blocks( '<!-- wp:template-part {"slug":"header"} /-->' );
	$footer = do_blocks( '<!-- wp:template-part {"slug":"footer"} /-->' );
	status_header( 200 );
	echo '<!DOCTYPE html><html ' . get_language_attributes() . '><head><meta charset="'
		. esc_attr( get_bloginfo( 'charset' ) ) . '"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'
		. esc_html__( 'All destinations', 'chilly-lean' ) . ' | ' . esc_html( get_bloginfo( 'name' ) ) . '</title>';
	wp_head();
	echo '</head><body>' . $header;
	echo '<main id="chilly-main" tabindex="-1" class="chilly-section chilly-all-destinations">'
		. '<h1>' . esc_html__( 'All destinations', 'chilly-lean' ) . '</h1>'
		. '<p class="chilly-dest-sub">' . esc_html__( 'Every destination with published plans, once each, with the lowest published price. Pick one to see its plans.', 'chilly-lean' ) . '</p>'
		. chilly_lean_search_form()
		. chilly_lean_destinations()
		. '</main>';
	echo $footer;
	wp_footer();
	echo '</body></html>';
	exit;
}
add_action( 'template_redirect', 'chilly_lean_destinations_page' );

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
				? '<br><span data-chilly-price-usd="' . esc_attr( (string) (float) $price ) . '">' . esc_html( ( is_string( $currency ) && '' !== $currency ? $currency . ' ' : '' ) . number_format( (float) $price, 2 ) ) . '</span>' : '' );
		$items .= chilly_lean_fine_print( (int) $product->ID );
		$items .= '<br><a href="' . esc_url( (string) get_permalink( $product ) ) . '">'
			. esc_html__( 'View plan', 'chilly-lean' ) . '</a></li>';
	}
	return '<ul class="chilly-plan-grid">' . $items . '</ul>';
}
add_shortcode( 'chilly_plans', 'chilly_lean_plans' );

/** One-day plan: validity meta starts "1 day" (Story 54). */
function chilly_lean_one_day( mixed $validity ): bool {
	return is_string( $validity ) && 1 === preg_match( '/^1\s+day\b/i', trim( $validity ) );
}

/**
 * Story 55 / DEF-019: single plan-type classification, derived only
 * from the published title and meta. Unlimited when the name says
 * Unlimited, or when it is a one-day plan with fair-use meta (daily
 * allowance, then continuation at the fair-use speed on the plan).
 * Everything else is fixed, including a one-day plan with no
 * fair-use meta. Counts and row data-plan-type both use this result.
 */
function chilly_lean_plan_type( string $title, mixed $validity, mixed $fup ): string {
	if ( false !== stripos( $title, 'unlimited' ) ) {
		return 'unlimited';
	}
	return chilly_lean_one_day( $validity ) && is_string( $fup ) && '' !== trim( $fup )
		? 'unlimited' : 'fixed';
}

/**
 * Story 30: unlimited daily limit, plainly. Derived only from the
 * published title and validity/fair-use meta via the Story 55
 * classifier; absent fair-use meta is stated, never filled in.
 */
function chilly_lean_unlimited_note( string $title, mixed $validity, mixed $fup ): string {
	if ( 'unlimited' !== chilly_lean_plan_type( $title, $validity, $fup ) ) {
		return '';
	}
	if ( is_string( $fup ) && '' !== trim( $fup ) ) {
		return __( 'Unlimited daily plan: after the daily allowance in Fair use above, data continues at the fair-use speed shown. It is not unlimited full-speed data.', 'chilly-lean' );
	}
	return __( 'Unlimited plan: daily limit not provided by supplier, and fair-use throttle not provided by supplier. It is not unlimited full-speed data unless the supplier states so.', 'chilly-lean' );
}

/**
 * Story 30: the one fine-print renderer (destination rows, home plan
 * cards, product page; plain form carried into cart/checkout). Every
 * field derives live from WooCommerce product meta; absent supplier
 * facts read "not provided by supplier", never invented.
 */
function chilly_lean_fine_print( int $product_id, bool $plain = false ): string {
	$parts = array();
	foreach ( array(
		'_chilly_data' => __( 'Data', 'chilly-lean' ),
		'_chilly_validity' => __( 'Validity', 'chilly-lean' ),
		'_chilly_speed' => __( 'Speed', 'chilly-lean' ),
		'_chilly_fup' => __( 'Fair use', 'chilly-lean' ),
		'_chilly_network' => __( 'Network', 'chilly-lean' ),
		'_chilly_hotspot' => __( 'Hotspot', 'chilly-lean' ),
		'_chilly_activation' => __( 'Activation', 'chilly-lean' ),
	) as $key => $name ) {
		$val = get_post_meta( $product_id, $key, true );
		$val = is_string( $val ) && '' !== trim( $val ) ? trim( $val ) : __( 'not provided by supplier', 'chilly-lean' );
		// Story 85 (DEF-046): supplier values may repeat the label
		// ("Fair use: 512 Kbps"); strip one duplicate prefix.
		if ( 0 === stripos( $val, $name . ':' ) ) {
			$stripped = trim( substr( $val, strlen( $name ) + 1 ) );
			$val      = '' !== $stripped ? $stripped : __( 'not provided by supplier', 'chilly-lean' );
		}
		$parts[] = $plain ? $name . ': ' . $val
			: '<span class="chilly-fine-item"><strong>' . esc_html( $name ) . ':</strong> ' . esc_html( $val ) . '</span>';
	}
	$note = chilly_lean_unlimited_note(
		get_the_title( $product_id ),
		get_post_meta( $product_id, '_chilly_validity', true ),
		get_post_meta( $product_id, '_chilly_fup', true )
	);
	if ( '' !== $note ) {
		$parts[] = $plain ? $note
			: '<span class="chilly-fine-item chilly-unlimited-limit"><strong>' . esc_html__( 'Daily limit', 'chilly-lean' ) . ':</strong> ' . esc_html( $note ) . '</span>';
	}
	return $plain ? implode( ' · ', $parts )
		: '<span class="chilly-plan-fine">' . implode( '', $parts ) . '</span>';
}

/** Story 30: product page fine print, before any checkout path. */
function chilly_lean_product_fine_print(): void {
	// Single-product summary runs in the product post context, whose
	// typed ID is the product ID.
	$id = get_the_ID();
	if ( is_int( $id ) && $id > 0 ) {
		// Renderer escapes every meta value; heading escaped here.
		echo '<div class="chilly-product-fineprint"><h2>' . esc_html__( 'Plan fine print', 'chilly-lean' ) . '</h2>'
			. chilly_lean_fine_print( $id ) . '</div>';
	}
}
add_action( 'woocommerce_single_product_summary', 'chilly_lean_product_fine_print', 25 );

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
	$head = '<h1 class="chilly-dest-title">' . chilly_lean_flag_html( $term->name, $term->slug ) . ' ' . esc_html( $term->name ) . ' eSIM plans</h1>';
	if ( array() === $products ) {
		return '<section class="chilly-destination" data-destination-page="empty">' . $crumb . $head . $empty . '</section>';
	}
	// Story 55: classify each plan once from published title/meta;
	// the toggle counts and the row data-plan-type share the result.
	$counts = array( 'all' => count( $products ), 'unlimited' => 0, 'fixed' => 0 );
	$plan_types = array(); $one_days = array();
	foreach ( $products as $i => $product ) {
		$validity = get_post_meta( $product->ID, '_chilly_validity', true );
		$one_days[ $i ] = chilly_lean_one_day( $validity );
		$plan_types[ $i ] = chilly_lean_plan_type(
			get_the_title( $product ), $validity,
			get_post_meta( $product->ID, '_chilly_fup', true )
		);
		$counts[ $plan_types[ $i ] ]++;
	}
	$toggle = '<div class="chilly-data-toggle" role="group" aria-label="'
		. esc_attr__( 'Plan type', 'chilly-lean' ) . '">';
	foreach ( array(
		'all' => __( 'All plans', 'chilly-lean' ),
		'unlimited' => __( 'Unlimited data', 'chilly-lean' ),
		'fixed' => __( 'Fixed data', 'chilly-lean' ),
	) as $filter => $filter_label ) {
		$toggle .= '<button type="button" class="chilly-data-toggle-btn" data-filter="'
			. esc_attr( $filter ) . '" aria-pressed="' . ( 'all' === $filter ? 'true' : 'false' ) . '">'
			. esc_html( $filter_label ) . ' (' . esc_html( (string) $counts[ $filter ] ) . ')</button>';
	}
	$toggle .= '</div><p class="chilly-unlimited-note">'
		. esc_html__( 'Unlimited includes daily plans that continue at the fair-use speed shown on each plan after the daily allowance.', 'chilly-lean' )
		. '</p>';
	$rows = ''; $first_label = ''; $first_price = '0'; $first_one_day = false;
	foreach ( $products as $i => $product ) {
		$price = get_post_meta( $product->ID, '_price', true );
		$currency = get_post_meta( $product->ID, '_chilly_currency', true );
		$one_day = $one_days[ $i ];
		$label = ( is_string( $currency ) && '' !== $currency ? $currency . ' ' : '' )
			. ( is_string( $price ) && '' !== $price ? number_format( (float) $price, 2 ) : '' );
		if ( 0 === $i ) { $first_label = $label; $first_price = is_string( $price ) ? (string) (float) $price : '0'; $first_one_day = $one_day; }
		// Story 101 (DEF-062): card shows name and price; the full
		// fine print is one tap away, still before checkout.
		$fine = '<details class="chilly-plan-details"><summary>'
			. esc_html__( 'Plan details', 'chilly-lean' ) . '</summary>'
			. chilly_lean_fine_print( (int) $product->ID ) . '</details>';
		$rows .= '<label class="chilly-plan-row" data-plan-type="' . esc_attr( $plan_types[ $i ] ) . '"><input type="radio" name="chilly-plan" value="'
			. esc_attr( (string) $product->ID ) . '" data-price-label="' . esc_attr( $label ) . '" data-price-usd="' . esc_attr( is_string( $price ) ? (string) (float) $price : '0' )
			. '" data-one-day="' . ( $one_day ? '1' : '0' ) . '" data-plan-title="' . esc_attr( get_the_title( $product ) )
			. '" data-destination="' . esc_attr( $term->name ) . '" data-fine-print="' . esc_attr( chilly_lean_fine_print( (int) $product->ID, true ) ) . '"'
			. ( 0 === $i ? ' checked' : '' ) . ' /><div class="chilly-plan-main"><strong>'
			. esc_html( get_the_title( $product ) ) . '</strong>' . $fine
			. '</div><div class="chilly-plan-price-wrap"><span class="chilly-plan-price" data-chilly-price-usd="' . esc_attr( is_string( $price ) ? (string) (float) $price : '0' ) . '">' . esc_html( $label ) . '</span>'
			. ( $one_day ? '<span class="chilly-per-day">/' . esc_html__( 'day', 'chilly-lean' ) . '</span>' : '' ) . '</div></label>';
	}
	$days = '<span class="chilly-days-selector"' . ( $first_one_day ? '' : ' hidden' ) . '>'
		. '<span class="chilly-days-label">' . esc_html__( 'Days', 'chilly-lean' ) . '</span>'
		. '<button type="button" class="chilly-days-minus" aria-label="' . esc_attr__( 'Remove one day', 'chilly-lean' ) . '">&minus;</button>'
		. '<input class="chilly-days-input" type="number" min="1" max="30" step="1" value="1" aria-label="' . esc_attr__( 'Number of days', 'chilly-lean' ) . '" />'
		. '<button type="button" class="chilly-days-plus" aria-label="' . esc_attr__( 'Add one day', 'chilly-lean' ) . '">+</button></span>';
	// Story 61: travellers 1-10 for every plan type, default 1.
	$travellers = '<span class="chilly-travellers-selector">'
		. '<span class="chilly-travellers-label">' . esc_html__( 'Travellers', 'chilly-lean' ) . '</span>'
		. '<button type="button" class="chilly-travellers-minus" aria-label="' . esc_attr__( 'Remove one traveller', 'chilly-lean' ) . '">&minus;</button>'
		. '<input class="chilly-travellers-input" type="number" min="1" max="10" step="1" value="1" aria-label="' . esc_attr__( 'Number of travellers', 'chilly-lean' ) . '" />'
		. '<button type="button" class="chilly-travellers-plus" aria-label="' . esc_attr__( 'Add one traveller', 'chilly-lean' ) . '">+</button></span>';
	return '<section class="chilly-destination" data-destination-page="live" data-plan-count="'
		. esc_attr( (string) count( $products ) ) . '">' . $crumb . $head
		. '<p class="chilly-dest-sub">' . esc_html__( 'Every fact below comes from the published plan. Fine print is shown before checkout.', 'chilly-lean' )
		. ' <a class="chilly-compat-link" href="' . esc_url( home_url( '/compatibility/' ) ) . '">'
		. esc_html__( 'Check phone compatibility', 'chilly-lean' ) . '</a></p>'
		. $toggle
		. '<form class="chilly-plan-form">' . $rows
		. '<p class="chilly-no-matching-plans" hidden>' . esc_html__( 'No plans of this type for this destination yet. Choose All plans to see every published plan.', 'chilly-lean' ) . '</p>'
		. '<div class="chilly-checkout-bar"><span>' . esc_html__( 'Selected plan', 'chilly-lean' )
		. ': <strong class="chilly-selected-price" data-chilly-price-usd="' . esc_attr( $first_price ) . '">' . esc_html( $first_label ) . '</strong>'
		. ' <span class="chilly-price-breakdown"></span></span>' . $days . $travellers
		. '<button type="button" class="chilly-add-to-cart">' . esc_html__( 'Add to cart', 'chilly-lean' ) . '</button>'
		. '<a class="chilly-view-cart" href="' . esc_url( home_url( '/cart/' ) ) . '">' . esc_html__( 'View cart', 'chilly-lean' ) . '</a>'
		. '<span class="chilly-added-note" role="status"></span>'
		. '<button type="button" class="chilly-checkout-btn" disabled aria-disabled="true" data-dry-run="1">'
		. esc_html__( 'Checkout (dry-run)', 'chilly-lean' ) . '</button></div>'
		. '<p class="chilly-dryrun-note">' . esc_html__( 'Dry-run staging: adding to cart takes no payment and provisions no eSIM.', 'chilly-lean' ) . '</p></form></section>';
}
add_shortcode( 'chilly_destination', 'chilly_lean_destination' );
/**
 * Story 117 (DEF-076): the shortcode block autop-wraps output,
 * inserting paragraph tags inside plan labels so browsers nest
 * cards inside cards and Unlimited rows hide inside Fixed rows.
 * Render our destination shortcode raw, never autop-wrapped.
 */
/**
 * @param array<string, mixed> $block Block being rendered.
 */
function chilly_lean_destination_no_autop( string $content, array $block ): string {
	if ( 'core/shortcode' !== ( $block['blockName'] ?? '' ) ) { return $content; }
	if ( ! str_contains( $content, 'chilly-plan-form' ) ) { return $content; }
	return do_shortcode( '[chilly_destination]' );
}
add_filter( 'render_block', 'chilly_lean_destination_no_autop', 10, 2 );

/**
 * Story 53: destination search index derived live from published
 * WooCommerce categories + least published plan price per destination.
 * One grouped query, transient-cached; nothing hardcoded, empty
 * catalogue yields an empty index (honest placeholder in the UI).
 * @return array<int,array{slug?:string,name:string,url:string,plans:int,minPriceUsd:float}>
 */
function chilly_lean_destination_index(): array {
	if ( ! taxonomy_exists( 'product_cat' ) || ! post_type_exists( 'product' ) ) {
		return array();
	}
	$cached = get_transient( 'chilly_destination_index_v3' );
	if ( is_array( $cached ) ) {
		return $cached;
	}
	global $wpdb;
	$rows = $wpdb->get_results(
		"SELECT t.name, t.slug, COUNT(DISTINCT p.ID) AS plans, MIN(CAST(pm.meta_value AS DECIMAL(12,4))) AS min_price
		 FROM {$wpdb->terms} t
		 JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id AND tt.taxonomy = 'product_cat'
		 JOIN {$wpdb->term_relationships} tr ON tr.term_taxonomy_id = tt.term_taxonomy_id
		 JOIN {$wpdb->posts} p ON p.ID = tr.object_id AND p.post_type = 'product' AND p.post_status = 'publish'
		 JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_price' AND pm.meta_value <> ''
		 GROUP BY t.term_id, t.name, t.slug ORDER BY t.name ASC, LENGTH(t.slug) ASC"
	);
	$index = array();
	if ( is_array( $rows ) ) {
		foreach ( $rows as $row ) {
			$link = get_term_link( (string) $row->slug, 'product_cat' );
			if ( is_wp_error( $link ) ) {
				continue;
			}
			$code = chilly_lean_country_code( (string) $row->name, (string) $row->slug );
			$index[] = array(
				'code'        => $code,
				'flag'        => chilly_lean_flag_emoji( $code ),
				'slug'        => (string) $row->slug,
				'name'        => (string) $row->name,
				'url'         => $link,
				'plans'       => (int) $row->plans,
				'minPriceUsd' => round( (float) $row->min_price, 2 ),
			);
		}
	}
	set_transient( 'chilly_destination_index_v3', $index, HOUR_IN_SECONDS );
	return $index;
}
function chilly_lean_destination_index_script(): void {
	echo '<script>window.chillyDestinations = '
		. wp_json_encode( chilly_lean_destination_index() ) . ';</script>';
}
add_action( 'wp_footer', 'chilly_lean_destination_index_script', 5 );
/** Story 53 search form: dropdown + no-JS submit resolution. */
function chilly_lean_search_form(): string {
	static $n = 0;
	++$n;
	$id = 'chilly-search-list-' . $n;
	return '<form class="chilly-search" method="get" role="search" action="' . esc_url( home_url( '/' ) ) . '">'
		. '<div class="chilly-search-pill"><label class="screen-reader-text" for="chilly-search-input-' . $n . '">'
		. esc_html__( 'Where are you travelling?', 'chilly-lean' ) . '</label>'
		. '<input id="chilly-search-input-' . $n . '" class="chilly-search-input" type="search" name="chilly_destination" '
		. 'placeholder="' . esc_attr__( 'Where are you travelling?', 'chilly-lean' ) . '" autocomplete="off" '
		. 'role="combobox" aria-expanded="false" aria-controls="' . esc_attr( $id ) . '" aria-autocomplete="list" maxlength="80" />'
		. '<button class="chilly-search-btn" type="submit">' . esc_html__( 'Search', 'chilly-lean' ) . '</button></div>'
		. '<ul id="' . esc_attr( $id ) . '" class="chilly-search-dropdown" role="listbox" hidden></ul></form>';
}
add_shortcode( 'chilly_destination_search', 'chilly_lean_search_form' );
/** No-JS / direct submit: destination -> category, else product search. */
function chilly_lean_search_redirect(): void {
	if ( ! isset( $_GET['chilly_destination'] ) || ! is_string( $_GET['chilly_destination'] ) ) {
		return;
	}
	$query = sanitize_text_field( wp_unslash( $_GET['chilly_destination'] ) );
	if ( '' === $query ) {
		return;
	}
	$index = chilly_lean_destination_index();
	usort( $index, static function ( array $a, array $b ) use ( $query ): int {
		$ae = 0 === strcasecmp( $a['name'], $query ) ? 0 : 1;
		$be = 0 === strcasecmp( $b['name'], $query ) ? 0 : 1;
		// Story 29: exact name prefers the plain country page
		// (shortest slug), not a same-name regional bundle.
		return ( $ae <=> $be ) ?: ( strlen( $a['slug'] ?? $a['url'] ) <=> strlen( $b['slug'] ?? $b['url'] ) );
	} );
	foreach ( $index as $dest ) {
		if ( 0 === strcasecmp( $dest['name'], $query ) || false !== stripos( $dest['name'], $query ) ) {
			wp_safe_redirect( $dest['url'] );
			exit;
		}
	}
	wp_safe_redirect( add_query_arg( array( 's' => $query, 'post_type' => 'product' ), home_url( '/' ) ) );
	exit;
}
add_action( 'template_redirect', 'chilly_lean_search_redirect' );

/** Story 53: least-price index must not serve stale prices. */
function chilly_lean_destination_index_flush(): void {
	delete_transient( 'chilly_destination_index_v3' );
	delete_transient( 'chilly_destination_index_v1' );
}
add_action( 'save_post_product', 'chilly_lean_destination_index_flush' );
add_action( 'deleted_post', 'chilly_lean_destination_index_flush' );
add_action( 'edited_product_cat', 'chilly_lean_destination_index_flush' );
add_action( 'created_product_cat', 'chilly_lean_destination_index_flush' );
add_action( 'deleted_product_cat', 'chilly_lean_destination_index_flush' );

/**
 * Story 54: clear dry-run cart and checkout panels. The cart lives only
 * in the browser (localStorage); products stay not purchasable, no
 * WooCommerce order, payment or provisioning is created.
 */
function chilly_lean_cart_checkout_panel( string $content ): string {
	static $done = false;
	if ( $done || ! is_main_query() || ! in_the_loop() ) {
		return $content;
	}
	$is_cart_page = function_exists( 'is_cart' ) && is_cart();
	$is_checkout_page = function_exists( 'is_checkout' ) && is_checkout();
	if ( ! $is_cart_page && ! $is_checkout_page ) {
		return $content;
	}
	$done = true;
	$kind = $is_checkout_page ? 'checkout' : 'cart';
	$panel = '<section class="' . ( $is_checkout_page ? 'chilly-dryrun-checkout' : 'chilly-dryrun-cart' )
		. '" data-dryrun-panel="' . $kind . '"><h2>'
		. esc_html( $is_checkout_page ? __( 'Checkout summary (dry-run)', 'chilly-lean' ) : __( 'Your cart (dry-run)', 'chilly-lean' ) ) . '</h2>'
		. '<div class="chilly-cart-items"></div>'
		. '<p class="chilly-cart-empty">' . esc_html__( 'Your cart is empty.', 'chilly-lean' )
		. ' <a href="' . esc_url( home_url( '/shop/' ) ) . '">' . esc_html__( 'Browse destinations', 'chilly-lean' ) . '</a></p>'
		. '<p class="chilly-cart-total-row">' . esc_html__( 'Total', 'chilly-lean' )
		. ': <strong class="chilly-cart-total">USD 0.00</strong></p>';
	// Story 94 (DEF-055): coupon dry-run check in cart and
	// checkout. Checking a code never changes the total or
	// payment on this staging site; the answer comes from the
	// plugin handler and is announced politely.
	$coupon_state = isset( $_GET['coupon_state'] ) && is_string( $_GET['coupon_state'] ) ? sanitize_text_field( wp_unslash( $_GET['coupon_state'] ) ) : 'idle';
	if ( ! in_array( $coupon_state, array( 'invalid-format', 'unknown', 'recognised-dry-run', 'rate-limited' ), true ) ) { $coupon_state = 'idle'; }
	$coupon_message = 'idle' !== $coupon_state && function_exists( 'chilly_coupon_dry_run_message' ) ? chilly_coupon_dry_run_message( $coupon_state ) : '';
	$panel .= '<form class="chilly-coupon-dry-run" data-coupon-dry-run="1" method="post" action="'
		. esc_url( admin_url( 'admin-post.php' ) ) . '">'
		. wp_nonce_field( 'chilly_coupon_dry_run', '_wpnonce', true, false )
		. '<input type="hidden" name="action" value="chilly_coupon_dry_run_check" />'
		. '<input type="hidden" name="chilly_coupon_return" value="' . $kind . '" />'
		. '<label for="chilly-coupon-code-' . $kind . '">' . esc_html__( 'Coupon code (dry-run check)', 'chilly-lean' ) . '</label>'
		. '<input id="chilly-coupon-code-' . $kind . '" class="chilly-coupon-code" type="text" name="chilly_coupon_code" maxlength="32" autocomplete="off" autocapitalize="characters" spellcheck="false" aria-describedby="chilly-coupon-note-' . $kind . '" />'
		. '<button type="submit" class="chilly-coupon-check">' . esc_html__( 'Check code (dry-run)', 'chilly-lean' ) . '</button>'
		. '<p class="chilly-coupon-note" id="chilly-coupon-note-' . $kind . '">'
		. esc_html__( 'Dry-run check only: checking a code does not change your total or payment on this staging site.', 'chilly-lean' ) . '</p>'
		. '<p class="chilly-coupon-status" data-coupon-state="' . esc_attr( $coupon_state ) . '" aria-live="polite">'
		. esc_html( $coupon_message ) . '</p></form>';
	if ( $is_cart_page ) {
		$panel .= '<p class="chilly-cart-actions"><button type="button" class="chilly-clear-cart">'
			. esc_html__( 'Clear cart', 'chilly-lean' ) . '</button> '
			. '<a class="chilly-go-checkout" href="' . esc_url( home_url( '/checkout/?chilly-dry-run=1' ) ) . '">'
			. esc_html__( 'Go to checkout', 'chilly-lean' ) . '</a></p>';
	} else {
		// Story 86 (DEF-047): terms tick-box before pay,
		// unchecked by default. Ticking never enables payment on
		// this dry-run staging site; the pay button stays disabled.
		$panel .= '<label class="chilly-terms-consent" data-terms-consent="1">'
			. '<input type="checkbox" name="chilly_terms_accept" value="1" required aria-describedby="chilly-terms-note" /> '
			. esc_html__( 'I have read and agree to the', 'chilly-lean' ) . ' '
			. '<a href="' . esc_url( home_url( '/terms/' ) ) . '">' . esc_html__( 'Terms', 'chilly-lean' ) . '</a> '
			. esc_html__( 'and', 'chilly-lean' ) . ' '
			. '<a href="' . esc_url( home_url( '/refund-policy/' ) ) . '">' . esc_html__( 'Refund policy', 'chilly-lean' ) . '</a>.'
			. '</label>'
			. '<p class="chilly-terms-note" id="chilly-terms-note" data-terms-state="unticked" aria-live="polite">'
			. esc_html__( 'Tick the box to confirm you accept the terms. Payment stays disabled on this dry-run staging site either way.', 'chilly-lean' ) . '</p>'
			. '<p><button type="button" class="chilly-pay-btn" disabled aria-disabled="true" data-dry-run="1">'
			. esc_html__( 'Pay (dry-run disabled)', 'chilly-lean' ) . '</button></p>'
			. '<p class="chilly-dryrun-note">' . esc_html__( 'Dry-run staging: no payment is taken, no eSIM is provisioned and no order is created.', 'chilly-lean' ) . '</p>';
	}
	// Story 85 (DEF-046): one cart/checkout panel only; the Woo
	// empty-cart block below duplicated it on the same page.
	return $panel . '</section>';
}
add_filter( 'the_content', 'chilly_lean_cart_checkout_panel' );
/** Let the dry-run checkout summary render even though the Woo cart is empty. */
function chilly_lean_dryrun_checkout_no_redirect( bool $redirect ): bool {
	return isset( $_GET['chilly-dry-run'] ) ? false : $redirect;
}
add_filter( 'woocommerce_checkout_redirect_empty_cart', 'chilly_lean_dryrun_checkout_no_redirect' );

/**
 * Story 57: phone compatibility check. Guidance only: no form,
 * no input, no lookup, no personal data collected, and no fake
 * verdict — an unclear check stays honestly unknown. Brand/model
 * notes are general public knowledge, labelled check manufacturer.
 */
function chilly_lean_compatibility(): string {
	$cards = array(
		array( __( '1. Is your phone carrier-unlocked?', 'chilly-lean' ),
			__( 'An eSIM from Chilly only works in a carrier-unlocked phone. If your phone is locked to one carrier, another carrier eSIM will not activate. Ask your carrier whether your phone is unlocked, or test with a SIM from a different carrier. Paying off the phone does not always unlock it automatically.', 'chilly-lean' ) ),
		array( __( '2. Does your phone support eSIM?', 'chilly-lean' ),
			__( 'Open Settings and search for eSIM. On iPhone, look under Mobile Data or Cellular for Add eSIM. On Android, look under Network, Connections or SIMs for Add eSIM; the exact menu varies by brand. If there is no Add eSIM option anywhere, your phone probably does not support eSIM.', 'chilly-lean' ) ),
		array( __( '3. Dial *#06# and look for an EID', 'chilly-lean' ),
			__( 'Open the phone dialler and dial *#06#. If the screen lists an EID number as well as the IMEI, that is a strong sign the phone has eSIM hardware. If no EID is listed, go back to the settings check in step 2. Do not share your EID or IMEI with anyone — Chilly never asks for them.', 'chilly-lean' ) ),
		array( __( 'General brand and model guidance', 'chilly-lean' ),
			__( 'As general guidance only: many iPhone models from the XS and XR generation onwards, many Google Pixel models from the Pixel 3 generation onwards, and many recent Samsung Galaxy S, Note and Z models include eSIM. This is not a complete device list and not a guarantee: region and carrier variants differ, and some models sold in some countries have no eSIM. Always check the manufacturer or your carrier for your exact model before buying.', 'chilly-lean' ) ),
	);
	$html = '<section class="chilly-compat" data-compatibility-check="live">'
		. '<h1>' . esc_html__( 'Check your phone before you buy', 'chilly-lean' ) . '</h1>'
		. '<p class="chilly-compat-sub">' . esc_html__( 'Two things decide whether a Chilly eSIM can work on your phone: it must be carrier-unlocked, and it must support eSIM. These three checks take a minute and need no account.', 'chilly-lean' ) . '</p><div class="chilly-compat-grid">';
	foreach ( $cards as $card ) {
		$code = str_contains( $card[0], '*#06#' ) ? '<p class="chilly-compat-code" aria-label="Dial star, hash, zero, six, hash">*#06#</p>' : '';
		$html .= '<article class="chilly-compat-card"><h2>' . esc_html( $card[0] ) . '</h2>' . $code . '<p>' . esc_html( $card[1] ) . '</p></article>';
	}
	$html .= '</div><div class="chilly-compat-unknown"><h2>' . esc_html__( 'Still not sure? The honest answer is unknown.', 'chilly-lean' ) . '</h2><p>'
		. esc_html__( 'We cannot check your exact phone from this website, and this page collects nothing from you: there is no form and nothing is sent or stored. If any check above is unclear, treat compatibility as unknown and ask the manufacturer or your carrier before buying, rather than guessing.', 'chilly-lean' )
		. '</p><p><a class="chilly-compat-cta" href="' . esc_url( home_url( '/shop/' ) ) . '">' . esc_html__( 'Browse destinations', 'chilly-lean' ) . '</a></p></div></section>';
	return $html;
}
add_shortcode( 'chilly_compatibility', 'chilly_lean_compatibility' );
/** Story 57: serve /compatibility/ from the theme, no DB page needed. */
function chilly_lean_compatibility_page(): void {
	$path = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] )
		? trim( (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ), '/' ) : '';
	if ( 'compatibility' !== $path ) { return; }
	// Render the parts before wp_head(): rendering enqueues block
	// script modules (navigation imports @wordpress/interactivity),
	// and wp_head prints the import map for modules enqueued by
	// then. Rendering after wp_head left the module unresolvable.
	$header = do_blocks( '<!-- wp:template-part {"slug":"header"} /-->' );
	$footer = do_blocks( '<!-- wp:template-part {"slug":"footer"} /-->' );
	status_header( 200 );
	echo '<!DOCTYPE html><html ' . get_language_attributes() . '><head><meta charset="'
		. esc_attr( get_bloginfo( 'charset' ) ) . '"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'
		. esc_html__( 'Phone compatibility check', 'chilly-lean' ) . ' | ' . esc_html( get_bloginfo( 'name' ) ) . '</title>';
	wp_head();
	echo '</head><body>';
	echo $header;
	echo '<main class="chilly-section">' . chilly_lean_compatibility() . '</main>';
	echo $footer;
	wp_footer();
	echo '</body></html>';
	exit;
}
add_action( 'template_redirect', 'chilly_lean_compatibility_page' );

/** Story 60: consent banner, rendered hidden on every page (cache-safe:
 * the script shows it only when no valid choice cookie exists). */
function chilly_lean_cookie_banner(): void {
	$btn = static fn( string $v, string $label ): string => '<button type="button" class="chilly-cookie-btn" data-cookie-choice="' . $v . '">' . esc_html( $label ) . '</button>';
	echo '<section class="chilly-cookie-banner" data-cookie-consent hidden aria-label="'
		. esc_attr__( 'Cookie choice', 'chilly-lean' ) . '"><p><strong>'
		. esc_html__( 'Your cookie choice', 'chilly-lean' ) . '</strong> '
		. esc_html__( 'We use necessary cookies to run the shop and remember this choice. Optional cookies are off unless you accept. We do not currently use analytics or advertising cookies; the only optional cookie is affiliate attribution.', 'chilly-lean' )
		. ' <a href="' . esc_url( home_url( '/cookies/' ) ) . '">' . esc_html__( 'Read the cookie page', 'chilly-lean' ) . '</a></p>'
		. '<div class="chilly-cookie-actions">'
		. $btn( 'accepted', __( 'Accept optional', 'chilly-lean' ) )
		. $btn( 'rejected', __( 'Reject optional', 'chilly-lean' ) )
		. '</div></section>';
}
add_action( 'wp_footer', 'chilly_lean_cookie_banner' );
/** Story 60: cookie page lists only storage this site really uses. */
function chilly_lean_cookies(): string {
	$rows = array(
		array( 'chilly_cookie_consent', __( 'Necessary. Remembers your accept or reject choice for 180 days.', 'chilly-lean' ) ),
		array( __( 'WordPress login and shop session cookies', 'chilly-lean' ), __( 'Necessary. Set only when you sign in or use the basket, so the shop knows it is you.', 'chilly-lean' ) ),
		array( 'chilly_ref', __( 'Optional, affiliate attribution for 30 days. Set only after you accept optional cookies and arrive through an affiliate link; rejecting clears it.', 'chilly-lean' ) ),
		array( 'chilly-theme, chilly-currency, chilly-language, chilly-dryrun-cart', __( 'Functional browser storage on your device, set only by your own choices (theme, currency, language, dry-run basket). Not sent to us as tracking.', 'chilly-lean' ) ),
	);
	$html = '<section class="chilly-cookies" data-cookie-page="live"><h1>'
		. esc_html__( 'Cookies and browser storage', 'chilly-lean' ) . '</h1><p>'
		. esc_html__( 'No analytics or advertising cookies are currently used, and no optional tracking runs before you accept. If that ever changes, this page will name it first and it will still wait for your acceptance.', 'chilly-lean' )
		. '</p><p role="status" data-cookie-status></p><div class="chilly-cookie-actions">'
		. '<button type="button" class="chilly-cookie-btn" data-cookie-choice="accepted">' . esc_html__( 'Accept optional', 'chilly-lean' ) . '</button>'
		. '<button type="button" class="chilly-cookie-btn" data-cookie-choice="rejected">' . esc_html__( 'Reject optional', 'chilly-lean' ) . '</button></div><ul class="chilly-cookie-list">';
	foreach ( $rows as $row ) {
		$html .= '<li><strong>' . esc_html( $row[0] ) . '</strong> — ' . esc_html( $row[1] ) . '</li>';
	}
	return $html . '</ul><p><a href="' . esc_url( home_url( '/privacy-policy/' ) ) . '">'
		. esc_html__( 'Privacy policy', 'chilly-lean' ) . '</a></p></section>';
}
add_shortcode( 'chilly_cookies', 'chilly_lean_cookies' );
/** Story 60: serve /cookies/ from the theme, no DB page needed. */
function chilly_lean_cookies_page(): void {
	$path = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] )
		? trim( (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ), '/' ) : '';
	if ( 'cookies' !== $path ) { return; }
	$header = do_blocks( '<!-- wp:template-part {"slug":"header"} /-->' );
	$footer = do_blocks( '<!-- wp:template-part {"slug":"footer"} /-->' );
	status_header( 200 );
	echo '<!DOCTYPE html><html ' . get_language_attributes() . '><head><meta charset="'
		. esc_attr( get_bloginfo( 'charset' ) ) . '"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'
		. esc_html__( 'Cookies', 'chilly-lean' ) . ' | ' . esc_html( get_bloginfo( 'name' ) ) . '</title>';
	wp_head();
	echo '</head><body>' . $header;
	$legal = function_exists( 'chilly_legal_version_line' ) ? chilly_legal_version_line( 'unknown' ) : '';
	echo '<main class="chilly-section">' . chilly_lean_cookies() . $legal . '</main>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in chilly_legal_version_line.
	echo $footer;
	wp_footer();
	echo '</body></html>';
	exit;
}
add_action( 'template_redirect', 'chilly_lean_cookies_page' );

/**
 * Story 63: eSIM install guides. General device steps only: menu
 * names vary, no carrier or plan fact is stated, and dry-run
 * honesty says no QR code is delivered on this test site yet.
 */
function chilly_lean_install_guides(): string {
	$sections = array(
		array( __( 'Before you start', 'chilly-lean' ), 'ul', array(
			__( 'Your phone must be carrier-unlocked and must support eSIM. If you are not sure, check first and treat an unclear answer as unknown.', 'chilly-lean' ),
			__( 'Keep your install details private. Do not share your EID, IMEI or QR code with anyone.', 'chilly-lean' ),
			__( 'Menu names vary by maker, model and software version. If the wording on your phone differs, look for an Add eSIM option in the mobile or SIM settings.', 'chilly-lean' ),
		) ),
		array( __( 'Install on iPhone', 'chilly-lean' ), 'ol', array(
			__( 'Open Settings, then Mobile Data or Cellular. The name varies.', 'chilly-lean' ),
			__( 'Tap Add eSIM.', 'chilly-lean' ),
			__( 'Scan the QR code if one is provided, or enter the details manually if manual details are provided.', 'chilly-lean' ),
			__( 'Follow the steps on the screen, then give the new line a clear label, for example Travel.', 'chilly-lean' ),
		) ),
		array( __( 'Install on Android', 'chilly-lean' ), 'ol', array(
			__( 'Open Settings, then Network or Connections. The name varies by maker.', 'chilly-lean' ),
			__( 'Open SIMs or SIM manager, then tap Add eSIM. The wording varies by maker.', 'chilly-lean' ),
			__( 'Scan the QR code if one is provided, or enter the details manually if manual details are provided.', 'chilly-lean' ),
			__( 'Follow the steps on the screen, then give the new line a clear label, for example Travel.', 'chilly-lean' ),
		) ),
		array( __( 'After you install', 'chilly-lean' ), 'ul', array(
			__( 'Choose the new line for mobile data when you want to use the plan.', 'chilly-lean' ),
			__( 'Turn on data roaming for the new line only if the fine print for your plan says to. Not every plan needs the same setting, so check the fine print rather than guessing.', 'chilly-lean' ),
			__( 'Check the fine print for when the plan starts and how long it lasts. This guide cannot state that for your plan.', 'chilly-lean' ),
		) ),
		array( __( 'No signal? Try these checks', 'chilly-lean' ), 'ul', array(
			__( 'Restart the phone.', 'chilly-lean' ),
			__( 'Check the new line is turned on and is the line chosen for mobile data.', 'chilly-lean' ),
			__( 'Check the plan validity and activation wording in the fine print.', 'chilly-lean' ),
			__( 'Check the phone is still carrier-unlocked and supports eSIM.', 'chilly-lean' ),
			__( 'If it still does not work, contact support. Never send your EID, IMEI or QR code.', 'chilly-lean' ),
		) ),
	);
	$html = '<section class="chilly-install" data-install-guides="live"><h1>'
		. esc_html__( 'Install your eSIM', 'chilly-lean' ) . '</h1>'
		. '<p class="chilly-install-note">' . esc_html__( 'On this test site today, checkout is a dry-run: no payment is taken, no eSIM is provisioned and no QR code is delivered yet. This guide explains the general steps you will use when a plan is delivered to you. It does not promise how delivery will happen.', 'chilly-lean' ) . '</p>';
	foreach ( $sections as $index => $section ) {
		$html .= '<h2>' . esc_html( $section[0] ) . '</h2><' . $section[1] . ' class="chilly-install-list">';
		foreach ( $section[2] as $item ) {
			$html .= '<li>' . esc_html( $item ) . '</li>';
		}
		$html .= '</' . $section[1] . '>';
		if ( 0 === $index ) {
			$html .= '<p><a class="chilly-install-link" href="' . esc_url( home_url( '/compatibility/' ) ) . '">'
				. esc_html__( 'Check phone compatibility', 'chilly-lean' ) . '</a></p>';
		}
	}
	return $html . '<p><a class="chilly-install-link" href="' . esc_url( home_url( '/support/' ) ) . '">'
		. esc_html__( 'Contact support', 'chilly-lean' ) . '</a></p></section>';
}
add_shortcode( 'chilly_install_guides', 'chilly_lean_install_guides' );
/** Story 63: serve /install/ from the theme, no DB page needed. */
function chilly_lean_install_page(): void {
	$path = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] )
		? trim( (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ), '/' ) : '';
	if ( 'install' !== $path ) { return; }
	// Header/footer parts first, as on /compatibility/ (Story 59).
	$header = do_blocks( '<!-- wp:template-part {"slug":"header"} /-->' );
	$footer = do_blocks( '<!-- wp:template-part {"slug":"footer"} /-->' );
	status_header( 200 );
	echo '<!DOCTYPE html><html ' . get_language_attributes() . '><head><meta charset="'
		. esc_attr( get_bloginfo( 'charset' ) ) . '"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'
		. esc_html__( 'Install your eSIM', 'chilly-lean' ) . ' | ' . esc_html( get_bloginfo( 'name' ) ) . '</title>';
	wp_head();
	echo '</head><body>' . $header;
	echo '<main class="chilly-section">' . chilly_lean_install_guides() . '</main>';
	echo $footer;
	wp_footer();
	echo '</body></html>';
	exit;
}
add_action( 'template_redirect', 'chilly_lean_install_page' );

/**
 * Story 82 (DEF-043): hotspot and dual SIM guide. General device
 * steps only. Whether hotspot is allowed depends on the plan
 * fine print; where supplier data is silent the plan page says
 * not provided, and this guide never promises it.
 */
function chilly_lean_hotspot_guide(): string {
	$sections = array(
		array( __( 'First check your plan', 'chilly-lean' ), array(
			__( 'Hotspot sharing depends on your plan. Check the hotspot line in the fine print before you buy and before you travel.', 'chilly-lean' ),
			__( 'If the fine print says hotspot is not provided by the supplier, treat that as unknown. Do not assume sharing will work.', 'chilly-lean' ),
			__( 'Sharing uses your plan data faster. A daily limit or fair-use speed in the fine print still applies while sharing.', 'chilly-lean' ),
		) ),
		array( __( 'Turn on hotspot sharing', 'chilly-lean' ), array(
			__( 'Make sure the travel eSIM line is turned on and is the line chosen for mobile data.', 'chilly-lean' ),
			__( 'Open Settings and look for Personal Hotspot, Hotspot or Tethering. The name varies by maker and model.', 'chilly-lean' ),
			__( 'Set a strong hotspot password that you do not use anywhere else, then turn sharing on.', 'chilly-lean' ),
			__( 'Connect the other device to your hotspot name and enter that password. Turn sharing off when you finish to save battery and data.', 'chilly-lean' ),
		) ),
		array( __( 'Keep your own number with dual SIM', 'chilly-lean' ), array(
			__( 'Keep your home line on for calls and text messages if you need your own number, and choose the travel eSIM line for mobile data.', 'chilly-lean' ),
			__( 'Give each line a clear label, for example Home and Travel, so you can see which line is doing what.', 'chilly-lean' ),
			__( 'Your home carrier may charge for roaming calls, texts or data. Check your home plan before you travel; this guide cannot state those charges.', 'chilly-lean' ),
			__( 'If you do not need your home line while travelling, you may turn it off. Some phones and plans behave differently, so check your phone settings first.', 'chilly-lean' ),
		) ),
	);
	$html = '<section class="chilly-install" data-hotspot-guide="live"><h1>'
		. esc_html__( 'Hotspot and dual SIM guide', 'chilly-lean' ) . '</h1>'
		. '<p class="chilly-install-note">' . esc_html__( 'General steps only. Menu names vary by phone, and whether hotspot sharing is allowed depends on your plan fine print.', 'chilly-lean' ) . '</p>';
	foreach ( $sections as $section ) {
		$html .= '<h2>' . esc_html( $section[0] ) . '</h2><ul class="chilly-install-list">';
		foreach ( $section[1] as $item ) {
			$html .= '<li>' . esc_html( $item ) . '</li>';
		}
		$html .= '</ul>';
	}
	return $html . '<p><a class="chilly-install-link" href="' . esc_url( home_url( '/install/' ) ) . '">'
		. esc_html__( 'Install your eSIM', 'chilly-lean' ) . '</a> <a class="chilly-install-link" href="' . esc_url( home_url( '/support/' ) ) . '">'
		. esc_html__( 'Contact support', 'chilly-lean' ) . '</a></p></section>';
}
add_shortcode( 'chilly_hotspot_guide', 'chilly_lean_hotspot_guide' );
/** Story 82: serve /hotspot-guide/ from the theme, no DB page. */
function chilly_lean_hotspot_page(): void {
	$path = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] )
		? trim( (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ), '/' ) : '';
	if ( 'hotspot-guide' !== $path ) { return; }
	$header = do_blocks( '<!-- wp:template-part {"slug":"header"} /-->' );
	$footer = do_blocks( '<!-- wp:template-part {"slug":"footer"} /-->' );
	status_header( 200 );
	echo '<!DOCTYPE html><html ' . get_language_attributes() . '><head><meta charset="'
		. esc_attr( get_bloginfo( 'charset' ) ) . '"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'
		. esc_html__( 'Hotspot and dual SIM guide', 'chilly-lean' ) . ' | ' . esc_html( get_bloginfo( 'name' ) ) . '</title>';
	wp_head();
	echo '</head><body>' . $header;
	echo '<main class="chilly-section">' . chilly_lean_hotspot_guide() . '</main>';
	echo $footer;
	wp_footer();
	echo '</body></html>';
	exit;
}
add_action( 'template_redirect', 'chilly_lean_hotspot_page' );


/**
 * Story 105 (DEF-066): guides index. Links only guides that
 * already exist; no blog article or fact is invented.
 */
function chilly_lean_guides_index(): string {
	$guides = array(
		array( __( 'What is an eSIM?', 'chilly-lean' ), '/what-is-esim/', __( 'A SIM built into your phone, with no physical card to insert.', 'chilly-lean' ) ),
		array( __( 'Phone compatibility check', 'chilly-lean' ), '/compatibility/', __( 'Check your phone is carrier-unlocked and supports eSIM before you buy.', 'chilly-lean' ) ),
		array( __( 'Install your eSIM', 'chilly-lean' ), '/install/', __( 'General iPhone and Android steps to add an eSIM.', 'chilly-lean' ) ),
		array( __( 'Hotspot and dual SIM guide', 'chilly-lean' ), '/hotspot-guide/', __( 'Share data if your plan allows it, and keep your own number.', 'chilly-lean' ) ),
	);
	$html = '<section class="chilly-install" data-guides-index="live"><h1>'
		. esc_html__( 'Guides', 'chilly-lean' ) . '</h1><p class="chilly-install-note">'
		. esc_html__( 'Start here. Each guide below already exists on this site. This is a staging site in dry-run mode: it takes no payment and provisions no eSIM. The plan fine print decides data, validity, hotspot and fair-use limits; unknown is never promised.', 'chilly-lean' )
		. '</p><ul class="chilly-help-list">';
	foreach ( $guides as $guide ) {
		$html .= '<li><a href="' . esc_url( home_url( $guide[1] ) ) . '"><strong>'
			. esc_html( $guide[0] ) . '</strong><span>' . esc_html( $guide[2] ) . '</span></a></li>';
	}
	return $html . '</ul><p><a class="chilly-install-link" href="' . esc_url( home_url( '/support/' ) ) . '">'
		. esc_html__( 'Still stuck? Contact support', 'chilly-lean' ) . '</a></p></section>';
}
add_shortcode( 'chilly_guides_index', 'chilly_lean_guides_index' );
/** Story 105: serve /guides/ from the theme, no DB page. */
function chilly_lean_guides_page(): void {
	$path = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] )
		? trim( (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ), '/' ) : '';
	if ( 'guides' !== $path ) { return; }
	$header = do_blocks( '<!-- wp:template-part {"slug":"header"} /-->' );
	$footer = do_blocks( '<!-- wp:template-part {"slug":"footer"} /-->' );
	status_header( 200 );
	echo '<!DOCTYPE html><html ' . get_language_attributes() . '><head><meta charset="'
		. esc_attr( get_bloginfo( 'charset' ) ) . '"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'
		. esc_html__( 'Guides', 'chilly-lean' ) . ' | ' . esc_html( get_bloginfo( 'name' ) ) . '</title>';
	wp_head();
	echo '</head><body>' . $header;
	echo '<main class="chilly-section">' . chilly_lean_guides_index() . '</main>';
	echo $footer;
	wp_footer();
	echo '</body></html>';
	exit;
}
add_action( 'template_redirect', 'chilly_lean_guides_page' );

/**
 * Story 62: help centre search on the existing support page. Topics
 * link only to routes that already exist in this theme/plugin (footer,
 * header, chatbot, parity pages); no invented answers or articles.
 * Filtering is client-side over the rendered list, so with no script
 * every topic link stays visible and usable.
 */
function chilly_lean_help_search(): string {
	$topics = array(
		array( __( 'Phone compatibility check', 'chilly-lean' ), '/compatibility/', __( 'Check your phone is carrier-unlocked and supports eSIM before you buy.', 'chilly-lean' ), 'phone esim unlocked eid imei carrier device' ),
		array( __( 'Install your eSIM', 'chilly-lean' ), '/install/', __( 'General iPhone and Android steps to add an eSIM, plus what to check if there is no signal.', 'chilly-lean' ), 'install setup qr scan iphone android add esim signal roaming' ),
		array( __( 'Hotspot and dual SIM guide', 'chilly-lean' ), '/hotspot-guide/', __( 'Share data if your plan allows it, and keep your own number on a second line.', 'chilly-lean' ), 'hotspot tethering share dual sim second line own number wifi' ),
		array( __( 'Cookies and cookie settings', 'chilly-lean' ), '/cookies/', __( 'See the cookies this site uses and accept or reject optional cookies.', 'chilly-lean' ), 'cookie consent tracking storage accept reject settings' ),
		array( __( 'Refund policy', 'chilly-lean' ), '/refund-policy/', __( 'Read when a refund may be requested through support.', 'chilly-lean' ), 'refund return money back cancel' ),
		array( __( 'Terms', 'chilly-lean' ), '/terms/', __( 'Read the staging terms shown before checkout.', 'chilly-lean' ), 'terms legal conditions rules' ),
		array( __( 'Privacy policy', 'chilly-lean' ), '/privacy-policy/', __( 'Read what account and order details are collected and why.', 'chilly-lean' ), 'privacy personal data legal' ),
		array( __( 'Common questions and guided help', 'chilly-lean' ), '/#faq', __( 'Read common questions, or use the guided Help assistant button on any page. Guided links, not AI.', 'chilly-lean' ), 'faq questions chatbot assistant help' ),
		array( __( 'Find a destination plan', 'chilly-lean' ), '/shop/', __( 'Browse and search destinations. Price and plan details are shown on each plan.', 'chilly-lean' ), 'destination country plan search browse data esim' ),
		array( __( 'Account and login', 'chilly-lean' ), '/login/', __( 'Sign in or register with an email code to see your account.', 'chilly-lean' ), 'account login sign in register email code' ),
		array( __( 'Cart and checkout (dry-run)', 'chilly-lean' ), '/cart/', __( 'Staging dry-run: no payment is taken, no eSIM is provisioned and no order is created.', 'chilly-lean' ), 'cart basket checkout pay payment order dry-run' ),
		array( __( 'Open a support ticket', 'chilly-lean' ), '/support/#chilly-support-form', __( 'Use the support form on this page if no topic above answers your question.', 'chilly-lean' ), 'support ticket contact message form help' ),
	);
	$html = '<section class="chilly-help-search" data-help-search="live"><h2>'
		. esc_html__( 'Search help topics', 'chilly-lean' ) . '</h2><p>'
		. esc_html__( 'Search only the help pages that exist on this site. If nothing matches, open a support ticket below.', 'chilly-lean' )
		. '</p><div class="chilly-help-controls"><label for="chilly-help-input">'
		. esc_html__( 'Search help', 'chilly-lean' ) . '</label><input id="chilly-help-input"'
		. ' class="chilly-help-input" type="search" autocomplete="off" maxlength="80" placeholder="'
		. esc_attr__( 'Try refund, cookies or phone', 'chilly-lean' ) . '" />'
		. '<button type="button" class="chilly-help-clear" data-help-clear hidden>'
		. esc_html__( 'Clear search', 'chilly-lean' ) . '</button></div>'
		. '<p class="chilly-help-count" data-help-count role="status" aria-live="polite"></p>'
		. '<ul class="chilly-help-list">';
	foreach ( $topics as $topic ) {
		$search = strtolower( $topic[0] . ' ' . $topic[2] . ' ' . $topic[3] );
		$html  .= '<li data-help-topic data-search="' . esc_attr( $search ) . '"><a href="'
			. esc_url( home_url( $topic[1] ) ) . '"><strong>' . esc_html( $topic[0] )
			. '</strong><span>' . esc_html( $topic[2] ) . '</span></a></li>';
	}
	return $html . '</ul><p class="chilly-help-empty" data-help-empty hidden>'
		. esc_html__( 'No help topic matches your search. Try a shorter word, or', 'chilly-lean' )
		. ' <a href="' . esc_url( home_url( '/support/#chilly-support-form' ) ) . '">'
		. esc_html__( 'open a support ticket', 'chilly-lean' ) . '</a>.</p></section>';
}
add_shortcode( 'chilly_help_search', 'chilly_lean_help_search' );
/** Story 62: show help search above the existing support form only. */
function chilly_lean_help_search_on_support( string $content ): string {
	static $done = false;
	if ( $done || ! is_main_query() || ! in_the_loop() || ! is_page( 'support' ) ) {
		return $content;
	}
	$done = true;
	return chilly_lean_help_search() . $content;
}
add_filter( 'the_content', 'chilly_lean_help_search_on_support' );
