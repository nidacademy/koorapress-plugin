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

		$res = wp_remote_post(
			self::ENDPOINT,
			array(
				'timeout' => 180,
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
		if ( 200 !== $code || empty( $data['choices'][0]['message']['content'] ) ) {
			$msg = $data['error']['message'] ?? ( 'HTTP ' . $code );
			return new WP_Error( 'kaw_api', 'OpenRouter error: ' . $msg );
		}

		return array(
			'content' => $data['choices'][0]['message']['content'],
			'model'   => $data['model'] ?? $body['model'],
			'finish'  => (string) ( $data['choices'][0]['finish_reason'] ?? '' ),
			'usage'   => array(
				'prompt_tokens'     => (int) ( $data['usage']['prompt_tokens'] ?? 0 ),
				'completion_tokens' => (int) ( $data['usage']['completion_tokens'] ?? 0 ),
				'cost'              => (float) ( $data['usage']['cost'] ?? 0 ),
			),
		);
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
