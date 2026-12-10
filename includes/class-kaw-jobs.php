<?php
defined( 'ABSPATH' ) || exit;

/** Thrown to stop a job here and continue it in a new request (see KAW_Jobs::hop()). */
class KAW_Continue extends Exception {}

/** The owner stopped the running job (1.1.19): unwind without saving anything more. */
class KAW_Stopped extends Exception {}

/**
 * Background generation queue. "Write" buttons add a job and return at once;
 * a WP-Cron worker writes the articles one at a time, so closing the page
 * does not stop them. Automated articles go through the same queue.
 */
class KAW_Jobs {

	const HOOK      = 'kaw_run_jobs';
	const LOCK      = 'kaw_job_lock';
	const STALE_MIN = 20;  // A running job older than this is treated as dead (image providers can be slow).
	const REQUEST_S = 100; // Seconds of work per request: the host stops a request after about 120.
	const MAX_HOPS  = 6;   // Requests one article may continue over.
	const BEAT      = 'kaw_job_beat';
	const SILENT_S  = 240; // A running job with no sign of life for this long is treated as stopped.

	/** Job id being processed in this request (for step updates). */
	private static $current = 0;

	/** Id of the job being written in this request, or 0. */
	public static function current_id() {
		return (int) self::$current;
	}

	/** True while the worker starts the next request itself. */
	private static $handing_over = false;

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'kaw_jobs';
	}

	/**
	 * Queue a story by its item ids.
	 *
	 * @return int|WP_Error Job id.
	 */
	public static function enqueue( array $item_ids, $title, $source = 'manual', $kick = true, array $opts = array() ) {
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
			'payload'    => $opts ? wp_json_encode( $opts, JSON_UNESCAPED_UNICODE ) : null, // 1.1.24: choices for this one article.
		) );
		$id = (int) $wpdb->insert_id;
		// Take the items out of the story queue so the same story isn't queued twice.
		KAW_Selector::mark( $item_ids, 'queued', 0, 'job ' . $id );
		if ( $kick ) {
			self::kick();
		}
		return $id;
	}

	/**
	 * Queue a manual article from the Generate screen (no feed items needed).
	 *
	 * @return int|WP_Error Job id.
	 */
	public static function enqueue_custom( array $payload, $title, $kick = true, $source = 'custom' ) {
		global $wpdb;
		$ok = $wpdb->insert( self::table(), array(
			'created_at' => current_time( 'mysql', true ),
			'status'     => 'queued',
			'source'     => $source,
			'title'      => mb_substr( (string) $title, 0, 500 ),
			'item_ids'   => '',
			'step'       => 'Waiting to start',
			'payload'    => wp_json_encode( $payload, JSON_UNESCAPED_UNICODE ),
		) );
		if ( ! $ok ) {
			return new WP_Error( 'kaw_job', 'Could not queue the article: ' . $wpdb->last_error );
		}
		$id = (int) $wpdb->insert_id;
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
		if ( wp_doing_cron() && self::$handing_over ) {
			// This cron run holds WP-Cron's lock for up to a minute, which would delay the
			// hand-over. WP-Cron checks its lock before each event, so this run stops cleanly.
			delete_transient( 'doing_cron' );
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
		register_shutdown_function( array( __CLASS__, 'on_shutdown' ) );
		try {
			self::fail_stale();
			// One job per request: the host stops a request after about two minutes,
			// so the next job (or the rest of this one) gets a fresh request.
			$job = self::next_queued();
			if ( $job ) {
				self::process( $job );
			}
		} finally {
			delete_transient( self::LOCK );
		}
		if ( self::next_queued() ) {
			self::$handing_over = true;
			self::kick(); // Hand the rest to a fresh request.
			self::$handing_over = false;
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
		delete_option( self::BEAT );
		self::beat();
		$begun = (int) ( $_SERVER['REQUEST_TIME'] ?? 0 );
		$begun = ( $begun > time() - 60 && $begun <= time() ) ? $begun : time();
		KAW_AI::set_deadline( $begun + self::REQUEST_S );
		KAW_AI::set_skip( (array) ( self::state()['tried'] ?? array() ) );

		$ids = self::ids( $job->item_ids );
		try {
			if ( in_array( $job->source, array( 'custom', 'keyword' ), true ) ) {
				$payload = json_decode( (string) $job->payload, true );
				$r       = is_array( $payload ) ? KAW_Writer::write_custom( $payload ) : new WP_Error( 'kaw_job', 'The job settings could not be read.' );
			} else {
				$story = KAW_Selector::story_from_ids( $ids );
				if ( ! $story ) {
					self::finish( $job->id, 'failed', 'The story is no longer available.' );
					self::$current = 0;
					return;
				}
				$opts = json_decode( (string) $job->payload, true );
				$r    = KAW_Writer::write_story( $story, is_array( $opts ) ? $opts : array() );
			}
		} catch ( KAW_Continue $c ) {
			// Saved its progress; the next request picks it up (it stays first in the queue).
			// Not when it was stopped meanwhile: a stopped job stays stopped.
			$wpdb->update( self::table(), array( 'status' => 'queued', 'step' => mb_substr( $c->getMessage(), 0, 190 ) ), array( 'id' => $job->id, 'status' => 'running' ) );
			self::$current = 0;
			KAW_AI::set_deadline( 0 );
			return;
		} catch ( KAW_Stopped $s ) {
			KAW_Logger::info( 'job', sprintf( 'Job %d: stopped by you; nothing more was written.', $job->id ) );
			delete_option( 'kaw_job_state_' . (int) $job->id );
			self::$current = 0;
			KAW_AI::set_deadline( 0 );
			return;
		} catch ( \Throwable $e ) {
			$r = new WP_Error( 'kaw_job', 'Unexpected error: ' . $e->getMessage() );
		}

		if ( is_wp_error( $r ) && self::stopped( $job->id ) ) {
			// Stopped while the last AI reply was coming: the job already says so.
			self::$current = 0;
			KAW_AI::set_deadline( 0 );
			return;
		}
		if ( is_wp_error( $r ) ) {
			self::release_items( $ids );
			// A failed article may still have cost money: show it.
			$info = $r->get_error_data();
			self::finish( $job->id, 'failed', $r->get_error_message(), 0, is_array( $info ) ? (float) ( $info['cost'] ?? 0 ) : 0.0 );
		} else {
			self::finish( $job->id, 'done', '', (int) $r['post_id'], (float) ( $r['usage']['cost'] ?? 0 ) );
		}
		self::$current = 0;
		KAW_AI::set_deadline( 0 );
	}

	/** What earlier requests of the running job saved (empty when it starts fresh, or outside a job). */
	public static function state() {
		return self::$current ? (array) get_option( 'kaw_job_state_' . self::$current, array() ) : array();
	}

	/** Whether the running job may still continue in a new request. */
	public static function can_hop() {
		$st = self::state();
		return self::$current && (int) ( $st['hops'] ?? 0 ) < self::MAX_HOPS;
	}

	/** Continue in a new request when fewer than $need seconds are left in this one. */
	public static function checkpoint( array $state, $need, $label ) {
		if ( self::$current && KAW_AI::time_left() < $need ) {
			self::hop( $state, $label );
		}
	}

	/**
	 * Save $state and stop this request's work on the job; the job is queued again and the
	 * next request resumes from $state. Does nothing once the job has used MAX_HOPS requests.
	 *
	 * @throws KAW_Continue
	 */
	public static function hop( array $state, $label ) {
		if ( ! self::can_hop() ) {
			return;
		}
		$state['hops']  = (int) ( self::state()['hops'] ?? 0 ) + 1;
		$state['tried'] = KAW_AI::tried();
		update_option( 'kaw_job_state_' . self::$current, $state, false );
		KAW_Logger::info( 'job', sprintf( 'Job %d: %s (request %d).', self::$current, $label, $state['hops'] + 1 ) );
		throw new KAW_Continue( $label );
	}

	/** Record that the worker is alive (each step and each AI call). */
	public static function beat() {
		self::check_stop();
		if ( self::$current ) {
			$b = get_option( self::BEAT );
			if ( ! is_array( $b ) || (int) ( $b['id'] ?? 0 ) !== self::$current ) {
				$b = array( 'id' => self::$current, 'start' => time() );
			}
			$b['at'] = time();
			update_option( self::BEAT, $b, false );
		}
	}

	/** PHP stopped this request (a time limit or a fatal error) while a job was running. */
	public static function on_shutdown() {
		if ( ! self::$current ) {
			return;
		}
		global $wpdb;
		$id   = self::$current;
		$b    = get_option( self::BEAT );
		$secs = is_array( $b ) && (int) ( $b['id'] ?? 0 ) === $id ? time() - (int) $b['start'] : 0;
		$err  = error_get_last();
		$slow = KAW_AI::active();
		if ( $slow ) {
			KAW_AI::cool_down( $slow ); // Do not wait on the same model again.
		}
		if ( self::can_hop() ) {
			// Continue from the last saved step in a new request.
			$st          = self::state();
			$st['hops']  = (int) ( $st['hops'] ?? 0 ) + 1;
			$st['tried'] = KAW_AI::tried();
			update_option( 'kaw_job_state_' . $id, $st, false );
			KAW_Logger::info( 'job', sprintf( 'Job %d: the server stopped the request after %d seconds%s; continuing in a new request.', $id, $secs, $slow ? ' (waiting on ' . $slow . ')' : '' ) );
			$wpdb->update( self::table(), array( 'status' => 'queued', 'step' => 'Continuing in a new request' ), array( 'id' => $id, 'status' => 'running' ) );
		} elseif ( ! self::stopped( $id ) ) {
			self::finish( $id, 'failed', sprintf( 'The server stopped the background worker after %d seconds%s.', $secs, $err ? ': ' . $err['message'] : '' ) );
		}
		self::$current = 0;
		delete_transient( self::LOCK );
		if ( self::next_queued() ) {
			self::$handing_over = true;
			self::kick();
		}
	}

	private static function finish( $id, $status, $message = '', $post_id = 0, $cost = 0.0 ) {
		global $wpdb;
		delete_option( 'kaw_job_state_' . (int) $id );
		self::keyword_done( $id, $status, $post_id, $message );
		$row = array(
			'status'      => $status,
			'finished_at' => current_time( 'mysql', true ),
			'message'     => mb_substr( (string) $message, 0, 1000 ),
			'post_id'     => $post_id,
			'cost'        => $cost,
		);
		// A failed job keeps its last step, so the Generation panel can show where it stopped.
		if ( 'failed' !== $status ) {
			$row['step'] = 'done' === $status ? 'Finished' : ucfirst( $status );
		}
		$wpdb->update( self::table(), $row, array( 'id' => $id ) );
	}

	/** Called from the writer at each stage, shown live in the Generation panel. */
	public static function step( $text ) {
		global $wpdb;
		self::check_stop();
		if ( self::$current ) {
			$wpdb->update( self::table(), array( 'step' => mb_substr( $text, 0, 190 ) ), array( 'id' => self::$current ) );
			self::beat();
		}
	}

	/** Keep the bulk keyword list in step with its job. */
	private static function keyword_done( $id, $status, $post_id, $message ) {
		global $wpdb;
		$payload = json_decode( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT payload FROM ' . self::table() . ' WHERE id = %d', $id ) ), true );
		if ( ! empty( $payload['kw_id'] ) ) {
			KAW_Keywords::finished( (int) $payload['kw_id'], $status, $post_id, $message );
		}
	}

	private static function ids( $csv ) {
		return array_values( array_filter( array_map( 'intval', explode( ',', (string) $csv ) ) ) );
	}

	/** Put items still reserved by a job back into the story queue. */
	private static function release_items( array $ids ) {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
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
		// The host can stop a long request without a trace: a running job that has shown no
		// sign of life for SILENT_S is failed at once, and its lock freed for the next job.
		$b = get_option( self::BEAT );
		if ( is_array( $b ) && time() - (int) ( $b['at'] ?? 0 ) > self::SILENT_S ) {
			$job = self::get( (int) ( $b['id'] ?? 0 ) );
			if ( $job && 'running' === $job->status ) {
				self::release_items( self::ids( $job->item_ids ) );
				self::finish( $job->id, 'failed', sprintf( 'The server stopped the background worker after about %d seconds, before the article was saved. Try again; with free models choose a shorter article or a faster model.', max( 0, (int) $b['at'] - (int) $b['start'] ) ) );
				delete_transient( self::LOCK );
			}
			delete_option( self::BEAT );
		}
	}

	public static function cancel( $id ) {
		global $wpdb;
		$job = self::get( $id );
		if ( ! $job || ! in_array( $job->status, array( 'queued', 'running' ), true ) ) {
			return new WP_Error( 'kaw_job', 'This article is not being written any more.' );
		}
		self::release_items( self::ids( $job->item_ids ) );
		// A running job notices at its next step or AI reply and stops without saving more (1.1.19).
		self::finish( $id, 'cancelled', 'running' === $job->status ? 'Stopped by you.' : 'Cancelled.' );
		return true;
	}

	/** Whether job $id was stopped (cancelled). */
	public static function stopped( $id ) {
		global $wpdb;
		return 'cancelled' === $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM ' . self::table() . ' WHERE id = %d', (int) $id ) );
	}

	/** Inside the worker: stop at once when the owner stopped this job. @throws KAW_Stopped */
	private static function check_stop() {
		if ( self::$current && self::stopped( self::$current ) ) {
			throw new KAW_Stopped( 'Stopped.' );
		}
	}

	/**
	 * Remove a job from the Generation list. Only the list entry is deleted:
	 * a written post stays. A queued job is cancelled first; a running one can't be removed.
	 */
	public static function delete( $id ) {
		global $wpdb;
		$job = self::get( $id );
		if ( ! $job ) {
			return new WP_Error( 'kaw_job', 'This job no longer exists.' );
		}
		if ( 'running' === $job->status ) {
			return new WP_Error( 'kaw_job', 'This article is being written right now; wait until it finishes.' );
		}
		if ( 'queued' === $job->status ) {
			self::release_items( self::ids( $job->item_ids ) );
			self::keyword_done( $id, 'cancelled', 0, '' );
		}
		$wpdb->delete( self::table(), array( 'id' => (int) $id ) );
		delete_option( 'kaw_job_state_' . (int) $id );
		return true;
	}

	/** Remove every finished, failed and cancelled job from the list. @return int Rows removed. */
	public static function clear_finished() {
		global $wpdb;
		return (int) $wpdb->query( 'DELETE FROM ' . self::table() . " WHERE status IN ('done','failed','cancelled')" );
	}

	/** Re-queue a failed job's story (items may have been marked failed by the writer). */
	public static function retry( $id ) {
		global $wpdb;
		$job = self::get( $id );
		if ( ! $job || 'failed' !== $job->status ) {
			return new WP_Error( 'kaw_job', 'Only failed jobs can be retried.' );
		}
		if ( in_array( $job->source, array( 'custom', 'keyword' ), true ) ) {
			$payload = json_decode( (string) $job->payload, true );
			if ( ! is_array( $payload ) ) {
				return new WP_Error( 'kaw_job', 'The job settings could not be read.' );
			}
			$new = self::enqueue_custom( $payload, $job->title, true, $job->source );
			if ( ! is_wp_error( $new ) && ! empty( $payload['kw_id'] ) ) {
				$wpdb->update( KAW_Keywords::table(), array( 'status' => 'queued', 'job_id' => $new, 'message' => '' ), array( 'id' => (int) $payload['kw_id'] ) );
			}
			return $new;
		}
		$ids = self::ids( $job->item_ids );
		if ( $ids ) {
			$wpdb->query( 'UPDATE ' . KAW_DB::items() . " SET status = 'new', note = '' WHERE status IN ('failed','queued') AND id IN (" . implode( ',', $ids ) . ')' );
		}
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

	/** Jobs of one source (auto = Fetch feeds, keyword = Bulk keywords) started today, site time. */
	public static function count_today( $source ) {
		global $wpdb;
		$start = get_gmt_from_date( wp_date( 'Y-m-d 00:00:00' ) );
		return (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT COUNT(*) FROM ' . self::table() . " WHERE source = %s AND status IN ('queued','running','done') AND created_at >= %s",
			$source,
			$start
		) );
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
