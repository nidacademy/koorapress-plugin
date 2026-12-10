<?php
defined( 'ABSPATH' ) || exit;

/**
 * Text AI client: OpenRouter chat completions, plus the direct providers of KAW_Providers
 * (a model written "provider::model" goes to that provider).
 */
class KAW_AI {

	const ENDPOINT = 'https://openrouter.ai/api/v1/chat/completions';

	/** Seconds one free model may take for one reply; a slower one is skipped. */
	const FREE_TIMEOUT = 90;

	/** Unix time by which this article's AI work must end (0 = no limit). */
	private static $deadline = 0;

	/** Give this article's AI work a time limit, so the host does not stop the worker halfway. */
	public static function set_deadline( $ts ) {
		self::$deadline = (int) $ts;
	}

	/** Seconds left before the deadline (a large number when there is none). */
	public static function time_left() {
		return self::$deadline ? self::$deadline - time() : PHP_INT_MAX;
	}

	/** Model being waited on right now ('' when none). */
	private static $active = '';

	/** Models tried for this article: in this request ($tried) and in earlier ones ($skip). */
	private static $tried = array();
	private static $skip  = array();

	public static function tried() {
		return array_values( array_unique( array_merge( self::$skip, self::$tried ) ) );
	}

	/** Models earlier requests of this article already tried; the switcher does not repeat them. */
	public static function set_skip( array $ids ) {
		self::$skip  = array_values( array_filter( array_map( 'strval', $ids ) ) );
		self::$tried = array();
	}

	public static function active() {
		return self::$active;
	}

	public static function is_free( $model ) {
		return ':free' === substr( (string) $model, -5 );
	}

