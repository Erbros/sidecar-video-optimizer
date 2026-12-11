<?php
/**
 * Plugin Name:       Sidecar Video Optimizer
 * Plugin URI:        https://github.com/Erbros/sidecar-video-optimizer
 * Description:       Pairs with a self-hosted Docker sidecar to transcode uploaded videos to web-optimized H.264 MP4, generate poster images, and keep WordPress metadata and caches synchronized.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Erbros
 * License:           GPL-3.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:       sidecar-video-optimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SVOPT_VERSION', '1.0.0' );
define( 'SVOPT_PLUGIN_FILE', __FILE__ );
define( 'SVOPT_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'SVOPT_OPTION_KEY', 'svopt_settings' );
define( 'SVOPT_CRON_HOOK', 'svopt_process_queue_event' );

require_once SVOPT_PLUGIN_DIR . 'includes/class-upload-handler.php';
require_once SVOPT_PLUGIN_DIR . 'includes/class-poster-manager.php';
require_once SVOPT_PLUGIN_DIR . 'includes/class-meta-sync.php';
require_once SVOPT_PLUGIN_DIR . 'includes/class-editor-sync.php';
require_once SVOPT_PLUGIN_DIR . 'includes/class-admin-settings.php';

/**
 * Return the catalog of FFmpeg-supported video formats.
 *
 * @return array<string, array<string, mixed>>
 */
function svopt_get_supported_video_formats() {
	return array(
		'mp4'  => array(
			'label'            => 'MP4 (.mp4)',
			'mime'             => 'video/mp4',
			'extra_real_mimes' => array( 'application/mp4', 'audio/mp4', 'application/octet-stream' ),
			'wp_core'          => true,
			'default_enabled'  => true,
			'required'         => true,
			'note'             => __( 'Always enabled as the target web-optimized format.', 'sidecar-video-optimizer' ),
		),
		'mov'  => array(
			'label'            => 'QuickTime (.mov)',
			'mime'             => 'video/quicktime',
			'extra_real_mimes' => array( 'application/octet-stream' ),
			'wp_core'          => true,
			'default_enabled'  => true,
			'required'         => false,
			'note'             => __( 'Common on iPhone, iPad, and macOS.', 'sidecar-video-optimizer' ),
		),
		'm4v'  => array(
			'label'            => 'Apple M4V (.m4v)',
			'mime'             => 'video/x-m4v',
			'extra_real_mimes' => array( 'video/mp4', 'application/mp4', 'application/octet-stream' ),
			'wp_core'          => true,
			'default_enabled'  => true,
			'required'         => false,
			'note'             => __( 'iTunes / HandBrake MP4 container variant.', 'sidecar-video-optimizer' ),
		),
		'webm' => array(
			'label'            => 'WebM (.webm)',
			'mime'             => 'video/webm',
			'extra_real_mimes' => array( 'application/octet-stream' ),
			'wp_core'          => true,
			'default_enabled'  => true,
			'required'         => false,
			'note'             => __( 'Browser screen recordings and VP8/VP9/AV1 video.', 'sidecar-video-optimizer' ),
		),
		'mkv'  => array(
			'label'            => 'Matroska (.mkv)',
			'mime'             => 'video/x-matroska',
			'extra_real_mimes' => array( 'video/webm', 'application/octet-stream' ),
			'wp_core'          => true,
			'default_enabled'  => true,
			'required'         => false,
			'note'             => __( 'Common OBS Studio and camera recording container.', 'sidecar-video-optimizer' ),
		),
		'avi'  => array(
			'label'            => 'AVI (.avi)',
			'mime'             => 'video/x-msvideo',
			'extra_real_mimes' => array( 'video/avi', 'video/msvideo', 'application/octet-stream' ),
			'wp_core'          => true,
			'default_enabled'  => true,
			'required'         => false,
			'note'             => __( 'Legacy Windows / action camera container.', 'sidecar-video-optimizer' ),
		),
		'3gp'  => array(
			'label'            => '3GPP (.3gp)',
			'mime'             => 'video/3gpp',
			'extra_real_mimes' => array( 'audio/3gpp', 'application/octet-stream' ),
			'wp_core'          => true,
			'default_enabled'  => true,
			'required'         => false,
			'note'             => __( 'Legacy mobile phone video format.', 'sidecar-video-optimizer' ),
		),
		'3g2'  => array(
			'label'            => '3GPP2 (.3g2)',
			'mime'             => 'video/3gpp2',
			'extra_real_mimes' => array( 'audio/3gpp2', 'application/octet-stream' ),
			'wp_core'          => true,
			'default_enabled'  => true,
			'required'         => false,
			'note'             => __( 'Allowed by WordPress core.', 'sidecar-video-optimizer' ),
		),
		'wmv'  => array(
			'label'            => 'Windows Media (.wmv)',
			'mime'             => 'video/x-ms-wmv',
			'extra_real_mimes' => array( 'video/x-ms-asf', 'application/vnd.ms-asf', 'application/octet-stream' ),
			'wp_core'          => true,
			'default_enabled'  => true,
			'required'         => false,
			'note'             => __( 'Allowed by WordPress core.', 'sidecar-video-optimizer' ),
		),
		'ogv'  => array(
			'label'            => 'Ogg Video (.ogv)',
			'mime'             => 'video/ogg',
			'extra_real_mimes' => array( 'application/ogg', 'application/octet-stream' ),
			'wp_core'          => true,
			'default_enabled'  => true,
			'required'         => false,
			'note'             => __( 'Allowed by WordPress core.', 'sidecar-video-optimizer' ),
		),
		'mpg'  => array(
			'label'            => 'MPEG-1/2 (.mpg)',
			'mime'             => 'video/mpeg',
			'extra_real_mimes' => array( 'application/octet-stream' ),
			'wp_core'          => true,
			'default_enabled'  => true,
			'required'         => false,
			'note'             => __( 'Allowed by WordPress core.', 'sidecar-video-optimizer' ),
		),
		'mpeg' => array(
			'label'            => 'MPEG-1/2 (.mpeg)',
			'mime'             => 'video/mpeg',
			'extra_real_mimes' => array( 'application/octet-stream' ),
			'wp_core'          => true,
			'default_enabled'  => true,
			'required'         => false,
			'note'             => __( 'Allowed by WordPress core.', 'sidecar-video-optimizer' ),
		),
		'flv'  => array(
			'label'            => 'Flash Video (.flv)',
			'mime'             => 'video/x-flv',
			'extra_real_mimes' => array( 'application/octet-stream' ),
			'wp_core'          => true,
			'default_enabled'  => true,
			'required'         => false,
			'note'             => __( 'Allowed by WordPress core.', 'sidecar-video-optimizer' ),
		),
		'ts'   => array(
			'label'            => 'MPEG-TS (.ts)',
			'mime'             => 'video/mp2t',
			'extra_real_mimes' => array( 'application/octet-stream' ),
			'wp_core'          => false,
			'default_enabled'  => false,
			'required'         => false,
			'note'             => __( 'Broadcast streams and OBS crash-safe recordings.', 'sidecar-video-optimizer' ),
		),
		'mts'  => array(
			'label'            => 'AVCHD (.mts)',
			'mime'             => 'video/mp2t',
			'extra_real_mimes' => array( 'application/octet-stream' ),
			'wp_core'          => false,
			'default_enabled'  => false,
			'required'         => false,
			'note'             => __( 'Sony/Panasonic camcorder AVCHD recordings.', 'sidecar-video-optimizer' ),
		),
		'm2ts' => array(
			'label'            => 'AVCHD (.m2ts)',
			'mime'             => 'video/mp2t',
			'extra_real_mimes' => array( 'application/octet-stream' ),
			'wp_core'          => false,
			'default_enabled'  => false,
			'required'         => false,
			'note'             => __( 'Blu-ray / camcorder transport streams.', 'sidecar-video-optimizer' ),
		),
		'vob'  => array(
			'label'            => 'DVD Video (.vob)',
			'mime'             => 'video/dvd',
			'extra_real_mimes' => array( 'video/mpeg', 'application/octet-stream' ),
			'wp_core'          => false,
			'default_enabled'  => false,
			'required'         => false,
			'note'             => __( 'Legacy DVD MPEG-2 program stream.', 'sidecar-video-optimizer' ),
		),
	);
}

