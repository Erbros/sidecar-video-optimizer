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
	}

	/**
	 * Flush any newly completed sidecar jobs and return live dashboard metrics for the Settings page.
	 *
	 * @return WP_REST_Response
	 */
	public function get_dashboard_status() {
		$this->meta_sync->maybe_flush_queue_now();
		$this->meta_sync->maybe_requeue_stale_pending_videos();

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

		$recent = array();
		if ( isset( $stats['recent_videos'] ) && is_array( $stats['recent_videos'] ) ) {
			foreach ( $stats['recent_videos'] as $item ) {
				$orig  = isset( $item['orig_bytes'] ) ? (int) $item['orig_bytes'] : 0;
				$opt   = isset( $item['opt_bytes'] ) ? (int) $item['opt_bytes'] : 0;
				$saved = isset( $item['saved_bytes'] ) ? (int) $item['saved_bytes'] : 0;

				$item['orig_formatted'] = $orig > 0 ? size_format( $orig, 1 ) : '—';
				$item['opt_formatted']  = $opt > 0 ? size_format( $opt, 1 ) : '—';
				if ( $saved > 0 ) {
					$item['saved_formatted'] = size_format( $saved, 1 );
				} elseif ( $saved < 0 ) {
					$item['saved_formatted'] = '+' . size_format( abs( $saved ), 1 );
				} else {
					$item['saved_formatted'] = '—';
				}
				$recent[] = $item;
			}
		}
		unset( $stats['recent_videos'] );

		$net_saved                      = (int) $stats['total_saved_bytes'];
		$stats['total_orig_formatted']  = size_format( (int) $stats['total_orig_bytes'], 1 );
		$stats['total_opt_formatted']   = size_format( (int) $stats['total_opt_bytes'], 1 );
		$stats['total_saved_formatted'] = $net_saved < 0
			? '+' . size_format( abs( $net_saved ), 1 )
			: size_format( $net_saved, 1 );

		return rest_ensure_response(
			array(
				'sidecar'       => $sidecar,
				'stats'         => $stats,
				'recent_videos' => $recent,
				'system'        => array(
					'uploads_dir'      => $paths['basedir'],
					'uploads_writable' => wp_is_writable( $paths['basedir'] ),
					'config_file'      => basename( $paths['config_file'] ),
					'config_present'   => file_exists( $paths['config_file'] ),
					'last_sync_text'   => $last_sync_text,
				),
			)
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

		if ( $post->post_parent > 0 && 'private' === get_post_status( $post->post_parent ) && ! current_user_can( 'read_post', $post->post_parent ) ) {
			return new WP_Error(
				'svopt_forbidden',
				__( 'You do not have permission to view this video status.', 'sidecar-video-optimizer' ),
				array( 'status' => 403 )
			);
		}

		// Flush pending sidecar queue items immediately so the editor updates in seconds instead of waiting on WP-Cron.
		$this->meta_sync->maybe_flush_queue_now();
		$this->meta_sync->maybe_requeue_stale_pending_videos();

		$raw_status = (string) get_post_meta( $attachment_id, '_svopt_opt_status', true );
		$ver        = (string) get_post_meta( $attachment_id, '_svopt_opt_ver', true );
		$queued_at  = (int) get_post_meta( $attachment_id, '_svopt_opt_queued_at', true );
		$elapsed    = $queued_at > 0 ? max( 0, time() - $queued_at ) : 0;
		$settings   = svopt_get_settings();

		if ( '' !== $ver ) {
			$state = ( 'fast_path' === $raw_status ) ? 'fast_path' : 'transcoded';
		} elseif ( 'pending' === $raw_status ) {
			$state = ( $elapsed >= 300 ) ? 'stale' : 'pending';
		} else {
			$state = 'idle';
		}

		$src        = $this->meta_sync->get_versioned_video_url( $attachment_id );
		$poster_id  = (int) get_post_thumbnail_id( $attachment_id );
		$poster_url = $poster_id > 0 ? (string) wp_get_attachment_url( $poster_id ) : '';

		return rest_ensure_response(
			array(
				'id'                  => $attachment_id,
				'status'              => $state,
				'version'             => $ver,
				'src'                 => $src,
				'poster'              => $poster_url,
				'poster_id'           => $poster_id,
				'auto_featured_image' => ! empty( $settings['auto_featured_image'] ),
				'elapsed'             => $elapsed,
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
			SVOPT_VERSION,
			true
		);

		wp_set_script_translations( 'svopt-editor-video-sync', 'sidecar-video-optimizer' );

		$config = array(
			'enabled'           => ! empty( $settings['enabled'] ),
			'autoFeaturedImage' => ! empty( $settings['auto_featured_image'] ),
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
			SVOPT_VERSION
		);
	}
}
