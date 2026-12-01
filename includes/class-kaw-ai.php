<?php
defined( 'ABSPATH' ) || exit;

/**
 * Minimal OpenRouter chat completions client.
 */
class KAW_AI {

	const ENDPOINT = 'https://openrouter.ai/api/v1/chat/completions';

	/**
	 * @return array|WP_Error { content, model, usage: {prompt_tokens, completion_tokens, cost} }
	 */
	public static function chat( array $messages, array $opts = array() ) {
		$key = KAW_Settings::api_key();
		if ( ! $key ) {
			return new WP_Error( 'kaw_no_key', 'OpenRouter API key is not set.' );
		}

		$body = array(
			'model'           => $opts['model'] ?? KAW_Settings::get( 'model' ),
			'messages'        => $messages,
			'temperature'     => (float) ( $opts['temperature'] ?? KAW_Settings::get( 'temperature' ) ),
			'max_tokens'      => (int) ( $opts['max_tokens'] ?? KAW_Settings::get( 'max_tokens' ) ),
			'response_format' => array( 'type' => 'json_object' ),
			'usage'           => array( 'include' => true ),
		);
		if ( ! empty( $opts['reasoning'] ) ) {
			$body['reasoning'] = array( 'effort' => (string) $opts['reasoning'] );
		}

		$res = wp_remote_post(
			self::ENDPOINT,
			array(
				'timeout' => (int) ( $opts['timeout'] ?? 180 ),
				'headers' => array(
					'Authorization' => 'Bearer ' . $key,
					'Content-Type'  => 'application/json',
					'HTTP-Referer'  => home_url( '/' ),
					'X-Title'       => get_bloginfo( 'name' ),
				),
				'body'    => wp_json_encode( $body ),
			)
		);

		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code = wp_remote_retrieve_response_code( $res );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( 200 !== $code || ! empty( $data['error'] ) ) {
			$msg = $data['error']['message'] ?? ( 'HTTP ' . $code );
			return new WP_Error( 'kaw_api', 'OpenRouter error: ' . $msg );
		}
		if ( empty( $data['choices'][0]['message']['content'] ) ) {
			// Free and reasoning models sometimes answer with no text at all.
			return new WP_Error( 'kaw_api', sprintf(
				'%s returned an empty reply (finish reason: %s). Try again or choose another model; free models often do this.',
				$data['model'] ?? $body['model'],
				$data['choices'][0]['finish_reason'] ?? 'none'
			) );
		}

		return array(
			'content' => $data['choices'][0]['message']['content'],
			'model'   => $data['model'] ?? $body['model'],
			'finish'  => (string) ( $data['choices'][0]['finish_reason'] ?? '' ),
			'usage'   => array(
				'prompt_tokens'     => (int) ( $data['usage']['prompt_tokens'] ?? 0 ),
				'completion_tokens' => (int) ( $data['usage']['completion_tokens'] ?? 0 ),
				'cost'              => (float) ( $data['usage']['cost'] ?? 0 ),
				'reasoning_tokens'  => (int) ( $data['usage']['completion_tokens_details']['reasoning_tokens'] ?? 0 ),
			),
		);
	}

	/**
	 * chat() for replies that must be JSON. A reply that is cut off or unreadable is
	 * retried once, with twice the room and (for models that think first) less thinking.
	 * The cost of both attempts is added up in the usage of the returned reply.
	 *
	 * @return array|WP_Error chat() result plus 'data' (decoded array or null) and 'max_tokens'.
	 */
	public static function chat_json( array $messages, array $opts = array() ) {
		$max = (int) ( $opts['max_tokens'] ?? KAW_Settings::get( 'max_tokens' ) );
		$a   = self::chat( $messages, array( 'max_tokens' => $max ) + $opts );
		if ( is_wp_error( $a ) ) {
			return $a;
		}
		$a['max_tokens'] = $max;
		$a['data']       = self::parse_json( $a['content'] );
		if ( is_array( $a['data'] ) && 'length' !== $a['finish'] ) {
			return $a;
		}

		$more = min( 32000, $max * 2 );
		$why  = 'length' === $a['finish'] ? sprintf( 'was cut off at %d tokens', $max ) : 'was not valid JSON';
		KAW_Logger::info( 'ai', sprintf( 'The reply from %s %s; trying once more.', $a['model'], $why ), array( 'usage' => $a['usage'], 'finish' => $a['finish'], 'new_limit' => $more ) );
		$retry = array( 'max_tokens' => $more, 'timeout' => 300 ) + $opts;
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
				'%s did not finish the article: its reply was cut off twice (limit %d tokens%s). Choose a stronger text model, or raise Max output tokens in Settings.',
				$r['model'],
				$r['max_tokens'] ?? 0,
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
		$cached = get_transient( 'kaw_models' );
		if ( ! $refresh && is_array( $cached ) ) {
			return $cached;
		}
		$res = wp_remote_get( 'https://openrouter.ai/api/v1/models', array( 'timeout' => 30 ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( empty( $data['data'] ) || ! is_array( $data['data'] ) ) {
			return new WP_Error( 'kaw_models', 'Could not read the OpenRouter model list (HTTP ' . wp_remote_retrieve_response_code( $res ) . ').' );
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
			);
		}
		usort( $out, function ( $a, $b ) {
			return strcasecmp( $a['name'], $b['name'] );
		} );
		set_transient( 'kaw_models', $out, 6 * HOUR_IN_SECONDS );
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
