<?php
/**
 * Metadata sync: updates attachment metadata, cache-busting, posters, and housekeeping for completed worker jobs.
 *
 * @package SidecarVideoOptimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SVOPT_Meta_Sync {

	const LAST_SYNC_OPTION  = 'svopt_last_sync_stats';
	const CACHE_GROUP       = 'svopt_attachment_lookup';
	const STATS_CACHE_GROUP = 'svopt_library_stats';

	/**
	 * Poster manager instance.
	 *
	 * @var SVOPT_Poster_Manager
	 */
	private $poster_manager;

	/**
	 * Optional worker job queue instance.
	 *
	 * @var SVOPT_Job_Queue|null
	 */
	private $job_queue;

	/**
	 * Constructor.
	 *
	 * @param SVOPT_Poster_Manager $poster_manager Poster manager instance.
	 * @param SVOPT_Job_Queue|null $job_queue      Optional job queue instance.
	 */
	public function __construct( SVOPT_Poster_Manager $poster_manager, $job_queue = null ) {
		$this->poster_manager = $poster_manager;
		$this->job_queue      = $job_queue instanceof SVOPT_Job_Queue ? $job_queue : null;
	}

	/**
	 * Register cron, cache, URL, and content hooks.
	 */
	public function init() {
		add_action( SVOPT_CRON_HOOK, array( $this, 'run_scheduled_sync' ) );
		add_action( 'delete_attachment', array( $this, 'invalidate_attachment_cache' ) );
		add_filter( 'wp_video_shortcode', array( $this, 'filter_video_shortcode' ), 10, 5 );
		add_filter( 'render_block_core/video', array( $this, 'filter_video_block_render' ), 10, 2 );
		add_filter( 'the_content', array( $this, 'filter_the_content' ), 20 );
	}

	/**
	 * Invalidate cached relative-path attachment lookup when an attachment is deleted.
	 *
	 * @param int $attachment_id Deleted attachment ID.
	 */
	public function invalidate_attachment_cache( $attachment_id ) {
		$attachment_id = (int) $attachment_id;
		$rel_path      = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		if ( '' !== $rel_path ) {
			wp_cache_delete( md5( $rel_path ), self::CACHE_GROUP );
		}
		$prev_rel_path = (string) get_post_meta( $attachment_id, '_svopt_prev_attached_file', true );
		if ( '' !== $prev_rel_path ) {
			wp_cache_delete( md5( $prev_rel_path ), self::CACHE_GROUP );
		}
		if ( $this->job_queue ) {
			$this->job_queue->delete_jobs_for_attachment( $attachment_id );
		}
		wp_cache_delete( 'summary', self::STATS_CACHE_GROUP );
		wp_cache_delete( 'unprocessed_paths', self::STATS_CACHE_GROUP );
	}

	/**
	 * Hourly WP-Cron housekeeping: clean stale remote staging directories, prune old completed jobs, and prune expired nonces.
	 */
	public function run_scheduled_sync() {
		$this->cleanup_stale_remote_tmp_dirs( 7200 );
		if ( $this->job_queue ) {
			$this->job_queue->prune_old_completed_jobs( 30 );
			$this->job_queue->prune_expired_nonces();
		}
	}

	/**
	 * Delete orphaned remote staging subdirectories (uploads/sidecar-video-optimizer/staging/job-* and legacy staging folders) older than max_age_sec.
	 *
	 * @param int $max_age_sec Minimum inactivity age in seconds before removal (default 2 hours).
	 * @return int Number of directories deleted.
	 */
	public function cleanup_stale_remote_tmp_dirs( $max_age_sec = 7200 ) {
		$paths = svopt_get_upload_paths();
		if ( '' === $paths['basedir'] ) {
			return 0;
		}

		$tmp_roots = array_values(
			array_unique(
				array_filter(
					array(
						$paths['remote_tmp_dir'],
						$paths['basedir'] . '/.svopt/remote-tmp',
						$paths['basedir'] . '/.svopt-remote-tmp',
					)
				)
			)
		);

		$has_existing = false;
		foreach ( $tmp_roots as $root ) {
			if ( is_dir( $root ) ) {
				$has_existing = true;
				break;
			}
		}
		if ( ! $has_existing ) {
			return 0;
		}

		$fs = svopt_get_filesystem();
		if ( ! $fs ) {
			return 0;
		}

		$max_age_sec = max( 300, (int) $max_age_sec );
		$now         = time();
		$removed     = 0;

		foreach ( $tmp_roots as $tmp_root ) {
			if ( ! is_dir( $tmp_root ) ) {
				continue;
			}

			$dirs = glob( $tmp_root . '/job-*', GLOB_ONLYDIR );
			if ( ! is_array( $dirs ) || empty( $dirs ) ) {
				continue;
			}

			foreach ( $dirs as $dir ) {
				if ( ! is_dir( $dir ) ) {
					continue;
				}

				$latest_mtime = (int) filemtime( $dir );
				$children     = glob( $dir . '/*' );
				if ( is_array( $children ) ) {
					foreach ( $children as $child ) {
						$child_mtime = (int) filemtime( $child );
						if ( $child_mtime > $latest_mtime ) {
							$latest_mtime = $child_mtime;
						}
					}
				}

				if ( $latest_mtime > 0 && ( $now - $latest_mtime ) >= $max_age_sec ) {
					if ( $fs->delete( $dir, true ) ) {
						$removed++;
					}
				}
			}
		}

		return $removed;
	}

	/**
	 * Build a cache-busted video URL (?v=<filesize>-<mtime>) without mutating wp_get_attachment_url() globally.
	 *
	 * Keeping wp_get_attachment_url() clean prevents WordPress core's wp_check_filetype() from rejecting
	 * query-suffixed URLs on attachment pages and [video] shortcodes.
	 *
	 * @param int    $attachment_id Video attachment ID.
	 * @param string $fallback_url  Optional fallback URL if wp_get_attachment_url() is empty.
	 * @return string
	 */
	public function get_versioned_video_url( $attachment_id, $fallback_url = '' ) {
		$attachment_id = (int) $attachment_id;
		$url           = $attachment_id > 0 ? (string) wp_get_attachment_url( $attachment_id ) : '';
		if ( '' === $url ) {
			$url = (string) $fallback_url;
		}
		if ( '' === $url ) {
			return '';
		}

		$ver = $attachment_id > 0 ? (string) get_post_meta( $attachment_id, '_svopt_opt_ver', true ) : '';
		if ( '' === $ver ) {
			return $url;
		}

		$clean_url = remove_query_arg( 'v', $url );
		return add_query_arg( 'v', rawurlencode( $ver ), $clean_url );
	}

	/**
	 * Enhance WordPress [video] shortcode and attachment page output after filetype checks have passed.
	 *
	 * @param string       $output  Rendered video shortcode HTML.
	 * @param array<mixed> $atts    Shortcode attributes.
	 * @param WP_Post|null $video   Video attachment post when available.
	 * @param int          $post_id Post ID.
	 * @param string       $library Shortcode library name.
	 * @return string
	 */
	public function filter_video_shortcode( $output, $atts, $video, $post_id, $library ) {
		if ( ! is_string( $output ) || false === stripos( $output, '<video' ) ) {
			return $output;
		}

		$known_attachment_id = 0;
		if ( $video instanceof WP_Post && ! empty( $video->ID ) ) {
			$known_attachment_id = (int) $video->ID;
		} elseif ( is_array( $atts ) ) {
			$candidate = '';
			if ( ! empty( $atts['src'] ) ) {
				$candidate = (string) $atts['src'];
			} elseif ( ! empty( $atts['mp4'] ) ) {
				$candidate = (string) $atts['mp4'];
			}
			if ( '' !== $candidate ) {
				$clean_candidate = strtok( $candidate, '?' );
				if ( is_string( $clean_candidate ) ) {
					$known_attachment_id = $this->find_attachment_id_by_url( $clean_candidate );
				}
			}
		}

		return $this->enhance_video_markup( $output, $known_attachment_id );
	}

	/**
	 * Dynamically enhance core/video block output on the frontend without mutating saved post_content.
	 *
	 * @param string               $block_content Rendered block HTML.
	 * @param array<string, mixed> $block         Parsed block array.
	 * @return string
	 */
	public function filter_video_block_render( $block_content, $block ) {
		if ( is_admin() || ! is_string( $block_content ) || false === stripos( $block_content, '<video' ) ) {
			return $block_content;
		}

		$known_attachment_id = ( is_array( $block ) && ! empty( $block['attrs']['id'] ) ) ? (int) $block['attrs']['id'] : 0;

		return $this->enhance_video_markup( $block_content, $known_attachment_id );
	}

	/**
	 * Ensure rendered <video> tags in post content carry cache-busting ?v=, poster, and Core Web Vitals preload/playsinline attributes.
	 *
	 * @param string $content Post content HTML.
	 * @return string
	 */
	public function filter_the_content( $content ) {
		if ( is_admin() || ! is_string( $content ) || false === stripos( $content, '<video' ) ) {
			return $content;
		}

		return $this->enhance_video_markup( $content, 0 );
	}

	/**
	 * Enhance <video> and <source> tags on render with versioned src, poster, and preload/playsinline defaults.
	 *
	 * @param string $html                HTML fragment or post content.
	 * @param int    $known_attachment_id Known video attachment ID (0 to resolve from URL).
	 * @return string
	 */
	private function enhance_video_markup( $html, $known_attachment_id = 0 ) {
		$paths            = svopt_get_upload_paths();
		$baseurl          = $paths['baseurl'];
		$settings         = svopt_get_settings();
		$optimize_preload = ! empty( $settings['optimize_video_preload'] );

		if ( class_exists( 'WP_HTML_Tag_Processor' ) ) {
			$processor = new WP_HTML_Tag_Processor( $html );
			while ( $processor->next_tag() ) {
				$tag = strtoupper( (string) $processor->get_tag() );

				if ( 'VIDEO' === $tag ) {
					$src_attr      = $processor->get_attribute( 'src' );
					$attachment_id = $known_attachment_id;

					if ( is_string( $src_attr ) && '' !== $src_attr ) {
						$clean_url = strtok( $src_attr, '?' );
						if ( ! is_string( $clean_url ) || 0 !== strpos( $clean_url, $baseurl . '/' ) ) {
							continue;
						}

						if ( $attachment_id <= 0 ) {
							$attachment_id = $this->find_attachment_id_by_url( $clean_url );
						}
						if ( $attachment_id <= 0 ) {
							continue;
						}

						$versioned_url = $this->get_versioned_video_url( $attachment_id, $src_attr );
						if ( '' !== $versioned_url ) {
							$processor->set_attribute( 'src', esc_url_raw( $versioned_url ) );
						}
					}

					if ( $attachment_id > 0 ) {
						$existing_poster = $processor->get_attribute( 'poster' );
						if ( ! is_string( $existing_poster ) || '' === $existing_poster ) {
							$poster_url = $this->get_poster_url_for_video( $attachment_id );
							if ( '' !== $poster_url ) {
								$processor->set_attribute( 'poster', esc_url_raw( $poster_url ) );
							}
						}
					}

					$has_poster       = is_string( $processor->get_attribute( 'poster' ) ) && '' !== trim( (string) $processor->get_attribute( 'poster' ) );
					$has_autoplay     = null !== $processor->get_attribute( 'autoplay' );
					$existing_preload = $processor->get_attribute( 'preload' );

					if ( $optimize_preload ) {
						if ( $has_poster && ! $has_autoplay ) {
							if ( null === $existing_preload || '' === $existing_preload || 'metadata' === strtolower( trim( (string) $existing_preload ) ) ) {
								$processor->set_attribute( 'preload', 'none' );
							}
						} elseif ( null === $existing_preload || '' === $existing_preload ) {
							$processor->set_attribute( 'preload', 'metadata' );
						}

						if ( null === $processor->get_attribute( 'playsinline' ) ) {
							$processor->set_attribute( 'playsinline', true );
						}
					} elseif ( null === $existing_preload || '' === $existing_preload ) {
						$processor->set_attribute( 'preload', 'metadata' );
					}
				} elseif ( 'SOURCE' === $tag ) {
					$src_attr = $processor->get_attribute( 'src' );
					if ( ! is_string( $src_attr ) || '' === $src_attr ) {
						continue;
					}

					$clean_url = strtok( $src_attr, '?' );
					if ( ! is_string( $clean_url ) || 0 !== strpos( $clean_url, $baseurl . '/' ) ) {
						continue;
					}

					$attachment_id = $known_attachment_id > 0 ? $known_attachment_id : $this->find_attachment_id_by_url( $clean_url );
					if ( $attachment_id <= 0 ) {
						continue;
					}

					$ver = (string) get_post_meta( $attachment_id, '_svopt_opt_ver', true );
					if ( '' !== $ver ) {
						$versioned_url = $this->get_versioned_video_url( $attachment_id, $src_attr );
						if ( '' !== $versioned_url ) {
							$processor->set_attribute( 'src', esc_url_raw( $versioned_url ) );
							$attachment_mime = (string) get_post_mime_type( $attachment_id );
							if ( 0 === strpos( $attachment_mime, 'video/' ) && null !== $processor->get_attribute( 'type' ) ) {
								$processor->set_attribute( 'type', $attachment_mime );
							}
						}
					}
				}
			}

			return $processor->get_updated_html();
		}

		$html = (string) preg_replace_callback(
			'/<video\b([^>]*)>/i',
			function ( $matches ) use ( $baseurl, $known_attachment_id, $optimize_preload ) {
				$attrs = $matches[1];
				if ( preg_match( '/\bsrc\s*=\s*(["\'])([^"\']+)\1/i', $attrs, $src_match ) ) {
					$raw_url   = html_entity_decode( $src_match[2], ENT_QUOTES, 'UTF-8' );
					$clean_url = strtok( $raw_url, '?' );
					if ( ! is_string( $clean_url ) || 0 !== strpos( $clean_url, $baseurl . '/' ) ) {
						return $matches[0];
					}

					$attachment_id = $known_attachment_id > 0 ? $known_attachment_id : $this->find_attachment_id_by_url( $clean_url );
					if ( $attachment_id <= 0 ) {
						return $matches[0];
					}

					$versioned_url = $this->get_versioned_video_url( $attachment_id, $raw_url );
					$poster_url    = $this->get_poster_url_for_video( $attachment_id );

					return $this->rebuild_video_open_tag( $attrs, $versioned_url, $poster_url, $optimize_preload );
				}

				if ( $known_attachment_id > 0 ) {
					$poster_url = $this->get_poster_url_for_video( $known_attachment_id );
					return $this->rebuild_video_open_tag( $attrs, '', $poster_url, $optimize_preload );
				}

				return $matches[0];
			},
			$html
		);

		return (string) preg_replace_callback(
			'/<source\b([^>]*)>/i',
			function ( $matches ) use ( $baseurl, $known_attachment_id ) {
				$attrs = $matches[1];
				if ( ! preg_match( '/\bsrc\s*=\s*(["\'])([^"\']+)\1/i', $attrs, $src_match ) ) {
					return $matches[0];
				}

				$raw_url   = html_entity_decode( $src_match[2], ENT_QUOTES, 'UTF-8' );
				$clean_url = strtok( $raw_url, '?' );
				if ( ! is_string( $clean_url ) || 0 !== strpos( $clean_url, $baseurl . '/' ) ) {
					return $matches[0];
				}

				$attachment_id = $known_attachment_id > 0 ? $known_attachment_id : $this->find_attachment_id_by_url( $clean_url );
				if ( $attachment_id <= 0 ) {
					return $matches[0];
				}

				$ver = (string) get_post_meta( $attachment_id, '_svopt_opt_ver', true );
				if ( '' === $ver ) {
					return $matches[0];
				}

				$versioned_url = $this->get_versioned_video_url( $attachment_id, $raw_url );
				if ( '' === $versioned_url ) {
					return $matches[0];
				}

				$escaped_src = esc_url( $versioned_url );
				$attrs       = (string) preg_replace_callback(
					'/(\bsrc\s*=\s*)(["\'])([^"\']+)\2/i',
					function ( $m ) use ( $escaped_src ) {
						return $m[1] . $m[2] . $escaped_src . $m[2];
					},
					$attrs,
					1
				);

				$attachment_mime = (string) get_post_mime_type( $attachment_id );
				if ( 0 === strpos( $attachment_mime, 'video/' ) && preg_match( '/\btype\s*=\s*(["\'])([^"\']+)\1/i', $attrs ) ) {
					$escaped_type = esc_attr( $attachment_mime );
					$attrs        = (string) preg_replace_callback(
						'/(\btype\s*=\s*)(["\'])([^"\']+)\2/i',
						function ( $m ) use ( $escaped_type ) {
							return $m[1] . $m[2] . $escaped_type . $m[2];
						},
						$attrs,
						1
					);
				}

				return '<source' . $attrs . '>';
			},
			$html
		);
	}

	/**
	 * Sync a single completed job into WordPress metadata, posters, and posts.
	 *
	 * Updates the primary attachment as well as any sibling non-trash attachments sharing
	 * the same physical upload path so duplicate Media Library entries stay synchronized
	 * without double-counting storage savings.
	 *
	 * @param array<string, mixed> $job Decoded queue job payload.
	 * @return bool True if synced (or permanently invalid), false if attachment not yet in DB and should retry.
	 */
	public function sync_single_job( $job ) {
		$rel_path        = ltrim( str_replace( '\\', '/', (string) $job['rel_path'] ), '/' );
		$source_rel_path = ! empty( $job['source_rel_path'] ) ? ltrim( str_replace( '\\', '/', (string) $job['source_rel_path'] ), '/' ) : '';
		$abs_path        = svopt_resolve_upload_path( $rel_path, true );

		if ( '' === $abs_path ) {
			return true;
		}

		$explicit_id = isset( $job['attachment_id'] ) ? (int) $job['attachment_id'] : 0;
		if ( $explicit_id > 0 ) {
			$explicit_post = get_post( $explicit_id );
			if ( ! $explicit_post || 'attachment' !== $explicit_post->post_type || 'trash' === $explicit_post->post_status ) {
				$explicit_id = 0;
			}
		}

		$target_ids = self::get_attachment_ids_by_rel_path( $rel_path );
		$source_ids = ( '' !== $source_rel_path && $source_rel_path !== $rel_path )
			? self::get_attachment_ids_by_rel_path( $source_rel_path )
			: array();

		$attachment_ids = array_values(
			array_unique(
				array_filter(
					array_merge(
						$explicit_id > 0 ? array( $explicit_id ) : array(),
						$target_ids,
						$source_ids
					)
				)
			)
		);

		if ( empty( $attachment_ids ) ) {
			return false;
		}

		$migrated_from_source = false;
		if ( '' !== $source_rel_path && $source_rel_path !== $rel_path ) {
			foreach ( $attachment_ids as $aid ) {
				$cur_attached = ltrim( str_replace( '\\', '/', (string) get_post_meta( $aid, '_wp_attached_file', true ) ), '/' );
				if ( $cur_attached === $source_rel_path ) {
					update_post_meta( $aid, '_svopt_prev_attached_file', $source_rel_path );
					update_attached_file( $aid, $abs_path );
					$migrated_from_source = true;
				}
			}
			if ( $migrated_from_source ) {
				wp_cache_delete( md5( $source_rel_path ), self::CACHE_GROUP );
				wp_cache_delete( md5( $rel_path ), self::CACHE_GROUP );
			}
		}

		// Re-read video metadata once with wp_read_video_metadata() to clear stale container info (e.g., A_OPUS).
		if ( ! function_exists( 'wp_read_video_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/media.php';
		}

		$fresh_meta = wp_read_video_metadata( $abs_path );
		if ( ! is_array( $fresh_meta ) ) {
			$fresh_meta = array();
		}

		if ( empty( $fresh_meta['width'] ) && ! empty( $job['width'] ) ) {
			$fresh_meta['width'] = (int) $job['width'];
		}
		if ( empty( $fresh_meta['height'] ) && ! empty( $job['height'] ) ) {
			$fresh_meta['height'] = (int) $job['height'];
		}
		if ( empty( $fresh_meta['length'] ) && ! empty( $job['duration'] ) ) {
			$fresh_meta['length'] = (int) round( (float) $job['duration'] );
		}

		clearstatcache( true, $abs_path );
		$filesize = file_exists( $abs_path ) ? (int) wp_filesize( $abs_path ) : 0;
		$mtime    = file_exists( $abs_path ) ? (int) filemtime( $abs_path ) : 0;

		$fresh_meta['filesize']   = $filesize;
		$fresh_meta['mime_type']  = 'video/mp4';
		$fresh_meta['fileformat'] = 'mp4';

		// Record physical disk size & savings on a single metrics owner so duplicate attachments
		// pointing to the same file never double-count Total Storage Saved.
		$metrics_owner_id  = (int) $attachment_ids[0];
		$max_existing_orig = 0;
		foreach ( $attachment_ids as $aid ) {
			$cand_orig = (int) get_post_meta( $aid, '_svopt_orig_size', true );
			if ( $cand_orig > $max_existing_orig ) {
				$max_existing_orig = $cand_orig;
				$metrics_owner_id  = $aid;
			}
		}

		$ver            = $filesize . '-' . $mtime;
		$job_status     = isset( $job['status'] ) ? sanitize_text_field( (string) $job['status'] ) : 'transcoded';
		$job_codec      = isset( $job['codec'] ) ? sanitize_text_field( (string) $job['codec'] ) : 'h264';
		$job_src_codec  = ! empty( $job['source_codec'] ) ? sanitize_text_field( (string) $job['source_codec'] ) : '';
		$synced_at_gmt  = current_time( 'mysql', true );
		$job_poster_rel = ! empty( $job['poster_rel_path'] )
			? ltrim( str_replace( '\\', '/', (string) $job['poster_rel_path'] ), '/' )
			: '';

		$registered_job_poster_id = 0;
		$job_poster_used          = false;
		$encoded_rel_path         = $this->encode_rel_path( $rel_path );

		foreach ( $attachment_ids as $aid ) {
			// Ensure attachment MIME type is video/mp4.
			$attachment_post = get_post( $aid );
			if ( $attachment_post && 'video/mp4' !== $attachment_post->post_mime_type ) {
				wp_update_post(
					array(
						'ID'             => $aid,
						'post_mime_type' => 'video/mp4',
					)
				);
			}

			$prev_meta = wp_get_attachment_metadata( $aid );
			wp_update_attachment_metadata( $aid, $fresh_meta );

			$cur_status      = (string) get_post_meta( $aid, '_svopt_opt_status', true );
			$prev_status     = (string) get_post_meta( $aid, '_svopt_prev_status', true );
			$prev_opt_codec  = (string) get_post_meta( $aid, '_svopt_opt_codec', true );
			$prev_src_codec  = (string) get_post_meta( $aid, '_svopt_source_codec', true );
			$noop_recheck    = ( 'fast_path' === $job_status && ( 'transcoded' === $prev_status || 'transcoded' === $cur_status ) );
			$final_status    = $noop_recheck ? 'transcoded' : $job_status;
			$final_opt_codec = ( $noop_recheck && '' !== $prev_opt_codec ) ? $prev_opt_codec : $job_codec;

			update_post_meta( $aid, '_svopt_opt_ver', $ver );
			delete_post_meta( $aid, '_svopt_requeue_attempts' );
			delete_post_meta( $aid, '_svopt_last_requeue_at' );
			delete_post_meta( $aid, '_svopt_last_error' );
			delete_post_meta( $aid, '_svopt_prev_status' );
			update_post_meta( $aid, '_svopt_opt_status', $final_status );
			update_post_meta( $aid, '_svopt_opt_codec', $final_opt_codec );
			if ( '' === $prev_src_codec && '' !== $job_src_codec ) {
				update_post_meta( $aid, '_svopt_source_codec', $job_src_codec );
			} elseif ( ! $noop_recheck && '' === $prev_status && 'transcoded' !== $cur_status && '' !== $job_src_codec ) {
				update_post_meta( $aid, '_svopt_source_codec', $job_src_codec );
			}
			update_post_meta( $aid, '_svopt_opt_synced_at', $synced_at_gmt );

			if ( $aid === $metrics_owner_id ) {
				$existing_orig = (int) get_post_meta( $aid, '_svopt_orig_size', true );
				$orig_size     = isset( $job['original_size'] ) ? (int) $job['original_size'] : 0;
				if ( $orig_size <= 0 && is_array( $prev_meta ) && ! empty( $prev_meta['filesize'] ) ) {
					$orig_size = (int) $prev_meta['filesize'];
				}
				if ( $existing_orig > $orig_size ) {
					$orig_size = $existing_orig;
				}
				if ( $orig_size <= 0 ) {
					$orig_size = $filesize;
				}
				$saved_bytes = $orig_size > $filesize ? ( $orig_size - $filesize ) : 0;

				update_post_meta( $aid, '_svopt_orig_size', (string) $orig_size );
				update_post_meta( $aid, '_svopt_opt_size', (string) $filesize );
				update_post_meta( $aid, '_svopt_saved_bytes', (string) $saved_bytes );
			} else {
				update_post_meta( $aid, '_svopt_orig_size', '0' );
				update_post_meta( $aid, '_svopt_opt_size', '0' );
				update_post_meta( $aid, '_svopt_saved_bytes', '0' );
			}

			// Preserve an existing custom Featured Image on this video attachment; otherwise attach the generated poster.
			$existing_thumb_id  = (int) get_post_thumbnail_id( $aid );
			$has_existing_thumb = ( $existing_thumb_id > 0 && 'attachment' === get_post_type( $existing_thumb_id ) );
			$poster_id          = 0;

			if ( '' !== $job_poster_rel ) {
				$has_custom_thumb = false;
				if ( $has_existing_thumb ) {
					$existing_thumb_file = ltrim( str_replace( '\\', '/', (string) get_post_meta( $existing_thumb_id, '_wp_attached_file', true ) ), '/' );
					if ( $existing_thumb_file !== $job_poster_rel ) {
						$has_custom_thumb = true;
						$poster_id        = $existing_thumb_id;
					}
				}

				if ( ! $has_custom_thumb ) {
					if ( $registered_job_poster_id <= 0 ) {
						$registered_job_poster_id = $this->poster_manager->register_poster( $aid, $job_poster_rel );
					} elseif ( $existing_thumb_id !== $registered_job_poster_id ) {
						set_post_thumbnail( $aid, $registered_job_poster_id );
					}
					if ( $registered_job_poster_id > 0 ) {
						$poster_id       = $registered_job_poster_id;
						$job_poster_used = true;
					}
				}
			} elseif ( $has_existing_thumb ) {
				$poster_id = $existing_thumb_id;
			}

			// Sync featured image on referencing posts without mutating saved post_content.
			$this->sync_referencing_posts( $aid, $rel_path, $encoded_rel_path, $poster_id, $source_rel_path );
		}

		if ( '' !== $job_poster_rel && ! $job_poster_used && $this->find_attachment_id_by_rel_path( $job_poster_rel ) <= 0 ) {
			$unused_poster_abs = svopt_resolve_upload_path( $job_poster_rel, true );
			if ( '' !== $unused_poster_abs ) {
				wp_delete_file( $unused_poster_abs );
			}
		}

		wp_cache_delete( 'summary', self::STATS_CACHE_GROUP );
		wp_cache_delete( 'unprocessed_paths', self::STATS_CACHE_GROUP );

		// Clean up superseded raw source file (e.g., .mov) only after attachment migration and MP4 verification succeed.
		if ( $migrated_from_source ) {
			$source_abs_path = svopt_resolve_upload_path( $source_rel_path, true );
			if ( '' !== $source_abs_path && $source_abs_path !== $abs_path && file_exists( $abs_path ) ) {
				wp_delete_file( $source_abs_path );
			}
		}

		return true;
	}

	/**
	 * Percent-encode each path segment while preserving directory slashes.
	 *
	 * @param string $rel_path Relative path inside uploads.
	 * @return string
	 */
	private function encode_rel_path( $rel_path ) {
		$segments = explode( '/', ltrim( str_replace( '\\', '/', $rel_path ), '/' ) );
		return implode( '/', array_map( 'rawurlencode', $segments ) );
	}

	/**
	 * Set the generated poster as Featured Image on referencing posts if not already set.
	 *
	 * @param int    $attachment_id    Video attachment ID.
	 * @param string $rel_path         Relative path inside uploads.
	 * @param string $encoded_rel_path Segment-percent-encoded relative path.
	 * @param int    $poster_id        Poster attachment ID (0 if none).
	 * @param string $source_rel_path  Optional pre-migration source relative path.
	 */
	private function sync_referencing_posts( $attachment_id, $rel_path, $encoded_rel_path, $poster_id, $source_rel_path = '' ) {
		global $wpdb;

		$settings = svopt_get_settings();
		if ( $poster_id <= 0 || empty( $settings['auto_featured_image'] ) ) {
			return;
		}

		$post_ids   = array();
		$video_post = get_post( $attachment_id );
		$parent_id  = $video_post ? (int) $video_post->post_parent : 0;

		if ( $parent_id > 0 ) {
			$post_ids[] = $parent_id;
		}

		$like_raw     = '%' . $wpdb->esc_like( $rel_path ) . '%';
		$like_encoded = '%' . $wpdb->esc_like( $encoded_rel_path ) . '%';
		if ( '' !== $source_rel_path && $source_rel_path !== $rel_path ) {
			$like_src_raw     = '%' . $wpdb->esc_like( $source_rel_path ) . '%';
			$like_src_encoded = '%' . $wpdb->esc_like( $this->encode_rel_path( $source_rel_path ) ) . '%';
			// Background queue sync query to locate posts embedding this video path (or pre-migration source path); cannot be expressed via WP_Query.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$found_ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT ID FROM {$wpdb->posts} WHERE post_type NOT IN ('attachment', 'revision') AND post_status NOT IN ('trash', 'auto-draft') AND (post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s)",
					$like_raw,
					$like_encoded,
					$like_src_raw,
					$like_src_encoded
				)
			);
		} else {
			// Background queue sync query to locate posts embedding this video path; cannot be expressed via WP_Query.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$found_ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT ID FROM {$wpdb->posts} WHERE post_type NOT IN ('attachment', 'revision') AND post_status NOT IN ('trash', 'auto-draft') AND (post_content LIKE %s OR post_content LIKE %s)",
					$like_raw,
					$like_encoded
				)
			);
		}

		if ( is_array( $found_ids ) ) {
			foreach ( $found_ids as $pid ) {
				$post_ids[] = (int) $pid;
			}
		}

		$post_ids = array_values( array_unique( array_filter( $post_ids ) ) );

		foreach ( $post_ids as $post_id ) {
			if ( ! has_post_thumbnail( $post_id ) ) {
				set_post_thumbnail( $post_id, $poster_id );
			}
		}
	}

	/**
	 * Fallback for WP 6.0-6.1: rebuild a <video ...> opening tag with versioned URL, poster, preload, and playsinline.
	 *
	 * @param string $attrs            Existing attributes string inside <video ...>.
	 * @param string $versioned_url    Target src URL with ?v=.
	 * @param string $poster_url       Poster URL or empty string.
	 * @param bool   $optimize_preload Whether Core Web Vitals preload/playsinline optimization is active.
	 * @return string
	 */
	private function rebuild_video_open_tag( $attrs, $versioned_url, $poster_url, $optimize_preload = true ) {
		if ( '' !== $versioned_url && preg_match( '/\bsrc\s*=\s*(["\'])([^"\']+)\1/i', $attrs ) ) {
			$escaped_src = esc_url( $versioned_url );
			$attrs       = (string) preg_replace_callback(
				'/(\bsrc\s*=\s*)(["\'])([^"\']+)\2/i',
				function ( $m ) use ( $escaped_src ) {
					return $m[1] . $m[2] . $escaped_src . $m[2];
				},
				$attrs,
				1
			);
		}

		if ( '' !== $poster_url ) {
			$escaped_poster = esc_url( $poster_url );
			if ( preg_match( '/\bposter\s*=\s*(["\'])([^"\']*)\1/i', $attrs, $poster_match ) ) {
				if ( '' === trim( $poster_match[2] ) ) {
					$attrs = (string) preg_replace_callback(
						'/(\bposter\s*=\s*)(["\'])([^"\']*)\2/i',
						function ( $m ) use ( $escaped_poster ) {
							return $m[1] . $m[2] . $escaped_poster . $m[2];
						},
						$attrs,
						1
					);
				}
			} else {
				$attrs .= ' poster="' . $escaped_poster . '"';
			}
		}

		$has_poster   = (bool) preg_match( '/\bposter\s*=\s*(["\'])([^"\']+)\1/i', $attrs );
		$has_autoplay = (bool) preg_match( '/\bautoplay\b/i', $attrs );

		if ( $optimize_preload ) {
			$target_preload = ( $has_poster && ! $has_autoplay ) ? 'none' : 'metadata';
			if ( preg_match( '/\bpreload\s*=\s*(["\'])([^"\']*)\1/i', $attrs, $preload_match ) ) {
				$cur_preload = strtolower( trim( $preload_match[2] ) );
				if ( '' === $cur_preload || ( 'none' === $target_preload && 'metadata' === $cur_preload ) ) {
					$attrs = (string) preg_replace(
						'/(\bpreload\s*=\s*)(["\'])([^"\']*)\2/i',
						'$1$2' . $target_preload . '$2',
						$attrs,
						1
					);
				}
			} elseif ( ! preg_match( '/\bpreload\b/i', $attrs ) ) {
				$attrs .= ' preload="' . $target_preload . '"';
			}

			if ( ! preg_match( '/\bplaysinline\b/i', $attrs ) ) {
				$attrs .= ' playsinline';
			}
		} elseif ( preg_match( '/\bpreload\s*=\s*(["\'])([^"\']*)\1/i', $attrs, $preload_match ) ) {
			if ( '' === trim( $preload_match[2] ) ) {
				$attrs = (string) preg_replace(
					'/(\bpreload\s*=\s*)(["\'])([^"\']*)\2/i',
					'$1$2metadata$2',
					$attrs,
					1
				);
			}
		} elseif ( ! preg_match( '/\bpreload\b/i', $attrs ) ) {
			$attrs .= ' preload="metadata"';
		}

		return '<video' . $attrs . '>';
	}

	/**
	 * Resolve all non-trash attachment IDs pointing to a relative upload path.
	 *
	 * @param string $rel_path Relative path inside uploads.
	 * @return array<int, int>
	 */
	public static function get_attachment_ids_by_rel_path( $rel_path ) {
		global $wpdb;

		$rel_path = ltrim( str_replace( '\\', '/', (string) $rel_path ), '/' );
		if ( '' === $rel_path ) {
			return array();
		}

		// Indexed lookup on postmeta._wp_attached_file to locate all non-trash attachments sharing a file path.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				 INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
				 WHERE p.post_type = 'attachment'
				   AND p.post_status <> 'trash'
				   AND pm.meta_key = '_wp_attached_file'
				   AND pm.meta_value = %s
				 ORDER BY p.ID ASC",
				$rel_path
			)
		);

		if ( ! is_array( $ids ) ) {
			return array();
		}

		return array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
	}

	/**
	 * Resolve a video attachment ID from its relative upload path with object caching.
	 *
	 * @param string $rel_path Relative path inside uploads.
	 * @return int
	 */
	private function find_attachment_id_by_rel_path( $rel_path ) {
		global $wpdb;

		$cache_key = md5( $rel_path );
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( false !== $cached ) {
			return (int) $cached;
		}

		// Indexed lookup on postmeta._wp_attached_file; result is cached in wp_cache_set below.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				 INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
				 WHERE p.post_type = 'attachment'
				   AND p.post_status <> 'trash'
				   AND pm.meta_key = '_wp_attached_file'
				   AND pm.meta_value = %s
				 ORDER BY p.ID ASC
				 LIMIT 1",
				$rel_path
			)
		);

		if ( $id <= 0 ) {
			// Fallback lookup for offline non-MP4 URLs later migrated to .mp4; result is cached in wp_cache_set below.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$id = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT p.ID FROM {$wpdb->posts} p
					 INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
					 WHERE p.post_type = 'attachment'
					   AND p.post_status <> 'trash'
					   AND pm.meta_key = '_svopt_prev_attached_file'
					   AND pm.meta_value = %s
					 ORDER BY p.ID ASC
					 LIMIT 1",
					$rel_path
				)
			);
		}

		if ( $id > 0 ) {
			wp_cache_set( $cache_key, $id, self::CACHE_GROUP, 300 );
		}

		return $id;
	}

	/**
	 * Resolve a video attachment ID from a clean URL under uploads.
	 *
	 * @param string $clean_url Clean URL without query string.
	 * @return int
	 */
	private function find_attachment_id_by_url( $clean_url ) {
		$paths  = svopt_get_upload_paths();
		$prefix = $paths['baseurl'] . '/';
		if ( 0 !== strpos( $clean_url, $prefix ) ) {
			return 0;
		}
		$rel_path = ltrim( substr( $clean_url, strlen( $prefix ) ), '/' );
		$id       = $this->find_attachment_id_by_rel_path( $rel_path );
		if ( $id <= 0 ) {
			$decoded = rawurldecode( $rel_path );
			if ( $decoded !== $rel_path ) {
				$id = $this->find_attachment_id_by_rel_path( $decoded );
			}
		}
		return $id;
	}

	/**
	 * Return the poster image URL for a video attachment if available.
	 *
	 * @param int $video_attachment_id Video attachment ID.
	 * @return string
	 */
	private function get_poster_url_for_video( $video_attachment_id ) {
		$thumb_id = (int) get_post_thumbnail_id( $video_attachment_id );
		if ( $thumb_id <= 0 ) {
			return '';
		}
		$url = wp_get_attachment_url( $thumb_id );
		return is_string( $url ) ? $url : '';
	}

	/**
	 * Count pending jobs in the database job queue waiting for the Docker worker.
	 *
	 * @return int
	 */
	public function get_sync_queue_count() {
		return $this->job_queue ? $this->job_queue->get_pending_count() : 0;
	}

	/**
	 * Read live worker heartbeat and runtime status reported over the REST API.
	 *
	 * @return array<string, mixed>
	 */
	public function get_sidecar_status() {
		$result = array(
			'mode'                      => '',
			'uploads_mounted'           => null,
			'uploads_missing'           => false,
			'worker_uploads_dir'        => '',
			'online'                    => false,
			'state'                     => 'offline',
			'worker_id'                 => '',
			'plugin_version'            => SVOPT_VERSION,
			'min_worker_version'        => SVOPT_MIN_WORKER_VERSION,
			'worker_version'            => '',
			'worker_min_plugin_version' => '',
			'version_compatible'        => true,
			'version_mismatch'          => '',
			'version_mismatch_message'  => '',
			'current_file'              => '',
			'current_codec'             => '',
			'vaapi_available'           => false,
			'vaapi_vendor'              => 'unknown',
			'nvenc_available'           => false,
			'hw_accel_label'            => __( 'CPU libx264', 'sidecar-video-optimizer' ),
			'vaapi_device'              => '',
			'cpu_cores'                 => '',
			'started_at'                => 0,
			'heartbeat_age'             => null,
			'last_completed_file'       => '',
			'last_completed_status'     => '',
			'last_completed_at'         => 0,
			'last_error'                => '',
		);

		$data = get_option( SVOPT_Remote_API::STATUS_OPTION, array() );
		if ( ! is_array( $data ) || empty( $data['updated_at'] ) ) {
			return $result;
		}

		$updated_at      = (int) $data['updated_at'];
		$heartbeat_age   = max( 0, time() - $updated_at );
		$raw_state       = isset( $data['state'] ) ? sanitize_key( (string) $data['state'] ) : 'idle';
		$online          = ( $heartbeat_age <= 120 ) && ( 'stopped' !== $raw_state );
		$uploads_mounted = array_key_exists( 'uploads_mounted', $data ) && null !== $data['uploads_mounted']
			? (bool) $data['uploads_mounted']
			: null;
		$raw_mode        = isset( $data['mode'] ) ? sanitize_key( (string) $data['mode'] ) : '';
		$mode            = in_array( $raw_mode, array( 'local', 'remote' ), true )
			? $raw_mode
			: ( true === $uploads_mounted ? 'local' : 'remote' );
		$worker_version  = isset( $data['worker_version'] ) ? svopt_sanitize_version_string( $data['worker_version'] ) : '';
		$worker_min_plg  = isset( $data['worker_min_plugin_version'] ) ? svopt_sanitize_version_string( $data['worker_min_plugin_version'] ) : '';
		$compat          = $online
			? svopt_evaluate_version_compatibility( $worker_version, $worker_min_plg )
			: array(
				'compatible' => true,
				'mismatch'   => '',
				'message'    => '',
			);

		$result['mode']                      = $mode;
		$result['online']                    = $online;
		$result['state']                     = $online ? $raw_state : 'offline';
		$result['uploads_mounted']           = $uploads_mounted;
		$result['uploads_missing']           = ( $online && 'local' === $mode && false === $uploads_mounted );
		$result['worker_uploads_dir']        = isset( $data['worker_uploads_dir'] ) ? sanitize_text_field( (string) $data['worker_uploads_dir'] ) : '';
		$result['worker_id']                 = isset( $data['worker_id'] ) ? sanitize_text_field( (string) $data['worker_id'] ) : '';
		$result['worker_version']            = $worker_version;
		$result['worker_min_plugin_version'] = $worker_min_plg;
		$result['version_compatible']        = ! empty( $compat['compatible'] );
		$result['version_mismatch']          = (string) ( $compat['mismatch'] ?? '' );
		$result['version_mismatch_message']  = (string) ( $compat['message'] ?? '' );
		$result['current_file']          = isset( $data['current_file'] ) ? sanitize_text_field( (string) $data['current_file'] ) : '';
		$result['current_codec']         = isset( $data['current_codec'] ) ? sanitize_text_field( (string) $data['current_codec'] ) : '';
		$result['vaapi_available']       = ! empty( $data['vaapi_available'] );
		$result['vaapi_vendor']          = isset( $data['vaapi_vendor'] ) ? sanitize_key( (string) $data['vaapi_vendor'] ) : 'unknown';
		$result['nvenc_available']       = ! empty( $data['nvenc_available'] );
		$result['hw_accel_label']        = $this->resolve_hw_accel_label( $data );
		$result['vaapi_device']          = isset( $data['vaapi_device'] ) ? sanitize_text_field( (string) $data['vaapi_device'] ) : '';
		$result['cpu_cores']             = isset( $data['cpu_cores'] ) ? sanitize_text_field( (string) $data['cpu_cores'] ) : '';
		$result['started_at']            = isset( $data['started_at'] ) ? (int) $data['started_at'] : 0;
		$result['heartbeat_age']         = $heartbeat_age;
		$result['last_completed_file']   = isset( $data['last_completed_file'] ) ? sanitize_text_field( (string) $data['last_completed_file'] ) : '';
		$result['last_completed_status'] = isset( $data['last_completed_status'] ) ? sanitize_text_field( (string) $data['last_completed_status'] ) : '';
		$result['last_completed_at']     = isset( $data['last_completed_at'] ) ? (int) $data['last_completed_at'] : 0;
		$result['last_error']            = isset( $data['last_error'] ) ? sanitize_text_field( (string) $data['last_error'] ) : '';

		return $result;
	}

	/**
	 * Resolve a human-readable hardware acceleration label from sidecar/worker status data.
	 *
	 * @param array<string, mixed> $data Raw status array.
	 * @return string
	 */
	private function resolve_hw_accel_label( array $data ) {
		if ( ! empty( $data['hw_accel_label'] ) ) {
			return sanitize_text_field( (string) $data['hw_accel_label'] );
		}
		if ( ! empty( $data['nvenc_available'] ) ) {
			return __( 'NVIDIA NVENC', 'sidecar-video-optimizer' );
		}
		if ( ! empty( $data['vaapi_available'] ) ) {
			$vendor = isset( $data['vaapi_vendor'] ) ? sanitize_key( (string) $data['vaapi_vendor'] ) : '';
			if ( 'intel' === $vendor ) {
				return __( 'Intel VAAPI', 'sidecar-video-optimizer' );
			}
			if ( 'amd' === $vendor ) {
				return __( 'AMD VAAPI', 'sidecar-video-optimizer' );
			}
			return __( 'VAAPI GPU', 'sidecar-video-optimizer' );
		}
		return __( 'CPU libx264', 'sidecar-video-optimizer' );
	}

	/**
	 * Compute aggregated Media Library video optimization and savings metrics with object caching.
	 *
	 * @return array<string, mixed>
	 */
	public function get_library_stats() {
		$cached = wp_cache_get( 'summary', self::STATS_CACHE_GROUP );
		if ( is_array( $cached ) ) {
			$cached['sync_queue_count'] = $this->get_sync_queue_count();
			return $cached;
		}

		global $wpdb;

		$video_mime_like = $wpdb->esc_like( 'video/' ) . '%';

		// Aggregated count and byte-savings query across video attachments; cached via wp_cache_set.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$agg = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
					COUNT(p.ID) AS total_videos,
					SUM(CASE WHEN pm_ver.meta_value IS NOT NULL AND pm_ver.meta_value <> '' AND (pm_status.meta_value IS NULL OR pm_status.meta_value <> 'fast_path') THEN 1 ELSE 0 END) AS transcoded_count,
					SUM(CASE WHEN pm_ver.meta_value IS NOT NULL AND pm_ver.meta_value <> '' AND pm_status.meta_value = 'fast_path' THEN 1 ELSE 0 END) AS fast_path_count,
					SUM(CASE WHEN pm_ver.meta_value IS NULL OR pm_ver.meta_value = '' THEN 1 ELSE 0 END) AS unprocessed_count,
					SUM(CASE WHEN (pm_ver.meta_value IS NULL OR pm_ver.meta_value = '') AND pm_status.meta_value = 'pending' THEN 1 ELSE 0 END) AS pending_count,
					SUM(CASE WHEN (pm_ver.meta_value IS NULL OR pm_ver.meta_value = '') AND pm_status.meta_value = 'failed' THEN 1 ELSE 0 END) AS failed_count,
					SUM(CASE WHEN pm_ver.meta_value IS NOT NULL AND pm_ver.meta_value <> '' THEN COALESCE(CAST(NULLIF(pm_orig.meta_value, '') AS UNSIGNED), 0) ELSE 0 END) AS total_orig_bytes,
					SUM(CASE WHEN pm_ver.meta_value IS NOT NULL AND pm_ver.meta_value <> '' THEN COALESCE(CAST(NULLIF(pm_opt.meta_value, '') AS UNSIGNED), 0) ELSE 0 END) AS total_opt_bytes,
					SUM(CASE WHEN pm_ver.meta_value IS NOT NULL AND pm_ver.meta_value <> '' THEN COALESCE(CAST(NULLIF(pm_saved.meta_value, '') AS UNSIGNED), 0) ELSE 0 END) AS total_saved_bytes
				 FROM {$wpdb->posts} p
				 LEFT JOIN {$wpdb->postmeta} pm_ver ON (p.ID = pm_ver.post_id AND pm_ver.meta_key = '_svopt_opt_ver')
				 LEFT JOIN {$wpdb->postmeta} pm_status ON (p.ID = pm_status.post_id AND pm_status.meta_key = '_svopt_opt_status')
				 LEFT JOIN {$wpdb->postmeta} pm_orig ON (p.ID = pm_orig.post_id AND pm_orig.meta_key = '_svopt_orig_size')
				 LEFT JOIN {$wpdb->postmeta} pm_opt ON (p.ID = pm_opt.post_id AND pm_opt.meta_key = '_svopt_opt_size')
				 LEFT JOIN {$wpdb->postmeta} pm_saved ON (p.ID = pm_saved.post_id AND pm_saved.meta_key = '_svopt_saved_bytes')
				 WHERE p.post_type = 'attachment'
				   AND p.post_mime_type LIKE %s
				   AND p.post_status <> 'trash'",
				$video_mime_like
			),
			ARRAY_A
		);

		$recent_activity = $this->get_activity_videos( 5, 0 );

		$total_videos      = isset( $agg['total_videos'] ) ? (int) $agg['total_videos'] : 0;
		$transcoded_count  = isset( $agg['transcoded_count'] ) ? (int) $agg['transcoded_count'] : 0;
		$fast_path_count   = isset( $agg['fast_path_count'] ) ? (int) $agg['fast_path_count'] : 0;
		$unprocessed_count = isset( $agg['unprocessed_count'] ) ? (int) $agg['unprocessed_count'] : 0;
		$pending_count     = isset( $agg['pending_count'] ) ? (int) $agg['pending_count'] : 0;
		$failed_count      = isset( $agg['failed_count'] ) ? (int) $agg['failed_count'] : 0;
		$untracked_count   = max( 0, $unprocessed_count - $pending_count - $failed_count );
		$total_orig_bytes  = isset( $agg['total_orig_bytes'] ) ? (int) $agg['total_orig_bytes'] : 0;
		$total_opt_bytes   = isset( $agg['total_opt_bytes'] ) ? (int) $agg['total_opt_bytes'] : 0;
		$total_saved_bytes = $total_orig_bytes - $total_opt_bytes;
		$saved_percent     = $total_orig_bytes > 0 ? round( ( $total_saved_bytes / $total_orig_bytes ) * 100, 1 ) : 0;

		$summary = array(
			'total_videos'      => $total_videos,
			'transcoded_count'  => $transcoded_count,
			'fast_path_count'   => $fast_path_count,
			'unprocessed_count' => $unprocessed_count,
			'pending_count'     => $pending_count,
			'failed_count'      => $failed_count,
			'untracked_count'   => $untracked_count,
			'sync_queue_count'  => $this->get_sync_queue_count(),
			'total_orig_bytes'  => $total_orig_bytes,
			'total_opt_bytes'   => $total_opt_bytes,
			'total_saved_bytes' => $total_saved_bytes,
			'saved_percent'     => $saved_percent,
			'recent_videos'     => $recent_activity['items'],
		);

		wp_cache_set( 'summary', $summary, self::STATS_CACHE_GROUP, 10 );

		return $summary;
	}

	/**
	 * Fetch paginated video optimization activity across the Media Library.
	 *
	 * @param int $limit  Maximum rows to return (1-200).
	 * @param int $offset Row offset.
	 * @return array<string, mixed>
	 */
	public function get_activity_videos( $limit = 5, $offset = 0 ) {
		global $wpdb;

		$limit           = max( 1, min( 200, (int) $limit ) );
		$offset          = max( 0, (int) $offset );
		$video_mime_like = $wpdb->esc_like( 'video/' ) . '%';

		// Count total video attachments for pagination metadata.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(p.ID)
				 FROM {$wpdb->posts} p
				 WHERE p.post_type = 'attachment'
				   AND p.post_mime_type LIKE %s
				   AND p.post_status <> 'trash'",
				$video_mime_like
			)
		);

		// Fetch paginated video activity ordered by most recent sync/upload timestamp.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT
					p.ID,
					p.post_title,
					p.post_date_gmt,
					pm_file.meta_value AS rel_path,
					pm_ver.meta_value AS opt_ver,
					pm_status.meta_value AS opt_status,
					pm_codec.meta_value AS opt_codec,
					pm_src_codec.meta_value AS source_codec,
					pm_orig.meta_value AS orig_size,
					pm_opt.meta_value AS opt_size,
					pm_saved.meta_value AS saved_bytes,
					pm_synced.meta_value AS synced_at,
					pm_err.meta_value AS last_error
				 FROM {$wpdb->posts} p
				 LEFT JOIN {$wpdb->postmeta} pm_file ON (p.ID = pm_file.post_id AND pm_file.meta_key = '_wp_attached_file')
				 LEFT JOIN {$wpdb->postmeta} pm_ver ON (p.ID = pm_ver.post_id AND pm_ver.meta_key = '_svopt_opt_ver')
				 LEFT JOIN {$wpdb->postmeta} pm_status ON (p.ID = pm_status.post_id AND pm_status.meta_key = '_svopt_opt_status')
				 LEFT JOIN {$wpdb->postmeta} pm_codec ON (p.ID = pm_codec.post_id AND pm_codec.meta_key = '_svopt_opt_codec')
				 LEFT JOIN {$wpdb->postmeta} pm_src_codec ON (p.ID = pm_src_codec.post_id AND pm_src_codec.meta_key = '_svopt_source_codec')
				 LEFT JOIN {$wpdb->postmeta} pm_orig ON (p.ID = pm_orig.post_id AND pm_orig.meta_key = '_svopt_orig_size')
				 LEFT JOIN {$wpdb->postmeta} pm_opt ON (p.ID = pm_opt.post_id AND pm_opt.meta_key = '_svopt_opt_size')
				 LEFT JOIN {$wpdb->postmeta} pm_saved ON (p.ID = pm_saved.post_id AND pm_saved.meta_key = '_svopt_saved_bytes')
				 LEFT JOIN {$wpdb->postmeta} pm_synced ON (p.ID = pm_synced.post_id AND pm_synced.meta_key = '_svopt_opt_synced_at')
				 LEFT JOIN {$wpdb->postmeta} pm_err ON (p.ID = pm_err.post_id AND pm_err.meta_key = '_svopt_last_error')
				 WHERE p.post_type = 'attachment'
				   AND p.post_mime_type LIKE %s
				   AND p.post_status <> 'trash'
				 ORDER BY COALESCE(NULLIF(pm_synced.meta_value, ''), p.post_date_gmt) DESC, p.ID DESC
				 LIMIT %d OFFSET %d",
				$video_mime_like,
				$limit,
				$offset
			),
			ARRAY_A
		);

		$items = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$vid        = (int) $row['ID'];
				$has_ver    = ! empty( $row['opt_ver'] );
				$raw_status = isset( $row['opt_status'] ) ? (string) $row['opt_status'] : '';
				$last_err   = '';

				if ( $has_ver ) {
					$status = ( 'fast_path' === $raw_status ) ? 'fast_path' : 'transcoded';
				} elseif ( 'pending' === $raw_status ) {
					$status = 'pending';
				} elseif ( 'failed' === $raw_status ) {
					$status   = 'failed';
					$last_err = isset( $row['last_error'] ) ? sanitize_text_field( (string) $row['last_error'] ) : '';
				} else {
					$status = 'untracked';
				}

				$rel_path = isset( $row['rel_path'] ) ? ltrim( str_replace( '\\', '/', (string) $row['rel_path'] ), '/' ) : '';
				$ext      = '' !== $rel_path ? strtolower( (string) pathinfo( $rel_path, PATHINFO_EXTENSION ) ) : '';
				$title    = isset( $row['post_title'] ) ? trim( (string) $row['post_title'] ) : '';
				if ( '' === $title ) {
					$title = '' !== $rel_path ? basename( $rel_path ) : ( '#' . $vid );
				}

				$orig_bytes  = isset( $row['orig_size'] ) ? (int) $row['orig_size'] : 0;
				$opt_bytes   = isset( $row['opt_size'] ) ? (int) $row['opt_size'] : 0;
				$saved_bytes = ( $orig_bytes > 0 && $opt_bytes > 0 ) ? ( $orig_bytes - $opt_bytes ) : 0;

				$items[] = array(
					'id'           => $vid,
					'title'        => $title,
					'edit_url'     => admin_url( 'post.php?post=' . $vid . '&action=edit' ),
					'status'       => $status,
					'ext'          => $ext,
					'last_error'   => $last_err,
					'source_codec' => isset( $row['source_codec'] ) ? (string) $row['source_codec'] : '',
					'codec'        => isset( $row['opt_codec'] ) ? (string) $row['opt_codec'] : '',
					'orig_bytes'   => $orig_bytes,
					'opt_bytes'    => $opt_bytes,
					'saved_bytes'  => $saved_bytes,
					'synced_at'    => isset( $row['synced_at'] ) ? (string) $row['synced_at'] : '',
				);
			}
		}

		return array(
			'items'    => $items,
			'total'    => $total,
			'limit'    => $limit,
			'offset'   => $offset,
			'has_more' => ( $offset + count( $items ) ) < $total,
		);
	}

	/**
	 * Append human-readable byte sizes to activity video items for REST responses.
	 *
	 * @param array<int, array<string, mixed>> $items Raw activity rows.
	 * @return array<int, array<string, mixed>>
	 */
	public function format_activity_items( array $items ) {
		$formatted = array();

		foreach ( $items as $item ) {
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
			$formatted[] = $item;
		}

		return $formatted;
	}

	/**
	 * Queue a single video attachment for optimization or force re-check against current settings.
	 *
	 * @param int  $attachment_id Video attachment ID.
	 * @param bool $force_recheck When true, resets tracked optimization version so it is re-evaluated.
	 * @return array<string, mixed>|WP_Error
	 */
	public function queue_single_attachment( $attachment_id, $force_recheck = false ) {
		$attachment_id = (int) $attachment_id;
		$post          = get_post( $attachment_id );

		if (
			! $post ||
			'attachment' !== $post->post_type ||
			'trash' === $post->post_status ||
			0 !== strpos( (string) $post->post_mime_type, 'video/' )
		) {
			return new WP_Error(
				'svopt_invalid_attachment',
				__( 'Video attachment not found.', 'sidecar-video-optimizer' ),
				array( 'status' => 404 )
			);
		}

		$rel_path = ltrim( str_replace( '\\', '/', (string) get_post_meta( $attachment_id, '_wp_attached_file', true ) ), '/' );
		$abs_path = svopt_resolve_upload_path( $rel_path, true );
		if ( '' === $rel_path || '' === $abs_path || ! file_exists( $abs_path ) ) {
			return new WP_Error(
				'svopt_missing_file',
				__( 'Video file could not be located in the uploads directory.', 'sidecar-video-optimizer' ),
				array( 'status' => 404 )
			);
		}

		$settings = svopt_get_settings();
		$ext      = strtolower( (string) pathinfo( $rel_path, PATHINFO_EXTENSION ) );
		$enabled  = svopt_get_enabled_video_extensions( $settings );
		if ( ! in_array( $ext, $enabled, true ) ) {
			return new WP_Error(
				'svopt_unsupported_format',
				sprintf(
					/* translators: %s: file extension */
					__( 'The .%s format is currently disabled in Sidecar Video Optimizer settings.', 'sidecar-video-optimizer' ),
					$ext
				),
				array( 'status' => 400 )
			);
		}

		if ( $force_recheck ) {
			$existing_ver    = (string) get_post_meta( $attachment_id, '_svopt_opt_ver', true );
			$existing_status = (string) get_post_meta( $attachment_id, '_svopt_opt_status', true );
			if ( '' !== $existing_ver ) {
				update_post_meta( $attachment_id, '_svopt_prev_status', 'fast_path' === $existing_status ? 'fast_path' : 'transcoded' );
			}
			delete_post_meta( $attachment_id, '_svopt_opt_ver' );
		} elseif ( '' !== (string) get_post_meta( $attachment_id, '_svopt_opt_ver', true ) ) {
			return new WP_Error(
				'svopt_already_optimized',
				__( 'This video is already optimized. Use Force Re-check to evaluate it against current settings.', 'sidecar-video-optimizer' ),
				array( 'status' => 409 )
			);
		}

		delete_post_meta( $attachment_id, '_svopt_requeue_attempts' );
		delete_post_meta( $attachment_id, '_svopt_last_requeue_at' );
		delete_post_meta( $attachment_id, '_svopt_last_error' );
		update_post_meta( $attachment_id, '_svopt_opt_status', 'pending' );
		update_post_meta( $attachment_id, '_svopt_opt_queued_at', (string) time() );

		$job_id = $this->job_queue ? $this->job_queue->enqueue_attachment( $attachment_id, $rel_path, true ) : 0;
		if ( $job_id <= 0 ) {
			return new WP_Error(
				'svopt_queue_failed',
				__( 'Could not enqueue video into the sidecar job queue.', 'sidecar-video-optimizer' ),
				array( 'status' => 500 )
			);
		}

		wp_cache_delete( 'summary', self::STATS_CACHE_GROUP );
		wp_cache_delete( 'unprocessed_paths', self::STATS_CACHE_GROUP );

		$sidecar = $this->get_sidecar_status();

		return array(
			'ok'             => true,
			'id'             => $attachment_id,
			'status'         => 'pending',
			'mode'           => (string) ( $sidecar['mode'] ?? '' ),
			'sidecar_online' => ! empty( $sidecar['online'] ),
			'ext'            => $ext,
		);
	}

	/**
	 * Clear all optimization status/history tracking without touching video files, poster images, or posts.
	 *
	 * @return int Number of video attachments in the Media Library reset to untracked.
	 */
	public function clear_optimization_history() {
		global $wpdb;

		$video_mime_like = $wpdb->esc_like( 'video/' ) . '%';

		// Fetch video attachment IDs so postmeta object cache entries can be invalidated after resetting tracking meta.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$video_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID
				 FROM {$wpdb->posts}
				 WHERE post_type = 'attachment'
				   AND post_mime_type LIKE %s
				   AND post_status <> 'trash'",
				$video_mime_like
			)
		);

		// Reset only optimization tracking postmeta; never touch _wp_attached_file, _thumbnail_id, or poster links.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->postmeta}
				 WHERE meta_key IN ('_svopt_opt_ver', '_svopt_opt_status', '_svopt_prev_status', '_svopt_opt_codec', '_svopt_source_codec', '_svopt_opt_synced_at', '_svopt_orig_size', '_svopt_opt_size', '_svopt_saved_bytes', '_svopt_opt_queued_at', '_svopt_requeue_attempts', '_svopt_last_requeue_at', '_svopt_last_error')
				   AND post_id IN (
				       SELECT ID FROM {$wpdb->posts}
				       WHERE post_type = 'attachment'
				         AND post_mime_type LIKE %s
				   )",
				$video_mime_like
			)
		);

		if ( is_array( $video_ids ) ) {
			foreach ( $video_ids as $vid ) {
				$vid = (int) $vid;
				if ( $vid > 0 ) {
					wp_cache_delete( $vid, 'post_meta' );
				}
			}
		}

		if ( $this->job_queue ) {
			$this->job_queue->clear_history_jobs();
		}

		delete_option( self::LAST_SYNC_OPTION );
		wp_cache_delete( 'summary', self::STATS_CACHE_GROUP );
		wp_cache_delete( 'unprocessed_paths', self::STATS_CACHE_GROUP );

		return is_array( $video_ids ) ? count( $video_ids ) : 0;
	}
}
