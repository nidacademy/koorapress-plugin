<?php
defined( 'ABSPATH' ) || exit;

/**
 * Text AI providers: OpenRouter plus direct connections to Anthropic, Google Gemini,
 * OpenAI, DeepSeek and Cloudflare Workers AI.
 *
 * A model of a direct provider is written "provider::model" (for example
 * "anthropic::claude-sonnet-5-5"). Anything without "::" is an OpenRouter model ID,
 * so every setting saved before 1.1.0 keeps working. The switcher, the cooldown and
 * the "models tried" list all work on these strings.
 */
class KAW_Providers {

	const SEP = '::';

	/** Anthropic API version sent with every request. */
	const ANTHROPIC_VERSION = '2026-10-21';

	/** Reply length asked for when nothing sets one: more than an article ever needs, so it never cuts one off. */
	const NO_LIMIT = 32000;

	/**
	 * Provider catalogue: label, fields, default model, suggested models, key page, note.
	 * 'shared' names the image provider whose key (and account) is used when this one's box is empty.
	 */
	public static function catalog() {
		return array(
			'openrouter' => array(
				'label'  => 'OpenRouter',
				'tag'    => 'Hundreds of models',
				'fields' => array( 'key' => 'API key' ),
				'model'  => '',
				'models' => array(),
				'site'   => 'https://openrouter.ai/keys',
				'note'   => 'One key for hundreds of models (Claude, GPT, Gemini, DeepSeek, Llama…), including free ones. The model switcher below works with OpenRouter models.',
				'free'   => true,
			),
			'anthropic'  => array(
				'label'  => 'Anthropic (Claude)',
				'tag'    => 'Claude, strong in Arabic',
				'fields' => array( 'key' => 'API key' ),
				'model'  => 'claude-sonnet-5-5',
				'models' => array( 'claude-sonnet-5-5', 'claude-haiku-5-5', 'claude-opus-5-5', 'claude-fable-5-2' ),
				'site'   => 'https://platform.claude.com/settings/keys',
				'note'   => 'Claude straight from Anthropic, at Anthropic\'s prices. Very good at Arabic.',
				'free'   => false,
			),
			'gemini'     => array(
				'label'  => 'Google Gemini',
				'tag'    => 'Free tier',
				'fields' => array( 'key' => 'API key' ),
				'model'  => 'gemini-3.8-flash',
				'models' => array( 'gemini-3.8-flash', 'gemini-3.5-flash-lite', 'gemini-3.1-flash-lite', 'gemini-4-hydrogen' ),
				'site'   => 'https://aistudio.google.com/apikey',
				'note'   => 'Key from Google AI Studio; it has a free tier. Leave the key empty to use the one saved under Image providers → Google Gemini.',
				'free'   => true,
				'shared' => 'gemini',
			),
			'openai'     => array(
				'label'  => 'OpenAI',
				'tag'    => 'GPT models',
				'fields' => array( 'key' => 'API key' ),
				'model'  => 'gpt-6-luna',
				'models' => array( 'gpt-6-luna', 'gpt-6.1-terra', 'gpt-6.2-sol', 'gpt-5.4-mini' ),
				'site'   => 'https://platform.openai.com/api-keys',
				'note'   => 'GPT models straight from OpenAI. Needs billing on the OpenAI account.',
				'free'   => false,
			),
			'deepseek'   => array(
				'label'  => 'DeepSeek',
				'tag'    => 'Very cheap',
				'fields' => array( 'key' => 'API key' ),
				'model'  => 'deepseek-chat',
				'models' => array( 'deepseek-chat', 'deepseek-reasoner' ),
				'site'   => 'https://platform.deepseek.com/api_keys',
				'note'   => 'Very cheap. Top up the DeepSeek account before use.',
				'free'   => false,
			),
			'cloudflare' => array(
				'label'  => 'Cloudflare Workers AI',
				'tag'    => 'Daily free use',
				'fields' => array( 'account' => 'Account ID', 'key' => 'API token' ),
				'model'  => '@cf/openai/gpt-oss-120b',
				'models' => array( '@cf/openai/gpt-oss-120b', '@cf/meta/llama-3.3-70b-instruct-fp8-fast', '@cf/qwen/qwen3-30b-a3b-fp8', '@cf/openai/gpt-oss-20b' ),
				'site'   => 'https://dash.cloudflare.com/profile/api-tokens',
				'note'   => 'Daily free allowance; open models only, weaker in Arabic. Token needs the "Workers AI" permission. Leave both boxes empty to use the ones saved under Image providers → Cloudflare.',
				'free'   => true,
				'shared' => 'cloudflare',
			),
			'groq'       => array(
				'label'  => 'Groq',
				'tag'    => 'Free tier',
				'fields' => array( 'key' => 'API key' ),
				'model'  => 'openai/gpt-oss-120b',
				'models' => array( 'openai/gpt-oss-120b', 'llama-3.3-70b-versatile', 'qwen/qwen3.8-27b', 'openai/gpt-oss-20b' ),
				'site'   => 'https://console.groq.com/keys',
				'note'   => 'Very fast open models with a free tier (about 30 requests a minute and 1,000 a day per model, but only 8,000 tokens a minute, so long articles can hit the limit). Counted as $0: type a price in the row if you pay.',
				'free'   => true,
			),
		);
	}

