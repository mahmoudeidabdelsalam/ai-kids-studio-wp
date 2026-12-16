<?php
/**
 * Episode entity + story workflow endpoints.
 *
 * @package ai-kids-studio-core
 */

defined( 'ABSPATH' ) || exit;

class AKS_Core_Episodes extends AKS_Core_Entity_Base {

	public static function post_type(): string {
		return AKS_Core_Post_Types::EPISODE;
	}
	public static function rest_path(): string {
		return 'episodes';
	}

	public static function field_schema(): array {
		return array(
			'story_text'    => array( 'meta' => 'story_text', 'type' => 'textarea', 'default' => '' ),
			'character_ids' => array( 'meta' => 'character_ids', 'type' => 'array', 'default' => array() ),
			'background_ids' => array( 'meta' => 'background_ids', 'type' => 'array', 'default' => array() ),
			'planner_source' => array( 'meta' => 'planner_source', 'type' => 'string', 'default' => '' ),
			'planned_at'    => array( 'meta' => 'planned_at', 'type' => 'string', 'default' => '' ),
			'episode_status' => array( 'meta' => 'episode_status', 'type' => 'string', 'default' => 'draft' ),
			'video_url'     => array( 'meta' => 'video_url', 'type' => 'string', 'default' => '', 'read' => true ),
			'video_attachment_id' => array( 'meta' => 'video_attachment_id', 'type' => 'id', 'default' => 0, 'read' => true ),
			'video_attachment_size' => array( 'meta' => 'video_attachment_size', 'type' => 'int', 'default' => 0, 'read' => true ),
			'video_duration' => array( 'meta' => 'video_duration', 'type' => 'float', 'default' => 0.0, 'read' => true ),
		);
	}

	protected static function validate_create( int $post_id, WP_REST_Request $request ) {
		$status = (string) ( $request->get_param( 'episode_status' ) ?: 'draft' );
		if ( ! in_array( $status, array( 'draft', 'planned', 'ready' ), true ) ) {
			return new WP_Error( 'aks_invalid_status', __( 'episode_status must be draft, planned or ready.', 'ai-kids-studio-core' ), array( 'status' => 400 ) );
		}
		return null;
	}

	protected static function decorate( array $item, WP_Post $post ): array {
		$scene_ids = AKS_Core_Scenes::episode_scene_ids( (int) $post->ID );
		$item['scene_count'] = count( $scene_ids );
		$item['total_duration'] = AKS_Core_Scenes::episode_duration( (int) $post->ID );
		$item['characters'] = array();
		foreach ( (array) ( $item['character_ids'] ?? array() ) as $cid ) {
			$c = AKS_Core_Characters::get_item( (int) $cid );
			if ( ! is_wp_error( $c ) ) {
				$item['characters'][] = $c;
			}
		}
		$item['backgrounds'] = array();
		foreach ( (array) ( $item['background_ids'] ?? array() ) as $bid ) {
			$b = AKS_Core_Backgrounds::get_item( (int) $bid );
			if ( ! is_wp_error( $b ) ) {
				$item['backgrounds'][] = $b;
			}
		}
		return $item;
	}

