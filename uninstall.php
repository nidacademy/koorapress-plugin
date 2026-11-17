<?php
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}kaw_items" );
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}kaw_logs" );
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}kaw_jobs" );
wp_clear_scheduled_hook( 'kaw_run_jobs' );
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'kaw\\_%'" );
wp_clear_scheduled_hook( 'kaw_fetch' );
wp_clear_scheduled_hook( 'kaw_tick' );
