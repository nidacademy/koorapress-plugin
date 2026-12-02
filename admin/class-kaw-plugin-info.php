<?php
defined( 'ABSPATH' ) || exit;

/**
 * "View details" popup on the Plugins screen. WordPress only offers it for
 * WordPress.org plugins, so we answer its plugin-information request ourselves.
 */
class KAW_Plugin_Info {

	const SLUG = 'koora-autowriter';
	const SITE = 'https://www.nidacademy.org';

	public static function init() {
		add_filter( 'plugins_api', array( __CLASS__, 'info' ), 20, 3 );
		add_filter( 'plugin_row_meta', array( __CLASS__, 'row_meta' ), 10, 2 );
		add_filter( 'plugin_action_links_' . plugin_basename( KAW_FILE ), array( __CLASS__, 'action_links' ) );
		add_action( 'admin_enqueue_scripts', function ( $hook ) {
			if ( 'plugins.php' === $hook ) {
				add_thickbox();
			}
		} );
	}

	/** "Deactivate | Settings" under the plugin name. */
	public static function action_links( $links ) {
		$links['settings'] = '<a href="' . esc_url( admin_url( 'admin.php?page=koora-autowriter-settings' ) ) . '">' . esc_html__( 'Settings', 'koora-autowriter' ) . '</a>';
		return $links;
	}

	/** Replace "Visit plugin site" with a "View details" link that opens the popup. */
	public static function row_meta( $meta, $file ) {
		if ( plugin_basename( KAW_FILE ) !== $file ) {
			return $meta;
		}
		$visit = __( 'Visit plugin site' ); // WordPress core string, so it matches in any language.
		$meta  = array_values( array_filter( $meta, function ( $m ) use ( $visit ) {
			return trim( wp_strip_all_tags( $m ) ) !== $visit;
		} ) );
		$url    = self_admin_url( 'plugin-install.php?tab=plugin-information&plugin=' . self::SLUG . '&TB_iframe=true&width=772&height=600' );
		$meta[] = sprintf(
			'<a href="%s" class="thickbox open-plugin-details-modal" aria-label="%s" data-title="%s">%s</a>',
			esc_url( $url ),
			esc_attr__( 'More information about KooraPress Plugin', 'koora-autowriter' ),
			esc_attr( 'KooraPress Plugin' ),
			esc_html__( 'View details', 'koora-autowriter' )
		);
		return $meta;
	}

	public static function info( $res, $action, $args ) {
		if ( 'plugin_information' !== $action || empty( $args->slug ) || self::SLUG !== $args->slug ) {
			return $res;
		}
		$assets = KAW_URL . 'assets/';
		$author = '<a href="' . esc_url( self::SITE ) . '">Nid Academy</a>';

		return (object) array(
			'name'           => 'KooraPress Plugin',
			'slug'           => self::SLUG,
			'version'        => KAW_VERSION,
			'author'         => $author,
			'author_profile' => self::SITE,
			'homepage'       => self::SITE,
			'requires'       => '6.0',
			'tested'         => get_bloginfo( 'version' ),
			'requires_php'   => '7.4',
			'last_updated'   => gmdate( 'Y-m-d H:i:s', filemtime( KAW_FILE ) ),
			'banners'        => array(
				'low'  => self::asset_url( 'plugin-info/banner-772x250.jpg' ),
				'high' => self::asset_url( 'plugin-info/banner-1544x500.jpg' ),
			),
			'sections'       => array(
				'description'  => self::description(),
				'installation' => self::installation(),
				'faq'          => self::faq(),
				'screenshots'  => self::screenshots(),
				'changelog'    => self::changelog(),
				'reviews'      => self::reviews(),
			),
		);
	}

	/** Captions for assets/screenshots/screenshot-N.*, in order. */
	public static function screenshot_captions() {
		return array(
			'Dashboard: articles today, AI spend, the ranked story queue and recent articles with their Rank Math results.',
			'Built-in Rank Math checklist for every article, using the same tests as Rank Math.',
			'Settings: AI engine (OpenRouter) and publishing modes (draft, publish, schedule).',
			'Browse every OpenRouter model with its price and estimated cost per article.',
			'External link controls: followed or nofollow, new tab, quality checks and blocked domains.',
			'RSS feed manager with priorities, live status and include/exclude filters.',
			'Activity log with every fetch, article, SEO repair and error.',
			'Example featured image, generated on your server from your own backgrounds.',
		);
	}

	private static function screenshots() {
		$html = '<ol>';
		foreach ( self::screenshot_captions() as $i => $caption ) {
			$file = self::screenshot_file( $i + 1 );
			if ( ! $file ) {
				continue;
			}
			$src   = self::asset_url( 'screenshots/' . $file );
			$html .= '<li><a href="' . esc_url( $src ) . '" target="_blank" rel="noopener"><img src="' . esc_url( $src ) . '" alt="' . esc_attr( $caption ) . '"></a><p>' . esc_html( $caption ) . '</p></li>';
		}
		return $html . '</ol>';
	}

	/** Asset URL with a file-time stamp, so replaced images show up without a stale cache. */
	private static function asset_url( $rel ) {
		$path = KAW_DIR . 'assets/' . $rel;
		return KAW_URL . 'assets/' . $rel . ( file_exists( $path ) ? '?v=' . filemtime( $path ) : '' );
	}

