<?php
declare(strict_types=1);
namespace ChillyLean;

/**
 * Story 159: deterministic supplier adapter fixtures, dry-run only.
 *
 * No live supplier call, key, order, provisioning or spend exists in
 * this file. It parses synthetic fixture payloads into one allowlisted
 * plan shape so later provisioning work can be tested safely.
 *
 * Known shapes only: eSIMAccess rows use the fields already validated
 * by EsimPackage (packageCode, slug, name, locationCode, locationName,
 * volume bytes, duration, retailPrice in 1/10000 currency units,
 * currencyCode). No Multibyte adapter or response shape exists in this
 * repo yet, so the Multibyte fixture reuses the generic supplier row
 * already validated by SupplierRow (sku, destination, data_mb,
 * validity_days, price_cents, currency) and is labelled synthetic; it
 * claims no real Multibyte field, price or coverage.
 *
 * Money is integer minor units (cents) only. A price that is not an
 * exact integer number of cents, or arrives as string, float or bool,
 * is quarantined, never rounded or coerced. Settlement currency is
 * USD only; any other currency is quarantined.
 *
 * Redaction is by allowlist: only the fixed plan keys below are ever
 * copied out of a supplier row. Secret, key, raw-cost and activation
 * fields, nested or renamed, cannot reach the customer, partner,
 * public, log or language-model view because those views are built
 * from the same allowlisted plan array and nothing else.
 */
final class SupplierFixtures {
	public const MAX_ROWS = 5000;
	public const MAX_TEXT = 200;
	public const MAX_DESTINATION_CODE = 32;
	public const MAX_PRICE_CENTS = 10000000;
	public const MAX_VALIDITY_DAYS = 3650;

	/**
	 * Parse a synthetic eSIMAccess-shaped payload.
	 *
	 * @param mixed $payload List of rows, empty list, or error shape.
	 * @return array{status:string,plans:array<int,array<string,mixed>>,quarantined:int}
	 */
	public static function parseEsimAccess( mixed $payload ): array {
		$rows = self::rowsOrError( $payload );
		if ( null === $rows ) {
			return self::errorResult();
		}
		$plans = array();
		$quarantined = 0;
		foreach ( $rows as $row ) {
			$plan = is_array( $row ) ? self::esimPlan( $row ) : null;
			if ( null === $plan ) {
				$quarantined++;
				continue;
			}
			$plans[] = $plan;
		}
		return self::dedupe( 'ok', $plans, $quarantined );
	}

	/**
	 * Parse a synthetic Multibyte-shaped payload (generic supplier row,
	 * labelled synthetic; no real Multibyte shape is claimed).
	 *
	 * @param mixed $payload List of rows, empty list, or error shape.
	 * @return array{status:string,plans:array<int,array<string,mixed>>,quarantined:int}
	 */
	public static function parseMultibyteSynthetic( mixed $payload ): array {
		$rows = self::rowsOrError( $payload );
		if ( null === $rows ) {
			return self::errorResult();
		}
		$plans = array();
		$quarantined = 0;
		foreach ( $rows as $row ) {
			$plan = is_array( $row ) ? self::multibytePlan( $row ) : null;
			if ( null === $plan ) {
				$quarantined++;
				continue;
			}
			$plans[] = $plan;
		}
		return self::dedupe( 'ok', $plans, $quarantined );
	}

	/**
	 * The one safe view for every surface. Customer, partner, public,
	 * log and language-model output all use this allowlisted shape;
	 * there is no wider internal view to leak from.
	 *
	 * @param array{status:string,plans:array<int,array<string,mixed>>,quarantined:int} $result Parse result.
	 * @return array{status:string,plans:array<int,array<string,mixed>>,quarantined:int}
	 */
	public static function publicView( array $result ): array {
		$plans = array();
		foreach ( $result['plans'] as $plan ) {
			$plans[] = array(
				'supplier'         => $plan['supplier'],
				'id'               => $plan['id'],
				'name'             => $plan['name'],
				'destination_code' => $plan['destination_code'],
				'destination_name' => $plan['destination_name'],
				'data_mb'          => $plan['data_mb'],
				'validity_days'    => $plan['validity_days'],
				'price_cents'      => $plan['price_cents'],
				'currency'         => $plan['currency'],
			);
		}
		return array(
			'status'      => $result['status'],
			'plans'       => $plans,
			'quarantined' => $result['quarantined'],
		);
	}

