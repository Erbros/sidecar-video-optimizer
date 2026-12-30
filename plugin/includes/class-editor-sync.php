<?php
/**
 * Gutenberg editor live sync: REST status endpoint and block editor assets.
 *
 * @package SidecarVideoOptimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SVOPT_Editor_Sync {

	const REST_NAMESPACE = 'sidecar-video-optimizer/v1';

	/**
	 * Meta sync instance.
	 *
	 * @var SVOPT_Meta_Sync
	 */
	private $meta_sync;

	/**
	 * Constructor.
	 *
	 * @param SVOPT_Meta_Sync $meta_sync Meta sync instance.
	 */
	public function __construct( SVOPT_Meta_Sync $meta_sync ) {
		$this->meta_sync = $meta_sync;
	}

	/**
	 * Register REST API routes and block editor asset hooks.
	 */
	public function init() {
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_editor_scripts' ) );
		add_action( 'enqueue_block_assets', array( $this, 'enqueue_editor_canvas_styles' ) );
	}

	/**
	 * Register the attachment optimization status and admin dashboard REST endpoints.
	 */
	public function register_rest_routes() {
		register_rest_route(
			self::REST_NAMESPACE,
			'/status/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_video_status' ),
				'permission_callback' => function () {
					return current_user_can( 'edit_posts' );
				},
				'args'                => array(
					'id' => array(
						'required'          => true,
						'validate_callback' => function ( $param ) {
							return is_numeric( $param ) && (int) $param > 0;
						},
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/dashboard',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_dashboard_status' ),
				'permission_callback' => function () {
					return current_user_can( 'manage_options' );
				},
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/activity',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_activity_list' ),
				'permission_callback' => function () {
					return current_user_can( 'manage_options' );
				},
				'args'                => array(
					'limit'  => array(
						'default'           => 50,
						'sanitize_callback' => 'absint',
						'validate_callback' => function ( $param ) {
							return is_numeric( $param ) && (int) $param >= 1 && (int) $param <= 200;
						},
					),
					'offset' => array(
						'default'           => 0,
						'sanitize_callback' => 'absint',
						'validate_callback' => function ( $param ) {
							return is_numeric( $param ) && (int) $param >= 0;
						},
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/optimize/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'optimize_single_video' ),
				'permission_callback' => function () {
					return current_user_can( 'manage_options' );
				},
				'args'                => array(
					'id'            => array(
						'required'          => true,
						'validate_callback' => function ( $param ) {
							return is_numeric( $param ) && (int) $param > 0;
						},
						'sanitize_callback' => 'absint',
					),
					'force_recheck' => array(
						'default'           => false,
						'sanitize_callback' => 'rest_sanitize_boolean',
					),
				),
			)
		);
	}

	/**
	 * Return live dashboard metrics for the Settings page.
	 *
	 * @return WP_REST_Response
	 */
	public function get_dashboard_status() {
		$sidecar = $this->meta_sync->get_sidecar_status();
		$stats   = $this->meta_sync->get_library_stats();
		$paths   = svopt_get_upload_paths();

		$last_sync = get_option( SVOPT_Meta_Sync::LAST_SYNC_OPTION, array() );

		if ( is_array( $last_sync ) && ! empty( $last_sync['timestamp'] ) ) {
			$ts           = strtotime( (string) $last_sync['timestamp'] . ' UTC' );
			$formatted_ts = $ts
				? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts )
				: (string) $last_sync['timestamp'] . ' UTC';
			$processed    = (int) ( $last_sync['processed'] ?? 0 );
			$retried      = (int) ( $last_sync['retried'] ?? 0 );
			if ( $retried > 0 ) {
				$last_sync_text = sprintf(
					/* translators: 1: local date/time, 2: synced video count, 3: retried count */
					__( '%1$s (%2$d synced, %3$d retried)', 'sidecar-video-optimizer' ),
					$formatted_ts,
					$processed,
					$retried
				);
			} else {
				$last_sync_text = sprintf(
					/* translators: 1: local date/time, 2: synced video count */
					__( '%1$s (%2$d synced)', 'sidecar-video-optimizer' ),
					$formatted_ts,
					$processed
				);
			}
		} else {
			$last_sync_text = __( 'No videos synced yet', 'sidecar-video-optimizer' );
		}

		$recent = isset( $stats['recent_videos'] ) && is_array( $stats['recent_videos'] )
			? $this->meta_sync->format_activity_items( $stats['recent_videos'] )
			: array();
		unset( $stats['recent_videos'] );

		$net_saved                      = (int) $stats['total_saved_bytes'];
		$stats['total_orig_formatted']  = size_format( (int) $stats['total_orig_bytes'], 1 );
		$stats['total_opt_formatted']   = size_format( (int) $stats['total_opt_bytes'], 1 );
		$stats['total_saved_formatted'] = $net_saved < 0
			? '+' . size_format( abs( $net_saved ), 1 )
			: size_format( $net_saved, 1 );

		$mode = (string) ( $sidecar['mode'] ?? '' );

		return rest_ensure_response(
			array(
				'sidecar'       => $sidecar,
				'stats'         => $stats,
				'recent_videos' => $recent,
				'system'        => array(
					'mode'             => $mode,
					'uploads_dir'      => $paths['basedir'],
					'uploads_writable' => wp_is_writable( $paths['basedir'] ),
					'last_sync_text'   => $last_sync_text,
				),
			)
		);
	}

	/**
	 * Return paginated optimization activity across all Media Library video attachments.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response
	 */
	public function get_activity_list( WP_REST_Request $request ) {
		$limit  = max( 1, min( 200, (int) ( $request->get_param( 'limit' ) ?? 50 ) ) );
		$offset = max( 0, (int) ( $request->get_param( 'offset' ) ?? 0 ) );

		$activity          = $this->meta_sync->get_activity_videos( $limit, $offset );
		$activity['items'] = $this->meta_sync->format_activity_items( $activity['items'] );

		return rest_ensure_response( $activity );
	}

	/**
	 * Queue a single video attachment for optimization or force re-check.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function optimize_single_video( WP_REST_Request $request ) {
		$attachment_id = (int) $request['id'];
		$force_recheck = (bool) $request->get_param( 'force_recheck' );

		$result = $this->meta_sync->queue_single_attachment( $attachment_id, $force_recheck );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return rest_ensure_response( $result );
	}

	/**
	 * Return true when optimization is enabled and a compatible sidecar container is online and ready.
	 *
	 * @param array<string, mixed>|null $settings Optional preloaded plugin settings.
	 * @return bool
	 */
	private function is_sidecar_ready( $settings = null ) {
		if ( ! is_array( $settings ) ) {
			$settings = svopt_get_settings();
		}
		if ( empty( $settings['enabled'] ) ) {
			return false;
		}

		$sidecar = $this->meta_sync->get_sidecar_status();

		return (
			! empty( $sidecar['online'] ) &&
			! empty( $sidecar['version_compatible'] ) &&
			empty( $sidecar['uploads_missing'] )
		);
	}

	/**
	 * Flush any newly finished sidecar jobs and return current optimization status for a video attachment.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_video_status( WP_REST_Request $request ) {
		$attachment_id = (int) $request['id'];
		$post          = get_post( $attachment_id );

		if ( ! $post || 'attachment' !== $post->post_type || 0 !== strpos( (string) $post->post_mime_type, 'video/' ) ) {
			return new WP_Error(
				'svopt_invalid_attachment',
				__( 'Video attachment not found.', 'sidecar-video-optimizer' ),
				array( 'status' => 404 )
			);
		}

		if ( ! current_user_can( 'read_post', $attachment_id ) ) {
			return new WP_Error(
				'svopt_forbidden',
				__( 'You do not have permission to view this video status.', 'sidecar-video-optimizer' ),
				array( 'status' => 403 )
			);
		}

		if ( $post->post_parent > 0 ) {
			$parent_status = get_post_status( $post->post_parent );
			if ( ! in_array( $parent_status, array( 'publish', 'inherit' ), true ) && ! current_user_can( 'read_post', $post->post_parent ) ) {
				return new WP_Error(
					'svopt_forbidden',
					__( 'You do not have permission to view this video status.', 'sidecar-video-optimizer' ),
					array( 'status' => 403 )
				);
			}
		}

		$raw_status     = (string) get_post_meta( $attachment_id, '_svopt_opt_status', true );
		$ver            = (string) get_post_meta( $attachment_id, '_svopt_opt_ver', true );
		$queued_at      = (int) get_post_meta( $attachment_id, '_svopt_opt_queued_at', true );
		$elapsed        = $queued_at > 0 ? max( 0, time() - $queued_at ) : 0;
		$settings       = svopt_get_settings();
		$sidecar_online = $this->is_sidecar_ready( $settings );
		$latest_job     = null;

		if ( '' !== $ver ) {
			if ( 'deduplicated' === $raw_status ) {
				$state = 'deduplicated';
			} elseif ( 'fast_path' === $raw_status ) {
				$state = 'fast_path';
			} else {
				$state = 'transcoded';
			}
		} elseif ( 'pending' === $raw_status ) {
			$latest_job = $this->meta_sync->get_latest_job_for_attachment( $attachment_id );
			$job_status = is_array( $latest_job ) && isset( $latest_job['status'] ) ? (string) $latest_job['status'] : '';

			if ( 'failed' === $job_status ) {
				$state = 'failed';
			} elseif ( 'pending' === $job_status ) {
				$state = 'pending';
			} elseif ( 'claimed' === $job_status ) {
				$lease_raw     = isset( $latest_job['lease_expires_at'] ) ? (string) $latest_job['lease_expires_at'] : '';
				$lease_ts      = '' !== $lease_raw ? (int) strtotime( $lease_raw . ' UTC' ) : 0;
				$lease_expired = ( $lease_ts > 0 && $lease_ts < time() );
				$state         = ( $lease_expired && ! $sidecar_online ) ? 'stale' : 'pending';
			} else {
				$state = ( ! $sidecar_online && $elapsed >= 300 ) ? 'stale' : 'pending';
			}
		} elseif ( 'failed' === $raw_status ) {
			$state = 'failed';
		} else {
			$state = 'idle';
		}

		$src        = $this->meta_sync->get_versioned_video_url( $attachment_id );
		$poster_id  = (int) get_post_thumbnail_id( $attachment_id );
		$poster_url = $poster_id > 0 ? (string) wp_get_attachment_url( $poster_id ) : '';
		$last_error = '';
		if ( 'failed' === $state ) {
			$last_error = sanitize_text_field( (string) get_post_meta( $attachment_id, '_svopt_last_error', true ) );
			if ( '' === $last_error && is_array( $latest_job ) && ! empty( $latest_job['last_error'] ) ) {
				$last_error = sanitize_text_field( (string) $latest_job['last_error'] );
			}
		}

		return rest_ensure_response(
			array(
				'id'                  => $attachment_id,
				'status'              => $state,
				'version'             => $ver,
				'src'                 => $src,
				'poster'              => $poster_url,
				'poster_id'           => $poster_id,
				'auto_featured_image' => ! empty( $settings['auto_featured_image'] ),
				'sidecar_online'      => $sidecar_online,
				'elapsed'             => $elapsed,
				'last_error'          => $last_error,
			)
		);
	}

	/**
	 * Enqueue Gutenberg block editor script for live core/video synchronization.
	 */
	public function enqueue_editor_scripts() {
		$settings = svopt_get_settings();

		wp_enqueue_script(
			'svopt-editor-video-sync',
			plugins_url( 'assets/js/editor-video-sync.js', SVOPT_PLUGIN_FILE ),
			array(
				'wp-hooks',
				'wp-compose',
				'wp-element',
				'wp-components',
				'wp-data',
				'wp-block-editor',
				'wp-api-fetch',
				'wp-i18n',
			),
			svopt_get_asset_version( 'assets/js/editor-video-sync.js' ),
			true
		);

		wp_set_script_translations( 'svopt-editor-video-sync', 'sidecar-video-optimizer' );

		$config = array(
			'enabled'           => ! empty( $settings['enabled'] ),
			'autoFeaturedImage' => ! empty( $settings['auto_featured_image'] ),
			'sidecarOnline'     => $this->is_sidecar_ready( $settings ),
			'pollIntervalMs'    => 2500,
			'maxPollIntervalMs' => 10000,
		);

		wp_add_inline_script(
			'svopt-editor-video-sync',
			'window.svoptEditorConfig = ' . wp_json_encode( $config ) . ';',
			'before'
		);
	}

	/**
	 * Enqueue block canvas styles inside the admin/editor iframe without loading on the public frontend.
	 */
	public function enqueue_editor_canvas_styles() {
		if ( ! is_admin() ) {
			return;
		}

		wp_enqueue_style(
			'svopt-editor-video-sync',
			plugins_url( 'assets/css/editor-video-sync.css', SVOPT_PLUGIN_FILE ),
			array(),
			svopt_get_asset_version( 'assets/css/editor-video-sync.css' )
		);
	}
}
