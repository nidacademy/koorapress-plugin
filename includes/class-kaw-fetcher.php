<?php
defined( 'ABSPATH' ) || exit;

/**
 * Pulls RSS feeds and stores new items.
 */
class KAW_Fetcher {

	/** @return array{inserted:int,feeds:int} */
	public static function run() {
		require_once ABSPATH . WPINC . '/feed.php';

		$short_cache = function () {
			return 5 * MINUTE_IN_SECONDS;
		};
		add_filter( 'wp_feed_cache_transient_lifetime', $short_cache );

		$total = 0;
		$count = 0;
		foreach ( KAW_Feeds::all() as $feed ) {
			if ( empty( $feed['enabled'] ) ) {
				continue;
			}
			$count++;
			$total += self::fetch_one( $feed );
		}

		remove_filter( 'wp_feed_cache_transient_lifetime', $short_cache );
		KAW_DB::prune();
		update_option( 'kaw_last_fetch', time(), false );
		KAW_Logger::info( 'fetch', sprintf( 'Fetched %d feeds, %d new items.', $count, $total ) );

		return array( 'inserted' => $total, 'feeds' => $count );
	}

	public static function fetch_one( $feed ) {
		global $wpdb;

		$rss = fetch_feed( $feed['url'] );
		if ( is_wp_error( $rss ) ) {
			KAW_Feeds::record_status( $feed['id'], 'error: ' . $rss->get_error_message() );
			KAW_Logger::error( 'fetch', 'Feed failed: ' . $feed['name'], array( 'url' => $feed['url'], 'error' => $rss->get_error_message() ) );
			return 0;
		}

		$max_age  = time() - (int) KAW_Settings::get( 'max_item_age' ) * HOUR_IN_SECONDS;
		$include  = array_filter( array_map( 'trim', explode( ',', strtolower( $feed['include'] ) ) ) );
		$exclude  = array_filter( array_map( 'trim', explode( ',', strtolower( $feed['exclude'] ) ) ) );
		$blocked  = KAW_Settings::lines( 'block_keywords' );
		$inserted = 0;

		foreach ( $rss->get_items( 0, 50 ) as $item ) {
			$url   = esc_url_raw( KAW_Links::clean_url( (string) $item->get_permalink() ) );
			$title = trim( html_entity_decode( wp_strip_all_tags( (string) $item->get_title() ), ENT_QUOTES, 'UTF-8' ) );
			if ( ! $url || ! $title ) {
				continue;
			}
			$ts = (int) $item->get_date( 'U' );
			if ( ! $ts ) {
				$ts = time();
			}
			if ( $ts < $max_age ) {
				continue;
			}

			$summary = trim( html_entity_decode( wp_strip_all_tags( (string) $item->get_description() ), ENT_QUOTES, 'UTF-8' ) );
			$summary = mb_substr( preg_replace( '/\s+/', ' ', $summary ), 0, 1500 );
			$text    = $title . ' ' . $summary;

			$status = 'new';
			$note   = '';
			if ( $include && ! KAW_Text::contains_any( $text, $include ) ) {
				continue;
			}
			if ( preg_match( '/(?:[–—\-:|]\s*live|\blive\s*!?)$|\bas it happened\b|\bmatchday live\b|\blive (?:updates?|blog|coverage|reaction|text|commentary|stream)\b|^\W*live\b\s*[:!\-–—]/iu', $title ) ) {
				$status = 'skipped';
				$note   = 'live blog';
			} elseif ( $exclude && ( $hit = KAW_Text::contains_any( $text, $exclude ) ) ) {
				$status = 'skipped';
				$note   = 'feed exclude: ' . $hit;
			} elseif ( $blocked && ( $hit = KAW_Text::contains_any( $text, $blocked ) ) ) {
				$status = 'skipped';
				$note   = 'blocked: ' . $hit;
			}

			$guid = (string) $item->get_id();
			$res  = $wpdb->query(
				$wpdb->prepare(
					'INSERT IGNORE INTO ' . KAW_DB::items() . ' (feed_id, source, guid_hash, url, title, summary, image_url, published_at, fetched_at, status, note) VALUES (%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s)',
					$feed['id'],
					$feed['name'],
					sha1( $guid ? $guid : $url ),
					$url,
					$title,
					$summary,
					self::image_of( $item ),
					gmdate( 'Y-m-d H:i:s', $ts ),
					current_time( 'mysql', true ),
					$status,
					$note
				)
			);
			if ( $res ) {
				$inserted++;
			}
		}

		KAW_Feeds::record_status( $feed['id'], 'ok (' . $rss->get_item_quantity() . ' items)' );
		return $inserted;
	}

	/** Image from enclosure / media:content / media:thumbnail, kept for the image step. */
	private static function image_of( $item ) {
		$enc = $item->get_enclosure();
		if ( $enc ) {
			$link = $enc->get_link();
			if ( $link && ( false !== strpos( (string) $enc->get_type(), 'image' ) || preg_match( '/\.(jpe?g|png|webp)(\?|$)/i', $link ) ) ) {
				return esc_url_raw( $link );
			}
			$thumb = $enc->get_thumbnail();
			if ( $thumb ) {
				return esc_url_raw( $thumb );
			}
		}
		foreach ( array( 'content', 'thumbnail' ) as $tag ) {
			$m = $item->get_item_tags( 'http://search.yahoo.com/mrss/', $tag );
			if ( ! empty( $m[0]['attribs']['']['url'] ) ) {
				return esc_url_raw( $m[0]['attribs']['']['url'] );
			}
		}
		return '';
	}
}
