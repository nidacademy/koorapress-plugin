<?php
defined( 'ABSPATH' ) || exit;

/**
 * Image providers (AI generators and stock photos) with automatic failover:
 * providers are tried in your priority order; one that fails is skipped for a
 * cooldown period and the next one is used, so an article never waits on images.
 */
class KAW_Images {

	const STATUS = 'kaw_img_status'; // Last result per provider: { ok, time, message }.

	/** Seconds to wait for one image (the host stops a request after ~120 s), and minutes a failed provider is skipped (1.1.10: fixed). */
	const TIMEOUT_S   = 90;
	const COOLDOWN_MIN = 15;

	/**
	 * Provider catalogue.
	 * kind: ai (prompt → image) | stock (search words → photo).
	 * fields: settings each provider needs besides on/off and model.
	 */
	public static function providers() {
		return array(
			'pollinations' => array(
				'label'  => 'Pollinations.ai',
				'kind'   => 'ai',
				'free'   => true,
				'fields' => array( 'key' => 'API key (optional, sk_…)' ),
				'model'  => 'flux',
				'models' => array( 'flux', 'zimage', 'klein', 'black-forest-labs/flux.1.1-pro' ),
				'site'   => 'https://pollinations.ai',
				'note'   => 'Works without a key, but those images carry a pollinations.ai logo. With an API key (sk_…) from enter.pollinations.ai, images have no logo and are paid from your pollen balance (flux ≈ 0.002 pollen each).',
			),
			'pexels'       => array(
				'label'  => 'Pexels',
				'kind'   => 'stock',
				'free'   => true,
				'fields' => array( 'key' => 'API key' ),
				'model'  => '',
				'models' => array(),
				'site'   => 'https://www.pexels.com/api/',
				'note'   => 'Free real photos (stadiums, fans, balls). Searched with English words; the photographer is credited in the caption.',
			),
			'cloudflare'   => array(
				'label'  => 'Cloudflare Workers AI',
				'kind'   => 'ai',
				'free'   => true,
				'fields' => array( 'account' => 'Account ID', 'key' => 'API token' ),
				'model'  => '@cf/black-forest-labs/flux-1-schnell',
				'models' => array( '@cf/black-forest-labs/flux-1-schnell', '@cf/bytedance/stable-diffusion-xl-lightning', '@cf/stabilityai/stable-diffusion-xl-base-1.0', '@cf/leonardo/lucid-origin' ),
				'site'   => 'https://dash.cloudflare.com/profile/api-tokens',
				'note'   => 'Daily free allowance. Token needs the "Workers AI" permission.',
			),
			'gemini'       => array(
				'label'  => 'Google Gemini',
				'kind'   => 'ai',
				'free'   => false,
				'fields' => array( 'key' => 'API key' ),
				'model'  => 'gemini-2.5-flash-image',
				'models' => array( 'gemini-2.5-flash-image', 'gemini-3-pro-image-preview' ),
				'site'   => 'https://aistudio.google.com/apikey',
				'note'   => 'Key from Google AI Studio. Image models need billing on most accounts.',
			),
			'fal'          => array(
				'label'  => 'fal.ai',
				'kind'   => 'ai',
				'free'   => false,
				'fields' => array( 'key' => 'API key' ),
				'model'  => 'fal-ai/flux/schnell',
				'models' => array( 'fal-ai/flux/schnell', 'fal-ai/flux/dev', 'fal-ai/flux-pro/v1.1', 'fal-ai/recraft-v3' ),
				'site'   => 'https://fal.ai/dashboard/keys',
				'note'   => 'Pay per image.',
			),
			'replicate'    => array(
				'label'  => 'Replicate',
				'kind'   => 'ai',
				'free'   => false,
				'fields' => array( 'key' => 'API token' ),
				'model'  => 'black-forest-labs/flux-schnell',
				'models' => array( 'black-forest-labs/flux-schnell', 'black-forest-labs/flux-dev', 'black-forest-labs/flux-1.1-pro', 'ideogram-ai/ideogram-v3-turbo' ),
				'site'   => 'https://replicate.com/account/api-tokens',
				'note'   => 'Pay per image. Use owner/model, or owner/model:version.',
			),
			'runware'      => array(
				'label'  => 'Runware',
				'kind'   => 'ai',
				'free'   => false,
				'fields' => array( 'key' => 'API key' ),
				'model'  => 'runware:100@1',
				'models' => array( 'runware:100@1', 'runware:101@1', 'civitai:4384@130072' ),
				'site'   => 'https://my.runware.ai/keys',
				'note'   => 'Very cheap per image. Model IDs are AIR codes (runware:100@1 = FLUX schnell).',
			),
			'kie'          => array(
				'label'  => 'kie.ai',
				'kind'   => 'ai',
				'free'   => false,
				'fields' => array( 'key' => 'API key' ),
				'model'  => 'google/nano-banana',
				'models' => array( 'google/nano-banana', 'bytedance/seedream', 'qwen/text-to-image' ),
				'site'   => 'https://kie.ai/api-key',
				'note'   => 'Pay per image (credits). Works through kie.ai tasks; an image takes 10-60 seconds.',
			),
			'modelscope'   => array(
				'label'  => 'ModelScope',
				'kind'   => 'ai',
				'free'   => true,
				'fields' => array( 'key' => 'Access token' ),
				'model'  => 'Qwen/Qwen-Image',
				'models' => array( 'Qwen/Qwen-Image', 'MusePublic/489_ckpt_FLUX_1' ),
				'site'   => 'https://modelscope.cn/my/myaccesstoken',
				'note'   => 'Free daily quota with a ModelScope access token.',
			),
		);
	}

