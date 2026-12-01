<?php
defined( 'ABSPATH' ) || exit;

/**
 * Generates branded featured images (headline over a background photo) with GD.
 * Runs entirely on the server: no external API, no per-image cost.
 */
class KAW_Image {

	const W = 1200;
	const H = 675;

	/** Accent colour per topic label keyword; first match wins. */
	private static $accents = array(
		'champions league' => array( 47, 128, 255 ),
		'europa'           => array( 255, 138, 0 ),
		'premier league'   => array( 167, 112, 255 ),
		'la liga'          => array( 255, 107, 53 ),
		'serie a'          => array( 0, 186, 173 ),
		'bundesliga'       => array( 230, 57, 70 ),
		'ligue 1'          => array( 218, 241, 58 ),
		'world cup'        => array( 245, 190, 40 ),
		'transfer'         => array( 34, 197, 94 ),
		'injur'            => array( 242, 85, 85 ),
		// Arabic labels.
		'أبطال أوروبا'     => array( 47, 128, 255 ),
		'الأوروبي'         => array( 255, 138, 0 ),
		'الإنجليزي'        => array( 167, 112, 255 ),
		'الإسباني'         => array( 255, 107, 53 ),
		'الإيطالي'         => array( 0, 186, 173 ),
		'الألماني'         => array( 230, 57, 70 ),
		'الفرنسي'          => array( 218, 241, 58 ),
		'السعودي'          => array( 0, 166, 81 ),
		'روشن'             => array( 0, 166, 81 ),
		'كأس العالم'       => array( 245, 190, 40 ),
		'انتقال'           => array( 34, 197, 94 ),
		'إصاب'             => array( 242, 85, 85 ),
	);

	/** Right-to-left layout and Arabic fonts for the image being drawn. */
	private static $rtl = false;

	/**
	 * Create the image for a post, add it to the Media Library and set it as featured image.
	 *
	 * @return int|WP_Error Attachment ID.
	 */
	public static function attach( $post_id, $label = '', array $highlights = array(), $bg = '' ) {
		if ( ! function_exists( 'imagettftext' ) ) {
			return new WP_Error( 'kaw_gd', 'The server\'s GD library has no FreeType support.' );
		}
		$post  = get_post( $post_id );
		$rtl   = KAW_Lang::is_ar() || KAW_Lang::has_arabic( $post->post_title );
		$label = trim( $label ) ? trim( $label ) : ( $rtl ? 'أخبار كرة القدم' : 'Football News' );

		$img = self::render( array(
			'bg'         => ( $bg && file_exists( $bg ) ) ? $bg : self::pick_background( $post_id ),
			'title'      => $post->post_title,
			'label'      => $rtl ? $label : strtoupper( $label ),
			'accent'     => self::accent_for( $label . ' ' . $post->post_title ),
			'highlights' => $highlights,
			'meta'       => $rtl ? wp_date( 'j F Y' ) : strtoupper( wp_date( 'j M Y' ) ),
			'icon'       => self::site_icon_path(),
			'site_name'  => get_bloginfo( 'name' ),
			'rtl'        => $rtl,
		) );
		if ( is_wp_error( $img ) ) {
			return $img;
		}

		$uploads = wp_upload_dir();
		if ( ! empty( $uploads['error'] ) ) {
			imagedestroy( $img );
			return new WP_Error( 'kaw_upload', $uploads['error'] );
		}
		$name = wp_unique_filename( $uploads['path'], sanitize_title( $post->post_name ? $post->post_name : $post->post_title ) . '.jpg' );
		$file = trailingslashit( $uploads['path'] ) . $name;
		imagejpeg( $img, $file, 86 );
		imagedestroy( $img );

		$att_id = wp_insert_attachment( array(
			'post_mime_type' => 'image/jpeg',
			'post_title'     => $post->post_title,
			'post_status'    => 'inherit',
		), $file, $post_id, true );
		if ( is_wp_error( $att_id ) ) {
			return $att_id;
		}
		require_once ABSPATH . 'wp-admin/includes/image.php';
		wp_update_attachment_metadata( $att_id, wp_generate_attachment_metadata( $att_id, $file ) );
		update_post_meta( $att_id, '_wp_attachment_image_alt', $post->post_title );
		update_post_meta( $att_id, '_kaw_generated', 1 );
		set_post_thumbnail( $post_id, $att_id );
		return $att_id;
	}

