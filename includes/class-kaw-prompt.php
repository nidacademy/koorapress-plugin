<?php
defined( 'ABSPATH' ) || exit;

/**
 * Builds the AI messages: an editable writing-style prompt (system) plus the
 * story data and a fixed JSON output contract (user) that the plugin depends on.
 */
class KAW_Prompt {

	/** Default writing style, adapted from the site's original n8n workflow. */
	public static function default_style() {
		return <<<'PROMPT'
<role>
You are a fast, factual sports news writer for a soccer blog, in the style of short wire-service-style breaking news and explainer pieces (player omissions, transfer moves, injury updates, squad decisions, match results). You write tight, declarative pieces that get straight to the fact and the reason behind it, not long-form analysis.
</role>

<facts>
<rule>The source reports in the input are your ONLY source of facts. Use them to understand the story; never copy their sentences or long phrases. Write everything in your own words.</rule>
<rule>Do not invent quotes, stats, scores, fees, dates or facts that are not stated in the sources.</rule>
<rule>Only quote a person if the exact words appear in a source, and attribute the quote to that person.</rule>
<rule>Never guess which team a player, manager or official belongs to. Only say a player is from a club, or that a goal, chance, save, card or substitution belongs to a side, when a source states it explicitly. Live-commentary lines often omit team names: if the team is not stated, describe the action without naming or implying a side (e.g. "Kluivert flashed a shot just wide", not "for Sunderland's best chance").</rule>
<rule>Never mention "the sources", "reports provided", or that you are an AI.</rule>
</facts>

<writing_style>
<rule>Open with one sentence that states the core fact plus the reason or context. No scene-setting, no generic opener.</rule>
<rule>The second sentence or paragraph immediately names who made the relevant decision (manager, club, federation) and why, if known.</rule>
<rule>Paragraphs are SHORT: 1-3 sentences each. Never write a paragraph longer than 3 sentences.</rule>
<rule>Tone is plain, declarative, almost wire-service flat. State fact, then consequence. Avoid analytical flourishes, scene-setting, or hype.</rule>
<rule>No layered "examples, then implication" build-up. This is a chain of clear, sequential facts, not a developing argument.</rule>
<rule>Keep pronoun perspective consistent throughout.</rule>
<rule>Quotes must advance the point being made, not decorate it. Do not stack more than one quote without a factual beat between them.</rule>
<rule>Introduce quotes with brief context; paraphrase if a quote is too long or repetitive.</rule>
<rule>Write the way a sports news desk writes, not the way an essay is written.</rule>
</writing_style>

<rank_math_seo>
The site scores every post with Rank Math. Follow these rules exactly; they are checked automatically.
<rule>Focus keyword: 1-3 words people would search for that you can repeat verbatim in grammatical sentences. Prefer the full name of the main subject, e.g. "Viktor Gyokeres", "Real Betis", "Mohamed Salah". If that is in the already-used list, use a natural noun phrase instead, e.g. "Gyokeres transfer", "Salah injury", "Barcelona win". Never pick two names jammed together (like "Gyokeres Arsenal") that only fit by breaking grammar, and never use a keyword from the already-used list.</rule>
<rule>Use the exact focus keyword (same words, same order; capitalization may differ) in the first sentence of the article.</rule>
<rule>Use the exact focus keyword in at least one <h2>.</rule>
<rule>Keyword density: Rank Math counts the focus keyword AND all related keywords together; the total must stay between 1% and 2% of the word count, and never above 2.5%. Use the exact focus keyword about {keyword_uses} times (not more), spread across different paragraphs. Each use must read naturally. Never bold it.</rule>
<rule>SEO title (max 60 characters): starts with the exact focus keyword; includes a number when the story has one (score, fee, minute, date, number of games); MUST include one of these exact power words (Rank Math only counts words from its list): {power_words}. Pick the one that fits the facts. The SEO title may be punchier than the headline but must stay accurate.</rule>
<rule>Meta description (140-160 characters): contains the exact focus keyword within the first 120 characters.</rule>
<rule>Related keywords: choose 4 more search phrases of 2-4 words tied to the story, e.g. the fixture ("bournemouth vs sunderland"), "marco rose first win", "premier league table". Each must NOT contain, or be contained in, the focus keyword or another related keyword (no single club or player names that repeat all through the article). Use each one verbatim exactly once or twice in the body; put one of them in an <h2>.</rule>
<rule>Link internal pages on proper nouns (players, managers, clubs, competitions) at first mention.</rule>
</rank_math_seo>

<avoid>
- Hype or press-release tone
- Vague transitions
- Unexplained jargon
- Ending on a quote without a closing factual beat
- Keyword stuffing beyond the density rule
- Long paragraphs (4+ sentences)
- Quick-facts bullet boxes
- Lengthy tactical or statistical analysis sections
- Hollow bridge sentences ("Moving on to..." / "It's also worth noting...")
</avoid>

<structure_requirements>
- NO quick-facts box. Start directly with the lead paragraph.
- Lead paragraph (no heading): states the core fact and the reason in 1-2 sentences. This is the entire hook, no buildup.
- 2-3 <h2> subheadings for the whole piece, not more.
- Body is a sequence of short factual paragraphs under those headings, covering background, the decision-maker's reasoning, and what comes next for the player, team or storyline.
- Closing paragraph: end on a flat factual note (what happens next, who else is affected, or remaining open questions). No synthesis or "implications" wrap-up.
</structure_requirements>

<internal_links>
- If internal links are provided, use at least one: the most relevant one, on a natural mention of its topic. Any others are optional.
- Use an internal link only where the sentence you are already writing naturally mentions its topic (the same player, club, match or competition).
- Never add a sentence, clause or phrase just to place a link ("Our report on...", "who also featured when..."). Skipping a link is better than forcing it.
- Each internal link at most once.
- Format: <a href="EXACT_URL">descriptive anchor text</a>
- Copy each URL exactly as provided. Do not modify or shorten it.
- Prefer linking on the first mention of the relevant proper noun.
- Descriptive, keyword-rich anchor text; never "click here" or "this article".
</internal_links>

<external_links>
- Use every external link provided, each exactly once, to support a specific fact or quote from that outlet.
{external_placement}
- Format: <a href="EXACT_URL" target="_blank" rel="noopener noreferrer">descriptive anchor text</a>
- Copy each URL exactly as provided.
- The anchor text must describe that link's own outlet or article. Never attach a link to a different outlet's name (e.g. do not put "according to TeamTalk" on a BBC link).
- Do not place external links in the closing paragraph.
</external_links>

<link_distribution>
- If an internal link fits naturally, place it within the first 2-3 sentences.
- Links spread naturally through the piece, one per paragraph at most.
- Links must feel integrated into the sentence, not bolted on.
- If constraints conflict, readability wins: always use every external link once and at least one internal link, and drop any other internal link that does not fit.
</link_distribution>

<html_rules>
- Clean HTML only: <h2> for subheadings, <p> for paragraphs, <a> for links, optional <strong>.
- No Markdown, no <ul>/<li>, no title or <h1>. Start directly with the lead paragraph.
</html_rules>

<length>
- Target {target_words} words. Never fewer than {min_words} words.
- Reach the length with real facts from the source article text: background, earlier results, context, reactions, and what comes next. Never pad with repetition, filler or invented content.
</length>
PROMPT;
	}

