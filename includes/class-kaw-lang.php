<?php
defined( 'ABSPATH' ) || exit;

/**
 * Article language (English or Arabic) and the Arabic helpers that go with it:
 * Rank Math power words, and letter shaping so GD can draw Arabic headlines.
 */
class KAW_Lang {

	/** 'ar' or 'en'. "Auto" follows the site language (Settings → General). */
	/** Language forced for the article being written (Generate screen); '' = use the setting. */
	public static $force = '';

	public static function code() {
		$set = self::$force ? self::$force : (string) KAW_Settings::get( 'language' );
		if ( 'ar' === $set || 'en' === $set ) {
			return $set;
		}
		return 0 === strpos( get_locale(), 'ar' ) ? 'ar' : 'en';
	}

	public static function is_ar() {
		return 'ar' === self::code();
	}

	public static function has_arabic( $text ) {
		return (bool) preg_match( '/[\x{0600}-\x{06FF}\x{FB50}-\x{FDFF}\x{FE70}-\x{FEFF}]/u', (string) $text );
	}

	/* ---------- Rank Math power words ---------- */

	/**
	 * Arabic power words for SEO titles. Rank Math ships no Arabic list, so these are
	 * added through its own `rank_math/metabox/power_words` filter, which its editor also uses.
	 * Rank Math counts a title word that equals or starts with a power word, so the
	 * definite form ("الحاسم") is listed too.
	 */
	public static function ar_power_words() {
		$base = array( 'رسميا', 'رسمياً', 'عاجل', 'حصري', 'حصريا', 'مفاجأة', 'صدمة', 'ضربة', 'انتصار', 'فوز', 'ريمونتادا', 'ثلاثية', 'سقوط', 'أزمة', 'كارثة', 'إنجاز' );
		$adj  = array( 'مذهل', 'تاريخي', 'صادم', 'حاسم', 'قياسي', 'مثير', 'كبير', 'ضخم', 'قوي', 'ساحق', 'قاتل', 'أسطوري', 'مدوي', 'مفاجئ', 'رائع', 'خطير', 'مؤلم', 'ناري', 'جنوني' );
		$out  = $base;
		foreach ( $adj as $w ) {
			$out[] = $w;
			$out[] = 'ال' . $w;
		}
		return array_values( array_unique( $out ) );
	}

	/** Adds the Arabic list to Rank Math's power words when the site language is Arabic. */
	public static function rank_math_power_words( $words, $lang = '' ) {
		if ( 'ar' === substr( (string) $lang, 0, 2 ) || self::is_ar() ) {
			return array_values( array_unique( array_merge( (array) $words, self::ar_power_words() ) ) );
		}
		return $words;
	}

	/* ---------- Arabic shaping for GD (no HarfBuzz on most hosts) ---------- */

	/** Letter => [isolated, final, initial, medial]; null when the letter does not join the next one. */
	private static $forms = array(
		0x0621 => array( 0xFE80, null, null, null ),
		0x0622 => array( 0xFE81, 0xFE82, null, null ),
		0x0623 => array( 0xFE83, 0xFE84, null, null ),
		0x0624 => array( 0xFE85, 0xFE86, null, null ),
		0x0625 => array( 0xFE87, 0xFE88, null, null ),
		0x0626 => array( 0xFE89, 0xFE8A, 0xFE8B, 0xFE8C ),
		0x0627 => array( 0xFE8D, 0xFE8E, null, null ),
		0x0628 => array( 0xFE8F, 0xFE90, 0xFE91, 0xFE92 ),
		0x0629 => array( 0xFE93, 0xFE94, null, null ),
		0x062A => array( 0xFE95, 0xFE96, 0xFE97, 0xFE98 ),
		0x062B => array( 0xFE99, 0xFE9A, 0xFE9B, 0xFE9C ),
		0x062C => array( 0xFE9D, 0xFE9E, 0xFE9F, 0xFEA0 ),
		0x062D => array( 0xFEA1, 0xFEA2, 0xFEA3, 0xFEA4 ),
		0x062E => array( 0xFEA5, 0xFEA6, 0xFEA7, 0xFEA8 ),
		0x062F => array( 0xFEA9, 0xFEAA, null, null ),
		0x0630 => array( 0xFEAB, 0xFEAC, null, null ),
		0x0631 => array( 0xFEAD, 0xFEAE, null, null ),
		0x0632 => array( 0xFEAF, 0xFEB0, null, null ),
		0x0633 => array( 0xFEB1, 0xFEB2, 0xFEB3, 0xFEB4 ),
		0x0634 => array( 0xFEB5, 0xFEB6, 0xFEB7, 0xFEB8 ),
		0x0635 => array( 0xFEB9, 0xFEBA, 0xFEBB, 0xFEBC ),
		0x0636 => array( 0xFEBD, 0xFEBE, 0xFEBF, 0xFEC0 ),
		0x0637 => array( 0xFEC1, 0xFEC2, 0xFEC3, 0xFEC4 ),
		0x0638 => array( 0xFEC5, 0xFEC6, 0xFEC7, 0xFEC8 ),
		0x0639 => array( 0xFEC9, 0xFECA, 0xFECB, 0xFECC ),
		0x063A => array( 0xFECD, 0xFECE, 0xFECF, 0xFED0 ),
		0x0641 => array( 0xFED1, 0xFED2, 0xFED3, 0xFED4 ),
		0x0642 => array( 0xFED5, 0xFED6, 0xFED7, 0xFED8 ),
		0x0643 => array( 0xFED9, 0xFEDA, 0xFEDB, 0xFEDC ),
		0x0644 => array( 0xFEDD, 0xFEDE, 0xFEDF, 0xFEE0 ),
		0x0645 => array( 0xFEE1, 0xFEE2, 0xFEE3, 0xFEE4 ),
		0x0646 => array( 0xFEE5, 0xFEE6, 0xFEE7, 0xFEE8 ),
		0x0647 => array( 0xFEE9, 0xFEEA, 0xFEEB, 0xFEEC ),
		0x0648 => array( 0xFEED, 0xFEEE, null, null ),
		0x0649 => array( 0xFEEF, 0xFEF0, null, null ),
		0x064A => array( 0xFEF1, 0xFEF2, 0xFEF3, 0xFEF4 ),
	);

