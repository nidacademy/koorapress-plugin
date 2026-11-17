<?php
defined( 'ABSPATH' ) || exit;

/**
 * Pulls the readable body text of a source article so the AI has real facts,
 * not just the one-line RSS summary.
 */
class KAW_Extract {

	const MAX_CHARS = 7000;

	/** @return string Plain text paragraphs, or '' when the page can't be read. */
	public static function article_text( $url ) {
		return self::fetch( $url )['text'];
	}

	/** True when the page answered with a 2xx status (redirects followed). */
	public static function is_alive( $url ) {
		$code = self::fetch( $url )['code'];
		return $code >= 200 && $code < 300;
	}

	/** One cached request per URL serves both the text extraction and the link check. */
	private static function fetch( $url ) {
		$key    = 'kaw_page_' . md5( $url );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$res  = wp_remote_get( $url, array(
			'timeout'     => 15,
			'redirection' => 3,
			'user-agent'  => 'Mozilla/5.0 (compatible; KooraAutoWriter/' . KAW_VERSION . '; +' . home_url( '/' ) . ')',
		) );
		$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
		$out  = array(
			'code' => $code,
			'text' => ( 200 === $code ) ? self::from_html( wp_remote_retrieve_body( $res ) ) : '',
		);

		// Cache failures briefly so a blocked site isn't hammered but can recover.
		set_transient( $key, $out, $out['code'] >= 200 && $out['code'] < 300 ? DAY_IN_SECONDS : HOUR_IN_SECONDS );
		return $out;
	}

	public static function from_html( $html ) {
		if ( ! $html || ! class_exists( 'DOMDocument' ) ) {
			return '';
		}
		$prev = libxml_use_internal_errors( true );
		$dom  = new DOMDocument();
		$dom->loadHTML( '<?xml encoding="utf-8"?>' . $html, LIBXML_NOWARNING | LIBXML_NOERROR );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );

		$xp = new DOMXPath( $dom );
		foreach ( array( 'script', 'style', 'noscript', 'nav', 'aside', 'footer', 'header', 'figure', 'form', 'iframe' ) as $tag ) {
			foreach ( iterator_to_array( $dom->getElementsByTagName( $tag ) ) as $node ) {
				$node->parentNode->removeChild( $node );
			}
		}

		// Prefer the <article> with the most paragraph text; fall back to the whole page.
		$scope = null;
		$best  = 0;
		foreach ( $xp->query( '//article | //main | //*[@itemprop="articleBody"]' ) as $node ) {
			$len = strlen( $node->textContent );
			if ( $len > $best ) {
				$best  = $len;
				$scope = $node;
			}
		}

		$paras = array();
		$total = 0;
		foreach ( $xp->query( $scope ? './/p' : '//p', $scope ) as $p ) {
			$t = trim( preg_replace( '/\s+/u', ' ', $p->textContent ) );
			// Skip captions, bylines, cookie notices and other short fragments.
			if ( mb_strlen( $t ) < 60 || preg_match( '/cookie|subscribe|sign up|newsletter|all rights reserved/i', $t ) ) {
				continue;
			}
			$paras[] = $t;
			$total  += mb_strlen( $t );
			if ( $total > self::MAX_CHARS ) {
				break;
			}
		}
		return mb_substr( implode( "\n", array_unique( $paras ) ), 0, self::MAX_CHARS );
	}
}