	/**
	 * @return array|WP_Error { content, model, usage: {prompt_tokens, completion_tokens, cost} }
	 */
	public static function chat( array $messages, array $opts = array() ) {
		$model = (string) ( $opts['model'] ?? self::default_model() );
		list( $pid, $bare ) = KAW_Providers::split( $model );
		if ( 'openrouter' !== $pid ) {
			return self::chat_direct( $pid, $bare, $messages, $opts );
		}
		$model = $bare; // "openrouter::x" is x.
		$opts['model'] = $bare;
		$key = KAW_Settings::api_key();
		if ( ! $key ) {
			return new WP_Error( 'kaw_no_key', 'OpenRouter API key is not set.' );
		}

		$timeout = (int) ( $opts['timeout'] ?? 180 );
		if ( self::is_free( $model ) ) {
			$timeout = min( $timeout, self::FREE_TIMEOUT );
		}
		$left = self::time_left();
		if ( $left < 30 ) {
			return new WP_Error( 'kaw_time', 'Out of time for this article: stopped before the server would stop the worker.' );
		}
		$timeout = (int) min( $timeout, $left - 5 );
		if ( class_exists( 'KAW_Jobs' ) ) {
			KAW_Jobs::beat();
		}

		// No temperature and no output limit unless a caller asks: the model's own defaults and maximum apply.
		$body = array(
			'model'           => $model,
			'messages'        => $messages,
			'response_format' => array( 'type' => 'json_object' ),
			'usage'           => array( 'include' => true ),
		);
		if ( isset( $opts['temperature'] ) ) {
			$body['temperature'] = (float) $opts['temperature'];
		}
		$limit = ! empty( $opts['max_tokens'] ) ? (int) $opts['max_tokens'] : self::max_out( $model );
		if ( $limit > 0 ) {
			$body['max_tokens'] = $limit; // Anthropic models need a number: the model's own maximum.
		}
		if ( ! empty( $opts['reasoning'] ) ) {
			$body['reasoning'] = array( 'effort' => (string) $opts['reasoning'] );
		}

		self::$active = $model;
		for ( $try = 0; $try < 3; $try++ ) {
			$res = wp_remote_post(
				self::ENDPOINT,
				array(
					'timeout' => $timeout,
					'headers' => array(
						'Authorization' => 'Bearer ' . $key,
						'Content-Type'  => 'application/json',
						'HTTP-Referer'  => home_url( '/' ),
						'X-Title'       => get_bloginfo( 'name' ),
					),
					'body'    => wp_json_encode( $body ),
				)
			);
			if ( is_wp_error( $res ) || 200 === (int) wp_remote_retrieve_response_code( $res ) ) {
				break;
			}
			// A limit the model or the account's credit cannot take: send the number OpenRouter allows.
			$err = json_decode( wp_remote_retrieve_body( $res ), true );
			$msg = (string) ( $err['error']['message'] ?? '' );
			if ( isset( $body['max_tokens'] ) && preg_match( '/can only afford (\d+)/i', $msg, $x ) && (int) $x[1] >= 1000 && (int) $x[1] < $body['max_tokens'] ) {
				$body['max_tokens'] = (int) $x[1];
				continue;
			}
			$fixed = isset( $body['max_tokens'] ) ? KAW_Providers::loosen( array( 'max_tokens' => $body['max_tokens'] ), $msg ) : null;
			if ( $fixed && isset( $fixed['max_tokens'] ) && $fixed['max_tokens'] < $body['max_tokens'] ) {
				$body['max_tokens'] = $fixed['max_tokens'];
				continue;
			}
			break;
		}

		self::$active = '';
		if ( class_exists( 'KAW_Jobs' ) ) {
			KAW_Jobs::beat();
		}
		if ( is_wp_error( $res ) ) {
			if ( false !== stripos( $res->get_error_message(), 'timed out' ) ) {
				return new WP_Error( 'kaw_api', sprintf( '%s did not answer within %d seconds.', $model, $timeout ) );
			}
			return $res;
		}
		$code = wp_remote_retrieve_response_code( $res );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( 200 !== $code || ! empty( $data['error'] ) ) {
			$msg = $data['error']['message'] ?? ( 'HTTP ' . $code );
			return new WP_Error( 'kaw_api', 'OpenRouter error: ' . $msg );
		}
		$finish = (string) ( $data['choices'][0]['finish_reason'] ?? '' );
		if ( empty( $data['choices'][0]['message']['content'] ) && 'length' !== $finish ) {
			// Free and reasoning models sometimes answer with no text at all.
			return new WP_Error( 'kaw_api', sprintf(
				'%s returned an empty reply (finish reason: %s). Try again or choose another model; free models often do this.',
				$data['model'] ?? $body['model'],
				$data['choices'][0]['finish_reason'] ?? 'none'
			) );
		}

		// An empty reply that was cut off (a model that spent its whole budget thinking) comes back
		// as an empty, cut-off answer, so chat_json() retries it with more room and less thinking.
		return array(
			'content' => (string) ( $data['choices'][0]['message']['content'] ?? '' ),
			'model'   => $data['model'] ?? $body['model'],
			'finish'  => $finish,
			'usage'   => array(
				'prompt_tokens'     => (int) ( $data['usage']['prompt_tokens'] ?? 0 ),
				'completion_tokens' => (int) ( $data['usage']['completion_tokens'] ?? 0 ),
				'cost'              => (float) ( $data['usage']['cost'] ?? 0 ),
				'reasoning_tokens'  => (int) ( $data['usage']['completion_tokens_details']['reasoning_tokens'] ?? 0 ),
			),
		);
	}

	/** Highest reply length of an OpenRouter model (0 = unknown, then OpenRouter's own default applies). Capped at 64000. */
	public static function max_out( $model ) {
		$list = self::models();
		if ( is_wp_error( $list ) ) {
			return 0;
		}
		foreach ( $list as $m ) {
			if ( $m['id'] === $model ) {
				return min( 64000, (int) ( $m['max_out'] ?? 0 ) );
			}
		}
		return 0;
	}

	/** chat() for a direct provider: same time limits, heartbeat and reply shape. */
	private static function chat_direct( $pid, $model, array $messages, array $opts ) {
		$left = self::time_left();
		if ( $left < 30 ) {
			return new WP_Error( 'kaw_time', 'Out of time for this article: stopped before the server would stop the worker.' );
		}
		$opts['timeout'] = (int) min( (int) ( $opts['timeout'] ?? 180 ), $left - 5 );
		if ( class_exists( 'KAW_Jobs' ) ) {
			KAW_Jobs::beat();
		}
		self::$active = KAW_Providers::ref( $pid, $model );
		$r            = KAW_Providers::chat( $pid, $model, $messages, $opts );
		self::$active = '';
		if ( class_exists( 'KAW_Jobs' ) ) {
			KAW_Jobs::beat();
		}
		if ( ! is_wp_error( $r ) && empty( $r['usage']['priced'] ) && $r['usage']['completion_tokens'] > 0 && 'cloudflare' !== $pid ) {
			KAW_Logger::info( 'ai', sprintf( 'No price known for %s, so its cost is counted as $0. Type its price in Settings → Text AI.', $r['model'] ) );
		}
		return $r;
	}

