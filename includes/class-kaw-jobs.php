<?php
defined( 'ABSPATH' ) || exit;

/**
 * Background generation queue. "Write" buttons add a job and return at once;
 * a WP-Cron worker writes the articles one at a time, so closing the page
 * does not stop them. Automated articles go through the same queue.
 */
class KAW_Jobs {

	const HOOK      = 'kaw_run_jobs';
	const LOCK      = 'kaw_job_lock';
	const STALE_MIN = 12;  // A running job older than this is treated as dead.
	const BUDGET_S  = 240; // Max seconds one worker run spends before handing over.

	/** Job id being processed in this request (for step updates). */
	private static $current = 0;

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'kaw_jobs';
	}

	/**
	 * Queue a story by its item ids.
	 *
	 * @return int|WP_Error Job id.
	 */
	public static function enqueue( array $item_ids, $title, $source = 'manual', $kick = true ) {
		global $wpdb;
		$item_ids = array_values( array_filter( array_map( 'intval', $item_ids ) ) );
		if ( ! $item_ids ) {
			return new WP_Error( 'kaw_job', 'No story selected.' );
		}
		$wpdb->insert( self::table(), array(
			'created_at' => current_time( 'mysql', true ),
			'status'     => 'queued',
			'source'     => $source,
			'title'      => mb_substr( (string) $title, 0, 500 ),
			'item_ids'   => implode( ',', $item_ids ),
			'step'       => 'Waiting to start',
		) );
		$id = (int) $wpdb->insert_id;
		// Take the items out of the story queue so the same story isn't queued twice.
		KAW_Selector::mark( $item_ids, 'queued', 0, 'job ' . $id );
		if ( $kick ) {
			self::kick();
		}
		return $id;
	}

	/** Queue the highest-ranked story. */
	public static function enqueue_top( $source = 'top', $kick = true ) {
		$stories = KAW_Selector::stories( 1 );
		if ( ! $stories ) {
			return new WP_Error( 'kaw_empty', 'No fresh stories to write about.' );
		}
		return self::enqueue( $stories[0]['all_ids'], $stories[0]['title'], $source, $kick );
	}

	/** Start the worker now in a separate background request. */
	public static function kick() {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time(), self::HOOK );
		}
		if ( function_exists( 'spawn_cron' ) ) {
			spawn_cron();
		}
	}

	/** Worker: process queued jobs one by one. */
	public static function run_pending() {
		if ( get_transient( self::LOCK ) ) {
			return;
		}
		set_transient( self::LOCK, 1, 15 * MINUTE_IN_SECONDS );
		if ( function_exists( 'ignore_user_abort' ) ) {
			ignore_user_abort( true );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 );
		}
		$start = time();
		try {
			self::fail_stale();
			while ( time() - $start < self::BUDGET_S ) {
				$job = self::next_queued();
				if ( ! $job ) {
					break;
				}
				self::process( $job );
			}
		} finally {
			delete_transient( self::LOCK );
		}
		if ( self::next_queued() ) {
			self::kick(); // Hand the rest to a fresh request.
		}
	}

	private static function next_queued() {
		global $wpdb;
		return $wpdb->get_row( 'SELECT * FROM ' . self::table() . " WHERE status = 'queued' ORDER BY id ASC LIMIT 1" );
	}

	private static function process( $job ) {
		global $wpdb;
		$wpdb->update( self::table(), array( 'status' => 'running', 'started_at' => current_time( 'mysql', true ), 'step' => 'Starting' ), array( 'id' => $job->id ) );
		self::$current = (int) $job->id;

		$ids   = array_map( 'intval', explode( ',', $job->item_ids ) );
		$story = KAW_Selector::story_from_ids( $ids );
		if ( ! $story ) {
			self::finish( $job->id, 'failed', 'The story is no longer available.' );
			return;
		}

		try {
			$r = KAW_Writer::write_story( $story );
		} catch ( \Throwable $e ) {
			$r = new WP_Error( 'kaw_job', 'Unexpected error: ' . $e->getMessage() );
		}

		if ( is_wp_error( $r ) ) {
			self::release_items( $ids );
			self::finish( $job->id, 'failed', $r->get_error_message() );
		} else {
			self::finish( $job->id, 'done', '', (int) $r['post_id'], (float) ( $r['usage']['cost'] ?? 0 ) );
		}
		self::$current = 0;
	}

	private static function finish( $id, $status, $message = '', $post_id = 0, $cost = 0.0 ) {
		global $wpdb;
		$wpdb->update( self::table(), array(
			'status'      => $status,
			'finished_at' => current_time( 'mysql', true ),
			'message'     => mb_substr( (string) $message, 0, 1000 ),
			'post_id'     => $post_id,
			'cost'        => $cost,
			'step'        => 'done' === $status ? 'Finished' : ( 'failed' === $status ? 'Failed' : ucfirst( $status ) ),
		), array( 'id' => $id ) );
	}

	/** Called from the writer at each stage, shown live in the Generation panel. */
	public static function step( $text ) {
		global $wpdb;
		if ( self::$current ) {
			$wpdb->update( self::table(), array( 'step' => mb_substr( $text, 0, 190 ) ), array( 'id' => self::$current ) );
		}
	}

	/** Put items still reserved by a job back into the story queue. */
	private static function release_items( array $ids ) {
		global $wpdb;
		$ids = array_map( 'intval', $ids );
		if ( $ids ) {
			$wpdb->query( 'UPDATE ' . KAW_DB::items() . " SET status = 'new', note = '' WHERE status = 'queued' AND id IN (" . implode( ',', $ids ) . ')' );
		}
	}

	/** Jobs stuck in "running" (worker killed) are marked failed so the queue keeps moving. */
	public static function fail_stale() {
		global $wpdb;
		$cut  = gmdate( 'Y-m-d H:i:s', time() - self::STALE_MIN * MINUTE_IN_SECONDS );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE status = 'running' AND started_at < %s", $cut ) );
		foreach ( $rows as $j ) {
			self::release_items( explode( ',', $j->item_ids ) );
			self::finish( $j->id, 'failed', 'Timed out: the background worker stopped before finishing.' );
		}
	}

	public static function cancel( $id ) {
		global $wpdb;
		$job = self::get( $id );
		if ( ! $job || 'queued' !== $job->status ) {
			return new WP_Error( 'kaw_job', 'Only queued jobs can be cancelled.' );
		}
		self::release_items( explode( ',', $job->item_ids ) );
		self::finish( $id, 'cancelled', 'Cancelled.' );
		return true;
	}

	/** Re-queue a failed job's story (items may have been marked failed by the writer). */
	public static function retry( $id ) {
		global $wpdb;
		$job = self::get( $id );
		if ( ! $job || 'failed' !== $job->status ) {
			return new WP_Error( 'kaw_job', 'Only failed jobs can be retried.' );
		}
		$ids = array_map( 'intval', explode( ',', $job->item_ids ) );
		$wpdb->query( 'UPDATE ' . KAW_DB::items() . " SET status = 'new', note = '' WHERE status IN ('failed','queued') AND id IN (" . implode( ',', $ids ) . ')' );
		return self::enqueue( $ids, $job->title, 'retry' );
	}

	public static function get( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ) );
	}

	public static function recent( $limit = 8 ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' ORDER BY id DESC LIMIT %d', $limit ) );
	}

	public static function active_count() {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::table() . " WHERE status IN ('queued','running')" );
	}

	/** Self-heal: if jobs are waiting but no worker is scheduled or running, start one. */
	public static function ensure_worker() {
		if ( self::next_queued() && ! get_transient( self::LOCK ) && ! wp_next_scheduled( self::HOOK ) ) {
			self::kick();
		}
	}
}
