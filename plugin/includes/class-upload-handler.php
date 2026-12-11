<?php
/**
 * Upload handler: MIME types and Gutenberg/REST-safe MP4 renaming.
 *
 * @package SidecarVideoOptimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SVOPT_Upload_Handler {

	/**
	 * Register WordPress upload and sideload hooks.
	 */
	public function init() {
		add_filter( 'upload_mimes', array( $this, 'filter_upload_mimes' ) );
		add_filter( 'wp_check_filetype_and_ext', array( $this, 'filter_check_filetype_and_ext' ), 10, 5 );

		// Hook both upload and sideload (do NOT use wp_handle_upload_prefilter, which Gutenberg REST bypasses).
		add_filter( 'wp_handle_upload', array( $this, 'rename_uploaded_video_to_mp4' ) );
		add_filter( 'wp_handle_sideload', array( $this, 'rename_uploaded_video_to_mp4' ) );
		add_action( 'add_attachment', array( $this, 'mark_video_attachment_pending' ), 20 );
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

		if ( is_string( $real_mime ) && '' !== $real_mime ) {
			$extra_real   = isset( $catalog[ $ext ]['extra_real_mimes'] ) && is_array( $catalog[ $ext ]['extra_real_mimes'] )
				? $catalog[ $ext ]['extra_real_mimes']
				: array();
			$allowed_real = (
				0 === strpos( $real_mime, 'video/' ) ||
				$real_mime === $catalog[ $ext ]['mime'] ||
				in_array( $real_mime, $extra_real, true )
			);
			if ( ! $allowed_real ) {
				return $data;
			}
		}

		$data['ext']             = $ext;
		$data['type']            = $catalog[ $ext ]['mime'];
		$data['proper_filename'] = $filename;

		return $data;
	}

	/**
	 * Rename non-MP4 video uploads to a unique .mp4 filename without appending cache-busting parameters.
	 *
	 * @param array<string, mixed> $upload Upload result array (file, url, type, error).
	 * @return array<string, mixed>
	 */
	public function rename_uploaded_video_to_mp4( $upload ) {
		if ( ! is_array( $upload ) || ! empty( $upload['error'] ) || empty( $upload['file'] ) ) {
			return $upload;
		}

		$file = (string) $upload['file'];
		if ( ! file_exists( $file ) ) {
			return $upload;
		}

		$path_parts = pathinfo( $file );
		$ext        = isset( $path_parts['extension'] ) ? strtolower( $path_parts['extension'] ) : '';
		$enabled    = svopt_get_enabled_video_extensions();

		if ( 'mp4' === $ext || ! in_array( $ext, $enabled, true ) ) {
			return $upload;
		}

		$dir         = $path_parts['dirname'];
		$desired_mp4 = $path_parts['filename'] . '.mp4';
		$unique_mp4  = wp_unique_filename( $dir, $desired_mp4 );
		$new_file    = trailingslashit( $dir ) . $unique_mp4;

		$fs = svopt_get_filesystem();
		if ( ! $fs || ! $fs->move( $file, $new_file, false ) ) {
			return $upload;
		}

		$old_basename = basename( $file );
		$upload['file'] = $new_file;
		$upload['type'] = 'video/mp4';

		if ( ! empty( $upload['url'] ) ) {
			$url_dir = substr( $upload['url'], 0, (int) strrpos( $upload['url'], '/' ) + 1 );
			if ( '' !== $url_dir ) {
				$upload['url'] = $url_dir . rawurlencode( $unique_mp4 );
			} else {
				$upload['url'] = str_replace( $old_basename, $unique_mp4, $upload['url'] );
			}
		}

		return $upload;
	}

	/**
	 * Mark newly created video attachments as pending optimization when sidecar processing is enabled.
	 *
	 * @param int $attachment_id Attachment post ID.
	 */
	public function mark_video_attachment_pending( $attachment_id ) {
		$attachment_id = (int) $attachment_id;
		if ( $attachment_id <= 0 ) {
			return;
		}

		$settings = svopt_get_settings();
		if ( empty( $settings['enabled'] ) ) {
			return;
		}

		$mime = (string) get_post_mime_type( $attachment_id );
		if ( 0 !== strpos( $mime, 'video/' ) ) {
			return;
		}

		if ( '' !== (string) get_post_meta( $attachment_id, '_svopt_opt_ver', true ) ) {
			return;
		}

		update_post_meta( $attachment_id, '_svopt_opt_status', 'pending' );
		update_post_meta( $attachment_id, '_svopt_opt_queued_at', (string) time() );
		wp_cache_delete( 'summary', SVOPT_Meta_Sync::STATS_CACHE_GROUP );
		wp_cache_delete( 'unprocessed_paths', SVOPT_Meta_Sync::STATS_CACHE_GROUP );
	}
}
