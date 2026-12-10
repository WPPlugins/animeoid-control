<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Security policy shared by MCP and the optional legacy REST transport. */
final class Animeoid_Control_Security {
	public static string $client_id = '';
 public static string $client_name = '';
 public static string $redirect_domain = '';
 public static string $workspace_id = '';
	private const TRUSTED_AUTOMATION_OPTION = 'animeoid_control_trusted_automation_policy';

	public static function register(): void {
		// 1.8.0: opening wp-admin no longer re-enables Trusted Automation. The owner's saved choice is final.
		add_filter( 'rest_dispatch_request', array( __CLASS__, 'rest_guard' ), 10, 4 );
		add_action( 'admin_post_animeoid_control_security', array( __CLASS__, 'admin_action' ) );
		add_action( 'admin_menu', static function () {
			add_management_page( 'Animeoid Control Security', 'Animeoid Security', 'manage_options', 'animeoid-control-security', array( __CLASS__, 'render' ) );
		} );
	}

	public static function rest_guard( $response, WP_REST_Request $request, string $route, array $handler ) {
		$callback = $handler['callback'] ?? null;
		if ( null !== $response || ! is_array( $callback ) || ! is_object( $callback[0] ) ) { return $response; }
		if ( ! in_array( get_class( $callback[0] ), array( 'Animeoid_Control_REST_Controller', 'Animeoid_Control_Ops_Controller', 'Animeoid_Control_Theme_Workspace', 'Animeoid_Control_V1_Controller', 'Animeoid_Control_Growth_Controller', 'Animeoid_Control_Parity_Controller' ), true ) ) { return $response; }
		if ( self::ai_paused() ) { return new WP_Error( 'animeoid_control_ai_paused', 'The site owner has paused AI access to this website. Nothing ran. Resume it in WordPress under Tools → Animeoid Security.', array( 'status' => 423 ) ); }
		$checked = self::check( $callback[1], $request->get_params() );
		if ( is_wp_error( $checked ) ) { return $checked; }
		if ( 'GET' === strtoupper( $request->get_method() ) ) { return $response; }
		// 2.3.0: REST writes run with the same save-time code checks as AI tools.
		return Animeoid_Control_Code_Guard::during( true, static function () use ( $handler, $request ) {
			try { return call_user_func( $handler['callback'], $request ); }
			catch ( Throwable $e ) { return new WP_Error( $e instanceof Animeoid_Control_Tool_Exception ? $e->machine_code() : 'operation_failed', $e->getMessage(), array( 'status' => 422 ) ); }
		} );
	}

