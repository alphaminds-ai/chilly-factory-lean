<?php
declare(strict_types=1);
namespace ChillyLean;
require_once __DIR__ . '/Result.php';

/**
 * Story 167: admin-only failed-work queue read model, pure.
 *
 * The queue is a read model over work that already failed
 * elsewhere: Story 164 provisioning attempts in the failed,
 * dead-letter and retryable states, and Story 165 refund,
 * cancel and revoke records whose outcome was a refusal or
 * a failure. It writes nothing to those source tables; the
 * only write in this story is one append-only audit row per
 * administrator view, in this story's own audit table.
 *
 * Access is administrator only: the wallet owner, a
 * customer, a partner or reseller and every other role are
 * forbidden, unlike the owner-or-admin service boundary of
 * the money stories. Output is by allowlist: an item carries
 * only its id, type, status, a reason code from the fixed
 * vocabulary below, booking id, owner id, attempt count
 * where the source has one, and its timestamps. A stored
 * reason that is not in the fixed vocabulary is never
 * echoed; it is replaced by a fixed generic code for its
 * type and state, so free text from a stored row (which
 * could carry a secret, a cost, activation data, a raw
 * payload or an email address) can never reach any surface
 * through this queue.
 *
 * Ledger reconciliation: the Story 155 ledger exposes no
 * reconciliation record and no per-item booking or owner
 * linkage for a mismatch, so there is no clean read for
 * reconciliation items. The count is therefore reported as
 * unavailable, never invented, and the reconciliation type
 * contributes no items.
 */
final class AdminFailedQueue {
	public const SCHEMA_VERSION = 1;

	/** Default page size when a view names none. */
	public const DEFAULT_PER_PAGE = 20;

	/** Hard page-size cap; larger requests are clamped. */
	public const MAX_PER_PAGE = 50;

	/** Queue item types, also the type filter vocabulary. */
	/** @var array<int,string> */
	public const TYPES = array( 'provisioning', 'refund-cancel-revoke', 'reconciliation' );

	/** Story 164 attempt states that belong in the queue. */
	/** @var array<int,string> */
	public const PROVISIONING_STATUSES = array( 'failed', 'dead-letter', 'retryable' );

	/** Story 165 action states that belong in the queue. */
	/** @var array<int,string> */
	public const REFUND_STATUSES = array( 'refused', 'failed' );

	/** Every status a queue item may carry. */
	/** @var array<int,string> */
	public const STATUSES = array( 'failed', 'dead-letter', 'retryable', 'refused' );

	/**
	 * Fixed reason vocabulary: the union of the Story 164
	 * fixture reason codes and the Story 165 eligibility
	 * refusal codes, plus one fixed generic code per source.
	 * No other reason string may ever leave this class.
	 *
	 * @var array<int,string>
	 */
	public const REASONS = array(
		'fixture_timeout',
		'fixture_malformed',
		'retry_bound_exhausted',
		'provisioning_failed',
		'already_refunded',
		'already_cancelled',
		'booking_revoked',
		'booking_released',
		'booking_captured',
		'booking_not_cancellable',
		'booking_not_captured',
		'booking_not_refundable',
		'booking_not_provisioned',
		'booking_provisioned',
		'booking_not_found',
		'invalid_operation',
		'action_refused',
		'action_failed',
	);

	/**
	 * Administrator-only authorisation. The actor id must be
	 * a real positive integer, the roles must include the
	 * administrator role exactly, and manage_options must be
	 * boolean true. An owner in any other role is forbidden
	 * here even for their own rows: this is an operations
	 * queue, not an owner surface. Malformed actor data is
	 * never authorised.
	 */
	public static function authorize( mixed $actor_id, mixed $actor_roles, mixed $can_manage ): bool {
		if ( ! is_int( $actor_id ) || $actor_id <= 0 || true !== $can_manage || ! is_array( $actor_roles ) ) {
			return false;
		}
		return in_array( 'administrator', $actor_roles, true );
	}

