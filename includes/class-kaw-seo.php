<?php
defined( 'ABSPATH' ) || exit;

/**
 * Rank Math helpers: keyword-based slugs and a server-side copy of Rank Math's
 * content tests, so the dashboard can show which ones a post passes without
 * opening the editor (Rank Math itself only scores in the browser).
 */
class KAW_SEO {

	const MAX_URL = 75; // Rank Math "URL length" test.

	// Rank Math density bands: <0.5 low, >2.5 high, 1-2.5 best. We aim inside these.
	const DENSITY_TARGET = 1.2;
	const DENSITY_MAX    = 2.2;

	/**
	 * Keyword density exactly as Rank Math's editor computes it: matches of ALL focus
	 * keywords (primary + related, one combined case-insensitive pattern, substring
	 * matching) divided by the word count.
	 *
	 * @return array { density, matches, words, per: [ keyword => count ] }
	 */
	public static function rm_density( $html, array $keywords ) {
		$text  = KAW_Text::normalize( $html );
		$words = $text ? count( explode( ' ', $text ) ) : 0;
		$kws   = array_values( array_filter( array_map( array( 'KAW_Text', 'normalize' ), $keywords ) ) );
		if ( ! $words || ! $kws ) {
			return array( 'density' => 0.0, 'matches' => 0, 'words' => $words, 'per' => array() );
		}
		$re = '/' . implode( '|', array_map( function ( $k ) {
			return preg_quote( $k, '/' );
		}, $kws ) ) . '/iu';
		preg_match_all( $re, $text, $m );
		$per = array_fill_keys( $kws, 0 );
		foreach ( $m[0] as $hit ) {
			$per[ mb_strtolower( $hit ) ] = ( $per[ mb_strtolower( $hit ) ] ?? 0 ) + 1;
		}
		return array( 'density' => round( count( $m[0] ) / $words * 100, 2 ), 'matches' => count( $m[0] ), 'words' => $words, 'per' => $per );
	}

	/** All keywords in a post's Rank Math field, primary first. */
	public static function all_keywords( $post_id ) {
		return array_values( array_filter( array_map( 'trim', explode( ',', strtolower( (string) get_post_meta( $post_id, 'rank_math_focus_keyword', true ) ) ) ) ) );
	}

	/** True when two keywords overlap (one contains the other), which double-counts in Rank Math. */
	public static function overlaps( $a, $b ) {
		$a = KAW_Text::normalize( $a );
		$b = KAW_Text::normalize( $b );
		return '' !== $a && '' !== $b && ( false !== strpos( $a, $b ) || false !== strpos( $b, $a ) );
	}

	/**
	 * Keep combined density at or below DENSITY_MAX by dropping related keywords from the
	 * Rank Math field (never touches the text): overlapping ones first, then the most frequent.
	 *
	 * @return array { before, after, dropped }
	 */
	public static function cap_density( $post_id ) {
		$html    = (string) get_post_field( 'post_content', $post_id );
		$all     = self::all_keywords( $post_id );
		$before  = self::rm_density( $html, $all )['density'];
		$dropped = array();
		if ( count( $all ) < 2 ) {
			return array( 'before' => $before, 'after' => $before, 'dropped' => $dropped );
		}
		$primary = array_shift( $all );
		// Related keywords that overlap the primary or each other always inflate the count.
		$kept = array();
		foreach ( $all as $k ) {
			$clash = self::overlaps( $k, $primary );
			foreach ( $kept as $o ) {
				$clash = $clash || self::overlaps( $k, $o );
			}
			if ( $clash ) {
				$dropped[] = $k;
			} else {
				$kept[] = $k;
			}
		}
		while ( $kept ) {
			$d = self::rm_density( $html, array_merge( array( $primary ), $kept ) );
			if ( $d['density'] <= self::DENSITY_MAX ) {
				break;
			}
			$counts = array();
			foreach ( $kept as $k ) {
				$counts[ $k ] = $d['per'][ KAW_Text::normalize( $k ) ] ?? 0;
			}
			arsort( $counts );
			$worst     = key( $counts );
			$dropped[] = $worst;
			$kept      = array_values( array_diff( $kept, array( $worst ) ) );
		}
		if ( $dropped ) {
			update_post_meta( $post_id, 'rank_math_focus_keyword', self::keyword_field( $primary, $kept ) );
		}
		$after = self::rm_density( $html, array_merge( array( $primary ), $kept ) )['density'];
		return array( 'before' => $before, 'after' => $after, 'dropped' => $dropped );
	}

