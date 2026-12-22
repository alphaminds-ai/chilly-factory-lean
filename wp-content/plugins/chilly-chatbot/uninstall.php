<?php
/**
 * Uninstall Chilly Chatbot: delete its options and rate-limit
 * transients only. No tickets exist here to delete; a future SaaS
 * provider owns its own ticket records.
 *
 * @package chilly_chatbot
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'chilly_chatbot_settings' );
delete_option( 'chilly_chatbot_api_key' );
delete_option( 'chilly_chatbot_webhook_secret' );

global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Bounded uninstall cleanup.
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( '_transient_chilly_chatbot_rl_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_chilly_chatbot_rl_' ) . '%'
	)
);
