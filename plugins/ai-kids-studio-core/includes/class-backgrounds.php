<?php
/**
 * Background entity.
 *
 * @package ai-kids-studio-core
 */

defined( 'ABSPATH' ) || exit;

class AKS_Core_Backgrounds extends AKS_Core_Entity_Base {

	public static function post_type(): string {
		return AKS_Core_Post_Types::BACKGROUND;
	}
	public static function rest_path(): string {
		return 'backgrounds';
	}

	public static function field_schema(): array {
		return array(
			'description'    => array( 'meta' => 'description', 'type' => 'textarea', 'default' => '' ),
			'attachment_id'  => array( 'meta' => 'attachment_id', 'type' => 'id', 'default' => 0 ),
			'tags'           => array( 'meta' => 'tags', 'type' => 'array', 'default' => array() ),
			'camera_default' => array(
				'meta'    => 'camera_default',
				'type'    => 'array',
				'default' => array(
					'type'     => 'wide',
					'position' => array( 0, 2.5, 8 ),
					'target'   => array( 0, 1, 0 ),
					'zoom'     => 1,
				),
			),
		);
	}

	protected static function validate_update( int $post_id, WP_REST_Request $request ) {
		return self::validate_create( $post_id, $request );
	}

	protected static function validate_create( int $post_id, WP_REST_Request $request ) {
		$attachment_id = (int) $request->get_param( 'attachment_id' );
		if ( $attachment_id > 0 ) {
			$post = get_post( $attachment_id );
			if ( ! $post || 'attachment' !== $post->post_type ) {
				return new WP_Error( 'aks_invalid_attachment', __( 'attachment_id must reference a Media Library attachment.', 'ai-kids-studio-core' ), array( 'status' => 400 ) );
			}
			$mime = (string) get_post_mime_type( $attachment_id );
			if ( 'image/svg+xml' === $mime && ! AKS_Core_Svg_Converter::is_sanitized_svg( $attachment_id ) ) {
				return new WP_Error( 'aks_invalid_svg', __( 'SVG backgrounds must be created by the studio (converted or uploaded through /assets), so they are guaranteed sanitized.', 'ai-kids-studio-core' ), array( 'status' => 400 ) );
			}
			if ( ! ( str_starts_with( $mime, 'image/' ) || in_array( $mime, array( 'model/gltf-binary', 'model/gltf+json' ), true ) ) ) {
				return new WP_Error( 'aks_invalid_background', __( 'Backgrounds must be image or GLB/glTF attachments.', 'ai-kids-studio-core' ), array( 'status' => 400 ) );
			}
		}
		return null;
	}

	protected static function decorate( array $item, WP_Post $post ): array {
		$attachment_id = (int) ( $item['attachment_id'] ?? 0 );
		$item['attachment_url'] = $attachment_id ? (string) wp_get_attachment_url( $attachment_id ) : '';
		$item['kind'] = '';
		if ( $attachment_id ) {
			$mime = (string) get_post_mime_type( $attachment_id );
			if ( in_array( $mime, array( 'model/gltf-binary', 'model/gltf+json' ), true ) ) {
				$item['kind'] = 'model';
			} elseif ( 'image/svg+xml' === $mime ) {
				$item['kind'] = 'svg'; // sanitized SVG: the stage animates it
			} else {
				$item['kind'] = 'image';
			}
		}
		$item['thumbnail_url'] = $attachment_id ? (string) ( wp_get_attachment_image_url( $attachment_id, 'medium' ) ?: '' ) : '';
		if ( ! $item['thumbnail_url'] && $attachment_id && 'image/svg+xml' === get_post_mime_type( $attachment_id ) ) {
			$item['thumbnail_url'] = $item['attachment_url'];
		}
		return $item;
	}
}
