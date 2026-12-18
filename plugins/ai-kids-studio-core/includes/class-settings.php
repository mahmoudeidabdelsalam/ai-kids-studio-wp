<?php
/**
 * Plugin settings (AI provider, render worker, CORS origins).
 *
 * All credentials live in WordPress options, editable only by admins.
 * They are never exposed through the REST API.
 *
 * @package ai-kids-studio-core
 */

defined( 'ABSPATH' ) || exit;

class AKS_Core_Settings {

	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'wp_ajax_aks_ai_test', array( __CLASS__, 'ajax_test_ai' ) );
		add_action( 'wp_ajax_aks_svg_test', array( __CLASS__, 'ajax_test_svg' ) );
		add_filter( 'rest_pre_serve_request', array( __CLASS__, 'send_cors_headers' ), 20, 4 );
	}

	/** Admin-ajax: test the AI provider connection (admins only). */
	public static function ajax_test_ai(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'ai-kids-studio-core' ) ), 403 );
		}
		check_ajax_referer( 'aks_ai_test', 'nonce' );
		$result = AKS_Core_AI_Provider::test_connection();
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		wp_send_json_success( $result );
	}

	/** Admin-ajax: test the Unlimited-SVG endpoint (admins only). */
	public static function ajax_test_svg(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'ai-kids-studio-core' ) ), 403 );
		}
		check_ajax_referer( 'aks_svg_test', 'nonce' );
		$result = AKS_Core_Svg_Converter::test_connection();
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		wp_send_json_success( $result );
	}

	public static function register_settings(): void {
		$option_group = 'aks_core_settings';
		$options      = array(
			'aks_ai_provider'         => array( 'default' => 'none' ),
			'aks_ai_base_url'         => array( 'default' => 'https://api.openai.com/v1' ),
			'aks_ai_api_key'          => array( 'default' => '' ),
			'aks_ai_model'            => array( 'default' => 'gpt-4o-mini' ),
			'aks_svg_base_url'        => array( 'default' => '', 'sanitize_callback' => 'esc_url_raw' ),
			'aks_svg_api_key'         => array( 'default' => '', 'sanitize_callback' => 'sanitize_text_field' ),
			'aks_svg_model'           => array( 'default' => 'Unlimited-SVG', 'sanitize_callback' => 'sanitize_text_field' ),
			'aks_svg_temperature'     => array( 'default' => 0.2, 'sanitize_callback' => static fn( $v ) => min( 1.0, max( 0.0, (float) $v ) ) ),
			'aks_svg_timeout'         => array( 'default' => 900, 'sanitize_callback' => static fn( $v ) => min( 6000, max( 30, (int) $v ) ) ),
			'aks_render_worker_url'   => array( 'default' => '' ),
			'aks_render_worker_token'  => array( 'default' => '' ),
			'aks_cors_origins'        => array( 'default' => "http://localhost:3000\nhttps://ai-kids-studio.example.com" ),
		);
		foreach ( $options as $name => $args ) {
			register_setting( $option_group, $name, $args );
		}
	}

	public static function admin_menu(): void {
		add_submenu_page(
			'edit.php?post_type=' . AKS_Core_Post_Types::EPISODE,
			__( 'AI Kids Studio Settings', 'ai-kids-studio-core' ),
			__( 'Studio Settings', 'ai-kids-studio-core' ),
			'manage_options',
			'aks-core-settings',
			array( __CLASS__, 'render_page' )
		);
	}

	public static function allowed_origins(): array {
		$raw = (string) get_option( 'aks_cors_origins', '' );
		$lines = array_filter( array_map( 'trim', preg_split( '/\r\n|\r|\n/', $raw ) ?: array() ) );
		return array_values( array_unique( $lines ) );
	}

	/** Explicit CORS allow-list for configured origins. */
	public static function send_cors_headers( $served, WP_REST_Response $result, WP_REST_Request $request ) {
		$origin = (string) $request->get_header( 'origin' );
		if ( '' === $origin ) {
			return $served;
		}
		if ( in_array( $origin, self::allowed_origins(), true ) ) {
			header( 'Access-Control-Allow-Origin: ' . $origin );
			header( 'Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS' );
			header( 'Access-Control-Allow-Headers: Content-Type, Authorization, X-Worker-Token' );
			header( 'Vary: Origin' );
		}
		return $served;
	}

	public static function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'ai-kids-studio-core' ) );
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'AI Kids Studio Settings', 'ai-kids-studio-core' ); ?></h1>
			<form method="post" action="options.php">
				<?php settings_fields( 'aks_core_settings' ); ?>
				<h2><?php esc_html_e( 'AI Story Planner', 'ai-kids-studio-core' ); ?></h2>
				<p><?php esc_html_e( 'Optional. When no AI provider is configured, the built-in deterministic Arabic story planner is used. Any OpenAI-compatible API works: OpenAI, Groq, OpenRouter, Together, Google Gemini (OpenAI-compat endpoint), Ollama, LM Studio.', 'ai-kids-studio-core' ); ?></p>
				<table class="form-table" role="presentation">
					<tr>
						<th><label for="aks_ai_provider"><?php esc_html_e( 'Provider', 'ai-kids-studio-core' ); ?></label></th>
						<td>
							<select id="aks_ai_provider" name="aks_ai_provider">
								<option value="none" <?php selected( get_option( 'aks_ai_provider', 'none' ), 'none' ); ?>><?php esc_html_e( 'None (deterministic planner)', 'ai-kids-studio-core' ); ?></option>
								<option value="openai" <?php selected( get_option( 'aks_ai_provider', 'none' ), 'openai' ); ?>><?php esc_html_e( 'OpenAI-compatible API', 'ai-kids-studio-core' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th><label for="aks_ai_base_url"><?php esc_html_e( 'API base URL', 'ai-kids-studio-core' ); ?></label></th>
						<td><input type="url" id="aks_ai_base_url" name="aks_ai_base_url" class="regular-text" value="<?php echo esc_attr( get_option( 'aks_ai_base_url' ) ); ?>" /></td>
					</tr>
					<tr>
						<th><label for="aks_ai_api_key"><?php esc_html_e( 'API key', 'ai-kids-studio-core' ); ?></label></th>
						<td><input type="password" id="aks_ai_api_key" name="aks_ai_api_key" class="regular-text" value="<?php echo esc_attr( get_option( 'aks_ai_api_key' ) ); ?>" autocomplete="new-password" /></td>
					</tr>
					<tr>
						<th><label for="aks_ai_model"><?php esc_html_e( 'Model', 'ai-kids-studio-core' ); ?></label></th>
						<td><input type="text" id="aks_ai_model" name="aks_ai_model" class="regular-text" value="<?php echo esc_attr( get_option( 'aks_ai_model' ) ); ?>" /></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Test connection', 'ai-kids-studio-core' ); ?></th>
						<td>
							<button type="button" class="button button-secondary" id="aks-ai-test-btn"><?php esc_html_e( 'Test connection', 'ai-kids-studio-core' ); ?></button>
							<span id="aks-ai-test-result" style="margin-inline-start:8px;"></span>
							<p class="description"><?php esc_html_e( 'Saves the form first, then sends a tiny JSON completion to verify the provider, key and model. Requires the settings to be saved.', 'ai-kids-studio-core' ); ?></p>
						</td>
					</tr>
				</table>
				<script>
				(function () {
					var btn = document.getElementById('aks-ai-test-btn');
					var out = document.getElementById('aks-ai-test-result');
					if (!btn) return;
					btn.addEventListener('click', function () {
						btn.disabled = true;
						out.textContent = '<?php echo esc_js( __( 'Testing…', 'ai-kids-studio-core' ) ); ?>';
						var fd = new FormData();
						fd.append('action', 'aks_ai_test');
						fd.append('nonce', <?php echo wp_json_encode( wp_create_nonce( 'aks_ai_test' ) ); ?>);
						fetch('<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>', { method: 'POST', credentials: 'same-origin', body: fd })
							.then(function (r) { return r.json(); })
							.then(function (d) {
								if (d && d.success) {
									var u = d.data && d.data.usage ? d.data.usage : {};
									out.innerHTML = '<span style="color:#00a32a;">&#10003; ' + <?php echo wp_json_encode( __( 'OK', 'ai-kids-studio-core' ) ); ?> +
										' (model: ' + (d.data.model || '?') + ', ' + (u.total_tokens || 0) + ' tokens, ' + (d.data.latency || 0) + 's)</span>';
								} else {
									out.innerHTML = '<span style="color:#d63638;">&#10007; ' + ((d && d.data && d.data.message) || 'Failed') + '</span>';
								}
							})
							.catch(function () { out.textContent = 'Request failed'; })
							.finally(function () { btn.disabled = false; });
					});
				})();
				</script>

				<h2><?php esc_html_e( 'Image → SVG (Unlimited-SVG)', 'ai-kids-studio-core' ); ?></h2>
				<p><?php esc_html_e( 'Optional. Converts character/background images into editable SVG for 2D puppets. Needs a separately hosted Unlimited-SVG model served by vLLM (NVIDIA GPU) that exposes an OpenAI-compatible API, e.g. http://gpu-host:10000/v1. Leave the URL empty to disable; nothing is simulated.', 'ai-kids-studio-core' ); ?></p>
				<table class="form-table" role="presentation">
					<tr>
						<th><label for="aks_svg_base_url"><?php esc_html_e( 'Endpoint base URL', 'ai-kids-studio-core' ); ?></label></th>
						<td><input type="url" id="aks_svg_base_url" name="aks_svg_base_url" class="regular-text" placeholder="http://gpu-host:10000/v1" value="<?php echo esc_attr( get_option( 'aks_svg_base_url' ) ); ?>" /></td>
					</tr>
					<tr>
						<th><label for="aks_svg_api_key"><?php esc_html_e( 'API key (optional)', 'ai-kids-studio-core' ); ?></label></th>
						<td><input type="password" id="aks_svg_api_key" name="aks_svg_api_key" class="regular-text" value="<?php echo esc_attr( get_option( 'aks_svg_api_key' ) ); ?>" autocomplete="new-password" /></td>
					</tr>
					<tr>
						<th><label for="aks_svg_model"><?php esc_html_e( 'Served model name', 'ai-kids-studio-core' ); ?></label></th>
						<td><input type="text" id="aks_svg_model" name="aks_svg_model" class="regular-text" value="<?php echo esc_attr( get_option( 'aks_svg_model', 'Unlimited-SVG' ) ); ?>" /></td>
					</tr>
					<tr>
						<th><label for="aks_svg_temperature"><?php esc_html_e( 'Temperature', 'ai-kids-studio-core' ); ?></label></th>
						<td>
							<input type="number" step="0.1" min="0" max="1" id="aks_svg_temperature" name="aks_svg_temperature" value="<?php echo esc_attr( get_option( 'aks_svg_temperature', 0.2 ) ); ?>" />
							<p class="description"><?php esc_html_e( '0–0.3 for flat cartoon/diagram art, 0.5–0.8 for natural scenes and photos (model card guidance).', 'ai-kids-studio-core' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="aks_svg_timeout"><?php esc_html_e( 'Timeout (seconds)', 'ai-kids-studio-core' ); ?></label></th>
						<td><input type="number" min="30" max="6000" id="aks_svg_timeout" name="aks_svg_timeout" value="<?php echo esc_attr( get_option( 'aks_svg_timeout', 900 ) ); ?>" /></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Test connection', 'ai-kids-studio-core' ); ?></th>
						<td>
							<button type="button" class="button button-secondary" id="aks-svg-test-btn"><?php esc_html_e( 'Convert a test image', 'ai-kids-studio-core' ); ?></button>
							<span id="aks-svg-test-result" style="margin-inline-start:8px;"></span>
							<p class="description"><?php esc_html_e( 'Save the form first. Sends a generated image to the endpoint and checks that valid SVG comes back (can take a minute).', 'ai-kids-studio-core' ); ?></p>
						</td>
					</tr>
				</table>
				<script>
				(function () {
					var btn = document.getElementById('aks-svg-test-btn');
					var out = document.getElementById('aks-svg-test-result');
					if (!btn) return;
					btn.addEventListener('click', function () {
						btn.disabled = true;
						out.textContent = '<?php echo esc_js( __( 'Converting…', 'ai-kids-studio-core' ) ); ?>';
						var fd = new FormData();
						fd.append('action', 'aks_svg_test');
						fd.append('nonce', <?php echo wp_json_encode( wp_create_nonce( 'aks_svg_test' ) ); ?>);
						fetch('<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>', { method: 'POST', credentials: 'same-origin', body: fd })
							.then(function (r) { return r.json(); })
							.then(function (d) {
								if (d && d.success) {
									out.innerHTML = '<span style="color:#00a32a;">&#10003; OK (' + (d.data.elements || 0) + ' elements, ' + (d.data.latency || 0) + 's)</span>';
								} else {
									out.innerHTML = '<span style="color:#d63638;">&#10007; ' + ((d && d.data && d.data.message) || 'Failed') + '</span>';
								}
							})
							.catch(function () { out.textContent = 'Request failed'; })
							.finally(function () { btn.disabled = false; });
					});
				})();
				</script>

				<h2><?php esc_html_e( 'Render Worker (Blender + FFmpeg)', 'ai-kids-studio-core' ); ?></h2>
				<p><?php esc_html_e( 'Optional. Without a worker, render jobs return status "not_configured" and stories remain fully editable and previewable.', 'ai-kids-studio-core' ); ?></p>
				<table class="form-table" role="presentation">
					<tr>
						<th><label for="aks_render_worker_url"><?php esc_html_e( 'Worker base URL', 'ai-kids-studio-core' ); ?></label></th>
						<td><input type="url" id="aks_render_worker_url" name="aks_render_worker_url" class="regular-text" placeholder="https://worker.example.com" value="<?php echo esc_attr( get_option( 'aks_render_worker_url' ) ); ?>" /></td>
					</tr>
					<tr>
						<th><label for="aks_render_worker_token"><?php esc_html_e( 'Shared worker token', 'ai-kids-studio-core' ); ?></label></th>
						<td><input type="password" id="aks_render_worker_token" name="aks_render_worker_token" class="regular-text" value="<?php echo esc_attr( get_option( 'aks_render_worker_token' ) ); ?>" autocomplete="new-password" /></td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'CORS Origins', 'ai-kids-studio-core' ); ?></h2>
				<p><?php esc_html_e( 'One origin per line. Only these origins may call the REST API directly from a browser.', 'ai-kids-studio-core' ); ?></p>
				<table class="form-table" role="presentation">
					<tr>
						<th><label for="aks_cors_origins"><?php esc_html_e( 'Allowed origins', 'ai-kids-studio-core' ); ?></label></th>
						<td><textarea id="aks_cors_origins" name="aks_cors_origins" rows="4" class="large-text code"><?php echo esc_textarea( get_option( 'aks_cors_origins' ) ); ?></textarea></td>
					</tr>
				</table>

				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}

AKS_Core_Settings::init();
