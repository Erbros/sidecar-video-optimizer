<?php
/**
 * Remote worker DB job queue: atomic claiming, renewable leases, and retry tracking.
 *
 * @package SidecarVideoOptimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SVOPT_Job_Queue {

	const DB_VERSION        = '2';
	const DB_VERSION_OPTION = 'svopt_db_version';
	const DEFAULT_LEASE_SEC = 300;
	const MAX_ATTEMPTS      = 3;

	/**
	 * Return the prefixed svopt_jobs table name.
	 *
	 * @return string
	 */
	public function get_table_name() {
		global $wpdb;

		return $wpdb->prefix . 'svopt_jobs';
	}

	/**
	 * Return the prefixed svopt_nonces table name.
	 *
	 * @return string
	 */
	public function get_nonce_table_name() {
		global $wpdb;

		return $wpdb->prefix . 'svopt_nonces';
	}

	/**
	 * Check whether a custom database table currently exists.
	 *
	 * @param string $table_name Fully prefixed table name.
	 * @return bool
	 */
	private function table_exists( $table_name ) {
		global $wpdb;

		// Verify custom table creation after dbDelta() before recording schema version.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$found = $wpdb->get_var(
			$wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table_name ) )
		);

		return $found === $table_name;
	}

	/**
	 * Create or upgrade the job queue table when DB_VERSION changes.
	 *
	 * Only persists DB_VERSION_OPTION after verifying the table actually exists so failed
	 * installations retry cleanly instead of leaving the queue permanently broken.
	 *
	 * @return bool True when the required schema is confirmed installed.
	 */
	public function maybe_install_table() {
		if ( get_option( self::DB_VERSION_OPTION ) === self::DB_VERSION ) {
			return true;
		}

		global $wpdb;

		$table           = $this->get_table_name();
		$nonce_table     = $this->get_nonce_table_name();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			attachment_id bigint(20) unsigned NOT NULL,
			rel_path varchar(512) NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'pending',
			worker_id varchar(128) NOT NULL DEFAULT '',
			lease_expires_at datetime NULL,
			attempts smallint(5) unsigned NOT NULL DEFAULT 0,
			max_attempts smallint(5) unsigned NOT NULL DEFAULT 3,
			last_error text NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY status_lease (status, lease_expires_at),
			KEY attachment_status (attachment_id, status)
		) {$charset_collate};";

		$nonce_sql = "CREATE TABLE {$nonce_table} (
			nonce_hash char(64) NOT NULL,
			expires_at bigint(20) unsigned NOT NULL,
			PRIMARY KEY  (nonce_hash),
			KEY expires_at (expires_at)
		) {$charset_collate};";

		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		dbDelta( $sql );
		dbDelta( $nonce_sql );

		if ( ! $this->table_exists( $table ) || ! $this->table_exists( $nonce_table ) ) {
			return false;
		}

		update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
		return true;
	}

	/**
	 * Enqueue a video attachment into the remote job queue.
	 *
	 * @param int    $attachment_id Attachment post ID.
	 * @param string $rel_path      Optional relative path inside uploads.
	 * @param bool   $force         When true, resets any prior failed job back to pending.
	 * @return int Job ID (or 0 on failure).
	 */
	public function enqueue_attachment( $attachment_id, $rel_path = '', $force = false ) {
		global $wpdb;

		if ( ! $this->maybe_install_table() ) {
			return 0;
		}

		$attachment_id = (int) $attachment_id;
		if ( $attachment_id <= 0 ) {
			return 0;
		}

		if ( '' === $rel_path ) {
			$rel_path = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		}
		$rel_path = ltrim( str_replace( '\\', '/', $rel_path ), '/' );
		if ( '' === $rel_path || false !== strpos( $rel_path, '..' ) ) {
			return 0;
		}

		$table     = $this->get_table_name();
		$now_mysql = gmdate( 'Y-m-d H:i:s' );

		// Lookup existing active (pending/claimed) job for this attachment or file path to avoid duplicate queue entries.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$active_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM %i
				 WHERE (attachment_id = %d OR rel_path = %s)
				   AND status IN ('pending', 'claimed')
				 ORDER BY id DESC
				 LIMIT 1",
				$table,
				$attachment_id,
				$rel_path
			)
		);

		if ( $active_id > 0 ) {
			update_post_meta( $attachment_id, '_svopt_opt_status', 'pending' );
			delete_post_meta( $attachment_id, '_svopt_last_error' );
			wp_cache_delete( 'summary', SVOPT_Meta_Sync::STATS_CACHE_GROUP );
			wp_cache_delete( 'unprocessed_paths', SVOPT_Meta_Sync::STATS_CACHE_GROUP );
			return $active_id;
		}

		if ( $force ) {
			// Reset most recent failed job if requested via manual scan trigger.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$failed_id = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM %i
					 WHERE (attachment_id = %d OR rel_path = %s)
					   AND status = 'failed'
					 ORDER BY id DESC
					 LIMIT 1",
					$table,
					$attachment_id,
					$rel_path
				)
			);

			if ( $failed_id > 0 ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->update(
					$table,
					array(
						'attachment_id'    => $attachment_id,
						'rel_path'         => $rel_path,
						'status'           => 'pending',
						'worker_id'        => '',
						'lease_expires_at' => null,
						'attempts'         => 0,
						'last_error'       => '',
						'updated_at'       => $now_mysql,
					),
					array( 'id' => $failed_id ),
					array( '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%s' ),
					array( '%d' )
				);
				update_post_meta( $attachment_id, '_svopt_opt_status', 'pending' );
				delete_post_meta( $attachment_id, '_svopt_last_error' );
				wp_cache_delete( 'summary', SVOPT_Meta_Sync::STATS_CACHE_GROUP );
				wp_cache_delete( 'unprocessed_paths', SVOPT_Meta_Sync::STATS_CACHE_GROUP );
				return $failed_id;
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$inserted = $wpdb->insert(
			$table,
			array(
				'attachment_id'    => $attachment_id,
				'rel_path'         => $rel_path,
				'status'           => 'pending',
				'worker_id'        => '',
				'lease_expires_at' => null,
				'attempts'         => 0,
				'max_attempts'     => self::MAX_ATTEMPTS,
				'last_error'       => '',
				'created_at'       => $now_mysql,
				'updated_at'       => $now_mysql,
			),
			array( '%d', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s' )
		);

		if ( ! $inserted ) {
			return 0;
		}

		update_post_meta( $attachment_id, '_svopt_opt_status', 'pending' );
		delete_post_meta( $attachment_id, '_svopt_last_error' );
		wp_cache_delete( 'summary', SVOPT_Meta_Sync::STATS_CACHE_GROUP );
		wp_cache_delete( 'unprocessed_paths', SVOPT_Meta_Sync::STATS_CACHE_GROUP );

		return (int) $wpdb->insert_id;
	}

	/**
	 * Fetch the most recent job row for an attachment ID (or shared relative file path).
	 *
	 * @param int    $attachment_id Attachment post ID.
	 * @param string $rel_path      Optional relative path inside uploads.
	 * @return array<string, mixed>|null
	 */
	public function get_latest_job_for_attachment( $attachment_id, $rel_path = '' ) {
		global $wpdb;

		$attachment_id = (int) $attachment_id;
		if ( $attachment_id <= 0 || ! $this->maybe_install_table() ) {
			return null;
		}

		$rel_path = ltrim( str_replace( '\\', '/', (string) $rel_path ), '/' );
		if ( '' !== $rel_path && false !== strpos( $rel_path, '..' ) ) {
			$rel_path = '';
		}

		$table = $this->get_table_name();

		if ( '' !== $rel_path ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$row = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT id, status, lease_expires_at, last_error FROM %i
					 WHERE (attachment_id = %d OR rel_path = %s)
					 ORDER BY id DESC
					 LIMIT 1',
					$table,
					$attachment_id,
					$rel_path
				),
				ARRAY_A
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$row = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT id, status, lease_expires_at, last_error FROM %i
					 WHERE attachment_id = %d
					 ORDER BY id DESC
					 LIMIT 1',
					$table,
					$attachment_id
				),
				ARRAY_A
			);
		}

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Enqueue all unprocessed video attachments (and mark untracked ones pending) for remote workers.
	 *
	 * @return int Number of attachments queued.
	 */
	public function enqueue_unprocessed_videos() {
		global $wpdb;

		if ( ! $this->maybe_install_table() ) {
			return 0;
		}

		$video_mime_like = $wpdb->esc_like( 'video/' ) . '%';

		// Fetch unoptimized video attachments so remote workers can process them cleanly.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, pm_file.meta_value AS rel_path
				 FROM {$wpdb->posts} p
				 INNER JOIN {$wpdb->postmeta} pm_file ON (p.ID = pm_file.post_id AND pm_file.meta_key = '_wp_attached_file')
				 LEFT JOIN {$wpdb->postmeta} pm_ver ON (p.ID = pm_ver.post_id AND pm_ver.meta_key = '_svopt_opt_ver')
				 WHERE p.post_type = 'attachment'
				   AND p.post_mime_type LIKE %s
				   AND p.post_status <> 'trash'
				   AND pm_file.meta_value IS NOT NULL
				   AND pm_file.meta_value <> ''
				   AND (pm_ver.meta_value IS NULL OR pm_ver.meta_value = '')
				 ORDER BY p.ID ASC",
				$video_mime_like
			),
			ARRAY_A
		);

		if ( ! is_array( $rows ) || empty( $rows ) ) {
			return 0;
		}

		$queued = 0;
		$now    = (string) time();

		foreach ( $rows as $row ) {
			$attachment_id = isset( $row['ID'] ) ? (int) $row['ID'] : 0;
			$rel_path      = isset( $row['rel_path'] ) ? (string) $row['rel_path'] : '';
			if ( $attachment_id <= 0 || '' === $rel_path ) {
				continue;
			}

			// Skip in-flight duplicate uploads waiting on an active pending leader so no redundant job is created.
			$pending_of = (int) get_post_meta( $attachment_id, '_svopt_dedup_pending_of', true );
			if (
				$pending_of > 0 &&
				'trash' !== get_post_status( $pending_of ) &&
				'pending' === (string) get_post_meta( $pending_of, '_svopt_opt_status', true ) &&
				'' === (string) get_post_meta( $pending_of, '_svopt_opt_ver', true )
			) {
				continue;
			}
			if ( $pending_of > 0 ) {
				delete_post_meta( $attachment_id, '_svopt_dedup_pending_of' );
				delete_post_meta( $attachment_id, '_svopt_dedup_orig_size' );
			}

			$job_id = $this->enqueue_attachment( $attachment_id, $rel_path, true );
			if ( $job_id > 0 ) {
				update_post_meta( $attachment_id, '_svopt_opt_status', 'pending' );
				if ( '' === (string) get_post_meta( $attachment_id, '_svopt_opt_queued_at', true ) ) {
					update_post_meta( $attachment_id, '_svopt_opt_queued_at', $now );
				}
				$queued++;
			}
		}

		wp_cache_delete( 'summary', SVOPT_Meta_Sync::STATS_CACHE_GROUP );
		wp_cache_delete( 'unprocessed_paths', SVOPT_Meta_Sync::STATS_CACHE_GROUP );

		return $queued;
	}

	/**
	 * Return the number of jobs waiting to be claimed (pending or with expired leases).
	 *
	 * @return int
	 */
	public function get_pending_count() {
		global $wpdb;

		if ( ! $this->maybe_install_table() ) {
			return 0;
		}

		$table     = $this->get_table_name();
		$now_mysql = gmdate( 'Y-m-d H:i:s' );

		// Count claimable pending or lease-expired jobs directly from DB queue.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				 WHERE (status = 'pending' OR (status = 'claimed' AND lease_expires_at < %s))
				   AND attempts < max_attempts",
				$table,
				$now_mysql
			)
		);
	}

	/**
	 * Return the number of jobs that permanently failed after exhausting retries.
	 *
	 * @return int
	 */
	public function get_failed_count() {
		global $wpdb;

		if ( ! $this->maybe_install_table() ) {
			return 0;
		}
		$table = $this->get_table_name();

		// Count permanently failed jobs directly from the DB queue.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status = 'failed'", $table ) );
	}

	/**
	 * Requeue all failed jobs and clear the attachment error state so remote workers retry them.
	 *
	 * @return int Number of failed jobs requeued.
	 */
	public function retry_failed_jobs() {
		global $wpdb;

		if ( ! $this->maybe_install_table() ) {
			return 0;
		}
		$table = $this->get_table_name();

		// Fetch all failed job rows so corresponding attachment meta can be reset atomically alongside the queue update.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT id, attachment_id, rel_path FROM %i WHERE status = 'failed'", $table ),
			ARRAY_A
		);

		if ( ! is_array( $rows ) || empty( $rows ) ) {
			return 0;
		}

		$now_mysql = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$table,
			array(
				'status'           => 'pending',
				'worker_id'        => '',
				'lease_expires_at' => null,
				'attempts'         => 0,
				'last_error'       => '',
				'updated_at'       => $now_mysql,
			),
			array( 'status' => 'failed' ),
			array( '%s', '%s', '%s', '%d', '%s', '%s' ),
			array( '%s' )
		);

		foreach ( $rows as $row ) {
			$attachment_id = isset( $row['attachment_id'] ) ? (int) $row['attachment_id'] : 0;
			$rel_path      = isset( $row['rel_path'] ) ? (string) $row['rel_path'] : '';
			$target_ids    = array();
			if ( $attachment_id > 0 ) {
				$target_ids[] = $attachment_id;
			}
			if ( '' !== $rel_path && class_exists( 'SVOPT_Meta_Sync' ) ) {
				foreach ( SVOPT_Meta_Sync::get_attachment_ids_by_rel_path( $rel_path ) as $sibling_id ) {
					if ( $sibling_id !== $attachment_id && 'failed' === (string) get_post_meta( $sibling_id, '_svopt_opt_status', true ) && '' === (string) get_post_meta( $sibling_id, '_svopt_opt_ver', true ) ) {
						$target_ids[] = $sibling_id;
					}
				}
			}
			foreach ( array_unique( $target_ids ) as $tid ) {
				update_post_meta( $tid, '_svopt_opt_status', 'pending' );
				delete_post_meta( $tid, '_svopt_last_error' );
			}
		}

		wp_cache_delete( 'summary', SVOPT_Meta_Sync::STATS_CACHE_GROUP );
		wp_cache_delete( 'unprocessed_paths', SVOPT_Meta_Sync::STATS_CACHE_GROUP );

		return count( $rows );
	}

	/**
	 * Prune completed remote jobs older than the given retention window.
	 *
	 * @param int $days Number of days to retain completed rows.
	 * @return int Number of deleted rows.
	 */
	public function prune_old_completed_jobs( $days = 30 ) {
		global $wpdb;

		if ( ! $this->maybe_install_table() ) {
			return 0;
		}
		$table  = $this->get_table_name();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( max( 1, (int) $days ) * DAY_IN_SECONDS ) );

		// Prune historical completed job records older than the retention window to keep the queue table lean.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM %i
				 WHERE status = 'completed'
				   AND updated_at < %s",
				$table,
				$cutoff
			)
		);

		return false !== $deleted ? (int) $deleted : 0;
	}

	/**
	 * Atomically claim the next available pending or lease-expired job for a remote worker.
	 *
	 * @param string $worker_id Unique worker identifier.
	 * @param int    $lease_sec Lease duration in seconds.
	 * @return array<string, mixed>|null Claimed job row or null when queue is empty.
	 */
	public function claim_next_job( $worker_id, $lease_sec = self::DEFAULT_LEASE_SEC ) {
		global $wpdb;

		if ( ! $this->maybe_install_table() ) {
			return null;
		}

		$table     = $this->get_table_name();
		$worker_id = sanitize_text_field( (string) $worker_id );
		if ( '' === $worker_id ) {
			$worker_id = 'remote-worker';
		}

		$lease_sec = max( 60, (int) $lease_sec );

		for ( $try = 0; $try < 3; $try++ ) {
			$now_ts     = time();
			$now_mysql  = gmdate( 'Y-m-d H:i:s', $now_ts );
			$lease_at   = gmdate( 'Y-m-d H:i:s', $now_ts + $lease_sec );

			// Select oldest claimable job (pending or expired lease).
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$candidate_id = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM %i
					 WHERE (status = 'pending' OR (status = 'claimed' AND lease_expires_at < %s))
					   AND attempts < max_attempts
					 ORDER BY id ASC
					 LIMIT 1",
					$table,
					$now_mysql
				)
			);

			if ( $candidate_id <= 0 ) {
				return null;
			}

			// Atomically claim the row if still pending or lease-expired.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$updated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i
					 SET status = 'claimed',
					     worker_id = %s,
					     lease_expires_at = %s,
					     attempts = attempts + 1,
					     updated_at = %s
					 WHERE id = %d
					   AND (status = 'pending' OR (status = 'claimed' AND lease_expires_at < %s))",
					$table,
					$worker_id,
					$lease_at,
					$now_mysql,
					$candidate_id,
					$now_mysql
				)
			);

			if ( $updated > 0 ) {
				return $this->get_claimed_job( $candidate_id, $worker_id );
			}
		}

		return null;
	}

	/**
	 * Fetch a job row if currently claimed by the specified worker.
	 *
	 * @param int    $job_id    Job ID.
	 * @param string $worker_id Worker identifier.
	 * @return array<string, mixed>|null
	 */
	public function get_claimed_job( $job_id, $worker_id ) {
		global $wpdb;

		$table     = $this->get_table_name();
		$job_id    = (int) $job_id;
		$worker_id = sanitize_text_field( (string) $worker_id );

		if ( $job_id <= 0 || '' === $worker_id ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i
				 WHERE id = %d
				   AND status = 'claimed'
				   AND worker_id = %s
				 LIMIT 1",
				$table,
				$job_id,
				$worker_id
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Extend the active lease for a claimed job while transcoding runs.
	 *
	 * @param int    $job_id    Job ID.
	 * @param string $worker_id Worker identifier.
	 * @param int    $lease_sec Lease duration in seconds.
	 * @return bool
	 */
	public function extend_lease( $job_id, $worker_id, $lease_sec = self::DEFAULT_LEASE_SEC ) {
		global $wpdb;

		$table     = $this->get_table_name();
		$now_ts    = time();
		$now_mysql = gmdate( 'Y-m-d H:i:s', $now_ts );
		$lease_at  = gmdate( 'Y-m-d H:i:s', $now_ts + max( 60, (int) $lease_sec ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $wpdb->update(
			$table,
			array(
				'lease_expires_at' => $lease_at,
				'updated_at'       => $now_mysql,
			),
			array(
				'id'        => (int) $job_id,
				'status'    => 'claimed',
				'worker_id' => sanitize_text_field( (string) $worker_id ),
			),
			array( '%s', '%s' ),
			array( '%d', '%s', '%s' )
		);

		return false !== $updated && $updated > 0;
	}

	/**
	 * Mark a claimed job completed.
	 *
	 * @param int    $job_id    Job ID.
	 * @param string $worker_id Worker identifier.
	 * @return bool
	 */
	public function complete_job( $job_id, $worker_id ) {
		global $wpdb;

		$table     = $this->get_table_name();
		$now_mysql = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $wpdb->update(
			$table,
			array(
				'status'           => 'completed',
				'lease_expires_at' => null,
				'last_error'       => '',
				'updated_at'       => $now_mysql,
			),
			array(
				'id'        => (int) $job_id,
				'status'    => 'claimed',
				'worker_id' => sanitize_text_field( (string) $worker_id ),
			),
			array( '%s', '%s', '%s', '%s' ),
			array( '%d', '%s', '%s' )
		);

		return false !== $updated && $updated > 0;
	}

	/**
	 * Mark any duplicate pending jobs targeting the same relative file path as completed.
	 *
	 * @param int    $completed_job_id Completed primary job ID.
	 * @param string $rel_path         Final relative path inside uploads.
	 * @param string $source_rel_path  Optional pre-migration source relative path.
	 * @return int Number of sibling pending jobs closed.
	 */
	public function complete_sibling_pending_jobs( $completed_job_id, $rel_path, $source_rel_path = '' ) {
		global $wpdb;

		if ( ! $this->maybe_install_table() ) {
			return 0;
		}

		$completed_job_id = (int) $completed_job_id;
		$rel_path         = ltrim( str_replace( '\\', '/', (string) $rel_path ), '/' );
		$source_rel_path  = ltrim( str_replace( '\\', '/', (string) $source_rel_path ), '/' );
		if ( '' === $rel_path ) {
			return 0;
		}

		$table     = $this->get_table_name();
		$now_mysql = gmdate( 'Y-m-d H:i:s' );

		if ( '' !== $source_rel_path && $source_rel_path !== $rel_path ) {
			// Close redundant pending jobs sharing either the target or pre-migration file path.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$updated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i
					 SET status = 'completed',
					     lease_expires_at = NULL,
					     last_error = '',
					     updated_at = %s
					 WHERE id <> %d
					   AND status = 'pending'
					   AND (rel_path = %s OR rel_path = %s)",
					$table,
					$now_mysql,
					$completed_job_id,
					$rel_path,
					$source_rel_path
				)
			);
		} else {
			// Close redundant pending jobs sharing the same relative file path.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$updated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i
					 SET status = 'completed',
					     lease_expires_at = NULL,
					     last_error = '',
					     updated_at = %s
					 WHERE id <> %d
					   AND status = 'pending'
					   AND rel_path = %s",
					$table,
					$now_mysql,
					$completed_job_id,
					$rel_path
				)
			);
		}

		return false !== $updated ? (int) $updated : 0;
	}

	/**
	 * Record an error on a claimed job and either requeue it for retry or mark it failed.
	 *
	 * @param int    $job_id        Job ID.
	 * @param string $worker_id     Worker identifier.
	 * @param string $error_message Error summary.
	 * @return bool
	 */
	public function fail_job( $job_id, $worker_id, $error_message ) {
		global $wpdb;

		$job = $this->get_claimed_job( $job_id, $worker_id );
		if ( ! $job ) {
			return false;
		}

		$table        = $this->get_table_name();
		$attempts     = isset( $job['attempts'] ) ? (int) $job['attempts'] : 1;
		$max_attempts = isset( $job['max_attempts'] ) ? (int) $job['max_attempts'] : self::MAX_ATTEMPTS;
		$can_retry    = ( $attempts < $max_attempts );
		$now_mysql    = gmdate( 'Y-m-d H:i:s' );
		$clean_err    = sanitize_text_field( (string) $error_message );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $wpdb->update(
			$table,
			array(
				'status'           => $can_retry ? 'pending' : 'failed',
				'worker_id'        => $can_retry ? '' : sanitize_text_field( (string) $worker_id ),
				'lease_expires_at' => null,
				'last_error'       => $clean_err,
				'updated_at'       => $now_mysql,
			),
			array(
				'id'        => (int) $job_id,
				'status'    => 'claimed',
				'worker_id' => sanitize_text_field( (string) $worker_id ),
			),
			array( '%s', '%s', '%s', '%s', '%s' ),
			array( '%d', '%s', '%s' )
		);

		if ( false !== $updated && $updated > 0 && ! $can_retry ) {
			$attachment_id = isset( $job['attachment_id'] ) ? (int) $job['attachment_id'] : 0;
			$rel_path      = isset( $job['rel_path'] ) ? (string) $job['rel_path'] : '';
			$failed_ids    = array();
			if ( $attachment_id > 0 ) {
				$failed_ids[] = $attachment_id;
			}
			if ( '' !== $rel_path && class_exists( 'SVOPT_Meta_Sync' ) ) {
				foreach ( SVOPT_Meta_Sync::get_attachment_ids_by_rel_path( $rel_path ) as $sibling_id ) {
					if ( $sibling_id !== $attachment_id && 'pending' === (string) get_post_meta( $sibling_id, '_svopt_opt_status', true ) && '' === (string) get_post_meta( $sibling_id, '_svopt_opt_ver', true ) ) {
						$failed_ids[] = $sibling_id;
					}
				}
			}
			foreach ( array_unique( $failed_ids ) as $fid ) {
				update_post_meta( $fid, '_svopt_opt_status', 'failed' );
				update_post_meta( $fid, '_svopt_last_error', $clean_err );
			}
			if ( $attachment_id > 0 && class_exists( 'SVOPT_Meta_Sync' ) ) {
				SVOPT_Meta_Sync::promote_pending_dedup_followers( $attachment_id, $this );
			}
			if ( ! empty( $failed_ids ) ) {
				wp_cache_delete( 'summary', SVOPT_Meta_Sync::STATS_CACHE_GROUP );
				wp_cache_delete( 'unprocessed_paths', SVOPT_Meta_Sync::STATS_CACHE_GROUP );
			}
		}

		return false !== $updated && $updated > 0;
	}

	/**
	 * Remove any queued jobs when an attachment is permanently deleted.
	 *
	 * @param int $attachment_id Deleted attachment post ID.
	 */
	public function delete_jobs_for_attachment( $attachment_id ) {
		global $wpdb;

		$attachment_id = (int) $attachment_id;
		if ( $attachment_id <= 0 || ! $this->maybe_install_table() ) {
			return;
		}

		$table = $this->get_table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete(
			$table,
			array( 'attachment_id' => $attachment_id ),
			array( '%d' )
		);
	}

	/**
	 * Clear remote job history rows while preserving actively leased in-flight jobs.
	 *
	 * @return int Number of deleted job rows.
	 */
	public function clear_history_jobs() {
		global $wpdb;

		if ( ! $this->maybe_install_table() ) {
			return 0;
		}
		$table     = $this->get_table_name();
		$now_mysql = gmdate( 'Y-m-d H:i:s' );

		// Clear pending, completed, failed, and expired remote job rows during history reset.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM %i
				 WHERE status <> 'claimed'
				    OR lease_expires_at IS NULL
				    OR lease_expires_at < %s",
				$table,
				$now_mysql
			)
		);

		wp_cache_delete( 'summary', SVOPT_Meta_Sync::STATS_CACHE_GROUP );
		wp_cache_delete( 'unprocessed_paths', SVOPT_Meta_Sync::STATS_CACHE_GROUP );

		return false !== $deleted ? (int) $deleted : 0;
	}

	/**
	 * Atomically reserve a worker request nonce to prevent concurrent replay races.
	 *
	 * Uses a PRIMARY KEY uniqueness constraint with INSERT IGNORE so at most one concurrent
	 * copy of a captured signed request can succeed.
	 *
	 * @param string $nonce   Raw request nonce string.
	 * @param int    $ttl_sec Retention window in seconds.
	 * @return bool|WP_Error True if reserved for the first time, false if already used, WP_Error on DB failure.
	 */
	public function reserve_nonce( $nonce, $ttl_sec = 600 ) {
		global $wpdb;

		if ( ! $this->maybe_install_table() ) {
			return new WP_Error(
				'svopt_nonce_store_unavailable',
				__( 'Nonce storage table is unavailable.', 'sidecar-video-optimizer' ),
				array( 'status' => 500 )
			);
		}

		$nonce_table = $this->get_nonce_table_name();
		$nonce_hash  = hash( 'sha256', (string) $nonce );
		$expires_at  = time() + max( 60, (int) $ttl_sec );

		// Atomic single-statement insert relying on PRIMARY KEY (nonce_hash) uniqueness.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$inserted = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (nonce_hash, expires_at) VALUES (%s, %d)',
				$nonce_table,
				$nonce_hash,
				$expires_at
			)
		);

		if ( false === $inserted ) {
			return new WP_Error(
				'svopt_nonce_store_error',
				__( 'Unable to record request nonce.', 'sidecar-video-optimizer' ),
				array( 'status' => 500 )
			);
		}

		return 1 === (int) $inserted;
	}

	/**
	 * Delete expired request nonces from the nonce replay table.
	 *
	 * @return int Number of deleted rows.
	 */
	public function prune_expired_nonces() {
		global $wpdb;

		if ( ! $this->maybe_install_table() ) {
			return 0;
		}

		$nonce_table = $this->get_nonce_table_name();
		$now         = time();

		// Remove expired replay-protection nonces during periodic housekeeping.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$deleted = $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE expires_at < %d',
				$nonce_table,
				$now
			)
		);

		return false !== $deleted ? (int) $deleted : 0;
	}
}
