<?php
/**
 * Plugin Name:       Sidecar Video Optimizer
 * Plugin URI:        https://github.com/Erbros/sidecar-video-optimizer
 * Description:       Pairs with a self-hosted Docker sidecar to transcode uploaded videos to web-optimized H.264 MP4, generate poster images, and keep WordPress metadata and caches synchronized.
 * Version:           2.2.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Erbros
 * License:           GPL-3.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:       sidecar-video-optimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SVOPT_VERSION', '2.2.0' );
define( 'SVOPT_PLUGIN_FILE', __FILE__ );
define( 'SVOPT_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'SVOPT_OPTION_KEY', 'svopt_settings' );
define( 'SVOPT_CRON_HOOK', 'svopt_process_queue_event' );

require_once SVOPT_PLUGIN_DIR . 'includes/class-upload-handler.php';
require_once SVOPT_PLUGIN_DIR . 'includes/class-poster-manager.php';
require_once SVOPT_PLUGIN_DIR . 'includes/class-job-queue.php';
require_once SVOPT_PLUGIN_DIR . 'includes/class-meta-sync.php';
require_once SVOPT_PLUGIN_DIR . 'includes/class-remote-api.php';
require_once SVOPT_PLUGIN_DIR . 'includes/class-editor-sync.php';
require_once SVOPT_PLUGIN_DIR . 'includes/class-admin-settings.php';

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once SVOPT_PLUGIN_DIR . 'includes/class-cli-commands.php';
}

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
		'mode'                          => 'local',
		'allow_insecure_http'           => false,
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
		'hide_posters_in_media_library' => false,
		'show_media_library_info'       => true,
		'optimize_video_preload'        => true,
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
 * Return a cache-busting asset version string combining SVOPT_VERSION and the local file modification time.
 *
 * @param string $relative_path Path relative to the plugin root directory.
 * @return string
 */
function svopt_get_asset_version( $relative_path ) {
	$asset_path = SVOPT_PLUGIN_DIR . ltrim( (string) $relative_path, '/' );
	$mtime      = file_exists( $asset_path ) ? (int) filemtime( $asset_path ) : 0;
	return $mtime > 0 ? SVOPT_VERSION . '-' . $mtime : SVOPT_VERSION;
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
	$state_dir  = $basedir . '/.svopt';

	return array(
		'basedir'           => $basedir,
		'baseurl'           => $baseurl,
		'state_dir'         => $state_dir,
		'remote_tmp_dir'    => $state_dir . '/remote-tmp',
		'config_file'       => $state_dir . '/config.json',
		'queue_file'        => $state_dir . '/queue',
		'processing_file'   => $state_dir . '/queue.processing',
		'status_file'       => $state_dir . '/status.json',
		'scan_trigger_file' => $state_dir . '/scan',
		'processed_log'     => $state_dir . '/processed.log',
	);
}

/**
 * Ensure the protected .svopt state directory exists, write Apache/directory guards,
 * and perform one-time migration of legacy root dotfiles into .svopt/.
 *
 * @return bool True when state_dir exists and is writable.
 */
function svopt_ensure_state_dir() {
	$paths     = svopt_get_upload_paths();
	$state_dir = $paths['state_dir'];
	$basedir   = $paths['basedir'];

	if ( ! is_dir( $state_dir ) ) {
		wp_mkdir_p( $state_dir );
	}

	if ( ! is_dir( $state_dir ) || ! wp_is_writable( $state_dir ) ) {
		return false;
	}

	$htaccess_file     = $state_dir . '/.htaccess';
	$index_file        = $state_dir . '/index.php';
	$legacy_processed  = $basedir . '/.sidecar-video-optimizer-processed.log';
	$legacy_queue      = $basedir . '/.sidecar-video-optimizer.queue';
	$legacy_config     = $basedir . '/.sidecar-video-optimizer-config.json';
	$legacy_status     = $basedir . '/.sidecar-video-optimizer-status.json';
	$legacy_scan       = $basedir . '/.sidecar-video-optimizer.scan';
	$legacy_remote_tmp = $basedir . '/.svopt-remote-tmp';

	$needs_fs = ! file_exists( $htaccess_file )
		|| ! file_exists( $index_file )
		|| file_exists( $legacy_processed )
		|| file_exists( $legacy_queue )
		|| is_dir( $legacy_remote_tmp );

	$fs = $needs_fs ? svopt_get_filesystem() : null;

	if ( ! file_exists( $htaccess_file ) && $fs ) {
		$htaccess_body = "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n";
		$fs->put_contents( $htaccess_file, $htaccess_body, FS_CHMOD_FILE );
	}

	if ( ! file_exists( $index_file ) && $fs ) {
		$fs->put_contents( $index_file, "<?php\n// Silence is golden.\n", FS_CHMOD_FILE );
	}

	if ( file_exists( $legacy_processed ) ) {
		if ( ! file_exists( $paths['processed_log'] ) ) {
			if ( $fs ) {
				$fs->move( $legacy_processed, $paths['processed_log'], false );
			}
		} else {
			wp_delete_file( $legacy_processed );
		}
	}

	if ( file_exists( $legacy_queue ) ) {
		if ( ! file_exists( $paths['queue_file'] ) ) {
			if ( $fs ) {
				$fs->move( $legacy_queue, $paths['queue_file'], false );
			}
		} elseif ( $fs ) {
			$legacy_contents  = (string) $fs->get_contents( $legacy_queue );
			$current_contents = (string) $fs->get_contents( $paths['queue_file'] );
			if ( '' !== trim( $legacy_contents ) ) {
				$merged = rtrim( $current_contents, "\r\n" );
				$merged = '' !== $merged ? $merged . "\n" . ltrim( $legacy_contents, "\r\n" ) : $legacy_contents;
				$fs->put_contents( $paths['queue_file'], $merged, FS_CHMOD_FILE );
			}
			wp_delete_file( $legacy_queue );
		}
	}

	foreach ( array( $legacy_config, $legacy_status, $legacy_scan ) as $legacy_file ) {
		if ( file_exists( $legacy_file ) ) {
			wp_delete_file( $legacy_file );
		}
	}

	if ( is_dir( $legacy_remote_tmp ) && $fs ) {
		$items = $fs->dirlist( $legacy_remote_tmp, true, false );
		if ( is_array( $items ) && empty( $items ) ) {
			$fs->rmdir( $legacy_remote_tmp, false );
		}
	}

	return true;
}