	public static function check( string $operation, array $args ) {
		$caps = array(
			'update_settings' => 'manage_options', 'update_site_identity' => 'edit_theme_options',
			'list_navigation' => 'edit_theme_options', 'add_navigation_item' => 'edit_theme_options', 'create_navigation' => 'edit_theme_options', 'replace_navigation' => 'edit_theme_options', 'delete_navigation' => 'edit_theme_options',
			'upload_media_from_url' => 'upload_files', 'upload_media_from_base64' => 'upload_files', 'begin_media_upload' => 'upload_files', 'upload_media_chunk' => 'upload_files', 'complete_media_upload' => 'upload_files', 'cancel_media_upload' => 'upload_files', 'update_media' => 'upload_files',
			'write_term' => 'manage_categories', 'list_comments' => 'moderate_comments', 'moderate_comment' => 'moderate_comments', 'delete_comment' => 'moderate_comments',
			'get_advanced_seo' => 'edit_posts', 'update_advanced_seo' => 'edit_others_posts', 'audit_post_seo' => 'edit_posts', 'audit_site_seo' => 'edit_posts', 'audit_rendered_page' => 'edit_posts', 'inspect_sitemap' => 'edit_posts',
			'list_media' => 'upload_files', 'get_media' => 'upload_files', 'audit_media' => 'upload_files', 'update_media_safe' => 'upload_files', 'delete_media' => 'upload_files',
			'site_kit_status' => 'manage_options', 'search_console_report' => 'manage_options', 'ga4_report' => 'manage_options', 'pagespeed_report' => 'manage_options',
			'bulk_update_posts' => 'edit_others_posts', 'bulk_update_seo' => 'edit_others_posts', 'bulk_update_media' => 'upload_files',
			'site_health' => 'manage_options', 'list_cron_events' => 'manage_options', 'rewrite_status' => 'manage_options', 'flush_rewrites' => 'manage_options', 'find_broken_links' => 'edit_posts', 'suggest_internal_links' => 'edit_posts',
			'list_guided_workflows' => 'manage_options', 'run_guided_workflow' => 'manage_options', 'get_multisite_summary' => 'manage_network',
			'list_woocommerce_products' => 'edit_products', 'get_woocommerce_product' => 'edit_products', 'create_woocommerce_product_draft' => 'edit_products', 'update_woocommerce_product' => 'edit_products',
			'list_woocommerce_orders' => 'edit_shop_orders', 'get_woocommerce_order' => 'edit_shop_orders',
			'builder_status' => 'edit_posts', 'search_builder_content' => 'edit_posts', 'patch_builder_content' => 'edit_others_posts',
			'ai_provider_status' => 'manage_options', 'generate_ai_content' => 'edit_posts', 'generate_ai_image' => 'upload_files',
			'preview_edit' => 'manage_options', 'discard_previews' => 'manage_options', 'prepare_image_edit' => 'manage_options', 'finish_image_edit' => 'manage_options', 'prepare' => 'manage_options', 'manage' => 'manage_options', 'setup_status' => 'manage_options', 'prepare_edit' => 'manage_options', 'status' => 'manage_options', 'execute' => 'manage_options', 'recover' => 'manage_options', 'prepare_article' => 'manage_options', 'finish_article' => 'manage_options', 'optimize_image' => 'manage_options', 'create_audit' => 'manage_options', 'audit_job' => 'manage_options',
			'research_pack' => 'edit_posts', 'generate_brief' => 'edit_posts', 'generate_draft' => 'edit_posts', 'review_article' => 'edit_posts',
			'autoblog_add_topics' => 'edit_others_posts', 'autoblog_list_topics' => 'edit_posts', 'autoblog_remove_topic' => 'edit_others_posts', 'autoblog_run_once' => 'edit_others_posts',
			'fleet_status' => is_multisite() ? 'manage_network' : 'manage_options', 'run_fleet_health' => is_multisite() ? 'manage_network' : 'manage_options',
			'woocommerce_search_products' => 'edit_products', 'woocommerce_list_categories' => 'manage_product_terms', 'woocommerce_create_category' => 'manage_product_terms', 'woocommerce_update_category' => 'manage_product_terms',
			'woocommerce_list_variations' => 'edit_products', 'woocommerce_update_variation' => 'edit_products',
		);
		if ( in_array( $operation, array( 'get_woocommerce_product', 'update_woocommerce_product', 'woocommerce_list_variations', 'woocommerce_update_variation' ), true ) ) {
			$product = absint( $args['id'] ?? $args['product_id'] ?? 0 );
			if ( $product && ! current_user_can( 'edit_post', $product ) ) { return self::denied( 'You cannot access this product.' ); }
		}
		if ( 'restore_quarantined_media' === $operation && ! current_user_can( 'edit_post', absint( $args['id'] ?? 0 ) ) ) { return self::denied( 'You cannot restore this media item.' ); }
		if ( isset( $caps[$operation] ) && ! current_user_can( $caps[$operation] ) ) { return self::denied( 'Your WordPress role cannot perform this operation.' ); }
		if ( in_array( $operation, array( 'get_post', 'update_post', 'update_post_seo', 'patch_post_content', 'list_revisions', 'get_revision', 'restore_revision', 'update_media', 'update_post_taxonomies', 'set_featured_image' ), true ) ) {
			$id = absint( $args['id'] ?? 0 );
			$read_ops = array( 'get_post', 'list_revisions', 'get_revision' );
			if ( ! current_user_can( in_array( $operation, $read_ops, true ) ? 'read_post' : 'edit_post', $id ) ) { return self::denied( 'You cannot access this post or attachment.' ); }
		}
		if ( 'delete_post' === $operation && ! current_user_can( 'delete_post', absint( $args['id'] ?? 0 ) ) ) { return self::denied( 'You cannot delete this content item.' ); }
		if ( in_array( $operation, array( 'get_advanced_seo', 'update_advanced_seo', 'audit_post_seo' ), true ) ) { $id = absint( $args['id'] ?? 0 ); if ( ! current_user_can( 'update_advanced_seo' === $operation ? 'edit_post' : 'read_post', $id ) ) { return self::denied( 'You cannot access this content item.' ); } }
		if ( in_array( $operation, array( 'get_media', 'update_media_safe', 'delete_media' ), true ) ) { $id = absint( $args['id'] ?? 0 ); $cap = 'delete_media' === $operation ? 'delete_post' : ( 'update_media_safe' === $operation ? 'edit_post' : 'read_post' ); if ( ! current_user_can( $cap, $id ) ) { return self::denied( 'You cannot access this media item.' ); } }
		if ( 'suggest_internal_links' === $operation && ! current_user_can( 'read_post', absint( $args['id'] ?? 0 ) ) ) { return self::denied( 'You cannot read this content item.' ); }
		if ( in_array( $operation, array( 'get_woocommerce_product', 'update_woocommerce_product' ), true ) && ! current_user_can( 'edit_post', absint( $args['id'] ?? 0 ) ) ) { return self::denied( 'You cannot access this product.' ); }
		if ( in_array( $operation, array( 'builder_status', 'search_builder_content', 'patch_builder_content' ), true ) ) { $id = absint( $args['post_id'] ?? 0 ); if ( $id && ! current_user_can( 'patch_builder_content' === $operation ? 'edit_post' : 'read_post', $id ) ) { return self::denied( 'You cannot access this builder content.' ); } }
		if ( in_array( $operation, array( 'woocommerce_list_variations', 'woocommerce_update_variation' ), true ) ) { $id = absint( $args['product_id'] ?? 0 ); if ( $id && ! current_user_can( 'edit_post', $id ) ) { return self::denied( 'You cannot access this variable product.' ); } }
		if ( 'create_post' === $operation ) {
			$type = sanitize_key( (string) ( $args['type'] ?? 'post' ) );
			$object = get_post_type_object( $type );
			if ( ! $object ) { return self::denied( 'The requested content type does not exist.' ); }
			$cap = isset( $object->cap->create_posts ) ? $object->cap->create_posts : $object->cap->edit_posts;
			if ( ! current_user_can( $cap ) ) { return self::denied( 'You cannot create this content type.' ); }
		}
		if ( in_array( $operation, array( 'moderate_comment', 'delete_comment' ), true ) && ! current_user_can( 'edit_comment', absint( $args['id'] ?? 0 ) ) ) { return self::denied( 'You cannot moderate this comment.' ); }
		if ( in_array( $operation, array( 'create_post', 'update_post' ), true ) && in_array( $args['status'] ?? '', array( 'publish', 'future', 'private' ), true ) ) {
			$type = 'update_post' === $operation ? get_post_type( absint( $args['id'] ?? 0 ) ) : ( $args['type'] ?? 'post' );
			$object = get_post_type_object( $type );
			if ( ! $object || ! current_user_can( $object->cap->publish_posts ) ) { return self::denied( 'You cannot publish this content type.' ); }
		}
		/*
		 * Owner approvals are deliberately requested by the validated controller
		 * method, immediately before mutation. Requesting them here would run
		 * before target/schema/state validation and lets invalid calls fill the
		 * approval queue. Keep this layer limited to authorization and policy.
		 */
		return true;
	}

