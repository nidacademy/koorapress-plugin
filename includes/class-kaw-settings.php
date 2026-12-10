<?php
defined( 'ABSPATH' ) || exit;

/**
 * Plugin settings stored in a single option.
 *
 * The Settings and Automation screens each save their own part of it: every
 * form sends a hidden `_section`, and fields that are not on that form keep
 * their stored value.
 */
class KAW_Settings {

	const OPTION = 'kaw_settings';

	/** Checkbox fields per screen: an unticked box is not posted, so it means 0. */
	private static $checkboxes = array(
		'settings'   => array( 'img_failover', 'ext_new_tab', 'ext_no_lead', 'ext_skip_video', 'ext_check_live' ),
		'automation' => array( 'enabled', 'ext_enabled', 'append_credits' ),  // Fetch feeds.
		'keywords'   => array( 'kw_enabled', 'kw_credits' ),                 // Bulk keywords.
	);

	public static function defaults() {
		return array(
			/* ---- Settings: APIs, default models, writing defaults ---- */
			'api_key'          => '',
			'model'            => 'anthropic/claude-sonnet-5.5', // Default text model for the whole plugin.
			'text_providers'   => array( 'openrouter' => array( 'enabled' => 1 ) ), // Text AI providers: enabled, key, account, model, effort, price_in, price_out.
			'text_order'       => array( 'openrouter', 'anthropic', 'gemini', 'openai', 'deepseek', 'cloudflare', 'groq' ), // Tried from first to last.
			'text_default'     => '',            // Default writing model (1.1.14), from any connected provider: "provider::model" or an OpenRouter id. '' = the first connected provider's model.
			'switch_list'      => '',            // Model switcher (1.1.9): backup models in order, one per line ("provider::model"; OpenRouter ids as they are).
			'switch_img'       => 'off',         // Model switcher for images: off | free | paid | free_paid.
			'img_default'      => 'auto',        // Default image provider: auto (first ready in priority order) or a provider id.
			'img_providers'    => array( 'pollinations' => array( 'enabled' => 1 ) ),
			'img_order'        => array( 'pollinations', 'pexels', 'cloudflare', 'gemini', 'fal', 'replicate', 'runware', 'kie', 'modelscope' ),
			'img_failover'     => 1,             // Try the next provider when one fails.
			'img_retries'      => 1,             // Attempts per provider before moving on.
			'img_final'        => 'branded',     // When every provider fails: branded (server-made image) | none.
			'language'         => 'auto',        // auto (site language) | en | ar: language the articles are written in.
			'author_id'        => 0,
			'default_category' => (int) get_option( 'default_category' ),
			'site_voice'       => 'Energetic but factual football news for a global English-speaking audience. Clear, short paragraphs.',
			'writing_prompt'   => '',            // Empty = KAW_Prompt::default_style().
			'auto_voice'       => 'default',     // Arabic voice of Fetch feeds articles: default | bein.
			'kw_voice'         => 'default',     // Arabic voice of Bulk keywords articles.
			'ext_rel'          => 'follow',      // follow | nofollow
			'ext_new_tab'      => 1,
			'ext_no_lead'      => 1,
			'ext_skip_video'   => 1,
			'ext_check_live'   => 1,
			'ext_block_domains' => '',
			'my_links'         => array(),       // Your own external links: [ url, keys, anchor, rel ].
			'my_links_max'     => 2,             // Per article.
			'my_links_count'   => 'extra',       // extra (on top of the source links) | shared (within the external link limit).

			/* ---- Automation ---- */
			'enabled'          => 0,             // Kill switch: automation is off until turned on.

			/* ---- Bulk keywords automation (runs on its own, next to the feeds) ---- */
			'kw_enabled'       => 0,
			'kw_per_day'       => 5,
			'kw_start'         => 7,
			'kw_end'           => 23,
			'kw_publish_mode'  => 'draft',
			'kw_publish_times' => '',
			'kw_target_words'  => 800,
			'kw_min_words'     => 600,
			'kw_model'         => '',            // '' = default text model.
			'kw_featured'      => 'branded',
			'kw_images'        => 0,
			'kw_img_provider'  => '',
			'kw_img_model'     => '',
			'kw_internal'      => 3,
			'kw_ext_max'       => 2,             // 0 = no external links.
			'kw_credits'       => 0,
			'kw_type'          => 'news',        // Article type for bulk keywords.
			'kw_facts'         => 'news',        // news (search the latest reports) | none (evergreen).
			'kw_category'      => 0,             // 0 = the AI picks.
			'kw_order'         => 'oldest',      // oldest | random
			'posts_per_day'    => 5,
			'active_start'     => 7,             // Site-local hour.
			'active_end'       => 23,
			'publish_mode'     => 'draft',       // draft | publish | schedule
			'publish_times'    => '',            // 1.2 beta: one list of times for every day (moved into sched_plan).
			'sched_plan'       => array(         // Schedule screen: weekday (0 = Sunday) => "HH:MM, HH:MM" per automation.
				'feeds'    => array( '', '', '', '', '', '', '' ),
				'keywords' => array( '', '', '', '', '', '', '' ),
			),
			'sched_on'         => array(         // Day switches of the plan: weekday => 1 on / 0 off.
				'feeds'    => array( 1, 1, 1, 1, 1, 1, 1 ),
				'keywords' => array( 1, 1, 1, 1, 1, 1, 1 ),
			),
			'target_words'     => 800,
			'min_words'        => 600,
			'fetch_interval'   => 30,            // Minutes.
			'max_item_age'     => 36,            // Hours.
			'auto_model'       => '',            // '' = default text model.
			'auto_featured'    => 'branded',     // branded | ai | ai_branded | none
			'auto_images'      => 0,             // Images inside the article.
			'auto_img_provider' => '',           // '' = default image provider.
			'auto_img_model'   => '',            // '' = that provider's default model.
			'auto_internal'    => 3,             // Max internal links.
			'ext_enabled'      => 1,             // External (source) links.
			'ext_max'          => 2,
			'append_credits'   => 0,             // Sources are linked inline by the prompt.
			'boost_keywords'   => "world cup\nchampions league\npremier league\nla liga\nreal madrid\nbarcelona\nmanchester united\nmanchester city\nliverpool\narsenal\nchelsea\nmessi\nronaldo\nyamal\nmbappe\nhaaland\ntransfer",
			'block_keywords'   => "live blog\nas it happened\nquiz\npodcast\nbetting\nodds\nboxing\nheavyweight\ngolf\ncricket\ntennis\nformula 1\nf1\nrugby\nnfl\nnba\ndarts\nsnooker\nrace to dubai",
		);
	}

