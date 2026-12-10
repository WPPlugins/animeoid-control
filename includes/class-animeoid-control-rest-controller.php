<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Animeoid_Control_REST_Controller {
	private const NAMESPACE = 'animeoid-control/v1';
	private const MAX_IMAGE_BYTES = 10485760;
	private const MAX_BASE64_IMAGE_BYTES = 1048576;
	private const MEDIA_CHUNK_BYTES = 196608;
	private const MEDIA_UPLOAD_TTL = 1800;
	private const MAX_ACTIVE_MEDIA_UPLOADS = 5;

	private Animeoid_Control_Auth $auth;
	private Animeoid_Control_Audit_Log $audit;

	public function __construct( Animeoid_Control_Auth $auth, Animeoid_Control_Audit_Log $audit ) {
		$this->auth  = $auth;
		$this->audit = $audit;
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/status',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'status' ),
				'permission_callback' => array( $this->auth, 'permission_read' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/site-summary',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'site_summary' ),
				'permission_callback' => array( $this->auth, 'permission_read' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/posts',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_posts' ),
					'permission_callback' => array( $this->auth, 'permission_read' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_post' ),
					'permission_callback' => array( $this->auth, 'permission_write' ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/posts/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_post' ),
					'permission_callback' => array( $this->auth, 'permission_read' ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_post' ),
					'permission_callback' => array( $this->auth, 'permission_write' ),
				),
			)
		);


		register_rest_route(
			self::NAMESPACE,
			'/posts/(?P<id>\d+)/patch',
			array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => array( $this, 'patch_post_content' ),
				'permission_callback' => array( $this->auth, 'permission_write' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/posts/(?P<id>\d+)/revisions',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_revisions' ),
				'permission_callback' => array( $this->auth, 'permission_read' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/posts/(?P<id>\d+)/revisions/(?P<revision_id>\d+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_revision' ),
				'permission_callback' => array( $this->auth, 'permission_read' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/posts/(?P<id>\d+)/revisions/(?P<revision_id>\d+)/restore',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'restore_revision' ),
				'permission_callback' => array( $this->auth, 'permission_write' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/posts/(?P<id>\d+)/delete',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'delete_post' ),
				'permission_callback' => array( $this->auth, 'permission_write' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/posts/(?P<id>\d+)/seo',
			array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => array( $this, 'update_post_seo' ),
				'permission_callback' => array( $this->auth, 'permission_write' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/media',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_media' ),
				'permission_callback' => array( $this->auth, 'permission_media' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/media/from-url',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'upload_media_from_url' ),
				'permission_callback' => array( $this->auth, 'permission_write' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/media/from-base64',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'upload_media_from_base64' ),
				'permission_callback' => array( $this->auth, 'permission_write' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/media/uploads',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'begin_media_upload' ),
				'permission_callback' => array( $this->auth, 'permission_write' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/media/uploads/(?P<upload_id>[a-f0-9]{32})/chunks',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'upload_media_chunk' ),
				'permission_callback' => array( $this->auth, 'permission_write' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/media/uploads/(?P<upload_id>[a-f0-9]{32})/complete',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'complete_media_upload' ),
				'permission_callback' => array( $this->auth, 'permission_write' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/media/uploads/(?P<upload_id>[a-f0-9]{32})',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'cancel_media_upload' ),
				'permission_callback' => array( $this->auth, 'permission_write' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/media/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => array( $this, 'update_media' ),
				'permission_callback' => array( $this->auth, 'permission_write' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/navigation',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_navigation' ),
				'permission_callback' => array( $this->auth, 'permission_read' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/navigation/(?P<id>\d+)/items',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'add_navigation_item' ),
				'permission_callback' => array( $this->auth, 'permission_admin' ),
			)
		);


		register_rest_route(
			self::NAMESPACE,
			'/navigation/create',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create_navigation' ),
				'permission_callback' => array( $this->auth, 'permission_admin' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/navigation/(?P<kind>classic|block)/(?P<id>\d+)/replace',
			array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => array( $this, 'replace_navigation' ),
				'permission_callback' => array( $this->auth, 'permission_admin' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/navigation/(?P<kind>classic|block)/(?P<id>\d+)/delete',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'delete_navigation' ),
				'permission_callback' => array( $this->auth, 'permission_admin' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/cache/clear',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'clear_cache' ),
				'permission_callback' => array( $this->auth, 'permission_admin' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/audit-log',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'audit_log' ),
				'permission_callback' => array( $this->auth, 'permission_admin' ),
			)
		);
	}

	public function status(): WP_REST_Response {
		return rest_ensure_response(
			array(
				'ok'             => true,
				'plugin'         => 'Animeoid Control',
				'plugin_version' => ANIMEOID_CONTROL_VERSION,
				'site_id' => Animeoid_Control_Operation_Journal::site_id(),
				'operation_key' => time() . '.' . bin2hex( random_bytes( 16 ) ),
				'catalog_sha256' => hash( 'sha256', (string) file_get_contents( ANIMEOID_CONTROL_DIR . 'includes/mcp-tools.json' ) ),
				'site_name'      => get_bloginfo( 'name' ),
				'site_url'       => home_url( '/' ),
				'wordpress'      => get_bloginfo( 'version' ),
				'timezone'       => wp_timezone_string(),
				'server_time'    => current_time( DATE_ATOM ),
			)
		);
	}

	public function site_summary(): WP_REST_Response {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$theme   = wp_get_theme();
		$plugins = array();
		$installed = get_plugins();
		foreach ( get_option( 'active_plugins', array() ) as $plugin_file ) {
			$data      = $installed[ $plugin_file ] ?? array();
			$plugins[] = array(
				'name'    => $data['Name'] ?? $plugin_file,
				'version' => $data['Version'] ?? '',
				'file'    => $plugin_file,
			);
		}

		$counts = wp_count_posts( 'post' );

		return rest_ensure_response(
			array(
				'site_name' => get_bloginfo( 'name' ),
				'site_url'  => home_url( '/' ),
				'theme'     => array(
					'name'    => $theme->get( 'Name' ),
					'slug'    => $theme->get_stylesheet(),
					'version' => $theme->get( 'Version' ),
				),
				'plugins'   => $plugins,
				'post_counts' => array(
					'publish' => (int) ( $counts->publish ?? 0 ),
					'draft'   => (int) ( $counts->draft ?? 0 ),
					'pending' => (int) ( $counts->pending ?? 0 ),
				),
				'features' => array(
					'rank_math'      => defined( 'RANK_MATH_VERSION' ),
					'wp_super_cache' => function_exists( 'wp_cache_clear_cache' ),
					'wp_rocket'      => function_exists( 'rocket_clean_domain' ),
					'litespeed'      => defined( 'LSCWP_V' ),
				),
			)
		);
	}


	public function list_posts( WP_REST_Request $request ) {
		$type_object = $this->managed_post_type( (string) $request->get_param( 'type' ) );
		if ( is_wp_error( $type_object ) ) {
			return $type_object;
		}

		$status   = sanitize_key( (string) ( $request->get_param( 'status' ) ?: 'publish' ) );
		$page     = max( 1, absint( $request->get_param( 'page' ) ?: 1 ) );
		$per_page = max( 1, min( 50, absint( $request->get_param( 'per_page' ) ?: 10 ) ) );

		$allowed_statuses = array( 'publish', 'draft', 'pending', 'private', 'future', 'trash', 'any' );
		if ( ! in_array( $status, $allowed_statuses, true ) ) {
			$status = 'publish';
		}

		// Avoid leaking aggregate counts for objects the connected user cannot read.
		// Fetch one extra readable row to provide pagination without a COUNT query.
		$query = new WP_Query(
			array(
				'post_type'      => $type_object->name,
				'post_status'    => $status,
				's'              => sanitize_text_field( (string) $request->get_param( 'search' ) ),
				'posts_per_page' => $per_page + 1,
				'offset'         => ( $page - 1 ) * $per_page,
				'orderby'        => 'date',
				'order'          => 'DESC',
				'perm'           => 'readable',
				'no_found_rows'  => true,
			)
		);

		$visible = array_values( array_filter( $query->posts, static fn( $post ) => current_user_can( 'read_post', $post->ID ) ) );
		$has_more = count( $visible ) > $per_page;
		$visible = array_slice( $visible, 0, $per_page );
		$items = array_values( array_map( array( $this, 'prepare_post_summary' ), $visible ) );

		return rest_ensure_response(
			array(
				'items'    => $items,
				'page'     => $page,
				'per_page' => $per_page,
				'has_more' => $has_more,
			)
		);
	}


	public function get_post( WP_REST_Request $request ) {
		$post = get_post( absint( $request['id'] ) );
		if ( ! $post || is_wp_error( $this->managed_post_type( $post->post_type ) ) ) {
			return new WP_Error( 'animeoid_control_not_found', 'Managed content item not found.', array( 'status' => 404 ) );
		}
		if ( ! current_user_can( 'read_post', $post->ID ) ) {
			return new WP_Error( 'animeoid_control_forbidden', 'You cannot read this content item.', array( 'status' => 403 ) );
		}

		return rest_ensure_response( $this->prepare_post_full( $post ) );
	}


	public function create_post( WP_REST_Request $request ) {
		if ( $request->has_param( 'content' ) && is_wp_error( $block_check = Animeoid_Control_Blocks::guard( (string) $request->get_param( 'content' ) ) ) ) { return $block_check; }
		$title = sanitize_text_field( (string) $request->get_param( 'title' ) );
		if ( '' === $title ) {
			return new WP_Error( 'animeoid_control_title_required', 'A title is required.', array( 'status' => 400 ) );
		}

		$type_object = $this->managed_post_type( (string) $request->get_param( 'type' ) );
		if ( is_wp_error( $type_object ) ) {
			return $type_object;
		}
		$create_cap = isset( $type_object->cap->create_posts ) ? $type_object->cap->create_posts : $type_object->cap->edit_posts;
		if ( ! current_user_can( $create_cap ) ) {
			return new WP_Error( 'animeoid_control_forbidden', 'You cannot create this content type.', array( 'status' => 403 ) );
		}

		$status_check = $this->resolve_status( $request );
		if ( is_wp_error( $status_check ) ) {
			return $status_check;
		}

		$post_data = array(
			'post_title'   => $title,
			'post_type'    => $type_object->name,
			'post_status'  => $status_check,
			'post_content' => wp_slash( (string) $request->get_param( 'content' ) ),
			'post_excerpt' => sanitize_textarea_field( (string) $request->get_param( 'excerpt' ) ),
			'post_author'  => get_current_user_id(),
		);
		if ( $request->has_param( 'author_id' ) ) {
			$author = $this->validated_post_author( $request->get_param( 'author_id' ), $type_object );
			if ( is_wp_error( $author ) ) { return $author; }
			$post_data['post_author'] = $author;
		}
		if ( $request->has_param( 'parent_id' ) ) {
			$parent = $this->validated_post_parent( $request->get_param( 'parent_id' ), $type_object, 0 );
			if ( is_wp_error( $parent ) ) { return $parent; }
			$post_data['post_parent'] = $parent;
		}
		if ( $request->has_param( 'slug' ) ) {
			$post_data['post_name'] = sanitize_title( (string) $request->get_param( 'slug' ) );
		}

		$dates = $this->scheduled_dates( $request, $status_check );
		if ( is_wp_error( $dates ) ) { return $dates; }
		$post_data = array_merge( $post_data, $dates );
		$post_id = wp_insert_post( $post_data, true );
		if ( is_wp_error( $post_id ) ) {
			$this->log_error( 'create_post', $post_id, $request );
			return $post_id;
		}
		$schedule_check = $this->verify_saved_schedule( (int) $post_id, $status_check, $dates, $request );
		if ( is_wp_error( $schedule_check ) ) { return $schedule_check; }
		$created_post = get_post( $post_id );
		if ( $created_post ) { Animeoid_Control_Undo::commit( 'created_post', 'create_post', $post_data['post_type'], (int) $post_id, array( 'created' => false ), Animeoid_Control_Undo::post_state( $created_post ), array( 'fields' => array( 'created_post' ) ) ); }

		$this->audit->record( 'create_post', $post_data['post_type'], $post_id, 'success', 'Managed content item created.', array( 'status' => $status_check ), $this->request_id( $request ) );

		return new WP_REST_Response( $this->prepare_post_full( get_post( $post_id ) ), 201 );
	}


	public function update_post( WP_REST_Request $request ) {
		if ( $request->has_param( 'content' ) && is_wp_error( $block_check = Animeoid_Control_Blocks::guard( (string) $request->get_param( 'content' ) ) ) ) { return $block_check; }
		$post_id = absint( $request['id'] );
		$post    = get_post( $post_id );
		if ( ! $post || is_wp_error( $this->managed_post_type( $post->post_type ) ) ) {
			return new WP_Error( 'animeoid_control_not_found', 'Managed content item not found.', array( 'status' => 404 ) );
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error( 'animeoid_control_forbidden', 'You cannot edit this content item.', array( 'status' => 403 ) );
		}
		$fingerprint_check = $this->check_expected_fingerprint( $request, $post, $request->has_param( 'author_id' ) || $request->has_param( 'parent_id' ) );
		if ( is_wp_error( $fingerprint_check ) ) {
			return $fingerprint_check;
		}

		$update = array( 'ID' => $post_id );
		if ( $request->has_param( 'title' ) ) {
			$update['post_title'] = sanitize_text_field( (string) $request->get_param( 'title' ) );
		}
		if ( $request->has_param( 'content' ) ) {
			$update['post_content'] = wp_slash( (string) $request->get_param( 'content' ) );
		}
		if ( $request->has_param( 'excerpt' ) ) {
			$update['post_excerpt'] = sanitize_textarea_field( (string) $request->get_param( 'excerpt' ) );
		}
		if ( $request->has_param( 'slug' ) ) {
			$update['post_name'] = sanitize_title( (string) $request->get_param( 'slug' ) );
		}
		if ( $request->has_param( 'author_id' ) ) {
			$author = $this->validated_post_author( $request->get_param( 'author_id' ), get_post_type_object( $post->post_type ) );
			if ( is_wp_error( $author ) ) { return $author; }
			$update['post_author'] = $author;
		}
		if ( $request->has_param( 'parent_id' ) ) {
			$parent = $this->validated_post_parent( $request->get_param( 'parent_id' ), get_post_type_object( $post->post_type ), $post_id );
			if ( is_wp_error( $parent ) ) { return $parent; }
			$update['post_parent'] = $parent;
		}
		if ( $request->has_param( 'status' ) ) {
			$status_check = $this->resolve_status( $request, $post->post_status );
			if ( is_wp_error( $status_check ) ) {
				return $status_check;
			}
			$update['post_status'] = $status_check;
		}

		$dates = $this->scheduled_dates( $request, (string) ( $update['post_status'] ?? $post->post_status ), $post );
		if ( is_wp_error( $dates ) ) { return $dates; }
		$update = array_merge( $update, $dates );
		if ( 1 === count( $update ) ) {
			return new WP_Error( 'animeoid_control_no_changes', 'No supported content fields were provided.', array( 'status' => 400 ) );
		}

		$undo_before = Animeoid_Control_Undo::post_state( $post );
		$result = wp_update_post( $update, true );
		if ( is_wp_error( $result ) ) {
			$this->log_error( 'update_post', $result, $request, $post_id );
			return $result;
		}
		$schedule_check = $this->verify_saved_schedule( $post_id, (string) ( $update['post_status'] ?? $post->post_status ), $dates, $request );
		if ( is_wp_error( $schedule_check ) ) { return $schedule_check; }
		$updated_post = get_post( $post_id ); if ( $updated_post ) { Animeoid_Control_Undo::commit( 'post', 'update_post', $post->post_type, $post_id, $undo_before, Animeoid_Control_Undo::post_state( $updated_post ), array( 'fields' => array_keys( $update ) ) ); }

		$this->audit->record( 'update_post', $post->post_type, $post_id, 'success', 'Managed content item updated.', array( 'fields' => array_keys( $update ) ), $this->request_id( $request ) );

		return rest_ensure_response( $this->prepare_post_full( get_post( $post_id ) ) );
	}



	public function patch_post_content( WP_REST_Request $request ) {
		$post_id = absint( $request['id'] );
		$post = get_post( $post_id );
		if ( ! $post || is_wp_error( $this->managed_post_type( $post->post_type ) ) ) {
			return new WP_Error( 'animeoid_control_not_found', 'Managed content item not found.', array( 'status' => 404 ) );
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error( 'animeoid_control_forbidden', 'You cannot edit this content item.', array( 'status' => 403 ) );
		}
		$fingerprint_check = $this->check_expected_fingerprint( $request, $post, true );
		if ( is_wp_error( $fingerprint_check ) ) {
			return $fingerprint_check;
		}

		$old = (string) $request->get_param( 'old_content' );
		$new = (string) $request->get_param( 'new_content' );
		if ( '' === $old ) {
			return new WP_Error( 'animeoid_control_patch_empty', 'old_content must be a non-empty exact fragment.', array( 'status' => 400 ) );
		}
		if ( strlen( $old ) > 262144 || strlen( $new ) > 524288 || strlen( $post->post_content ) > 2097152 ) {
			return new WP_Error( 'animeoid_control_patch_too_large', 'The requested patch exceeds the bounded content limits.', array( 'status' => 413 ) );
		}
		$matches = substr_count( $post->post_content, $old );
		if ( 0 === $matches ) {
			return new WP_Error( 'animeoid_control_patch_not_found', 'The exact old_content fragment was not found. Re-read the post before editing.', array( 'status' => 409 ) );
		}
		if ( 1 !== $matches ) {
			return new WP_Error( 'animeoid_control_patch_ambiguous', 'The exact old_content fragment occurs more than once. Provide a larger unique fragment.', array( 'status' => 409 ) );
		}

		$content = str_replace( $old, $new, $post->post_content, $replacements );
		if ( 1 !== $replacements ) {
			return new WP_Error( 'animeoid_control_patch_failed', 'The content changed before the patch could be applied.', array( 'status' => 409 ) );
		}
		$undo_before = Animeoid_Control_Undo::post_state( $post );
		$result = wp_update_post( array( 'ID' => $post_id, 'post_content' => wp_slash( $content ) ), true );
		if ( is_wp_error( $result ) ) {
			$this->log_error( 'patch_post_content', $result, $request, $post_id );
			return $result;
		}
		$updated_post = get_post( $post_id ); if ( $updated_post ) { Animeoid_Control_Undo::commit( 'post', 'patch_post_content', $post->post_type, $post_id, $undo_before, Animeoid_Control_Undo::post_state( $updated_post ), array( 'fields' => array( 'post_content' ) ) ); }
		$this->audit->record( 'patch_post_content', $post->post_type, $post_id, 'success', 'Exact content fragment replaced.', array( 'old_length' => strlen( $old ), 'new_length' => strlen( $new ) ), $this->request_id( $request ) );
		return rest_ensure_response( $this->prepare_post_full( get_post( $post_id ) ) );
	}

	public function list_revisions( WP_REST_Request $request ) {
		$post_id = absint( $request['id'] );
		$post = get_post( $post_id );
		if ( ! $post || is_wp_error( $this->managed_post_type( $post->post_type ) ) ) {
			return new WP_Error( 'animeoid_control_not_found', 'Managed content item not found.', array( 'status' => 404 ) );
		}
		if ( ! current_user_can( 'read_post', $post_id ) ) {
			return new WP_Error( 'animeoid_control_forbidden', 'You cannot read revisions for this content item.', array( 'status' => 403 ) );
		}
		$limit = max( 1, min( 50, absint( $request->get_param( 'limit' ) ?: 20 ) ) );
		$revisions = wp_get_post_revisions( $post_id, array( 'posts_per_page' => $limit, 'order' => 'DESC' ) );
		$items = array();
		foreach ( $revisions as $revision ) {
			$items[] = $this->prepare_revision( $revision, false );
		}
		return rest_ensure_response( array( 'post_id' => $post_id, 'current_fingerprint' => $this->post_fingerprint( $post ), 'items' => $items ) );
	}

	public function get_revision( WP_REST_Request $request ) {
		$post_id = absint( $request['id'] );
		$post = get_post( $post_id );
		$revision_id = absint( $request['revision_id'] );
		$revision = wp_get_post_revision( $revision_id );
		if ( ! $post || is_wp_error( $this->managed_post_type( $post->post_type ) ) || ! $revision || (int) $revision->post_parent !== $post_id ) {
			return new WP_Error( 'animeoid_control_not_found', 'Revision not found for this content item.', array( 'status' => 404 ) );
		}
		if ( ! current_user_can( 'read_post', $post_id ) ) {
			return new WP_Error( 'animeoid_control_forbidden', 'You cannot read this revision.', array( 'status' => 403 ) );
		}
		return rest_ensure_response( array( 'current_fingerprint' => $this->post_fingerprint( $post ), 'revision' => $this->prepare_revision( $revision, true ) ) );
	}

	public function restore_revision( WP_REST_Request $request ) {
		$post_id = absint( $request['id'] );
		$post = get_post( $post_id );
		$revision_id = absint( $request['revision_id'] );
		$revision = wp_get_post_revision( $revision_id );
		if ( ! $post || is_wp_error( $this->managed_post_type( $post->post_type ) ) || ! $revision || (int) $revision->post_parent !== $post_id ) {
			return new WP_Error( 'animeoid_control_not_found', 'Revision not found for this content item.', array( 'status' => 404 ) );
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error( 'animeoid_control_forbidden', 'You cannot restore revisions for this content item.', array( 'status' => 403 ) );
		}
		if ( ! filter_var( $request->get_param( 'confirm_restore' ), FILTER_VALIDATE_BOOLEAN ) ) {
			return new WP_Error( 'animeoid_control_confirmation_required', 'Set confirm_restore=true after reviewing the selected revision.', array( 'status' => 409 ) );
		}
		$fingerprint_check = $this->check_expected_fingerprint( $request, $post, true );
		if ( is_wp_error( $fingerprint_check ) ) {
			return $fingerprint_check;
		}
		$undo_before = Animeoid_Control_Undo::post_state( $post );
		$restored = wp_restore_post_revision( $revision_id );
		if ( ! $restored ) {
			return new WP_Error( 'animeoid_control_restore_failed', 'WordPress could not restore this revision.', array( 'status' => 500 ) );
		}
		$updated_post = get_post( $post_id ); if ( $updated_post ) { Animeoid_Control_Undo::commit( 'post', 'restore_revision', $post->post_type, $post_id, $undo_before, Animeoid_Control_Undo::post_state( $updated_post ), array( 'fields' => array( 'post_title', 'post_content', 'post_excerpt' ) ) ); }
		$this->audit->record( 'restore_revision', $post->post_type, $post_id, 'success', 'Post revision restored.', array( 'revision_id' => $revision_id ), $this->request_id( $request ) );
		return rest_ensure_response( $this->prepare_post_full( get_post( $post_id ) ) );
	}

	public function delete_post( WP_REST_Request $request ) {
		$post_id = absint( $request['id'] );
		$post = get_post( $post_id );
		if ( ! $post || is_wp_error( $this->managed_post_type( $post->post_type ) ) ) {
			return new WP_Error( 'animeoid_control_not_found', 'Managed content item not found.', array( 'status' => 404 ) );
		}
		if ( ! current_user_can( 'delete_post', $post_id ) ) {
			return new WP_Error( 'animeoid_control_forbidden', 'You cannot delete this content item.', array( 'status' => 403 ) );
		}
		if ( ! filter_var( $request->get_param( 'confirm' ), FILTER_VALIDATE_BOOLEAN ) ) {
			return new WP_Error( 'animeoid_control_confirmation_required', 'Set confirm=true after reviewing the target item.', array( 'status' => 409 ) );
		}
		$fingerprint_check = $this->check_expected_fingerprint( $request, $post, true );
		if ( is_wp_error( $fingerprint_check ) ) {
			return $fingerprint_check;
		}
		$permanent = filter_var( $request->get_param( 'permanent' ), FILTER_VALIDATE_BOOLEAN );
		if ( $permanent ) {
			$approval = Animeoid_Control_Security::require_approval( 'delete_post', $request->get_params() );
			if ( is_wp_error( $approval ) ) { return $approval; }
			$deleted = wp_delete_post( $post_id, true );
			if ( ! $deleted ) {
				return new WP_Error( 'animeoid_control_delete_failed', 'WordPress could not permanently delete this item.', array( 'status' => 500 ) );
			}
			$this->audit->record( 'delete_post', $post->post_type, $post_id, 'success', 'Content item permanently deleted.', array( 'permanent' => true ), $this->request_id( $request ) );
			return rest_ensure_response( array( 'id' => $post_id, 'deleted' => true, 'permanent' => true ) );
		}
		if ( 'trash' === $post->post_status ) {
			return rest_ensure_response( array( 'id' => $post_id, 'deleted' => false, 'trashed' => true, 'unchanged' => true ) );
		}
		$undo_before = Animeoid_Control_Undo::post_state( $post );
		$trashed = wp_trash_post( $post_id );
		if ( ! $trashed ) {
			return new WP_Error( 'animeoid_control_trash_failed', 'WordPress could not move this item to the trash.', array( 'status' => 500 ) );
		}
		$trashed_post = get_post( $post_id ); if ( $trashed_post ) { Animeoid_Control_Undo::commit( 'post', 'trash_post', $post->post_type, $post_id, $undo_before, Animeoid_Control_Undo::post_state( $trashed_post ), array( 'fields' => array( 'post_status' ) ) ); }
		$this->audit->record( 'delete_post', $post->post_type, $post_id, 'success', 'Content item moved to trash.', array( 'permanent' => false ), $this->request_id( $request ) );
		return rest_ensure_response( array( 'id' => $post_id, 'deleted' => false, 'trashed' => true, 'fingerprint' => $this->post_fingerprint( get_post( $post_id ) ) ) );
	}


	public function update_post_seo( WP_REST_Request $request ) {
		$post_id = absint( $request['id'] );
		$post    = get_post( $post_id );
		if ( ! $post || is_wp_error( $this->managed_post_type( $post->post_type ) ) ) {
			return new WP_Error( 'animeoid_control_not_found', 'Managed content item not found.', array( 'status' => 404 ) );
		}

		$fields = array(
			'seo_title'        => 'rank_math_title',
			'meta_description' => 'rank_math_description',
			'focus_keyword'    => 'rank_math_focus_keyword',
		);
		$undo_before = array();
		foreach ( $fields as $param => $meta_key ) { if ( $request->has_param( $param ) ) { $undo_before[ $meta_key ] = get_post_meta( $post_id, $meta_key, true ); } }
		$changed = array();
		foreach ( $fields as $param => $meta_key ) {
			if ( $request->has_param( $param ) ) {
				$value = sanitize_text_field( (string) $request->get_param( $param ) );
				update_post_meta( $post_id, $meta_key, $value );
				$changed[] = $param;
			}
		}

		if ( empty( $changed ) ) {
			return new WP_Error( 'animeoid_control_no_changes', 'No supported SEO fields were provided.', array( 'status' => 400 ) );
		}
		$undo_after = array(); foreach ( array_keys( $undo_before ) as $meta_key ) { $undo_after[ $meta_key ] = get_post_meta( $post_id, $meta_key, true ); }
		Animeoid_Control_Undo::commit( 'post_meta', 'update_post_seo', $post->post_type, $post_id, $undo_before, $undo_after, array( 'fields' => $changed ) );

		$this->audit->record( 'update_post_seo', $post->post_type, $post_id, 'success', 'Rank Math metadata updated.', array( 'fields' => $changed ), $this->request_id( $request ) );
		return rest_ensure_response( $this->seo_data( $post_id ) );
	}

	public function list_media( WP_REST_Request $request ): WP_REST_Response {
		$page     = max( 1, absint( $request->get_param( 'page' ) ?: 1 ) );
		$per_page = max( 1, min( 50, absint( $request->get_param( 'per_page' ) ?: 20 ) ) );
		$query    = new WP_Query(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_mime_type' => 'image',
				's'              => sanitize_text_field( (string) $request->get_param( 'search' ) ),
				'paged'          => $page,
				'posts_per_page' => $per_page,
				'orderby'        => 'date',
				'order'          => 'DESC',
			)
		);

		$items = array();
		foreach ( $query->posts as $attachment ) {
			$items[] = $this->prepare_media( $attachment->ID );
		}

		return rest_ensure_response(
			array(
				'items'       => $items,
				'page'        => $page,
				'per_page'    => $per_page,
				'total'       => (int) $query->found_posts,
				'total_pages' => (int) $query->max_num_pages,
			)
		);
	}

	public function upload_media_from_url( WP_REST_Request $request ) {
		$url = esc_url_raw( (string) $request->get_param( 'image_url' ) );
		$public = '' === $url ? false : Animeoid_Control_Consent::validate_public_url( $url );
		if ( is_wp_error( $public ) ) { return $public; }
		if ( '' === $url || 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) || true !== $public ) {
			return new WP_Error( 'animeoid_control_invalid_image_url', 'A valid public HTTPS image URL is required.', array( 'status' => 400 ) );
		}

		$refusal = Animeoid_Control_Consent::refusal( (string) wp_parse_url( $url, PHP_URL_HOST ) ); if ( $refusal ) { return $refusal; }
		$head = wp_safe_remote_head( $url, array( 'timeout' => 10, 'redirection' => 3 ) );
		if ( ! is_wp_error( $head ) ) {
			$length = (int) wp_remote_retrieve_header( $head, 'content-length' );
			$type   = strtolower( (string) wp_remote_retrieve_header( $head, 'content-type' ) );
			if ( $length > self::MAX_IMAGE_BYTES ) {
				return new WP_Error( 'animeoid_control_image_too_large', 'The remote image is larger than 10 MB.', array( 'status' => 413 ) );
			}
			if ( '' !== $type && 0 !== strpos( $type, 'image/' ) ) {
				return new WP_Error( 'animeoid_control_not_image', 'The remote URL does not identify an image.', array( 'status' => 400 ) );
			}
		}

		$parent_check = $this->validate_media_parent( absint( $request->get_param( 'post_id' ) ) );
		if ( is_wp_error( $parent_check ) ) { return $parent_check; }
		if ( ! function_exists( 'wp_tempnam' ) ) { require_once ABSPATH . 'wp-admin/includes/file.php'; }
		$temp = wp_tempnam( 'animeoid-image' );
		if ( ! $temp ) { return new WP_Error( 'animeoid_control_temp_failed', 'Could not create a temporary image file.' ); }
		$download = wp_safe_remote_get( $url, array( 'timeout' => 30, 'redirection' => 3, 'stream' => true, 'filename' => $temp, 'limit_response_size' => self::MAX_IMAGE_BYTES + 1 ) );
		if ( is_wp_error( $download ) || 200 !== wp_remote_retrieve_response_code( $download ) ) { wp_delete_file( $temp ); return new WP_Error( 'animeoid_control_download_failed', 'The image download failed.', array( 'status' => 400 ) ); }
		if ( filesize( $temp ) > self::MAX_IMAGE_BYTES ) {
			wp_delete_file( $temp );
			return new WP_Error( 'animeoid_control_image_too_large', 'The downloaded image is larger than 10 MB.', array( 'status' => 413 ) );
		}
		$path     = (string) wp_parse_url( $url, PHP_URL_PATH );
		$request->set_param( 'filename', sanitize_file_name( wp_basename( $path ) ?: 'animeoid-image' ) );
		$result = $this->finalize_local_image_upload( $temp, $request, 'https_url', false );
		if ( is_wp_error( $result ) ) {
			if ( is_file( $temp ) ) { wp_delete_file( $temp ); }
			$this->log_error( 'upload_media', $result, $request );
			return $result;
		}
		$this->audit->record( 'upload_media', 'attachment', (int) $result['id'], 'success', 'Image uploaded from a trusted HTTPS URL.', array( 'source_host' => wp_parse_url( $url, PHP_URL_HOST ), 'transformed' => ! empty( $result['transformation']['applied'] ) ), $this->request_id( $request ) );
		return new WP_REST_Response( $result, 201 );
	}

	/** Upload a small image in one request. Larger images use the chunked workflow below. */
	public function upload_media_from_base64( WP_REST_Request $request ) {
		$encoded = trim( (string) $request->get_param( 'data_base64' ) );
		if ( preg_match( '#^data:([a-z0-9.+-]+/[a-z0-9.+-]+);base64,#i', $encoded, $match ) ) {
			if ( ! $request->has_param( 'mime_type' ) ) {
				$request->set_param( 'mime_type', strtolower( $match[1] ) );
			}
			$encoded = substr( $encoded, strlen( $match[0] ) );
		}
		if ( '' === $encoded || strlen( $encoded ) > (int) ceil( self::MAX_BASE64_IMAGE_BYTES * 4 / 3 ) + 8 ) {
			return new WP_Error( 'animeoid_control_base64_too_large', 'Single-request base64 uploads are limited to 1 MB. Use the chunked media upload tools for larger images.', array( 'status' => 413 ) );
		}
		$bytes = base64_decode( $encoded, true );
		if ( false === $bytes || '' === $bytes || strlen( $bytes ) > self::MAX_BASE64_IMAGE_BYTES ) {
			return new WP_Error( 'animeoid_control_invalid_base64', 'The supplied image data is not valid base64 or exceeds the 1 MB single-request limit.', array( 'status' => 400 ) );
		}
		if ( ! function_exists( 'wp_tempnam' ) ) { require_once ABSPATH . 'wp-admin/includes/file.php'; }
		$temp = wp_tempnam( 'animeoid-control-base64.part' );
		if ( ! $temp || false === file_put_contents( $temp, $bytes, LOCK_EX ) ) {
			if ( $temp ) { wp_delete_file( $temp ); }
			return new WP_Error( 'animeoid_control_temp_failed', 'Could not create the temporary image upload.', array( 'status' => 500 ) );
		}
		$result = $this->finalize_local_image_upload( $temp, $request, 'base64', false );
		if ( is_wp_error( $result ) ) {
			if ( file_exists( $temp ) ) { wp_delete_file( $temp ); }
			$this->log_error( 'upload_media_base64', $result, $request );
			return $result;
		}
		$this->audit->record( 'upload_media_base64', 'attachment', (int) $result['id'], 'success', 'Image uploaded from bounded base64 data.', array( 'bytes' => strlen( $bytes ), 'transformed' => ! empty( $result['transformation']['applied'] ) ), $this->request_id( $request ) );
		return new WP_REST_Response( $result, 201 );
	}

	/** Start a short-lived sequential chunk upload bound to the current WordPress user and OAuth client. */
	public function begin_media_upload( WP_REST_Request $request ) {
		$ai_fingerprint = strtolower( trim( (string) $request->get_param( 'ai_request_fingerprint' ) ) );
		if ( '' === $ai_fingerprint ) {
			$pending = get_transient( $this->ai_image_request_key( (string) $request->get_param( 'title' ), (string) $request->get_param( 'alt_text' ), filter_var( $request->get_param( 'convert_to_webp' ), FILTER_VALIDATE_BOOLEAN ) ) );
			if ( is_string( $pending ) ) { $ai_fingerprint = $pending; }
		}
		if ( '' !== $ai_fingerprint && ! preg_match( '/^[a-f0-9]{64}$/', $ai_fingerprint ) ) {
			return new WP_Error( 'animeoid_control_image_handoff_stale', 'Use the exact AI image request fingerprint, or omit it for a normal upload.', array( 'status' => 400 ) );
		}
		$total = absint( $request->get_param( 'total_bytes' ) );
		$sha   = strtolower( trim( (string) $request->get_param( 'sha256' ) ) );
		$mime  = strtolower( sanitize_mime_type( (string) $request->get_param( 'mime_type' ) ) );
		if ( $total < 1 || $total > self::MAX_IMAGE_BYTES ) {
			return new WP_Error( 'animeoid_control_image_too_large', 'Chunked image uploads must be between 1 byte and 10 MB.', array( 'status' => 413 ) );
		}
		if ( ! preg_match( '/^[a-f0-9]{64}$/', $sha ) ) {
			return new WP_Error( 'animeoid_control_invalid_checksum', 'A lowercase or uppercase 64-character SHA-256 checksum is required.', array( 'status' => 400 ) );
		}
		if ( ! in_array( $mime, array_keys( $this->supported_image_extensions() ), true ) ) {
			return new WP_Error( 'animeoid_control_invalid_mime', 'Use JPEG, PNG, GIF, WebP, or AVIF image data.', array( 'status' => 415 ) );
		}
		$parent_check = $this->validate_media_parent( absint( $request->get_param( 'post_id' ) ) );
		if ( is_wp_error( $parent_check ) ) { return $parent_check; }

		$max_width  = absint( $request->get_param( 'max_width' ) );
		$max_height = absint( $request->get_param( 'max_height' ) );
		if ( $max_width > 8192 || $max_height > 8192 ) {
			return new WP_Error( 'animeoid_control_invalid_dimensions', 'Resize bounds cannot exceed 8192 pixels.', array( 'status' => 400 ) );
		}
		$this->cleanup_media_upload_sessions();
		$index = $this->media_upload_index();
		if ( count( $index ) >= self::MAX_ACTIVE_MEDIA_UPLOADS ) {
			return new WP_Error( 'animeoid_control_upload_limit', 'Finish or cancel an existing media upload before starting another.', array( 'status' => 429 ) );
		}

		try {
			$upload_id = bin2hex( random_bytes( 16 ) );
		} catch ( Throwable $error ) {
			return new WP_Error( 'animeoid_control_random_failed', 'Could not create a secure upload identifier.', array( 'status' => 500 ) );
		}
		if ( ! function_exists( 'wp_tempnam' ) ) { require_once ABSPATH . 'wp-admin/includes/file.php'; }
		$temp = wp_tempnam( 'animeoid-control-upload-' . $upload_id . '.part' );
		if ( ! $temp ) {
			return new WP_Error( 'animeoid_control_temp_failed', 'Could not create a temporary upload file.', array( 'status' => 500 ) );
		}
		$session = array(
			'ai_request_fingerprint' => $ai_fingerprint,
			'upload_id'        => $upload_id,
			'user_id'          => get_current_user_id(),
			'client_id'        => (string) Animeoid_Control_Security::$client_id,
			'path'             => $temp,
			'filename'         => sanitize_file_name( (string) ( $request->get_param( 'filename' ) ?: 'animeoid-image' ) ),
			'mime_type'        => $mime,
			'total_bytes'      => $total,
			'sha256'           => $sha,
			'received_bytes'   => 0,
			'next_chunk_index' => 0,
			'chunk_hashes'     => array(),
			'post_id'          => absint( $request->get_param( 'post_id' ) ),
			'title'            => sanitize_text_field( (string) $request->get_param( 'title' ) ),
			'alt_text'         => sanitize_text_field( (string) $request->get_param( 'alt_text' ) ),
			'max_width'        => $max_width,
			'max_height'       => $max_height,
			'convert_to_webp'  => filter_var( $request->get_param( 'convert_to_webp' ), FILTER_VALIDATE_BOOLEAN ),
			'webp_quality'     => max( 40, min( 95, absint( $request->get_param( 'webp_quality' ) ?: 82 ) ) ),
			'created_at'       => time(),
			'expires_at'       => time() + self::MEDIA_UPLOAD_TTL,
		);
		set_transient( $this->media_upload_key( $upload_id ), $session, self::MEDIA_UPLOAD_TTL );
		$index[ $upload_id ] = $session['expires_at'];
		$this->save_media_upload_index( $index );
		$this->audit->record( 'begin_media_upload', 'temporary_upload', 0, 'success', 'Bounded chunked media upload started.', array( 'upload_id' => $upload_id, 'bytes' => $total, 'mime' => $mime ), $this->request_id( $request ) );
		return new WP_REST_Response(
			array(
				'ok'               => true,
				'upload_id'        => $upload_id,
				'chunk_size_bytes' => self::MEDIA_CHUNK_BYTES,
				'total_bytes'      => $total,
				'total_chunks'     => (int) ceil( $total / self::MEDIA_CHUNK_BYTES ),
				'expires_at'       => gmdate( DATE_ATOM, $session['expires_at'] ),
			),
			201
		);
	}

	/** Append exactly one bounded chunk. Chunks are sequential and duplicate retries are idempotent. */
	public function upload_media_chunk( WP_REST_Request $request ) {
		$upload_id = strtolower( (string) $request['upload_id'] );
		$session   = $this->get_media_upload_session( $upload_id );
		if ( is_wp_error( $session ) ) { return $session; }
		$index   = absint( $request->get_param( 'chunk_index' ) );
		$encoded = trim( (string) $request->get_param( 'data_base64' ) );
		if ( '' === $encoded || strlen( $encoded ) > (int) ceil( self::MEDIA_CHUNK_BYTES * 4 / 3 ) + 8 ) {
			return new WP_Error( 'animeoid_control_chunk_too_large', 'Each upload chunk is limited to 192 KB before base64 encoding.', array( 'status' => 413 ) );
		}
		$bytes = base64_decode( $encoded, true );
		if ( false === $bytes || '' === $bytes || strlen( $bytes ) > self::MEDIA_CHUNK_BYTES ) {
			return new WP_Error( 'animeoid_control_invalid_chunk', 'The upload chunk is invalid base64 or exceeds 192 KB.', array( 'status' => 400 ) );
		}
		$chunk_hash = hash( 'sha256', $bytes );
		if ( $index < (int) $session['next_chunk_index'] ) {
			if ( isset( $session['chunk_hashes'][ $index ] ) && hash_equals( (string) $session['chunk_hashes'][ $index ], $chunk_hash ) ) {
				return rest_ensure_response( array( 'ok' => true, 'upload_id' => $upload_id, 'chunk_index' => $index, 'received_bytes' => (int) $session['received_bytes'], 'next_chunk_index' => (int) $session['next_chunk_index'], 'unchanged' => true ) );
			}
			return new WP_Error( 'animeoid_control_chunk_conflict', 'That chunk index was already uploaded with different data.', array( 'status' => 409 ) );
		}
		if ( $index !== (int) $session['next_chunk_index'] ) {
			return new WP_Error( 'animeoid_control_chunk_order', 'Upload chunks sequentially using the next_chunk_index returned by the server.', array( 'status' => 409, 'next_chunk_index' => (int) $session['next_chunk_index'] ) );
		}
		if ( (int) $session['received_bytes'] + strlen( $bytes ) > (int) $session['total_bytes'] ) {
			return new WP_Error( 'animeoid_control_upload_overflow', 'This chunk would exceed the declared upload size.', array( 'status' => 409 ) );
		}
		$path = (string) $session['path'];
		try {
			// One writer per upload: a database lock serialises the size check and the append.
			$written = Animeoid_Control_Extension_Safety::locked( 'media-upload:' . $upload_id, static function () use ( $path, $bytes, $session ) {
				clearstatcache( true, $path );
				if ( ! is_file( $path ) || (int) filesize( $path ) !== (int) $session['received_bytes'] ) { return new WP_Error( 'animeoid_control_upload_state', 'The temporary upload state changed unexpectedly; cancel and restart it.', array( 'status' => 409 ) ); }
				return file_put_contents( $path, $bytes, FILE_APPEND | LOCK_EX );
			} );
		} catch ( RuntimeException $e ) {
			return new WP_Error( 'animeoid_control_upload_locked', 'Another chunk for this upload is being written. Retry this chunk in a moment.', array( 'status' => 503 ) );
		}
		if ( is_wp_error( $written ) ) { return $written; }
		if ( false === $written || $written !== strlen( $bytes ) ) {
			return new WP_Error( 'animeoid_control_chunk_write_failed', 'The upload chunk could not be written completely.', array( 'status' => 500 ) );
		}
		$session['received_bytes'] += $written;
		$session['chunk_hashes'][ $index ] = $chunk_hash;
		$session['next_chunk_index']++;
		set_transient( $this->media_upload_key( $upload_id ), $session, max( 1, (int) $session['expires_at'] - time() ) );
		return rest_ensure_response( array( 'ok' => true, 'upload_id' => $upload_id, 'chunk_index' => $index, 'received_bytes' => (int) $session['received_bytes'], 'remaining_bytes' => (int) $session['total_bytes'] - (int) $session['received_bytes'], 'next_chunk_index' => (int) $session['next_chunk_index'] ) );
	}

	/** Verify checksum/MIME/dimensions, transform if requested, and move the completed image into WordPress. */
	public function complete_media_upload( WP_REST_Request $request ) {
		$upload_id = strtolower( (string) $request['upload_id'] );
		$receipt   = get_transient( $this->media_upload_receipt_key( $upload_id ) );
		if ( is_array( $receipt ) ) {
			if ( (int) ( $receipt['user_id'] ?? 0 ) !== get_current_user_id() || ! hash_equals( (string) ( $receipt['client_id'] ?? '' ), (string) Animeoid_Control_Security::$client_id ) ) {
				return new WP_Error( 'animeoid_control_upload_forbidden', 'This completed upload belongs to another authenticated user or client.', array( 'status' => 403 ) );
			}
			$result = isset( $receipt['result'] ) && is_array( $receipt['result'] ) ? $receipt['result'] : array();
			$result['unchanged'] = true;
			return rest_ensure_response( $result );
		}
		$session = $this->get_media_upload_session( $upload_id );
		if ( is_wp_error( $session ) ) { return $session; }
		clearstatcache( true, (string) $session['path'] );
		if ( (int) $session['received_bytes'] !== (int) $session['total_bytes'] || ! is_file( (string) $session['path'] ) || filesize( (string) $session['path'] ) !== (int) $session['total_bytes'] ) {
			return new WP_Error( 'animeoid_control_upload_incomplete', 'Upload every declared byte before completing the media upload.', array( 'status' => 409, 'received_bytes' => (int) $session['received_bytes'], 'total_bytes' => (int) $session['total_bytes'] ) );
		}
		$actual_sha = hash_file( 'sha256', (string) $session['path'] );
		if ( ! is_string( $actual_sha ) || ! hash_equals( (string) $session['sha256'], $actual_sha ) ) {
			return new WP_Error( 'animeoid_control_checksum_mismatch', 'The completed upload does not match the declared SHA-256 checksum.', array( 'status' => 409 ) );
		}
		foreach ( array( 'filename', 'mime_type', 'post_id', 'title', 'alt_text', 'max_width', 'max_height', 'convert_to_webp', 'webp_quality' ) as $field ) {
			$request->set_param( $field, $session[ $field ] );
		}
		$result = $this->finalize_local_image_upload( (string) $session['path'], $request, 'chunked', true );
		if ( is_wp_error( $result ) ) {
			$this->log_error( 'complete_media_upload', $result, $request );
			return $result;
		}
		$this->delete_media_upload_session( $upload_id, true );
		set_transient( $this->media_upload_receipt_key( $upload_id ), array( 'user_id' => get_current_user_id(), 'client_id' => (string) Animeoid_Control_Security::$client_id, 'ai_request_fingerprint' => (string) ( $session['ai_request_fingerprint'] ?? '' ), 'result' => $result ), 600 );
		if ( ! empty( $session['ai_request_fingerprint'] ) ) {
			set_transient( 'animeoid_ai_image_url_' . hash( 'sha256', (string) $result['url'] ), $upload_id, DAY_IN_SECONDS );
		}
		$this->audit->record( 'complete_media_upload', 'attachment', (int) $result['id'], 'success', 'Verified chunked image upload completed.', array( 'upload_id' => $upload_id, 'bytes' => (int) $session['total_bytes'], 'transformed' => ! empty( $result['transformation']['applied'] ) ), $this->request_id( $request ) );
		return new WP_REST_Response( $result, 201 );
	}

	private function ai_image_request_key( string $title, string $alt, bool $webp ): string {
		return 'animeoid_ai_request_' . hash( 'sha256', wp_json_encode( array( get_current_user_id(), (string) Animeoid_Control_Security::$client_id, sanitize_text_field( $title ), sanitize_text_field( $alt ), $webp ) ) );
	}

	/** Bind old-schema uploads by the same caller's prepared title, alt text and conversion settings. */
	public function remember_ai_image_request( string $fingerprint, string $title, string $alt, bool $webp ): void {
		set_transient( $this->ai_image_request_key( $title, $alt, $webp ), $fingerprint, 600 );
	}

	/** Existing URL field can identify a recent verified upload without fetching it again. */
	public function completed_ai_image_from_url( string $url, string $fingerprint ) {
		$upload_id = get_transient( 'animeoid_ai_image_url_' . hash( 'sha256', $url ) );
		if ( is_string( $upload_id ) ) {
			$media = $this->completed_ai_image_upload( $upload_id, $fingerprint );
			if ( is_wp_error( $media ) ) { return $media; }
			if ( ! hash_equals( (string) $media['url'], $url ) ) { return new WP_Error( 'animeoid_control_image_handoff_stale', 'Use the exact URL returned by this upload completion.', array( 'status' => 409 ) ); }
			return $media;
		}
		$uploads = wp_upload_dir();
		$base = trailingslashit( (string) $uploads['baseurl'] );
		if ( str_starts_with( $url, $base ) ) {
			return new WP_Error( 'animeoid_control_upload_not_found', 'This site-local image has no current request-bound upload receipt. Prepare and complete a new upload instead of downloading it again.', array( 'status' => 409 ) );
		}
		return null;
	}

	/** Resolve only this caller's completed, request-bound AI upload; never fetch a URL. */
	public function completed_ai_image_upload( string $upload_id, string $fingerprint ) {
		if ( ! preg_match( '/^[a-f0-9]{32}$/', $upload_id ) ) {
			return new WP_Error( 'animeoid_control_upload_not_found', 'Use the upload_id returned by the verified chunked upload.', array( 'status' => 400 ) );
		}
		$receipt = get_transient( $this->media_upload_receipt_key( $upload_id ) );
		if ( ! is_array( $receipt ) ) {
			return new WP_Error( 'animeoid_control_upload_not_found', 'Complete the request-bound upload first; its completion receipt expires after ten minutes.', array( 'status' => 409 ) );
		}
		if ( (int) ( $receipt['user_id'] ?? 0 ) !== get_current_user_id() || ! hash_equals( (string) ( $receipt['client_id'] ?? '' ), (string) Animeoid_Control_Security::$client_id ) ) {
			return new WP_Error( 'animeoid_control_upload_forbidden', 'This completed upload belongs to another authenticated user or client.', array( 'status' => 403 ) );
		}
		if ( '' === (string) ( $receipt['ai_request_fingerprint'] ?? '' ) || ! hash_equals( (string) $receipt['ai_request_fingerprint'], $fingerprint ) ) {
			return new WP_Error( 'animeoid_control_image_handoff_stale', 'This upload was not bound to the prepared AI image request.', array( 'status' => 409 ) );
		}
		$media = $receipt['result'] ?? array();
		$id = (int) ( $media['id'] ?? 0 );
		$file = $id ? get_attached_file( $id ) : false;
		if ( 'attachment' !== get_post_type( $id ) || 'trash' === get_post_status( $id ) || ! current_user_can( 'edit_post', $id ) || ! $file || ! is_file( $file ) || filesize( $file ) > self::MAX_IMAGE_BYTES || ! in_array( get_post_mime_type( $id ), array( 'image/png', 'image/jpeg', 'image/webp' ), true ) ) {
			return new WP_Error( 'animeoid_control_image_handoff_stale', 'The completed image is missing or no longer usable.', array( 'status' => 409 ) );
		}
		$sha = hash_file( 'sha256', $file );
		$metadata = wp_get_attachment_metadata( $id );
		if ( ! is_string( $sha ) || empty( $media['checksum_sha256'] ) || ! hash_equals( (string) $media['checksum_sha256'], $sha ) || get_post_mime_type( $id ) !== (string) ( $media['mime_type'] ?? '' ) || (int) wp_get_post_parent_id( $id ) !== (int) ( $media['parent_id'] ?? 0 ) || (int) ( $metadata['width'] ?? 0 ) !== (int) ( $media['width'] ?? 0 ) || (int) ( $metadata['height'] ?? 0 ) !== (int) ( $media['height'] ?? 0 ) || get_the_title( $id ) !== (string) ( $media['title'] ?? '' ) || (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) !== (string) ( $media['alt_text'] ?? '' ) ) {
			return new WP_Error( 'animeoid_control_image_handoff_stale', 'The completed image changed after upload; prepare and upload again.', array( 'status' => 409 ) );
		}
		return $media;
	}

	/** Cancel only the caller's temporary upload. This never deletes WordPress media. */
	public function cancel_media_upload( WP_REST_Request $request ) {
		$upload_id = strtolower( (string) $request['upload_id'] );
		$session   = get_transient( $this->media_upload_key( $upload_id ) );
		if ( ! is_array( $session ) ) {
			return rest_ensure_response( array( 'ok' => true, 'upload_id' => $upload_id, 'unchanged' => true ) );
		}
		$bound = $this->validate_media_upload_actor( $session );
		if ( is_wp_error( $bound ) ) { return $bound; }
		$this->delete_media_upload_session( $upload_id, true );
		$this->audit->record( 'cancel_media_upload', 'temporary_upload', 0, 'success', 'Temporary chunked media upload cancelled.', array( 'upload_id' => $upload_id ), $this->request_id( $request ) );
		return rest_ensure_response( array( 'ok' => true, 'upload_id' => $upload_id, 'cancelled' => true ) );
	}

	public function update_media( WP_REST_Request $request ) {
		$media_id = absint( $request['id'] );
		$post     = get_post( $media_id );
		if ( ! $post || 'attachment' !== $post->post_type ) {
			return new WP_Error( 'animeoid_control_not_found', 'Media item not found.', array( 'status' => 404 ) );
		}

		$undo_before = Animeoid_Control_Undo::media_state( $post );
		$changed = array();
		$update  = array( 'ID' => $media_id );
		if ( $request->has_param( 'title' ) ) {
			$update['post_title'] = sanitize_text_field( (string) $request->get_param( 'title' ) );
			$changed[]            = 'title';
		}
		if ( $request->has_param( 'caption' ) ) {
			$update['post_excerpt'] = sanitize_textarea_field( (string) $request->get_param( 'caption' ) );
			$changed[]              = 'caption';
		}
		if ( count( $update ) > 1 ) {
			$result = wp_update_post( $update, true );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}
		if ( $request->has_param( 'alt_text' ) ) {
			update_post_meta( $media_id, '_wp_attachment_image_alt', sanitize_text_field( (string) $request->get_param( 'alt_text' ) ) );
			$changed[] = 'alt_text';
		}
		if ( empty( $changed ) ) {
			return new WP_Error( 'animeoid_control_no_changes', 'No supported media fields were provided.', array( 'status' => 400 ) );
		}
		$updated_media = get_post( $media_id ); if ( $updated_media ) { Animeoid_Control_Undo::commit( 'media', 'update_media', 'attachment', $media_id, $undo_before, Animeoid_Control_Undo::media_state( $updated_media ), array( 'fields' => $changed ) ); }

		$this->audit->record( 'update_media', 'attachment', $media_id, 'success', 'Media metadata updated.', array( 'fields' => $changed ), $this->request_id( $request ) );
		return rest_ensure_response( $this->prepare_media( $media_id ) );
	}


	public function list_navigation(): WP_REST_Response {
		$menus = array();

		$block_query = new WP_Query(
			array(
				'post_type'      => 'wp_navigation',
				'post_status'    => array( 'publish', 'draft' ),
				'posts_per_page' => 100,
				'orderby'        => 'title',
				'order'          => 'ASC',
				'no_found_rows'  => true,
			)
		);
		foreach ( $block_query->posts as $menu ) {
			$items = array();
			$parsed = parse_blocks( $menu->post_content );
			self::collect_navigation_items( $parsed, $items );
			$menus[] = array(
				'kind'        => 'block',
				'id'          => (int) $menu->ID,
				'title'       => (string) $menu->post_title,
				'status'      => (string) $menu->post_status,
				'fingerprint' => $this->navigation_fingerprint( 'block', (int) $menu->ID ),
				'items'       => $items,
				'other_blocks'=> self::navigation_other_blocks( $parsed ),
				'how_to_edit' => 'Pass source_index on each replace_navigation item to keep that link\'s settings. Use dry_run=true to preview.',
			);
		}

		foreach ( wp_get_nav_menus( array( 'orderby' => 'name', 'order' => 'ASC' ) ) as $menu ) {
			$items = array();
			foreach ( (array) wp_get_nav_menu_items( $menu->term_id, array( 'post_status' => 'publish,draft' ) ) as $item ) {
				$items[] = array(
					'item_id'   => (int) $item->ID,
					'label'     => (string) $item->title,
					'url'       => (string) $item->url,
					'type'      => (string) $item->type,
					'object'    => (string) $item->object,
					'object_id' => (int) $item->object_id,
					'parent_id' => (int) $item->menu_item_parent,
					'position'  => (int) $item->menu_order,
					'classes'   => implode( ' ', array_filter( array_map( 'strval', (array) ( $item->classes ?? array() ) ) ) ),
					'target'    => (string) ( $item->target ?? '' ),
				);
			}
			$menus[] = array(
				'kind'        => 'classic',
				'id'          => (int) $menu->term_id,
				'title'       => (string) $menu->name,
				'status'      => 'active',
				'fingerprint' => $this->navigation_fingerprint( 'classic', (int) $menu->term_id ),
				'items'       => $items,
			);
		}

		return rest_ensure_response( array( 'items' => $menus ) );
	}


	public function create_navigation( WP_REST_Request $request ) {
		if ( ! filter_var( $request->get_param( 'confirm' ), FILTER_VALIDATE_BOOLEAN ) ) {
			return new WP_Error( 'animeoid_control_confirmation_required', 'Set confirm=true after reviewing the new menu name and type.', array( 'status' => 409 ) );
		}
		$kind = sanitize_key( (string) $request->get_param( 'kind' ) );
		$title = sanitize_text_field( (string) $request->get_param( 'title' ) );
		if ( ! in_array( $kind, array( 'classic', 'block' ), true ) || '' === $title ) {
			return new WP_Error( 'animeoid_control_navigation_fields', 'kind must be classic or block and title is required.', array( 'status' => 400 ) );
		}
		if ( 'classic' === $kind ) {
			$id = wp_create_nav_menu( $title );
			if ( is_wp_error( $id ) ) { return $id; }
		} else {
			$id = wp_insert_post( array( 'post_type' => 'wp_navigation', 'post_status' => 'publish', 'post_title' => $title, 'post_content' => '' ), true );
			if ( is_wp_error( $id ) ) { return $id; }
		}
		$this->audit->record( 'create_navigation', $kind . '_navigation', (int) $id, 'success', 'Navigation menu created.', array( 'title' => $title ), $this->request_id( $request ) );
		return rest_ensure_response( array( 'kind' => $kind, 'id' => (int) $id, 'title' => $title, 'fingerprint' => $this->navigation_fingerprint( $kind, (int) $id ) ) );
	}

	/**
	 * Replace a menu from a reviewed item list without losing what the list
	 * does not mention.
	 *
	 * Each new item is matched to an existing item (by source_index or item_id,
	 * then label + URL, then URL, then label). A matched item keeps every setting the list
	 * cannot express: CSS classes, open-in-new-tab, rel, description, title
	 * attribute and its link to a page or term. A bound link only becomes a plain
	 * custom link when its URL actually changes. Block menus also keep blocks
	 * that are not links (search, social icons, page list, spacers) in place.
	 * dry_run=true returns the plan without writing or asking for approval.
	 */
	public function replace_navigation( WP_REST_Request $request ) {
		$dry_run = filter_var( $request->get_param( 'dry_run' ), FILTER_VALIDATE_BOOLEAN );
		if ( ! $dry_run && ! filter_var( $request->get_param( 'confirm' ), FILTER_VALIDATE_BOOLEAN ) ) {
			return new WP_Error( 'animeoid_control_confirmation_required', 'Set confirm=true after reviewing the complete replacement menu, or dry_run=true to preview what will change.', array( 'status' => 409 ) );
		}
		$kind = sanitize_key( (string) $request['kind'] );
		$id = absint( $request['id'] );
		$check = $this->check_navigation_fingerprint( $request, $kind, $id );
		if ( is_wp_error( $check ) ) { return $check; }
		$items = self::validated_navigation_items( $request->get_param( 'items' ) );
		if ( is_wp_error( $items ) ) { return $items; }

		if ( 'classic' === $kind ) {
			$menu = wp_get_nav_menu_object( $id );
			if ( ! $menu ) { return new WP_Error( 'animeoid_control_not_found', 'Classic navigation menu not found.', array( 'status' => 404 ) ); }
			$current = array_values( array_filter( (array) wp_get_nav_menu_items( $id, array( 'post_status' => 'publish,draft' ) ), 'is_object' ) );
			$plan = self::plan_classic_navigation( $current, $items );
			if ( is_wp_error( $plan ) ) { return $plan; }
			if ( $dry_run ) { return rest_ensure_response( array( 'kind' => $kind, 'id' => $id, 'dry_run' => true, 'changes' => $plan['report'], 'fingerprint' => $this->navigation_fingerprint( $kind, $id ), 'would_require_owner_approval' => Animeoid_Control_Security::approval_would_be_required( 'replace_navigation' ) ) ); }
			$approval = Animeoid_Control_Security::require_approval( 'replace_navigation', $request->get_params() );
			if ( is_wp_error( $approval ) ) { return $approval; }
			$undo_before = Animeoid_Control_Undo::classic_navigation_state( $id ); if ( is_wp_error( $undo_before ) ) { return $undo_before; }
			$kept = array(); $created_by_index = array();
			foreach ( $plan['rows'] as $index => $row ) {
				$args = $row['args'];
				$args['menu-item-parent-id'] = null === $row['parent_index'] ? 0 : (int) ( $created_by_index[ $row['parent_index'] ] ?? 0 );
				if ( isset( $args['menu-item-title'] ) ) { $args['menu-item-title'] = wp_slash( $args['menu-item-title'] ); }
				$result = wp_update_nav_menu_item( $id, (int) $row['item_id'], $args );
				if ( is_wp_error( $result ) ) { return $result; }
				$created_by_index[ $index ] = (int) $result;
				$kept[] = (int) $result;
			}
			foreach ( $plan['remove_ids'] as $remove_id ) { if ( ! in_array( (int) $remove_id, $kept, true ) ) { wp_delete_post( (int) $remove_id, true ); } }
		} elseif ( 'block' === $kind ) {
			$menu = get_post( $id );
			if ( ! $menu || 'wp_navigation' !== $menu->post_type ) { return new WP_Error( 'animeoid_control_not_found', 'Block navigation menu not found.', array( 'status' => 404 ) ); }
			$plan = self::plan_block_navigation( parse_blocks( (string) $menu->post_content ), $items );
			if ( is_wp_error( $plan ) ) { return $plan; }
			if ( $dry_run ) { return rest_ensure_response( array( 'kind' => $kind, 'id' => $id, 'dry_run' => true, 'changes' => $plan['report'], 'fingerprint' => $this->navigation_fingerprint( $kind, $id ), 'would_require_owner_approval' => Animeoid_Control_Security::approval_would_be_required( 'replace_navigation' ) ) ); }
			$approval = Animeoid_Control_Security::require_approval( 'replace_navigation', $request->get_params() );
			if ( is_wp_error( $approval ) ) { return $approval; }
			$undo_before = Animeoid_Control_Undo::post_state( $menu );
			$result = wp_update_post( array( 'ID' => $id, 'post_content' => wp_slash( serialize_blocks( $plan['blocks'] ) ) ), true );
			if ( is_wp_error( $result ) ) { return $result; }
		} else {
			return new WP_Error( 'animeoid_control_navigation_kind', 'kind must be classic or block.', array( 'status' => 400 ) );
		}
		if ( 'classic' === $kind ) { $undo_after = Animeoid_Control_Undo::classic_navigation_state( $id ); if ( ! is_wp_error( $undo_after ) ) { Animeoid_Control_Undo::commit( 'classic_navigation', 'replace_navigation', 'classic_navigation', $id, $undo_before, $undo_after, array( 'fields' => array( 'items' ) ) ); } }
		else { $updated_menu = get_post( $id ); if ( $updated_menu ) { Animeoid_Control_Undo::commit( 'post', 'replace_navigation', 'wp_navigation', $id, $undo_before, Animeoid_Control_Undo::post_state( $updated_menu ), array( 'fields' => array( 'post_content' ) ) ); } }
		$this->audit->record( 'replace_navigation', $kind . '_navigation', $id, 'success', 'Navigation menu replaced from a reviewed bounded item list.', array( 'item_count' => count( $items ), 'converted_to_custom' => count( $plan['report']['converted_to_custom'] ), 'removed' => count( $plan['report']['removed'] ) ), $this->request_id( $request ) );
		return rest_ensure_response( array( 'kind' => $kind, 'id' => $id, 'fingerprint' => $this->navigation_fingerprint( $kind, $id ), 'item_count' => count( $items ), 'changes' => $plan['report'] ) );
	}

	/** Compare URLs the way a person would: scheme/host case and a trailing slash don't count. */
	public static function same_navigation_url( string $a, string $b ): bool {
		$norm = static function ( string $u ): string {
			$u = trim( $u );
			if ( preg_match( '#^([a-z][a-z0-9+.-]*://[^/?\#]+)(.*)$#i', $u, $m ) ) { $u = strtolower( $m[1] ) . $m[2]; }
			return rtrim( $u, '/' );
		};
		return $norm( $a ) === $norm( $b );
	}

	private static function is_navigation_link_block( array $block ): bool {
		return in_array( (string) ( $block['blockName'] ?? '' ), array( 'core/navigation-link', 'core/navigation-submenu' ), true );
	}

	/**
	 * Editable link blocks in document order (the source_index order list_navigation shows).
	 * Links nested inside other kinds of blocks are not editable here and are left alone.
	 */
	public static function navigation_sources( array $blocks ): array {
		$out = array();
		$walk = static function ( array $blocks, int $depth ) use ( &$walk, &$out ): void {
			foreach ( $blocks as $block ) {
				if ( ! is_array( $block ) || ! self::is_navigation_link_block( $block ) ) { continue; }
				$out[] = array( 'block' => $block, 'depth' => $depth );
				$walk( (array) ( $block['innerBlocks'] ?? array() ), $depth + 1 );
			}
		};
		$walk( $blocks, 0 );
		return $out;
	}

	/** Non-link blocks of one container, each with the number of link blocks before it. */
	private static function anchored_other_blocks( array $blocks ): array {
		$out = array(); $links = 0;
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) { continue; }
			if ( self::is_navigation_link_block( $block ) ) { $links++; continue; }
			if ( null === ( $block['blockName'] ?? null ) && '' === trim( (string) ( $block['innerHTML'] ?? '' ) ) ) { continue; } // whitespace between blocks
			$out[] = array( 'anchor' => $links, 'block' => $block );
		}
		return $out;
	}

	private static function merge_anchored( array $links, array $others ): array {
		$out = array();
		for ( $k = 0; $k <= count( $links ); $k++ ) {
			foreach ( $others as $o ) { if ( $o['anchor'] === $k || ( $k === count( $links ) && $o['anchor'] > $k ) ) { $out[] = $o['block']; } }
			if ( $k < count( $links ) ) { $out[] = $links[ $k ]; }
		}
		return $out;
	}

	/**
	 * Match each requested item to at most one existing item.
	 * Explicit references first (source_index / item_id), then label + URL, then URL, then label.
	 *
	 * @param array $existing list of array{label:string, url:string}
	 * @param array $items    validated items; $explicit_key holds the explicit reference
	 * @return array|WP_Error list of matched existing index (or null) per item, plus how each matched
	 */
	public static function match_navigation_items( array $existing, array $items, string $explicit_key ) {
		$used = array(); $match = array(); $how = array();
		foreach ( $items as $i => $item ) {
			$match[ $i ] = null; $how[ $i ] = 'new';
			if ( ! isset( $item[ $explicit_key ] ) ) { continue; }
			$ref = (int) $item[ $explicit_key ];
			if ( ! array_key_exists( $ref, $existing ) ) {
				return new WP_Error( 'animeoid_control_navigation_item_mismatch', 'source_index' === $explicit_key ? 'source_index ' . $ref . ' does not exist in this menu. Re-read list_navigation.' : 'An item_id does not belong to the selected classic menu.', array( 'status' => 409 ) );
			}
			if ( isset( $used[ $ref ] ) ) {
				return new WP_Error( 'animeoid_control_navigation_duplicate_reference', 'Each existing menu item can be used once. Leave out ' . $explicit_key . ' on copies.', array( 'status' => 400 ) );
			}
			$used[ $ref ] = true; $match[ $i ] = $ref; $how[ $i ] = $explicit_key;
		}
		foreach ( array( 'label_and_url', 'url', 'label' ) as $pass ) {
			foreach ( $items as $i => $item ) {
				if ( null !== $match[ $i ] || isset( $item[ $explicit_key ] ) ) { continue; }
				foreach ( $existing as $e => $row ) {
					if ( isset( $used[ $e ] ) ) { continue; }
					$same_url   = self::same_navigation_url( (string) $row['url'], (string) $item['url'] );
					$same_label = (string) $row['label'] === (string) $item['label'];
					if ( ( 'label_and_url' === $pass && ! ( $same_url && $same_label ) ) || ( 'url' === $pass && ! $same_url ) || ( 'label' === $pass && ! $same_label ) ) { continue; }
					$used[ $e ] = true; $match[ $i ] = $e; $how[ $i ] = $pass; break;
				}
			}
		}
		$unused = array_values( array_diff( array_keys( $existing ), array_keys( $used ) ) );
		return array( 'match' => $match, 'how' => $how, 'unused' => $unused );
	}

	private static function empty_navigation_report(): array {
		return array( 'kept' => array(), 'relabelled' => array(), 'url_changed' => array(), 'converted_to_custom' => array(), 'new' => array(), 'removed' => array(), 'kept_other_blocks' => array(), 'removed_other_blocks' => array() );
	}

	/**
	 * Build the replacement block list. Pure: no WordPress state is read or written.
	 *
	 * @return array{blocks: array, report: array}|WP_Error
	 */
	public static function plan_block_navigation( array $original, array $items ) {
		$sources  = self::navigation_sources( $original );
		$existing = array();
		foreach ( $sources as $s => $source ) { $existing[ $s ] = array( 'label' => (string) ( $source['block']['attrs']['label'] ?? '' ), 'url' => (string) ( $source['block']['attrs']['url'] ?? '' ) ); }
		$matched = self::match_navigation_items( $existing, $items, 'source_index' );
		if ( is_wp_error( $matched ) ) { return $matched; }

		$children = array(); $roots = array();
		foreach ( $items as $i => $item ) {
			$children[ $i ] = array();
			if ( isset( $item['parent_index'] ) ) { $children[ (int) $item['parent_index'] ][] = $i; } else { $roots[] = $i; }
		}
		$report = self::empty_navigation_report();
		$build = static function ( int $i, bool $top ) use ( &$build, $items, $children, $matched, $sources, &$report ): array {
			$item = $items[ $i ];
			$link_children = array();
			foreach ( $children[ $i ] as $c ) { $link_children[] = $build( $c, false ); }
			$src_index = $matched['match'][ $i ];
			$label = (string) $item['label'];
			if ( null === $src_index ) {
				$attrs = array( 'label' => $item['label'], 'type' => 'custom', 'url' => $item['url'], 'kind' => 'custom' );
				$others = array();
				$report['new'][] = $label;
			} else {
				$source = $sources[ $src_index ]['block'];
				$attrs  = (array) ( $source['attrs'] ?? array() );
				if ( (string) ( $attrs['label'] ?? '' ) !== $label ) { $report['relabelled'][] = array( 'from' => (string) ( $attrs['label'] ?? '' ), 'to' => $label ); }
				$attrs['label'] = $item['label'];
				if ( ! self::same_navigation_url( (string) ( $attrs['url'] ?? '' ), (string) $item['url'] ) ) {
					$report['url_changed'][] = array( 'label' => $label, 'from' => (string) ( $attrs['url'] ?? '' ), 'to' => (string) $item['url'] );
					$attrs['url'] = $item['url'];
					if ( isset( $attrs['id'] ) || in_array( (string) ( $attrs['kind'] ?? '' ), array( 'post-type', 'taxonomy' ), true ) ) {
						unset( $attrs['id'] );
						$attrs['type'] = 'custom'; $attrs['kind'] = 'custom';
						$report['converted_to_custom'][] = $label;
					}
				}
				$report['kept'][] = array( 'label' => $label, 'source_index' => $src_index, 'matched_by' => $matched['how'][ $i ] );
				$others = self::anchored_other_blocks( (array) ( $source['innerBlocks'] ?? array() ) );
				foreach ( $others as $o ) { $report['kept_other_blocks'][] = (string) ( $o['block']['blockName'] ?? '' ); }
			}
			$inner = self::merge_anchored( $link_children, $others );
			$name  = $inner ? 'core/navigation-submenu' : 'core/navigation-link';
			// Core uses isTopLevelLink on links and isTopLevelItem on submenus. Leave a
			// kept block's flags alone unless its block type or level changed.
			$same_shape = null !== $src_index && $name === (string) ( $sources[ $src_index ]['block']['blockName'] ?? '' ) && ( 0 === $sources[ $src_index ]['depth'] ) === $top;
			if ( ! $same_shape ) {
				unset( $attrs['isTopLevelLink'], $attrs['isTopLevelItem'] );
				if ( $top ) { $attrs[ 'core/navigation-submenu' === $name ? 'isTopLevelItem' : 'isTopLevelLink' ] = true; }
			}
			return array(
				'blockName'    => $name,
				'attrs'        => $attrs,
				'innerBlocks'  => $inner,
				'innerHTML'    => '',
				'innerContent' => $inner ? array_fill( 0, count( $inner ), null ) : array(),
			);
		};
		$top = array();
		foreach ( $roots as $r ) { $top[] = $build( $r, true ); }
		$top_others = self::anchored_other_blocks( $original );
		foreach ( $top_others as $o ) { $report['kept_other_blocks'][] = (string) ( $o['block']['blockName'] ?? '' ); }
		$blocks = self::merge_anchored( $top, $top_others );

		// Anything that was in an existing submenu we are dropping goes with it.
		foreach ( $matched['unused'] as $u ) {
			$report['removed'][] = array( 'label' => $existing[ $u ]['label'], 'url' => $existing[ $u ]['url'], 'source_index' => $u );
			foreach ( self::anchored_other_blocks( (array) ( $sources[ $u ]['block']['innerBlocks'] ?? array() ) ) as $o ) { $report['removed_other_blocks'][] = (string) ( $o['block']['blockName'] ?? '' ); }
		}
		return array( 'blocks' => $blocks, 'report' => $report );
	}

	/**
	 * Build wp_update_nav_menu_item() arguments for each requested item. Pure.
	 *
	 * @param array $current menu item objects from wp_get_nav_menu_items()
	 * @return array{rows: array, remove_ids: int[], report: array}|WP_Error
	 */
	public static function plan_classic_navigation( array $current, array $items ) {
		$by_id = array(); $existing = array();
		foreach ( $current as $obj ) { $by_id[ (int) $obj->ID ] = $obj; $existing[ (int) $obj->ID ] = array( 'label' => (string) $obj->title, 'url' => (string) $obj->url ); }
		$matched = self::match_navigation_items( $existing, $items, 'item_id' );
		if ( is_wp_error( $matched ) ) { return $matched; }
		$rows = array(); $report = self::empty_navigation_report();
		foreach ( $items as $i => $item ) {
			$label = (string) $item['label'];
			$base = array( 'menu-item-status' => 'publish', 'menu-item-position' => $i + 1 );
			$item_id = $matched['match'][ $i ];
			if ( null === $item_id ) {
				$args = $base + array( 'menu-item-title' => $label, 'menu-item-url' => (string) $item['url'], 'menu-item-type' => 'custom' );
				$report['new'][] = $label;
				$item_id = 0;
			} else {
				$obj = $by_id[ $item_id ];
				$type = (string) ( $obj->type ?? 'custom' );
				$url_changed = ! self::same_navigation_url( (string) $obj->url, (string) $item['url'] );
				$convert = $url_changed && 'custom' !== $type;
				$args = $base + array(
					'menu-item-type'        => $convert ? 'custom' : $type,
					'menu-item-object'      => $convert ? '' : (string) ( $obj->object ?? '' ),
					'menu-item-object-id'   => $convert ? 0 : (int) ( $obj->object_id ?? 0 ),
					'menu-item-description' => (string) ( $obj->description ?? '' ),
					'menu-item-attr-title'  => (string) ( $obj->attr_title ?? '' ),
					'menu-item-target'      => (string) ( $obj->target ?? '' ),
					'menu-item-classes'     => implode( ' ', array_filter( array_map( 'strval', (array) ( $obj->classes ?? array() ) ) ) ),
					'menu-item-xfn'         => (string) ( $obj->xfn ?? '' ),
				);
				// Linked items store an empty URL (WordPress derives it) and an empty
				// title while they follow the page or term name; keep it that way.
				$args['menu-item-url'] = ( 'custom' === $type || $convert ) ? (string) $item['url'] : '';
				$follows_object_title = ! $convert && 'custom' !== $type && '' === (string) ( $obj->post_title ?? '' ) && $label === (string) $obj->title;
				$args['menu-item-title'] = $follows_object_title ? '' : $label;
				if ( $label !== (string) $obj->title ) { $report['relabelled'][] = array( 'from' => (string) $obj->title, 'to' => $label ); }
				if ( $url_changed ) { $report['url_changed'][] = array( 'label' => $label, 'from' => (string) $obj->url, 'to' => (string) $item['url'] ); }
				if ( $convert ) { $report['converted_to_custom'][] = $label; }
				$report['kept'][] = array( 'label' => $label, 'item_id' => $item_id, 'matched_by' => $matched['how'][ $i ] );
			}
			$rows[ $i ] = array( 'item_id' => $item_id, 'args' => $args, 'parent_index' => isset( $item['parent_index'] ) ? (int) $item['parent_index'] : null );
		}
		$remove = array();
		foreach ( $matched['unused'] as $u ) { $remove[] = (int) $u; $report['removed'][] = array( 'label' => $existing[ $u ]['label'], 'url' => $existing[ $u ]['url'], 'item_id' => (int) $u ); }
		return array( 'rows' => $rows, 'remove_ids' => $remove, 'report' => $report );
	}

	public function delete_navigation( WP_REST_Request $request ) {
		if ( ! filter_var( $request->get_param( 'confirm' ), FILTER_VALIDATE_BOOLEAN ) ) { return new WP_Error( 'animeoid_control_confirmation_required', 'Set confirm=true after reviewing the menu to delete.', array( 'status' => 409 ) ); }
		$kind = sanitize_key( (string) $request['kind'] ); $id = absint( $request['id'] );
		$check = $this->check_navigation_fingerprint( $request, $kind, $id ); if ( is_wp_error( $check ) ) { return $check; }
		$approval = Animeoid_Control_Security::require_approval( 'delete_navigation', $request->get_params() ); if ( is_wp_error( $approval ) ) { return $approval; }
		if ( 'classic' === $kind ) {
			$result = wp_delete_nav_menu( $id ); if ( is_wp_error( $result ) || false === $result ) { return is_wp_error( $result ) ? $result : new WP_Error( 'animeoid_control_delete_failed', 'Classic menu could not be deleted.', array( 'status' => 500 ) ); }
		} elseif ( 'block' === $kind ) {
			$menu = get_post( $id ); if ( ! $menu || 'wp_navigation' !== $menu->post_type ) { return new WP_Error( 'animeoid_control_not_found', 'Block navigation menu not found.', array( 'status' => 404 ) ); }
			if ( ! wp_delete_post( $id, true ) ) { return new WP_Error( 'animeoid_control_delete_failed', 'Block navigation menu could not be deleted.', array( 'status' => 500 ) ); }
		} else { return new WP_Error( 'animeoid_control_navigation_kind', 'kind must be classic or block.', array( 'status' => 400 ) ); }
		$this->audit->record( 'delete_navigation', $kind . '_navigation', $id, 'success', 'Navigation menu permanently deleted after owner approval.', array(), $this->request_id( $request ) );
		return rest_ensure_response( array( 'kind' => $kind, 'id' => $id, 'deleted' => true ) );
	}


	public function add_navigation_item( WP_REST_Request $request ) {
		if ( ! filter_var( $request->get_param( 'confirm' ), FILTER_VALIDATE_BOOLEAN ) ) {
			return new WP_Error( 'animeoid_control_confirmation_required', 'Set confirm=true to change the live navigation.', array( 'status' => 409 ) );
		}

		$navigation_id = absint( $request['id'] );
		$menu          = get_post( $navigation_id );
		if ( ! $menu || 'wp_navigation' !== $menu->post_type ) {
			return new WP_Error( 'animeoid_control_not_found', 'Block navigation menu not found.', array( 'status' => 404 ) );
		}

		$label = sanitize_text_field( (string) $request->get_param( 'label' ) );
		$url   = esc_url_raw( (string) $request->get_param( 'url' ) );
		if ( '' === $label || '' === $url ) {
			return new WP_Error( 'animeoid_control_navigation_fields', 'A label and valid URL are required.', array( 'status' => 400 ) );
		}

		$blocks = parse_blocks( $menu->post_content );
		$undo_before = Animeoid_Control_Undo::post_state( $menu );
		foreach ( $blocks as $block ) {
			if ( 'core/navigation-link' === ( $block['blockName'] ?? '' ) && $label === ( $block['attrs']['label'] ?? '' ) ) {
				return new WP_Error( 'animeoid_control_duplicate_navigation', 'A top-level navigation item with this label already exists.', array( 'status' => 409 ) );
			}
		}

		$new_block = array(
			'blockName'    => 'core/navigation-link',
			'attrs'        => array(
				'label'          => $label,
				'type'           => 'custom',
				'url'            => $url,
				'kind'           => 'custom',
				'isTopLevelLink' => true,
			),
			'innerBlocks'  => array(),
			'innerHTML'    => '',
			'innerContent' => array(),
		);

		$after_label = sanitize_text_field( (string) $request->get_param( 'after_label' ) );
		$insert_at   = count( $blocks );
		if ( '' !== $after_label ) {
			foreach ( $blocks as $index => $block ) {
				if ( $after_label === ( $block['attrs']['label'] ?? '' ) ) {
					$insert_at = $index + 1;
					break;
				}
			}
		}
		array_splice( $blocks, $insert_at, 0, array( $new_block ) );

		$result = wp_update_post(
			array(
				'ID'           => $navigation_id,
				'post_content' => wp_slash( serialize_blocks( $blocks ) ),
			),
			true
		);
		if ( is_wp_error( $result ) ) {
			$this->log_error( 'add_navigation_item', $result, $request, $navigation_id );
			return $result;
		}
		$updated_menu = get_post( $navigation_id ); if ( $updated_menu ) { Animeoid_Control_Undo::commit( 'post', 'add_navigation_item', 'wp_navigation', $navigation_id, $undo_before, Animeoid_Control_Undo::post_state( $updated_menu ), array( 'fields' => array( 'post_content' ) ) ); }

		$this->audit->record( 'add_navigation_item', 'wp_navigation', $navigation_id, 'success', 'Navigation item added.', array( 'label' => $label, 'url' => $url, 'after_label' => $after_label ), $this->request_id( $request ) );
		return $this->list_navigation();
	}

	public function clear_cache( WP_REST_Request $request ) {
		if ( ! filter_var( $request->get_param( 'confirm' ), FILTER_VALIDATE_BOOLEAN ) ) {
			return new WP_Error( 'animeoid_control_confirmation_required', 'Set confirm=true to clear temporary cached files.', array( 'status' => 409 ) );
		}

		return rest_ensure_response( Animeoid_Control_Cache::purge() );
	}

	public function audit_log( WP_REST_Request $request ): WP_REST_Response {
		return rest_ensure_response( array( 'items' => $this->audit->recent( absint( $request->get_param( 'limit' ) ?: 50 ) ) ) );
	}


	private function managed_post_type( string $type ) {
		$type = sanitize_key( $type ?: 'post' );
		$protected = array(
			'attachment', 'revision', 'nav_menu_item', 'custom_css', 'customize_changeset', 'oembed_cache',
			'user_request', 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation', 'wp_global_styles', 'wp_font_family', 'wp_font_face',
		);
		if ( '' === $type || in_array( $type, $protected, true ) ) {
			return new WP_Error( 'animeoid_control_post_type_forbidden', 'This WordPress content type is reserved and cannot be managed through the content tools.', array( 'status' => 403 ) );
		}
		$object = get_post_type_object( $type );
		if ( ! $object ) {
			return new WP_Error( 'animeoid_control_post_type_not_found', 'The requested WordPress content type does not exist.', array( 'status' => 404 ) );
		}
		if ( ! in_array( $type, array( 'post', 'page' ), true ) && ( ! empty( $object->_builtin ) || empty( $object->show_ui ) ) ) {
			return new WP_Error( 'animeoid_control_post_type_forbidden', 'Only posts, pages, and custom post types exposed in the WordPress admin UI can be managed.', array( 'status' => 403 ) );
		}
		return $object;
	}

	/** Assign only an existing user who can edit this content type. */
	private function validated_post_author( $requested, WP_Post_Type $type_object ) {
		$parsed = filter_var( $requested, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		if ( false === $parsed ) {
			return new WP_Error( 'animeoid_control_invalid_author', 'author_id must be an existing positive user ID.', array( 'status' => 400 ) );
		}
		$author_id = (int) $parsed;
		$author = get_userdata( $author_id );
		if ( ! $author || ! user_can( $author, $type_object->cap->edit_posts ) ) {
			return new WP_Error( 'animeoid_control_invalid_author', 'The selected user cannot author this content type.', array( 'status' => 400 ) );
		}
		if ( $author_id !== get_current_user_id() && ! current_user_can( $type_object->cap->edit_others_posts ) ) {
			return new WP_Error( 'animeoid_control_author_forbidden', 'Changing authorship to another user requires permission to edit others’ content.', array( 'status' => 403 ) );
		}
		return $author_id;
	}

	/** Enforce same-type page hierarchy, readable parent and no cycles. */
	private function validated_post_parent( $requested, WP_Post_Type $type_object, int $post_id ) {
		$parsed = filter_var( $requested, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );
		if ( ! $type_object->hierarchical || false === $parsed ) {
			return new WP_Error( 'animeoid_control_invalid_parent', 'parent_id is supported only for a hierarchical content type and must be a nonnegative integer.', array( 'status' => 400 ) );
		}
		$parent_id = (int) $parsed;
		if ( 0 === $parent_id ) { return 0; }
		$parent = get_post( $parent_id );
		if ( ! $parent || $parent->post_type !== $type_object->name || 'trash' === $parent->post_status || ! current_user_can( 'read_post', $parent_id ) ) {
			return new WP_Error( 'animeoid_control_invalid_parent', 'Choose a readable parent of the same content type.', array( 'status' => 400 ) );
		}
		if ( $post_id && ( $post_id === $parent_id || in_array( $post_id, get_post_ancestors( $parent ), true ) ) ) {
			return new WP_Error( 'animeoid_control_parent_cycle', 'A page cannot be placed beneath itself or its descendants.', array( 'status' => 409 ) );
		}
		return $parent_id;
	}

	private function post_fingerprint( WP_Post $post ): string {
		return hash(
			'sha256',
			wp_json_encode(
				array(
					'id'           => (int) $post->ID,
					'type'         => (string) $post->post_type,
					'status'       => (string) $post->post_status,
					'title'        => (string) $post->post_title,
					'content'      => (string) $post->post_content,
					'excerpt'      => (string) $post->post_excerpt,
					'slug'         => (string) $post->post_name,
					'author_id'    => (int) $post->post_author,
					'parent_id'    => (int) $post->post_parent,
					'modified_gmt' => (string) $post->post_modified_gmt,
				)
			)
		);
	}

	private function check_expected_fingerprint( WP_REST_Request $request, WP_Post $post, bool $required ) {
		$expected = strtolower( trim( (string) $request->get_param( 'expected_fingerprint' ) ) );
		if ( '' === $expected ) {
			return $required ? new WP_Error( 'animeoid_control_fingerprint_required', 'expected_fingerprint is required. Re-read the item and retry with its current fingerprint.', array( 'status' => 428 ) ) : true;
		}
		if ( ! preg_match( '/^[a-f0-9]{64}$/', $expected ) ) {
			return new WP_Error( 'animeoid_control_invalid_fingerprint', 'expected_fingerprint must be a 64-character SHA-256 value.', array( 'status' => 400 ) );
		}
		$current = $this->post_fingerprint( $post );
		if ( ! hash_equals( $current, $expected ) ) {
			return new WP_Error( 'animeoid_control_stale_content', 'The content changed after it was read. Re-read it before writing.', array( 'status' => 409, 'current_fingerprint' => $current ) );
		}
		return true;
	}

	private function resolve_status( WP_REST_Request $request, string $fallback = 'draft' ) {
		$status  = sanitize_key( (string) ( $request->get_param( 'status' ) ?: $fallback ) );
		$allowed = array( 'draft', 'pending', 'publish', 'future', 'private' );
		if ( ! in_array( $status, $allowed, true ) ) {
			return new WP_Error( 'animeoid_control_invalid_status', 'Unsupported post status.', array( 'status' => 400 ) );
		}

		if ( in_array( $status, array( 'publish', 'future', 'private' ), true ) && ! filter_var( $request->get_param( 'confirm_publish' ), FILTER_VALIDATE_BOOLEAN ) ) {
			return new WP_Error( 'animeoid_control_confirmation_required', 'Set confirm_publish=true to make this content non-draft.', array( 'status' => 409 ) );
		}

		return $status;
	}

	private function verify_saved_schedule( int $id, string $expected_status, array $dates, WP_REST_Request $request ) {
		if ( 'future' !== $expected_status ) { return true; }
		clean_post_cache( $id ); $saved = get_post( $id );
		if ( $saved && 'future' === $saved->post_status && ( empty( $dates['post_date_gmt'] ) || $saved->post_date_gmt === $dates['post_date_gmt'] ) ) { return true; }
		// A third-party save hook may have overridden scheduling. Stop and report the mismatch.
		$rollback = wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ), true );
		$error = new WP_Error( 'animeoid_control_schedule_mismatch', 'WordPress did not retain the requested schedule. Check this post before retrying; a draft fallback was attempted.', array( 'status' => 409, 'post_id' => $id, 'draft_fallback_succeeded' => ! is_wp_error( $rollback ) && 'draft' === get_post_status( $id ) ) );
		$this->log_error( 'schedule_verification', $error, $request, $id );
		return $error;
	}

	private function scheduled_dates( WP_REST_Request $request, string $status, ?WP_Post $existing = null ) {
		$raw = (string) $request->get_param( 'date_gmt' );
		if ( '' === $raw ) {
			if ( 'future' === $status && ( ! $existing || strtotime( $existing->post_date_gmt . ' UTC' ) <= time() + 60 ) ) { return new WP_Error( 'animeoid_control_schedule_date_required', 'Scheduled posts require date_gmt in the future, for example 2026-12-01T10:00:00Z.', array( 'status' => 400 ) ); }
			return array();
		}
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:s\Z', $raw, new DateTimeZone( 'UTC' ) );
		if ( ! $date || $date->format( 'Y-m-d\TH:i:s\Z' ) !== $raw || ( 'future' === $status && $date->getTimestamp() <= time() + 60 ) ) { return new WP_Error( 'animeoid_control_invalid_date', 'Use a valid UTC date_gmt in ISO 8601 format; scheduling requires a future time.', array( 'status' => 400 ) ); }
		$gmt = $date->format( 'Y-m-d H:i:s' );
		return array( 'post_date_gmt' => $gmt, 'post_date' => get_date_from_gmt( $gmt ), 'edit_date' => true );
	}


	private function prepare_post_summary( WP_Post $post ): array {
		return array(
			'id'             => $post->ID,
			'type'           => $post->post_type,
			'author_id'      => (int) $post->post_author,
			'parent_id'      => (int) $post->post_parent,
			'status'         => $post->post_status,
			'title'          => get_the_title( $post ),
			'excerpt'        => $post->post_excerpt,
			'date'           => get_post_time( DATE_ATOM, false, $post ),
			'modified'       => get_post_modified_time( DATE_ATOM, false, $post ),
			'url'            => get_permalink( $post ),
			'featured_media' => (int) get_post_thumbnail_id( $post ),
			'fingerprint'    => $this->post_fingerprint( $post ),
			'seo'            => $this->seo_data( $post->ID ),
		);
	}


	private function prepare_post_full( WP_Post $post ): array {
		$data = $this->prepare_post_summary( $post );
		$data['slug']    = $post->post_name;
		$data['content'] = $post->post_content;
		return $data;
	}


	private function prepare_revision( WP_Post $revision, bool $include_content ): array {
		$data = array(
			'id'          => (int) $revision->ID,
			'parent_id'   => (int) $revision->post_parent,
			'author_id'   => (int) $revision->post_author,
			'date'        => get_post_time( DATE_ATOM, false, $revision ),
			'modified'    => get_post_modified_time( DATE_ATOM, false, $revision ),
			'title'       => (string) $revision->post_title,
			'excerpt'     => (string) $revision->post_excerpt,
			'fingerprint' => $this->post_fingerprint( $revision ),
		);
		if ( $include_content ) {
			$data['content'] = (string) $revision->post_content;
		}
		return $data;
	}


	private function seo_data( int $post_id ): array {
		$score_raw = get_post_meta( $post_id, 'rank_math_seo_score', true );
		$score = '' !== (string) $score_raw && is_numeric( $score_raw ) ? (int) $score_raw : null;
		return array(
			'seo_title'        => (string) get_post_meta( $post_id, 'rank_math_title', true ),
			'meta_description' => (string) get_post_meta( $post_id, 'rank_math_description', true ),
			'focus_keyword'    => (string) get_post_meta( $post_id, 'rank_math_focus_keyword', true ),
			'score'            => $score,
			'score_stored'     => null !== $score,
		);
	}

	private function supported_image_extensions(): array {
		return array(
			'image/jpeg' => 'jpg',
			'image/png'  => 'png',
			'image/gif'  => 'gif',
			'image/webp' => 'webp',
			'image/avif' => 'avif',
		);
	}

	private function validate_media_parent( int $post_id ) {
		if ( ! $post_id ) { return true; }
		if ( ! get_post( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error( 'animeoid_control_invalid_parent', 'You cannot attach media to this content item.', array( 'status' => 403 ) );
		}
		return true;
	}

	/**
	 * Validate, optionally transform, and sideload a local temporary image.
	 * The path is created internally and is never accepted as a tool argument.
	 */
	private function finalize_local_image_upload( string $source_path, WP_REST_Request $request, string $source_kind, bool $preserve_source ) {
		if ( ! is_file( $source_path ) ) {
			return new WP_Error( 'animeoid_control_upload_missing', 'The temporary image upload no longer exists.', array( 'status' => 410 ) );
		}
		$source_bytes = filesize( $source_path );
		if ( false === $source_bytes || $source_bytes < 1 || $source_bytes > self::MAX_IMAGE_BYTES ) {
			return new WP_Error( 'animeoid_control_image_too_large', 'The image must be between 1 byte and 10 MB.', array( 'status' => 413 ) );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$mime       = wp_get_image_mime( $source_path );
		$extensions = $this->supported_image_extensions();
		$dimensions = wp_getimagesize( $source_path );
		if ( ! is_string( $mime ) || ! isset( $extensions[ $mime ] ) || ! $dimensions || empty( $dimensions[0] ) || empty( $dimensions[1] ) || (int) $dimensions[0] * (int) $dimensions[1] > 40000000 ) {
			return new WP_Error( 'animeoid_control_invalid_image', 'Use a valid JPEG, PNG, GIF, WebP, or AVIF raster image of at most 40 megapixels.', array( 'status' => 415 ) );
		}
		$declared_mime = strtolower( sanitize_mime_type( (string) $request->get_param( 'mime_type' ) ) );
		if ( '' !== $declared_mime && ! hash_equals( $mime, $declared_mime ) ) {
			return new WP_Error( 'animeoid_control_mime_mismatch', 'The declared MIME type does not match the image bytes.', array( 'status' => 415, 'detected_mime' => $mime ) );
		}
		$parent = absint( $request->get_param( 'post_id' ) );
		$parent_check = $this->validate_media_parent( $parent );
		if ( is_wp_error( $parent_check ) ) { return $parent_check; }

		$max_width       = min( 8192, absint( $request->get_param( 'max_width' ) ) );
		$max_height      = min( 8192, absint( $request->get_param( 'max_height' ) ) );
		$convert_to_webp = filter_var( $request->get_param( 'convert_to_webp' ), FILTER_VALIDATE_BOOLEAN );
		$needs_resize    = ( $max_width && (int) $dimensions[0] > $max_width ) || ( $max_height && (int) $dimensions[1] > $max_height );
		if ( 'image/gif' === $mime && ( $needs_resize || $convert_to_webp ) ) {
			return new WP_Error( 'animeoid_control_animated_image_transform', 'GIF transformation is disabled because it can silently discard animation. Upload it without resize/WebP conversion.', array( 'status' => 409 ) );
		}

		$working_path = $source_path;
		$target_mime  = $convert_to_webp ? 'image/webp' : $mime;
		$transformed  = false;
		if ( $needs_resize || $convert_to_webp ) {
			$editor = wp_get_image_editor( $source_path );
			if ( is_wp_error( $editor ) ) {
				return new WP_Error( 'animeoid_control_image_editor_unavailable', 'WordPress cannot edit this image on the current server.', array( 'status' => 501 ) );
			}
			if ( $needs_resize ) {
				$resized = $editor->resize( $max_width ?: null, $max_height ?: null, false );
				if ( is_wp_error( $resized ) ) { return $resized; }
			}
			if ( $convert_to_webp ) {
				$quality_result = $editor->set_quality( max( 40, min( 95, absint( $request->get_param( 'webp_quality' ) ?: 82 ) ) ) );
				if ( is_wp_error( $quality_result ) ) { return $quality_result; }
			}
			$output = wp_tempnam( 'animeoid-control-render.' . $extensions[ $target_mime ] );
			if ( ! $output ) {
				return new WP_Error( 'animeoid_control_temp_failed', 'Could not create the transformed image file.', array( 'status' => 500 ) );
			}
			$saved = $editor->save( $output, $target_mime );
			if ( is_wp_error( $saved ) || ! is_array( $saved ) || empty( $saved['path'] ) || ! is_file( $saved['path'] ) ) {
				if ( is_file( $output ) ) { wp_delete_file( $output ); }
				return is_wp_error( $saved ) ? $saved : new WP_Error( 'animeoid_control_image_transform_failed', 'WordPress could not save the transformed image.', array( 'status' => 500 ) );
			}
			$working_path = (string) $saved['path'];
			$transformed  = true;
		} elseif ( $preserve_source ) {
			$working_path = wp_tempnam( 'animeoid-control-sideload.' . $extensions[ $target_mime ] );
			if ( ! $working_path || ! copy( $source_path, $working_path ) ) {
				if ( $working_path && is_file( $working_path ) ) { wp_delete_file( $working_path ); }
				return new WP_Error( 'animeoid_control_temp_failed', 'Could not prepare the verified image for WordPress.', array( 'status' => 500 ) );
			}
		}

		$filename = sanitize_file_name( (string) ( $request->get_param( 'filename' ) ?: 'animeoid-image' ) );
		$basename = sanitize_file_name( (string) pathinfo( $filename, PATHINFO_FILENAME ) );
		if ( '' === $basename ) { $basename = 'animeoid-image'; }
		$filename = $basename . '.' . $extensions[ $target_mime ];
		$file     = array( 'name' => $filename, 'tmp_name' => $working_path );
		$title    = sanitize_text_field( (string) $request->get_param( 'title' ) );
		$media_id = media_handle_sideload( $file, $parent, $title );
		if ( is_wp_error( $media_id ) ) {
			if ( is_file( $working_path ) ) { wp_delete_file( $working_path ); }
			return $media_id;
		}
		if ( $working_path !== $source_path && is_file( $source_path ) && ! $preserve_source ) {
			wp_delete_file( $source_path );
		}
		if ( $request->has_param( 'alt_text' ) ) {
			update_post_meta( $media_id, '_wp_attachment_image_alt', sanitize_text_field( (string) $request->get_param( 'alt_text' ) ) );
		}
		$attached_path = get_attached_file( $media_id );
		$metadata      = wp_get_attachment_metadata( $media_id );
		$result        = $this->prepare_media( $media_id );
		$result['checksum_sha256'] = is_string( $attached_path ) && is_file( $attached_path ) ? hash_file( 'sha256', $attached_path ) : '';
		$result['file_size']       = is_string( $attached_path ) && is_file( $attached_path ) ? (int) filesize( $attached_path ) : 0;
		$result['source']          = $source_kind;
		$result['transformation']  = array(
			'applied'           => $transformed,
			'resized'           => $needs_resize,
			'converted_to_webp' => $convert_to_webp,
			'original_width'    => (int) $dimensions[0],
			'original_height'   => (int) $dimensions[1],
			'final_width'       => (int) ( $metadata['width'] ?? $result['width'] ),
			'final_height'      => (int) ( $metadata['height'] ?? $result['height'] ),
		);
		return $result;
	}

	private function media_upload_key( string $upload_id ): string {
		return 'animeoid_media_upload_' . $upload_id;
	}

	private function media_upload_receipt_key( string $upload_id ): string {
		return 'animeoid_media_receipt_' . $upload_id;
	}

	private function media_upload_index_key(): string {
		return 'animeoid_media_index_' . substr( hash( 'sha256', get_current_user_id() . '|' . (string) Animeoid_Control_Security::$client_id ), 0, 32 );
	}

	private function media_upload_index(): array {
		$index = get_transient( $this->media_upload_index_key() );
		return is_array( $index ) ? $index : array();
	}

	private function save_media_upload_index( array $index ): void {
		set_transient( $this->media_upload_index_key(), $index, self::MEDIA_UPLOAD_TTL );
	}

	private function validate_media_upload_actor( array $session ) {
		if ( (int) ( $session['user_id'] ?? 0 ) !== get_current_user_id() || ! hash_equals( (string) ( $session['client_id'] ?? '' ), (string) Animeoid_Control_Security::$client_id ) ) {
			return new WP_Error( 'animeoid_control_upload_forbidden', 'This temporary upload belongs to another authenticated user or client.', array( 'status' => 403 ) );
		}
		return true;
	}

	private function get_media_upload_session( string $upload_id ) {
		if ( ! preg_match( '/^[a-f0-9]{32}$/', $upload_id ) ) {
			return new WP_Error( 'animeoid_control_invalid_upload_id', 'A valid upload_id is required.', array( 'status' => 400 ) );
		}
		$session = get_transient( $this->media_upload_key( $upload_id ) );
		if ( ! is_array( $session ) || (int) ( $session['expires_at'] ?? 0 ) <= time() ) {
			if ( is_array( $session ) && ! empty( $session['path'] ) && is_file( $session['path'] ) ) { wp_delete_file( $session['path'] ); }
			delete_transient( $this->media_upload_key( $upload_id ) );
			return new WP_Error( 'animeoid_control_upload_expired', 'The temporary media upload was not found or expired.', array( 'status' => 410 ) );
		}
		$bound = $this->validate_media_upload_actor( $session );
		return is_wp_error( $bound ) ? $bound : $session;
	}

	private function delete_media_upload_session( string $upload_id, bool $delete_file ): void {
		$session = get_transient( $this->media_upload_key( $upload_id ) );
		if ( $delete_file && is_array( $session ) && ! empty( $session['path'] ) && is_file( $session['path'] ) ) {
			wp_delete_file( $session['path'] );
		}
		delete_transient( $this->media_upload_key( $upload_id ) );
		$index = $this->media_upload_index();
		unset( $index[ $upload_id ] );
		$this->save_media_upload_index( $index );
	}

	private function cleanup_media_upload_sessions(): void {
		$index = $this->media_upload_index();
		$clean = array();
		foreach ( $index as $upload_id => $expires_at ) {
			$session = get_transient( $this->media_upload_key( (string) $upload_id ) );
			if ( ! is_array( $session ) || (int) $expires_at <= time() ) {
				if ( is_array( $session ) && ! empty( $session['path'] ) && is_file( $session['path'] ) ) { wp_delete_file( $session['path'] ); }
				delete_transient( $this->media_upload_key( (string) $upload_id ) );
				continue;
			}
			$clean[ (string) $upload_id ] = (int) $expires_at;
		}
		$this->save_media_upload_index( $clean );
	}

	private function prepare_media( int $media_id ): array {
		$metadata = wp_get_attachment_metadata( $media_id );
		return array(
			'id'        => $media_id,
			'title'     => get_the_title( $media_id ),
			'alt_text'  => (string) get_post_meta( $media_id, '_wp_attachment_image_alt', true ),
			'caption'   => (string) wp_get_attachment_caption( $media_id ),
			'mime_type' => (string) get_post_mime_type( $media_id ),
			'url'       => (string) wp_get_attachment_url( $media_id ),
			'width'     => (int) ( $metadata['width'] ?? 0 ),
			'height'    => (int) ( $metadata['height'] ?? 0 ),
			'parent_id' => (int) wp_get_post_parent_id( $media_id ),
		);
	}

	/**
	 * Flatten a block menu for list_navigation. source_index (and parent_source_index)
	 * follow navigation_sources(), so a replace_navigation item can point back at
	 * the exact block it should keep. Links inside other kinds of blocks are listed
	 * with editable=false; replace_navigation leaves those containers untouched.
	 */
	public static function collect_navigation_items( array $blocks, array &$items, int $depth = 0, bool $editable = true, ?int $parent = null, ?int &$counter = null ): void {
		if ( null === $counter ) { $counter = 0; }
		foreach ( $blocks as $block ) {
			$name = (string) ( $block['blockName'] ?? '' );
			$is_link = in_array( $name, array( 'core/navigation-link', 'core/navigation-submenu' ), true );
			$this_index = null;
			if ( $is_link ) {
				$attrs = (array) ( $block['attrs'] ?? array() );
				$row = array(
					'label' => (string) ( $attrs['label'] ?? '' ),
					'url'   => (string) ( $attrs['url'] ?? '' ),
					'type'  => (string) ( $attrs['type'] ?? '' ),
					'id'    => absint( $attrs['id'] ?? 0 ),
					'depth' => $depth,
					'block' => $name,
					'kind'  => (string) ( $attrs['kind'] ?? '' ),
					'linked_to_content' => isset( $attrs['id'] ),
					'class_name' => (string) ( $attrs['className'] ?? '' ),
					'opens_in_new_tab' => ! empty( $attrs['opensInNewTab'] ),
					'editable' => $editable,
				);
				if ( $editable ) {
					$this_index = $counter++;
					$row['source_index'] = $this_index;
					$row['parent_source_index'] = $parent;
				}
				$items[] = $row;
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				self::collect_navigation_items( $block['innerBlocks'], $items, $depth + 1, $editable && $is_link, $is_link ? $this_index : null, $counter );
			}
		}
	}

	/** Top-level blocks that are not links (search, social icons, page list...). replace_navigation keeps them. */
	public static function navigation_other_blocks( array $blocks ): array {
		$out = array();
		foreach ( self::anchored_other_blocks( $blocks ) as $o ) {
			$out[] = array( 'block' => (string) ( $o['block']['blockName'] ?? 'html' ), 'after_link_count' => $o['anchor'] );
		}
		return $out;
	}


	private function navigation_fingerprint( string $kind, int $id ): string {
		if ( 'block' === $kind ) {
			$menu = get_post( $id );
			if ( ! $menu || 'wp_navigation' !== $menu->post_type ) { return ''; }
			$state = array( 'kind' => 'block', 'id' => $id, 'title' => $menu->post_title, 'status' => $menu->post_status, 'content' => $menu->post_content, 'modified_gmt' => $menu->post_modified_gmt );
		} elseif ( 'classic' === $kind ) {
			$menu = wp_get_nav_menu_object( $id ); if ( ! $menu ) { return ''; }
			$items = array();
			foreach ( (array) wp_get_nav_menu_items( $id, array( 'post_status' => 'publish,draft' ) ) as $item ) {
				$items[] = array( 'id' => (int) $item->ID, 'title' => (string) $item->title, 'url' => (string) $item->url, 'type' => (string) $item->type, 'object' => (string) $item->object, 'object_id' => (int) $item->object_id, 'parent' => (int) $item->menu_item_parent, 'order' => (int) $item->menu_order );
			}
			$state = array( 'kind' => 'classic', 'id' => $id, 'name' => (string) $menu->name, 'items' => $items );
		} else { return ''; }
		return hash( 'sha256', wp_json_encode( $state ) );
	}

	private function check_navigation_fingerprint( WP_REST_Request $request, string $kind, int $id ) {
		if ( ! in_array( $kind, array( 'classic', 'block' ), true ) ) { return new WP_Error( 'animeoid_control_navigation_kind', 'kind must be classic or block.', array( 'status' => 400 ) ); }
		$current = $this->navigation_fingerprint( $kind, $id );
		if ( '' === $current ) { return new WP_Error( 'animeoid_control_not_found', 'Navigation menu not found.', array( 'status' => 404 ) ); }
		$expected = strtolower( trim( (string) $request->get_param( 'expected_fingerprint' ) ) );
		if ( ! preg_match( '/^[a-f0-9]{64}$/', $expected ) ) { return new WP_Error( 'animeoid_control_invalid_fingerprint', 'A valid expected_fingerprint from list_navigation is required.', array( 'status' => 428 ) ); }
		if ( ! hash_equals( $current, $expected ) ) { return new WP_Error( 'animeoid_control_stale_navigation', 'The menu changed after it was read. Re-read list_navigation before modifying it.', array( 'status' => 409, 'current_fingerprint' => $current ) ); }
		return true;
	}

	public static function validated_navigation_items( $raw ) {
		if ( ! is_array( $raw ) || count( $raw ) > 100 ) { return new WP_Error( 'animeoid_control_navigation_items', 'items must be an array containing at most 100 menu items.', array( 'status' => 400 ) ); }
		$out = array();
		foreach ( array_values( $raw ) as $index => $item ) {
			if ( ! is_array( $item ) ) { return new WP_Error( 'animeoid_control_navigation_items', 'Every menu item must be an object.', array( 'status' => 400 ) ); }
			$label = sanitize_text_field( (string) ( $item['label'] ?? '' ) ); $url = esc_url_raw( (string) ( $item['url'] ?? '' ) );
			if ( '' === $label || '' === $url ) { return new WP_Error( 'animeoid_control_navigation_fields', 'Every menu item needs a label and valid URL.', array( 'status' => 400 ) ); }
			$clean = array( 'label' => $label, 'url' => $url );
			if ( isset( $item['item_id'] ) ) { $clean['item_id'] = absint( $item['item_id'] ); }
			if ( isset( $item['source_index'] ) ) { $clean['source_index'] = absint( $item['source_index'] ); }
			if ( isset( $item['parent_index'] ) ) {
				$parent_index = (int) $item['parent_index'];
				if ( $parent_index < 0 || $parent_index >= $index ) { return new WP_Error( 'animeoid_control_navigation_parent', 'parent_index must reference an earlier item.', array( 'status' => 400 ) ); }
				$clean['parent_index'] = $parent_index;
			}
			$out[] = $clean;
		}
		return $out;
	}


	private function request_id( WP_REST_Request $request ): string {
		return sanitize_text_field( (string) $request->get_header( 'x-animeoid-request-id' ) );
	}

	private function log_error( string $action, WP_Error $error, WP_REST_Request $request, int $object_id = 0 ): void {
		$this->audit->record( $action, '', $object_id, 'error', $error->get_error_message(), array( 'error_code' => $error->get_error_code() ), $this->request_id( $request ) );
	}
}
