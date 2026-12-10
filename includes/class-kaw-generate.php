<?php
defined( 'ABSPATH' ) || exit;

/**
 * Manual article generation from a keyword (Generate screen).
 * The form is turned into a payload, queued as a background job, and written
 * by KAW_Writer with the options chosen on the form.
 */
class KAW_Generate {

	/** Article types: label, and the structure given to the AI (editable on the Prompts screen). */
	public static function types() {
		$labels = array(
			'news'         => 'News article',
			'match_report' => 'Match report',
			'preview'      => 'Match preview',
			'analysis'     => 'Analysis',
			'transfer'     => 'Transfer story',
			'profile'      => 'Player or club profile',
			'listicle'     => 'List article',
			'explainer'    => 'Explainer',
			'comparison'   => 'Comparison (X vs Y)',
			'guide'        => 'Guide / how-to',
			'faq'          => 'FAQ page',
			'opinion'      => 'Opinion / column',
		);
		$out = array();
		foreach ( $labels as $k => $label ) {
			$out[ $k ] = array( $label, KAW_Prompts::get( 'type_' . $k ) );
		}
		return $out;
	}

	/** Size: label, target words, minimum words. */
	public static function sizes() {
		return array(
			'short'  => array( 'Short (≈500 words)', 500, 400 ),
			'medium' => array( 'Medium (≈800 words)', 800, 650 ),
			'long'   => array( 'Long (≈1,300 words)', 1300, 1100 ),
			'xl'     => array( 'Very long (≈2,000 words)', 2000, 1700 ),
		);
	}

	/** Clean the Generate form into a job payload. @return array|WP_Error */
	public static function payload_from_form( array $p ) {
		$p       = wp_unslash( $p );
		$from    = 'feed' === ( $p['from'] ?? '' ) ? 'feed' : 'keyword';
		$keyword = trim( sanitize_text_field( $p['keyword'] ?? '' ) );
		$item    = null;
		if ( 'feed' === $from ) {
			$item = self::feed_item( (int) ( $p['item'] ?? 0 ) );
			if ( ! $item ) {
				return new WP_Error( 'kaw_gen', 'Choose a title from your feeds.' );
			}
			$keyword = ''; // The AI picks the focus keyword from the report, as the News feeds automation does.
		} elseif ( '' === $keyword ) {
			return new WP_Error( 'kaw_gen', 'Enter a keyword.' );
		}
		$ids  = array_keys( KAW_Images::providers() );
		// 1.1.16: Keyword always takes its facts from the feeds + a news search; Feed writes from the chosen report.
		$mode = 'feed' === $from ? 'feed' : ( in_array( $p['sources'] ?? '', array( 'news', 'notes', 'none' ), true ) ? $p['sources'] : 'news' );
		$out  = array(
			'from'         => $from,
			'item'         => $item ? (int) $item->id : 0,
			'title'        => $item ? mb_substr( wp_strip_all_tags( $item->title ), 0, 190 ) : '',
			'keyword'      => mb_substr( $keyword, 0, 120 ),
			'language'     => 'feed' === $from ? '' : ( in_array( $p['language'] ?? '', array( 'ar', 'en' ), true ) ? $p['language'] : '' ),
			'type'         => isset( self::types()[ $p['type'] ?? '' ] ) ? $p['type'] : 'news',
			'voice'        => array_key_exists( (string) ( $p['voice'] ?? '' ), KAW_Settings::arabic_voices() ) ? (string) $p['voice'] : 'default',
			'size'         => isset( self::sizes()[ $p['size'] ?? '' ] ) ? $p['size'] : 'medium',
			'category'     => max( 0, (int) ( $p['category'] ?? 0 ) ),
			'sources'      => $mode,
			'notes'        => 'notes' === $mode ? mb_substr( sanitize_textarea_field( $p['notes'] ?? '' ), 0, 20000 ) : '',
			'images'       => min( 6, max( 0, (int) ( $p['images'] ?? 0 ) ) ),
			'featured'     => in_array( $p['featured'] ?? '', array( 'branded', 'ai', 'ai_branded', 'none' ), true ) ? $p['featured'] : 'branded',
			'internal_max' => min( 5, max( 0, (int) ( $p['internal'] ?? 3 ) ) ),
			'ext_max'      => min( 5, max( 0, (int) ( $p['external'] ?? 2 ) ) ),
			'model'        => KAW_Settings::model_id( $p['model'] ?? '' ),
			'img_provider' => in_array( $p['img_provider'] ?? '', $ids, true ) ? $p['img_provider'] : '',
			'img_model'    => KAW_Settings::model_id( $p['img_model'] ?? '' ),
			'publish_mode' => in_array( $p['publish_mode'] ?? '', array( 'draft', 'publish' ), true ) ? $p['publish_mode'] : 'draft',
			'extra'        => mb_substr( sanitize_textarea_field( $p['extra'] ?? '' ), 0, 2000 ),
		);
		if ( 'notes' === $mode && mb_strlen( trim( $out['notes'] ) ) < 40 ) {
			return new WP_Error( 'kaw_gen', 'Paste your notes or facts (at least a couple of sentences), or pick another source option.' );
		}
		return $out;
	}

