<?php
defined( 'ABSPATH' ) || exit;

class KAW_Logger {

	public static function log( $level, $event, $message, $context = array() ) {
		global $wpdb;
		$wpdb->insert(
			KAW_DB::logs(),
			array(
				'created_at' => current_time( 'mysql', true ),
				'level'      => $level,
				'event'      => $event,
				'message'    => mb_substr( (string) $message, 0, 2000 ),
				'context'    => $context ? wp_json_encode( $context ) : '',
			)
		);
	}

	public static function info( $event, $message, $context = array() ) {
		self::log( 'info', $event, $message, $context );
	}

	public static function error( $event, $message, $context = array() ) {
		self::log( 'error', $event, $message, $context );
	}

	public static function recent( $limit = 200, $level = '' ) {
		global $wpdb;
		$table = KAW_DB::logs();
		if ( $level ) {
			return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE level = %s ORDER BY id DESC LIMIT %d", $level, $limit ) );
		}
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", $limit ) );
	}

	/** Month-to-date AI spend in USD. */
	public static function month_cost() {
		return (float) get_option( 'kaw_cost_' . gmdate( 'Ym' ), 0 );
	}

	public static function add_cost( $usd ) {
		$key = 'kaw_cost_' . gmdate( 'Ym' );
		update_option( $key, self::month_cost() + (float) $usd, false );
	}
}
