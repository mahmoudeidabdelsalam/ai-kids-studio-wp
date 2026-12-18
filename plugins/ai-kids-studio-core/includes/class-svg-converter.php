<?php
/**
 * Image → SVG conversion through an external Unlimited-SVG endpoint.
 *
 * Unlimited-SVG (https://github.com/baidu/Unlimited-SVG, MIT) is a vision
 * model that redraws a raster image as an SVG. It needs an NVIDIA GPU and is
 * served with vLLM as an OpenAI-compatible API, so it can NOT run inside
 * WordPress. This class only talks to such an endpoint, which is configured
 * in Studio Settings. When no endpoint is configured every conversion route
 * answers `aks_svg_not_configured` and nothing is faked.
 *
 * Pipeline: source attachment → 2048×2048 PNG (same preprocessing as the
 * reference client) → chat/completions → first <svg> block → strict
 * sanitizer → stored as an `image/svg+xml` attachment flagged
 * `aks_svg_sanitized`. Nothing the model returns is ever stored raw.
 *
 * Conversions take minutes (up to ~30k output tokens), so they run as jobs
 * (WP-Cron) and the client polls GET /svg/jobs/{id}.
 *
 * @package ai-kids-studio-core
 */

defined( 'ABSPATH' ) || exit;

class AKS_Core_Svg_Converter {

	public const SVG_NS         = 'http://www.w3.org/2000/svg';
	public const CRON_HOOK      = 'aks_svg_run_job';
	public const TARGET_SIZE    = 2048;
	public const MAX_SVG_BYTES  = 5242880; // 5 MB.
	public const MAX_SRC_BYTES  = 20971520; // 20 MB.
	private const JOB_TTL       = 259200; // 3 days.
	private const MAX_TOKENS    = 30000;

