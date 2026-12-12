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
	 * Show current sidecar/remote worker status and video library optimization stats.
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
		$this->meta_sync->maybe_flush_queue_now();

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
				'value'  => ( 'remote' === ( $settings['mode'] ?? 'local' ) ) ? 'remote' : 'local',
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
	 * Queue unprocessed videos (Remote Mode) or write the sidecar scan trigger (Local Mode).
	 *
	 * ## OPTIONS
	 *
	 * [--requeue-failed]
	 * : Reset failed jobs or stuck retry counters before triggering the scan.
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
		$settings       = svopt_get_settings();
		$is_remote      = ( 'remote' === ( $settings['mode'] ?? 'local' ) );
		$requeue_failed = isset( $assoc_args['requeue-failed'] );

		if ( $is_remote ) {
			if ( $requeue_failed ) {
				$retried = $this->job_queue->retry_failed_jobs();
				if ( $retried > 0 ) {
					WP_CLI::log( sprintf( 'Reset %d failed job(s) back to pending.', $retried ) );
				}
			}

			$queued = $this->job_queue->enqueue_unprocessed_videos();
			WP_CLI::success( sprintf( 'Queued %d unprocessed video(s) for remote worker.', (int) $queued ) );
			return;
		}

		if ( $requeue_failed ) {
			$reset = $this->meta_sync->reset_local_retry_counters();
			if ( $reset > 0 ) {
				WP_CLI::log( sprintf( 'Cleared retry counters on %d attachment(s).', $reset ) );
			}
		}

		$scan = $this->meta_sync->trigger_local_scan();
		if ( empty( $scan['ok'] ) ) {
			WP_CLI::error( 'Failed to write .svopt/scan in uploads directory.' );
		}

		WP_CLI::success(
			sprintf(
				'Local scan requested (%d unprocessed video path(s) targeted).',
				(int) ( $scan['count'] ?? 0 )
			)
		);
	}

	/**
	 * Process the completed sidecar metadata queue (Local Mode) or run queue housekeeping (Remote Mode).
	 *
	 * ## EXAMPLES
	 *
	 *     wp svopt sync
	 *
	 * @param array<int, string>    $args       Positional args.
	 * @param array<string, string> $assoc_args Associative args.
	 */
	public function sync( $args, $assoc_args ) {
		$settings = svopt_get_settings();
		if ( 'remote' === ( $settings['mode'] ?? 'local' ) ) {
			$cleaned = $this->meta_sync->cleanup_stale_remote_tmp_dirs( 7200 );
			$pruned  = $this->job_queue->prune_old_completed_jobs( 30 );
			$pending = $this->job_queue->get_pending_count();
			$failed  = $this->job_queue->get_failed_count();

			WP_CLI::success(
				sprintf(
					'Remote housekeeping complete. Cleaned %d temp dir(s), pruned %d old completed job(s). Pending: %d, Failed: %d.',
					$cleaned,
					$pruned,
					$pending,
					$failed
				)
			);
			return;
		}

		$summary = $this->meta_sync->process_queue();
		WP_CLI::success(
			sprintf(
				'Queue sync finished. Processed: %d, Retried: %d, Dropped: %d.',
				(int) ( $summary['processed'] ?? 0 ),
				(int) ( $summary['retried'] ?? 0 ),
				(int) ( $summary['dropped'] ?? 0 )
			)
		);
	}

	/**
	 * Requeue permanently failed jobs (Remote Mode) or stuck pending attachments (Local Mode).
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
		$settings = svopt_get_settings();
		if ( 'remote' === ( $settings['mode'] ?? 'local' ) ) {
			$retried = $this->job_queue->retry_failed_jobs();
			WP_CLI::success( sprintf( 'Requeued %d failed remote job(s).', (int) $retried ) );
			return;
		}

		$reset = $this->meta_sync->reset_local_retry_counters();
		$scan  = $this->meta_sync->trigger_local_scan();
		if ( empty( $scan['ok'] ) ) {
			WP_CLI::warning( sprintf( 'Cleared retry counters on %d attachment(s), but failed writing scan trigger file.', (int) $reset ) );
			return;
		}

		WP_CLI::success( sprintf( 'Cleared retry counters on %d attachment(s) and triggered local scan.', (int) $reset ) );
	}
}
