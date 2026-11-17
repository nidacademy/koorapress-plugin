<?php
defined( 'ABSPATH' ) || exit;

/**
 * Picks the next story, has the AI write it, and saves the post.
 */
class KAW_Writer {

	const MAX_OVERLAP = 0.15; // Max share of 8-word phrases copied from sources.
	const LOCK        = 'kaw_generate_lock';
	const REPAIR_WORDS = 640; // Our count runs ~2% above Rank Math's, so aim clear of its 600 floor.

	/**
	 * Generate the next article if the schedule allows it.
	 *
	 * @param bool $force Skip schedule checks (manual "generate now"). Budget and key checks still apply.
	 * @return array|WP_Error Result with post_id, or WP_Error explaining why nothing ran.
	 */
	public static function generate_next( $force = false ) {
		$s = KAW_Settings::all();

		if ( ! $force ) {
			if ( empty( $s['enabled'] ) ) {
				return new WP_Error( 'kaw_off', 'Automation is turned off.' );
			}
			$hour = (int) current_time( 'G' );
			if ( $hour < (int) $s['active_start'] || $hour >= (int) $s['active_end'] ) {
				return new WP_Error( 'kaw_hours', 'Outside active hours.' );
			}
			if ( self::count_today() >= (int) $s['posts_per_day'] ) {
				return new WP_Error( 'kaw_cap', 'Daily post limit reached.' );
			}
			$span = max( 1, (int) $s['active_end'] - (int) $s['active_start'] ) * HOUR_IN_SECONDS;
			$gap  = 0.8 * $span / max( 1, (int) $s['posts_per_day'] );
			if ( time() - (int) get_option( 'kaw_last_generate', 0 ) < $gap ) {
				return new WP_Error( 'kaw_gap', 'Waiting for the next slot.' );
			}
		}
		if ( ! KAW_Settings::api_key() ) {
			return new WP_Error( 'kaw_no_key', 'OpenRouter API key is not set.' );
		}
		if ( (float) $s['monthly_budget'] > 0 && KAW_Logger::month_cost() >= (float) $s['monthly_budget'] ) {
			KAW_Logger::error( 'budget', 'Monthly budget reached; generation paused.' );
			return new WP_Error( 'kaw_budget', 'Monthly budget reached.' );
		}
		if ( get_transient( self::LOCK ) ) {
			return new WP_Error( 'kaw_locked', 'Another generation is running.' );
		}

		set_transient( self::LOCK, 1, 10 * MINUTE_IN_SECONDS );
		update_option( 'kaw_last_generate', time(), false );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 );
		}

		try {
			$job_id = KAW_Jobs::enqueue_top( 'auto', false );
			if ( is_wp_error( $job_id ) ) {
				return $job_id;
			}
			KAW_Jobs::run_pending();
			$job = KAW_Jobs::get( $job_id );
			if ( $job && 'done' === $job->status ) {
				return array( 'post_id' => (int) $job->post_id, 'status' => get_post_status( $job->post_id ), 'usage' => array( 'cost' => (float) $job->cost ) );
			}
			return new WP_Error( 'kaw_job', $job && $job->message ? $job->message : 'Queued; it will be written in the background.' );
		} finally {
			delete_transient( self::LOCK );
		}
	}

	public static function count_today() {
		$q = new WP_Query( array(
			'post_type'      => 'post',
			'post_status'    => array( 'publish', 'future', 'draft', 'pending' ),
			'meta_key'       => '_kaw_generated',
			'date_query'     => array( array( 'column' => 'post_date', 'after' => wp_date( 'Y-m-d 00:00:00' ), 'inclusive' => true ) ),
			'fields'         => 'ids',
			'posts_per_page' => 100,
			'no_found_rows'  => true,
		) );
		// Scheduled posts carry a future post_date, so also count by creation time.
		$by_created = (int) get_option( 'kaw_created_' . wp_date( 'Ymd' ), 0 );
		return max( count( $q->posts ), $by_created );
	}

	/** @return array|WP_Error */
	public static function write_story( array $story ) {
		$s          = KAW_Settings::all();
		$categories = get_categories( array( 'hide_empty' => false ) );
		$cat_names  = wp_list_pluck( $categories, 'name' );

		KAW_Jobs::step( 'Reading the source articles' );
		// Give the AI the full source articles, not just the RSS one-liners.
		foreach ( $story['items'] as $i => $it ) {
			$it->fulltext = ( $i < 3 && ! KAW_Links::is_video( $it->url ) ) ? KAW_Extract::article_text( KAW_Links::clean_url( $it->url ) ) : '';
		}

		$links = KAW_Links::for_story( $story );
		KAW_Jobs::step( 'Writing the article with AI' );
		$ai    = KAW_AI::chat( KAW_Prompt::messages( $story, $links, $cat_names, $s ) );
		if ( is_wp_error( $ai ) ) {
			KAW_Logger::error( 'ai', $ai->get_error_message(), array( 'story' => $story['title'] ) );
			return $ai;
		}
		KAW_Logger::add_cost( $ai['usage']['cost'] );

		$data = KAW_AI::parse_json( $ai['content'] );
		if ( 'length' === ( $ai['finish'] ?? '' ) ) {
			KAW_Logger::error( 'ai', 'AI reply was cut off by the Max output tokens limit; raise it in Settings.', array( 'story' => $story['title'] ) );
		}
		if ( is_array( $data ) && ! empty( $data['content_html'] ) && is_string( $data['content_html'] ) ) {
			$data = self::repair( $data, $story, $s, $ai );
		}
		$check = self::validate( $data, $story, $s );
		if ( is_wp_error( $check ) ) {
			KAW_Selector::mark( $story['all_ids'], 'failed', 0, mb_substr( $check->get_error_message(), 0, 190 ) );
			KAW_Logger::error( 'write', $check->get_error_message(), array(
				'story' => $story['title'],
				'usage' => $ai['usage'],
				'reply' => mb_substr( $ai['content'], 0, 3000 ),
			) );
			return $check;
		}

		KAW_Jobs::step( 'Saving the post' );
		$post_id = self::save_post( $data, $story, $s, $categories, $ai, $links );
		if ( is_wp_error( $post_id ) ) {
			KAW_Logger::error( 'save', $post_id->get_error_message(), array( 'story' => $story['title'] ) );
			return $post_id;
		}

		if ( KAW_Settings::get( 'featured_image' ) ) {
			KAW_Jobs::step( 'Creating the featured image' );
			$att = KAW_Image::attach( $post_id, (string) ( $data['image_label'] ?? '' ), array_slice( array_filter( (array) ( $data['highlight'] ?? array() ), 'is_string' ), 0, 3 ) );
			$kw  = strtolower( trim( (string) ( $data['focus_keyword'] ?? '' ) ) );
			if ( ! is_wp_error( $att ) && '' !== $kw ) {
				// Rank Math "keyword in image alt" test: make sure the alt text contains the focus keyword.
				$title = get_the_title( $post_id );
				$alt   = false !== strpos( ' ' . KAW_Text::normalize( $title ) . ' ', ' ' . KAW_Text::normalize( $kw ) . ' ' ) ? $title : ucwords( $kw ) . ': ' . $title;
				update_post_meta( $att, '_wp_attachment_image_alt', $alt );
			}
			if ( is_wp_error( $att ) ) {
				// A missing image never blocks the article.
				KAW_Logger::error( 'image', 'Featured image failed: ' . $att->get_error_message(), array( 'post_id' => $post_id ) );
			}
		}

		KAW_Jobs::step( 'Checking Rank Math SEO' );
		// Safety net: never leave combined keyword density above Rank Math's limit.
		$cap = KAW_SEO::cap_density( $post_id );
		if ( $cap['dropped'] ) {
			KAW_Logger::info( 'seo', sprintf( 'Keyword density %s%% → %s%%: removed related keywords %s.', $cap['before'], $cap['after'], implode( ', ', $cap['dropped'] ) ), array( 'post_id' => $post_id ) );
		}
		$seo = KAW_SEO::checks( $post_id );
		$failed = array();
		foreach ( $seo['tests'] as $t ) {
			if ( ! $t['ok'] ) {
				$failed[] = $t['label'] . ( $t['info'] ? ' (' . $t['info'] . ')' : '' );
			}
		}
		KAW_Logger::info( 'seo', sprintf( 'Rank Math checks: %d/%d passed.', $seo['passed'], $seo['total'] ), array( 'post_id' => $post_id, 'keyword' => $seo['keyword'], 'failed' => $failed ) );

		KAW_Selector::mark( $story['all_ids'], 'used', $post_id );
		$key = 'kaw_created_' . wp_date( 'Ymd' );
		update_option( $key, (int) get_option( $key, 0 ) + 1, false );

		KAW_Logger::info( 'write', sprintf( 'Created "%s" (%s).', get_the_title( $post_id ), get_post_status( $post_id ) ), array(
			'post_id' => $post_id,
			'sources' => $story['sources'],
			'model'   => $ai['model'],
			'usage'   => $ai['usage'],
		) );

		return array( 'post_id' => $post_id, 'status' => get_post_status( $post_id ), 'usage' => $ai['usage'] );
	}

	private static function validate( $data, array $story, array $s ) {
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'kaw_json', 'AI reply was not valid JSON.' );
		}
		foreach ( array( 'title', 'content_html' ) as $k ) {
			if ( empty( $data[ $k ] ) || ! is_string( $data[ $k ] ) ) {
				return new WP_Error( 'kaw_field', "AI reply is missing \"{$k}\"." );
			}
		}
		$words = KAW_Text::word_count( $data['content_html'] );
		// 10% grace so a near-miss isn't thrown away after paying for it.
		if ( $words < (int) floor( (int) $s['min_words'] * 0.9 ) ) {
			return new WP_Error( 'kaw_short', "Article too short ({$words} words)." );
		}
		$source_text = '';
		foreach ( $story['items'] as $it ) {
			$source_text .= ' ' . $it->title . '. ' . $it->summary . ' ' . ( $it->fulltext ?? '' );
		}
		$overlap = KAW_Text::overlap_ratio( $data['content_html'], $source_text );
		if ( $overlap > self::MAX_OVERLAP ) {
			return new WP_Error( 'kaw_overlap', sprintf( 'Too much text copied from sources (%d%%).', round( $overlap * 100 ) ) );
		}
		return true;
	}

	private static function save_post( array $d, array $story, array $s, array $categories, array $ai, array $links ) {
		$content  = wp_kses( $d['content_html'], self::allowed_tags() );
		$enforced = KAW_Links::enforce( $content, $links );
		$content  = $enforced['html'];
		$content  = KAW_SEO::boost_density( $content, strtolower( trim( (string) ( $d['focus_keyword'] ?? '' ) ) ), array_filter( (array) ( $d['related_keywords'] ?? array() ), 'is_string' ) );
		if ( $enforced['missing'] ) {
			KAW_Logger::info( 'links', sprintf( '%d of the supplied links were not used.', count( $enforced['missing'] ) ), array( 'missing' => $enforced['missing'] ) );
		}

		if ( ! empty( $s['append_credits'] ) ) {
			$links = array();
			$seen  = array();
			foreach ( $story['items'] as $it ) {
				if ( isset( $seen[ $it->source ] ) ) {
					continue;
				}
				$seen[ $it->source ] = true;
				$links[]             = '<a href="' . esc_url( $it->url ) . '" target="_blank" rel="nofollow noopener">' . esc_html( $it->source ) . '</a>';
			}
			$content .= "\n<p class=\"kaw-sources\"><em>Sources: " . implode( ', ', $links ) . '</em></p>';
		}

		$category = (int) $s['default_category'];
		if ( ! empty( $d['category'] ) ) {
			foreach ( $categories as $c ) {
				if ( 0 === strcasecmp( trim( $d['category'] ), $c->name ) ) {
					$category = (int) $c->term_id;
					break;
				}
			}
		}

		$postarr = array(
			'post_type'     => 'post',
			'post_title'    => sanitize_text_field( $d['title'] ),
			'post_content'  => $content,
			'post_excerpt'  => sanitize_text_field( $d['excerpt'] ?? '' ),
			'post_name'     => KAW_SEO::slug_for( (string) ( $d['focus_keyword'] ?? '' ), $d['title'] ),
			'post_author'   => (int) $s['author_id'],
			'post_category' => array( $category ),
			'post_status'   => 'draft',
		);

		if ( 'publish' === $s['publish_mode'] ) {
			$postarr['post_status'] = 'publish';
		} elseif ( 'schedule' === $s['publish_mode'] ) {
			$ts                      = self::next_slot( $s );
			$postarr['post_status']  = 'future';
			$postarr['post_date']    = wp_date( 'Y-m-d H:i:s', $ts );
			$postarr['post_date_gmt'] = gmdate( 'Y-m-d H:i:s', $ts );
		}

		$post_id = wp_insert_post( wp_slash( $postarr ), true );
		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		if ( ! empty( $d['tags'] ) && is_array( $d['tags'] ) ) {
			wp_set_post_tags( $post_id, array_slice( array_map( 'sanitize_text_field', $d['tags'] ), 0, 8 ) );
		}

		$meta = array(
			'rank_math_title'         => sanitize_text_field( $d['seo_title'] ?? '' ),
			'rank_math_description'   => sanitize_text_field( $d['meta_description'] ?? '' ),
			'rank_math_focus_keyword' => KAW_SEO::keyword_field( (string) ( $d['focus_keyword'] ?? '' ), (array) ( $d['related_keywords'] ?? array() ) ),
			'rank_math_primary_category' => $category,
			'_kaw_generated'          => 1,
			'_kaw_model'              => $ai['model'],
			'_kaw_cost'               => $ai['usage']['cost'],
			'_kaw_tokens'             => $ai['usage']['prompt_tokens'] + $ai['usage']['completion_tokens'],
			'_kaw_sources'            => wp_json_encode( array_map( function ( $it ) {
				return array( 'source' => $it->source, 'title' => $it->title, 'url' => $it->url, 'image' => $it->image_url );
			}, $story['items'] ) ),
		);
		foreach ( $meta as $k => $v ) {
			if ( '' !== $v ) {
				update_post_meta( $post_id, $k, wp_slash( $v ) );
			}
		}

		return $post_id;
	}

	private static function allowed_tags() {
		return array(
			'p'          => array(),
			'h2'         => array(),
			'h3'         => array(),
			'strong'     => array(),
			'em'         => array(),
			'blockquote' => array(),
			'a'          => array( 'href' => true ),
		);
	}

	/** Which Rank Math checks the AI draft would fail that a second pass can fix. */
	public static function repair_needs( array $data ) {
		$needs = array();
		if ( KAW_Text::word_count( (string) $data['content_html'] ) < self::REPAIR_WORDS ) {
			$needs[] = 'length';
		}
		if ( '' === KAW_SEO::title_power_word( (string) ( $data['seo_title'] ?? '' ) ) ) {
			$needs[] = 'power';
		}
		return $needs;
	}

	/** One extra AI call to fix length / power word; keeps the original when the fix is worse. */
	private static function repair( array $data, array $story, array $s, array &$ai ) {
		$needs = self::repair_needs( $data );
		if ( ! $needs ) {
			return $data;
		}
		KAW_Jobs::step( 'Improving length and SEO title' );
		$res = KAW_AI::chat( KAW_Prompt::repair_messages( $story, $data, $needs, $s ) );
		if ( is_wp_error( $res ) ) {
			KAW_Logger::error( 'repair', $res->get_error_message() );
			return $data;
		}
		KAW_Logger::add_cost( $res['usage']['cost'] );
		$ai['usage']['cost']              += $res['usage']['cost'];
		$ai['usage']['prompt_tokens']     += $res['usage']['prompt_tokens'];
		$ai['usage']['completion_tokens'] += $res['usage']['completion_tokens'];

		$fix    = KAW_AI::parse_json( $res['content'] );
		$before = KAW_Text::word_count( $data['content_html'] );
		$log    = array( 'needs' => $needs, 'words_before' => $before, 'title_before' => $data['seo_title'] ?? '', 'finish' => $res['finish'] );
		if ( ! is_array( $fix ) ) {
			KAW_Logger::error( 'repair', 'SEO repair reply could not be read' . ( 'length' === $res['finish'] ? ' (cut off: raise Max output tokens in Settings).' : '.' ), array( 'finish' => $res['finish'], 'reply' => mb_substr( $res['content'], -500 ) ) );
			return $data;
		}
		if ( is_array( $fix ) ) {
			if ( in_array( 'length', $needs, true ) && ! empty( $fix['content_html'] ) && is_string( $fix['content_html'] ) && KAW_Text::word_count( $fix['content_html'] ) > $before ) {
				$data['content_html'] = $fix['content_html'];
			}
			if ( in_array( 'power', $needs, true ) && ! empty( $fix['seo_title'] ) && is_string( $fix['seo_title'] )
				&& '' !== KAW_SEO::title_power_word( $fix['seo_title'] ) && mb_strlen( $fix['seo_title'] ) <= 70 ) {
				$data['seo_title'] = $fix['seo_title'];
			}
		}
		$log['words_after'] = KAW_Text::word_count( $data['content_html'] );
		$log['title_after'] = $data['seo_title'] ?? '';
		$log['cost']        = $res['usage']['cost'];
		KAW_Logger::info( 'repair', sprintf( 'SEO repair pass: %d → %d words.', $before, $log['words_after'] ), $log );
		return $data;
	}

	/**
	 * Run the repair pass on an existing AutoWriter post (e.g. drafts made before it existed).
	 *
	 * @return array|WP_Error { before, after } Rank Math check counts.
	 */
	public static function repair_post( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || ! get_post_meta( $post_id, '_kaw_generated', true ) ) {
			return new WP_Error( 'kaw_repair', 'Not an AutoWriter post.' );
		}
		$s      = KAW_Settings::all();
		$before = KAW_SEO::checks( $post_id );
		$items  = array();
		foreach ( (array) json_decode( (string) get_post_meta( $post_id, '_kaw_sources', true ), true ) as $x ) {
			$o           = (object) array( 'source' => $x['source'] ?? '', 'title' => $x['title'] ?? '', 'url' => $x['url'] ?? '', 'summary' => '', 'published_at' => '' );
			$o->fulltext = KAW_Links::is_video( $o->url ) ? '' : KAW_Extract::article_text( KAW_Links::clean_url( $o->url ) );
			$items[]     = $o;
		}
		$kw   = strtolower( trim( explode( ',', (string) get_post_meta( $post_id, 'rank_math_focus_keyword', true ) )[0] ) );
		$data = array(
			'content_html'  => $post->post_content,
			'seo_title'     => (string) get_post_meta( $post_id, 'rank_math_title', true ),
			'focus_keyword' => $kw,
		);
		$ai   = array( 'usage' => array( 'cost' => 0, 'prompt_tokens' => 0, 'completion_tokens' => 0 ) );
		$new  = self::repair( $data, array( 'items' => $items, 'title' => $post->post_title ), $s, $ai );

		// Only links that were already in the post may survive.
		$links = array( 'internal' => array(), 'external' => array() );
		$home  = wp_parse_url( home_url(), PHP_URL_HOST );
		preg_match_all( '#<a\s[^>]*href=(["\'])(.*?)\1#is', $post->post_content, $lm );
		foreach ( $lm[2] as $href ) {
			$href = html_entity_decode( $href );
			$host = wp_parse_url( $href, PHP_URL_HOST );
			$links[ ( ! $host || $host === $home ) ? 'internal' : 'external' ][] = array( 'url' => $href, 'title' => '', 'source' => '' );
		}
		$content = KAW_Links::enforce( wp_kses( $new['content_html'], self::allowed_tags() ), $links )['html'];
		$content = KAW_SEO::boost_density( $content, $kw, array_slice( KAW_SEO::all_keywords( $post_id ), 1 ) );

		wp_update_post( wp_slash( array( 'ID' => $post_id, 'post_content' => $content ) ) );
		update_post_meta( $post_id, 'rank_math_title', wp_slash( sanitize_text_field( $new['seo_title'] ) ) );
		update_post_meta( $post_id, '_kaw_cost', (float) get_post_meta( $post_id, '_kaw_cost', true ) + $ai['usage']['cost'] );
		KAW_SEO::backfill_related( $post_id );
		KAW_SEO::cap_density( $post_id );

		return array( 'before' => $before, 'after' => KAW_SEO::checks( $post_id ), 'cost' => $ai['usage']['cost'] );
	}

	/** Next publish time for schedule mode, spaced across active hours. */
	private static function next_slot( array $s ) {
		global $wpdb;
		$gap  = (int) ( max( 1, (int) $s['active_end'] - (int) $s['active_start'] ) * HOUR_IN_SECONDS / max( 1, (int) $s['posts_per_day'] ) );
		$last = $wpdb->get_var(
			"SELECT MAX(p.post_date_gmt) FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_kaw_generated' WHERE p.post_status IN ('publish','future')"
		);
		$ts   = max( time() + 15 * MINUTE_IN_SECONDS, $last ? strtotime( $last . ' UTC' ) + $gap : 0 );

		// Push into active hours (site timezone).
		$tz = wp_timezone();
		for ( $i = 0; $i < 48; $i++ ) {
			$h = (int) ( new DateTime( '@' . $ts ) )->setTimezone( $tz )->format( 'G' );
			if ( $h >= (int) $s['active_start'] && $h < (int) $s['active_end'] ) {
				break;
			}
			$ts += HOUR_IN_SECONDS;
		}
		return $ts;
	}
}