	/** Logo of a provider: [ color, path ] (Simple Icons, CC0). */
	public static function logo( $id ) {
		static $logos = null;
		if ( null === $logos ) {
			$logos = include __DIR__ . '/kaw-logos.php';
		}
		return $logos[ $id ] ?? array( 'color' => '#888888', 'path' => '' );
	}

	public static function ids() {
		return array_keys( self::catalog() );
	}

	public static function label( $id ) {
		$c = self::catalog();
		return isset( $c[ $id ] ) ? $c[ $id ]['label'] : $id;
	}

	/* ---------- Model references ---------- */

	/** "anthropic::claude-sonnet-5-5" => [ 'anthropic', 'claude-sonnet-5-5' ]; anything else is OpenRouter. */
	public static function split( $ref ) {
		$ref = (string) $ref;
		$pos = strpos( $ref, self::SEP );
		if ( false !== $pos ) {
			$pid = substr( $ref, 0, $pos );
			if ( in_array( $pid, self::ids(), true ) ) {
				return array( $pid, substr( $ref, $pos + strlen( self::SEP ) ) ); // "openrouter::x" = x, picked by hand.
			}
		}
		return array( 'openrouter', $ref );
	}

	public static function ref( $pid, $model ) {
		return 'openrouter' === $pid ? (string) $model : $pid . self::SEP . $model;
	}

	/** Readable name of a model reference, e.g. "Anthropic (Claude): claude-sonnet-5-5". */
	public static function nice( $ref ) {
		list( $pid, $model ) = self::split( $ref );
		return 'openrouter' === $pid ? $model : self::label( $pid ) . ': ' . $model;
	}

	/* ---------- Settings ---------- */

	/** Saved settings of one provider, with its key from wp-config or the shared image provider when its own box is empty. */
	public static function config( $id ) {
		$all = (array) KAW_Settings::get( 'text_providers' );
		$def = self::catalog()[ $id ] ?? array();
		$c   = (array) ( $all[ $id ] ?? array() );
		$out = array(
			'enabled'   => ! empty( $c['enabled'] ),
			'key'       => (string) ( $c['key'] ?? '' ),
			'account'   => (string) ( $c['account'] ?? '' ),
			'model'     => '' !== trim( (string) ( $c['model'] ?? '' ) ) ? trim( $c['model'] ) : (string) ( $def['model'] ?? '' ),
			'effort'    => (string) ( $c['effort'] ?? 'medium' ),
			'price_in'  => (string) ( $c['price_in'] ?? '' ),
			'price_out' => (string) ( $c['price_out'] ?? '' ),
		);
		if ( 'openrouter' === $id ) {
			$out['key']   = KAW_Settings::api_key();
			$out['model'] = (string) KAW_Settings::get( 'model' );
			return $out;
		}
		if ( self::key_in_config( $id ) ) {
			$out['key'] = (string) constant( self::constant( $id ) );
		}
		if ( ! empty( $def['shared'] ) && class_exists( 'KAW_Images' ) ) {
			$img = KAW_Images::config( $def['shared'] );
			if ( '' === $out['key'] ) {
				$out['key'] = (string) $img['key'];
			}
			if ( '' === $out['account'] ) {
				$out['account'] = (string) $img['account'];
			}
		}
		return $out;
	}

