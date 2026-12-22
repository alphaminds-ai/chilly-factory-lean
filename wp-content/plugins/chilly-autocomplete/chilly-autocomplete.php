<?php
/**
 * Plugin Name: Chilly Autocomplete
 * Description: Guarded public destination autocomplete from the cached catalogue index. Public fields only.
 * Version: 0.1.0
 * Requires at least: 6.6
 * Requires PHP: 8.1
 * Text Domain: chilly-autocomplete
 *
 * @package chilly_autocomplete
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Autocomplete endpoint. Public fields only, from the cached
 * destination index (transient, invalidated on catalogue change),
 * so no keystroke loads every product. Query capped, currency
 * allowlisted, zero or missing prices excluded by the index query
 * and rechecked here. Exact code and exact name rank first.
 */
function chilly_vanilla_autocomplete( WP_REST_Request $request ): WP_REST_Response {
	$query    = sanitize_text_field( (string) $request->get_param( 'q' ) );
	$currency = strtoupper( sanitize_text_field( (string) $request->get_param( 'currency' ) ) );
	if ( '' === $currency ) {
		$currency = 'USD';
	}
	if ( 'USD' !== $currency ) {
		return new WP_REST_Response(
			array( 'error' => 'currency_unavailable', 'message' => 'Only USD prices are verified today. Other currencies are not converted from an unproven rate.' ),
			400
		);
	}
	$query = substr( trim( $query ), 0, 80 );
	if ( strlen( $query ) < 2 ) {
		return new WP_REST_Response( array( 'results' => array() ), 200 );
	}
	$scored = array();
	foreach ( chilly_vanilla_destinations_deduped() as $dest ) {
		if ( $dest['min_price'] <= 0 ) {
			continue;
		}
		$code  = chilly_vanilla_country_code( $dest['name'], $dest['slug'] );
		$score = null;
		if ( '' !== $code && 0 === strcasecmp( $code, $query ) ) {
			$score = 0;
		} elseif ( 0 === strcasecmp( $dest['name'], $query ) ) {
			$score = 1;
		} elseif ( 0 === stripos( $dest['name'], $query ) ) {
			$score = 2;
		} elseif ( false !== stripos( $dest['name'], $query ) ) {
			$score = 3;
		}
		if ( null !== $score ) {
			$scored[] = array( $score, $dest, $code );
		}
	}
	if ( array() === $scored && strlen( $query ) >= 4 ) {
		$best = null;
		foreach ( chilly_vanilla_destinations_deduped() as $dest ) {
			if ( $dest['min_price'] <= 0 ) {
				continue;
			}
			$distance = levenshtein( strtolower( $query ), strtolower( $dest['name'] ) );
			if ( $distance <= 2 && ( null === $best || $distance < $best[0] ) ) {
				$best = array( $distance, $dest, chilly_vanilla_country_code( $dest['name'], $dest['slug'] ) );
			}
		}
		if ( null !== $best ) {
			$scored[] = array( 4, $best[1], $best[2] );
		}
	}
	usort(
		$scored,
		static fn( array $a, array $b ): int =>
			( $a[0] <=> $b[0] ) ?: strcasecmp( $a[1]['name'], $b[1]['name'] )
	);
	$results = array();
	foreach ( array_slice( $scored, 0, 8 ) as $row ) {
		$results[] = array(
			'name'      => $row[1]['name'],
			'code'      => $row[2],
			'plans'     => $row[1]['plans'],
			'min_price' => $row[1]['min_price'],
			'currency'  => 'USD',
			'url'       => $row[1]['url'],
			'suggestion' => 4 === $row[0],
		);
	}
	$response = new WP_REST_Response( array( 'results' => $results ), 200 );
	$response->header( 'Cache-Control', 'public, max-age=60' );
	return $response;
}
function chilly_vanilla_autocomplete_route(): void {
	register_rest_route(
		'chilly/v1',
		'/autocomplete',
		array(
			'methods'             => 'GET',
			'callback'            => 'chilly_vanilla_autocomplete',
			'permission_callback' => '__return_true',
			'args'                => array(
				'q'        => array( 'type' => 'string', 'maxLength' => 80 ),
				'currency' => array( 'type' => 'string', 'maxLength' => 3 ),
			),
		)
	);
}
add_action( 'rest_api_init', 'chilly_vanilla_autocomplete_route' );
