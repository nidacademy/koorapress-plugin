<?php
defined( 'ABSPATH' ) || exit;

/**
 * What the plugin knows about the site it writes for: the Arabic names it already
 * uses (glossary), and its league, team and section pages (internal links).
 * Works with the KooraPress Theme / KooraPress Core (ka_competition and ka_team post types)
 * and falls back to plain pages on any other theme. Every list can be changed with a filter.
 */
class KAW_Site {

	/**
	 * English aliases for league pages, found by a phrase in the league's Arabic name.
	 * Checked in order; the first phrase found in the name wins.
	 */
	private static $competition_aliases = array(
		'كأس العالم للأندية' => array( 'club world cup' ),
		'تصفيات كأس العالم'  => array( 'world cup qualifier', 'world cup qualifiers', 'world cup qualifying' ),
		'كأس العالم'         => array( 'world cup' ),
		'أبطال أوروبا'       => array( 'champions league', 'ucl' ),
		'الدوري الأوروبي'    => array( 'europa league' ),
		'المؤتمر الأوروبي'   => array( 'conference league' ),
		'أبطال إفريقيا'      => array( 'caf champions league' ),
		'أبطال آسيا'         => array( 'afc champions league', 'asian champions league' ),
		'أمم أوروبا'         => array( 'european championship', 'euro 2028' ),
		'أمم إفريقيا'        => array( 'africa cup of nations', 'afcon' ),
		'كأس آسيا'           => array( 'asian cup' ),
		'كوبا أمريكا'        => array( 'copa america' ),
		'الإنجليزي'          => array( 'premier league' ),
		'الإسباني'           => array( 'la liga', 'laliga' ),
		'الإيطالي'           => array( 'serie a' ),
		'الألماني'           => array( 'bundesliga' ),
		'الفرنسي'            => array( 'ligue 1' ),
		'السعودي'            => array( 'saudi pro league', 'saudi professional league', 'roshn' ),
		'المصري'             => array( 'egyptian premier league' ),
		'المغربي'            => array( 'botola' ),
	);

	/** Short widget names expanded to what English news reports write. */
	private static $team_aliases = array(
		'man city'         => array( 'manchester city' ),
		'man utd'          => array( 'manchester united', 'man united' ),
		'man united'       => array( 'manchester united' ),
		'paris st germain' => array( 'paris saint-germain', 'psg' ),
		'bayern munich'    => array( 'bayern' ),
		'al ahly sc'       => array( 'al ahly' ),
		'tottenham'        => array( 'tottenham hotspur', 'spurs' ),
		'atletico madrid'  => array( 'atletico' ),
		'inter'            => array( 'inter milan' ),
	);

	/** Section pages, tried slug by slug (English, then the Kora Arabs Arabic slugs). */
	private static $sections = array(
		'standings' => array( 'keywords' => array( 'table', 'standings', 'points clear', 'title race', 'relegation', 'top four' ), 'slugs' => array( 'standings', 'جدول-الترتيب' ) ),
		'fixtures'  => array( 'keywords' => array( 'fixtures', 'kick-off', 'kick off', 'results' ), 'slugs' => array( 'fixtures', 'مباريات-اليوم' ) ),
		'leagues'   => array( 'keywords' => array( 'league', 'cup' ), 'slugs' => array( 'leagues', 'قائمة-الدوريات' ) ),
	);

	/* ---------- Glossary ---------- */

	/**
	 * English => Arabic names the site already uses that appear in this story, so the
	 * article spells clubs, players and competitions the same way as the rest of the site.
	 *
	 * @return array<string,string>
	 */
	public static function glossary( array $story ) {
		$text = '';
		foreach ( $story['items'] as $it ) {
			$text .= ' ' . $it->title . ' ' . $it->summary . ' ' . mb_substr( (string) ( $it->fulltext ?? '' ), 0, 4000 );
		}
		$hay = ' ' . KAW_Text::normalize( $text ) . ' ';
		$out = array();
		foreach ( self::name_pairs() as $en => $ar ) {
			$n = KAW_Text::normalize( $en );
			if ( '' !== $n && false !== strpos( $hay, ' ' . $n . ' ' ) ) {
				$out[ $en ] = $ar;
				if ( count( $out ) >= 40 ) {
					break;
				}
			}
		}
		return (array) apply_filters( 'kaw_glossary', $out, $story );
	}