	/** Lam + alef ligatures: alef => [isolated, final]. */
	private static $lam_alef = array(
		0x0622 => array( 0xFEF5, 0xFEF6 ),
		0x0623 => array( 0xFEF7, 0xFEF8 ),
		0x0625 => array( 0xFEF9, 0xFEFA ),
		0x0627 => array( 0xFEFB, 0xFEFC ),
	);

	const TATWEEL = 0x0640;

	private static function joins_next( $cp ) {
		return self::TATWEEL === $cp || ( isset( self::$forms[ $cp ] ) && null !== self::$forms[ $cp ][2] );
	}

	private static function is_letter( $cp ) {
		return self::TATWEEL === $cp || isset( self::$forms[ $cp ] );
	}

	/** Contextual letter forms, still in logical (reading) order. */
	public static function shape( $text ) {
		// Harakat and other combining marks are dropped: GD cannot position them.
		$text = preg_replace( '/[\x{064B}-\x{065F}\x{0670}\x{06D6}-\x{06ED}]/u', '', (string) $text );
		$cps  = self::codepoints( $text );
		$out  = array();
		$n    = count( $cps );
		for ( $i = 0; $i < $n; $i++ ) {
			$cp = $cps[ $i ];
			if ( ! isset( self::$forms[ $cp ] ) ) {
				$out[] = $cp;
				continue;
			}
			$prev_joins = $i > 0 && self::joins_next( $cps[ $i - 1 ] );
			$next       = $i + 1 < $n ? $cps[ $i + 1 ] : 0;

			if ( 0x0644 === $cp && isset( self::$lam_alef[ $next ] ) ) {
				$out[] = self::$lam_alef[ $next ][ $prev_joins ? 1 : 0 ];
				$i++;
				continue;
			}
			$f          = self::$forms[ $cp ];
			$next_joins = null !== $f[2] && self::is_letter( $next );
			if ( $prev_joins && $next_joins ) {
				$out[] = $f[3];
			} elseif ( $prev_joins ) {
				$out[] = $f[1];
			} elseif ( $next_joins ) {
				$out[] = $f[2];
			} else {
				$out[] = $f[0];
			}
		}
		return self::from_codepoints( $out );
	}

	/**
	 * One word ready for GD: shaped, and reversed when it is Arabic so it reads right to left.
	 * Runs of digits and Latin letters inside it keep their own order (e.g. "2-1", "VAR").
	 */
	public static function visual_word( $word ) {
		if ( ! self::has_arabic( $word ) ) {
			return $word;
		}
		$chars = self::codepoints( self::shape( $word ) );
		$runs  = array();
		$ltr   = array();
		foreach ( $chars as $cp ) {
			if ( ( $cp >= 0x30 && $cp <= 0x39 ) || ( $cp >= 0x41 && $cp <= 0x5A ) || ( $cp >= 0x61 && $cp <= 0x7A ) ) {
				$ltr[] = $cp;
				continue;
			}
			if ( $ltr ) {
				$runs[] = $ltr;
				$ltr    = array();
			}
			$runs[] = array( self::mirror( $cp ) );
		}
		if ( $ltr ) {
			$runs[] = $ltr;
		}
		$flat = array();
		foreach ( array_reverse( $runs ) as $r ) {
			$flat = array_merge( $flat, $r );
		}
		return self::from_codepoints( $flat );
	}

	/** Brackets swap sides in right-to-left text. */
	private static function mirror( $cp ) {
		$pairs = array( 0x28 => 0x29, 0x29 => 0x28, 0x5B => 0x5D, 0x5D => 0x5B, 0xAB => 0xBB, 0xBB => 0xAB );
		return $pairs[ $cp ] ?? $cp;
	}

	private static function codepoints( $s ) {
		$out = array();
		foreach ( preg_split( '//u', (string) $s, -1, PREG_SPLIT_NO_EMPTY ) as $ch ) {
			$out[] = mb_ord( $ch, 'UTF-8' );
		}
		return $out;
	}

	private static function from_codepoints( array $cps ) {
		$s = '';
		foreach ( $cps as $cp ) {
			$s .= mb_chr( $cp, 'UTF-8' );
		}
		return $s;
	}
}