	/** The model used when none is given: the first ready provider's model (OpenRouter's default model when none is ready). */
	public static function default_model() {
		$p = KAW_Providers::primary();
		return '' !== $p ? $p : (string) KAW_Settings::get( 'model' );
	}

	/** True when at least one text provider can write. */
	public static function ready() {
		return (bool) KAW_Providers::available() || (bool) self::backups();
	}

	/**
	 * Models to try for one request (1.1.9): the model picked by hand (Generate, an automation), else the
	 * default model (the writer chosen in Settings → Text AI); then the Model switcher's backup list, in
	 * its order. Models of providers without a key and models already tried for this article are skipped; a model that failed recently is tried after the others.
	 *
	 * @return string[]
	 */
	public static function chain( $first ) {
		$first   = (string) $first;
		$default = (string) KAW_Settings::get( 'model' );
		// "openrouter::model" = an OpenRouter model picked by hand: it goes first even when it is the Settings model.
		$pinned = 0 === strpos( $first, 'openrouter' . KAW_Providers::SEP );
		if ( $pinned ) {
			$first = substr( $first, strlen( 'openrouter' . KAW_Providers::SEP ) );
		}
		$writer = KAW_Providers::primary();
		if ( ! $pinned && $first === $default && $first !== $writer ) {
			$first = ''; // The Settings OpenRouter model passed as "the default": use the writer.
		}
		$heads = array();
		if ( '' !== $first && self::usable( $first ) ) {
			$heads[] = $first;
		}
		if ( '' !== $writer ) {
			$heads[] = $writer;
		}
		$cool = self::cooling_models();
		$warm = array();
		$late = array();
		foreach ( array_merge( $heads, self::backups() ) as $ref ) {
			if ( in_array( $ref, self::$skip, true ) || in_array( $ref, $warm, true ) || in_array( $ref, $late, true ) ) {
				continue; // Already tried for this article, or listed twice.
			}
			if ( ! empty( $cool[ $ref ] ) && $ref !== $first ) {
				$late[] = $ref; // Failed recently: tried after the others (a model picked by hand is always tried first).
			} else {
				$warm[] = $ref;
			}
		}
		$list = array_merge( $warm, $late ); // The whole list is tried (1.1.10: no cap; the list itself is the limit).
		if ( $list ) {
			return $list;
		}
		$fall = '' !== $first ? $first : ( '' !== $writer ? $writer : $default );
		return array( $fall );
	}

	/** True when the model's provider has its key ("anthropic::…" needs Anthropic's; a plain id needs OpenRouter's). */
	public static function usable( $ref ) {
		list( $pid ) = KAW_Providers::split( $ref );
		return '' !== (string) $ref && KAW_Providers::configured( $pid );
	}

	/** The Model switcher's backup models, in order, without those whose provider has no key. */
	public static function backups() {
		$ids = preg_split( '/[\s,]+/', (string) KAW_Settings::get( 'switch_list' ) );
		$ids = array_map( array( 'KAW_Settings', 'model_id' ), $ids );
		return array_values( array_unique( array_filter( $ids, array( __CLASS__, 'usable' ) ) ) );
	}

	/* ---------- Model switcher ---------- */

	/** Routers pick a model by themselves, so the switcher replaces them with real model IDs. */
	const ROUTERS = array( 'openrouter/auto', 'openrouter/free' );

	/** Minutes a failed model is moved behind the others (1.1.13: 5; was 60). A model picked by hand is still tried first. */
	const COOLDOWN_MIN = 5;

	/** Last error per model, shown where models are chosen (1.1.13): ref => [ time, kind, message ]. */
	const STATUS = 'kaw_model_status';

