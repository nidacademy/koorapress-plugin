<?php
defined( 'ABSPATH' ) || exit;

/**
 * RSS source list, stored as an option keyed by feed id.
 */
class KAW_Feeds {

	const OPTION = 'kaw_feeds';

	public static function seed_defaults() {
		if ( false !== get_option( self::OPTION ) ) {
			return;
		}
		$defaults = array(
			array( 'BBC Sport', 'https://feeds.bbci.co.uk/sport/football/rss.xml', 5 ),
			array( 'The Guardian', 'https://www.theguardian.com/football/rss', 5 ),
			array( 'ESPN', 'https://www.espn.com/espn/rss/soccer/news', 4 ),
			array( 'Sky Sports', 'https://www.skysports.com/rss/12040', 4 ),
			array( '90min', 'https://www.90min.com/posts.rss', 2 ),
		);
		$feeds = array();
		foreach ( $defaults as $f ) {
			$feed                 = self::make( $f[0], $f[1], $f[2] );
			$feeds[ $feed['id'] ] = $feed;
		}
		add_option( self::OPTION, $feeds, '', false );
	}

	public static function make( $name, $url, $priority = 3, $include = '', $exclude = '' ) {
		return array(
			'id'       => substr( md5( $url ), 0, 12 ),
			'name'     => sanitize_text_field( $name ),
			'url'      => esc_url_raw( $url ),
			'priority' => min( 5, max( 1, (int) $priority ) ),
			'include'  => sanitize_text_field( $include ),
			'exclude'  => sanitize_text_field( $exclude ),
			'enabled'  => 1,
		);
	}

	public static function all() {
		return (array) get_option( self::OPTION, array() );
	}

	public static function get( $id ) {
		$all = self::all();
		return $all[ $id ] ?? null;
	}

	public static function add( $name, $url, $priority, $include = '', $exclude = '' ) {
		$feed = self::make( $name, $url, $priority, $include, $exclude );
		if ( ! $feed['url'] ) {
			return false;
		}
		$all                = self::all();
		$all[ $feed['id'] ] = $feed;
		update_option( self::OPTION, $all, false );
		return $feed;
	}

	public static function delete( $id ) {
		$all = self::all();
		unset( $all[ $id ] );
		update_option( self::OPTION, $all, false );
	}

	public static function toggle( $id ) {
		$all = self::all();
		if ( isset( $all[ $id ] ) ) {
			$all[ $id ]['enabled'] = empty( $all[ $id ]['enabled'] ) ? 1 : 0;
			update_option( self::OPTION, $all, false );
		}
	}

	public static function record_status( $id, $status ) {
		$all = self::all();
		if ( isset( $all[ $id ] ) ) {
			$all[ $id ]['last_status'] = $status;
			$all[ $id ]['last_fetch']  = time();
			update_option( self::OPTION, $all, false );
		}
	}
}
