<?php
defined( 'ABSPATH' ) || exit;

/**
 * Bulk keywords: a list you upload, written one by one by the automation
 * (Automation → Source → Bulk keywords), with the same schedule as feeds.
 */
class KAW_Keywords {

	const MAX_UPLOAD = 5000;

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'kaw_keywords';
	}

	public static function schema( $charset ) {
		$t = self::table();
		return "CREATE TABLE {$t} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			keyword varchar(190) NOT NULL DEFAULT '',
			status varchar(20) NOT NULL DEFAULT 'pending',
			created_at datetime NOT NULL,
			used_at datetime NULL,
			job_id bigint(20) unsigned NOT NULL DEFAULT 0,
			post_id bigint(20) unsigned NOT NULL DEFAULT 0,
			message varchar(255) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY status (status)
		) {$charset};";
	}

	/** Split pasted text or an uploaded .txt/.csv into keywords (first column of a CSV). */
	public static function parse( $text ) {
		$text = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $text );
		$out  = array();
		foreach ( preg_split( '/\r\n|\r|\n/', $text ) as $line ) {
			if ( false !== strpos( $line, ',' ) || false !== strpos( $line, ';' ) || false !== strpos( $line, "\t" ) ) {
				$cols = str_getcsv( $line, false !== strpos( $line, "\t" ) ? "\t" : ( false !== strpos( $line, ';' ) && false === strpos( $line, ',' ) ? ';' : ',' ) );
				$line = (string) ( $cols[0] ?? '' );
			}
			$kw = trim( sanitize_text_field( $line ), " \t\"'" );
			if ( '' !== $kw && mb_strlen( $kw ) <= 190 && ! in_array( mb_strtolower( $kw ), array( 'keyword', 'keywords', 'الكلمة', 'الكلمات' ), true ) ) {
				$out[ mb_strtolower( $kw ) ] = $kw;
			}
		}
		return array_values( $out );
	}

	/**
	 * Add keywords to the list. Keywords already in the list are skipped.
	 *
	 * @return array { added, skipped }
	 */
	public static function add_many( array $keywords ) {
		global $wpdb;
		$keywords = array_slice( $keywords, 0, self::MAX_UPLOAD );
		$existing = array_flip( array_map( 'mb_strtolower', (array) $wpdb->get_col( 'SELECT keyword FROM ' . self::table() ) ) );
		$added    = 0;
		$now      = current_time( 'mysql', true );
		foreach ( $keywords as $kw ) {
			if ( isset( $existing[ mb_strtolower( $kw ) ] ) ) {
				continue;
			}
			$wpdb->insert( self::table(), array( 'keyword' => $kw, 'status' => 'pending', 'created_at' => $now ) );
			$existing[ mb_strtolower( $kw ) ] = true;
			$added++;
		}
		return array( 'added' => $added, 'skipped' => count( $keywords ) - $added );
	}

	public static function counts() {
		global $wpdb;
		$out = array( 'pending' => 0, 'queued' => 0, 'done' => 0, 'failed' => 0 );
		foreach ( (array) $wpdb->get_results( 'SELECT status, COUNT(*) n FROM ' . self::table() . ' GROUP BY status' ) as $r ) {
			$out[ $r->status ] = (int) $r->n;
		}
		$out['all'] = array_sum( $out );
		return $out;
	}

	public static function rows( $status = '', $limit = 100 ) {
		global $wpdb;
		$where = $status ? $wpdb->prepare( ' WHERE status = %s', $status ) : '';
		return (array) $wpdb->get_results( 'SELECT * FROM ' . self::table() . $where . " ORDER BY FIELD(status,'queued','pending','failed','done'), id ASC LIMIT " . (int) $limit );
	}

	public static function get( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ) );
	}

	/**
	 * Queue the next pending keyword as a background job, using the Automation settings.
	 *
	 * @return int|WP_Error Job id.
	 */
	public static function enqueue_next( $kick = true ) {
		global $wpdb;
		$s     = KAW_Settings::all();
		$order = 'random' === $s['kw_order'] ? 'RAND()' : 'id ASC';
		$row   = $wpdb->get_row( 'SELECT * FROM ' . self::table() . " WHERE status = 'pending' ORDER BY {$order} LIMIT 1" );
		if ( ! $row ) {
			return new WP_Error( 'kaw_empty', 'No keywords left to write. Upload more under Automation → Bulk keywords.' );
		}
		$types   = KAW_Generate::types();
		$payload = array(
			'auto'     => 1,
			'kw_id'    => (int) $row->id,
			'keyword'  => $row->keyword,
			'type'     => isset( $types[ $s['kw_type'] ] ) ? $s['kw_type'] : 'news',
			'sources'  => 'none' === $s['kw_facts'] ? 'none' : 'news',
			'category' => (int) $s['kw_category'],
			'notes'    => '',
		);
		$job = KAW_Jobs::enqueue_custom( $payload, $row->keyword . ' · ' . $types[ $payload['type'] ][0], $kick, 'keyword' );
		if ( is_wp_error( $job ) ) {
			return $job;
		}
		$wpdb->update( self::table(), array( 'status' => 'queued', 'job_id' => $job, 'message' => '' ), array( 'id' => $row->id ) );
		return $job;
	}

	/** Called when a keyword job ends. */
	public static function finished( $id, $status, $post_id = 0, $message = '' ) {
		global $wpdb;
		$map = array( 'done' => 'done', 'failed' => 'failed', 'cancelled' => 'pending' );
		$wpdb->update( self::table(), array(
			'status'  => $map[ $status ] ?? 'failed',
			'post_id' => (int) $post_id,
			'used_at' => current_time( 'mysql', true ),
			'message' => mb_substr( (string) $message, 0, 250 ),
		), array( 'id' => (int) $id ) );
	}

	public static function delete( $id ) {
		global $wpdb;
		$row = self::get( $id );
		if ( $row && 'queued' === $row->status ) {
			return new WP_Error( 'kaw_kw', 'This keyword is being written. Wait until it finishes, or cancel its job under Generation.' );
		}
		$wpdb->delete( self::table(), array( 'id' => (int) $id ) );
		return true;
	}

	/** Put failed keywords back in line. @return int */
	public static function retry_failed() {
		global $wpdb;
		return (int) $wpdb->query( 'UPDATE ' . self::table() . " SET status = 'pending', message = '' WHERE status = 'failed'" );
	}

	/** Remove keywords by status: done | failed | pending. @return int */
	public static function clear( $status ) {
		global $wpdb;
		if ( ! in_array( $status, array( 'done', 'failed', 'pending' ), true ) ) {
			return 0;
		}
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE status = %s', $status ) );
	}
}