	/** Retries of the same model after a busy / rate-limit error, and the wait before each (seconds). */
	const BUSY_RETRIES = 2;
	const BUSY_WAIT    = 5;

	/** Short labels of the error kinds. */
	public static function status_labels() {
		return array(
			'busy'    => 'High demand',
			'limit'   => 'Rate limited',
			'timeout' => 'Timed out',
			'key'     => 'Key refused',
			'gone'    => 'Model not found',
			'reply'   => 'Bad reply',
			'error'   => 'Failed',
		);
	}

	/** Kind of a failure, from the provider's message. */
	public static function error_kind( $msg ) {
		$m = strtolower( (string) $msg );
		$has = function ( array $words ) use ( $m ) {
			foreach ( $words as $w ) {
				if ( false !== strpos( $m, $w ) ) {
					return true;
				}
			}
			return false;
		};
		if ( $has( array( 'high demand', 'overloaded', 'unavailable', 'try again later', 'capacity', ' 503', ' 529', 'server is busy' ) ) ) {
			return 'busy';
		}
		if ( $has( array( 'rate limit', 'rate-limit', 'too many requests', ' 429', 'resource exhausted', 'resource_exhausted', 'quota' ) ) ) {
			return 'limit';
		}
		if ( $has( array( 'timed out', 'timeout', 'curl error 28' ) ) ) {
			return 'timeout';
		}
		if ( $has( array( 'api key', 'unauthorized', 'invalid key', 'permission', ' 401', ' 403', 'refused this key' ) ) ) {
			return 'key';
		}
		if ( $has( array( 'not found', 'no endpoints', 'does not exist', 'not a valid model', ' 404', 'unknown model' ) ) ) {
			return 'gone';
		}
		if ( $has( array( 'json', 'cut off', 'unreadable', 'empty reply', 'no reply' ) ) ) {
			return 'reply';
		}
		return 'error';
	}

	/** Saves (or, after a success, clears) a model's last error. */
	public static function note_status( $ref, $error = null ) {
		$all = (array) get_option( self::STATUS, array() );
		$ref = (string) $ref;
		if ( null === $error ) {
			if ( ! isset( $all[ $ref ] ) ) {
				return;
			}
			unset( $all[ $ref ] );
		} else {
			$all[ $ref ] = array( 'time' => time(), 'kind' => self::error_kind( $error ), 'message' => mb_substr( (string) $error, 0, 300 ) );
		}
		// Keep the last day only.
		$all = array_filter( $all, function ( $v ) {
			return is_array( $v ) && (int) ( $v['time'] ?? 0 ) > time() - DAY_IN_SECONDS;
		} );
		update_option( self::STATUS, $all, false );
	}

	/**
	 * Last error of a model within the last 6 hours: [ kind, label, ago, message ] or null.
	 * $ref may be "openrouter::x" (the same as x).
	 */
	public static function status_of( $ref ) {
		$ref = (string) $ref;
		if ( 0 === strpos( $ref, 'openrouter' . KAW_Providers::SEP ) ) {
			$ref = substr( $ref, strlen( 'openrouter' . KAW_Providers::SEP ) );
		}
		$all = (array) get_option( self::STATUS, array() );
		$s   = $all[ $ref ] ?? null;
		if ( ! is_array( $s ) || (int) $s['time'] < time() - 6 * HOUR_IN_SECONDS ) {
			return null;
		}
		$labels = self::status_labels();
		return array(
			'kind'    => (string) $s['kind'],
			'label'   => $labels[ $s['kind'] ] ?? $labels['error'],
			'ago'     => human_time_diff( (int) $s['time'], time() ) . ' ago',
			'message' => (string) $s['message'],
		);
	}

	/** Every recent status, for the scripts: ref => [ label, ago, message ]. */
	public static function statuses() {
		$out = array();
		foreach ( array_keys( (array) get_option( self::STATUS, array() ) ) as $ref ) {
			$st = self::status_of( $ref );
			if ( $st ) {
				$out[ $ref ] = $st;
			}
		}
		return $out;
	}

	/** Switcher modes for text and image models. */
	public static function switch_modes() {
		return array(
			'off'       => 'Off: only the chosen model',
			'free'      => 'Free models',
			'paid'      => 'Paid models',
			'free_paid' => 'Free models first, then paid',
		);
	}

