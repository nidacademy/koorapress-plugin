<?php
defined( 'ABSPATH' ) || exit;

/**
 * Picks internal links (related posts, section pages) and external links
 * (the source articles) for a story, and enforces them on the AI output.
 */
class KAW_Links {

	const MAX_RELATED = 2;

	/** Section pages linked when the story mentions their topic. */
	private static $pages = array(
		'champions-league'    => array( 'champions league', 'ucl' ),
		'fifa-world-cup-2026' => array( 'world cup' ),
		'standings'           => array( 'table', 'standings', 'points clear', 'title race', 'relegation' ),
		'leagues'             => array( 'premier league', 'la liga', 'serie a', 'bundesliga', 'ligue 1', 'championship', 'mls', 'eredivisie' ),
	);

	/** Linked when nothing more specific fits, so every post has an internal link (Rank Math test). */
	const FALLBACK_PAGE = 'news';

	/** @return array { internal: [ {url,title} ], external: [ {url,title,source} ] } */
	public static function for_story( array $story ) {
		$text   = '';
		$tokens = array();
		foreach ( $story['items'] as $it ) {
			$text  .= ' ' . $it->title . ' ' . $it->summary;
			$tokens = array_merge( $tokens, KAW_Text::tokens( $it->title ) );
		}
		$tokens = array_values( array_unique( $tokens ) );

		$internal = array();
		foreach ( self::$pages as $slug => $keywords ) {
			if ( ! KAW_Text::contains_any( $text, $keywords ) ) {
				continue;
			}
			$page = get_page_by_path( $slug );
			if ( $page && 'publish' === $page->post_status ) {
				$internal[] = array( 'url' => get_permalink( $page ), 'title' => $page->post_title );
				break; // One section page is enough.
			}
		}
		foreach ( self::related_posts( $tokens ) as $p ) {
			$internal[] = $p;
		}
		if ( ! $internal ) {
			$page = get_page_by_path( self::FALLBACK_PAGE );
			if ( $page && 'publish' === $page->post_status ) {
				$internal[] = array( 'url' => get_permalink( $page ), 'title' => 'latest football news on ' . get_bloginfo( 'name' ) );
			}
		}

		// Source links, filtered by the External links settings.
		$s        = KAW_Settings::all();
		$max      = empty( $s['ext_enabled'] ) ? 0 : (int) $s['ext_max'];
		$blocked  = KAW_Settings::lines( 'ext_block_domains' );
		$external = array();
		$seen     = array();
		foreach ( $story['items'] as $it ) {
			if ( count( $external ) >= $max ) {
				break;
			}
			if ( isset( $seen[ $it->source ] ) || ( ! empty( $s['ext_skip_video'] ) && self::is_video( $it->url ) ) ) {
				continue;
			}
			$url = self::clean_url( $it->url );
			if ( self::domain_blocked( $url, $blocked ) || ( ! empty( $s['ext_check_live'] ) && ! KAW_Extract::is_alive( $url ) ) ) {
				continue;
			}
			$seen[ $it->source ] = true;
			$external[]          = array( 'url' => $url, 'title' => $it->title, 'source' => $it->source );
		}

		return array( 'internal' => $internal, 'external' => $external );
	}

	/** Published posts whose titles share at least two meaningful words with the story. */
	private static function related_posts( array $tokens ) {
		global $wpdb;
		$recent = get_transient( 'kaw_recent_titles' );
		if ( ! is_array( $recent ) ) {
			$recent = $wpdb->get_results( "SELECT ID, post_title FROM {$wpdb->posts} WHERE post_type = 'post' AND post_status = 'publish' ORDER BY post_date DESC LIMIT 500", ARRAY_A );
			set_transient( 'kaw_recent_titles', $recent, HOUR_IN_SECONDS );
		}

		$scored = array();
		foreach ( $recent as $rank => $row ) {
			$shared = count( array_intersect( $tokens, KAW_Text::tokens( $row['post_title'] ) ) );
			if ( $shared >= 2 ) {
				// More shared words first; newer posts win ties.
				$scored[] = array( 'score' => $shared * 1000 - $rank, 'id' => (int) $row['ID'], 'title' => $row['post_title'] );
			}
		}
		usort( $scored, function ( $a, $b ) {
			return $b['score'] <=> $a['score'];
		} );

		$out = array();
		foreach ( array_slice( $scored, 0, self::MAX_RELATED ) as $p ) {
			$out[] = array( 'url' => get_permalink( $p['id'] ), 'title' => $p['title'] );
		}
		return $out;
	}

