<?php
/** Story 22: staging factory dashboard, admin-only, read-only. */
declare(strict_types=1);
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Render five stages, blockers, sync/async/remediation toggle.
 * Unknown/stale/superseded snapshot is labelled, never shown as pass.
 *
 * @param array<string,mixed>|null $snap Decoded snapshot or null.
 */
function chilly_factory_dashboard_render( ?array $snap, bool $can_manage, int $now, ?string $deployed_head ): string {
	if ( ! $can_manage ) {
		return '<p data-factory-dashboard="locked">Factory dashboard is admin-only. '
			. '<a href="' . esc_url( wp_login_url() ) . '">Log in</a></p>';
	}
	if ( null === $snap || ! isset( $snap['stages'] ) || ! is_array( $snap['stages'] ) ) {
		return '<p data-factory-dashboard="unknown" data-stale="1">Factory snapshot unknown. Run dashboard_snapshot.py.</p>';
	}
	$generated = isset( $snap['generated_at'] ) ? (string) $snap['generated_at'] : '';
	$generated_ts = '' !== $generated ? strtotime( $generated ) : false;
	$source_head = isset( $snap['source_head'] ) ? trim( (string) $snap['source_head'] ) : '';
	if ( '' === $source_head ) { $source_head = 'unknown'; }
	$stale_reasons = array();
	if ( false === $generated_ts ) {
		$stale_reasons[] = 'snapshot time unknown';
	} elseif ( $generated_ts < $now - 3600 ) {
		$stale_reasons[] = 'snapshot older than 60 minutes';
	} elseif ( $generated_ts > $now ) {
		$stale_reasons[] = 'snapshot time in future unknown';
	}
	$stage_count = count( $snap['stages'] );
	if ( 5 !== $stage_count ) {
		$stale_reasons[] = 'stage count unknown: snapshot has ' . $stage_count . ' of five stages';
	}
	$status = is_array( $snap['source_status'] ?? null ) ? $snap['source_status'] : array();
	$missing = array();
	// DEF-020: every expected source key must be present and ok; a
	// missing key is unknown, never fresh (keys mirror snapshot builder).
	foreach ( array( 'stories', 'metrics', 'defects', 'prs', 'issues', 'runs', 'guardrails', 'source_head', 'gates' ) as $name ) {
		if ( ! array_key_exists( $name, $status ) || 'ok' !== (string) $status[ $name ] ) {
			$missing[] = $name;
		}
	}
	foreach ( $status as $name => $value ) {
		if ( 'ok' !== (string) $value && ! in_array( (string) $name, $missing, true ) ) {
			$missing[] = (string) $name;
		}
	}
	if ( ! $status || $missing ) {
		$stale_reasons[] = 'missing source unknown: ' . ( $missing ? implode( ', ', $missing ) : 'source_status' );
	}
	$source_status = $missing || ! $status ? 'unknown' : 'ok';
	if ( null === $deployed_head || '' === $deployed_head ) {
		$stale_reasons[] = 'deployed head unknown';
	} elseif ( 'unknown' === $source_head || strlen( $source_head ) < 7 || ! ctype_xdigit( $source_head ) || ! str_starts_with( $deployed_head, $source_head ) ) {
		$stale_reasons[] = 'snapshot superseded by deployed head ' . $deployed_head;
	}
	$stale = array() !== $stale_reasons;
	$list = static function ( mixed $items, string $empty ): string {
		if ( ! is_array( $items ) ) {
			return '<li>unknown: source unavailable</li>';
		}
		if ( ! $items ) {
			return '<li>' . esc_html( $empty ) . '</li>';
		}
		return implode( '', array_map( static fn( $i ): string => '<li>' . esc_html( (string) $i ) . '</li>', $items ) );
	};
	$trace = static function ( mixed $items ): string {
		return '<p class="chilly-factory-trace">Trace: '
			. esc_html( is_array( $items ) && $items ? implode( '; ', array_map( 'strval', $items ) ) : 'unknown' )
			. '</p>';
	};
	$h = '<section class="chilly-factory" data-factory-dashboard="1" data-stages="'
		. esc_attr( (string) $stage_count ) . '" data-stale="'
		. ( $stale ? '1' : '0' ) . '" data-source-status="' . esc_attr( $source_status )
		. '" data-generated-at="' . esc_attr( '' !== $generated ? $generated : 'unknown' ) . '">';
	$h .= '<h2>Factory staging dashboard</h2><p>Snapshot '
		. esc_html( '' !== $generated ? $generated : 'unknown' )
		. ' · Source head ' . esc_html( $source_head )
		. ' · Deployed head ' . esc_html( $deployed_head ?? 'unknown' )
		. ( $stale ? ' (STALE: ' . esc_html( implode( '; ', $stale_reasons ) ) . ')' : '' )
		. ' · Source: ' . esc_html( (string) ( $snap['source'] ?? 'unknown' ) ) . '</p>';
	if ( $status ) {
		$parts = array();
		foreach ( $status as $name => $value ) {
			$parts[] = $name . '=' . (string) $value;
		}
		$h .= '<p>Sources: ' . esc_html( implode( ' · ', $parts ) ) . '</p>';
	}
	$h .= '<div class="chilly-factory-toggle" role="group" aria-label="Pipeline view">';
	foreach ( array( 'sync' => 'Synchronous', 'async' => 'Asynchronous', 'remediation' => 'Remediation / dead-letter', 'approval' => 'Approval queue', 'gates' => 'Ask Check Decide Save Pick' ) as $id => $label ) {
		$h .= '<button type="button" data-factory-view="' . esc_attr( $id ) . '" aria-pressed="'
			. ( 'sync' === $id ? 'true' : 'false' ) . '">' . esc_html( $label ) . '</button>';
	}
	$h .= '</div><div data-factory-panel="sync"><ol class="chilly-factory-stages">';
	foreach ( $snap['stages'] as $stage ) {
		$stage = is_array( $stage ) ? $stage : array();
		$h .= '<li class="chilly-factory-stage" data-stage="' . esc_attr( (string) ( $stage['id'] ?? 'unknown' ) ) . '"><h3>'
			. esc_html( (string) ( $stage['name'] ?? 'unknown' ) ) . '</h3><p>'
			. esc_html( (string) ( $stage['rule'] ?? 'unknown' ) ) . '</p>'
			. '<h4>Activities</h4><ul>' . $list( $stage['activities'] ?? null, 'None recorded (source ok)' ) . '</ul>'
			. '<h4>Blockers</h4><ul>' . $list( $stage['blockers'] ?? null, 'None recorded (source ok)' ) . '</ul>'
			. $trace( $stage['trace'] ?? null ) . '</li>';
	}
	$async = is_array( $snap['async'] ?? null ) ? $snap['async'] : array();
	$h .= '</ol></div><div data-factory-panel="async" hidden><h3>Asynchronous pipeline</h3>'
		. '<p>Blockers move here; never blocks ordinary story. Metrics rows '
		. esc_html( (string) ( $async['metrics_rows'] ?? 'unknown' ) ) . ', tokens unknown on '
		. esc_html( (string) ( $async['metrics_unknown'] ?? 'unknown' ) ) . ' rows (never invented).</p>';
	$ms = is_array( $async['metrics_summary'] ?? null ) ? $async['metrics_summary'] : array();
	$fp = is_array( $ms['first_pass'] ?? null ) ? $ms['first_pass'] : array();
	$met = static function ( $k ) use ( $ms ) {
		$v = is_array( $ms[ $k ] ?? null ) ? $ms[ $k ] : array();
		return esc_html( (string) ( $v['total'] ?? 'unknown' ) ) . ' (measured '
			. esc_html( (string) ( $v['measured'] ?? 'unknown' ) ) . ', unknown '
			. esc_html( (string) ( $v['unknown'] ?? 'unknown' ) ) . ')';
	};
	$h .= '<p>Metrics truth (report-only, blocking parked): first-pass yes '
		. esc_html( (string) ( $fp['yes'] ?? 'unknown' ) ) . ', no '
		. esc_html( (string) ( $fp['no'] ?? 'unknown' ) ) . ', unknown '
		. esc_html( (string) ( $fp['unknown'] ?? 'unknown' ) ) . ', rate '
		. esc_html( (string) ( $fp['rate_known'] ?? 'unknown' ) )
		. '; lead_min ' . $met( 'lead_min' ) . '; tokens ' . $met( 'tokens' )
		. '; human_min ' . $met( 'human_min' ) . '.</p>'
		. '<h4>Activities</h4><ul>' . $list( $async['activities'] ?? null, 'None recorded (source ok)' ) . '</ul>'
		. '<h4>Blocker queue</h4><ul>' . $list( $async['blocker_queue'] ?? null, 'None recorded (source ok)' ) . '</ul>'
		. '<h4>Policy defects</h4><ul>';
	if ( ! is_array( $async['defects'] ?? null ) ) {
		$h .= '<li>unknown: policy defects source unavailable</li>';
	} else {
		foreach ( $async['defects'] as $d ) {
			$d = is_array( $d ) ? $d : array();
			$h .= '<li>' . esc_html( (string) ( $d['id'] ?? '' ) ) . ' ' . esc_html( (string) ( $d['name'] ?? '' ) )
				. ' → ' . esc_html( (string) ( $d['clause'] ?? '' ) ) . '</li>';
		}
		if ( ! $async['defects'] ) {
			$h .= '<li>None recorded (source ok)</li>';
		}
	}
	$h .= '</ul>' . $trace( $async['trace'] ?? null ) . '</div>';
	$rem = is_array( $snap['remediation'] ?? null ) ? $snap['remediation'] : array();
	$h .= '<div data-factory-panel="remediation" hidden><h3>Remediation / dead-letter lane</h3><p>'
		. esc_html( (string) ( $rem['rules'] ?? 'unknown' ) ) . '</p><ul>';
	if ( ! is_array( $rem['dead_letter'] ?? null ) ) {
		$h .= '<li>unknown: dead-letter source unavailable</li>';
	} else {
		foreach ( $rem['dead_letter'] as $d ) {
			$d = is_array( $d ) ? $d : array();
			$h .= '<li>' . esc_html( (string) ( $d['item'] ?? 'unknown' ) ) . ' — '
				. esc_html( (string) ( $d['classification'] ?? 'unknown' ) )
				. ' (attempts ' . esc_html( (string) ( $d['attempts'] ?? 'unknown' ) ) . ') → '
				. esc_html( (string) ( $d['action'] ?? 'unknown' ) ) . ' ('
				. esc_html( (string) ( $d['reason'] ?? 'unknown' ) ) . '), auto-merge off'
				. ( ! empty( $d['url'] ) ? ' <a href="' . esc_url( (string) $d['url'] ) . '">run</a>' : '' )
				. '<br>Trace: ' . esc_html( (string) ( $d['trace'] ?? 'unknown' ) ) . '</li>';
		}
		if ( ! $rem['dead_letter'] ) {
			$h .= '<li>None recorded (source ok)</li>';
		}
	}
	$queue = is_array( $snap['approval_queue'] ?? null ) ? $snap['approval_queue'] : array();
	$h .= '</ul>' . $trace( $rem['trace'] ?? null ) . '</div>'
		. '<div data-factory-panel="approval" hidden><h3>Approval queue'
		. ( $stale ? ' (STALE)' : '' ) . '</h3>'
		. '<p>Read-only: approval happens outside the dashboard; there is no approve control here.</p>';
	if ( ! is_array( $queue['items'] ?? null ) ) {
		$h .= '<p>Approval queue unknown: story/issue/PR source unavailable.</p>';
	} else {
		$awaiting = is_array( $queue['awaiting'] ?? null ) ? $queue['awaiting'] : array();
		$h .= '<h4>Awaiting approval (' . count( $awaiting ) . ')</h4><ul>';
		foreach ( $queue['items'] as $item ) {
			$item = is_array( $item ) ? $item : array();
			if ( ! in_array( $item['story'] ?? null, $awaiting, true ) ) {
				continue;
			}
			$h .= '<li>Story ' . esc_html( (string) ( $item['story'] ?? 'unknown' ) ) . ' '
				. esc_html( (string) ( $item['title'] ?? 'unknown' ) )
				. ' — ' . esc_html( (string) ( $item['state'] ?? 'unknown' ) )
				. ', risk ' . esc_html( (string) ( $item['risk'] ?? 'unknown' ) )
				. ( ! empty( $item['flag'] ) ? ' — ' . esc_html( (string) $item['flag'] ) : '' )
				. '<br>Trace: ' . esc_html( (string) ( $item['trace'] ?? 'unknown' ) ) . '</li>';
		}
		if ( ! $awaiting ) {
			$h .= '<li>None recorded (source ok)</li>';
		}
		$h .= '</ul><h4>All stories by state</h4><ul>';
		foreach ( array( 'awaiting-approval', 'approved', 'active', 'blocked', 'done', 'unknown' ) as $state ) {
			$in_state = array_filter( $queue['items'], static fn( $i ): bool => is_array( $i ) && $state === ( $i['state'] ?? '' ) );
			$h .= '<li>' . esc_html( $state ) . ' (' . count( $in_state ) . '): '
				. esc_html( $in_state ? implode( ', ', array_map( static fn( $i ): string => 'Story ' . (string) ( $i['story'] ?? 'unknown' ), $in_state ) ) : 'none recorded (source ok)' )
				. '</li>';
		}
		$h .= '</ul>' . $trace( $queue['trace'] ?? null );
	}
	$h .= '</div><div data-factory-panel="gates" hidden><h3>Ask Check Decide Save Pick gates'
		. ( $stale ? ' (STALE)' : '' ) . '</h3>';
	$gate_rows = is_array( $snap['gates_acdsp'] ?? null ) ? $snap['gates_acdsp'] : null;
	// DEF-028 trust boundary: the snapshot is a builder-editable repo
	// file, so it is record-keeping, not proof. Gate status renders
	// unknown (or unknown/stale) only, whatever state/decision the
	// file claims; PASS is proven on GitHub at the exact head, never
	// here. Rows must still be exactly the 12 policy gates in order
	// with scalar fields, or the panel is unknown.
	$gate_ids = array( 'contract', 'build-local-verify', 'ci-anti-gaming', 'reviewer', 'security', 'policy-label', 'merge', 'staging-deploy', 'smoke', 'qa-4-views', 'phone-acceptance', 'metrics-policy-update' );
	if ( null !== $gate_rows ) {
		if ( count( $gate_rows ) !== count( $gate_ids ) ) { $gate_rows = null; }
		else {
			foreach ( array_values( $gate_rows ) as $i => $g ) {
				$ok = is_array( $g ) && ( $g['id'] ?? null ) === $gate_ids[ $i ];
				foreach ( array( 'ask', 'check', 'decide', 'save', 'pick', 'detail' ) as $k ) {
					$ok = $ok && isset( $g[ $k ] ) && is_scalar( $g[ $k ] );
				}
				if ( ! $ok ) { $gate_rows = null; break; }
			}
		}
	}
	if ( null === $gate_rows ) {
		$h .= '<p data-gates-acdsp="unknown">Gates unknown: policy/gates.json snapshot source unavailable.</p>';
	} else {
		$h .= '<p>ASK = question, who is asked, exact head/story. CHECK = evidence; unknown stays unknown, stale head does not count. DECIDE = PASS / FAIL-repair / PARK-decision / DISCARD-rewrite. SAVE = record where, ids/links, no secret values. PICK = next action, named owner/lane, no idle blocked work.</p>'
			. '<ol data-gates-acdsp="' . esc_attr( (string) count( $gate_rows ) ) . '">';
		foreach ( $gate_rows as $g ) {
			$g = is_array( $g ) ? $g : array();
			$h .= '<li data-gate="' . esc_attr( (string) ( $g['id'] ?? 'unknown' ) )
				. '" data-gate-state="unknown"><h4>' . esc_html( (string) ( $g['id'] ?? 'unknown' ) )
				. ' — ' . esc_html( $stale ? 'unknown (stale, not PASS)' : 'unknown (not PASS)' ) . '</h4><ul>';
			foreach ( array( 'ask' => 'ASK', 'check' => 'CHECK', 'decide' => 'DECIDE', 'save' => 'SAVE', 'pick' => 'PICK' ) as $k => $label ) {
				$h .= '<li>' . $label . ': ' . esc_html( (string) ( $g[ $k ] ?? 'unknown' ) ) . '</li>';
			}
			$h .= '<li>Record (not proof): ' . esc_html( (string) ( $g['detail'] ?? 'unknown' ) ) . '</li></ul></li>';
		}
		$h .= '</ol>';
	}
	$h .= '</div>';
	$g = is_array( $snap['guardrails'] ?? null ) ? $snap['guardrails'] : array();
	$h .= '<p>Auto-approve '
		. esc_html( (string) ( $g['auto_approve'] ?? 'unknown' ) )
		. ' · Dry-run ' . esc_html( (string) ( $g['dry_run'] ?? 'unknown' ) )
		. ' · Version 1 ' . esc_html( (string) ( $g['version1'] ?? 'unknown' ) )
		. ' · Live ' . esc_html( (string) ( $g['live'] ?? 'unknown' ) )
		. ' (parsed from AGENTS.md snapshot source)</p></section>';
	return $h;
}