	/** Queue a payload. @return int|WP_Error Job id. */
	public static function enqueue( array $payload ) {
		if ( ! KAW_AI::ready() ) {
			return new WP_Error( 'kaw_no_key', 'No text AI provider is set up (Settings → Text AI).' );
		}
		$types = self::types();
		$label = '' !== $payload['keyword'] ? $payload['keyword'] : (string) ( $payload['title'] ?? '' );
		return KAW_Jobs::enqueue_custom( $payload, $label . ' · ' . $types[ $payload['type'] ][0] );
	}

	/** Writer options for a payload. */
	public static function options( array $p ) {
		if ( ! empty( $p['auto'] ) ) {
			// Bulk keyword from the automation: everything else comes from the Automation settings.
			return array(
				'profile'    => 'keywords',
				'language'   => '',
				'type'       => $p['type'] ?? 'news',
				'keyword'    => $p['keyword'] ?? '',
				'category'   => (int) ( $p['category'] ?? 0 ),
				'no_sources' => 'none' === ( $p['sources'] ?? '' ),
			);
		}
		$size = self::sizes()[ $p['size'] ?? 'medium' ] ?? self::sizes()['medium'];
		return array(
			'profile'      => 'manual',
			'model'        => $p['model'] ?? '',
			'img_provider' => $p['img_provider'] ?? '',
			'img_model'    => $p['img_model'] ?? '',
			'featured'     => $p['featured'] ?? 'branded',
			'images'       => (int) ( $p['images'] ?? 0 ),
			'internal_max' => (int) ( $p['internal_max'] ?? 3 ),
			'ext_max'      => (int) ( $p['ext_max'] ?? 2 ),
			'target_words' => $size[1],
			'min_words'    => $size[2],
			'language'     => $p['language'] ?? '',
			'category'     => (int) ( $p['category'] ?? 0 ),
			'type'         => $p['type'] ?? 'news',
			'voice'        => $p['voice'] ?? '',
			'keyword'      => $p['keyword'] ?? '',
			'extra'        => $p['extra'] ?? '',
			'publish_mode' => $p['publish_mode'] ?? 'draft',
			'no_sources'   => 'none' === ( $p['sources'] ?? '' ),
		);
	}

	/**
	 * Build the story the writer works from.
	 *
	 * @return array|WP_Error Same shape as KAW_Selector stories.
	 */
	public static function story( array $p ) {
		$keyword = (string) $p['keyword'];
		$items   = array();
		$ids     = array();

		if ( 'feed' === $p['sources'] ) {
			$it = self::feed_item( (int) ( $p['item'] ?? 0 ) );
			if ( ! $it ) {
				return new WP_Error( 'kaw_gen', 'The chosen feed report is no longer stored. Pick another title.' );
			}
			$items[] = $it;
			$ids[]   = (int) $it->id;
			$keyword = wp_strip_all_tags( $it->title );
		} elseif ( 'notes' === $p['sources'] ) {
			$items[] = (object) array(
				'id'           => 0,
				'feed_id'      => 'notes',
				'source'       => 'Editor notes',
				'title'        => $keyword,
				'url'          => '',
				'summary'      => '',
				'fulltext'     => (string) $p['notes'],
				'image_url'    => '',
				'published_at' => '',
			);
		} elseif ( 'news' === $p['sources'] ) {
			KAW_Jobs::step( 'Finding news reports about the keyword' );
			foreach ( self::stored_items( $keyword ) as $it ) {
				$items[] = $it;
				$ids[]   = (int) $it->id;
			}
			$seen = wp_list_pluck( $items, 'url' );
			foreach ( self::search_news( $keyword ) as $it ) {
				if ( count( $items ) >= 5 ) {
					break;
				}
				if ( ! in_array( $it->url, $seen, true ) ) {
					$items[] = $it;
					$seen[]  = $it->url;
				}
			}
			if ( ! $items ) {
				return new WP_Error( 'kaw_gen', 'No recent news reports found for "' . $keyword . '". Try a different keyword, paste your own notes, or choose "No sources".' );
			}
		}

		return array(
			'title'   => $keyword,
			'score'   => 0,
			'sources' => array_values( array_unique( wp_list_pluck( $items, 'source' ) ) ),
			'age_h'   => 0,
			'items'   => $items,
			'all_ids' => $ids,
		);
	}