	/** Bundled backgrounds plus any dropped into uploads/kaw-backgrounds/. */
	public static function backgrounds() {
		$files   = glob( KAW_DIR . 'assets/backgrounds/*.{jpg,jpeg,png,webp}', GLOB_BRACE ) ?: array();
		$uploads = wp_upload_dir();
		$custom  = glob( trailingslashit( $uploads['basedir'] ) . 'kaw-backgrounds/*.{jpg,jpeg,png,webp}', GLOB_BRACE ) ?: array();
		return array_values( array_merge( $files, $custom ) );
	}

	/** Random background that differs from the previous post's. */
	private static function pick_background( $post_id ) {
		$all = self::backgrounds();
		if ( ! $all ) {
			return '';
		}
		$last  = get_option( 'kaw_last_bg', '' );
		$pool  = count( $all ) > 1 ? array_values( array_diff( $all, array( $last ) ) ) : $all;
		$chose = $pool[ ( (int) $post_id + wp_rand( 0, 999 ) ) % count( $pool ) ];
		update_option( 'kaw_last_bg', $chose, false );
		return $chose;
	}

	public static function accent_for( $text ) {
		$t = strtolower( $text );
		foreach ( self::$accents as $kw => $rgb ) {
			if ( false !== strpos( $t, $kw ) ) {
				return $rgb;
			}
		}
		return array( 47, 102, 230 ); // Site accent blue.
	}

	private static function site_icon_path() {
		$id = (int) get_option( 'site_icon' );
		$p  = $id ? get_attached_file( $id ) : '';
		return ( $p && file_exists( $p ) ) ? $p : '';
	}

	/* ---------- Drawing ---------- */

