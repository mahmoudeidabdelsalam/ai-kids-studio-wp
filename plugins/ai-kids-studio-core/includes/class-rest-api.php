<?php
/**
 * REST API router: registers every route in the ai-kids-studio/v1 namespace.
 *
 * Authentication: all write endpoints (and all entity reads) require a
 * logged-in WordPress user with edit_posts. The recommended client
 * mechanism is an Application Password used from the Next.js server-side
 * proxy, so credentials never appear in browser JavaScript.
 *
 * @package ai-kids-studio-core
 */

defined( 'ABSPATH' ) || exit;

class AKS_Core_Rest_Api {

	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	public static function can_write( $request = null ) {
		if ( ! is_user_logged_in() ) {
			return new WP_Error(
				'aks_forbidden',
				__( 'Authentication required. Use an Application Password (sent from a server-side proxy, never from the browser).', 'ai-kids-studio-core' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}
		if ( ! current_user_can( 'edit_posts' ) ) {
			return new WP_Error( 'aks_forbidden', __( 'You are not allowed to manage studio content.', 'ai-kids-studio-core' ), array( 'status' => 403 ) );
		}
		return true;
	}

	public static function register_routes(): void {

		// Health check (public).
		register_rest_route(
			AKS_CORE_REST_NAMESPACE,
			'/health',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'health' ),
				'permission_callback' => '__return_true',
			)
		);

		// Generic entity CRUD.
		$entities = array(
			'AKS_Core_Characters',
			'AKS_Core_Backgrounds',
			'AKS_Core_Animations',
			'AKS_Core_Episodes',
			'AKS_Core_Scenes',
		);
		foreach ( $entities as $entity ) {
			$path = $entity::rest_path();

			register_rest_route(
				AKS_CORE_REST_NAMESPACE,
				'/' . $path,
				array(
					array(
						'methods'             => WP_REST_Server::READABLE,
						'callback'            => array( $entity, 'list_items' ),
						'permission_callback' => array( __CLASS__, 'can_write' ),
						'args'                => array(
							'page'     => array( 'type' => 'integer', 'sanitize_callback' => 'absint', 'default' => 1 ),
							'per_page' => array( 'type' => 'integer', 'sanitize_callback' => 'absint', 'default' => 50 ),
							'search'   => array( 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ),
							'episode_id' => array( 'type' => 'integer', 'sanitize_callback' => 'absint' ),
						),
					),
					array(
						'methods'             => WP_REST_Server::CREATABLE,
						'callback'            => array( $entity, 'create_handler' ),
						'permission_callback' => array( __CLASS__, 'can_write' ),
						'args'                => $entity::rest_args( false ),
					),
				)
			);

			register_rest_route(
				AKS_CORE_REST_NAMESPACE,
				'/' . $path . '/(?P<id>\d+)',
				array(
					array(
						'methods'             => WP_REST_Server::READABLE,
						'callback'            => array( $entity, 'get_handler' ),
						'permission_callback' => array( __CLASS__, 'can_write' ),
					),
					array(
						'methods'             => 'PUT, PATCH',
						'callback'            => array( $entity, 'update_handler' ),
						'permission_callback' => array( __CLASS__, 'can_write' ),
						'args'                => $entity::rest_args( true ),
					),
					array(
						'methods'             => WP_REST_Server::DELETABLE,
						'callback'            => array( $entity, 'delete_handler' ),
						'permission_callback' => array( __CLASS__, 'can_write' ),
					),
				)
			);
		}

		// Story workflow endpoints.
		register_rest_route(
			AKS_CORE_REST_NAMESPACE,
			'/episodes/(?P<id>\d+)/plan',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( 'AKS_Core_Episodes', 'plan_handler' ),
				'permission_callback' => array( __CLASS__, 'can_write' ),
				'args'                => array(
					'story_text'    => array( 'type' => 'string', 'sanitize_callback' => 'sanitize_textarea_field' ),
					'character_ids' => array( 'type' => 'array', 'sanitize_callback' => array( 'AKS_Core_Entity_Base', 'sanitize_deep' ) ),
					'background_ids' => array( 'type' => 'array', 'sanitize_callback' => array( 'AKS_Core_Entity_Base', 'sanitize_deep' ) ),
					'save'          => array( 'type' => 'boolean', 'default' => false ),
				),
			)
		);

		register_rest_route(
			AKS_CORE_REST_NAMESPACE,
			'/episodes/(?P<id>\d+)/scenes',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( 'AKS_Core_Episodes', 'get_scenes_handler' ),
					'permission_callback' => array( __CLASS__, 'can_write' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( 'AKS_Core_Episodes', 'put_scenes_handler' ),
					'permission_callback' => array( __CLASS__, 'can_write' ),
					'args'                => array(
						'scenes' => array( 'type' => 'array', 'required' => true ),
					),
				),
			)
		);
	}

	public static function health() {
		return new WP_REST_Response(
			array(
				'ok'   => true,
				'data' => array(
					'status'    => 'healthy',
					'plugin'    => 'ai-kids-studio-core',
					'version'   => AKS_CORE_VERSION,
					'wp'        => get_bloginfo( 'version' ),
					'time'      => gmdate( 'c' ),
					'ai_configured'          => AKS_Core_AI_Provider::is_configured(),
					'render_worker_configured' => AKS_Core_Render_Manager::is_worker_configured(),
					'svg_converter_configured' => AKS_Core_Svg_Converter::is_configured(),
				),
			)
		);
	}
}

AKS_Core_Rest_Api::init();
