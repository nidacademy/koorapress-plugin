<?php
defined( 'ABSPATH' ) || exit;

/**
 * Text helpers for matching stories and checking overlap with sources.
 */
class KAW_Text {

	private static $stop = array(
		'the', 'and', 'for', 'with', 'from', 'that', 'this', 'are', 'was', 'were', 'has', 'have', 'had', 'his', 'her',
		'its', 'their', 'they', 'after', 'before', 'over', 'into', 'out', 'not', 'but', 'will', 'can', 'could', 'would',
		'says', 'said', 'say', 'new', 'how', 'why', 'what', 'who', 'when', 'where', 'all', 'more', 'than', 'one', 'two',
		'about', 'just', 'been', 'being', 'also', 'amid', 'vs', 'v', 'football', 'soccer', 'live', 'news', 'report',
		// Generic match-report words that make unrelated headlines look alike.
		'scores', 'scored', 'score', 'twice', 'double', 'win', 'wins', 'won', 'beat', 'beats', 'draw', 'held', 'home', 'away',
		'chance', 'top', 'record', 'defeat', 'defeats', 'victory', 'first', 'season', 'star', 'boss', 'players', 'player',
		'league', 'premier', 'super', 'women', 'womens', 'sunday', 'saturday', 'monday', 'gossip', 'papers', 'transfer',
		'rumors', 'rumours', 'highlights', 'takeaways', 'roundup', 'week', 'game', 'games', 'match', 'goal', 'goals', 'day',
		'back', 'big', 'end', 'get', 'gets', 'set', 'take', 'time', 'year', 'still', 'make', 'way', 'ahead', 'could', 'keen',
	);

	/** Common Arabic words that make unrelated titles look alike. */
	private static $stop_ar = array(
		'في', 'من', 'على', 'إلى', 'الى', 'عن', 'مع', 'بعد', 'قبل', 'أمام', 'امام', 'ضد', 'بين', 'هذا', 'هذه', 'التي', 'الذي',
		'بعد', 'خلال', 'حول', 'عند', 'منذ', 'كان', 'كانت', 'يكون', 'تكون', 'أن', 'إن', 'لم', 'لن', 'قد', 'ما', 'لا', 'كل',
		'رسميا', 'عاجل', 'مباراة', 'المباراة', 'فوز', 'خسارة', 'تعادل', 'الدوري', 'كأس', 'الموسم', 'هدف', 'أهداف',
	);

