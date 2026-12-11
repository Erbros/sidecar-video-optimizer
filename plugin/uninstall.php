<?php
/**
 * Uninstall handler: remove plugin options, transients, cron events, and sidecar config file.
 *
 * @package SidecarVideoOptimizer
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Clean up plugin state without deleting user video or poster media attachments.
 */
function svopt_uninstall_cleanup() {
	delete_option( 'svopt_settings' );
	delete_option( 'svopt_last_sync_stats' );

	delete_transient( 'svopt_admin_queue_check_lock' );
	delete_transient( 'svopt_fast_queue_flush_lock' );
	delete_transient( 'svopt_auto_requeue_lock' );
	delete_transient( 'svopt_config_write_error' );

	wp_clear_scheduled_hook( 'svopt_process_queue_event' );

	$upload_dir  = wp_upload_dir();
	$basedir     = untrailingslashit( (string) $upload_dir['basedir'] );
	$cleanup_files = array(
		$basedir . '/.sidecar-video-optimizer-config.json',
		$basedir . '/.sidecar-video-optimizer-status.json',
		$basedir . '/.sidecar-video-optimizer.scan',
	);

	foreach ( $cleanup_files as $cleanup_file ) {
		if ( file_exists( $cleanup_file ) ) {
			wp_delete_file( $cleanup_file );
		}
	}
}

svopt_uninstall_cleanup();