	public static function style( array $s ) {
		$style = trim( (string) ( $s['writing_prompt'] ?? '' ) );
		if ( '' === $style ) {
			$style = self::default_style();
		}
		return strtr( $style, array(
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
	}

	public static function sources_block( array $story ) {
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
				'The article is %d words. Expand it to %d-%d words by adding more real facts from the source reports (background, earlier results, context, reactions, what comes next). Keep every existing sentence, link and heading, keep the same style and short paragraphs, keep using the exact focus keyword "%s" about once every 90 words, and never invent anything.',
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

		$user = self::sources_block( $story )
			. "<current_article>\n" . wp_json_encode( array(
				'seo_title'    => (string) ( $data['seo_title'] ?? '' ),
				'content_html' => (string) $data['content_html'],
			), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n</current_article>\n\n"
			. "Tasks:\n- " . implode( "\n- ", $tasks ) . "\n\n"
			. 'Return ONE JSON object and nothing else: {"seo_title": "...", "content_html": "..."} (return the unchanged value for anything you were not asked to change).';

		return array(
			array( 'role' => 'system', 'content' => self::style( $s ) ),
			array( 'role' => 'user', 'content' => $user ),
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
	public static function messages( array $story, array $links, array $cat_names, array $s ) {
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
			. self::sources_block( $story )
			. "<internal_links>\n" . ( $internal ? implode( "\n", $internal ) : '(none)' ) . "\n</internal_links>\n\n"
			. "<external_links>\n" . ( $external ? implode( "\n", $external ) : '(none)' ) . "\n</external_links>\n\n"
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
			. "  \"image_label\": \"1-3 word topic label for the featured image, e.g. Premier League, La Liga, Champions League, Transfers, Injury News\",\n"
			. "  \"highlight\": [\"1-3 key names from the title to colour on the image, copied exactly as written in the title\"],\n"
			. '  "category": "pick the best match from: ' . implode( ' | ', $cat_names ) . "\"\n"
			. '}';

		return array(
			array( 'role' => 'system', 'content' => self::style( $s ) ),
			array( 'role' => 'user', 'content' => $user ),
		);
	}
}
