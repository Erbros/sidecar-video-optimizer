<?php
/**
 * Remote worker REST API: HMAC-SHA256 authentication, lease management, streaming downloads, and chunked uploads.
 *
 * @package SidecarVideoOptimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SVOPT_Remote_API {

	const REST_NAMESPACE          = 'sidecar-video-optimizer/v1';
	const SECRET_OPTION           = 'svopt_remote_secret';
	const STAGING_KEY_OPTION      = 'svopt_staging_key';
	const STATUS_OPTION           = 'svopt_remote_worker_status';
	const MAX_CLOCK_SKEW_SEC      = 300;
	const DEFAULT_MAX_CHUNK_BYTES = 5242880; // 5 MB.
	const MAX_CHUNK_COUNT         = 4096;

	/**
	 * Job queue instance.
	 *
	 * @var SVOPT_Job_Queue
	 */
	private $job_queue;

	/**
	 * Metadata sync instance.
	 *
	 * @var SVOPT_Meta_Sync
	 */
	private $meta_sync;

	/**
	 * Constructor.
	 *
	 * @param SVOPT_Job_Queue $job_queue Job queue instance.
	 * @param SVOPT_Meta_Sync $meta_sync Metadata sync instance.
	 */
	public function __construct( SVOPT_Job_Queue $job_queue, SVOPT_Meta_Sync $meta_sync ) {
		$this->job_queue = $job_queue;
		$this->meta_sync = $meta_sync;
	}

	/**
	 * Register REST routes and binary download response hook.
	 */
	public function init() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'rest_pre_serve_request', array( $this, 'serve_binary_download' ), 10, 4 );
	}

	/**
	 * Return the configured 256-bit shared HMAC secret.
	 *
	 * @return string
	 */
	public static function get_secret() {
		$secret = get_option( self::SECRET_OPTION, '' );
		return is_string( $secret ) ? trim( $secret ) : '';
	}

	/**
	 * Ensure a 256-bit shared HMAC secret exists, generating one if unset.
	 *
	 * @return string
	 */
	public static function ensure_secret() {
		$existing = self::get_secret();
		if ( '' !== $existing ) {
			return $existing;
		}

		return self::regenerate_secret();
	}

	/**
	 * Generate and persist a new 256-bit hex shared secret (non-autoloaded).
	 *
	 * @return string
	 */
	public static function regenerate_secret() {
		try {
			$secret = bin2hex( random_bytes( 32 ) );
		} catch ( Exception $e ) {
			$entropy = wp_generate_password( 64, true, true ) . '|' . uniqid( '', true ) . '|' . microtime( true );
			$secret  = hash( 'sha256', $entropy );
		}

		update_option( self::SECRET_OPTION, $secret, false );
		return $secret;
	}

	/**
	 * Register remote worker REST endpoints.
	 */
	public function register_routes() {
		register_rest_route(
			self::REST_NAMESPACE,
			'/worker/heartbeat',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_heartbeat' ),
				'permission_callback' => array( $this, 'verify_worker_request' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/worker/claim',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_claim' ),
				'permission_callback' => array( $this, 'verify_worker_request' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/worker/jobs/(?P<id>\d+)/download',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'handle_download' ),
				'permission_callback' => array( $this, 'verify_worker_request' ),
				'args'                => $this->get_job_id_args(),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/worker/jobs/(?P<id>\d+)/heartbeat',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_job_heartbeat' ),
				'permission_callback' => array( $this, 'verify_worker_request' ),
				'args'                => $this->get_job_id_args(),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/worker/jobs/(?P<id>\d+)/chunk',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_chunk' ),
				'permission_callback' => array( $this, 'verify_worker_request' ),
				'args'                => $this->get_job_id_args(),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/worker/jobs/(?P<id>\d+)/complete',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_complete' ),
				'permission_callback' => array( $this, 'verify_worker_request' ),
				'args'                => $this->get_job_id_args(),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/worker/jobs/(?P<id>\d+)/fail',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_fail' ),
				'permission_callback' => array( $this, 'verify_worker_request' ),
				'args'                => $this->get_job_id_args(),
			)
		);
	}

	/**
	 * Common REST route argument validation for job IDs.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function get_job_id_args() {
		return array(
			'id' => array(
				'required'          => true,
				'validate_callback' => function ( $param ) {
					return is_numeric( $param ) && (int) $param > 0;
				},
				'sanitize_callback' => 'absint',
			),
		);
	}

	/**
	 * Authenticate incoming worker requests using replay-safe HMAC-SHA256 + timestamp + nonce.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return bool|WP_Error
	 */
	public function verify_worker_request( WP_REST_Request $request ) {
		$secret = self::get_secret();
		if ( '' === $secret ) {
			return new WP_Error(
				'svopt_missing_secret',
				__( 'Worker shared secret is not configured.', 'sidecar-video-optimizer' ),
				array( 'status' => 503 )
			);
		}

		$ts_raw         = trim( (string) $request->get_header( 'x_svopt_timestamp' ) );
		$nonce          = trim( (string) $request->get_header( 'x_svopt_nonce' ) );
		$content_sha256 = strtolower( trim( (string) $request->get_header( 'x_svopt_content_sha256' ) ) );
		$signature      = strtolower( trim( (string) $request->get_header( 'x_svopt_signature' ) ) );

		if ( '' === $ts_raw || ! ctype_digit( $ts_raw ) ) {
			return new WP_Error( 'svopt_invalid_timestamp', __( 'Missing or invalid timestamp header.', 'sidecar-video-optimizer' ), array( 'status' => 401 ) );
		}

		$timestamp = (int) $ts_raw;
		if ( abs( time() - $timestamp ) > self::MAX_CLOCK_SKEW_SEC ) {
			return new WP_Error( 'svopt_expired_timestamp', __( 'Worker timestamp outside allowed clock skew.', 'sidecar-video-optimizer' ), array( 'status' => 401 ) );
		}

		if ( strlen( $nonce ) < 16 || strlen( $nonce ) > 128 ) {
			return new WP_Error( 'svopt_invalid_nonce', __( 'Missing or invalid nonce header.', 'sidecar-video-optimizer' ), array( 'status' => 401 ) );
		}

		if ( ! preg_match( '/^[a-f0-9]{64}$/', $content_sha256 ) || ! preg_match( '/^[a-f0-9]{64}$/', $signature ) ) {
			return new WP_Error( 'svopt_invalid_signature_format', __( 'Invalid SHA-256 or HMAC signature header.', 'sidecar-video-optimizer' ), array( 'status' => 401 ) );
		}

		$canonical = strtoupper( (string) $request->get_method() ) . "\n"
			. (string) $request->get_route() . "\n"
			. $ts_raw . "\n"
			. $nonce . "\n"
			. $content_sha256;

		$expected_sig = hash_hmac( 'sha256', $canonical, $secret );
		if ( ! hash_equals( $expected_sig, $signature ) ) {
			return new WP_Error( 'svopt_invalid_signature', __( 'Invalid HMAC signature.', 'sidecar-video-optimizer' ), array( 'status' => 401 ) );
		}

		$body      = (string) $request->get_body();
		$body_hash = hash( 'sha256', $body );
		if ( ! hash_equals( $body_hash, $content_sha256 ) ) {
			return new WP_Error( 'svopt_body_hash_mismatch', __( 'Request payload SHA-256 mismatch.', 'sidecar-video-optimizer' ), array( 'status' => 401 ) );
		}

		$reserved = $this->job_queue->reserve_nonce( $nonce, self::MAX_CLOCK_SKEW_SEC * 2 );
		if ( is_wp_error( $reserved ) ) {
			return $reserved;
		}
		if ( true !== $reserved ) {
			return new WP_Error( 'svopt_replayed_nonce', __( 'Request nonce already used.', 'sidecar-video-optimizer' ), array( 'status' => 401 ) );
		}

		return true;
	}

	/**
	 * Extract sanitized worker ID from request header or body.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return string
	 */
	private function get_worker_id( WP_REST_Request $request ) {
		$header_id = trim( (string) $request->get_header( 'x_svopt_worker_id' ) );
		if ( '' !== $header_id ) {
			return substr( sanitize_text_field( $header_id ), 0, 128 );
		}

		$params = $request->get_json_params();
		if ( is_array( $params ) && ! empty( $params['worker_id'] ) ) {
			return substr( sanitize_text_field( (string) $params['worker_id'] ), 0, 128 );
		}

		return 'remote-worker';
	}

	/**
	 * Determine maximum safe upload chunk size below PHP's upload/post limits.
	 *
	 * @return int
	 */
	public function get_max_chunk_bytes() {
		$upload_max = wp_convert_hr_to_bytes( (string) ini_get( 'upload_max_filesize' ) );
		$post_max   = wp_convert_hr_to_bytes( (string) ini_get( 'post_max_size' ) );

		$limits = array_filter(
			array( $upload_max, $post_max ),
			function ( $val ) {
				return is_numeric( $val ) && (int) $val > 0;
			}
		);

		$chunk_cap = self::DEFAULT_MAX_CHUNK_BYTES;
		if ( ! empty( $limits ) ) {
			$php_min   = (int) min( $limits );
			$safe_cap  = (int) floor( $php_min * 0.75 );
			$chunk_cap = min( $chunk_cap, $safe_cap );
		}

		return max( 524288, min( self::DEFAULT_MAX_CHUNK_BYTES, $chunk_cap ) );
	}

	/**
	 * Build encoding settings payload for remote workers.
	 *
	 * @return array<string, mixed>
	 */
	public function get_worker_settings_payload() {
		$settings = svopt_get_settings();

		return array(
			'enabled'                 => ! empty( $settings['enabled'] ),
			'max_width'               => (int) ( $settings['max_width'] ?? 1920 ),
			'max_height'              => (int) ( $settings['max_height'] ?? 1080 ),
			'max_bitrate'             => (int) ( $settings['max_bitrate'] ?? 6000000 ),
			'transcode_max_bitrate'   => (int) ( $settings['transcode_max_bitrate'] ?? 6000000 ),
			'crf'                     => (int) ( $settings['crf'] ?? 23 ),
			'vaapi_qp'                => (int) ( $settings['vaapi_qp'] ?? 24 ),
			'prefer_vaapi'            => ! empty( $settings['prefer_vaapi'] ),
			'audio_bitrate'           => (string) ( $settings['audio_bitrate'] ?? '128k' ),
			'max_fps'                 => (int) ( $settings['max_fps'] ?? 0 ),
			'encode_preset'           => (string) ( $settings['encode_preset'] ?? 'balanced' ),
			'remove_audio'            => ! empty( $settings['remove_audio'] ),
			'allowed_extensions'      => svopt_get_enabled_video_extensions( $settings ),
			'generate_poster'         => ! empty( $settings['generate_poster'] ),
			'poster_position_percent' => (int) ( $settings['poster_position_percent'] ?? 25 ),
		);
	}

	/**
	 * Persist live remote worker status snapshot in a non-autoloaded option.
	 *
	 * @param array<string, mixed> $fields Status fields to merge.
	 */
	private function update_remote_status( array $fields ) {
		$existing = get_option( self::STATUS_OPTION, array() );
		if ( ! is_array( $existing ) ) {
			$existing = array();
		}

		$merged               = array_merge( $existing, $fields );
		$merged['updated_at'] = time();

		update_option( self::STATUS_OPTION, $merged, false );
	}

	/**
	 * Build a stable, non-sensitive identifier for this WordPress installation so multi-site
	 * sidecar containers can detect duplicate connections pointing at the same site via different URLs.
	 *
	 * @return string 16-character hex identifier (or empty string if secret not configured).
	 */
	public static function get_site_id() {
		global $wpdb;

		$secret = self::get_secret();
		if ( '' === $secret ) {
			return '';
		}

		$home   = function_exists( 'home_url' ) ? untrailingslashit( (string) home_url() ) : '';
		$prefix = ( isset( $wpdb ) && is_object( $wpdb ) && isset( $wpdb->prefix ) ) ? (string) $wpdb->prefix : '';

		return substr( hash_hmac( 'sha256', 'svopt-site-id-v4|' . $home . '|' . $prefix, $secret ), 0, 16 );
	}

	/**
	 * Build a clean domain label from WordPress's configured Site Address (home_url) for sidecar logs.
	 *
	 * @return string Sanitized host[:port][/path] label, or empty string if unavailable.
	 */
	public static function get_site_domain_label() {
		if ( ! function_exists( 'home_url' ) || ! function_exists( 'wp_parse_url' ) ) {
			return '';
		}

		$home   = (string) home_url();
		$parsed = wp_parse_url( $home );
		if ( ! is_array( $parsed ) || empty( $parsed['host'] ) ) {
			return '';
		}

		$label = strtolower( (string) $parsed['host'] );
		if ( ! empty( $parsed['port'] ) ) {
			$port = (int) $parsed['port'];
			if ( 80 !== $port && 443 !== $port && $port > 0 ) {
				$label .= ':' . $port;
			}
		}

		if ( ! empty( $parsed['path'] ) ) {
			$path = trim( (string) $parsed['path'], '/' );
			if ( '' !== $path ) {
				$label .= '/' . $path;
			}
		}

		$clean = (string) preg_replace( '/[^a-zA-Z0-9._:\/-]/', '', $label );
		return substr( trim( $clean, '/' ), 0, 80 );
	}

	/**
	 * Compute SHA-256 of the first max_bytes of a local file so Local Mode sidecars can verify
	 * they mounted the exact uploads directory belonging to this WordPress installation.
	 *
	 * @param string $abs_path  Absolute path to the file.
	 * @param int    $max_bytes Number of leading bytes to hash (default 4096).
	 * @return string Lowercase hex SHA-256 digest or empty string on error.
	 */
	private static function compute_file_head_sha256( $abs_path, $max_bytes = 4096 ) {
		if ( '' === $abs_path || ! is_readable( $abs_path ) ) {
			return '';
		}

		// Bounded 4 KB header read for local mount verification; WP_Filesystem::get_contents() would load entire multi-GB videos.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $abs_path, 'rb' );
		if ( ! $handle ) {
			return '';
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		$head = fread( $handle, max( 1, (int) $max_bytes ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );

		if ( ! is_string( $head ) ) {
			return '';
		}

		return hash( 'sha256', $head );
	}

	/**
	 * Resolve the active transfer mode ('local' or 'remote') for a given job ID.
	 *
	 * @param int $job_id Job ID.
	 * @return string 'local' or 'remote'.
	 */
	private function get_effective_job_mode( $job_id = 0 ) {
		$status = get_option( self::STATUS_OPTION, array() );
		if ( is_array( $status ) ) {
			if ( $job_id > 0 && isset( $status['job_modes'][ (int) $job_id ] ) ) {
				$job_mode = sanitize_key( (string) $status['job_modes'][ (int) $job_id ] );
				if ( in_array( $job_mode, array( 'local', 'remote' ), true ) ) {
					return $job_mode;
				}
			}
			if ( isset( $status['mode'] ) ) {
				$mode = sanitize_key( (string) $status['mode'] );
				if ( in_array( $mode, array( 'local', 'remote' ), true ) ) {
					return $mode;
				}
			}
		}

		return 'remote';
	}

	/**
	 * Remove a finished job's mode entry from the persisted job_modes map.
	 *
	 * @param int $job_id Finished job ID.
	 * @return array<int, string>
	 */
	private function pop_job_mode_map( $job_id ) {
		$status    = get_option( self::STATUS_OPTION, array() );
		$job_modes = ( is_array( $status ) && isset( $status['job_modes'] ) && is_array( $status['job_modes'] ) )
			? $status['job_modes']
			: array();
		unset( $job_modes[ (int) $job_id ] );
		return $job_modes;
	}

	/**
	 * Handle worker heartbeat and return current site settings, identity, and pending count.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response
	 */
	public function handle_heartbeat( WP_REST_Request $request ) {
		$params             = $request->get_json_params();
		$params             = is_array( $params ) ? $params : array();
		$settings           = svopt_get_settings();
		$worker_id          = $this->get_worker_id( $request );
		$uploads_mounted    = ( array_key_exists( 'uploads_mounted', $params ) && null !== $params['uploads_mounted'] )
			? (bool) $params['uploads_mounted']
			: null;
		$raw_mode           = isset( $params['mode'] ) ? sanitize_key( (string) $params['mode'] ) : '';
		$mode               = in_array( $raw_mode, array( 'local', 'remote' ), true )
			? $raw_mode
			: ( true === $uploads_mounted ? 'local' : 'remote' );
		$worker_uploads_dir = isset( $params['uploads_dir'] ) ? sanitize_text_field( (string) $params['uploads_dir'] ) : '';
		$raw_state          = isset( $params['state'] ) ? sanitize_key( (string) $params['state'] ) : 'idle';
		if ( empty( $settings['enabled'] ) && 'processing' !== $raw_state ) {
			$raw_state = 'paused';
		}

		$worker_version     = isset( $params['worker_version'] ) ? svopt_sanitize_version_string( $params['worker_version'] ) : '';
		$min_plugin_version = isset( $params['min_plugin_version'] ) ? svopt_sanitize_version_string( $params['min_plugin_version'] ) : '';
		$compat             = svopt_evaluate_version_compatibility( $worker_version, $min_plugin_version );

		$update = array(
			'mode'                      => $mode,
			'state'                     => $raw_state,
			'worker_id'                 => $worker_id,
			'worker_version'            => $worker_version,
			'worker_min_plugin_version' => $min_plugin_version,
			'version_compatible'        => (bool) $compat['compatible'],
			'version_mismatch'          => (string) $compat['mismatch'],
			'uploads_mounted'           => $uploads_mounted,
			'worker_uploads_dir'        => $worker_uploads_dir,
			'vaapi_available'           => ! empty( $params['vaapi_available'] ),
			'vaapi_vendor'              => isset( $params['vaapi_vendor'] ) ? sanitize_key( (string) $params['vaapi_vendor'] ) : '',
			'nvenc_available'           => ! empty( $params['nvenc_available'] ),
			'hw_accel_label'            => isset( $params['hw_accel_label'] ) ? sanitize_text_field( (string) $params['hw_accel_label'] ) : '',
			'vaapi_device'              => isset( $params['vaapi_device'] ) ? sanitize_text_field( (string) $params['vaapi_device'] ) : '',
			'cpu_cores'                 => isset( $params['cpu_cores'] ) ? sanitize_text_field( (string) $params['cpu_cores'] ) : '',
			'started_at'                => isset( $params['started_at'] ) ? (int) $params['started_at'] : (int) ( $params['worker_started_at'] ?? 0 ),
			'current_file'              => isset( $params['current_file'] ) ? sanitize_text_field( (string) $params['current_file'] ) : '',
			'current_codec'             => isset( $params['current_codec'] ) ? sanitize_text_field( (string) $params['current_codec'] ) : '',
		);

		if ( array_key_exists( 'last_error', $params ) ) {
			$update['last_error'] = sanitize_text_field( (string) $params['last_error'] );
		}

		$this->update_remote_status( $update );

		return rest_ensure_response(
			array(
				'ok'                 => true,
				'mode'               => $mode,
				'site_id'            => self::get_site_id(),
				'site_domain'        => self::get_site_domain_label(),
				'enabled'            => ! empty( $settings['enabled'] ),
				'pending_jobs'       => $this->job_queue->get_pending_count(),
				'max_chunk_bytes'    => $this->get_max_chunk_bytes(),
				'plugin_version'     => SVOPT_VERSION,
				'min_worker_version' => SVOPT_MIN_WORKER_VERSION,
				'version_compatible' => (bool) $compat['compatible'],
				'version_mismatch'   => (string) $compat['mismatch'],
				'settings'           => $this->get_worker_settings_payload(),
			)
		);
	}

	/**
	 * Atomically claim the next pending job for the calling worker.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_claim( WP_REST_Request $request ) {
		$settings    = svopt_get_settings();
		$params      = $request->get_json_params();
		$params      = is_array( $params ) ? $params : array();
		$status_opt  = get_option( self::STATUS_OPTION, array() );
		$status_opt  = is_array( $status_opt ) ? $status_opt : array();
		$raw_mode    = ! empty( $params['mode'] ) ? sanitize_key( (string) $params['mode'] ) : '';
		$mode        = in_array( $raw_mode, array( 'local', 'remote' ), true )
			? $raw_mode
			: ( isset( $status_opt['mode'] ) && 'local' === $status_opt['mode'] ? 'local' : 'remote' );

		$worker_id            = $this->get_worker_id( $request );
		$claim_worker_version = array_key_exists( 'worker_version', $params )
			? svopt_sanitize_version_string( $params['worker_version'] )
			: ( isset( $status_opt['worker_version'] ) ? svopt_sanitize_version_string( $status_opt['worker_version'] ) : '' );
		$claim_min_plugin_ver = array_key_exists( 'min_plugin_version', $params )
			? svopt_sanitize_version_string( $params['min_plugin_version'] )
			: ( isset( $status_opt['worker_min_plugin_version'] ) ? svopt_sanitize_version_string( $status_opt['worker_min_plugin_version'] ) : '' );
		$claim_compat         = svopt_evaluate_version_compatibility( $claim_worker_version, $claim_min_plugin_ver );
		if ( empty( $claim_compat['compatible'] ) ) {
			return new WP_Error(
				'svopt_version_mismatch',
				(string) $claim_compat['message'],
				array(
					'status'             => 426,
					'version_mismatch'   => (string) $claim_compat['mismatch'],
					'plugin_version'     => SVOPT_VERSION,
					'min_worker_version' => SVOPT_MIN_WORKER_VERSION,
				)
			);
		}

		if ( 'local' === $mode && array_key_exists( 'uploads_mounted', $status_opt ) && false === $status_opt['uploads_mounted'] ) {
			return new WP_Error(
				'svopt_uploads_not_mounted',
				__( 'Local uploads directory is not mounted inside the sidecar container.', 'sidecar-video-optimizer' ),
				array( 'status' => 409 )
			);
		}

		$chunk_cap = $this->get_max_chunk_bytes();
		$cfg       = $this->get_worker_settings_payload();

		if ( empty( $settings['enabled'] ) ) {
			$this->update_remote_status(
				array(
					'mode'          => $mode,
					'state'         => 'paused',
					'worker_id'     => $worker_id,
					'current_file'  => '',
					'current_codec' => '',
				)
			);

			return rest_ensure_response(
				array(
					'job'             => null,
					'mode'            => $mode,
					'enabled'         => false,
					'max_chunk_bytes' => $chunk_cap,
					'settings'        => $cfg,
				)
			);
		}

		$job = null;

		for ( $attempt = 0; $attempt < 5; $attempt++ ) {
			$candidate = $this->job_queue->claim_next_job( $worker_id );
			if ( ! $candidate ) {
				break;
			}

			$rel_path = ltrim( str_replace( '\\', '/', (string) $candidate['rel_path'] ), '/' );
			$abs_path = svopt_resolve_upload_path( $rel_path, true );

			if ( '' === $rel_path || '' === $abs_path ) {
				$this->job_queue->fail_job( (int) $candidate['id'], $worker_id, 'Source file missing or invalid on WordPress server.' );
				continue;
			}

			clearstatcache( true, $abs_path );
			$filesize = (int) wp_filesize( $abs_path );
			if ( $filesize <= 0 ) {
				$this->job_queue->fail_job( (int) $candidate['id'], $worker_id, 'Source file is empty on WordPress server.' );
				continue;
			}

			$already_optimized = false;
			$skip_reason       = '';
			$width             = 0;
			$height            = 0;
			$duration          = 0.0;

			// Only short-circuit in Remote Mode (to save WAN transfer). In Local Mode the
			// sidecar probes the file directly on disk via ffprobe for exact stream bitrates.
			if ( 'remote' === $mode ) {
				$precheck          = SVOPT_Upload_Handler::evaluate_remote_precheck( $abs_path, $settings );
				$mp4_meta          = is_array( $precheck['meta'] ) ? $precheck['meta'] : array();
				$already_optimized = ! empty( $precheck['skip'] );
				$skip_reason       = $already_optimized ? (string) ( $precheck['reason'] ?? '' ) : '';
				$width             = (int) ( $mp4_meta['width'] ?? 0 );
				$height            = (int) ( $mp4_meta['height'] ?? 0 );
				$duration          = (float) ( $mp4_meta['duration'] ?? 0.0 );
			}

			if ( $already_optimized && ( $width <= 0 || $height <= 0 || $duration <= 0.0 ) ) {
				$att_meta = wp_get_attachment_metadata( (int) $candidate['attachment_id'] );
				if ( ! is_array( $att_meta ) || empty( $att_meta['length'] ) ) {
					if ( ! function_exists( 'wp_read_video_metadata' ) ) {
						require_once ABSPATH . 'wp-admin/includes/media.php';
					}
					$read_meta = wp_read_video_metadata( $abs_path );
					if ( is_array( $read_meta ) ) {
						$att_meta = is_array( $att_meta ) ? array_merge( $att_meta, $read_meta ) : $read_meta;
					}
				}
				if ( is_array( $att_meta ) ) {
					$width    = $width > 0 ? $width : (int) ( $att_meta['width'] ?? 0 );
					$height   = $height > 0 ? $height : (int) ( $att_meta['height'] ?? 0 );
					$duration = $duration > 0.0 ? $duration : (float) ( $att_meta['length'] ?? 0 );
				}
			}

			$cand_att_id         = (int) $candidate['attachment_id'];
			$existing_thumb_id   = $cand_att_id > 0 ? (int) get_post_thumbnail_id( $cand_att_id ) : 0;
			$has_existing_poster = ( $existing_thumb_id > 0 && 'attachment' === get_post_type( $existing_thumb_id ) );
			$job_cfg             = $cfg;
			if ( $has_existing_poster ) {
				$job_cfg['generate_poster'] = false;
			}

			$job = array(
				'id'                  => (int) $candidate['id'],
				'attachment_id'       => $cand_att_id,
				'rel_path'            => $rel_path,
				'filename'            => basename( $rel_path ),
				'filesize'            => $filesize,
				'source_head_sha256'  => ( 'local' === $mode ) ? self::compute_file_head_sha256( $abs_path, 4096 ) : '',
				'already_optimized'   => $already_optimized,
				'skip_reason'         => $skip_reason,
				'has_existing_poster' => $has_existing_poster,
				'width'               => $width,
				'height'              => $height,
				'duration'            => $duration,
				'download_route'      => '/' . self::REST_NAMESPACE . '/worker/jobs/' . (int) $candidate['id'] . '/download',
				'max_chunk_bytes'     => $chunk_cap,
				'settings'            => $job_cfg,
			);
			break;
		}

		if ( $job ) {
			$job_modes                     = isset( $status_opt['job_modes'] ) && is_array( $status_opt['job_modes'] ) ? $status_opt['job_modes'] : array();
			$job_modes[ (int) $job['id'] ] = $mode;
			if ( count( $job_modes ) > 32 ) {
				$job_modes = array_slice( $job_modes, -32, null, true );
			}
			$this->update_remote_status(
				array(
					'mode'          => $mode,
					'job_modes'     => $job_modes,
					'state'         => 'processing',
					'worker_id'     => $worker_id,
					'current_file'  => $job['rel_path'],
					'current_codec' => '',
				)
			);
		} else {
			$this->update_remote_status(
				array(
					'mode'          => $mode,
					'state'         => 'idle',
					'worker_id'     => $worker_id,
					'current_file'  => '',
					'current_codec' => '',
				)
			);
		}

		return rest_ensure_response(
			array(
				'job'             => $job,
				'mode'            => $mode,
				'enabled'         => true,
				'max_chunk_bytes' => $chunk_cap,
				'settings'        => $cfg,
			)
		);
	}

	/**
	 * Prepare authenticated raw binary download (with HTTP Range support) for a claimed job in Remote Mode.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_download( WP_REST_Request $request ) {
		$job_id = (int) $request['id'];
		if ( 'remote' !== $this->get_effective_job_mode( $job_id ) ) {
			return new WP_Error(
				'svopt_local_mode_no_transfer',
				__( 'Video download endpoint is disabled in Local Mode; read files directly from the mounted uploads directory.', 'sidecar-video-optimizer' ),
				array( 'status' => 403 )
			);
		}

		$worker_id = $this->get_worker_id( $request );
		$job       = $this->job_queue->get_claimed_job( $job_id, $worker_id );

		if ( ! $job ) {
			return new WP_Error(
				'svopt_job_not_claimed',
				__( 'Job is not currently claimed by this worker.', 'sidecar-video-optimizer' ),
				array( 'status' => 404 )
			);
		}

		$attachment_id = (int) ( $job['attachment_id'] ?? 0 );
		$att_mime      = $attachment_id > 0 ? (string) get_post_mime_type( $attachment_id ) : '';
		if ( '' !== $att_mime && 0 !== strpos( $att_mime, 'video/' ) ) {
			return new WP_Error(
				'svopt_invalid_attachment_mime',
				__( 'Queued attachment is not a video.', 'sidecar-video-optimizer' ),
				array( 'status' => 403 )
			);
		}

		$rel_path = ltrim( str_replace( '\\', '/', (string) $job['rel_path'] ), '/' );
		$abs_path = svopt_resolve_upload_path( $rel_path, true );

		if ( '' === $abs_path || ! is_readable( $abs_path ) ) {
			return new WP_Error(
				'svopt_source_missing',
				__( 'Source video file not found.', 'sidecar-video-optimizer' ),
				array( 'status' => 404 )
			);
		}

		clearstatcache( true, $abs_path );
		$size     = (int) wp_filesize( $abs_path );
		$start    = 0;
		$end      = max( 0, $size - 1 );
		$is_range = false;

		$range_header = trim( (string) $request->get_header( 'range' ) );
		if ( $size > 0 && '' !== $range_header && preg_match( '/^bytes=(\d*)-(\d*)$/i', $range_header, $m ) ) {
			if ( '' !== $m[1] && '' !== $m[2] ) {
				$start = (int) $m[1];
				$end   = (int) $m[2];
			} elseif ( '' !== $m[1] ) {
				$start = (int) $m[1];
				$end   = $size - 1;
			} elseif ( '' !== $m[2] ) {
				$suffix = (int) $m[2];
				$start  = max( 0, $size - $suffix );
				$end    = $size - 1;
			}

			if ( $start < $size && $end >= $size ) {
				$end = $size - 1;
			}

			if ( $start >= $size || $start > $end ) {
				return new WP_Error(
					'svopt_range_not_satisfiable',
					__( 'Requested byte range is out of bounds.', 'sidecar-video-optimizer' ),
					array( 'status' => 416 )
				);
			}

			$is_range = true;
		}

		return rest_ensure_response(
			array(
				'_svopt_binary_download' => true,
				'file'                   => $abs_path,
				'start'                  => $start,
				'end'                    => $end,
				'total'                  => $size,
				'is_range'               => $is_range,
			)
		);
	}

	/**
	 * Stream raw video bytes directly on rest_pre_serve_request so WordPress does not JSON-encode binary output.
	 *
	 * @param bool            $served  Whether the request has already been served.
	 * @param WP_REST_Response $result Result object.
	 * @param WP_REST_Request $request Request object.
	 * @param WP_REST_Server  $server  Server instance.
	 * @return bool
	 */
	public function serve_binary_download( $served, $result, $request, $server ) {
		if ( $served || ! ( $result instanceof WP_REST_Response ) ) {
			return $served;
		}

		$data = $result->get_data();
		if ( ! is_array( $data ) || empty( $data['_svopt_binary_download'] ) || empty( $data['file'] ) ) {
			return $served;
		}

		if ( ! ( $request instanceof WP_REST_Request ) ) {
			return $served;
		}

		$route = (string) $request->get_route();
		if ( 1 !== preg_match( '#^/' . preg_quote( self::REST_NAMESPACE, '#' ) . '/worker/jobs/\d+/download$#', $route ) ) {
			return $served;
		}

		$paths       = svopt_get_upload_paths();
		$real_base   = realpath( $paths['basedir'] );
		$real_file   = realpath( (string) $data['file'] );
		$slug_dir    = false !== $real_base ? $real_base . DIRECTORY_SEPARATOR . 'sidecar-video-optimizer' : '';
		$svopt_dir   = false !== $real_base ? $real_base . DIRECTORY_SEPARATOR . '.svopt' : '';
		$remote_dir  = false !== $real_base ? $real_base . DIRECTORY_SEPARATOR . '.svopt-remote-tmp' : '';
		$in_uploads  = ( false !== $real_base && false !== $real_file && 0 === strpos( $real_file, $real_base . DIRECTORY_SEPARATOR ) );
		$is_internal = (
			false !== $real_file &&
			(
				$real_file === $slug_dir ||
				0 === strpos( $real_file, $slug_dir . DIRECTORY_SEPARATOR ) ||
				$real_file === $svopt_dir ||
				0 === strpos( $real_file, $svopt_dir . DIRECTORY_SEPARATOR ) ||
				$real_file === $remote_dir ||
				0 === strpos( $real_file, $remote_dir . DIRECTORY_SEPARATOR )
			)
		);

		if ( ! $in_uploads || $is_internal || ! is_readable( $real_file ) ) {
			status_header( 404 );
			return true;
		}

		$file     = $real_file;
		$start    = (int) ( $data['start'] ?? 0 );
		$end      = (int) ( $data['end'] ?? 0 );
		$total    = (int) ( $data['total'] ?? 0 );
		$is_range = ! empty( $data['is_range'] );

		// Binary file streaming via low-level chunked reads; WP_Filesystem::get_contents() would load entire videos into PHP memory.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $file, 'rb' );
		if ( ! $handle ) {
			status_header( 500 );
			return true;
		}

		$length = $total > 0 ? ( $end - $start + 1 ) : 0;

		if ( function_exists( 'nocache_headers' ) ) {
			nocache_headers();
		}

		status_header( $is_range ? 206 : 200 );
		header( 'Content-Type: application/octet-stream' );
		header( 'Accept-Ranges: bytes' );
		header( 'Content-Length: ' . $length );
		if ( $is_range ) {
			header( 'Content-Range: bytes ' . $start . '-' . $end . '/' . $total );
		}

		if ( $start > 0 ) {
			fseek( $handle, $start );
		}

		$remaining = $length;
		while ( $remaining > 0 && ! feof( $handle ) ) {
			if ( connection_aborted() ) {
				break;
			}
			$chunk_size = (int) min( 65536, $remaining );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$buffer = fread( $handle, $chunk_size );
			if ( false === $buffer || '' === $buffer ) {
				break;
			}
			// Raw binary bytes for video file download stream; escaping functions would corrupt MP4 bytes.
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo $buffer;
			$remaining -= strlen( $buffer );
			if ( ob_get_level() > 0 ) {
				ob_flush();
			}
			flush();
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );
		return true;
	}

	/**
	 * Extend job lease and update live dashboard processing state.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_job_heartbeat( WP_REST_Request $request ) {
		$job_id    = (int) $request['id'];
		$worker_id = $this->get_worker_id( $request );
		$job       = $this->job_queue->get_claimed_job( $job_id, $worker_id );

		if ( ! $job ) {
			return new WP_Error(
				'svopt_job_not_claimed',
				__( 'Job is not currently claimed by this worker.', 'sidecar-video-optimizer' ),
				array( 'status' => 404 )
			);
		}

		$extended = $this->job_queue->extend_lease( $job_id, $worker_id );
		$params   = $request->get_json_params();
		$params   = is_array( $params ) ? $params : array();

		$this->update_remote_status(
			array(
				'state'           => 'processing',
				'worker_id'       => $worker_id,
				'vaapi_available' => ! empty( $params['vaapi_available'] ),
				'vaapi_vendor'    => isset( $params['vaapi_vendor'] ) ? sanitize_key( (string) $params['vaapi_vendor'] ) : '',
				'nvenc_available' => ! empty( $params['nvenc_available'] ),
				'hw_accel_label'  => isset( $params['hw_accel_label'] ) ? sanitize_text_field( (string) $params['hw_accel_label'] ) : '',
				'current_file'    => ! empty( $params['current_file'] ) ? sanitize_text_field( (string) $params['current_file'] ) : (string) $job['rel_path'],
				'current_codec'   => isset( $params['current_codec'] ) ? sanitize_text_field( (string) $params['current_codec'] ) : '',
			)
		);

		return rest_ensure_response(
			array(
				'ok'             => true,
				'lease_extended' => $extended,
			)
		);
	}

	/**
	 * Receive and store a binary video upload chunk inside temporary staging directory (Remote Mode only).
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_chunk( WP_REST_Request $request ) {
		$job_id = (int) $request['id'];
		if ( 'remote' !== $this->get_effective_job_mode( $job_id ) ) {
			return new WP_Error(
				'svopt_local_mode_no_transfer',
				__( 'Chunk upload endpoint is disabled in Local Mode; write files directly to the mounted uploads directory.', 'sidecar-video-optimizer' ),
				array( 'status' => 403 )
			);
		}

		$worker_id = $this->get_worker_id( $request );
		$job       = $this->job_queue->get_claimed_job( $job_id, $worker_id );

		if ( ! $job ) {
			return new WP_Error(
				'svopt_job_not_claimed',
				__( 'Job is not currently claimed by this worker.', 'sidecar-video-optimizer' ),
				array( 'status' => 404 )
			);
		}

		$idx_raw   = trim( (string) $request->get_header( 'x_svopt_chunk_index' ) );
		$total_raw = trim( (string) $request->get_header( 'x_svopt_chunk_total' ) );

		if ( '' === $idx_raw || ! ctype_digit( $idx_raw ) || '' === $total_raw || ! ctype_digit( $total_raw ) ) {
			return new WP_Error( 'svopt_invalid_chunk_headers', __( 'Missing chunk index/total headers.', 'sidecar-video-optimizer' ), array( 'status' => 400 ) );
		}

		$chunk_index = (int) $idx_raw;
		$chunk_total = (int) $total_raw;
		if ( $chunk_total < 1 || $chunk_total > self::MAX_CHUNK_COUNT || $chunk_index < 0 || $chunk_index >= $chunk_total ) {
			return new WP_Error( 'svopt_invalid_chunk_bounds', __( 'Chunk index out of range.', 'sidecar-video-optimizer' ), array( 'status' => 400 ) );
		}

		$body = (string) $request->get_body();
		if ( strlen( $body ) > self::DEFAULT_MAX_CHUNK_BYTES ) {
			return new WP_Error( 'svopt_chunk_too_large', __( 'Chunk exceeds maximum allowed size.', 'sidecar-video-optimizer' ), array( 'status' => 413 ) );
		}

		$chunk_sha_hdr = strtolower( trim( (string) $request->get_header( 'x_svopt_chunk_sha256' ) ) );
		if ( '' !== $chunk_sha_hdr && ! hash_equals( hash( 'sha256', $body ), $chunk_sha_hdr ) ) {
			return new WP_Error( 'svopt_chunk_sha_mismatch', __( 'Chunk SHA-256 verification failed.', 'sidecar-video-optimizer' ), array( 'status' => 400 ) );
		}

		$fs = svopt_get_filesystem();
		if ( ! $fs ) {
			return new WP_Error( 'svopt_fs_unavailable', __( 'WordPress filesystem unavailable.', 'sidecar-video-optimizer' ), array( 'status' => 500 ) );
		}

		$stage_dir = $this->ensure_stage_dir( $fs, $job );
		if ( '' === $stage_dir ) {
			return new WP_Error( 'svopt_stage_dir_error', __( 'Could not create staging directory.', 'sidecar-video-optimizer' ), array( 'status' => 500 ) );
		}

		$chunk_file = $this->get_chunk_file_path( $stage_dir, $job, $chunk_index );
		if ( ! $fs->put_contents( $chunk_file, $body, FS_CHMOD_FILE ) ) {
			return new WP_Error( 'svopt_chunk_write_error', __( 'Failed writing chunk to disk.', 'sidecar-video-optimizer' ), array( 'status' => 500 ) );
		}

		$this->job_queue->extend_lease( $job_id, $worker_id );

		return rest_ensure_response(
			array(
				'ok'          => true,
				'chunk_index' => $chunk_index,
				'bytes'       => strlen( $body ),
			)
		);
	}

	/**
	 * Finalize job: verify local in-place files (Local Mode) or assemble chunked MP4 (Remote Mode),
	 * validate poster image, and synchronize WordPress metadata.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_complete( WP_REST_Request $request ) {
		$job_id    = (int) $request['id'];
		$worker_id = $this->get_worker_id( $request );
		$job       = $this->job_queue->get_claimed_job( $job_id, $worker_id );

		if ( ! $job ) {
			return new WP_Error(
				'svopt_job_not_claimed',
				__( 'Job is not currently claimed by this worker.', 'sidecar-video-optimizer' ),
				array( 'status' => 404 )
			);
		}

		$params = $request->get_json_params();
		if ( ! is_array( $params ) ) {
			return new WP_Error( 'svopt_invalid_json', __( 'Invalid completion payload.', 'sidecar-video-optimizer' ), array( 'status' => 400 ) );
		}

		$is_local        = ( 'local' === $this->get_effective_job_mode( $job_id ) );
		$local_files_req = ! empty( $params['local_files'] );

		if ( $is_local && ! $local_files_req ) {
			return new WP_Error(
				'svopt_local_files_required',
				__( 'This job was claimed in Local Mode; worker must complete it with local_files enabled.', 'sidecar-video-optimizer' ),
				array( 'status' => 400 )
			);
		}
		if ( ! $is_local && $local_files_req ) {
			return new WP_Error(
				'svopt_mode_mismatch',
				__( 'This job was claimed in Remote Mode; local_files completion is not permitted.', 'sidecar-video-optimizer' ),
				array( 'status' => 400 )
			);
		}

		$paths           = svopt_get_upload_paths();
		$source_rel_path = ltrim( str_replace( '\\', '/', (string) $job['rel_path'] ), '/' );
		$source_dir_rel  = dirname( $source_rel_path );
		$source_dir_rel  = ( '.' === $source_dir_rel || '' === $source_dir_rel ) ? '' : trim( $source_dir_rel, '/' );

		$status = isset( $params['status'] ) ? sanitize_key( (string) $params['status'] ) : 'transcoded';
		$status = ( 'fast_path' === $status ) ? 'fast_path' : 'transcoded';

		$att_id              = (int) ( $job['attachment_id'] ?? 0 );
		$existing_thumb_id   = $att_id > 0 ? (int) get_post_thumbnail_id( $att_id ) : 0;
		$has_existing_poster = ( $existing_thumb_id > 0 && 'attachment' === get_post_type( $existing_thumb_id ) );
		$poster_rel_path     = '';

		if ( $is_local ) {
			if ( 'transcoded' === $status ) {
				$source_info = pathinfo( $source_rel_path );
				$source_ext  = isset( $source_info['extension'] ) ? strtolower( $source_info['extension'] ) : '';
				if ( 'mp4' === $source_ext ) {
					$expected_target_rel = $source_rel_path;
				} else {
					$desired_mp4         = ( isset( $source_info['filename'] ) ? $source_info['filename'] : 'video' ) . '.mp4';
					$expected_target_rel = '' !== $source_dir_rel ? ( $source_dir_rel . '/' . $desired_mp4 ) : $desired_mp4;
				}
			} else {
				$expected_target_rel = $source_rel_path;
			}

			if ( ! empty( $params['target_rel_path'] ) ) {
				$req_target_rel = ltrim( str_replace( '\\', '/', (string) $params['target_rel_path'] ), '/' );
				if ( $req_target_rel !== $expected_target_rel ) {
					return new WP_Error( 'svopt_invalid_target_path', __( 'Target video path does not match expected upload location.', 'sidecar-video-optimizer' ), array( 'status' => 400 ) );
				}
			}

			$target_rel_path = $expected_target_rel;
			$target_abs_path = svopt_resolve_upload_path( $target_rel_path, true );
			if ( '' === $target_abs_path ) {
				return new WP_Error( 'svopt_source_missing', __( 'Expected local video file not found in uploads directory.', 'sidecar-video-optimizer' ), array( 'status' => 404 ) );
			}

			if ( 'transcoded' === $status ) {
				$video_sha256 = strtolower( trim( (string) ( $params['video_sha256'] ?? '' ) ) );
				if ( ! preg_match( '/^[a-f0-9]{64}$/', $video_sha256 ) ) {
					return new WP_Error( 'svopt_invalid_video_manifest', __( 'Invalid video SHA-256 digest.', 'sidecar-video-optimizer' ), array( 'status' => 400 ) );
				}

				$actual_sha256 = strtolower( (string) hash_file( 'sha256', $target_abs_path ) );
				if ( '' === $actual_sha256 || ! hash_equals( $video_sha256, $actual_sha256 ) ) {
					return new WP_Error( 'svopt_video_hash_mismatch', __( 'Local video file SHA-256 mismatch.', 'sidecar-video-optimizer' ), array( 'status' => 400 ) );
				}

				$mp4_info = SVOPT_Upload_Handler::inspect_mp4_metadata( $target_abs_path );
				if ( empty( $mp4_info['valid_mp4'] ) ) {
					return new WP_Error( 'svopt_invalid_mp4', __( 'Local transcoded video is not a valid MP4 container.', 'sidecar-video-optimizer' ), array( 'status' => 400 ) );
				}
			}

			if ( ! $has_existing_poster && ! empty( $params['poster_rel_path'] ) ) {
				$target_info         = pathinfo( $target_rel_path );
				$expected_poster_rel = ( '' !== $source_dir_rel ? ( $source_dir_rel . '/' ) : '' )
					. ( isset( $target_info['filename'] ) ? $target_info['filename'] : 'video' ) . '-poster.jpg';
				$req_poster_rel      = ltrim( str_replace( '\\', '/', (string) $params['poster_rel_path'] ), '/' );

				if ( $req_poster_rel !== $expected_poster_rel ) {
					return new WP_Error( 'svopt_invalid_poster_path', __( 'Poster path does not match expected upload location.', 'sidecar-video-optimizer' ), array( 'status' => 400 ) );
				}

				$poster_abs_path = svopt_resolve_upload_path( $expected_poster_rel, true );
				if ( '' === $poster_abs_path ) {
					return new WP_Error( 'svopt_poster_missing', __( 'Local poster file not found in uploads directory.', 'sidecar-video-optimizer' ), array( 'status' => 404 ) );
				}

				if ( ! $this->is_valid_jpeg_file( $poster_abs_path ) ) {
					return new WP_Error( 'svopt_invalid_poster_image', __( 'Local poster file is not a valid JPEG image.', 'sidecar-video-optimizer' ), array( 'status' => 400 ) );
				}

				$poster_rel_path = $expected_poster_rel;
			}
		} else {
			$fs = svopt_get_filesystem();
			if ( ! $fs ) {
				return new WP_Error( 'svopt_fs_unavailable', __( 'WordPress filesystem unavailable.', 'sidecar-video-optimizer' ), array( 'status' => 500 ) );
			}

			$stage_dir = $this->get_stage_dir_path( $job );

			if ( 'transcoded' === $status ) {
				$source_info    = pathinfo( $source_rel_path );
				$desired_mp4    = ( isset( $source_info['filename'] ) ? $source_info['filename'] : 'video' ) . '.mp4';
				$source_ext     = isset( $source_info['extension'] ) ? strtolower( $source_info['extension'] ) : '';
				$target_dir_abs = '' !== $source_dir_rel ? $paths['basedir'] . '/' . $source_dir_rel : $paths['basedir'];

				if ( 'mp4' === $source_ext ) {
					$target_rel_path = $source_rel_path;
				} else {
					$desired_rel = '' !== $source_dir_rel ? ( $source_dir_rel . '/' . $desired_mp4 ) : $desired_mp4;
					if ( ! file_exists( trailingslashit( $target_dir_abs ) . $desired_mp4 ) ) {
						$target_rel_path = $desired_rel;
					} else {
						$unique_mp4      = wp_unique_filename( $target_dir_abs, $desired_mp4 );
						$target_rel_path = '' !== $source_dir_rel ? ( $source_dir_rel . '/' . $unique_mp4 ) : $unique_mp4;
					}
				}
			} else {
				$target_rel_path = $source_rel_path;
			}

			$target_abs_path = svopt_resolve_upload_path( $target_rel_path, false );
			if ( '' === $target_abs_path ) {
				return new WP_Error( 'svopt_invalid_target_path', __( 'Invalid target video path.', 'sidecar-video-optimizer' ), array( 'status' => 400 ) );
			}

			if ( 'transcoded' === $status ) {
				$chunk_total  = isset( $params['chunk_total'] ) ? (int) $params['chunk_total'] : 0;
				$video_sha256 = strtolower( trim( (string) ( $params['video_sha256'] ?? '' ) ) );

				if ( $chunk_total < 1 || $chunk_total > self::MAX_CHUNK_COUNT || ! preg_match( '/^[a-f0-9]{64}$/', $video_sha256 ) ) {
					return new WP_Error( 'svopt_invalid_video_manifest', __( 'Invalid video chunk total or SHA-256.', 'sidecar-video-optimizer' ), array( 'status' => 400 ) );
				}

				$assembled = $this->assemble_and_verify_chunks( $stage_dir, $job, $chunk_total, $video_sha256 );
				if ( is_wp_error( $assembled ) ) {
					return $assembled;
				}

				$mp4_info = SVOPT_Upload_Handler::inspect_mp4_metadata( $assembled );
				if ( empty( $mp4_info['valid_mp4'] ) ) {
					wp_delete_file( $assembled );
					return new WP_Error( 'svopt_invalid_mp4', __( 'Assembled video is not a valid MP4 container.', 'sidecar-video-optimizer' ), array( 'status' => 400 ) );
				}

				wp_mkdir_p( dirname( $target_abs_path ) );
				if ( ! $fs->move( $assembled, $target_abs_path, true ) ) {
					wp_delete_file( $assembled );
					return new WP_Error( 'svopt_move_failed', __( 'Failed placing assembled video file.', 'sidecar-video-optimizer' ), array( 'status' => 500 ) );
				}
			} elseif ( ! file_exists( $target_abs_path ) ) {
				return new WP_Error( 'svopt_source_missing', __( 'Fast-path source file no longer exists.', 'sidecar-video-optimizer' ), array( 'status' => 404 ) );
			}

			if ( ! $has_existing_poster && ! empty( $params['poster_base64'] ) ) {
				$poster_raw = base64_decode( (string) $params['poster_base64'], true );
				$poster_sha = strtolower( trim( (string) ( $params['poster_sha256'] ?? '' ) ) );

				if ( false === $poster_raw || strlen( $poster_raw ) > self::DEFAULT_MAX_CHUNK_BYTES ) {
					return new WP_Error( 'svopt_invalid_poster', __( 'Invalid poster image payload.', 'sidecar-video-optimizer' ), array( 'status' => 400 ) );
				}
				if ( '' !== $poster_sha && ! hash_equals( hash( 'sha256', $poster_raw ), $poster_sha ) ) {
					return new WP_Error( 'svopt_poster_hash_mismatch', __( 'Poster SHA-256 mismatch.', 'sidecar-video-optimizer' ), array( 'status' => 400 ) );
				}
				$is_valid_jpeg = ( strlen( $poster_raw ) >= 3 && "\xFF\xD8\xFF" === substr( $poster_raw, 0, 3 ) );
				if ( $is_valid_jpeg && function_exists( 'getimagesizefromstring' ) ) {
					$img_info      = getimagesizefromstring( $poster_raw );
					$is_valid_jpeg = ( is_array( $img_info ) && isset( $img_info[2] ) && IMAGETYPE_JPEG === (int) $img_info[2] && (int) $img_info[0] > 0 && (int) $img_info[1] > 0 );
				}
				if ( ! $is_valid_jpeg ) {
					return new WP_Error( 'svopt_invalid_poster_image', __( 'Poster payload is not a valid JPEG image.', 'sidecar-video-optimizer' ), array( 'status' => 400 ) );
				}

				$target_info     = pathinfo( $target_rel_path );
				$poster_filename = ( isset( $target_info['filename'] ) ? $target_info['filename'] : 'video' ) . '-poster.jpg';
				$poster_rel_path = '' !== $source_dir_rel ? ( $source_dir_rel . '/' . $poster_filename ) : $poster_filename;
				$poster_abs_path = svopt_resolve_upload_path( $poster_rel_path, false );

				if ( '' === $poster_abs_path || ! $fs->put_contents( $poster_abs_path, $poster_raw, FS_CHMOD_FILE ) ) {
					$poster_rel_path = '';
				}
			}

			if ( '' !== $stage_dir && is_dir( $stage_dir ) ) {
				$fs->rmdir( $stage_dir, true );
			}
		}

		clearstatcache( true, $target_abs_path );
		$final_size = file_exists( $target_abs_path ) ? (int) wp_filesize( $target_abs_path ) : 0;

		$sync_payload = array(
			'attachment_id'   => $att_id,
			'rel_path'        => $target_rel_path,
			'source_rel_path' => $source_rel_path,
			'poster_rel_path' => $poster_rel_path,
			'status'          => $status,
			'codec'           => isset( $params['codec'] ) ? sanitize_text_field( (string) $params['codec'] ) : 'h264',
			'source_codec'    => isset( $params['source_codec'] ) ? sanitize_text_field( (string) $params['source_codec'] ) : '',
			'size'            => $final_size,
			'width'           => isset( $params['width'] ) ? (int) $params['width'] : 0,
			'height'          => isset( $params['height'] ) ? (int) $params['height'] : 0,
			'duration'        => isset( $params['duration'] ) ? (float) $params['duration'] : 0,
			'original_size'   => isset( $params['original_size'] ) ? (int) $params['original_size'] : 0,
		);

		$synced = $this->meta_sync->sync_single_job( $sync_payload );
		if ( ! $synced ) {
			$this->job_queue->fail_job( $job_id, $worker_id, 'Attachment metadata sync returned false.' );
			return new WP_Error( 'svopt_sync_failed', __( 'Failed synchronizing attachment metadata.', 'sidecar-video-optimizer' ), array( 'status' => 500 ) );
		}

		$this->job_queue->complete_job( $job_id, $worker_id );
		$this->job_queue->complete_sibling_pending_jobs( $job_id, $target_rel_path, $source_rel_path );

		$this->update_remote_status(
			array(
				'job_modes'             => $this->pop_job_mode_map( $job_id ),
				'state'                 => 'idle',
				'worker_id'             => $worker_id,
				'current_file'          => '',
				'current_codec'         => '',
				'last_completed_file'   => $target_rel_path,
				'last_completed_status' => $status,
				'last_completed_at'     => time(),
				'last_error'            => '',
			)
		);

		update_option(
			SVOPT_Meta_Sync::LAST_SYNC_OPTION,
			array(
				'timestamp' => gmdate( 'Y-m-d H:i:s' ),
				'processed' => 1,
				'retried'   => 0,
				'dropped'   => 0,
			),
			false
		);

		return rest_ensure_response(
			array(
				'ok'       => true,
				'synced'   => true,
				'rel_path' => $target_rel_path,
			)
		);
	}

	/**
	 * Record worker failure for a claimed job and trigger retry if attempts remain.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_fail( WP_REST_Request $request ) {
		$job_id    = (int) $request['id'];
		$worker_id = $this->get_worker_id( $request );
		$job       = $this->job_queue->get_claimed_job( $job_id, $worker_id );

		if ( ! $job ) {
			return new WP_Error(
				'svopt_job_not_claimed',
				__( 'Job is not currently claimed by this worker.', 'sidecar-video-optimizer' ),
				array( 'status' => 404 )
			);
		}

		$params   = $request->get_json_params();
		$params   = is_array( $params ) ? $params : array();
		$error    = isset( $params['error'] ) ? sanitize_text_field( (string) $params['error'] ) : __( 'Sidecar transcode failed.', 'sidecar-video-optimizer' );
		$job_mode = $this->get_effective_job_mode( $job_id );

		if ( 'remote' === $job_mode ) {
			$stage_dir = $this->get_stage_dir_path( $job );
			$fs        = svopt_get_filesystem();
			if ( $fs && '' !== $stage_dir && is_dir( $stage_dir ) ) {
				$fs->rmdir( $stage_dir, true );
			}
		}

		$this->job_queue->fail_job( $job_id, $worker_id, $error );
		$this->update_remote_status(
			array(
				'job_modes'     => $this->pop_job_mode_map( $job_id ),
				'state'         => 'idle',
				'worker_id'     => $worker_id,
				'current_file'  => '',
				'current_codec' => '',
				'last_error'    => $error,
			)
		);

		return rest_ensure_response( array( 'ok' => true ) );
	}

	/**
	 * Verify that an existing local file is a valid JPEG image via magic bytes and image header check.
	 *
	 * @param string $file_path Absolute path to local poster file.
	 * @return bool
	 */
	private function is_valid_jpeg_file( $file_path ) {
		if ( '' === $file_path || ! is_readable( $file_path ) ) {
			return false;
		}

		// Bounded 3-byte magic check avoids loading large files into memory if an unexpected file is present.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $file_path, 'rb' );
		if ( ! $handle ) {
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		$magic = fread( $handle, 3 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );

		if ( "\xFF\xD8\xFF" !== $magic ) {
			return false;
		}

		if ( function_exists( 'getimagesize' ) ) {
			$img_info = getimagesize( $file_path );
			return is_array( $img_info )
				&& isset( $img_info[2] )
				&& IMAGETYPE_JPEG === (int) $img_info[2]
				&& (int) $img_info[0] > 0
				&& (int) $img_info[1] > 0;
		}

		return true;
	}

	/**
	 * Return the site-internal 256-bit key used solely to derive unguessable staging directory and chunk names.
	 *
	 * @return string
	 */
	private function get_staging_key() {
		$key = get_option( self::STAGING_KEY_OPTION, '' );
		if ( is_string( $key ) && '' !== trim( $key ) ) {
			return trim( $key );
		}

		try {
			$key = bin2hex( random_bytes( 32 ) );
		} catch ( Exception $e ) {
			$key = hash( 'sha256', wp_generate_password( 64, true, true ) . '|' . uniqid( '', true ) . '|' . microtime( true ) );
		}

		update_option( self::STAGING_KEY_OPTION, $key, false );
		return $key;
	}

	/**
	 * Compute an unguessable 128-bit per-job staging directory path under uploads/sidecar-video-optimizer/staging.
	 *
	 * @param array<string, mixed> $job Claimed job row.
	 * @return string
	 */
	private function get_stage_dir_path( array $job ) {
		$paths = svopt_get_upload_paths();
		if ( empty( $paths['remote_tmp_dir'] ) ) {
			return '';
		}

		$context = 'stage-dir|'
			. (int) ( $job['id'] ?? 0 ) . '|'
			. (string) ( $job['worker_id'] ?? '' ) . '|'
			. (int) ( $job['attempts'] ?? 0 );
		$token   = substr( hash_hmac( 'sha256', $context, $this->get_staging_key() ), 0, 32 );

		return $paths['remote_tmp_dir'] . '/job-' . $token;
	}

	/**
	 * Compute an unguessable temporary chunk file path inside the job's staging directory.
	 *
	 * @param string               $stage_dir   Staging directory path.
	 * @param array<string, mixed> $job         Claimed job row.
	 * @param int                  $chunk_index Zero-based chunk index.
	 * @return string
	 */
	private function get_chunk_file_path( $stage_dir, array $job, $chunk_index ) {
		$context = 'chunk|'
			. (int) ( $job['id'] ?? 0 ) . '|'
			. (int) ( $job['attempts'] ?? 0 ) . '|'
			. (int) $chunk_index;
		$token   = substr( hash_hmac( 'sha256', $context, $this->get_staging_key() ), 0, 24 );

		return $stage_dir . '/c-' . $token . '.tmp';
	}

	/**
	 * Ensure the unguessable staging directory for remote chunks exists with direct access blocked.
	 *
	 * @param WP_Filesystem_Base   $fs  Filesystem instance.
	 * @param array<string, mixed> $job Claimed job row.
	 * @return string Staging directory path or empty string on failure.
	 */
	private function ensure_stage_dir( WP_Filesystem_Base $fs, array $job ) {
		if ( ! svopt_ensure_staging_dir() ) {
			return '';
		}

		$paths    = svopt_get_upload_paths();
		$base_tmp = $paths['remote_tmp_dir'];
		$job_dir  = $this->get_stage_dir_path( $job );

		if ( '' === $base_tmp || '' === $job_dir || ! wp_mkdir_p( $job_dir ) ) {
			return '';
		}

		$htaccess_rules = "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n";
		$index_content  = "<?php\n// Silence is golden.\n";

		foreach ( array( $base_tmp, $job_dir ) as $protected_dir ) {
			$htaccess = $protected_dir . '/.htaccess';
			if ( ! file_exists( $htaccess ) ) {
				$fs->put_contents( $htaccess, $htaccess_rules, FS_CHMOD_FILE );
			}

			$index_php = $protected_dir . '/index.php';
			if ( ! file_exists( $index_php ) ) {
				$fs->put_contents( $index_php, $index_content, FS_CHMOD_FILE );
			}
		}

		return $job_dir;
	}

	/**
	 * Concatenate uploaded binary chunks sequentially into an unguessable temp file and verify full-file SHA-256.
	 *
	 * @param string               $stage_dir    Staging directory holding temporary chunk files.
	 * @param array<string, mixed> $job          Claimed job row.
	 * @param int                  $chunk_total  Expected number of chunks.
	 * @param string               $video_sha256 Expected lowercase hex SHA-256 digest.
	 * @return string|WP_Error Assembled file path or WP_Error.
	 */
	private function assemble_and_verify_chunks( $stage_dir, array $job, $chunk_total, $video_sha256 ) {
		try {
			$assembled_token = bin2hex( random_bytes( 16 ) );
		} catch ( Exception $e ) {
			$assembled_token = substr( hash( 'sha256', wp_generate_password( 32, true, true ) . '|' . uniqid( '', true ) ), 0, 32 );
		}
		$assembled = $stage_dir . '/a-' . $assembled_token . '.tmp';

		// Streaming binary chunks sequentially avoids loading multi-hundred-MB videos into PHP memory.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$out = fopen( $assembled, 'wb' );
		if ( ! $out ) {
			return new WP_Error( 'svopt_assemble_open_failed', __( 'Could not open assembled output file.', 'sidecar-video-optimizer' ), array( 'status' => 500 ) );
		}

		for ( $i = 0; $i < $chunk_total; $i++ ) {
			$chunk_path = $this->get_chunk_file_path( $stage_dir, $job, $i );
			if ( ! file_exists( $chunk_path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $out );
				wp_delete_file( $assembled );
				return new WP_Error(
					'svopt_missing_chunk',
					sprintf(
						/* translators: %d: missing chunk index */
						__( 'Missing uploaded video chunk #%d.', 'sidecar-video-optimizer' ),
						$i
					),
					array( 'status' => 400 )
				);
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			$in = fopen( $chunk_path, 'rb' );
			if ( ! $in ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $out );
				wp_delete_file( $assembled );
				return new WP_Error( 'svopt_chunk_read_failed', __( 'Failed reading uploaded chunk.', 'sidecar-video-optimizer' ), array( 'status' => 500 ) );
			}

			while ( ! feof( $in ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				$buf = fread( $in, 65536 );
				if ( false === $buf || '' === $buf ) {
					break;
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				$written = fwrite( $out, $buf );
				if ( false === $written || strlen( $buf ) !== $written ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $in );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $out );
					wp_delete_file( $assembled );
					return new WP_Error( 'svopt_assemble_write_failed', __( 'Failed writing assembled video file.', 'sidecar-video-optimizer' ), array( 'status' => 500 ) );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $in );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $out );

		$actual_sha = strtolower( (string) hash_file( 'sha256', $assembled ) );
		if ( ! hash_equals( $video_sha256, $actual_sha ) ) {
			wp_delete_file( $assembled );
			return new WP_Error( 'svopt_video_sha_mismatch', __( 'Assembled video SHA-256 verification failed.', 'sidecar-video-optimizer' ), array( 'status' => 400 ) );
		}

		return $assembled;
	}
}