	/**
	 * Lowercase words separated by single spaces. Letters of any script are kept
	 * (Arabic included); Arabic diacritics and the tatweel are removed.
	 */
	public static function normalize( $text ) {
		$text = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES, 'UTF-8' );
		$text = remove_accents( mb_strtolower( $text ) );
		$text = preg_replace( '/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $text );
		return trim( preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $text ) );
	}

	/** Distinct meaningful tokens of a title. */
	public static function tokens( $text ) {
		$words = explode( ' ', self::normalize( $text ) );
		$out   = array();
		foreach ( $words as $w ) {
			if ( mb_strlen( $w ) > 2 && ! in_array( $w, self::$stop, true ) && ! in_array( $w, self::$stop_ar, true ) ) {
				$out[ $w ] = true;
			}
		}
		return array_keys( $out );
	}

	public static function jaccard( array $a, array $b ) {
		if ( ! $a || ! $b ) {
			return 0.0;
		}
		$inter = count( array_intersect( $a, $b ) );
		$union = count( array_unique( array_merge( $a, $b ) ) );
		return $union ? $inter / $union : 0.0;
	}

	/** Share of the article's 8-word shingles that also appear in the sources. */
	public static function overlap_ratio( $article, $sources_text, $n = 8 ) {
		$a = self::shingles( $article, $n );
		if ( ! $a ) {
			return 0.0;
		}
		$s   = array_flip( self::shingles( $sources_text, $n ) );
		$hit = 0;
		foreach ( $a as $sh ) {
			if ( isset( $s[ $sh ] ) ) {
				$hit++;
			}
		}
		return $hit / count( $a );
	}

	/**
	 * Paragraphs of the article that copy the sources: their text and how much of each is copied.
	 *
	 * @return array[] { html, text, ratio } most copied first.
	 */
	public static function copied_paragraphs( $html, $sources_text, $min = 0.2, $n = 8 ) {
		$src = array_flip( self::shingles( $sources_text, $n ) );
		$out = array();
		preg_match_all( '#<p\b[^>]*>.*?</p>#is', (string) $html, $m );
		foreach ( $m[0] as $p ) {
			$sh = self::shingles( $p, $n );
			if ( ! $sh ) {
				continue;
			}
			$hit = 0;
			foreach ( $sh as $s ) {
				$hit += isset( $src[ $s ] ) ? 1 : 0;
			}
			$ratio = $hit / count( $sh );
			if ( $ratio >= $min ) {
				$out[] = array( 'html' => $p, 'text' => trim( wp_strip_all_tags( $p ) ), 'ratio' => round( $ratio, 2 ) );
			}
		}
		usort( $out, function ( $a, $b ) {
			return $b['ratio'] <=> $a['ratio'];
		} );
		return $out;
	}

	/**
	 * Remove paragraphs (and list items, quotes) that repeat earlier text of the same article,
	 * then any heading left with nothing under it. A block is a repeat when at least $min of
	 * its 5-word runs already appeared above; blocks under 5 words only when identical.
	 *
	 * @return array { html, removed } removed = number of blocks dropped.
	 */
	public static function dedupe_blocks( $html, $min = 0.8 ) {
		$seen    = array();
		$short   = array();
		$removed = 0;
		$html    = preg_replace_callback(
			'#<(p|li|blockquote)\b[^>]*>.*?</\1>#is',
			function ( $m ) use ( &$seen, &$short, &$removed, $min ) {
				$norm = self::normalize( $m[0] );
				if ( '' === $norm ) {
					return $m[0];
				}
				$sh = self::shingles( $m[0], 5 );
				if ( ! $sh ) {
					if ( isset( $short[ $norm ] ) ) {
						$removed++;
						return '';
					}
					$short[ $norm ] = true;
					return $m[0];
				}
				$hit = 0;
				foreach ( $sh as $s ) {
					$hit += isset( $seen[ $s ] ) ? 1 : 0;
				}
				if ( $hit / count( $sh ) >= $min ) {
					$removed++;
					return '';
				}
				foreach ( $sh as $s ) {
					$seen[ $s ] = true;
				}
				return $m[0];
			},
			(string) $html
		);
		if ( $removed ) {
			$html = preg_replace( '#<(ul|ol)\b[^>]*>\s*</\1>#i', '', $html );
			// A heading followed only by another heading of the same or higher level (or the end) is empty.
			// (?!</hN>) keeps each match inside one heading.
			$html = preg_replace( '#<h3\b[^>]*>(?:(?!</h3>).)*</h3>\s*(?=<h[23]\b|$)#is', '', $html );
			$html = preg_replace( '#<h2\b[^>]*>(?:(?!</h2>).)*</h2>\s*(?=<h2\b|$)#is', '', $html );
			$html = preg_replace( "/\n{3,}/", "\n\n", trim( $html ) );
		}
		return array( 'html' => $html, 'removed' => $removed );
	}

	private static function shingles( $text, $n ) {
		$w   = explode( ' ', self::normalize( $text ) );
		$out = array();
		for ( $i = 0, $c = count( $w ) - $n; $i <= $c; $i++ ) {
			$out[] = implode( ' ', array_slice( $w, $i, $n ) );
		}
		return array_values( array_unique( $out ) );
	}

	public static function contains_any( $text, array $needles ) {
		$hay = ' ' . self::normalize( $text ) . ' ';
		foreach ( $needles as $n ) {
			$n = self::normalize( $n );
			if ( '' !== $n && false !== strpos( $hay, ' ' . $n . ' ' ) ) {
				return $n;
			}
		}
		return false;
	}

	/** Words of any script (str_word_count only knows Latin letters and counts Arabic as 0). */
	public static function word_count( $html ) {
		$text = html_entity_decode( wp_strip_all_tags( (string) $html ), ENT_QUOTES, 'UTF-8' );
		return (int) preg_match_all( '/[\p{L}\p{N}][\p{L}\p{N}\p{M}\'’-]*/u', $text );
	}
}
