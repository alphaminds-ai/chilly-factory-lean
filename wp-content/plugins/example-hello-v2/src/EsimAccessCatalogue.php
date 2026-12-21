<?php
declare(strict_types=1);
namespace ChillyLean;
require_once __DIR__ . '/Result.php';

/** Catalogue sync state; unknown is never complete. */
enum CatalogueState: string {
	case Pending    = 'pending';
	case Importing  = 'importing';
	case Complete   = 'complete';
	case Failed     = 'failed';
	case Incomplete = 'incomplete';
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

	/**
	 * Story 71: the sync lock option is the writer heartbeat. It is
	 * active only with a heartbeat age of 0 to 179 seconds (the writer
	 * beats every 30 seconds). Absent, older, or future-dated (clock
	 * skew or corrupt) means no live writer can be proved.
	 */
	public static function lockActive( int $lock_at, int $now ): bool {
		$age = $now - $lock_at;
		return $lock_at > 0 && $age >= 0 && $age < 180;
	}

	/** Story 71: counts are necessary, never sufficient, for complete. */
	public static function countsComplete( int $published, int $total, int $destinations, int $categories ): bool {
		return $total > 0 && $published === $total && $destinations > 0 && $categories >= $destinations;
	}

	/**
	 * Story 71 reconcile decision, pure and idempotent. A writer that
	 * finished every upsert but was killed before the final state
	 * write left importing with finished 0 beside complete counts
	 * (smoke 50870083685). Promotion to complete with finished 1
	 * requires ALL of: no heartbeat proving a live writer, complete
	 * counts, snapshot/Woo provenance match, and per-package content
	 * verification (SKU, catalogue hash, supplier, price, visibility,
	 * dry-run) against the current supplier rows. Counts plus
	 * provenance alone can fake complete: the sync writes the new
	 * snapshot hash and total before the first upsert, so a same-total
	 * snapshot change whose writer died early leaves stale content
	 * beside matching counts; content verification is what seals it.
	 * A recent heartbeat is a genuinely running import: none, never
	 * fake complete while it runs. Incomplete is already honest and
	 * the verifying re-sync owns its repair (none, so reconcile never
	 * re-verifies on repeat requests). Failed, unknown and pending
	 * never promote. Anything else stale demotes so the verifying
	 * re-sync repairs it.
	 */
	public static function reconcileAction( string $stored_state, bool $finished, int $published, int $total, int $destinations, int $categories, bool $lock_active, bool $provenance_matches, bool $content_verified ): string {
		if ( $lock_active ) {
			return 'none';
		}
		if ( CatalogueState::Complete->value === $stored_state && $finished
			&& self::countsComplete( $published, $total, $destinations, $categories ) ) {
			return 'none'; // Already truthful; reconcile is idempotent.
		}
		if ( $provenance_matches && $content_verified
			&& in_array( $stored_state, array( CatalogueState::Importing->value, CatalogueState::Complete->value ), true )
			&& self::countsComplete( $published, $total, $destinations, $categories ) ) {
			return 'promote-complete';
		}
		if ( in_array( $stored_state, array( CatalogueState::Importing->value, CatalogueState::Complete->value ), true ) ) {
			return 'demote-incomplete';
		}
		return 'none';
	}

	/**
	 * Story 70: derive catalogue state truthfully. Complete only when
	 * the import finished flag is set AND live counts are consistent
	 * (published equals total, destinations present, categories cover
	 * destinations). A stale importing record (no active lock) is
	 * honest incomplete with a reason, never complete and never
	 * importing forever. Unknown never renders complete.
	 *
	 * @return array{state: string, reason: string, finished: bool}
	 */
	public static function deriveState( string $stored_state, bool $finished, int $published, int $total, int $destinations, int $categories, bool $lock_active ): array {
		$incomplete = static fn( string $reason ): array => array( 'state' => CatalogueState::Incomplete->value, 'reason' => $reason, 'finished' => false );
		if ( $total <= 0 ) {
			return array( 'state' => 'unknown', 'reason' => 'missing-total', 'finished' => false );
		}
		if ( $published < 0 || $destinations < 0 || $categories < 0 ) {
			return $incomplete( 'invalid-counts' );
		}
		if ( CatalogueState::Importing->value === $stored_state && $lock_active ) {
			return array( 'state' => CatalogueState::Importing->value, 'reason' => 'importing', 'finished' => false );
		}
		if ( CatalogueState::Failed->value === $stored_state ) {
			return array( 'state' => CatalogueState::Failed->value, 'reason' => 'import-failed', 'finished' => false );
		}
		if ( $published < $total ) {
			return $incomplete( 'published-below-total' );
		}
		if ( $published > $total ) {
			return $incomplete( 'published-exceeds-total' );
		}
		if ( $destinations <= 0 ) {
			return $incomplete( 'destinations-missing' );
		}
		if ( $categories < $destinations ) {
			return $incomplete( 'categories-below-destinations' );
		}
		if ( CatalogueState::Complete->value !== $stored_state || ! $finished ) {
			// Counts agree but no finished import proved it (stale
			// importing, legacy record, or demoted state): a verifying
			// re-sync must finish before complete may render.
			return $incomplete( 'import-not-finished' );
		}
		return array( 'state' => CatalogueState::Complete->value, 'reason' => 'ok', 'finished' => true );
	}
}