	public static function seed_defaults() {
		if ( false === get_option( self::OPTION ) ) {
			$d              = self::defaults();
			$admins         = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
			$d['author_id'] = $admins ? (int) $admins[0] : 1;
			add_option( self::OPTION, $d, '', false );
		}
	}

	public static function all() {
		$raw = (array) get_option( self::OPTION, array() );
		// 1.1 and older: "featured_image" on/off became the featured image mode.
		if ( ! isset( $raw['auto_featured'] ) && isset( $raw['featured_image'] ) ) {
			$raw['auto_featured'] = $raw['featured_image'] ? 'branded' : 'none';
		}
		unset( $raw['featured_image'], $raw['auto_source'] );
		// 1.4.0 test builds had one site-wide Arabic voice: both automations keep it.
		if ( isset( $raw['voice_ar'] ) && ! isset( $raw['auto_voice'] ) ) {
			$raw['auto_voice'] = (string) $raw['voice_ar'];
			$raw['kw_voice']   = (string) $raw['voice_ar'];
		}
		unset( $raw['voice_ar'] );
		// 1.1.9: the switcher's mode and its free / paid lists became one ordered list of backup models.
		if ( ! isset( $raw['switch_list'] ) && isset( $raw['switch_text'] ) ) {
			$old = 'off' === $raw['switch_text'] ? array() : preg_split( '/[\s,]+/', ( $raw['switch_free_list'] ?? '' ) . "\n" . ( $raw['switch_paid_list'] ?? '' ) );
			$raw['switch_list'] = self::model_lines( implode( "\n", (array) $old ) );
		}
		unset( $raw['switch_text'], $raw['switch_free_list'], $raw['switch_paid_list'], $raw['switch_tries'], $raw['switch_cooldown'], $raw['img_timeout'], $raw['img_cooldown'] );
		// The single "Publishing times" box became the weekly plan: copy it to every day.
		foreach ( array( 'feeds' => 'publish_times', 'keywords' => 'kw_publish_times' ) as $auto => $old ) {
			if ( ! empty( $raw[ $old ] ) && empty( array_filter( (array) ( $raw['sched_plan'][ $auto ] ?? array() ) ) ) ) {
				$raw['sched_plan'][ $auto ] = array_fill( 0, 7, (string) $raw[ $old ] );
			}
		}
		return wp_parse_args( $raw, self::defaults() );
	}

	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/** API key from wp-config constant wins over the stored option. */
	public static function api_key() {
		if ( defined( 'KAW_OPENROUTER_KEY' ) && KAW_OPENROUTER_KEY ) {
			return KAW_OPENROUTER_KEY;
		}
		return (string) self::get( 'api_key' );
	}