/**
 * Return the default enabled video extensions (original defaults + WordPress core video formats).
 *
 * @return array<int, string>
 */
function svopt_get_default_allowed_extensions() {
	$catalog  = svopt_get_supported_video_formats();
	$defaults = array();

	foreach ( $catalog as $ext => $meta ) {
		if ( ! empty( $meta['default_enabled'] ) || ! empty( $meta['wp_core'] ) ) {
			$defaults[ $ext ] = true;
		}
	}

	if ( function_exists( 'wp_get_mime_types' ) ) {
		$core_mimes = wp_get_mime_types();
		if ( is_array( $core_mimes ) ) {
			foreach ( $core_mimes as $ext_pattern => $mime ) {
				if ( 0 !== strpos( (string) $mime, 'video/' ) ) {
					continue;
				}
				foreach ( explode( '|', (string) $ext_pattern ) as $core_ext ) {
					$core_ext = strtolower( trim( $core_ext ) );
					if ( isset( $catalog[ $core_ext ] ) ) {
						$defaults[ $core_ext ] = true;
					}
				}
			}
		}
	}

	return array_keys( $defaults );
}

/**
 * Return the sanitized list of currently enabled video extensions.
 *
 * @param array<string, mixed>|null $settings Optional settings array.
 * @return array<int, string>
 */
function svopt_get_enabled_video_extensions( $settings = null ) {
	if ( null === $settings ) {
		$settings = svopt_get_settings();
	}

	$catalog = svopt_get_supported_video_formats();
	$raw     = isset( $settings['allowed_extensions'] ) && is_array( $settings['allowed_extensions'] )
		? $settings['allowed_extensions']
		: svopt_get_default_allowed_extensions();

	$enabled = array( 'mp4' => true );
	foreach ( $raw as $ext ) {
		$ext = strtolower( sanitize_key( (string) $ext ) );
		if ( isset( $catalog[ $ext ] ) ) {
			$enabled[ $ext ] = true;
		}
	}

	$ordered = array();
	foreach ( array_keys( $catalog ) as $ext ) {
		if ( isset( $enabled[ $ext ] ) ) {
			$ordered[] = $ext;
		}
	}

	return $ordered;
}