	/** New operations can demand approval without changing the legacy automation policy. */
 public static function require_explicit_approval( string $operation, array $args ) {
  if ( ! current_user_can('manage_options') ) { return self::denied('Administrator required.'); }
  $result = self::approval($operation, $args);
  if ( is_wp_error($result) ) {
   $data = (array)$result->get_error_data(); $id = $data['approval_id'] ?? '';
   if ( preg_match('/^[a-f0-9]{32}$/D', $id) ) { add_option('animeoid_ext_approval_index_'.$id, array('user_id'=>get_current_user_id(),'client_id'=>self::$client_id,'operation'=>$operation,'created_at'=>time()), '', false); }
  }
  return $result;
 }

	/** Request or consume a one-time owner approval after a controller has validated current target state. */
	public static function require_approval( string $operation, array $args ) {
		if ( self::trusted_automation_allows( $operation, $args ) ) {
			(new Animeoid_Control_Audit_Log())->record(
				'trusted_automation_used',
				'security',
				0,
				'success',
				'Trusted Automation Mode allowed a fixed routine operation without a one-time owner approval.',
				array( 'operation' => $operation, 'action' => sanitize_key( (string) ( $args['action'] ?? '' ) ) )
			);
			return true;
		}
		$result = self::approval( $operation, $args );
		return true === $result ? Animeoid_Control_Before_State::prepare( $operation, $args ) : $result;
	}

	/**
	 * Whether require_approval() would ask the owner for this operation right now.
	 * Side-effect free, for previews: it records nothing and creates no approval.
	 */
	public static function approval_would_be_required( string $operation, array $args = array() ): bool {
		return ! self::trusted_automation_allows( $operation, $args );
	}

