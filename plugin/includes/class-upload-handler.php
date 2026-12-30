<?php
/**
 * Upload handler: video MIME recognition, stem-collision protection, and upload queueing.
 *
 * @package SidecarVideoOptimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SVOPT_Upload_Handler {

	/**
	 * Ratio of max_bitrate below which untagged, compliant H.264 MP4s skip full transfer in Remote Mode.
	 */
	const REMOTE_FAST_PATH_BITRATE_RATIO = 0.80;

	/**
	 * Job queue instance for remote worker mode.
	 *
	 * @var SVOPT_Job_Queue|null
	 */
	private $job_queue;

	/**
	 * Meta sync instance for immediate fast-path completion.
	 *
	 * @var SVOPT_Meta_Sync|null
	 */
	private $meta_sync;

	/**
	 * Constructor.
	 *
	 * @param SVOPT_Job_Queue|null $job_queue Optional job queue instance.
	 * @param SVOPT_Meta_Sync|null $meta_sync Optional meta sync instance.
	 */
	public function __construct( $job_queue = null, $meta_sync = null ) {
		$this->job_queue = $job_queue instanceof SVOPT_Job_Queue ? $job_queue : null;
		$this->meta_sync = $meta_sync instanceof SVOPT_Meta_Sync ? $meta_sync : null;
	}

	/**
	 * Register WordPress upload and sideload hooks.
	 */
	public function init() {
		add_filter( 'upload_mimes', array( $this, 'filter_upload_mimes' ) );
		add_filter( 'wp_check_filetype_and_ext', array( $this, 'filter_check_filetype_and_ext' ), 10, 5 );
		add_filter( 'wp_unique_filename', array( $this, 'avoid_mp4_stem_collision' ), 10, 4 );

		add_action( 'add_attachment', array( $this, 'mark_video_attachment_pending' ), 20 );
	}

	/**
	 * Check whether any supported video file already exists in a directory for a given filename stem.
	 *
	 * @param string             $dir_slashed      Target upload directory with trailing slash.
	 * @param string             $stem             Filename without extension.
	 * @param array<int, string> $video_extensions Supported lowercase video extensions.
	 * @return bool
	 */
	private function stem_has_existing_video( $dir_slashed, $stem, array $video_extensions ) {
		foreach ( $video_extensions as $v_ext ) {
			if ( file_exists( $dir_slashed . $stem . '.' . $v_ext ) || file_exists( $dir_slashed . $stem . '.' . strtoupper( $v_ext ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Prevent uploaded videos from sharing a filename stem with any existing video in the same directory.
	 *
	 * Non-MP4 uploads keep their real extension and MIME type while queued so files remain playable if
	 * optimization is delayed or the plugin is removed. Ensuring each uploaded video has a unique stem
	 * across all video extensions guarantees that converting <stem>.<ext> -> <stem>.mp4 never overwrites
	 * an unrelated .mp4 or another queued video (e.g. clip.mov alongside clip.mp4 or clip.webm).
	 *
	 * @param string        $filename                 Unique filename chosen by WordPress.
	 * @param string        $ext                      File extension (usually with leading dot).
	 * @param string        $dir                      Target directory path.
	 * @param callable|null $unique_filename_callback Custom unique filename callback, if any.
	 * @return string
	 */
	public function avoid_mp4_stem_collision( $filename, $ext, $dir, $unique_filename_callback = null ) {
		if ( null !== $unique_filename_callback || '' === (string) $filename || '' === (string) $dir ) {
			return $filename;
		}

		$raw_ext = ltrim( strtolower( (string) $ext ), '.' );
		if ( '' === $raw_ext ) {
			$raw_ext = strtolower( (string) pathinfo( (string) $filename, PATHINFO_EXTENSION ) );
		}

		$all_video_exts = array_keys( svopt_get_supported_video_formats() );
		if ( '' === $raw_ext || ! in_array( $raw_ext, $all_video_exts, true ) ) {
			return $filename;
		}

		$filename_str = (string) $filename;
		$dot_pos      = strrpos( $filename_str, '.' );
		if ( false === $dot_pos || 0 === $dot_pos ) {
			return $filename;
		}

		$base_stem   = substr( $filename_str, 0, $dot_pos );
		$actual_ext  = substr( $filename_str, $dot_pos );
		$dir_slashed = trailingslashit( (string) $dir );

		if ( ! $this->stem_has_existing_video( $dir_slashed, $base_stem, $all_video_exts ) ) {
			return $filename;
		}

		$suffix = 1;
		while ( $suffix < 10000 ) {
			$candidate = $base_stem . '-' . $suffix;
			if (
				! file_exists( $dir_slashed . $candidate . $actual_ext ) &&
				! $this->stem_has_existing_video( $dir_slashed, $candidate, $all_video_exts )
			) {
				return $candidate . $actual_ext;
			}
			$suffix++;
		}

		return $filename;
	}

	/**
	 * Register additional video MIME types for uploads.
	 *
	 * @param array<string, string> $mimes Allowed MIME types.
	 * @return array<string, string>
	 */
	public function filter_upload_mimes( $mimes ) {
		$catalog = svopt_get_supported_video_formats();
		$enabled = svopt_get_enabled_video_extensions();

		foreach ( $enabled as $ext ) {
			if ( isset( $catalog[ $ext ]['mime'] ) && ! isset( $mimes[ $ext ] ) ) {
				$mimes[ $ext ] = $catalog[ $ext ]['mime'];
			}
		}

		return $mimes;
	}

	/**
	 * Ensure WordPress recognizes supported video extensions even when finfo reports generic container MIMEs.
	 *
	 * @param array<string, mixed>       $data      Values for ext, type, and proper_filename.
	 * @param string                     $file      Full path to the file.
	 * @param string                     $filename  File name.
	 * @param array<string, string>|null $mimes     Allowed MIME types.
	 * @param string|false               $real_mime Detected MIME type or false.
	 * @return array<string, mixed>
	 */
	public function filter_check_filetype_and_ext( $data, $file, $filename, $mimes, $real_mime = false ) {
		if ( ! empty( $data['ext'] ) && ! empty( $data['type'] ) ) {
			return $data;
		}

		$ext     = strtolower( (string) pathinfo( $filename, PATHINFO_EXTENSION ) );
		$catalog = svopt_get_supported_video_formats();
		$enabled = svopt_get_enabled_video_extensions();

		if ( ! in_array( $ext, $enabled, true ) || ! isset( $catalog[ $ext ] ) ) {
			return $data;
		}

		$extra_real     = isset( $catalog[ $ext ]['extra_real_mimes'] ) && is_array( $catalog[ $ext ]['extra_real_mimes'] )
			? $catalog[ $ext ]['extra_real_mimes']
			: array();
		$specific_extra = array_values( array_diff( $extra_real, array( 'application/octet-stream' ) ) );

		$has_specific_real_mime = is_string( $real_mime ) && '' !== $real_mime && (
			0 === strpos( $real_mime, 'video/' ) ||
			$real_mime === $catalog[ $ext ]['mime'] ||
			in_array( $real_mime, $specific_extra, true )
		);

		if ( ! $has_specific_real_mime ) {
			if ( is_string( $real_mime ) && '' !== $real_mime && 'application/octet-stream' !== $real_mime ) {
				return $data;
			}
			if ( ! self::file_matches_video_magic( (string) $file, $ext ) ) {
				return $data;
			}
		}

		$data['ext']             = $ext;
		$data['type']            = $catalog[ $ext ]['mime'];
		$data['proper_filename'] = false;

		return $data;
	}

	/**
	 * Verify container magic bytes for a candidate video upload when finfo reports octet-stream or is unavailable.
	 *
	 * @param string $file_path Absolute path to temporary uploaded file.
	 * @param string $ext       Lowercase video extension key.
	 * @return bool
	 */
	private static function file_matches_video_magic( $file_path, $ext ) {
		if ( '' === $file_path || ! file_exists( $file_path ) || ! is_readable( $file_path ) ) {
			return false;
		}

		// Bounded header read for container signature verification; WP_Filesystem::get_contents() would load entire videos.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $file_path, 'rb' );
		if ( ! $handle ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		$head = fread( $handle, 4096 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );

		if ( ! is_string( $head ) || '' === $head ) {
			return false;
		}

		$len = strlen( $head );

		switch ( $ext ) {
			case 'mp4':
			case 'm4v':
			case '3gp':
			case '3g2':
				return $len >= 12 && 'ftyp' === substr( $head, 4, 4 );

			case 'mov':
				return $len >= 12 && in_array( substr( $head, 4, 4 ), array( 'ftyp', 'moov', 'mdat', 'wide', 'free', 'skip', 'pnot' ), true );

			case 'webm':
			case 'mkv':
				return 0 === strpos( $head, "\x1A\x45\xDF\xA3" );

			case 'avi':
				return $len >= 12 && 'RIFF' === substr( $head, 0, 4 ) && 'AVI ' === substr( $head, 8, 4 );

			case 'wmv':
				return 0 === strpos( $head, "\x30\x26\xB2\x75\x8E\x66\xCF\x11\xA6\xD9\x00\xAA\x00\x62\xCE\x6C" );

			case 'ogv':
				return 0 === strpos( $head, 'OggS' );

			case 'flv':
				return 0 === strpos( $head, 'FLV' );

			case 'mpg':
			case 'mpeg':
			case 'vob':
				return $len >= 4 && "\x00\x00\x01" === substr( $head, 0, 3 ) && ord( $head[3] ) >= 0xB0;

			case 'ts':
			case 'mts':
			case 'm2ts':
				if ( $len >= 377 && "\x47" === $head[0] && "\x47" === $head[188] && "\x47" === $head[376] ) {
					return true;
				}
				if ( $len >= 189 && $len < 377 && "\x47" === $head[0] && "\x47" === $head[188] ) {
					return true;
				}
				if ( $len >= 389 && "\x47" === $head[4] && "\x47" === $head[196] && "\x47" === $head[388] ) {
					return true;
				}
				if ( $len >= 197 && $len < 389 && "\x47" === $head[4] && "\x47" === $head[196] ) {
					return true;
				}
				return false;

			default:
				return false;
		}
	}

	/**
	 * Mark newly created video attachments as pending optimization when sidecar processing is enabled,
	 * passively recording a content fingerprint and deduplicating identical uploads when enabled.
	 *
	 * @param int $attachment_id Attachment post ID.
	 */
	public function mark_video_attachment_pending( $attachment_id ) {
		$attachment_id = (int) $attachment_id;
		if ( $attachment_id <= 0 ) {
			return;
		}

		$mime = (string) get_post_mime_type( $attachment_id );
		if ( 0 !== strpos( $mime, 'video/' ) ) {
			return;
		}

		if ( '' !== (string) get_post_meta( $attachment_id, '_svopt_opt_ver', true ) ) {
			return;
		}

		$rel_path        = ltrim( str_replace( '\\', '/', (string) get_post_meta( $attachment_id, '_wp_attached_file', true ) ), '/' );
		$abs_path        = svopt_resolve_upload_path( $rel_path, true );
		$incoming_bytes  = 0;
		$src_fingerprint = '';

		if ( '' !== $abs_path && file_exists( $abs_path ) ) {
			clearstatcache( true, $abs_path );
			$incoming_bytes  = (int) wp_filesize( $abs_path );
			$src_fingerprint = svopt_compute_video_fingerprint( $abs_path );
			if ( '' !== $src_fingerprint ) {
				SVOPT_Meta_Sync::add_unique_hash_meta( $attachment_id, '_svopt_src_hash', $src_fingerprint );
			}
		}

		$settings = svopt_get_settings();
		if ( empty( $settings['enabled'] ) ) {
			return;
		}

		if ( ! empty( $settings['deduplicate_uploads'] ) && '' !== $src_fingerprint && $this->meta_sync ) {
			$match = $this->meta_sync->find_duplicate_match_by_fingerprint( $src_fingerprint, $attachment_id );
			if ( is_array( $match ) && 'completed' === ( $match['type'] ?? '' ) ) {
				if ( $this->meta_sync->apply_completed_deduplication( $attachment_id, $rel_path, $incoming_bytes, $src_fingerprint, $match ) ) {
					return;
				}
			} elseif ( is_array( $match ) && 'pending' === ( $match['type'] ?? '' ) ) {
				$this->meta_sync->link_pending_deduplication( $attachment_id, $incoming_bytes, (int) $match['attachment_id'] );
				return;
			}
		}

		$sidecar   = $this->meta_sync ? $this->meta_sync->get_sidecar_status() : array();
		$is_remote = ( ! empty( $sidecar['online'] ) && 'remote' === ( $sidecar['mode'] ?? '' ) );
		if ( $is_remote && '' !== $abs_path && file_exists( $abs_path ) ) {
			$precheck = self::evaluate_remote_precheck( $abs_path, $settings );
			$can_fast = ! empty( $precheck['skip'] );

			if ( $can_fast ) {
				$existing_thumb_id   = (int) get_post_thumbnail_id( $attachment_id );
				$has_existing_poster = ( $existing_thumb_id > 0 && 'attachment' === get_post_type( $existing_thumb_id ) );
				$path_parts          = pathinfo( $abs_path );
				$poster_abs          = $path_parts['dirname'] . '/' . $path_parts['filename'] . '-poster.jpg';
				$poster_rel_path     = ( ! $has_existing_poster && file_exists( $poster_abs ) && (int) wp_filesize( $poster_abs ) > 0 )
					? ( '' !== dirname( $rel_path ) && '.' !== dirname( $rel_path ) ? dirname( $rel_path ) . '/' . basename( $poster_abs ) : basename( $poster_abs ) )
					: '';

				if ( ( empty( $settings['generate_poster'] ) || '' !== $poster_rel_path || $has_existing_poster ) && $this->meta_sync ) {
					clearstatcache( true, $abs_path );
					$filesize = (int) wp_filesize( $abs_path );
					$mtime    = (int) filemtime( $abs_path );
					$mp4_meta = $precheck['meta'];

					$this->meta_sync->sync_single_job(
						array(
							'attachment_id'   => $attachment_id,
							'rel_path'        => $rel_path,
							'poster_rel_path' => $poster_rel_path,
							'status'          => 'fast_path',
							'codec'           => 'h264',
							'source_codec'    => 'h264',
							'width'           => (int) ( $mp4_meta['width'] ?? 0 ),
							'height'          => (int) ( $mp4_meta['height'] ?? 0 ),
							'duration'        => (float) ( $mp4_meta['duration'] ?? 0 ),
							'original_size'   => $filesize,
							'size'            => $filesize,
							'mtime'           => $mtime,
							'source_rel_path' => $rel_path,
						)
					);
					return;
				}
			}
		}

		update_post_meta( $attachment_id, '_svopt_opt_status', 'pending' );
		update_post_meta( $attachment_id, '_svopt_opt_queued_at', (string) time() );

		if ( $this->job_queue ) {
			$this->job_queue->enqueue_attachment( $attachment_id );
		}

		wp_cache_delete( 'summary', SVOPT_Meta_Sync::STATS_CACHE_GROUP );
		wp_cache_delete( 'unprocessed_paths', SVOPT_Meta_Sync::STATS_CACHE_GROUP );
	}

	/**
	 * Detect our "comment=wp-optimized" ISO BMFF metadata box without reading mdat into memory.
	 *
	 * @param string $file_path Absolute path to local video file.
	 * @return bool
	 */
	public static function file_has_optimized_tag( $file_path ) {
		$info = self::inspect_mp4_metadata( $file_path );
		return ! empty( $info['has_optimized_tag'] );
	}

	/**
	 * Evaluate whether an MP4 can skip full transcoding transfer in Remote Worker Mode.
	 *
	 * @param string                    $file_path Absolute path to local video file.
	 * @param array<string, mixed>|null $settings  Optional plugin settings.
	 * @return array<string, mixed> Associative array: skip (bool), reason (string), meta (array).
	 */
	public static function evaluate_remote_precheck( $file_path, $settings = null ) {
		$info = self::inspect_mp4_metadata( $file_path );
		if ( empty( $info['valid_mp4'] ) ) {
			return array(
				'skip'   => false,
				'reason' => '',
				'meta'   => $info,
			);
		}

		if ( ! is_array( $settings ) ) {
			$settings = svopt_get_settings();
		}

		$major_brand = strtolower( trim( (string) ( $info['major_brand'] ?? '' ) ) );
		$video_codec = (string) ( $info['video_codec'] ?? '' );
		$avc_profile = (int) ( $info['avc_profile'] ?? 0 );
		$width       = (int) ( $info['width'] ?? 0 );
		$height      = (int) ( $info['height'] ?? 0 );
		$duration    = (float) ( $info['duration'] ?? 0.0 );
		$bitrate_bps = (int) ( $info['bitrate_bps'] ?? 0 );

		$cfg_max_w  = max( 16, (int) ( $settings['max_width'] ?? 1920 ) );
		$cfg_max_h  = max( 16, (int) ( $settings['max_height'] ?? 1080 ) );
		$long_edge  = max( $cfg_max_w, $cfg_max_h );
		$short_edge = min( $cfg_max_w, $cfg_max_h );
		$max_w      = ( $height > $width ) ? $short_edge : $long_edge;
		$max_h      = ( $height > $width ) ? $long_edge : $short_edge;

		$max_bitrate = max( 500000, (int) ( $settings['max_bitrate'] ?? 6000000 ) );
		$max_fps     = max( 0, (int) ( $settings['max_fps'] ?? 0 ) );
		$remove_audio = ! empty( $settings['remove_audio'] );
		$fps_val     = (float) ( $info['fps'] ?? 0.0 );
		$fps_fits    = ( $max_fps <= 0 ) || ( $fps_val > 0.0 && $fps_val <= ( (float) $max_fps + 0.5 ) );
		$audio_fits  = ( ! $remove_audio ) || empty( $info['has_audio'] );

		// PHP only knows total container bitrate (filesize * 8 / duration), so allow only
		// the configured audio track bitrate (when audio is present) plus small MP4 mux overhead.
		$audio_kbps  = ! empty( $info['has_audio'] )
			? max( 32, (int) preg_replace( '/[^0-9]/', '', (string) ( $settings['audio_bitrate'] ?? '128k' ) ) )
			: 0;
		$tag_cap_bps = $max_bitrate + ( $audio_kbps * 1000 ) + 32000;

		if ( ! empty( $info['has_optimized_tag'] ) ) {
			$dims_fit  = ( $width > 0 && $height > 0 && $width <= $max_w && $height <= $max_h );
			$rate_fits = ( $bitrate_bps <= 0 || $bitrate_bps <= $tag_cap_bps );
			if ( $dims_fit && $rate_fits && $fps_fits && $audio_fits ) {
				return array(
					'skip'   => true,
					'reason' => 'wp_optimized_tag',
					'meta'   => $info,
				);
			}

			return array(
				'skip'   => false,
				'reason' => '',
				'meta'   => $info,
			);
		}

		$compatible = (
			'qt' !== $major_brand &&
			in_array( $video_codec, array( 'avc1', 'avc3' ), true ) &&
			in_array( $avc_profile, array( 66, 77, 88, 100 ), true ) &&
			empty( $info['rotated'] ) &&
			empty( $info['full_range_color'] ) &&
			empty( $info['hdr_color'] ) &&
			$width > 0 && $height > 0 &&
			0 === ( $width % 2 ) && 0 === ( $height % 2 ) &&
			$width <= $max_w && $height <= $max_h &&
			$fps_fits &&
			$audio_fits
		);

		if ( $compatible && ! empty( $info['has_audio'] ) ) {
			$audio_ok = (
				'mp4a' === ( $info['audio_codec'] ?? '' ) &&
				in_array( (int) ( $info['audio_channels'] ?? 0 ), array( 1, 2 ), true ) &&
				in_array( (int) ( $info['audio_sample_rate'] ?? 0 ), array( 44100, 48000 ), true )
			);
			if ( ! $audio_ok ) {
				$compatible = false;
			}
		}

		$cutoff_bps = (int) floor( $max_bitrate * self::REMOTE_FAST_PATH_BITRATE_RATIO );

		if ( $compatible && $duration > 0 && $bitrate_bps > 0 && $bitrate_bps <= $cutoff_bps ) {
			return array(
				'skip'   => true,
				'reason' => 'remote_bitrate_fast_path',
				'meta'   => $info,
			);
		}

		return array(
			'skip'   => false,
			'reason' => '',
			'meta'   => $info,
		);
	}

	/**
	 * Inspect ISO BMFF / MP4 container headers without reading mdat into memory.
	 *
	 * @param string $file_path Absolute path to local video file.
	 * @return array<string, mixed>
	 */
	public static function inspect_mp4_metadata( $file_path ) {
		$info = array(
			'valid_mp4'         => false,
			'major_brand'       => '',
			'has_optimized_tag' => false,
			'filesize'          => 0,
			'duration'          => 0.0,
			'fps'               => 0.0,
			'bitrate_bps'       => 0,
			'width'             => 0,
			'height'            => 0,
			'video_codec'       => '',
			'avc_profile'       => 0,
			'rotated'           => false,
			'full_range_color'  => false,
			'hdr_color'         => false,
			'has_audio'         => false,
			'audio_codec'       => '',
			'audio_channels'    => 0,
			'audio_sample_rate' => 0,
		);

		if ( ! is_string( $file_path ) || '' === $file_path || ! file_exists( $file_path ) || ! is_readable( $file_path ) ) {
			return $info;
		}

		// Stream box headers via fseek/fread; WP_Filesystem::get_contents() would load entire multi-GB videos into memory.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $file_path, 'rb' );
		if ( ! $handle ) {
			return $info;
		}

		$moov_info = null;
		if ( 0 === fseek( $handle, 0, SEEK_END ) ) {
			$file_size        = (int) ftell( $handle );
			$info['filesize'] = $file_size;

			if ( $file_size >= 16 && 0 === fseek( $handle, 0, SEEK_SET ) ) {
				$offset = 0;
				for ( $i = 0; $i < 64 && $offset + 8 <= $file_size; $i++ ) {
					$box = self::read_mp4_box_header( $handle, $offset, $file_size );
					if ( ! $box ) {
						break;
					}
					if ( 'ftyp' === $box['type'] ) {
						$ftyp_payload = self::read_mp4_box_payload_slice( $handle, $box, 64 );
						if ( strlen( $ftyp_payload ) >= 4 ) {
							$info['major_brand'] = substr( $ftyp_payload, 0, 4 );
						}
					} elseif ( 'moov' === $box['type'] ) {
						$moov_info = $box;
					}
					if ( '' !== $info['major_brand'] && $moov_info ) {
						break;
					}
					$offset = $box['end'];
				}

				if ( $moov_info ) {
					$info['valid_mp4'] = ( '' !== $info['major_brand'] );
					$child_offset      = $moov_info['payload_start'];
					$moov_end          = $moov_info['end'];
					$max_meta_len      = 2 * 1024 * 1024;

					for ( $j = 0; $j < 128 && $child_offset + 8 <= $moov_end; $j++ ) {
						$child = self::read_mp4_box_header( $handle, $child_offset, $moov_end );
						if ( ! $child ) {
							break;
						}
						if ( 'mvhd' === $child['type'] ) {
							$mvhd = self::read_mp4_box_payload_slice( $handle, $child, 36 );
							if ( strlen( $mvhd ) >= 20 ) {
								$ver = ord( $mvhd[0] );
								if ( 0 === $ver ) {
									$parts = unpack( 'Nts/Ndur', substr( $mvhd, 12, 8 ) );
									if ( is_array( $parts ) && (int) $parts['ts'] > 0 ) {
										$info['duration'] = (float) $parts['dur'] / (float) $parts['ts'];
									}
								} elseif ( 1 === $ver && strlen( $mvhd ) >= 32 ) {
									$parts = unpack( 'Nts/Nhi/Nlo', substr( $mvhd, 20, 12 ) );
									if ( is_array( $parts ) && (int) $parts['ts'] > 0 ) {
										$dur              = ( (float) $parts['hi'] * 4294967296.0 ) + (float) $parts['lo'];
										$info['duration'] = $dur / (float) $parts['ts'];
									}
								}
							}
						} elseif ( 'udta' === $child['type'] || 'meta' === $child['type'] ) {
							$read_len = (int) min( $max_meta_len, $child['end'] - $child['start'] );
							if ( $read_len > 8 && 0 === fseek( $handle, $child['start'], SEEK_SET ) ) {
								// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
								$buf = fread( $handle, $read_len );
								if ( is_string( $buf ) && '' !== $buf ) {
									$comment = self::find_mp4_udta_comment_in_buffer( $buf );
									if ( '' !== $comment && false !== stripos( $comment, 'wp-optimized' ) ) {
										$info['has_optimized_tag'] = true;
									}
								}
							}
						} elseif ( 'trak' === $child['type'] ) {
							self::inspect_mp4_trak( $handle, $child['payload_start'], $child['end'], $info );
						}
						$child_offset = $child['end'];
					}
				}
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );

		if ( $info['duration'] > 0 && $info['filesize'] > 0 ) {
			$info['bitrate_bps'] = (int) round( ( (float) $info['filesize'] * 8.0 ) / $info['duration'] );
		}

		return $info;
	}

	/**
	 * Read a bounded slice from an MP4 box payload.
	 *
	 * @param resource             $handle  Open file handle.
	 * @param array<string, mixed> $box     Box metadata from read_mp4_box_header().
	 * @param int                  $max_len Maximum bytes to read.
	 * @return string
	 */
	private static function read_mp4_box_payload_slice( $handle, $box, $max_len ) {
		$len = (int) min( $max_len, max( 0, $box['end'] - $box['payload_start'] ) );
		if ( $len <= 0 || 0 !== fseek( $handle, $box['payload_start'], SEEK_SET ) ) {
			return '';
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		$data = fread( $handle, $len );
		return is_string( $data ) ? $data : '';
	}

	/**
	 * Inspect a trak box for tkhd rotation, hdlr track type, and stsd codec details.
	 *
	 * @param resource             $handle     Open file handle.
	 * @param int                  $trak_start Payload start offset of trak.
	 * @param int                  $trak_end   End offset of trak.
	 * @param array<string, mixed> $info       Aggregated MP4 info array (by reference).
	 */
	private static function inspect_mp4_trak( $handle, $trak_start, $trak_end, &$info ) {
		$trak_rotated  = false;
		$trak_duration = 0.0;
		$handler_type  = '';
		$stsd_box      = null;
		$stsz_box      = null;
		$pos           = $trak_start;

		for ( $i = 0; $i < 32 && $pos + 8 <= $trak_end; $i++ ) {
			$box = self::read_mp4_box_header( $handle, $pos, $trak_end );
			if ( ! $box ) {
				break;
			}
			if ( 'tkhd' === $box['type'] ) {
				$tkhd = self::read_mp4_box_payload_slice( $handle, $box, 96 );
				if ( strlen( $tkhd ) >= 76 ) {
					$ver     = ord( $tkhd[0] );
					$mat_off = ( 0 === $ver ) ? 40 : 52;
					if ( strlen( $tkhd ) >= $mat_off + 36 ) {
						$mat = unpack( 'Na/Nb/Nu1/Nd/Ne', substr( $tkhd, $mat_off, 20 ) );
						if ( is_array( $mat ) ) {
							$a = (int) $mat['a'];
							$b = (int) $mat['b'];
							$d = (int) $mat['d'];
							$e = (int) $mat['e'];
							// Identity / unrotated scale matrices have positive a, e (< 0x80000000) and zero b, d.
							if ( ! ( $a > 0 && $a < 0x80000000 && 0 === $b && 0 === $d && $e > 0 && $e < 0x80000000 ) ) {
								$trak_rotated = true;
							}
						}
					}
				}
			} elseif ( 'mdia' === $box['type'] ) {
				$mdia_pos = $box['payload_start'];
				$mdia_end = $box['end'];
				for ( $j = 0; $j < 32 && $mdia_pos + 8 <= $mdia_end; $j++ ) {
					$mbox = self::read_mp4_box_header( $handle, $mdia_pos, $mdia_end );
					if ( ! $mbox ) {
						break;
					}
					if ( 'mdhd' === $mbox['type'] ) {
						$mdhd = self::read_mp4_box_payload_slice( $handle, $mbox, 36 );
						if ( strlen( $mdhd ) >= 20 ) {
							$ver = ord( $mdhd[0] );
							if ( 0 === $ver ) {
								$parts = unpack( 'Nts/Ndur', substr( $mdhd, 12, 8 ) );
								if ( is_array( $parts ) && (int) $parts['ts'] > 0 ) {
									$trak_duration = (float) $parts['dur'] / (float) $parts['ts'];
								}
							} elseif ( 1 === $ver && strlen( $mdhd ) >= 32 ) {
								$parts = unpack( 'Nts/Nhi/Nlo', substr( $mdhd, 20, 12 ) );
								if ( is_array( $parts ) && (int) $parts['ts'] > 0 ) {
									$dur           = ( (float) $parts['hi'] * 4294967296.0 ) + (float) $parts['lo'];
									$trak_duration = $dur / (float) $parts['ts'];
								}
							}
						}
					} elseif ( 'hdlr' === $mbox['type'] ) {
						$hdlr = self::read_mp4_box_payload_slice( $handle, $mbox, 24 );
						if ( strlen( $hdlr ) >= 12 ) {
							$handler_type = substr( $hdlr, 8, 4 );
						}
					} elseif ( 'minf' === $mbox['type'] ) {
						$minf_pos = $mbox['payload_start'];
						$minf_end = $mbox['end'];
						for ( $k = 0; $k < 32 && $minf_pos + 8 <= $minf_end; $k++ ) {
							$nbox = self::read_mp4_box_header( $handle, $minf_pos, $minf_end );
							if ( ! $nbox ) {
								break;
							}
							if ( 'stbl' === $nbox['type'] ) {
								$stbl_pos = $nbox['payload_start'];
								$stbl_end = $nbox['end'];
								for ( $m = 0; $m < 32 && $stbl_pos + 8 <= $stbl_end; $m++ ) {
									$sbox = self::read_mp4_box_header( $handle, $stbl_pos, $stbl_end );
									if ( ! $sbox ) {
										break;
									}
									if ( 'stsd' === $sbox['type'] ) {
										$stsd_box = $sbox;
									} elseif ( 'stsz' === $sbox['type'] ) {
										$stsz_box = $sbox;
									}
									if ( $stsd_box && $stsz_box ) {
										break;
									}
									$stbl_pos = $sbox['end'];
								}
							}
							$minf_pos = $nbox['end'];
						}
					}
					$mdia_pos = $mbox['end'];
				}
			}
			$pos = $box['end'];
		}

		if ( ! $stsd_box || ! in_array( $handler_type, array( 'vide', 'soun' ), true ) ) {
			return;
		}

		$stsd = self::read_mp4_box_payload_slice( $handle, $stsd_box, 65536 );
		if ( strlen( $stsd ) < 16 ) {
			return;
		}

		$entry_hdr = unpack( 'Nsize/a4codec', substr( $stsd, 8, 8 ) );
		if ( ! is_array( $entry_hdr ) ) {
			return;
		}
		$entry_size  = (int) $entry_hdr['size'];
		$entry_codec = (string) $entry_hdr['codec'];
		$entry_end   = min( strlen( $stsd ), 8 + max( 8, $entry_size ) );

		if ( 'vide' === $handler_type && '' === $info['video_codec'] ) {
			$info['video_codec'] = $entry_codec;
			$info['rotated']     = $trak_rotated;
			if ( 8 + 36 <= $entry_end ) {
				$dims = unpack( 'nw/nh', substr( $stsd, 8 + 32, 4 ) );
				if ( is_array( $dims ) ) {
					$info['width']  = (int) $dims['w'];
					$info['height'] = (int) $dims['h'];
				}
			}
			$sub_pos = 8 + 86;
			for ( $s = 0; $s < 32 && $sub_pos + 8 <= $entry_end; $s++ ) {
				$shdr = unpack( 'Nsize/a4type', substr( $stsd, $sub_pos, 8 ) );
				if ( ! is_array( $shdr ) || (int) $shdr['size'] < 8 || $sub_pos + (int) $shdr['size'] > $entry_end ) {
					break;
				}
				$ssize = (int) $shdr['size'];
				$stype = (string) $shdr['type'];
				if ( 'avcC' === $stype && $ssize >= 12 ) {
					$info['avc_profile'] = ord( $stsd[ $sub_pos + 9 ] );
				} elseif ( 'colr' === $stype && $ssize >= 19 && 'nclx' === substr( $stsd, $sub_pos + 8, 4 ) ) {
					$trc_parts = unpack( 'ntrc', substr( $stsd, $sub_pos + 14, 2 ) );
					if ( is_array( $trc_parts ) && in_array( (int) $trc_parts['trc'], array( 15, 16, 18 ), true ) ) {
						$info['hdr_color'] = true;
					}
					if ( 0 !== ( ord( $stsd[ $sub_pos + 18 ] ) & 0x80 ) ) {
						$info['full_range_color'] = true;
					}
				} elseif ( in_array( $stype, array( 'dvcC', 'dvvC', 'dvwC' ), true ) ) {
					$info['hdr_color'] = true;
				}
				$sub_pos += $ssize;
			}
			if ( $stsz_box ) {
				$stsz = self::read_mp4_box_payload_slice( $handle, $stsz_box, 12 );
				if ( strlen( $stsz ) >= 12 ) {
					$sc_parts     = unpack( 'Ncount', substr( $stsz, 8, 4 ) );
					$sample_count = is_array( $sc_parts ) ? (int) $sc_parts['count'] : 0;
					$eff_dur      = $trak_duration > 0.0 ? $trak_duration : (float) $info['duration'];
					if ( $sample_count > 0 && $eff_dur > 0.0 ) {
						$info['fps'] = round( (float) $sample_count / $eff_dur, 3 );
					}
				}
			}
		} elseif ( 'soun' === $handler_type && ! $info['has_audio'] ) {
			$info['has_audio']   = true;
			$info['audio_codec'] = $entry_codec;
			if ( 8 + 36 <= $entry_end ) {
				$ch = unpack( 'nch', substr( $stsd, 8 + 24, 2 ) );
				$sr = unpack( 'Nsr', substr( $stsd, 8 + 32, 4 ) );
				if ( is_array( $ch ) ) {
					$info['audio_channels'] = (int) $ch['ch'];
				}
				if ( is_array( $sr ) ) {
					$info['audio_sample_rate'] = ( (int) $sr['sr'] ) >> 16;
				}
			}
		}
	}

	/**
	 * Read an ISO BMFF / QuickTime box header at a given file offset.
	 *
	 * @param resource $handle Open binary file handle.
	 * @param int      $offset Start byte offset of box.
	 * @param int      $limit  Upper bound offset.
	 * @return array<string, mixed>|null
	 */
	private static function read_mp4_box_header( $handle, $offset, $limit ) {
		if ( $offset < 0 || $offset + 8 > $limit || 0 !== fseek( $handle, $offset, SEEK_SET ) ) {
			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		$hdr = fread( $handle, 8 );
		if ( ! is_string( $hdr ) || 8 !== strlen( $hdr ) ) {
			return null;
		}

		$unpacked = unpack( 'Nsize/a4type', $hdr );
		if ( ! is_array( $unpacked ) ) {
			return null;
		}

		$size     = (int) $unpacked['size'];
		$type     = (string) $unpacked['type'];
		$hdr_size = 8;

		if ( 1 === $size ) {
			if ( $offset + 16 > $limit ) {
				return null;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$ext_hdr = fread( $handle, 8 );
			if ( ! is_string( $ext_hdr ) || 8 !== strlen( $ext_hdr ) ) {
				return null;
			}
			$parts = unpack( 'Nhi/Nlo', $ext_hdr );
			if ( ! is_array( $parts ) ) {
				return null;
			}
			$size     = ( (int) $parts['hi'] * 4294967296 ) + (int) $parts['lo'];
			$hdr_size = 16;
		} elseif ( 0 === $size ) {
			$size = $limit - $offset;
		}

		if ( $size < $hdr_size || $offset + $size > $limit ) {
			return null;
		}

		return array(
			'type'          => $type,
			'start'         => $offset,
			'payload_start' => $offset + $hdr_size,
			'end'           => $offset + $size,
		);
	}

	/**
	 * Recursively extract ©cmt comment metadata from an in-memory udta/meta buffer.
	 *
	 * @param string $buf Binary box buffer.
	 * @return string
	 */
	private static function find_mp4_udta_comment_in_buffer( $buf ) {
		$len         = strlen( $buf );
		$comment_tag = chr( 0xA9 ) . 'cmt';

		$walk = function ( $start, $end, $depth ) use ( &$walk, $buf, $comment_tag ) {
			if ( $depth > 8 ) {
				return '';
			}
			$pos = $start;
			for ( $count = 0; $count < 256 && $pos + 8 <= $end; $count++ ) {
				$hdr = unpack( 'Nsize/a4type', substr( $buf, $pos, 8 ) );
				if ( ! is_array( $hdr ) ) {
					break;
				}
				$size     = (int) $hdr['size'];
				$type     = (string) $hdr['type'];
				$hdr_size = 8;

				if ( 1 === $size ) {
					if ( $pos + 16 > $end ) {
						break;
					}
					$parts = unpack( 'Nhi/Nlo', substr( $buf, $pos + 8, 8 ) );
					if ( ! is_array( $parts ) ) {
						break;
					}
					$size     = ( (int) $parts['hi'] * 4294967296 ) + (int) $parts['lo'];
					$hdr_size = 16;
				} elseif ( 0 === $size ) {
					$size = $end - $pos;
				}

				if ( $size < $hdr_size || $pos + $size > $end ) {
					break;
				}

				$payload_start = $pos + $hdr_size;
				$box_end       = $pos + $size;

				if ( 'udta' === $type || 'ilst' === $type ) {
					$found = $walk( $payload_start, $box_end, $depth + 1 );
					if ( '' !== $found ) {
						return $found;
					}
				} elseif ( 'meta' === $type ) {
					if ( $payload_start + 4 <= $box_end && "\x00\x00\x00\x00" === substr( $buf, $payload_start, 4 ) ) {
						$found = $walk( $payload_start + 4, $box_end, $depth + 1 );
						if ( '' !== $found ) {
							return $found;
						}
					}
					$found = $walk( $payload_start, $box_end, $depth + 1 );
					if ( '' !== $found ) {
						return $found;
					}
				} elseif ( $comment_tag === $type ) {
					$found = self::extract_comment_from_cmt_box( substr( $buf, $payload_start, $box_end - $payload_start ) );
					if ( '' !== $found ) {
						return $found;
					}
				}

				$pos = $box_end;
			}
			return '';
		};

		return $walk( 0, $len, 0 );
	}

	/**
	 * Extract UTF-8 comment string from an MP4/QuickTime ©cmt box payload.
	 *
	 * @param string $payload Raw ©cmt payload bytes.
	 * @return string
	 */
	private static function extract_comment_from_cmt_box( $payload ) {
		$len = strlen( $payload );
		$pos = 0;

		while ( $pos + 8 <= $len ) {
			$hdr = unpack( 'Nsize/a4type', substr( $payload, $pos, 8 ) );
			if ( ! is_array( $hdr ) ) {
				break;
			}
			$size = (int) $hdr['size'];
			$type = (string) $hdr['type'];
			if ( $size < 8 || $pos + $size > $len ) {
				break;
			}
			if ( 'data' === $type && $size > 16 ) {
				return substr( $payload, $pos + 16, $size - 16 );
			}
			$pos += $size;
		}

		// Fallback for classic QuickTime ©cmt text atom: 2-byte length + 2-byte language + string.
		if ( $len > 4 ) {
			$str_len_arr = unpack( 'nlen', substr( $payload, 0, 2 ) );
			$str_len     = is_array( $str_len_arr ) ? (int) $str_len_arr['len'] : 0;
			if ( $str_len > 0 && 4 + $str_len <= $len ) {
				return substr( $payload, 4, $str_len );
			}
		}

		return '';
	}
}