/**
 * Return default plugin settings.
 *
 * @return array<string, mixed>
 */
function svopt_get_default_settings() {
	return array(
		'enabled'                       => true,
		'scan_existing_on_start'        => false,
		'max_width'                     => 1920,
		'max_height'                    => 1080,
		'max_bitrate'                   => 6000000,
		'crf'                           => 23,
		'vaapi_qp'                      => 24,
		'transcode_max_bitrate'         => 6000000,
		'prefer_vaapi'                  => true,
		'audio_bitrate'                 => '128k',
		'allowed_extensions'            => svopt_get_default_allowed_extensions(),
		'generate_poster'               => true,
		'poster_position_percent'       => 25,
		'auto_featured_image'           => true,
		'hide_posters_in_media_library' => true,
	);
}

/**
 * Return merged plugin settings.
 *
 * @return array<string, mixed>
 */
function svopt_get_settings() {
	$saved = get_option( SVOPT_OPTION_KEY, array() );
	if ( ! is_array( $saved ) ) {
		$saved = array();
	}
	return wp_parse_args( $saved, svopt_get_default_settings() );
}

/**
 * Return normalized upload paths used by the plugin and Docker sidecar.
 *
 * @return array<string, string>
 */
function svopt_get_upload_paths() {
	$upload_dir = wp_upload_dir();
	$basedir    = untrailingslashit( (string) $upload_dir['basedir'] );
	$baseurl    = untrailingslashit( (string) $upload_dir['baseurl'] );

	return array(
		'basedir'         => $basedir,
		'baseurl'         => $baseurl,
		'config_file'       => $basedir . '/.sidecar-video-optimizer-config.json',
		'queue_file'        => $basedir . '/.sidecar-video-optimizer.queue',
		'processing_file'   => $basedir . '/.sidecar-video-optimizer.queue.processing',
		'status_file'       => $basedir . '/.sidecar-video-optimizer-status.json',
		'scan_trigger_file' => $basedir . '/.sidecar-video-optimizer.scan',
	);
}

/**
 * Initialize and return the WordPress filesystem abstraction scoped to the uploads directory.
 *
 * @return WP_Filesystem_Base|null
 */
function svopt_get_filesystem() {
	global $wp_filesystem;

	if ( ! function_exists( 'WP_Filesystem' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}

	$paths = svopt_get_upload_paths();
	if ( ! WP_Filesystem( false, $paths['basedir'], true ) ) {
		return null;
	}

	return $wp_filesystem instanceof WP_Filesystem_Base ? $wp_filesystem : null;
}

/**
 * Register a 1-minute WP-Cron schedule for timely metadata sync.
 *
 * @param array<string, array<string, mixed>> $schedules Existing cron schedules.
 * @return array<string, array<string, mixed>>
 */
function svopt_register_cron_schedule( $schedules ) {
	if ( ! isset( $schedules['svopt_every_minute'] ) ) {
		$schedules['svopt_every_minute'] = array(
			'interval' => 60,
			'display'  => __( 'Every Minute (Sidecar Video Optimizer)', 'sidecar-video-optimizer' ),
		);
	}
	return $schedules;
}
add_filter( 'cron_schedules', 'svopt_register_cron_schedule' );

/**
 * Plugin activation callback.
 */
function svopt_activate_plugin() {
	if ( false === get_option( SVOPT_OPTION_KEY, false ) ) {
		add_option( SVOPT_OPTION_KEY, svopt_get_default_settings() );
	}

	SVOPT_Admin_Settings::write_config_file( svopt_get_settings() );

	if ( ! wp_next_scheduled( SVOPT_CRON_HOOK ) ) {
		wp_schedule_event( time() + 60, 'svopt_every_minute', SVOPT_CRON_HOOK );
	}
}
register_activation_hook( SVOPT_PLUGIN_FILE, 'svopt_activate_plugin' );

/**
 * Plugin deactivation callback.
 */
function svopt_deactivate_plugin() {
	wp_clear_scheduled_hook( SVOPT_CRON_HOOK );
}
register_deactivation_hook( SVOPT_PLUGIN_FILE, 'svopt_deactivate_plugin' );

/**
 * Bootstrap plugin components.
 */
function svopt_init_plugin() {
	$poster_manager = new SVOPT_Poster_Manager();
	$upload_handler = new SVOPT_Upload_Handler();
	$meta_sync      = new SVOPT_Meta_Sync( $poster_manager );
	$editor_sync    = new SVOPT_Editor_Sync( $meta_sync );
	$admin_settings = new SVOPT_Admin_Settings( $meta_sync );

	$upload_handler->init();
	$poster_manager->init();
	$meta_sync->init();
	$editor_sync->init();
	$admin_settings->init();
}
add_action( 'plugins_loaded', 'svopt_init_plugin' );