	/** Slug built from the focus keyword, trimmed so the full URL stays within 75 characters. */
	public static function slug_for( $keyword, $fallback = '' ) {
		$slug = sanitize_title( $keyword ? $keyword : $fallback );
		// Non-Latin keywords (Arabic) become percent-encoded slugs: keep the whole keyword,
		// since cutting the encoded text would break letters and lose "keyword in URL".
		if ( false !== strpos( $slug, '%' ) ) {
			return $slug;
		}
		// home_url('/') + slug + trailing slash.
		$budget = self::MAX_URL - strlen( home_url( '/' ) ) - 1;
		if ( $budget >= 8 && strlen( $slug ) > $budget ) {
			$cut  = substr( $slug, 0, $budget );
			$pos  = strrpos( $cut, '-' );
			$slug = ( false !== $pos && $pos > 3 ) ? substr( $cut, 0, $pos ) : $cut;
		}
		return $slug;
	}

	/**
	 * Run the Rank Math tests the server can check.
	 *
	 * @return array { passed, total, tests: [ id => { ok, label, info } ] }
	 */
	public static function checks( $post_id ) {
		$post = get_post( $post_id );
		$kw   = strtolower( trim( explode( ',', (string) get_post_meta( $post_id, 'rank_math_focus_keyword', true ) )[0] ) );
		$seo  = (string) get_post_meta( $post_id, 'rank_math_title', true );
		$seo  = '' !== $seo ? $seo : $post->post_title;
		$desc = (string) get_post_meta( $post_id, 'rank_math_description', true );
		$html = (string) $post->post_content;
		$text = KAW_Text::normalize( $html );
		$nkw  = KAW_Text::normalize( $kw );
		$wc   = $text ? count( explode( ' ', $text ) ) : 0;
		$hits = $nkw ? substr_count( ' ' . $text . ' ', ' ' . $nkw . ' ' ) : 0;
		$rmd  = self::rm_density( $html, self::all_keywords( $post_id ) );
		$dens = $rmd['density'];

		// First 10% of the text (Rank Math checks the first 300 words for short posts).
		$words = $text ? explode( ' ', $text ) : array();
		$lead  = implode( ' ', array_slice( $words, 0, max( 300 > $wc ? 300 : 0, (int) ceil( $wc * 0.1 ) ) ) );

		$ntitle = KAW_Text::normalize( $seo );
		$tpos   = $nkw ? strpos( ' ' . $ntitle . ' ', ' ' . $nkw . ' ' ) : false;

		preg_match_all( '#<h[2-6][^>]*>(.*?)</h[2-6]>#is', $html, $hm );
		$in_sub = false;
		foreach ( $hm[1] as $h ) {
			if ( $nkw && false !== strpos( ' ' . KAW_Text::normalize( $h ) . ' ', ' ' . $nkw . ' ' ) ) {
				$in_sub = true;
			}
		}

		$alts  = array();
		$thumb = get_post_thumbnail_id( $post_id );
		if ( $thumb ) {
			$alts[] = (string) get_post_meta( $thumb, '_wp_attachment_image_alt', true );
		}
		preg_match_all( '#<img[^>]*alt=(["\'])(.*?)\1#is', $html, $am );
		$alts   = array_merge( $alts, $am[2] );
		$in_alt = false;
		foreach ( $alts as $a ) {
			if ( $nkw && false !== strpos( ' ' . KAW_Text::normalize( $a ) . ' ', ' ' . $nkw . ' ' ) ) {
				$in_alt = true;
			}
		}
		$media = ( $thumb ? 1 : 0 ) + count( $am[2] ) + preg_match_all( '#<(iframe|video)\b#i', $html );

		$home  = wp_parse_url( home_url(), PHP_URL_HOST );
		$int   = 0;
		$ext   = 0;
		$extdf = 0;
		preg_match_all( '#<a\s[^>]*href=(["\'])(.*?)\1[^>]*>#is', $html, $lm, PREG_SET_ORDER );
		foreach ( $lm as $l ) {
			$host = wp_parse_url( html_entity_decode( $l[2] ), PHP_URL_HOST );
			if ( ! $host || $host === $home ) {
				$int++;
			} else {
				$ext++;
				if ( ! preg_match( '/rel=(["\'])[^"\']*nofollow/i', $l[0] ) ) {
					$extdf++;
				}
			}
		}

		$long = 0;
		preg_match_all( '#<p[^>]*>(.*?)</p>#is', $html, $pm );
		foreach ( $pm[1] as $p ) {
			if ( KAW_Text::word_count( $p ) > 120 ) {
				$long++;
			}
		}

		$slug = $post->post_name ? $post->post_name : sanitize_title( $post->post_title );
		$url  = home_url( '/' . $slug . '/' );

		$t = array(
			'keywordInTitle'          => array( false !== $tpos, 'Focus keyword in SEO title' ),
			'titleStartWithKeyword'   => array( false !== $tpos && $tpos <= strlen( $ntitle ) / 2, 'Keyword in first half of SEO title' ),
			'keywordInMetaDescription' => array( $nkw && false !== strpos( ' ' . KAW_Text::normalize( $desc ) . ' ', ' ' . $nkw . ' ' ), 'Focus keyword in meta description' ),
			'keywordInPermalink'      => array( $kw && false !== strpos( $slug, sanitize_title( $kw ) ), 'Focus keyword in URL' ),
			'keywordIn10Percent'      => array( $nkw && false !== strpos( ' ' . $lead . ' ', ' ' . $nkw . ' ' ), 'Focus keyword at the start of the content' ),
			'keywordInContent'        => array( $hits > 0, 'Focus keyword in content' ),
			'lengthContent'           => array( $wc >= 600, 'Content length 600+ words', $wc . ' words' ),
			'keywordInSubheadings'    => array( $in_sub, 'Focus keyword in a subheading' ),
			'keywordInImageAlt'       => array( $in_alt, 'Focus keyword in image alt text' ),
			'keywordDensity'          => array( $dens >= 1 && $dens <= 2.5, 'Keyword density 1-2.5% (all keywords, as Rank Math counts)', $dens . '% (' . $rmd['matches'] . ' matches)' ),
			// Counted as people read it (Arabic letters, not their %xx encoding).
			'lengthPermalink'         => array( mb_strlen( rawurldecode( $url ) ) <= self::MAX_URL, 'URL 75 characters or less', mb_strlen( rawurldecode( $url ) ) . ' characters' ),
			'linksHasExternals'       => array( $ext > 0, 'Links to external sources' ),
			'linksNotAllExternals'    => array( $extdf > 0, 'At least one followed external link' ),
			'linksHasInternal'        => array( $int > 0, 'Internal links' ),
			'keywordNotUsed'          => array( $kw && ! self::keyword_used_elsewhere( $kw, $post_id ), 'Focus keyword not used before' ),
			'titleHasNumber'          => array( (bool) preg_match( '/\d/', $seo ), 'Number in SEO title' ),
			'titleHasPowerWords'      => array( '' !== ( $pw = self::title_power_word( $seo ) ), 'Power word in SEO title', $pw ),
			'contentHasShortParagraphs' => array( 0 === $long, 'Short paragraphs' ),
			'contentHasAssets'        => array( $media > 0, 'Images or videos', $media . ' (4 for full marks)' ),
			'relatedKeywords'         => self::related_check( $post_id, $text ),
		);

		$tests  = array();
		$passed = 0;
		foreach ( $t as $id => $row ) {
			$ok            = (bool) $row[0];
			$passed       += $ok ? 1 : 0;
			$tests[ $id ] = array( 'ok' => $ok, 'label' => $row[1], 'info' => $row[2] ?? '' );
		}
		return array( 'passed' => $passed, 'total' => count( $tests ), 'tests' => $tests, 'keyword' => $kw );
	}