/**
 * Resolve a relative upload path strictly within the WordPress uploads base directory.
 *
 * Rejects path traversal segments, NUL bytes, backslashes, and symlink escapes outside uploads basedir.
 *
 * @param string $rel_path   Relative file path inside uploads.
 * @param bool   $must_exist Whether the target file must already exist on disk.
 * @return string Absolute normalized path inside uploads basedir, or empty string if unsafe/invalid.
 */
function svopt_resolve_upload_path( $rel_path, $must_exist = true ) {
	if ( ! is_string( $rel_path ) || '' === $rel_path || false !== strpos( $rel_path, "\0" ) || false !== strpos( $rel_path, '\\' ) ) {
		return '';
	}

	$clean = ltrim( $rel_path, '/' );
	if ( '' === $clean || preg_match( '#(^|/)\.\.(/|$)#', $clean ) || preg_match( '#^[a-zA-Z]:#', $clean ) || preg_match( '#(^|/)(\.svopt|\.svopt-remote-tmp)(/|$)#', $clean ) ) {
		return '';
	}

	$paths     = svopt_get_upload_paths();
	$real_base = realpath( $paths['basedir'] );
	if ( false === $real_base ) {
		return '';
	}

	$protected_prefixes = array(
		$real_base . DIRECTORY_SEPARATOR . '.svopt',
		$real_base . DIRECTORY_SEPARATOR . '.svopt-remote-tmp',
	);

	$is_protected_real = function ( $resolved ) use ( $protected_prefixes ) {
		foreach ( $protected_prefixes as $prefix ) {
			if ( $resolved === $prefix || 0 === strpos( $resolved, $prefix . DIRECTORY_SEPARATOR ) ) {
				return true;
			}
		}
		return false;
	};

	$candidate = $paths['basedir'] . '/' . $clean;
	if ( $must_exist ) {
		$real_target = realpath( $candidate );
		if ( false === $real_target || 0 !== strpos( $real_target, $real_base . DIRECTORY_SEPARATOR ) || $is_protected_real( $real_target ) ) {
			return '';
		}
		return $real_target;
	}

	if ( file_exists( $candidate ) || is_link( $candidate ) ) {
		$real_target = realpath( $candidate );
		if ( false === $real_target || 0 !== strpos( $real_target, $real_base . DIRECTORY_SEPARATOR ) || $is_protected_real( $real_target ) ) {
			return '';
		}
	}

	$dir_probe = dirname( $candidate );
	while ( ! is_dir( $dir_probe ) ) {
		$parent = dirname( $dir_probe );
		if ( $parent === $dir_probe ) {
			return '';
		}
		$dir_probe = $parent;
	}

	$real_parent = realpath( $dir_probe );
	if ( false === $real_parent ) {
		return '';
	}

	if ( ( $real_parent !== $real_base && 0 !== strpos( $real_parent, $real_base . DIRECTORY_SEPARATOR ) ) || $is_protected_real( $real_parent ) ) {
		return '';
	}

	return $candidate;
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

	$job_queue = new SVOPT_Job_Queue();
	$job_queue->maybe_install_table();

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
	$job_queue      = new SVOPT_Job_Queue();
	$meta_sync      = new SVOPT_Meta_Sync( $poster_manager, $job_queue );
	$upload_handler = new SVOPT_Upload_Handler( $job_queue, $meta_sync );
	$remote_api     = new SVOPT_Remote_API( $job_queue, $meta_sync );
	$editor_sync    = new SVOPT_Editor_Sync( $meta_sync );
	$admin_settings = new SVOPT_Admin_Settings( $meta_sync, $job_queue );

	$upload_handler->init();
	$poster_manager->init();
	$meta_sync->init();
	$remote_api->init();
	$editor_sync->init();
	$admin_settings->init();

	if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'SVOPT_CLI_Commands' ) ) {
		WP_CLI::add_command( 'svopt', new SVOPT_CLI_Commands( $meta_sync, $job_queue ) );
	}
}
add_action( 'plugins_loaded', 'svopt_init_plugin' );