	/** Voices for Arabic articles, picked per article (Generate) and per automation: key => label. Each non-default voice is a prompt on the Prompts screen. */
	public static function arabic_voices() {
		return array(
			'default' => 'Standard (the writing style only)',
			'bein'    => 'Sport News',
		);
	}

	public static function sanitize( $in ) {
		$in      = is_array( $in ) ? $in : array();
		$d       = self::defaults();
		$old     = self::all();
		$section = sanitize_key( $in['_section'] ?? '' );
		unset( $in['_section'] );

		// The Schedule screen saves one automation's card at a time: keep the other one.
		if ( 'schedule' === $section ) {
			$auto = 'keywords' === ( $in['_auto'] ?? '' ) ? 'keywords' : 'feeds';
			$plan = (array) $old['sched_plan'];
			$on   = (array) $old['sched_on'];
			$plan[ $auto ] = (array) ( $in['sched_plan'][ $auto ] ?? array() );
			$on[ $auto ]   = array();
			for ( $w = 0; $w < 7; $w++ ) {
				$on[ $auto ][ $w ] = empty( $in['sched_on'][ $auto ][ $w ] ) ? 0 : 1;
			}
			$in['sched_plan'] = $plan;
			$in['sched_on']   = $on;
			add_action( 'shutdown', function () use ( $auto ) {
				KAW_Schedule::reflow( $auto ); // Scheduled posts move to the new times.
			} );
		}
		unset( $in['_auto'] );

		// Removing every row of My links sends nothing: that means "no links".
		if ( 'settings' === $section && ! isset( $in['my_links'] ) ) {
			$in['my_links'] = array();
		}
		foreach ( self::$checkboxes[ $section ] ?? array() as $k ) {
			$in[ $k ] = empty( $in[ $k ] ) ? 0 : 1;
		}
		// Anything this form did not send keeps its stored value.
		$in  = array_merge( $old, $in );
		$out = array();

		/* ---- Settings ---- */
		// Keep the stored key when the password field is left blank.
		$out['api_key']        = '' !== trim( (string) $in['api_key'] ) ? sanitize_text_field( trim( $in['api_key'] ) ) : $old['api_key'];
		if ( 'textkey' === $section && ! empty( $in['api_key_clear'] ) ) {
			$out['api_key'] = ''; // Settings → Text AI → Remove key (OpenRouter).
		}
		$out['model']          = self::model_id( $in['model'] ) ? self::model_id( $in['model'] ) : $d['model'];
		// 1.1.1: temperature, max output tokens and the monthly budget are gone (writing is never limited).
		$modes                    = array_keys( KAW_AI::switch_modes() );
		$out['switch_img']        = in_array( $in['switch_img'], $modes, true ) ? $in['switch_img'] : 'off';
		$out['switch_list']       = self::model_lines( $in['switch_list'] );
		$out['text_default']      = (string) strtok( self::model_lines( $in['text_default'] ?? '' ) . "\n", "\n" );
		if ( 'settings' === $section && '' !== $out['text_default'] && false === strpos( $out['text_default'], '::' ) ) {
			$out['model'] = $out['text_default']; // An OpenRouter default is also OpenRouter's own model.
		}

		$tids                  = KAW_Providers::ids();
		$out['text_providers'] = self::text_providers( (array) $in['text_providers'], (array) $old['text_providers'], false );
		$torder                = array_values( array_intersect( array_map( 'sanitize_key', (array) $in['text_order'] ), $tids ) );
		if ( 'settings' === $section && ! empty( $in['text_chain_sent'] ) ) {
			// The writer (1.1.9: one provider; 1.1.2-1.1.8 chips: first = writes, the rest = backups); the others are off.
			$chain = array_values( array_unique( array_intersect( array_map( 'sanitize_key', (array) ( $in['text_chain'] ?? array() ) ), $tids ) ) );
			foreach ( $tids as $tid ) {
				$out['text_providers'][ $tid ]['enabled'] = in_array( $tid, $chain, true ) ? 1 : 0;
			}
			$torder = $chain;
		} elseif ( 'textkey' === $section && ! empty( $in['_chain_add'] ) ) {
			// A provider connected while nothing else can write goes first.
			$add = sanitize_key( $in['_chain_add'] );
			if ( in_array( $add, $tids, true ) ) {
				$out['text_providers'][ $add ]['enabled'] = 1;
				$torder = array_merge( array( $add ), array_diff( $torder, array( $add ) ) );
			}
		} elseif ( 'settings' === $section && isset( $in['text_write'] ) ) {
			// "Write with" and "If it fails, try": those providers are on, in that order; the rest are off.
			$chain = array_merge( array( (string) $in['text_write'] ), array_map( 'strval', (array) ( $in['text_backup'] ?? array() ) ) );
			$chain = array_values( array_unique( array_intersect( array_map( 'sanitize_key', $chain ), $tids ) ) );
			$chain = $chain ? $chain : array( 'openrouter' );
			foreach ( $tids as $tid ) {
				$out['text_providers'][ $tid ]['enabled'] = in_array( $tid, $chain, true ) ? 1 : 0;
			}
			$torder = $chain;
		}
		$out['text_order']     = array_values( array_unique( array_merge( $torder, $tids ) ) );

		$ids                  = array_keys( KAW_Images::providers() );
		$out['img_default']   = in_array( $in['img_default'], array_merge( array( 'auto' ), $ids ), true ) ? $in['img_default'] : 'auto';
		$out['img_providers'] = self::providers( (array) $in['img_providers'], (array) $old['img_providers'], 'settings' === $section );
		$order                = array_values( array_intersect( array_map( 'sanitize_key', (array) $in['img_order'] ), $ids ) );
		$out['img_order']     = array_values( array_unique( array_merge( $order, $ids ) ) );
		$out['img_failover']  = empty( $in['img_failover'] ) ? 0 : 1;
		$out['img_retries']   = min( 3, max( 1, (int) $in['img_retries'] ) );
		$out['img_final']     = 'none' === $in['img_final'] ? 'none' : 'branded';

		$out['language']         = in_array( $in['language'], array( 'auto', 'en', 'ar' ), true ) ? $in['language'] : 'auto';
		$out['author_id']        = max( 1, (int) $in['author_id'] );
		$out['default_category'] = max( 1, (int) $in['default_category'] );
		$out['site_voice']       = sanitize_textarea_field( (string) $in['site_voice'] );
		$out['auto_voice']       = array_key_exists( (string) $in['auto_voice'], self::arabic_voices() ) ? (string) $in['auto_voice'] : 'default';
		$out['kw_voice']         = array_key_exists( (string) $in['kw_voice'], self::arabic_voices() ) ? (string) $in['kw_voice'] : 'default';
		// The prompt contains XML-style tags, so it is stored raw (admins only, never rendered unescaped).
		$prompt                  = trim( str_replace( "\r\n", "\n", (string) $in['writing_prompt'] ) );
		$out['writing_prompt']   = ( trim( KAW_Prompt::default_style() ) === $prompt ) ? '' : mb_substr( $prompt, 0, 30000 );
		$out['ext_rel']          = 'nofollow' === $in['ext_rel'] ? 'nofollow' : 'follow';
		foreach ( array( 'ext_new_tab', 'ext_no_lead', 'ext_skip_video', 'ext_check_live' ) as $k ) {
			$out[ $k ] = empty( $in[ $k ] ) ? 0 : 1;
		}
		$out['ext_block_domains'] = sanitize_textarea_field( (string) $in['ext_block_domains'] );
		$out['my_links']          = self::my_links( (array) $in['my_links'] );
		$out['my_links_max']      = min( 5, max( 0, (int) $in['my_links_max'] ) );
		$out['my_links_count']    = 'shared' === $in['my_links_count'] ? 'shared' : 'extra';

		/* ---- Automation ---- */
		$out['enabled']        = empty( $in['enabled'] ) ? 0 : 1;
		$out['kw_enabled']      = empty( $in['kw_enabled'] ) ? 0 : 1;
		$out['kw_per_day']      = min( 48, max( 1, (int) $in['kw_per_day'] ) );
		$out['kw_start']        = min( 23, max( 0, (int) $in['kw_start'] ) );
		$out['kw_end']          = min( 24, max( 1, (int) $in['kw_end'] ) );
		$out['kw_publish_times'] = '';
		$out['sched_plan']       = array();
		$out['sched_on']         = array();
		foreach ( array( 'feeds', 'keywords' ) as $auto ) {
			for ( $w = 0; $w < 7; $w++ ) {
				$out['sched_plan'][ $auto ][ $w ] = implode( ', ', self::times( (string) ( $in['sched_plan'][ $auto ][ $w ] ?? '' ) ) );
				$out['sched_on'][ $auto ][ $w ]   = isset( $in['sched_on'][ $auto ][ $w ] ) ? ( empty( $in['sched_on'][ $auto ][ $w ] ) ? 0 : 1 ) : 1;
			}
		}
		$out['kw_publish_mode'] = in_array( $in['kw_publish_mode'], array( 'draft', 'publish', 'schedule' ), true ) ? $in['kw_publish_mode'] : 'draft';
		$out['kw_target_words'] = min( 3000, max( 150, (int) $in['kw_target_words'] ) );
		$out['kw_min_words']    = min( $out['kw_target_words'], max( 100, (int) $in['kw_min_words'] ) );
		$out['kw_model']        = self::model_id( $in['kw_model'] );
		$out['kw_featured']     = in_array( $in['kw_featured'], array( 'branded', 'ai', 'ai_branded', 'none' ), true ) ? $in['kw_featured'] : 'branded';
		$out['kw_images']       = min( 6, max( 0, (int) $in['kw_images'] ) );
		$out['kw_img_provider'] = in_array( $in['kw_img_provider'], $ids, true ) ? $in['kw_img_provider'] : '';
		$out['kw_img_model']    = self::model_id( $in['kw_img_model'] );
		$out['kw_internal']     = min( 5, max( 0, (int) $in['kw_internal'] ) );
		$out['kw_ext_max']      = min( 5, max( 0, (int) $in['kw_ext_max'] ) );
		$out['kw_credits']      = empty( $in['kw_credits'] ) ? 0 : 1;
		$out['kw_type']        = isset( KAW_Generate::types()[ $in['kw_type'] ] ) ? $in['kw_type'] : 'news';
		$out['kw_facts']       = 'none' === $in['kw_facts'] ? 'none' : 'news';
		$out['kw_category']    = max( 0, (int) $in['kw_category'] );
		$out['kw_order']       = 'random' === $in['kw_order'] ? 'random' : 'oldest';
		$out['posts_per_day']  = min( 48, max( 1, (int) $in['posts_per_day'] ) );
		$out['active_start']   = min( 23, max( 0, (int) $in['active_start'] ) );
		$out['active_end']     = min( 24, max( 1, (int) $in['active_end'] ) );
		$out['publish_times']  = '';
		$out['publish_mode']   = in_array( $in['publish_mode'], array( 'draft', 'publish', 'schedule' ), true ) ? $in['publish_mode'] : 'draft';
		$out['target_words']   = min( 3000, max( 150, (int) $in['target_words'] ) );
		$out['min_words']      = min( $out['target_words'], max( 100, (int) $in['min_words'] ) );
		$out['fetch_interval'] = min( 1440, max( 10, (int) $in['fetch_interval'] ) );
		$out['max_item_age']   = min( 168, max( 2, (int) $in['max_item_age'] ) );
		$out['auto_model']     = self::model_id( $in['auto_model'] );
		$out['auto_featured']  = in_array( $in['auto_featured'], array( 'branded', 'ai', 'ai_branded', 'none' ), true ) ? $in['auto_featured'] : 'branded';
		$out['auto_images']    = min( 6, max( 0, (int) $in['auto_images'] ) );
		$out['auto_img_provider'] = in_array( $in['auto_img_provider'], $ids, true ) ? $in['auto_img_provider'] : '';
		$out['auto_img_model'] = self::model_id( $in['auto_img_model'] );
		$out['auto_internal']  = min( 5, max( 0, (int) $in['auto_internal'] ) );
		$out['ext_enabled']    = empty( $in['ext_enabled'] ) ? 0 : 1;
		$out['ext_max']        = min( 5, max( 1, (int) $in['ext_max'] ) );
		$out['append_credits'] = empty( $in['append_credits'] ) ? 0 : 1;
		$out['boost_keywords'] = sanitize_textarea_field( (string) $in['boost_keywords'] );
		$out['block_keywords'] = sanitize_textarea_field( (string) $in['block_keywords'] );

		if ( (int) $out['fetch_interval'] !== (int) $old['fetch_interval'] ) {
			add_action( 'shutdown', array( 'KAW_Scheduler', 'reschedule' ) );
		}
		return $out;
	}