	/** True when another model can take over: the Model switcher has a backup model ready. */
	public static function switching() {
		return (bool) self::backups();
	}

	/**
	 * Free OpenRouter text models, best candidates first: the ones that can answer in JSON,
	 * then the largest context.
	 *
	 * @return string[]
	 */
	public static function free_models() {
		$list = self::models();
		if ( is_wp_error( $list ) ) {
			return array();
		}
		$free = array_filter( $list, function ( $m ) {
			// Only OpenRouter's ":free" variants: some paid models (music, per-request prices) show a token price of 0.
			return ! in_array( $m['id'], self::ROUTERS, true ) && ':free' === substr( $m['id'], -5 );
		} );
		usort( $free, function ( $a, $b ) {
			return array( empty( $a['json'] ), -$a['context'] ) <=> array( empty( $b['json'] ), -$b['context'] );
		} );
		return array_values( wp_list_pluck( $free, 'id' ) );
	}

	/**
	 * Models of the connected Text AI providers other than OpenRouter, for the Model switcher list:
	 * [ id => "provider::model", name, provider, in, out, context, json, tier ]. Model lists come
	 * from each provider (cached a day), or the built-in list when that request fails.
	 */
	public static function provider_models() {
		$out = array();
		$cat = KAW_Providers::catalog();
		foreach ( KAW_Providers::ids() as $pid ) {
			if ( 'openrouter' === $pid || ! KAW_Providers::configured( $pid ) ) {
				continue;
			}
			$ids = KAW_Providers::models( $pid );
			$ids = is_wp_error( $ids ) || ! $ids ? $cat[ $pid ]['models'] : $ids;
			$ids = array_values( array_unique( array_merge( array( KAW_Providers::config( $pid )['model'] ), (array) $ids ) ) );
			foreach ( array_filter( $ids ) as $m ) {
				$price = KAW_Providers::price( $pid, $m );
				$out[] = array(
					'id'       => KAW_Providers::ref( $pid, $m ),
					'name'     => $cat[ $pid ]['label'] . ': ' . $m,
					'provider' => $pid,
					'in'       => $price ? (float) $price[0] : null,
					'out'      => $price ? (float) $price[1] : null,
					'context'  => 0,
					'json'     => true,
					'tier'     => ! empty( $cat[ $pid ]['free'] ),
				);
			}
		}
		return $out;
	}

	/** Models that failed recently: id => time until they are tried again. */
	public static function cooling_models() {
		$all = (array) get_option( 'kaw_model_cooldown', array() );
		$now = time();
		return array_filter( $all, function ( $until ) use ( $now ) {
			return (int) $until > $now;
		} );
	}

	public static function cool_down( $id ) {
		$mins = self::COOLDOWN_MIN;
		if ( in_array( $id, self::ROUTERS, true ) ) {
			return;
		}
		$all        = self::cooling_models();
		$all[ $id ] = time() + $mins * MINUTE_IN_SECONDS;
		update_option( 'kaw_model_cooldown', $all, false );
	}

