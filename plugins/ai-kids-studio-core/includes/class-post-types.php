<?php
/**
 * Custom post types for AI Kids Studio.
 *
 * @package ai-kids-studio-core
 */

defined( 'ABSPATH' ) || exit;

class AKS_Core_Post_Types {

	public const CHARACTER = 'aks_character';
	public const BACKGROUND = 'aks_background';
	public const ANIMATION = 'aks_animation';
	public const EPISODE   = 'aks_episode';
	public const SCENE     = 'aks_scene';
	public const RENDER_JOB = 'aks_render_job';

	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'register_post_types' ), 6 );
	}

	public static function register_post_types(): void {
		register_post_type(
			self::CHARACTER,
			array(
				'labels'       => array(
					'name'          => __( 'Characters', 'ai-kids-studio-core' ),
					'singular_name' => __( 'Character', 'ai-kids-studio-core' ),
					'add_new_item'  => __( 'Add New Character', 'ai-kids-studio-core' ),
				),
				'public'              => false,
				'show_ui'             => true,
				'show_in_menu'        => 'edit.php?post_type=' . self::EPISODE,
				'show_in_admin_bar'   => true,
				'show_in_rest'        => false, // Handled by the custom REST controllers.
				'supports'            => array( 'title', 'thumbnail' ),
				'menu_icon'           => 'dashicons-buddicons-buddypress-logo',
				'capability_type'     => 'post',
				'map_meta_cap'        => true,
			)
		);

		register_post_type(
			self::BACKGROUND,
			array(
				'labels'       => array(
					'name'          => __( 'Backgrounds', 'ai-kids-studio-core' ),
					'singular_name' => __( 'Background', 'ai-kids-studio-core' ),
				),
				'public'          => false,
				'show_ui'         => true,
				'show_in_menu'    => 'edit.php?post_type=' . self::EPISODE,
				'supports'        => array( 'title', 'thumbnail' ),
				'map_meta_cap'    => true,
			)
		);

		register_post_type(
			self::ANIMATION,
			array(
				'labels'       => array(
					'name'          => __( 'Animations', 'ai-kids-studio-core' ),
					'singular_name' => __( 'Animation', 'ai-kids-studio-core' ),
				),
				'public'          => false,
				'show_ui'         => true,
				'show_in_menu'    => 'edit.php?post_type=' . self::EPISODE,
				'supports'        => array( 'title' ),
				'map_meta_cap'    => true,
			)
		);

		register_post_type(
			self::EPISODE,
			array(
				'labels'       => array(
					'name'          => __( 'Episodes', 'ai-kids-studio-core' ),
					'singular_name' => __( 'Episode', 'ai-kids-studio-core' ),
				),
				'public'        => false,
				'show_ui'       => true,
				'menu_icon'     => 'dashicons-video-alt3',
				'supports'      => array( 'title', 'editor' ),
				'map_meta_cap'  => true,
			)
		);

		register_post_type(
			self::SCENE,
			array(
				'labels'       => array(
					'name'          => __( 'Scenes', 'ai-kids-studio-core' ),
					'singular_name' => __( 'Scene', 'ai-kids-studio-core' ),
				),
				'public'              => false,
				'show_ui'             => false,
				'supports'            => array( 'title' ),
				'show_in_rest'        => false,
				'map_meta_cap'        => true,
			)
		);

		register_post_type(
			self::RENDER_JOB,
			array(
				'labels'       => array(
					'name'          => __( 'Render Jobs', 'ai-kids-studio-core' ),
					'singular_name' => __( 'Render Job', 'ai-kids-studio-core' ),
				),
				'public'          => false,
				'show_ui'         => false,
				'supports'        => array( 'title' ),
				'map_meta_cap'    => true,
			)
		);
	}
}