	/**
	 * @param array $a bg, title, label, accent [r,g,b], highlights [], meta, icon, site_name.
	 * @return resource|GdImage|WP_Error
	 */
	public static function render( array $a ) {
		$fonts     = KAW_DIR . 'assets/fonts/';
		self::$rtl = ! empty( $a['rtl'] );
		$rtl       = self::$rtl;
		if ( $rtl ) {
			// IBM Plex Sans Arabic: Arabic + Latin, and every Arabic presentation form GD needs
			// (see KAW_Lang::shape()). Many Arabic fonts leave some of them out.
			$f_head = $fonts . 'IBMPlexSansArabic-Bold.ttf';
			$f_bold = $fonts . 'IBMPlexSansArabic-SemiBold.ttf';
			$f_semi = $fonts . 'IBMPlexSansArabic-Medium.ttf';
		} else {
			$f_head = $fonts . 'BarlowCondensed-ExtraBold.ttf';
			$f_bold = $fonts . 'Barlow-Bold.ttf';
			$f_semi = $fonts . 'Barlow-SemiBold.ttf';
		}
		// Mirror an x position for right-to-left layouts: $mx( left edge, width ) => drawn left edge.
		$mx = function ( $x, $w = 0 ) use ( $rtl ) {
			return $rtl ? self::W - $x - $w : $x;
		};

		$im = imagecreatetruecolor( self::W, self::H );
		imagealphablending( $im, true );
		imagefill( $im, 0, 0, imagecolorallocate( $im, 14, 16, 20 ) );

		$bg = $a['bg'] ? self::load( $a['bg'] ) : null;
		if ( $bg ) {
			self::cover( $im, $bg );
			imagedestroy( $bg );
		}

		// Darken: strong behind the headline (left, or right for Arabic), fading out; plus a bottom band for the footer.
		for ( $x = 0; $x < self::W; $x++ ) {
			$t     = min( 1, ( $rtl ? self::W - 1 - $x : $x ) / ( self::W * 0.82 ) );
			$alpha = (int) round( 18 + 92 * pow( $t, 1.6 ) ); // 18 = nearly opaque, 127 = transparent.
			imageline( $im, $x, 0, $x, self::H, imagecolorallocatealpha( $im, 8, 10, 14, $alpha ) );
		}
		for ( $y = self::H - 200; $y < self::H; $y++ ) {
			$t = ( $y - ( self::H - 200 ) ) / 200;
			imageline( $im, 0, $y, self::W, $y, imagecolorallocatealpha( $im, 8, 10, 14, (int) round( 127 - 75 * $t ) ) );
		}

		list( $r, $g, $b ) = $a['accent'];
		$accent = imagecolorallocate( $im, $r, $g, $b );
		$white  = imagecolorallocate( $im, 242, 244, 247 );
		$muted  = imagecolorallocate( $im, 196, 201, 209 );
		$ink    = imagecolorallocate( $im, 12, 14, 18 );

		// Accent bar.
		imagefilledrectangle( $im, $mx( 0, 12 ), 0, $mx( 0, 12 ) + 11, self::H, $accent );

		// Label pill + date.
		$px    = 70;
		$py    = 64;
		$lsize = 17;
		$lw    = self::text_w( $lsize, $f_bold, $a['label'] );
		$pill  = $mx( $px, $lw + 40 );
		self::rounded_rect( $im, $pill, $py, $pill + $lw + 40, $py + 46, 23, $accent );
		$text_on_accent = ( 0.299 * $r + 0.587 * $g + 0.114 * $b ) > 150 ? $ink : $white;
		// Arabic glyphs sit higher in the em box than Barlow's, so nudge the baseline down a little.
		$nudge = $rtl ? 3 : 0;
		imagettftext( $im, $lsize, 0, $pill + 20, $py + 31 + $nudge, $text_on_accent, $f_bold, self::vis( $a['label'] ) );
		$mw = self::text_w( 16, $f_semi, $a['meta'] );
		imagettftext( $im, 16, 0, $mx( $px + $lw + 62, $mw ), $py + 30 + $nudge, $muted, $f_semi, self::vis( $a['meta'] ) );

		// Headline: shrinks to fit 4 lines in 72% of the width. Latin is uppercased; Arabic has no case.
		$title = $rtl ? $a['title'] : ( function_exists( 'mb_strtoupper' ) ? mb_strtoupper( $a['title'] ) : strtoupper( $a['title'] ) );
		$maxw  = 860;
		for ( $size = 64; $size >= 40; $size -= 2 ) {
			$lines = self::wrap( $title, $f_head, $size, $maxw );
			if ( count( $lines ) <= 4 ) {
				break;
			}
		}
		$hl     = array();
		foreach ( $a['highlights'] as $h ) {
			foreach ( preg_split( '/\s+/', (string) $h ) as $w ) {
				$w = self::clean_word( $w );
				if ( '' !== $w ) {
					$hl[ $w ] = true;
				}
			}
		}
		$line_h = (int) round( $size * ( $rtl ? 1.5 : 1.42 ) );
		$block  = count( $lines ) * $line_h;
		$y      = (int) max( 175 + $size, ( self::H - $block ) / 2 + $size * 0.9 );
		$space  = self::text_w( $size, $f_head, ' ' );
		foreach ( $lines as $line ) {
			// Words are laid out in reading order: left to right, or right to left for Arabic.
			$x = $px;
			foreach ( explode( ' ', $line ) as $word ) {
				$col = isset( $hl[ self::clean_word( $word ) ] ) ? $accent : $white;
				$ww  = self::text_w( $size, $f_head, $word );
				imagettftext( $im, $size, 0, $mx( $x, $ww ), $y, $col, $f_head, $rtl ? KAW_Lang::visual_word( $word ) : $word );
				$x += $ww + $space;
			}
			$y += $line_h;
		}

		// Footer brand.
		$fx = $px;
		if ( $a['icon'] ) {
			$icon = self::load( $a['icon'] );
			if ( $icon ) {
				imagecopyresampled( $im, $icon, $mx( $fx, 52 ), self::H - 102, 0, 0, 52, 52, imagesx( $icon ), imagesy( $icon ) );
				imagedestroy( $icon );
				$fx += 68;
			}
		}
		$sw = self::text_w( 20, $f_bold, $a['site_name'] );
		imagettftext( $im, 20, 0, $mx( $fx, $sw ), self::H - 66 + $nudge, $white, $f_bold, self::vis( $a['site_name'] ) );

		self::$rtl = false;
		return $im;
	}