	/** Fixed owner-controlled automation policy. The operation allowlist is code-defined and cannot be expanded from wp-admin. */
	public static function trusted_automation_policy(): array {
		$saved = get_option( self::TRUSTED_AUTOMATION_OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		return array(
			'enabled' => ! empty( $saved['enabled'] ),
			'approval_mode' => ( $saved['approval_mode'] ?? 'routine' ) === 'full' && (int) ( $saved['policy_version'] ?? 1 ) >= 3 ? 'full' : ( ( $saved['approval_mode'] ?? '' ) === 'protected' ? 'protected' : 'routine' ),
			'full_automation_enabled' => ! empty( $saved['enabled'] ) && ( $saved['approval_mode'] ?? 'routine' ) === 'full' && (int) ( $saved['policy_version'] ?? 1 ) >= 3,
			'visual_design_enabled' => ! empty( $saved['enabled'] ) && (int) ( $saved['policy_version'] ?? 1 ) >= 2,
			'updated_at' => (int) ( $saved['updated_at'] ?? 0 ),
			'updated_by' => (int) ( $saved['updated_by'] ?? 0 ),
			'allowed_operations' => in_array( $saved['approval_mode'] ?? '', array( 'full', 'protected' ), true ) && (int) ( $saved['policy_version'] ?? 1 ) >= 3 ? self::automatic_operation_labels() : self::trusted_automation_operation_labels( (int) ( $saved['policy_version'] ?? 1 ) >= 2 ),
			'always_requires_approval' => self::protected_operation_labels(),
			'critical_protection_enabled' => true,
			'approval_interface' => 'in_chat_app',
		);
	}

	public static function trusted_automation_fingerprint(): string {
		return hash( 'sha256', wp_json_encode( self::trusted_automation_policy() ) );
	}

	/** Installation is the owner opt-in for the product's default workflow. Preserve saved owner restrictions. */
	public static function initialize_install_defaults(): void {
		add_option( self::TRUSTED_AUTOMATION_OPTION, array( 'enabled' => true, 'approval_mode' => 'protected', 'policy_version' => 4, 'updated_at' => time(), 'updated_by' => get_current_user_id(), 'source' => 'installation_default' ), '', false );
	}

	/** Toggle only the fixed trusted-automation policy. The operation allowlist remains code-defined. */
	public static function set_trusted_automation_enabled( bool $enabled, string $approval_mode = 'routine' ): array {
		$next = array(
			'enabled' => $enabled,
			'policy_version' => 4,
			'approval_mode' => in_array( $approval_mode, array( 'full', 'protected' ), true ) ? $approval_mode : 'routine',
			'updated_at' => time(),
			'updated_by' => get_current_user_id(),
		);
		update_option( self::TRUSTED_AUTOMATION_OPTION, $next, false );
		return self::trusted_automation_policy();
	}

	/** One policy for direct and generic transports. No automation mode removes this list. */
	public static function protected_operation_labels(): array {
		return array( 'workspace_remove_site', 'bulk_update_posts:trash', 'delete_post:permanent', 'delete_media_permanent', 'delete_comment:permanent', 'run_breakdance_workflow' );
	}
	public static function critical_operation( string $operation, array $args = array() ): bool {
		if ( in_array( $operation, array( 'workspace_remove_site', 'delete_media_permanent', 'run_breakdance_workflow' ), true ) ) { return true; }
		if ( 'bulk_update_posts' === $operation ) { $items = (array) ( $args['items'] ?? array() ); return count( $items ) > 1 && count( array_filter( $items, static fn( $item ) => is_array( $item ) && 'trash' === ( $item['status'] ?? '' ) ) ) > 0; }
		if ( in_array( $operation, array( 'delete_post', 'delete_comment', 'delete_navigation' ), true ) ) { return true; }
		return false;
	}

	private static function automatic_operation_labels(): array {
		$conditional = array( 'delete_post', 'delete_comment', 'bulk_update_posts' );
		$plain = array_values( array_filter( self::full_automation_operations(), static fn( $operation ) => ! in_array( $operation, $conditional, true ) && ! self::critical_operation( $operation ) ) );
		return array_merge( $plain, array( 'delete_post:trash', 'delete_comment:trash', 'bulk_update_posts:non_destructive' ) );
	}

	private static function trusted_automation_operation_labels( bool $visual = false ): array {
		return array( 'replace_navigation', 'undo_last_action' );
	}

	/** Current supported operations only; no wildcard grant to future adapters or hard-blocked routes. */
	private static function full_automation_operations(): array {
		return array(
			'save_theme_settings', 'save_widget', 'assign_sidebar_widgets', 'define_custom_field', 'set_custom_field_values', 'save_site_skill', 'delete_site_skill', 'upload_safe_svg', 'import_chat_document', 'save_builder_document',
			'replace_navigation', 'undo_last_action', 'delete_post', 'delete_media_permanent', 'delete_comment', 'delete_navigation',
			'execute_workflow', 'recover_workflow', 'bulk_update_posts', 'woocommerce_create_category', 'woocommerce_update_category', 'woocommerce_update_variation',
		);
	}

	private static function trusted_automation_allows( string $operation, array $args ): bool {
		if ( self::critical_operation( $operation, $args ) ) { return false; }
		$policy = self::trusted_automation_policy();
		if ( empty( $policy['enabled'] ) || '' === self::$client_id || get_current_user_id() <= 0 ) { return false; }
		if ( ( ! empty( $policy['full_automation_enabled'] ) || 'protected' === $policy['approval_mode'] ) && current_user_can( 'manage_options' ) ) {
			return in_array( $operation, self::full_automation_operations(), true );
		}
		return in_array( $operation, array( 'replace_navigation', 'undo_last_action' ), true );
	}

	private static function denied( string $message ): WP_Error { return new WP_Error( 'animeoid_control_forbidden', $message, array( 'status' => 403 ) ); }

	private static function canonical( $value ) {
		if ( is_array( $value ) ) { ksort( $value ); foreach ( $value as &$v ) { $v = self::canonical( $v ); } unset( $v ); }
		return $value;
	}

	/** Bind approval to the operation, arguments, authorizing user/client and current draft. */
	private static function approval( string $operation, array $args ) {
		$id = (string) ( $args['approval_id'] ?? '' );
		unset( $args['approval_id'], $args['operation_key'] );
		$state = array( 'active' => get_stylesheet(), 'draft' => get_option( 'animeoid_control_theme_draft', array() ), 'fingerprint' => class_exists( 'Animeoid_Control_Theme_Workspace' ) ? Animeoid_Control_Theme_Workspace::fingerprint() : '' );
		$payload = array( 'operation' => $operation, 'arguments' => self::canonical( $args ), 'user_id' => get_current_user_id(), 'client_id' => self::$client_id, 'state' => $state );
		$digest = hash( 'sha256', wp_json_encode( $payload ) );
		$store = new Animeoid_Control_OAuth_Store();
		if ( '' !== $id ) {
			return self::redeem_approval( $store, $id, $digest, $operation );
		}
		$store->purge_expired();
		if ( $store->count_type( 'approval' ) >= 30 ) { return self::denied( 'Too many pending approvals. Review them in WordPress first.' ); }
		$id = bin2hex( random_bytes( 16 ) );
		$cooldown_payload = $payload; unset( $cooldown_payload['state'] ); $cooldown_digest = hash( 'sha256', wp_json_encode( $cooldown_payload ) );
		$cooldown = $store->get( 'approval_cooldown', 'cooldown:' . $cooldown_digest );
		if ( $cooldown ) { return self::approval_error( 'denied', '', 'This exact action was declined recently. Nothing will run. Wait ten minutes before asking again.' ); }
		$payload += array( 'digest' => $digest, 'cooldown_digest' => $cooldown_digest, 'approved' => false, 'created_at' => time(), 'expires_at' => time() + self::APPROVAL_TTL );
		if ( ! $store->put( 'approval', 'approval:' . $id, $payload, self::APPROVAL_TTL ) ) { return self::denied( 'Could not save the approval request.' ); }
		self::approval_status( $store, $id, 'pending', array( 'operation' => $operation, 'expires_at' => $payload['expires_at'] ) );
		(new Animeoid_Control_Audit_Log())->record( 'approval_requested', 'security', 0, 'pending', 'An exact protected action is awaiting the owner decision.', array( 'approval_id' => $id, 'operation' => $operation, 'parameters_hash' => $digest ) );
		$url = admin_url( 'tools.php?page=animeoid-control-security&review=' . $id );
		return new WP_Error( 'animeoid_control_owner_approval_required', self::approval_needed_message( $id, $url ), array( 'status' => 409, 'approval_id' => $id, 'approval_url' => $url, 'approval_state' => 'pending', 'expires_in_seconds' => self::APPROVAL_TTL, 'next_step' => 'show_approval_card_then_retry', 'approval_card' => 'get_protected_approval' ) );
	}

	private const APPROVAL_TTL = 600;

	/** Tells the assistant to show the approval card; the WordPress link always works as well. */
	public static function approval_needed_message( string $id, string $url ): string {
		return 'Owner approval needed. Nothing has run. Show the owner the approval card now: call get_protected_approval with approval_id=' . $id . ' (if several actions are waiting, pass all their IDs as approval_ids to show one card). The owner taps Approve or No on the card; you cannot approve. If the card does not appear, give the owner this WordPress link to approve instead: ' . $url . ' . After approval, retry this exact operation with the same operation key and approval_id=' . $id . '. The request expires in ' . (int) ( self::APPROVAL_TTL / 60 ) . ' minutes.';
	}
	/** How long the outcome of an approval (used, denied, expired) stays explainable. */
	private const APPROVAL_STATUS_TTL = 86400;

	/** Remember what happened to an approval after the approval record itself is gone. */
	public static function approval_status( Animeoid_Control_OAuth_Store $store, string $id, string $state, array $extra = array() ): void {
		$previous = $store->get( 'approval_status', 'approval_status:' . $id );
		$record = array_merge( is_array( $previous ) ? $previous : array(), $extra, array( 'state' => $state, 'updated_at' => time() ) );
		$store->put( 'approval_status', 'approval_status:' . $id, $record, self::APPROVAL_STATUS_TTL );
	}

	/**
	 * Redeem an approval_id, or explain exactly why it cannot be redeemed.
	 *
	 * Every failure has its own code and next_step so an assistant knows whether
	 * to wait for the owner (pending), retry with the original arguments
	 * (mismatch), or start over without approval_id (expired, used, denied,
	 * unknown). None of these states executes anything.
	 */
	private static function redeem_approval( Animeoid_Control_OAuth_Store $store, string $id, string $digest, string $operation ) {
		$url = admin_url( 'tools.php?page=animeoid-control-security&review=' . rawurlencode( $id ) );
		if ( ! preg_match( '/^[a-f0-9]{32}$/', $id ) ) {
			return self::approval_error( 'unknown', $id, 'approval_id is not in the expected format. Retry without approval_id to request a new approval.' );
		}
		$grant = $store->get( 'approval', 'approval:' . $id );
		if ( ! $grant ) {
			$status = $store->get( 'approval_status', 'approval_status:' . $id );
			$state  = is_array( $status ) ? (string) ( $status['state'] ?? '' ) : '';
			if ( 'used' === $state ) { return self::approval_error( 'used', $id, 'This approval was already used once. Approvals are single-use. If you need to repeat the operation, retry without approval_id to request a new approval.' ); }
			if ( 'denied' === $state ) { return self::approval_error( 'denied', $id, 'The site owner denied this request. Do not retry it unless the owner asks you to.' ); }
			if ( in_array( $state, array( 'pending', 'approved' ), true ) ) {
				self::approval_status( $store, $id, 'expired' );
				return self::approval_error( 'expired', $id, 'This approval expired after ' . ( self::APPROVAL_TTL / 60 ) . ' minutes' . ( 'pending' === $state ? ' without being approved' : ' before it was used' ) . '. Retry without approval_id to request a new approval.' );
			}
			if ( 'expired' === $state ) { return self::approval_error( 'expired', $id, 'This approval has expired. Retry without approval_id to request a new approval.' ); }
			return self::approval_error( 'unknown', $id, 'No approval with this ID exists on this site (it may belong to another site, or be older than a day). Retry without approval_id to request a new approval.' );
		}
		$expires_in = max( 0, (int) ( $grant['expires_at'] ?? 0 ) - time() );
		if ( ! hash_equals( (string) ( $grant['digest'] ?? '' ), $digest ) ) {
			$store->delete( 'approval', 'approval:' . $id ); self::approval_status( $store, $id, 'mismatch' );
			return self::approval_error( 'mismatch', $id, 'This approval was requested for different arguments, a different user or client, or the site changed since. Retry with exactly the arguments of the original request, or leave out approval_id to request a new approval for these arguments.', array( 'approval_url' => $url, 'expires_in_seconds' => $expires_in ) );
		}
		if ( empty( $grant['approved'] ) ) {
			return self::approval_error( 'pending', $id, 'The owner has not approved this yet. If the approval card is not on screen, show it with get_protected_approval(approval_id=' . $id . '), or give the owner the WordPress link ' . $url . ' . Wait for the owner, then retry unchanged. It expires in ' . (int) ceil( $expires_in / 60 ) . ' minute(s).', array( 'approval_url' => $url, 'expires_in_seconds' => $expires_in, 'retry_after_seconds' => 30 ) );
		}
		if ( ! $store->consume( 'approval', 'approval:' . $id ) ) {
			return self::approval_error( 'used', $id, 'This approval was used by another request at the same moment. Approvals are single-use.' );
		}
		self::approval_status( $store, $id, 'used', array( 'operation' => $operation ) );
		(new Animeoid_Control_Audit_Log())->record( 'approval_used', 'security', 0, 'success', 'One-time owner approval consumed.', array( 'operation' => $operation, 'approval_id' => $id ) );
		return true;
	}

	private static function approval_error( string $state, string $id, string $message, array $extra = array() ): WP_Error {
		$next = array(
			'pending'  => 'wait_for_owner_then_retry_unchanged',
			'mismatch' => 'retry_with_original_arguments_or_request_new_approval',
			'expired'  => 'retry_without_approval_id',
			'used'     => 'retry_without_approval_id',
			'unknown'  => 'retry_without_approval_id',
			'denied'   => 'stop',
		);
		$status = 'pending' === $state ? 409 : ( 'denied' === $state ? 403 : 410 );
		if ( 'mismatch' === $state ) { $status = 409; }
		$data = array_merge( array( 'status' => $status, 'approval_state' => $state, 'next_step' => $next[ $state ] ?? 'retry_without_approval_id' ), $extra );
		if ( preg_match( '/^[a-f0-9]{32}$/', $id ) ) { $data['approval_id'] = $id; }
		return new WP_Error( 'animeoid_control_approval_' . $state, $message, $data );
	}

	public static function admin_action(): void {
		if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Forbidden', '', array( 'response' => 403 ) ); }
		check_admin_referer( 'animeoid_control_security' );
		$store = new Animeoid_Control_OAuth_Store();
		$action = sanitize_key( wp_unslash( $_POST['security_action'] ?? '' ) );
		$id = sanitize_text_field( wp_unslash( $_POST['record_id'] ?? '' ) );
		if ( 'revoke_all' === $action ) { $store->revoke_all(); (new Animeoid_Control_Auth())->revoke_key(); delete_transient( 'animeoid_control_registration_window' ); }
		elseif ( 'revoke_client' === $action ) { $store->revoke_client( $id ); }
		elseif ( 'pause_ai' === $action ) { update_option( 'animeoid_control_ai_paused', true, false ); }
		elseif ( 'resume_ai' === $action ) { update_option( 'animeoid_control_ai_paused', false, false ); }
		elseif ( in_array( $action, array( 'chat_approval_on', 'chat_approval_off' ), true ) ) { update_option( Animeoid_Control_Approval_App::OPTION, 'chat_approval_on' === $action ? '1' : '0', false ); }
		elseif ( 'save_trusted_automation' === $action ) {
			$mode = sanitize_key( (string) ( $_POST['trusted_approval_mode'] ?? 'protected' ) );
			self::set_trusted_automation_enabled( ! empty( $_POST['trusted_automation_enabled'] ), in_array( $mode, array( 'full', 'protected' ), true ) ? $mode : 'routine' );
		}
		elseif ( in_array( $action, array( 'approve', 'deny' ), true ) ) {
			$record = $store->get( 'approval', 'approval:' . $id );
			if ( ! $record || (int) $record['user_id'] !== get_current_user_id() ) { wp_die( 'Approval not found for this owner.' ); }
			if ( 'deny' === $action ) { $store->delete( 'approval', 'approval:' . $id ); $store->put( 'approval_cooldown', 'cooldown:' . ( $record['cooldown_digest'] ?? $record['digest'] ), array( 'declined' => true ), 600 ); self::approval_status( $store, $id, 'denied' ); }
			else { $record['approved'] = true; $store->put( 'approval', 'approval:' . $id, $record, max( 1, $record['expires_at'] - time() ) ); self::approval_status( $store, $id, 'approved' ); }
		}
		else { wp_die( 'Unknown security action.' ); }
		(new Animeoid_Control_Audit_Log())->record( 'security_' . $action, 'connection', 0, 'success', 'Owner security action completed.', array( 'record_id' => $id ) );
		wp_safe_redirect( admin_url( 'tools.php?page=animeoid-control-security&updated=1' ) ); exit;
	}

	private static function form( string $action, string $label, string $id = '' ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin:6px">';
		wp_nonce_field( 'animeoid_control_security' );
		echo '<input type="hidden" name="action" value="animeoid_control_security"><input type="hidden" name="security_action" value="' . esc_attr( $action ) . '"><input type="hidden" name="record_id" value="' . esc_attr( $id ) . '">';
		submit_button( $label, 'secondary', 'submit', false ); echo '</form>';
	}

	/** Emergency stop: one switch that blocks every AI tool call and scheduled AI automation on this site. */
	public static function ai_paused(): bool { return (bool) get_option( 'animeoid_control_ai_paused', false ); }

	/** 1.8.1: the error every AI provider call returns while paused (null when not paused). */
	public static function paused_error(): ?WP_Error {
		return self::ai_paused() ? new WP_Error( 'animeoid_control_ai_paused', 'The site owner has paused AI access to this website. Nothing was sent to the AI provider. The owner can resume it in WordPress → Tools → Animeoid Security.', array( 'status' => 423 ) ) : null;
	}

	/**
	 * 1.8.1: background jobs started by an AI call this first. While paused the job does not run; it is put
	 * back on the schedule for 15 minutes later, so it continues after the owner resumes AI access.
	 */
	public static function background_paused( string $hook, array $args = array() ): bool {
		if ( ! self::ai_paused() ) { return false; }
		if ( ! wp_next_scheduled( $hook, $args ) ) { wp_schedule_single_event( time() + 15 * MINUTE_IN_SECONDS, $hook, $args ); }
		update_option( 'animeoid_control_paused_skips', (int) get_option( 'animeoid_control_paused_skips', 0 ) + 1, false );
		return true;
	}

	private static function emergency_section(): void {
		$paused = self::ai_paused();
		echo '<div class="card" style="max-width:1000px;border-left:4px solid ' . ( $paused ? '#d63638' : '#00a32a' ) . '"><h2>Emergency stop</h2><p>' . ( $paused ? '<strong>AI access is paused.</strong> Every assistant request and scheduled AI task is refused until you resume.' : 'AI access is on. Pausing refuses every assistant request and scheduled AI task immediately, without disconnecting anything.' ) . '</p>';
		self::form( $paused ? 'resume_ai' : 'pause_ai', $paused ? 'Resume AI access' : 'Pause all AI access' );
		echo '</div>';
	}

	private static function approvals_section(): void {
		global $wpdb;
		$focus = sanitize_text_field( wp_unslash( $_GET['review'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only decides which admin screen, notice or stylesheet to show; nothing is changed, so there is no form to protect with a nonce.
		$rows  = $wpdb->get_results( "SELECT record_key,payload FROM {$wpdb->prefix}animeoid_control_oauth WHERE record_type='approval' AND expires_at > UTC_TIMESTAMP() ORDER BY id DESC LIMIT 30", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table (audit log or connection store); WordPress has no API for it, and a cached copy of security records would be unsafe.
		$cards = array();
		foreach ( $rows ?: array() as $row ) {
			$r = json_decode( $row['payload'], true );
			if ( ! is_array( $r ) || (int) $r['user_id'] !== get_current_user_id() ) { continue; }
			$cards[ substr( $row['record_key'], 9 ) ] = $r;
		}
		echo '<h2>Waiting for your approval</h2>';
		if ( ! $cards ) { echo '<p>Nothing is waiting. When an assistant asks for a protected change, it appears here for 10 minutes.</p>'; return; }
		echo '<p>Each approval works once, for exactly the change shown, within 10 minutes. After you approve, tell the assistant to continue.</p>';
		if ( isset( $cards[ $focus ] ) ) { $cards = array( $focus => $cards[ $focus ] ) + $cards; }
		foreach ( $cards as $id => $r ) {
			$summary = Animeoid_Control_Approval_App::summary( (string) $r['operation'], (array) ( $r['arguments'] ?? array() ) );
			$client  = ( new Animeoid_Control_OAuth_Store() )->get( 'client', (string) ( $r['client_id'] ?? '' ) );
			echo '<div class="card" style="max-width:1000px' . ( $id === $focus ? ';border:2px solid #2271b1' : '' ) . '"><h3>' . esc_html( $summary['action'] ) . ( empty( $r['approved'] ) ? '' : ' — approved, waiting for the assistant' ) . '</h3>';
			if ( $summary['targets'] ) { echo '<ul>'; foreach ( $summary['targets'] as $target ) { echo '<li>' . esc_html( $target ) . '</li>'; } echo '</ul>'; }
			echo '<p>' . esc_html( $summary['undo'] ) . '</p><p class="description">Requested by ' . esc_html( (string) ( $client['client_name'] ?? 'an AI app' ) ) . ' · expires ' . esc_html( wp_date( 'H:i', (int) ( $r['expires_at'] ?? time() ) ) ) . ' · ID <code>' . esc_html( $id ) . '</code></p>';
			echo '<details><summary>Exact details</summary><pre style="max-height:480px;overflow:auto;white-space:pre-wrap">' . esc_html( wp_json_encode( $r['arguments'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ) . '</pre></details>';
			if ( empty( $r['approved'] ) ) { self::form( 'approve', 'Approve this change once', $id ); }
			self::form( 'deny', empty( $r['approved'] ) ? 'Deny' : 'Cancel approval', $id ); echo '</div>';
		}
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) { return; }
		$store = new Animeoid_Control_OAuth_Store();
		echo '<div class="wrap"><h1>Animeoid Control Security</h1><p>A new AI app connects only after administrator approval. Risky actions wait here until you approve them while signed in to WordPress. The assistant cannot approve its own requests.</p>';
		self::emergency_section();
		self::approvals_section();
		self::form( 'revoke_all', 'Revoke all access and legacy key' );
		echo '<h2>Registered clients</h2><p>Client names are supplied by the connecting app. Verify their callback addresses.</p>';
		foreach ( $store->clients() as $client ) {
			echo '<div class="card"><strong>' . esc_html( $client['client_name'] ?? '' ) . '</strong><p>' . esc_html( implode( ', ', (array) ( $client['redirect_uris'] ?? array() ) ) ) . '</p>';
			self::form( 'revoke_client', 'Revoke this client', $client['client_id'] ); echo '</div>';
		}
		$trusted = self::trusted_automation_policy();
		echo '<h2>Trusted Automation Mode</h2><p>Everyday edits may run automatically. Risky actions always need your approval, in every mode: on the chat approval card (Claude and ChatGPT) or here in WordPress. WordPress capabilities, confirm=true checks, stale-state validation, audit logging and all other safeguards still apply. Animeoid Control cannot install, update, activate, deactivate or delete plugins or themes, update WordPress, manage users or change security settings in any mode.</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="max-width:1000px">';
		wp_nonce_field( 'animeoid_control_security' );
		echo '<input type="hidden" name="action" value="animeoid_control_security"><input type="hidden" name="security_action" value="save_trusted_automation">';
		echo '<p><label><input type="checkbox" name="trusted_automation_enabled" value="1" ' . checked( $trusted['enabled'], true, false ) . '> Enable Trusted Automation Mode</label></p>';
		echo '<p><label>Approval mode <select name="trusted_approval_mode"><option value="protected" ' . selected( $trusted['approval_mode'], 'protected', false ) . '>Automatic routine work with protected critical actions</option><option value="routine" ' . selected( $trusted['approval_mode'], 'routine', false ) . '>Routine automation</option><option value="full" ' . selected( $trusted['approval_mode'], 'full', false ) . '>Extended automation — critical actions stay protected</option></select></label></p>';
		echo '<p>Full automation authorizes authenticated administrator clients to execute supported routine actions without returning here for each action. Critical actions still require an exact owner decision. Confirmations, permissions, fingerprints and audit logs still apply. Changing this mode does not disable approvals imposed by ChatGPT or another client.</p>';
		echo '<p><strong>Automatic when enabled:</strong> everyday content work such as menu replacement, widgets, custom fields, builder documents, product categories and variations, and supported undo.</p>';
		echo '<p><strong>Always requires exact owner approval:</strong> permanent deletion, removing a site from the workspace and Breakdance workflows.</p>';
		submit_button( 'Save Trusted Automation Mode', 'primary', 'submit', false );
		echo '</form>';
		$chat_on = '0' !== (string) get_option( Animeoid_Control_Approval_App::OPTION, '1' );
		echo '<h2>Approve in the chat</h2><p>' . ( $chat_on ? '<strong>On.</strong> ' : '<strong>Off.</strong> ' ) . 'When an action needs your approval, Claude and ChatGPT show a card with exactly what will change, and you tap Approve or No there. The assistant cannot press these buttons: they use a one-time code that only the card receives. Other AI apps, or this setting switched off, use the approval link to this page instead.</p>';
		self::form( $chat_on ? 'chat_approval_off' : 'chat_approval_on', $chat_on ? 'Switch off: approve only in WordPress' : 'Switch on: approve in the chat' );
		echo '</div>';
	}
}
