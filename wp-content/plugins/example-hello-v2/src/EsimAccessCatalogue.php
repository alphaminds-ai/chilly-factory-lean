<?php
declare(strict_types=1);
namespace ChillyLean;
require_once __DIR__ . '/Result.php';

/** Catalogue sync state; unknown is never complete. */
enum CatalogueState: string {
	case Pending   = 'pending';
	case Importing = 'importing';
	case Complete  = 'complete';
	case Failed    = 'failed';
}

/**
 * One eSIMAccess package, typed. Invalid supplier rows are
 * unrepresentable: construction only through fromArray() validation.
 * Prices arrive in 1/10000 currency units (supplier documentation);
 * data volume arrives in bytes. Nothing here is hardcoded catalogue
 * data: every field derives from the supplier row.
 */
final class EsimPackage {
	/** @param array<int,string> $operators Network operator names. */
	private function __construct(
		public readonly string $packageCode,
		public readonly string $slug,
		public readonly string $name,
		public readonly string $locationCode,
		public readonly string $locationName,
		public readonly int $volumeBytes,
		public readonly int $duration,
		public readonly string $durationUnit,
		public readonly int $retailPriceUnits,
		public readonly string $currency,
		public readonly string $speed,
		public readonly string $fupPolicy,
		public readonly array $operators,
	) {}

	/** @param array<string,mixed> $row Raw supplier package row. */
	public static function fromArray( array $row ): Result {
		$str = static fn( string $k ): string => is_string( $row[ $k ] ?? null ) ? trim( $row[ $k ] ) : '';
		$int = static fn( string $k ): int => is_int( $row[ $k ] ?? null ) ? $row[ $k ] : 0;
		$operators = array();
		if ( is_array( $row['operators'] ?? null ) ) {
			foreach ( $row['operators'] as $op ) {
				if ( is_string( $op ) && '' !== trim( $op ) ) {
					$operators[] = trim( $op );
				}
			}
		}
		// Live API rows nest operators under locationNetworkList.
		if ( array() === $operators && is_array( $row['locationNetworkList'] ?? null ) ) {
			foreach ( $row['locationNetworkList'] as $net ) {
				if ( is_array( $net ) && is_array( $net['operatorList'] ?? null ) ) {
					foreach ( $net['operatorList'] as $op ) {
						if ( is_array( $op ) && is_string( $op['operatorName'] ?? null ) && '' !== trim( $op['operatorName'] ) ) {
							$operators[] = trim( $op['operatorName'] );
						}
					}
				}
			}
		}
		$location_name = $str( 'locationName' );
		if ( '' === $location_name && is_array( $row['locationNetworkList'] ?? null ) ) {
			$first = $row['locationNetworkList'][0] ?? null;
			if ( is_array( $first ) && is_string( $first['locationName'] ?? null ) ) {
				$location_name = trim( $first['locationName'] );
			}
		}
		$pkg = new self(
			$str( 'packageCode' ),
			$str( 'slug' ),
			$str( 'name' ),
			strtoupper( $str( 'locationCode' ) ),
			$location_name,
			$int( 'volume' ),
			$int( 'duration' ),
			$str( 'durationUnit' ),
			$int( 'retailPrice' ),
			strtoupper( $str( 'currencyCode' ) ),
			$str( 'speed' ),
			$str( 'fupPolicy' ),
			array_values( array_unique( $operators ) )
		);
		if ( '' === $pkg->packageCode || '' === $pkg->slug || '' === $pkg->name || 1 !== preg_match( '/^[A-Z]{2,}(-[A-Z0-9]+)?$/', $pkg->locationCode )
			|| $pkg->volumeBytes <= 0 || $pkg->duration <= 0 || $pkg->retailPriceUnits <= 0
			|| 1 !== preg_match( '/^[A-Z]{3}$/', $pkg->currency ) ) {
			return Result::err( 'invalid esim package row' );
		}
		if ( '' === $pkg->locationName ) {
			$pkg = new self(
				$pkg->packageCode, $pkg->slug, $pkg->name, $pkg->locationCode,
				$pkg->locationCode, $pkg->volumeBytes, $pkg->duration,
				$pkg->durationUnit, $pkg->retailPriceUnits, $pkg->currency,
				$pkg->speed, $pkg->fupPolicy, $pkg->operators
			);
		}
		return Result::ok( $pkg );
	}

