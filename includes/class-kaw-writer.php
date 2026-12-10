<?php
defined( 'ABSPATH' ) || exit;

/**
 * Picks the next story, has the AI write it, and saves the post.
 */
class KAW_Writer {

	const MAX_OVERLAP = 0.15; // Max share of 8-word phrases copied from sources.
	const LOCK        = 'kaw_generate_lock';
	const REPAIR_WORDS = 640; // Our count runs ~2% above Rank Math's, so aim clear of its 600 floor.
	const SHORT_FLOOR  = 200; // Below this the reply is broken, not just short: the article fails.

	/**
	 * Schedule of each automation: Fetch feeds and Bulk keywords run on their own,
	 * each with its own on/off, articles per day and active hours.
	 */
	public static function automations() {
		$s   = KAW_Settings::all();
		$out = array(
			'feeds'    => array(
				'label'   => 'News feeds',
				'source'  => 'auto',
				'enabled' => ! empty( $s['enabled'] ),
				'per_day' => (int) $s['posts_per_day'],
				'start'   => (int) $s['active_start'],
				'end'     => (int) $s['active_end'],
			),
			'keywords' => array(
				'label'   => 'Keyword list',
				'source'  => 'keyword',
				'enabled' => ! empty( $s['kw_enabled'] ),
				'per_day' => (int) $s['kw_per_day'],
				'start'   => (int) $s['kw_start'],
				'end'     => (int) $s['kw_end'],
			),
		);
		// "After writing: Schedule" with posting times: the plan decides. One article per posting
		// time, written shortly before it; articles per day and writing hours are not used.
		foreach ( $out as $id => $a ) {
			$out[ $id ]['plan']  = KAW_Schedule::uses_plan( $id );
			$out[ $id ]['times'] = array();
			if ( $out[ $id ]['plan'] ) {
				$out[ $id ]['times']   = KAW_Schedule::plan( $id )[ (int) wp_date( 'w' ) ] ?? array();
				$out[ $id ]['per_day'] = count( $out[ $id ]['times'] );
			}
		}
		return $out;
	}

	/**
	 * Queue the next article of every automation whose schedule allows it, then write them.
	 *
	 * @return array Per automation: job id, or WP_Error explaining why nothing ran.
	 */
	public static function generate_next( $force = false ) {
		$s   = KAW_Settings::all();
		$out = array();
		if ( ! KAW_AI::ready() ) {
			return array( 'all' => new WP_Error( 'kaw_no_key', 'No text AI provider is set up (Settings → Text AI).' ) );
		}
		if ( get_transient( self::LOCK ) ) {
			return array( 'all' => new WP_Error( 'kaw_locked', 'Another generation is running.' ) );
		}
		set_transient( self::LOCK, 1, 10 * MINUTE_IN_SECONDS );
		try {
			$queued = false;
			foreach ( self::automations() as $id => $a ) {
				$due = $force ? true : self::due( $id, $a );
				if ( is_wp_error( $due ) ) {
					$out[ $id ] = $due;
					continue;
				}
				update_option( 'kaw_last_generate_' . $id, time(), false );
				$slot       = ( ! $force && ! empty( $a['plan'] ) ) ? KAW_Schedule::next_plan_slot( $id ) : 0;
				$job        = 'keywords' === $id ? KAW_Keywords::enqueue_next( false ) : self::enqueue_next_feed( false );
				$out[ $id ] = $job;
				if ( $slot && ! is_wp_error( $job ) ) {
					KAW_Schedule::set_claim( $id, $job, $slot ); // This posting time now has its article: one try.
				}
				$queued     = $queued || ! is_wp_error( $job );
			}
			if ( $queued ) {
				if ( function_exists( 'set_time_limit' ) ) {
					@set_time_limit( 300 );
				}
				KAW_Jobs::run_pending();
			}
		} finally {
			delete_transient( self::LOCK );
		}
		return $out;
	}

	/* ---------- Up next (1.1.24): the News feeds automation's coming articles, shown and changed in advance ---------- */

	const NEXT = 'kaw_next_feeds';

	/**
	 * Your choices for the coming articles, in order: entry 0 is the next article. Each entry: ids = the
	 * story kept for it (empty = the top story at writing time), opts = type/model/… for that article.
	 */
	public static function queue_get() {
		$raw = get_option( self::NEXT, array() );
		$raw = is_array( $raw ) ? $raw : array();
		$q   = isset( $raw['queue'] ) ? (array) $raw['queue'] : ( $raw ? array( $raw ) : array() ); // 1.1.24 beta kept one entry.
		return array_map( array( __CLASS__, 'entry' ), array_values( $q ) );
	}

	private static function entry( $e ) {
		$e         = wp_parse_args( is_array( $e ) ? $e : array(), array( 'ids' => array(), 'title' => '', 'picked' => false, 'opts' => array() ) );
		$e['ids']  = array_values( array_filter( array_map( 'intval', (array) $e['ids'] ) ) );
		$e['opts'] = array_filter( (array) $e['opts'], function ( $v ) {
			return null !== $v && '' !== $v;
		} );
		return $e;
	}

	public static function queue_save( array $q ) {
		$q = array_map( array( __CLASS__, 'entry' ), array_values( $q ) );
		while ( $q && ! end( $q )['ids'] && ! end( $q )['opts'] ) {
			array_pop( $q ); // Trailing "top story, automation settings" entries say nothing.
		}
		if ( $q ) {
			update_option( self::NEXT, array( 'queue' => $q ), false );
		} else {
			delete_option( self::NEXT );
		}
	}

	/** Change the entry of one coming article (0 = next). */
	public static function row_set( $row, array $changes ) {
		$row = max( 0, min( 20, (int) $row ) );
		$q   = self::queue_get();
		while ( count( $q ) <= $row ) {
			$q[] = self::entry( array() );
		}
		$q[ $row ] = self::entry( array_merge( $q[ $row ], $changes ) );
		self::queue_save( $q );
	}

	/** Per-article choices kept from a form: empty = the automation's own setting. */
	public static function next_clean_opts( array $in ) {
		$out   = array();
		$types = KAW_Generate::types();
		if ( ! empty( $in['type'] ) && isset( $types[ $in['type'] ] ) ) {
			$out['type'] = sanitize_key( $in['type'] );
		}
		if ( ! empty( $in['model'] ) ) {
			$out['model'] = sanitize_text_field( wp_unslash( $in['model'] ) );
		}
		if ( ! empty( $in['featured'] ) && in_array( $in['featured'], array( 'branded', 'ai_branded', 'ai', 'none' ), true ) ) {
			$out['featured'] = $in['featured'];
		}
		if ( isset( $in['images'] ) && '' !== (string) $in['images'] ) {
			$out['images'] = max( 0, min( 6, (int) $in['images'] ) );
		}
		if ( ! empty( $in['category'] ) && (int) $in['category'] > 0 ) {
			$out['category'] = (int) $in['category'];
		}
		return $out;
	}

	/**
	 * The kept story of an entry when it can still be written, else null (the entry falls back to
	 * the top story; logged once when $log).
	 */
	private static function kept_story( array &$e, $log = true ) {
		if ( ! $e['ids'] ) {
			return null;
		}
		$st = KAW_Selector::story_from_ids( $e['ids'] );
		$ok = $st;
		if ( $st ) {
			foreach ( $st['items'] as $it ) {
				// A story picked from the feed titles may have been written before; one already queued,
				// or (for a top story you kept) no longer waiting, has gone.
				if ( 'queued' === $it->status || ( ! $e['picked'] && 'new' !== $it->status ) ) {
					$ok = null;
					break;
				}
			}
		}
		if ( ! $ok ) {
			if ( $log ) {
				KAW_Logger::info( 'auto', sprintf( 'The story kept for a coming article ("%s") is no longer available; the top story is used instead.', $e['title'] ) );
			}
			$e['ids']    = array();
			$e['title']  = '';
			$e['picked'] = false;
		}
		return $ok;
	}

