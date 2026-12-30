<?php
/**
 * Plugin Name:       Sidecar Video Optimizer
 * Plugin URI:        https://github.com/Erbros/sidecar-video-optimizer
 * Description:       Pairs with a self-hosted Docker sidecar to transcode uploaded videos to web-optimized H.264 MP4, generate poster images, and keep WordPress metadata and caches synchronized.
 * Version:           4.2.0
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

define( 'SVOPT_VERSION', '4.2.0' );
define( 'SVOPT_MIN_WORKER_VERSION', '4.0.0' );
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
		'enabled'                       => true,
		'max_width'                     => 1920,
		'max_height'                    => 1080,
		'max_bitrate'                   => 6000000,
		'crf'                           => 23,
		'vaapi_qp'                      => 24,
		'transcode_max_bitrate'         => 6000000,
		'prefer_vaapi'                  => true,
		'audio_bitrate'                 => '128k',
		'max_fps'                       => 0,
		'encode_preset'                 => 'balanced',
		'remove_audio'                  => false,
		'allowed_extensions'            => svopt_get_default_allowed_extensions(),
		'generate_poster'               => true,
		'poster_position_percent'       => 25,
		'auto_featured_image'           => true,
		'hide_posters_in_media_library' => false,
		'show_media_library_info'       => true,
		'optimize_video_preload'        => true,
		'deduplicate_uploads'           => false,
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
 * Return normalized upload paths used by the plugin.
 *
 * @return array<string, string>
 */
function svopt_get_upload_paths() {
	$upload_dir   = wp_upload_dir();
	$basedir      = is_array( $upload_dir ) && isset( $upload_dir['basedir'] ) ? untrailingslashit( (string) $upload_dir['basedir'] ) : '';
	$baseurl      = is_array( $upload_dir ) && isset( $upload_dir['baseurl'] ) ? untrailingslashit( (string) $upload_dir['baseurl'] ) : '';
	$staging_root = '' !== $basedir ? $basedir . '/sidecar-video-optimizer' : '';

	return array(
		'basedir'        => $basedir,
		'baseurl'        => $baseurl,
		'staging_root'   => $staging_root,
		'remote_tmp_dir' => '' !== $staging_root ? $staging_root . '/staging' : '',
	);
}

/**
 * Ensure the protected slug-named staging directory exists for Remote Mode chunk uploads.
 *
 * Local Mode never calls this function and writes zero internal state files under uploads.
 *
 * @return bool True when staging_root and remote_tmp_dir exist and are writable.
 */
