<?php
defined( 'ABSPATH' ) || exit;

/**
 * Custom tables: fetched feed items and the activity log.
 */
class KAW_DB {

	const VERSION = '4';

	public static function items() {
		global $wpdb;
		return $wpdb->prefix . 'kaw_items';
	}

	public static function logs() {
		global $wpdb;
		return $wpdb->prefix . 'kaw_logs';
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$items   = self::items();
		$logs    = self::logs();

		dbDelta( "CREATE TABLE {$items} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			feed_id varchar(32) NOT NULL DEFAULT '',
			source varchar(190) NOT NULL DEFAULT '',
			guid_hash char(40) NOT NULL,
			url text NOT NULL,
			title text NOT NULL,
			summary text NOT NULL,
			image_url text NOT NULL,
			published_at datetime NOT NULL,
			fetched_at datetime NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'new',
			post_id bigint(20) unsigned NOT NULL DEFAULT 0,
			note varchar(190) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			UNIQUE KEY guid_hash (guid_hash),
			KEY status_pub (status, published_at)
		) {$charset};" );

		dbDelta( "CREATE TABLE {$logs} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_at datetime NOT NULL,
			level varchar(10) NOT NULL DEFAULT 'info',
			event varchar(40) NOT NULL DEFAULT '',
			message text NOT NULL,
			context longtext NOT NULL,
			PRIMARY KEY  (id),
			KEY created_at (created_at)
		) {$charset};" );

		$jobs = KAW_Jobs::table();
		dbDelta( "CREATE TABLE {$jobs} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_at datetime NOT NULL,
			started_at datetime NULL,
			finished_at datetime NULL,
			status varchar(20) NOT NULL DEFAULT 'queued',
			source varchar(20) NOT NULL DEFAULT 'manual',
			title text NOT NULL,
			item_ids text NOT NULL,
			post_id bigint(20) unsigned NOT NULL DEFAULT 0,
			step varchar(190) NOT NULL DEFAULT '',
			message text NULL,
			cost decimal(10,6) NOT NULL DEFAULT 0,
			payload longtext NULL,
			PRIMARY KEY  (id),
			KEY status (status)
		) {$charset};" );

		dbDelta( KAW_Keywords::schema( $charset ) );

		update_option( 'kaw_db_version', self::VERSION, false );
	}

	/**
	 * Factory reset: empty the tables, delete every plugin option and cache, and
	 * restore default settings and feeds. Published posts are never touched.
	 *
	 * @param bool $keep_key     Keep the stored OpenRouter API key.
	 * @param bool $trash_drafts Move unpublished KooraPress Plugin drafts to the Trash (restorable).
	 * @return array Summary of what was reset.
	 */
	public static function reset( $keep_key = true, $trash_drafts = false ) {
		global $wpdb;
		$key  = $keep_key ? (string) KAW_Settings::get( 'api_key' ) : '';
		$imgs = array();
		$txt  = array();
		if ( $keep_key ) {
			foreach ( (array) KAW_Settings::get( 'text_providers' ) as $pid => $p ) {
				if ( ! empty( $p['key'] ) || ! empty( $p['account'] ) ) {
					$txt[ $pid ] = array( 'key' => (string) ( $p['key'] ?? '' ), 'account' => (string) ( $p['account'] ?? '' ) );
				}
			}
			foreach ( (array) KAW_Settings::get( 'img_providers' ) as $pid => $p ) {
				if ( ! empty( $p['key'] ) || ! empty( $p['account'] ) ) {
					$imgs[ $pid ] = array( 'key' => (string) ( $p['key'] ?? '' ), 'account' => (string) ( $p['account'] ?? '' ) );
				}
			}
		}

		KAW_Scheduler::unschedule();

		$items = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::items() );
		$logs  = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::logs() );
		$wpdb->query( 'TRUNCATE TABLE ' . self::items() );
		$wpdb->query( 'TRUNCATE TABLE ' . self::logs() );
		$wpdb->query( 'TRUNCATE TABLE ' . KAW_Jobs::table() );
		$wpdb->query( 'TRUNCATE TABLE ' . KAW_Keywords::table() );
		wp_clear_scheduled_hook( KAW_Jobs::HOOK );

		$trashed = 0;
		if ( $trash_drafts ) {
			$ids = get_posts( array(
				'post_type'   => 'post',
				'post_status' => array( 'draft', 'pending' ),
				'meta_key'    => '_kaw_generated',
				'numberposts' => -1,
				'fields'      => 'ids',
			) );
			foreach ( $ids as $id ) {
				if ( wp_trash_post( $id ) ) {
					$trashed++;
				}
			}
		}

		// Options (settings, feeds, counters, spend) and transients (caches, locks).
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'kaw\\_%' OR option_name LIKE '\\_transient\\_kaw\\_%' OR option_name LIKE '\\_transient\\_timeout\\_kaw\\_%'" );
		wp_cache_flush();

		self::install();
		KAW_Feeds::seed_defaults();
		KAW_Settings::seed_defaults();
		if ( '' !== $key || $imgs || $txt ) {
			// Written straight to the option: the defaults just seeded are already clean.
			$s            = (array) get_option( KAW_Settings::OPTION, array() );
			$s['api_key'] = $key;
			foreach ( $imgs as $pid => $p ) {
				$s['img_providers'][ $pid ] = array_merge( (array) ( $s['img_providers'][ $pid ] ?? array( 'enabled' => 0 ) ), $p );
			}
			foreach ( $txt as $pid => $p ) {
				$s['text_providers'][ $pid ] = array_merge( (array) ( $s['text_providers'][ $pid ] ?? array( 'enabled' => 0 ) ), $p );
			}
			remove_all_filters( 'sanitize_option_' . KAW_Settings::OPTION );
			update_option( KAW_Settings::OPTION, $s, false );
		}
		KAW_Scheduler::schedule();

		$summary = array( 'items' => $items, 'logs' => $logs, 'trashed' => $trashed, 'kept_key' => '' !== $key || (bool) $imgs || (bool) $txt );
		KAW_Logger::info( 'reset', 'Plugin reset to defaults.', $summary );
		return $summary;
	}

	/** Remove old rows so the tables stay small. */
	public static function prune() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::items() . ' WHERE fetched_at < %s', gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::logs() . ' WHERE created_at < %s', gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . KAW_Jobs::table() . " WHERE status IN ('done','failed','cancelled') AND created_at < %s", gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) ) );
	}
}