	/**
	 * chat_json() with the model switcher: when a model fails (an error, an empty or cut-off
	 * reply, or a reply that is not valid JSON after its retry), the next model is tried,
	 * including the models of the other text providers (chain()).
	 * The cost of every attempt is added to the usage of the returned reply.
	 *
	 * @return array|WP_Error chat_json() result; 'model' is the model that answered.
	 */
	public static function chat_json_switch( array $messages, array $opts = array() ) {
		$first = (string) ( $opts['model'] ?? self::default_model() );
		$list  = self::chain( $first );
		$spent  = array( 'prompt_tokens' => 0, 'completion_tokens' => 0, 'cost' => 0.0, 'reasoning_tokens' => 0 );
		$failed = array();
		$last   = null;
		foreach ( $list as $i => $model ) {
			if ( $i > 0 && self::time_left() < 60 ) {
				$failed[] = 'no time left to try another model';
				break;
			}
			if ( function_exists( 'set_time_limit' ) ) {
				@set_time_limit( 420 ); // Each model gets its own time.
			}
			if ( class_exists( 'KAW_Jobs' ) && $i > 0 ) {
				KAW_Jobs::step( sprintf( 'Writing with another model (%d of %d): %s', $i + 1, count( $list ), $model ) );
			}
			self::$tried[] = $model;
			$o             = array( 'model' => $model ) + $opts;
			if ( self::is_free( $model ) && empty( $o['reasoning'] ) ) {
				$o['reasoning'] = 'low'; // Free models all think first; keep room for the answer.
			}
			$r = self::chat_json( $messages, $o );
			// A busy or rate-limited model: wait a little and ask it again before switching.
			for ( $n = 0; $n < self::BUSY_RETRIES && is_wp_error( $r ) && 'kaw_time' !== $r->get_error_code()
				&& in_array( self::error_kind( $r->get_error_message() ), array( 'busy', 'limit' ), true ) && self::time_left() > 60 + self::BUSY_WAIT; $n++ ) {
				if ( class_exists( 'KAW_Jobs' ) ) {
					KAW_Jobs::step( sprintf( '%s is busy: trying it again (%d of %d)', $model, $n + 1, self::BUSY_RETRIES ) );
				}
				sleep( self::BUSY_WAIT );
				$r = self::chat_json( $messages, $o );
			}
			if ( is_wp_error( $r ) ) {
				$failed[] = $model . ': ' . $r->get_error_message();
				if ( 'kaw_time' === $r->get_error_code() ) {
					break; // This request ran out of time; the model itself did not fail.
				}
				self::note_status( $model, $r->get_error_message() );
				self::cool_down( $model );
				continue;
			}
			foreach ( $spent as $k => $v ) {
				$spent[ $k ] += $r['usage'][ $k ] ?? 0;
			}
			if ( is_array( $r['data'] ) && 'length' !== $r['finish'] ) {
				self::note_status( $model );
				$r['usage'] = $spent;
				if ( $failed ) {
					KAW_Logger::info( 'ai', sprintf( 'Model switcher: %s wrote it after %d other model(s) failed.', $r['model'], count( $failed ) ), array( 'failed' => $failed ) );
				}
				return $r;
			}
			$failed[] = $model . ': ' . self::unreadable_reason( $r );
			self::note_status( $model, 'Bad reply: ' . self::unreadable_reason( $r ) );
			self::cool_down( $model );
			$last = $r;
		}
		if ( self::time_left() < 60 ) {
			KAW_Logger::info( 'ai', 'Model switcher: out of time in this request.', array( 'tried' => $failed ) );
		} else {
			KAW_Logger::error( 'ai', 'Model switcher: every model failed.', array( 'tried' => $failed ) );
		}
		if ( $last ) {
			$last['usage'] = $spent;
			return $last; // The writer reports why the last reply could not be used.
		}
		return new WP_Error( 'kaw_api', sprintf( 'Every model failed (%d tried). Last: %s', count( $failed ), end( $failed ) ) );
	}

	/**
	 * chat() for replies that must be JSON. A reply that is cut off or unreadable is
	 * retried once, with twice the room and (for models that think first) less thinking.
	 * The cost of both attempts is added up in the usage of the returned reply.
	 *
	 * @return array|WP_Error chat() result plus 'data' (decoded array or null) and 'max_tokens'.
	 */
	public static function chat_json( array $messages, array $opts = array() ) {
		$max = (int) ( $opts['max_tokens'] ?? 0 ); // 0 = the model's own maximum.
		$a   = self::chat( $messages, array( 'max_tokens' => $max ) + $opts );
		if ( is_wp_error( $a ) ) {
			return $a;
		}
		$a['max_tokens'] = $max;
		$a['data']       = self::parse_json( $a['content'] );
		if ( is_array( $a['data'] ) && 'length' !== $a['finish'] ) {
			return $a;
		}

		$more = $max > 0 ? $max * 2 : 0;
		$why  = 'length' === $a['finish'] ? ( $max > 0 ? sprintf( 'was cut off at %d tokens', $max ) : 'was cut off at the model\'s own limit' ) : 'was not valid JSON';
		KAW_Logger::info( 'ai', sprintf( 'The reply from %s %s; trying once more.', $a['model'], $why ), array( 'usage' => $a['usage'], 'finish' => $a['finish'], 'new_limit' => $more ) );
		$retry = array( 'max_tokens' => $more ) + $opts + array( 'timeout' => 300 );
		if ( $a['usage']['reasoning_tokens'] > 0 ) {
			$retry['reasoning'] = 'low';
		}
		$b = self::chat( $messages, $retry );
		if ( is_wp_error( $b ) ) {
			KAW_Logger::error( 'ai', 'Second attempt failed: ' . $b->get_error_message() );
			return $a;
		}
		foreach ( $a['usage'] as $k => $v ) {
			$b['usage'][ $k ] += $v;
		}
		$b['max_tokens'] = $more;
		$b['data']       = self::parse_json( $b['content'] );
		if ( ! is_array( $b['data'] ) && is_array( $a['data'] ) ) {
			$a['usage'] = $b['usage']; // The first reply was usable after all; keep both costs.
			return $a;
		}
		return $b;
	}

