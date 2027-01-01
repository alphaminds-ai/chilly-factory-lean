<?php
declare(strict_types=1);
namespace ChillyLean;
require_once __DIR__ . '/Result.php';
require_once __DIR__ . '/ResellerStore.php';

/**
 * Story 169: partner API keys and CSV price preview core, pure.
 *
 * A partner is a user in the chilly_reseller role who owns
 * one store. This class owns create validation, the
 * authorisation rules, the secret shape (a visible prefix
 * plus a sha256 hash; the plaintext secret is generated in
 * the WordPress layer with random_bytes and is never stored
 * or handled here beyond hashing a presented secret for
 * comparison), the payload hash that settles idempotency
 * replays, the allowlisted key view, the CSV row rules
 * (markup always through ResellerStore, never duplicated
 * here), CSV escaping with a spreadsheet formula guard, the
 * catalogue fingerprint that binds a download consent to
 * one exact preview, and the DDL. The key state machine
 * (active, then revoked, terminal) and the consent
 * fingerprint are hand-rolled domain rules: no library in
 * this codebase models them, and both are small, pure and
 * exhaustively tested here.
 */
final class PartnerApiKeys {
	public const SCHEMA_VERSION = 1;

	/** The one partner role in this story. */
	public const PARTNER_ROLE = 'chilly_reseller';

	/** Key states; revoked is terminal. */
	/** @var array<int,string> */
	public const STATES = array( 'active', 'revoked' );

	/** Consent states; consumed is terminal (one-time use). */
	/** @var array<int,string> */
	public const CONSENT_STATES = array( 'granted', 'consumed' );

	/** Visible prefix length: chk_ plus 8 hex characters. */
	public const PREFIX_LENGTH = 12;

	/** Full secret length: prefix plus 48 hex characters. */
	public const SECRET_LENGTH = 60;

	/** Label bounds for a key. */
	public const LABEL_MAX = 64;

	/**
	 * Validate one key create request before authorisation
	 * or any write: a positive integer owner, a label of 1
	 * to LABEL_MAX trimmed characters with no control
	 * characters, and an idempotency key in the wallet
	 * service key shape.
	 *
	 * @return Result Ok carries the clean request array; err names the failure.
	 */
	public static function validateCreate( mixed $owner_id, mixed $label, mixed $idempotency_key ): Result {
		if ( ! is_int( $owner_id ) || $owner_id <= 0 ) {
			return Result::err( 'invalid partner user' );
		}
		if ( ! is_string( $label ) ) {
			return Result::err( 'invalid label' );
		}
		$label = trim( $label );
		if ( '' === $label || strlen( $label ) > self::LABEL_MAX
			|| 1 === preg_match( '/[\x00-\x1F\x7F]/', $label ) ) {
			return Result::err( 'invalid label' );
		}
		if ( ! is_string( $idempotency_key )
			|| 1 !== preg_match( '/^[A-Za-z0-9][A-Za-z0-9._:-]{7,127}$/', $idempotency_key ) ) {
			return Result::err( 'invalid idempotency key' );
		}
		return Result::ok(
			array(
				'owner_user_id'   => $owner_id,
				'label'           => $label,
				'idempotency_key' => $idempotency_key,
			)
		);
	}

	/** Administrator check shared by the metadata rule. */
	private static function isAdmin( mixed $actor_id, mixed $actor_roles, mixed $can_manage ): bool {
		if ( ! is_int( $actor_id ) || $actor_id <= 0 || true !== $can_manage || ! is_array( $actor_roles ) ) {
			return false;
		}
		foreach ( $actor_roles as $role ) {
			if ( ! is_string( $role ) ) {
				return false;
			}
		}
		return in_array( 'administrator', $actor_roles, true );
	}

	/** Partner check: the actor is the owner themself in the partner role. */
	private static function isPartnerOwner( mixed $actor_id, mixed $actor_roles, mixed $owner_id ): bool {
		if ( ! is_int( $actor_id ) || $actor_id <= 0 || ! is_int( $owner_id ) || $owner_id <= 0
			|| ! is_array( $actor_roles ) ) {
			return false;
		}
		foreach ( $actor_roles as $role ) {
			if ( ! is_string( $role ) ) {
				return false;
			}
		}
		return $actor_id === $owner_id && in_array( self::PARTNER_ROLE, $actor_roles, true );
	}

	/**
	 * Create authorisation: only the partner owner themself
	 * in the partner role. An administrator creating a key
	 * for someone else is forbidden, as is every other actor.
	 */
	public static function authorizeCreate( mixed $actor_id, mixed $actor_roles, mixed $can_manage, mixed $owner_id ): bool {
		unset( $can_manage );
		return self::isPartnerOwner( $actor_id, $actor_roles, $owner_id );
	}

