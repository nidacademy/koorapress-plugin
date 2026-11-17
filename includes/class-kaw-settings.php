<?php
defined( 'ABSPATH' ) || exit;

/**
 * Plugin settings stored in a single option.
 */
class KAW_Settings {

	const OPTION = 'kaw_settings';

	public static function defaults() {
		return array(
			'enabled'          => 0,             // Kill switch: automation is off until turned on.
			'api_key'          => '',
			'model'            => 'anthropic/claude-sonnet-5.5',
			'temperature'      => 0.6,
			'max_tokens'       => 10000,         // Sonnet reasons before answering; 4000 can truncate the JSON.
			'posts_per_day'    => 5,
			'active_start'     => 7,             // Site-local hour.
			'active_end'       => 23,
			'publish_mode'     => 'draft',       // draft | publish | schedule
			'author_id'        => 0,
			'default_category' => (int) get_option( 'default_category' ),
			'target_words'     => 800,
			'min_words'        => 600,
			'monthly_budget'   => 20,            // USD, 0 = no limit.
			'fetch_interval'   => 30,            // Minutes.
			'max_item_age'     => 36,            // Hours.
			'featured_image'   => 1,             // Branded headline image from assets/backgrounds.
			'ext_enabled'      => 1,             // External (source) links.
			'ext_max'          => 2,
			'ext_rel'          => 'follow',      // follow | nofollow
			'ext_new_tab'      => 1,
			'ext_no_lead'      => 1,
			'ext_skip_video'   => 1,
			'ext_check_live'   => 1,
			'ext_block_domains' => '',
			'append_credits'   => 0,             // Sources are linked inline by the prompt.
			'writing_prompt'   => '',            // Empty = KAW_Prompt::default_style().
			'boost_keywords'   => "world cup\nchampions league\npremier league\nla liga\nreal madrid\nbarcelona\nmanchester united\nmanchester city\nliverpool\narsenal\nchelsea\nmessi\nronaldo\nyamal\nmbappe\nhaaland\ntransfer",
			'block_keywords'   => "live blog\nas it happened\nquiz\npodcast\nbetting\nodds\nboxing\nheavyweight\ngolf\ncricket\ntennis\nformula 1\nf1\nrugby\nnfl\nnba\ndarts\nsnooker\nrace to dubai",
			'site_voice'       => 'Energetic but factual football news for a global English-speaking audience. Clear, short paragraphs.',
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
		return wp_parse_args( (array) get_option( self::OPTION, array() ), self::defaults() );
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

	public static function sanitize( $in ) {
		$d   = self::defaults();
		$old = self::all();
		$out = array();

		$out['enabled']          = empty( $in['enabled'] ) ? 0 : 1;
		// Keep the stored key when the password field is left blank.
		$out['api_key']          = isset( $in['api_key'] ) && '' !== trim( $in['api_key'] ) ? sanitize_text_field( trim( $in['api_key'] ) ) : $old['api_key'];
		$out['model']            = sanitize_text_field( $in['model'] ?? $d['model'] );
		$out['temperature']      = min( 1.5, max( 0, (float) ( $in['temperature'] ?? $d['temperature'] ) ) );
		$out['max_tokens']       = min( 16000, max( 1000, (int) ( $in['max_tokens'] ?? $d['max_tokens'] ) ) );
		$out['posts_per_day']    = min( 48, max( 1, (int) ( $in['posts_per_day'] ?? $d['posts_per_day'] ) ) );
		$out['active_start']     = min( 23, max( 0, (int) ( $in['active_start'] ?? 0 ) ) );
		$out['active_end']       = min( 24, max( 1, (int) ( $in['active_end'] ?? 24 ) ) );
		$out['publish_mode']     = in_array( $in['publish_mode'] ?? '', array( 'draft', 'publish', 'schedule' ), true ) ? $in['publish_mode'] : 'draft';
		$out['author_id']        = max( 1, (int) ( $in['author_id'] ?? 1 ) );
		$out['default_category'] = max( 1, (int) ( $in['default_category'] ?? 1 ) );
		$out['target_words']     = min( 2000, max( 150, (int) ( $in['target_words'] ?? $d['target_words'] ) ) );
		$out['min_words']        = min( $out['target_words'], max( 100, (int) ( $in['min_words'] ?? $d['min_words'] ) ) );
		$out['monthly_budget']   = max( 0, (float) ( $in['monthly_budget'] ?? $d['monthly_budget'] ) );
		$out['fetch_interval']   = min( 1440, max( 10, (int) ( $in['fetch_interval'] ?? $d['fetch_interval'] ) ) );
		$out['max_item_age']     = min( 168, max( 2, (int) ( $in['max_item_age'] ?? $d['max_item_age'] ) ) );
		$out['append_credits']   = empty( $in['append_credits'] ) ? 0 : 1;
		$out['featured_image']   = empty( $in['featured_image'] ) ? 0 : 1;
		foreach ( array( 'ext_enabled', 'ext_new_tab', 'ext_no_lead', 'ext_skip_video', 'ext_check_live' ) as $k ) {
			$out[ $k ] = empty( $in[ $k ] ) ? 0 : 1;
		}
		$out['ext_max']           = min( 5, max( 1, (int) ( $in['ext_max'] ?? $d['ext_max'] ) ) );
		$out['ext_rel']           = ( 'nofollow' === ( $in['ext_rel'] ?? '' ) ) ? 'nofollow' : 'follow';
		$out['ext_block_domains'] = sanitize_textarea_field( $in['ext_block_domains'] ?? '' );
		$out['boost_keywords']   = sanitize_textarea_field( $in['boost_keywords'] ?? '' );
		$out['block_keywords']   = sanitize_textarea_field( $in['block_keywords'] ?? '' );
		$out['site_voice']       = sanitize_textarea_field( $in['site_voice'] ?? '' );
		// The prompt contains XML-style tags, so it is stored raw (admins only, never rendered unescaped).
		$prompt                  = trim( str_replace( "\r\n", "\n", (string) ( $in['writing_prompt'] ?? $old['writing_prompt'] ) ) );
		$out['writing_prompt']   = ( trim( KAW_Prompt::default_style() ) === $prompt ) ? '' : mb_substr( $prompt, 0, 30000 );

		if ( (int) $out['fetch_interval'] !== (int) $old['fetch_interval'] ) {
			add_action( 'shutdown', array( 'KAW_Scheduler', 'reschedule' ) );
		}
		return $out;
	}

	public static function lines( $key ) {
		$raw = (string) self::get( $key );
		return array_values( array_filter( array_map( 'trim', explode( "\n", strtolower( $raw ) ) ) ) );
	}
}
