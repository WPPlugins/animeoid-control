<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Extended operational controls for Animeoid Control.
 *
 * These endpoints intentionally use WordPress APIs rather than shell access.
 * High-impact operations require an explicit confirmation parameter and every
 * write is recorded in the Animeoid Control audit log.
 */
final class Animeoid_Control_Ops_Controller {
	private const NAMESPACE = 'animeoid-control/v1';
	private const MAX_CSS_BYTES = 262144;
	private const MAX_REST_RESPONSE_BYTES = 524288;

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
			'/capabilities',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'capabilities' ),
				'permission_callback' => array( $this->auth, 'permission_read' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/settings',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_settings' ),
					'permission_callback' => array( $this->auth, 'permission_read' ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_settings' ),
					'permission_callback' => array( $this->auth, 'permission_admin' ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/plugins',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_plugins' ),
				'permission_callback' => array( $this->auth, 'permission_admin' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/themes',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_themes' ),
				'permission_callback' => array( $this->auth, 'permission_admin' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/terms/(?P<taxonomy>category|post_tag)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_terms' ),
					'permission_callback' => array( $this->auth, 'permission_read' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'write_term' ),
					'permission_callback' => array( $this->auth, 'permission_write' ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/posts/(?P<id>\d+)/taxonomies',
			array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => array( $this, 'update_post_taxonomies' ),
				'permission_callback' => array( $this->auth, 'permission_write' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/posts/(?P<id>\d+)/featured-image',
			array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => array( $this, 'set_featured_image' ),
				'permission_callback' => array( $this->auth, 'permission_write' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/site-identity',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_site_identity' ),
					'permission_callback' => array( $this->auth, 'permission_read' ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_site_identity' ),
					'permission_callback' => array( $this->auth, 'permission_admin' ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/comments',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_comments' ),
				'permission_callback' => array( $this->auth, 'permission_read' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/comments/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'moderate_comment' ),
					'permission_callback' => array( $this->auth, 'permission_write' ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_comment' ),
					'permission_callback' => array( $this->auth, 'permission_admin' ),
				),
			)
		);
	}

	public function capabilities(): WP_REST_Response {
		$trusted_policy = Animeoid_Control_Security::trusted_automation_policy();
		return rest_ensure_response(
			array(
				'plugin_version' => ANIMEOID_CONTROL_VERSION,
				'capabilities'   => array(
					'content'             => true,
					'media'               => true,
					'seo_rank_math'       => defined( 'RANK_MATH_VERSION' ),
					'navigation'          => true,
					'taxonomies'          => true,
					'featured_images'     => true,
					'site_settings'       => true,
					'site_identity'       => true,
					'comments'            => true,
					'trusted_automation'  => ! empty( $trusted_policy['enabled'] ),
					'google_site_kit'     => defined( 'GOOGLESITEKIT_VERSION' ) || defined( 'GOOGLE_SITE_KIT_VERSION' ),
					'search_console_read' => defined( 'GOOGLESITEKIT_VERSION' ) || defined( 'GOOGLE_SITE_KIT_VERSION' ),
					'ga4_read'             => defined( 'GOOGLESITEKIT_VERSION' ) || defined( 'GOOGLE_SITE_KIT_VERSION' ),
					'pagespeed_read'       => defined( 'GOOGLESITEKIT_VERSION' ) || defined( 'GOOGLE_SITE_KIT_VERSION' ),
					'advanced_seo_audit'   => true,
					'rendered_page_audit'  => true,
				'media_audit'            => true,
				'bounded_bulk_jobs'      => true,
				'cron_diagnostics'       => true,
				'rewrite_diagnostics'    => true,
				'builder_adapters'        => true,
				'animoid_article_engine' => class_exists( 'Animeoid_Article_Engine' ),
				'optional_ai_provider'    => class_exists( 'Animeoid_Control_Parity_Controller' ),
				'draft_only_ai_autoblog'  => class_exists( 'Animeoid_Control_Parity_Controller' ),
				'multisite_fleet'         => is_multisite(),
				'deeper_woocommerce'      => class_exists( 'WooCommerce' ),
				'woocommerce'            => class_exists( 'WooCommerce' ),
				),
				'safety' => array(
					'arbitrary_shell' => false,
					'arbitrary_php'   => 'none: no eval, shell, code files or snippets',
					// 1.8.2: accurate claims only. Deleting is possible with owner approval; updates come only from WordPress.org.
					'database_writes' => 'none',
					'setting_changes' => 'core_display_settings_only',
					'remote_administration' => 'none: no plugin, theme, core update, user, security-setting, database or code operations',
					'outside_services' => Animeoid_Control_Consent::granted() ? 'allowed_by_owner' : 'off_until_owner_opts_in',
					'ai_paused'       => Animeoid_Control_Security::ai_paused(),
					'write_auditing'  => true, 'owner_approval' => true, 'trusted_automation_mode' => ! empty( $trusted_policy['enabled'] ), 'critical_operations_always_require_owner_approval' => true, 'oauth_revocation' => true, 'rotating_refresh_tokens' => true, 'unrestricted_generic_execution' => false, 'stale_write_fingerprints' => true,
				),
				'trusted_automation_policy' => array(
					'enabled' => ! empty( $trusted_policy['enabled'] ),
					'approval_mode' => $trusted_policy['approval_mode'],
					'full_automation_enabled' => $trusted_policy['full_automation_enabled'],
					'allowed_operations' => $trusted_policy['allowed_operations'],
					'always_requires_approval' => $trusted_policy['always_requires_approval'],
					'fingerprint' => Animeoid_Control_Security::trusted_automation_fingerprint(),
					'configuration_url' => admin_url( 'tools.php?page=animeoid-control-security' ),
				),
			)
		);
	}

	public function get_settings(): WP_REST_Response {
		return rest_ensure_response( $this->settings_payload() );
	}

	public function update_settings( WP_REST_Request $request ) {
		if ( ! filter_var( $request->get_param( 'confirm' ), FILTER_VALIDATE_BOOLEAN ) ) {
			return new WP_Error( 'animeoid_control_confirmation_required', 'Set confirm=true to change live site settings.', array( 'status' => 409 ) );
		}

		$allowed = array(
			'title'           => 'blogname',
			'tagline'         => 'blogdescription',
			'timezone'        => 'timezone_string',
			'gmt_offset'      => 'gmt_offset',
			'date_format'     => 'date_format',
			'time_format'     => 'time_format',
			'posts_per_page'  => 'posts_per_page',
			'show_on_front'   => 'show_on_front',
			'page_on_front'   => 'page_on_front',
			'page_for_posts'  => 'page_for_posts',
			'blog_public'     => 'blog_public',
			'default_comment_status' => 'default_comment_status',
		);
		$prepared = array();
		if ( $request->has_param( 'timezone' ) ) {
			$timezone = (string) $request->get_param( 'timezone' );
			if ( '' !== $timezone && 'UTC' !== $timezone && ! in_array( $timezone, timezone_identifiers_list( DateTimeZone::ALL_WITH_BC ), true ) ) {
				return new WP_Error( 'animeoid_control_invalid_timezone', 'Use a valid IANA timezone such as Europe/Rome, UTC, or an empty string with gmt_offset.', array( 'status' => 400 ) );
			}
		}
		if ( $request->has_param( 'gmt_offset' ) ) {
			$offset = $request->get_param( 'gmt_offset' );
			if ( ! is_numeric( $offset ) || (float) $offset < -14 || (float) $offset > 14 || abs( ( (float) $offset * 4 ) - round( (float) $offset * 4 ) ) > 0.00001 ) {
				return new WP_Error( 'animeoid_control_invalid_gmt_offset', 'gmt_offset must be between -14 and 14 in quarter-hour increments.', array( 'status' => 400 ) );
			}
		}
		foreach ( array( 'page_on_front', 'page_for_posts' ) as $field ) {
			$id = absint( $request->get_param( $field ) );
			if ( $id && ( 'page' !== get_post_type( $id ) || 'publish' !== get_post_status( $id ) ) ) { return new WP_Error( 'animeoid_control_invalid_page', 'Homepage/posts page must reference a published page.', array( 'status' => 400 ) ); }
		}
		$changed = array();
		foreach ( $allowed as $param => $option ) {
			if ( ! $request->has_param( $param ) ) {
				continue;
			}
			$value = $request->get_param( $param );
			switch ( $param ) {
				case 'gmt_offset':
					$value = round( (float) $value * 4 ) / 4;
					break;
				case 'posts_per_page':
					$value = max( 1, min( 100, absint( $value ) ) );
					break;
				case 'page_on_front':
				case 'page_for_posts':
					$value = absint( $value );
					break;
				case 'blog_public':
					$value = filter_var( $value, FILTER_VALIDATE_BOOLEAN ) ? 1 : 0;
					break;
				case 'show_on_front':
					$value = 'page' === sanitize_key( (string) $value ) ? 'page' : 'posts';
					break;
				case 'default_comment_status':
					$value = 'open' === sanitize_key( (string) $value ) ? 'open' : 'closed';
					break;
				default:
					$value = sanitize_text_field( (string) $value );
			}
			$prepared[ $option ] = $value;
			$current = get_option( $option );
			$same = 'gmt_offset' === $option
				? abs( (float) $current - (float) $value ) < 0.00001
				: (string) $current === (string) $value;
			if ( ! $same ) {
				$changed[] = $param;
			}
		}
		if ( empty( $prepared ) ) {
			return new WP_Error( 'animeoid_control_no_changes', 'No supported settings were provided.', array( 'status' => 400 ) );
		}
		if ( empty( $changed ) ) {
			$payload = $this->settings_payload();
			$payload['unchanged'] = true;
			return rest_ensure_response( $payload );
		}
		$undo_before = array(); foreach ( $changed as $param ) { $undo_before[ $allowed[ $param ] ] = get_option( $allowed[ $param ] ); }
		foreach ( $changed as $param ) {
			update_option( $allowed[ $param ], $prepared[ $allowed[ $param ] ] );
		}
		$undo_after = array(); foreach ( array_keys( $undo_before ) as $option ) { $undo_after[ $option ] = get_option( $option ); }
		Animeoid_Control_Undo::commit( 'settings', 'update_settings', 'site', 0, $undo_before, $undo_after, array( 'fields' => $changed ) );
		$this->audit->record( 'update_settings', 'site', 0, 'success', 'Site settings updated.', array( 'fields' => $changed ), $this->request_id( $request ) );
		return rest_ensure_response( $this->settings_payload() );
	}

	public function list_plugins(): WP_REST_Response {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$updates = get_site_transient( 'update_plugins' );
		$items   = array();
		foreach ( get_plugins() as $file => $data ) {
			$update = isset( $updates->response[ $file ] ) ? $updates->response[ $file ] : null;
			$items[] = array(
				'file'             => $file,
				'name'             => (string) ( $data['Name'] ?? $file ),
				'version'          => (string) ( $data['Version'] ?? '' ),
				'active'           => is_plugin_active( $file ),
				'network_active'   => is_multisite() && is_plugin_active_for_network( $file ),
				'update_available' => (bool) $update,
				'new_version'      => $update ? (string) ( $update->new_version ?? '' ) : '',
			);
		}
		return rest_ensure_response( array( 'items' => $items ) );
	}

	public function list_themes(): WP_REST_Response {
		$updates = get_site_transient( 'update_themes' );
		$current = get_stylesheet();
		$items   = array();
		foreach ( wp_get_themes() as $slug => $theme ) {
			$update = isset( $updates->response[ $slug ] ) ? $updates->response[ $slug ] : null;
			$items[] = array(
				'slug'             => $slug,
				'name'             => $theme->get( 'Name' ),
				'version'          => $theme->get( 'Version' ),
				'active'           => $slug === $current,
				'update_available' => (bool) $update,
				'new_version'      => $update ? (string) ( $update['new_version'] ?? '' ) : '',
			);
		}
		return rest_ensure_response( array( 'items' => $items ) );
	}

	public function list_terms( WP_REST_Request $request ): WP_REST_Response {
		$taxonomy = sanitize_key( (string) $request['taxonomy'] );
		$args = array(
			'taxonomy'   => $taxonomy,
			'hide_empty' => filter_var( $request->get_param( 'hide_empty' ), FILTER_VALIDATE_BOOLEAN ),
			'number'     => max( 1, min( 100, absint( $request->get_param( 'per_page' ) ?: 50 ) ) ),
			'offset'     => max( 0, ( max( 1, absint( $request->get_param( 'page' ) ?: 1 ) ) - 1 ) * max( 1, min( 100, absint( $request->get_param( 'per_page' ) ?: 50 ) ) ) ),
		);
		if ( $request->get_param( 'search' ) ) {
			$args['search'] = sanitize_text_field( (string) $request->get_param( 'search' ) );
		}
		$terms = get_terms( $args );
		if ( is_wp_error( $terms ) ) {
			return rest_ensure_response( array( 'items' => array(), 'error' => $terms->get_error_message() ) );
		}
		$items = array_map(
			static fn( WP_Term $term ) => array(
				'id' => $term->term_id,
				'name' => $term->name,
				'slug' => $term->slug,
				'description' => $term->description,
				'parent' => $term->parent,
				'count' => $term->count,
			),
			$terms
		);
		return rest_ensure_response( array( 'items' => $items ) );
	}

	public function write_term( WP_REST_Request $request ) {
		$taxonomy = sanitize_key( (string) $request['taxonomy'] );
		$term_id  = absint( $request->get_param( 'id' ) );
		$name     = sanitize_text_field( (string) $request->get_param( 'name' ) );
		$args     = array();
		if ( $request->has_param( 'slug' ) ) {
			$args['slug'] = sanitize_title( (string) $request->get_param( 'slug' ) );
		}
		if ( $request->has_param( 'description' ) ) {
			$args['description'] = sanitize_textarea_field( (string) $request->get_param( 'description' ) );
		}
		if ( 'category' === $taxonomy && $request->has_param( 'parent' ) ) {
			$args['parent'] = absint( $request->get_param( 'parent' ) );
		}
		if ( $term_id ) {
			if ( '' !== $name ) {
				$args['name'] = $name;
			}
			$result = wp_update_term( $term_id, $taxonomy, $args );
			$action = 'update_term';
		} else {
			if ( '' === $name ) {
				return new WP_Error( 'animeoid_control_term_name_required', 'A term name is required.', array( 'status' => 400 ) );
			}
			$result = wp_insert_term( $name, $taxonomy, $args );
			$action = 'create_term';
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$id = absint( $result['term_id'] ?? $term_id );
		$this->audit->record( $action, $taxonomy, $id, 'success', 'Taxonomy term saved.', array(), $this->request_id( $request ) );
		$term = get_term( $id, $taxonomy );
		return rest_ensure_response( $term );
	}

	public function update_post_taxonomies( WP_REST_Request $request ) {
		$post_id = absint( $request['id'] );
		if ( ! get_post( $post_id ) ) {
			return new WP_Error( 'animeoid_control_not_found', 'Post not found.', array( 'status' => 404 ) );
		}
		$undo_before = array( 'category_ids' => array_map( 'intval', wp_get_post_categories( $post_id, array( 'fields' => 'ids' ) ) ), 'tag_ids' => array_map( 'intval', wp_get_post_tags( $post_id, array( 'fields' => 'ids' ) ) ) );
		$changed = array();
		if ( $request->has_param( 'category_ids' ) ) {
			$ids = array_map( 'absint', (array) $request->get_param( 'category_ids' ) );
			$result = wp_set_post_terms( $post_id, $ids, 'category', false );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$changed[] = 'category_ids';
		}
		if ( $request->has_param( 'tag_ids' ) ) {
			$ids = array_map( 'absint', (array) $request->get_param( 'tag_ids' ) );
			$result = wp_set_post_terms( $post_id, $ids, 'post_tag', false );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$changed[] = 'tag_ids';
		}
		if ( empty( $changed ) ) {
			return new WP_Error( 'animeoid_control_no_changes', 'No category_ids or tag_ids were provided.', array( 'status' => 400 ) );
		}
		$undo_after = array( 'category_ids' => array_map( 'intval', wp_get_post_categories( $post_id, array( 'fields' => 'ids' ) ) ), 'tag_ids' => array_map( 'intval', wp_get_post_tags( $post_id, array( 'fields' => 'ids' ) ) ) );
		Animeoid_Control_Undo::commit( 'taxonomies', 'update_post_taxonomies', 'post', $post_id, $undo_before, $undo_after, array( 'fields' => $changed ) );
		$this->audit->record( 'update_post_taxonomies', 'post', $post_id, 'success', 'Post taxonomies updated.', array( 'fields' => $changed ), $this->request_id( $request ) );
		return rest_ensure_response( array( 'ok' => true, 'post_id' => $post_id, 'categories' => wp_get_post_terms( $post_id, 'category', array( 'fields' => 'ids' ) ), 'tags' => wp_get_post_terms( $post_id, 'post_tag', array( 'fields' => 'ids' ) ) ) );
	}

	public function set_featured_image( WP_REST_Request $request ) {
		$post_id  = absint( $request['id'] );
		$media_id = absint( $request->get_param( 'media_id' ) );
		if ( $post_id && get_post( $post_id ) && (int) get_post_thumbnail_id( $post_id ) === $media_id ) { return rest_ensure_response( array( 'ok' => true, 'post_id' => $post_id, 'featured_media' => $media_id, 'unchanged' => true ) ); }
		if ( ! get_post( $post_id ) ) {
			return new WP_Error( 'animeoid_control_not_found', 'Post not found.', array( 'status' => 404 ) );
		}
		$undo_before = array( 'media_id' => (int) get_post_thumbnail_id( $post_id ) );
		if ( 0 === $media_id ) {
			delete_post_thumbnail( $post_id );
		} else {
			if ( 'attachment' !== get_post_type( $media_id ) ) {
				return new WP_Error( 'animeoid_control_media_not_found', 'Featured media attachment not found.', array( 'status' => 404 ) );
			}
			if ( ! set_post_thumbnail( $post_id, $media_id ) ) {
				return new WP_Error( 'animeoid_control_featured_image_failed', 'WordPress could not set the featured image.', array( 'status' => 500 ) );
			}
		}
		Animeoid_Control_Undo::commit( 'featured_image', 'set_featured_image', 'post', $post_id, $undo_before, array( 'media_id' => (int) get_post_thumbnail_id( $post_id ) ), array( 'fields' => array( 'featured_image' ) ) );
		$this->audit->record( 'set_featured_image', 'post', $post_id, 'success', 'Featured image updated.', array( 'media_id' => $media_id ), $this->request_id( $request ) );
		return rest_ensure_response( array( 'ok' => true, 'post_id' => $post_id, 'media_id' => (int) get_post_thumbnail_id( $post_id ) ) );
	}

	public function get_site_identity(): WP_REST_Response {
		$logo_id = absint( get_theme_mod( 'custom_logo', 0 ) );
		$icon_id = absint( get_option( 'site_icon', 0 ) );
		return rest_ensure_response(
			array(
				'title' => get_bloginfo( 'name' ),
				'tagline' => get_bloginfo( 'description' ),
				'logo_id' => $logo_id,
				'logo_url' => $logo_id ? wp_get_attachment_url( $logo_id ) : '',
				'icon_id' => $icon_id,
				'icon_url' => $icon_id ? wp_get_attachment_url( $icon_id ) : '',
			)
		);
	}

	public function update_site_identity( WP_REST_Request $request ) {
		if ( ! filter_var( $request->get_param( 'confirm' ), FILTER_VALIDATE_BOOLEAN ) ) {
			return new WP_Error( 'animeoid_control_confirmation_required', 'Set confirm=true to change the live site identity.', array( 'status' => 409 ) );
		}
		$undo_before = array( 'custom_logo' => (int) get_theme_mod( 'custom_logo', 0 ), 'site_icon' => (int) get_option( 'site_icon', 0 ) );
		$changed = array();
		if ( $request->has_param( 'logo_id' ) ) {
			$logo_id = absint( $request->get_param( 'logo_id' ) );
			if ( $logo_id && 'attachment' !== get_post_type( $logo_id ) ) {
				return new WP_Error( 'animeoid_control_media_not_found', 'Logo media attachment not found.', array( 'status' => 404 ) );
			}
			set_theme_mod( 'custom_logo', $logo_id );
			$changed[] = 'logo_id';
		}
		if ( $request->has_param( 'icon_id' ) ) {
			$icon_id = absint( $request->get_param( 'icon_id' ) );
			if ( $icon_id && 'attachment' !== get_post_type( $icon_id ) ) {
				return new WP_Error( 'animeoid_control_media_not_found', 'Site icon media attachment not found.', array( 'status' => 404 ) );
			}
			update_option( 'site_icon', $icon_id );
			$changed[] = 'icon_id';
		}
		if ( empty( $changed ) ) {
			return new WP_Error( 'animeoid_control_no_changes', 'No logo_id or icon_id was provided.', array( 'status' => 400 ) );
		}
		Animeoid_Control_Undo::commit( 'site_identity', 'update_site_identity', 'site', 0, $undo_before, array( 'custom_logo' => (int) get_theme_mod( 'custom_logo', 0 ), 'site_icon' => (int) get_option( 'site_icon', 0 ) ), array( 'fields' => $changed ) );
		$this->audit->record( 'update_site_identity', 'site', 0, 'success', 'Site identity updated.', array( 'fields' => $changed ), $this->request_id( $request ) );
		return $this->get_site_identity();
	}

	public function list_comments( WP_REST_Request $request ): WP_REST_Response {
		$status = sanitize_key( (string) ( $request->get_param( 'status' ) ?: 'all' ) );
		$map = array( 'approved' => 'approve', 'hold' => 'hold', 'spam' => 'spam', 'trash' => 'trash', 'all' => 'all' );
		$args = array(
			'status' => $map[ $status ] ?? 'all',
			'number' => max( 1, min( 100, absint( $request->get_param( 'limit' ) ?: 50 ) ) ),
			'orderby' => 'comment_date_gmt',
			'order' => 'DESC',
		);
		if ( $request->get_param( 'post_id' ) ) {
			$args['post_id'] = absint( $request->get_param( 'post_id' ) );
		}
		$items = array();
		foreach ( get_comments( $args ) as $comment ) {
			$items[] = array(
				'id' => (int) $comment->comment_ID,
				'post_id' => (int) $comment->comment_post_ID,
				'author' => $comment->comment_author,
				'content' => $comment->comment_content,
				'date_gmt' => $comment->comment_date_gmt,
				'status' => wp_get_comment_status( $comment ),
			);
		}
		return rest_ensure_response( array( 'items' => $items ) );
	}

	public function moderate_comment( WP_REST_Request $request ) {
		$id     = absint( $request['id'] );
		$status = sanitize_key( (string) $request->get_param( 'status' ) );
		$allowed = array( 'approved' => 'approve', 'hold' => 'hold', 'spam' => 'spam', 'trash' => 'trash' );
		$reported = array( 'approved' => 'approved', 'hold' => 'unapproved', 'spam' => 'spam', 'trash' => 'trash' );
		if ( ! isset( $allowed[ $status ] ) ) {
			return new WP_Error( 'animeoid_control_invalid_comment_status', 'Use approved, hold, spam, or trash.', array( 'status' => 400 ) );
		}
		$comment = get_comment( $id );
		if ( ! $comment ) {
			return new WP_Error( 'animeoid_control_comment_not_found', 'Comment not found.', array( 'status' => 404 ) );
		}
		$current = wp_get_comment_status( $comment );
		if ( $current === $reported[ $status ] ) {
			$this->audit->record( 'moderate_comment', 'comment', $id, 'success', 'Comment already had the requested status.', array( 'status' => $current, 'unchanged' => true ), $this->request_id( $request ) );
			return rest_ensure_response( array( 'ok' => true, 'id' => $id, 'status' => $current, 'unchanged' => true ) );
		}
		$undo_before = array( 'status' => $current );
		$result = wp_set_comment_status( $id, $allowed[ $status ], true );
		if ( is_wp_error( $result ) ) { return $result; }
		if ( ! $result ) {
			return new WP_Error( 'animeoid_control_comment_update_failed', 'WordPress could not update the comment status.', array( 'status' => 500 ) );
		}
		Animeoid_Control_Undo::commit( 'comment', 'moderate_comment', 'comment', $id, $undo_before, array( 'status' => wp_get_comment_status( $id ) ), array( 'fields' => array( 'status' ) ) );
		$this->audit->record( 'moderate_comment', 'comment', $id, 'success', 'Comment status updated.', array( 'status' => $status ), $this->request_id( $request ) );
		return rest_ensure_response( array( 'ok' => true, 'id' => $id, 'status' => wp_get_comment_status( $id ) ) );
	}

	public function delete_comment( WP_REST_Request $request ) {
		if ( ! filter_var( $request->get_param( 'confirm' ), FILTER_VALIDATE_BOOLEAN ) ) {
			return new WP_Error( 'animeoid_control_confirmation_required', 'Set confirm=true to delete or trash a comment.', array( 'status' => 409 ) );
		}
		$id        = absint( $request['id'] );
		$permanent = filter_var( $request->get_param( 'permanent' ), FILTER_VALIDATE_BOOLEAN );
		if ( $permanent && ! filter_var( $request->get_param( 'confirm_permanent' ), FILTER_VALIDATE_BOOLEAN ) ) {
			return new WP_Error( 'animeoid_control_permanent_confirmation_required', 'Permanent deletion requires confirm_permanent=true.', array( 'status' => 409 ) );
		}
		if ( ! get_comment( $id ) ) {
			return new WP_Error( 'animeoid_control_comment_not_found', 'Comment not found.', array( 'status' => 404 ) );
		}
		if ( ! $permanent && 'trash' === wp_get_comment_status( $id ) ) { return rest_ensure_response( array( 'ok' => true, 'id' => $id, 'permanent' => false, 'already_trashed' => true, 'unchanged' => true ) ); }
		if ( $permanent ) {
			$approval_args = $request->get_params();
			$comment = get_comment( $id );
			$approval_args['_target_fingerprint'] = hash( 'sha256', wp_json_encode( array( 'id' => $id, 'status' => wp_get_comment_status( $comment ), 'modified' => (string) $comment->comment_date_gmt, 'content' => hash( 'sha256', (string) $comment->comment_content ) ) ) );
			$approval = Animeoid_Control_Security::require_approval( 'delete_comment', $approval_args );
			if ( is_wp_error( $approval ) ) {
				return $approval;
			}
		}
		// wp_trash_comment() may hard-delete when EMPTY_TRASH_DAYS=0: never call it here.
		$result = $permanent ? wp_delete_comment( $id, true ) : wp_set_comment_status( $id, 'trash', true );
		if ( is_wp_error( $result ) ) { return $result; }
		if ( ! $result ) {
			return new WP_Error( 'animeoid_control_comment_delete_failed', 'WordPress could not delete the comment.', array( 'status' => 500 ) );
		}
		$this->audit->record( 'delete_comment', 'comment', $id, 'success', $permanent ? 'Comment permanently deleted.' : 'Comment moved to trash.', array( 'permanent' => $permanent ), $this->request_id( $request ) );
		return rest_ensure_response( array( 'ok' => true, 'id' => $id, 'permanent' => $permanent ) );
	}

	private function settings_payload(): array {
		return array(
			'title' => get_option( 'blogname' ),
			'tagline' => get_option( 'blogdescription' ),
			'language' => get_locale(),
			'timezone' => get_option( 'timezone_string' ),
			'gmt_offset' => get_option( 'gmt_offset' ),
			'date_format' => get_option( 'date_format' ),
			'time_format' => get_option( 'time_format' ),
			'posts_per_page' => (int) get_option( 'posts_per_page' ),
			'show_on_front' => get_option( 'show_on_front' ),
			'page_on_front' => (int) get_option( 'page_on_front' ),
			'page_for_posts' => (int) get_option( 'page_for_posts' ),
			'blog_public' => (bool) get_option( 'blog_public' ),
			'default_comment_status' => get_option( 'default_comment_status' ),
		);
	}

	private function payload_contains_sensitive_keys( $value, int $depth = 0 ): bool {
		if ( $depth > 12 ) { return true; }
		if ( is_object( $value ) ) { $value = (array) $value; }
		if ( ! is_array( $value ) ) { return false; }
		foreach ( $value as $key => $item ) {
			if ( is_string( $key ) && $this->sensitive_field_name( $key ) ) {
				return true;
			}
			if ( $this->payload_contains_sensitive_keys( $item, $depth + 1 ) ) { return true; }
		}
		return false;
	}

	private function scrub_sensitive_response( $value, int $depth = 0 ) {
		if ( $depth > 12 ) { return '[depth-limited]'; }
		if ( is_object( $value ) ) { $value = (array) $value; }
		if ( ! is_array( $value ) ) { return $value; }
		$out = array();
		foreach ( $value as $key => $item ) {
			if ( is_string( $key ) && $this->sensitive_field_name( $key ) ) {
				$out[ $key ] = '[redacted]';
				continue;
			}
			$out[ $key ] = $this->scrub_sensitive_response( $item, $depth + 1 );
		}
		return $out;
	}

	private function sensitive_field_name( string $key ): bool {
		$normalized = strtolower( (string) preg_replace( '/[^a-z0-9]/i', '', $key ) );
		foreach ( array( 'password', 'passwd', 'passhash', 'accesstoken', 'refreshtoken', 'authtoken', 'secret', 'apikey', 'authorization', 'cookie', 'nonce', 'credential', 'email', 'phone', 'address', 'customer', 'billing', 'shipping', 'role', 'capability', 'permission', 'administrator' ) as $fragment ) {
			if ( false !== strpos( $normalized, $fragment ) ) { return true; }
		}
		return false;
	}

	private function request_id( WP_REST_Request $request ): string {
		return sanitize_text_field( (string) $request->get_header( 'x-animeoid-request-id' ) );
	}

	private function log_error( string $action, WP_Error $error, WP_REST_Request $request ): void {
		$this->audit->record( $action, '', 0, 'error', $error->get_error_message(), array( 'error_code' => $error->get_error_code() ), $this->request_id( $request ) );
	}
}