	/**
	 * List authorisation: the partner owner themself, or an
	 * administrator (administrator role with manage_options
	 * exactly true) viewing metadata for a named owner.
	 */
	public static function authorizeList( mixed $actor_id, mixed $actor_roles, mixed $can_manage, mixed $owner_id ): bool {
		return self::isAdmin( $actor_id, $actor_roles, $can_manage )
			|| self::isPartnerOwner( $actor_id, $actor_roles, $owner_id );
	}

	/**
	 * Revoke authorisation: the partner owner themself only.
	 * Administrators are metadata-only in this story, so an
	 * administrator revoke is forbidden.
	 */
	public static function authorizeRevoke( mixed $actor_id, mixed $actor_roles, mixed $can_manage, mixed $owner_id ): bool {
		unset( $can_manage );
		return self::isPartnerOwner( $actor_id, $actor_roles, $owner_id );
	}

	/**
	 * Verify authorisation: the partner owner themself only;
	 * verification is an internal service, never a public
	 * endpoint, and is bound to the key owner.
	 */
	public static function authorizeVerify( mixed $actor_id, mixed $actor_roles, mixed $can_manage, mixed $owner_id ): bool {
		unset( $can_manage );
		return self::isPartnerOwner( $actor_id, $actor_roles, $owner_id );
	}

	/**
	 * CSV authorisation: the partner owner themself only.
	 * The catalogue is the partner's own; administrators do
	 * not preview or download it in this story.
	 */
	public static function authorizeCsv( mixed $actor_id, mixed $actor_roles, mixed $can_manage, mixed $owner_id ): bool {
		unset( $can_manage );
		return self::isPartnerOwner( $actor_id, $actor_roles, $owner_id );
	}

	/**
	 * Canonical payload hash stored on the key: any change
	 * of owner or label under one idempotency key is a
	 * mismatch.
	 */
	public static function payloadHash( int $owner_id, string $label ): string {
		return hash( 'sha256', 'partnerkey|' . $owner_id . '|' . $label );
	}

	/** The stored form of a secret: its sha256 hash, never the secret. */
	public static function secretHash( string $secret ): string {
		return hash( 'sha256', $secret );
	}

	/** The visible, non-secret prefix of a full secret. */
	public static function prefixOf( string $secret ): string {
		return substr( $secret, 0, self::PREFIX_LENGTH );
	}

	/**
	 * Parse one presented full secret. Only the exact shape
	 * the WordPress layer generates passes: the chk_ marker,
	 * 8 lowercase hex prefix characters and 48 lowercase hex
	 * secret characters.
	 *
	 * @return Result Ok carries prefix and hash; err names the failure.
	 */
	public static function parseSecret( mixed $secret ): Result {
		if ( ! is_string( $secret )
			|| 1 !== preg_match( '/^chk_[0-9a-f]{8}[0-9a-f]{48}$/', $secret ) ) {
			return Result::err( 'invalid secret' );
		}
		return Result::ok(
			array(
				'prefix' => self::prefixOf( $secret ),
				'hash'   => self::secretHash( $secret ),
			)
		);
	}

	/** One stored timestamp, kept only in the exact stored shape. */
	private static function timestamp( mixed $value ): string {
		return is_string( $value ) && 1 === preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/', $value )
			? $value : '';
	}

	/**
	 * The one safe key view. Only the allowlisted metadata
	 * fields are copied out, each re-validated: an unknown
	 * stored state yields an empty state, and the secret,
	 * its hash, the payload hash and any supplier data can
	 * never reach a surface through this view because they
	 * are never copied.
	 *
	 * @param array<string,mixed> $row Stored key row.
	 * @return array{id:int,owner_user_id:int,label:string,prefix:string,state:string,created_at:string,revoked_at:string,last_used_at:string}
	 */
	public static function keyView( array $row ): array {
		$label = is_string( $row['label'] ?? null ) ? trim( $row['label'] ) : '';
		return array(
			'id'            => is_int( $row['id'] ?? null ) && $row['id'] > 0 ? $row['id'] : 0,
			'owner_user_id' => is_int( $row['owner_user_id'] ?? null ) && $row['owner_user_id'] > 0 ? $row['owner_user_id'] : 0,
			'label'         => strlen( $label ) <= self::LABEL_MAX ? $label : '',
			'prefix'        => is_string( $row['prefix'] ?? null )
				&& 1 === preg_match( '/^chk_[0-9a-f]{8}$/', $row['prefix'] ) ? $row['prefix'] : '',
			'state'         => is_string( $row['state'] ?? null ) && in_array( $row['state'], self::STATES, true )
				? $row['state'] : '',
			'created_at'    => self::timestamp( $row['created_at'] ?? null ),
			'revoked_at'    => self::timestamp( $row['revoked_at'] ?? null ),
			'last_used_at'  => self::timestamp( $row['last_used_at'] ?? null ),
		);
	}

