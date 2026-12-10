<?php
defined( 'ABSPATH' ) || exit;

/**
 * Publishing schedule: a weekly plan of publishing times per automation, the
 * list of upcoming KooraPress Plugin posts, and a catch-up for posts WordPress missed.
 */
class KAW_Schedule {

	const CATCHUP_EVERY = 300; // Seconds between automatic catch-up checks.
	const LEAD          = 2700; // With posting times, each article is written this long (45 min) before its time.

	/** Weekdays in the site's week order (Settings → General → Week starts on). @return int[] PHP "w" numbers, 0 = Sunday. */
	public static function days() {
		$start = (int) get_option( 'start_of_week', 6 );
		$out   = array();
		for ( $i = 0; $i < 7; $i++ ) {
			$out[] = ( $start + $i ) % 7;
		}
		return $out;
	}

	public static function day_name( $w ) {
		global $wp_locale;
		return $wp_locale ? $wp_locale->get_weekday( $w ) : gmdate( 'l', strtotime( "Sunday +{$w} days" ) );
	}

	/**
	 * Weekly plan of one automation: day number => "HH:MM" times.
	 *
	 * @param string $auto feeds | keywords
	 * @return array<int,string[]>
	 */
	public static function plan( $auto, $include_off = false ) {
		$all = (array) KAW_Settings::get( 'sched_plan' );
		$raw = (array) ( $all[ $auto ] ?? array() );
		$on  = self::days_on( $auto );
		$out = array();
		for ( $w = 0; $w < 7; $w++ ) {
			$out[ $w ] = ( $include_off || $on[ $w ] ) ? KAW_Settings::times( (string) ( $raw[ $w ] ?? '' ) ) : array();
		}
		return $out;
	}

	/** Day switches: weekday => bool. */
	public static function days_on( $auto ) {
		$all = (array) KAW_Settings::get( 'sched_on' );
		$raw = (array) ( $all[ $auto ] ?? array() );
		$out = array();
		for ( $w = 0; $w < 7; $w++ ) {
			$out[ $w ] = ! isset( $raw[ $w ] ) || ! empty( $raw[ $w ] );
		}
		return $out;
	}

	/** Does this automation publish at planned times? (After writing: Schedule, with at least one time.) */
	public static function uses_plan( $auto ) {
		$mode = KAW_Settings::get( 'keywords' === $auto ? 'kw_publish_mode' : 'publish_mode' );
		return 'schedule' === $mode && self::has_plan( self::plan( $auto, true ) );
	}

	/**
	 * Move this automation's scheduled posts onto the plan's times, in their current order.
	 *
	 * @return int Posts moved.
	 */
	public static function reflow( $auto ) {
		$plan = self::plan( $auto, true );
		if ( ! self::has_plan( $plan ) ) {
			return 0;
		}
		$posts = get_posts( array(
			'post_type'   => 'post',
			'post_status' => 'future',
			'meta_key'    => '_kaw_profile',
			'meta_value'  => $auto,
			'orderby'     => 'date',
			'order'       => 'ASC',
			'numberposts' => 200,
		) );
		if ( ! $posts ) {
			return 0;
		}
		$ids   = wp_list_pluck( $posts, 'ID' );
		$taken = array();
		foreach ( self::taken_rows() as $row ) {
			if ( ! in_array( (int) $row->ID, $ids, true ) ) {
				$taken[ $row->slot ] = true;
			}
		}
		$moved = 0;
		foreach ( $posts as $p ) {
			$ts                = self::next_slot( self::plan( $auto ), $taken );
			$local             = wp_date( 'Y-m-d H:i', $ts );
			$taken[ $local ]   = true;
			if ( wp_date( 'Y-m-d H:i', strtotime( $p->post_date_gmt . ' UTC' ) ) === $local ) {
				continue;
			}
			wp_update_post( array(
				'ID'            => $p->ID,
				'post_status'   => 'future',
				'post_date'     => wp_date( 'Y-m-d H:i:s', $ts ),
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', $ts ),
				'edit_date'     => true,
			) );
			$moved++;
		}
		if ( $moved ) {
			KAW_Logger::info( 'schedule', sprintf( '%d scheduled posts moved to the new publishing times.', $moved ) );
		}
		return $moved;
	}

