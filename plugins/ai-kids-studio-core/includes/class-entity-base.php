<?php
/**
 * Generic schema-driven CRUD base for studio entities.
 *
 * @package ai-kids-studio-core
 */

defined( 'ABSPATH' ) || exit;

/**
 * Base class for entities stored as custom post types with prefixed meta.
 *
 * A concrete subclass declares the post type, the REST path and a field
 * schema. Field schema entries:
 *   'meta'   => meta key (prefixed with aks_), stored in post meta.
 *   'type'   => string|int|float|bool|array|hex|id
 *   'rest'   => REST arg definition (sanitize/validate callbacks optional).
 *   'read'   => bool (default true) - expose in responses.
 */
abstract class AKS_Core_Entity_Base {

	abstract public static function post_type(): string;
	abstract public static function rest_path(): string;
	abstract public static function field_schema(): array;

	/** Additional entity-specific response fields. */
	protected static function decorate( array $item, WP_Post $post ): array {
		return $item;
	}

	/** Build REST args for create/update from the schema. */
	public static function rest_args( bool $for_update = false ): array {
		$args = array();
		foreach ( static::field_schema() as $name => $def ) {
			if ( isset( $def['create_only'] ) && $def['create_only'] && $for_update ) {
				continue;
			}
			$arg = array(
				'type'              => $def['type'] === 'int' || $def['type'] === 'id' ? 'integer' : ( in_array( $def['type'], array( 'float', 'hex' ), true ) ? 'number' : ( 'bool' === $def['type'] ? 'boolean' : ( 'array' === $def['type'] ? 'array' : 'string' ) ) ),
				'sanitize_callback' => array( __CLASS__, 'sanitize_' . $def['type'] ),
				'validate_callback' => isset( $def['validate'] ) ? $def['validate'] : null,
			);
			if ( ! empty( $def['required'] ) && ! $for_update ) {
				$arg['required'] = true;
			}
			$args[ $name ] = $arg;
		}
		$args['name'] = array(
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_text_field',
			'required'          => ! $for_update,
		);
		return $args;
	}

	// Sanitizers.
	public static function sanitize_string( $value ) {
		return is_string( $value ) ? sanitize_text_field( $value ) : '';
	}
	public static function sanitize_int( $value ) {
		return (int) $value;
	}
	public static function sanitize_id( $value ) {
		return (int) $value;
	}
	public static function sanitize_float( $value ) {
		return (float) $value;
	}
	public static function sanitize_bool( $value ) {
		return (bool) $value;
	}
	public static function sanitize_hex( $value ) {
		return (bool) preg_match( '/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', (string) $value ) ? (string) $value : '';
	}
	public static function sanitize_array( $value ) {
		if ( is_array( $value ) ) {
			return $value;
		}
		return json_decode( (string) $value, true ) ?: array();
	}
	public static function sanitize_textarea( $value ) {
		return is_string( $value ) ? sanitize_textarea_field( $value ) : '';
	}

	/** Coerce and store one field. */
	protected static function store_field( int $post_id, string $name, $value, array $def ) {
		switch ( $def['type'] ) {
			case 'int':
			case 'id':
				$value = (int) $value;
				break;
			case 'float':
				$value = (float) $value;
				break;
			case 'bool':
				$value = (bool) $value;
				break;
			case 'array':
				$value = self::sanitize_deep( $value );
				break;
			case 'hex':
				$value = self::sanitize_hex( $value );
				break;
			case 'textarea':
				$value = self::sanitize_textarea( $value );
				break;
			default:
				$value = self::sanitize_string( $value );
		}
		update_post_meta( $post_id, 'aks_' . $name, $value );
	}

	/** Recursively sanitize arrays of scalars / assoc arrays. */
	public static function sanitize_deep( $value ) {
		if ( is_array( $value ) ) {
			$out = array();
			foreach ( $value as $k => $v ) {
				$out[ sanitize_key( (string) $k ) === (string) $k ? $k : sanitize_key( $k ) ] = self::sanitize_deep( $v );
			}
			return $out;
		}
		if ( is_numeric( $value ) ) {
			return false !== strstr( (string) $value, '.' ) ? (float) $value : (int) $value;
		}
		return sanitize_text_field( (string) $value );
	}

	public static function get_item( int $id ) {
		$post = get_post( $id );
		if ( ! $post || $post->post_type !== static::post_type() ) {
			return new WP_Error( 'aks_not_found', __( 'Item not found.', 'ai-kids-studio-core' ), array( 'status' => 404 ) );
		}
		return self::serialize( $post );
	}

