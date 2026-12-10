<?php
defined( 'ABSPATH' ) || exit;

/**
 * Admin screens: Dashboard, Generate, Automation, Feeds, Schedule, Settings, Logs.
 */
class KAW_Admin {

	const CAP  = 'manage_options';
	const SLUG = 'koora-autowriter';

	/** Help under every Arabic voice picker. */
	const VOICE_HELP = 'Arabic articles only. Sport News: a one-sentence lead with the score and competition, short paragraphs, goals with minutes, round results and quote verbs. Edit it on the Prompts screen.';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_post_kaw_action', array( __CLASS__, 'handle_action' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'admin_body_class', array( __CLASS__, 'body_class' ) );
		add_action( 'wp_ajax_kaw_models', array( __CLASS__, 'ajax_models' ) );
		add_action( 'wp_ajax_kaw_jobs', array( __CLASS__, 'ajax_jobs' ) );
		add_action( 'wp_ajax_kaw_img_test', array( __CLASS__, 'ajax_img_test' ) );
		add_action( 'wp_ajax_kaw_text_test', array( __CLASS__, 'ajax_text_test' ) );
		add_action( 'wp_ajax_kaw_text_models', array( __CLASS__, 'ajax_text_models' ) );
		add_action( 'wp_ajax_kaw_text_key', array( __CLASS__, 'ajax_text_key' ) );
		add_action( 'wp_ajax_kaw_switch_models', array( __CLASS__, 'ajax_switch_models' ) );
		add_action( 'wp_ajax_kaw_feed_titles', array( __CLASS__, 'ajax_feed_titles' ) );
		// Publish scheduled posts WordPress missed (quiet sites, cached pages).
		add_action( 'admin_init', array( 'KAW_Schedule', 'catch_up' ) );
	}

	/**
	 * "Test" button of an image provider: makes one small image with the values
	 * typed in the row (saved key when the box is empty) and returns a preview.
	 */
	public static function ajax_img_test() {
		check_ajax_referer( 'kaw_img_test' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( 'Not allowed.', 403 );
		}
		$id = sanitize_key( $_POST['provider'] ?? '' );
		if ( ! isset( KAW_Images::providers()[ $id ] ) ) {
			wp_send_json_error( 'Unknown provider.' );
		}
		$cfg = KAW_Images::config( $id );
		$key = trim( sanitize_text_field( wp_unslash( $_POST['key'] ?? '' ) ) );
		if ( '' !== $key ) {
			$cfg['key'] = $key;
		}
		if ( isset( $_POST['account'] ) ) {
			$cfg['account'] = preg_replace( '/[^A-Za-z0-9]/', '', wp_unslash( $_POST['account'] ) );
		}
		$model = KAW_Settings::model_id( wp_unslash( $_POST['model'] ?? '' ) );
		$model = $model ? $model : KAW_Images::providers()[ $id ]['model'];
		if ( 'pollinations' !== $id && '' === $cfg['key'] ) {
			wp_send_json_error( 'Enter the key first.' );
		}
		$t0  = microtime( true );
		$img = KAW_Images::call( $id, $model, array(
			'prompt' => 'Editorial photo of an empty football stadium at sunset, green pitch, floodlights, no text, no logos',
			'query'  => 'football stadium',
		), $cfg );
		$secs = round( microtime( true ) - $t0, 1 );
		if ( is_wp_error( $img ) ) {
			wp_send_json_error( $img->get_error_message() . ' (' . $secs . 's)' );
		}
		$gd = @imagecreatefromstring( $img['bytes'] );
		if ( ! $gd ) {
			wp_send_json_error( 'The provider answered, but not with a readable image.' );
		}
		$w     = imagesx( $gd );
		$h     = imagesy( $gd );
		$small = imagescale( $gd, 360 );
		ob_start();
		imagejpeg( $small ? $small : $gd, null, 80 );
		$jpg = ob_get_clean();
		imagedestroy( $gd );
		if ( $small ) {
			imagedestroy( $small );
		}
		wp_send_json_success( array(
			'image'   => 'data:image/jpeg;base64,' . base64_encode( $jpg ),
			'message' => sprintf( 'Works: %d×%d image in %ss with %s.', $w, $h, $secs, $model ? $model : KAW_Images::label( $id ) ) . ( $img['credit'] ? ' ' . $img['credit'] : '' ),
		) );
	}

	/** Settings for a Text AI Test / Load button: the saved ones, with the values typed in the row. */
	private static function typed_text_config( $pid ) {
		$cfg = KAW_Providers::config( $pid );
		$key = trim( sanitize_text_field( wp_unslash( $_POST['key'] ?? '' ) ) );
		if ( '' !== $key ) {
			$cfg['key'] = $key;
		}
		$acc = preg_replace( '/[^A-Za-z0-9]/', '', wp_unslash( $_POST['account'] ?? '' ) );
		if ( '' !== $acc ) {
			$cfg['account'] = $acc;
		}
		if ( isset( $_POST['effort'] ) && in_array( $_POST['effort'], array( 'low', 'medium', 'high' ), true ) ) {
			$cfg['effort'] = sanitize_key( $_POST['effort'] );
		}
		return $cfg;
	}

	/** "Test" button of a Text AI provider: one short JSON request with the values typed in the row. */
	public static function ajax_text_test() {
		check_ajax_referer( 'kaw_text_test' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( 'Not allowed.', 403 );
		}
		$pid = sanitize_key( $_POST['provider'] ?? '' );
		if ( ! in_array( $pid, KAW_Providers::ids(), true ) ) {
			wp_send_json_error( 'Unknown provider.' );
		}
		$cfg   = self::typed_text_config( $pid );
		$model = KAW_Settings::model_id( wp_unslash( $_POST['model'] ?? '' ) );
		if ( ! $model ) {
			list( $dpid, $dmodel ) = KAW_Providers::split( KAW_Providers::primary() );
			$model = $dpid === $pid && '' !== $dmodel ? $dmodel : $cfg['model']; // The default model when it is this provider's.
		}
		if ( ! KAW_Providers::configured( $pid, $cfg ) ) {
			wp_send_json_error( 'cloudflare' === $pid ? 'Enter the account ID and the token first.' : 'Enter the key first.' );
		}
		$msgs = array(
			array( 'role' => 'system', 'content' => 'You answer in JSON only.' ),
			array( 'role' => 'user', 'content' => 'Reply with this JSON object, with the Arabic word for "football" as the value: {"word": "..."}' ),
		);
		$t0 = microtime( true );
		if ( 'openrouter' === $pid ) {
			if ( '' !== trim( (string) ( $_POST['key'] ?? '' ) ) ) {
				wp_send_json_error( 'Save the settings first, then test the OpenRouter key.' );
			}
			$r = KAW_AI::chat( $msgs, array( 'model' => $model, 'max_tokens' => 2000, 'timeout' => 60, 'reasoning' => 'low' ) );
		} else {
			$r = KAW_Providers::chat( $pid, $model, $msgs, array( 'max_tokens' => 2000, 'timeout' => 60, 'reasoning' => 'low', 'temperature' => 0.2 ), $cfg );
		}
		$secs = round( microtime( true ) - $t0, 1 );
		if ( is_wp_error( $r ) ) {
			wp_send_json_error( $r->get_error_message() . ' (' . $secs . 's)' );
		}
		$data = KAW_AI::parse_json( $r['content'] );
		$word = is_array( $data ) && isset( $data['word'] ) && is_string( $data['word'] ) ? $data['word'] : '';
		if ( '' === $word ) {
			wp_send_json_error( sprintf( '%s answered in %ss, but not in JSON, so it cannot write articles: %s', KAW_Providers::nice( $r['model'] ), $secs, mb_substr( $r['content'], 0, 120 ) ) );
		}
		wp_send_json_success( array(
			'message' => sprintf( 'Works: %s answered "%s" in %ss (%d + %d tokens, $%s).', KAW_Providers::nice( $r['model'] ), $word, $secs, $r['usage']['prompt_tokens'], $r['usage']['completion_tokens'], number_format( (float) $r['usage']['cost'], 5 ) ),
		) );
	}

	/** "Load" button of a Text AI provider: its model list. */
	public static function ajax_text_models() {
		check_ajax_referer( 'kaw_text_test' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( 'Not allowed.', 403 );
		}
		$pid = sanitize_key( $_POST['provider'] ?? '' );
		if ( ! in_array( $pid, KAW_Providers::ids(), true ) || 'openrouter' === $pid ) {
			wp_send_json_error( 'Unknown provider.' );
		}
		$list = KAW_Providers::models( $pid, self::typed_text_config( $pid ), true );
		if ( is_wp_error( $list ) ) {
			wp_send_json_error( $list->get_error_message() );
		}
		wp_send_json_success( $list );
	}

	/**
	 * Connect / Replace key / Remove key of a Text AI tile. The key is checked first with a free request
	 * (the provider's model list, or OpenRouter's key info), then saved. Returns the new tile.
	 */
	public static function ajax_text_key() {
		check_ajax_referer( 'kaw_text_test' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( 'Not allowed.', 403 );
		}
		$pid = sanitize_key( $_POST['provider'] ?? '' );
		if ( ! in_array( $pid, KAW_Providers::ids(), true ) ) {
			wp_send_json_error( 'Unknown provider.' );
		}
		if ( KAW_Providers::key_in_config( $pid ) ) {
			wp_send_json_error( 'This key is set in wp-config.php: change it there.' );
		}
		$clear = ! empty( $_POST['remove'] );
		$key   = trim( sanitize_text_field( wp_unslash( $_POST['key'] ?? '' ) ) );
		$acc   = preg_replace( '/[^A-Za-z0-9]/', '', wp_unslash( $_POST['account'] ?? '' ) );
		if ( ! $clear ) {
			if ( '' === $key ) {
				wp_send_json_error( 'Paste the key first.' );
			}
			if ( 'cloudflare' === $pid && '' === $acc && '' === (string) KAW_Providers::config( $pid )['account'] ) {
				wp_send_json_error( 'Enter the account ID too.' );
			}
			$ok = self::check_text_key( $pid, $key, $acc );
			if ( true !== $ok ) {
				wp_send_json_error( $ok );
			}
		}
		// Nothing can write yet: the newly connected provider becomes the writer.
		$first = ! $clear && ! KAW_AI::ready();
		KAW_Settings::save_text_key( $pid, $key, $acc, $clear, $first );
		wp_send_json_success( array(
			'tile'     => self::text_tile( $pid ),
			'first'    => $first,
			'removed'  => $clear,
			'message'  => $clear ? 'Key removed.' : 'Connected.',
		) );
	}

	/** True when the key works, else the reason. Free requests only. */
	private static function check_text_key( $pid, $key, $acc ) {
		if ( 'openrouter' === $pid ) {
			$r = wp_remote_get( 'https://openrouter.ai/api/v1/key', array( 'timeout' => 20, 'headers' => array( 'Authorization' => 'Bearer ' . $key ) ) );
			if ( is_wp_error( $r ) ) {
				return 'Could not reach OpenRouter: ' . $r->get_error_message();
			}
			$code = (int) wp_remote_retrieve_response_code( $r );
			return 200 === $code ? true : ( in_array( $code, array( 401, 403 ), true ) ? 'OpenRouter refused this key.' : 'OpenRouter answered ' . $code . '. Try again.' );
		}
		$cfg = KAW_Providers::config( $pid );
		$cfg['key'] = $key;
		if ( '' !== $acc ) {
			$cfg['account'] = $acc;
		}
		$list = KAW_Providers::models( $pid, $cfg, true );
		return is_wp_error( $list ) ? $list->get_error_message() : true;
	}

	/** Live Generation panel contents (polled by the dashboard while jobs run). */
	public static function ajax_jobs() {
		check_ajax_referer( 'kaw_jobs' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( 'Not allowed.', 403 );
		}
		KAW_Jobs::fail_stale();
		KAW_Jobs::ensure_worker();
		ob_start();
		self::generation_list();
		wp_send_json_success( array( 'html' => ob_get_clean(), 'active' => KAW_Jobs::active_count() ) );
	}

	/** Returns the OpenRouter model list for the settings picker. */
	public static function ajax_models() {
		check_ajax_referer( 'kaw_models' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( 'Not allowed.', 403 );
		}
		$models = KAW_AI::models( ! empty( $_POST['refresh'] ) );
		if ( is_wp_error( $models ) ) {
			wp_send_json_error( $models->get_error_message() );
		}
		wp_send_json_success( $models );
	}

	/**
	 * Model switcher lists (1.1.7): the models of every connected Text AI provider other than OpenRouter,
	 * shaped like OpenRouter's list. 'tier' marks providers with a free allowance (Gemini, Cloudflare).
	 */
	/** Generate → Feed: recent titles from the RSS feeds (1.1.16). */
	public static function ajax_feed_titles() {
		check_ajax_referer( 'kaw_models' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( 'Not allowed.', 403 );
		}
		wp_send_json_success( KAW_Generate::feed_titles() );
	}

	public static function ajax_switch_models() {
		check_ajax_referer( 'kaw_models' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( 'Not allowed.', 403 );
		}
		wp_send_json_success( KAW_AI::provider_models() );
	}

	public static function menu() {
		add_menu_page( 'KooraPress Plugin', 'KooraPress Plugin', self::CAP, self::SLUG, array( __CLASS__, 'page_dashboard' ), 'dashicons-edit-page', 26 );
		add_submenu_page( self::SLUG, 'Dashboard', 'Dashboard', self::CAP, self::SLUG, array( __CLASS__, 'page_dashboard' ) );
		add_submenu_page( self::SLUG, 'Generate', 'Generate', self::CAP, self::SLUG . '-generate', array( __CLASS__, 'page_generate' ) );
		add_submenu_page( self::SLUG, 'Automation', 'Automation', self::CAP, self::SLUG . '-automation', array( __CLASS__, 'page_automation' ) );
		add_submenu_page( self::SLUG, 'RSS Feeds', 'RSS Feeds', self::CAP, self::SLUG . '-feeds', array( __CLASS__, 'page_feeds' ) );
		add_submenu_page( self::SLUG, 'Schedule', 'Schedule', self::CAP, self::SLUG . '-schedule', array( __CLASS__, 'page_schedule' ) );
		add_submenu_page( self::SLUG, 'Settings', 'Settings', self::CAP, self::SLUG . '-settings', array( __CLASS__, 'page_settings' ) );
		add_submenu_page( self::SLUG, 'Prompts', 'Prompts', self::CAP, self::SLUG . '-prompts', array( __CLASS__, 'page_prompts' ) );
		add_submenu_page( self::SLUG, 'Logs', 'Logs', self::CAP, self::SLUG . '-logs', array( __CLASS__, 'page_logs' ) );
	}

	public static function register_settings() {
		register_setting( 'kaw_settings_group', KAW_Settings::OPTION, array( 'sanitize_callback' => array( 'KAW_Settings', 'sanitize' ) ) );
	}

	public static function body_class( $classes ) {
		$page = isset( $_GET['page'] ) ? sanitize_key( $_GET['page'] ) : '';
		return ( 0 === strpos( $page, self::SLUG ) ) ? $classes . ' kaw-page' : $classes;
	}

	public static function assets( $hook ) {
		if ( false === strpos( (string) $hook, self::SLUG ) ) {
			return;
		}
		wp_enqueue_style( 'kaw-admin', KAW_URL . 'assets/admin.css', array(), KAW_VERSION . '.' . filemtime( KAW_DIR . 'assets/admin.css' ) );
		wp_enqueue_script( 'kaw-admin', KAW_URL . 'assets/admin.js', array(), KAW_VERSION . '.' . filemtime( KAW_DIR . 'assets/admin.js' ), true );
		wp_localize_script( 'kaw-admin', 'KAW', array(
			'ajax'      => admin_url( 'admin-ajax.php' ),
			'nonce'     => wp_create_nonce( 'kaw_models' ),
			'jobsNonce' => wp_create_nonce( 'kaw_jobs' ),
			'imgNonce'  => wp_create_nonce( 'kaw_img_test' ),
			'textNonce' => wp_create_nonce( 'kaw_text_test' ),
		) );
	}

	/* ---------- Shared UI pieces ---------- */

	private static function icon( $name ) {
		return '<span class="dashicons dashicons-' . esc_attr( $name ) . '" aria-hidden="true"></span>';
	}

	private static function open_page( $current ) {
		$s    = KAW_Settings::all();
		$tabs = array(
			''            => array( 'Dashboard', 'dashboard' ),
			'-generate'   => array( 'Generate', 'welcome-write-blog' ),
			'-automation' => array( 'Automation', 'controls-repeat' ),
			'-feeds'      => array( 'RSS Feeds', 'rss' ),
			'-schedule'   => array( 'Schedule', 'calendar-alt' ),
			'-settings'   => array( 'Settings', 'admin-generic' ),
			'-prompts'    => array( 'Prompts', 'editor-code' ),
			'-logs'       => array( 'Logs', 'list-view' ),
		);

		list( $mpid, $model ) = KAW_Providers::split( KAW_AI::default_model() );
		$model = 'openrouter' === $mpid ? preg_replace( '#^[^/]+/#', '', $model ) : $model;
		echo '<div class="kaw-app kaw-p' . esc_attr( $current ? $current : '-dashboard' ) . '">';
		echo '<div class="kaw-header"><div class="kaw-brand"><div class="kaw-logo">' . self::icon( 'edit-page' ) . '</div><div><h1>KooraPress Plugin</h1><p>'
			. '<span>' . esc_html( $model ) . '</span>'
			. '<span>' . esc_html( KAW_Lang::is_ar() ? 'Arabic articles' : 'English articles' ) . '</span>'
			. '</p></div></div>';
		echo '<div class="kaw-header-right">';
		foreach ( KAW_Writer::automations() as $aid => $a ) {
			// One switch per automation: shows whether it runs, and a click turns it on or off.
			$on = ! empty( $a['enabled'] );
			echo '<form class="kaw-inline" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="kaw_action"><input type="hidden" name="do" value="toggle_enabled"><input type="hidden" name="which" value="' . esc_attr( $aid ) . '">';
			wp_nonce_field( 'kaw_toggle_enabled' );
			echo '<button type="submit" class="kaw-toggle kaw-auto-switch' . ( $on ? ' is-on' : '' ) . '" role="switch" aria-checked="' . ( $on ? 'true' : 'false' ) . '" title="' . esc_attr( $a['label'] . ( $on ? ' is running. Click to pause it.' : ' is off. Click to turn it on.' ) ) . '">'
				. '<span class="kaw-toggle-track"></span><span class="kaw-auto-name">' . esc_html( $a['label'] ) . '</span><span class="kaw-auto-state">' . ( $on ? 'On' : 'Off' ) . '</span></button></form>';
		}
		echo '</div></div>';
		self::status_bar( $s );

		// Placeholder h1 keeps WP admin notices from jumping above the header.
		echo '<h1 class="screen-reader-text">KooraPress Plugin</h1>';

		echo '<nav class="kaw-tabs">';
		foreach ( $tabs as $suffix => $t ) {
			$active = ( $current === $suffix ) ? ' class="is-active"' : '';
			echo '<a' . $active . ' href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG . $suffix ) ) . '">' . self::icon( $t[1] ) . esc_html( $t[0] ) . '</a>';
		}
		echo '</nav>';

		self::notice();

		if ( ! KAW_AI::ready() && '-settings' !== $current ) {
			echo '<div class="kaw-notice is-warning">' . self::icon( 'warning' ) . '<span>No text AI provider is set up. <a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG . '-settings' ) ) . '">Add a key in Settings → Text AI</a> to start writing articles.</span></div>';
		}
	}

	/** "12:10", "12:10 and 12:30", "09:00, 13:00 and 18:00". */
	private static function and_list( array $t ) {
		$last = array_pop( $t );
		return $t ? implode( ', ', $t ) . ' and ' . $last : (string) $last;
	}

	/** "today at 14:30", "tomorrow at 07:00" or "Wed 9 Dec at 07:00" (site time). */
	private static function when( $ts ) {
		$day = wp_date( 'Y-m-d', $ts );
		$at  = wp_date( 'H:i', $ts );
		if ( wp_date( 'Y-m-d' ) === $day ) {
			return 'today at ' . $at;
		}
		if ( wp_date( 'Y-m-d', time() + DAY_IN_SECONDS ) === $day ) {
			return 'tomorrow at ' . $at;
		}
		return wp_date( 'D j M', $ts ) . ' at ' . $at;
	}

	/**
	 * One plain line under the header on every screen: is automatic writing on, and for each automation
	 * how many articles a day, in which hours, what happens to them and when the next one comes.
	 */
	private static function status_bar( array $s ) {
		$saves = array( 'draft' => 'saved as drafts', 'pending' => 'sent for review', 'publish' => 'published right away', 'schedule' => 'scheduled', 'future' => 'scheduled' );
		$mode  = array( 'feeds' => 'publish_mode', 'keywords' => 'kw_publish_mode' );
		$lines = array();
		$any   = false;
		foreach ( KAW_Writer::automations() as $aid => $a ) {
			if ( empty( $a['enabled'] ) ) {
				$lines[] = '<span class="kaw-status-line is-off"><b>' . esc_html( $a['label'] ) . ':</b> off</span>';
				continue;
			}
			$any   = true;
			$per   = max( 0, (int) $a['per_day'] );
			$today = (int) KAW_Jobs::count_today( $a['source'] );
			$m     = (string) ( $s[ $mode[ $aid ] ] ?? 'draft' );
			if ( ! empty( $a['plan'] ) ) {
				// Posting times decide: each article is written about 45 minutes before its time.
				$slot    = KAW_Schedule::next_plan_slot( $aid );
				$write   = KAW_Schedule::next_write( $aid );
				list( $lo, $hi ) = KAW_Schedule::plan_counts( $aid );
				$text    = $per
					? sprintf( '%1$s %2$s %3$s, at %4$s, scheduled.', $per, 1 === $per ? 'article' : 'articles', $lo === $hi ? 'a day' : 'today', self::and_list( $a['times'] ) )
					: 'No posting times today, scheduled.';
				$lines[] = '<span class="kaw-status-line"><b>' . esc_html( $a['label'] ) . ':</b> ' . esc_html( $text )
					. ( $slot ? ' <strong>Next article written ' . esc_html( self::when( $write ) ) . ', published at ' . esc_html( wp_date( 'H:i', $slot ) ) . '.</strong>' : '' ) . '</span>';
				continue;
			}
			if ( $per && $today >= $per ) {
				$d = new DateTime( 'tomorrow', wp_timezone() );
				$d->setTime( (int) $a['start'], 0 );
				$next = $d->getTimestamp();
			} else {
				$next = (int) KAW_Schedule::next_write( $aid );
			}
			$text    = sprintf( '%1$s of %2$s written today, %3$02d:00–%4$02d:00, %5$s.', $today, $per, (int) $a['start'], min( 24, (int) $a['end'] ), $saves[ $m ] ?? $m );
			$lines[] = '<span class="kaw-status-line"><b>' . esc_html( $a['label'] ) . ':</b> ' . esc_html( $text )
				. ( $next ? ' <strong>Next article ' . esc_html( self::when( $next ) ) . '.</strong>' : '' ) . '</span>';
		}
		echo '<div class="kaw-status' . ( $any ? ' is-on' : '' ) . '"><span class="kaw-status-dot" aria-hidden="true"></span><div>'
			. '<b class="kaw-status-title">' . ( $any ? 'Automatic writing is ON' : 'Automatic writing is OFF' ) . '</b>'
			. ( $any ? '' : '<span class="kaw-status-line">Articles are written only when you use Generate. Turn on News feeds or Keyword list with the switches above.</span>' )
			. implode( '', $lines ) . '</div></div>';
	}

	/**
	 * Server cron job row: "Working" with its last run once the plugin has seen it, otherwise
	 * (or when it stopped) step-by-step setup with the command and a Copy button.
	 */
	private static function cron_help( array $h ) {
		$cmd  = '<div class="kaw-cron-cmd"><code class="kaw-code-block">' . esc_html( $h['command'] ) . '</code>'
			. '<button type="button" class="kaw-btn is-sm" data-kaw-copy="' . esc_attr( $h['command'] ) . '">Copy</button></div>';
		if ( $h['server_ok'] ) {
			return '<span class="kaw-badge is-green">Working</span> <span class="kaw-sub">Last run ' . esc_html( human_time_diff( $h['server_cron'] ) ) . ' ago.</span>'
				. '<details class="kaw-cron-more"><summary>Show the command</summary>' . $cmd . '</details>';
		}
		$state = $h['server_cron']
			? '<span class="kaw-badge is-red">Stopped</span> <span class="kaw-sub">Last run ' . esc_html( human_time_diff( $h['server_cron'] ) ) . ' ago. Check the job in your hosting panel.</span>'
			: '<span class="kaw-badge is-amber">Not set up yet</span> <span class="kaw-sub">Recommended: it makes scheduled posts go out on time.</span>';
		return $state . '<ol class="kaw-cron-steps">'
			. '<li>Open your hosting panel\'s <b>Cron Jobs</b> page. Hostinger: hPanel → Websites → your site → Advanced → Cron Jobs. cPanel: Advanced → Cron Jobs.</li>'
			. '<li>Choose <b>Custom</b> (not PHP).</li>'
			. '<li>In <b>Command to Run</b>, paste this command:' . $cmd . '</li>'
			. '<li>Set <b>Minute</b> to <b>Every 5 minutes (*/5)</b>. Leave Hour, Day, Month and Weekday on <b>Every…</b> (*).</li>'
			. '<li>Click <b>Save</b>. Within 5 minutes this row turns green and says <b>Working</b>.</li>'
			. '</ol>';
	}

	private static function close_page() {
		echo '</div>';
	}

	private static function action_button( $do, $label, $extra = array(), $class = 'kaw-btn', $icon = '' ) {
		echo '<form class="kaw-inline" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="kaw_action"><input type="hidden" name="do" value="' . esc_attr( $do ) . '">';
		foreach ( $extra as $k => $v ) {
			echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
		}
		wp_nonce_field( 'kaw_' . $do );
		echo '<button type="submit" class="' . esc_attr( $class ) . '">' . ( $icon ? self::icon( $icon ) : '' ) . esc_html( $label ) . '</button></form>';
	}

	private static function panel_open( $title, $icon, $sub = '', $right = '' ) {
		echo '<section class="kaw-panel"><div class="kaw-panel-head"><div><h2>' . self::icon( $icon ) . esc_html( $title ) . '</h2>'
			. ( $sub ? '<p>' . esc_html( $sub ) . '</p>' : '' ) . '</div>' . $right . '</div>';
	}

	private static function empty_state( $icon, $title, $text ) {
		echo '<div class="kaw-empty">' . self::icon( $icon ) . '<strong>' . esc_html( $title ) . '</strong>' . esc_html( $text ) . '</div>';
	}

	private static function stat( $label, $value, $suffix = '', $progress = null ) {
		echo '<div class="kaw-strip-item"><div class="kaw-strip-label">' . esc_html( $label ) . '</div>';
		echo '<div class="kaw-strip-value">' . esc_html( $value ) . ( '' !== $suffix ? ' <small>' . esc_html( $suffix ) . '</small>' : '' ) . '</div>';
		if ( null !== $progress ) {
			$pct = max( 0, min( 100, (int) round( $progress * 100 ) ) );
			$cls = $pct >= 100 ? 'is-red' : ( $pct >= 80 ? 'is-amber' : '' );
			echo '<div class="kaw-progress ' . $cls . '"><span style="width:' . $pct . '%"></span></div>';
		}
		echo '</div>';
	}

	private static function status_badge( $status ) {
		$map = array(
			'publish' => array( 'Published', 'is-green' ),
			'future'  => array( 'Scheduled', 'is-blue' ),
			'draft'   => array( 'Draft', '' ),
			'pending' => array( 'Pending', 'is-amber' ),
		);
		$m   = $map[ $status ] ?? array( ucfirst( $status ), '' );
		return '<span class="kaw-badge ' . $m[1] . '">' . esc_html( $m[0] ) . '</span>';
	}

	public static function handle_action() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Not allowed.' );
		}
		$do = sanitize_key( $_POST['do'] ?? '' );
		check_admin_referer( 'kaw_' . $do );

		$back = wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=' . self::SLUG );
		$msg  = '';
		$type = 'success';

		switch ( $do ) {
			case 'fetch':
				$r   = KAW_Fetcher::run();
				$msg = sprintf( 'Fetched %d feeds: %d new items.', $r['feeds'], $r['inserted'] );
				break;

			case 'generate':
				if ( ! KAW_AI::ready() ) {
					$msg  = 'No text AI provider is set up (Settings → Text AI).';
					$type = 'error';
					break;
				}
				$r = KAW_Jobs::enqueue_top( 'top' );
				if ( is_wp_error( $r ) ) {
					$msg  = $r->get_error_message();
					$type = 'error';
				} else {
					$msg = 'Top story queued. It is being written in the background; you can close this page. Follow it under Generation.';
				}
				break;

			case 'generate_custom':
				$payload = KAW_Generate::payload_from_form( (array) ( $_POST['g'] ?? array() ) );
				if ( ! is_wp_error( $payload ) ) {
					// Remember the form choices (not the keyword or text) for next time.
					update_user_meta( get_current_user_id(), 'kaw_generate_last', array_diff_key( $payload, array_flip( array( 'keyword', 'notes', 'extra', 'model', 'img_provider', 'img_model', 'item', 'title' ) ) ) + array( 'internal' => $payload['internal_max'], 'external' => $payload['ext_max'] ) );
					$payload = KAW_Generate::enqueue( $payload );
				}
				if ( is_wp_error( $payload ) ) {
					$msg  = $payload->get_error_message();
					$type = 'error';
				} else {
					$msg = 'Article queued. It is being written in the background; you can close this page and follow it under Generation.';
				}
				break;

			case 'cancel_job':
				$r    = KAW_Jobs::cancel( (int) ( $_POST['job'] ?? 0 ) );
				$msg  = is_wp_error( $r ) ? $r->get_error_message() : 'Stopped. Nothing more is written for this article (an AI reply already on its way is ignored).';
				$type = is_wp_error( $r ) ? 'error' : 'success';
				break;

			case 'delete_job':
				$r    = KAW_Jobs::delete( (int) ( $_POST['job'] ?? 0 ) );
				$msg  = is_wp_error( $r ) ? $r->get_error_message() : 'Removed from the list. Any post it wrote is kept.';
				$type = is_wp_error( $r ) ? 'error' : 'success';
				break;

			case 'clear_jobs':
				$n   = KAW_Jobs::clear_finished();
				$msg = sprintf( '%d finished or failed entries removed from the list. Posts are kept.', $n );
				break;

			case 'kw_upload':
				$text = (string) wp_unslash( $_POST['keywords'] ?? '' );
				if ( ! empty( $_FILES['kw_file']['tmp_name'] ) && is_uploaded_file( $_FILES['kw_file']['tmp_name'] ) ) {
					$ext = strtolower( pathinfo( (string) $_FILES['kw_file']['name'], PATHINFO_EXTENSION ) );
					if ( in_array( $ext, array( 'txt', 'csv' ), true ) && (int) $_FILES['kw_file']['size'] <= 2 * MB_IN_BYTES ) {
						$text .= "\n" . (string) file_get_contents( $_FILES['kw_file']['tmp_name'] );
					} else {
						$msg  = 'Only .txt or .csv files up to 2 MB.';
						$type = 'error';
						break;
					}
				}
				$list = KAW_Keywords::parse( $text );
				if ( ! $list ) {
					$msg  = 'No keywords found. Put one keyword per line.';
					$type = 'error';
					break;
				}
				$r   = KAW_Keywords::add_many( $list );
				$msg = sprintf( '%d keywords added%s.', $r['added'], $r['skipped'] ? sprintf( ', %d skipped (already in the list)', $r['skipped'] ) : '' );
				if ( ! KAW_Settings::get( 'kw_enabled' ) ) {
					$msg .= ' Turn on the Keyword list automation above to have them written.';
				}
				break;

			case 'kw_delete':
				$r    = KAW_Keywords::delete( (int) ( $_POST['id'] ?? 0 ) );
				$msg  = is_wp_error( $r ) ? $r->get_error_message() : 'Keyword removed.';
				$type = is_wp_error( $r ) ? 'error' : 'success';
				break;

			case 'kw_retry':
				$msg = sprintf( '%d failed keywords are back in line.', KAW_Keywords::retry_failed() );
				break;

			case 'kw_clear':
				$st  = sanitize_key( $_POST['status'] ?? '' );
				$msg = sprintf( '%d keywords removed. Written posts are kept.', KAW_Keywords::clear( $st ) );
				break;

			case 'save_prompts':
				$reset = array_map( 'sanitize_key', array_keys( (array) ( $_POST['reset'] ?? array() ) ) );
				$in    = (array) wp_unslash( $_POST['prompt'] ?? array() );
				$in['_outline'] = ! empty( $_POST['outline_on'] );
				KAW_Prompts::save( $in, $reset );
				$msg = $reset ? sprintf( 'Prompts saved; %d reset to the default.', count( $reset ) ) : 'Prompts saved. The next article uses them.';
				break;

			case 'sched_mode':
				$key       = 'keywords' === ( $_POST['which'] ?? '' ) ? 'kw_publish_mode' : 'publish_mode';
				$mode      = 'schedule' === ( $_POST['mode'] ?? '' ) ? 'schedule' : 'publish';
				$s         = KAW_Settings::all();
				$s[ $key ] = $mode;
				update_option( KAW_Settings::OPTION, $s, false );
				$msg = 'schedule' === $mode ? 'Schedule turned on: new articles are published at your posting times.' : 'Schedule turned off: new articles are published as soon as they are written.';
				break;

			case 'sched_publish_now':
				$pid = (int) ( $_POST['post_id'] ?? 0 );
				if ( ! KAW_Schedule::is_ours( $pid ) || 'future' !== get_post_status( $pid ) ) {
					$msg  = 'This post is no longer scheduled.';
					$type = 'error';
					break;
				}
				wp_publish_post( $pid );
				$msg = 'Published: "' . get_the_title( $pid ) . '".';
				break;

			case 'sched_move':
				$pid = (int) ( $_POST['post_id'] ?? 0 );
				$r   = KAW_Schedule::is_ours( $pid ) ? KAW_Schedule::move( $pid, sanitize_text_field( wp_unslash( $_POST['when'] ?? '' ) ) ) : new WP_Error( 'kaw', 'Not an KooraPress Plugin post.' );
				$msg  = is_wp_error( $r ) ? $r->get_error_message() : 'Moved to ' . get_the_date( 'D j M, H:i', $pid ) . '.';
				$type = is_wp_error( $r ) ? 'error' : 'success';
				break;

			case 'sched_unschedule':
				$pid = (int) ( $_POST['post_id'] ?? 0 );
				if ( KAW_Schedule::is_ours( $pid ) ) {
					wp_update_post( array( 'ID' => $pid, 'post_status' => 'draft' ) );
					$msg = 'Unscheduled: it is a draft again.';
				}
				break;

			case 'sched_publish_missed':
				$msg = sprintf( '%d missed posts published.', KAW_Schedule::publish_missed() );
				break;

			case 'retry_job':
				$r    = KAW_Jobs::retry( (int) ( $_POST['job'] ?? 0 ) );
				$msg  = is_wp_error( $r ) ? $r->get_error_message() : 'Queued again. It is being written in the background.';
				$type = is_wp_error( $r ) ? 'error' : 'success';
				break;

			case 'toggle_enabled':
				$key       = 'keywords' === ( $_POST['which'] ?? '' ) ? 'kw_enabled' : 'enabled';
				$label     = 'kw_enabled' === $key ? 'Keyword list' : 'News feeds';
				$s         = KAW_Settings::all();
				$s[ $key ] = empty( $s[ $key ] ) ? 1 : 0;
				update_option( KAW_Settings::OPTION, $s, false );
				$msg = $label . ( $s[ $key ] ? ' automation turned on.' : ' automation turned off.' );
				break;

			case 'add_feed':
				$f = KAW_Feeds::add(
					wp_unslash( $_POST['name'] ?? '' ),
					wp_unslash( $_POST['url'] ?? '' ),
					(int) ( $_POST['priority'] ?? 3 ),
					wp_unslash( $_POST['include'] ?? '' ),
					wp_unslash( $_POST['exclude'] ?? '' )
				);
				if ( $f ) {
					require_once ABSPATH . WPINC . '/feed.php';
					$n   = KAW_Fetcher::fetch_one( $f );
					$msg = sprintf( 'Feed added. Test fetch: %d new items (%s).', $n, KAW_Feeds::get( $f['id'] )['last_status'] ?? '' );
				} else {
					$msg  = 'Invalid feed URL.';
					$type = 'error';
				}
				break;

			case 'delete_feed':
				KAW_Feeds::delete( sanitize_key( $_POST['id'] ?? '' ) );
				$msg = 'Feed removed.';
				break;

			case 'toggle_feed':
				KAW_Feeds::toggle( sanitize_key( $_POST['id'] ?? '' ) );
				$msg = 'Feed updated.';
				break;

			case 'repair_post':
				if ( ! KAW_AI::ready() ) {
					$msg  = 'No text AI provider is set up (Settings → Text AI).';
					$type = 'error';
					break;
				}
				$r = KAW_Writer::repair_post( (int) ( $_POST['post_id'] ?? 0 ) );
				if ( is_wp_error( $r ) ) {
					$msg  = $r->get_error_message();
					$type = 'error';
				} else {
					$msg = sprintf( 'SEO fixed: Rank Math checks %d/%d → %d/%d (cost $%s).', $r['before']['passed'], $r['before']['total'], $r['after']['passed'], $r['after']['total'], number_format( $r['cost'], 3 ) );
				}
				break;

			case 'reset':
				if ( 'RESET' !== trim( wp_unslash( $_POST['confirm'] ?? '' ) ) ) {
					$msg  = 'Nothing was reset. Type RESET in the box to confirm.';
					$type = 'error';
					break;
				}
				$r   = KAW_DB::reset( ! empty( $_POST['keep_key'] ), ! empty( $_POST['trash_drafts'] ) );
				$msg = sprintf(
					'KooraPress Plugin was reset: %d fetched items and %d log entries cleared, settings and feeds restored to defaults%s%s.',
					$r['items'],
					$r['logs'],
					$r['kept_key'] ? ', API key kept' : ', API key removed',
					$r['trashed'] ? sprintf( ', %d drafts moved to Trash', $r['trashed'] ) : ''
				);
				break;

			case 'skip_story':
				$ids = array_map( 'intval', explode( ',', sanitize_text_field( $_POST['ids'] ?? '' ) ) );
				KAW_Selector::mark( $ids, 'skipped', 0, 'skipped manually' );
				$msg = 'Story skipped.';
				break;

			// Up next (1.1.24): change the News feeds automation's coming articles before they are written.
			case 'next_use':
				$r    = KAW_Writer::next_choose( (int) ( $_POST['row'] ?? 0 ), explode( ',', sanitize_text_field( $_POST['ids'] ?? '' ) ) );
				$msg  = is_wp_error( $r ) ? $r->get_error_message() : 'Kept: "' . $r['title'] . '".';
				$type = is_wp_error( $r ) ? 'error' : 'success';
				break;

			case 'next_pick':
				$r    = KAW_Writer::next_choose( (int) ( $_POST['row'] ?? 0 ), array( (int) ( $_POST['item'] ?? 0 ) ), true );
				$msg  = is_wp_error( $r ) ? $r->get_error_message() : 'Swapped in: "' . $r['title'] . '".';
				$type = is_wp_error( $r ) ? 'error' : 'success';
				break;

			case 'next_unpin':
				KAW_Writer::row_set( (int) ( $_POST['row'] ?? 0 ), array( 'ids' => array(), 'title' => '', 'picked' => false ) );
				$msg = 'This article goes back to the top story at writing time.';
				break;

			case 'next_skip':
				KAW_Writer::next_skip( explode( ',', sanitize_text_field( $_POST['ids'] ?? '' ) ) );
				$msg = 'Skipped: this story will not be written.';
				break;

			case 'next_opts':
				$opts = ! empty( $_POST['reset'] ) ? array() : KAW_Writer::next_clean_opts( (array) ( $_POST['next'] ?? array() ) );
				KAW_Writer::row_set( (int) ( $_POST['row'] ?? 0 ), array( 'opts' => $opts ) );
				$msg = $opts ? 'Saved for this article only.' : 'This article uses the automation settings.';
				break;

			case 'next_now':
				$r    = KAW_Writer::write_next_now();
				$msg  = is_wp_error( $r ) ? $r->get_error_message() : 'The next article is being written now. Follow it under Generation.';
				$type = is_wp_error( $r ) ? 'error' : 'success';
				break;

			case 'write_story':
				if ( ! KAW_AI::ready() ) {
					$msg  = 'No text AI provider is set up (Settings → Text AI).';
					$type = 'error';
					break;
				}
				$ids   = array_map( 'intval', explode( ',', sanitize_text_field( $_POST['ids'] ?? '' ) ) );
				$story = KAW_Selector::story_from_ids( $ids );
				if ( ! $story || 'new' !== $story['items'][0]->status ) {
					$msg  = 'This story is no longer in the queue (it may already be queued or written).';
					$type = 'error';
					break;
				}
				$r = KAW_Jobs::enqueue( $story['all_ids'], $story['title'], 'manual' );
				if ( is_wp_error( $r ) ) {
					$msg  = $r->get_error_message();
					$type = 'error';
				} else {
					$msg = 'Queued: "' . $story['title'] . '". It is being written in the background; you can close this page.';
				}
				break;
		}

		set_transient( 'kaw_notice_' . get_current_user_id(), array( $type, $msg ), 60 );
		wp_safe_redirect( $back );
		exit;
	}

	private static function notice() {
		$key = 'kaw_notice_' . get_current_user_id();
		$n   = get_transient( $key );
		if ( $n ) {
			delete_transient( $key );
			$icon = 'success' === $n[0] ? 'yes-alt' : 'dismiss';
			printf( '<div class="kaw-notice is-%s">%s<span>%s</span></div>', esc_attr( $n[0] ), self::icon( $icon ), esc_html( $n[1] ) );
		}
	}

	/* ---------- Dashboard ---------- */

	public static function page_dashboard() {
		global $wpdb;
		$s       = KAW_Settings::all();
		$items   = KAW_DB::items();
		$day     = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
		$fetched = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$items} WHERE fetched_at >= %s", $day ) );
		$waiting = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$items} WHERE status = 'new'" );
		$today   = KAW_Writer::count_today();
		$cost    = KAW_Logger::month_cost();
		$budget  = 0; // 1.1.1: no monthly budget.
		$lf      = (int) get_option( 'kaw_last_fetch' );

		self::open_page( '' );

		echo '<div class="kaw-strip">';
		$cap = 0;
		foreach ( KAW_Writer::automations() as $a ) {
			$cap += $a['enabled'] ? $a['per_day'] : 0;
		}
		self::stat( 'Articles today', $today, $cap ? '/ ' . $cap . ' planned' : 'automations off', $cap ? $today / $cap : null );
		self::stat( 'AI spend this month', '$' . number_format( $cost, 2 ), $budget > 0 ? '/ $' . number_format( $budget, 0 ) : '', $budget > 0 ? $cost / $budget : null );
		self::stat( 'Reports waiting', number_format_i18n( $waiting ), number_format_i18n( $fetched ) . ' fetched today' );
		self::stat( 'Last fetch', $lf ? human_time_diff( $lf ) : 'Never', $lf ? 'ago' : '' );
		echo '</div>';

		echo '<div class="kaw-grid"><div>';

		if ( KAW_Writer::automations()['feeds']['enabled'] ) {
			self::up_next_panel( true );
		}

		// Story queue.
		$stories = KAW_Selector::stories( 12 );
		ob_start();
		echo '<div class="kaw-btn-row">';
		self::action_button( 'fetch', 'Refresh', array(), 'kaw-btn is-sm is-ghost', 'update' );
		self::action_button( 'generate', 'Write top story', array(), 'kaw-btn is-sm is-primary' );
		echo '</div>';
		self::panel_open( 'Story queue', 'star-filled', '', ob_get_clean() );
		echo '<div class="kaw-panel-body is-flush">';
		if ( ! $stories ) {
			self::empty_state( 'rss', 'No fresh stories', 'Click Refresh to check the feeds.' );
		} else {
			foreach ( $stories as $st ) {
				$ids  = implode( ',', $st['all_ids'] );
				$n    = count( $st['sources'] );
				$tone = $st['score'] >= 20 ? 'is-hot' : ( $st['score'] >= 15 ? 'is-warm' : '' );
				echo '<div class="kaw-q-row"><div class="kaw-q-score ' . $tone . '" title="Score">' . esc_html( round( $st['score'] ) ) . '</div>';
				echo '<div class="kaw-q-main"><div class="kaw-q-title">' . esc_html( $st['title'] ) . '</div>';
				echo '<div class="kaw-q-meta">' . esc_html( implode( ' · ', $st['sources'] ) ) . ' · ' . esc_html( self::age( $st['age_h'] ) )
					. ( $n > 1 ? ' · <span class="is-multi">' . $n . ' sources</span>' : '' ) . '</div></div>';
				echo '<div class="kaw-q-actions">';
				self::action_button( 'skip_story', 'Skip', array( 'ids' => $ids ), 'kaw-btn is-sm is-ghost' );
				self::action_button( 'write_story', 'Write', array( 'ids' => $ids ), 'kaw-btn is-sm is-primary' );
				echo '</div></div>';
			}
		}
		echo '</div></section>';

		echo '</div><div>';

		// Live background generation.
		KAW_Jobs::fail_stale();
		KAW_Jobs::ensure_worker();
		self::panel_open( 'Generation', 'update', 'Articles being written in the background', self::clear_jobs_button() );
		echo '<div class="kaw-panel-body is-flush" id="kaw-gen" data-active="' . (int) KAW_Jobs::active_count() . '">';
		self::generation_list();
		echo '</div></section>';

		// Recent articles with their featured images.
		$posts = get_posts( array(
			'post_type'   => 'post',
			'post_status' => array( 'publish', 'future', 'draft', 'pending' ),
			'meta_key'    => '_kaw_generated',
			'numberposts' => 8,
		) );
		self::panel_open( 'Recent articles', 'media-document' );
		echo '<div class="kaw-panel-body is-flush">';
		if ( ! $posts ) {
			self::empty_state( 'edit-page', 'No articles yet', 'Click Write on a story to create the first one.' );
		} else {
			foreach ( $posts as $p ) {
				// 'medium' keeps the 16:9 shape; square crops only show the dark headline side.
				$thumb = get_the_post_thumbnail_url( $p, 'medium' );
				$edit = get_edit_post_link( $p->ID );
				echo '<div class="kaw-r-item">';
				echo $thumb ? '<img class="kaw-r-thumb" src="' . esc_url( $thumb ) . '" alt="" loading="lazy">' : '<span class="kaw-r-thumb"></span>';
				echo '<div class="kaw-r-main"><a class="kaw-r-title" href="' . esc_url( $edit ) . '">' . esc_html( $p->post_title ) . '</a>';
				$seo  = KAW_SEO::checks( $p->ID );
				$pct  = $seo['total'] ? $seo['passed'] / $seo['total'] : 0;
				$tone = $pct >= 0.9 ? 'is-green' : ( $pct >= 0.7 ? 'is-amber' : 'is-red' );
				echo '<div class="kaw-r-meta">' . self::status_badge( $p->post_status ) . '<span>' . esc_html( get_the_date( 'M j, H:i', $p ) ) . '</span></div>';
				echo '<details class="kaw-seo"><summary><span class="kaw-badge ' . $tone . '">Rank Math ' . (int) $seo['passed'] . '/' . (int) $seo['total'] . '</span>'
					. ( $seo['keyword'] ? ' <span class="kaw-seo-kw">' . esc_html( $seo['keyword'] ) . '</span>' : '' ) . '</summary><ul>';
				foreach ( $seo['tests'] as $t ) {
					echo '<li class="' . ( $t['ok'] ? 'is-ok' : 'is-fail' ) . '">' . self::icon( $t['ok'] ? 'yes' : 'no-alt' ) . esc_html( $t['label'] )
						. ( $t['info'] ? ' <em>' . esc_html( $t['info'] ) . '</em>' : '' ) . '</li>';
				}
				echo '</ul>';
				$fixable = ! $seo['tests']['lengthContent']['ok'] || ! $seo['tests']['titleHasPowerWords']['ok'];
				if ( $fixable ) {
					echo '<div class="kaw-seo-fix">';
					self::action_button( 'repair_post', 'Fix length & title with AI', array( 'post_id' => $p->ID ), 'kaw-btn is-sm', 'admin-tools' );
					echo '</div>';
				}
				echo '</details></div></div>';
			}
		}
		echo '</div></section>';

		echo '</div></div>';
		self::close_page();
	}

	/** Rows of the Generation panel (also returned by the AJAX poller). */
	private static function generation_list() {
		$jobs = KAW_Jobs::recent( 8 );
		if ( ! $jobs ) {
			self::empty_state( 'update', 'Nothing in progress', 'Click Write on a story and follow it here.' );
			return;
		}
		$labels  = array(
			'queued'    => array( 'Queued', 'is-amber' ),
			'running'   => array( 'Writing', 'is-blue' ),
			'done'      => array( 'Done', 'is-green' ),
			'failed'    => array( 'Failed', 'is-red' ),
			'cancelled' => array( 'Stopped', '' ),
		);
		$sources = array( 'manual' => 'Manual', 'top' => 'Top story', 'auto' => 'Automation', 'retry' => 'Retry', 'custom' => 'Generate', 'keyword' => 'Bulk keyword' );
		foreach ( $jobs as $j ) {
			$l    = $labels[ $j->status ] ?? array( ucfirst( $j->status ), '' );
			$from = strtotime( ( $j->started_at ? $j->started_at : $j->created_at ) . ' UTC' );
			$to   = $j->finished_at ? strtotime( $j->finished_at . ' UTC' ) : time();
			$secs = max( 0, $to - $from );
			$dur  = $secs >= 60 ? floor( $secs / 60 ) . 'm ' . ( $secs % 60 ) . 's' : $secs . 's';

			echo '<div class="kaw-job is-' . esc_attr( $j->status ) . '"><div class="kaw-job-main">';
			echo '<div class="kaw-job-top"><span class="kaw-badge ' . esc_attr( $l[1] ) . '">' . ( 'running' === $j->status ? '<span class="kaw-spin"></span>' : '' ) . esc_html( $l[0] ) . '</span>'
				. '<span class="kaw-job-src">' . esc_html( $sources[ $j->source ] ?? $j->source ) . '</span></div>';

			if ( 'done' === $j->status && $j->post_id && get_post( $j->post_id ) ) {
				echo '<a class="kaw-job-title" href="' . esc_url( get_edit_post_link( $j->post_id ) ) . '">' . esc_html( get_the_title( $j->post_id ) ) . '</a>';
			} else {
				echo '<div class="kaw-job-title">' . esc_html( $j->title ) . '</div>';
			}

			$meta = array();
			if ( in_array( $j->status, array( 'running', 'queued' ), true ) || ( 'failed' === $j->status && ! in_array( (string) $j->step, array( '', 'Failed', 'Starting' ), true ) ) ) {
				echo self::job_progress( $j ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside.
			}
			if ( 'running' === $j->status || 'queued' === $j->status ) {
				// The progress bar says it all.
			} elseif ( 'done' === $j->status ) {
				$meta[] = 'Written in ' . esc_html( $dur );
				$meta[] = '$' . esc_html( number_format( (float) $j->cost, 3 ) );
				$meta[] = esc_html( get_date_from_gmt( $j->finished_at, 'M j, H:i' ) );
			} elseif ( 'failed' === $j->status ) {
				$meta[] = '<span class="kaw-job-err">' . esc_html( $j->message ) . '</span>';
			}
			if ( $meta ) {
				echo '<div class="kaw-job-meta">' . implode( ' · ', $meta ) . '</div>';
			}
			echo '</div>';

			echo '<div class="kaw-btn-row kaw-job-actions">';
			if ( 'queued' === $j->status || 'running' === $j->status ) {
				self::action_button( 'cancel_job', 'Stop', array( 'job' => $j->id ), 'kaw-btn is-sm is-danger kaw-job-stop', 'controls-pause' );
			} elseif ( 'failed' === $j->status ) {
				self::action_button( 'retry_job', 'Retry', array( 'job' => $j->id ), 'kaw-btn is-sm' );
			}
			if ( 'running' !== $j->status ) {
				self::action_button( 'delete_job', 'Delete', array( 'job' => $j->id ), 'kaw-btn is-sm is-danger', 'trash' );
			}
			echo '</div></div>';
		}
	}

	/**
	 * Stage of the article a job step belongs to (index into job_stages()).
	 * Steps are the texts given to KAW_Jobs::step().
	 */
	private static function job_stage( $step ) {
		$map = array(
			0 => array( 'Finding news', 'Reading the source' ),
			1 => array( 'Sources found', 'Planning', 'Writing the article', 'Writing with another model', 'Trying the next model' ),
			2 => array( 'Article written', 'Improving', 'Rewriting copied' ),
			3 => array( 'Saving the post', 'Checking Rank Math' ),
			4 => array( 'Post saved', 'Creating the featured image', 'Creating image' ),
		);
		foreach ( $map as $i => $starts ) {
			foreach ( $starts as $s ) {
				if ( 0 === strpos( (string) $step, $s ) ) {
					return $i;
				}
			}
		}
		return 0;
	}

	private static function job_stages() {
		return array( 'Sources', 'Writing', 'Polishing', 'Saving', 'Images' );
	}

	/** Segmented progress bar of a queued, running or failed job, with what is happening now. */
	public static function job_progress( $j ) {
		$payload = json_decode( (string) $j->payload, true );
		$stages  = self::job_stages();
		// No images asked for: the last stage is left out.
		if ( is_array( $payload ) && isset( $payload['images'], $payload['featured'] ) && ! (int) $payload['images'] && 'none' === $payload['featured'] ) {
			array_pop( $stages );
		}
		$secs     = max( 0, time() - strtotime( $j->created_at . ' UTC' ) ); // started_at restarts with every request.
		$dur      = $secs >= 60 ? floor( $secs / 60 ) . 'm ' . ( $secs % 60 ) . 's' : $secs . 's';
		$step     = (string) $j->step;
		$resuming = 'queued' === $j->status && $j->started_at;
		$started  = 'running' === $j->status || $resuming || 'failed' === $j->status;
		$cur      = $started ? self::job_stage( $step ) : -1;
		// Between requests the step can be general ("Continuing in a new request"): the saved stage knows better.
		$saved = get_option( 'kaw_job_state_' . (int) $j->id );
		$floor = array( 'story' => 1, 'text' => 2, 'saved' => 4 );
		if ( $started && is_array( $saved ) && isset( $floor[ $saved['stage'] ?? '' ] ) ) {
			$cur = max( $cur, $floor[ $saved['stage'] ] );
		}
		$cur = min( $cur, count( $stages ) - 1 );

		if ( 'failed' === $j->status ) {
			$now = 'Stopped while: ' . ( '' !== $step ? $step : 'starting' );
		} elseif ( $resuming ) {
			$now = 'Continuing in a new request';
		} elseif ( 'queued' === $j->status ) {
			$now = 'Waiting to start';
		} else {
			$now = ( '' !== $step ? $step : 'Starting' ) . '…';
		}

		$html = '<div class="kaw-prog is-' . esc_attr( $j->status ) . '" role="progressbar" aria-valuemin="0" aria-valuemax="' . count( $stages ) . '" aria-valuenow="' . max( 0, $cur ) . '" aria-valuetext="' . esc_attr( $now ) . '"><ol class="kaw-prog-steps">';
		foreach ( $stages as $i => $label ) {
			$state = $i < $cur ? 'is-done' : ( $i === $cur ? 'is-now' : '' );
			$html .= '<li class="kaw-prog-step ' . $state . '"><span class="kaw-prog-bar"></span><span class="kaw-prog-label">' . esc_html( $label ) . '</span></li>';
		}
		$html .= '</ol><div class="kaw-prog-now"><span class="kaw-prog-text" title="' . esc_attr( $now ) . '">' . esc_html( $now ) . '</span>'
			. ( 'failed' !== $j->status && $started ? '<span class="kaw-prog-time">' . esc_html( $dur ) . '</span>' : '' ) . '</div></div>';
		return $html;
	}

	/** "Clear finished" in the Generation panel header (only when there is something to clear). */
	private static function clear_jobs_button() {
		global $wpdb;
		$n = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . KAW_Jobs::table() . " WHERE status IN ('done','failed','cancelled')" );
		if ( ! $n ) {
			return '';
		}
		ob_start();
		self::action_button( 'clear_jobs', 'Clear finished', array(), 'kaw-btn is-sm is-ghost', 'trash' );
		return ob_get_clean();
	}

	private static function age( $hours ) {
		if ( $hours < 1 ) {
			return max( 1, (int) round( $hours * 60 ) ) . 'm ago';
		}
		return ( $hours < 48 ? (int) round( $hours ) . 'h' : (int) round( $hours / 24 ) . 'd' ) . ' ago';
	}

	/* ---------- Form helpers ---------- */

	private static function name( $k ) {
		return esc_attr( KAW_Settings::OPTION . '[' . $k . ']' );
	}

	private static function field( $label, $html, $help = '', $for = '' ) {
		echo '<div class="kaw-field">' . ( $for ? '<label for="' . esc_attr( $for ) . '">' : '<span class="kaw-label">' ) . esc_html( $label ) . ( $for ? '</label>' : '</span>' )
			. '<div>' . $html . ( $help ? '<p class="kaw-help">' . esc_html( $help ) . '</p>' : '' ) . '</div></div>';
	}

	private static function switch_html( $name, $checked, $label ) {
		return '<label class="kaw-switch"><input type="checkbox" name="' . esc_attr( $name ) . '" value="1"' . checked( (bool) $checked, true, false ) . '><span class="track"></span><span>' . esc_html( $label ) . '</span></label>';
	}

	private static function setting_switch( $key, $label ) {
		return self::switch_html( KAW_Settings::OPTION . '[' . $key . ']', KAW_Settings::get( $key ), $label );
	}

	private static function num_html( $name, $value, $min, $max, $step = 1, $id = '' ) {
		return '<input type="number" class="is-short"' . ( $id ? ' id="' . esc_attr( $id ) . '"' : '' ) . ' min="' . esc_attr( $min ) . '" max="' . esc_attr( $max ) . '" step="' . esc_attr( $step ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
	}

	private static function setting_num( $key, $min, $max, $step = 1 ) {
		return self::num_html( KAW_Settings::OPTION . '[' . $key . ']', KAW_Settings::get( $key ), $min, $max, $step, 'kaw-' . $key );
	}

	private static function select_html( $name, array $options, $current, $id = '', $attrs = '' ) {
		$h = '<select name="' . esc_attr( $name ) . '"' . ( $id ? ' id="' . esc_attr( $id ) . '"' : '' ) . $attrs . '>';
		foreach ( $options as $v => $label ) {
			$h .= '<option value="' . esc_attr( $v ) . '"' . selected( (string) $current, (string) $v, false ) . '>' . esc_html( $label ) . '</option>';
		}
		return $h . '</select>';
	}

	private static function segment_html( $name, array $options, $current ) {
		$h = '<div class="kaw-segment">';
		foreach ( $options as $k => $m ) {
			$h .= '<label><input type="radio" name="' . esc_attr( $name ) . '" value="' . esc_attr( $k ) . '"' . checked( (string) $current, (string) $k, false ) . '><strong>' . self::icon( $m[1] ) . esc_html( $m[0] ) . '</strong><span>' . esc_html( $m[2] ) . '</span></label>';
		}
		return $h . '</div>';
	}

	/** OpenRouter model picker (search, prices). $placeholder shows what an empty value means. */
	/**
	 * A select with the chosen provider's logo beside it (1.1.4). $logos: option value => provider id.
	 */
	private static function logo_select( $select, array $logos, $current = '' ) {
		$h = '<div class="kaw-lsel" data-kaw-lsel><span class="kaw-lsel-logo" data-kaw-lsel-logo>' . ( isset( $logos[ $current ] ) ? self::provider_logo( $logos[ $current ], 28 ) : '' ) . '</span>' . $select . '<template data-kaw-lsel-logos>';
		foreach ( $logos as $value => $pid ) {
			$h .= '<span data-value="' . esc_attr( $value ) . '">' . self::provider_logo( $pid, 28 ) . '</span>';
		}
		return $h . '</template></div>';
	}

	/** Option value => image provider id, for logo_select(). */
	private static function image_logos() {
		$out = array();
		foreach ( array_keys( KAW_Images::providers() ) as $pid ) {
			$out[ $pid ] = $pid;
		}
		return $out;
	}

	/**
	 * Text model of Generate and an automation (1.1.14): any connected provider's model, or empty = the default model.
	 * OpenRouter picks are saved as "openrouter::id" so they go first even when they equal OpenRouter's own model.
	 */
	private static function run_model_field( $name, $value, $id ) {
		$def = KAW_Providers::primary();
		$st  = '' !== $def ? KAW_AI::status_of( $def ) : null;
		$msg = '' !== $def ? 'Default model: ' . KAW_Providers::nice( $def ) . ( $st ? ' — ⚠ ' . $st['label'] . ', ' . $st['ago'] : '' ) : 'Default model (no provider connected yet)';
		return self::multi_model_picker( 'model', 'all', (string) $value, array( 'name' => $name, 'id' => $id, 'pin' => true, 'clear' => true, 'empty' => $msg ) );
	}

	private static function model_picker( $name, $value, $id, $placeholder = '' ) {
		return '<div class="kaw-model-picker" data-kaw-model-picker>'
			. '<div class="kaw-model-row"><input type="text" id="' . esc_attr( $id ) . '" data-kaw-model-input autocomplete="off"' . ( '' !== $name ? ' name="' . esc_attr( $name ) . '"' : '' ) . ' value="' . esc_attr( $value ) . '"' . ( $placeholder ? ' placeholder="' . esc_attr( $placeholder ) . '"' : '' ) . '>'
			. '<button type="button" class="kaw-btn" data-kaw-load>' . self::icon( 'download' ) . '<span>Browse</span></button></div>'
			. '<div class="kaw-model-panel" hidden><div class="kaw-model-tools"><input type="search" placeholder="Search models, e.g. claude, gemini, free" data-kaw-search>'
			. '<select data-kaw-sort><option value="name">Sort: name</option><option value="price">Sort: cheapest</option><option value="context">Sort: context</option></select></div>'
			. '<div class="kaw-model-list" data-kaw-list role="listbox"></div><div class="kaw-model-foot" data-kaw-foot></div></div>'
			. '<div class="kaw-model-info" data-kaw-info></div></div>';
	}

	/**
	 * Ordered list of chosen models plus a "Load models" dropdown of OpenRouter's models
	 * (only free or only paid ones). The hidden textarea keeps the saved value, one ID per line.
	 *
	 * @param string $kind 'free' or 'paid'.
	 */
	private static function multi_model_picker( $key, $kind, $value, array $single = array() ) {
		$ids  = array_values( array_filter( preg_split( '/\s+/', (string) $value ) ) );
		if ( $single ) {
			// One model (1.1.14): Default model, and the Text model of Generate / an automation.
			$ids = array_slice( array_map( function ( $id ) {
				return 0 === strpos( $id, 'openrouter::' ) ? substr( $id, 12 ) : $id;
			}, $ids ), 0, 1 );
		}
		$provs = array();
		foreach ( KAW_Providers::ids() as $pid ) {
			if ( KAW_Providers::configured( $pid ) ) {
				$provs[] = array( 'id' => $pid, 'label' => KAW_Providers::label( $pid ) );
			}
		}
		$rows = '';
		foreach ( $ids as $id ) {
			$rows .= '<li class="kaw-mm-row" data-id="' . esc_attr( $id ) . '"><span class="kaw-mm-num"></span><span class="kaw-model-main"><span class="kaw-model-name">' . esc_html( $id ) . '</span><span class="kaw-model-id">' . esc_html( $id ) . '</span></span></li>';
		}
		return '<div class="kaw-multi-picker" data-kaw-multi-picker data-kind="' . esc_attr( $kind ) . '"' . ( $single ? ' data-single="1"' . ( ! empty( $single['pin'] ) ? ' data-pin-or="1"' : '' ) . ( ! empty( $single['clear'] ) ? ' data-allow-empty="1"' : '' ) : '' ) . ' data-providers="' . esc_attr( wp_json_encode( $provs ) ) . '" data-status="' . esc_attr( wp_json_encode( (object) KAW_AI::statuses() ) ) . '">'
			. '<textarea id="' . esc_attr( $single['id'] ?? 'kaw-' . $key ) . '" name="' . esc_attr( $single['name'] ?? KAW_Settings::OPTION . '[' . $key . ']' ) . '" hidden data-kaw-mm-value>' . esc_textarea( implode( "\n", ( $single && ! empty( $single['pin'] ) ) ? array_map( function ( $id ) {
				return false === strpos( $id, '::' ) ? 'openrouter::' . $id : $id;
			}, $ids ) : $ids ) ) . '</textarea>'
			. '<ol class="kaw-mm-list" data-kaw-mm-list>' . $rows . '</ol>'
			. '<p class="kaw-mm-empty" data-kaw-mm-empty' . ( $ids ? ' hidden' : '' ) . '>' . ( $single ? esc_html( $single['empty'] ?? 'No model chosen.' ) : ( 'all' === $kind ? 'No backup models: only the default model is tried.' : ( 'free' === $kind ? 'No models chosen.' : 'No paid models chosen.' ) ) ) . '</p>'
			. '<div class="kaw-mm-bar"><button type="button" class="kaw-btn" data-kaw-mm-load aria-expanded="false">' . self::icon( $single ? 'edit' : ( 'all' === $kind ? 'plus' : 'download' ) ) . '<span>' . ( $single ? ( $ids ? 'Change model' : 'Choose model' ) : ( 'all' === $kind ? 'Add models' : 'Load models' ) ) . '</span></button>'
			. '<span class="kaw-mm-note" data-kaw-mm-note></span></div>'
			. '<div class="kaw-model-panel kaw-mm-panel" hidden><div class="kaw-model-tools"><input type="search" placeholder="' . esc_attr( 'all' === $kind ? 'Search this provider’s models' : ( 'free' === $kind ? 'Search free models, e.g. gemma, llama' : 'Search paid models, e.g. claude, gemini' ) ) . '" data-kaw-search>'
			. '<select data-kaw-mm-prov hidden aria-label="Provider"></select>'
			. '<select data-kaw-sort><option value="name">Sort: name</option>' . ( 'free' !== $kind ? '<option value="price">Sort: cheapest</option>' : '' ) . '<option value="context">Sort: context</option></select>'
			. '<button type="button" class="kaw-btn is-primary" data-kaw-mm-done>Done</button></div>'
			. '<div class="kaw-model-list" data-kaw-list role="listbox" aria-multiselectable="true"></div><div class="kaw-model-foot" data-kaw-foot></div></div>'
			. '</div>';
	}

	/** Image provider select + model box (the model list follows the provider). */
	private static function image_picker( $p_name, $p_value, $m_name, $m_value, $id, $default_label ) {
		$opts = array( '' => $default_label );
		foreach ( KAW_Images::order() as $pid ) {
			$opts[ $pid ] = KAW_Images::label( $pid ) . ( KAW_Images::ready( $pid ) ? '' : ' (not set up)' );
		}
		$def = $p_value ? KAW_Images::config( $p_value )['model'] : '';
		return '<div class="kaw-img-picker" data-kaw-img-picker><div class="kaw-inline-fields">'
			. self::logo_select( self::select_html( $p_name, $opts, $p_value, $id, ' data-kaw-img-provider' ), self::image_logos(), $p_value )
			. '<input type="text" name="' . esc_attr( $m_name ) . '" value="' . esc_attr( $m_value ) . '" data-kaw-img-model autocomplete="off" aria-label="Image model"' . ( $p_value ? '' : ' disabled' )
			. ' placeholder="' . esc_attr( $p_value ? 'Model: ' . $def : 'Model: provider default' ) . '" list="' . esc_attr( $p_value ? 'kaw-models-' . $p_value : '' ) . '">'
			. '</div></div>';
	}

	/** <datalist> of known models per image provider, used by every image picker. */
	private static function image_datalists() {
		foreach ( KAW_Images::providers() as $pid => $p ) {
			echo '<datalist id="kaw-models-' . esc_attr( $pid ) . '" data-default="' . esc_attr( KAW_Images::config( $pid )['model'] ) . '">';
			foreach ( $p['models'] as $m ) {
				echo '<option value="' . esc_attr( $m ) . '"></option>';
			}
			echo '</datalist>';
		}
	}

	/**
	 * Up next (1.1.24): a timeline of the News feeds automation's coming articles, one row per posting
	 * time, each with Keep, Swap, Edit and Skip; Write now on the first. Swap and Edit open a side drawer.
	 */
	private static function up_next_panel( $compact = false ) {
		$t    = KAW_Writer::timeline( $compact ? 3 : 5 );
		$auto = admin_url( 'admin.php?page=' . self::SLUG . '-automation' );
		$sub  = $t['enabled'] ? 'News feeds · ' . $t['per_day'] . ' a day. Top stories are a forecast: the top story at writing time is used unless you keep one.' : 'The News feeds automation is off: nothing is written until you switch it on below.';
		$right = $compact ? '<a class="kaw-btn is-sm is-ghost" href="' . esc_url( $auto ) . '">' . self::icon( 'edit' ) . '<span>Change</span></a>' : '';
		self::panel_open( 'Up next', 'clock', $sub, $right );
		echo '<ol class="kaw-tl' . ( $compact ? ' is-compact' : '' ) . ( $t['enabled'] ? '' : ' is-off' ) . '">';
		foreach ( $t['rows'] as $r ) {
			$st  = $r['story'];
			$i   = (int) $r['row'];
			$ids = $st ? implode( ',', $st['all_ids'] ) : '';
			echo '<li class="kaw-tl-row' . ( 0 === $i ? ' is-next' : '' ) . ( $r['kept'] ? ' is-kept' : '' ) . '">';
			echo '<div class="kaw-tl-time"><strong>' . esc_html( wp_date( 'H:i', $r['write'] ) ) . '</strong><span>' . esc_html( self::day_word( $r['write'] ) ) . '</span>'
				. ( $r['publish'] ? '<em>' . self::icon( 'calendar-alt' ) . 'publishes ' . esc_html( wp_date( 'H:i', $r['publish'] ) ) . '</em>' : '' ) . '</div>';
			echo '<div class="kaw-tl-dot" aria-hidden="true"></div>';
			echo '<div class="kaw-tl-body">';
			if ( ! $st ) {
				echo '<div class="kaw-tl-title is-empty">No story yet</div><div class="kaw-tl-meta">The top story at writing time is used. You can swap one in.</div>';
			} else {
				echo '<div class="kaw-tl-title">' . esc_html( $st['title'] ) . '</div>';
				echo '<div class="kaw-tl-meta">' . esc_html( implode( ' · ', array_slice( $st['sources'], 0, 3 ) ) ) . ' · ' . count( $st['all_ids'] ) . ' reports · ' . esc_html( self::age( $st['age_h'] ) ) . '</div>';
			}
			echo '<div class="kaw-tl-chips">';
			echo '<span class="kaw-chip ' . ( $r['kept'] ? 'is-kept' : 'is-top' ) . '">' . self::icon( $r['kept'] ? 'lock' : 'chart-line' ) . ( $r['kept'] ? ( $r['picked'] ? 'Swapped in' : 'Kept' ) : 'Top story' ) . '</span>';
			foreach ( self::next_opts_bits( $r['opts'] ) as $bit ) {
				echo '<span class="kaw-chip is-opt">' . esc_html( $bit ) . '</span>';
			}
			echo '</div>';
			if ( ! $compact ) {
				echo '<div class="kaw-tl-acts">';
				if ( $st ) {
					if ( $r['kept'] ) {
						self::action_button( 'next_unpin', 'Unkeep', array( 'row' => $i ), 'kaw-btn is-sm is-ghost', 'unlock' );
					} else {
						self::action_button( 'next_use', 'Keep', array( 'row' => $i, 'ids' => $ids ), 'kaw-btn is-sm is-ghost', 'lock' );
					}
				}
				echo '<button type="button" class="kaw-btn is-sm is-ghost" data-kaw-drawer-open="kaw-swap-' . $i . '">' . self::icon( 'randomize' ) . '<span>Swap</span></button>';
				echo '<button type="button" class="kaw-btn is-sm is-ghost" data-kaw-drawer-open="kaw-edit-' . $i . '">' . self::icon( 'admin-settings' ) . '<span>Edit</span></button>';
				if ( $st ) {
					self::action_button( 'next_skip', 'Skip', array( 'ids' => $ids ), 'kaw-btn is-sm is-ghost is-danger', 'dismiss' );
				}
				echo '</div>';
			}
			echo '</div>';
			if ( 0 === $i && $st && $t['enabled'] ) {
				echo '<div class="kaw-tl-now">';
				self::action_button( 'next_now', 'Write now', array(), 'kaw-btn is-sm is-primary', 'controls-play' );
				echo '</div>';
			}
			echo '</li>';
		}
		echo '</ol></section>';

		if ( ! $compact ) {
			foreach ( $t['rows'] as $r ) {
				self::next_drawers( $r );
			}
		}
	}

	/** Swap and Edit drawers of one coming article. */
	private static function next_drawers( array $r ) {
		$i    = (int) $r['row'];
		$o    = $r['opts'];
		$time = wp_date( 'H:i', $r['write'] ) . ' ' . self::day_word( $r['write'] );
		$form = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="kaw-drawer-form"><input type="hidden" name="action" value="kaw_action"><input type="hidden" name="row" value="' . $i . '">';

		// Swap: any feed title of the last 7 days.
		echo '<aside class="kaw-drawer" id="kaw-swap-' . $i . '" hidden aria-label="Swap the story"><div class="kaw-drawer-head"><div><h2>Swap the story</h2><p>Article written ' . esc_html( $time ) . '</p></div><button type="button" class="kaw-btn is-sm is-ghost" data-kaw-drawer-close aria-label="Close">' . self::icon( 'no-alt' ) . '</button></div>';
		echo $form . '<input type="hidden" name="do" value="next_pick">';
		wp_nonce_field( 'kaw_next_pick' );
		echo '<div class="kaw-feedpick" data-kaw-feedpick>'
			. '<input type="hidden" name="item" value="" data-kaw-feedpick-value>'
			. '<p class="kaw-feedpick-chosen" data-kaw-feedpick-chosen hidden></p>'
			. '<button type="button" class="kaw-btn" data-kaw-feedpick-load>' . self::icon( 'rss' ) . '<span>Get titles from feeds</span></button>'
			. '<div class="kaw-feedpick-panel" data-kaw-feedpick-panel hidden><input type="search" class="kaw-feedpick-search" placeholder="Search titles" data-kaw-feedpick-search><ul class="kaw-feedpick-list" data-kaw-feedpick-list></ul></div>'
			. '</div>';
		echo '<p class="kaw-help">Reports about the same news from other outlets are added to it.</p>';
		echo '<div class="kaw-drawer-foot"><button type="button" class="kaw-btn is-ghost" data-kaw-drawer-close>Cancel</button><button type="submit" class="kaw-btn is-primary">' . self::icon( 'yes' ) . '<span>Use this story</span></button></div></form></aside>';

		// Edit: this one article.
		$types = array( '' => 'As in the automation' );
		foreach ( KAW_Generate::types() as $tk => $ty ) {
			$types[ $tk ] = $ty[0];
		}
		echo '<aside class="kaw-drawer" id="kaw-edit-' . $i . '" hidden aria-label="Edit this article"><div class="kaw-drawer-head"><div><h2>Edit this article</h2><p>Only the article written ' . esc_html( $time ) . '. Empty = the automation settings.</p></div><button type="button" class="kaw-btn is-sm is-ghost" data-kaw-drawer-close aria-label="Close">' . self::icon( 'no-alt' ) . '</button></div>';
		echo $form . '<input type="hidden" name="do" value="next_opts">';
		wp_nonce_field( 'kaw_next_opts' );
		self::field( 'Article type', self::select_html( 'next[type]', $types, $o['type'] ?? '', 'kaw-next-type-' . $i ), '', 'kaw-next-type-' . $i );
		self::field( 'Text model', self::run_model_field( 'next[model]', $o['model'] ?? '', 'kaw-next-model-' . $i ), '', 'kaw-next-model-' . $i );
		self::field( 'Featured image', self::select_html( 'next[featured]', array( '' => 'As in the automation' ) + self::featured_modes(), $o['featured'] ?? '', 'kaw-next-featured-' . $i ), '', 'kaw-next-featured-' . $i );
		self::field( 'Images inside', '<div class="kaw-inline-fields"><input type="number" id="kaw-next-images-' . $i . '" name="next[images]" min="0" max="6" placeholder="—" value="' . esc_attr( isset( $o['images'] ) ? (int) $o['images'] : '' ) . '"> images</div>', '', 'kaw-next-images-' . $i );
		self::field( 'Category', wp_dropdown_categories( array(
			'name'              => 'next[category]',
			'id'                => 'kaw-next-category-' . $i,
			'selected'          => (int) ( $o['category'] ?? 0 ),
			'hide_empty'        => false,
			'echo'              => false,
			'show_option_none'  => 'As in the automation',
			'option_none_value' => 0,
		) ), '', 'kaw-next-category-' . $i );
		echo '<div class="kaw-drawer-foot">' . ( $o ? '<button type="submit" name="reset" value="1" class="kaw-btn is-ghost">' . self::icon( 'undo' ) . '<span>Reset</span></button>' : '<button type="button" class="kaw-btn is-ghost" data-kaw-drawer-close>Cancel</button>' )
			. '<button type="submit" class="kaw-btn is-primary">' . self::icon( 'saved' ) . '<span>Save</span></button></div></form></aside>';
	}

	/** "today", "tomorrow" or the weekday (site time). */
	private static function day_word( $ts ) {
		$day = wp_date( 'Y-m-d', $ts );
		if ( wp_date( 'Y-m-d' ) === $day ) {
			return 'today';
		}
		if ( wp_date( 'Y-m-d', time() + DAY_IN_SECONDS ) === $day ) {
			return 'tomorrow';
		}
		return wp_date( 'D j M', $ts );
	}

	/** Short labels of one article's own choices, for its chips. */
	private static function next_opts_bits( array $o ) {
		$bits  = array();
		$types = KAW_Generate::types();
		if ( ! empty( $o['type'] ) ) {
			$bits[] = $types[ $o['type'] ][0] ?? $o['type'];
		}
		if ( ! empty( $o['model'] ) ) {
			$bits[] = KAW_Providers::nice( $o['model'] );
		}
		if ( ! empty( $o['featured'] ) ) {
			$bits[] = self::featured_modes()[ $o['featured'] ] ?? $o['featured'];
		}
		if ( isset( $o['images'] ) ) {
			$bits[] = (int) $o['images'] . ' images inside';
		}
		if ( ! empty( $o['category'] ) ) {
			$c = get_category( (int) $o['category'] );
			if ( $c ) {
				$bits[] = $c->name;
			}
		}
		return $bits;
	}

	private static function featured_modes() {
		return array(
			'branded'    => 'Branded headline (free)',
			'ai_branded' => 'Photo + branded headline',
			'ai'         => 'Photo only (AI or stock)',
			'none'       => 'No featured image',
		);
	}

	/* ---------- Generate ---------- */

	/* ---------- Step-by-step wizard pieces ---------- */

	/** Open one step of a wizard (the script shows one step at a time, with Back / Next). */
	private static function step_open( $title, $desc, $icon, $summary = '', $active = false ) {
		echo '<section class="kaw-panel kaw-step' . ( $active ? ' is-activated' : '' ) . '" data-title="' . esc_attr( $title ) . '"' . ( $summary ? ' data-summary="' . esc_attr( $summary ) . '"' : '' ) . '>';
		if ( $active ) {
			// 1.1.27: the automation is on, so its first step only says so (the tab keeps its name).
			echo '<div class="kaw-step-head is-active">' . self::icon( 'yes-alt' ) . '<div><h2>Automation activated</h2></div>'
				. '<button type="button" class="kaw-btn is-sm is-ghost kaw-unlock" data-kaw-unlock>' . self::icon( 'admin-generic' ) . '<span>Change settings</span></button></div>';
		} else {
			echo '<div class="kaw-step-head">' . self::icon( $icon ) . '<div><h2>' . esc_html( $title ) . '</h2>' . ( $desc ? '<p>' . esc_html( $desc ) . '</p>' : '' ) . '</div></div>';
		}
		echo '<div class="kaw-panel-body is-flush">';
	}

	private static function step_close() {
		echo '</div></section>';
	}

	/** Back / Next buttons and the Save (or Generate) button, tied to $form by id. */
	private static function wizard_foot( $form, $save_label, $finish_label, $save_icon = 'saved' ) {
		echo '<div class="kaw-wfoot">'
			. '<button type="button" class="kaw-btn" data-kaw-prev>' . self::icon( 'arrow-left-alt2' ) . 'Back</button>'
			. '<span class="kaw-wcount" data-kaw-wcount></span>'
			. '<div class="kaw-btn-row">'
			. ( $save_label ? '<button type="submit" form="' . esc_attr( $form ) . '" class="kaw-btn is-ghost" data-kaw-save>' . self::icon( 'saved' ) . esc_html( $save_label ) . '</button>' : '' )
			. '<button type="button" class="kaw-btn is-primary" data-kaw-next>Next' . self::icon( 'arrow-right-alt2' ) . '</button>'
			. '<button type="submit" form="' . esc_attr( $form ) . '" class="kaw-btn is-primary" data-kaw-finish>' . self::icon( $save_icon ) . esc_html( $finish_label ) . '</button>'
			. '</div></div>';
	}

	/** Review step: the script lists the choices of every earlier step here. */
	private static function review_box() {
		echo '<div class="kaw-review" data-kaw-summary></div>';
	}

	/* ---------- Generate ---------- */

	public static function page_generate() {
		$s    = KAW_Settings::all();
		$last = (array) get_user_meta( get_current_user_id(), 'kaw_generate_last', true );
		$v    = function ( $k, $def ) use ( $last ) {
			return array_key_exists( $k, $last ) ? $last[ $k ] : $def;
		};
		self::open_page( '-generate' );
		self::image_datalists();

		echo '<div class="kaw-grid"><div>';
		echo '<div class="kaw-wizard" data-kaw-wizard="generate">';
		echo '<ol class="kaw-wsteps" data-kaw-wnav></ol>';
		echo '<form id="kaw-gen-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="kaw-gen-form">';
		echo '<input type="hidden" name="action" value="kaw_action"><input type="hidden" name="do" value="generate_custom">';
		wp_nonce_field( 'kaw_generate_custom' );

		// 1. Topic.
		self::step_open( 'Topic', 'Write about a keyword, or about a title from your RSS feeds.', 'search' );
		$from = 'feed' === $v( 'from', 'keyword' ) ? 'feed' : 'keyword';
		self::field( 'Write from', self::segment_html( 'g[from]', array(
			'keyword' => array( 'Keyword', 'search', 'A topic you type; facts from your feeds + a news search' ),
			'feed'    => array( 'Feed', 'rss', 'A title from your RSS feeds' ),
		), $from ), '' );
		echo '<div data-kaw-from="keyword"' . ( 'keyword' === $from ? '' : ' hidden' ) . '>';
		self::field( 'Keyword', '<input type="text" id="kaw-g-keyword" name="g[keyword]"' . ( 'keyword' === $from ? ' required' : '' ) . ' maxlength="120" placeholder="e.g. محمد صلاح, Real Madrid vs Barcelona, Premier League title race">', 'The topic and the focus keyword. A short topic works better than a full headline.', 'kaw-g-keyword' );
		$site = KAW_Lang::is_ar() ? 'Arabic' : 'English';
		self::field( 'Language', self::select_html( 'g[language]', array( '' => 'Default (' . $site . ')', 'ar' => 'Arabic', 'en' => 'English' ), $v( 'language', '' ), 'kaw-g-language' ), '', 'kaw-g-language' );
		echo '</div>';
		echo '<div data-kaw-from="feed"' . ( 'feed' === $from ? '' : ' hidden' ) . '>';
		echo '<div class="kaw-field"><label>Feed title</label><div class="kaw-feedpick" data-kaw-feedpick data-kaw-review="— (no title chosen)">'
			. '<input type="hidden" name="g[item]" value="" data-kaw-feedpick-value>'
			. '<p class="kaw-feedpick-chosen" data-kaw-feedpick-chosen hidden></p>'
			. '<button type="button" class="kaw-btn" data-kaw-feedpick-load>' . self::icon( 'rss' ) . '<span>Get titles from feeds</span></button>'
			. '<div class="kaw-feedpick-panel" data-kaw-feedpick-panel hidden><input type="search" class="kaw-feedpick-search" placeholder="Search titles" data-kaw-feedpick-search><ul class="kaw-feedpick-list" data-kaw-feedpick-list></ul></div>'
			. '<p class="kaw-help">Titles fetched from your RSS Feeds in the last 7 days, newest first. The article is written from that report.</p>'
			. '</div></div>';
		echo '</div>';
		self::step_close();

		// 2. AI models.
		self::step_open( 'AI models', 'Leave them as they are to use your default models from Settings.', 'superhero' );
		$nb = count( KAW_AI::backups() );
		$sw = $nb ? sprintf( ' If it fails, your %d backup model%s from Settings → Model switcher %s tried.', $nb, 1 === $nb ? '' : 's', 1 === $nb ? 'is' : 'are' ) : '';
		self::field( 'Text model', self::run_model_field( 'g[model]', '', 'kaw-g-model' ), 'Writes the article.' . $sw, 'kaw-g-model' );
		$def = 'auto' === $s['img_default'] ? 'Default (first ready provider)' : 'Default (' . KAW_Images::label( $s['img_default'] ) . ')';
		self::field( 'Image provider', self::image_picker( 'g[img_provider]', '', 'g[img_model]', '', 'kaw-g-imgp', $def ), 'Makes AI or stock images. If it fails, the next ready provider is used.', 'kaw-g-imgp' );
		self::step_close();

		// 3. Article.
		$types = array();
		foreach ( KAW_Generate::types() as $tk => $t ) {
			$types[ $tk ] = $t[0];
		}
		$sizes = array();
		foreach ( KAW_Generate::sizes() as $zk => $z ) {
			$sizes[ $zk ] = $z[0];
		}
		self::step_open( 'Article', 'Type, voice, length, category and images.', 'text-page' );
		self::field( 'Article type', self::select_html( 'g[type]', $types, $v( 'type', 'news' ), 'kaw-g-type' ), '', 'kaw-g-type' );
		self::field( 'Arabic voice', self::select_html( 'g[voice]', KAW_Settings::arabic_voices(), $v( 'voice', 'default' ), 'kaw-g-voice' ), self::VOICE_HELP, 'kaw-g-voice' );
		self::field( 'Article size', self::select_html( 'g[size]', $sizes, $v( 'size', 'medium' ), 'kaw-g-size' ), 'Longer articles need more source material and cost more.', 'kaw-g-size' );
		self::field( 'Category', wp_dropdown_categories( array(
			'name'              => 'g[category]',
			'id'                => 'kaw-g-category',
			'selected'          => (int) $v( 'category', 0 ),
			'hide_empty'        => false,
			'echo'              => false,
			'show_option_none'  => 'Let the AI choose',
			'option_none_value' => 0,
		) ), '', 'kaw-g-category' );
		self::field( 'Featured image', self::select_html( 'g[featured]', self::featured_modes(), $v( 'featured', $s['auto_featured'] ), 'kaw-g-featured' ), '', 'kaw-g-featured' );
		self::field( 'Images inside the article', '<div class="kaw-inline-fields">' . self::num_html( 'g[images]', (int) $v( 'images', 0 ), 0, 6, 1, 'kaw-g-images' ) . ' images</div>', 'Placed under the subheadings.', 'kaw-g-images' );
		self::field( 'Extra instructions', '<textarea id="kaw-g-extra" rows="3" name="g[extra]" placeholder="Optional, e.g. focus on the tactical side, add a FAQ section"></textarea>', '', 'kaw-g-extra' );
		self::step_close();

		// 4. Links.
		self::step_open( 'Links', 'Links to your own pages and to the news sources.', 'admin-links' );
		self::field( 'Internal links', '<div class="kaw-inline-fields">up to ' . self::num_html( 'g[internal]', (int) $v( 'internal', $s['auto_internal'] ), 0, 5, 1, 'kaw-g-internal' ) . ' links</div>', 'League, team, section pages and related posts.', 'kaw-g-internal' );
		self::field( 'External links', '<div class="kaw-inline-fields">up to ' . self::num_html( 'g[external]', (int) $v( 'external', $s['ext_max'] ), 0, 5, 1, 'kaw-g-external' ) . ' links</div>', 'To the source reports. Only with “Latest news”.', 'kaw-g-external' );
		self::step_close();

		// 5. Review.
		self::step_open( 'Review & generate', 'Check your choices, then generate. The article is written in the background.', 'yes-alt' );
		self::review_box();
		self::field( 'After writing', self::segment_html( 'g[publish_mode]', array(
			'draft'   => array( 'Save as draft', 'edit', 'Review before it goes live' ),
			'publish' => array( 'Publish', 'megaphone', 'Goes live immediately' ),
		), $v( 'publish_mode', 'draft' ) ) );
		self::step_close();

		echo '</form>';
		self::wizard_foot( 'kaw-gen-form', '', 'Generate article', 'controls-play' );
		echo '</div>';

		echo '</div><div>';
		KAW_Jobs::fail_stale();
		KAW_Jobs::ensure_worker();
		self::panel_open( 'Generation', 'update', 'Articles being written in the background', self::clear_jobs_button() );
		echo '<div class="kaw-panel-body is-flush" id="kaw-gen" data-active="' . (int) KAW_Jobs::active_count() . '">';
		self::generation_list();
		echo '</div></section>';
		echo '</div></div>';
		self::close_page();
	}

	/* ---------- Automation ---------- */

	public static function page_automation() {
		$view = ( isset( $_GET['view'] ) && 'keywords' === $_GET['view'] ) ? 'keywords' : 'feeds';
		self::open_page( '-automation' );
		settings_errors();
		self::image_datalists();

		// Two automations, each with its own switch: sub-tabs show which ones are on.
		$base = admin_url( 'admin.php?page=' . self::SLUG . '-automation' );
		echo '<nav class="kaw-subtabs">';
		foreach ( KAW_Writer::automations() as $id => $a ) {
			$url = 'keywords' === $id ? add_query_arg( 'view', 'keywords', $base ) : $base;
			echo '<a class="' . ( $view === $id ? 'is-active' : '' ) . '" href="' . esc_url( $url ) . '">' . self::icon( 'keywords' === $id ? 'editor-ol' : 'rss' ) . esc_html( $a['label'] )
				. '<span class="kaw-badge ' . ( $a['enabled'] ? 'is-green' : '' ) . '">' . ( $a['enabled'] ? 'On' : 'Off' ) . '</span></a>';
		}
		echo '</nav>';

		self::automation_wizard( $view );
		if ( 'feeds' === $view ) {
			self::up_next_panel(); // 1.1.29: under "Automation activated".
		}
		self::close_page();
	}

	/** Settings keys of each automation, so both share one layout. */
	private static function automation_keys( $view ) {
		if ( 'keywords' === $view ) {
			return array(
				'enabled' => 'kw_enabled', 'per_day' => 'kw_per_day', 'start' => 'kw_start', 'end' => 'kw_end',
				'publish' => 'kw_publish_mode', 'target' => 'kw_target_words', 'min' => 'kw_min_words',
				'featured' => 'kw_featured', 'images' => 'kw_images', 'credits' => 'kw_credits',
				'model' => 'kw_model', 'imgp' => 'kw_img_provider', 'imgm' => 'kw_img_model', 'internal' => 'kw_internal',
				'voice' => 'kw_voice',
			);
		}
		return array(
			'enabled' => 'enabled', 'per_day' => 'posts_per_day', 'start' => 'active_start', 'end' => 'active_end',
			'publish' => 'publish_mode', 'target' => 'target_words', 'min' => 'min_words',
			'featured' => 'auto_featured', 'images' => 'auto_images', 'credits' => 'append_credits',
			'model' => 'auto_model', 'imgp' => 'auto_img_provider', 'imgm' => 'auto_img_model', 'internal' => 'auto_internal',
			'voice' => 'auto_voice',
		);
	}

	private static function automation_wizard( $view ) {
		$s    = KAW_Settings::all();
		$opt  = KAW_Settings::OPTION;
		$k    = self::automation_keys( $view );
		$kw   = 'keywords' === $view;
		$form = 'kaw-auto-' . $view;

		// 1.1.28: while the automation is on, only "Automation activated" shows (Change settings opens the steps).
		echo '<div class="kaw-wizard' . ( ! empty( $s[ $k['enabled'] ] ) ? ' is-locked' : '' ) . '" data-kaw-wizard="auto-' . esc_attr( $view ) . '">';
		echo '<ol class="kaw-wsteps" data-kaw-wnav></ol>';

		// 1. Where the articles come from (the keyword list has its own forms, so it sits outside the settings form).
		if ( $kw ) {
			$kc = KAW_Keywords::counts();
			self::step_open( 'Keywords', 'Add the keywords to write about. Each keyword becomes one article.', 'editor-ol', sprintf( '%d in the list · %d waiting · %d written', $kc['all'], $kc['pending'], $kc['done'] ), ! empty( $s[ $k['enabled'] ] ) );
			self::keywords_section();
			self::step_close();
		}

		echo '<form id="' . esc_attr( $form ) . '" method="post" action="options.php">';
		settings_fields( 'kaw_settings_group' );
		echo '<input type="hidden" name="' . self::name( '_section' ) . '" value="' . ( $kw ? 'keywords' : 'automation' ) . '">';

		if ( $kw ) {
			$types = array();
			foreach ( KAW_Generate::types() as $tk => $ty ) {
				$types[ $tk ] = $ty[0];
			}
			self::step_open( 'Keyword articles', 'How each keyword is turned into an article.', 'welcome-write-blog' );
			self::field( 'Article type', self::select_html( $opt . '[kw_type]', $types, $s['kw_type'], 'kaw-kw_type' ), 'Used for every keyword.', 'kaw-kw_type' );
			self::field( 'Facts from', self::segment_html( $opt . '[kw_facts]', array(
				'news' => array( 'Latest news', 'rss', 'Your feeds + a news search' ),
				'none' => array( 'No sources', 'book', 'Evergreen, general knowledge' ),
			), $s['kw_facts'] ), 'Keywords with no recent news fail with “Latest news”; use “No sources” for timeless topics.' );
			self::field( 'Category', wp_dropdown_categories( array(
				'name'              => $opt . '[kw_category]',
				'id'                => 'kaw-kw_category',
				'selected'          => (int) $s['kw_category'],
				'hide_empty'        => false,
				'echo'              => false,
				'show_option_none'  => 'Let the AI choose',
				'option_none_value' => 0,
			) ), '', 'kaw-kw_category' );
			self::field( 'Order', self::select_html( $opt . '[kw_order]', array( 'oldest' => 'In the order uploaded', 'random' => 'Random' ), $s['kw_order'], 'kaw-kw_order' ), '', 'kaw-kw_order' );
			self::step_close();
		} else {
			$feeds = KAW_Feeds::all();
			$on    = count( array_filter( $feeds, function ( $f ) {
				return ! empty( $f['enabled'] );
			} ) );
			self::step_open( 'Feeds', 'Where the stories come from. The top story of your feeds is written each time.', 'rss', '', ! empty( $s[ $k['enabled'] ] ) );
			self::field( 'Your feeds', '<p class="kaw-help" style="margin:8px 0 0"><span class="kaw-badge ' . ( $on ? 'is-green' : 'is-amber' ) . '">' . (int) $on . ' of ' . count( $feeds ) . ' feeds on</span> <a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG . '-feeds' ) ) . '">Manage RSS feeds →</a></p>' );
			self::field( 'Check feeds every', '<div class="kaw-inline-fields">' . self::setting_num( 'fetch_interval', 10, 1440, 5 ) . ' minutes</div>', '', 'kaw-fetch_interval' );
			self::field( 'Ignore reports older than', '<div class="kaw-inline-fields">' . self::setting_num( 'max_item_age', 2, 168 ) . ' hours</div>', '', 'kaw-max_item_age' );
			echo '<details class="kaw-more"><summary>Story filters (optional)</summary>';
			self::field( 'Boost keywords', '<textarea id="kaw-boost" rows="6" name="' . self::name( 'boost_keywords' ) . '">' . esc_textarea( $s['boost_keywords'] ) . '</textarea>', 'One per line. Stories mentioning these rank higher.', 'kaw-boost' );
			self::field( 'Block keywords', '<textarea id="kaw-block" rows="5" name="' . self::name( 'block_keywords' ) . '">' . esc_textarea( $s['block_keywords'] ) . '</textarea>', 'One per line. Reports mentioning these are skipped.', 'kaw-block' );
			echo '</details>';
			self::step_close();
		}

		// AI models.
		self::step_open( 'AI models', 'Leave them empty to use your default models from Settings.', 'superhero' );
		self::field( 'Text model', self::run_model_field( $opt . '[' . $k['model'] . ']', $s[ $k['model'] ], 'kaw-' . $k['model'] ), 'Writes the articles.', 'kaw-' . $k['model'] );
		$def = 'auto' === $s['img_default'] ? 'Default (first ready provider)' : 'Default (' . KAW_Images::label( $s['img_default'] ) . ')';
		self::field( 'Image provider', self::image_picker( $opt . '[' . $k['imgp'] . ']', $s[ $k['imgp'] ], $opt . '[' . $k['imgm'] . ']', $s[ $k['imgm'] ], 'kaw-' . $k['imgp'], $def ), 'Makes AI or stock images. If it fails, the next ready provider is used.', 'kaw-' . $k['imgp'] );
		self::step_close();

		// Article.
		self::step_open( 'Article', 'Voice, length and images of each article.', 'text-page' );
		self::field( 'Arabic voice', self::select_html( $opt . '[' . $k['voice'] . ']', KAW_Settings::arabic_voices(), $s[ $k['voice'] ], 'kaw-' . $k['voice'] ), self::VOICE_HELP, 'kaw-' . $k['voice'] );
		self::field( 'Target length', '<div class="kaw-inline-fields">' . self::setting_num( $k['target'], 150, 3000, 25 ) . ' words</div>', '', 'kaw-' . $k['target'] );
		self::field( 'Minimum length', '<div class="kaw-inline-fields">' . self::setting_num( $k['min'], 100, 3000, 25 ) . ' words</div>', 'Shorter AI output is rejected.', 'kaw-' . $k['min'] );
		self::field( 'Featured image', self::select_html( $opt . '[' . $k['featured'] . ']', self::featured_modes(), $s[ $k['featured'] ], 'kaw-' . $k['featured'] ), '', 'kaw-' . $k['featured'] );
		self::field( 'Images inside the article', '<div class="kaw-inline-fields">' . self::setting_num( $k['images'], 0, 6 ) . ' images</div>', '0 = none.', 'kaw-' . $k['images'] );
		self::field( 'Source credits', self::setting_switch( $k['credits'], 'Add a “Sources:” line with links' ) );
		self::step_close();

		// Links.
		self::step_open( 'Links', 'Links to your own pages and to the news sources. Link rules are in Settings.', 'admin-links' );
		self::field( 'Internal links', '<div class="kaw-inline-fields">up to ' . self::setting_num( $k['internal'], 0, 5 ) . ' links</div>', 'League, team, section pages and related posts.', 'kaw-' . $k['internal'] );
		if ( $kw ) {
			self::field( 'External links', '<div class="kaw-inline-fields">up to ' . self::setting_num( 'kw_ext_max', 0, 5 ) . ' links</div>', 'To the news reports used. 0 = none.', 'kaw-kw_ext_max' );
		} else {
			self::field( 'Source links', self::setting_switch( 'ext_enabled', 'Link to the original source articles' ) );
			self::field( 'External links', '<div class="kaw-inline-fields">up to ' . self::setting_num( 'ext_max', 1, 5 ) . ' links</div>', 'One per outlet.', 'kaw-ext_max' );
		}
		self::step_close();

		// Publishing.
		$plan = KAW_Schedule::plan( $view, true );
		$has   = KAW_Schedule::has_plan( $plan );
		$sched = admin_url( 'admin.php?page=' . self::SLUG . '-schedule' );
		$plan_on = $has && 'schedule' === $s[ $k['publish'] ];
		self::step_open( 'Publishing', 'How many articles, when they are written, and what happens after.', 'calendar-alt' );
		echo '<div class="kaw-pub' . ( $plan_on ? ' is-plan' : '' ) . '"' . ( $has ? ' data-kaw-plan' : '' ) . '>';
		self::field( 'After writing', self::segment_html( $opt . '[' . $k['publish'] . ']', array(
			'draft'    => array( 'Draft', 'edit', 'Review before it goes live' ),
			'publish'  => array( 'Publish', 'megaphone', 'Goes live immediately' ),
			'schedule' => array( 'Schedule', 'clock', 'At your posting times' ),
		), $s[ $k['publish'] ] ) . ( $has ? '' : '<p class="kaw-help kaw-pub-note">No posting times yet: scheduled posts are spaced across the writing hours. <a href="' . esc_url( $sched ) . '">Add posting times →</a></p>' ) );
		// Schedule with posting times: the times decide how many articles and when (read-only here).
		if ( $has ) {
			list( $lo, $hi ) = KAW_Schedule::plan_counts( $view );
			$count = $lo === $hi ? $lo : $lo . '–' . $hi;
			echo '<div class="kaw-pub-plan">';
			$times = KAW_Schedule::plan_summary( $view );
			self::field( 'Articles per day', '<p class="kaw-pub-val" data-kaw-review="' . esc_attr( $count . ' (from your schedule)' ) . '"><strong>' . esc_html( $count ) . '</strong> <span class="kaw-badge">From your schedule</span></p>', 'One article for each posting time.' );
			self::field( 'Posting times', '<p class="kaw-pub-val" data-kaw-review="' . esc_attr( $times ) . '">' . esc_html( $times ) . '</p>'
				. '<p class="kaw-help">Each article is written about 45 minutes before its time, so the news is fresh. <a href="' . esc_url( $sched ) . '">Change on the Schedule page →</a></p>' );
			echo '</div>';
		}
		echo '<div class="kaw-pub-hand">';
		self::field( 'Articles per day', self::setting_num( $k['per_day'], 1, 48 ), '', 'kaw-' . $k['per_day'] );
		self::field( 'Write between', '<div class="kaw-inline-fields">' . self::setting_num( $k['start'], 0, 23 ) . ' and ' . self::setting_num( $k['end'], 1, 24 ) . ' o’clock</div>', 'Site time: ' . wp_timezone_string() . '.' );
		echo '</div></div>';
		self::step_close();

		// Review & turn on.
		self::step_open( 'Review & turn on', 'Check your choices, switch the automation on and save.', 'yes-alt' );
		self::review_box();
		self::field( 'Automation', self::setting_switch( $k['enabled'], $kw ? 'Write articles from my keyword list' : 'Fetch the feeds and write articles' ), 'Runs on its own, next to ' . ( $kw ? 'News feeds' : 'Keyword list' ) . '. You can switch it off any time.' );
		self::step_close();

		echo '</form>';
		self::wizard_foot( $form, 'Save', 'Save & finish' );
		echo '</div>';
	}

	/** Bulk keyword upload and list (own forms: shown in the first step of Bulk keywords). */
	private static function keywords_section() {
		$c      = KAW_Keywords::counts();
		$filter = isset( $_GET['kw'] ) ? sanitize_key( $_GET['kw'] ) : '';
		$filter = in_array( $filter, array( 'pending', 'queued', 'done', 'failed' ), true ) ? $filter : '';
		$base   = admin_url( 'admin.php?page=' . self::SLUG . '-automation&view=keywords' );
		$rows   = KAW_Keywords::rows( $filter, 200 );

		echo '<div class="kaw-kw-step">';
		echo '<form class="kaw-kw-upload" method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="kaw_action"><input type="hidden" name="do" value="kw_upload">';
		wp_nonce_field( 'kaw_kw_upload' );
		echo '<label class="kaw-title" for="kaw-kw-text">Paste keywords, one per line</label><textarea id="kaw-kw-text" name="keywords" rows="6" dir="auto" placeholder="محمد صلاح&#10;ريال مدريد ضد برشلونة&#10;Premier League title race"></textarea>';
		echo '<div class="kaw-kw-upload-row"><label class="kaw-sub" for="kaw-kw-file">or upload a .txt / .csv file</label><input id="kaw-kw-file" type="file" name="kw_file" accept=".txt,.csv,text/plain,text/csv">'
			. '<button type="submit" class="kaw-btn is-primary">' . self::icon( 'upload' ) . 'Add keywords</button></div>';
		echo '<p class="kaw-help">CSV: the first column is used. Up to ' . (int) KAW_Keywords::MAX_UPLOAD . ' at a time. Keywords already in the list are skipped.</p>';
		echo '</form>';

		$tabs = '<div class="kaw-filters">';
		foreach ( array( '' => 'All', 'pending' => 'Waiting', 'queued' => 'Writing', 'done' => 'Written', 'failed' => 'Failed' ) as $fk => $label ) {
			$n     = '' === $fk ? $c['all'] : $c[ $fk ];
			$tabs .= '<a class="' . ( $filter === $fk ? 'is-active' : '' ) . '" href="' . esc_url( $fk ? add_query_arg( 'kw', $fk, $base ) : $base ) . '">' . esc_html( $label ) . ' ' . (int) $n . '</a>';
		}
		$tabs .= '</div>';
		echo '<div class="kaw-kw-listhead"><strong>Your list</strong>' . $tabs . '</div>';
		if ( ! $rows ) {
			self::empty_state( 'editor-ol', $filter ? 'Nothing here' : 'No keywords yet', $filter ? 'No keywords with this status.' : 'Paste or upload keywords above.' );
		} else {
			$labels = array( 'pending' => array( 'Waiting', '' ), 'queued' => array( 'Writing', 'is-blue' ), 'done' => array( 'Written', 'is-green' ), 'failed' => array( 'Failed', 'is-red' ) );
			echo '<div class="kaw-kw-table"><table class="kaw-table"><tbody>';
			foreach ( $rows as $r ) {
				$l = $labels[ $r->status ] ?? array( $r->status, '' );
				echo '<tr><td><div class="kaw-title" dir="auto">' . esc_html( $r->keyword ) . '</div>';
				if ( 'done' === $r->status && $r->post_id && get_post( $r->post_id ) ) {
					echo '<div class="kaw-sub"><a href="' . esc_url( get_edit_post_link( $r->post_id ) ) . '" dir="auto">' . esc_html( get_the_title( $r->post_id ) ) . '</a></div>';
				} elseif ( 'failed' === $r->status && $r->message ) {
					echo '<div class="kaw-sub kaw-job-err">' . esc_html( $r->message ) . '</div>';
				}
				echo '</td><td style="width:1%"><span class="kaw-badge ' . esc_attr( $l[1] ) . '">' . esc_html( $l[0] ) . '</span></td><td style="width:1%">';
				if ( 'queued' !== $r->status ) {
					self::action_button( 'kw_delete', 'Delete', array( 'id' => $r->id ), 'kaw-btn is-sm is-danger' );
				}
				echo '</td></tr>';
			}
			echo '</tbody></table></div>';
		}
		if ( $c['failed'] || $c['done'] || $c['pending'] ) {
			echo '<div class="kaw-btn-row kaw-kw-tools">';
			if ( $c['failed'] ) {
				self::action_button( 'kw_retry', 'Retry failed (' . $c['failed'] . ')', array(), 'kaw-btn is-sm', 'controls-repeat' );
				self::action_button( 'kw_clear', 'Remove failed', array( 'status' => 'failed' ), 'kaw-btn is-sm is-ghost' );
			}
			if ( $c['done'] ) {
				self::action_button( 'kw_clear', 'Remove written', array( 'status' => 'done' ), 'kaw-btn is-sm is-ghost' );
			}
			if ( $c['pending'] ) {
				self::action_button( 'kw_clear', 'Remove waiting', array( 'status' => 'pending' ), 'kaw-btn is-sm is-danger' );
			}
			echo '</div>';
		}
		echo '</div>';
	}

	/* ---------- Schedule ---------- */

	public static function page_schedule() {
		$opt  = KAW_Settings::OPTION;
		$days = KAW_Schedule::days();
		$h    = KAW_Schedule::health();
		self::open_page( '-schedule' );
		settings_errors();

		if ( $h['missed'] ) {
			ob_start();
			self::action_button( 'sched_publish_missed', 'Publish them now', array(), 'kaw-btn is-sm is-primary' );
			echo '<div class="kaw-notice is-warning">' . self::icon( 'warning' ) . '<span>' . esc_html( sprintf( '%d scheduled posts missed their time (WordPress did not run on time).', $h['missed'] ) ) . '</span>' . ob_get_clean() . '</div>';
		}

		// One card per automation, shown as tabs.
		echo '<nav class="kaw-subtabs" data-kaw-sched-tabs>';
		foreach ( KAW_Writer::automations() as $aid => $a ) {
			$on = KAW_Schedule::uses_plan( $aid ) || 'schedule' === KAW_Settings::get( 'keywords' === $aid ? 'kw_publish_mode' : 'publish_mode' );
			echo '<a href="#sched-' . esc_attr( $aid ) . '" data-kaw-sched-tab="' . esc_attr( $aid ) . '">' . self::icon( 'keywords' === $aid ? 'editor-ol' : 'rss' ) . esc_html( $a['label'] )
				. '<span class="kaw-badge ' . ( $on ? 'is-green' : '' ) . '">' . ( $on ? 'On' : 'Off' ) . '</span></a>';
		}
		echo '</nav>';
		foreach ( KAW_Writer::automations() as $aid => $a ) {
			self::schedule_card( $aid, $a, $days );
		}

		echo '<div class="kaw-grid"><div>';
		$posts = KAW_Schedule::upcoming();
		self::panel_open( 'Upcoming posts', 'clock', count( $posts ) . ' scheduled KooraPress Plugin posts' );
		echo '<div class="kaw-panel-body is-flush">';
		if ( ! $posts ) {
			self::empty_state( 'calendar-alt', 'Nothing scheduled', 'Posts appear here when an automation uses “After writing: Schedule”.' );
		} else {
			$labels = array( 'feeds' => 'News feeds', 'keywords' => 'Keyword list', 'manual' => 'Generate' );
			echo '<table class="kaw-table"><thead><tr><th>When</th><th>Post</th><th></th></tr></thead><tbody>';
			foreach ( $posts as $p ) {
				$ts      = strtotime( $p->post_date_gmt . ' UTC' );
				$late    = $ts < time() - MINUTE_IN_SECONDS;
				$profile = (string) get_post_meta( $p->ID, '_kaw_profile', true );
				echo '<tr><td class="kaw-time"><strong>' . esc_html( get_date_from_gmt( $p->post_date_gmt, 'D j M' ) ) . '</strong><br>' . esc_html( get_date_from_gmt( $p->post_date_gmt, 'H:i' ) )
					. ( $late ? ' <span class="kaw-badge is-red">Missed</span>' : '<div class="kaw-sub">in ' . esc_html( human_time_diff( $ts ) ) . '</div>' ) . '</td>';
				echo '<td><a class="kaw-title" dir="auto" href="' . esc_url( get_edit_post_link( $p->ID ) ) . '">' . esc_html( $p->post_title ) . '</a><div class="kaw-sub">' . esc_html( $labels[ $profile ] ?? 'KooraPress Plugin' ) . '</div>';
				echo '<details class="kaw-move"><summary>Move</summary><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="kaw_action"><input type="hidden" name="do" value="sched_move"><input type="hidden" name="post_id" value="' . (int) $p->ID . '">';
				wp_nonce_field( 'kaw_sched_move' );
				echo '<input type="datetime-local" name="when" required value="' . esc_attr( get_date_from_gmt( $p->post_date_gmt, 'Y-m-d\TH:i' ) ) . '"><button type="submit" class="kaw-btn is-sm">Save time</button></form></details></td>';
				echo '<td style="width:1%"><div class="kaw-btn-row kaw-job-actions">';
				self::action_button( 'sched_publish_now', 'Publish now', array( 'post_id' => $p->ID ), 'kaw-btn is-sm is-primary' );
				self::action_button( 'sched_unschedule', 'Unschedule', array( 'post_id' => $p->ID ), 'kaw-btn is-sm is-ghost' );
				echo '</div></td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '</div></section></div><div>';

		self::panel_open( 'Publishing health', 'heart', 'WordPress publishes scheduled posts with its own timer (WP-Cron)' );
		echo '<div class="kaw-panel-body is-flush">';
		self::field( 'Missed posts', $h['missed'] ? '<span class="kaw-badge is-red">' . (int) $h['missed'] . ' missed</span>' : '<span class="kaw-badge is-green">None</span>', 'KooraPress Plugin publishes missed posts automatically when you open the admin or at its next check.' );
		self::field( 'Last automation check', $h['last_tick'] ? esc_html( human_time_diff( $h['last_tick'] ) ) . ' ago' . ( $h['late'] ? ' <span class="kaw-badge is-amber">Late</span>' : '' ) : '<span class="kaw-badge">Not yet</span>', 'Runs every 15 minutes when WordPress\'s timer is working.' );
		if ( $h['server_ok'] ) {
			self::field( 'WP-Cron', '<span class="kaw-badge is-green">Run by your server cron job</span>', 'Scheduled posts and automations run on time, even when nobody visits.' );
		} elseif ( $h['wp_cron_off'] ) {
			self::field( 'WP-Cron', '<span class="kaw-badge is-red">Not running</span>', 'DISABLE_WP_CRON is set, so WordPress only runs its timer from a server cron job, and none has run recently. Set one up below.' );
		} else {
			self::field( 'WP-Cron', '<span class="kaw-badge is-amber">Runs only when someone visits</span>', 'With page caching, visits may not trigger it. A server cron job makes publishing exact.' );
		}
		self::field( 'Server cron job', self::cron_help( $h ) );
		echo '</div></section>';
		echo '</div></div>';
		self::close_page();
	}

	/** One automation's publishing plan: day columns with their times, an add-time bar and Save. */
	private static function schedule_card( $aid, array $a, array $days ) {
		$opt      = KAW_Settings::OPTION;
		$mode_key = 'keywords' === $aid ? 'kw_publish_mode' : 'publish_mode';
		$mode     = KAW_Settings::get( $mode_key );
		$on       = 'schedule' === $mode;
		$plan     = KAW_Schedule::plan( $aid, true );
		$days_on  = KAW_Schedule::days_on( $aid );
		$form     = 'kaw-sched-' . $aid;
		$per_week = 0;
		foreach ( $plan as $w => $times ) {
			$per_week += $days_on[ $w ] ? count( $times ) : 0;
		}

		// Status line.
		$tone = 'info';
		if ( ! $on ) {
			$tone   = 'muted';
			$status = 'Schedule is off: articles are ' . ( 'publish' === $mode ? 'published as soon as they are written.' : 'saved as drafts for you to review.' ) . ' Turn it on to publish at the times below.';
		} elseif ( ! KAW_Schedule::has_plan( $plan ) ) {
			$tone   = 'warn';
			$status = sprintf( 'No posting times yet: posts are spread evenly between %02d:00 and %02d:00. Add times below.', $a['start'], $a['end'] );
		} else {
			$write = KAW_Schedule::next_write( $aid );
			if ( ! $write ) {
				$tone   = 'warn';
				$status = 'The ' . $a['label'] . ' automation is off, so nothing new will be scheduled.';
			} else {
				$slot   = KAW_Schedule::next_slot( KAW_Schedule::plan( $aid ), null, $write + 5 * MINUTE_IN_SECONDS );
				$status = sprintf( 'Next article is written around %s and goes live at %s.', wp_date( 'D H:i', $write ), wp_date( 'D H:i', $slot ) );
			}
		}

		echo '<section class="kaw-panel kaw-sched' . ( $on ? '' : ' is-paused' ) . '" id="sched-' . esc_attr( $aid ) . '" data-kaw-sched="' . esc_attr( $aid ) . '">';

		// Header: title + count on the left, the on/off switch on the right.
		echo '<div class="kaw-sched-head"><div class="kaw-sched-title">' . self::icon( 'calendar-alt' ) . '<div><h2>' . esc_html( $a['label'] ) . ' schedule</h2>'
			. '<p><span data-kaw-week-count>' . esc_html( sprintf( '%d posting %s a week', $per_week, 1 === $per_week ? 'time' : 'times' ) ) . '</span> · site time ' . esc_html( wp_timezone_string() ) . '</p></div></div>';
		echo '<button type="submit" form="kaw-sched-mode-' . esc_attr( $aid ) . '" class="kaw-toggle ' . ( $on ? 'is-on' : '' ) . '" title="' . esc_attr( $on ? 'Turn off: publish right away instead' : 'Turn on: publish at these times' ) . '"><span class="kaw-toggle-track"></span><span>' . ( $on ? 'Schedule on' : 'Schedule off' ) . '</span></button></div>';
		echo '<div class="kaw-sched-info is-' . esc_attr( $tone ) . '">' . self::icon( 'warn' === $tone ? 'warning' : 'info-outline' ) . '<span>' . esc_html( $status ) . '</span>'
			. ( ( 'warn' === $tone && ! KAW_Schedule::next_write( $aid ) && $on && KAW_Schedule::has_plan( $plan ) ) ? ' <a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG . '-automation' . ( 'keywords' === $aid ? '&view=keywords' : '' ) ) ) . '">Turn the automation on →</a>' : '' ) . '</div>';

		echo '<form id="' . esc_attr( $form ) . '" method="post" action="options.php">';
		settings_fields( 'kaw_settings_group' );
		echo '<input type="hidden" name="' . self::name( '_section' ) . '" value="schedule"><input type="hidden" name="' . self::name( '_auto' ) . '" value="' . esc_attr( $aid ) . '">';

		$today = (int) wp_date( 'w' );
		echo '<div class="kaw-week">';
		foreach ( $days as $w ) {
			$name = KAW_Schedule::day_name( $w );
			echo '<div class="kaw-day' . ( $w === $today ? ' is-today' : '' ) . ( $days_on[ $w ] ? '' : ' is-off' ) . '" data-day="' . (int) $w . '">';
			echo '<div class="kaw-day-head"><span class="kaw-day-name" title="' . esc_attr( $name ) . '">' . esc_html( mb_substr( $name, 0, 3 ) ) . ( $w === $today ? '<em>Today</em>' : '' ) . '</span>'
				. '<label class="kaw-mini-switch" title="' . esc_attr( 'Publish on ' . $name ) . '"><input type="checkbox" name="' . esc_attr( $opt . '[sched_on][' . $aid . '][' . $w . ']' ) . '" value="1"' . checked( $days_on[ $w ], true, false ) . ' data-kaw-day-toggle><span></span></label></div>';
			echo '<input type="hidden" name="' . esc_attr( $opt . '[sched_plan][' . $aid . '][' . $w . ']' ) . '" value="' . esc_attr( implode( ', ', $plan[ $w ] ) ) . '" data-kaw-day-times>';
			echo '<div class="kaw-day-slots" data-kaw-slots></div>';
			echo '<div class="kaw-day-add"><button type="button" class="kaw-day-plus" data-kaw-day-plus>+ Add</button><input type="time" step="300" data-kaw-day-time hidden aria-label="' . esc_attr( 'New time on ' . $name ) . '"></div>';
			echo '</div>';
		}
		echo '</div>';

		// Add the same time to several days.
		$day_opts = '<option value="all">every day</option><option value="on">every day that is on</option>';
		foreach ( $days as $w ) {
			$day_opts .= '<option value="' . (int) $w . '">' . esc_html( KAW_Schedule::day_name( $w ) ) . '</option>';
		}
		$hours = '';
		for ( $h = 1; $h <= 12; $h++ ) {
			$hours .= '<option value="' . $h . '"' . selected( 9, $h, false ) . '>' . sprintf( '%02d', $h ) . '</option>';
		}
		$mins = '';
		for ( $m = 0; $m < 60; $m += 5 ) {
			$mins .= '<option value="' . $m . '">' . sprintf( '%02d', $m ) . '</option>';
		}
		echo '<div class="kaw-sched-bar">'
			. '<div class="kaw-sched-add"><span>Add</span>'
			. '<span class="kaw-timepick"><select data-kaw-add-hour aria-label="Hour">' . $hours . '</select><b>:</b><select data-kaw-add-min aria-label="Minute">' . $mins . '</select><select data-kaw-add-ampm aria-label="AM or PM"><option value="am">AM</option><option value="pm">PM</option></select></span>'
			. '<span>to</span><select data-kaw-add-day aria-label="Day">' . $day_opts . '</select>'
			. '<button type="button" class="kaw-btn" data-kaw-add-slot>' . self::icon( 'plus-alt2' ) . 'Add time</button></div>'
			. '<button type="button" class="kaw-link-btn is-danger" data-kaw-clear-all>' . self::icon( 'trash' ) . 'Clear all</button></div>';

		echo '<div class="kaw-sched-foot"><span class="kaw-sub">' . self::icon( 'update' ) . 'Posts already scheduled move to the new times when you save.</span>'
			. '<button type="submit" class="kaw-btn is-primary">' . self::icon( 'saved' ) . 'Save schedule</button></div>';
		echo '</form>';

		// Separate form for the on/off switch (forms can't be nested).
		echo '<form id="kaw-sched-mode-' . esc_attr( $aid ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" hidden>';
		echo '<input type="hidden" name="action" value="kaw_action"><input type="hidden" name="do" value="sched_mode"><input type="hidden" name="which" value="' . esc_attr( $aid ) . '"><input type="hidden" name="mode" value="' . ( $on ? 'publish' : 'schedule' ) . '">';
		wp_nonce_field( 'kaw_sched_mode' );
		echo '</form>';
		echo '</section>';
	}

	/* ---------- RSS feeds ---------- */

	public static function page_feeds() {
		self::open_page( '-feeds' );
		self::feeds_section();
		self::close_page();
	}

	/** RSS feed list and the add-feed form (own forms, so below the settings form). */
	private static function feeds_section() {
		$feeds = KAW_Feeds::all();
		echo '<div class="kaw-grid"><div>';
		ob_start();
		self::action_button( 'fetch', 'Fetch now', array(), 'kaw-btn is-sm is-ghost', 'update' );
		self::panel_open( 'RSS feeds', 'rss', count( $feeds ) . ' feeds · higher priority sources lead each story', ob_get_clean() );
		echo '<div class="kaw-panel-body is-flush">';
		if ( ! $feeds ) {
			self::empty_state( 'rss', 'No feeds yet', 'Add your first RSS source on the right.' );
		} else {
			echo '<table class="kaw-table"><thead><tr><th>Source</th><th class="kaw-hide-sm">Priority</th><th class="kaw-hide-sm">Status</th><th></th></tr></thead><tbody>';
			foreach ( $feeds as $f ) {
				$on     = ! empty( $f['enabled'] );
				$status = $f['last_status'] ?? '';
				$ok     = 0 === strpos( $status, 'ok' );
				echo '<tr' . ( $on ? '' : ' class="is-muted"' ) . '><td><div class="kaw-title">' . esc_html( $f['name'] ) . '</div><div class="kaw-url">' . esc_html( $f['url'] ) . '</div>';
				if ( $f['include'] || $f['exclude'] ) {
					echo '<div class="kaw-story-meta">';
					if ( $f['include'] ) {
						echo '<span class="kaw-badge is-green">+ ' . esc_html( $f['include'] ) . '</span>';
					}
					if ( $f['exclude'] ) {
						echo '<span class="kaw-badge is-red">− ' . esc_html( $f['exclude'] ) . '</span>';
					}
					echo '</div>';
				}
				echo '</td><td class="kaw-hide-sm"><span class="kaw-prio" title="Priority ' . (int) $f['priority'] . '">';
				for ( $i = 1; $i <= 5; $i++ ) {
					echo '<i class="' . ( $i <= (int) $f['priority'] ? 'on' : '' ) . '"></i>';
				}
				echo '</span></td><td class="kaw-hide-sm">';
				if ( ! $on ) {
					echo '<span class="kaw-badge">Paused</span>';
				} elseif ( ! $status ) {
					echo '<span class="kaw-badge">Not fetched</span>';
				} else {
					echo '<span class="kaw-badge ' . ( $ok ? 'is-green' : 'is-red' ) . '" title="' . esc_attr( $status ) . '">' . ( $ok ? esc_html( preg_replace( '/^ok \((.*)\)$/', '$1', $status ) ) : 'Error' ) . '</span>';
					if ( ! empty( $f['last_fetch'] ) ) {
						echo '<div class="kaw-sub">' . esc_html( human_time_diff( $f['last_fetch'] ) ) . ' ago</div>';
					}
				}
				echo '</td><td style="width:1%"><div class="kaw-btn-row">';
				self::action_button( 'toggle_feed', $on ? 'Pause' : 'Enable', array( 'id' => $f['id'] ), 'kaw-btn is-sm' );
				self::action_button( 'delete_feed', 'Delete', array( 'id' => $f['id'] ), 'kaw-btn is-sm is-danger' );
				echo '</div></td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '</div></section></div><div>';

		self::panel_open( 'Add a feed', 'plus-alt2', 'It will be test-fetched right away' );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="kaw_action"><input type="hidden" name="do" value="add_feed">';
		wp_nonce_field( 'kaw_add_feed' );
		echo '<div class="kaw-panel-body" style="display:grid;gap:14px">';
		echo '<div><label class="kaw-title" for="kaw-name">Name</label><input id="kaw-name" type="text" name="name" placeholder="e.g. Marca English" required></div>';
		echo '<div><label class="kaw-title" for="kaw-url">RSS URL</label><input id="kaw-url" type="url" name="url" placeholder="https://…/rss.xml" required></div>';
		echo '<div><label class="kaw-title" for="kaw-prio">Priority</label>' . self::select_html( 'priority', array( 5 => '5 · Most trusted', 4 => '4', 3 => '3 · Normal', 2 => '2', 1 => '1 · Filler' ), 3, 'kaw-prio' ) . '</div>';
		echo '<div><button type="submit" class="kaw-btn is-primary">' . self::icon( 'plus' ) . 'Add feed and test</button></div>';
		echo '</div></form></section>';
		echo '</div></div>';
	}

	/* ---------- Settings ---------- */

	public static function page_settings() {
		$s   = KAW_Settings::all();
		$opt = KAW_Settings::OPTION;
		self::open_page( '-settings' );
		settings_errors();

		echo '<form method="post" action="options.php" autocomplete="off">';
		settings_fields( 'kaw_settings_group' );
		echo '<input type="hidden" name="' . self::name( '_section' ) . '" value="settings">';

		// Text AI: full width, above the two columns.
		self::text_ai_panel( $s );

		echo '<div class="kaw-grid-2"><div>';

		// Model switcher.
		self::switcher_panel( $s );

		// Default models.
		self::panel_open( 'Default image provider', 'star-filled', 'Used everywhere unless Generate or Automation picks another one. The text model is set in each Text AI provider above.' );
		echo '<div class="kaw-panel-body is-flush">';
		$opts = array( 'auto' => 'Automatic: first ready provider in your order' );
		foreach ( KAW_Images::order() as $pid ) {
			$opts[ $pid ] = KAW_Images::label( $pid ) . ( KAW_Images::ready( $pid ) ? '' : ' (not set up)' );
		}
		self::field( 'Image provider', self::logo_select( self::select_html( $opt . '[img_default]', $opts, $s['img_default'], 'kaw-img_default' ), self::image_logos(), $s['img_default'] ), 'Each provider’s default image model is set in its row under Image providers.', 'kaw-img_default' );
		echo '</div></section>';

		// Writing defaults.
		self::panel_open( 'Writing defaults', 'text-page', 'Used by Generate and Automation' );
		echo '<div class="kaw-panel-body is-flush">';
		$site = 0 === strpos( get_locale(), 'ar' ) ? 'Arabic' : 'English';
		self::field( 'Article language', self::select_html( $opt . '[language]', array( 'auto' => 'Same as the site (' . $site . ')', 'ar' => 'Arabic', 'en' => 'English' ), $s['language'], 'kaw-language' ), 'Feeds can stay in English: the AI reads them and writes in this language. Arabic adds Arabic SEO rules, power words and Arabic featured images.', 'kaw-language' );
		self::field( 'Author', wp_dropdown_users( array( 'name' => $opt . '[author_id]', 'id' => 'kaw-author', 'selected' => $s['author_id'], 'echo' => false, 'capability' => array( 'edit_posts' ) ) ), '', 'kaw-author' );
		self::field( 'Fallback category', wp_dropdown_categories( array( 'name' => $opt . '[default_category]', 'id' => 'kaw-cat', 'selected' => $s['default_category'], 'hide_empty' => false, 'echo' => false ) ), 'The AI picks from existing categories; this is used when none match.', 'kaw-cat' );
		self::field( 'Site voice', '<textarea id="kaw-voice" rows="3" name="' . self::name( 'site_voice' ) . '">' . esc_textarea( $s['site_voice'] ) . '</textarea>', 'The tone the AI writes in.', 'kaw-voice' );
		echo '</div></section>';


		echo '</div><div>';

		// Image providers.
		$ready = count( KAW_Images::available() );
		self::panel_open( 'Image providers', 'format-image', $ready . ' ready · tried from top to bottom; use the arrows to change the order' );
		echo '<div class="kaw-panel-body is-flush kaw-providers" data-kaw-providers>';
		$cat = KAW_Images::providers();
		foreach ( KAW_Images::order() as $pid ) {
			self::provider_row( $pid, $cat[ $pid ] );
		}
		echo '</div></section>';

		// Failover.
		self::panel_open( 'Image failover', 'randomize', 'What happens when a provider fails, so generation never stops' );
		echo '<div class="kaw-panel-body is-flush">';
		self::field( 'Failover', self::setting_switch( 'img_failover', 'When a provider fails, switch to the next ready one' ), 'Off = only the chosen provider is used.' );
		self::field( 'Attempts per provider', self::select_html( $opt . '[img_retries]', array( 1 => '1 (switch at once)', 2 => '2', 3 => '3' ), $s['img_retries'], 'kaw-img_retries' ), '', 'kaw-img_retries' );
		self::field( 'When every provider fails', self::select_html( $opt . '[img_final]', array( 'branded' => 'Use the branded headline image', 'none' => 'Publish without that image' ), $s['img_final'], 'kaw-img_final' ), 'The article is always saved; only the image is replaced or left out.', 'kaw-img_final' );
		echo '</div></section>';


		// Link rules.
		self::panel_open( 'Link rules', 'admin-links', 'How links to other sites are written' );
		echo '<div class="kaw-panel-body is-flush">';
		self::field( 'Link type', self::segment_html( $opt . '[ext_rel]', array(
			'follow'   => array( 'Followed', 'admin-links', 'Standard citation link' ),
			'nofollow' => array( 'Nofollow', 'hidden', 'Passes no SEO value' ),
		), $s['ext_rel'] ) );
		self::field( 'Behavior', self::setting_switch( 'ext_new_tab', 'Open in a new tab' ) . '<br>' . self::setting_switch( 'ext_no_lead', 'Keep out of the opening paragraph' ) );
		self::field( 'Quality checks', self::setting_switch( 'ext_skip_video', 'Skip video pages' ) . '<br>' . self::setting_switch( 'ext_check_live', 'Only link pages that load (skip dead links)' ) );
		self::field( 'Never link to', '<textarea id="kaw-ext-block" rows="3" name="' . self::name( 'ext_block_domains' ) . '" placeholder="e.g. 90min.com">' . esc_textarea( $s['ext_block_domains'] ) . '</textarea>', 'One domain per line. Subdomains are included. Those sources are still used for facts, just not linked.', 'kaw-ext-block' );
		self::field( 'My links', self::my_links_editor( (array) $s['my_links'] ), 'Your own external links (official club sites, stats pages, partners, your other sites). A link is offered to the AI when the story mentions one of its topic words; write them in Arabic and English, separated by commas.' );
		self::field( 'My links per article', '<div class="kaw-inline-fields">up to ' . self::setting_num( 'my_links_max', 0, 5 ) . ' links '
			. self::select_html( KAW_Settings::OPTION . '[my_links_count]', array( 'extra' => 'on top of the source links', 'shared' => 'within the external link limit' ), $s['my_links_count'], 'kaw-my_links_count' ) . '</div>', '0 = never use them.', 'kaw-my_links_max' );
		echo '</div></section>';
		echo '</div></div>';
		echo '<div class="kaw-savebar"><span>Keys are stored in your database, never in files. Leave a key box empty to keep the saved key.</span><button type="submit" class="kaw-btn is-primary">' . self::icon( 'saved' ) . 'Save settings</button></div>';
		echo '</form>';

		self::reset_panel();
		self::close_page();
	}

	/** Settings → Model switcher: when a model fails, the next one is tried by itself. */
	private static function switcher_panel( array $s ) {
		$opt   = KAW_Settings::OPTION;
		$modes = KAW_AI::switch_modes();
		self::panel_open( 'Model switcher', 'update', 'Backup models, tried in order when the default model fails' );
		echo '<div class="kaw-panel-body is-flush">';

		self::field( 'If the default model fails, try', self::multi_model_picker( 'switch_list', 'all', $s['switch_list'] ), 'Tried from top to bottom until one works. Add models: pick a provider, then tick one or more of its models (free or paid, as that provider offers them). A model that fails is skipped for an hour while others are left. Empty = only the default model is tried.', 'kaw-switch_list' );

		$cat  = KAW_Images::providers();
		$fimg = array();
		foreach ( KAW_Images::order() as $pid ) {
			if ( ! empty( $cat[ $pid ]['free'] ) ) {
				$fimg[] = KAW_Images::label( $pid );
			}
		}
		self::field( 'Image models', self::select_html( $opt . '[switch_img]', $modes, $s['switch_img'], 'kaw-switch_img' ), 'Every model of a provider is tried before the next provider. Free providers: ' . implode( ', ', $fimg ) . '. Off = only the Image failover settings apply.', 'kaw-switch_img' );
		echo '</div></section>';
	}

	/** Rows of your own external links, with an "Add link" button (the script clones the template row). */
	private static function my_links_editor( array $rows ) {
		$base = KAW_Settings::OPTION . '[my_links]';
		$row  = function ( $i, array $r ) use ( $base ) {
			$n = $base . '[' . $i . ']';
			return '<div class="kaw-mylink" data-kaw-mylink>'
				. '<input type="url" name="' . esc_attr( $n . '[url]' ) . '" value="' . esc_attr( $r['url'] ?? '' ) . '" placeholder="https://…" aria-label="Link URL">'
				. '<input type="text" name="' . esc_attr( $n . '[keys]' ) . '" value="' . esc_attr( $r['keys'] ?? '' ) . '" placeholder="Topic words: ريال مدريد, Real Madrid" dir="auto" aria-label="Topic words">'
				. '<input type="text" name="' . esc_attr( $n . '[anchor]' ) . '" value="' . esc_attr( $r['anchor'] ?? '' ) . '" placeholder="Anchor text (optional)" dir="auto" aria-label="Anchor text">'
				. self::select_html( $n . '[rel]', array( 'follow' => 'Followed', 'nofollow' => 'Nofollow', 'sponsored' => 'Sponsored' ), $r['rel'] ?? 'follow', '', ' aria-label="Link type"' )
				. '<button type="button" class="kaw-icon-btn kaw-mylink-x" data-kaw-mylink-remove aria-label="Remove link">' . self::icon( 'no-alt' ) . '</button>'
				. '</div>';
		};
		$html = '<div class="kaw-mylinks" data-kaw-mylinks data-next="' . count( $rows ) . '">';
		$html .= '<div class="kaw-mylinks-rows" data-kaw-mylinks-rows>';
		foreach ( array_values( $rows ) as $i => $r ) {
			$html .= $row( $i, $r );
		}
		$html .= '</div>';
		$html .= '<p class="kaw-help" data-kaw-mylinks-empty' . ( $rows ? ' hidden' : '' ) . '>No links yet.</p>';
		$html .= '<template data-kaw-mylink-template>' . $row( '__i__', array() ) . '</template>';
		$html .= '<button type="button" class="kaw-btn is-sm" data-kaw-mylink-add>' . self::icon( 'plus-alt2' ) . 'Add link</button>';
		return $html . '</div>';
	}

	/** Inline SVG logo of a Text AI provider. */
	private static function provider_logo( $pid, $size = 36 ) {
		$l = KAW_Providers::logo( $pid );
		if ( '' === $l['path'] ) {
			// No logo file: the provider's first letter.
			$name = class_exists( 'KAW_Images' ) && isset( KAW_Images::providers()[ $pid ] ) ? KAW_Images::label( $pid ) : $pid;
			return '<span class="kaw-ta-logo is-letter" style="--kaw-brand:#5b6475;width:' . (int) $size . 'px;height:' . (int) $size . 'px;font-size:' . round( $size * .42 ) . 'px" aria-hidden="true">' . esc_html( mb_strtoupper( mb_substr( $name, 0, 1 ) ) ) . '</span>';
		}
		return '<span class="kaw-ta-logo" style="--kaw-brand:' . esc_attr( $l['color'] ) . ';width:' . (int) $size . 'px;height:' . (int) $size . 'px" aria-hidden="true">'
			. '<svg viewBox="0 0 24 24" role="presentation" focusable="false"><path fill="currentColor" d="' . esc_attr( $l['path'] ) . '"/></svg></span>';
	}

	/**
	 * Settings → Text AI: a grid of provider tiles; one of them writes (Use for writing).
	 * Keys are connected and removed straight away (AJAX); the order and models are saved with the form.
	 */
	private static function text_ai_panel( array $s ) {
		$cat = KAW_Providers::catalog();
		self::panel_open( 'Text AI', 'superhero', 'Connect the providers you want, then choose the default model from any of them.' );
		echo '<div class="kaw-panel-body kaw-ta">';

		echo '<div class="kaw-ta-grid" data-kaw-providers="text">';
		foreach ( array_keys( $cat ) as $pid ) {
			echo self::text_tile( $pid, $s );
		}
		echo '</div>';

		// Default model (1.1.14): any connected provider's model, not a provider.
		$cur = (string) $s['text_default'];
		$eff = KAW_Providers::primary();
		echo '<div class="kaw-ta-default">';
		echo '<div class="kaw-ta-default-head"><strong>Default model</strong><span>Writes every article unless Generate or an automation picks another model. If it fails, the Model switcher backups below are tried.</span></div>';
		echo self::multi_model_picker( 'text_default', 'all', $cur, array(
			'empty' => '' !== $eff ? 'Not chosen yet: ' . KAW_Providers::nice( $eff ) . ' writes (the first connected provider’s model).' : 'Connect a provider above, then choose its model here.',
		) );
		echo '</div>';
		echo '</div></section>';
	}


	/** "⚠ High demand · 12 minutes ago" for a model that failed in the last 6 hours ('' when none). */
	private static function status_line( $ref ) {
		$st = KAW_AI::status_of( $ref );
		if ( ! $st ) {
			return '';
		}
		return '<p class="kaw-mstatus is-' . esc_attr( $st['kind'] ) . '" title="' . esc_attr( $st['message'] ) . '">' . self::icon( 'warning' ) . '<span><strong>' . esc_html( $st['label'] ) . '</strong> · ' . esc_html( $st['ago'] ) . ' · ' . esc_html( mb_strimwidth( $st['message'], 0, 110, '…' ) ) . '</span></p>';
	}

	/** One provider tile (also returned by the Connect / Disconnect AJAX calls). */
	public static function text_tile( $pid, array $s = array() ) {
		$s      = $s ? $s : KAW_Settings::all();
		$p      = KAW_Providers::catalog()[ $pid ];
		$c      = KAW_Providers::config( $pid );
		$saved  = (array) ( ( (array) $s['text_providers'] )[ $pid ] ?? array() );
		$base   = KAW_Settings::OPTION . '[text_providers][' . $pid . ']';
		$inconf = KAW_Providers::key_in_config( $pid );
		$own    = 'openrouter' === $pid ? '' !== (string) $s['api_key'] : '' !== (string) ( $saved['key'] ?? '' );
		$on     = KAW_Providers::configured( $pid, $c );
		$via    = $inconf ? 'wp-config.php' : ( $own ? '' : ( $on ? 'your image key' : '' ) );

		$h  = '<div class="kaw-ta-tile' . ( $on ? ' is-on' : '' ) . '" data-kaw-provider="' . esc_attr( $pid ) . '" data-kaw-connected="' . ( $on ? '1' : '0' ) . '" data-kaw-label="' . esc_attr( $p['label'] ) . '">';
		$h .= '<div class="kaw-ta-head">' . self::provider_logo( $pid ) . '<div class="kaw-ta-title"><strong>' . esc_html( $p['label'] ) . '</strong><span>' . esc_html( $p['tag'] ) . '</span></div>';
		$h .= $on ? '<span class="kaw-ta-pill is-on" data-kaw-pill>' . self::icon( 'yes-alt' ) . '<span>Connected</span></span>' : '';
		$h .= '</div>';

		if ( $on ) {
			$h .= '<div class="kaw-ta-actions"><button type="button" class="kaw-btn" data-kaw-test>' . self::icon( 'yes-alt' ) . '<span>Test</span></button>';
			$h .= $inconf ? '<span class="kaw-ta-note">Key in wp-config.php</span>' : '<button type="button" class="kaw-btn" data-kaw-manage aria-expanded="false">' . self::icon( 'admin-network' ) . '<span>Manage key</span></button>';
			$h .= '</div>';
			if ( $via && ! $inconf ) {
				$h .= '<p class="kaw-ta-note">Uses ' . esc_html( $via ) . '.</p>';
			}
			$dref = KAW_Providers::primary();
			$h   .= self::status_line( KAW_Providers::split( $dref )[0] === $pid ? $dref : KAW_Providers::ref( $pid, 'openrouter' === $pid ? (string) $s['model'] : (string) $c['model'] ) );
			if ( ! $inconf ) {
				$h .= '<div class="kaw-ta-key" data-kaw-keybox hidden>';
				$h .= self::key_inputs( $pid, $p, 'Paste a new key to replace it' );
				$h .= '<div class="kaw-ta-actions"><button type="button" class="kaw-btn" data-kaw-connect>' . self::icon( 'update' ) . '<span>Replace key</span></button>';
				if ( $own ) {
					$h .= '<button type="button" class="kaw-btn is-danger" data-kaw-disconnect>' . self::icon( 'trash' ) . '<span>Remove key</span></button>';
				}
				$h .= '</div></div>';
			}
		} else {
			$h .= '<div class="kaw-ta-key" data-kaw-keybox hidden>' . self::key_inputs( $pid, $p, 'Paste your ' . $p['fields']['key'] ) . '</div>';
			$h .= '<div class="kaw-ta-actions"><button type="button" class="kaw-btn is-primary" data-kaw-connect>' . self::icon( 'admin-plugins' ) . '<span>Connect</span></button>'
				. '<a class="kaw-ta-link" href="' . esc_url( $p['site'] ) . '" target="_blank" rel="noopener">Get a key ↗</a></div>';
		}
		$h .= '<div class="kaw-prov-test" data-kaw-test-out></div>';
		return $h . '</div>';
	}

	/** Key (and Cloudflare account) boxes of a tile. They have no name: they are sent by Connect, never by the form. */
	private static function key_inputs( $pid, array $p, $ph ) {
		$h = '';
		if ( isset( $p['fields']['account'] ) ) {
			$h .= '<input type="text" data-kaw-account placeholder="Account ID" aria-label="' . esc_attr( $p['label'] . ' account ID' ) . '" autocomplete="off">';
		}
		return $h . '<input type="password" data-kaw-key placeholder="' . esc_attr( $ph ) . '" aria-label="' . esc_attr( $p['label'] . ' ' . $p['fields']['key'] ) . '" autocomplete="new-password">';
	}

	private static function provider_row( $pid, array $p ) {
		$c      = KAW_Images::config( $pid );
		$base   = KAW_Settings::OPTION . '[img_providers][' . $pid . ']';
		$ready  = KAW_Images::ready( $pid );
		$st     = KAW_Images::status( $pid );
		$cool   = KAW_Images::cooling( $pid );
		$saved  = (array) ( KAW_Settings::get( 'img_providers' )[ $pid ] ?? array() );
		$haskey = ! empty( $saved['key'] ) || KAW_Images::key_in_config( $pid );

		if ( ! $c['enabled'] ) {
			$badge = '<span class="kaw-badge">Off</span>';
		} elseif ( ! $ready ) {
			$badge = '<span class="kaw-badge is-amber">Needs a key</span>';
		} elseif ( $cool > time() ) {
			$badge = '<span class="kaw-badge is-red" title="' . esc_attr( $st['message'] ?? '' ) . '">Paused ' . esc_html( human_time_diff( time(), $cool ) ) . '</span>';
		} elseif ( $st && ! $st['ok'] ) {
			$badge = '<span class="kaw-badge is-red" title="' . esc_attr( $st['message'] ) . '">Last try failed</span>';
		} else {
			$badge = '<span class="kaw-badge is-green">Ready</span>';
		}

		echo '<details class="kaw-prov" data-kaw-provider="' . esc_attr( $pid ) . '"' . ( ( $c['enabled'] && ! $ready ) ? ' open' : '' ) . '>';
		echo '<input type="hidden" name="' . esc_attr( KAW_Settings::OPTION . '[img_order][]' ) . '" value="' . esc_attr( $pid ) . '">';
		echo '<summary><span class="kaw-prov-order"><button type="button" class="kaw-icon-btn" data-kaw-up aria-label="Move up">' . self::icon( 'arrow-up-alt2' ) . '</button><button type="button" class="kaw-icon-btn" data-kaw-down aria-label="Move down">' . self::icon( 'arrow-down-alt2' ) . '</button></span>'
			. self::provider_logo( $pid, 30 ) . '<span class="kaw-prov-name">' . esc_html( $p['label'] ) . '</span>'
			. '<span class="kaw-prov-tags"><span class="kaw-chip">' . ( 'stock' === $p['kind'] ? 'Stock photos' : 'AI images' ) . '</span>' . ( $p['free'] ? '<span class="kaw-chip is-free">Free tier</span>' : '<span class="kaw-chip">Paid</span>' ) . $badge . '</span></summary>';
		echo '<div class="kaw-prov-body">';
		echo '<p class="kaw-help">' . esc_html( $p['note'] ) . ' <a href="' . esc_url( $p['site'] ) . '" target="_blank" rel="noopener">Get a key ↗</a></p>';
		echo self::switch_html( $base . '[enabled]', $c['enabled'], 'Use ' . $p['label'] );
		echo '<div class="kaw-prov-grid">';
		if ( isset( $p['fields']['account'] ) ) {
			echo '<label>' . esc_html( $p['fields']['account'] ) . '<input type="text" name="' . esc_attr( $base . '[account]' ) . '" value="' . esc_attr( $c['account'] ) . '" data-kaw-account autocomplete="off"></label>';
		}
		if ( KAW_Images::key_in_config( $pid ) ) {
			echo '<label>' . esc_html( $p['fields']['key'] ) . '<span class="kaw-badge is-green">' . self::icon( 'lock' ) . 'Set in wp-config.php</span></label>';
		} else {
			echo '<label>' . esc_html( $p['fields']['key'] ) . '<input type="password" name="' . esc_attr( $base . '[key]' ) . '" data-kaw-key autocomplete="new-password" placeholder="' . ( $haskey ? '•••••••• saved, leave blank to keep' : '' ) . '"></label>';
		}
		if ( 'stock' !== $p['kind'] ) {
			echo '<label>Default model<input type="text" name="' . esc_attr( $base . '[model]' ) . '" value="' . esc_attr( $saved['model'] ?? '' ) . '" placeholder="' . esc_attr( $p['model'] ) . '" list="kaw-models-' . esc_attr( $pid ) . '" data-kaw-model autocomplete="off"></label>';
		}
		echo '</div>';
		echo '<div class="kaw-prov-foot">';
		echo '<button type="button" class="kaw-btn is-sm" data-kaw-test>' . self::icon( 'visibility' ) . '<span>Test</span></button>';
		if ( $haskey && ! KAW_Images::key_in_config( $pid ) ) {
			echo '<label class="kaw-prov-clear"><input type="checkbox" name="' . esc_attr( $base . '[clear]' ) . '" value="1"> Remove saved key</label>';
		}
		if ( $st ) {
			echo '<span class="kaw-sub">Last used ' . esc_html( human_time_diff( $st['time'] ) ) . ' ago: ' . ( $st['ok'] ? 'OK' : esc_html( $st['message'] ) ) . '</span>';
		}
		echo '</div><div class="kaw-prov-test" data-kaw-test-out></div>';
		echo '</div></details>';

		// The model list for the "Default model" box.
		echo '<datalist id="kaw-models-' . esc_attr( $pid ) . '">';
		foreach ( $p['models'] as $m ) {
			echo '<option value="' . esc_attr( $m ) . '"></option>';
		}
		echo '</datalist>';
	}

	private static function reset_panel() {
		self::panel_open( 'Reset plugin', 'warning', 'Start fresh, as if KooraPress Plugin was just installed' );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return confirm(\'Reset KooraPress Plugin to defaults? This cannot be undone.\');">';
		echo '<input type="hidden" name="action" value="kaw_action"><input type="hidden" name="do" value="reset">';
		wp_nonce_field( 'kaw_reset' );
		echo '<div class="kaw-panel-body kaw-reset">';
		echo '<div class="kaw-reset-cols"><div><p class="kaw-title">This clears</p><ul>'
			. '<li>All fetched RSS items, the story queue and the generation list</li><li>All logs and AI spend counters</li>'
			. '<li>All settings, back to defaults (automation off, Draft mode, only Pollinations on)</li><li>Your feed list, back to the 5 default feeds</li><li>Caches (model list, source pages, image provider status)</li></ul></div>'
			. '<div><p class="kaw-title">This keeps</p><ul><li>All published posts and their images</li><li>Your backgrounds and the plugin itself</li></ul></div></div>';
		echo self::switch_html( 'keep_key', true, 'Keep my API keys (OpenRouter and image providers)' ) . '<br>';
		echo self::switch_html( 'trash_drafts', false, 'Also move unpublished KooraPress Plugin drafts to the Trash (restorable from Posts → Trash)' );
		echo '<div class="kaw-reset-confirm"><input type="text" name="confirm" autocomplete="off" placeholder="Type RESET to confirm" aria-label="Type RESET to confirm">'
			. '<button type="submit" class="kaw-btn is-danger-solid">' . self::icon( 'image-rotate' ) . 'Reset KooraPress Plugin</button></div>';
		echo '</div></form></section>';
	}

	/* ---------- Prompts ---------- */

	public static function page_prompts() {
		self::open_page( '-prompts' );
		$cat     = KAW_Prompts::catalog();
		$general = array_filter( $cat, function ( $k ) {
			return 0 !== strpos( $k, 'type_' );
		}, ARRAY_FILTER_USE_KEY );
		$types   = array_diff_key( $cat, $general );
		$edited  = count( array_filter( array_keys( $cat ), array( 'KAW_Prompts', 'is_edited' ) ) );

		echo '<div class="kaw-notice is-info">' . self::icon( 'info-outline' ) . '<span>Every instruction the AI receives. Edit a prompt to change how articles are written; leave it unchanged (or tick “Reset”) to use the default. '
			. 'Words in {braces} are filled in automatically. The JSON reply format is fixed and not shown here, so edits can’t break saving. Writing method adapted from claude-blog (MIT) and the FLOW prompts (CC BY 4.0).</span></div>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="kaw_action"><input type="hidden" name="do" value="save_prompts">';
		wp_nonce_field( 'kaw_save_prompts' );

		self::panel_open( 'How articles are written', 'admin-settings', $edited ? sprintf( '%d prompts edited', $edited ) : 'All prompts use the defaults' );
		echo '<div class="kaw-panel-body is-flush">';
		self::field( 'Outline first', self::switch_html( 'outline_on', ! KAW_Prompts::outline_off(), 'Plan Long and Very long articles before writing them' ), 'One extra AI call (about $0.01-0.03) for articles of 1,100 words or more. Gives a clearer structure and less repetition.' );
		echo '</div></section>';

		foreach ( array( array( 'General prompts', 'editor-code', $general ), array( 'Article types', 'welcome-write-blog', $types ) ) as $group ) {
			self::panel_open( $group[0], $group[1], 'Article types' === $group[0] ? 'The structure added for each type on Generate and the Keyword list. News feeds articles use “News article”.' : 'Used for every article.' );
			echo '<div class="kaw-panel-body is-flush kaw-prompts">';
			foreach ( $group[2] as $id => $c ) {
				$is = KAW_Prompts::is_edited( $id );
				$tx = KAW_Prompts::get( $id );
				echo '<details class="kaw-prompt">';
				echo '<summary><span class="kaw-prompt-title">' . esc_html( $c[0] ) . '</span>' . ( $is ? '<span class="kaw-badge is-blue">Edited</span>' : '<span class="kaw-badge">Default</span>' )
					. '<span class="kaw-sub">' . esc_html( number_format_i18n( mb_strlen( $tx ) ) ) . ' characters</span></summary>';
				echo '<div class="kaw-prompt-body"><p class="kaw-help">' . esc_html( $c[1] ) . ( $c[2] ? ' Placeholders: <code>' . esc_html( $c[2] ) . '</code>' : '' ) . '</p>';
				echo '<textarea name="prompt[' . esc_attr( $id ) . ']" rows="' . ( 'style' === $id ? 24 : 10 ) . '" dir="auto" spellcheck="false">' . esc_textarea( $tx ) . '</textarea>';
				if ( $is ) {
					echo '<label class="kaw-prompt-reset"><input type="checkbox" name="reset[' . esc_attr( $id ) . ']" value="1"> Reset this prompt to the default when saving</label>';
				}
				echo '</div></details>';
			}
			echo '</div></section>';
		}

		echo '<div class="kaw-savebar"><span>Changes apply to the next article written.</span><button type="submit" class="kaw-btn is-primary">' . self::icon( 'saved' ) . 'Save prompts</button></div>';
		echo '</form>';
		self::close_page();
	}

	/* ---------- Logs ---------- */

	public static function page_logs() {
		$level = isset( $_GET['level'] ) ? sanitize_key( $_GET['level'] ) : '';
		$rows  = KAW_Logger::recent( 200, $level );
		$base  = admin_url( 'admin.php?page=' . self::SLUG . '-logs' );
		self::open_page( '-logs' );

		$filters = '<div class="kaw-filters"><a class="' . ( $level ? '' : 'is-active' ) . '" href="' . esc_url( $base ) . '">All</a><a class="' . ( 'error' === $level ? 'is-active' : '' ) . '" href="' . esc_url( add_query_arg( 'level', 'error', $base ) ) . '">Errors</a></div>';
		self::panel_open( 'Activity log', 'list-view', 'Last 200 events, kept for 30 days', $filters );
		echo '<div class="kaw-panel-body is-flush">';
		if ( ! $rows ) {
			self::empty_state( 'yes-alt', 'Nothing logged', $level ? 'No errors. All good.' : 'Activity will show up here.' );
		} else {
			echo '<table class="kaw-table"><thead><tr><th>Time</th><th>Level</th><th class="kaw-hide-sm">Event</th><th>Message</th></tr></thead><tbody>';
			foreach ( $rows as $r ) {
				$ctx = $r->context ? wp_json_encode( json_decode( $r->context, true ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) : '';
				echo '<tr><td class="kaw-time">' . esc_html( get_date_from_gmt( $r->created_at, 'M j, H:i' ) ) . '</td>';
				echo '<td><span class="kaw-badge ' . ( 'error' === $r->level ? 'is-red' : 'is-blue' ) . '">' . esc_html( $r->level ) . '</span></td>';
				echo '<td class="kaw-hide-sm"><code>' . esc_html( $r->event ) . '</code></td><td><div>' . esc_html( $r->message ) . '</div>';
				if ( $ctx ) {
					echo '<details><summary>Details</summary><pre>' . esc_html( $ctx ) . '</pre></details>';
				}
				echo '</td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '</div></section>';
		self::close_page();
	}
}