	/**
	 * Publishing times from free text ("9, 13:30, 18h00, ٢٠:٠٠") as sorted "HH:MM" values.
	 *
	 * @return string[]
	 */
	public static function times( $text ) {
		$text = strtr( (string) $text, array( '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9' ) );
		preg_match_all( '/(\d{1,2})(?:\s*[:.hH]\s*(\d{2}))?/', $text, $m, PREG_SET_ORDER );
		$out = array();
		foreach ( $m as $x ) {
			$h  = (int) $x[1];
			$mi = isset( $x[2] ) && '' !== $x[2] ? (int) $x[2] : 0;
			if ( $h <= 23 && $mi <= 59 ) {
				$out[ sprintf( '%02d:%02d', $h, $mi ) ] = true;
			}
		}
		$out = array_keys( $out );
		sort( $out );
		return array_slice( $out, 0, 48 );
	}

	/** Your own external links: rows without a valid URL or topic words are dropped. */
	private static function my_links( array $rows ) {
		$out = array();
		foreach ( array_slice( array_values( $rows ), 0, 200 ) as $r ) {
			$url  = esc_url_raw( trim( (string) ( $r['url'] ?? '' ) ), array( 'http', 'https' ) );
			$keys = mb_substr( sanitize_text_field( (string) ( $r['keys'] ?? '' ) ), 0, 300 );
			if ( ! $url || '' === trim( $keys ) || ! wp_http_validate_url( $url ) ) {
				continue;
			}
			$out[] = array(
				'url'    => $url,
				'keys'   => $keys,
				'anchor' => mb_substr( sanitize_text_field( (string) ( $r['anchor'] ?? '' ) ), 0, 120 ),
				'rel'    => in_array( $r['rel'] ?? '', array( 'follow', 'nofollow', 'sponsored' ), true ) ? $r['rel'] : 'follow',
			);
		}
		return $out;
	}