	/** One stored feed report. */
	public static function feed_item( $id ) {
		global $wpdb;
		if ( $id < 1 ) {
			return null;
		}
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . KAW_DB::items() . ' WHERE id = %d', $id ) );
	}

	/** Titles for Generate → Feed: the last 7 days, newest first (1.1.16). */
	public static function feed_titles( $limit = 500 ) {
		global $wpdb;
		$rows  = $wpdb->get_results( $wpdb->prepare(
			'SELECT id, source, title, published_at, status, post_id FROM ' . KAW_DB::items() . ' WHERE published_at >= %s AND published_at <= %s ORDER BY published_at DESC LIMIT %d',
			gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ),
			gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ), // A feed with a wrong future date would stay on top.
			$limit
		) );
		$out = array();
		foreach ( (array) $rows as $r ) {
			$ts    = strtotime( $r->published_at . ' UTC' );
			$out[] = array(
				'id'     => (int) $r->id,
				'title'  => wp_strip_all_tags( $r->title ),
				'source' => (string) $r->source,
				'ago'    => $ts ? human_time_diff( $ts ) . ' ago' : '',
				'used'   => 'used' === $r->status && $r->post_id ? 'Written' : '',
			);
		}
		return $out;
	}

	/** Fetched feed items from the last 7 days that mention the keyword. */
	private static function stored_items( $keyword ) {
		global $wpdb;
		$tokens = array_slice( KAW_Text::tokens( $keyword ), 0, 4 );
		if ( ! $tokens ) {
			return array();
		}
		$where = array();
		$args  = array( gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ) );
		foreach ( $tokens as $t ) {
			$like    = '%' . $wpdb->esc_like( $t ) . '%';
			$where[] = '(title LIKE %s OR summary LIKE %s)';
			$args[]  = $like;
			$args[]  = $like;
		}
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT * FROM ' . KAW_DB::items() . ' WHERE published_at >= %s AND ' . implode( ' AND ', $where ) . ' ORDER BY published_at DESC LIMIT 3',
			$args
		) );
		return $rows ? $rows : array();
	}

	/** Latest reports from Bing News RSS (no key needed). */
	public static function search_news( $keyword ) {
		require_once ABSPATH . WPINC . '/feed.php';
		$ar   = KAW_Lang::has_arabic( $keyword );
		$url  = 'https://www.bing.com/news/search?' . http_build_query( array(
			'q'      => $keyword,
			'format' => 'rss',
			'mkt'    => $ar ? 'ar-SA' : 'en-GB',
		) );
		$feed = fetch_feed( $url );
		if ( is_wp_error( $feed ) ) {
			KAW_Logger::error( 'generate', 'News search failed: ' . $feed->get_error_message(), array( 'keyword' => $keyword ) );
			return array();
		}
		$out     = array();
		$blocked = KAW_Settings::lines( 'block_keywords' );
		foreach ( $feed->get_items( 0, 10 ) as $item ) {
			$link = html_entity_decode( (string) $item->get_permalink(), ENT_QUOTES, 'UTF-8' );
			// Bing wraps the article link: …/apiclick.aspx?…&url=https%3a%2f%2f…
			$q = array();
			wp_parse_str( (string) wp_parse_url( $link, PHP_URL_QUERY ), $q );
			if ( ! empty( $q['url'] ) && wp_http_validate_url( $q['url'] ) ) {
				$link = $q['url'];
			}
			$title = html_entity_decode( wp_strip_all_tags( (string) $item->get_title() ), ENT_QUOTES, 'UTF-8' );
			if ( ! $link || ! $title || ( $blocked && KAW_Text::contains_any( $title, $blocked ) ) ) {
				continue;
			}
			$host   = preg_replace( '/^www\./', '', (string) wp_parse_url( $link, PHP_URL_HOST ) );
			$source = '';
			// Bing's namespace URI is the search URL itself, so find it by prefix.
			foreach ( (array) ( $item->data['child'] ?? array() ) as $ns => $tags ) {
				if ( 0 === strpos( (string) $ns, 'https://www.bing.com/news/search' ) && ! empty( $tags['Source'][0]['data'] ) ) {
					$source = trim( (string) $tags['Source'][0]['data'] );
					break;
				}
			}
			$out[] = (object) array(
				'id'           => 0,
				'feed_id'      => 'search',
				'source'       => $source ? $source : $host,
				'title'        => $title,
				'url'          => $link,
				'summary'      => html_entity_decode( wp_strip_all_tags( (string) $item->get_description() ), ENT_QUOTES, 'UTF-8' ),
				'image_url'    => '',
				'published_at' => $item->get_date( 'Y-m-d H:i:s' ) ? gmdate( 'Y-m-d H:i:s', (int) $item->get_date( 'U' ) ) : '',
			);
		}
		return $out;
	}
}
