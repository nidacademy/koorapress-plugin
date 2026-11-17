<?php
defined( 'ABSPATH' ) || exit;

/**
 * Groups fresh items into stories, drops stories already covered, and ranks the rest.
 */
class KAW_Selector {

	const CLUSTER_SIM  = 0.35;  // Weighted title overlap to join a story.
	const COVERED_SIM  = 0.35;  // Jaccard against recent coverage to treat as duplicate.
	const RECENT_HOURS = 72;

	/**
	 * @return array[] Stories sorted by score, each: title, score, sources, items.
	 */
	public static function stories( $limit = 20 ) {
		global $wpdb;

		$since = gmdate( 'Y-m-d H:i:s', time() - (int) KAW_Settings::get( 'max_item_age' ) * HOUR_IN_SECONDS );
		$items = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM ' . KAW_DB::items() . " WHERE status = 'new' AND published_at >= %s ORDER BY published_at DESC LIMIT 400", $since )
		);
		if ( ! $items ) {
			return array();
		}

		$feeds = KAW_Feeds::all();
		$boost = KAW_Settings::lines( 'boost_keywords' );

		// Rare words (player names) weigh more than common ones (big club names).
		$df = array();
		foreach ( $items as $it ) {
			$it->tokens = KAW_Text::tokens( $it->title );
			foreach ( $it->tokens as $t ) {
				$df[ $t ] = ( $df[ $t ] ?? 0 ) + 1;
			}
		}
		$n       = count( $items );
		$weights = array();
		foreach ( $df as $t => $c ) {
			$weights[ $t ] = log( 1 + $n / $c );
		}

		// Greedy clustering: an item joins the first story it matches any member of.
		$clusters = array();
		foreach ( $items as $it ) {
			if ( count( $it->tokens ) < 2 ) {
				continue;
			}
			$placed = false;
			foreach ( $clusters as &$c ) {
				foreach ( $c['items'] as $m ) {
					if ( self::weighted_similar( $it->tokens, $m->tokens, $weights ) ) {
						$c['items'][] = $it;
						$placed       = true;
						break 2;
					}
				}
			}
			unset( $c );
			if ( ! $placed ) {
				$clusters[] = array( 'items' => array( $it ) );
			}
		}

		$recent  = self::recent_coverage();
		$stories = array();
		foreach ( $clusters as $c ) {
			$covered = self::covered_by( $c['items'], $recent );
			if ( $covered ) {
				self::mark( $c['items'], 'covered', 0, mb_substr( 'similar to: ' . $covered, 0, 190 ) );
				continue;
			}
			$stories[] = self::score( $c['items'], $feeds, $boost );
		}

		usort( $stories, function ( $a, $b ) {
			return $b['score'] <=> $a['score'];
		} );
		return array_slice( $stories, 0, $limit );
	}

	/** Weighted overlap: shared weight relative to the smaller title. */
	private static function weighted_similar( array $a, array $b, array $w ) {
		$shared = array_intersect( $a, $b );
		if ( count( $shared ) < 2 ) {
			return false;
		}
		$sum = function ( $set ) use ( $w ) {
			$t = 0.0;
			foreach ( $set as $x ) {
				$t += $w[ $x ] ?? 1.0;
			}
			return $t;
		};
		return $sum( $shared ) / max( 0.001, min( $sum( $a ), $sum( $b ) ) ) >= self::CLUSTER_SIM;
	}

	/** Rebuild a story from stored item ids (used by background jobs). */
	public static function story_from_ids( array $ids ) {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return null;
		}
		$items = $wpdb->get_results( 'SELECT * FROM ' . KAW_DB::items() . ' WHERE id IN (' . implode( ',', $ids ) . ') ORDER BY published_at DESC' );
		if ( ! $items ) {
			return null;
		}
		return self::score( $items, KAW_Feeds::all(), KAW_Settings::lines( 'boost_keywords' ) );
	}

	private static function similar( array $a, array $b, $threshold ) {
		return count( array_intersect( $a, $b ) ) >= 2 && KAW_Text::jaccard( $a, $b ) >= $threshold;
	}

	private static function score( array $items, array $feeds, array $boost ) {
		$sources  = array();
		$priority = 0;
		$newest   = 0;
		foreach ( $items as $it ) {
			if ( ! isset( $sources[ $it->feed_id ] ) ) {
				$sources[ $it->feed_id ] = $it->source;
				$priority               += isset( $feeds[ $it->feed_id ] ) ? (int) $feeds[ $it->feed_id ]['priority'] : 1;
			}
			$newest = max( $newest, strtotime( $it->published_at . ' UTC' ) );
		}

		$text = implode( ' ', wp_list_pluck( $items, 'title' ) ) . ' ' . $items[0]->summary;
		$hits = 0;
		foreach ( $boost as $kw ) {
			if ( KAW_Text::contains_any( $text, array( $kw ) ) ) {
				$hits++;
			}
		}

		$age_h = max( 0, ( time() - $newest ) / HOUR_IN_SECONDS );
		$score = $priority + 3 * ( count( $sources ) - 1 ) + min( 6, 2 * $hits ) + 6 * exp( -$age_h / 12 );

		// Lead with the item from the highest-priority source.
		usort( $items, function ( $a, $b ) use ( $feeds ) {
			$pa = $feeds[ $a->feed_id ]['priority'] ?? 1;
			$pb = $feeds[ $b->feed_id ]['priority'] ?? 1;
			return $pb <=> $pa;
		} );

		return array(
			'title'   => $items[0]->title,
			'score'   => round( $score, 2 ),
			'sources' => array_values( $sources ),
			'age_h'   => round( $age_h, 1 ),
			'items'   => array_slice( $items, 0, 6 ),
			'all_ids' => wp_list_pluck( $items, 'id' ),
		);
	}

	/** Token sets of titles published or used recently. */
	private static function recent_coverage() {
		global $wpdb;
		$since_gmt = gmdate( 'Y-m-d H:i:s', time() - self::RECENT_HOURS * HOUR_IN_SECONDS );
		$titles    = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT post_title FROM {$wpdb->posts} WHERE post_type = 'post' AND post_status IN ('publish','future','draft','pending') AND post_date_gmt >= %s",
				$since_gmt
			)
		);
		$used      = $wpdb->get_col(
			$wpdb->prepare( 'SELECT title FROM ' . KAW_DB::items() . " WHERE status = 'used' AND fetched_at >= %s", $since_gmt )
		);
		$out = array();
		foreach ( array_merge( $titles, $used ) as $t ) {
			$out[] = array( 'title' => $t, 'tokens' => KAW_Text::tokens( $t ) );
		}
		return $out;
	}

	private static function covered_by( array $items, array $recent ) {
		foreach ( $items as $it ) {
			foreach ( $recent as $r ) {
				if ( self::similar( $it->tokens, $r['tokens'], self::COVERED_SIM ) ) {
					return $r['title'];
				}
			}
		}
		return false;
	}

	public static function mark( array $items, $status, $post_id = 0, $note = '' ) {
		global $wpdb;
		$ids = array_map( 'intval', array_map( function ( $i ) {
			return is_object( $i ) ? $i->id : $i;
		}, $items ) );
		if ( ! $ids ) {
			return;
		}
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . KAW_DB::items() . ' SET status = %s, post_id = %d, note = %s WHERE id IN (' . implode( ',', $ids ) . ')',
				$status,
				$post_id,
				$note
			)
		);
	}
}