	/**
	 * Story planning endpoint: split the story into scenes.
	 *
	 * POST /episodes/{id}/plan
	 * body: { story_text?, character_ids?, background_ids?, save?: bool }
	 */
	public static function plan_handler( WP_REST_Request $request ) {
		$episode = get_post( (int) $request['id'] );
		if ( ! $episode || AKS_Core_Post_Types::EPISODE !== $episode->post_type ) {
			return new WP_Error( 'aks_not_found', __( 'Episode not found.', 'ai-kids-studio-core' ), array( 'status' => 404 ) );
		}

		$story_text = (string) ( $request->get_param( 'story_text' ) ?: get_post_meta( $episode->ID, 'aks_story_text', true ) );
		$character_ids = (array) ( $request->get_param( 'character_ids' ) ?: get_post_meta( $episode->ID, 'aks_character_ids', true ) );
		$background_ids = (array) ( $request->get_param( 'background_ids' ) ?: get_post_meta( $episode->ID, 'aks_background_ids', true ) );

		$story_text = sanitize_textarea_field( $story_text );
		if ( mb_strlen( trim( $story_text ) ) < 20 ) {
			return new WP_Error( 'aks_story_too_short', __( 'The story text must be at least 20 characters long.', 'ai-kids-studio-core' ), array( 'status' => 400 ) );
		}

		// Validate that every selected id exists.
		foreach ( $character_ids as $cid ) {
			if ( get_post_field( 'post_type', (int) $cid ) !== AKS_Core_Post_Types::CHARACTER ) {
				return new WP_Error( 'aks_invalid_character', sprintf( __( 'Character %d does not exist.', 'ai-kids-studio-core' ), (int) $cid ), array( 'status' => 400 ) );
			}
		}
		foreach ( $background_ids as $bid ) {
			if ( get_post_field( 'post_type', (int) $bid ) !== AKS_Core_Post_Types::BACKGROUND ) {
				return new WP_Error( 'aks_invalid_background', sprintf( __( 'Background %d does not exist.', 'ai-kids-studio-core' ), (int) $bid ), array( 'status' => 400 ) );
			}
		}
		if ( empty( $character_ids ) ) {
			return new WP_Error( 'aks_no_characters', __( 'Select at least one character before planning the story.', 'ai-kids-studio-core' ), array( 'status' => 400 ) );
		}
		if ( empty( $background_ids ) ) {
			return new WP_Error( 'aks_no_backgrounds', __( 'Select at least one background before planning the story.', 'ai-kids-studio-core' ), array( 'status' => 400 ) );
		}

		$plan = AKS_Core_Story_Planner::plan( $story_text, array_map( 'intval', $character_ids ), array_map( 'intval', $background_ids ), (int) $episode->ID );

		$response = array(
			'ok'   => true,
			'data' => array(
				'episode_id' => (int) $episode->ID,
				'source'     => $plan['source'],
				'scenes'     => $plan['scenes'],
				'validation' => $plan['validation'],
			),
		);

		if ( $request->get_param( 'save' ) ) {
			update_post_meta( $episode->ID, 'aks_story_text', $story_text );
			update_post_meta( $episode->ID, 'aks_character_ids', array_map( 'intval', $character_ids ) );
			update_post_meta( $episode->ID, 'aks_background_ids', array_map( 'intval', $background_ids ) );
			update_post_meta( $episode->ID, 'aks_planner_source', $plan['source'] );
			update_post_meta( $episode->ID, 'aks_planned_at', gmdate( 'c' ) );
			update_post_meta( $episode->ID, 'aks_episode_status', 'planned' );
			AKS_Core_Scenes::replace_episode_scenes( (int) $episode->ID, $plan['scenes'] );
			$response['data']['saved'] = true;
		}

		return new WP_REST_Response( $response );
	}

	/** GET /episodes/{id}/scenes */
	public static function get_scenes_handler( WP_REST_Request $request ) {
		$episode = get_post( (int) $request['id'] );
		if ( ! $episode || AKS_Core_Post_Types::EPISODE !== $episode->post_type ) {
			return new WP_Error( 'aks_not_found', __( 'Episode not found.', 'ai-kids-studio-core' ), array( 'status' => 404 ) );
		}
		return new WP_REST_Response(
			array(
				'ok'   => true,
				'data' => array(
					'episode_id' => (int) $episode->ID,
					'scenes'     => AKS_Core_Scenes::episode_scenes( (int) $episode->ID ),
					'validation' => AKS_Core_Scenes::validate_episode_scenes( (int) $episode->ID ),
				),
			)
		);
	}

	/**
	 * POST /episodes/{id}/scenes - replace the full scene list.
	 * body: { scenes: [ ...scene structures ] }
	 */
	public static function put_scenes_handler( WP_REST_Request $request ) {
		$episode = get_post( (int) $request['id'] );
		if ( ! $episode || AKS_Core_Post_Types::EPISODE !== $episode->post_type ) {
			return new WP_Error( 'aks_not_found', __( 'Episode not found.', 'ai-kids-studio-core' ), array( 'status' => 404 ) );
		}
		$scenes = $request->get_param( 'scenes' );
		if ( ! is_array( $scenes ) ) {
			return new WP_Error( 'aks_invalid_scenes', __( 'The scenes field must be an array of scene objects.', 'ai-kids-studio-core' ), array( 'status' => 400 ) );
		}
		if ( count( $scenes ) > 100 ) {
			return new WP_Error( 'aks_too_many_scenes', __( 'An episode may not contain more than 100 scenes.', 'ai-kids-studio-core' ), array( 'status' => 400 ) );
		}
		$clean = AKS_Core_Scenes::sanitize_scenes( $scenes, (int) $episode->ID );
		AKS_Core_Scenes::replace_episode_scenes( (int) $episode->ID, $clean );
		update_post_meta( $episode->ID, 'aks_episode_status', 'planned' );
		return new WP_REST_Response(
			array(
				'ok'   => true,
				'data' => array(
					'episode_id' => (int) $episode->ID,
					'scenes'     => AKS_Core_Scenes::episode_scenes( (int) $episode->ID ),
					'validation' => AKS_Core_Scenes::validate_episode_scenes( (int) $episode->ID ),
				),
			)
		);
	}
}
