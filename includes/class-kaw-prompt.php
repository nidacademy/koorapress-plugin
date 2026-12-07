<?php
defined( 'ABSPATH' ) || exit;

/**
 * Builds the AI messages: an editable writing-style prompt (system) plus the
 * story data and a fixed JSON output contract (user) that the plugin depends on.
 */
class KAW_Prompt {

	/** Default writing style (the Prompts screen can edit it). */
	public static function default_style() {
		return KAW_Prompts::default_style();
	}

	public static function style( array $s ) {
		$style = KAW_Prompts::get( 'style' );
		$out = strtr( $style, array(
			'{target_words}' => (int) $s['target_words'],
			'{min_words}'    => (int) $s['min_words'],
			'{power_words}'  => implode( ', ', KAW_SEO::usable_power_words() ),
			'{keyword_uses}' => max( 5, (int) round( (int) $s['target_words'] * 0.009 ) ),
			'{site_name}'    => get_bloginfo( 'name' ),
			'{site_voice}'   => (string) $s['site_voice'],
			'{external_placement}' => ! empty( $s['ext_no_lead'] )
				? '- Place external links in the body, never in the lead paragraph, so readers get the story here before being sent elsewhere.'
				: '- External links may appear anywhere except the closing paragraph, including the lead.',
		) );
		// Added after a custom prompt too, so switching the language never needs a prompt rewrite.
		if ( KAW_Lang::is_ar() ) {
			$out .= "\n\n" . KAW_Prompts::get( 'avoid_ar' ) . "\n\n" . self::arabic_rules();
			if ( 'bein' === ( $s['voice_ar'] ?? '' ) ) {
				$out .= "\n\n" . KAW_Prompts::get( 'voice_bein' );
			}
			return $out;
		}
		return $out . "\n\n" . KAW_Prompts::get( 'avoid' );
	}

	/** Rules for Arabic articles written from (usually English) source reports. */
	public static function arabic_rules() {
		return KAW_Prompts::get( 'language_ar' );
	}

	/** English => Arabic names the site already uses, for the AI to copy. */
	public static function glossary_block( array $glossary ) {
		if ( ! $glossary ) {
			return '';
		}
		$lines = array();
		foreach ( $glossary as $en => $ar ) {
			$lines[] = '- ' . $en . ' = ' . $ar;
		}
		return "<glossary>\n" . implode( "\n", $lines ) . "\n</glossary>\n\n";
	}

	public static function sources_block( array $story ) {
		if ( empty( $story['items'] ) ) {
			return "<source_reports>\n(none: see the assignment)\n</source_reports>\n\n";
		}
		$sources = array();
		foreach ( $story['items'] as $i => $it ) {
			$sources[] = sprintf(
				"[Source %d] %s%s\nHeadline: %s\nSummary: %s%s",
				$i + 1,
				$it->source,
				! empty( $it->published_at ) ? ', published ' . $it->published_at . ' UTC' : '',
				$it->title,
				! empty( $it->summary ) ? $it->summary : '(no summary)',
				! empty( $it->fulltext ) ? "\nArticle text:\n" . $it->fulltext : ''
			);
		}
		return "<source_reports>\n" . implode( "\n\n", $sources ) . "\n</source_reports>\n\n";
	}