	/**
	 * Top-level shape gate. Returns the row list, or null for a
	 * malformed, oversized, timeout or error payload. Supplier error
	 * text is never echoed: it could carry a secret, so every failure
	 * collapses to the same fixed error result.
	 *
	 * @param mixed $payload Raw payload.
	 * @return array<int,mixed>|null
	 */
	private static function rowsOrError( mixed $payload ): ?array {
		if ( ! is_array( $payload ) ) {
			return null;
		}
		// Synthetic timeout/error envelope: any error marker, or a
		// success flag that is not exactly true, fails closed.
		if ( array_key_exists( 'error', $payload )
			|| ( array_key_exists( 'success', $payload ) && true !== $payload['success'] ) ) {
			return null;
		}
		if ( ! array_is_list( $payload ) || count( $payload ) > self::MAX_ROWS ) {
			return null;
		}
		return $payload;
	}

	/** @return array{status:string,plans:array<int,array<string,mixed>>,quarantined:int} */
	private static function errorResult(): array {
		return array(
			'status'      => 'error',
			'plans'       => array(),
			'quarantined' => 0,
		);
	}

	/**
	 * Duplicate ids: an identical repeat is quarantined once; a repeat
	 * with a different price or destination quarantines both rows, so
	 * no ambiguous price can survive. Ids are compared case-insensitively
	 * (ids are ASCII-only by validId), so a case-variant repeat cannot
	 * smuggle the same plan in at a second price.
	 *
	 * @param array<int,array<string,mixed>> $plans Valid plans.
	 * @return array{status:string,plans:array<int,array<string,mixed>>,quarantined:int}
	 */
	private static function dedupe( string $status, array $plans, int $quarantined ): array {
		$by_id = array();
		$conflict = array();
		foreach ( $plans as $plan ) {
			$id = strtolower( (string) $plan['id'] );
			if ( ! isset( $by_id[ $id ] ) ) {
				$by_id[ $id ] = $plan;
				continue;
			}
			$quarantined++;
			$first = $by_id[ $id ];
			if ( $first['price_cents'] !== $plan['price_cents']
				|| $first['destination_code'] !== $plan['destination_code'] ) {
				$conflict[ $id ] = true;
			}
		}
		$kept = array();
		foreach ( $by_id as $id => $plan ) {
			if ( isset( $conflict[ $id ] ) ) {
				$quarantined++;
				continue;
			}
			$kept[] = $plan;
		}
		return array(
			'status'      => $status,
			'plans'       => $kept,
			'quarantined' => $quarantined,
		);
	}

