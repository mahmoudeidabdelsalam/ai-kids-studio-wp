<?php
/**
 * Asset upload endpoint: POST /assets (multipart, field "file").
 *
 * Gives the Next.js app a single, validated way to put character models
 * (GLB/glTF), images and SVGs into the Media Library without exposing
 * WordPress credentials to the browser. SVG uploads are never stored raw:
 * they pass through the same sanitizer as converted SVGs.
 *
 * @package ai-kids-studio-core
 */

defined( 'ABSPATH' ) || exit;

class AKS_Core_Assets {

	private const MAX_BYTES = 52428800; // 50 MB.

	private const ALLOWED = array(
		'glb'  => 'model/gltf-binary',
		'gltf' => 'model/gltf+json',
		'png'  => 'image/png',
		'jpg'  => 'image/jpeg',
		'jpeg' => 'image/jpeg',
		'webp' => 'image/webp',
		'gif'  => 'image/gif',
		'svg'  => 'image/svg+xml',
	);

	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	public static function register_routes(): void {
		register_rest_route(
			AKS_CORE_REST_NAMESPACE,
			'/assets',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'upload_handler' ),
				'permission_callback' => static function () {
					$ok = AKS_Core_Rest_Api::can_write();
					if ( true !== $ok ) {
						return $ok;
					}
					return current_user_can( 'upload_files' )
						? true
						: new WP_Error( 'aks_forbidden', __( 'You are not allowed to upload files.', 'ai-kids-studio-core' ), array( 'status' => 403 ) );
				},
			)
		);
	}

	public static function upload_handler( WP_REST_Request $request ) {
		$files = $request->get_file_params();
		$file  = $files['file'] ?? null;
		if ( ! is_array( $file ) || ! isset( $file['tmp_name'], $file['name'], $file['error'] ) || UPLOAD_ERR_OK !== (int) $file['error'] ) {
			return new WP_Error( 'aks_no_file', __( 'Send the file as multipart form data in the "file" field.', 'ai-kids-studio-core' ), array( 'status' => 400 ) );
		}
		if ( (int) $file['size'] > self::MAX_BYTES ) {
			return new WP_Error( 'aks_file_too_large', __( 'The file is larger than 50 MB.', 'ai-kids-studio-core' ), array( 'status' => 413 ) );
		}
		$ext = strtolower( (string) pathinfo( (string) $file['name'], PATHINFO_EXTENSION ) );
		if ( ! isset( self::ALLOWED[ $ext ] ) ) {
			return new WP_Error( 'aks_file_type', __( 'Allowed types: glb, gltf, png, jpg, webp, gif, svg.', 'ai-kids-studio-core' ), array( 'status' => 415 ) );
		}

		$check = self::validate_content( (string) $file['tmp_name'], $ext );
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		if ( 'svg' === $ext ) {
			return self::handle_svg( (string) $file['tmp_name'], (string) $file['name'] );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';

		$mime_filter = static function ( array $mimes ): array {
			return array_merge( $mimes, array_diff_key( self::ALLOWED, array( 'svg' => 1 ) ) );
		};
		add_filter( 'upload_mimes', $mime_filter );
		$moved = wp_handle_upload( $file, array( 'test_form' => false, 'mimes' => array_diff_key( self::ALLOWED, array( 'svg' => 1 ) ) ) );
		remove_filter( 'upload_mimes', $mime_filter );

		if ( ! is_array( $moved ) || ! empty( $moved['error'] ) ) {
			return new WP_Error( 'aks_upload_failed', is_array( $moved ) ? (string) $moved['error'] : __( 'Upload failed.', 'ai-kids-studio-core' ), array( 'status' => 400 ) );
		}
		$id = wp_insert_attachment(
			array(
				'post_mime_type' => self::ALLOWED[ $ext ],
				'post_title'     => sanitize_text_field( pathinfo( (string) $file['name'], PATHINFO_FILENAME ) ),
				'post_content'   => '',
				'post_status'    => 'inherit',
			),
			$moved['file']
		);
		if ( is_wp_error( $id ) || ! $id ) {
			return is_wp_error( $id ) ? $id : new WP_Error( 'aks_upload_failed', __( 'Could not create the attachment.', 'ai-kids-studio-core' ) );
		}
		if ( str_starts_with( self::ALLOWED[ $ext ], 'image/' ) ) {
			wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $moved['file'] ) );
		}
		return self::response( (int) $id, 201 );
	}

	/** Content sniffing — never trust the extension alone. */
	private static function validate_content( string $path, string $ext ) {
		if ( in_array( $ext, array( 'png', 'jpg', 'jpeg', 'webp', 'gif' ), true ) ) {
			$info = @getimagesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( ! $info ) {
				return new WP_Error( 'aks_file_invalid', __( 'The file is not a valid image.', 'ai-kids-studio-core' ), array( 'status' => 400 ) );
			}
		} elseif ( 'glb' === $ext ) {
			$head = (string) file_get_contents( $path, false, null, 0, 4 ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			if ( 'glTF' !== $head ) {
				return new WP_Error( 'aks_file_invalid', __( 'The file is not a valid GLB (missing "glTF" header).', 'ai-kids-studio-core' ), array( 'status' => 400 ) );
			}
		} elseif ( 'gltf' === $ext ) {
			$json = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			if ( ! is_array( $json ) || ! isset( $json['asset']['version'] ) ) {
				return new WP_Error( 'aks_file_invalid', __( 'The file is not a valid glTF document.', 'ai-kids-studio-core' ), array( 'status' => 400 ) );
			}
		}
		return true;
	}

	private static function handle_svg( string $tmp, string $original_name ) {
		$raw   = (string) file_get_contents( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$clean = AKS_Core_Svg_Converter::sanitize_svg( $raw );
		if ( is_wp_error( $clean ) ) {
			$clean->add_data( array( 'status' => 400 ) );
			return $clean;
		}
		$stored = AKS_Core_Svg_Converter::store_svg( $clean['svg'], sanitize_title( pathinfo( $original_name, PATHINFO_FILENAME ) ) );
		if ( is_wp_error( $stored ) ) {
			return $stored;
		}
		return self::response( $stored['id'], 201 );
	}

	private static function response( int $id, int $status ) {
		$mime = (string) get_post_mime_type( $id );
		$kind = str_starts_with( $mime, 'model/' ) ? 'model' : ( 'image/svg+xml' === $mime ? 'svg' : 'image' );
		return new WP_REST_Response(
			array(
				'ok'   => true,
				'data' => array(
					'id'            => $id,
					'url'           => (string) wp_get_attachment_url( $id ),
					'mime'          => $mime,
					'kind'          => $kind,
					'thumbnail_url' => 'svg' === $kind ? (string) wp_get_attachment_url( $id ) : (string) ( wp_get_attachment_image_url( $id, 'medium' ) ?: '' ),
				),
			),
			$status
		);
	}
}

AKS_Core_Assets::init();
