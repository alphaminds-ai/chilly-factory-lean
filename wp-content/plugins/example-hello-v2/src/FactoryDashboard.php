<?php
/** Story 22: staging factory dashboard, admin-only, read-only. */
declare(strict_types=1);
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Render five stages, blockers, sync/async/remediation toggle. */
function chilly_factory_dashboard(): string {
	if ( ! current_user_can( 'manage_options' ) ) {
		return '<p data-factory-dashboard="locked">Factory dashboard is admin-only. '
			. '<a href="' . esc_url( wp_login_url() ) . '">Log in</a></p>';
	}
	$file = dirname( __DIR__ ) . '/data/factory-status.json';
	$snap = is_readable( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null;
	if ( ! is_array( $snap ) || ! isset( $snap['stages'] ) ) {
		return '<p data-factory-dashboard="unknown">Factory snapshot unknown. Run dashboard_snapshot.py.</p>';
	}
	wp_enqueue_style( 'chilly-factory-dashboard', plugins_url( 'assets/factory-dashboard.css', dirname( __FILE__ ) ), array(), '1.0.0' );
	wp_enqueue_script( 'chilly-factory-dashboard', plugins_url( 'assets/factory-dashboard.js', dirname( __FILE__ ) ), array(), '1.0.0', true );
	$list = static function ( array $items, string $empty ): string {
		if ( ! $items ) { return '<li>' . esc_html( $empty ) . '</li>'; }
		return implode( '', array_map( static fn( $i ): string => '<li>' . esc_html( (string) $i ) . '</li>', $items ) );
	};
	$h = '<section class="chilly-factory" data-factory-dashboard="1" data-stages="5">';
	$h .= '<h2>Factory staging dashboard</h2><p>Snapshot ' . esc_html( (string) ( $snap['generated_at'] ?? 'unknown' ) ) . ( strtotime( (string) ( $snap['generated_at'] ?? '' ) ) < time() - 3600 ? ' (STALE: refresh snapshot)' : '' )
		. ' · Source: ' . esc_html( (string) ( $snap['source'] ?? 'unknown' ) ) . '</p>';
	$h .= '<div class="chilly-factory-toggle" role="group" aria-label="Pipeline view">';
	foreach ( array( 'sync' => 'Synchronous', 'async' => 'Asynchronous', 'remediation' => 'Remediation / dead-letter' ) as $id => $label ) {
		$h .= '<button type="button" data-factory-view="' . esc_attr( $id ) . '" aria-pressed="'
			. ( 'sync' === $id ? 'true' : 'false' ) . '">' . esc_html( $label ) . '</button>';
	}
	$h .= '</div><div data-factory-panel="sync"><ol class="chilly-factory-stages">';
	foreach ( $snap['stages'] as $stage ) {
		$h .= '<li class="chilly-factory-stage" data-stage="' . esc_attr( (string) $stage['id'] ) . '"><h3>'
			. esc_html( (string) $stage['name'] ) . '</h3><p>' . esc_html( (string) $stage['rule'] ) . '</p>'
			. '<h4>Activities</h4><ul>' . $list( (array) $stage['activities'], 'None recorded' ) . '</ul>'
			. '<h4>Blockers</h4><ul>' . $list( (array) $stage['blockers'], 'No blocker recorded' ) . '</ul></li>';
	}
	$async = (array) ( $snap['async'] ?? array() );
	$h .= '</ol></div><div data-factory-panel="async" hidden><h3>Asynchronous pipeline</h3>'
		. '<p>Blockers move here; never blocks ordinary story. Metrics rows '
		. esc_html( (string) ( $async['metrics_rows'] ?? 'unknown' ) ) . ', tokens unknown on '
		. esc_html( (string) ( $async['metrics_unknown'] ?? 'unknown' ) ) . ' rows (never invented).</p>'
		. '<h4>Activities</h4><ul>' . $list( (array) ( $async['activities'] ?? array() ), 'None recorded' ) . '</ul>'
		. '<h4>Blocker queue</h4><ul>' . $list( (array) ( $async['blocker_queue'] ?? array() ), 'Queue empty' ) . '</ul>'
		. '<h4>Policy defects</h4><ul>';
	foreach ( (array) ( $async['defects'] ?? array() ) as $d ) {
		$h .= '<li>' . esc_html( (string) ( $d['id'] ?? '' ) ) . ' ' . esc_html( (string) ( $d['name'] ?? '' ) )
			. ' → ' . esc_html( (string) ( $d['clause'] ?? '' ) ) . '</li>';
	}
	$rem = (array) ( $snap['remediation'] ?? array() );
	$h .= '</ul></div><div data-factory-panel="remediation" hidden><h3>Remediation / dead-letter lane</h3><p>'
		. esc_html( (string) ( $rem['rules'] ?? '' ) ) . '</p><ul>';
	foreach ( (array) ( $rem['dead_letter'] ?? array() ) as $d ) {
		$h .= '<li>' . esc_html( (string) $d['item'] ) . ' — ' . esc_html( (string) $d['classification'] )
			. ' → ' . esc_html( (string) $d['action'] ) . ' (' . esc_html( (string) $d['reason'] )
			. '), auto-merge off' . ( ! empty( $d['url'] ) ? ' <a href="' . esc_url( (string) $d['url'] ) . '">run</a>' : '' ) . '</li>';
	}
	if ( empty( $rem['dead_letter'] ) ) { $h .= '<li>Dead-letter queue empty</li>'; }
	$g = (array) ( $snap['guardrails'] ?? array() );
	$h .= '</ul></div><p>Auto-approve ' . esc_html( (string) ( $g['auto_approve'] ?? 'unknown' ) )
		. ' · Dry-run ' . esc_html( (string) ( $g['dry_run'] ?? 'unknown' ) )
		. ' · Version 1 ' . esc_html( (string) ( $g['version1'] ?? 'unknown' ) )
		. ' · Live ' . esc_html( (string) ( $g['live'] ?? 'unknown' ) ) . '</p></section>';
	return $h;
}
add_shortcode( 'chilly_factory_dashboard', 'chilly_factory_dashboard' );