	/**
	 * Rank Math's focus keyword field: the primary keyword first, then up to four
	 * related (secondary) keywords, comma-separated, lowercase, without duplicates.
	 */
	public static function keyword_field( $primary, array $related ) {
		$clean = function ( $k ) {
			return trim( preg_replace( '/\s+/', ' ', str_replace( ',', ' ', strtolower( sanitize_text_field( (string) $k ) ) ) ) );
		};
		$out = array();
		foreach ( array_merge( array( $primary ), $related ) as $k ) {
			$k = $clean( $k );
			if ( '' !== $k && ! in_array( $k, $out, true ) ) {
				$out[] = $k;
			}
		}
		return implode( ', ', array_slice( $out, 0, 5 ) );
	}

	/** Related keywords from a post's Rank Math field (everything after the first). */
	public static function related_keywords( $post_id ) {
		$all = array_filter( array_map( 'trim', explode( ',', strtolower( (string) get_post_meta( $post_id, 'rank_math_focus_keyword', true ) ) ) ) );
		return array_values( array_slice( $all, 1 ) );
	}

	/** Football-friendly power words offered to the AI; only those on Rank Math's list are used. */
	const POWER_CANDIDATES = array( 'stunning', 'huge', 'brilliant', 'incredible', 'massive', 'thrilling', 'sensational', 'remarkable', 'dramatic', 'shocking', 'crushing', 'epic', 'magnificent', 'spectacular', 'emotional', 'heartbreaking', 'devastating', 'superb', 'bold', 'dominant', 'unstoppable', 'historic', 'crucial', 'vital', 'surprising', 'controversial', 'explosive', 'major', 'big', 'blow', 'boost', 'shock', 'triumph', 'nightmare' );