	/**
	 * Posting time the next article of this automation is written for (plan mode), or 0.
	 * Skips times already filled by a scheduled post and times claimed by an article that is
	 * still being written or failed (one try per time).
	 */
	public static function next_plan_slot( $auto ) {
		if ( ! self::uses_plan( $auto ) ) {
			return 0;
		}
		return self::next_slot( self::plan( $auto ), self::taken_and_claimed( $auto ) );
	}

	/** Scheduled times plus this automation's claimed times, as "Y-m-d H:i" keys. */
	private static function taken_and_claimed( $auto, $except_job = 0 ) {
		$taken = array_flip( self::taken() );
		foreach ( self::claims( $auto ) as $job => $slot ) {
			if ( (int) $job !== (int) $except_job ) {
				$taken[ wp_date( 'Y-m-d H:i', $slot ) ] = true;
			}
		}
		return $taken;
	}

	/** Posting times claimed by queued articles: job id => timestamp. */
	public static function claims( $auto ) {
		return array_map( 'intval', (array) get_option( 'kaw_plan_claims_' . $auto, array() ) );
	}

	/** Give this job its posting time. Claims older than a day are dropped. */
	public static function set_claim( $auto, $job, $slot ) {
		$c = array_filter( self::claims( $auto ), function ( $ts ) {
			return $ts > time() - DAY_IN_SECONDS;
		} );
		$c[ (int) $job ] = (int) $slot;
		update_option( 'kaw_plan_claims_' . $auto, $c, false );
	}

	/**
	 * Publishing time for an article the automation just wrote in plan mode: the time its job claimed
	 * when it was queued. A claimed time that has just passed still counts (WordPress then publishes
	 * at once), so a slow article goes out now instead of taking a later time. Otherwise the next
	 * time nobody has taken or claimed.
	 */
	public static function publish_slot( $auto ) {
		$job   = KAW_Jobs::current_id();
		$c     = self::claims( $auto );
		$slot  = $job ? (int) ( $c[ $job ] ?? 0 ) : 0;
		if ( $slot && $slot > time() - 2 * HOUR_IN_SECONDS && ! in_array( wp_date( 'Y-m-d H:i', $slot ), self::taken(), true ) ) {
			return $slot;
		}
		return self::next_slot( self::plan( $auto ), self::taken_and_claimed( $auto, $job ) );
	}

	/**
	 * Posting times in plain words, grouped by days with the same times, in the site's week order:
	 * "Every day: 12:10, 12:30" or "Sat–Thu: 12:10, 12:30 · Fri: off".
	 */
	public static function plan_summary( $auto ) {
		$plan  = self::plan( $auto );
		$days  = self::days();
		$parts = array();
		$i     = 0;
		while ( $i < 7 ) {
			$t = $plan[ $days[ $i ] ];
			$j = $i;
			while ( $j + 1 < 7 && $plan[ $days[ $j + 1 ] ] === $t ) {
				$j++;
			}
			$label   = ( 0 === $i && 6 === $j ) ? 'Every day' : ( $i === $j ? self::short_day( $days[ $i ] ) : self::short_day( $days[ $i ] ) . '–' . self::short_day( $days[ $j ] ) );
			$parts[] = $label . ': ' . ( $t ? implode( ', ', $t ) : 'off' );
			$i       = $j + 1;
		}
		return implode( ' · ', $parts );
	}

	private static function short_day( $w ) {
		global $wp_locale;
		return $wp_locale ? $wp_locale->get_weekday_abbrev( $wp_locale->get_weekday( $w ) ) : gmdate( 'D', strtotime( "Sunday +{$w} days" ) );
	}