	/**
	 * @param array<string,mixed> $row Raw eSIMAccess-shaped row.
	 * @return array<string,mixed>|null Allowlisted plan, or null to quarantine.
	 */
	private static function esimPlan( array $row ): ?array {
		$id = self::text( $row, 'packageCode' );
		$name = self::text( $row, 'name' );
		$slug = self::text( $row, 'slug' );
		// Cap before strtoupper/regex: an oversized code is quarantined,
		// never copied into destination_code or destination_name.
		$dest_raw = self::text( $row, 'locationCode' );
		$dest = strlen( $dest_raw ) <= self::MAX_DESTINATION_CODE ? strtoupper( $dest_raw ) : '';
		$dest_name = self::text( $row, 'locationName' );
		$volume = $row['volume'] ?? null;
		$duration = $row['duration'] ?? null;
		$units = $row['retailPrice'] ?? null;
		$currency = strtoupper( self::text( $row, 'currencyCode' ) );
		if ( ! self::validId( $id ) || ! self::plainText( $slug ) || ! self::plainText( $name )
			|| ! in_array( strtoupper( self::text( $row, 'durationUnit' ) ), array( '', 'DAY', 'DAYS' ), true )
			|| 1 !== preg_match( '/^[A-Z]{2,}(-[A-Z0-9]+)?$/', $dest )
			|| ( '' !== $dest_name && ! self::plainText( $dest_name ) )
			|| ! is_int( $volume ) || $volume < 1048576 || $volume > 10995116277760
			|| ! is_int( $duration ) || $duration <= 0 || $duration > self::MAX_VALIDITY_DAYS
			|| 'USD' !== $currency ) {
			return null;
		}
		// retailPrice is in 1/10000 units: exact cents or quarantine.
		if ( ! is_int( $units ) || $units <= 0 || 0 !== $units % 100 ) {
			return null;
		}
		$cents = intdiv( $units, 100 );
		if ( $cents <= 0 || $cents > self::MAX_PRICE_CENTS ) {
			return null;
		}
		return array(
			'supplier'         => 'esimaccess',
			'id'               => $id,
			'name'             => $name,
			'destination_code' => $dest,
			'destination_name' => '' !== $dest_name ? $dest_name : $dest,
			'data_mb'          => intdiv( $volume, 1048576 ),
			'validity_days'    => $duration,
			'price_cents'      => $cents,
			'currency'         => $currency,
		);
	}

	/**
	 * @param array<string,mixed> $row Raw synthetic Multibyte-shaped row.
	 * @return array<string,mixed>|null Allowlisted plan, or null to quarantine.
	 */
	private static function multibytePlan( array $row ): ?array {
		$id = self::text( $row, 'sku' );
		$name = self::text( $row, 'name' );
		$dest_raw = self::text( $row, 'destination' );
		$dest = strlen( $dest_raw ) <= self::MAX_DESTINATION_CODE ? strtoupper( $dest_raw ) : '';
		$dest_name = self::text( $row, 'destination_name' );
		$data_mb = $row['data_mb'] ?? null;
		$days = $row['validity_days'] ?? null;
		$cents = $row['price_cents'] ?? null;
		$currency = strtoupper( self::text( $row, 'currency' ) );
		if ( ! self::validId( $id )
			|| 1 !== preg_match( '/^[A-Z]{2}$/', $dest )
			|| ( '' !== $name && ! self::plainText( $name ) )
			|| ( '' !== $dest_name && ! self::plainText( $dest_name ) )
			|| ! is_int( $data_mb ) || $data_mb <= 0 || $data_mb > 10485760
			|| ! is_int( $days ) || $days <= 0 || $days > self::MAX_VALIDITY_DAYS
			|| ! is_int( $cents ) || $cents <= 0 || $cents > self::MAX_PRICE_CENTS
			|| 'USD' !== $currency ) {
			return null;
		}
		return array(
			'supplier'         => 'multibyte-synthetic',
			'id'               => $id,
			'name'             => '' !== $name ? $name : $id,
			'destination_code' => $dest,
			'destination_name' => '' !== $dest_name ? $dest_name : $dest,
			'data_mb'          => $data_mb,
			'validity_days'    => $days,
			'price_cents'      => $cents,
			'currency'         => $currency,
		);
	}

	/** @param array<string,mixed> $row Raw row. */
	private static function text( array $row, string $key ): string {
		$value = $row[ $key ] ?? null;
		return is_string( $value ) ? trim( $value ) : '';
	}

	private static function validId( string $id ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9._-]{1,64}$/', $id );
	}

	/**
	 * Plain display text only: no HTML, script, control characters or
	 * double-quote/backtick attribute-breakout characters. A single
	 * quote stays allowed (real destination names contain apostrophes);
	 * renderers must still escape on output.
	 */
	private static function plainText( string $text ): bool {
		return '' !== $text
			&& strlen( $text ) <= self::MAX_TEXT
			&& 1 !== preg_match( '/[<>"`\x00-\x1F\x7F]/', $text );
	}
}