	/** Coming write and publish times: [ write => ts, publish => ts|0 ] for $n articles. */
	public static function coming_times( $n ) {
		$a   = self::automations()['feeds'];
		$out = array();
		if ( ! empty( $a['plan'] ) ) {
			$plan  = KAW_Schedule::plan( 'feeds' );
			$slot  = KAW_Schedule::next_plan_slot( 'feeds' );
			$taken = array();
			for ( $i = 0; $i < $n; $i++ ) {
				if ( $i ) {
					$taken[ wp_date( 'Y-m-d H:i', $slot ) ] = true;
					$slot = KAW_Schedule::next_slot( $plan, $taken + KAW_Schedule::taken_keys(), $slot + 60 );
				}
				$w     = max( time(), $slot - KAW_Schedule::LEAD );
				$out[] = array( 'write' => (int) ( ceil( $w / 900 ) * 900 ), 'publish' => (int) $slot );
			}
			return $out;
		}
		$gap = (int) ( 0.8 * max( 1, $a['end'] - $a['start'] ) * HOUR_IN_SECONDS / max( 1, $a['per_day'] ) );
		$ts  = KAW_Schedule::next_write( 'feeds' );
		$tz  = wp_timezone();
		for ( $i = 0; $i < $n; $i++ ) {
			if ( $i ) {
				$ts += $gap;
				for ( $k = 0; $k < 48; $k++ ) { // Into the active hours.
					$dt = ( new DateTime( '@' . $ts ) )->setTimezone( $tz );
					$h  = (int) $dt->format( 'G' );
					if ( $h >= $a['start'] && $h < $a['end'] ) {
						break;
					}
					$dt->setTime( $h + 1, 0 );
					$ts = $dt->getTimestamp();
				}
				$ts = (int) ( ceil( $ts / 900 ) * 900 );
			}
			$out[] = array( 'write' => $ts, 'publish' => 0 );
		}
		return $out;
	}

	/**
	 * The coming articles of the News feeds automation: time, story (kept or the top one in line),
	 * your choices. Top stories are a forecast: what is top at writing time is used.
	 */
	public static function timeline( $n = 5 ) {
		$q       = self::queue_get();
		$changed = false;
		$kept    = array();
		foreach ( $q as $i => $e ) {
			$before = $e['ids'];
			$st     = self::kept_story( $e );
			$q[ $i ] = $e;
			$changed = $changed || $before !== $e['ids'];
			if ( $st ) {
				$kept[ $i ] = $st;
			}
		}
		if ( $changed ) {
			self::queue_save( $q );
		}
		$kept_ids = array();
		foreach ( $kept as $st ) {
			$kept_ids = array_merge( $kept_ids, array_map( 'intval', $st['all_ids'] ) );
		}
		$top = array_values( array_filter( KAW_Selector::stories( $n + count( $kept ) + 2 ), function ( $st ) use ( $kept_ids ) {
			return ! array_intersect( array_map( 'intval', $st['all_ids'] ), $kept_ids );
		} ) );
		$a     = self::automations()['feeds'];
		$times = self::coming_times( $n );
		$rows  = array();
		for ( $i = 0; $i < $n; $i++ ) {
			$e      = $q[ $i ] ?? self::entry( array() );
			$story  = $kept[ $i ] ?? array_shift( $top );
			$rows[] = array(
				'row'     => $i,
				'story'   => $story,
				'kept'    => isset( $kept[ $i ] ),
				'picked'  => isset( $kept[ $i ] ) && $e['picked'],
				'opts'    => $e['opts'],
				'write'   => $times[ $i ]['write'],
				'publish' => $times[ $i ]['publish'],
			);
		}
		return array( 'enabled' => (bool) $a['enabled'], 'per_day' => (int) $a['per_day'], 'rows' => $rows );
	}

	/** Queue the News feeds article: the next entry's kept story with its choices, else the top story. */
	public static function enqueue_next_feed( $kick = true ) {
		$q     = self::queue_get();
		$e     = $q ? $q[0] : self::entry( array() );
		$story = self::kept_story( $e );
		if ( ! $story ) {
			// The top story that is not kept for a later article.
			$later = array();
			foreach ( array_slice( $q, 1 ) as $l ) {
				$later = array_merge( $later, $l['ids'] );
			}
			foreach ( KAW_Selector::stories( 10 ) as $st ) {
				if ( ! array_intersect( array_map( 'intval', $st['all_ids'] ), $later ) ) {
					$story = $st;
					break;
				}
			}
		}
		if ( ! $story ) {
			return new WP_Error( 'kaw_empty', 'No fresh stories to write about.' );
		}
		$job = KAW_Jobs::enqueue( $story['all_ids'], $story['title'], 'auto', $kick, $e['opts'] );
		if ( ! is_wp_error( $job ) ) {
			array_shift( $q ); // Used: the next entry moves up.
			self::queue_save( $q );
		}
		return $job;
	}

	/** Write the next News feeds article now instead of at its time (it takes that posting time). */
	public static function write_next_now() {
		if ( ! KAW_AI::ready() ) {
			return new WP_Error( 'kaw_no_key', 'No text AI provider is set up (Settings → Text AI).' );
		}
		$a    = self::automations()['feeds'];
		$slot = ! empty( $a['plan'] ) ? KAW_Schedule::next_plan_slot( 'feeds' ) : 0;
		$job  = self::enqueue_next_feed( true );
		if ( is_wp_error( $job ) ) {
			return $job;
		}
		if ( $slot ) {
			KAW_Schedule::set_claim( 'feeds', $job, $slot ); // The automation does not write another one for that time.
		} else {
			update_option( 'kaw_last_generate_feeds', time(), false );
		}
		return $job;
	}

