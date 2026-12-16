<?php
/**
 * Poster manager: registration, author/date inheritance, Media Library display, hiding, and cleanup.
 *
 * @package SidecarVideoOptimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SVOPT_Poster_Manager {

	/**
	 * Guard against recursive delete_attachment loops.
	 *
	 * @var array<int, bool>
	 */
	private static $deleting_ids = array();

	/**
	 * Register hooks for poster thumbnails, Media Library filtering, and cleanup.
	 */
	public function init() {
		add_filter( 'wp_prepare_attachment_for_js', array( $this, 'filter_attachment_for_js' ), 10, 3 );
		add_action( 'delete_attachment', array( $this, 'delete_associated_poster' ) );
		add_filter( 'ajax_query_attachments_args', array( $this, 'filter_ajax_media_library' ) );
		add_action( 'pre_get_posts', array( $this, 'filter_admin_media_list' ) );
	}

	/**
	 * Register (or refresh) a generated poster JPEG attachment and attach it as the video thumbnail.
	 *
	 * @param int    $video_attachment_id Parent video attachment ID.
	 * @param string $poster_rel_path     Path to poster relative to uploads basedir.
	 * @return int Poster attachment ID or 0 on failure.
	 */
	public function register_poster( $video_attachment_id, $poster_rel_path ) {
		if ( $video_attachment_id <= 0 || '' === $poster_rel_path ) {
			return 0;
		}

		$paths           = svopt_get_upload_paths();
		$poster_rel_path = ltrim( str_replace( '\\', '/', $poster_rel_path ), '/' );
		$poster_abs_path = svopt_resolve_upload_path( $poster_rel_path, true );

		if ( '' === $poster_abs_path || ! is_readable( $poster_abs_path ) ) {
			return 0;
		}

		$video_post = get_post( $video_attachment_id );
		if ( ! $video_post || 'attachment' !== $video_post->post_type ) {
			return 0;
		}

		$existing_thumb_id = (int) get_post_thumbnail_id( $video_attachment_id );
		if ( $existing_thumb_id > 0 && 'attachment' === get_post_type( $existing_thumb_id ) ) {
			$existing_file = ltrim( str_replace( '\\', '/', (string) get_post_meta( $existing_thumb_id, '_wp_attached_file', true ) ), '/' );
			if ( $existing_file !== $poster_rel_path ) {
				return $existing_thumb_id;
			}
		}

		$poster_id    = $this->find_existing_poster_id( $video_attachment_id, $poster_rel_path );
		$video_author = isset( $video_post->post_author ) ? max( 0, (int) $video_post->post_author ) : 0;

		if ( $poster_id <= 0 ) {
			$video_title = '' !== $video_post->post_title ? $video_post->post_title : pathinfo( $poster_rel_path, PATHINFO_FILENAME );
			/* translators: %s: Parent video attachment title. */
			$poster_title = sprintf( __( '%s Poster', 'sidecar-video-optimizer' ), $video_title );
			$attachment   = array(
				'guid'           => $paths['baseurl'] . '/' . $poster_rel_path,
				'post_mime_type' => 'image/jpeg',
				'post_title'     => $poster_title,
				'post_content'   => '',
				'post_status'    => 'inherit',
				'post_parent'    => $video_attachment_id,
				'post_author'    => $video_author,
				// Inherit parent video dates so historical posters don't flood the top of the Media Library.
				'post_date'      => $video_post->post_date,
				'post_date_gmt'  => $video_post->post_date_gmt,
			);

			$inserted = wp_insert_attachment( $attachment, $poster_abs_path, $video_attachment_id, true );
			if ( is_wp_error( $inserted ) || ! $inserted ) {
				return 0;
			}
			$poster_id = (int) $inserted;
		} elseif ( $video_author > 0 ) {
			$poster_post = get_post( $poster_id );
			if ( $poster_post && (int) $poster_post->post_author !== $video_author ) {
				wp_update_post(
					array(
						'ID'          => $poster_id,
						'post_author' => $video_author,
					)
				);
			}
		}

		if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}

		$meta = wp_generate_attachment_metadata( $poster_id, $poster_abs_path );
		if ( is_array( $meta ) && ! empty( $meta ) ) {
			wp_update_attachment_metadata( $poster_id, $meta );
		}

		update_post_meta( $poster_id, '_svopt_poster_for', $video_attachment_id );
		update_post_meta( $poster_id, '_svopt_hidden_poster', '1' );
		set_post_thumbnail( $video_attachment_id, $poster_id );

		return $poster_id;
	}

	/**
	 * Locate an existing poster attachment ID for a video or relative path.
	 *
	 * @param int    $video_attachment_id Parent video attachment ID.
	 * @param string $poster_rel_path     Relative path in uploads.
	 * @return int
	 */
	private function find_existing_poster_id( $video_attachment_id, $poster_rel_path ) {
		$thumb_id = (int) get_post_thumbnail_id( $video_attachment_id );
		if ( $thumb_id > 0 ) {
			$attached_file = (string) get_post_meta( $thumb_id, '_wp_attached_file', true );
			if ( $attached_file === $poster_rel_path ) {
				return $thumb_id;
			}
		}

		$existing = get_posts(
			array(
				'post_type'              => 'attachment',
				'post_status'            => 'inherit',
				'posts_per_page'         => 1,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				// Lookup single attachment by its unique _wp_attached_file path.
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query'             => array(
					array(
						'key'   => '_wp_attached_file',
						'value' => $poster_rel_path,
					),
				),
			)
		);

		if ( ! empty( $existing ) ) {
			return (int) $existing[0];
		}

		return 0;
	}

	/**
	 * Populate poster image metadata in Media Library grid view for video attachments.
	 *
	 * @param array<string, mixed> $response   Prepared attachment JS data.
	 * @param WP_Post              $attachment Attachment post object.
	 * @param array<string, mixed>|false $meta Attachment metadata.
	 * @return array<string, mixed>
	 */
	public function filter_attachment_for_js( $response, $attachment, $meta ) {
		if ( ! isset( $attachment->post_mime_type ) || 0 !== strpos( (string) $attachment->post_mime_type, 'video/' ) ) {
			return $response;
		}

		$thumb_id = (int) get_post_thumbnail_id( $attachment->ID );
		if ( $thumb_id <= 0 ) {
			return $response;
		}

		$thumb_src = wp_get_attachment_image_src( $thumb_id, 'medium' );
		$full_src  = wp_get_attachment_image_src( $thumb_id, 'full' );

		if ( is_array( $thumb_src ) && ! empty( $thumb_src[0] ) ) {
			$response['thumb'] = array(
				'src'    => $thumb_src[0],
				'width'  => (int) $thumb_src[1],
				'height' => (int) $thumb_src[2],
			);
		}

		if ( is_array( $full_src ) && ! empty( $full_src[0] ) ) {
			$response['image'] = array(
				'src'    => $full_src[0],
				'width'  => (int) $full_src[1],
				'height' => (int) $full_src[2],
			);
		}

		return $response;
	}

	/**
	 * Delete the generated poster attachment when its parent video attachment is deleted.
	 *
	 * @param int $attachment_id Deleted attachment ID.
	 */
	public function delete_associated_poster( $attachment_id ) {
		$attachment_id = (int) $attachment_id;
		if ( $attachment_id <= 0 || isset( self::$deleting_ids[ $attachment_id ] ) ) {
			return;
		}

		self::$deleting_ids[ $attachment_id ] = true;

		$poster_ids = get_posts(
			array(
				'post_type'              => 'attachment',
				'post_status'            => 'any',
				'posts_per_page'         => 20,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				// Lookup generated posters linked to this deleted video attachment.
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query'             => array(
					array(
						'key'   => '_svopt_poster_for',
						'value' => $attachment_id,
					),
				),
			)
		);

		foreach ( $poster_ids as $poster_id ) {
			$poster_id = (int) $poster_id;
			if ( $poster_id > 0 && $poster_id !== $attachment_id && ! isset( self::$deleting_ids[ $poster_id ] ) ) {
				wp_delete_attachment( $poster_id, true );
			}
		}

		unset( self::$deleting_ids[ $attachment_id ] );
	}

	/**
	 * Build a meta_query clause that excludes hidden poster attachments.
	 *
	 * @param array<int|string, mixed> $existing Existing meta_query array.
	 * @return array<int|string, mixed>
	 */
	private function append_hide_poster_meta_query( $existing ) {
		if ( ! is_array( $existing ) ) {
			$existing = array();
		}

		$exclude_clause = array(
			'relation' => 'OR',
			array(
				'key'     => '_svopt_hidden_poster',
				'compare' => 'NOT EXISTS',
			),
			array(
				'key'     => '_svopt_hidden_poster',
				'value'   => '1',
				'compare' => '!=',
			),
		);

		if ( empty( $existing ) ) {
			return array( $exclude_clause );
		}

		return array(
			'relation' => 'AND',
			$existing,
			$exclude_clause,
		);
	}

	/**
	 * Exclude hidden generated posters from Media Library modal/grid AJAX queries.
	 *
	 * @param array<string, mixed> $query Query args for WP_Query.
	 * @return array<string, mixed>
	 */
	public function filter_ajax_media_library( $query ) {
		$settings = svopt_get_settings();
		if ( empty( $settings['hide_posters_in_media_library'] ) ) {
			return $query;
		}

		$existing            = isset( $query['meta_query'] ) && is_array( $query['meta_query'] ) ? $query['meta_query'] : array();
		// Exclude auto-generated hidden video posters from Media Library grid queries.
		// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		$query['meta_query'] = $this->append_hide_poster_meta_query( $existing );

		return $query;
	}

	/**
	 * Exclude hidden generated posters from WP Admin Media Library list view.
	 *
	 * @param WP_Query $query Current query instance.
	 */
	public function filter_admin_media_list( $query ) {
		if ( ! is_admin() || ! $query->is_main_query() ) {
			return;
		}

		$settings = svopt_get_settings();
		if ( empty( $settings['hide_posters_in_media_library'] ) ) {
			return;
		}

		if ( 'attachment' !== $query->get( 'post_type' ) ) {
			return;
		}

		$existing = $query->get( 'meta_query' );
		$query->set( 'meta_query', $this->append_hide_poster_meta_query( is_array( $existing ) ? $existing : array() ) );
	}
}