	public static function serialize( WP_Post $post ): array {
		$item = array(
			'id'         => (int) $post->ID,
			'name'       => $post->post_title,
			'status'     => $post->post_status,
			'created_at' => mysql2date( 'c', $post->post_date_gmt ),
			'updated_at' => mysql2date( 'c', $post->post_modified_gmt ),
		);
		foreach ( static::field_schema() as $name => $def ) {
			if ( isset( $def['read'] ) && ! $def['read'] ) {
				continue;
			}
			$meta    = get_post_meta( $post->ID, 'aks_' . $name, true );
			$default = $def['default'] ?? null;
			if ( '' === $meta || null === $meta ) {
				$item[ $name ] = $default;
			} else {
				$item[ $name ] = $meta;
			}
			if ( 'array' === $def['type'] && ! is_array( $item[ $name ] ) ) {
				$item[ $name ] = array();
			}
		}
		return static::decorate( $item, $post );
	}

	public static function list_items( WP_REST_Request $request ) {
		$query = new WP_Query(
			array(
				'post_type'      => static::post_type(),
				'post_status'    => 'any',
				'posts_per_page' => min( 100, max( 1, (int) $request->get_param( 'per_page' ) ?: 50 ) ),
				'paged'          => max( 1, (int) $request->get_param( 'page' ) ),
				's'              => (string) $request->get_param( 'search' ),
				'orderby'        => 'date',
				'order'          => 'DESC',
				'fields'         => 'ids',
			)
		);
		$items = array();
		foreach ( $query->posts as $id ) {
			$post = get_post( $id );
			if ( $post ) {
				$items[] = self::serialize( $post );
			}
		}
		return new WP_REST_Response(
			array(
				'ok'          => true,
				'data'        => $items,
				'total'       => (int) $query->found_posts,
				'total_pages' => (int) $query->max_num_pages,
			)
		);
	}

	public static function get_handler( WP_REST_Request $request ) {
		$item = self::get_item( (int) $request['id'] );
		if ( is_wp_error( $item ) ) {
			return $item;
		}
		return new WP_REST_Response( array( 'ok' => true, 'data' => $item ) );
	}

	public static function create_handler( WP_REST_Request $request ) {
		$post_id = wp_insert_post(
			array(
				'post_type'   => static::post_type(),
				'post_status' => 'publish',
				'post_title'  => sanitize_text_field( (string) ( $request['name'] ?? '' ) ),
			),
			true
		);
		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}
		$validation = static::validate_create( $post_id, $request );
		if ( is_wp_error( $validation ) ) {
			wp_delete_post( $post_id, true );
			return $validation;
		}
		static::apply_fields( $post_id, $request );
		return new WP_REST_Response( array( 'ok' => true, 'data' => self::get_item( $post_id ) ), 201 );
	}

	public static function update_handler( WP_REST_Request $request ) {
		$post = get_post( (int) $request['id'] );
		if ( ! $post || $post->post_type !== static::post_type() ) {
			return new WP_Error( 'aks_not_found', __( 'Item not found.', 'ai-kids-studio-core' ), array( 'status' => 404 ) );
		}
		$validation = static::validate_update( $post->ID, $request );
		if ( is_wp_error( $validation ) ) {
			return $validation;
		}
		if ( isset( $request['name'] ) ) {
			wp_update_post( array( 'ID' => $post->ID, 'post_title' => sanitize_text_field( (string) $request['name'] ) ) );
		}
		static::apply_fields( $post->ID, $request, true );
		return new WP_REST_Response( array( 'ok' => true, 'data' => self::get_item( $post->ID ) ) );
	}

	public static function delete_handler( WP_REST_Request $request ) {
		$post = get_post( (int) $request['id'] );
		if ( ! $post || $post->post_type !== static::post_type() ) {
			return new WP_Error( 'aks_not_found', __( 'Item not found.', 'ai-kids-studio-core' ), array( 'status' => 404 ) );
		}
		$deleted = wp_delete_post( $post->ID, true );
		return new WP_REST_Response( array( 'ok' => true, 'data' => array( 'deleted' => (bool) $deleted ) ) );
	}

	protected static function apply_fields( int $post_id, WP_REST_Request $request, bool $is_update = false ) {
		foreach ( static::field_schema() as $name => $def ) {
			if ( $is_update && ! $request->has_param( $name ) ) {
				continue;
			}
			if ( ! $request->has_param( $name ) ) {
				if ( isset( $def['default'] ) ) {
					static::store_field( $post_id, $name, $def['default'], $def );
				}
				continue;
			}
			static::store_field( $post_id, $name, $request[ $name ], $def );
		}
	}

	/** Hook for entity-specific create validation (returns WP_Error|null). */
	protected static function validate_create( int $post_id, WP_REST_Request $request ) {
		return null;
	}

	/** Hook for entity-specific update validation (returns WP_Error|null). */
	protected static function validate_update( int $post_id, WP_REST_Request $request ) {
		return null;
	}
}