	/**
	 * Second pass when Rank Math checks would fail: lengthen the article and/or rewrite the SEO title.
	 *
	 * @param array $needs Any of 'length', 'power'.
	 */
	public static function repair_messages( array $story, array $data, array $needs, array $s ) {
		$keyword = (string) ( $data['focus_keyword'] ?? '' );
		$tasks   = array();
		if ( in_array( 'length', $needs, true ) ) {
			$tasks[] = sprintf(
				'The article is %d words. Expand it to %d-%d words by adding more real facts from the source reports (background, earlier results, context, reactions, what comes next). Keep using the exact focus keyword "%s" about once every 90 words. Every added paragraph must say something the article does not say yet: never repeat, copy or reword a paragraph that is already in it, and never add a section that retells the match. If the sources hold no more facts, add fewer words; repeated text is removed and wastes the pass. ' . str_replace( '%', '%%', KAW_Prompts::get( 'repair' ) ),
				KAW_Text::word_count( $data['content_html'] ),
				(int) $s['target_words'] - 50,
				(int) $s['target_words'] + 50,
				$keyword
			);
		}
		if ( in_array( 'power', $needs, true ) ) {
			$tasks[] = sprintf(
				'Rewrite the SEO title (max 60 characters) so it starts with the exact focus keyword "%s", keeps any number, stays accurate, and includes one of these exact power words: %s.',
				$keyword,
				implode( ', ', KAW_SEO::usable_power_words() )
			);
		}

		if ( ! in_array( 'length', $needs, true ) ) {
			// Title only: send a summary of the article and ask for the title alone (much faster).
			$user = "<current_article>\n" . wp_json_encode( array(
				'seo_title' => (string) ( $data['seo_title'] ?? '' ),
				'opening'   => mb_substr( wp_strip_all_tags( (string) $data['content_html'] ), 0, 600 ),
			), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n</current_article>\n\n"
				. "Tasks:\n- " . implode( "\n- ", $tasks ) . "\n\n"
				. 'Return ONE JSON object and nothing else: {"seo_title": "..."}';
		} else {
			$user = self::sources_block( $story )
				. "<current_article>\n" . wp_json_encode( array(
					'seo_title'    => (string) ( $data['seo_title'] ?? '' ),
					'content_html' => (string) $data['content_html'],
				), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n</current_article>\n\n"
				. "Tasks:\n- " . implode( "\n- ", $tasks ) . "\n\n"
				. 'Return ONE JSON object and nothing else: {"seo_title": "...", "content_html": "..."} (return the unchanged value for anything you were not asked to change).';
		}

		return array(
			array( 'role' => 'system', 'content' => self::style( $s ) ),
			array( 'role' => 'user', 'content' => $user ),
		);
	}

	/** The site's own external links that fit this story (Settings → Link rules → My links). */
	public static function own_links_block( array $own ) {
		if ( ! $own ) {
			return '';
		}
		$lines = array();
		foreach ( $own as $l ) {
			$lines[] = '- ' . $l['url'] . '  (topic: ' . $l['match'] . ( '' !== (string) $l['anchor'] ? '; suggested anchor: ' . $l['anchor'] : '' ) . ')';
		}
		return "<site_links>\n" . implode( "\n", $lines ) . "\n"
			. "Extra external links chosen by the site. Use each at most once, only where a sentence you are already writing mentions its topic, with the suggested anchor or a close natural variant (e.g. a club or competition name). Never add a sentence just to place one, never use them in the closing paragraph, and skip any that does not fit. Same format as external links.\n</site_links>\n\n";
	}

	/** Plan for a long article (from outline_messages), as an <outline> block. */
	public static function outline_block( $outline ) {
		if ( ! is_array( $outline ) || empty( $outline['sections'] ) ) {
			return '';
		}
		return "<outline>\nFollow this plan: keep its angle, section order and the facts listed for each section (each fact once). Headings may be reworded for SEO.\n"
			. wp_json_encode( $outline, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) . "\n</outline>\n\n";
	}

	/** Outline-first call for long articles. */
	public static function outline_messages( array $story, array $s, array $o ) {
		$target   = (int) $s['target_words'];
		$sections = max( 3, min( 8, (int) round( $target / 260 ) ) );
		$plan     = strtr( KAW_Prompts::get( 'outline' ), array( '{target_words}' => $target, '{sections}' => $sections ) );
		$user     = self::assignment_block( $o ) . self::sources_block( $story ) . $plan
			. ( KAW_Lang::is_ar() ? "\nWrite headings, facts, takeaways and FAQ in Arabic." : '' );
		return array(
			array( 'role' => 'system', 'content' => 'You are a senior football editor planning an article. Use only the supplied source reports.' ),
			array( 'role' => 'user', 'content' => $user ),
		);
	}

	/** Sources written in the article's own language are easy to copy: say so firmly. */
	public static function copying_block( array $story ) {
		$same = false;
		foreach ( $story['items'] as $it ) {
			if ( 'notes' !== ( $it->feed_id ?? '' ) && KAW_Lang::has_arabic( $it->title . ' ' . ( $it->summary ?? '' ) ) === KAW_Lang::is_ar() ) {
				$same = true;
				break;
			}
		}
		if ( ! $same ) {
			return '';
		}
		return "<copying>\nSome source reports are written in the same language as your article. Rewrite every fact completely in your own words and sentence structure: never reuse more than 5 consecutive words from a source, except names, titles of competitions and direct quotes. Do not follow their paragraph order or wording. Your article is checked automatically for copied phrases and rejected if it copies.\n</copying>\n\n";
	}

	/** Ask for copied paragraphs to be rewritten in original wording. */
	public static function rewrite_messages( array $data, array $copied, array $s ) {
		$list = array();
		foreach ( $copied as $i => $c ) {
			$list[] = ( $i + 1 ) . '. ' . $c['html'];
		}
		$user = "<current_article>\n" . (string) $data['content_html'] . "\n</current_article>\n\n"
			. "<copied_paragraphs>\n" . implode( "\n", $list ) . "\n</copied_paragraphs>\n\n"
			. 'The paragraphs listed above repeat the wording of the source reports too closely. Rewrite each of them completely in your own words and sentence structure (no more than 5 consecutive words from the original, except names and direct quotes), keeping the same facts, the same links with the same URLs, and the exact focus keyword "' . ( $data['focus_keyword'] ?? '' ) . '" where it was used. Leave every other paragraph and every heading exactly as it is. Keep the same language.' . "\n\n"
			. 'Return ONE JSON object and nothing else: {"content_html": "the full article with those paragraphs rewritten"}';
		return array(
			array( 'role' => 'system', 'content' => self::style( $s ) ),
			array( 'role' => 'user', 'content' => $user ),
		);
	}

	/** JSON key asking for image prompts (AI images / stock photo searches). */
	private static function image_prompts_spec( $count ) {
		if ( $count < 1 ) {
			return '';
		}
		return sprintf(
			"  \"image_prompts\": [%d objects {\"prompt\": \"English prompt for an AI image generator: a realistic editorial football photo of the scene in this story (stadium, pitch action, fans, ball, boots, training ground, press room). No text, letters, numbers, logos or club crests, and no real, identifiable people: show players from behind, at a distance or in generic kits\", \"query\": \"2-4 English words to search a stock photo library, e.g. football stadium night\", \"alt\": \"image alt text in the article language, max 120 characters; the first one contains the focus keyword\"}; each image shows a different scene]\n",
			$count
		);
	}

	/** Focus keywords already used on recent posts (Rank Math keyword-uniqueness test). */
	public static function used_keywords( $limit = 80 ) {
		global $wpdb;
		$rows = $wpdb->get_col( $wpdb->prepare(
			"SELECT m.meta_value FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id
			 WHERE m.meta_key = 'rank_math_focus_keyword' AND m.meta_value <> '' AND p.post_type = 'post' AND p.post_status IN ('publish','future','draft','pending')
			 ORDER BY p.post_date DESC LIMIT %d",
			$limit
		) );
		$out = array();
		foreach ( $rows as $r ) {
			// Rank Math stores several keywords comma-separated; the first is the focus keyword.
			$k = strtolower( trim( explode( ',', $r )[0] ) );
			if ( '' !== $k ) {
				$out[ $k ] = true;
			}
		}
		return array_keys( $out );
	}

	/**
	 * @param array $links { internal: [ {url,title} ], external: [ {url,title,source} ] }
	 */
	/**
	 * Manual-article instructions (Generate screen): article type, main keyword,
	 * extra instructions, and what to do without sources.
	 */
	public static function assignment_block( array $o ) {
		$lines = array();
		$types = KAW_Generate::types();
		$type  = $o['type'] ?? '';
		if ( $type && isset( $types[ $type ] ) && ( 'news' !== $type || ! empty( $o['keyword'] ) ) ) {
			$lines[] = '<rule>Article type: ' . $types[ $type ][0] . '. ' . $types[ $type ][1] . ' Where this conflicts with structure_requirements or writing_style, follow this rule.</rule>';
		}
		if ( ! empty( $o['keyword'] ) ) {
			$lines[] = '<rule>Main keyword: "' . $o['keyword'] . '". The article is about this topic. Use it, or its closest natural form in the article language, as the focus keyword, even if it appears in the already-used list.</rule>';
		}
		if ( ! empty( $o['no_sources'] ) ) {
			$lines[] = '<rule>No source reports are given. Write an evergreen piece from well-established general football knowledge only. Do not report recent results, transfers, injuries, quotes or dates you cannot be sure of; avoid exact current-season numbers. When a fact may have changed, say so in general terms.</rule>';
		}
		if ( ! empty( $o['extra'] ) ) {
			$lines[] = '<rule>Editor instructions (follow them unless they break the fact rules): ' . $o['extra'] . '</rule>';
		}
		return $lines ? "<assignment>\n" . implode( "\n", $lines ) . "\n</assignment>\n\n" : '';
	}

	/**
	 * @param array $o Writer options: type, keyword, extra, no_sources, image_prompts (count), category_fixed.
	 */
	public static function messages( array $story, array $links, array $cat_names, array $s, array $glossary = array(), array $o = array() ) {
		$internal = array();
		foreach ( $links['internal'] as $l ) {
			$internal[] = '- ' . $l['url'] . '  (page about: ' . $l['title'] . ')';
		}
		$external = array();
		foreach ( $links['external'] as $l ) {
			$external[] = '- ' . $l['url'] . '  (' . $l['source'] . ': ' . $l['title'] . ')';
		}

		$used  = self::used_keywords();
		$voice = trim( (string) $s['site_voice'] );
		$user  = 'Today is ' . wp_date( 'l j F Y' ) . '. You write for ' . get_bloginfo( 'name' ) . '.'
			. ( $voice ? ' Site voice: ' . $voice : '' ) . "\n\n"
			. self::assignment_block( $o )
			. self::outline_block( $o['outline'] ?? null )
			. self::copying_block( $story )
			. self::sources_block( $story )
			. ( KAW_Lang::is_ar() ? self::glossary_block( $glossary ) : '' )
			. "<internal_links>\n" . ( $internal ? implode( "\n", $internal ) : '(none)' ) . "\n</internal_links>\n\n"
			. "<external_links>\n" . ( $external ? implode( "\n", $external ) : '(none)' ) . "\n</external_links>\n\n"
			. self::own_links_block( (array) ( $links['own'] ?? array() ) )
			. "<already_used_focus_keywords>\n" . ( $used ? implode( ', ', $used ) : '(none)' ) . "\n</already_used_focus_keywords>\n\n"
			. "First decide the news angle, headline and focus keyword, then write the article following all the rules.\n\n"
			. "Return ONE JSON object and nothing else, with exactly these keys:\n"
			. "{\n"
			. "  \"title\": \"plain news headline, max 70 characters, names the main player/team\",\n"
			. "  \"content_html\": \"the article body as HTML, following the rules\",\n"
			. "  \"excerpt\": \"1-2 sentence summary, max 200 characters\",\n"
			. "  \"seo_title\": \"max 60 characters, starts with the focus keyword, per the Rank Math rules\",\n"
			. "  \"meta_description\": \"140-160 characters, focus keyword within the first 120\",\n"
			. "  \"focus_keyword\": \"2-3 word phrase, lowercase, used verbatim in the article\",\n"
			. "  \"related_keywords\": [\"4 related phrases, lowercase, each used verbatim at least twice in the article\"],\n"
			. "  \"tags\": [\"3-6 tags: teams, players, competitions\"],\n"
			. ( KAW_Lang::is_ar()
				? "  \"image_label\": \"1-3 word Arabic topic label for the featured image, e.g. الدوري الإنجليزي، الدوري الإسباني، دوري أبطال أوروبا، سوق الانتقالات، أخبار الإصابات\",\n"
				: "  \"image_label\": \"1-3 word topic label for the featured image, e.g. Premier League, La Liga, Champions League, Transfers, Injury News\",\n" )
			. "  \"highlight\": [\"1-3 key names from the title to colour on the image, copied exactly as written in the title\"],\n"
			. self::image_prompts_spec( (int) ( $o['image_prompts'] ?? 0 ) )
			. ( ! empty( $o['category_fixed'] )
				? '  "category": "' . $o['category_fixed'] . "\"\n"
				: '  "category": "pick the best match from: ' . implode( ' | ', $cat_names ) . "\"\n" )
			. '}';

		return array(
			array( 'role' => 'system', 'content' => self::style( $s ) ),
			array( 'role' => 'user', 'content' => $user ),
		);
	}
}