	/** Saved settings of one provider merged with its defaults. */
	public static function config( $id ) {
		$all  = (array) KAW_Settings::get( 'img_providers' );
		$def  = self::providers()[ $id ] ?? array();
		$c    = (array) ( $all[ $id ] ?? array() );
		$out  = array(
			'enabled' => ! empty( $c['enabled'] ),
			'key'     => self::secret( $id, (string) ( $c['key'] ?? '' ) ),
			'account' => (string) ( $c['account'] ?? '' ),
			'model'   => '' !== trim( (string) ( $c['model'] ?? '' ) ) ? trim( $c['model'] ) : (string) ( $def['model'] ?? '' ),
		);
		// Gemini and Cloudflare share their key (and account) with the Text AI providers of the same name.
		if ( in_array( $id, array( 'gemini', 'cloudflare' ), true ) ) {
			$t = (array) ( ( (array) KAW_Settings::get( 'text_providers' ) )[ $id ] ?? array() );
			if ( '' === $out['key'] ) {
				$out['key'] = (string) ( $t['key'] ?? '' );
			}
			if ( '' === $out['account'] ) {
				$out['account'] = (string) ( $t['account'] ?? '' );
			}
		}
		return $out;
	}

	/** A wp-config constant (KAW_PEXELS_KEY, KAW_FAL_KEY…) wins over the saved key. */
	private static function secret( $id, $saved ) {
		$const = 'KAW_' . strtoupper( $id ) . '_KEY';
		return ( defined( $const ) && constant( $const ) ) ? (string) constant( $const ) : $saved;
	}

	public static function key_in_config( $id ) {
		$const = 'KAW_' . strtoupper( $id ) . '_KEY';
		return defined( $const ) && constant( $const );
	}

	/** True when a provider is switched on and has what it needs to run. */
	public static function ready( $id ) {
		$p = self::providers()[ $id ] ?? null;
		if ( ! $p ) {
			return false;
		}
		$c = self::config( $id );
		if ( ! $c['enabled'] ) {
			return false;
		}
		if ( 'pollinations' !== $id && '' === $c['key'] ) {
			return false;
		}
		return 'cloudflare' !== $id || '' !== $c['account'];
	}