	/** Why a reply could not be used, in words that say what to change. */
	public static function unreadable_reason( array $r ) {
		$think = $r['usage']['reasoning_tokens'] ?? 0;
		if ( 'length' === ( $r['finish'] ?? '' ) ) {
			return sprintf(
				'%s did not finish the article: its reply was cut off twice (%s%s). Choose a stronger text model.',
				$r['model'],
				! empty( $r['max_tokens'] ) ? sprintf( 'limit %d tokens', $r['max_tokens'] ) : 'at the model\'s own limit',
				$think ? sprintf( '; %d tokens went to thinking over both attempts', $think ) : ''
			);
		}
		return sprintf( '%s did not answer in the required format (invalid JSON) in two attempts. Choose a stronger text model.', $r['model'] );
	}

	/**
	 * Text models available on OpenRouter, cached for 6 hours.
	 *
	 * @return array|WP_Error List of { id, name, in, out, context } with prices in USD per 1M tokens.
	 */
	public static function models( $refresh = false ) {
		$cached = get_transient( 'kaw_models_v3' );
		if ( ! $refresh && is_array( $cached ) ) {
			return $cached;
		}
		$res = wp_remote_get( 'https://openrouter.ai/api/v1/models', array( 'timeout' => 30 ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( empty( $data['data'] ) || ! is_array( $data['data'] ) ) {
			return new WP_Error( 'kaw_models_v2', 'Could not read the OpenRouter model list (HTTP ' . wp_remote_retrieve_response_code( $res ) . ').' );
		}
		$out = array();
		foreach ( $data['data'] as $m ) {
			$outputs = $m['architecture']['output_modalities'] ?? array( 'text' );
			// Batch variants are asynchronous and cannot answer a normal chat request.
			if ( empty( $m['id'] ) || ! in_array( 'text', (array) $outputs, true ) || ':batch' === substr( $m['id'], -6 ) ) {
				continue;
			}
			$out[] = array(
				'id'      => (string) $m['id'],
				'name'    => (string) ( $m['name'] ?? $m['id'] ),
				'in'      => round( (float) ( $m['pricing']['prompt'] ?? 0 ) * 1000000, 4 ),
				'out'     => round( (float) ( $m['pricing']['completion'] ?? 0 ) * 1000000, 4 ),
				'context' => (int) ( $m['context_length'] ?? 0 ),
				'json'    => in_array( 'response_format', (array) ( $m['supported_parameters'] ?? array() ), true ) ? 1 : 0,
				'max_out' => (int) ( $m['top_provider']['max_completion_tokens'] ?? 0 ),
			);
		}
		usort( $out, function ( $a, $b ) {
			return strcasecmp( $a['name'], $b['name'] );
		} );
		set_transient( 'kaw_models_v3', $out, 6 * HOUR_IN_SECONDS );
		return $out;
	}

	/** Pull the first JSON object out of a model reply (tolerates code fences). */
	public static function parse_json( $text ) {
		$text = trim( $text );
		$text = preg_replace( '/^```(?:json)?\s*|\s*```$/i', '', $text );
		$data = json_decode( $text, true );
		if ( is_array( $data ) ) {
			return $data;
		}
		$start = strpos( $text, '{' );
		$end   = strrpos( $text, '}' );
		if ( false !== $start && false !== $end && $end > $start ) {
			$data = json_decode( substr( $text, $start, $end - $start + 1 ), true );
		}
		return is_array( $data ) ? $data : null;
	}
}