	/** Articles a day from the plan: [ min, max, today ]. */
	public static function plan_counts( $auto ) {
		$plan = self::plan( $auto );
		$n    = array_map( 'count', $plan );
		$work = array_filter( $n ); // Days off don't lower the "2–3 a day" range.
		return array( $work ? min( $work ) : 0, max( $n ), (int) ( $n[ (int) wp_date( 'w' ) ] ?? 0 ) );
	}

	/**
	 * When this automation will next write an article (estimate), or 0 when it is off.
	 */
	public static function next_write( $auto ) {
		$a = KAW_Writer::automations()[ $auto ] ?? null;
		if ( ! $a || ! $a['enabled'] ) {
			return 0;
		}
		if ( ! empty( $a['plan'] ) ) {
			$slot = self::next_plan_slot( $auto );
			$ts   = max( time(), $slot - self::LEAD );
			return (int) ( ceil( $ts / ( 15 * MINUTE_IN_SECONDS ) ) * 15 * MINUTE_IN_SECONDS );
		}
		$gap  = (int) ( 0.8 * max( 1, $a['end'] - $a['start'] ) * HOUR_IN_SECONDS / max( 1, $a['per_day'] ) );
		$last = (int) get_option( 'kaw_last_generate_' . $auto, 0 );
		$ts   = max( time(), $last + $gap );
		$tz   = wp_timezone();
		for ( $i = 0; $i < 72; $i++ ) {
			$h = (int) ( new DateTime( '@' . $ts ) )->setTimezone( $tz )->format( 'G' );
			if ( $h >= $a['start'] && $h < $a['end'] ) {
				break;
			}
			$dt = ( new DateTime( '@' . $ts ) )->setTimezone( $tz );
			$dt->setTime( $h + 1, 0 );
			$ts = $dt->getTimestamp();
		}
		// The 15-minute check runs on a grid: round up to it.
		return (int) ( ceil( $ts / ( 15 * MINUTE_IN_SECONDS ) ) * 15 * MINUTE_IN_SECONDS );
	}

	/** True when the plan has at least one time (fixed times); false = spaced across active hours. */
	public static function has_plan( array $plan ) {
		// Note: pass plan( $auto, true ) to ask "are any times set", even on days switched off.
		foreach ( $plan as $times ) {
			if ( $times ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Next time in the plan (site timezone) at least 15 minutes away and not taken
	 * by another scheduled KooraPress Plugin post. Days without times are skipped.
	 *
	 * @return int Timestamp.
	 */
	public static function next_slot( array $plan, $taken = null, $from = 0 ) {
		$taken = is_array( $taken ) ? $taken : array_flip( self::taken() );
		$tz    = wp_timezone();
		$min   = max( $from, time() + 15 * MINUTE_IN_SECONDS );
		$day   = new DateTime( 'today', $tz );
		for ( $d = 0; $d < 90; $d++ ) {
			foreach ( $plan[ (int) $day->format( 'w' ) ] ?? array() as $hm ) {
				$slot = DateTime::createFromFormat( 'Y-m-d H:i', $day->format( 'Y-m-d' ) . ' ' . $hm, $tz );
				if ( $slot && $slot->getTimestamp() >= $min && ! isset( $taken[ $slot->format( 'Y-m-d H:i' ) ] ) ) {
					return $slot->getTimestamp();
				}
			}
			$day->modify( '+1 day' );
		}
		return $min; // Every slot for three months is taken: publish soon instead.
	}

	/** Taken posting times plus claimed ones, as "Y-m-d H:i" => true (for Up next's forecast). */
	public static function taken_keys() {
		return self::taken_and_claimed( 'feeds' );
	}

	/** Local "Y-m-d H:i" of every scheduled KooraPress Plugin post. */
	private static function taken() {
		return wp_list_pluck( self::taken_rows(), 'slot' );
	}

	private static function taken_rows() {
		global $wpdb;
		return (array) $wpdb->get_results(
			"SELECT p.ID, DATE_FORMAT(p.post_date, '%Y-%m-%d %H:%i') AS slot FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_kaw_generated' WHERE p.post_status = 'future'"
		);
	}

	/** Scheduled KooraPress Plugin posts, soonest first. @return WP_Post[] */
	public static function upcoming( $limit = 60 ) {
		return get_posts( array(
			'post_type'   => 'post',
			'post_status' => 'future',
			'meta_key'    => '_kaw_generated',
			'orderby'     => 'date',
			'order'       => 'ASC',
			'numberposts' => $limit,
		) );
	}

	/** Scheduled KooraPress Plugin posts whose time has passed (WordPress did not publish them). @return int[] */
	public static function missed() {
		global $wpdb;
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
			"SELECT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_kaw_generated' WHERE p.post_status = 'future' AND p.post_date_gmt < %s",
			gmdate( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS )
		) ) );
	}

