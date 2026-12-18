<?php
/**
 * Character entity.
 *
 * @package ai-kids-studio-core
 */

defined( 'ABSPATH' ) || exit;

class AKS_Core_Characters extends AKS_Core_Entity_Base {

	public static function post_type(): string {
		return AKS_Core_Post_Types::CHARACTER;
	}
	public static function rest_path(): string {
		return 'characters';
	}

	public static function field_schema(): array {
		return array(
			'description'        => array( 'meta' => 'description', 'type' => 'textarea', 'default' => '' ),
			'model_attachment_id' => array( 'meta' => 'model_attachment_id', 'type' => 'id', 'default' => 0 ),
			'svg_attachment_id'  => array( 'meta' => 'svg_attachment_id', 'type' => 'id', 'default' => 0 ),
			'accent_color'       => array( 'meta' => 'accent_color', 'type' => 'hex', 'default' => '#6C5CE7' ),
			'tags'               => array( 'meta' => 'tags', 'type' => 'array', 'default' => array() ),
		);
	}

	protected static function validate_create( int $post_id, WP_REST_Request $request ) {
		return self::validate_attachments( $request );
	}

	protected static function validate_update( int $post_id, WP_REST_Request $request ) {
		return self::validate_attachments( $request );
	}

	private static function validate_attachments( WP_REST_Request $request ) {
		$attachment_id = (int) $request->get_param( 'model_attachment_id' );
		if ( $attachment_id > 0 ) {
			$check = self::check_model_attachment( $attachment_id );
			if ( is_wp_error( $check ) ) {
				return $check;
			}
		}
		$svg_id = (int) $request->get_param( 'svg_attachment_id' );
		if ( $svg_id > 0 && ! AKS_Core_Svg_Converter::is_sanitized_svg( $svg_id ) ) {
			return new WP_Error( 'aks_invalid_svg', __( 'svg_attachment_id must be an SVG created by the studio (converted or uploaded through /assets), so it is guaranteed sanitized.', 'ai-kids-studio-core' ), array( 'status' => 400 ) );
		}
		return null;
	}

	/**
	 * A character model must be a GLB/glTF attachment (or an image placeholder).
	 */
	public static function check_model_attachment( int $attachment_id ) {
		$post = get_post( $attachment_id );
		if ( ! $post || 'attachment' !== $post->post_type ) {
			return new WP_Error( 'aks_invalid_attachment', __( 'model_attachment_id must reference a Media Library attachment.', 'ai-kids-studio-core' ), array( 'status' => 400 ) );
		}
		$mime = (string) get_post_mime_type( $attachment_id );
		$url  = (string) wp_get_attachment_url( $attachment_id );
		$ext  = strtolower( (string) pathinfo( $url, PATHINFO_EXTENSION ) );
		$ok   = in_array( $mime, array( 'model/gltf-binary', 'model/gltf+json' ), true ) || in_array( $ext, array( 'glb', 'gltf' ), true ) || str_starts_with( $mime, 'image/' );
		if ( ! $ok ) {
			return new WP_Error( 'aks_invalid_model', __( 'Character models must be GLB/glTF attachments (or an image placeholder).', 'ai-kids-studio-core' ), array( 'status' => 400 ) );
		}
		return true;
	}

	protected static function decorate( array $item, WP_Post $post ): array {
		$attachment_id = (int) ( $item['model_attachment_id'] ?? 0 );
		$item['model_url'] = $attachment_id ? (string) wp_get_attachment_url( $attachment_id ) : '';
		$item['thumbnail_url'] = get_the_post_thumbnail_url( $post, 'medium' ) ?: '';
		if ( ! $item['thumbnail_url'] && $attachment_id ) {
			$thumb = wp_get_attachment_image_url( $attachment_id, 'medium' );
			if ( $thumb ) {
				$item['thumbnail_url'] = (string) $thumb;
			}
		}
		$svg_id            = (int) ( $item['svg_attachment_id'] ?? 0 );
		$item['svg_url']   = $svg_id ? (string) wp_get_attachment_url( $svg_id ) : '';
		$model_mime        = $attachment_id ? (string) get_post_mime_type( $attachment_id ) : '';
		// 2d = sanitized SVG puppet, 3d = GLB/glTF, image = a still picture, none = nothing uploaded yet.
		if ( $svg_id ) {
			$item['render_mode'] = '2d';
		} elseif ( str_starts_with( $model_mime, 'model/' ) ) {
			$item['render_mode'] = '3d';
		} elseif ( $attachment_id ) {
			$item['render_mode'] = 'image';
		} else {
			$item['render_mode'] = 'none';
		}
		if ( ! $item['thumbnail_url'] && $svg_id ) {
			$item['thumbnail_url'] = $item['svg_url'];
		}
		$item['model_mime'] = $model_mime;
		$item['animations'] = AKS_Core_Animations::ids_for_character( (int) $post->ID );
		return $item;
	}
}