	/**
	 * Validate and clamp one view's filters before any read.
	 * Type and status are allowlisted, so a caller can never
	 * widen the queue by naming a new type or state; page and
	 * page size must be real integers and are clamped into
	 * bounds (page at least one, page size one to the cap).
	 * The page upper bound is clamped again against the real
	 * page count in queuePage, where the total is known.
	 *
	 * @return Result Ok carries the clean filter array; err names the failure.
	 */
	public static function validateFilters( mixed $type, mixed $status, mixed $page, mixed $per_page ): Result {
		if ( ! is_string( $type ) || ( '' !== $type && ! in_array( $type, self::TYPES, true ) ) ) {
			return Result::err( 'invalid filter' );
		}
		if ( ! is_string( $status ) || ( '' !== $status && ! in_array( $status, self::STATUSES, true ) ) ) {
			return Result::err( 'invalid filter' );
		}
		if ( ! is_int( $page ) || ! is_int( $per_page ) ) {
			return Result::err( 'invalid filter' );
		}
		return Result::ok(
			array(
				'type'     => $type,
				'status'   => $status,
				'page'     => max( 1, $page ),
				'per_page' => max( 1, min( self::MAX_PER_PAGE, $per_page ) ),
			)
		);
	}

	/**
	 * The fixed reason code for one stored row. A stored
	 * reason in the fixed vocabulary passes through; anything
	 * else (free text, a marker, an unknown code) is replaced
	 * by the fixed generic code for the type and state, so
	 * stored text is never echoed.
	 */
	public static function reasonFor( string $type, string $raw_reason, string $raw_state ): string {
		if ( in_array( $raw_reason, self::REASONS, true ) ) {
			return $raw_reason;
		}
		if ( 'provisioning' === $type ) {
			return 'dead-letter' === $raw_state ? 'retry_bound_exhausted' : 'provisioning_failed';
		}
		return 'failed' === $raw_state ? 'action_failed' : 'action_refused';
	}

	/** One stored timestamp, kept only in the exact stored shape. */
	private static function timestamp( mixed $value ): string {
		return is_string( $value ) && 1 === preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/', $value )
			? $value : '';
	}

	/**
	 * The one safe item view. Only the allowlisted fields are
	 * copied out, each re-validated: unknown states and ids
	 * that are not positive integers yield an item the queue
	 * drops (empty status or zero id), so a poisoned source
	 * row fails closed instead of leaking. Attempt count is
	 * an integer where the source has one and null where it
	 * does not (Story 165 records have none).
	 *
	 * @param array<string,mixed> $row Source row in the generic queue shape.
	 * @return array{id:int,type:string,status:string,reason:string,booking_id:int,owner_id:int,attempt_count:?int,created_at:string,updated_at:string}
	 */
	public static function itemView( array $row, string $type ): array {
		$statuses = 'provisioning' === $type ? self::PROVISIONING_STATUSES : self::REFUND_STATUSES;
		$status   = is_string( $row['state'] ?? null ) && in_array( $row['state'], $statuses, true )
			? $row['state'] : '';
		return array(
			'id'            => is_int( $row['id'] ?? null ) && $row['id'] > 0 ? $row['id'] : 0,
			'type'          => $type,
			'status'        => $status,
			'reason'        => self::reasonFor( $type, is_string( $row['reason'] ?? null ) ? $row['reason'] : '', is_string( $row['state'] ?? null ) ? $row['state'] : '' ),
			'booking_id'    => is_int( $row['booking_id'] ?? null ) && $row['booking_id'] > 0 ? $row['booking_id'] : 0,
			'owner_id'      => is_int( $row['owner_id'] ?? null ) && $row['owner_id'] > 0 ? $row['owner_id'] : 0,
			'attempt_count' => is_int( $row['attempt_count'] ?? null ) && $row['attempt_count'] >= 0 ? $row['attempt_count'] : null,
			'created_at'    => self::timestamp( $row['created_at'] ?? null ),
			'updated_at'    => self::timestamp( $row['updated_at'] ?? null ),
		);
	}