	/**
	 * Keep a story (by its item ids) for coming article $row. A single feed title joins its story when
	 * it has one. A story kept for another article moves here.
	 */
	public static function next_choose( $row, array $ids, $picked = false ) {
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return new WP_Error( 'kaw_next', 'No story chosen.' );
		}
		if ( $picked && 1 === count( $ids ) ) {
			foreach ( KAW_Selector::stories( 60 ) as $st ) {
				if ( in_array( $ids[0], array_map( 'intval', $st['all_ids'] ), true ) ) {
					$ids = array_map( 'intval', $st['all_ids'] ); // The same news from other outlets gives the AI more facts.
					break;
				}
			}
		}
		$st = KAW_Selector::story_from_ids( $ids );
		if ( ! $st ) {
			return new WP_Error( 'kaw_next', 'That story is no longer in the feeds.' );
		}
		foreach ( $st['items'] as $it ) {
			if ( 'queued' === $it->status ) {
				return new WP_Error( 'kaw_next', 'That story is already being written.' );
			}
		}
		$all = array_map( 'intval', $st['all_ids'] );
		$q   = self::queue_get();
		foreach ( $q as $i => $e ) {
			if ( (int) $row !== $i && array_intersect( $e['ids'], $all ) ) {
				$q[ $i ] = self::entry( array( 'opts' => $e['opts'] ) ); // Moved from there.
			}
		}
		self::queue_save( $q );
		self::row_set( $row, array( 'ids' => $all, 'title' => $st['title'], 'picked' => (bool) $picked ) );
		return $st;
	}

	/** Never write this story; a coming article that kept it goes back to the top story. */
	public static function next_skip( array $ids ) {
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		KAW_Selector::mark( $ids, 'skipped', 0, 'skipped in Up next' );
		$q = self::queue_get();
		foreach ( $q as $i => $e ) {
			if ( array_intersect( $e['ids'], $ids ) ) {
				$q[ $i ] = self::entry( array( 'opts' => $e['opts'] ) );
			}
		}
		self::queue_save( $q );
	}

	/** True when this automation may queue an article now. @return true|WP_Error */
	private static function due( $id, array $a ) {
		if ( ! $a['enabled'] ) {
			return new WP_Error( 'kaw_off', $a['label'] . ' is turned off.' );
		}
		if ( ! empty( $a['plan'] ) ) {
			$slot = KAW_Schedule::next_plan_slot( $id );
			if ( $slot - time() > KAW_Schedule::LEAD ) {
				return new WP_Error( 'kaw_gap', 'Waiting for the next posting time.' );
			}
			return true;
		}
		$hour = (int) current_time( 'G' );
		if ( $hour < $a['start'] || $hour >= $a['end'] ) {
			return new WP_Error( 'kaw_hours', 'Outside active hours.' );
		}
		if ( KAW_Jobs::count_today( $a['source'] ) >= $a['per_day'] ) {
			return new WP_Error( 'kaw_cap', 'Daily article limit reached.' );
		}
		$gap = 0.8 * max( 1, $a['end'] - $a['start'] ) * HOUR_IN_SECONDS / max( 1, $a['per_day'] );
		if ( time() - (int) get_option( 'kaw_last_generate_' . $id, 0 ) < $gap ) {
			return new WP_Error( 'kaw_gap', 'Waiting for the next slot.' );
		}
		return true;
	}

	/** Articles made today by any means (dashboard counter). */
	public static function count_today() {
		$q = new WP_Query( array(
			'post_type'      => 'post',
			'post_status'    => array( 'publish', 'future', 'draft', 'pending' ),
			'meta_key'       => '_kaw_generated',
			'date_query'     => array( array( 'column' => 'post_date', 'after' => wp_date( 'Y-m-d 00:00:00' ), 'inclusive' => true ) ),
			'fields'         => 'ids',
			'posts_per_page' => 100,
			'no_found_rows'  => true,
		) );
		// Scheduled posts carry a future post_date, so also count by creation time.
		$by_created = (int) get_option( 'kaw_created_' . wp_date( 'Ymd' ), 0 );
		return max( count( $q->posts ), $by_created );
	}

	/**
	 * Writer options. Anything not given comes from the profile's settings:
	 * feeds (Fetch feeds automation), keywords (Bulk keywords automation) or
	 * manual (Generate: the default models from Settings).
	 */
	public static function resolve( array $opts ) {
		$s       = KAW_Settings::all();
		$profile = $opts['profile'] ?? 'feeds';
		unset( $opts['profile'] );
		if ( 'keywords' === $profile ) {
			$def = array(
				'model'        => $s['kw_model'] ? $s['kw_model'] : $s['model'],
				'img_provider' => $s['kw_img_provider'],
				'img_model'    => $s['kw_img_model'],
				'featured'     => $s['kw_featured'],
				'images'       => (int) $s['kw_images'],
				'internal_max' => (int) $s['kw_internal'],
				'ext_max'      => (int) $s['kw_ext_max'],
				'target_words' => (int) $s['kw_target_words'],
				'min_words'    => (int) $s['kw_min_words'],
				'publish_mode' => $s['kw_publish_mode'],
				'credits'      => (int) $s['kw_credits'],
				'voice'        => $s['kw_voice'],
			);
		} elseif ( 'manual' === $profile ) {
			$def = array(
				'model'        => $s['model'],
				'img_provider' => '',
				'img_model'    => '',
				'featured'     => 'branded',
				'images'       => 0,
				'internal_max' => 3,
				'ext_max'      => 2,
				'target_words' => 800,
				'min_words'    => 650,
				'publish_mode' => 'draft',
				'credits'      => 0,
				'voice'        => 'default',
			);
		} else {
			$def = array(
				'model'        => $s['auto_model'] ? $s['auto_model'] : $s['model'],
				'img_provider' => $s['auto_img_provider'],
				'img_model'    => $s['auto_img_model'],
				'featured'     => $s['auto_featured'],
				'images'       => (int) $s['auto_images'],
				'internal_max' => (int) $s['auto_internal'],
				'ext_max'      => empty( $s['ext_enabled'] ) ? 0 : (int) $s['ext_max'],
				'target_words' => (int) $s['target_words'],
				'min_words'    => (int) $s['min_words'],
				'publish_mode' => $s['publish_mode'],
				'credits'      => (int) $s['append_credits'],
				'voice'        => $s['auto_voice'],
			);
		}
		$o = wp_parse_args( array_filter( $opts, function ( $v ) {
			return null !== $v && '' !== $v;
		} ), $def + array(
			'language'   => '',
			'category'   => 0,
			'type'       => '',
			'keyword'    => '',
			'extra'      => '',
			'no_sources' => false,
		) );
		$o['profile'] = $profile;
		if ( ! $o['img_provider'] ) {
			$o['img_model'] = ''; // A model only makes sense with the provider it was picked for.
		}
		return $o;
	}

	/** Write a manual article from a Generate payload. @return array|WP_Error */
	public static function write_custom( array $payload ) {
		$s = KAW_Settings::all();
		$opts  = KAW_Generate::options( $payload );
		$state = KAW_Jobs::state();
		if ( ! empty( $state['story'] ) ) {
			return self::write_story( $state['story'], $opts ); // Continuing: the sources were found already.
		}
		KAW_Lang::$force = $opts['language'];
		try {
			$story = KAW_Generate::story( $payload );
		} finally {
			KAW_Lang::$force = '';
		}
		if ( is_wp_error( $story ) ) {
			KAW_Logger::error( 'generate', $story->get_error_message(), array( 'keyword' => $payload['keyword'] ?? '' ) );
			return $story;
		}
		// Finding the reports took long: write in a fresh request, so the AI gets its full time.
		KAW_Jobs::checkpoint( array( 'stage' => 'story', 'story' => $story ), 80, 'Sources found; writing in a new request' );
		return self::write_story( $story, $opts );
	}

	/**
	 * @param array $opts See resolve(). Empty = automation settings.
	 * @return array|WP_Error
	 */
	public static function write_story( array $story, array $opts = array() ) {
		$o               = self::resolve( $opts );
		KAW_Lang::$force = $o['language'];
		try {
			return self::write( $story, $o );
		} finally {
			KAW_Lang::$force = '';
		}
	}

	private static function write( array $story, array $o ) {
		// A long article runs over several background requests (the host stops a request after
		// about two minutes); $state holds what earlier requests of this job already did.
		$state = KAW_Jobs::state();
		if ( ! empty( $state['story'] ) ) {
			$story = $state['story'];
		}
		$stage = (string) ( $state['stage'] ?? '' );
		if ( 'saved' === $stage ) {
			return self::write_finish( (int) $state['post_id'], $state['data'], $story, $o, $state['ai'] );
		}
		$s                 = KAW_Settings::all();
		$s['target_words'] = $o['target_words'];
		$s['min_words']    = $o['min_words'];
		$s['publish_mode'] = $o['publish_mode'];
		$s['append_credits'] = $o['credits'];
		$s['voice_ar']       = (string) $o['voice']; // Arabic voice of this article (KAW_Prompt::style()).
		$s['_auto'] = in_array( $o['profile'], array( 'feeds', 'keywords' ), true ) ? $o['profile'] : '';
		if ( 'keywords' === $o['profile'] ) {
			// "Schedule" publishing spreads posts over this automation's own hours.
			$s['active_start']  = (int) $s['kw_start'];
			$s['active_end']    = (int) $s['kw_end'];
			$s['posts_per_day'] = (int) $s['kw_per_day'];
		}
		$categories        = get_categories( array( 'hide_empty' => false ) );
		$cat_names         = wp_list_pluck( $categories, 'name' );
		$fixed             = $o['category'] ? get_category( (int) $o['category'] ) : null;
		$n_prompts         = (int) $o['images'] + ( in_array( $o['featured'], array( 'ai', 'ai_branded' ), true ) ? 1 : 0 );
		if ( $n_prompts && function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 900 ); // Image providers can take a minute per image.
		}

		if ( 'text' === $stage ) {
			$data  = $state['data'];
			$ai    = $state['ai'];
			$links = $state['links'];
			$chat  = $state['chat'];
		} else {
			KAW_Jobs::step( 'Reading the source articles' );
			// Give the AI the full source articles, not just the RSS one-liners.
			foreach ( $story['items'] as $i => $it ) {
				if ( empty( $it->fulltext ) ) {
					$it->fulltext = ( $i < 3 && $it->url && ! KAW_Links::is_video( $it->url ) ) ? KAW_Extract::article_text( KAW_Links::clean_url( $it->url ) ) : '';
				}
			}

			// Arabic sites: names the site already uses, so the article spells them the same way.
			$glossary = KAW_Lang::is_ar() ? KAW_Site::glossary( $story ) : array();
			$links    = KAW_Links::for_story( $story, $glossary, array(
				'internal_max' => $o['internal_max'],
				'ext_max'      => $o['ext_max'],
				'keyword'      => $o['keyword'],
			) );
			$chat     = array(
				'model'      => $o['model'],
			);
			// Long articles: plan the sections and facts first, then write from the plan.
			$outline = null;
			$plan_ai = null;
			if ( (int) $o['target_words'] >= 1100 && ! KAW_Prompts::outline_off() ) {
				KAW_Jobs::step( 'Planning the article' );
				$plan_ai = KAW_AI::chat_json_switch( KAW_Prompt::outline_messages( $story, $s, $o ), array( 'model' => $o['model'] ) );
				if ( is_wp_error( $plan_ai ) ) {
					KAW_Logger::error( 'outline', 'Outline step skipped: ' . $plan_ai->get_error_message() );
				} else {
					KAW_Logger::add_cost( $plan_ai['usage']['cost'] );
					$outline = $plan_ai['data'];
					if ( KAW_AI::switching() && is_array( $outline ) ) {
						$chat['model'] = $plan_ai['model']; // Write with the model that made the plan.
					}
					if ( ! is_array( $outline ) || empty( $outline['sections'] ) ) {
						$outline = null;
						KAW_Logger::error( 'outline', 'Outline reply could not be read; writing without it.' );
					}
				}
			}

			KAW_Jobs::step( 'Writing the article with AI' );
			$ai = KAW_AI::chat_json_switch( KAW_Prompt::messages( $story, $links, $cat_names, $s, $glossary, array(
				'outline'        => $outline,
				'type'           => $o['type'],
				'keyword'        => $o['keyword'],
				'extra'          => $o['extra'],
				'no_sources'     => $o['no_sources'],
				'image_prompts'  => $n_prompts,
				'category_fixed' => $fixed ? $fixed->name : '',
			) ), $chat );
			$unusable = is_wp_error( $ai ) || ! is_array( $ai['data'] ) || 'length' === $ai['finish'];
			if ( $unusable && KAW_AI::time_left() < 60 && KAW_Jobs::can_hop() ) {
				// Out of time for this request: models that failed are paused, so the next request
				// starts with the next model, with a full request of time.
				KAW_Logger::info( 'ai', 'Out of time in this request; trying the next model in a new request.', array( 'reply' => is_wp_error( $ai ) ? $ai->get_error_message() : KAW_AI::unreadable_reason( $ai ) ) );
				KAW_Jobs::hop( array( 'stage' => 'story', 'story' => $story ), 'Trying the next model in a new request' );
			}
			if ( is_wp_error( $ai ) ) {
				KAW_Logger::error( 'ai', $ai->get_error_message(), array( 'story' => $story['title'], 'model' => $o['model'] ) );
				return $ai;
			}
			KAW_Logger::add_cost( $ai['usage']['cost'] );
			$chat['model'] = $ai['model']; // Length and rewrite passes use the model that wrote the article.
			if ( $plan_ai && ! is_wp_error( $plan_ai ) ) {
				// The planning call is part of this article's cost.
				$ai['usage']['cost']              += $plan_ai['usage']['cost'];
				$ai['usage']['prompt_tokens']     += $plan_ai['usage']['prompt_tokens'];
				$ai['usage']['completion_tokens'] += $plan_ai['usage']['completion_tokens'];
			}

			$data = $ai['data'];
			if ( is_array( $data ) ) {
				KAW_Jobs::checkpoint( array(
					'stage' => 'text',
					'story' => $story,
					'data'  => $data,
					'ai'    => $ai,
					'links' => $links,
					'chat'  => $chat,
				), 75, 'Article written; finishing in a new request' );
			}
		}
		if ( is_array( $data ) && ! empty( $data['content_html'] ) && is_string( $data['content_html'] ) ) {
			$data = self::repair( $data, $story, $s, $ai, $chat );
		}
		if ( is_array( $data ) && ! empty( $data['content_html'] ) && is_string( $data['content_html'] ) ) {
			$data = self::rewrite_copied( $data, $story, $s, $ai, $chat );
		}
		$check = is_array( $data ) ? self::validate( $data, $story, $s ) : new WP_Error( 'kaw_json', KAW_AI::unreadable_reason( $ai ) );
		if ( is_wp_error( $check ) ) {
			$check->add_data( array( 'cost' => $ai['usage']['cost'] ) );
			KAW_Selector::mark( $story['all_ids'], 'failed', 0, mb_substr( $check->get_error_message(), 0, 190 ) );
			KAW_Logger::error( 'write', $check->get_error_message(), array(
				'story'  => $story['title'],
				'model'  => $ai['model'],
				'finish' => $ai['finish'],
				'usage'  => $ai['usage'],
				'reply'  => mb_substr( $ai['content'], 0, 1500 ),
				'ending' => mb_substr( $ai['content'], -800 ),
			) );
			return $check;
		}

		if ( self::is_short( $data, $s ) ) {
			// Saved, but always as a draft so it is read before it goes out.
			KAW_Logger::info( 'write', sprintf(
				'The article has %d words, under the %d-word minimum of its size: the sources had no more facts, so it was kept short instead of padded. Saved as a draft to check.',
				KAW_Text::word_count( $data['content_html'] ),
				(int) $s['min_words']
			) );
			$s['publish_mode'] = 'draft';
		}

		KAW_Jobs::step( 'Saving the post' );
		$post_id = self::save_post( $data, $story, $s, $categories, $ai, $links, $fixed ? (int) $fixed->term_id : 0 );
		if ( is_wp_error( $post_id ) ) {
			KAW_Logger::error( 'save', $post_id->get_error_message(), array( 'story' => $story['title'] ) );
			return $post_id;
		}
		if ( $o['type'] ) {
			update_post_meta( $post_id, '_kaw_type', sanitize_key( $o['type'] ) );
		}
		update_post_meta( $post_id, '_kaw_profile', $o['profile'] );

		KAW_Jobs::checkpoint( array(
			'stage'   => 'saved',
			'story'   => $story,
			'post_id' => $post_id,
			'data'    => $data,
			'ai'      => $ai,
		), 70, 'Post saved; adding images in a new request' );
		return self::write_finish( $post_id, $data, $story, $o, $ai );
	}

	/** Images, the Rank Math check and the log, once the post is saved. */
	private static function write_finish( $post_id, array $data, array $story, array $o, array $ai ) {
		$prompts = self::image_prompts( $data, $story );
		$n_used  = ( in_array( $o['featured'], array( 'ai', 'ai_branded' ), true ) ? 1 : 0 ) + (int) $o['images'];
		if ( $n_used > 0 ) {
			// Keep the prompts used, so a wrong picture can be traced (1.1.20).
			$used = array_slice( $prompts, 0, $n_used );
			update_post_meta( $post_id, '_kaw_image_prompts', wp_slash( wp_json_encode( $used, JSON_UNESCAPED_UNICODE ) ) );
			$gen = count( array_filter( $used, function ( $p ) {
				return ! empty( $p['generic'] );
			} ) );
			KAW_Logger::info( 'image', sprintf( 'Image prompts: %d written for this story%s.', $n_used - $gen, $gen ? sprintf( ', %d general backup%s (the AI wrote too few)', $gen, 1 === $gen ? '' : 's' ) : '' ), array(
				'post_id' => $post_id,
				'prompts' => wp_list_pluck( $used, 'prompt' ),
			) );
		}
		self::featured_image( $post_id, $data, $o, $prompts );
		if ( (int) $o['images'] > 0 ) {
			self::inline_images( $post_id, $o, array_slice( $prompts, 0, (int) $o['images'] ) );
		}

		KAW_Jobs::step( 'Checking Rank Math SEO' );
		// Safety net: never leave combined keyword density above Rank Math's limit.
		$cap = KAW_SEO::cap_density( $post_id );
		if ( $cap['dropped'] ) {
			KAW_Logger::info( 'seo', sprintf( 'Keyword density %s%% → %s%%: removed related keywords %s.', $cap['before'], $cap['after'], implode( ', ', $cap['dropped'] ) ), array( 'post_id' => $post_id ) );
		}
		$seo = KAW_SEO::checks( $post_id );
		$failed = array();
		foreach ( $seo['tests'] as $t ) {
			if ( ! $t['ok'] ) {
				$failed[] = $t['label'] . ( $t['info'] ? ' (' . $t['info'] . ')' : '' );
			}
		}
		KAW_Logger::info( 'seo', sprintf( 'Rank Math checks: %d/%d passed.', $seo['passed'], $seo['total'] ), array( 'post_id' => $post_id, 'keyword' => $seo['keyword'], 'failed' => $failed ) );

		KAW_Selector::mark( $story['all_ids'], 'used', $post_id );
		$key = 'kaw_created_' . wp_date( 'Ymd' );
		update_option( $key, (int) get_option( $key, 0 ) + 1, false );

		KAW_Logger::info( 'write', sprintf( 'Created "%s" (%s).', get_the_title( $post_id ), get_post_status( $post_id ) ), array(
			'post_id' => $post_id,
			'sources' => $story['sources'],
			'model'   => $ai['model'],
			'type'    => $o['type'] ? $o['type'] : 'automation',
			'usage'   => $ai['usage'],
		) );

		return array( 'post_id' => $post_id, 'status' => get_post_status( $post_id ), 'usage' => $ai['usage'] );
	}

	/** Image prompts from the AI reply; a generic one is made up when the reply has none. */
	private static function image_prompts( array $data, array $story ) {
		$out = array();
		foreach ( (array) ( $data['image_prompts'] ?? array() ) as $p ) {
			if ( is_array( $p ) && ! empty( $p['prompt'] ) && is_string( $p['prompt'] ) ) {
				$out[] = array(
					'prompt' => mb_substr( trim( $p['prompt'] ), 0, 900 ),
					'query'  => mb_substr( trim( (string) ( $p['query'] ?? '' ) ), 0, 60 ),
					'alt'    => mb_substr( trim( (string) ( $p['alt'] ?? '' ) ), 0, 150 ),
				);
			}
		}
		$generic = array(
			array( 'Wide editorial photo of a packed football stadium under floodlights at night, pitch in the foreground, dramatic atmosphere, no text, no logos', 'football stadium night' ),
			array( 'Close-up editorial photo of a football on the grass of a stadium pitch, shallow depth of field, no text, no logos', 'football pitch ball' ),
			array( 'Editorial photo of football fans cheering in the stands, scarves raised, blurred faces, no text, no logos', 'football fans stadium' ),
		);
		while ( count( $out ) < 7 ) {
			$g     = $generic[ count( $out ) % 3 ];
			$out[] = array( 'prompt' => $g[0], 'query' => $g[1], 'alt' => '', 'generic' => true );
		}
		return $out;
	}

	/**
	 * Featured image by mode: branded (server-made), ai (provider image), ai_branded
	 * (provider image behind the branded headline) or none. A provider failure
	 * falls back to the branded image (Settings → "When every provider fails").
	 */
	private static function featured_image( $post_id, array $data, array $o, array &$prompts ) {
		$mode = $o['featured'];
		if ( 'none' === $mode ) {
			return;
		}
		$label = (string) ( $data['image_label'] ?? '' );
		$hl    = array_slice( array_filter( (array) ( $data['highlight'] ?? array() ), 'is_string' ), 0, 3 );
		$att   = null;

		if ( 'ai' === $mode || 'ai_branded' === $mode ) {
			KAW_Jobs::step( 'Creating the featured image (' . ( $o['img_provider'] ? KAW_Images::label( $o['img_provider'] ) : 'image providers' ) . ')' );
			$p   = array_shift( $prompts );
			$img = KAW_Images::get( array( 'prompt' => $p['prompt'], 'query' => $p['query'], 'model' => $o['img_model'] ), $o['img_provider'] );
			if ( is_wp_error( $img ) ) {
				KAW_Logger::error( 'image', 'Featured image: ' . $img->get_error_message(), array( 'post_id' => $post_id ) );
				if ( 'ai' === $mode && 'none' === KAW_Settings::get( 'img_final' ) ) {
					return;
				}
				$mode = 'branded';
			} elseif ( 'ai' === $mode ) {
				$att = KAW_Images::save( $img, $post_id, $p['alt'] ? $p['alt'] : get_the_title( $post_id ), get_post_field( 'post_name', $post_id ) );
				if ( ! is_wp_error( $att ) ) {
					set_post_thumbnail( $post_id, $att );
				}
			} else {
				$bg  = KAW_Images::temp_file( $img );
				$att = KAW_Image::attach( $post_id, $label, $hl, $bg );
				if ( $bg ) {
					wp_delete_file( $bg );
				}
			}
		}
		if ( 'branded' === $mode ) {
			KAW_Jobs::step( 'Creating the featured image' );
			$att = KAW_Image::attach( $post_id, $label, $hl );
		}

		if ( is_wp_error( $att ) ) {
			// A missing image never blocks the article.
			KAW_Logger::error( 'image', 'Featured image failed: ' . $att->get_error_message(), array( 'post_id' => $post_id ) );
			return;
		}
		$kw = strtolower( trim( (string) ( $data['focus_keyword'] ?? '' ) ) );
		if ( $att && '' !== $kw ) {
			// Rank Math "keyword in image alt" test: make sure the alt text contains the focus keyword.
			$cur = (string) get_post_meta( $att, '_wp_attachment_image_alt', true );
			$cur = $cur ? $cur : get_the_title( $post_id );
			$alt = false !== strpos( ' ' . KAW_Text::normalize( $cur ) . ' ', ' ' . KAW_Text::normalize( $kw ) . ' ' ) ? $cur : $kw . ': ' . $cur;
			update_post_meta( $att, '_wp_attachment_image_alt', sanitize_text_field( $alt ) );
		}
	}

	/** Images inside the article, one after the first paragraph under each subheading. */
	private static function inline_images( $post_id, array $o, array $prompts ) {
		$figures = array();
		foreach ( $prompts as $i => $p ) {
			KAW_Jobs::step( sprintf( 'Creating image %d of %d', $i + 1, count( $prompts ) ) );
			$img = KAW_Images::get( array( 'prompt' => $p['prompt'], 'query' => $p['query'], 'model' => $o['img_model'] ), $o['img_provider'] );
			if ( is_wp_error( $img ) ) {
				KAW_Logger::error( 'image', sprintf( 'Article image %d: %s', $i + 1, $img->get_error_message() ), array( 'post_id' => $post_id ) );
				break; // Every provider just failed; the next image would too.
			}
			$alt = $p['alt'] ? $p['alt'] : get_the_title( $post_id );
			$att = KAW_Images::save( $img, $post_id, $alt, get_post_field( 'post_name', $post_id ) . '-' . ( $i + 1 ) );
			if ( is_wp_error( $att ) ) {
				KAW_Logger::error( 'image', 'Could not save article image: ' . $att->get_error_message(), array( 'post_id' => $post_id ) );
				continue;
			}
			$src = wp_get_attachment_image_src( $att, 'large' );
			if ( ! $src ) {
				continue;
			}
			$cap       = ! empty( $img['credit'] ) ? '<figcaption>' . esc_html( $img['credit'] ) . '</figcaption>' : '';
			$figures[] = '<figure class="wp-block-image size-large kaw-figure"><img src="' . esc_url( $src[0] ) . '" alt="' . esc_attr( $alt ) . '" width="' . (int) $src[1] . '" height="' . (int) $src[2] . '" class="wp-image-' . (int) $att . '" loading="lazy" decoding="async">' . $cap . '</figure>';
		}
		if ( ! $figures ) {
			return;
		}
		$html = self::place_figures( (string) get_post_field( 'post_content', $post_id ), $figures );
		wp_update_post( wp_slash( array( 'ID' => $post_id, 'post_content' => $html ) ) );
	}

	/** Put each figure after the first paragraph that follows a subheading; extras go at the end. */
	public static function place_figures( $html, array $figures ) {
		$offset = 0;
		$left   = array();
		foreach ( $figures as $fig ) {
			$h = stripos( $html, '</h2>', $offset );
			$p = false !== $h ? stripos( $html, '</p>', $h ) : false;
			if ( false === $p ) {
				$left[] = $fig;
				continue;
			}
			$at     = $p + 4;
			$html   = substr( $html, 0, $at ) . "\n" . $fig . substr( $html, $at );
			$offset = $at + strlen( $fig );
		}
		if ( $left ) {
			// Not enough subheadings: spread the rest after the 2nd, 4th… paragraph.
			$pos = 0;
			foreach ( $left as $fig ) {
				for ( $k = 0; $k < 2 && false !== $pos; $k++ ) {
					$pos = stripos( $html, '</p>', $pos ? $pos + 4 : 0 );
				}
				if ( false === $pos ) {
					$html .= "\n" . $fig;
					continue;
				}
				$html = substr( $html, 0, $pos + 4 ) . "\n" . $fig . substr( $html, $pos + 4 );
				$pos += 4 + strlen( $fig );
			}
		}
		return $html;
	}

	/** Source text the anti-copying check compares against (your own notes are left out). */
	private static function source_text( array $story ) {
		$text = '';
		foreach ( $story['items'] as $it ) {
			if ( 'notes' === ( $it->feed_id ?? '' ) ) {
				continue; // Your own notes may be reused word for word.
			}
			$text .= ' ' . $it->title . '. ' . $it->summary . ' ' . ( $it->fulltext ?? '' );
		}
		return $text;
	}

	/**
	 * When the article copies too much from the sources, one extra AI call rewrites
	 * the copied paragraphs instead of throwing the paid article away.
	 */
	private static function rewrite_copied( array $data, array $story, array $s, array &$ai, array $chat ) {
		$src     = self::source_text( $story );
		$overlap = KAW_Text::overlap_ratio( $data['content_html'], $src );
		if ( $overlap <= self::MAX_OVERLAP ) {
			return $data;
		}
		$copied = array_slice( KAW_Text::copied_paragraphs( $data['content_html'], $src ), 0, 12 );
		if ( ! $copied ) {
			return $data;
		}
		if ( KAW_AI::time_left() < 60 ) {
			KAW_Logger::error( 'rewrite', sprintf( 'Not enough time left to rewrite %d copied paragraph(s); check them before publishing.', count( $copied ) ) );
			return $data;
		}
		KAW_Jobs::step( 'Rewriting copied paragraphs' );
		$res = KAW_AI::chat( KAW_Prompt::rewrite_messages( $data, $copied, $s ), $chat );
		if ( is_wp_error( $res ) ) {
			KAW_Logger::error( 'rewrite', $res->get_error_message() );
			return $data;
		}
		KAW_Logger::add_cost( $res['usage']['cost'] );
		$ai['usage']['cost']              += $res['usage']['cost'];
		$ai['usage']['prompt_tokens']     += $res['usage']['prompt_tokens'];
		$ai['usage']['completion_tokens'] += $res['usage']['completion_tokens'];

		$fix   = KAW_AI::parse_json( $res['content'] );
		$after = ( is_array( $fix ) && ! empty( $fix['content_html'] ) && is_string( $fix['content_html'] ) ) ? KAW_Text::overlap_ratio( $fix['content_html'], $src ) : 1;
		$words = is_array( $fix ) && ! empty( $fix['content_html'] ) ? KAW_Text::word_count( $fix['content_html'] ) : 0;
		// Keep the rewrite only if it copies less and did not lose much length.
		if ( $after < $overlap && $words >= 0.85 * KAW_Text::word_count( $data['content_html'] ) ) {
			$data['content_html'] = $fix['content_html'];
		}
		KAW_Logger::info( 'rewrite', sprintf( 'Copied text %d%% → %d%% after rewriting %d paragraphs.', round( $overlap * 100 ), round( min( $after, $overlap ) * 100 ), count( $copied ) ), array( 'cost' => $res['usage']['cost'] ) );
		return $data;
	}

	/** Under the size's minimum (10% grace), but long enough to keep. */
	private static function is_short( array $data, array $s ) {
		return KAW_Text::word_count( $data['content_html'] ) < (int) floor( (int) $s['min_words'] * 0.9 );
	}

	private static function validate( $data, array $story, array $s ) {
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'kaw_json', 'AI reply was not valid JSON.' );
		}
		foreach ( array( 'title', 'content_html' ) as $k ) {
			if ( empty( $data[ $k ] ) || ! is_string( $data[ $k ] ) ) {
				return new WP_Error( 'kaw_field', "AI reply is missing \"{$k}\"." );
			}
		}
		$words = KAW_Text::word_count( $data['content_html'] );
		// Shorter than the size's minimum is allowed (thin sources make short news; the
		// prompt forbids padding), see self::is_short(). Only a near-empty reply fails.
		if ( $words < self::SHORT_FLOOR ) {
			return new WP_Error( 'kaw_short', sprintf( 'Article too short (%d words): the AI wrote almost nothing. Try again or choose another model.', $words ) );
		}
		$overlap = KAW_Text::overlap_ratio( $data['content_html'], self::source_text( $story ) );
		if ( $overlap > self::MAX_OVERLAP ) {
			return new WP_Error( 'kaw_overlap', sprintf( 'Too much text copied from sources (%d%%).', round( $overlap * 100 ) ) );
		}
		return true;
	}

	private static function save_post( array $d, array $story, array $s, array $categories, array $ai, array $links, $force_cat = 0 ) {
		$content  = wp_kses( $d['content_html'], self::allowed_tags() );
		$dedupe   = KAW_Text::dedupe_blocks( $content );
		if ( $dedupe['removed'] ) {
			$content = $dedupe['html'];
			KAW_Logger::info( 'write', sprintf( 'Removed %d repeated paragraph(s) from the article.', $dedupe['removed'] ) );
		}
		$enforced = KAW_Links::enforce( $content, $links );
		$content  = $enforced['html'];
		$content  = KAW_SEO::boost_density( $content, strtolower( trim( (string) ( $d['focus_keyword'] ?? '' ) ) ), array_filter( (array) ( $d['related_keywords'] ?? array() ), 'is_string' ) );
		if ( $enforced['missing'] ) {
			KAW_Logger::info( 'links', sprintf( '%d of the supplied links were not used.', count( $enforced['missing'] ) ), array( 'missing' => $enforced['missing'] ) );
		}

		if ( ! empty( $s['append_credits'] ) ) {
			$links = array();
			$seen  = array();
			foreach ( $story['items'] as $it ) {
				if ( isset( $seen[ $it->source ] ) || empty( $it->url ) ) {
					continue;
				}
				$seen[ $it->source ] = true;
				$links[]             = '<a href="' . esc_url( $it->url ) . '" target="_blank" rel="nofollow noopener">' . esc_html( $it->source ) . '</a>';
			}
			if ( $links ) {
				$content .= "\n<p class=\"kaw-sources\"><em>Sources: " . implode( ', ', $links ) . '</em></p>';
			}
		}

		$category = $force_cat ? (int) $force_cat : (int) $s['default_category'];
		if ( ! $force_cat && ! empty( $d['category'] ) ) {
			foreach ( $categories as $c ) {
				if ( 0 === strcasecmp( trim( $d['category'] ), $c->name ) ) {
					$category = (int) $c->term_id;
					break;
				}
			}
		}

		$postarr = array(
			'post_type'     => 'post',
			'post_title'    => sanitize_text_field( $d['title'] ),
			'post_content'  => $content,
			'post_excerpt'  => sanitize_text_field( $d['excerpt'] ?? '' ),
			'post_name'     => KAW_SEO::slug_for( (string) ( $d['focus_keyword'] ?? '' ), $d['title'] ),
			'post_author'   => (int) $s['author_id'],
			'post_category' => array( $category ),
			'post_status'   => 'draft',
		);

		if ( 'publish' === $s['publish_mode'] ) {
			$postarr['post_status'] = 'publish';
		} elseif ( 'schedule' === $s['publish_mode'] ) {
			$ts                      = self::next_slot( $s );
			$postarr['post_status']  = 'future';
			$postarr['post_date']    = wp_date( 'Y-m-d H:i:s', $ts );
			$postarr['post_date_gmt'] = gmdate( 'Y-m-d H:i:s', $ts );
		}

		$post_id = wp_insert_post( wp_slash( $postarr ), true );
		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		if ( ! empty( $d['tags'] ) && is_array( $d['tags'] ) ) {
			wp_set_post_tags( $post_id, array_slice( array_map( 'sanitize_text_field', $d['tags'] ), 0, 8 ) );
		}

		$meta = array(
			'rank_math_title'         => sanitize_text_field( $d['seo_title'] ?? '' ),
			'rank_math_description'   => sanitize_text_field( $d['meta_description'] ?? '' ),
			'rank_math_focus_keyword' => KAW_SEO::keyword_field( (string) ( $d['focus_keyword'] ?? '' ), (array) ( $d['related_keywords'] ?? array() ) ),
			'rank_math_primary_category' => $category,
			'_kaw_generated'          => 1,
			'_kaw_model'              => $ai['model'],
			'_kaw_cost'               => $ai['usage']['cost'],
			'_kaw_tokens'             => $ai['usage']['prompt_tokens'] + $ai['usage']['completion_tokens'],
			'_kaw_sources'            => wp_json_encode( array_map( function ( $it ) {
				return array( 'source' => $it->source, 'title' => $it->title, 'url' => $it->url, 'image' => $it->image_url );
			}, $story['items'] ) ),
		);
		foreach ( $meta as $k => $v ) {
			if ( '' !== $v ) {
				update_post_meta( $post_id, $k, wp_slash( $v ) );
			}
		}

		return $post_id;
	}

	private static function allowed_tags() {
		return array(
			'p'          => array(),
			'h2'         => array(),
			'h3'         => array(),
			'ul'         => array(),
			'ol'         => array(),
			'li'         => array(),
			'strong'     => array(),
			'em'         => array(),
			'blockquote' => array(),
			'a'          => array( 'href' => true ),
		);
	}

	/** Which Rank Math checks the AI draft would fail that a second pass can fix. */
	public static function repair_needs( array $data ) {
		$needs = array();
		if ( KAW_Text::word_count( (string) $data['content_html'] ) < self::REPAIR_WORDS ) {
			$needs[] = 'length';
		}
		if ( '' === KAW_SEO::title_power_word( (string) ( $data['seo_title'] ?? '' ) ) ) {
			$needs[] = 'power';
		}
		return $needs;
	}

	/** One extra AI call to fix length / power word; keeps the original when the fix is worse. */
	private static function repair( array $data, array $story, array $s, array &$ai, array $chat = array() ) {
		$needs = self::repair_needs( $data );
		$model = (string) ( $chat['model'] ?? $ai['model'] ?? '' );
		$passes = KAW_Text::word_count( $data['content_html'] ) >= (int) floor( (int) $s['min_words'] * 0.9 );
		if ( in_array( 'length', $needs, true ) && ( ( $passes && KAW_AI::is_free( $model ) ) || KAW_AI::time_left() < 70 ) ) {
			// Making the article longer rewrites all of it: with a slow free model (or little
			// time left) that can take minutes, so only the title is fixed and the article is kept.
			$needs = array_values( array_diff( $needs, array( 'length' ) ) );
			KAW_Logger::info( 'repair', sprintf( 'Length pass skipped (%s); the article is kept as written.', KAW_AI::is_free( $model ) ? 'free model' : 'not enough time left' ), array( 'words' => KAW_Text::word_count( $data['content_html'] ) ) );
		}
		if ( ! $needs || KAW_AI::time_left() < 45 ) {
			return $data;
		}
		KAW_Jobs::step( in_array( 'length', $needs, true ) ? 'Improving length and SEO title' : 'Improving the SEO title' );
		$res = KAW_AI::chat( KAW_Prompt::repair_messages( $story, $data, $needs, $s ), $chat );
		if ( is_wp_error( $res ) ) {
			KAW_Logger::error( 'repair', $res->get_error_message() );
			return $data;
		}
		KAW_Logger::add_cost( $res['usage']['cost'] );
		$ai['usage']['cost']              += $res['usage']['cost'];
		$ai['usage']['prompt_tokens']     += $res['usage']['prompt_tokens'];
		$ai['usage']['completion_tokens'] += $res['usage']['completion_tokens'];

		$fix    = KAW_AI::parse_json( $res['content'] );
		$before = KAW_Text::word_count( $data['content_html'] );
		$log    = array( 'needs' => $needs, 'words_before' => $before, 'title_before' => $data['seo_title'] ?? '', 'finish' => $res['finish'] );
		if ( ! is_array( $fix ) ) {
			KAW_Logger::error( 'repair', 'SEO repair reply could not be read' . ( 'length' === $res['finish'] ? ' (cut off: raise Max output tokens in Settings).' : '.' ), array( 'finish' => $res['finish'], 'reply' => mb_substr( $res['content'], -500 ) ) );
			return $data;
		}
		if ( is_array( $fix ) ) {
			if ( in_array( 'length', $needs, true ) && ! empty( $fix['content_html'] ) && is_string( $fix['content_html'] ) ) {
				// Small models "lengthen" by pasting paragraphs again: count only the new text.
				$clean = KAW_Text::dedupe_blocks( $fix['content_html'] );
				if ( $clean['removed'] ) {
					$log['repeats_removed']    = $clean['removed'];
					$log['words_with_repeats'] = KAW_Text::word_count( $fix['content_html'] );
				}
				if ( KAW_Text::word_count( $clean['html'] ) > $before ) {
					$data['content_html'] = $clean['html'];
				}
			}
			if ( in_array( 'power', $needs, true ) && ! empty( $fix['seo_title'] ) && is_string( $fix['seo_title'] )
				&& '' !== KAW_SEO::title_power_word( $fix['seo_title'] ) && mb_strlen( $fix['seo_title'] ) <= 70 ) {
				$data['seo_title'] = $fix['seo_title'];
			}
		}
		$log['words_after'] = KAW_Text::word_count( $data['content_html'] );
		$log['title_after'] = $data['seo_title'] ?? '';
		$log['cost']        = $res['usage']['cost'];
		KAW_Logger::info( 'repair', sprintf( 'SEO repair pass: %d → %d words.', $before, $log['words_after'] ), $log );
		return $data;
	}

	/**
	 * Run the repair pass on an existing KooraPress Plugin post (e.g. drafts made before it existed).
	 *
	 * @return array|WP_Error { before, after } Rank Math check counts.
	 */
	public static function repair_post( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || ! get_post_meta( $post_id, '_kaw_generated', true ) ) {
			return new WP_Error( 'kaw_repair', 'Not an KooraPress Plugin post.' );
		}
		$s      = KAW_Settings::all();
		$before = KAW_SEO::checks( $post_id );
		$items  = array();
		foreach ( (array) json_decode( (string) get_post_meta( $post_id, '_kaw_sources', true ), true ) as $x ) {
			$o           = (object) array( 'source' => $x['source'] ?? '', 'title' => $x['title'] ?? '', 'url' => $x['url'] ?? '', 'summary' => '', 'published_at' => '' );
			$o->fulltext = KAW_Links::is_video( $o->url ) ? '' : KAW_Extract::article_text( KAW_Links::clean_url( $o->url ) );
			$items[]     = $o;
		}
		$kw   = strtolower( trim( explode( ',', (string) get_post_meta( $post_id, 'rank_math_focus_keyword', true ) )[0] ) );
		$data = array(
			'content_html'  => $post->post_content,
			'seo_title'     => (string) get_post_meta( $post_id, 'rank_math_title', true ),
			'focus_keyword' => $kw,
		);
		$ai   = array( 'usage' => array( 'cost' => 0, 'prompt_tokens' => 0, 'completion_tokens' => 0 ) );
		$new  = self::repair( $data, array( 'items' => $items, 'title' => $post->post_title ), $s, $ai );

		// Only links that were already in the post may survive.
		$links = array( 'internal' => array(), 'external' => array() );
		$home  = wp_parse_url( home_url(), PHP_URL_HOST );
		preg_match_all( '#<a\s[^>]*href=(["\'])(.*?)\1#is', $post->post_content, $lm );
		foreach ( $lm[2] as $href ) {
			$href = html_entity_decode( $href );
			$host = wp_parse_url( $href, PHP_URL_HOST );
			$links[ ( ! $host || $host === $home ) ? 'internal' : 'external' ][] = array( 'url' => $href, 'title' => '', 'source' => '' );
		}
		$content = KAW_Links::enforce( wp_kses( $new['content_html'], self::allowed_tags() ), $links )['html'];
		$content = KAW_SEO::boost_density( $content, $kw, array_slice( KAW_SEO::all_keywords( $post_id ), 1 ) );

		wp_update_post( wp_slash( array( 'ID' => $post_id, 'post_content' => $content ) ) );
		update_post_meta( $post_id, 'rank_math_title', wp_slash( sanitize_text_field( $new['seo_title'] ) ) );
		update_post_meta( $post_id, '_kaw_cost', (float) get_post_meta( $post_id, '_kaw_cost', true ) + $ai['usage']['cost'] );
		KAW_SEO::backfill_related( $post_id );
		KAW_SEO::cap_density( $post_id );

		return array( 'before' => $before, 'after' => KAW_SEO::checks( $post_id ), 'cost' => $ai['usage']['cost'] );
	}

	/** Next publish time for schedule mode, spaced across active hours. */
	private static function next_slot( array $s ) {
		global $wpdb;
		// Weekly plan from the Schedule screen; without one, posts are spaced across the active hours.
		if ( ! empty( $s['_auto'] ) && KAW_Schedule::has_plan( KAW_Schedule::plan( $s['_auto'], true ) ) ) {
			return KAW_Schedule::publish_slot( $s['_auto'] );
		}
		$gap  = (int) ( max( 1, (int) $s['active_end'] - (int) $s['active_start'] ) * HOUR_IN_SECONDS / max( 1, (int) $s['posts_per_day'] ) );
		$last = $wpdb->get_var(
			"SELECT MAX(p.post_date_gmt) FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_kaw_generated' WHERE p.post_status IN ('publish','future')"
		);
		$ts   = max( time() + 15 * MINUTE_IN_SECONDS, $last ? strtotime( $last . ' UTC' ) + $gap : 0 );

		// Push into active hours (site timezone).
		$tz = wp_timezone();
		for ( $i = 0; $i < 48; $i++ ) {
			$h = (int) ( new DateTime( '@' . $ts ) )->setTimezone( $tz )->format( 'G' );
			if ( $h >= (int) $s['active_start'] && $h < (int) $s['active_end'] ) {
				break;
			}
			$ts += HOUR_IN_SECONDS;
		}
		return $ts;
	}
}