/** Shortcode wrapper: load snapshot + deployed head, enqueue assets. */
function chilly_factory_dashboard(): string {
	if ( ! current_user_can( 'manage_options' ) ) {
		return chilly_factory_dashboard_render( null, false, time(), null );
	}
	$dir = dirname( __DIR__ ) . '/data/';
	$snap = is_readable( $dir . 'factory-status.json' )
		? json_decode( (string) file_get_contents( $dir . 'factory-status.json' ), true ) : null;
	$deployed = is_readable( $dir . 'deployed-head.txt' )
		? trim( (string) file_get_contents( $dir . 'deployed-head.txt' ) ) : null;
	wp_enqueue_style( 'chilly-factory-dashboard', plugins_url( 'assets/factory-dashboard.css', dirname( __FILE__ ) ), array(), '1.1.0' );
	wp_enqueue_script( 'chilly-factory-dashboard', plugins_url( 'assets/factory-dashboard.js', dirname( __FILE__ ) ), array(), '1.1.0', true );
	return chilly_factory_dashboard_render( is_array( $snap ) ? $snap : null, true, time(), $deployed ?: null );
}
add_shortcode( 'chilly_factory_dashboard', 'chilly_factory_dashboard' );

/** Story 24: test2 host gate shared by page ensure, link and marker. */
function chilly_factory_dashboard_host_ok(): bool {
	$host = isset( $_SERVER['HTTP_HOST'] ) ? (string) $_SERVER['HTTP_HOST'] : '';
	return 'test2.blackbyte.net' === $host;
}


