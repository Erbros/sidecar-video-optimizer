<?php
/**
 * Admin settings page, shared JSON config writer, and sync status controls.
 *
 * @package SidecarVideoOptimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SVOPT_Admin_Settings {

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
	 * Register WordPress admin hooks.
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'register_settings_page' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_init', array( $this, 'ensure_cron_scheduled' ) );
		add_action( 'admin_init', array( $this, 'maybe_ensure_config_file' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		add_action( 'admin_post_svopt_process_queue', array( $this, 'handle_manual_queue_sync' ) );
		add_action( 'admin_post_svopt_trigger_scan', array( $this, 'handle_manual_scan_trigger' ) );
		add_action( 'add_option_' . SVOPT_OPTION_KEY, array( $this, 'on_settings_added' ), 10, 2 );
		add_action( 'update_option_' . SVOPT_OPTION_KEY, array( $this, 'on_settings_updated' ), 10, 2 );
		add_action( 'admin_notices', array( $this, 'render_admin_notices' ) );
		add_filter( 'manage_media_columns', array( $this, 'add_media_library_column' ) );
		add_action( 'manage_media_custom_column', array( $this, 'render_media_library_column' ), 10, 2 );
	}

	/**
	 * Ensure the 1-minute WP-Cron schedule stays registered without running checks on frontend requests.
	 */
	public function ensure_cron_scheduled() {
		if ( ! wp_next_scheduled( SVOPT_CRON_HOOK ) ) {
			wp_schedule_event( time() + 60, 'svopt_every_minute', SVOPT_CRON_HOOK );
		}
	}

	/**
	 * Self-heal missing config JSON once the uploads directory becomes writable.
	 */
	public function maybe_ensure_config_file() {
		if ( wp_doing_ajax() || wp_doing_cron() ) {
			return;
		}

		$paths = svopt_get_upload_paths();
		if ( ! file_exists( $paths['config_file'] ) && wp_is_writable( $paths['basedir'] ) ) {
			self::write_config_file( svopt_get_settings() );
		}
	}

	/**
	 * Enqueue dashboard styles and live polling script for the settings page.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 */
	public function enqueue_admin_assets( $hook_suffix ) {
		if ( 'upload.php' === $hook_suffix ) {
			wp_enqueue_style(
				'svopt-admin-dashboard',
				plugins_url( 'assets/css/admin-dashboard.css', SVOPT_PLUGIN_FILE ),
				array(),
				SVOPT_VERSION
			);
			return;
		}

		if ( 'settings_page_sidecar-video-optimizer' !== $hook_suffix ) {
			return;
		}

		wp_enqueue_style(
			'svopt-admin-dashboard',
			plugins_url( 'assets/css/admin-dashboard.css', SVOPT_PLUGIN_FILE ),
			array(),
			SVOPT_VERSION
		);

		wp_enqueue_script(
			'svopt-admin-dashboard',
			plugins_url( 'assets/js/admin-dashboard.js', SVOPT_PLUGIN_FILE ),
			array( 'wp-api-fetch', 'wp-i18n' ),
			SVOPT_VERSION,
			true
		);

		wp_set_script_translations( 'svopt-admin-dashboard', 'sidecar-video-optimizer' );

		wp_add_inline_script(
			'svopt-admin-dashboard',
			'window.svoptDashboardConfig = ' . wp_json_encode(
				array(
					'pollActiveMs' => 4000,
					'pollIdleMs'   => 10000,
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Add Settings -> Sidecar Video Optimizer menu entry.
	 */
	public function register_settings_page() {
		add_options_page(
			__( 'Sidecar Video Optimizer', 'sidecar-video-optimizer' ),
			__( 'Sidecar Video Optimizer', 'sidecar-video-optimizer' ),
			'manage_options',
			'sidecar-video-optimizer',
			array( $this, 'render_settings_page' )
		);
	}

	/**
	 * Register Settings API sections and fields.
	 */
	public function register_settings() {
		register_setting(
			'svopt_settings_group',
			SVOPT_OPTION_KEY,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_settings' ),
				'default'           => svopt_get_default_settings(),
			)
		);

		add_settings_section(
			'svopt_transcode_section',
			__( 'Transcoding & Sidecar Settings', 'sidecar-video-optimizer' ),
			function () {
				echo '<p>' . esc_html__( 'These settings are written to /uploads/.sidecar-video-optimizer-config.json and read by the Docker sidecar before processing each video.', 'sidecar-video-optimizer' ) . '</p>';
			},
			'sidecar-video-optimizer'
		);

		$this->add_checkbox_field(
			'enabled',
			__( 'Enable Sidecar Processing', 'sidecar-video-optimizer' ),
			'svopt_transcode_section',
			__( 'Allow the Docker sidecar to optimize newly uploaded videos.', 'sidecar-video-optimizer' )
		);
		$this->add_checkbox_field(
			'scan_existing_on_start',
			__( 'Scan Existing Videos on Container Startup', 'sidecar-video-optimizer' ),
			'svopt_transcode_section',
			__( 'When enabled, the sidecar scans the entire /uploads directory every time the container starts, including older pre-existing videos. Leave disabled to optimize only newly uploaded videos (with automatic recovery for uploads missed during container restarts).', 'sidecar-video-optimizer' )
		);
		$this->add_number_field(
			'max_width',
			__( 'Max Landscape Width (px)', 'sidecar-video-optimizer' ),
			'svopt_transcode_section',
			320,
			3840,
			__( 'Maximum width in pixels for landscape videos (portrait videos swap width and height limits automatically).', 'sidecar-video-optimizer' )
		);
		$this->add_number_field(
			'max_height',
			__( 'Max Landscape Height (px)', 'sidecar-video-optimizer' ),
			'svopt_transcode_section',
			240,
			2160,
			__( 'Maximum height in pixels for landscape videos. Default 1080 limits output to Full HD (1920x1080).', 'sidecar-video-optimizer' )
		);
		$this->add_mbps_field(
			'max_bitrate',
			__( 'Fast-Path Max Bitrate (Mbps)', 'sidecar-video-optimizer' ),
			'svopt_transcode_section',
			0.5,
			50,
			0.5,
			__( 'Skip re-encoding and approve existing H.264 MP4 uploads directly when their bitrate is at or below this threshold (0.5–50 Mbps; default 6.0 Mbps).', 'sidecar-video-optimizer' )
		);
		$this->add_number_field(
			'crf',
			__( 'CPU Quality (CRF, lower = higher quality)', 'sidecar-video-optimizer' ),
			'svopt_transcode_section',
			14,
			35,
			__( 'Constant Rate Factor for libx264 CPU encoding (14–35). Lower gives better quality and larger files; 22–24 is ideal for web video.', 'sidecar-video-optimizer' )
		);
		$this->add_number_field(
			'vaapi_qp',
			__( 'VAAPI Quality (QP, lower = higher quality)', 'sidecar-video-optimizer' ),
			'svopt_transcode_section',
			14,
			35,
			__( 'Quantization parameter for Intel VAAPI hardware encoding (14–35). Lower gives higher quality; 23–25 balances speed and size.', 'sidecar-video-optimizer' )
		);
		$this->add_mbps_field(
			'transcode_max_bitrate',
			__( 'Transcode Max Bitrate (Mbps)', 'sidecar-video-optimizer' ),
			'svopt_transcode_section',
			0.5,
			50,
			0.5,
			__( 'Maximum video bitrate ceiling during CPU and VAAPI transcoding (0.5–50 Mbps; default 6.0 Mbps). Prevents re-encoded files from growing oversized.', 'sidecar-video-optimizer' )
		);
		$this->add_checkbox_field(
			'prefer_vaapi',
			__( 'Prefer Intel VAAPI Hardware Acceleration', 'sidecar-video-optimizer' ),
			'svopt_transcode_section',
			__( 'Use Intel Quick Sync (/dev/dri/renderD128) when available, with automatic fallback to CPU libx264.', 'sidecar-video-optimizer' )
		);
		$this->add_select_field(
			'audio_bitrate',
			__( 'AAC Audio Bitrate', 'sidecar-video-optimizer' ),
			'svopt_transcode_section',
			array(
				'96k'  => __( '96 kbps', 'sidecar-video-optimizer' ),
				'128k' => __( '128 kbps (Recommended)', 'sidecar-video-optimizer' ),
				'192k' => __( '192 kbps', 'sidecar-video-optimizer' ),
			),
			__( 'All audio tracks are normalized to 48 kHz stereo AAC for Safari and iOS compatibility.', 'sidecar-video-optimizer' )
		);

		add_settings_section(
			'svopt_formats_section',
			__( 'Supported Video Formats', 'sidecar-video-optimizer' ),
			function () {
				echo '<p>' . esc_html__( 'Select which video formats the sidecar should optimize. Checked non-MP4 formats are also permitted for WordPress upload and automatically renamed to .mp4 on upload.', 'sidecar-video-optimizer' ) . '</p>';
			},
			'sidecar-video-optimizer'
		);

		add_settings_field(
			'svopt_allowed_extensions',
			__( 'Allowed Video Formats', 'sidecar-video-optimizer' ),
			array( $this, 'render_video_formats_field' ),
			'sidecar-video-optimizer',
			'svopt_formats_section'
		);

		add_settings_section(
			'svopt_poster_section',
			__( 'Poster & Media Library Integration', 'sidecar-video-optimizer' ),
			function () {
				echo '<p>' . esc_html__( 'Control automatic poster frame extraction, post Featured Images, and Media Library visibility.', 'sidecar-video-optimizer' ) . '</p>';
			},
			'sidecar-video-optimizer'
		);

		$this->add_checkbox_field(
			'generate_poster',
			__( 'Generate Poster Image (-poster.jpg)', 'sidecar-video-optimizer' ),
			'svopt_poster_section',
			__( 'Extract a JPG frame for video posters and Media Library thumbnails.', 'sidecar-video-optimizer' )
		);
		$this->add_number_field(
			'poster_position_percent',
			__( 'Poster Frame Position (%)', 'sidecar-video-optimizer' ),
			'svopt_poster_section',
			0,
			95,
			__( 'Position in the video (0–95%) where the poster frame is captured.', 'sidecar-video-optimizer' )
		);
		$this->add_checkbox_field(
			'auto_featured_image',
			__( 'Set Poster as Post Featured Image (if unset)', 'sidecar-video-optimizer' ),
			'svopt_poster_section',
			__( 'Automatically assign the generated poster as a post\'s Featured Image when none is set.', 'sidecar-video-optimizer' )
		);
		$this->add_checkbox_field(
			'hide_posters_in_media_library',
			__( 'Hide Generated Posters from Media Library', 'sidecar-video-optimizer' ),
			'svopt_poster_section',
			__( 'Keep auto-generated -poster.jpg attachments hidden in the Media Library grid and list.', 'sidecar-video-optimizer' )
		);
	}

	/**
	 * Helper to register a checkbox field.
	 *
	 * @param string $key         Option key.
	 * @param string $label       Field label.
	 * @param string $section     Section ID.
	 * @param string $description Optional field description.
	 */
	private function add_checkbox_field( $key, $label, $section, $description = '' ) {
		add_settings_field(
			'svopt_' . $key,
			$label,
			function () use ( $key, $description ) {
				$settings = svopt_get_settings();
				$checked  = ! empty( $settings[ $key ] );
				?>
				<input type="checkbox" id="<?php echo esc_attr( 'svopt_' . $key ); ?>" name="<?php echo esc_attr( SVOPT_OPTION_KEY . '[' . $key . ']' ); ?>" value="1" <?php checked( $checked, true ); ?> />
				<?php if ( '' !== $description ) : ?>
					<p class="description"><?php echo esc_html( $description ); ?></p>
				<?php endif; ?>
				<?php
			},
			'sidecar-video-optimizer',
			$section
		);
	}

	/**
	 * Helper to register a numeric input field.
	 *
	 * @param string $key         Option key.
	 * @param string $label       Field label.
	 * @param string $section     Section ID.
	 * @param int    $min         Minimum allowed value.
	 * @param int    $max         Maximum allowed value.
	 * @param string $description Optional field description.
	 * @param string $input_class Optional input CSS class.
	 */
	private function add_number_field( $key, $label, $section, $min, $max, $description = '', $input_class = 'small-text' ) {
		add_settings_field(
			'svopt_' . $key,
			$label,
			function () use ( $key, $min, $max, $description, $input_class ) {
				$settings = svopt_get_settings();
				$val      = isset( $settings[ $key ] ) ? (int) $settings[ $key ] : 0;
				?>
				<input type="number" class="<?php echo esc_attr( $input_class ); ?>" id="<?php echo esc_attr( 'svopt_' . $key ); ?>" name="<?php echo esc_attr( SVOPT_OPTION_KEY . '[' . $key . ']' ); ?>" value="<?php echo esc_attr( (string) $val ); ?>" min="<?php echo esc_attr( (string) (int) $min ); ?>" max="<?php echo esc_attr( (string) (int) $max ); ?>" />
				<?php if ( '' !== $description ) : ?>
					<p class="description"><?php echo esc_html( $description ); ?></p>
				<?php endif; ?>
				<?php
			},
			'sidecar-video-optimizer',
			$section
		);
	}

	/**
	 * Helper to register a select dropdown field.
	 *
	 * @param string               $key         Option key.
	 * @param string               $label       Field label.
	 * @param string               $section     Section ID.
	 * @param array<string,string> $choices     Value => label choices.
	 * @param string               $description Optional field description.
	 */
	private function add_select_field( $key, $label, $section, $choices, $description = '' ) {
		add_settings_field(
			'svopt_' . $key,
			$label,
			function () use ( $key, $choices, $description ) {
				$settings = svopt_get_settings();
				$current  = isset( $settings[ $key ] ) ? (string) $settings[ $key ] : '';
				?>
				<select id="<?php echo esc_attr( 'svopt_' . $key ); ?>" name="<?php echo esc_attr( SVOPT_OPTION_KEY . '[' . $key . ']' ); ?>">
					<?php foreach ( $choices as $value => $text ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $current, $value ); ?>><?php echo esc_html( $text ); ?></option>
					<?php endforeach; ?>
				</select>
				<?php if ( '' !== $description ) : ?>
					<p class="description"><?php echo esc_html( $description ); ?></p>
				<?php endif; ?>
				<?php
			},
			'sidecar-video-optimizer',
			$section
		);
	}

	/**
	 * Helper to register a Mbps bitrate input with +/- stepper buttons and a 1-minute filesize estimate.
	 *
	 * @param string $key         Option key (stored internally in bps).
	 * @param string $label       Field label.
	 * @param string $section     Section ID.
	 * @param float  $min_mbps    Minimum allowed Mbps.
	 * @param float  $max_mbps    Maximum allowed Mbps.
	 * @param float  $step_mbps   Stepper increment in Mbps.
	 * @param string $description Optional field description.
	 */
	private function add_mbps_field( $key, $label, $section, $min_mbps, $max_mbps, $step_mbps, $description = '' ) {
		add_settings_field(
			'svopt_' . $key,
			$label,
			function () use ( $key, $label, $min_mbps, $max_mbps, $step_mbps, $description ) {
				$settings       = svopt_get_settings();
				$bps            = isset( $settings[ $key ] ) ? (int) $settings[ $key ] : 6000000;
				$mbps           = max( (float) $min_mbps, min( (float) $max_mbps, round( $bps / 1000000, 1 ) ) );
				$mbps_formatted = number_format( $mbps, 1, '.', '' );
				$audio_raw      = isset( $settings['audio_bitrate'] ) ? (string) $settings['audio_bitrate'] : '128k';
				$audio_kbps     = max( 32, (int) preg_replace( '/[^0-9]/', '', $audio_raw ) );
				$est_mb         = ( ( ( $mbps * 1000.0 ) + (float) $audio_kbps ) * 60.0 ) / 8000.0;
				$input_id       = 'svopt_' . $key . '_mbps';
				$est_id         = 'svopt_' . $key . '_estimate';
				?>
				<div class="svopt-mbps-control">
					<button
						type="button"
						class="button svopt-step-btn"
						data-svopt-step="<?php echo esc_attr( '-' . (string) $step_mbps ); ?>"
						data-svopt-target="<?php echo esc_attr( $input_id ); ?>"
						aria-label="<?php echo esc_attr( sprintf( /* translators: %s: field label */ __( 'Decrease %s', 'sidecar-video-optimizer' ), $label ) ); ?>"
					>−</button>
					<input
						type="number"
						class="small-text svopt-mbps-input"
						id="<?php echo esc_attr( $input_id ); ?>"
						name="<?php echo esc_attr( SVOPT_OPTION_KEY . '[' . $key . '_mbps]' ); ?>"
						value="<?php echo esc_attr( $mbps_formatted ); ?>"
						min="<?php echo esc_attr( (string) $min_mbps ); ?>"
						max="<?php echo esc_attr( (string) $max_mbps ); ?>"
						step="<?php echo esc_attr( (string) $step_mbps ); ?>"
						data-svopt-estimate-target="<?php echo esc_attr( $est_id ); ?>"
					/>
					<button
						type="button"
						class="button svopt-step-btn"
						data-svopt-step="<?php echo esc_attr( (string) $step_mbps ); ?>"
						data-svopt-target="<?php echo esc_attr( $input_id ); ?>"
						aria-label="<?php echo esc_attr( sprintf( /* translators: %s: field label */ __( 'Increase %s', 'sidecar-video-optimizer' ), $label ) ); ?>"
					>+</button>
					<span class="svopt-mbps-unit"><?php esc_html_e( 'Mbps', 'sidecar-video-optimizer' ); ?></span>
					<span id="<?php echo esc_attr( $est_id ); ?>" class="svopt-size-estimate">
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: estimated size in MB, 2: audio bitrate in kbps */
								__( 'Est. max ~%1$s MB / 1 min video (incl. %2$d kbps audio)', 'sidecar-video-optimizer' ),
								number_format_i18n( $est_mb, 1 ),
								$audio_kbps
							)
						);
						?>
					</span>
				</div>
				<?php if ( '' !== $description ) : ?>
					<p class="description"><?php echo esc_html( $description ); ?></p>
				<?php endif; ?>
				<?php
			},
			'sidecar-video-optimizer',
			$section
		);
	}

	/**
	 * Render checkboxes for supported video formats.
	 */
	public function render_video_formats_field() {
		$settings = svopt_get_settings();
		$catalog  = svopt_get_supported_video_formats();
		$enabled  = svopt_get_enabled_video_extensions( $settings );
		?>
		<div class="svopt-formats-grid">
			<?php foreach ( $catalog as $ext => $meta ) : ?>
				<?php
				$is_required = ! empty( $meta['required'] );
				$is_checked  = $is_required || in_array( $ext, $enabled, true );
				$is_core     = ! empty( $meta['wp_core'] );
				$field_id    = 'svopt_format_' . $ext;
				?>
				<label class="svopt-format-card" for="<?php echo esc_attr( $field_id ); ?>">
					<div class="svopt-format-card-header">
						<span class="svopt-format-check-wrap">
							<?php if ( $is_required ) : ?>
								<input type="checkbox" id="<?php echo esc_attr( $field_id ); ?>" checked="checked" disabled="disabled" />
								<input type="hidden" name="<?php echo esc_attr( SVOPT_OPTION_KEY . '[allowed_extensions][]' ); ?>" value="<?php echo esc_attr( $ext ); ?>" />
							<?php else : ?>
								<input type="checkbox" id="<?php echo esc_attr( $field_id ); ?>" name="<?php echo esc_attr( SVOPT_OPTION_KEY . '[allowed_extensions][]' ); ?>" value="<?php echo esc_attr( $ext ); ?>" <?php checked( $is_checked, true ); ?> />
							<?php endif; ?>
							<strong class="svopt-format-label"><?php echo esc_html( (string) $meta['label'] ); ?></strong>
						</span>
						<?php if ( $is_required ) : ?>
							<span class="svopt-format-badge svopt-format-badge-required"><?php esc_html_e( 'Required', 'sidecar-video-optimizer' ); ?></span>
						<?php elseif ( $is_core ) : ?>
							<span class="svopt-format-badge svopt-format-badge-core"><?php esc_html_e( 'WP Core', 'sidecar-video-optimizer' ); ?></span>
						<?php else : ?>
							<span class="svopt-format-badge svopt-format-badge-extra"><?php esc_html_e( 'Extra', 'sidecar-video-optimizer' ); ?></span>
						<?php endif; ?>
					</div>
					<div class="svopt-format-mime"><code><?php echo esc_html( (string) $meta['mime'] ); ?></code></div>
					<?php if ( ! empty( $meta['note'] ) ) : ?>
						<div class="svopt-format-note"><?php echo esc_html( (string) $meta['note'] ); ?></div>
					<?php endif; ?>
				</label>
			<?php endforeach; ?>
		</div>
		<p class="description">
			<?php esc_html_e( 'Built-in WordPress core video formats remain uploadable by WordPress even if disabled here, but unchecked formats will be skipped by the Docker sidecar.', 'sidecar-video-optimizer' ); ?>
		</p>
		<?php
	}

	/**
	 * Sanitize and clamp submitted plugin settings and always sync .sidecar-video-optimizer-config.json.
	 *
	 * @param mixed $input Raw submitted settings.
	 * @return array<string, mixed>
	 */
	public function sanitize_settings( $input ) {
		if ( ! is_array( $input ) ) {
			$input = array();
		}

		$defaults      = svopt_get_default_settings();
		$allowed_audio = array( '96k', '128k', '192k' );
		$audio_bitrate = isset( $input['audio_bitrate'] ) ? sanitize_text_field( (string) $input['audio_bitrate'] ) : $defaults['audio_bitrate'];
		if ( ! in_array( $audio_bitrate, $allowed_audio, true ) ) {
			$audio_bitrate = $defaults['audio_bitrate'];
		}

		$raw_extensions     = isset( $input['allowed_extensions'] ) && is_array( $input['allowed_extensions'] )
			? $input['allowed_extensions']
			: array();
		$allowed_extensions = svopt_get_enabled_video_extensions( array( 'allowed_extensions' => $raw_extensions ) );

		$max_bitrate = isset( $input['max_bitrate_mbps'] ) && '' !== trim( (string) $input['max_bitrate_mbps'] )
			? $this->parse_mbps_to_bps( $input['max_bitrate_mbps'], $defaults['max_bitrate'], 500000, 50000000 )
			: $this->clamp_int( $input['max_bitrate'] ?? $defaults['max_bitrate'], 500000, 50000000 );

		$transcode_max_bitrate = isset( $input['transcode_max_bitrate_mbps'] ) && '' !== trim( (string) $input['transcode_max_bitrate_mbps'] )
			? $this->parse_mbps_to_bps( $input['transcode_max_bitrate_mbps'], $defaults['transcode_max_bitrate'], 500000, 50000000 )
			: $this->clamp_int( $input['transcode_max_bitrate'] ?? $defaults['transcode_max_bitrate'], 500000, 50000000 );

		$sanitized = array(
			'enabled'                       => ! empty( $input['enabled'] ),
			'scan_existing_on_start'        => ! empty( $input['scan_existing_on_start'] ),
			'max_width'                     => $this->clamp_int( $input['max_width'] ?? $defaults['max_width'], 320, 3840 ),
			'max_height'                    => $this->clamp_int( $input['max_height'] ?? $defaults['max_height'], 240, 2160 ),
			'max_bitrate'                   => $max_bitrate,
			'crf'                           => $this->clamp_int( $input['crf'] ?? $defaults['crf'], 14, 35 ),
			'vaapi_qp'                      => $this->clamp_int( $input['vaapi_qp'] ?? $defaults['vaapi_qp'], 14, 35 ),
			'transcode_max_bitrate'         => $transcode_max_bitrate,
			'prefer_vaapi'                  => ! empty( $input['prefer_vaapi'] ),
			'audio_bitrate'                 => $audio_bitrate,
			'allowed_extensions'            => $allowed_extensions,
			'generate_poster'               => ! empty( $input['generate_poster'] ),
			'poster_position_percent'       => $this->clamp_int( $input['poster_position_percent'] ?? $defaults['poster_position_percent'], 0, 95 ),
			'auto_featured_image'           => ! empty( $input['auto_featured_image'] ),
			'hide_posters_in_media_library' => ! empty( $input['hide_posters_in_media_library'] ),
		);

		// Write config on every settings form submission even when option values match defaults.
		$this->persist_config_with_notice( $sanitized );

		return $sanitized;
	}

	/**
	 * Convert a submitted Mbps string (dot or comma decimal) to clamped bps.
	 *
	 * @param mixed $raw          Raw Mbps input.
	 * @param int   $fallback_bps Fallback bps if input is invalid.
	 * @param int   $min_bps      Minimum allowed bps.
	 * @param int   $max_bps      Maximum allowed bps.
	 * @return int
	 */
	private function parse_mbps_to_bps( $raw, $fallback_bps, $min_bps = 500000, $max_bps = 50000000 ) {
		$normalized = str_replace( array( ',', ' ' ), array( '.', '' ), trim( (string) $raw ) );
		if ( ! is_numeric( $normalized ) ) {
			return $this->clamp_int( $fallback_bps, $min_bps, $max_bps );
		}

		$bps = (int) round( (float) $normalized * 1000000 );
		return $this->clamp_int( $bps, $min_bps, $max_bps );
	}

	/**
	 * Clamp an integer within [min, max].
	 *
	 * @param mixed $val Raw value.
	 * @param int   $min Minimum.
	 * @param int   $max Maximum.
	 * @return int
	 */
	private function clamp_int( $val, $min, $max ) {
		$num = (int) $val;
		if ( $num < $min ) {
			return $min;
		}
		if ( $num > $max ) {
			return $max;
		}
		return $num;
	}

	/**
	 * Write config JSON when the option is first added.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  Option value.
	 */
	public function on_settings_added( $option, $value ) {
		$settings = is_array( $value ) ? $value : svopt_get_settings();
		$this->persist_config_with_notice( $settings );
	}

	/**
	 * Write config JSON whenever settings are updated.
	 *
	 * @param mixed $old_value Previous value.
	 * @param mixed $new_value New value.
	 */
	public function on_settings_updated( $old_value, $new_value ) {
		$settings = is_array( $new_value ) ? $new_value : svopt_get_settings();
		$this->persist_config_with_notice( $settings );
	}

	/**
	 * Write config JSON and record transient error flag if writing failed.
	 *
	 * @param array<string, mixed> $settings Settings array.
	 */
	private function persist_config_with_notice( $settings ) {
		if ( ! self::write_config_file( $settings ) ) {
			set_transient( 'svopt_config_write_error', 1, 60 );
		} else {
			delete_transient( 'svopt_config_write_error' );
		}
	}

	/**
	 * Atomically write .sidecar-video-optimizer-config.json into the uploads directory via WP_Filesystem.
	 *
	 * @param array<string, mixed> $settings Settings array.
	 * @return bool
	 */
	public static function write_config_file( $settings ) {
		$paths       = svopt_get_upload_paths();
		$basedir     = $paths['basedir'];
		$config_file = $paths['config_file'];

		if ( ! is_dir( $basedir ) ) {
			wp_mkdir_p( $basedir );
		}

		if ( ! wp_is_writable( $basedir ) ) {
			return false;
		}

		$fs = svopt_get_filesystem();
		if ( ! $fs ) {
			return false;
		}

		$payload = array(
			'enabled'                 => ! empty( $settings['enabled'] ),
			'scan_existing_on_start'  => ! empty( $settings['scan_existing_on_start'] ),
			'max_width'               => (int) ( $settings['max_width'] ?? 1920 ),
			'max_height'              => (int) ( $settings['max_height'] ?? 1080 ),
			'max_bitrate'             => (int) ( $settings['max_bitrate'] ?? 6000000 ),
			'crf'                     => (int) ( $settings['crf'] ?? 23 ),
			'vaapi_qp'                => (int) ( $settings['vaapi_qp'] ?? 24 ),
			'transcode_max_bitrate'   => (int) ( $settings['transcode_max_bitrate'] ?? 6000000 ),
			'prefer_vaapi'            => ! empty( $settings['prefer_vaapi'] ),
			'audio_bitrate'           => (string) ( $settings['audio_bitrate'] ?? '128k' ),
			'allowed_extensions'      => svopt_get_enabled_video_extensions( $settings ),
			'generate_poster'         => ! empty( $settings['generate_poster'] ),
			'poster_position_percent' => (int) ( $settings['poster_position_percent'] ?? 25 ),
			'updated_at'              => gmdate( 'c' ),
		);

		$json = wp_json_encode( $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $json ) ) {
			return false;
		}

		$tmp_file = $basedir . '/.sidecar-video-optimizer-config.json.tmp';
		if ( ! $fs->put_contents( $tmp_file, $json . "\n", FS_CHMOD_FILE ) ) {
			return false;
		}

		if ( ! $fs->move( $tmp_file, $config_file, true ) ) {
			wp_delete_file( $tmp_file );
			return false;
		}

		return true;
	}

	/**
	 * Handle nonce-protected "Process Queue Now" button submission.
	 */
	public function handle_manual_queue_sync() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'sidecar-video-optimizer' ) );
		}

		check_admin_referer( 'svopt_process_queue_action' );
		$summary = $this->meta_sync->process_queue();

		set_transient( 'svopt_sync_notice_' . get_current_user_id(), $summary, 30 );

		wp_safe_redirect( admin_url( 'options-general.php?page=sidecar-video-optimizer' ) );
		exit;
	}

	/**
	 * Handle nonce-protected "Scan & Optimize Unprocessed Videos" button submission.
	 */
	public function handle_manual_scan_trigger() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'sidecar-video-optimizer' ) );
		}

		check_admin_referer( 'svopt_trigger_scan_action' );

		$paths         = svopt_get_upload_paths();
		$trigger_file  = $paths['scan_trigger_file'];
		$tmp_file      = $trigger_file . '.tmp';
		$fs            = svopt_get_filesystem();
		$written       = false;
		$paths_to_scan = $this->meta_sync->get_unprocessed_video_rel_paths();

		$lines = array( '# scan requested ' . gmdate( 'c' ) );
		foreach ( $paths_to_scan as $rel_path ) {
			$clean = ltrim( str_replace( '\\', '/', (string) $rel_path ), '/' );
			if ( '' !== $clean && false === strpos( $clean, '..' ) ) {
				$lines[] = $clean;
			}
		}
		$payload = implode( "\n", $lines ) . "\n";

		if ( $fs && wp_is_writable( $paths['basedir'] ) ) {
			if ( $fs->put_contents( $tmp_file, $payload, FS_CHMOD_FILE ) ) {
				if ( $fs->move( $tmp_file, $trigger_file, true ) ) {
					$written = true;
				} else {
					wp_delete_file( $tmp_file );
				}
			}
		}

		$sidecar = $this->meta_sync->get_sidecar_status();
		set_transient(
			'svopt_scan_notice_' . get_current_user_id(),
			array(
				'ok'     => $written,
				'online' => ! empty( $sidecar['online'] ),
			),
			30
		);

		wp_safe_redirect( admin_url( 'options-general.php?page=sidecar-video-optimizer' ) );
		exit;
	}

	/**
	 * Display admin notices for config write errors, manual sync results, or scan requests.
	 */
	public function render_admin_notices() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( get_transient( 'svopt_config_write_error' ) ) {
			delete_transient( 'svopt_config_write_error' );
			echo '<div class="notice notice-error is-dismissible"><p>' .
				esc_html__( 'Sidecar Video Optimizer could not write .sidecar-video-optimizer-config.json in the uploads directory. Check directory permissions.', 'sidecar-video-optimizer' ) .
				'</p></div>';
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'settings_page_sidecar-video-optimizer' !== $screen->id ) {
			return;
		}

		$transient_key = 'svopt_sync_notice_' . get_current_user_id();
		$summary       = get_transient( $transient_key );
		if ( is_array( $summary ) ) {
			delete_transient( $transient_key );
			$processed = isset( $summary['processed'] ) ? (int) $summary['processed'] : 0;
			$retried   = isset( $summary['retried'] ) ? (int) $summary['retried'] : 0;
			echo '<div class="notice notice-success is-dismissible"><p>' .
				esc_html(
					sprintf(
						/* translators: 1: processed job count, 2: retried job count */
						__( 'Queue sync finished. Processed: %1$d, Queued for retry: %2$d.', 'sidecar-video-optimizer' ),
						$processed,
						$retried
					)
				) .
				'</p></div>';
		}

		$scan_key    = 'svopt_scan_notice_' . get_current_user_id();
		$scan_notice = get_transient( $scan_key );
		if ( is_array( $scan_notice ) ) {
			delete_transient( $scan_key );
			if ( empty( $scan_notice['ok'] ) ) {
				echo '<div class="notice notice-error is-dismissible"><p>' .
					esc_html__( 'Could not write the scan trigger file in the uploads directory. Check folder permissions.', 'sidecar-video-optimizer' ) .
					'</p></div>';
			} elseif ( ! empty( $scan_notice['online'] ) ) {
				echo '<div class="notice notice-success is-dismissible"><p>' .
					esc_html__( 'Scan requested. The Docker sidecar will scan the uploads folder and process any unprocessed videos shortly.', 'sidecar-video-optimizer' ) .
					'</p></div>';
			} else {
				echo '<div class="notice notice-warning is-dismissible"><p>' .
					esc_html__( 'Scan trigger file written, but the Docker sidecar does not appear online yet. Make sure the sidecar container is running and sharing the /uploads volume.', 'sidecar-video-optimizer' ) .
					'</p></div>';
			}
		}
	}

	/**
	 * Render Settings -> Sidecar Video Optimizer page.
	 */
	public function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$this->meta_sync->maybe_flush_queue_now();

		$paths     = svopt_get_upload_paths();
		$config_ok = file_exists( $paths['config_file'] );
		$sidecar   = $this->meta_sync->get_sidecar_status();
		$stats     = $this->meta_sync->get_library_stats();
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

		$state          = (string) ( $sidecar['state'] ?? 'offline' );
		$current_file   = (string) ( $sidecar['current_file'] ?? '' );
		$vaapi_ready    = ! empty( $sidecar['vaapi_available'] );
		$encoder_label  = $vaapi_ready ? __( 'Intel VAAPI', 'sidecar-video-optimizer' ) : __( 'CPU libx264', 'sidecar-video-optimizer' );
		$heartbeat_age  = $sidecar['heartbeat_age'];
		$last_error     = (string) ( $sidecar['last_error'] ?? '' );
		$scan_requested = ! empty( $sidecar['scan_requested'] );

		if ( 'processing' === $state ) {
			$banner_headline = '' !== $current_file
				? sprintf(
					/* translators: %s: relative file path */
					__( 'Sidecar Working — Processing %s', 'sidecar-video-optimizer' ),
					$current_file
				)
				: __( 'Sidecar Working — Transcoding video…', 'sidecar-video-optimizer' );
		} elseif ( 'scanning' === $state ) {
			$banner_headline = __( 'Sidecar Scanning /uploads for unprocessed videos…', 'sidecar-video-optimizer' );
		} elseif ( 'paused' === $state ) {
			$banner_headline = __( 'Sidecar Paused (Processing disabled in settings)', 'sidecar-video-optimizer' );
		} elseif ( 'idle' === $state ) {
			$banner_headline = __( 'Sidecar Online — Watching /uploads for new videos', 'sidecar-video-optimizer' );
		} else {
			$banner_headline = __( 'Sidecar Offline — Not responding', 'sidecar-video-optimizer' );
		}

		if ( 'offline' !== $state ) {
			$banner_subline = __( 'Connected to sidecar container', 'sidecar-video-optimizer' );
		} elseif ( null !== $heartbeat_age ) {
			$banner_subline = sprintf(
				/* translators: %s: elapsed time since sidecar was last seen */
				__( 'Last seen %s ago — ensure the sidecar container is running and sharing /uploads.', 'sidecar-video-optimizer' ),
				$this->format_elapsed_duration( (int) $heartbeat_age )
			);
		} else {
			$banner_subline = __( 'Ensure the sidecar container is running and sharing the /uploads volume.', 'sidecar-video-optimizer' );
		}

		if ( $scan_requested && 'scanning' !== $state ) {
			$banner_subline .= ' · ' . __( 'Scan queued…', 'sidecar-video-optimizer' );
		}

		$unprocessed_sub = sprintf(
			/* translators: 1: pending newly uploaded count, 2: older untracked count */
			__( '%1$d newly uploaded · %2$d older untracked', 'sidecar-video-optimizer' ),
			(int) $stats['pending_count'],
			(int) $stats['untracked_count']
		);

		$saved_sub = (int) $stats['total_orig_bytes'] > 0
			? sprintf(
				/* translators: 1: original total size, 2: optimized total size */
				__( '%1$s -> %2$s', 'sidecar-video-optimizer' ),
				size_format( (int) $stats['total_orig_bytes'], 1 ),
				size_format( (int) $stats['total_opt_bytes'], 1 )
			)
			: __( 'Calculated after first optimized video', 'sidecar-video-optimizer' );

		$net_saved_bytes = (int) $stats['total_saved_bytes'];
		if ( (int) $stats['total_orig_bytes'] > 0 ) {
			if ( $net_saved_bytes < 0 ) {
				$saved_headline = sprintf(
					'+%s (+%s%%)',
					size_format( abs( $net_saved_bytes ), 1 ),
					number_format_i18n( abs( (float) $stats['saved_percent'] ), 1 )
				);
			} else {
				$saved_headline = sprintf(
					'%s (%s%%)',
					size_format( $net_saved_bytes, 1 ),
					number_format_i18n( (float) $stats['saved_percent'], 1 )
				);
			}
		} else {
			$saved_headline = '0 B';
		}
		?>
		<div class="wrap svopt-dashboard-wrap">
			<h1><?php esc_html_e( 'Sidecar Video Optimizer', 'sidecar-video-optimizer' ); ?></h1>

			<div id="svopt-live-banner" class="svopt-live-banner <?php echo esc_attr( 'svopt-state-' . $state ); ?>">
				<div class="svopt-banner-left">
					<span id="svopt-status-dot" class="svopt-status-dot" aria-hidden="true"></span>
					<div>
						<div id="svopt-status-headline" class="svopt-status-headline"><?php echo esc_html( $banner_headline ); ?></div>
						<div id="svopt-status-subline" class="svopt-status-subline"><?php echo esc_html( $banner_subline ); ?></div>
					</div>
				</div>
				<div class="svopt-banner-right">
					<span id="svopt-encoder-badge" class="svopt-encoder-badge"><?php echo esc_html( $encoder_label ); ?></span>
				</div>
			</div>

			<div id="svopt-last-error" class="notice notice-warning inline svopt-inline-error"<?php echo '' === $last_error ? ' hidden' : ''; ?>>
				<p><?php echo '' !== $last_error ? esc_html( $last_error ) : ''; ?></p>
			</div>

			<div class="svopt-kpi-grid">
				<div class="svopt-kpi-card">
					<div class="svopt-kpi-label"><?php esc_html_e( 'Optimized', 'sidecar-video-optimizer' ); ?></div>
					<div id="svopt-kpi-transcoded" class="svopt-kpi-value"><?php echo esc_html( (string) (int) $stats['transcoded_count'] ); ?></div>
					<div class="svopt-kpi-sub"><?php esc_html_e( 'Transcoded to H.264 MP4', 'sidecar-video-optimizer' ); ?></div>
				</div>

				<div class="svopt-kpi-card">
					<div class="svopt-kpi-label"><?php esc_html_e( 'Already Optimal', 'sidecar-video-optimizer' ); ?></div>
					<div id="svopt-kpi-fastpath" class="svopt-kpi-value"><?php echo esc_html( (string) (int) $stats['fast_path_count'] ); ?></div>
					<div class="svopt-kpi-sub"><?php esc_html_e( 'Fast-path (no re-encode)', 'sidecar-video-optimizer' ); ?></div>
				</div>

				<div class="svopt-kpi-card">
					<div class="svopt-kpi-label"><?php esc_html_e( 'Awaiting Optimization', 'sidecar-video-optimizer' ); ?></div>
					<div id="svopt-kpi-unprocessed" class="svopt-kpi-value"><?php echo esc_html( (string) (int) $stats['unprocessed_count'] ); ?></div>
					<div id="svopt-kpi-unprocessed-sub" class="svopt-kpi-sub"><?php echo esc_html( $unprocessed_sub ); ?></div>
				</div>

				<div class="svopt-kpi-card">
					<div class="svopt-kpi-label"><?php esc_html_e( 'Storage Saved', 'sidecar-video-optimizer' ); ?></div>
					<div id="svopt-kpi-saved" class="svopt-kpi-value"><?php echo esc_html( $saved_headline ); ?></div>
					<div id="svopt-kpi-saved-sub" class="svopt-kpi-sub"><?php echo esc_html( $saved_sub ); ?></div>
				</div>
			</div>

			<div class="card svopt-status-card">
				<h2 class="title"><?php esc_html_e( 'Sidecar & Sync Details', 'sidecar-video-optimizer' ); ?></h2>
				<table class="widefat striped svopt-status-table">
					<tbody>
						<tr>
							<td><strong><?php esc_html_e( 'Sidecar Container', 'sidecar-video-optimizer' ); ?></strong></td>
							<td id="svopt-row-sidecar"><?php echo esc_html( $this->format_sidecar_state_label( $state ) . ' · ' . $encoder_label ); ?></td>
						</tr>
						<tr>
							<td><strong><?php esc_html_e( 'Current Activity', 'sidecar-video-optimizer' ); ?></strong></td>
							<td id="svopt-row-activity">
								<?php
								if ( 'processing' === $state && '' !== $current_file ) {
									echo esc_html( $current_file . ( ! empty( $sidecar['current_codec'] ) ? ' (' . $sidecar['current_codec'] . ')' : '' ) );
								} elseif ( ! empty( $sidecar['last_completed_file'] ) ) {
									echo esc_html(
										sprintf(
											/* translators: %s: last completed video path */
											__( 'Last completed: %s', 'sidecar-video-optimizer' ),
											(string) $sidecar['last_completed_file']
										)
									);
								} else {
									esc_html_e( 'Idle', 'sidecar-video-optimizer' );
								}
								?>
							</td>
						</tr>
						<tr>
							<td><strong><?php esc_html_e( 'Uploads Directory', 'sidecar-video-optimizer' ); ?></strong></td>
							<td id="svopt-row-uploads"><code><?php echo esc_html( $paths['basedir'] ); ?></code> (<?php echo wp_is_writable( $paths['basedir'] ) ? esc_html__( 'Writable', 'sidecar-video-optimizer' ) : esc_html__( 'Not Writable', 'sidecar-video-optimizer' ); ?>)</td>
						</tr>
						<tr>
							<td><strong><?php esc_html_e( 'Sidecar Config File', 'sidecar-video-optimizer' ); ?></strong></td>
							<td id="svopt-row-config"><code><?php echo esc_html( basename( $paths['config_file'] ) ); ?></code> — <?php echo $config_ok ? esc_html__( 'Present', 'sidecar-video-optimizer' ) : esc_html__( 'Missing (save settings to generate)', 'sidecar-video-optimizer' ); ?></td>
						</tr>
						<tr>
							<td><strong><?php esc_html_e( 'Completed Jobs Awaiting WP Sync', 'sidecar-video-optimizer' ); ?></strong></td>
							<td id="svopt-row-sync-queue"><?php echo esc_html( (string) (int) $stats['sync_queue_count'] ); ?></td>
						</tr>
						<tr>
							<td><strong><?php esc_html_e( 'Last Video Synced', 'sidecar-video-optimizer' ); ?></strong></td>
							<td id="svopt-row-last-sync"><?php echo esc_html( $last_sync_text ); ?></td>
						</tr>
					</tbody>
				</table>

				<div class="svopt-action-row">
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="svopt-action-form">
						<input type="hidden" name="action" value="svopt_trigger_scan" />
						<?php wp_nonce_field( 'svopt_trigger_scan_action' ); ?>
						<?php submit_button( __( 'Scan & Optimize Unprocessed Videos', 'sidecar-video-optimizer' ), 'primary', 'submit', false ); ?>
					</form>

					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="svopt-action-form">
						<input type="hidden" name="action" value="svopt_process_queue" />
						<?php wp_nonce_field( 'svopt_process_queue_action' ); ?>
						<?php submit_button( __( 'Process Sync Queue Now', 'sidecar-video-optimizer' ), 'secondary', 'submit', false ); ?>
					</form>

					<span id="svopt-live-indicator" class="svopt-live-indicator"><?php esc_html_e( 'Live auto-refresh active', 'sidecar-video-optimizer' ); ?></span>
				</div>
			</div>

			<div class="card svopt-recent-card">
				<h2 class="title"><?php esc_html_e( 'Recent Video Activity', 'sidecar-video-optimizer' ); ?></h2>
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Video', 'sidecar-video-optimizer' ); ?></th>
							<th><?php esc_html_e( 'Status', 'sidecar-video-optimizer' ); ?></th>
							<th><?php esc_html_e( 'Codec (From -> To)', 'sidecar-video-optimizer' ); ?></th>
							<th><?php esc_html_e( 'Before -> After', 'sidecar-video-optimizer' ); ?></th>
							<th><?php esc_html_e( 'Saved', 'sidecar-video-optimizer' ); ?></th>
						</tr>
					</thead>
					<tbody id="svopt-recent-tbody">
						<?php if ( empty( $stats['recent_videos'] ) ) : ?>
							<tr>
								<td colspan="5"><?php esc_html_e( 'No videos uploaded yet.', 'sidecar-video-optimizer' ); ?></td>
							</tr>
						<?php else : ?>
							<?php foreach ( $stats['recent_videos'] as $item ) : ?>
								<?php
								$v_status = (string) $item['status'];
								if ( 'transcoded' === $v_status ) {
									$status_text = __( 'Optimized', 'sidecar-video-optimizer' );
								} elseif ( 'fast_path' === $v_status ) {
									$status_text = __( 'Already Optimal', 'sidecar-video-optimizer' );
								} elseif ( 'pending' === $v_status ) {
									$status_text = __( 'Awaiting Sidecar', 'sidecar-video-optimizer' );
								} else {
									$status_text = __( 'Not Yet Processed', 'sidecar-video-optimizer' );
								}
								$orig_bytes   = (int) $item['orig_bytes'];
								$opt_bytes    = (int) $item['opt_bytes'];
								$saved_bytes  = (int) $item['saved_bytes'];
								$source_codec = isset( $item['source_codec'] ) ? (string) $item['source_codec'] : '';
								$to_codec     = isset( $item['codec'] ) ? (string) $item['codec'] : '';
								$codec_pair   = ( '' !== $source_codec && '' !== $to_codec )
									? $source_codec . ' -> ' . $to_codec
									: ( '' !== $to_codec ? $to_codec : '—' );
								$size_pair   = ( $orig_bytes > 0 && $opt_bytes > 0 )
									? size_format( $orig_bytes, 1 ) . ' -> ' . size_format( $opt_bytes, 1 )
									: ( $opt_bytes > 0 ? size_format( $opt_bytes, 1 ) : '—' );
								?>
								<tr>
									<td><a href="<?php echo esc_url( (string) $item['edit_url'] ); ?>"><?php echo esc_html( (string) $item['title'] ); ?></a></td>
									<td><span class="svopt-badge <?php echo esc_attr( 'svopt-badge-' . $v_status ); ?>"><?php echo esc_html( $status_text ); ?></span></td>
									<td><?php echo esc_html( $codec_pair ); ?></td>
									<td><?php echo esc_html( $size_pair ); ?></td>
									<td>
										<?php
										if ( $saved_bytes > 0 ) {
											echo esc_html( size_format( $saved_bytes, 1 ) );
										} elseif ( $saved_bytes < 0 ) {
											echo '<span class="svopt-size-increase">+' . esc_html( size_format( abs( $saved_bytes ), 1 ) ) . '</span>';
										} else {
											echo '—';
										}
										?>
									</td>
								</tr>
							<?php endforeach; ?>
						<?php endif; ?>
					</tbody>
				</table>
			</div>

			<form method="post" action="options.php">
				<?php
				settings_fields( 'svopt_settings_group' );
				do_settings_sections( 'sidecar-video-optimizer' );
				submit_button();
				?>
			</form>
		</div>
		<?php
	}

	/**
	 * Format an elapsed duration in seconds as a compact unit string.
	 *
	 * @param int $seconds Elapsed seconds.
	 * @return string
	 */
	private function format_elapsed_duration( $seconds ) {
		$seconds = max( 0, (int) $seconds );
		if ( $seconds < 60 ) {
			/* translators: %d: elapsed seconds */
			return sprintf( __( '%ds', 'sidecar-video-optimizer' ), $seconds );
		}
		if ( $seconds < 3600 ) {
			/* translators: %d: elapsed minutes */
			return sprintf( __( '%dm', 'sidecar-video-optimizer' ), (int) floor( $seconds / 60 ) );
		}
		if ( $seconds < 86400 ) {
			/* translators: %d: elapsed hours */
			return sprintf( __( '%dh', 'sidecar-video-optimizer' ), (int) floor( $seconds / 3600 ) );
		}
		/* translators: %d: elapsed days */
		return sprintf( __( '%dd', 'sidecar-video-optimizer' ), (int) floor( $seconds / 86400 ) );
	}

	/**
	 * Return a translated label for a sidecar runtime state.
	 *
	 * @param string $state Raw sidecar state key.
	 * @return string
	 */
	private function format_sidecar_state_label( $state ) {
		switch ( $state ) {
			case 'processing':
				return __( 'Processing', 'sidecar-video-optimizer' );
			case 'scanning':
				return __( 'Scanning', 'sidecar-video-optimizer' );
			case 'paused':
				return __( 'Paused', 'sidecar-video-optimizer' );
			case 'idle':
				return __( 'Idle', 'sidecar-video-optimizer' );
			default:
				return __( 'Offline', 'sidecar-video-optimizer' );
		}
	}

	/**
	 * Register the Video Optimization column in the Media Library list view.
	 *
	 * @param array<string, string> $columns Existing Media Library columns.
	 * @return array<string, string>
	 */
	public function add_media_library_column( $columns ) {
		$columns['svopt_optimization'] = __( 'Video Optimization', 'sidecar-video-optimizer' );
		return $columns;
	}

	/**
	 * Render the read-only optimization status, size savings, and codec details for Media Library videos.
	 *
	 * @param string $column_name Current column key.
	 * @param int    $post_id     Attachment post ID.
	 */
	public function render_media_library_column( $column_name, $post_id ) {
		if ( 'svopt_optimization' !== $column_name ) {
			return;
		}

		$post_id = (int) $post_id;
		$mime    = (string) get_post_mime_type( $post_id );
		if ( 0 !== strpos( $mime, 'video/' ) ) {
			echo '<span aria-hidden="true">&mdash;</span>';
			return;
		}

		$ver          = (string) get_post_meta( $post_id, '_svopt_opt_ver', true );
		$raw_status   = (string) get_post_meta( $post_id, '_svopt_opt_status', true );
		$source_codec = sanitize_text_field( (string) get_post_meta( $post_id, '_svopt_source_codec', true ) );
		$opt_codec    = sanitize_text_field( (string) get_post_meta( $post_id, '_svopt_opt_codec', true ) );
		$orig_bytes   = (int) get_post_meta( $post_id, '_svopt_orig_size', true );
		$opt_bytes    = (int) get_post_meta( $post_id, '_svopt_opt_size', true );

		if ( '' !== $ver ) {
			if ( 'fast_path' === $raw_status ) {
				$badge_class = 'svopt-badge-fast_path';
				$badge_label = __( 'Already optimal', 'sidecar-video-optimizer' );
			} else {
				$badge_class = 'svopt-badge-transcoded';
				$badge_label = __( 'Optimized', 'sidecar-video-optimizer' );
			}
		} elseif ( 'pending' === $raw_status ) {
			$badge_class = 'svopt-badge-pending';
			$badge_label = __( 'Pending', 'sidecar-video-optimizer' );
		} else {
			$badge_class = 'svopt-badge-untracked';
			$badge_label = __( 'Not optimized', 'sidecar-video-optimizer' );
		}

		echo '<span class="' . esc_attr( 'svopt-badge ' . $badge_class ) . '">' . esc_html( $badge_label ) . '</span>';

		if ( '' !== $ver ) {
			if ( $orig_bytes > 0 && $opt_bytes > 0 ) {
				$saved         = $orig_bytes - $opt_bytes;
				$pct           = round( ( abs( $saved ) / $orig_bytes ) * 100, 1 );
				$opt_formatted = size_format( $opt_bytes, 1 );
				echo '<div class="svopt-media-meta">';
				if ( $saved > 0 ) {
					echo esc_html(
						sprintf(
							/* translators: 1: percent saved, 2: optimized file size */
							__( '-%1$s%% (%2$s)', 'sidecar-video-optimizer' ),
							number_format_i18n( $pct, 1 ),
							$opt_formatted
						)
					);
				} elseif ( $saved < 0 ) {
					echo '<span class="svopt-size-increase">' . esc_html(
						sprintf(
							/* translators: 1: percent increased, 2: optimized file size */
							__( '+%1$s%% (%2$s)', 'sidecar-video-optimizer' ),
							number_format_i18n( $pct, 1 ),
							$opt_formatted
						)
					) . '</span>';
				} else {
					echo esc_html( $opt_formatted );
				}
				echo '</div>';
			}

			if ( '' !== $source_codec && '' !== $opt_codec ) {
				echo '<div class="svopt-media-meta"><code>' . esc_html( $source_codec . ' -> ' . $opt_codec ) . '</code></div>';
			} elseif ( '' !== $opt_codec ) {
				echo '<div class="svopt-media-meta"><code>' . esc_html( $opt_codec ) . '</code></div>';
			}
		}
	}
}