function svopt_ensure_staging_dir() {
	$paths        = svopt_get_upload_paths();
	$staging_root = $paths['staging_root'];
	$staging_dir  = $paths['remote_tmp_dir'];

	if ( '' === $paths['basedir'] || '' === $staging_root || '' === $staging_dir ) {
		return false;
	}

	if ( ! is_dir( $staging_dir ) ) {
		wp_mkdir_p( $staging_dir );
	}

	if ( ! is_dir( $staging_dir ) || ! wp_is_writable( $staging_dir ) ) {
		return false;
	}

	$needs_fs = false;
	foreach ( array( $staging_root, $staging_dir ) as $protected_dir ) {
		if ( ! file_exists( $protected_dir . '/.htaccess' ) || ! file_exists( $protected_dir . '/index.php' ) ) {
			$needs_fs = true;
			break;
		}
	}

	if ( $needs_fs ) {
		$fs = svopt_get_filesystem();
		if ( ! $fs ) {
			return false;
		}

		$htaccess_body = "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n";
		$index_body    = "<?php\n// Silence is golden.\n";

		foreach ( array( $staging_root, $staging_dir ) as $protected_dir ) {
			$htaccess_file = $protected_dir . '/.htaccess';
			if ( ! file_exists( $htaccess_file ) ) {
				$fs->put_contents( $htaccess_file, $htaccess_body, FS_CHMOD_FILE );
			}

			$index_file = $protected_dir . '/index.php';
			if ( ! file_exists( $index_file ) ) {
				$fs->put_contents( $index_file, $index_body, FS_CHMOD_FILE );
			}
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
	if ( '' === $clean || preg_match( '#(^|/)\.\.(/|$)#', $clean ) || preg_match( '#^[a-zA-Z]:#', $clean ) || preg_match( '#(^|/)(sidecar-video-optimizer|\.svopt|\.svopt-remote-tmp)(/|$)#', $clean ) ) {
		return '';
	}

	$paths     = svopt_get_upload_paths();
	$real_base = realpath( $paths['basedir'] );
	if ( false === $real_base ) {
		return '';
	}

	$protected_prefixes = array(
		$real_base . DIRECTORY_SEPARATOR . 'sidecar-video-optimizer',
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
 * Compute a fast sampled content fingerprint for a local video file.
 *
 * Format: "<exact_filesize>:<sha256>". Files up to 192 KB are hashed in full; larger files
 * hash the first 64 KB, middle 64 KB, and last 64 KB concatenated so multi-GB uploads
 * fingerprint in ~1-2 ms without loading the file into memory.
 *
 * @param string $abs_path Absolute path to local video file.
 * @return string Fingerprint string or empty string on failure.
 */
function svopt_compute_video_fingerprint( $abs_path ) {
	if ( ! is_string( $abs_path ) || '' === $abs_path || ! is_file( $abs_path ) || ! is_readable( $abs_path ) ) {
		return '';
	}

	clearstatcache( true, $abs_path );
	$size = (int) wp_filesize( $abs_path );
	if ( $size <= 0 ) {
		return '';
	}

	$window = 65536;

	// Bounded sampled reads via fopen/fseek/fread; WP_Filesystem::get_contents() would load entire multi-GB videos into memory.
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
	$handle = fopen( $abs_path, 'rb' );
	if ( ! $handle ) {
		return '';
	}

	$read_exact = static function ( $fp, $length ) {
		$buf = '';
		while ( strlen( $buf ) < $length && ! feof( $fp ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$chunk = fread( $fp, $length - strlen( $buf ) );
			if ( false === $chunk || '' === $chunk ) {
				break;
			}
			$buf .= $chunk;
		}
		return $buf;
	};

	$sample_buf = '';
	$expected   = 0;

	if ( $size <= ( $window * 3 ) ) {
		$expected   = $size;
		$sample_buf = $read_exact( $handle, $size );
	} else {
		$expected   = $window * 3;
		$first      = $read_exact( $handle, $window );
		$mid_offset = (int) floor( ( $size - $window ) / 2 );
		$end_offset = $size - $window;

		if ( strlen( $first ) === $window && 0 === fseek( $handle, $mid_offset, SEEK_SET ) ) {
			$middle = $read_exact( $handle, $window );
			if ( strlen( $middle ) === $window && 0 === fseek( $handle, $end_offset, SEEK_SET ) ) {
				$last       = $read_exact( $handle, $window );
				$sample_buf = $first . $middle . $last;
			}
		}
	}

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	fclose( $handle );

	if ( $expected <= 0 || strlen( $sample_buf ) !== $expected ) {
		return '';
	}

	return $size . ':' . hash( 'sha256', $sample_buf );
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
	if ( '' === $paths['basedir'] || ! WP_Filesystem( false, $paths['basedir'], true ) ) {
		return null;
	}

	return $wp_filesystem instanceof WP_Filesystem_Base ? $wp_filesystem : null;
}

/**
 * Sanitize a reported plugin/worker version string (e.g. "3.1.0", "v3.1.0", "beta", "dev").
 *
 * @param mixed $raw Raw version string.
 * @return string
 */
function svopt_sanitize_version_string( $raw ) {
	$clean = trim( (string) $raw );
	if ( '' === $clean ) {
		return '';
	}
	$clean = preg_replace( '/[^a-zA-Z0-9._\-+]/', '', $clean );
	return substr( (string) $clean, 0, 32 );
}

/**
 * Extract the leading major.minor.patch semver tuple from a version string.
 *
 * @param string $raw Version string (e.g. "v3.1.0-beta").
 * @return string Semver string "X.Y.Z" or empty string when non-numeric (e.g. "dev"/"beta").
 */
function svopt_extract_semver( $raw ) {
	$clean = ltrim( trim( (string) $raw ), 'vV' );
	if ( preg_match( '/^(\d+\.\d+\.\d+)/', $clean, $matches ) ) {
		return $matches[1];
	}
	return '';
}

/**
 * Format a version label cleanly for human-readable status messages ("3.1.0" -> "v3.1.0", "beta" -> "beta").
 *
 * @param string $raw Sanitized version string.
 * @return string
 */
function svopt_format_version_label( $raw ) {
	$clean = trim( (string) $raw );
	if ( '' === $clean ) {
		return '';
	}
	if ( preg_match( '/^\d/', $clean ) ) {
		return 'v' . $clean;
	}
	return $clean;
}

/**
 * Evaluate bidirectional compatibility between the WordPress plugin and the connected Docker worker.
 *
 * Checks both directions so both WordPress Admin and Docker logs can warn no matter which side is outdated:
 * - worker_too_old: connected worker is older than the plugin's minimum required worker version.
 * - plugin_too_old: WordPress plugin is older than the worker's minimum required plugin version.
 *
 * @param string      $worker_version            Reported worker version (empty for pre-3.1 workers, or "dev"/"beta"/"X.Y.Z").
 * @param string      $worker_min_plugin_version Minimum plugin version required by the connected worker.
 * @param string|null $plugin_version            Optional plugin version override (defaults to SVOPT_VERSION).
 * @param string|null $min_worker_version        Optional minimum worker version override (defaults to SVOPT_MIN_WORKER_VERSION).
 * @return array<string, mixed>
 */
function svopt_evaluate_version_compatibility(
	$worker_version = '',
	$worker_min_plugin_version = '',
	$plugin_version = null,
	$min_worker_version = null
) {
	$plugin_ver     = svopt_sanitize_version_string( null !== $plugin_version ? $plugin_version : SVOPT_VERSION );
	$min_worker_ver = svopt_sanitize_version_string( null !== $min_worker_version ? $min_worker_version : SVOPT_MIN_WORKER_VERSION );
	$worker_ver     = svopt_sanitize_version_string( $worker_version );
	$worker_min_plg = svopt_sanitize_version_string( $worker_min_plugin_version );

	$result = array(
		'compatible'                => true,
		'mismatch'                  => '',
		'plugin_version'            => $plugin_ver,
		'min_worker_version'        => $min_worker_ver,
		'worker_version'            => $worker_ver,
		'worker_min_plugin_version' => $worker_min_plg,
		'message'                   => '',
	);

	$min_worker_sem = svopt_extract_semver( $min_worker_ver );
	$worker_lower   = strtolower( $worker_ver );
	$is_dev_worker  = in_array( $worker_lower, array( 'dev', 'beta' ), true );

	if ( '' !== $min_worker_sem && ! $is_dev_worker ) {
		// Pre-3.1 containers did not report worker_version; treat empty as 3.0.0 so existing
		// 3.0.x containers remain compatible until a breaking release raises SVOPT_MIN_WORKER_VERSION.
		$effective_worker_sem = '' !== $worker_ver ? svopt_extract_semver( $worker_ver ) : '3.0.0';
		if ( '' !== $effective_worker_sem && version_compare( $effective_worker_sem, $min_worker_sem, '<' ) ) {
			$result['compatible'] = false;
			$result['mismatch']   = 'worker_too_old';
			if ( '' !== $worker_ver ) {
				$result['message'] = sprintf(
					/* translators: 1: connected sidecar container version, 2: WordPress plugin version, 3: minimum required sidecar version */
					__( 'Version mismatch: Sidecar container %1$s is too old for plugin v%2$s (requires sidecar >= v%3$s). Update your Docker container image; video processing is paused.', 'sidecar-video-optimizer' ),
					svopt_format_version_label( $worker_ver ),
					$plugin_ver,
					$min_worker_sem
				);
			} else {
				$result['message'] = sprintf(
					/* translators: 1: WordPress plugin version, 2: minimum required sidecar version */
					__( 'Version mismatch: Connected sidecar container is too old for plugin v%1$s (requires sidecar >= v%2$s). Update your Docker container image; video processing is paused.', 'sidecar-video-optimizer' ),
					$plugin_ver,
					$min_worker_sem
				);
			}
			return $result;
		}
	}

	$plugin_sem     = svopt_extract_semver( $plugin_ver );
	$min_plugin_sem = svopt_extract_semver( $worker_min_plg );
	if ( '' !== $plugin_sem && '' !== $min_plugin_sem && version_compare( $plugin_sem, $min_plugin_sem, '<' ) ) {
		$result['compatible'] = false;
		$result['mismatch']   = 'plugin_too_old';
		$worker_label         = '' !== $worker_ver ? svopt_format_version_label( $worker_ver ) : __( '(unknown version)', 'sidecar-video-optimizer' );
		$result['message']    = sprintf(
			/* translators: 1: WordPress plugin version, 2: connected sidecar container version, 3: minimum required plugin version */
			__( 'Version mismatch: WordPress plugin v%1$s is too old for sidecar container %2$s (requires plugin >= v%3$s). Update the Sidecar Video Optimizer plugin in WordPress; video processing is paused.', 'sidecar-video-optimizer' ),
			$plugin_ver,
			$worker_label,
			$min_plugin_sem
		);
		return $result;
	}

	return $result;
}

/**
 * Plugin activation callback.
 */
function svopt_activate_plugin() {
	if ( false === get_option( SVOPT_OPTION_KEY, false ) ) {
		add_option( SVOPT_OPTION_KEY, svopt_get_default_settings() );
	}

	$job_queue = new SVOPT_Job_Queue();
	$job_queue->maybe_install_table();

	if ( ! wp_next_scheduled( SVOPT_CRON_HOOK ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', SVOPT_CRON_HOOK );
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