/** DEF-021: exact dashboard page identity, nothing else counts. */
function chilly_factory_dashboard_is_page( mixed $page ): bool {
	return is_object( $page )
		&& 'page' === ( $page->post_type ?? '' )
		&& 'factory-dashboard' === ( $page->post_name ?? '' );
}

/**
 * DEF-021 slug occupancy: exact slug across page+attachment, every
 * status including trash/inherit/auto-draft and custom statuses.
 * That is the namespace WordPress wp_unique_post_slug() checks for a
 * hierarchical page (no status filter), so an occupant there makes
 * wp_insert_post() suffix the new page to factory-dashboard-2, -3...
 * A plain post slug is a separate namespace and does not block.
 * Returns null when occupancy cannot be verified: fail closed.
 */
function chilly_factory_dashboard_slug_occupied(): ?bool {
	if ( ! function_exists( 'get_posts' ) ) { return null; }
	$statuses = array( 'publish', 'private', 'draft', 'pending', 'future',
		'trash', 'inherit', 'auto-draft' );
	if ( function_exists( 'get_post_stati' ) ) {
		$statuses = array_values( array_unique( array_merge(
			$statuses, array_keys( (array) get_post_stati() ) ) ) );
	}
	$found = get_posts(
		array(
			'post_type'           => array( 'page', 'attachment' ),
			'name'                => 'factory-dashboard',
			'post_status'         => $statuses,
			'posts_per_page'      => 5,
			'no_found_rows'       => true,
			'ignore_sticky_posts' => true,
			'suppress_filters'    => true,
		)
	);
	foreach ( $found as $occupant ) {
		if ( in_array( $occupant->post_type, array( 'page', 'attachment' ), true )
			&& 'factory-dashboard' === $occupant->post_name ) {
			return true;
		}
	}
	return false;
}