	/**
	 * Filter, order and paginate queue items. Filtering is
	 * exact on type and status, so a filtered view can never
	 * leak a row outside the requested type or status. Order
	 * is deterministic: newest first by created timestamp,
	 * then larger id first, then type name, so equal
	 * timestamps never shuffle between views. The page is
	 * clamped to the real page count (at least one), so an
	 * out-of-range page returns the last page, never rows
	 * from outside the filter.
	 *
	 * @param array<int,array{id:int,type:string,status:string,reason:string,booking_id:int,owner_id:int,attempt_count:?int,created_at:string,updated_at:string}> $items Allowlisted items.
	 * @param array{type:string,status:string,page:int,per_page:int} $filters Clean filters from validateFilters.
	 * @return array{items:array<int,array{id:int,type:string,status:string,reason:string,booking_id:int,owner_id:int,attempt_count:?int,created_at:string,updated_at:string}>,total:int,page:int,per_page:int,total_pages:int}
	 */
	public static function queuePage( array $items, array $filters ): array {
		$kept = array();
		foreach ( $items as $item ) {
			if ( 0 === $item['id'] || '' === $item['status'] ) {
				continue;
			}
			if ( '' !== $filters['type'] && $filters['type'] !== $item['type'] ) {
				continue;
			}
			if ( '' !== $filters['status'] && $filters['status'] !== $item['status'] ) {
				continue;
			}
			$kept[] = $item;
		}
		usort(
			$kept,
			static function ( array $a, array $b ): int {
				$by_time = strcmp( $b['created_at'], $a['created_at'] );
				if ( 0 !== $by_time ) {
					return $by_time;
				}
				if ( $a['id'] !== $b['id'] ) {
					return $b['id'] <=> $a['id'];
				}
				return strcmp( $a['type'], $b['type'] );
			}
		);
		$total       = count( $kept );
		$per_page    = $filters['per_page'];
		$total_pages = max( 1, (int) ceil( $total / $per_page ) );
		$page        = max( 1, min( $filters['page'], $total_pages ) );
		return array(
			'items'       => array_values( array_slice( $kept, ( $page - 1 ) * $per_page, $per_page ) ),
			'total'       => $total,
			'page'        => $page,
			'per_page'    => $per_page,
			'total_pages' => $total_pages,
		);
	}

	/**
	 * Reconciliation status: no clean read exists in the
	 * Story 155 ledger (see the class docblock), so the count
	 * is explicitly unavailable and never a number.
	 *
	 * @return array{available:bool,count:?int}
	 */
	public static function reconciliationStatus(): array {
		return array( 'available' => false, 'count' => null );
	}

	/**
	 * Migration DDL for dbDelta: this story's own append-only
	 * view audit table only. One row per administrator view:
	 * actor, the filters used and the total the view saw. No
	 * queue item content is stored. Table names are
	 * code-derived; anything else fails closed.
	 *
	 * @return array<int,string> Empty when a table name is invalid.
	 */
	public static function createSql( string $audit_table, string $charset_collate ): array {
		if ( 1 !== preg_match( '/^[A-Za-z0-9_]+$/', $audit_table ) ) {
			return array();
		}
		return array(
			"CREATE TABLE $audit_table ("
			. 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
			. 'actor_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0, '
			. "filter_type VARCHAR(32) NOT NULL DEFAULT '', "
			. "filter_status VARCHAR(16) NOT NULL DEFAULT '', "
			. 'page BIGINT NOT NULL DEFAULT 1, '
			. 'per_page BIGINT NOT NULL DEFAULT 0, '
			. 'total BIGINT NOT NULL DEFAULT 0, '
			. 'created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, '
			. 'PRIMARY KEY (id), '
			. 'KEY actor_created (actor_user_id, id)'
			. ") $charset_collate;",
		);
	}

	/**
	 * Downgrade DDL. Used by the proof on a shadow table only;
	 * no hooked code drops the real table, so a rollback
	 * leaves it harmless and ignored.
	 *
	 * @return array<int,string> Empty when a table name is invalid.
	 */
	public static function dropSql( string $audit_table ): array {
		if ( 1 !== preg_match( '/^[A-Za-z0-9_]+$/', $audit_table ) ) {
			return array();
		}
		return array( "DROP TABLE IF EXISTS $audit_table" );
	}
}