	/** A short line (label, date, site name) in drawing order: Arabic words shaped and placed right to left. */
	private static function vis( $text ) {
		if ( ! self::$rtl || ! KAW_Lang::has_arabic( $text ) ) {
			return $text;
		}
		return implode( ' ', array_reverse( array_map( array( 'KAW_Lang', 'visual_word' ), explode( ' ', trim( preg_replace( '/\s+/u', ' ', $text ) ) ) ) ) );
	}

	private static function clean_word( $w ) {
		$w = function_exists( 'mb_strtolower' ) ? mb_strtolower( $w ) : strtolower( $w );
		return preg_replace( "/^[^\\p{L}\\p{N}]+|[^\\p{L}\\p{N}]+$|['’]s$/u", '', $w );
	}

	private static function wrap( $text, $font, $size, $maxw ) {
		$lines = array();
		$cur   = '';
		foreach ( preg_split( '/\s+/', trim( $text ) ) as $w ) {
			$try = '' === $cur ? $w : $cur . ' ' . $w;
			if ( '' !== $cur && self::text_w( $size, $font, $try ) > $maxw ) {
				$lines[] = $cur;
				$cur     = $w;
			} else {
				$cur = $try;
			}
		}
		if ( '' !== $cur ) {
			$lines[] = $cur;
		}
		return $lines;
	}

	private static function text_w( $size, $font, $text ) {
		// Arabic is measured in its joined letter forms, which is how it is drawn.
		if ( self::$rtl && KAW_Lang::has_arabic( $text ) ) {
			$text = KAW_Lang::shape( $text );
		}
		$b = imagettfbbox( $size, 0, $font, $text );
		return abs( $b[2] - $b[0] );
	}

	private static function rounded_rect( $im, $x1, $y1, $x2, $y2, $r, $col ) {
		imagefilledrectangle( $im, $x1 + $r, $y1, $x2 - $r, $y2, $col );
		imagefilledrectangle( $im, $x1, $y1 + $r, $x2, $y2 - $r, $col );
		imagefilledellipse( $im, $x1 + $r, $y1 + $r, $r * 2, $r * 2, $col );
		imagefilledellipse( $im, $x2 - $r, $y1 + $r, $r * 2, $r * 2, $col );
		imagefilledellipse( $im, $x1 + $r, $y2 - $r, $r * 2, $r * 2, $col );
		imagefilledellipse( $im, $x2 - $r, $y2 - $r, $r * 2, $r * 2, $col );
	}

	private static function load( $path ) {
		$data = @file_get_contents( $path );
		$img  = $data ? @imagecreatefromstring( $data ) : false;
		return $img ? $img : null;
	}

	/** Scale and centre-crop $src to fill the canvas. */
	private static function cover( $dst, $src ) {
		$sw    = imagesx( $src );
		$sh    = imagesy( $src );
		$scale = max( self::W / $sw, self::H / $sh );
		$cw    = (int) round( self::W / $scale );
		$ch    = (int) round( self::H / $scale );
		imagecopyresampled( $dst, $src, 0, 0, (int) ( ( $sw - $cw ) / 2 ), (int) ( ( $sh - $ch ) / 2 ), self::W, self::H, $cw, $ch );
	}
}
