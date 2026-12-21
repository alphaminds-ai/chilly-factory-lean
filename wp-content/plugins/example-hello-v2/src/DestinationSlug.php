<?php
declare(strict_types=1);
namespace ChillyLean;

/** Story 29: readable slug allocation, pure. Live name slug +
 * supplier code only, no country list. Plain code wins the clean
 * slug, same-name regional bundles get name-code, any sync order. */
final class DestinationSlug {
	/**
	 * @param array<int,array{id:int,code:string,base:string}> $terms Live terms.
	 * @return array<int,string> Term ID => allocated slug, all unique.
	 */
	public static function allocate( array $terms ): array {
		$groups = array();
		foreach ( $terms as $term ) {
			$base = '' !== $term['base'] ? $term['base'] : strtolower( $term['code'] );
			$groups[ $base ][] = $term;
		}
		$out = array();
		foreach ( $groups as $base => $group ) {
			usort(
				$group,
				static fn( array $a, array $b ): int =>
					( self::rank( $a['code'] ) <=> self::rank( $b['code'] ) )
					?: ( strlen( $a['code'] ) <=> strlen( $b['code'] ) )
					?: strcmp( $a['code'], $b['code'] )
			);
			foreach ( $group as $i => $term ) {
				$out[ $term['id'] ] = 0 === $i ? $base
					: $base . '-' . strtolower( $term['code'] );
			}
		}
		// Cross-base collision: append code again, by term ID order.
		$seen = array();
		ksort( $out );
		$codes = array();
		foreach ( $terms as $term ) { $codes[ $term['id'] ] = strtolower( $term['code'] ); }
		foreach ( $out as $id => $slug ) {
			while ( isset( $seen[ $slug ] ) ) { $slug .= '-' . $codes[ $id ]; }
			$seen[ $slug ] = true;
			$out[ $id ]    = $slug;
		}
		return $out;
	}

	private static function rank( string $code ): int {
		return 1 === preg_match( '/^[A-Z]{2}$/', $code ) ? 0 : 1;
	}
}