	/** A list of model IDs, one per line (commas and spaces also separate them). */
	public static function model_lines( $v ) {
		$ids = array_filter( array_map( array( __CLASS__, 'model_id' ), preg_split( '/[\s,]+/', (string) $v ) ) );
		return implode( "\n", array_slice( array_values( array_unique( $ids ) ), 0, 30 ) );
	}

	/** Model IDs: letters, digits and / : @ . _ - only. */
	public static function model_id( $v ) {
		return mb_substr( preg_replace( '#[^A-Za-z0-9/:@._\-]#', '', (string) $v ), 0, 190 );
	}

	/**
	 * Image provider settings. Blank key fields keep the saved key; "clear" removes it.
	 *
	 * @param bool $form True when posted from the Settings screen (unticked "enabled" means off).
	 */
	private static function providers( array $in, array $old, $form ) {
		$out = array();
		foreach ( array_keys( KAW_Images::providers() ) as $id ) {
			$p   = (array) ( $in[ $id ] ?? array() );
			$o   = (array) ( $old[ $id ] ?? array() );
			$key = trim( (string) ( $p['key'] ?? '' ) );
			if ( ! empty( $p['clear'] ) ) {
				$key = '';
			} elseif ( '' === $key ) {
				$key = (string) ( $o['key'] ?? '' );
			}
			$out[ $id ] = array(
				'enabled' => $form ? ( empty( $p['enabled'] ) ? 0 : 1 ) : ( empty( $p['enabled'] ?? $o['enabled'] ?? 0 ) ? 0 : 1 ),
				'key'     => sanitize_text_field( $key ),
				'account' => preg_replace( '/[^A-Za-z0-9]/', '', (string) ( $p['account'] ?? ( $o['account'] ?? '' ) ) ),
				'model'   => self::model_id( $p['model'] ?? ( $o['model'] ?? '' ) ),
			);
		}
		return $out;
	}

