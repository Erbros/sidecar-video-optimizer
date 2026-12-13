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
	 * Optional remote job queue instance.
	 *
	 * @var SVOPT_Job_Queue|null
	 */
	private $job_queue;

	/**
	 * Constructor.
	 *
	 * @param SVOPT_Meta_Sync      $meta_sync Meta sync instance.
	 * @param SVOPT_Job_Queue|null $job_queue Optional remote job queue instance.
	 */
	public function __construct( SVOPT_Meta_Sync $meta_sync, $job_queue = null ) {
		$this->meta_sync = $meta_sync;
		$this->job_queue = $job_queue instanceof SVOPT_Job_Queue ? $job_queue : null;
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
		add_action( 'admin_post_svopt_retry_failed', array( $this, 'handle_retry_failed' ) );
		add_action( 'admin_post_svopt_clear_history', array( $this, 'handle_clear_history' ) );
		add_action( 'admin_post_svopt_regenerate_secret', array( $this, 'handle_regenerate_secret' ) );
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
		if ( wp_doing_ajax() || wp_doing_cron() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$paths = svopt_get_upload_paths();
		if ( ! is_dir( $paths['state_dir'] ) || ! file_exists( $paths['state_dir'] . '/.htaccess' ) ) {
			svopt_ensure_state_dir();
		}
		if ( ! file_exists( $paths['config_file'] ) && wp_is_writable( $paths['state_dir'] ) ) {
			self::write_config_file( svopt_get_settings() );
		}
	}

	/**
	 * Enqueue dashboard styles and live action scripts for the settings page and admins on Media Library.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 */
	public function enqueue_admin_assets( $hook_suffix ) {
		if ( 'upload.php' === $hook_suffix ) {
			$settings = svopt_get_settings();
			if ( ! current_user_can( 'manage_options' ) || empty( $settings['show_media_library_info'] ) ) {
				return;
			}
			$this->enqueue_dashboard_assets();
			return;
		}

		if ( 'settings_page_sidecar-video-optimizer' !== $hook_suffix ) {
			return;
		}

		$this->enqueue_dashboard_assets();
	}

	/**
	 * Enqueue shared dashboard stylesheet, script, translations, and polling config.
	 */
	private function enqueue_dashboard_assets() {
		wp_enqueue_style(
			'svopt-admin-dashboard',
			plugins_url( 'assets/css/admin-dashboard.css', SVOPT_PLUGIN_FILE ),
			array(),
			svopt_get_asset_version( 'assets/css/admin-dashboard.css' )
		);

		wp_enqueue_script(
			'svopt-admin-dashboard',
			plugins_url( 'assets/js/admin-dashboard.js', SVOPT_PLUGIN_FILE ),
			array( 'wp-api-fetch', 'wp-i18n' ),
			svopt_get_asset_version( 'assets/js/admin-dashboard.js' ),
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
			'svopt_mode_section',
			__( 'Deployment Mode', 'sidecar-video-optimizer' ),
			function () {
				echo '<p>' . esc_html__( 'Choose whether the Docker container shares your WordPress /uploads volume locally or runs on a separate server/NAS over HTTPS.', 'sidecar-video-optimizer' ) . '</p>';
			},
			'sidecar-video-optimizer'
		);

		add_settings_field(
			'svopt_mode',
			__( 'Operating Mode', 'sidecar-video-optimizer' ),
			array( $this, 'render_mode_field' ),
			'sidecar-video-optimizer',
			'svopt_mode_section'
		);

		$this->add_checkbox_field(
			'allow_insecure_http',
			__( 'Allow HTTP for Remote Worker (Testing / LAN Only)', 'sidecar-video-optimizer' ),
			'svopt_mode_section',
			__( 'Remote Worker requires HTTPS by default. Enable this only when WordPress and the worker communicate over a trusted private LAN, WireGuard/VPN tunnel, or local test environment without TLS.', 'sidecar-video-optimizer' )
		);

		add_settings_section(
			'svopt_transcode_section',
			__( 'Transcoding & Sidecar Settings', 'sidecar-video-optimizer' ),
			function () {
				echo '<p>' . esc_html__( 'In Local Mode these settings are written to /uploads/.svopt/config.json. In Remote Mode the worker receives them automatically over the REST API.', 'sidecar-video-optimizer' ) . '</p>';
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
			__( 'GPU Quality (QP/CQ, lower = higher quality)', 'sidecar-video-optimizer' ),
			'svopt_transcode_section',
			14,
			35,
			__( 'Quality parameter for Intel/AMD VAAPI (QP) and NVIDIA NVENC (CQ) hardware encoding (14–35). Lower gives higher quality; 23–25 balances speed and size.', 'sidecar-video-optimizer' )
		);
		$this->add_mbps_field(
			'transcode_max_bitrate',
			__( 'Transcode Max Bitrate (Mbps)', 'sidecar-video-optimizer' ),
			'svopt_transcode_section',
			0.5,
			50,
			0.5,
			__( 'Maximum video bitrate ceiling during CPU and GPU transcoding (0.5–50 Mbps; default 6.0 Mbps). Prevents re-encoded files from growing oversized.', 'sidecar-video-optimizer' )
		);
		$this->add_checkbox_field(
			'prefer_vaapi',
			__( 'Prefer GPU Hardware Acceleration (VAAPI / NVENC)', 'sidecar-video-optimizer' ),
			'svopt_transcode_section',
			__( 'Use NVIDIA NVENC or Intel/AMD VAAPI (/dev/dri/renderD128) when available, with automatic fallback to CPU libx264.', 'sidecar-video-optimizer' )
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
		$this->add_checkbox_field(
			'show_media_library_info',
			__( 'Show Optimization Info in Media Library', 'sidecar-video-optimizer' ),
			'svopt_poster_section',
			__( 'Display the Video Optimization status, file size savings, and codec column in the Media Library list view.', 'sidecar-video-optimizer' )
		);
		$this->add_checkbox_field(
			'optimize_video_preload',
			__( 'Optimize Frontend Video Preload (Core Web Vitals)', 'sidecar-video-optimizer' ),
			'svopt_poster_section',
			__( 'Set preload="none" on videos that have a poster image (avoiding eager video downloads on page load) and add playsinline for smooth mobile playback.', 'sidecar-video-optimizer' )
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
	 * Sanitize and clamp submitted plugin settings and always sync .svopt/config.json.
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

		$mode = isset( $input['mode'] ) && 'remote' === sanitize_key( (string) $input['mode'] ) ? 'remote' : 'local';
		if ( 'remote' === $mode ) {
			$had_secret = ( '' !== SVOPT_Remote_API::get_secret() );
			$secret     = SVOPT_Remote_API::ensure_secret();
			if ( ! $had_secret && '' !== $secret ) {
				set_transient( 'svopt_flash_secret_' . get_current_user_id(), $secret, 300 );
			}
		}

		$sanitized = array(
			'mode'                          => $mode,
			'allow_insecure_http'           => ! empty( $input['allow_insecure_http'] ),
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
			'show_media_library_info'       => ! empty( $input['show_media_library_info'] ),
			'optimize_video_preload'        => ! empty( $input['optimize_video_preload'] ),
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
	 * Atomically write .svopt/config.json inside the protected uploads/.svopt directory via WP_Filesystem.
	 *
	 * @param array<string, mixed> $settings Settings array.
	 * @return bool
	 */
	public static function write_config_file( $settings ) {
		if ( ! svopt_ensure_state_dir() ) {
			return false;
		}

		$paths       = svopt_get_upload_paths();
		$state_dir   = $paths['state_dir'];
		$config_file = $paths['config_file'];

		if ( ! wp_is_writable( $state_dir ) ) {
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

		$tmp_file = $state_dir . '/config.json.tmp';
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

		$settings = svopt_get_settings();
		$sidecar  = $this->meta_sync->get_sidecar_status();

		if ( 'remote' === ( $settings['mode'] ?? 'local' ) && $this->job_queue ) {
			$queued = $this->job_queue->enqueue_unprocessed_videos();
			set_transient(
				'svopt_scan_notice_' . get_current_user_id(),
				array(
					'mode'   => 'remote',
					'ok'     => true,
					'queued' => (int) $queued,
					'online' => ! empty( $sidecar['online'] ),
				),
				30
			);
			wp_safe_redirect( admin_url( 'options-general.php?page=sidecar-video-optimizer' ) );
			exit;
		}

		$scan    = $this->meta_sync->trigger_local_scan();
		$written = ! empty( $scan['ok'] );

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
	 * Handle nonce-protected "Retry Failed Jobs" action for Remote Worker Mode.
	 */
	public function handle_retry_failed() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'sidecar-video-optimizer' ) );
		}

		check_admin_referer( 'svopt_retry_failed_action' );

		$retried = $this->job_queue ? $this->job_queue->retry_failed_jobs() : 0;
		set_transient( 'svopt_retry_failed_notice_' . get_current_user_id(), (int) $retried, 30 );

		wp_safe_redirect( admin_url( 'options-general.php?page=sidecar-video-optimizer' ) );
		exit;
	}

	/**
	 * Handle nonce-protected "Clear Optimization History" action.
	 */
	public function handle_clear_history() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'sidecar-video-optimizer' ) );
		}

		check_admin_referer( 'svopt_clear_history_action' );

		$cleared_videos = $this->meta_sync->clear_optimization_history();
		set_transient( 'svopt_clear_history_notice_' . get_current_user_id(), (int) $cleared_videos, 30 );

		wp_safe_redirect( admin_url( 'options-general.php?page=sidecar-video-optimizer' ) );
		exit;
	}

	/**
	 * Handle nonce-protected "Regenerate Secret" action for Remote Worker Mode.
	 */
	public function handle_regenerate_secret() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'sidecar-video-optimizer' ) );
		}

		check_admin_referer( 'svopt_regenerate_secret_action' );
		$new_secret = SVOPT_Remote_API::regenerate_secret();
		set_transient( 'svopt_flash_secret_' . get_current_user_id(), $new_secret, 300 );
		set_transient( 'svopt_secret_notice_' . get_current_user_id(), 1, 30 );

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
				esc_html__( 'Sidecar Video Optimizer could not write .svopt/config.json in the uploads directory. Check directory permissions.', 'sidecar-video-optimizer' ) .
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
			if ( 'remote' === ( $scan_notice['mode'] ?? 'local' ) ) {
				$queued = isset( $scan_notice['queued'] ) ? (int) $scan_notice['queued'] : 0;
				if ( $queued > 0 ) {
					echo '<div class="notice notice-success is-dismissible"><p>' .
						esc_html(
							sprintf(
								/* translators: %d: queued unprocessed video count */
								__( 'Queued %d unprocessed video(s) for the remote worker.', 'sidecar-video-optimizer' ),
								$queued
							)
						) .
						'</p></div>';
				} else {
					echo '<div class="notice notice-info is-dismissible"><p>' .
						esc_html__( 'All existing Media Library videos are already optimized or queued.', 'sidecar-video-optimizer' ) .
						'</p></div>';
				}
			} elseif ( empty( $scan_notice['ok'] ) ) {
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

		$secret_key = 'svopt_secret_notice_' . get_current_user_id();
		if ( get_transient( $secret_key ) ) {
			delete_transient( $secret_key );
			echo '<div class="notice notice-success is-dismissible"><p>' .
				esc_html__( 'Generated a new remote worker secret. The previous secret has been permanently invalidated — copy the new secret shown once below and update WP_SECRET in your Docker container.', 'sidecar-video-optimizer' ) .
				'</p></div>';
		}

		$retry_failed_key = 'svopt_retry_failed_notice_' . get_current_user_id();
		$retried_failed   = get_transient( $retry_failed_key );
		if ( false !== $retried_failed ) {
			delete_transient( $retry_failed_key );
			echo '<div class="notice notice-success is-dismissible"><p>' .
				esc_html(
					sprintf(
						/* translators: %d: number of requeued failed jobs */
						__( 'Requeued %d failed remote job(s) for retry.', 'sidecar-video-optimizer' ),
						(int) $retried_failed
					)
				) .
				'</p></div>';
		}

		$clear_history_key = 'svopt_clear_history_notice_' . get_current_user_id();
		$cleared_count     = get_transient( $clear_history_key );
		if ( false !== $cleared_count ) {
			delete_transient( $clear_history_key );
			echo '<div class="notice notice-success is-dismissible"><p>' .
				esc_html(
					sprintf(
						/* translators: %d: number of video attachments whose history was cleared */
						__( 'Optimization history cleared (%d video(s) reset to Not Yet Processed). No video files, poster images, or posts were deleted. You can now scan all videos or optimize individual videos against your current settings.', 'sidecar-video-optimizer' ),
						(int) $cleared_count
					)
				) .
				'</p></div>';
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

		$settings       = svopt_get_settings();
		$is_remote      = ( 'remote' === ( $settings['mode'] ?? 'local' ) );
		$flashed_secret = '';
		$has_secret     = false;
		if ( $is_remote ) {
			$flash_key = 'svopt_flash_secret_' . get_current_user_id();
			$flash_val = get_transient( $flash_key );
			if ( is_string( $flash_val ) && '' !== $flash_val ) {
				delete_transient( $flash_key );
				$flashed_secret = $flash_val;
			}
			$existing_secret = SVOPT_Remote_API::get_secret();
			if ( '' === $existing_secret ) {
				$flashed_secret = SVOPT_Remote_API::ensure_secret();
				$has_secret     = ( '' !== $flashed_secret );
			} else {
				$has_secret = true;
			}
		}
		$state          = (string) ( $sidecar['state'] ?? 'offline' );
		$current_file   = (string) ( $sidecar['current_file'] ?? '' );
		$encoder_label = ! empty( $sidecar['hw_accel_label'] )
			? (string) $sidecar['hw_accel_label']
			: ( ! empty( $sidecar['vaapi_available'] ) ? __( 'VAAPI GPU', 'sidecar-video-optimizer' ) : __( 'CPU libx264', 'sidecar-video-optimizer' ) );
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
			$banner_headline = $is_remote
				? __( 'Remote Worker Online — Polling WordPress queue', 'sidecar-video-optimizer' )
				: __( 'Sidecar Online — Watching /uploads for new videos', 'sidecar-video-optimizer' );
		} else {
			$banner_headline = $is_remote
				? __( 'Remote Worker Offline — Not responding', 'sidecar-video-optimizer' )
				: __( 'Sidecar Offline — Not responding', 'sidecar-video-optimizer' );
		}

		if ( 'offline' !== $state ) {
			$banner_subline = $is_remote
				? __( 'Connected to remote worker over HTTPS/REST', 'sidecar-video-optimizer' )
				: __( 'Connected to sidecar container', 'sidecar-video-optimizer' );
		} elseif ( null !== $heartbeat_age ) {
			$banner_subline = $is_remote
				? sprintf(
					/* translators: %s: elapsed time since remote worker was last seen */
					__( 'Last seen %s ago — ensure the remote worker container is running with MODE=remote, WP_URL, and WP_SECRET.', 'sidecar-video-optimizer' ),
					$this->format_elapsed_duration( (int) $heartbeat_age )
				)
				: sprintf(
					/* translators: %s: elapsed time since sidecar was last seen */
					__( 'Last seen %s ago — ensure the sidecar container is running and sharing /uploads.', 'sidecar-video-optimizer' ),
					$this->format_elapsed_duration( (int) $heartbeat_age )
				);
		} else {
			$banner_subline = $is_remote
				? __( 'Start your remote Docker worker with MODE=remote, WP_URL, and WP_SECRET (see connection details below).', 'sidecar-video-optimizer' )
				: __( 'Ensure the sidecar container is running and sharing the /uploads volume.', 'sidecar-video-optimizer' );
		}

		if ( $scan_requested && 'scanning' !== $state ) {
			$banner_subline .= ' · ' . __( 'Scan queued…', 'sidecar-video-optimizer' );
		}

		$failed_count = isset( $stats['failed_count'] ) ? (int) $stats['failed_count'] : 0;
		if ( $failed_count > 0 ) {
			$unprocessed_sub = sprintf(
				/* translators: 1: pending newly uploaded count, 2: older untracked count, 3: failed job count */
				__( '%1$d newly uploaded · %2$d older untracked · %3$d failed', 'sidecar-video-optimizer' ),
				(int) $stats['pending_count'],
				(int) $stats['untracked_count'],
				$failed_count
			);
		} else {
			$unprocessed_sub = sprintf(
				/* translators: 1: pending newly uploaded count, 2: older untracked count */
				__( '%1$d newly uploaded · %2$d older untracked', 'sidecar-video-optimizer' ),
				(int) $stats['pending_count'],
				(int) $stats['untracked_count']
			);
		}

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
							<td><strong><?php esc_html_e( 'Deployment Mode', 'sidecar-video-optimizer' ); ?></strong></td>
							<td><?php echo $is_remote ? esc_html__( 'Remote Worker (Pull over REST)', 'sidecar-video-optimizer' ) : esc_html__( 'Local Sidecar (Shared /uploads)', 'sidecar-video-optimizer' ); ?></td>
						</tr>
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
						<?php if ( ! $is_remote ) : ?>
							<tr>
								<td><strong><?php esc_html_e( 'Sidecar Config File', 'sidecar-video-optimizer' ); ?></strong></td>
								<td id="svopt-row-config"><code><?php echo esc_html( '.svopt/' . basename( $paths['config_file'] ) ); ?></code> — <?php echo $config_ok ? esc_html__( 'Present', 'sidecar-video-optimizer' ) : esc_html__( 'Missing (save settings to generate)', 'sidecar-video-optimizer' ); ?></td>
							</tr>
						<?php endif; ?>
						<tr>
							<td><strong><?php echo $is_remote ? esc_html__( 'Pending Remote Worker Jobs', 'sidecar-video-optimizer' ) : esc_html__( 'Completed Jobs Awaiting WP Sync', 'sidecar-video-optimizer' ); ?></strong></td>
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
						<?php submit_button( $is_remote ? __( 'Queue All Unprocessed Videos', 'sidecar-video-optimizer' ) : __( 'Scan & Optimize Unprocessed Videos', 'sidecar-video-optimizer' ), 'primary', 'submit', false ); ?>
					</form>

					<?php if ( ! $is_remote ) : ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="svopt-action-form">
							<input type="hidden" name="action" value="svopt_process_queue" />
							<?php wp_nonce_field( 'svopt_process_queue_action' ); ?>
							<?php submit_button( __( 'Process Sync Queue Now', 'sidecar-video-optimizer' ), 'secondary', 'submit', false ); ?>
						</form>
					<?php else : ?>
						<form id="svopt-retry-failed-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="svopt-action-form"<?php echo $failed_count <= 0 ? ' hidden' : ''; ?>>
							<input type="hidden" name="action" value="svopt_retry_failed" />
							<?php wp_nonce_field( 'svopt_retry_failed_action' ); ?>
							<?php submit_button( __( 'Retry Failed Jobs', 'sidecar-video-optimizer' ), 'secondary', 'submit', false ); ?>
						</form>
					<?php endif; ?>

					<span id="svopt-live-indicator" class="svopt-live-indicator"><?php esc_html_e( 'Live auto-refresh active', 'sidecar-video-optimizer' ); ?></span>
				</div>

				<div class="svopt-maintenance-row">
					<p class="svopt-maintenance-copy">
						<strong><?php esc_html_e( 'Re-evaluate After Lowering Settings:', 'sidecar-video-optimizer' ); ?></strong>
						<?php esc_html_e( 'Clearing optimization history resets tracking status and savings counters so existing videos can be checked again against your current resolution and bitrate limits.', 'sidecar-video-optimizer' ); ?>
						<strong><?php esc_html_e( 'No video files, poster images, or posts are deleted.', 'sidecar-video-optimizer' ); ?></strong>
					</p>
					<form
						method="post"
						action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
						class="svopt-action-form"
						data-svopt-confirm="<?php echo esc_attr__( "Clear optimization history for all videos?\n\nNo video files, poster images, or posts will be deleted. This only resets optimization status and savings counters so videos can be checked again against your current settings.", 'sidecar-video-optimizer' ); ?>"
					>
						<input type="hidden" name="action" value="svopt_clear_history" />
						<?php wp_nonce_field( 'svopt_clear_history_action' ); ?>
						<button type="submit" class="button svopt-clear-history-btn"><?php esc_html_e( 'Clear Optimization History', 'sidecar-video-optimizer' ); ?></button>
					</form>
				</div>
			</div>

			<?php if ( $is_remote ) : ?>
				<?php $this->render_remote_connection_card( $flashed_secret, $has_secret, ! empty( $settings['allow_insecure_http'] ) ); ?>
			<?php endif; ?>

			<?php $total_videos = isset( $stats['total_videos'] ) ? (int) $stats['total_videos'] : 0; ?>
			<div class="card svopt-recent-card">
				<div class="svopt-recent-header">
					<h2 id="svopt-activity-title" class="title"><?php esc_html_e( 'Recent Video Activity', 'sidecar-video-optimizer' ); ?></h2>
					<button
						type="button"
						id="svopt-toggle-activity-btn"
						class="button button-secondary"
						data-total="<?php echo esc_attr( (string) $total_videos ); ?>"
						<?php echo $total_videos <= 5 ? 'hidden' : ''; ?>
					>
						<?php
						echo esc_html(
							sprintf(
								/* translators: %d: total number of videos */
								__( 'Show All Activity (%d)', 'sidecar-video-optimizer' ),
								$total_videos
							)
						);
						?>
					</button>
				</div>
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
								$v_id         = (int) $item['id'];
								$v_status     = (string) $item['status'];
								$v_ext        = isset( $item['ext'] ) ? (string) $item['ext'] : '';
								$v_last_error = ( 'failed' === $v_status && ! empty( $item['last_error'] ) ) ? (string) $item['last_error'] : '';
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
									<td><?php $this->render_video_status_cell( $v_id, $v_status, $v_ext, $v_last_error, 'settings' ); ?></td>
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
				<div id="svopt-activity-footer" class="svopt-activity-footer" hidden>
					<span id="svopt-activity-count" class="svopt-activity-count"></span>
					<button type="button" id="svopt-load-more-activity-btn" class="button" hidden><?php esc_html_e( 'Load More', 'sidecar-video-optimizer' ); ?></button>
				</div>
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
	 * Register the Video Optimization column in the Media Library list view (administrators only).
	 *
	 * @param array<string, string> $columns Existing Media Library columns.
	 * @return array<string, string>
	 */
	public function add_media_library_column( $columns ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return $columns;
		}
		$settings = svopt_get_settings();
		if ( empty( $settings['show_media_library_info'] ) ) {
			return $columns;
		}
		$columns['svopt_optimization'] = __( 'Video Optimization', 'sidecar-video-optimizer' );
		return $columns;
	}

	/**
	 * Render optimization status, inline action controls, size savings, and codec details for Media Library videos.
	 *
	 * @param string $column_name Current column key.
	 * @param int    $post_id     Attachment post ID.
	 */
	public function render_media_library_column( $column_name, $post_id ) {
		if ( 'svopt_optimization' !== $column_name || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings = svopt_get_settings();
		if ( empty( $settings['show_media_library_info'] ) ) {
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
		$last_error   = sanitize_text_field( (string) get_post_meta( $post_id, '_svopt_last_error', true ) );
		$source_codec = sanitize_text_field( (string) get_post_meta( $post_id, '_svopt_source_codec', true ) );
		$opt_codec    = sanitize_text_field( (string) get_post_meta( $post_id, '_svopt_opt_codec', true ) );
		$orig_bytes   = (int) get_post_meta( $post_id, '_svopt_orig_size', true );
		$opt_bytes    = (int) get_post_meta( $post_id, '_svopt_opt_size', true );
		$attached     = (string) get_post_meta( $post_id, '_wp_attached_file', true );
		$ext          = '' !== $attached ? strtolower( (string) pathinfo( $attached, PATHINFO_EXTENSION ) ) : '';

		if ( '' !== $ver ) {
			$status = ( 'fast_path' === $raw_status ) ? 'fast_path' : 'transcoded';
		} elseif ( 'pending' === $raw_status ) {
			$status = 'pending';
		} elseif ( 'failed' === $raw_status ) {
			$status = 'failed';
		} else {
			$status = 'untracked';
		}

		$this->render_video_status_cell( $post_id, $status, $ext, $last_error, 'media' );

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

	/**
	 * Render a shared status badge and interactive Optimize / Retry / Force Re-check wrapper.
	 *
	 * @param int    $video_id   Video attachment ID.
	 * @param string $status     Status key (transcoded, fast_path, pending, failed, untracked).
	 * @param string $ext        Lowercase file extension.
	 * @param string $last_error Error summary when status is failed.
	 * @param string $context    Display context ('settings' or 'media').
	 */
	private function render_video_status_cell( $video_id, $status, $ext, $last_error = '', $context = 'settings' ) {
		$status = sanitize_key( (string) $status );
		if ( '' === $status ) {
			$status = 'untracked';
		}

		if ( 'transcoded' === $status ) {
			$status_text = __( 'Optimized', 'sidecar-video-optimizer' );
		} elseif ( 'fast_path' === $status ) {
			$status_text = ( 'settings' === $context )
				? __( 'Already Optimal', 'sidecar-video-optimizer' )
				: __( 'Already optimal', 'sidecar-video-optimizer' );
		} elseif ( 'pending' === $status ) {
			$status_text = ( 'settings' === $context )
				? __( 'Awaiting Sidecar', 'sidecar-video-optimizer' )
				: __( 'Pending', 'sidecar-video-optimizer' );
		} elseif ( 'failed' === $status ) {
			$status_text = __( 'Failed', 'sidecar-video-optimizer' );
		} else {
			$status      = 'untracked';
			$status_text = ( 'settings' === $context )
				? __( 'Not Yet Processed', 'sidecar-video-optimizer' )
				: __( 'Not optimized', 'sidecar-video-optimizer' );
		}
		?>
		<div
			class="svopt-status-cell"
			data-svopt-video-id="<?php echo esc_attr( (string) (int) $video_id ); ?>"
			data-svopt-status="<?php echo esc_attr( $status ); ?>"
			data-svopt-ext="<?php echo esc_attr( strtolower( (string) $ext ) ); ?>"
			data-svopt-context="<?php echo esc_attr( $context ); ?>"
		>
			<div class="svopt-status-line">
				<?php if ( 'transcoded' === $status || 'fast_path' === $status ) : ?>
					<button
						type="button"
						class="<?php echo esc_attr( 'svopt-badge svopt-badge-' . $status . ' svopt-badge-clickable' ); ?>"
						data-svopt-action="prompt-recheck"
						title="<?php echo esc_attr__( 'Click to force re-check against current settings', 'sidecar-video-optimizer' ); ?>"
						aria-expanded="false"
					><?php echo esc_html( $status_text ); ?></button>
				<?php else : ?>
					<span class="<?php echo esc_attr( 'svopt-badge svopt-badge-' . $status ); ?>"><?php echo esc_html( $status_text ); ?></span>
					<?php if ( 'untracked' === $status ) : ?>
						<button type="button" class="button button-small svopt-inline-action-btn" data-svopt-action="optimize"><?php esc_html_e( 'Optimize', 'sidecar-video-optimizer' ); ?></button>
					<?php elseif ( 'failed' === $status ) : ?>
						<button type="button" class="button button-small svopt-inline-action-btn" data-svopt-action="retry"><?php esc_html_e( 'Retry', 'sidecar-video-optimizer' ); ?></button>
					<?php endif; ?>
				<?php endif; ?>
			</div>
			<?php if ( 'failed' === $status && '' !== $last_error ) : ?>
				<div class="svopt-media-error"><?php echo esc_html( $last_error ); ?></div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render the Deployment Mode radio selector with Local vs Remote bandwidth and architecture guidance.
	 */
	public function render_mode_field() {
		$settings = svopt_get_settings();
		$current  = ( 'remote' === ( $settings['mode'] ?? 'local' ) ) ? 'remote' : 'local';
		$name     = SVOPT_OPTION_KEY . '[mode]';
		?>
		<fieldset class="svopt-mode-list">
			<label class="svopt-mode-option">
				<input type="radio" name="<?php echo esc_attr( $name ); ?>" value="local" <?php checked( $current, 'local' ); ?> />
				<span class="svopt-mode-copy">
					<strong><?php esc_html_e( 'Local Sidecar (Shared /uploads volume — Recommended when possible)', 'sidecar-video-optimizer' ); ?></strong>
					<span class="description svopt-mode-desc">
						<?php esc_html_e( 'WordPress and Docker run on the same host and share /uploads. Zero network transfer, fastest turnaround, and zero hosting bandwidth consumption.', 'sidecar-video-optimizer' ); ?>
					</span>
				</span>
			</label>

			<label class="svopt-mode-option">
				<input type="radio" name="<?php echo esc_attr( $name ); ?>" value="remote" <?php checked( $current, 'remote' ); ?> />
				<span class="svopt-mode-copy">
					<strong><?php esc_html_e( 'Remote Worker (Pull-based HTTPS across networks)', 'sidecar-video-optimizer' ); ?></strong>
					<span class="description svopt-mode-desc">
						<?php esc_html_e( 'Run the Docker worker on a separate server or home GPU/NAS while WordPress lives on a VPS or shared host—zero open ports required on the worker. Network usage: each new video is downloaded once by the worker and the optimized MP4 is uploaded back in 5 MB chunks (already-optimal fast-path videos skip video re-upload).', 'sidecar-video-optimizer' ); ?>
					</span>
				</span>
			</label>
		</fieldset>
		<?php
	}

	/**
	 * Render Remote Worker connection credentials and copyable Docker Compose example.
	 *
	 * The shared secret value is rendered only once immediately after initial generation or regeneration.
	 *
	 * @param string $flashed_secret      Newly generated secret to display once (or empty when already persisted).
	 * @param bool   $has_secret          Whether a secret is currently configured.
	 * @param bool   $allow_insecure_http Whether HTTP is allowed.
	 */
	private function render_remote_connection_card( $flashed_secret, $has_secret, $allow_insecure_http ) {
		$site_url = untrailingslashit( home_url() );
		$compose  = "services:\n"
			. "  sidecar-video-optimizer:\n"
			. "    image: ghcr.io/erbros/sidecar-video-optimizer:latest\n"
			. "    restart: unless-stopped\n"
			. "    devices:\n"
			. "      - /dev/dri:/dev/dri # Remove on CPU-only / ARM64 / NVIDIA-only hosts\n"
			. "    environment:\n"
			. "      MODE: remote\n"
			. "      WP_URL: " . $site_url . "\n"
			. "      WP_SECRET: \${WP_SECRET}\n";
		if ( $allow_insecure_http ) {
			$compose .= "      ALLOW_INSECURE_HTTP: \"true\"\n";
		}
		$compose .= "      # Optional extra WordPress sites sharing this worker:\n"
			. "      # WP_SITE_1_URL: https://second-site.example\n"
			. "      # WP_SITE_1_SECRET: \${WP_SITE_1_SECRET}\n";
		?>
		<div class="card svopt-remote-card">
			<h2 class="title"><?php esc_html_e( 'Remote Worker Connection', 'sidecar-video-optimizer' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'Connect your remote Docker worker using the URL and shared 256-bit HMAC secret below. Store the secret in a .env file or secrets manager rather than committing it to Git.', 'sidecar-video-optimizer' ); ?>
			</p>

			<table class="form-table svopt-remote-table">
				<tbody>
					<tr>
						<th scope="row"><label for="svopt-remote-url"><?php esc_html_e( 'WordPress URL (WP_URL)', 'sidecar-video-optimizer' ); ?></label></th>
						<td>
							<div class="svopt-secret-row">
								<input type="text" id="svopt-remote-url" class="regular-text code" readonly value="<?php echo esc_attr( $site_url ); ?>" />
								<button type="button" class="button svopt-copy-btn" data-svopt-copy-target="svopt-remote-url"><?php esc_html_e( 'Copy', 'sidecar-video-optimizer' ); ?></button>
							</div>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="svopt-remote-secret"><?php esc_html_e( 'Shared Secret (WP_SECRET)', 'sidecar-video-optimizer' ); ?></label></th>
						<td>
							<?php if ( '' !== $flashed_secret ) : ?>
								<div class="svopt-secret-once-notice">
									<p class="svopt-secret-once-warning">
										<strong><?php esc_html_e( 'Copy this secret now — it is shown only once.', 'sidecar-video-optimizer' ); ?></strong>
										<?php esc_html_e( 'For security, it will not be displayed again after you leave or refresh this page. If you generate a new secret later, the previous secret is permanently invalidated.', 'sidecar-video-optimizer' ); ?>
									</p>
									<div class="svopt-secret-row">
										<input type="text" id="svopt-remote-secret" class="regular-text code" readonly value="<?php echo esc_attr( $flashed_secret ); ?>" />
										<button type="button" class="button svopt-copy-btn" data-svopt-copy-target="svopt-remote-secret"><?php esc_html_e( 'Copy', 'sidecar-video-optimizer' ); ?></button>
									</div>
								</div>
							<?php else : ?>
								<div class="svopt-secret-status">
									<code><?php echo $has_secret ? esc_html__( 'Configured (hidden for security)', 'sidecar-video-optimizer' ) : esc_html__( 'Not generated yet', 'sidecar-video-optimizer' ); ?></code>
								</div>
							<?php endif; ?>

							<form
								method="post"
								action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
								class="svopt-regenerate-form"
								<?php
								if ( $has_secret ) {
									echo 'data-svopt-confirm="' . esc_attr__( 'Generate a new remote worker secret? If you generate a new secret, the previous one is permanently invalidated and existing workers must be updated.', 'sidecar-video-optimizer' ) . '"';
								}
								?>
							>
								<input type="hidden" name="action" value="svopt_regenerate_secret" />
								<?php wp_nonce_field( 'svopt_regenerate_secret_action' ); ?>
								<?php submit_button( __( 'Generate New Secret', 'sidecar-video-optimizer' ), 'secondary small', 'submit', false ); ?>
							</form>
							<p class="description">
								<?php esc_html_e( 'Warning: generating a new secret immediately invalidates the previous one. Any running worker using the old secret will be disconnected until updated.', 'sidecar-video-optimizer' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="svopt-remote-compose"><?php esc_html_e( 'Docker Compose Snippet', 'sidecar-video-optimizer' ); ?></label></th>
						<td>
							<textarea id="svopt-remote-compose" class="large-text code svopt-compose-snippet" rows="11" readonly><?php echo esc_textarea( $compose ); ?></textarea>
							<p>
								<button type="button" class="button svopt-copy-btn" data-svopt-copy-target="svopt-remote-compose"><?php esc_html_e( 'Copy Compose Snippet', 'sidecar-video-optimizer' ); ?></button>
							</p>
						</td>
					</tr>
				</tbody>
			</table>
		</div>
		<?php
	}
}
