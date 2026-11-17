<?php
defined( 'ABSPATH' ) || exit;

/**
 * Admin screens: Dashboard, Feeds, Settings, Logs.
 */
class KAW_Admin {

	const CAP  = 'manage_options';
	const SLUG = 'koora-autowriter';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_post_kaw_action', array( __CLASS__, 'handle_action' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'admin_body_class', array( __CLASS__, 'body_class' ) );
		add_action( 'wp_ajax_kaw_models', array( __CLASS__, 'ajax_models' ) );
		add_action( 'wp_ajax_kaw_jobs', array( __CLASS__, 'ajax_jobs' ) );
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

	public static function menu() {
		add_menu_page( 'Koora AutoWriter', 'AutoWriter', self::CAP, self::SLUG, array( __CLASS__, 'page_dashboard' ), 'dashicons-edit-page', 26 );
		add_submenu_page( self::SLUG, 'Dashboard', 'Dashboard', self::CAP, self::SLUG, array( __CLASS__, 'page_dashboard' ) );
		add_submenu_page( self::SLUG, 'Feeds', 'Feeds', self::CAP, self::SLUG . '-feeds', array( __CLASS__, 'page_feeds' ) );
		add_submenu_page( self::SLUG, 'Settings', 'Settings', self::CAP, self::SLUG . '-settings', array( __CLASS__, 'page_settings' ) );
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
		) );
	}

	/* ---------- Shared UI pieces ---------- */

	private static function icon( $name ) {
		return '<span class="dashicons dashicons-' . esc_attr( $name ) . '" aria-hidden="true"></span>';
	}

	private static function open_page( $current ) {
		$s    = KAW_Settings::all();
		$tabs = array(
			''          => array( 'Dashboard', 'dashboard' ),
			'-feeds'    => array( 'Feeds', 'rss' ),
			'-settings' => array( 'Settings', 'admin-generic' ),
			'-logs'     => array( 'Logs', 'list-view' ),
		);

		$model = preg_replace( '#^[^/]+/#', '', (string) $s['model'] );
		echo '<div class="kaw-app">';
		echo '<div class="kaw-header"><div class="kaw-brand"><div class="kaw-logo">' . self::icon( 'edit-page' ) . '</div><div><h1>AutoWriter</h1><p>'
			. '<span>' . esc_html( ucfirst( $s['publish_mode'] ) ) . ' mode</span>'
			. '<span>' . esc_html( $model ) . '</span>'
			. '<span>' . esc_html( sprintf( '%02d:00–%02d:00', $s['active_start'], $s['active_end'] ) ) . '</span>'
			. '</p></div></div>';
		echo '<div class="kaw-header-right">';
		echo '<span class="kaw-pill ' . ( $s['enabled'] ? 'is-on' : 'is-off' ) . '"><span class="kaw-dot"></span>' . ( $s['enabled'] ? 'Running' : 'Paused' ) . '</span>';
		self::action_button( 'toggle_enabled', $s['enabled'] ? 'Pause' : 'Turn on', array(), $s['enabled'] ? 'kaw-btn' : 'kaw-btn is-primary', $s['enabled'] ? 'controls-pause' : 'controls-play' );
		echo '</div></div>';

		// Placeholder h1 keeps WP admin notices from jumping above the header.
		echo '<h1 class="screen-reader-text">Koora AutoWriter</h1>';

		echo '<nav class="kaw-tabs">';
		foreach ( $tabs as $suffix => $t ) {
			$active = ( $current === $suffix ) ? ' class="is-active"' : '';
			echo '<a' . $active . ' href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG . $suffix ) ) . '">' . self::icon( $t[1] ) . esc_html( $t[0] ) . '</a>';
		}
		echo '</nav>';

		self::notice();

		if ( ! KAW_Settings::api_key() && '-settings' !== $current ) {
			echo '<div class="kaw-notice is-warning">' . self::icon( 'warning' ) . '<span>OpenRouter API key is missing. <a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG . '-settings' ) ) . '">Add it in Settings</a> to start writing articles.</span></div>';
		}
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
				if ( ! KAW_Settings::api_key() ) {
					$msg  = 'OpenRouter API key is not set.';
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

			case 'cancel_job':
				$r    = KAW_Jobs::cancel( (int) ( $_POST['job'] ?? 0 ) );
				$msg  = is_wp_error( $r ) ? $r->get_error_message() : 'Job cancelled; the story is back in the queue.';
				$type = is_wp_error( $r ) ? 'error' : 'success';
				break;

			case 'retry_job':
				$r    = KAW_Jobs::retry( (int) ( $_POST['job'] ?? 0 ) );
				$msg  = is_wp_error( $r ) ? $r->get_error_message() : 'Queued again. It is being written in the background.';
				$type = is_wp_error( $r ) ? 'error' : 'success';
				break;

			case 'toggle_enabled':
				$s            = KAW_Settings::all();
				$s['enabled'] = empty( $s['enabled'] ) ? 1 : 0;
				update_option( KAW_Settings::OPTION, $s, false );
				$msg = $s['enabled'] ? 'Automation turned on.' : 'Automation turned off.';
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
				if ( ! KAW_Settings::api_key() ) {
					$msg  = 'OpenRouter API key is not set.';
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
					'AutoWriter was reset: %d fetched items and %d log entries cleared, settings and feeds restored to defaults%s%s.',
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

			case 'write_story':
				if ( ! KAW_Settings::api_key() ) {
					$msg  = 'OpenRouter API key is not set.';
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
		$budget  = (float) $s['monthly_budget'];
		$lf      = (int) get_option( 'kaw_last_fetch' );

		self::open_page( '' );

		echo '<div class="kaw-strip">';
		self::stat( 'Articles today', $today, '/ ' . (int) $s['posts_per_day'], $today / max( 1, (int) $s['posts_per_day'] ) );
		self::stat( 'AI spend this month', '$' . number_format( $cost, 2 ), $budget > 0 ? '/ $' . number_format( $budget, 0 ) : '', $budget > 0 ? $cost / $budget : null );
		self::stat( 'Reports waiting', number_format_i18n( $waiting ), number_format_i18n( $fetched ) . ' fetched today' );
		self::stat( 'Last fetch', $lf ? human_time_diff( $lf ) : 'Never', $lf ? 'ago' : '' );
		echo '</div>';

		echo '<div class="kaw-grid"><div>';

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
		self::panel_open( 'Generation', 'update', 'Articles being written in the background' );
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
			'cancelled' => array( 'Cancelled', '' ),
		);
		$sources = array( 'manual' => 'Manual', 'top' => 'Top story', 'auto' => 'Automation', 'retry' => 'Retry' );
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
			if ( 'running' === $j->status ) {
				$meta[] = esc_html( $j->step ) . '…';
				$meta[] = esc_html( $dur );
			} elseif ( 'queued' === $j->status ) {
				$meta[] = 'Waiting to start';
			} elseif ( 'done' === $j->status ) {
				$meta[] = 'Written in ' . esc_html( $dur );
				$meta[] = '$' . esc_html( number_format( (float) $j->cost, 3 ) );
				$meta[] = esc_html( get_date_from_gmt( $j->finished_at, 'M j, H:i' ) );
			} elseif ( 'failed' === $j->status ) {
				$meta[] = '<span class="kaw-job-err">' . esc_html( $j->message ) . '</span>';
			}
			echo '<div class="kaw-job-meta">' . implode( ' · ', $meta ) . '</div></div>';

			if ( 'queued' === $j->status ) {
				self::action_button( 'cancel_job', 'Cancel', array( 'job' => $j->id ), 'kaw-btn is-sm is-ghost' );
			} elseif ( 'failed' === $j->status ) {
				self::action_button( 'retry_job', 'Retry', array( 'job' => $j->id ), 'kaw-btn is-sm' );
			}
			echo '</div>';
		}
	}

	private static function age( $hours ) {
		if ( $hours < 1 ) {
			return max( 1, (int) round( $hours * 60 ) ) . 'm ago';
		}
		return ( $hours < 48 ? (int) round( $hours ) . 'h' : (int) round( $hours / 24 ) . 'd' ) . ' ago';
	}

	/* ---------- Feeds ---------- */

	public static function page_feeds() {
		self::open_page( '-feeds' );
		$feeds = KAW_Feeds::all();

		echo '<div class="kaw-grid"><div>';
		self::panel_open( 'RSS sources', 'rss', count( $feeds ) . ' feeds · higher priority sources lead each story' );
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
		echo '<div><label class="kaw-title" for="kaw-prio">Priority</label><select id="kaw-prio" name="priority">';
		$labels = array( 5 => '5 · Most trusted', 4 => '4', 3 => '3 · Normal', 2 => '2', 1 => '1 · Filler' );
		foreach ( $labels as $v => $l ) {
			echo '<option value="' . $v . '"' . selected( $v, 3, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select></div>';
		echo '<div><label class="kaw-title" for="kaw-inc">Only include items with</label><input id="kaw-inc" type="text" name="include" placeholder="comma separated, optional"></div>';
		echo '<div><label class="kaw-title" for="kaw-exc">Exclude items with</label><input id="kaw-exc" type="text" name="exclude" placeholder="comma separated, optional"></div>';
		echo '<div><button type="submit" class="kaw-btn is-primary">' . self::icon( 'plus' ) . 'Add feed and test</button></div>';
		echo '</div></form></section>';

		echo '</div></div>';
		self::close_page();
	}

	/* ---------- Settings ---------- */

	public static function page_settings() {
		$s   = KAW_Settings::all();
		$opt = KAW_Settings::OPTION;
		self::open_page( '-settings' );
		settings_errors();

		$name   = function ( $k ) use ( $opt ) {
			return esc_attr( $opt . '[' . $k . ']' );
		};
		$field  = function ( $label, $html, $help = '', $for = '' ) {
			echo '<div class="kaw-field">' . ( $for ? '<label for="' . esc_attr( $for ) . '">' : '<span class="kaw-label">' ) . esc_html( $label ) . ( $for ? '</label>' : '</span>' )
				. '<div>' . $html . ( $help ? '<p class="kaw-help">' . esc_html( $help ) . '</p>' : '' ) . '</div></div>';
		};
		$switch = function ( $key, $label ) use ( $s, $name ) {
			return '<label class="kaw-switch"><input type="checkbox" name="' . $name( $key ) . '" value="1"' . checked( $s[ $key ], 1, false ) . '><span class="track"></span><span>' . esc_html( $label ) . '</span></label>';
		};
		$num    = function ( $key, $min, $max, $step = 1, $short = true ) use ( $s, $name ) {
			return '<input type="number" id="kaw-' . esc_attr( $key ) . '"' . ( $short ? ' class="is-short"' : '' ) . ' min="' . $min . '" max="' . $max . '" step="' . $step . '" name="' . $name( $key ) . '" value="' . esc_attr( $s[ $key ] ) . '">';
		};

		echo '<form method="post" action="options.php">';
		settings_fields( 'kaw_settings_group' );
		echo '<div class="kaw-grid-2"><div>';

		// AI.
		self::panel_open( 'AI engine', 'superhero', 'OpenRouter connection and model' );
		echo '<div class="kaw-panel-body is-flush">';
		$field( 'Automation', $switch( 'enabled', 'Fetch and write on schedule' ) );
		if ( defined( 'KAW_OPENROUTER_KEY' ) && KAW_OPENROUTER_KEY ) {
			$field( 'API key', '<span class="kaw-badge is-green">' . self::icon( 'lock' ) . 'Set in wp-config.php</span>' );
		} else {
			$field(
				'API key',
				'<input type="password" id="kaw-key" autocomplete="new-password" name="' . $name( 'api_key' ) . '" placeholder="' . ( $s['api_key'] ? '•••••••••••• saved, leave blank to keep' : 'sk-or-v1-…' ) . '">'
				. ( $s['api_key'] ? '<p class="kaw-help"><span class="kaw-badge is-green">' . self::icon( 'yes' ) . 'Key saved</span></p>' : '' ),
				'Create one at openrouter.ai/keys. Or define KAW_OPENROUTER_KEY in wp-config.php.',
				'kaw-key'
			);
		}
		$field(
			'Model',
			'<div class="kaw-model-picker" data-kaw-model-picker>'
			. '<div class="kaw-model-row"><input type="text" id="kaw-model" autocomplete="off" name="' . $name( 'model' ) . '" value="' . esc_attr( $s['model'] ) . '">'
			. '<button type="button" class="kaw-btn" data-kaw-load>' . self::icon( 'download' ) . '<span>Load</span></button></div>'
			. '<div class="kaw-model-panel" hidden><div class="kaw-model-tools"><input type="search" placeholder="Search models, e.g. claude, gemini, free" data-kaw-search>'
			. '<select data-kaw-sort><option value="name">Sort: name</option><option value="price">Sort: cheapest</option><option value="context">Sort: context</option></select></div>'
			. '<div class="kaw-model-list" data-kaw-list role="listbox"></div><div class="kaw-model-foot" data-kaw-foot></div></div>'
			. '<div class="kaw-model-info" data-kaw-info></div></div>',
			'Any OpenRouter model ID. Click Load to browse every available model with its price.',
			'kaw-model'
		);
		$field( 'Temperature', $num( 'temperature', 0, 1.5, 0.1 ), 'Lower is more factual, higher is more creative.', 'kaw-temperature' );
		$field( 'Max output tokens', $num( 'max_tokens', 1000, 16000, 100 ), '', 'kaw-max_tokens' );
		$field( 'Monthly budget', '<div class="kaw-inline-fields">$ ' . $num( 'monthly_budget', 0, 100000 ) . ' USD</div>', 'Writing pauses when reached. 0 = no limit. Spent this month: $' . number_format( KAW_Logger::month_cost(), 2 ), 'kaw-monthly_budget' );
		echo '</div></section>';

		// Content.
		self::panel_open( 'Content', 'text-page', 'Length and voice of each article' );
		echo '<div class="kaw-panel-body is-flush">';
		$field( 'Target length', '<div class="kaw-inline-fields">' . $num( 'target_words', 150, 2000, 25 ) . ' words</div>', '', 'kaw-target_words' );
		$field( 'Minimum length', '<div class="kaw-inline-fields">' . $num( 'min_words', 100, 2000, 25 ) . ' words</div>', 'Shorter AI output is rejected.', 'kaw-min_words' );
		$field( 'Site voice', '<textarea id="kaw-voice" rows="3" name="' . $name( 'site_voice' ) . '">' . esc_textarea( $s['site_voice'] ) . '</textarea>', 'Describe the tone the AI should write in.', 'kaw-voice' );
		echo '</div></section>';

		// External links.
		self::panel_open( 'External links', 'admin-links', 'Links to the source articles inside each post' );
		echo '<div class="kaw-panel-body is-flush">';
		$field( 'Source links', $switch( 'ext_enabled', 'Link to the original source articles' ), 'Off = articles contain no external links.' );
		$field( 'Links per article', '<div class="kaw-inline-fields">up to ' . $num( 'ext_max', 1, 5 ) . ' links</div>', 'One per outlet. Fewer are used when a story has fewer sources.', 'kaw-ext_max' );
		$rels = array(
			'follow'   => array( 'Followed', 'admin-links', 'Standard citation link' ),
			'nofollow' => array( 'Nofollow', 'hidden', 'Passes no SEO value' ),
		);
		$seg  = '<div class="kaw-segment">';
		foreach ( $rels as $k => $m ) {
			$seg .= '<label><input type="radio" name="' . $name( 'ext_rel' ) . '" value="' . esc_attr( $k ) . '"' . checked( $s['ext_rel'], $k, false ) . '><strong>' . self::icon( $m[1] ) . esc_html( $m[0] ) . '</strong><span>' . esc_html( $m[2] ) . '</span></label>';
		}
		$seg .= '</div>';
		$field( 'Link type', $seg );
		$field( 'Behavior', $switch( 'ext_new_tab', 'Open in a new tab' ) . '<br>' . $switch( 'ext_no_lead', 'Keep out of the opening paragraph' ) );
		$field( 'Quality checks', $switch( 'ext_skip_video', 'Skip video pages' ) . '<br>' . $switch( 'ext_check_live', 'Only link pages that load (skip dead links)' ) );
		$field( 'Never link to', '<textarea id="kaw-ext-block" rows="3" name="' . $name( 'ext_block_domains' ) . '" placeholder="e.g. 90min.com">' . esc_textarea( $s['ext_block_domains'] ) . '</textarea>', 'One domain per line. Subdomains are included. Those sources are still used for facts, just not linked.', 'kaw-ext-block' );
		echo '</div></section>';

		echo '</div><div>';

		// Publishing.
		self::panel_open( 'Publishing', 'calendar-alt', 'What happens to a finished article' );
		echo '<div class="kaw-panel-body is-flush">';
		$modes = array(
			'draft'    => array( 'Draft', 'edit', 'Review before it goes live' ),
			'publish'  => array( 'Publish', 'megaphone', 'Goes live immediately' ),
			'schedule' => array( 'Schedule', 'clock', 'Spaced across active hours' ),
		);
		$seg   = '<div class="kaw-segment">';
		foreach ( $modes as $k => $m ) {
			$seg .= '<label><input type="radio" name="' . $name( 'publish_mode' ) . '" value="' . esc_attr( $k ) . '"' . checked( $s['publish_mode'], $k, false ) . '><strong>' . self::icon( $m[1] ) . esc_html( $m[0] ) . '</strong><span>' . esc_html( $m[2] ) . '</span></label>';
		}
		$seg .= '</div>';
		$field( 'Mode', $seg );
		$field( 'Articles per day', $num( 'posts_per_day', 1, 48 ), '', 'kaw-posts_per_day' );
		$field( 'Active hours', '<div class="kaw-inline-fields">' . $num( 'active_start', 0, 23 ) . ' to ' . $num( 'active_end', 1, 24 ) . '</div>', 'Site timezone: ' . wp_timezone_string() );
		$field( 'Author', wp_dropdown_users( array( 'name' => $opt . '[author_id]', 'id' => 'kaw-author', 'selected' => $s['author_id'], 'echo' => false, 'capability' => array( 'edit_posts' ) ) ), '', 'kaw-author' );
		$field( 'Fallback category', wp_dropdown_categories( array( 'name' => $opt . '[default_category]', 'id' => 'kaw-cat', 'selected' => $s['default_category'], 'hide_empty' => false, 'echo' => false ) ), 'The AI picks from existing categories; this is used when none match.', 'kaw-cat' );
		$field( 'Featured image', $switch( 'featured_image', 'Generate a branded headline image' ), count( KAW_Image::backgrounds() ) . ' backgrounds in rotation. Add more by uploading images to wp-content/uploads/kaw-backgrounds/.' );
		$field( 'Source credits', $switch( 'append_credits', 'Add a “Sources:” line with links' ) );
		echo '</div></section>';

		// Feeds.
		self::panel_open( 'Feeds & selection', 'filter', 'How stories are picked' );
		echo '<div class="kaw-panel-body is-flush">';
		$field( 'Fetch every', '<div class="kaw-inline-fields">' . $num( 'fetch_interval', 10, 1440, 5 ) . ' minutes</div>', '', 'kaw-fetch_interval' );
		$field( 'Ignore items older than', '<div class="kaw-inline-fields">' . $num( 'max_item_age', 2, 168 ) . ' hours</div>', '', 'kaw-max_item_age' );
		$field( 'Boost keywords', '<textarea id="kaw-boost" rows="6" name="' . $name( 'boost_keywords' ) . '">' . esc_textarea( $s['boost_keywords'] ) . '</textarea>', 'One per line. Stories mentioning these rank higher.', 'kaw-boost' );
		$field( 'Block keywords', '<textarea id="kaw-block" rows="5" name="' . $name( 'block_keywords' ) . '">' . esc_textarea( $s['block_keywords'] ) . '</textarea>', 'One per line. Items mentioning these are skipped.', 'kaw-block' );
		echo '</div></section>';

		echo '</div></div>';

		echo '<div class="kaw-savebar"><span>Changes apply to the next fetch and article.</span><button type="submit" class="kaw-btn is-primary">' . self::icon( 'saved' ) . 'Save settings</button></div>';
		echo '</form>';

		// Reset (separate form: forms can't be nested).
		self::panel_open( 'Reset plugin', 'warning', 'Start fresh, as if AutoWriter was just installed' );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return confirm(\'Reset AutoWriter to defaults? This cannot be undone.\');">';
		echo '<input type="hidden" name="action" value="kaw_action"><input type="hidden" name="do" value="reset">';
		wp_nonce_field( 'kaw_reset' );
		echo '<div class="kaw-panel-body kaw-reset">';
		echo '<div class="kaw-reset-cols"><div><p class="kaw-title">This clears</p><ul>'
			. '<li>All fetched RSS items and the story queue</li><li>All logs and AI spend counters</li>'
			. '<li>All settings, back to defaults (automation off, Draft mode)</li><li>Your feed list, back to the 5 default feeds</li><li>Caches (model list, source pages)</li></ul></div>'
			. '<div><p class="kaw-title">This keeps</p><ul><li>All published posts and their images</li><li>Your backgrounds and the plugin itself</li></ul></div></div>';
		echo '<label class="kaw-switch"><input type="checkbox" name="keep_key" value="1" checked><span class="track"></span><span>Keep my OpenRouter API key</span></label><br>';
		echo '<label class="kaw-switch"><input type="checkbox" name="trash_drafts" value="1"><span class="track"></span><span>Also move unpublished AutoWriter drafts to the Trash (restorable from Posts → Trash)</span></label>';
		echo '<div class="kaw-reset-confirm"><input type="text" name="confirm" autocomplete="off" placeholder="Type RESET to confirm" aria-label="Type RESET to confirm">'
			. '<button type="submit" class="kaw-btn is-danger-solid">' . self::icon( 'image-rotate' ) . 'Reset AutoWriter</button></div>';
		echo '</div></form></section>';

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