/**
 * Ensure private admin page exists on test2 (idempotent, slug-checked).
 * Repairs a public/draft/shortcode-missing page, preserving content.
 * Admin-triggered (manage_options) or Story 58 one-time deploy token:
 * no anonymous write. The page stays private, shortcode admin-only;
 * the marker and
 * smoke prove state truthfully and fail if the page is missing.
 * DEF-021: if the exact slug is occupied by a non-exact object
 * (attachment, trash, auto-draft or custom-status page/attachment),
 * insert nothing: no insert loop, no suffixed-page write amplification
 * on every admin init. A human must clear the occupant first.
 */
function chilly_factory_dashboard_page( bool $deploy_authorized = false ): void {
	if ( ! chilly_factory_dashboard_host_ok()
		|| ( ! $deploy_authorized && ! current_user_can( 'manage_options' ) ) ) { return; }
	if ( ! function_exists( 'get_page_by_path' ) || ! function_exists( 'wp_insert_post' )
		|| ! function_exists( 'get_posts' ) || ! function_exists( 'get_post' ) ) {
		return;
	}
	$page = get_page_by_path( 'factory-dashboard', OBJECT, 'page' );
	// DEF-021: only an exact page/slug object in a repairable status
	// may be repaired in place. An attachment/post/trash/wrong-slug
	// object is never updated and never counts as the dashboard.
	$repairable = chilly_factory_dashboard_is_page( $page )
		&& in_array( $page->post_status ?? '', array( 'private', 'publish', 'draft', 'pending', 'future' ), true );
	if ( ! $repairable ) {
		// Insert only into a verified-empty slug namespace. Occupied
		// or unverifiable means insert nothing, however often admin
		// init runs; the marker stays invalid/missing and smoke fails.
		if ( false !== chilly_factory_dashboard_slug_occupied() ) { return; }
		$inserted = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'private',
				'post_name'    => 'factory-dashboard',
				'post_title'   => 'Factory Dashboard',
				'post_content' => '[chilly_factory_dashboard]',
			)
		);
		if ( $inserted <= 0 ) { return; }
		// Verify the inserted post really got the exact slug. If an
		// occupant raced in and WordPress suffixed it (-2, -3...),
		// remove only that stray page just created here; the occupant
		// then blocks every later insert, so nothing accumulates.
		$created = get_post( $inserted );
		if ( is_object( $created ) && ! chilly_factory_dashboard_is_page( $created )
			&& 'page' === $created->post_type
			&& str_starts_with( $created->post_name, 'factory-dashboard-' )
			&& function_exists( 'wp_delete_post' ) ) {
			wp_delete_post( $inserted, true );
		}
		return;
	}
	$content = (string) $page->post_content;
	$has_shortcode = str_contains( $content, '[chilly_factory_dashboard]' );
	if ( 'private' === $page->post_status && $has_shortcode ) { return; }
	wp_update_post(
		array(
			'ID'           => $page->ID,
			'post_status'  => 'private',
			'post_content' => $has_shortcode ? $content
				: trim( $content . "\n[chilly_factory_dashboard]" ),
		)
	);
}
add_action( 'init', 'chilly_factory_dashboard_page', 65 );

