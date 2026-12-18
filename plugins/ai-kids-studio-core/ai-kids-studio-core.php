<?php
/**
 * Plugin Name:       AI Kids Studio Core
 * Plugin URI:        https://example.com/ai-kids-studio
 * Description:       Backend for the AI Kids Studio animation app: characters, backgrounds, animations, episodes, scenes, story planning and render jobs.
 * Version:           1.0.0
 * Requires at least: 6.5
 * Requires PHP:      8.0
 * Author:             AI Kids Studio
 * License:            GPL-2.0-or-later
 * Text Domain:        ai-kids-studio-core
 * Domain Path:        /languages
 */

defined( 'ABSPATH' ) || exit;

define( 'AKS_CORE_VERSION', '1.0.0' );
define( 'AKS_CORE_FILE', __FILE__ );
define( 'AKS_CORE_DIR', plugin_dir_path( __FILE__ ) );
define( 'AKS_CORE_URL', plugin_dir_url( __FILE__ ) );
define( 'AKS_CORE_REST_NAMESPACE', 'ai-kids-studio/v1' );

require_once AKS_CORE_DIR . 'includes/class-post-types.php';
require_once AKS_CORE_DIR . 'includes/class-entity-base.php';
require_once AKS_CORE_DIR . 'includes/class-characters.php';
require_once AKS_CORE_DIR . 'includes/class-backgrounds.php';
require_once AKS_CORE_DIR . 'includes/class-animations.php';
require_once AKS_CORE_DIR . 'includes/class-episodes.php';
require_once AKS_CORE_DIR . 'includes/class-scenes.php';
require_once AKS_CORE_DIR . 'includes/class-story-planner.php';
require_once AKS_CORE_DIR . 'includes/class-render-manager.php';
require_once AKS_CORE_DIR . 'includes/class-ai-provider.php';
require_once AKS_CORE_DIR . 'includes/class-svg-converter.php';
require_once AKS_CORE_DIR . 'includes/class-assets.php';
require_once AKS_CORE_DIR . 'includes/class-rest-api.php';
require_once AKS_CORE_DIR . 'includes/class-settings.php';

/**
 * Allow GLB / glTF uploads in the Media Library.
 */
function aks_core_allow_gltf_uploads( array $mimes ): array {
	$mimes['glb']  = 'model/gltf-binary';
	$mimes['gltf'] = 'model/gltf+json';
	return $mimes;
}
add_filter( 'upload_mimes', 'aks_core_allow_gltf_uploads' );

/**
 * Ensure 3D models keep their real mime type even when finfo cannot
 * identify GLB/glTF content (libmagic does not know this format).
 */
function aks_core_gltf_filetype( array $wp_check_filetype_and_ext, string $file = '', string $filename = '', $mimes = null, $real_mime = false ): array {
	$ext = strtolower( (string) pathinfo( (string) $filename, PATHINFO_EXTENSION ) );
	if ( in_array( $ext, array( 'glb', 'gltf' ), true ) ) {
		$wp_check_filetype_and_ext['ext']  = $ext;
		$wp_check_filetype_and_ext['type'] = 'glb' === $ext ? 'model/gltf-binary' : 'model/gltf+json';
	}
	return $wp_check_filetype_and_ext;
}
add_filter( 'wp_check_filetype_and_ext', 'aks_core_gltf_filetype', 10, 5 );

AKS_Core_Post_Types::init();

/**
 * Activation: register post types and flush rewrite rules so REST routes resolve.
 */
function aks_core_activate(): void {
	AKS_Core_Post_Types::register_post_types();
	flush_rewrite_rules();
}
register_activation_hook( __FILE__, 'aks_core_activate' );

/**
 * Deactivation: flush rewrite rules again.
 */
function aks_core_deactivate(): void {
	flush_rewrite_rules();
}
register_deactivation_hook( __FILE__, 'aks_core_deactivate' );