	/** Rank Math's own power word list for the site language (same source and filter as its editor). */
	public static function power_words() {
		static $words = null;
		if ( null !== $words ) {
			return $words;
		}
		$dir  = WP_PLUGIN_DIR . '/seo-by-rank-math/assets/vendor/powerwords/';
		$lang = substr( get_locale(), 0, 2 );
		$file = file_exists( $dir . $lang . '.php' ) ? $dir . $lang . '.php' : $dir . 'en.php';
		$list = file_exists( $file ) ? (array) include $file : array();
		$words = (array) apply_filters( 'rank_math/metabox/power_words', array_map( 'strtolower', $list ), $lang );
		return $words;
	}

	/** Candidates that Rank Math actually counts, for the prompt. */
	public static function usable_power_words() {
		if ( KAW_Lang::is_ar() ) {
			// Our Arabic list, which KAW_Lang also adds to Rank Math's own list.
			return array_values( array_intersect( KAW_Lang::ar_power_words(), self::power_words() ) ?: KAW_Lang::ar_power_words() );
		}
		$list = self::power_words();
		if ( ! $list ) {
			return self::POWER_CANDIDATES;
		}
		return array_values( array_intersect( self::POWER_CANDIDATES, $list ) );
	}

	/** Same rule as Rank Math's editor: a title word equals, or starts with, a power word. */
	public static function title_power_word( $title ) {
		$list = array_filter( self::power_words(), function ( $w ) {
			return false === strpos( $w, ' ' );
		} );
		foreach ( preg_split( '/\s+/', strtolower( (string) $title ) ) as $word ) {
			$word = preg_replace( '/^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/u', '', $word );
			if ( '' === $word ) {
				continue;
			}
			foreach ( $list as $p ) {
				if ( $word === $p || 0 === strpos( $word, $p ) ) {
					return $p;
				}
			}
		}
		return '';
	}

	/**
	 * Raise keyword density toward 1% for two-word name keywords by expanding standalone
	 * surname mentions ("James scored") to the full keyword ("Lauren James scored").
	 * At most one change per paragraph; links and headings are never touched.
	 */
	public static function boost_density( $html, $kw, array $related = array() ) {
		$parts = preg_split( '/\s+/', trim( $kw ) );
		if ( 2 !== count( $parts ) ) {
			return $html;
		}
		// Count every keyword the way Rank Math does, and stop at the target.
		$d      = self::rm_density( $html, array_merge( array( $kw ), $related ) );
		$needed = (int) floor( $d['words'] * self::DENSITY_TARGET / 100 ) - $d['matches'];
		if ( $needed <= 0 ) {
			return $html;
		}

		// Surname with an optional capitalised word in front: if one is there (the first
		// name, or another person such as "Reece James"), the mention is left alone.
		$re    = '/(\p{Lu}[\p{L}\'’.-]*\s)?(?<![\p{L}\'’-])' . preg_quote( ucfirst( $parts[1] ), '/' ) . '(?![\p{L}-])/u';
		$full  = ucwords( $kw );
		$count = 0;

		return preg_replace_callback(
			'#<p\b[^>]*>.*?</p>#is',
			function ( $pm ) use ( $re, $full, $needed, &$count ) {
				if ( $count >= $needed || false !== stripos( wp_strip_all_tags( $pm[0] ), $full ) ) {
					return $pm[0];
				}
				// Split out anchors so link text is left alone.
				$chunks = preg_split( '#(<a\b[^>]*>.*?</a>)#is', $pm[0], -1, PREG_SPLIT_DELIM_CAPTURE );
				foreach ( $chunks as $i => $chunk ) {
					if ( 0 === stripos( $chunk, '<a' ) ) {
						continue;
					}
					$done          = false;
					$chunks[ $i ] = preg_replace_callback( $re, function ( $m ) use ( $full, &$done ) {
						if ( $done || '' !== ( $m[1] ?? '' ) ) {
							return $m[0];
						}
						$done = true;
						return $full;
					}, $chunk );
					if ( $done ) {
						$count++;
						break;
					}
				}
				return implode( '', $chunks );
			},
			$html
		);
	}