/** Story 24: one admin link to the dashboard, admins on test2 only. */
function chilly_factory_dashboard_admin_bar( WP_Admin_Bar $bar ): void {
	if ( ! chilly_factory_dashboard_host_ok() || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$bar->add_node(
		array(
			'id'    => 'chilly-factory-dashboard',
			'title' => 'Factory Dashboard',
			'href'  => home_url( '/factory-dashboard/' ),
		)
	);
}
add_action( 'admin_bar_menu', 'chilly_factory_dashboard_admin_bar', 90 );

/** Story 24/58 page state: ready only exact private shortcode page.
 * @return array{0:string,1:bool} State and shortcode presence. */
function chilly_factory_dashboard_page_state(): array {
	$page = get_page_by_path( 'factory-dashboard', OBJECT, 'page' );
	$is_page = chilly_factory_dashboard_is_page( $page );
	$shortcode = $is_page && str_contains( (string) $page->post_content, '[chilly_factory_dashboard]' );
	if ( $is_page && 'private' === $page->post_status && $shortcode ) {
		return array( 'ready', true );
	}
	if ( $page ) { return array( 'invalid', $shortcode ); }
	// DEF-021: occupied/unverifiable slug is invalid, verified-empty missing.
	return array( false === chilly_factory_dashboard_slug_occupied() ? 'missing' : 'invalid', false );
}

/**
 * Story 72 (DEF-032): locked-page decision, pure for tests.
 * WordPress answers a private page with 404 to anonymous and
 * non-admin visitors before the shortcode can render its locked
 * message, so QA truthfully failed console-errors and
 * failed-requests in all 4 views (run 50876350380). Intercept
 * only the exact dashboard path on test2, only for GET/HEAD,
 * only for visitors without manage_options, and only when the
 * exact private shortcode page is ready. Missing, invalid or
 * occupied (DEF-021), off-host, other paths and other methods
 * keep the truthful WordPress 404; admins keep the dashboard.
 */
function chilly_factory_dashboard_locked_decision( bool $host_ok, string $method, string $path, string $home_path, bool $can_manage, string $state ): bool {
	if ( ! $host_ok || $can_manage || 'ready' !== $state ) { return false; }
	if ( 'GET' !== $method && 'HEAD' !== $method ) { return false; }
	$expected = rtrim( $home_path, '/' ) . '/factory-dashboard';
	return $path === $expected || $path === $expected . '/';
}

/** Story 72: locked page markup. No pipeline, snapshot or gates
 * data, no external assets (nothing to 404 in the console). */
function chilly_factory_dashboard_locked_html( string $login_url, string $home_url ): string {
	return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
		. '<meta name="viewport" content="width=device-width, initial-scale=1">'
		. '<meta name="robots" content="noindex, nofollow">'
		. '<title>Factory Dashboard</title>'
		. '<style>:root{color-scheme:light dark}body{font-family:system-ui,sans-serif;'
		. 'margin:0;min-height:100vh;display:grid;place-items:center;padding:1rem;box-sizing:border-box}'
		. 'main{max-width:28rem}h1{font-size:1.5rem}a{display:inline-block;padding:.75rem 1rem;min-height:48px;box-sizing:border-box}</style>'
		. '</head><body><main><h1>Factory Dashboard</h1>'
		. '<p data-factory-dashboard="locked">Factory dashboard is admin-only. '
		. '<a href="' . esc_url( $login_url ) . '">Log in</a></p>'
		. '<p><a href="' . esc_url( $home_url ) . '">Back to home</a></p>'
		. '</main></body></html>';
}

/** Story 72 hook: 200 locked/login page for anonymous/non-admin
 * visitors when the private dashboard page is ready; otherwise
 * no interception and WordPress answers truthfully. */
function chilly_factory_dashboard_locked_page(): void {
	if ( ! chilly_factory_dashboard_host_ok() ) { return; }
	$method = isset( $_SERVER['REQUEST_METHOD'] ) ? (string) $_SERVER['REQUEST_METHOD'] : '';
	$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '';
	$path = parse_url( $uri, PHP_URL_PATH );
	$home_path = parse_url( home_url( '/' ), PHP_URL_PATH );
	if ( ! is_string( $path ) || ! is_string( $home_path ) ) { return; }
	// Cheap exact-path/method gate before any page-state query,
	// so ordinary pages never pay for this check.
	if ( ! chilly_factory_dashboard_locked_decision( true, $method, $path, $home_path, false, 'ready' ) ) { return; }
	$state = chilly_factory_dashboard_page_state()[0];
	if ( ! chilly_factory_dashboard_locked_decision(
		true, $method, $path, $home_path,
		current_user_can( 'manage_options' ), $state ) ) { return; }
	status_header( 200 );
	header( 'Content-Type: text/html; charset=UTF-8' );
	header( 'Cache-Control: no-store' );
	header( 'X-Robots-Tag: noindex, nofollow' );
	echo chilly_factory_dashboard_locked_html( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup built with esc_url() above.
		wp_login_url( home_url( '/factory-dashboard/' ) ), home_url( '/' ) );
	exit;
}
add_action( 'template_redirect', 'chilly_factory_dashboard_locked_page', 1 );

/**
 * Story 58 deploy-ensure: one-time token uploaded by FTPS to the
 * protected data dir, presented once by HTTPS header. Consumed
 * (deleted) before the existing Story 24 ensure runs; wrong/absent/
 * malformed/off-host/non-POST writes and deletes nothing. Null means
 * no header: normal request untouched. Params are a test seam only;
 * production reads header, default token path and clock.
 * @return array{status:int,state:string}|null
 */
function chilly_factory_dashboard_deploy_ensure( ?string $presented = null, ?string $token_file = null, ?int $now = null, ?string $htaccess_path = null, ?string $backup_path = null ): ?array {
	if ( null === $presented ) {
		$header = $_SERVER['HTTP_X_CHILLY_DEPLOY_ENSURE'] ?? null;
		if ( ! is_string( $header ) ) { return null; }
		$presented = $header;
	}
	$deny = array( 'status' => 403, 'state' => 'denied' );
	if ( ! chilly_factory_dashboard_host_ok()
		|| 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' )
		|| 1 !== preg_match( '/\A[a-f0-9]{64}\z/', $presented ) ) { return $deny; }
	$token_file ??= dirname( __DIR__ ) . '/data/deploy-ensure-token.txt';
	if ( ! is_readable( $token_file ) ) { return $deny; }
	$expected = trim( (string) file_get_contents( $token_file ) );
	$mtime = filemtime( $token_file );
	if ( 1 !== preg_match( '/\A[a-f0-9]{64}\z/', $expected ) || false === $mtime
		|| ! hash_equals( $expected, $presented ) ) { return $deny; }
	// Correct token: consume before ensure/expiry so it can never replay.
	if ( ! unlink( $token_file ) ) { return array( 'status' => 500, 'state' => 'unknown' ); }
	$now ??= time();
	if ( $now - $mtime > 900 || $mtime - $now > 60 ) {
		return array( 'status' => 410, 'state' => 'expired' );
	}
	// Story 148 (DEF-094): install the LiteSpeed private guard
	// into test2 .htaccess first (existing rules preserved), so
	// a dashboard-not-ready deploy still guards and purges.
	$guard_ok = function_exists( 'chilly_cache_guard_install' )
		&& defined( 'ABSPATH' )
		&& chilly_cache_guard_install(
			$htaccess_path ?? ABSPATH . '.htaccess',
			$backup_path ?? dirname( __DIR__ ) . '/data/htaccess-backup.txt'
		);
	if ( ! $guard_ok ) {
		return array( 'status' => 500, 'state' => 'cache-guard-failed' );
	}
	chilly_factory_dashboard_page( true );
	$state = chilly_factory_dashboard_page_state()[0];
	return array(
		'status' => 'ready' === $state ? 200 : 409,
		'state' => $state,
	);
}

/** Story 58 hook: state-only JSON, no pipeline data, never cached. */
function chilly_factory_dashboard_deploy_ensure_hook(): void {
	$result = chilly_factory_dashboard_deploy_ensure();
	if ( null === $result ) { return; }
	status_header( $result['status'] );
	header( 'Content-Type: application/json' );
	header( 'Cache-Control: no-store' );
	// Story 141: deploy is the one purge point for guest public
	// page cache, so new code never serves stale public HTML.
	if ( 200 === $result['status'] || 409 === $result['status'] ) { header( 'X-LiteSpeed-Purge: *' ); }
	echo (string) json_encode( array( 'state' => $result['state'] ) );
	exit;
}
add_action( 'init', 'chilly_factory_dashboard_deploy_ensure_hook', 64 );

/** Story 24 proof marker: page state only, no pipeline data/secrets. */
function chilly_factory_dashboard_marker(): void {
	if ( ! chilly_factory_dashboard_host_ok() || ! function_exists( 'get_page_by_path' ) ) {
		return;
	}
	list( $state, $shortcode ) = chilly_factory_dashboard_page_state();
	echo '<p data-factory-dashboard-page="' . esc_attr( $state )
		. '" data-factory-dashboard-shortcode="' . ( $shortcode ? '1' : '0' ) . '" hidden>factory dashboard</p>';
}
add_action( 'wp_footer', 'chilly_factory_dashboard_marker', 33 );