	/** Elements an SVG character/background may contain (case-sensitive). */
	private const ALLOWED_ELEMENTS = array(
		'svg', 'g', 'defs', 'symbol', 'use', 'title', 'desc', 'style',
		'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon',
		'text', 'tspan', 'image', 'marker',
		'linearGradient', 'radialGradient', 'stop', 'clipPath', 'mask', 'pattern',
		'filter', 'feGaussianBlur', 'feOffset', 'feBlend', 'feColorMatrix', 'feMerge', 'feMergeNode',
		'feFlood', 'feComposite', 'feDropShadow', 'feComponentTransfer', 'feFuncR', 'feFuncG', 'feFuncB', 'feFuncA',
	);

	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'run_job' ), 10, 1 );
	}

	/* ────────────────────────────────────────────────────────────────
	 * Configuration
	 * ──────────────────────────────────────────────────────────────── */

	public static function config(): array {
		$model = trim( (string) get_option( 'aks_svg_model', 'Unlimited-SVG' ) );
		return array(
			'base_url'    => untrailingslashit( trim( (string) get_option( 'aks_svg_base_url', '' ) ) ),
			'model'       => '' !== $model ? $model : 'Unlimited-SVG',
			'timeout'     => max( 30, (int) get_option( 'aks_svg_timeout', 900 ) ),
			'temperature' => min( 1.0, max( 0.0, (float) get_option( 'aks_svg_temperature', 0.2 ) ) ),
		);
	}

	public static function is_configured(): bool {
		return '' !== self::config()['base_url'];
	}

	/* ────────────────────────────────────────────────────────────────
	 * REST
	 * ──────────────────────────────────────────────────────────────── */

	public static function register_routes(): void {
		register_rest_route(
			AKS_CORE_REST_NAMESPACE,
			'/svg/convert',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'create_job_handler' ),
				'permission_callback' => array( 'AKS_Core_Rest_Api', 'can_write' ),
				'args'                => array(
					'source_attachment_id' => array( 'type' => 'integer', 'required' => true, 'sanitize_callback' => 'absint' ),
					'target'               => array( 'type' => 'string', 'default' => 'character', 'enum' => array( 'character', 'background' ) ),
					'temperature'          => array( 'type' => 'number' ),
				),
			)
		);
		register_rest_route(
			AKS_CORE_REST_NAMESPACE,
			'/svg/jobs/(?P<id>[a-f0-9\-]{36})',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'get_job_handler' ),
				'permission_callback' => array( 'AKS_Core_Rest_Api', 'can_write' ),
			)
		);
		register_rest_route(
			AKS_CORE_REST_NAMESPACE,
			'/svg/test',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'test_handler' ),
				'permission_callback' => static fn() => current_user_can( 'manage_options' ),
			)
		);
	}

	public static function not_configured_error(): WP_Error {
		return new WP_Error(
			'aks_svg_not_configured',
			__( 'The Unlimited-SVG endpoint is not configured. Set its OpenAI-compatible base URL in Studio Settings.', 'ai-kids-studio-core' ),
			array( 'status' => 503 )
		);
	}

	public static function create_job_handler( WP_REST_Request $request ) {
		if ( ! self::is_configured() ) {
			return self::not_configured_error();
		}
		$source = (int) $request['source_attachment_id'];
		$check  = self::check_source_attachment( $source );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$temperature = $request->has_param( 'temperature' )
			? min( 1.0, max( 0.0, (float) $request['temperature'] ) )
			: self::config()['temperature'];

		$job = array(
			'id'                   => wp_generate_uuid4(),
			'status'               => 'queued',
			'source_attachment_id' => $source,
			'target'               => 'background' === $request['target'] ? 'background' : 'character',
			'temperature'          => $temperature,
			'created_at'           => gmdate( 'c' ),
			'updated_at'           => gmdate( 'c' ),
			'error'                => '',
			'result'               => null,
		);
		self::save_job( $job );
		wp_schedule_single_event( time(), self::CRON_HOOK, array( $job['id'] ) );
		spawn_cron();

		return new WP_REST_Response( array( 'ok' => true, 'data' => $job ), 202 );
	}

	public static function get_job_handler( WP_REST_Request $request ) {
		$job = self::load_job( (string) $request['id'] );
		if ( ! $job ) {
			return new WP_Error( 'aks_not_found', __( 'Conversion job not found (jobs expire after 3 days).', 'ai-kids-studio-core' ), array( 'status' => 404 ) );
		}
		return new WP_REST_Response( array( 'ok' => true, 'data' => $job ) );
	}

	/** GET /svg/test — end-to-end check of the endpoint with a generated image. */
	public static function test_handler() {
		$result = self::test_connection();
		if ( is_wp_error( $result ) ) {
			return new WP_REST_Response(
				array( 'ok' => false, 'code' => $result->get_error_code(), 'message' => $result->get_error_message() ),
				200
			);
		}
		return new WP_REST_Response( array( 'ok' => true, 'data' => $result ) );
	}

	public static function test_connection() {
		if ( ! self::is_configured() ) {
			return self::not_configured_error();
		}
		if ( ! function_exists( 'imagecreatetruecolor' ) ) {
			return new WP_Error( 'aks_svg_no_gd', __( 'The PHP GD extension is required for image preprocessing.', 'ai-kids-studio-core' ) );
		}
		$img = imagecreatetruecolor( 256, 256 );
		imagefill( $img, 0, 0, imagecolorallocate( $img, 255, 255, 255 ) );
		imagefilledellipse( $img, 128, 128, 160, 160, imagecolorallocate( $img, 220, 40, 40 ) );
		imagefilledrectangle( $img, 96, 96, 160, 160, imagecolorallocate( $img, 30, 80, 200 ) );
		ob_start();
		imagepng( $img );
		$png = (string) ob_get_clean();
		imagedestroy( $img );

		$started = microtime( true );
		$data    = self::prepare_image_bytes( $png );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$svg = self::request_svg( $data, 0.0 );
		if ( is_wp_error( $svg ) ) {
			return $svg;
		}
		$clean = self::sanitize_svg( $svg );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		return array(
			'model'    => self::config()['model'],
			'latency'  => round( microtime( true ) - $started, 2 ),
			'elements' => $clean['elements'],
			'bytes'    => strlen( $clean['svg'] ),
		);
	}

	/* ────────────────────────────────────────────────────────────────
	 * Jobs (stored in transients, executed by WP-Cron)
	 * ──────────────────────────────────────────────────────────────── */

	private static function save_job( array $job ): void {
		$job['updated_at'] = gmdate( 'c' );
		set_transient( 'aks_svg_job_' . $job['id'], $job, self::JOB_TTL );
	}

	private static function load_job( string $id ): ?array {
		if ( ! preg_match( '/^[a-f0-9\-]{36}$/', $id ) ) {
			return null;
		}
		$job = get_transient( 'aks_svg_job_' . $id );
		return is_array( $job ) ? $job : null;
	}

	/** Cron callback. Idempotent: only `queued` jobs are processed. */
	public static function run_job( $job_id ): void {
		$job = self::load_job( (string) $job_id );
		if ( ! $job || 'queued' !== $job['status'] ) {
			return;
		}
		$job['status'] = 'processing';
		self::save_job( $job );
		// Conversions are long; lift the CLI/cron execution limit where allowed.
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}

		$result = self::convert_attachment( (int) $job['source_attachment_id'], (float) $job['temperature'], (string) $job['target'] );
		if ( is_wp_error( $result ) ) {
			$job['status'] = 'failed';
			$job['error']  = $result->get_error_code() . ': ' . $result->get_error_message();
		} else {
			$job['status'] = 'completed';
			$job['result'] = $result;
		}
		self::save_job( $job );
	}

	/** Validate the raster source. */
	public static function check_source_attachment( int $id ) {
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post || 'attachment' !== $post->post_type ) {
			return new WP_Error( 'aks_invalid_attachment', __( 'source_attachment_id must reference a Media Library attachment.', 'ai-kids-studio-core' ), array( 'status' => 400 ) );
		}
		$mime = (string) get_post_mime_type( $id );
		if ( ! in_array( $mime, array( 'image/png', 'image/jpeg', 'image/webp', 'image/gif' ), true ) ) {
			return new WP_Error( 'aks_invalid_source', __( 'The source must be a PNG, JPEG, WebP or GIF image.', 'ai-kids-studio-core' ), array( 'status' => 400 ) );
		}
		$file = get_attached_file( $id );
		if ( ! $file || ! is_readable( $file ) ) {
			return new WP_Error( 'aks_source_missing', __( 'The source image file is missing on disk.', 'ai-kids-studio-core' ), array( 'status' => 404 ) );
		}
		return true;
	}

	/** @return array{attachment_id:int,url:string,elements:int,layers:array,bytes:int}|WP_Error */
	public static function convert_attachment( int $source_id, float $temperature, string $target = 'character' ) {
		$check = self::check_source_attachment( $source_id );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$bytes = file_get_contents( (string) get_attached_file( $source_id ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( false === $bytes ) {
			return new WP_Error( 'aks_source_missing', __( 'Could not read the source image.', 'ai-kids-studio-core' ) );
		}
		$data = self::prepare_image_bytes( $bytes );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$svg = self::request_svg( $data, $temperature );
		if ( is_wp_error( $svg ) ) {
			return $svg;
		}
		$clean = self::sanitize_svg( $svg );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		$title  = get_the_title( $source_id ) ?: 'image';
		$stored = self::store_svg( $clean['svg'], sanitize_title( $target . '-' . $title ), $source_id );
		if ( is_wp_error( $stored ) ) {
			return $stored;
		}
		return array(
			'attachment_id' => $stored['id'],
			'url'           => $stored['url'],
			'elements'      => $clean['elements'],
			'layers'        => $clean['layers'],
			'bytes'         => strlen( $clean['svg'] ),
		);
	}

	/* ────────────────────────────────────────────────────────────────
	 * Image preprocessing (mirrors the reference infer_vllm.py client)
	 * ──────────────────────────────────────────────────────────────── */

	/**
	 * Composite transparency onto white, fit into a 2048×2048 canvas with a
	 * gray (127) pad, return a PNG data URL.
	 *
	 * @return string|WP_Error
	 */
	public static function prepare_image_bytes( string $bytes ) {
		if ( ! function_exists( 'imagecreatefromstring' ) ) {
			return new WP_Error( 'aks_svg_no_gd', __( 'The PHP GD extension is required for image preprocessing.', 'ai-kids-studio-core' ) );
		}
		if ( strlen( $bytes ) > self::MAX_SRC_BYTES ) {
			return new WP_Error( 'aks_source_too_large', __( 'The source image is larger than 20 MB.', 'ai-kids-studio-core' ) );
		}
		$src = @imagecreatefromstring( $bytes ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! $src ) {
			return new WP_Error( 'aks_source_unreadable', __( 'The source file is not a readable raster image.', 'ai-kids-studio-core' ) );
		}
		$w = imagesx( $src );
		$h = imagesy( $src );

		$flat = imagecreatetruecolor( $w, $h );
		imagefill( $flat, 0, 0, imagecolorallocate( $flat, 255, 255, 255 ) );
		imagealphablending( $flat, true );
		imagecopy( $flat, $src, 0, 0, 0, 0, $w, $h );
		imagedestroy( $src );

		$size   = self::TARGET_SIZE;
		$scale  = min( $size / $w, $size / $h );
		$nw     = max( 1, (int) round( $w * $scale ) );
		$nh     = max( 1, (int) round( $h * $scale ) );
		$canvas = imagecreatetruecolor( $size, $size );
		imagefill( $canvas, 0, 0, imagecolorallocate( $canvas, 127, 127, 127 ) );
		imagecopyresampled( $canvas, $flat, (int) floor( ( $size - $nw ) / 2 ), (int) floor( ( $size - $nh ) / 2 ), 0, 0, $nw, $nh, $w, $h );
		imagedestroy( $flat );

		ob_start();
		imagepng( $canvas );
		$png = (string) ob_get_clean();
		imagedestroy( $canvas );

		return 'data:image/png;base64,' . base64_encode( $png );
	}

	/* ────────────────────────────────────────────────────────────────
	 * Model request
	 * ──────────────────────────────────────────────────────────────── */

	/**
	 * Call the vLLM OpenAI-compatible endpoint and return the raw <svg> text.
	 *
	 * @return string|WP_Error
	 */
	public static function request_svg( string $data_url, float $temperature ) {
		$cfg     = self::config();
		$api_key = trim( (string) get_option( 'aks_svg_api_key', '' ) );
		$headers = array( 'Content-Type' => 'application/json' );
		if ( '' !== $api_key ) {
			$headers['Authorization'] = 'Bearer ' . $api_key;
		}
		$payload = array(
			'model'              => $cfg['model'],
			'temperature'        => $temperature,
			'top_p'              => 1,
			'top_k'              => 0,
			'repetition_penalty' => 1,
			'max_tokens'         => self::MAX_TOKENS,
			'messages'           => array(
				array(
					'role'    => 'user',
					'content' => array(
						array( 'type' => 'image_url', 'image_url' => array( 'url' => $data_url ) ),
						array( 'type' => 'text', 'text' => '<image> SVG:' ),
					),
				),
			),
		);

		$response = wp_remote_post(
			$cfg['base_url'] . '/chat/completions',
			array(
				'timeout' => $cfg['timeout'],
				'headers' => $headers,
				'body'    => wp_json_encode( $payload ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'aks_svg_network', sprintf( __( 'Could not reach the Unlimited-SVG endpoint: %s', 'ai-kids-studio-core' ), $response->get_error_message() ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 401 === $code || 403 === $code ) {
			return new WP_Error( 'aks_svg_auth', __( 'The Unlimited-SVG endpoint rejected the API key (401/403).', 'ai-kids-studio-core' ) );
		}
		if ( 404 === $code ) {
			return new WP_Error( 'aks_svg_model_not_found', sprintf( __( 'The endpoint returned 404 — check the base URL and that the served model name is "%s".', 'ai-kids-studio-core' ), $cfg['model'] ) );
		}
		if ( 200 !== $code ) {
			$detail = is_array( $body ) ? (string) ( $body['error']['message'] ?? wp_json_encode( $body ) ) : '';
			return new WP_Error( 'aks_svg_http', sprintf( __( 'The Unlimited-SVG endpoint returned HTTP %d: %s', 'ai-kids-studio-core' ), $code, mb_substr( $detail, 0, 300 ) ) );
		}
		$content = (string) ( $body['choices'][0]['message']['content'] ?? '' );
		return self::extract_svg( $content );
	}

	/** @return string|WP_Error */
	public static function extract_svg( string $content ) {
		if ( preg_match( '/<svg\b.*<\/svg>/si', $content, $m ) ) {
			return $m[0];
		}
		return new WP_Error( 'aks_svg_no_svg', __( 'The model reply did not contain an <svg>…</svg> block (the output may have been truncated).', 'ai-kids-studio-core' ) );
	}

	/* ────────────────────────────────────────────────────────────────
	 * Sanitizer
	 * ──────────────────────────────────────────────────────────────── */

	/**
	 * Strict allow-list sanitizer. Removes scripts, event handlers, foreign
	 * content, external references and anything not on the element list.
	 *
	 * @return array{svg:string,elements:int,layers:string[]}|WP_Error
	 */
	public static function sanitize_svg( string $svg ) {
		$svg = trim( $svg );
		if ( '' === $svg || strlen( $svg ) > self::MAX_SVG_BYTES ) {
			return new WP_Error( 'aks_svg_size', __( 'The SVG is empty or larger than 5 MB.', 'ai-kids-studio-core' ) );
		}
		if ( preg_match( '/<!\s*(DOCTYPE|ENTITY)/i', $svg ) || preg_match( '/<\?(?!xml\b)/i', $svg ) ) {
			return new WP_Error( 'aks_svg_unsafe', __( 'The SVG contains a DOCTYPE/ENTITY declaration or a processing instruction and was rejected.', 'ai-kids-studio-core' ) );
		}
		// Model output often omits namespace declarations; add them so it parses.
		if ( ! preg_match( '/<svg\b[^>]*\sxmlns\s*=/i', $svg ) ) {
			$svg = preg_replace( '/<svg\b/i', '<svg xmlns="' . self::SVG_NS . '"', $svg, 1 );
		}
		if ( false !== stripos( $svg, 'xlink:' ) && ! preg_match( '/<svg\b[^>]*\sxmlns:xlink\s*=/i', $svg ) ) {
			$svg = preg_replace( '/<svg\b/i', '<svg xmlns:xlink="http://www.w3.org/1999/xlink"', $svg, 1 );
		}

		$prev = libxml_use_internal_errors( true );
		$dom  = new DOMDocument();
		$ok   = $dom->loadXML( $svg, LIBXML_NONET | LIBXML_NOBLANKS );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		$root = $ok ? $dom->documentElement : null;
		if ( ! $root || 'svg' !== $root->localName || self::SVG_NS !== $root->namespaceURI ) {
			return new WP_Error( 'aks_svg_invalid', __( 'The model output is not well-formed SVG (it may have been truncated).', 'ai-kids-studio-core' ) );
		}

		self::clean_attributes( $root );
		$count = 1 + self::clean_children( $root );

		// The viewBox is required so the SVG scales; derive it from width/height if absent.
		if ( ! $root->hasAttribute( 'viewBox' ) ) {
			$w = (float) $root->getAttribute( 'width' );
			$h = (float) $root->getAttribute( 'height' );
			if ( $w > 0 && $h > 0 ) {
				$root->setAttribute( 'viewBox', sprintf( '0 0 %s %s', rtrim( rtrim( number_format( $w, 3, '.', '' ), '0' ), '.' ), rtrim( rtrim( number_format( $h, 3, '.', '' ), '0' ), '.' ) ) );
			} else {
				return new WP_Error( 'aks_svg_no_viewbox', __( 'The SVG has no viewBox or width/height.', 'ai-kids-studio-core' ) );
			}
		}
		$root->removeAttribute( 'width' );
		$root->removeAttribute( 'height' );
		if ( ! $root->hasAttribute( 'preserveAspectRatio' ) ) {
			$root->setAttribute( 'preserveAspectRatio', 'xMidYMid meet' );
		}

		$layers = array();
		foreach ( $root->childNodes as $child ) {
			if ( $child instanceof DOMElement && 'defs' !== $child->localName && $child->hasAttribute( 'id' ) ) {
				$layers[] = $child->getAttribute( 'id' );
			}
		}

		$out = $dom->saveXML( $root );
		if ( ! is_string( $out ) || strlen( $out ) > self::MAX_SVG_BYTES ) {
			return new WP_Error( 'aks_svg_size', __( 'The sanitized SVG is larger than 5 MB.', 'ai-kids-studio-core' ) );
		}
		return array( 'svg' => $out, 'elements' => $count, 'layers' => array_slice( $layers, 0, 50 ) );
	}

	/** Recursively clean children of $el; returns the number of kept elements. */
	private static function clean_children( DOMElement $el ): int {
		$kept = 0;
		foreach ( iterator_to_array( $el->childNodes ) as $child ) {
			if ( $child instanceof DOMElement ) {
				if ( self::SVG_NS !== $child->namespaceURI || ! in_array( $child->localName, self::ALLOWED_ELEMENTS, true ) ) {
					$el->removeChild( $child );
					continue;
				}
				self::clean_attributes( $child );
				// <use> and <image> are only safe with a safe reference.
				if ( 'use' === $child->localName && ! $child->hasAttribute( 'href' ) && ! $child->hasAttributeNS( 'http://www.w3.org/1999/xlink', 'href' ) ) {
					$el->removeChild( $child );
					continue;
				}
				if ( 'image' === $child->localName && ! $child->hasAttribute( 'href' ) && ! $child->hasAttributeNS( 'http://www.w3.org/1999/xlink', 'href' ) ) {
					$el->removeChild( $child );
					continue;
				}
				if ( 'style' === $child->localName ) {
					$css = self::clean_css( (string) $child->textContent );
					while ( $child->firstChild ) {
						$child->removeChild( $child->firstChild );
					}
					$child->appendChild( $child->ownerDocument->createTextNode( $css ) );
				} else {
					$kept += self::clean_children( $child );
				}
				$kept++;
			} elseif ( ! ( $child instanceof DOMText ) ) {
				// Comments, CDATA sections, processing instructions.
				if ( $child instanceof DOMCdataSection && 'style' === $el->localName ) {
					continue;
				}
				$el->removeChild( $child );
			}
		}
		return $kept;
	}

	private static function clean_attributes( DOMElement $el ): void {
		$xlink = 'http://www.w3.org/1999/xlink';
		foreach ( iterator_to_array( $el->attributes ) as $attr ) {
			/** @var DOMAttr $attr */
			$name  = $attr->nodeName;
			$value = (string) $attr->value;
			$ns    = $attr->namespaceURI;

			$foreign = ( null !== $ns && '' !== $ns && self::SVG_NS !== $ns && $xlink !== $ns && 'http://www.w3.org/XML/1998/namespace' !== $ns && 'http://www.w3.org/2000/xmlns/' !== $ns );
			if ( $foreign || 0 === stripos( $name, 'on' ) ) {
				$el->removeAttributeNode( $attr );
				continue;
			}

			if ( 'href' === $attr->localName ) {
				$v = trim( $value );
				$safe_internal = (bool) preg_match( '/^#[\w.\-:]+$/', $v );
				$safe_data     = 'image' === $el->localName && (bool) preg_match( '/^data:image\/(png|jpeg|jpg|webp|gif);base64,[A-Za-z0-9+\/=\s]+$/', $v );
				if ( ! $safe_internal && ! $safe_data ) {
					$el->removeAttributeNode( $attr );
				}
				continue;
			}

			$cleaned = self::clean_css( $value );
			if ( $cleaned !== $value ) {
				// setAttribute() escapes correctly; assigning DOMAttr::value does not.
				if ( null === $ns || '' === $ns ) {
					$el->setAttribute( $name, $cleaned );
				} else {
					$el->removeAttributeNode( $attr );
				}
			}
		}
	}

	/** Neutralize external resources and script vectors inside CSS / attribute values. */
	public static function clean_css( string $css ): string {
		$css = preg_replace( '/@import[^;]*;?/i', '', $css );
		// Only same-document url(#id) references survive.
		$css = preg_replace( '/url\(\s*(?![\'"]?#)[^)]*\)/i', 'none', (string) $css );
		if ( preg_match( '/javascript\s*:|expression\s*\(|behaviou?r\s*:|-moz-binding|data\s*:\s*text\/html/i', (string) $css ) ) {
			return '';
		}
		return (string) $css;
	}

	/* ────────────────────────────────────────────────────────────────
	 * Storage
	 * ──────────────────────────────────────────────────────────────── */

	/**
	 * Store an ALREADY SANITIZED svg as a Media Library attachment.
	 * SVG uploads stay blocked site-wide; the mime is allowed only for this call.
	 *
	 * @return array{id:int,url:string}|WP_Error
	 */
	public static function store_svg( string $svg, string $basename, int $source_id = 0 ) {
		$allow = static function ( array $mimes ): array {
			$mimes['svg'] = 'image/svg+xml';
			return $mimes;
		};
		add_filter( 'upload_mimes', $allow );
		$name = sanitize_file_name( ( '' !== $basename ? $basename : 'svg' ) . '.svg' );
		$up   = wp_upload_bits( $name, null, $svg );
		remove_filter( 'upload_mimes', $allow );

		if ( ! empty( $up['error'] ) ) {
			return new WP_Error( 'aks_svg_store', (string) $up['error'] );
		}
		$id = wp_insert_attachment(
			array(
				'post_mime_type' => 'image/svg+xml',
				'post_title'     => preg_replace( '/\.svg$/i', '', basename( (string) $up['file'] ) ),
				'post_content'   => '',
				'post_status'    => 'inherit',
			),
			$up['file']
		);
		if ( is_wp_error( $id ) || ! $id ) {
			return is_wp_error( $id ) ? $id : new WP_Error( 'aks_svg_store', __( 'Could not create the attachment.', 'ai-kids-studio-core' ) );
		}
		update_post_meta( $id, 'aks_svg_sanitized', 1 );
		if ( $source_id > 0 ) {
			update_post_meta( $id, 'aks_svg_source_attachment', $source_id );
		}
		return array( 'id' => (int) $id, 'url' => (string) $up['url'] );
	}

	/** True when the attachment is an SVG that went through the sanitizer. */
	public static function is_sanitized_svg( int $attachment_id ): bool {
		return 'image/svg+xml' === get_post_mime_type( $attachment_id )
			&& (bool) get_post_meta( $attachment_id, 'aks_svg_sanitized', true );
	}
}

AKS_Core_Svg_Converter::init();