	/** Provider ids in the saved priority order (new providers are appended). */
	public static function order() {
		$saved = array_values( array_filter( (array) KAW_Settings::get( 'img_order' ), 'is_string' ) );
		$ids   = array_keys( self::providers() );
		$out   = array_values( array_intersect( $saved, $ids ) );
		foreach ( $ids as $id ) {
			if ( ! in_array( $id, $out, true ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/** Providers that are ready, in priority order. */
	public static function available() {
		return array_values( array_filter( self::order(), array( __CLASS__, 'ready' ) ) );
	}

	/* ---------- Cooldown & status ---------- */

	public static function cooling( $id ) {
		return (int) get_transient( 'kaw_img_cool_' . $id );
	}

	private static function record( $id, $ok, $message = '' ) {
		$st        = (array) get_option( self::STATUS, array() );
		$st[ $id ] = array( 'ok' => $ok ? 1 : 0, 'time' => time(), 'message' => mb_substr( (string) $message, 0, 300 ) );
		update_option( self::STATUS, $st, false );
		$mins = self::COOLDOWN_MIN;
		if ( $ok ) {
			delete_transient( 'kaw_img_cool_' . $id );
		} elseif ( $mins > 0 ) {
			set_transient( 'kaw_img_cool_' . $id, time() + $mins * MINUTE_IN_SECONDS, $mins * MINUTE_IN_SECONDS );
		}
	}

	public static function status( $id ) {
		$st = (array) get_option( self::STATUS, array() );
		return $st[ $id ] ?? null;
	}

	/* ---------- Generation with failover ---------- */

	/**
	 * Get one image. Tries $prefer first (provider id, or '' for the default),
	 * then the other ready providers in priority order when failover is on.
	 *
	 * @param array $req { prompt, query, model (for $prefer only), width, height }
	 * @return array|WP_Error { bytes, mime, provider, model, credit }
	 */
	public static function get( array $req, $prefer = '' ) {
		$s        = KAW_Settings::all();
		$prefer   = $prefer ? $prefer : (string) $s['img_default'];
		$chain    = self::available();
		if ( $prefer && 'auto' !== $prefer ) {
			$chain = array_values( array_unique( array_merge( array( $prefer ), $chain ) ) );
		}
		$switch = (string) ( $s['switch_img'] ?? 'off' );
		if ( 'off' !== $switch ) {
			// Model switcher: only free or only paid providers (free ones first for "both"), every model of each.
			$cat   = self::providers();
			$free  = array_values( array_filter( $chain, function ( $id ) use ( $cat ) {
				return ! empty( $cat[ $id ]['free'] );
			} ) );
			$paid  = array_values( array_diff( $chain, $free ) );
			$chain = 'free' === $switch ? $free : ( 'paid' === $switch ? $paid : array_merge( $free, $paid ) );
			if ( $prefer && 'auto' !== $prefer && in_array( $prefer, $chain, true ) ) {
				$chain = array_values( array_unique( array_merge( array( $prefer ), $chain ) ) );
			}
		} elseif ( empty( $s['img_failover'] ) ) {
			$chain = array_slice( $chain, 0, 1 );
		}
		if ( ! $chain ) {
			if ( 'off' !== $switch ) {
				return new WP_Error( 'kaw_img_none', sprintf( 'No %s image provider is ready (Settings → Model switcher).', 'paid' === $switch ? 'paid' : 'free' ) );
			}
			return new WP_Error( 'kaw_img_none', 'No image provider is ready. Turn one on in Settings → Image providers.' );
		}

		$errors = array();
		$tries  = max( 1, min( 3, (int) $s['img_retries'] ) );
		foreach ( $chain as $i => $id ) {
			if ( ! self::ready( $id ) ) {
				$errors[] = self::label( $id ) . ': not set up';
				continue;
			}
			// A provider that just failed is skipped, unless it is the last one left.
			if ( self::cooling( $id ) > time() && $i < count( $chain ) - 1 ) {
				$errors[] = self::label( $id ) . ': cooling down after an error';
				continue;
			}
			$model  = ( $id === $prefer && ! empty( $req['model'] ) ) ? (string) $req['model'] : self::config( $id )['model'];
			$models = array( $model );
			if ( 'off' !== $switch ) {
				// The provider's other known models are tried before moving on to the next provider.
				$models = array_values( array_unique( array_merge( $models, (array) ( self::providers()[ $id ]['models'] ?? array() ) ) ) );
			}
			foreach ( $models as $m => $model ) {
				for ( $t = 1; $t <= ( 0 === $m ? $tries : 1 ); $t++ ) {
					$r = self::call( $id, $model, $req );
					if ( ! is_wp_error( $r ) ) {
						self::record( $id, true );
						if ( $errors ) {
							KAW_Logger::info( 'image', 'Image made by ' . self::label( $id ) . ( '' !== $model ? ' (' . $model . ')' : '' ) . ' after other attempts failed.', array( 'failed' => $errors ) );
						}
						return $r + array( 'provider' => $id, 'model' => $model );
					}
					$errors[] = self::label( $id ) . ( count( $models ) > 1 ? ' ' . $model : '' ) . ': ' . $r->get_error_message();
				}
			}
			self::record( $id, false, $r->get_error_message() );
			KAW_Logger::error( 'image', self::label( $id ) . ' failed: ' . $r->get_error_message(), array( 'model' => $model ) );
		}
		return new WP_Error( 'kaw_img_failed', 'Every image provider failed. ' . implode( ' | ', array_slice( $errors, -4 ) ) );
	}

	public static function label( $id ) {
		return self::providers()[ $id ]['label'] ?? $id;
	}

	/**
	 * One request to one provider.
	 *
	 * @param array|null $cfg Provider settings to use instead of the saved ones (Test button).
	 * @return array|WP_Error { bytes, mime, credit }
	 */
	public static function call( $id, $model, array $req, $cfg = null ) {
		$req = wp_parse_args( $req, array( 'prompt' => '', 'query' => '', 'width' => 1344, 'height' => 768 ) );
		$c   = is_array( $cfg ) ? $cfg : self::config( $id );
		$fn  = 'p_' . $id;
		if ( ! method_exists( __CLASS__, $fn ) ) {
			return new WP_Error( 'kaw_img', 'Unknown provider.' );
		}
		if ( 'stock' === ( self::providers()[ $id ]['kind'] ?? '' ) ) {
			if ( '' === trim( $req['query'] ) ) {
				$req['query'] = wp_trim_words( $req['prompt'], 4, '' );
			}
		} elseif ( '' === trim( $req['prompt'] ) ) {
			return new WP_Error( 'kaw_img', 'No image prompt.' );
		}
		try {
			return self::$fn( $c, $model, $req );
		} catch ( \Throwable $e ) {
			return new WP_Error( 'kaw_img', $e->getMessage() );
		}
	}

	private static function timeout() {
		return self::TIMEOUT_S;
	}

	/* ---------- Providers ---------- */

	private static function p_pollinations( $c, $model, $req ) {
		if ( '' !== (string) $c['key'] ) {
			// 1.1.21: the current API (gen.pollinations.ai) with the account's key: no logo on the image.
			// The old address below does not know these keys and marks every image with its logo.
			$m   = $model ? $model : 'flux';
			$m   = in_array( $m, array( 'turbo', 'kontext' ), true ) ? 'flux' : $m; // Old names.
			$url = 'https://gen.pollinations.ai/image/' . rawurlencode( $req['prompt'] ) . '?' . http_build_query( array(
				'model'  => $m,
				'width'  => $req['width'],
				'height' => $req['height'],
				'seed'   => wp_rand( 1, 999999 ),
			) );
			return self::image_response( wp_remote_get( $url, array(
				'timeout' => self::timeout(),
				'headers' => array( 'Authorization' => 'Bearer ' . $c['key'] ),
			) ) );
		}
		$url  = 'https://image.pollinations.ai/prompt/' . rawurlencode( $req['prompt'] ) . '?' . http_build_query( array(
			'width'   => $req['width'],
			'height'  => $req['height'],
			'model'   => $model ? $model : 'flux',
			'nologo'  => 'true',
			'private' => 'true',
			'seed'    => wp_rand( 1, 999999 ),
		) );
		$args = array( 'timeout' => self::timeout() );
		if ( $c['key'] ) {
			$args['headers'] = array( 'Authorization' => 'Bearer ' . $c['key'] );
		}
		return self::image_response( wp_remote_get( $url, $args ) );
	}

	private static function p_pexels( $c, $model, $req ) {
		$res  = wp_remote_get( 'https://api.pexels.com/v1/search?' . http_build_query( array( 'query' => $req['query'], 'per_page' => 10, 'orientation' => 'landscape' ) ), array(
			'timeout' => 20,
			'headers' => array( 'Authorization' => $c['key'] ),
		) );
		$data = self::json( $res );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		if ( empty( $data['photos'] ) ) {
			return new WP_Error( 'kaw_img', 'No Pexels photo for "' . $req['query'] . '".' );
		}
		// Random pick from the top results so consecutive posts don't share a photo.
		$photos = array_slice( $data['photos'], 0, 6 );
		$p      = $photos[ wp_rand( 0, count( $photos ) - 1 ) ];
		$img    = self::download( $p['src']['large2x'] ?? ( $p['src']['large'] ?? '' ) );
		if ( is_wp_error( $img ) ) {
			return $img;
		}
		$img['credit'] = sprintf( 'Photo: %s / Pexels', $p['photographer'] ?? 'Pexels' );
		return $img;
	}

	private static function p_cloudflare( $c, $model, $req ) {
		$model = $model ? $model : '@cf/black-forest-labs/flux-1-schnell';
		$body  = false !== strpos( $model, 'flux-1-schnell' )
			? array( 'prompt' => $req['prompt'], 'steps' => 6 )
			: array( 'prompt' => $req['prompt'], 'width' => min( 1024, $req['width'] ), 'height' => min( 1024, (int) round( $req['height'] * min( 1024, $req['width'] ) / $req['width'] ) ) );
		$res   = wp_remote_post( 'https://api.cloudflare.com/client/v4/accounts/' . rawurlencode( $c['account'] ) . '/ai/run/' . $model, array(
			'timeout' => self::timeout(),
			'headers' => array( 'Authorization' => 'Bearer ' . $c['key'], 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( $body ),
		) );
		// Some models answer with the image itself, others with JSON holding base64.
		$type = (string) wp_remote_retrieve_header( $res, 'content-type' );
		if ( ! is_wp_error( $res ) && 0 === strpos( $type, 'image/' ) ) {
			return self::image_response( $res );
		}
		$data = self::json( $res );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$b64 = $data['result']['image'] ?? '';
		if ( ! $b64 ) {
			return new WP_Error( 'kaw_img', self::api_error( $data, 'Cloudflare returned no image.' ) );
		}
		return self::from_base64( $b64 );
	}

	private static function p_gemini( $c, $model, $req ) {
		$model = $model ? $model : 'gemini-2.5-flash-image';
		$res   = wp_remote_post( 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode( $model ) . ':generateContent', array(
			'timeout' => self::timeout(),
			'headers' => array( 'x-goog-api-key' => $c['key'], 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( array(
				'contents'         => array( array( 'parts' => array( array( 'text' => $req['prompt'] ) ) ) ),
				'generationConfig' => array(
					'responseModalities' => array( 'TEXT', 'IMAGE' ),
					'imageConfig'        => array( 'aspectRatio' => '16:9' ),
				),
			) ),
		) );
		$data = self::json( $res );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		foreach ( (array) ( $data['candidates'][0]['content']['parts'] ?? array() ) as $part ) {
			$inline = $part['inlineData'] ?? ( $part['inline_data'] ?? null );
			if ( ! empty( $inline['data'] ) ) {
				return self::from_base64( $inline['data'] );
			}
		}
		return new WP_Error( 'kaw_img', self::api_error( $data, 'Gemini returned no image (' . ( $data['candidates'][0]['finishReason'] ?? 'no reason given' ) . ').' ) );
	}

	private static function p_fal( $c, $model, $req ) {
		$res  = wp_remote_post( 'https://fal.run/' . ltrim( $model ? $model : 'fal-ai/flux/schnell', '/' ), array(
			'timeout' => self::timeout(),
			'headers' => array( 'Authorization' => 'Key ' . $c['key'], 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( array( 'prompt' => $req['prompt'], 'image_size' => 'landscape_16_9', 'num_images' => 1 ) ),
		) );
		$data = self::json( $res );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$url = $data['images'][0]['url'] ?? ( $data['image']['url'] ?? '' );
		return $url ? self::download( $url ) : new WP_Error( 'kaw_img', self::api_error( $data, 'fal.ai returned no image.' ) );
	}

	private static function p_replicate( $c, $model, $req ) {
		$model   = $model ? $model : 'black-forest-labs/flux-schnell';
		$headers = array( 'Authorization' => 'Bearer ' . $c['key'], 'Content-Type' => 'application/json', 'Prefer' => 'wait=60' );
		$input   = array( 'prompt' => $req['prompt'], 'aspect_ratio' => '16:9', 'output_format' => 'jpg' );
		if ( false !== strpos( $model, ':' ) ) {
			$url  = 'https://api.replicate.com/v1/predictions';
			$body = array( 'version' => substr( $model, strpos( $model, ':' ) + 1 ), 'input' => $input );
		} else {
			$url  = 'https://api.replicate.com/v1/models/' . $model . '/predictions';
			$body = array( 'input' => $input );
		}
		$data = self::json( wp_remote_post( $url, array( 'timeout' => self::timeout(), 'headers' => $headers, 'body' => wp_json_encode( $body ) ) ) );
		$end  = time() + self::timeout();
		while ( ! is_wp_error( $data ) && in_array( $data['status'] ?? '', array( 'starting', 'processing' ), true ) && time() < $end && ! empty( $data['urls']['get'] ) ) {
			sleep( 2 );
			$data = self::json( wp_remote_get( $data['urls']['get'], array( 'timeout' => 20, 'headers' => $headers ) ) );
		}
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		if ( 'succeeded' !== ( $data['status'] ?? '' ) ) {
			return new WP_Error( 'kaw_img', 'Replicate: ' . ( $data['error'] ?? ( 'status ' . ( $data['status'] ?? 'unknown' ) ) ) );
		}
		$out = $data['output'] ?? '';
		$url = is_array( $out ) ? (string) reset( $out ) : (string) $out;
		return $url ? self::download( $url ) : new WP_Error( 'kaw_img', 'Replicate returned no image.' );
	}

	private static function p_runware( $c, $model, $req ) {
		$data = self::json( wp_remote_post( 'https://api.runware.ai/v1', array(
			'timeout' => self::timeout(),
			'headers' => array( 'Authorization' => 'Bearer ' . $c['key'], 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( array( array(
				'taskType'       => 'imageInference',
				'taskUUID'       => wp_generate_uuid4(),
				'positivePrompt' => $req['prompt'],
				'model'          => $model ? $model : 'runware:100@1',
				'width'          => (int) ( round( $req['width'] / 64 ) * 64 ),
				'height'         => (int) ( round( $req['height'] / 64 ) * 64 ),
				'numberResults'  => 1,
				'outputType'     => 'URL',
				'outputFormat'   => 'JPG',
			) ) ),
		) ) );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$url = $data['data'][0]['imageURL'] ?? '';
		return $url ? self::download( $url ) : new WP_Error( 'kaw_img', 'Runware: ' . ( $data['errors'][0]['message'] ?? 'no image returned.' ) );
	}

	private static function p_kie( $c, $model, $req ) {
		$headers = array( 'Authorization' => 'Bearer ' . $c['key'], 'Content-Type' => 'application/json' );
		$data    = self::json( wp_remote_post( 'https://api.kie.ai/api/v1/jobs/createTask', array(
			'timeout' => 30,
			'headers' => $headers,
			'body'    => wp_json_encode( array(
				'model' => $model ? $model : 'google/nano-banana',
				'input' => array( 'prompt' => $req['prompt'], 'output_format' => 'jpeg', 'image_size' => '16:9' ),
			) ),
		) ) );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$task = $data['data']['taskId'] ?? '';
		if ( ! $task ) {
			return new WP_Error( 'kaw_img', 'kie.ai: ' . ( $data['msg'] ?? 'task was not created.' ) );
		}
		$end = time() + self::timeout();
		while ( time() < $end ) {
			sleep( 3 );
			$st = self::json( wp_remote_get( 'https://api.kie.ai/api/v1/jobs/recordInfo?taskId=' . rawurlencode( $task ), array( 'timeout' => 20, 'headers' => $headers ) ) );
			if ( is_wp_error( $st ) ) {
				continue;
			}
			$state = $st['data']['state'] ?? '';
			if ( 'success' === $state ) {
				$res  = json_decode( (string) ( $st['data']['resultJson'] ?? '' ), true );
				$urls = (array) ( $res['resultUrls'] ?? array() );
				return $urls ? self::download( (string) $urls[0] ) : new WP_Error( 'kaw_img', 'kie.ai finished without an image.' );
			}
			if ( 'fail' === $state ) {
				return new WP_Error( 'kaw_img', 'kie.ai: ' . ( $st['data']['failMsg'] ?? 'task failed.' ) );
			}
		}
		return new WP_Error( 'kaw_img', 'kie.ai did not finish in time.' );
	}

	private static function p_modelscope( $c, $model, $req ) {
		$headers = array( 'Authorization' => 'Bearer ' . $c['key'], 'Content-Type' => 'application/json' );
		$data    = self::json( wp_remote_post( 'https://api-inference.modelscope.cn/v1/images/generations', array(
			'timeout' => 30,
			'headers' => $headers + array( 'X-ModelScope-Async-Mode' => 'true' ),
			'body'    => wp_json_encode( array( 'model' => $model ? $model : 'Qwen/Qwen-Image', 'prompt' => $req['prompt'], 'size' => '1664x928' ) ),
		) ) );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$task = $data['task_id'] ?? '';
		if ( ! $task ) {
			return new WP_Error( 'kaw_img', self::api_error( $data, 'ModelScope task was not created.' ) );
		}
		$end = time() + self::timeout();
		while ( time() < $end ) {
			sleep( 4 );
			$st = self::json( wp_remote_get( 'https://api-inference.modelscope.cn/v1/tasks/' . rawurlencode( $task ), array(
				'timeout' => 20,
				'headers' => $headers + array( 'X-ModelScope-Task-Type' => 'image_generation' ),
			) ) );
			if ( is_wp_error( $st ) ) {
				continue;
			}
			if ( 'SUCCEED' === ( $st['task_status'] ?? '' ) && ! empty( $st['output_images'][0] ) ) {
				return self::download( (string) $st['output_images'][0] );
			}
			if ( 'FAILED' === ( $st['task_status'] ?? '' ) ) {
				return new WP_Error( 'kaw_img', self::api_error( $st, 'ModelScope task failed.' ) );
			}
		}
		return new WP_Error( 'kaw_img', 'ModelScope did not finish in time.' );
	}

	/* ---------- HTTP helpers ---------- */

	private static function json( $res ) {
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( $code < 200 || $code >= 300 ) {
			return new WP_Error( 'kaw_img', self::api_error( is_array( $data ) ? $data : array(), 'HTTP ' . $code ) . ( is_array( $data ) ? '' : ' ' . mb_substr( wp_strip_all_tags( wp_remote_retrieve_body( $res ) ), 0, 120 ) ) );
		}
		return is_array( $data ) ? $data : new WP_Error( 'kaw_img', 'Unreadable reply (HTTP ' . $code . ').' );
	}

	/** Pull a human error message out of the usual API error shapes. */
	private static function api_error( array $d, $fallback ) {
		$m = $d['error']['message'] ?? ( is_string( $d['error'] ?? null ) ? $d['error'] : ( $d['errors'][0]['message'] ?? ( $d['detail'] ?? ( $d['message'] ?? ( $d['msg'] ?? ( $d['Message'] ?? '' ) ) ) ) ) );
		if ( is_array( $m ) ) {
			$m = wp_json_encode( $m );
		}
		return $m ? mb_substr( (string) $m, 0, 250 ) : $fallback;
	}

	private static function image_response( $res ) {
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$body = wp_remote_retrieve_body( $res );
		$mime = self::sniff( $body );
		if ( 200 !== $code || ! $mime ) {
			$data = json_decode( $body, true );
			return new WP_Error( 'kaw_img', self::api_error( is_array( $data ) ? $data : array(), 'HTTP ' . $code . ', no image' ) );
		}
		return array( 'bytes' => $body, 'mime' => $mime, 'credit' => '' );
	}

	private static function download( $url ) {
		if ( ! wp_http_validate_url( $url ) ) {
			return new WP_Error( 'kaw_img', 'Bad image URL from provider.' );
		}
		return self::image_response( wp_remote_get( $url, array( 'timeout' => 60 ) ) );
	}

	private static function from_base64( $b64 ) {
		$bytes = base64_decode( preg_replace( '#^data:[^,]+,#', '', (string) $b64 ), true );
		$mime  = $bytes ? self::sniff( $bytes ) : '';
		return $mime ? array( 'bytes' => $bytes, 'mime' => $mime, 'credit' => '' ) : new WP_Error( 'kaw_img', 'Provider returned an unreadable image.' );
	}

	/** Image type from its first bytes; '' when it is not an image. */
	private static function sniff( $b ) {
		if ( strlen( $b ) < 64 ) {
			return '';
		}
		if ( "\xFF\xD8\xFF" === substr( $b, 0, 3 ) ) {
			return 'image/jpeg';
		}
		if ( "\x89PNG" === substr( $b, 0, 4 ) ) {
			return 'image/png';
		}
		if ( 'RIFF' === substr( $b, 0, 4 ) && 'WEBP' === substr( $b, 8, 4 ) ) {
			return 'image/webp';
		}
		return '';
	}

	/* ---------- Media Library ---------- */

	/**
	 * Save image bytes as a JPEG attachment of a post.
	 *
	 * @return int|WP_Error Attachment id.
	 */
	public static function save( array $img, $post_id, $alt, $name ) {
		$uploads = wp_upload_dir();
		if ( ! empty( $uploads['error'] ) ) {
			return new WP_Error( 'kaw_upload', $uploads['error'] );
		}
		$gd = @imagecreatefromstring( $img['bytes'] );
		if ( ! $gd ) {
			return new WP_Error( 'kaw_img', 'Could not read the image.' );
		}
		$file = trailingslashit( $uploads['path'] ) . wp_unique_filename( $uploads['path'], sanitize_title( $name ) . '.jpg' );
		// Re-encode: strips metadata and keeps one format across providers.
		imagejpeg( $gd, $file, 86 );
		imagedestroy( $gd );

		$att = wp_insert_attachment( array(
			'post_mime_type' => 'image/jpeg',
			'post_title'     => sanitize_text_field( $alt ),
			'post_excerpt'   => sanitize_text_field( (string) ( $img['credit'] ?? '' ) ),
			'post_status'    => 'inherit',
		), $file, $post_id, true );
		if ( is_wp_error( $att ) ) {
			return $att;
		}
		require_once ABSPATH . 'wp-admin/includes/image.php';
		wp_update_attachment_metadata( $att, wp_generate_attachment_metadata( $att, $file ) );
		update_post_meta( $att, '_wp_attachment_image_alt', sanitize_text_field( $alt ) );
		update_post_meta( $att, '_kaw_generated', 1 );
		update_post_meta( $att, '_kaw_provider', sanitize_key( (string) ( $img['provider'] ?? '' ) ) );
		return $att;
	}

	/** Write image bytes to a temporary JPEG (used as a branded-image background). */
	public static function temp_file( array $img ) {
		$gd = @imagecreatefromstring( $img['bytes'] );
		if ( ! $gd ) {
			return '';
		}
		$file = wp_tempnam( 'kaw-bg' ) . '.jpg';
		imagejpeg( $gd, $file, 90 );
		imagedestroy( $gd );
		return $file;
	}
}