	/**
	 * Validate one raw catalogue row and price it through
	 * ResellerStore::priceCents, the one markup rule in this
	 * codebase; markup math is never duplicated here. The
	 * published-only rule is enforced by the WordPress query
	 * layer; this core validates the row shape: a positive
	 * integer product id, a non-empty destination and plan,
	 * a non-negative integer base price, USD only and a
	 * markup inside ResellerStore::markupOk.
	 *
	 * @param array<string,mixed> $row Raw catalogue row.
	 * @return Result Ok carries the clean allowlisted row; err names the failure.
	 */
	public static function validateCatalogueRow( array $row, mixed $markup_percent ): Result {
		$product_id = $row['product_id'] ?? null;
		$base_cents = $row['base_cents'] ?? null;
		$currency   = $row['currency'] ?? 'USD';
		$destination = $row['destination'] ?? null;
		$plan        = $row['plan'] ?? null;
		if ( ! is_int( $product_id ) || $product_id <= 0 ) {
			return Result::err( 'invalid product' );
		}
		if ( ! is_string( $destination ) || '' === trim( $destination ) || strlen( trim( $destination ) ) > 100
			|| 1 === preg_match( '/[\x00-\x1F\x7F]/', $destination ) ) {
			return Result::err( 'invalid destination' );
		}
		if ( ! is_string( $plan ) || '' === trim( $plan ) || strlen( trim( $plan ) ) > 200
			|| 1 === preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $plan ) ) {
			return Result::err( 'invalid plan' );
		}
		if ( ! is_int( $base_cents ) || $base_cents < 0 ) {
			return Result::err( 'invalid base price' );
		}
		if ( 'USD' !== $currency ) {
			return Result::err( 'invalid currency' );
		}
		if ( ! is_int( $markup_percent ) || ! ResellerStore::markupOk( $markup_percent ) ) {
			return Result::err( 'invalid markup' );
		}
		$price_cents = ResellerStore::priceCents( $base_cents, $markup_percent );
		if ( $price_cents < 0 ) {
			return Result::err( 'invalid price' );
		}
		return Result::ok(
			array(
				'product_id'  => $product_id,
				'destination' => trim( $destination ),
				'plan'        => trim( $plan ),
				'price_cents' => $price_cents,
				'currency'    => 'USD',
			)
		);
	}

	/**
	 * Validate a whole catalogue and build its preview: the
	 * clean allowlisted rows, their count and the catalogue
	 * fingerprint that a download consent is bound to.
	 *
	 * @param array<int,mixed> $rows Raw catalogue rows.
	 * @return Result Ok carries rows, row_count and fingerprint; err names the failure.
	 */
	public static function buildPreview( array $rows, mixed $markup_percent ): Result {
		$clean = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				return Result::err( 'invalid row' );
			}
			$valid = self::validateCatalogueRow( $row, $markup_percent );
			if ( ! $valid->isOk() ) {
				return $valid;
			}
			$clean[] = $valid->value();
		}
		return Result::ok(
			array(
				'rows'        => $clean,
				'row_count'   => count( $clean ),
				'fingerprint' => self::catalogueFingerprint( $clean, is_int( $markup_percent ) ? $markup_percent : -1 ),
			)
		);
	}

	/**
	 * Catalogue fingerprint: the sha256 over the markup and
	 * the canonical clean rows. Any change to a row or to
	 * the markup changes the fingerprint, so a consent
	 * granted for one preview can never download another.
	 *
	 * @param array<int,array<string,mixed>> $clean_rows Rows already passed through validateCatalogueRow.
	 */
	public static function catalogueFingerprint( array $clean_rows, int $markup_percent ): string {
		$canonical = array();
		foreach ( $clean_rows as $row ) {
			$canonical[] = implode(
				'|',
				array(
					(string) ( $row['product_id'] ?? 0 ),
					(string) ( $row['destination'] ?? '' ),
					(string) ( $row['plan'] ?? '' ),
					(string) ( $row['price_cents'] ?? 0 ),
					(string) ( $row['currency'] ?? '' ),
				)
			);
		}
		return hash( 'sha256', 'partnercsv|' . $markup_percent . '|' . implode( "\n", $canonical ) );
	}

	/**
	 * One CSV field, escaped per CSV rules: a text field
	 * starting with =, +, - or @ is prefixed with a single
	 * quote first, so a spreadsheet can never treat it as a
	 * formula; a field containing a quote, comma or newline
	 * is wrapped in quotes with its quotes doubled.
	 */
	public static function csvField( string $value ): string {
		if ( '' !== $value && in_array( $value[0], array( '=', '+', '-', '@' ), true ) ) {
			$value = "'" . $value;
		}
		if ( false !== strpbrk( $value, "\",\r\n" ) ) {
			$value = '"' . str_replace( '"', '""', $value ) . '"';
		}
		return $value;
	}

	/**
	 * Build the CSV text from raw catalogue rows: the
	 * header plus allowlist columns only (product id,
	 * destination, plan, price in cents, currency). No
	 * supplier cost, no base price, no other partner data
	 * and no secret can appear, because those fields are
	 * never part of a clean row.
	 *
	 * @param array<int,mixed> $rows Raw catalogue rows.
	 * @return Result Ok carries the CSV text; err names the failure.
	 */
	public static function buildCsv( array $rows, mixed $markup_percent ): Result {
		$preview = self::buildPreview( $rows, $markup_percent );
		if ( ! $preview->isOk() ) {
			return $preview;
		}
		$lines = array( 'product_id,destination,plan,price_cents,currency' );
		foreach ( $preview->value()['rows'] as $row ) {
			$lines[] = implode(
				',',
				array(
					(string) $row['product_id'],
					self::csvField( (string) $row['destination'] ),
					self::csvField( (string) $row['plan'] ),
					(string) $row['price_cents'],
					self::csvField( (string) $row['currency'] ),
				)
			);
		}
		return Result::ok( implode( "\n", $lines ) . "\n" );
	}

	/**
	 * Migration DDL for dbDelta: the keys table, this
	 * story's own append-only audit table and the CSV
	 * consent table. Table names are code-derived; anything
	 * else fails closed with no SQL. Only the sha256 hash
	 * and the visible prefix of a secret are stored; no
	 * column can hold a plaintext secret.
	 *
	 * @return array<int,string> Empty when a table name is invalid.
	 */
	public static function createSql( string $keys_table, string $audit_table, string $consent_table, string $charset_collate ): array {
		foreach ( array( $keys_table, $audit_table, $consent_table ) as $table ) {
			if ( 1 !== preg_match( '/^[A-Za-z0-9_]+$/', $table ) ) {
				return array();
			}
		}
		return array(
			"CREATE TABLE $keys_table ("
			. 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
			. 'owner_user_id BIGINT UNSIGNED NOT NULL, '
			. 'label VARCHAR(64) NOT NULL, '
			. 'prefix VARCHAR(12) NOT NULL, '
			. 'secret_hash CHAR(64) NOT NULL, '
			. "state VARCHAR(16) NOT NULL DEFAULT 'active', "
			. 'idempotency_key VARCHAR(128) NOT NULL, '
			. 'payload_hash CHAR(64) NOT NULL, '
			. 'created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, '
			. 'revoked_at DATETIME NULL DEFAULT NULL, '
			. 'last_used_at DATETIME NULL DEFAULT NULL, '
			. 'PRIMARY KEY (id), '
			. 'UNIQUE KEY idempotency_key (idempotency_key), '
			. 'KEY prefix_lookup (prefix), '
			. 'KEY owner_state (owner_user_id, state)'
			. ") $charset_collate;",
			"CREATE TABLE $audit_table ("
			. 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
			. 'owner_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'actor_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'key_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. 'operation VARCHAR(16) NOT NULL, '
			. 'state VARCHAR(16) NOT NULL, '
			. 'created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, '
			. 'PRIMARY KEY (id), '
			. 'KEY owner_created (owner_user_id, id)'
			. ") $charset_collate;",
			"CREATE TABLE $consent_table ("
			. 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
			. 'owner_user_id BIGINT UNSIGNED NOT NULL, '
			. 'fingerprint CHAR(64) NOT NULL, '
			. 'token_hash CHAR(64) NOT NULL, '
			. "state VARCHAR(16) NOT NULL DEFAULT 'granted', "
			. 'created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, '
			. 'used_at DATETIME NULL DEFAULT NULL, '
			. 'PRIMARY KEY (id), '
			. 'UNIQUE KEY token_hash (token_hash), '
			. 'KEY owner_state (owner_user_id, state)'
			. ") $charset_collate;",
		);
	}

	/**
	 * Downgrade DDL, consent and audit first. Used by the
	 * proof on shadow tables only; no hooked code drops the
	 * real tables, so a code rollback leaves them harmless
	 * and ignored.
	 *
	 * @return array<int,string> Empty when a table name is invalid.
	 */
	public static function dropSql( string $keys_table, string $audit_table, string $consent_table ): array {
		foreach ( array( $keys_table, $audit_table, $consent_table ) as $table ) {
			if ( 1 !== preg_match( '/^[A-Za-z0-9_]+$/', $table ) ) {
				return array();
			}
		}
		return array(
			"DROP TABLE IF EXISTS $consent_table",
			"DROP TABLE IF EXISTS $audit_table",
			"DROP TABLE IF EXISTS $keys_table",
		);
	}
}
