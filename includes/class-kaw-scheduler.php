<?php
defined( 'ABSPATH' ) || exit;

/**
 * WP-Cron wiring: fetch feeds on an interval, check for a writing slot every 15 minutes.
 */
class KAW_Scheduler {

	const FETCH_HOOK = 'kaw_fetch';
	const TICK_HOOK  = 'kaw_tick';

	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'intervals' ) );
		add_action( self::FETCH_HOOK, array( __CLASS__, 'do_fetch' ) );
		add_action( self::TICK_HOOK, array( __CLASS__, 'do_tick' ) );
		add_action( KAW_Jobs::HOOK, array( 'KAW_Jobs', 'run_pending' ) );
		if ( ! wp_next_scheduled( self::FETCH_HOOK ) || ! wp_next_scheduled( self::TICK_HOOK ) ) {
			self::schedule();
		}
	}

	public static function intervals( $s ) {
		$s['kaw_fetch'] = array(
			'interval' => max( 10, (int) KAW_Settings::get( 'fetch_interval' ) ) * MINUTE_IN_SECONDS,
			'display'  => 'KooraPress Plugin fetch interval',
		);
		$s['kaw_15min'] = array(
			'interval' => 15 * MINUTE_IN_SECONDS,
			'display'  => 'Every 15 minutes',
		);
		return $s;
	}

	public static function schedule() {
		add_filter( 'cron_schedules', array( __CLASS__, 'intervals' ) );
		if ( ! wp_next_scheduled( self::FETCH_HOOK ) ) {
			wp_schedule_event( time() + 60, 'kaw_fetch', self::FETCH_HOOK );
		}
		if ( ! wp_next_scheduled( self::TICK_HOOK ) ) {
			wp_schedule_event( time() + 300, 'kaw_15min', self::TICK_HOOK );
		}
	}

	public static function unschedule() {
		wp_clear_scheduled_hook( self::FETCH_HOOK );
		wp_clear_scheduled_hook( self::TICK_HOOK );
	}

	public static function reschedule() {
		self::unschedule();
		self::schedule();
	}

	public static function do_fetch() {
		$s = KAW_Settings::all();
		// Bulk keywords with "Latest news" also read the fetched reports.
		if ( ! empty( $s['enabled'] ) || ( ! empty( $s['kw_enabled'] ) && 'news' === $s['kw_facts'] ) ) {
			KAW_Fetcher::run();
		}
	}

	public static function do_tick() {
		update_option( 'kaw_last_tick', time(), false );
		KAW_Schedule::catch_up();
		// Finish anything queued from the dashboard, even if its worker never started.
		KAW_Jobs::run_pending();
		$s = KAW_Settings::all();
		if ( empty( $s['enabled'] ) && empty( $s['kw_enabled'] ) ) {
			return;
		}
		foreach ( KAW_Writer::generate_next( false ) as $res ) {
			// Only log skips that need attention; routine "waiting" states stay quiet.
			if ( is_wp_error( $res ) && in_array( $res->get_error_code(), array( 'kaw_no_key', 'kaw_empty', 'kaw_budget' ), true ) ) {
				$key = 'kaw_tick_note_' . md5( $res->get_error_message() );
				if ( ! get_transient( $key ) ) {
					set_transient( $key, 1, 6 * HOUR_IN_SECONDS ); // Once every 6 hours, not every 15 minutes.
					KAW_Logger::info( 'tick', $res->get_error_message() );
				}
			}
		}
	}
}
