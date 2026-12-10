<?php
/**
 * Plugin Name:       KooraPress Plugin
 * Plugin URI:        https://github.com/nidacademy/koorapress-plugin
 * Description:       Turns football RSS feeds into original, Rank Math-optimized news articles with AI (OpenRouter), branded featured images and safe source linking.
 * Version:           1.1.21
 * Author:            Nid Academy
 * Author URI:        https://www.nidacademy.org
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Requires PHP:      7.4
 * Requires at least: 6.0
 * Text Domain:       koora-autowriter
 * Update URI:        https://github.com/nidacademy/koorapress-plugin
 */

defined( 'ABSPATH' ) || exit;

define( 'KAW_VERSION', '1.1.21' );
define( 'KAW_FILE', __FILE__ );
define( 'KAW_DIR', plugin_dir_path( __FILE__ ) );
define( 'KAW_URL', plugin_dir_url( __FILE__ ) );

require_once KAW_DIR . 'includes/class-kaw-settings.php';
require_once KAW_DIR . 'includes/class-kaw-db.php';
require_once KAW_DIR . 'includes/class-kaw-logger.php';
require_once KAW_DIR . 'includes/class-kaw-feeds.php';
require_once KAW_DIR . 'includes/class-kaw-text.php';
require_once KAW_DIR . 'includes/class-kaw-lang.php';
require_once KAW_DIR . 'includes/class-kaw-site.php';
require_once KAW_DIR . 'includes/class-kaw-fetcher.php';
require_once KAW_DIR . 'includes/class-kaw-selector.php';
require_once KAW_DIR . 'includes/class-kaw-providers.php';
require_once KAW_DIR . 'includes/class-kaw-ai.php';
require_once KAW_DIR . 'includes/class-kaw-prompts.php';
require_once KAW_DIR . 'includes/class-kaw-prompt.php';
require_once KAW_DIR . 'includes/class-kaw-links.php';
require_once KAW_DIR . 'includes/class-kaw-extract.php';
require_once KAW_DIR . 'includes/class-kaw-image.php';
require_once KAW_DIR . 'includes/class-kaw-images.php';
require_once KAW_DIR . 'includes/class-kaw-generate.php';
require_once KAW_DIR . 'includes/class-kaw-keywords.php';
require_once KAW_DIR . 'includes/class-kaw-schedule.php';
require_once KAW_DIR . 'includes/class-kaw-seo.php';
require_once KAW_DIR . 'includes/class-kaw-writer.php';
require_once KAW_DIR . 'includes/class-kaw-jobs.php';
require_once KAW_DIR . 'includes/class-kaw-scheduler.php';
require_once KAW_DIR . 'includes/class-kaw-updater.php';
KAW_Updater::init();

// Rank Math ships no Arabic power words: add ours so its "power word in title" test can pass.
add_filter( 'rank_math/metabox/power_words', array( 'KAW_Lang', 'rank_math_power_words' ), 10, 2 );

if ( is_admin() ) {
	require_once KAW_DIR . 'admin/class-kaw-admin.php';
	KAW_Admin::init();
	require_once KAW_DIR . 'admin/class-kaw-plugin-info.php';
	KAW_Plugin_Info::init();
}

register_activation_hook( __FILE__, 'kaw_activate' );
register_deactivation_hook( __FILE__, array( 'KAW_Scheduler', 'unschedule' ) );

function kaw_activate() {
	KAW_DB::install();
	KAW_Feeds::seed_defaults();
	KAW_Settings::seed_defaults();
	KAW_Scheduler::schedule();
}

add_action( 'plugins_loaded', function () {
	// A wp-cron.php run that WordPress did not start itself (its own calls say "WordPress/…") comes from a
	// server cron job: remember when, so the Schedule screen can say the job works.
	if ( wp_doing_cron() && 0 !== strpos( (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' ), 'WordPress/' ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		&& time() - (int) get_option( 'kaw_server_cron', 0 ) > MINUTE_IN_SECONDS ) {
		update_option( 'kaw_server_cron', time(), false );
	}
	if ( get_option( 'kaw_db_version' ) !== KAW_DB::VERSION ) {
		KAW_DB::install();
	}
	KAW_Scheduler::init();
} );
