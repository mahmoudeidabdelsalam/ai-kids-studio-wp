<?php
/**
 * Scene entity, scene sanitizer and scene validator.
 *
 * @package ai-kids-studio-core
 */

defined( 'ABSPATH' ) || exit;

class AKS_Core_Scenes extends AKS_Core_Entity_Base {

	public const CAMERA_TYPES = array( 'wide', 'front', 'close', 'side', 'top', 'custom' );
	public const TRANSITIONS  = array( 'none', 'fade', 'slide', 'zoom' );

	public static function post_type(): string {
		return AKS_Core_Post_Types::SCENE;
	}
	public static function rest_path(): string {
		return 'scenes';
	}

	public static function field_schema(): array {
		return array(
			'episode_id'    => array( 'meta' => 'episode_id', 'type' => 'id', 'default' => 0 ),
			'scene_number'  => array( 'meta' => 'scene_number', 'type' => 'int', 'default' => 1 ),
			'duration'      => array( 'meta' => 'duration', 'type' => 'float', 'default' => 4.0 ),
			'background_id' => array( 'meta' => 'background_id', 'type' => 'id', 'default' => 0 ),
			'description'   => array( 'meta' => 'description', 'type' => 'textarea', 'default' => '' ),
			'characters'    => array( 'meta' => 'characters', 'type' => 'array', 'default' => array() ),
			'dialogue'      => array( 'meta' => 'dialogue', 'type' => 'array', 'default' => array() ),
			'narration'     => array( 'meta' => 'narration', 'type' => 'array', 'default' => array() ),
			'camera'        => array( 'meta' => 'camera', 'type' => 'array', 'default' => array() ),
			'transition'    => array( 'meta' => 'transition', 'type' => 'string', 'default' => 'fade' ),
			'sfx'           => array( 'meta' => 'sfx', 'type' => 'array', 'default' => array() ),
			'assets'        => array( 'meta' => 'assets', 'type' => 'array', 'default' => array() ),
		);
	}

	protected static function decorate( array $item, WP_Post $post ): array {
		$camera = (array) ( $item['camera'] ?? array() ) + array(
			'type'     => 'wide',
			'position' => array( 0, 2.5, 8 ),
			'target'   => array( 0, 1, 0 ),
			'zoom'     => 1,
		);
		$item['camera'] = $camera;
		return $item;
	}

	/** Scenes cannot be created one by one; use the episode scenes endpoint. */
	public static function create_handler( WP_REST_Request $request ) {
		return new WP_Error( 'aks_use_episode_scenes', __( 'Create scenes via POST /episodes/{id}/scenes.', 'ai-kids-studio-core' ), array( 'status' => 405 ) );
	}

	/** List scenes, optionally filtered by episode_id. */
	public static function list_items( WP_REST_Request $request ) {
		$episode_id = (int) $request->get_param( 'episode_id' );
		if ( $episode_id ) {
			$episode = get_post( $episode_id );
			if ( ! $episode || AKS_Core_Post_Types::EPISODE !== $episode->post_type ) {
				return new WP_Error( 'aks_not_found', __( 'Episode not found.', 'ai-kids-studio-core' ), array( 'status' => 404 ) );
			}
			return new WP_REST_Response(
				array(
					'ok'   => true,
					'data' => array(
						'episode_id' => $episode_id,
						'scenes'     => self::episode_scenes( $episode_id ),
						'validation' => self::validate_episode_scenes( $episode_id ),
					),
				)
			);
		}
		return parent::list_items( $request );
	}