	/**
	 * For posts saved with only a primary keyword: add up to four of the post's own
	 * tags that appear verbatim in the article as related keywords. No AI call.
	 *
	 * @return string[] Related keywords now stored.
	 */
	public static function backfill_related( $post_id ) {
		$have = self::related_keywords( $post_id );
		if ( $have ) {
			return $have;
		}
		$primary = strtolower( trim( explode( ',', (string) get_post_meta( $post_id, 'rank_math_focus_keyword', true ) )[0] ) );
		if ( '' === $primary ) {
			return array();
		}
		$text = KAW_Text::normalize( get_post_field( 'post_content', $post_id ) );
		$hits = array();
		foreach ( wp_get_post_tags( $post_id, array( 'fields' => 'names' ) ) as $tag ) {
			$nt = KAW_Text::normalize( $tag );
			if ( '' === $nt || $nt === KAW_Text::normalize( $primary ) ) {
				continue;
			}
			$count = substr_count( ' ' . $text . ' ', ' ' . $nt . ' ' );
			if ( $count > 0 ) {
				$hits[ strtolower( $tag ) ] = $count;
			}
		}
		asort( $hits ); // Least-used tags first, so related keywords don't inflate density.
		$related = array();
		$html    = (string) get_post_field( 'post_content', $post_id );
		foreach ( array_keys( $hits ) as $tag ) {
			if ( count( $related ) >= 4 || self::overlaps( $tag, $primary ) ) {
				continue;
			}
			foreach ( $related as $r ) {
				if ( self::overlaps( $tag, $r ) ) {
					continue 2;
				}
			}
			if ( self::rm_density( $html, array_merge( array( $primary ), $related, array( $tag ) ) )['density'] > self::DENSITY_MAX ) {
				continue;
			}
			$related[] = $tag;
		}
		if ( $related ) {
			update_post_meta( $post_id, 'rank_math_focus_keyword', self::keyword_field( $primary, $related ) );
		}
		return self::related_keywords( $post_id );
	}

	/** Related keywords present in the content (Rank Math secondary keywords). */
	private static function related_check( $post_id, $text ) {
		$rel  = self::related_keywords( $post_id );
		$used = 0;
		foreach ( $rel as $k ) {
			$nk = KAW_Text::normalize( $k );
			if ( '' !== $nk && false !== strpos( ' ' . $text . ' ', ' ' . $nk . ' ' ) ) {
				$used++;
			}
		}
		return array( $rel && $used === count( $rel ), 'Related keywords used in content', $rel ? $used . '/' . count( $rel ) . ': ' . implode( ', ', $rel ) : 'none set' );
	}

	private static function keyword_used_elsewhere( $kw, $post_id ) {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare(
			"SELECT m.post_id FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id
			 WHERE m.meta_key = 'rank_math_focus_keyword' AND p.ID <> %d AND p.post_type = 'post' AND p.post_status IN ('publish','future','draft','pending')
			 AND ( LOWER(m.meta_value) = %s OR LOWER(m.meta_value) LIKE %s ) LIMIT 1",
			$post_id,
			$kw,
			$wpdb->esc_like( $kw ) . ',%'
		) );
	}
}