	private static function screenshot_file( $n ) {
		foreach ( array( 'png', 'jpg' ) as $ext ) {
			if ( file_exists( KAW_DIR . "assets/screenshots/screenshot-{$n}.{$ext}" ) ) {
				return "screenshot-{$n}.{$ext}";
			}
		}
		return '';
	}

	private static function description() {
		return '<p><strong>KooraPress Plugin</strong> watches football RSS feeds, groups reports about the same story from different outlets, and writes one original news article per story with AI through OpenRouter. Developed by <a href="' . esc_url( self::SITE ) . '">Nid Academy</a>.</p>'
			. '<h3>How it works</h3><ol>'
			. '<li><strong>Fetch:</strong> reads your RSS feeds every 30 minutes and filters out live blogs and non-football items.</li>'
			. '<li><strong>Group and rank:</strong> merges reports about the same story and ranks them by freshness, number of sources and your boost keywords.</li>'
			. '<li><strong>Write:</strong> the AI writes a fact-only article from the full source text, in a tight news-desk style, with an anti-copying check.</li>'
			. '<li><strong>Optimize:</strong> fills Rank Math (SEO title, meta description, focus keyword, slug, primary category) and repairs length or title issues automatically.</li>'
			. '<li><strong>Publish:</strong> adds a branded featured image and saves the post as a draft, publishes it, or schedules it.</li></ol>'
			. '<h3>Features</h3><ul>'
			. '<li>Any OpenRouter model, with a built-in model browser showing prices</li>'
			. '<li>Rank Math optimization with a built-in checklist and one-click AI fix</li>'
			. '<li>Branded featured images generated on your server, with no image API or fees</li>'
			. '<li>Internal links to related posts and section pages; source links with nofollow, new-tab and blocked-domain controls</li>'
			. '<li>Daily limits, active hours and a monthly AI budget cap</li>'
			. '<li>Activity log and one-click reset</li></ul>';
	}

	private static function installation() {
		return '<ol>'
			. '<li>Upload the <code>koora-autowriter</code> folder to <code>/wp-content/plugins/</code>, or upload the ZIP under <em>Plugins → Add New → Upload Plugin</em>.</li>'
			. '<li>Activate <strong>KooraPress Plugin</strong> on the Plugins screen.</li>'
			. '<li>Open <strong>KooraPress Plugin → Settings</strong>, paste your OpenRouter API key (from openrouter.ai/keys) and click <em>Load</em> to choose a model.</li>'
			. '<li>Check your sources under <strong>KooraPress Plugin → Feeds</strong>. Five football feeds are added by default.</li>'
			. '<li>On the <strong>Dashboard</strong>, click <em>Write</em> on a story to create a test draft, then click <em>Turn on</em> to start automation.</li></ol>';
	}

	private static function faq() {
		$qa = array(
			'Does it cost anything to run?' => 'The plugin is free. AI writing is billed by OpenRouter per article (about $0.05 with Claude Sonnet, much less with cheaper models). Featured images are generated on your server at no cost. A monthly budget cap stops writing when reached.',
			'Does it copy text or images from the sources?' => 'No. Articles are written in the AI\'s own words from the facts in the sources, and a check rejects any article that copies too much wording. Feed images are never used, because news photos are usually licensed from agencies.',
			'Does it work with Rank Math?' => 'Yes. It fills every Rank Math field and follows Rank Math\'s tests. Rank Math calculates its own score number when you open a post in the editor.',
			'Will it publish without my review?' => 'Only if you choose Publish mode. The default is Draft mode, so every article waits for your review.',
			'Who develops this plugin?' => 'KooraPress Plugin is developed by <a href="' . esc_url( self::SITE ) . '">Nid Academy</a>.',
		);
		$html = '<dl>';
		foreach ( $qa as $q => $a ) {
			$html .= '<dt>' . esc_html( $q ) . '</dt><dd><p>' . wp_kses_post( $a ) . '</p></dd>';
		}
		return $html . '</dl>';
	}

	private static function changelog() {
		$log = array(
			'0.8.1' => array( 'Developer information, plugin details popup with screenshots.', 'Live-blog filter now catches "live updates" style titles.' ),
			'0.8.0' => array( 'Reset button to restore the plugin to a fresh install.' ),
			'0.7.0' => array( 'Power words from Rank Math\'s own list, automatic SEO repair pass, "Fix with AI" button.' ),
			'0.6.0' => array( 'Rank Math optimization: keyword rules, slug length, image alt, primary category, dashboard checklist.' ),
			'0.5.0' => array( 'Redesigned admin screens.' ),
			'0.4.0' => array( 'Branded featured images and external link controls.' ),
			'0.1.0' => array( 'First release.' ),
		);
		$html = '';
		foreach ( $log as $v => $items ) {
			$html .= '<h4>' . esc_html( $v ) . '</h4><ul><li>' . implode( '</li><li>', array_map( 'esc_html', $items ) ) . '</li></ul>';
		}
		return $html;
	}

	private static function reviews() {
		return '<p>No reviews yet.</p><p>Using KooraPress Plugin? Share your feedback with <a href="' . esc_url( self::SITE ) . '" target="_blank" rel="noopener">Nid Academy</a>.</p>';
	}
}
