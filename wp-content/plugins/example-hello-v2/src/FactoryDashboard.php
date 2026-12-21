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
	$source_head = isset( $snap['source_head'] ) ? (string) $snap['source_head'] : 'unknown';
	$stale_reasons = array();
	if ( false === $generated_ts ) {
		$stale_reasons[] = 'snapshot time unknown';
	} elseif ( $generated_ts < $now - 3600 ) {
		$stale_reasons[] = 'snapshot older than 60 minutes';
	}
	if ( null === $deployed_head || '' === $deployed_head ) {
		$stale_reasons[] = 'deployed head unknown';
	} elseif ( 'unknown' === $source_head || ! str_starts_with( $deployed_head, $source_head ) ) {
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
	$h = '<section class="chilly-factory" data-factory-dashboard="1" data-stages="5" data-stale="'
		. ( $stale ? '1' : '0' ) . '">';
	$h .= '<h2>Factory staging dashboard</h2><p>Snapshot '
		. esc_html( '' !== $generated ? $generated : 'unknown' )
		. ' · Source head ' . esc_html( $source_head )
		. ' · Deployed head ' . esc_html( $deployed_head ?? 'unknown' )
		. ( $stale ? ' (STALE: ' . esc_html( implode( '; ', $stale_reasons ) ) . ')' : '' )
		. ' · Source: ' . esc_html( (string) ( $snap['source'] ?? 'unknown' ) ) . '</p>';
	$status = is_array( $snap['source_status'] ?? null ) ? $snap['source_status'] : array();
	if ( $status ) {
		$parts = array();
		foreach ( $status as $name => $value ) {
			$parts[] = $name . '=' . (string) $value;
		}
		$h .= '<p>Sources: ' . esc_html( implode( ' · ', $parts ) ) . '</p>';
	}
	$h .= '<div class="chilly-factory-toggle" role="group" aria-label="Pipeline view">';
	foreach ( array( 'sync' => 'Synchronous', 'async' => 'Asynchronous', 'remediation' => 'Remediation / dead-letter', 'approval' => 'Approval queue' ) as $id => $label ) {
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
		. esc_html( (string) ( $async['metrics_unknown'] ?? 'unknown' ) ) . ' rows (never invented).</p>'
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

/** Ensure private admin page exists on test2 (idempotent, slug-checked). */
function chilly_factory_dashboard_page(): void {
	$host = isset( $_SERVER['HTTP_HOST'] ) ? (string) $_SERVER['HTTP_HOST'] : '';
	if ( 'test2.blackbyte.net' !== $host || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	if ( ! function_exists( 'get_page_by_path' ) || ! function_exists( 'wp_insert_post' ) ) {
		return;
	}
	if ( get_page_by_path( 'factory-dashboard' ) ) {
		return;
	}
	wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'private',
			'post_name'    => 'factory-dashboard',
			'post_title'   => 'Factory Dashboard',
			'post_content' => '[chilly_factory_dashboard]',
		)
	);
}
add_action( 'init', 'chilly_factory_dashboard_page', 65 );
