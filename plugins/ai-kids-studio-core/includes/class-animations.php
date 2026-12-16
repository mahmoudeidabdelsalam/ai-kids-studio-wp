<?php
/**
 * Animation reference entity.
 *
 * An animation record describes a clip that actually exists inside one or
 * more character GLB files. The planner/validator never invents clips: it
 * only ever references animation records registered here.
 *
 * @package ai-kids-studio-core
 */

defined( 'ABSPATH' ) || exit;

class AKS_Core_Animations extends AKS_Core_Entity_Base {

	public static function post_type(): string {
		return AKS_Core_Post_Types::ANIMATION;
	}
	public static function rest_path(): string {
		return 'animations';
	}

	public static function field_schema(): array {
		return array(
			'animation_id'  => array(
				'meta'     => 'animation_id',
				'type'     => 'string',
				'default'  => '',
				'validate' => static function ( $value ) {
					return is_string( $value ) && (bool) preg_match( '/^[a-z0-9_]{2,64}$/', $value );
				},
			),
			'clip_name'     => array( 'meta' => 'clip_name', 'type' => 'string', 'default' => '' ),
			'duration'      => array( 'meta' => 'duration', 'type' => 'float', 'default' => 2.0 ),
			'category'      => array( 'meta' => 'category', 'type' => 'string', 'default' => 'idle' ),
			'loop'          => array( 'meta' => 'loop', 'type' => 'bool', 'default' => true ),
			'character_ids' => array( 'meta' => 'character_ids', 'type' => 'array', 'default' => array() ),
		);
	}

	protected static function validate_create( int $post_id, WP_REST_Request $request ) {
		$animation_id = (string) $request->get_param( 'animation_id' );
		if ( '' === $animation_id || ! preg_match( '/^[a-z0-9_]{2,64}$/', $animation_id ) ) {
			return new WP_Error( 'aks_invalid_animation_id', __( 'animation_id is required and may only contain lowercase letters, numbers and underscores (2-64 chars).', 'ai-kids-studio-core' ), array( 'status' => 400 ) );
		}
		$existing = get_posts(
			array(
				'post_type'      => self::post_type(),
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => 'aks_animation_id',
				'meta_value'     => $animation_id,
			)
		);
		if ( $existing && (int) $existing[0] !== $post_id ) {
			return new WP_Error( 'aks_duplicate_animation_id', __( 'animation_id already exists.', 'ai-kids-studio-core' ), array( 'status' => 409 ) );
		}
		$character_ids = (array) $request->get_param( 'character_ids' );
		foreach ( $character_ids as $cid ) {
			if ( get_post_field( 'post_type', (int) $cid ) !== AKS_Core_Post_Types::CHARACTER ) {
				return new WP_Error( 'aks_invalid_character', sprintf( __( 'Character %d does not exist.', 'ai-kids-studio-core' ), (int) $cid ), array( 'status' => 400 ) );
			}
		}
		$duration = (float) $request->get_param( 'duration' );
		if ( $duration <= 0 || $duration > 300 ) {
			return new WP_Error( 'aks_invalid_duration', __( 'duration must be between 0 and 300 seconds.', 'ai-kids-studio-core' ), array( 'status' => 400 ) );
		}
		$category = (string) $request->get_param( 'category' );
		$categories = array( 'idle', 'walk', 'run', 'talk', 'gesture', 'emote', 'action', 'custom' );
		if ( ! in_array( $category, $categories, true ) ) {
			return new WP_Error( 'aks_invalid_category', __( 'category must be one of: ' . implode( ', ', $categories ), 'ai-kids-studio-core' ), array( 'status' => 400 ) );
		}
		return null;
	}

	protected static function decorate( array $item, WP_Post $post ): array {
		// Attach the human readable character names.
		$item['characters'] = array();
		foreach ( (array) ( $item['character_ids'] ?? array() ) as $cid ) {
			$title = get_the_title( (int) $cid );
			if ( $title ) {
				$item['characters'][] = array( 'id' => (int) $cid, 'name' => $title );
			}
		}
		$item['is_universal'] = empty( $item['character_ids'] );
		return $item;
	}

	/** Get all animation ids compatible with a character (empty character_ids = universal). */
	public static function ids_for_character( int $character_id ): array {
		$posts = get_posts(
			array(
				'post_type'      => self::post_type(),
				'post_status'    => 'any',
				'posts_per_page' => 200,
			)
		);
		$ids = array();
		foreach ( $posts as $p ) {
			$chars = (array) get_post_meta( $p->ID, 'aks_character_ids', true );
			$aid   = (string) get_post_meta( $p->ID, 'aks_animation_id', true );
			if ( '' === $aid ) {
				continue;
			}
			if ( empty( $chars ) || in_array( (string) $character_id, array_map( 'strval', $chars ), true ) ) {
				$ids[] = $aid;
			}
		}
		return $ids;
	}

	/** Load an animation record by its animation_id. */
	public static function get_by_animation_id( string $animation_id ) {
		$posts = get_posts(
			array(
				'post_type'      => self::post_type(),
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'meta_key'       => 'aks_animation_id',
				'meta_value'     => $animation_id,
			)
		);
		if ( ! $posts ) {
			return null;
		}
		return self::serialize( $posts[0] );
	}

	/** All animation records, serialized. */
	public static function all(): array {
		$posts = get_posts(
			array(
				'post_type'      => self::post_type(),
				'post_status'    => 'any',
				'posts_per_page' => 500,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);
		return array_map( array( __CLASS__, 'serialize' ), $posts );
	}
}