	/**
	 * Text AI provider settings. Blank key fields keep the saved key; "clear" removes it.
	 * OpenRouter's key and model stay in api_key and model.
	 */
	private static function text_providers( array $in, array $old, $form ) {
		$out = array();
		foreach ( KAW_Providers::ids() as $id ) {
			$p   = (array) ( $in[ $id ] ?? array() );
			$o   = (array) ( $old[ $id ] ?? array() );
			$key = trim( (string) ( $p['key'] ?? '' ) );
			if ( ! empty( $p['clear'] ) ) {
				$key = '';
			} elseif ( '' === $key ) {
				$key = (string) ( $o['key'] ?? '' );
			}
			$price = function ( $k ) use ( $p, $o ) {
				$v = trim( (string) ( $p[ $k ] ?? ( $o[ $k ] ?? '' ) ) );
				return '' === $v ? '' : (string) min( 10000, max( 0, round( (float) str_replace( ',', '.', $v ), 4 ) ) );
			};
			$effort     = (string) ( $p['effort'] ?? ( $o['effort'] ?? 'medium' ) );
			$out[ $id ] = array(
				'enabled'   => $form ? ( empty( $p['enabled'] ) ? 0 : 1 ) : ( empty( $o['enabled'] ) ? 0 : 1 ),
				'key'       => 'openrouter' === $id ? '' : sanitize_text_field( $key ),
				'account'   => preg_replace( '/[^A-Za-z0-9]/', '', (string) ( $p['account'] ?? ( $o['account'] ?? '' ) ) ),
				'model'     => 'openrouter' === $id ? '' : self::model_id( $p['model'] ?? ( $o['model'] ?? '' ) ),
				'effort'    => in_array( $effort, array( 'low', 'medium', 'high' ), true ) ? $effort : 'medium',
				'price_in'  => $price( 'price_in' ),
				'price_out' => $price( 'price_out' ),
			);
		}
		return $out;
	}

	/**
	 * Settings → Text AI → Connect / Replace key / Remove key: saves one provider's key straight away.
	 * $chain_add: also make this provider the writer.
	 */
	public static function save_text_key( $pid, $key, $account = '', $clear = false, $chain_add = false ) {
		$in = array( '_section' => 'textkey' );
		if ( 'openrouter' === $pid ) {
			$in['api_key']       = $clear ? '' : $key;
			$in['api_key_clear'] = $clear ? 1 : 0;
		} else {
			$row = $clear ? array( 'clear' => 1 ) : array( 'key' => $key );
			if ( '' !== $account ) {
				$row['account'] = $account;
			}
			$in['text_providers'] = array( $pid => $row );
		}
		if ( $chain_add ) {
			$in['_chain_add'] = $pid;
		}
		return update_option( self::OPTION, $in );
	}

	public static function lines( $key ) {
		$raw = (string) self::get( $key );
		return array_values( array_filter( array_map( 'trim', explode( "\n", strtolower( $raw ) ) ) ) );
	}
}