	/** Publish missed posts. @return int How many were published. */
	public static function publish_missed() {
		$n = 0;
		foreach ( self::missed() as $id ) {
			wp_publish_post( $id );
			$n += ( 'publish' === get_post_status( $id ) ) ? 1 : 0;
		}
		if ( $n ) {
			KAW_Logger::info( 'schedule', sprintf( 'Published %d scheduled posts that WordPress had missed.', $n ) );
		}
		return $n;
	}

	/** Automatic catch-up, at most every few minutes (runs on admin pages and on each automation check). */
	public static function catch_up() {
		if ( get_transient( 'kaw_catchup' ) ) {
			return;
		}
		set_transient( 'kaw_catchup', 1, self::CATCHUP_EVERY );
		self::publish_missed();
	}

	/** Is this one of our scheduled posts? */
	public static function is_ours( $post_id ) {
		return 'post' === get_post_type( $post_id ) && get_post_meta( $post_id, '_kaw_generated', true );
	}

	/**
	 * Move a scheduled post to a new local time.
	 *
	 * @param string $local "Y-m-d\TH:i" from a datetime-local box.
	 * @return true|WP_Error
	 */
	public static function move( $post_id, $local ) {
		$tz   = wp_timezone();
		$when = DateTime::createFromFormat( 'Y-m-d\TH:i', (string) $local, $tz );
		if ( ! $when ) {
			return new WP_Error( 'kaw_sched', 'Pick a date and time.' );
		}
		if ( $when->getTimestamp() < time() + MINUTE_IN_SECONDS ) {
			return new WP_Error( 'kaw_sched', 'Pick a time in the future, or use Publish now.' );
		}
		$r = wp_update_post( array(
			'ID'            => (int) $post_id,
			'post_status'   => 'future',
			'post_date'     => $when->format( 'Y-m-d H:i:s' ),
			'post_date_gmt' => gmdate( 'Y-m-d H:i:s', $when->getTimestamp() ),
			'edit_date'     => true,
		), true );
		return is_wp_error( $r ) ? $r : true;
	}

	/** Health of WordPress's scheduler, for the Schedule screen. */
	public static function health() {
		$last = (int) get_option( 'kaw_last_tick', 0 );
		$srv  = (int) get_option( 'kaw_server_cron', 0 );
		$s    = KAW_Settings::all();
		return array(
			'server_cron' => $srv,                                                  // Last run of a server cron job (0 = never seen).
			'server_ok'   => $srv && time() - $srv < 20 * MINUTE_IN_SECONDS,        // Seen recently: the job works.
			'wp_cron_off' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
			'last_tick'   => $last,
			'late'        => ( ! empty( $s['enabled'] ) || ! empty( $s['kw_enabled'] ) ) && ( ! $last || time() - $last > 40 * MINUTE_IN_SECONDS ),
			'missed'      => count( self::missed() ),
			'command'     => 'wget -q -O - "' . site_url( 'wp-cron.php?doing_wp_cron' ) . '" >/dev/null 2>&1',
		);
	}
}
