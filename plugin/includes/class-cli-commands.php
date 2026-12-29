<?php
/**
 * WP-CLI commands for Sidecar Video Optimizer.
 *
 * @package SidecarVideoOptimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

/**
 * Manage Sidecar Video Optimizer queues, scans, and status via WP-CLI.
 */
class SVOPT_CLI_Commands {

	/**
	 * Meta sync instance.
	 *
	 * @var SVOPT_Meta_Sync
	 */
	private $meta_sync;

	/**
	 * Job queue instance.
	 *
	 * @var SVOPT_Job_Queue
	 */
	private $job_queue;

	/**
	 * Constructor.
	 *
	 * @param SVOPT_Meta_Sync $meta_sync Meta sync instance.
	 * @param SVOPT_Job_Queue $job_queue Job queue instance.
	 */
	public function __construct( SVOPT_Meta_Sync $meta_sync, SVOPT_Job_Queue $job_queue ) {
		$this->meta_sync = $meta_sync;
		$this->job_queue = $job_queue;
	}

	/**
	 * Show current sidecar status and video library optimization stats.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Render output in a specific format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp svopt status
	 *     wp svopt status --format=json
	 *
	 * @param array<int, string>    $args       Positional args.
	 * @param array<string, string> $assoc_args Associative args.
	 */
	public function status( $args, $assoc_args ) {
		$settings = svopt_get_settings();
		$sidecar  = $this->meta_sync->get_sidecar_status();
		$stats    = $this->meta_sync->get_library_stats();
		$format   = isset( $assoc_args['format'] ) ? sanitize_key( (string) $assoc_args['format'] ) : 'table';

		$saved_bytes = isset( $stats['total_saved_bytes'] ) ? (int) $stats['total_saved_bytes'] : 0;
		$saved_pct   = isset( $stats['saved_percent'] ) ? (float) $stats['saved_percent'] : 0.0;
		$saved_label = $saved_bytes < 0
			? '+' . size_format( abs( $saved_bytes ), 1 ) . ' (+' . number_format_i18n( abs( $saved_pct ), 1 ) . '%)'
			: size_format( $saved_bytes, 1 ) . ' (' . number_format_i18n( $saved_pct, 1 ) . '%)';

		$rows = array(
			array(
				'metric' => 'mode',
				'value'  => ! empty( $sidecar['mode'] ) ? (string) $sidecar['mode'] : 'not_connected',
			),
			array(
				'metric' => 'enabled',
				'value'  => ! empty( $settings['enabled'] ) ? 'yes' : 'no',
			),
			array(
				'metric' => 'worker_state',
				'value'  => (string) ( $sidecar['state'] ?? 'offline' ),
			),
			array(
				'metric' => 'plugin_version',
				'value'  => defined( 'SVOPT_VERSION' ) ? SVOPT_VERSION : '',
			),
			array(
				'metric' => 'worker_version',
				'value'  => ! empty( $sidecar['worker_version'] ) ? (string) $sidecar['worker_version'] : 'unknown',
			),
			array(
				'metric' => 'version_status',
				'value'  => ( ! empty( $sidecar['online'] ) && empty( $sidecar['version_compatible'] ) )
					? (string) ( $sidecar['version_mismatch_message'] ?: $sidecar['version_mismatch'] )
					: 'compatible',
			),
			array(
				'metric' => 'hw_accel',
				'value'  => (string) ( $sidecar['hw_accel_label'] ?? 'CPU libx264' ),
			),
			array(
				'metric' => 'total_videos',
				'value'  => (int) ( $stats['total_videos'] ?? 0 ),
			),
			array(
				'metric' => 'optimized',
				'value'  => (int) ( $stats['transcoded_count'] ?? 0 ),
			),
			array(
				'metric' => 'already_optimal',
				'value'  => (int) ( $stats['fast_path_count'] ?? 0 ),
			),
			array(
				'metric' => 'deduplicated',
				'value'  => (int) ( $stats['deduplicated_count'] ?? 0 ),
			),
			array(
				'metric' => 'pending',
				'value'  => (int) ( $stats['pending_count'] ?? 0 ),
			),
			array(
				'metric' => 'untracked',
				'value'  => (int) ( $stats['untracked_count'] ?? 0 ),
			),
			array(
				'metric' => 'failed',
				'value'  => (int) ( $stats['failed_count'] ?? 0 ),
			),
			array(
				'metric' => 'sync_queue_pending',
				'value'  => (int) ( $stats['sync_queue_count'] ?? 0 ),
			),
			array(
				'metric' => 'storage_saved',
				'value'  => $saved_label,
			),
		);

		\WP_CLI\Utils\format_items( $format, $rows, array( 'metric', 'value' ) );
	}

	/**
	 * Queue all unprocessed videos in the WordPress job queue for processing by the Docker sidecar.
	 *
	 * ## OPTIONS
	 *
	 * [--requeue-failed]
	 * : Reset failed jobs back to pending before queueing unprocessed videos.
	 *
	 * ## EXAMPLES
	 *
	 *     wp svopt scan
	 *     wp svopt scan --requeue-failed
	 *
	 * @param array<int, string>    $args       Positional args.
	 * @param array<string, mixed>  $assoc_args Associative args.
	 */
	public function scan( $args, $assoc_args ) {
		$requeue_failed = isset( $assoc_args['requeue-failed'] );

		if ( $requeue_failed ) {
			$retried = $this->job_queue->retry_failed_jobs();
			if ( $retried > 0 ) {
				WP_CLI::log( sprintf( 'Reset %d failed job(s) back to pending.', $retried ) );
			}
		}

		$queued = $this->job_queue->enqueue_unprocessed_videos();
		WP_CLI::success( sprintf( 'Queued %d unprocessed video(s) for the Docker sidecar.', (int) $queued ) );
	}

	/**
	 * Run queue housekeeping: prune expired nonces, old completed jobs, and stale remote staging directories.
	 *
	 * ## EXAMPLES
	 *
	 *     wp svopt sync
	 *
	 * @param array<int, string>    $args       Positional args.
	 * @param array<string, string> $assoc_args Associative args.
	 */
	public function sync( $args, $assoc_args ) {
		$cleaned = $this->meta_sync->cleanup_stale_remote_tmp_dirs( 7200 );
		$pruned  = $this->job_queue->prune_old_completed_jobs( 30 );
		$nonces  = $this->job_queue->prune_expired_nonces();
		$pending = $this->job_queue->get_pending_count();
		$failed  = $this->job_queue->get_failed_count();

		WP_CLI::success(
			sprintf(
				'Housekeeping complete. Cleaned %d staging dir(s), pruned %d old job(s) and %d expired nonce(s). Pending: %d, Failed: %d.',
				$cleaned,
				$pruned,
				$nonces,
				$pending,
				$failed
			)
		);
	}

	/**
	 * Requeue permanently failed jobs back to pending.
	 *
	 * ## EXAMPLES
	 *
	 *     wp svopt retry-failed
	 *
	 * @subcommand retry-failed
	 * @param array<int, string>    $args       Positional args.
	 * @param array<string, string> $assoc_args Associative args.
	 */
	public function retry_failed( $args, $assoc_args ) {
		$retried = $this->job_queue->retry_failed_jobs();
		WP_CLI::success( sprintf( 'Requeued %d failed job(s).', (int) $retried ) );
	}
}