	/** Every English => Arabic pair the site knows: league and team pages first, then the theme's names list. */
	private static function name_pairs() {
		static $pairs = null;
		if ( null !== $pairs ) {
			return $pairs;
		}
		$pairs = array();
		foreach ( self::competitions() as $c ) {
			foreach ( $c['aliases'] as $a ) {
				$pairs[ $a ] = $c['title'];
			}
		}
		foreach ( self::teams() as $t ) {
			foreach ( $t['aliases'] as $a ) {
				$pairs[ $a ] = $t['title'];
			}
		}
		// Kora Arabs: the English => Arabic names list used for the live scores widget.
		$ui = array( 'home', 'away', 'team', 'overall', 'live', 'today', 'tomorrow', 'yesterday', 'form', 'group', 'round', 'final', 'semi-finals', 'quarter-finals' );
		if ( function_exists( 'ka_ps_names_map' ) ) {
			foreach ( (array) ka_ps_names_map() as $en => $ar ) {
				$en = trim( false !== strpos( $en, '|' ) ? substr( $en, strrpos( $en, '|' ) + 1 ) : $en );
				if ( mb_strlen( $en ) < 4 || ! preg_match( '/^\p{Lu}/u', $en ) || in_array( strtolower( $en ), $ui, true ) || ! KAW_Lang::has_arabic( $ar ) ) {
					continue;
				}
				if ( ! isset( $pairs[ strtolower( $en ) ] ) ) {
					$pairs[ strtolower( $en ) ] = $ar;
				}
			}
		}
		return $pairs;
	}

	/* ---------- Internal link targets ---------- */

	/** @return array[] { title, url, aliases[] } for published league pages. */
	public static function competitions() {
		static $list = null;
		if ( null !== $list ) {
			return $list;
		}
		$list = array();
		if ( post_type_exists( 'ka_competition' ) ) {
			foreach ( get_posts( array( 'post_type' => 'ka_competition', 'post_status' => 'publish', 'numberposts' => 200 ) ) as $p ) {
				$aliases = array();
				foreach ( self::$competition_aliases as $phrase => $en ) {
					if ( false !== mb_strpos( $p->post_title, $phrase ) ) {
						$aliases = $en;
						break;
					}
				}
				if ( $aliases ) {
					$list[] = array( 'title' => $p->post_title, 'url' => get_permalink( $p ), 'aliases' => $aliases );
				}
			}
		}
		$list = (array) apply_filters( 'kaw_competition_targets', $list );
		return $list;
	}

	/** @return array[] { title, url, aliases[] } for published team pages. */
	public static function teams() {
		static $list = null;
		if ( null !== $list ) {
			return $list;
		}
		$list = array();
		if ( post_type_exists( 'ka_team' ) ) {
			foreach ( get_posts( array( 'post_type' => 'ka_team', 'post_status' => 'publish', 'numberposts' => 300 ) ) as $p ) {
				$en = strtolower( trim( (string) get_post_meta( $p->ID, 'ka_ps_name', true ) ) );
				if ( '' === $en ) {
					continue;
				}
				$aliases = array_merge( array( $en ), self::$team_aliases[ $en ] ?? array() );
				$list[]  = array( 'title' => $p->post_title, 'url' => get_permalink( $p ), 'aliases' => $aliases );
			}
		}
		$list = (array) apply_filters( 'kaw_team_targets', $list );
		return $list;
	}

	/**
	 * Internal links for a story: its league page and main team page (longest name match
	 * wins, so "Club World Cup" beats "World Cup"), else a fitting section page.
	 *
	 * @return array[] { url, title }
	 */
	public static function targets_for( $text ) {
		$hay = ' ' . KAW_Text::normalize( $text ) . ' ';
		$out = array();
		foreach ( array( self::competitions(), self::teams() ) as $group ) {
			$best = null;
			$len  = 0;
			$hits = 0;
			foreach ( $group as $t ) {
				foreach ( $t['aliases'] as $a ) {
					$n = KAW_Text::normalize( $a );
					if ( '' === $n ) {
						continue;
					}
					$c = substr_count( $hay, ' ' . $n . ' ' );
					// Most mentions first, then the more specific (longer) name.
					if ( $c && ( $c > $hits || ( $c === $hits && strlen( $n ) > $len ) ) ) {
						$best = $t;
						$len  = strlen( $n );
						$hits = $c;
					}
				}
			}
			if ( $best ) {
				$out[] = array( 'url' => $best['url'], 'title' => $best['title'] );
			}
		}
		if ( ! $out ) {
			foreach ( self::$sections as $sec ) {
				if ( ! KAW_Text::contains_any( $text, $sec['keywords'] ) ) {
					continue;
				}
				$page = self::page_by_slugs( $sec['slugs'] );
				if ( $page ) {
					$out[] = array( 'url' => get_permalink( $page ), 'title' => $page->post_title );
					break;
				}
			}
		}
		return (array) apply_filters( 'kaw_internal_targets', $out, $text );
	}

	/** The news page: the Posts page (Settings → Reading), else a page called news / أخبار. */
	public static function news_page() {
		$id = (int) get_option( 'page_for_posts' );
		if ( $id && 'publish' === get_post_status( $id ) ) {
			return get_post( $id );
		}
		return self::page_by_slugs( array( 'news', 'أخبار' ) );
	}

	private static function page_by_slugs( array $slugs ) {
		foreach ( $slugs as $slug ) {
			$page = get_page_by_path( $slug );
			if ( $page && 'publish' === $page->post_status ) {
				return $page;
			}
		}
		return null;
	}
}