	/** wp-config constant for a provider's key. Gemini and Cloudflare share the image providers' constants. */
	public static function constant( $id ) {
		return 'openrouter' === $id ? 'KAW_OPENROUTER_KEY' : 'KAW_' . strtoupper( $id ) . '_KEY';
	}

	public static function key_in_config( $id ) {
		$c = self::constant( $id );
		return defined( $c ) && constant( $c );
	}

	/** Has what it needs to answer (switched on or not). */
	public static function configured( $id, $cfg = null ) {
		$cfg = $cfg ? $cfg : self::config( $id );
		if ( '' === $cfg['key'] ) {
			return false;
		}
		return 'cloudflare' !== $id || '' !== $cfg['account'];
	}

	/** Switched on and set up. */
	public static function ready( $id ) {
		$cfg = self::config( $id );
		return self::configured( $id, $cfg ); // 1.1.14: connected = usable (the default model is chosen on its own).
	}

	/** Provider ids in the saved order (new providers are appended). */
	public static function order() {
		$saved = array_values( array_filter( (array) KAW_Settings::get( 'text_order' ), 'is_string' ) );
		$ids   = self::ids();
		$out   = array_values( array_intersect( $saved, $ids ) );
		foreach ( $ids as $id ) {
			if ( ! in_array( $id, $out, true ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/** Ready providers, in order. */
	public static function available() {
		return array_values( array_filter( self::order(), array( __CLASS__, 'ready' ) ) );
	}

	/** Model reference of the first ready provider ('' when none is ready). */
	public static function primary() {
		$d = (string) KAW_Settings::get( 'text_default' );
		if ( '' !== $d && KAW_AI::usable( $d ) ) {
			return $d; // The default model chosen in Settings → Text AI (any provider).
		}
		// No default chosen yet: the provider that wrote before 1.1.14 (switched on), else the first connected one.
		$all = self::available();
		foreach ( $all as $id ) {
			if ( self::config( $id )['enabled'] ) {
				return self::ref( $id, self::config( $id )['model'] );
			}
		}
		foreach ( $all as $id ) {
			return self::ref( $id, self::config( $id )['model'] );
		}
		return '';
	}

	/* ---------- Prices ---------- */

	/** Prices Anthropic publishes, USD per 1M tokens [ in, out ]. */
	private static function anthropic_prices() {
		return array(
			'claude-fable-5-2'  => array( 8, 40 ),
			'claude-mythos-5-2' => array( 8, 40 ),
			'claude-fable-5-1'  => array( 10, 50 ),
			'claude-fable-5'    => array( 10, 50 ),
			'claude-opus-5-5'   => array( 4, 20 ),
			'claude-opus-5'     => array( 5, 25 ),
			'claude-opus-4-8'   => array( 5, 25 ),
			'claude-opus-4-7'   => array( 5, 25 ),
			'claude-sonnet-5-5' => array( 2, 10 ),
			'claude-sonnet-5'   => array( 2, 10 ),
			'claude-sonnet-4-6' => array( 3, 15 ),
			'claude-haiku-5-5'  => array( 0.1, 0.5 ),
			'claude-haiku-4-5'  => array( 1, 5 ),
		);
	}

	/**
	 * Price of a direct model, USD per 1M tokens: the price typed in the provider's row,
	 * else Anthropic's published table, else the same model's price on OpenRouter (the
	 * public model list, which passes the providers' own prices on). Null when unknown.
	 *
	 * @return array|null [ in, out ]
	 */
	public static function price( $pid, $model ) {
		$cfg = self::config( $pid );
		if ( '' !== $cfg['price_in'] || '' !== $cfg['price_out'] ) {
			return array( (float) $cfg['price_in'], (float) $cfg['price_out'] );
		}
		if ( 'cloudflare' === $pid || 'groq' === $pid ) {
			return array( 0, 0 ); // Free allowance; type a price in the row when you pay.
		}
		$model = preg_replace( '/-\d{8}$/', '', (string) $model ); // Dated snapshots cost the same.
		if ( 'anthropic' === $pid && isset( self::anthropic_prices()[ $model ] ) ) {
			return self::anthropic_prices()[ $model ];
		}
		$list = KAW_AI::models();
		if ( is_wp_error( $list ) || ! $list ) {
			return null;
		}
		$by    = array_column( $list, null, 'id' );
		$tries = array();
		switch ( $pid ) {
			case 'anthropic':
				$tries[] = 'anthropic/' . preg_replace( '/(\d)-(\d)/', '$1.$2', $model );
				break;
			case 'gemini':
				$tries[] = 'google/' . preg_replace( '#^models/#', '', $model );
				break;
			default:
				$tries[] = $pid . '/' . $model;
		}
		foreach ( $tries as $id ) {
			if ( isset( $by[ $id ] ) ) {
				return array( (float) $by[ $id ]['in'], (float) $by[ $id ]['out'] );
			}
		}
		return null;
	}

	/* ---------- Calls ---------- */

	/**
	 * One chat request to a direct provider. Same reply shape as KAW_AI::chat().
	 *
	 * @param array $opts max_tokens, temperature, reasoning ('low'…), timeout (seconds, already limited).
	 * @param array $cfg  Optional settings to use instead of the saved ones (the Test button).
	 * @return array|WP_Error
	 */
	public static function chat( $pid, $model, array $messages, array $opts, $cfg = null ) {
		$cfg = $cfg ? $cfg : self::config( $pid );
		if ( ! self::configured( $pid, $cfg ) ) {
			return new WP_Error( 'kaw_no_key', self::label( $pid ) . ' is not set up: add its key in Settings → Text AI.' );
		}
		$r = 'anthropic' === $pid ? self::anthropic( $model, $messages, $opts, $cfg ) : self::openai_like( $pid, $model, $messages, $opts, $cfg );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$p                    = self::price( $pid, $model );
		$r['usage']['cost']   = $p ? round( ( $r['usage']['prompt_tokens'] * $p[0] + $r['usage']['completion_tokens'] * $p[1] ) / 1000000, 6 ) : 0.0;
		$r['usage']['priced'] = (bool) $p;
		$r['model']           = self::ref( $pid, $model );
		return $r;
	}

	/** Base URL of the OpenAI-style chat endpoint of a provider. */
	private static function base( $pid, array $cfg ) {
		switch ( $pid ) {
			case 'gemini':
				return 'https://generativelanguage.googleapis.com/v1beta/openai';
			case 'openai':
				return 'https://api.openai.com/v1';
			case 'deepseek':
				return 'https://api.deepseek.com';
			case 'groq':
				return 'https://api.groq.com/openai/v1';
			case 'cloudflare':
				return 'https://api.cloudflare.com/client/v4/accounts/' . rawurlencode( $cfg['account'] ) . '/ai/v1';
		}
		return '';
	}

	/**
	 * Gemini, OpenAI, DeepSeek, Cloudflare and Groq all accept OpenAI's chat format. Models differ in
	 * what they allow (temperature, JSON mode, the size of max_tokens), so a request refused
	 * for one of those is sent again without it (at most three times).
	 */
	private static function openai_like( $pid, $model, array $messages, array $opts, array $cfg ) {
		$body = array(
			'model'           => $model,
			'messages'        => $messages,
			'response_format' => array( 'type' => 'json_object' ),
		);
		if ( isset( $opts['temperature'] ) ) {
			$body['temperature'] = (float) $opts['temperature'];
		}
		// No limit of our own: a high number, lowered to the model's maximum when the provider says so
		// (some, like DeepSeek, would otherwise use a small default).
		$max = ! empty( $opts['max_tokens'] ) ? (int) $opts['max_tokens'] : self::NO_LIMIT;
		if ( 'openai' === $pid ) {
			$body['max_completion_tokens'] = $max; // Newer OpenAI models refuse max_tokens.
		} else {
			$body['max_tokens'] = $max;
		}
		if ( ! empty( $opts['reasoning'] ) && in_array( $pid, array( 'openai', 'gemini', 'groq' ), true ) ) {
			$body['reasoning_effort'] = (string) $opts['reasoning'];
		}
		$url = self::base( $pid, $cfg ) . '/chat/completions';
		for ( $try = 0; $try < 4; $try++ ) {
			$res = self::post( $url, array( 'Authorization' => 'Bearer ' . $cfg['key'] ), $body, (int) ( $opts['timeout'] ?? 180 ), $model );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			list( $code, $data ) = $res;
			if ( 200 === $code && empty( $data['error'] ) && empty( $data['errors'] ) ) {
				break;
			}
			$msg   = self::error_text( $data, $code );
			$fixed = $try < 3 ? self::loosen( $body, $msg ) : null;
			if ( ! $fixed ) {
				return new WP_Error( 'kaw_api', self::label( $pid ) . ' error: ' . $msg );
			}
			$body = $fixed;
		}
		$choice  = $data['choices'][0] ?? array();
		$content = (string) ( $choice['message']['content'] ?? '' );
		$finish  = (string) ( $choice['finish_reason'] ?? '' );
		if ( '' === trim( $content ) && 'length' !== $finish ) {
			return new WP_Error( 'kaw_api', sprintf( '%s returned an empty reply (finish reason: %s).', self::ref( $pid, $model ), $finish ? $finish : 'none' ) );
		}
		return array(
			'content' => $content,
			'model'   => self::ref( $pid, $model ),
			'finish'  => 'max_tokens' === $finish ? 'length' : $finish,
			'usage'   => array(
				'prompt_tokens'     => (int) ( $data['usage']['prompt_tokens'] ?? 0 ),
				'completion_tokens' => (int) ( $data['usage']['completion_tokens'] ?? 0 ),
				'cost'              => 0.0,
				'reasoning_tokens'  => (int) ( $data['usage']['completion_tokens_details']['reasoning_tokens'] ?? 0 ),
			),
		);
	}

	/**
	 * The request body without the part a provider refused, or null when the error is about
	 * something else. Handles: temperature, JSON mode, reasoning effort, a max_tokens above the
	 * model's limit (DeepSeek: "valid range of max_tokens is [1, 8192]"), and max_tokens vs
	 * max_completion_tokens.
	 */
	public static function loosen( array $body, $msg ) {
		$m = strtolower( (string) $msg );
		if ( isset( $body['temperature'] ) && false !== strpos( $m, 'temperature' ) ) {
			unset( $body['temperature'] );
			return $body;
		}
		if ( isset( $body['reasoning_effort'] ) && ( false !== strpos( $m, 'reasoning_effort' ) || false !== strpos( $m, 'reasoning' ) ) ) {
			unset( $body['reasoning_effort'] );
			return $body;
		}
		if ( isset( $body['response_format'] ) && ( false !== strpos( $m, 'response_format' ) || false !== strpos( $m, 'json' ) ) ) {
			unset( $body['response_format'] );
			return $body;
		}
		// Groq's free tier: "Request too large … tokens per minute (TPM): Limit 8000, Requested 40120".
		// Ask for fewer output tokens so the request fits the per-minute budget.
		if ( preg_match( '/limit\s*(\d+)\s*,\s*requested\s*(\d+)/', $m, $x ) ) {
			$over = (int) $x[2] - (int) $x[1];
			foreach ( array( 'max_tokens', 'max_completion_tokens' ) as $k ) {
				if ( isset( $body[ $k ] ) && $over > 0 && $body[ $k ] - $over >= 1024 ) {
					$body[ $k ] = (int) $body[ $k ] - $over - 64;
					return $body;
				}
			}
		}
		foreach ( array( 'max_tokens', 'max_completion_tokens' ) as $k ) {
			if ( ! isset( $body[ $k ] ) || false === strpos( $m, 'max' ) ) {
				continue;
			}
			if ( preg_match( '/\[\s*\d+\s*,\s*(\d+)\s*\]|(?:at most|maximum(?: value)? (?:is|of)|less than or equal to|<=)\s*(\d+)/', $m, $x ) ) {
				$lim = (int) ( $x[1] ? $x[1] : $x[2] );
				if ( $lim > 0 && $lim < $body[ $k ] ) {
					$body[ $k ] = $lim;
					return $body;
				}
			}
			if ( false !== strpos( $m, 'unsupported' ) || false !== strpos( $m, 'not supported' ) ) {
				$other          = 'max_tokens' === $k ? 'max_completion_tokens' : 'max_tokens';
				$body[ $other ] = $body[ $k ];
				unset( $body[ $k ] );
				return $body;
			}
		}
		return null;
	}

	/**
	 * Anthropic Messages API. System messages go into "system"; temperature is not sent
	 * (current Claude models only take the default). "reasoning" low/medium/high becomes the
	 * effort level, so a retry after a cut-off reply thinks less.
	 */
	private static function anthropic( $model, array $messages, array $opts, array $cfg ) {
		$system = array();
		$turns  = array();
		foreach ( $messages as $m ) {
			$role = (string) ( $m['role'] ?? 'user' );
			$text = is_array( $m['content'] ?? '' ) ? wp_json_encode( $m['content'] ) : (string) ( $m['content'] ?? '' );
			if ( 'system' === $role ) {
				$system[] = $text;
				continue;
			}
			$role = 'assistant' === $role ? 'assistant' : 'user';
			$last = count( $turns ) - 1;
			if ( $last >= 0 && $turns[ $last ]['role'] === $role ) {
				$turns[ $last ]['content'] .= "\n\n" . $text; // The API wants turns to alternate.
			} else {
				$turns[] = array( 'role' => $role, 'content' => $text );
			}
		}
		if ( ! $turns || 'user' !== $turns[0]['role'] ) {
			array_unshift( $turns, array( 'role' => 'user', 'content' => 'Follow the instructions.' ) );
		}
		if ( 'assistant' === end( $turns )['role'] ) {
			$turns[] = array( 'role' => 'user', 'content' => 'Continue.' ); // No prefill on current models.
		}
		$body = array(
			'model'      => $model,
			'max_tokens' => ! empty( $opts['max_tokens'] ) ? (int) $opts['max_tokens'] : self::NO_LIMIT,
			'messages'   => $turns,
		);
		if ( $system ) {
			$body['system'] = implode( "\n\n", $system ) . "\n\nReply with the JSON object only: no text before or after it, no code fences.";
		}
		$effort = ! empty( $opts['reasoning'] ) ? (string) $opts['reasoning'] : (string) $cfg['effort'];
		if ( in_array( $effort, array( 'low', 'medium', 'high' ), true ) ) {
			$body['output_config'] = array( 'effort' => $effort );
		}
		$headers = array(
			'x-api-key'         => $cfg['key'],
			'anthropic-version' => self::ANTHROPIC_VERSION,
		);
		for ( $try = 0; $try < 2; $try++ ) {
			$res = self::post( 'https://api.anthropic.com/v1/messages', $headers, $body, (int) ( $opts['timeout'] ?? 180 ), $model );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			list( $code, $data ) = $res;
			if ( 200 === $code && empty( $data['error'] ) ) {
				break;
			}
			$msg = self::error_text( $data, $code );
			// Older Claude models (Haiku 4.5 and before) have no effort setting.
			if ( 0 === $try && isset( $body['output_config'] ) && false !== stripos( $msg, 'effort' ) ) {
				unset( $body['output_config'] );
				continue;
			}
			return new WP_Error( 'kaw_api', 'Anthropic error: ' . $msg );
		}
		$stop = (string) ( $data['stop_reason'] ?? '' );
		if ( 'refusal' === $stop ) {
			return new WP_Error( 'kaw_api', sprintf( '%s declined to write this (%s).', $model, $data['stop_details']['category'] ?? 'refusal' ) );
		}
		$text    = '';
		$thought = false;
		foreach ( (array) ( $data['content'] ?? array() ) as $block ) {
			if ( 'text' === ( $block['type'] ?? '' ) ) {
				$text .= (string) $block['text'];
			} elseif ( in_array( $block['type'] ?? '', array( 'thinking', 'redacted_thinking' ), true ) ) {
				$thought = true;
			}
		}
		$out = (int) ( $data['usage']['output_tokens'] ?? 0 );
		if ( '' === trim( $text ) && 'max_tokens' !== $stop ) {
			return new WP_Error( 'kaw_api', sprintf( '%s returned an empty reply (stop reason: %s).', $model, $stop ? $stop : 'none' ) );
		}
		$in = (int) ( $data['usage']['input_tokens'] ?? 0 ) + (int) ( $data['usage']['cache_read_input_tokens'] ?? 0 ) + (int) ( $data['usage']['cache_creation_input_tokens'] ?? 0 );
		return array(
			'content' => $text,
			'model'   => self::ref( 'anthropic', $model ),
			'finish'  => 'max_tokens' === $stop ? 'length' : $stop,
			'usage'   => array(
				'prompt_tokens'     => $in,
				'completion_tokens' => $out,
				'cost'              => 0.0,
				// Thinking is billed inside output_tokens; the API does not count it apart, so this is an estimate.
				'reasoning_tokens'  => $thought ? max( 1, $out - (int) ceil( mb_strlen( $text ) / 2.5 ) ) : 0,
			),
		);
	}

	/** POST JSON. @return array|WP_Error [ status code, decoded body ] */
	private static function post( $url, array $headers, array $body, $timeout, $model ) {
		$res = wp_remote_post( $url, array(
			'timeout' => max( 5, (int) $timeout ),
			'headers' => $headers + array( 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( $body ),
		) );
		if ( is_wp_error( $res ) ) {
			if ( false !== stripos( $res->get_error_message(), 'timed out' ) ) {
				return new WP_Error( 'kaw_api', sprintf( '%s did not answer within %d seconds.', $model, $timeout ) );
			}
			return $res;
		}
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		return array( (int) wp_remote_retrieve_response_code( $res ), is_array( $data ) ? $data : array() );
	}

	/** Error message from any of the providers' error shapes. */
	private static function error_text( array $data, $code ) {
		if ( isset( $data[0]['error']['message'] ) ) {
			return (string) $data[0]['error']['message']; // Gemini sometimes wraps it in a list.
		}
		if ( ! empty( $data['error'] ) ) {
			return is_array( $data['error'] ) ? (string) ( $data['error']['message'] ?? wp_json_encode( $data['error'] ) ) : (string) $data['error'];
		}
		if ( ! empty( $data['errors'][0]['message'] ) ) {
			return (string) $data['errors'][0]['message']; // Cloudflare.
		}
		return 'HTTP ' . $code;
	}

	/* ---------- Model lists ---------- */

	/**
	 * Text models a provider offers, for the "Load models" button (cached 6 hours).
	 *
	 * @return string[]|WP_Error
	 */
	public static function models( $pid, $cfg = null, $refresh = false ) {
		$cfg = $cfg ? $cfg : self::config( $pid );
		if ( ! self::configured( $pid, $cfg ) ) {
			return new WP_Error( 'kaw_no_key', 'Enter the key first.' );
		}
		$tkey   = 'kaw_tmodels_' . $pid . '_' . substr( md5( $cfg['key'] . $cfg['account'] ), 0, 8 );
		$cached = get_transient( $tkey );
		if ( ! $refresh && is_array( $cached ) ) {
			return $cached;
		}
		$h = array( 'Authorization' => 'Bearer ' . $cfg['key'] );
		switch ( $pid ) {
			case 'anthropic':
				$url = 'https://api.anthropic.com/v1/models?limit=100';
				$h   = array( 'x-api-key' => $cfg['key'], 'anthropic-version' => self::ANTHROPIC_VERSION );
				break;
			case 'cloudflare':
				$url = 'https://api.cloudflare.com/client/v4/accounts/' . rawurlencode( $cfg['account'] ) . '/ai/models/search?task=' . rawurlencode( 'Text Generation' ) . '&per_page=200';
				break;
			default:
				$url = self::base( $pid, $cfg ) . '/models';
		}
		$res = wp_remote_get( $url, array( 'timeout' => 30, 'headers' => $h ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		$data = is_array( $data ) ? $data : array();
		if ( 200 !== $code ) {
			return new WP_Error( 'kaw_api', self::label( $pid ) . ': ' . self::error_text( $data, $code ) );
		}
		$ids = array();
		foreach ( (array) ( $data['data'] ?? $data['result'] ?? array() ) as $m ) {
			$id = (string) ( $m['id'] ?? '' );
			if ( 'cloudflare' === $pid ) {
				$id = (string) ( $m['name'] ?? '' );
			}
			$id = preg_replace( '#^models/#', '', $id );
			// OpenAI's list also has image, audio, embedding and moderation models.
			if ( '' === $id || preg_match( '/embed|whisper|tts|dall-e|moderation|audio|realtime|transcribe|image|aqa|imagen|veo|orpheus|guard/i', $id ) ) {
				continue;
			}
			$ids[] = $id;
		}
		$ids = array_values( array_unique( $ids ) );
		sort( $ids );
		set_transient( $tkey, $ids, 6 * HOUR_IN_SECONDS );
		return $ids;
	}
}
