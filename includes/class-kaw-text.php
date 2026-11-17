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

	public static function normalize( $text ) {
		$text = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES, 'UTF-8' );
		$text = remove_accents( mb_strtolower( $text ) );
		return trim( preg_replace( '/[^a-z0-9]+/', ' ', $text ) );
	}

	/** Distinct meaningful tokens of a title. */
	public static function tokens( $text ) {
		$words = explode( ' ', self::normalize( $text ) );
		$out   = array();
		foreach ( $words as $w ) {
			if ( strlen( $w ) > 2 && ! in_array( $w, self::$stop, true ) ) {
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

	public static function word_count( $html ) {
		return str_word_count( wp_strip_all_tags( (string) $html ) );
	}
}
