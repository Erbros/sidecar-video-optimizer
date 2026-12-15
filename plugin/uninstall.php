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
 * Clean up plugin state for the current site without deleting user video or poster media attachments.
 */
function svopt_uninstall_cleanup_site() {
	delete_option( 'svopt_settings' );
	delete_option( 'svopt_last_sync_stats' );
	delete_option( 'svopt_remote_secret' );
	delete_option( 'svopt_staging_key' );
	delete_option( 'svopt_remote_worker_status' );
	delete_option( 'svopt_db_version' );

	delete_transient( 'svopt_admin_queue_check_lock' );
	delete_transient( 'svopt_fast_queue_flush_lock' );
	delete_transient( 'svopt_auto_requeue_lock' );
	delete_transient( 'svopt_config_write_error' );
	delete_transient( 'svopt_housekeeping_lock' );

	wp_clear_scheduled_hook( 'svopt_process_queue_event' );

	global $wpdb;
	$jobs_table   = $wpdb->prefix . 'svopt_jobs';
	$nonces_table = $wpdb->prefix . 'svopt_nonces';
	// Drop plugin job queue and nonce replay tables on full plugin uninstall.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $jobs_table ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $nonces_table ) );

	$upload_dir = wp_upload_dir();
	$basedir    = is_array( $upload_dir ) && isset( $upload_dir['basedir'] ) ? untrailingslashit( (string) $upload_dir['basedir'] ) : '';
	if ( '' === $basedir ) {
		return;
	}

	$cleanup_files = array(
		$basedir . '/.sidecar-video-optimizer-config.json',
		$basedir . '/.sidecar-video-optimizer-status.json',
		$basedir . '/.sidecar-video-optimizer.scan',
		$basedir . '/.sidecar-video-optimizer.queue',
		$basedir . '/.sidecar-video-optimizer-processed.log',
	);

	foreach ( $cleanup_files as $cleanup_file ) {
		if ( file_exists( $cleanup_file ) ) {
			wp_delete_file( $cleanup_file );
		}
	}

	$cleanup_dirs = array(
		$basedir . '/sidecar-video-optimizer',
		$basedir . '/.svopt',
		$basedir . '/.svopt-remote-tmp',
	);
	$has_dir      = false;
	foreach ( $cleanup_dirs as $cleanup_dir ) {
		if ( is_dir( $cleanup_dir ) ) {
			$has_dir = true;
			break;
		}
	}

	if ( $has_dir ) {
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( WP_Filesystem( false, $basedir, true ) ) {
			global $wp_filesystem;
			if ( $wp_filesystem instanceof WP_Filesystem_Base ) {
				foreach ( $cleanup_dirs as $cleanup_dir ) {
					if ( is_dir( $cleanup_dir ) ) {
						$wp_filesystem->rmdir( $cleanup_dir, true );
					}
				}
			}
		}
	}
}

/**
 * Clean up plugin state across a single site or every site in a Multisite network.
 */
function svopt_uninstall_cleanup() {
	if ( is_multisite() ) {
		$site_ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);
		if ( is_array( $site_ids ) ) {
			foreach ( $site_ids as $site_id ) {
				switch_to_blog( (int) $site_id );
				svopt_uninstall_cleanup_site();
				restore_current_blog();
			}
		}
		return;
	}

	svopt_uninstall_cleanup_site();
}

svopt_uninstall_cleanup();
