<?php
/**
 * Render job management.
 *
 * WordPress owns render jobs and their status. The actual MP4 rendering
 * happens in a separately hosted Render Worker (Blender + FFmpeg). The
 * worker URL and a shared token are configured in Settings; when the
 * worker is not configured, jobs are stored with status `not_configured`
 * and nothing is ever claimed as rendered.
 *
 * @package ai-kids-studio-core
 */

defined( 'ABSPATH' ) || exit;

class AKS_Core_Render_Manager {

	public const STATUSES = array( 'not_configured', 'queued', 'processing', 'completed', 'failed' );

	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	public static function is_worker_configured(): bool {
		$url = trim( (string) get_option( 'aks_render_worker_url', '' ) );
		return '' !== $url && str_starts_with( $url, 'http' );
	}

	public static function register_routes(): void {
		register_rest_route(
			AKS_CORE_REST_NAMESPACE,
			'/render-jobs',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'list_jobs' ),
					'permission_callback' => array( 'AKS_Core_Rest_Api', 'can_write' ),
					'args'                => array(
						'episode_id' => array( 'type' => 'integer', 'sanitize_callback' => 'absint' ),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'create_job' ),
					'permission_callback' => array( 'AKS_Core_Rest_Api', 'can_write' ),
					'args'                => array(
						'episode_id' => array(
							'type'     => 'integer',
							'required' => true,
							'sanitize_callback' => 'absint',
						),
					),
				),
			)
		);

		register_rest_route(
			AKS_CORE_REST_NAMESPACE,
			'/render-jobs/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'get_job' ),
					'permission_callback' => array( __CLASS__, 'worker_or_user_can' ),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( __CLASS__, 'update_job_status' ),
					// Worker callback: authenticated by the shared token header.
					'permission_callback' => array( __CLASS__, 'worker_or_user_can' ),
					'args'                => self::status_args(),
				),
			)
		);

		// Final MP4 upload from the worker: persisted in the WordPress
		// Media Library so the reference is permanent, not a worker URL.
		register_rest_route(
			AKS_CORE_REST_NAMESPACE,
			'/render-jobs/(?P<id>\d+)/attachment',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'upload_attachment' ),
				'permission_callback' => array( __CLASS__, 'worker_or_user_can' ),
			)
		);
	}

	private static function status_args(): array {
		return array(
			'status'     => array(
				'type'     => 'string',
				'required' => true,
				'enum'     => self::STATUSES,
			),
			'progress'   => array( 'type' => 'integer', 'sanitize_callback' => 'absint', 'default' => 0 ),
			'output_url' => array( 'type' => 'string', 'sanitize_callback' => 'esc_url_raw' ),
			'error'      => array( 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ),
			'duration'   => array( 'type' => 'number', 'sanitize_callback' => 'floatval' ),
		);
	}

	public static function create_job( WP_REST_Request $request ) {
		$episode_id = (int) $request['episode_id'];
		$episode    = get_post( $episode_id );
		if ( ! $episode || AKS_Core_Post_Types::EPISODE !== $episode->post_type ) {
			return new WP_Error( 'aks_not_found', __( 'Episode not found.', 'ai-kids-studio-core' ), array( 'status' => 404 ) );
		}
		$scenes = AKS_Core_Scenes::episode_scenes( $episode_id );
		if ( empty( $scenes ) ) {
			return new WP_Error( 'aks_no_scenes', __( 'The episode has no scenes to render. Plan and save the story first.', 'ai-kids-studio-core' ), array( 'status' => 400 ) );
		}

		$job_id = wp_insert_post(
			array(
				'post_type'   => AKS_Core_Post_Types::RENDER_JOB,
				'post_status' => 'publish',
				'post_title'  => sprintf( 'Render #%d — %s', $episode_id, $episode->post_title ),
			)
		);
		if ( ! $job_id || is_wp_error( $job_id ) ) {
			return new WP_Error( 'aks_job_failed', __( 'Could not create the render job.', 'ai-kids-studio-core' ), array( 'status' => 500 ) );
		}

		update_post_meta( $job_id, 'aks_episode_id', $episode_id );
		update_post_meta( $job_id, 'aks_progress', 0 );
		update_post_meta( $job_id, 'aks_output_url', '' );
		update_post_meta( $job_id, 'aks_error', '' );
		update_post_meta( $job_id, 'aks_created_at', gmdate( 'c' ) );

		if ( ! self::is_worker_configured() ) {
			update_post_meta( $job_id, 'aks_status', 'not_configured' );
			update_post_meta(
				$job_id,
				'aks_error',
				__( 'No render worker is configured. Set the Render Worker URL and token in Settings. Stories can still be created, edited and previewed.', 'ai-kids-studio-core' )
			);
			return new WP_REST_Response(
				array(
					'ok'     => true,
					'data'   => self::serialize_job( $job_id ),
					'message' => __( 'No render worker is configured. The episode stays fully editable and previewable in the browser.', 'ai-kids-studio-core' ),
				),
				201
			);
		}

		// Dispatch to the remote worker.
		$dispatched = self::dispatch_to_worker( $job_id, $episode );
		$status = $dispatched ? 'queued' : 'failed';
		update_post_meta( $job_id, 'aks_status', $status );
		if ( ! $dispatched ) {
			update_post_meta( $job_id, 'aks_error', __( 'The render worker could not be reached. Check its URL and token in Settings.', 'ai-kids-studio-core' ) );
		}
		return new WP_REST_Response( array( 'ok' => true, 'data' => self::serialize_job( $job_id ) ), 201 );
	}

	/** Send the job payload to the Render Worker. */
	private static function dispatch_to_worker( int $job_id, WP_Post $episode ): bool {
		$worker_url = untrailingslashit( (string) get_option( 'aks_render_worker_url' ) );
		$token      = (string) get_option( 'aks_render_worker_token' );
		$scenes     = AKS_Core_Scenes::episode_scenes( $episode->ID );

		// Resolve every asset the worker will need into stable URLs, so the
		// worker never needs read credentials on the WordPress REST API.
		$background_ids = array_unique( array_filter( array_map( 'intval', array_column( $scenes, 'background_id' ) ) ) );
		$backgrounds    = array();
		foreach ( $background_ids as $bid ) {
			$b = AKS_Core_Backgrounds::get_item( $bid );
			if ( ! is_wp_error( $b ) ) {
				$backgrounds[] = array(
					'id'              => $b['id'],
					'name'            => $b['name'],
					'attachment_url'  => $b['attachment_url'],
					'thumbnail_url'   => $b['thumbnail_url'],
					'kind'            => $b['kind'],
				);
			}
		}

		$character_ids = array();
		foreach ( $scenes as $scene ) {
			foreach ( (array) ( $scene['characters'] ?? array() ) as $c ) {
				$character_ids[] = (int) $c['character_id'];
			}
		}
		$characters = array();
		foreach ( array_unique( array_filter( $character_ids ) ) as $cid ) {
			$c = AKS_Core_Characters::get_item( $cid );
			if ( ! is_wp_error( $c ) ) {
				$characters[] = array(
					'id'            => $c['id'],
					'name'          => $c['name'],
					'model_url'     => $c['model_url'],
					'thumbnail_url' => $c['thumbnail_url'],
					'accent_color'  => $c['accent_color'],
				);
			}
		}

		$payload    = array(
			'job_id'     => $job_id,
			'site_url'   => home_url( '/' ),
			'api_base'   => home_url( '/wp-json/' . AKS_CORE_REST_NAMESPACE ),
			'callback'   => home_url( '/wp-json/' . AKS_CORE_REST_NAMESPACE . '/render-jobs/' . $job_id ),
			'episode'    => array(
				'id'    => $episode->ID,
				'title' => $episode->post_title,
			),
			'scenes'     => $scenes,
			'backgrounds' => $backgrounds,
			'characters'  => $characters,
		);

		$response = wp_remote_post(
			$worker_url . '/jobs',
			array(
				'timeout' => 30,
				'headers' => array(
					'Content-Type'   => 'application/json',
					'X-Worker-Token' => $token,
				),
				'body'    => wp_json_encode( $payload ),
			)
		);
		return ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response );
	}

	public static function get_job( WP_REST_Request $request ) {
		$job = get_post( (int) $request['id'] );
		if ( ! $job || AKS_Core_Post_Types::RENDER_JOB !== $job->post_type ) {
			return new WP_Error( 'aks_not_found', __( 'Render job not found.', 'ai-kids-studio-core' ), array( 'status' => 404 ) );
		}
		return new WP_REST_Response( array( 'ok' => true, 'data' => self::serialize_job( $job->ID ) ) );
	}

	public static function list_jobs( WP_REST_Request $request ) {
		$args = array(
			'post_type'      => AKS_Core_Post_Types::RENDER_JOB,
			'post_status'    => 'any',
			'posts_per_page' => 50,
			'orderby'        => 'date',
			'order'          => 'DESC',
		);
		$episode_id = (int) $request->get_param( 'episode_id' );
		if ( $episode_id ) {
			$args['meta_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				array( 'key' => 'aks_episode_id', 'value' => $episode_id ),
			);
		}
		$posts = get_posts( $args );
		$jobs  = array();
		foreach ( $posts as $p ) {
			$jobs[] = self::serialize_job( $p->ID );
		}
		return new WP_REST_Response( array( 'ok' => true, 'data' => $jobs ) );
	}

	/** Status update from the worker (or an admin user). */
	public static function update_job_status( WP_REST_Request $request ) {
		$job = get_post( (int) $request['id'] );
		if ( ! $job || AKS_Core_Post_Types::RENDER_JOB !== $job->post_type ) {
			return new WP_Error( 'aks_not_found', __( 'Render job not found.', 'ai-kids-studio-core' ), array( 'status' => 404 ) );
		}
		$status = (string) $request['status'];
		if ( ! in_array( $status, self::STATUSES, true ) ) {
			return new WP_Error( 'aks_invalid_status', __( 'Invalid render status.', 'ai-kids-studio-core' ), array( 'status' => 400 ) );
		}
		// Only a real worker (or a configured setup) may move out of not_configured.
		if ( 'not_configured' === $status && ! self::is_worker_configured() ) {
			return new WP_Error( 'aks_not_configured', __( 'The render worker is not configured.', 'ai-kids-studio-core' ), array( 'status' => 400 ) );
		}
		update_post_meta( $job->ID, 'aks_status', $status );
		update_post_meta( $job->ID, 'aks_progress', min( 100, (int) $request->get_param( 'progress' ) ) );
		if ( $request->has_param( 'output_url' ) ) {
			update_post_meta( $job->ID, 'aks_output_url', esc_url_raw( (string) $request->get_param( 'output_url' ) ) );
		}
		if ( $request->has_param( 'error' ) ) {
			update_post_meta( $job->ID, 'aks_error', sanitize_text_field( (string) $request->get_param( 'error' ) ) );
		}

		// Persist the final video reference on the episode itself.
		if ( 'completed' === $status ) {
			$episode_id = (int) get_post_meta( $job->ID, 'aks_episode_id', true );
			$attachment_id = (int) get_post_meta( $job->ID, 'aks_attachment_id', true );
			if ( $episode_id ) {
				$attachment = $attachment_id ? get_post( $attachment_id ) : null;
				update_post_meta( $episode_id, 'aks_video_url', (string) get_post_meta( $job->ID, 'aks_output_url', true ) );
				update_post_meta( $episode_id, 'aks_video_attachment_id', $attachment_id );
				update_post_meta( $episode_id, 'aks_video_attachment_size', $attachment ? (int) filesize( get_attached_file( $attachment->ID ) ) : 0 );
				update_post_meta( $episode_id, 'aks_video_duration', (float) $request->get_param( 'duration' ) );
				update_post_meta( $episode_id, 'aks_episode_status', 'ready' );
			}
		}

		return new WP_REST_Response( array( 'ok' => true, 'data' => self::serialize_job( $job->ID ) ) );
	}

	/**
	 * POST /render-jobs/{id}/attachment — binary MP4 body from the worker.
	 *
	 * Stores the file in the WordPress uploads directory and attaches it to
	 * the Media Library so the final video reference is permanent.
	 */
	public static function upload_attachment( WP_REST_Request $request ) {
		$job = get_post( (int) $request['id'] );
		if ( ! $job || AKS_Core_Post_Types::RENDER_JOB !== $job->post_type ) {
			return new WP_Error( 'aks_not_found', __( 'Render job not found.', 'ai-kids-studio-core' ), array( 'status' => 404 ) );
		}

		$body = $request->get_body();
		if ( '' === $body || strlen( $body ) < 1024 ) {
			return new WP_Error( 'aks_empty_upload', __( 'The uploaded video is empty.', 'ai-kids-studio-core' ), array( 'status' => 400 ) );
		}

		$episode_id = (int) get_post_meta( $job->ID, 'aks_episode_id', true );
		$filename   = sprintf( 'aks-episode-%d-job-%d.mp4', $episode_id ?: 0, $job->ID );

		$upload = wp_upload_bits( $filename, null, $body );
		if ( ! empty( $upload['error'] ) ) {
			return new WP_Error( 'aks_upload_failed', (string) $upload['error'], array( 'status' => 500 ) );
		}

		$filetype   = wp_check_filetype( $filename, array( 'mp4' => 'video/mp4' ) );
		$attachment_id = wp_insert_attachment(
			array(
				'post_mime_type' => $filetype['type'],
				'post_title'     => sanitize_text_field( get_the_title( $episode_id ) ?: $filename ),
				'post_status'    => 'inherit',
			),
			$upload['file'],
			$episode_id
		);
		if ( is_wp_error( $attachment_id ) || ! $attachment_id ) {
			return new WP_Error( 'aks_attach_failed', __( 'Could not attach the rendered video.', 'ai-kids-studio-core' ), array( 'status' => 500 ) );
		}
		require_once ABSPATH . 'wp-admin/includes/image.php';
		wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, $upload['file'] ) );

		$url = (string) wp_get_attachment_url( $attachment_id );
		update_post_meta( $job->ID, 'aks_attachment_id', (int) $attachment_id );
		update_post_meta( $job->ID, 'aks_output_url', $url );

		return new WP_REST_Response(
			array(
				'ok'   => true,
				'data' => array(
					'attachment_id' => (int) $attachment_id,
					'url'           => $url,
					'size'          => strlen( $body ),
				),
			),
			201
		);
	}

	/** Worker token auth OR a logged-in authorized user. */
	public static function worker_or_user_can( WP_REST_Request $request ) {
		$token = (string) get_option( 'aks_render_worker_token', '' );
		$header = (string) $request->get_header( 'x_worker_token' );
		if ( '' !== $token && hash_equals( $token, $header ) ) {
			return true;
		}
		return AKS_Core_Rest_Api::can_write( $request );
	}

	public static function serialize_job( int $job_id ): array {
		return array(
			'id'         => $job_id,
			'episode_id' => (int) get_post_meta( $job_id, 'aks_episode_id', true ),
			'status'     => (string) ( get_post_meta( $job_id, 'aks_status', true ) ?: 'not_configured' ),
			'progress'   => (int) get_post_meta( $job_id, 'aks_progress', true ),
			'output_url' => (string) get_post_meta( $job_id, 'aks_output_url', true ),
			'error'      => (string) get_post_meta( $job_id, 'aks_error', true ),
			'attachment_id' => (int) get_post_meta( $job_id, 'aks_attachment_id', true ),
			'created_at' => (string) get_post_meta( $job_id, 'aks_created_at', true ),
		);
	}
}

AKS_Core_Render_Manager::init();