	/**
	 * Keep only links we supplied, normalize their attributes, and drop duplicates.
	 *
	 * @return array { html, used, missing }
	 */
	public static function enforce( $html, array $links ) {
		$allowed = array();
		foreach ( $links['internal'] as $l ) {
			$allowed[ self::key( $l['url'] ) ] = array( 'url' => $l['url'], 'external' => false );
		}
		foreach ( $links['external'] as $l ) {
			$allowed[ self::key( $l['url'] ) ] = array( 'url' => $l['url'], 'external' => true );
		}

		$used = array();
		$html = preg_replace_callback(
			'#<a\s[^>]*?href=(["\'])(.*?)\1[^>]*>(.*?)</a>#is',
			function ( $m ) use ( $allowed, &$used ) {
				$k = self::key( html_entity_decode( $m[2] ) );
				if ( ! isset( $allowed[ $k ] ) || isset( $used[ $k ] ) ) {
					return $m[3]; // Unknown or repeated link: keep the anchor text only.
				}
				$used[ $k ] = true;
				$a          = $allowed[ $k ];
				$attrs      = $a['external'] ? self::external_attrs() : '';
				return '<a href="' . esc_url( $a['url'] ) . '"' . $attrs . '>' . $m[3] . '</a>';
			},
			$html
		);

		$missing = array();
		foreach ( $allowed as $k => $a ) {
			if ( ! isset( $used[ $k ] ) ) {
				$missing[] = $a['url'];
			}
		}
		return array( 'html' => $html, 'used' => count( $used ), 'missing' => $missing );
	}

	/** target/rel attributes for source links, from the External links settings. */
	private static function external_attrs() {
		$s   = KAW_Settings::all();
		$rel = array();
		if ( 'nofollow' === $s['ext_rel'] ) {
			$rel[] = 'nofollow';
		}
		$attrs = '';
		if ( ! empty( $s['ext_new_tab'] ) ) {
			$attrs .= ' target="_blank"';
			$rel[]  = 'noopener';
			$rel[]  = 'noreferrer';
		}
		return $attrs . ( $rel ? ' rel="' . implode( ' ', $rel ) . '"' : '' );
	}

	/** True when the URL's host is a listed domain or one of its subdomains. */
	private static function domain_blocked( $url, array $domains ) {
		$host = strtolower( preg_replace( '/^www\./', '', (string) wp_parse_url( $url, PHP_URL_HOST ) ) );
		foreach ( $domains as $d ) {
			$d = strtolower( preg_replace( '#^(https?://)?(www\.)?#', '', rtrim( trim( $d ), '/' ) ) );
			if ( '' !== $d && ( $host === $d || substr( $host, -strlen( '.' . $d ) ) === '.' . $d ) ) {
				return true;
			}
		}
		return false;
	}

	/** Tracking query parameters stripped from source links. */
	const TRACKING = '/^(utm_|at_|ns_|ito$|ocid$|cmpid$|cmp$|xtor$|fbclid$|gclid$|mc_|ref_src$|src$|intcmp$|icid$|ex_cid$)/i';

	/** Decode entities and drop tracking parameters, keeping any meaningful query (e.g. ?id=123). */
	public static function clean_url( $url ) {
		$url = html_entity_decode( trim( (string) $url ), ENT_QUOTES, 'UTF-8' );
		$q   = strpos( $url, '?' );
		if ( false === $q ) {
			return $url;
		}
		$hash = '';
		if ( false !== ( $h = strpos( $url, '#' ) ) ) {
			$hash = substr( $url, $h );
			$url  = substr( $url, 0, $h );
		}
		$base = substr( $url, 0, $q );
		$keep = array();
		foreach ( explode( '&', substr( $url, $q + 1 ) ) as $pair ) {
			$name = rawurldecode( strtok( $pair, '=' ) );
			if ( '' !== $pair && ! preg_match( self::TRACKING, $name ) ) {
				$keep[] = $pair;
			}
		}
		return $base . ( $keep ? '?' . implode( '&', $keep ) : '' ) . $hash;
	}

	public static function is_video( $url ) {
		return (bool) preg_match( '#/videos?/#i', (string) $url );
	}

	private static function key( $url ) {
		$url = html_entity_decode( trim( $url ), ENT_QUOTES, 'UTF-8' );
		$p   = wp_parse_url( $url );
		if ( empty( $p['host'] ) ) {
			return strtolower( untrailingslashit( trim( $url ) ) );
		}
		return strtolower( preg_replace( '/^www\./', '', $p['host'] ) ) . untrailingslashit( $p['path'] ?? '' ) . ( isset( $p['query'] ) ? '?' . $p['query'] : '' );
	}
}