	/** Retail price as decimal string, derived from supplier units. */
	public function priceDecimal(): string {
		return number_format( $this->retailPriceUnits / 10000, 2, '.', '' );
	}

	/** Human data label derived from byte volume. */
	public function dataLabel(): string {
		$gb = $this->volumeBytes / 1073741824;
		return ( $gb >= 1 ? rtrim( rtrim( number_format( $gb, 1, '.', '' ), '0' ), '.' ) . ' GB'
			: (string) (int) round( $this->volumeBytes / 1048576 ) . ' MB' );
	}

	/** Validity label derived from supplier duration fields. */
	public function validityLabel(): string {
		$unit = '' !== $this->durationUnit ? strtolower( $this->durationUnit ) : 'day';
		return $this->duration . ' ' . $unit . ( 1 === $this->duration ? '' : 's' ) . ' validity';
	}

	/**
	 * Fine print derived only from supplier fields present.
	 *
	 * @return array<string,string> Meta key => label, absent = no claim.
	 */
	public function finePrint(): array {
		$out = array(
			'_chilly_data'     => $this->dataLabel() . ' data',
			'_chilly_validity' => $this->validityLabel(),
		);
		if ( '' !== $this->speed ) {
			$out['_chilly_speed'] = $this->speed . ' speed where available';
		}
		if ( array() !== $this->operators ) {
			$out['_chilly_network'] = 'Network: ' . implode( ', ', $this->operators );
		}
		if ( '' !== $this->fupPolicy ) {
			$out['_chilly_fup'] = 'Fair use: ' . $this->fupPolicy;
		}
		return $out;
	}
}

/** Catalogue validation + selection policy. No catalogue data lives here. */
final class EsimAccessCatalogue {
	/**
	 * @param array<int,mixed> $rows Raw supplier rows.
	 * @return array{valid: array<int,EsimPackage>, rejected: int}
	 */
	public static function validate( array $rows ): array {
		$valid    = array();
		$seen     = array();
		$rejected = 0;
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				$rejected++;
				continue;
			}
			$r = EsimPackage::fromArray( $row );
			if ( ! $r->isOk() ) {
				$rejected++;
				continue;
			}
			/** @var EsimPackage $pkg */
			$pkg = $r->value();
			if ( isset( $seen[ $pkg->packageCode ] ) ) {
				$rejected++; // duplicate packageCode rejected, never imported twice.
				continue;
			}
			$seen[ $pkg->packageCode ] = true;
			$valid[] = $pkg;
		}
		return array( 'valid' => $valid, 'rejected' => $rejected );
	}

	/**
	 * Selection policy: up to $perDestination cheapest per destination.
	 *
	 * @param array<int,EsimPackage> $packages Valid packages.
	 * @return array<int,EsimPackage>
	 */
	public static function selectPerDestination( array $packages, int $perDestination = 6 ): array {
		$groups = array();
		foreach ( $packages as $pkg ) {
			$groups[ $pkg->locationCode ][] = $pkg;
		}
		$out = array();
		foreach ( $groups as $group ) {
			usort( $group, static fn( EsimPackage $a, EsimPackage $b ): int => $a->retailPriceUnits <=> $b->retailPriceUnits );
			foreach ( array_slice( $group, 0, max( 1, $perDestination ) ) as $pkg ) {
				$out[] = $pkg;
			}
		}
		return $out;
	}

	/**
	 * HMAC-SHA256 signature per supplier documentation:
	 * timestamp + requestId + accessCode + body, keyed by secret.
	 * Secret is an argument from server config, never stored here.
	 */
	public static function sign( string $timestamp, string $requestId, string $accessCode, string $body, string $secret ): string {
		return hash_hmac( 'sha256', $timestamp . $requestId . $accessCode . $body, $secret );
	}
}