	/** Shared query args for an episode's ordered scenes. */
	private static function scene_query_args( int $episode_id, string $fields ): array {
		return array(
			'post_type'      => self::post_type(),
			'post_status'    => 'any',
			'posts_per_page' => 200,
			'fields'         => $fields,
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'episode_clause' => array(
					'key'   => 'aks_episode_id',
					'value' => $episode_id,
				),
			),
			'meta_key'       => 'aks_scene_number', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'orderby'        => 'meta_value_num',
			'order'          => 'ASC',
		);
	}

	/** Scene ids belonging to an episode, ordered. */
	public static function episode_scene_ids( int $episode_id ): array {
		return get_posts( self::scene_query_args( $episode_id, 'ids' ) );
	}

	public static function episode_scenes( int $episode_id ): array {
		$ids = get_posts( self::scene_query_args( $episode_id, 'ids' ) );
		$scenes = array();
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( $post ) {
				$scenes[] = self::serialize( $post );
			}
		}
		return $scenes;
	}

	public static function episode_duration( int $episode_id ): float {
		$total = 0.0;
		foreach ( self::episode_scenes( $episode_id ) as $scene ) {
			$total += (float) ( $scene['duration'] ?? 0 );
		}
		return round( $total, 2 );
	}

	/** Replace all scenes of an episode with a sanitized scene list. */
	public static function replace_episode_scenes( int $episode_id, array $scenes ): void {
		foreach ( self::episode_scene_ids( $episode_id ) as $old_id ) {
			wp_delete_post( (int) $old_id, true );
		}
		foreach ( self::sanitize_scenes( $scenes, $episode_id ) as $i => $scene ) {
			$scene_id = wp_insert_post(
				array(
					'post_type'   => self::post_type(),
					'post_status' => 'publish',
					'post_title'  => $scene['title'] ?: sprintf( 'Scene %d', $i + 1 ),
				)
			);
			if ( ! $scene_id || is_wp_error( $scene_id ) ) {
				continue;
			}
			update_post_meta( $scene_id, 'aks_episode_id', $episode_id );
			update_post_meta( $scene_id, 'aks_scene_number', (int) $scene['scene_number'] );
			update_post_meta( $scene_id, 'aks_duration', (float) $scene['duration'] );
			update_post_meta( $scene_id, 'aks_background_id', (int) $scene['background_id'] );
			update_post_meta( $scene_id, 'aks_description', (string) ( $scene['description'] ?? '' ) );
			update_post_meta( $scene_id, 'aks_characters', $scene['characters'] );
			update_post_meta( $scene_id, 'aks_dialogue', $scene['dialogue'] );
			update_post_meta( $scene_id, 'aks_narration', $scene['narration'] );
			update_post_meta( $scene_id, 'aks_camera', $scene['camera'] );
			update_post_meta( $scene_id, 'aks_transition', $scene['transition'] );
			update_post_meta( $scene_id, 'aks_sfx', $scene['sfx'] );
			update_post_meta( $scene_id, 'aks_assets', $scene['assets'] );
		}
	}

	/**
	 * Sanitize a list of raw scene structures into the canonical shape.
	 * Drops references to unknown characters / animations and clamps values.
	 */
	public static function sanitize_scenes( array $scenes, int $episode_id ): array {
		$clean   = array();
		$number  = 1;
		$camera_defaults = array( 'type' => 'wide', 'position' => array( 0, 2.5, 8 ), 'target' => array( 0, 1, 0 ), 'zoom' => 1 );

		foreach ( $scenes as $scene ) {
			if ( ! is_array( $scene ) ) {
				continue;
			}
			$out = array(
				'scene_number'  => max( 1, (int) ( $scene['scene_number'] ?? $number ) ),
				'title'         => sanitize_text_field( (string) ( $scene['title'] ?? sprintf( 'Scene %d', $number ) ) ),
				'duration'      => 4.0,
				'background_id' => 0,
				'description'   => '',
				'characters'    => array(),
				'dialogue'      => array(),
				'narration'     => array(),
				'camera'        => $camera_defaults,
				'transition'    => 'fade',
				'sfx'           => array(),
				'assets'        => array(),
			);
			$out['duration'] = min( 60.0, max( 0.5, (float) ( $scene['duration'] ?? 4.0 ) ) );
			$out['description'] = mb_substr( sanitize_textarea_field( (string) ( $scene['description'] ?? '' ) ), 0, 1000 );

			$bg = (int) ( $scene['background_id'] ?? 0 );
			if ( $bg && get_post_field( 'post_type', $bg ) === AKS_Core_Post_Types::BACKGROUND ) {
				$out['background_id'] = $bg;
			}

			// Characters: keep only valid ones with a known animation.
			if ( ! empty( $scene['characters'] ) && is_array( $scene['characters'] ) ) {
				foreach ( $scene['characters'] as $c ) {
					if ( ! is_array( $c ) ) {
						continue;
					}
					$cid = (int) ( $c['character_id'] ?? ( $c['id'] ?? 0 ) );
					if ( ! $cid || get_post_field( 'post_type', $cid ) !== AKS_Core_Post_Types::CHARACTER ) {
						continue;
					}
					$animation_id = (string) ( $c['animation_id'] ?? 'idle' );
					$record = AKS_Core_Animations::get_by_animation_id( $animation_id );
					$compatible = AKS_Core_Animations::ids_for_character( $cid );
					if ( ! in_array( $animation_id, $compatible, true ) ) {
						$animation_id = $compatible ? $compatible[0] : '';
					}
					$position = array( 0, 0, 0 );
					if ( isset( $c['position'] ) && is_array( $c['position'] ) && 3 === count( $c['position'] ) ) {
						$position = array_map( 'floatval', array_values( $c['position'] ) );
					}
					$scale = isset( $c['scale'] ) ? min( 5.0, max( 0.1, (float) $c['scale'] ) ) : 1.0;
					$out['characters'][] = array(
						'character_id' => $cid,
						'name'         => get_the_title( $cid ),
						'animation_id' => $animation_id,
						'animation_name' => $record ? $record['name'] : '',
						'position'     => $position,
						'scale'        => $scale,
					);
				}
			}

			// Dialogue.
			if ( ! empty( $scene['dialogue'] ) && is_array( $scene['dialogue'] ) ) {
				foreach ( $scene['dialogue'] as $d ) {
					if ( ! is_array( $d ) ) {
						continue;
					}
					$text = sanitize_textarea_field( (string) ( $d['text'] ?? '' ) );
					if ( '' === $text ) {
						continue;
					}
					$out['dialogue'][] = array(
						'character_id' => (int) ( $d['character_id'] ?? 0 ),
						'text'         => mb_substr( $text, 0, 500 ),
					);
				}
			}

			// Narration (array of strings, or a single string).
			$narration_in = $scene['narration'] ?? array();
			if ( is_string( $narration_in ) ) {
				$narration_in = array( $narration_in );
			}
			foreach ( (array) $narration_in as $n ) {
				$n = mb_substr( sanitize_textarea_field( (string) $n ), 0, 1000 );
				if ( '' !== trim( $n ) ) {
					$out['narration'][] = $n;
				}
			}

			// Camera.
			if ( ! empty( $scene['camera'] ) && is_array( $scene['camera'] ) ) {
				$cam = $scene['camera'];
				$type = in_array( (string) ( $cam['type'] ?? '' ), self::CAMERA_TYPES, true ) ? (string) $cam['type'] : 'wide';
				$pos = ( isset( $cam['position'] ) && is_array( $cam['position'] ) && 3 === count( $cam['position'] ) ) ? array_map( 'floatval', array_values( $cam['position'] ) ) : $camera_defaults['position'];
				$tgt = ( isset( $cam['target'] ) && is_array( $cam['target'] ) && 3 === count( $cam['target'] ) ) ? array_map( 'floatval', array_values( $cam['target'] ) ) : $camera_defaults['target'];
				$out['camera'] = array(
					'type'     => $type,
					'position' => $pos,
					'target'   => $tgt,
					'zoom'     => min( 4.0, max( 0.25, (float) ( $cam['zoom'] ?? 1 ) ) ),
				);
			}

			// Transition + SFX.
			$out['transition'] = in_array( (string) ( $scene['transition'] ?? '' ), self::TRANSITIONS, true ) ? (string) ( $scene['transition'] ) : 'fade';
			foreach ( (array) ( $scene['sfx'] ?? array() ) as $sfx ) {
				$s = sanitize_text_field( (string) ( is_array( $sfx ) ? ( $sfx['name'] ?? '' ) : $sfx ) );
				if ( '' !== $s ) {
					$out['sfx'][] = mb_substr( $s, 0, 60 );
				}
			}

			// Required assets.
			foreach ( (array) ( $scene['assets'] ?? array() ) as $asset ) {
				$a = sanitize_text_field( (string) ( is_array( $asset ) ? ( $asset['name'] ?? '' ) : $asset ) );
				if ( '' !== $a ) {
					$out['assets'][] = mb_substr( $a, 0, 100 );
				}
			}

			$clean[] = $out;
			$number++;
		}
		return $clean;
	}

	/**
	 * Scene Validator: verify that every scene uses real characters, real
	 * backgrounds and animations compatible with the chosen characters.
	 */
	public static function validate_episode_scenes( int $episode_id ): array {
		$issues = array();
		foreach ( self::episode_scenes( $episode_id ) as $scene ) {
			$number = (int) $scene['scene_number'];
			$bg = (int) $scene['background_id'];
			if ( ! $bg || get_post_field( 'post_type', $bg ) !== AKS_Core_Post_Types::BACKGROUND ) {
				$issues[] = array( 'scene' => $number, 'level' => 'error', 'code' => 'missing_background', 'message' => sprintf( __( 'Scene %d has no valid background.', 'ai-kids-studio-core' ), $number ) );
			}
			foreach ( (array) ( $scene['characters'] ?? array() ) as $c ) {
				$cid = (int) $c['character_id'];
				if ( ! $cid || get_post_field( 'post_type', $cid ) !== AKS_Core_Post_Types::CHARACTER ) {
					$issues[] = array( 'scene' => $number, 'level' => 'error', 'code' => 'unknown_character', 'message' => sprintf( __( 'Scene %d references an unknown character.', 'ai-kids-studio-core' ), $number ) );
					continue;
				}
				$animation_id = (string) ( $c['animation_id'] ?? '' );
				if ( '' === $animation_id ) {
					$issues[] = array( 'scene' => $number, 'level' => 'warning', 'code' => 'no_animation', 'message' => sprintf( __( 'Scene %d: character "%s" has no animation assigned.', 'ai-kids-studio-core' ), $number, get_the_title( $cid ) ) );
					continue;
				}
				$compatible = AKS_Core_Animations::ids_for_character( $cid );
				if ( ! in_array( $animation_id, $compatible, true ) ) {
					$issues[] = array( 'scene' => $number, 'level' => 'error', 'code' => 'incompatible_animation', 'message' => sprintf( __( 'Scene %d: animation "%s" is not compatible with character "%s".', 'ai-kids-studio-core' ), $number, $animation_id, get_the_title( $cid ) ) );
				}
			}
			if ( (float) ( $scene['duration'] ?? 0 ) <= 0 ) {
				$issues[] = array( 'scene' => $number, 'level' => 'error', 'code' => 'invalid_duration', 'message' => sprintf( __( 'Scene %d has an invalid duration.', 'ai-kids-studio-core' ), $number ) );
			}
		}
		return $issues;
	}
}
