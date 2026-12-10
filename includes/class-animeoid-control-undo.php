<?php

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Bounded inverse-action ledger for explicitly supported reversible writes.
 *
 * Controllers opt in by committing reviewed before/after state. Nothing is
 * inferred from arbitrary audit text, and permanent/destructive operations
 * are intentionally excluded.
 */
final class Animeoid_Control_Undo {
	private const OPTION = 'animeoid_control_undo_ledger';
	private const MAX_RECORDS = 20;
	private const MAX_RECORD_BYTES = 1048576;
	private const TTL = 2592000;
	private const HANDLERS = array( 'created_post', 'post', 'post_meta', 'settings', 'custom_css', 'media', 'taxonomies', 'featured_image', 'site_identity', 'comment', 'user_role', 'plugin_state', 'theme_state', 'classic_navigation', 'role_caps', 'batch_posts', 'media_quarantine' );

	private Animeoid_Control_Audit_Log $audit;

	public function __construct( Animeoid_Control_Audit_Log $audit ) { $this->audit = $audit; }

	public static function commit( string $handler, string $operation, string $object_type, int $object_id, array $before, array $after, array $context = array() ): bool {
		if ( ! in_array( $handler, self::HANDLERS, true ) || self::contains_sensitive_key( $before ) || self::contains_sensitive_key( $after ) ) { return false; }
		$record = array(
			'id' => 'undo-' . gmdate( 'Ymd-His' ) . '-' . substr( bin2hex( random_bytes( 8 ) ), 0, 12 ),
			'created_at' => gmdate( DATE_ATOM ),
			'expires_at' => gmdate( DATE_ATOM, time() + self::TTL ),
			'handler' => $handler,
			'operation' => sanitize_key( $operation ),
			'object_type' => sanitize_key( $object_type ),
			'object_id' => $object_id,
			'actor_user_id' => get_current_user_id(),
			'oauth_client_hash' => '' === Animeoid_Control_Security::$client_id ? '' : hash( 'sha256', Animeoid_Control_Security::$client_id ),
			'before' => $before,
			'after_hash' => self::state_hash( $after ),
			'fields' => array_values( array_slice( array_map( 'sanitize_key', (array) ( $context['fields'] ?? array_keys( $before ) ) ), 0, 50 ) ),
			'undone_at' => '',
		);
		if ( strlen( (string) wp_json_encode( $record ) ) > self::MAX_RECORD_BYTES ) { return false; }
		$ledger = self::ledger(); array_unshift( $ledger, $record ); $ledger = array_slice( $ledger, 0, self::MAX_RECORDS );
		update_option( self::OPTION, $ledger, false ); return true;
	}

	public function undo_last_action( WP_REST_Request $request ) {
		$current_client_hash = '' === Animeoid_Control_Security::$client_id ? '' : hash( 'sha256', Animeoid_Control_Security::$client_id );
		$record = self::latest( get_current_user_id(), $current_client_hash );
		if ( ! $record ) { return new WP_Error( 'animeoid_control_nothing_to_undo', 'No supported reversible action is available to undo.', array( 'status' => 404 ) ); }
		$preview = $this->preview( $record );
		$dry_run = ! $request->has_param( 'dry_run' ) || filter_var( $request->get_param( 'dry_run' ), FILTER_VALIDATE_BOOLEAN );
		if ( $dry_run ) {
			// Use the same policy check as the real call so the preview never disagrees with it.
			$preview['dry_run'] = true;
			$preview['would_require_owner_approval'] = Animeoid_Control_Security::approval_would_be_required( 'undo_last_action', array( 'operation' => $record['operation'] ) );
			$preview['approval_path'] = $preview['would_require_owner_approval'] ? 'one_time_owner_approval' : 'trusted_automation';
			$current = self::current_state( $record );
			$preview['target_unchanged'] = ! is_wp_error( $current ) && hash_equals( (string) $record['after_hash'], self::state_hash( $current ) );
			if ( ! $preview['target_unchanged'] ) { $preview['warning'] = 'The target changed after the recorded action, so the real undo will be refused.'; }
			$preview['next_step'] = 'Call again with dry_run=false, confirm=true and expected_undo_id=' . $record['id'] . '.';
			return rest_ensure_response( $preview );
		}
		if ( ! filter_var( $request->get_param( 'confirm' ), FILTER_VALIDATE_BOOLEAN ) ) { return new WP_Error( 'animeoid_control_confirmation_required', 'Set confirm=true and dry_run=false to undo the displayed action.', array( 'status' => 409, 'undo_id' => $record['id'] ) ); }
		$expected = sanitize_text_field( (string) $request->get_param( 'expected_undo_id' ) );
		if ( ! hash_equals( (string) $record['id'], $expected ) ) { return new WP_Error( 'animeoid_control_stale_undo', 'The latest undo target changed. Run a dry-run again.', array( 'status' => 409, 'current_undo_id' => $record['id'] ) ); }
		$current = self::current_state( $record ); if ( is_wp_error( $current ) ) { return $current; }
		if ( ! hash_equals( (string) $record['after_hash'], self::state_hash( $current ) ) ) { return new WP_Error( 'animeoid_control_stale_undo', 'The target changed after the recorded action. Undo was refused.', array( 'status' => 409, 'current_state_hash' => self::state_hash( $current ) ) ); }
		$args = $request->get_params(); $args['target_state_hash'] = $record['after_hash']; $args['operation'] = $record['operation'];
		$approval = Animeoid_Control_Security::require_approval( 'undo_last_action', $args ); if ( is_wp_error( $approval ) ) { return $approval; }
		$pre_restore = Animeoid_Control_Before_State::persist( 'undo_last_action', array( array( 'handler' => $record['handler'], 'id' => $record['object_id'], 'before' => $current ) ) ); if ( is_wp_error( $pre_restore ) ) { return $pre_restore; }
		$result = self::apply_before( $record ); if ( is_wp_error( $result ) ) { return $result; }
		self::mark_undone( (string) $record['id'] );
		$restored_state = self::current_state( $record ); if ( is_array( $restored_state ) ) { self::commit( $record['handler'], $record['operation'], $record['object_type'], (int) $record['object_id'], $current, $restored_state ); }
		$this->audit->record( 'undo_last_action', $record['object_type'], (int) $record['object_id'], 'success', 'Last supported reversible action was undone after owner approval.', array( 'undo_id' => $record['id'], 'original_operation' => $record['operation'], 'fields' => $record['fields'] ), $this->request_id( $request ) );
		$preview['ok'] = true; $preview['dry_run'] = false; $preview['undone_at'] = gmdate( DATE_ATOM ); return rest_ensure_response( $preview );
	}

	private function preview( array $record ): array {
		return array( 'undo_id' => $record['id'], 'operation' => $record['operation'], 'object_type' => $record['object_type'], 'object_id' => (int) $record['object_id'], 'created_at' => $record['created_at'], 'expires_at' => $record['expires_at'], 'fields' => $record['fields'], 'stale_write_protected' => true, 'note' => 'Undo is available only for explicitly registered reversible operations. Permanent deletions and external side effects are never represented as reversible.' );
	}

	private static function ledger(): array {
		$ledger = get_option( self::OPTION, array() ); $ledger = is_array( $ledger ) ? $ledger : array(); $now = time();
		return array_values( array_filter( $ledger, static fn( $record ) => is_array( $record ) && strtotime( (string) ( $record['expires_at'] ?? '' ) ) > $now ) );
	}

	private static function latest( int $user_id, string $client_hash ): array {
		foreach ( self::ledger() as $record ) {
			if ( empty( $record['undone_at'] ) && (int) ( $record['actor_user_id'] ?? 0 ) === $user_id && hash_equals( (string) ( $record['oauth_client_hash'] ?? '' ), $client_hash ) ) { return $record; }
		}
		return array();
	}

	private static function mark_undone( string $id ): void {
		$ledger = self::ledger(); foreach ( $ledger as &$record ) { if ( hash_equals( (string) ( $record['id'] ?? '' ), $id ) ) { $record['undone_at'] = gmdate( DATE_ATOM ); break; } } unset( $record ); update_option( self::OPTION, $ledger, false );
	}

	private static function current_state( array $record ) {
		$id = (int) $record['object_id']; $before = (array) $record['before'];
		switch ( $record['handler'] ) {
			case 'batch_posts': $posts = array(); foreach ( array_keys( $before['posts'] ) as $post_id ) { $post = get_post( $post_id ); if ( ! $post || ! current_user_can( 'edit_post', $post_id ) ) { return new WP_Error( 'animeoid_control_undo_target_missing', 'A batch target is unavailable.', array( 'status' => 409 ) ); } $posts[ $post_id ] = self::post_state( $post ); } return array( 'posts' => $posts );
			case 'created_post': $post = get_post( $id ); return $post ? self::post_state( $post ) : new WP_Error( 'animeoid_control_undo_target_missing', 'The created content item no longer exists.', array( 'status' => 409 ) );
			case 'post': $post = get_post( $id ); return $post ? self::post_state( $post ) : new WP_Error( 'animeoid_control_undo_target_missing', 'The content item no longer exists.', array( 'status' => 409 ) );
			case 'post_meta': $state = array(); foreach ( array_keys( $before ) as $key ) { $state[ $key ] = get_post_meta( $id, $key, true ); } return $state;
			case 'settings': $state = array(); foreach ( array_keys( $before ) as $key ) { $state[ $key ] = get_option( $key ); } return $state;
			            
			case 'media_quarantine': $post = get_post( $id ); return $post ? array( 'status' => $post->post_status, 'quarantine_status' => metadata_exists( 'post', $id, '_animeoid_quarantine_status' ) ? get_post_meta( $id, '_animeoid_quarantine_status', true ) : null ) : new WP_Error( 'animeoid_control_undo_target_missing', 'Media no longer exists.', array( 'status' => 409 ) );
			case 'media': $post = get_post( $id ); return $post ? self::media_state( $post ) : new WP_Error( 'animeoid_control_undo_target_missing', 'The media item no longer exists.', array( 'status' => 409 ) );
			case 'taxonomies': return array( 'category_ids' => array_map( 'intval', wp_get_post_categories( $id, array( 'fields' => 'ids' ) ) ), 'tag_ids' => array_map( 'intval', wp_get_post_tags( $id, array( 'fields' => 'ids' ) ) ) );
			case 'featured_image': return array( 'media_id' => (int) get_post_thumbnail_id( $id ) );
			case 'site_identity': return array( 'custom_logo' => (int) get_theme_mod( 'custom_logo', 0 ), 'site_icon' => (int) get_option( 'site_icon', 0 ) );
			case 'comment': $comment = get_comment( $id ); return $comment ? array( 'status' => wp_get_comment_status( $comment ) ) : new WP_Error( 'animeoid_control_undo_target_missing', 'The comment no longer exists.', array( 'status' => 409 ) );

			case 'classic_navigation': return self::classic_navigation_state( $id );
		}
		return new WP_Error( 'animeoid_control_undo_unsupported', 'The recorded undo handler is no longer supported.', array( 'status' => 409 ) );
	}

	private static function apply_before( array $record ) {
		$id = (int) $record['object_id']; $before = (array) $record['before'];
		switch ( $record['handler'] ) {
			case 'batch_posts': foreach ( $before['posts'] as $post_id => $state ) { if ( ! current_user_can( 'edit_post', $post_id ) ) { return new WP_Error( 'animeoid_control_forbidden', 'Cannot restore a batch target.', array( 'status' => 403 ) ); } $state['ID'] = (int) $post_id; $result = wp_update_post( wp_slash( $state ), true ); if ( is_wp_error( $result ) ) { return $result; } } return true;
			case 'created_post': $post = get_post( $id ); if ( ! $post || 'trash' === $post->post_status ) { return true; } return wp_trash_post( $id ) ? true : new WP_Error( 'animeoid_control_undo_created_post', 'The created content item could not be moved to trash.', array( 'status' => 500 ) );
			case 'post': $before['ID'] = $id; $result = wp_update_post( wp_slash( $before ), true ); return is_wp_error( $result ) ? $result : true;
			case 'post_meta': foreach ( $before as $key => $value ) { if ( null === $value ) { delete_post_meta( $id, $key ); } else { update_post_meta( $id, $key, $value ); } } return true;
			case 'settings': foreach ( $before as $key => $value ) { update_option( $key, $value ); } return true;
			                                      
			case 'media_quarantine': if ( ! current_user_can( 'edit_post', $id ) || ! in_array( $before['status'], array( 'inherit', 'private', 'trash' ), true ) ) { return new WP_Error( 'animeoid_control_forbidden', 'Cannot restore this media state.', array( 'status' => 403 ) ); } $result = wp_update_post( array( 'ID' => $id, 'post_status' => $before['status'] ), true ); if ( is_wp_error( $result ) ) { return $result; } if ( null === $before['quarantine_status'] ) { delete_post_meta( $id, '_animeoid_quarantine_status' ); } else { update_post_meta( $id, '_animeoid_quarantine_status', $before['quarantine_status'] ); } return true;
			case 'media': $post = array( 'ID' => $id, 'post_title' => $before['title'], 'post_excerpt' => $before['caption'], 'post_content' => $before['description'] ); $result = wp_update_post( wp_slash( $post ), true ); if ( is_wp_error( $result ) ) { return $result; } update_post_meta( $id, '_wp_attachment_image_alt', $before['alt_text'] ); return true;
			case 'taxonomies': $a = wp_set_post_categories( $id, $before['category_ids'], false ); if ( is_wp_error( $a ) ) { return $a; } $b = wp_set_post_tags( $id, $before['tag_ids'], false ); return is_wp_error( $b ) ? $b : true;
			case 'featured_image':
				$result = empty( $before['media_id'] ) ? delete_post_thumbnail( $id ) : set_post_thumbnail( $id, (int) $before['media_id'] );
				return false === $result ? new WP_Error( 'animeoid_control_undo_featured_image', 'The previous featured image could not be restored.', array( 'status' => 500 ) ) : true;
			case 'site_identity':
				foreach ( array( 'custom_logo', 'site_icon' ) as $key ) { $media_id = (int) ( $before[ $key ] ?? 0 ); if ( $media_id && 'attachment' !== get_post_type( $media_id ) ) { return new WP_Error( 'animeoid_control_undo_site_identity', 'A previous site-identity image is no longer available.', array( 'status' => 409 ) ); } }
				set_theme_mod( 'custom_logo', (int) $before['custom_logo'] ); update_option( 'site_icon', (int) $before['site_icon'] ); return true;
			case 'comment':
				$result = wp_set_comment_status( $id, self::comment_action( (string) $before['status'] ), true );
				return ( is_wp_error( $result ) || false === $result ) ? ( is_wp_error( $result ) ? $result : new WP_Error( 'animeoid_control_undo_comment', 'The previous comment status could not be restored.', array( 'status' => 500 ) ) ) : true;

			case 'classic_navigation':
				$menu = wp_get_nav_menu_object( $id ); if ( ! $menu ) { return new WP_Error( 'animeoid_control_undo_navigation', 'The classic menu no longer exists.', array( 'status' => 409 ) ); }
				foreach ( (array) wp_get_nav_menu_items( $id, array( 'post_status' => 'publish,draft' ) ) as $item ) { wp_delete_post( (int) $item->ID, true ); }
				$created = array();
				foreach ( (array) ( $before['items'] ?? array() ) as $index => $item ) {
					$parent = isset( $item['parent_index'] ) && isset( $created[ (int) $item['parent_index'] ] ) ? $created[ (int) $item['parent_index'] ] : 0;
					$result = wp_update_nav_menu_item( $id, 0, array(
						'menu-item-title' => wp_slash( (string) $item['title'] ), 'menu-item-url' => (string) $item['url'], 'menu-item-type' => (string) $item['type'],
						'menu-item-object' => (string) $item['object'], 'menu-item-object-id' => (int) $item['object_id'], 'menu-item-status' => (string) $item['status'],
						'menu-item-position' => $index + 1, 'menu-item-parent-id' => $parent, 'menu-item-target' => (string) $item['target'],
						'menu-item-attr-title' => wp_slash( (string) $item['attr_title'] ), 'menu-item-description' => wp_slash( (string) $item['description'] ),
						'menu-item-classes' => implode( ' ', (array) $item['classes'] ), 'menu-item-xfn' => (string) $item['xfn'],
					) );
					if ( is_wp_error( $result ) ) { return $result; } $created[ $index ] = (int) $result;
				}
				return true;
		}
		return new WP_Error( 'animeoid_control_undo_unsupported', 'The recorded operation cannot be undone.', array( 'status' => 409 ) );
	}

	public static function post_state( WP_Post $post ): array { return array( 'post_title' => $post->post_title, 'post_content' => $post->post_content, 'post_excerpt' => $post->post_excerpt, 'post_status' => $post->post_status, 'post_name' => $post->post_name, 'post_date' => $post->post_date, 'post_date_gmt' => $post->post_date_gmt, 'post_author' => (int) $post->post_author, 'post_parent' => (int) $post->post_parent, 'page_template' => (string) get_page_template_slug( $post ) ); }
	public static function media_state( WP_Post $post ): array { return array( 'title' => $post->post_title, 'caption' => $post->post_excerpt, 'description' => $post->post_content, 'alt_text' => (string) get_post_meta( $post->ID, '_wp_attachment_image_alt', true ) ); }
	public static function classic_navigation_state( int $menu_id ) {
		$menu = wp_get_nav_menu_object( $menu_id ); if ( ! $menu ) { return new WP_Error( 'animeoid_control_undo_navigation', 'Classic navigation menu not found.', array( 'status' => 404 ) ); }
		$raw = array_values( (array) wp_get_nav_menu_items( $menu_id, array( 'post_status' => 'publish,draft' ) ) ); $indices = array();
		foreach ( $raw as $index => $item ) { $indices[ (int) $item->ID ] = $index; }
		$items = array(); foreach ( $raw as $index => $item ) { $parent_id = (int) $item->menu_item_parent; $row = array( 'title' => (string) $item->title, 'url' => (string) $item->url, 'type' => (string) $item->type, 'object' => (string) $item->object, 'object_id' => (int) $item->object_id, 'position' => (int) $item->menu_order, 'target' => (string) $item->target, 'attr_title' => (string) $item->attr_title, 'description' => (string) $item->description, 'classes' => array_values( array_filter( (array) $item->classes, 'is_string' ) ), 'xfn' => (string) $item->xfn, 'status' => in_array( (string) $item->post_status, array( 'publish', 'draft' ), true ) ? (string) $item->post_status : 'publish' ); if ( $parent_id && isset( $indices[ $parent_id ] ) ) { $row['parent_index'] = $indices[ $parent_id ]; } $items[] = $row; }
		return array( 'name' => (string) $menu->name, 'items' => $items );
	}

	public static function state_hash( array $state ): string { return hash( 'sha256', wp_json_encode( self::normalize( $state ) ) ); }
	private static function normalize( $value ) { if ( is_array( $value ) ) { if ( array_keys( $value ) !== range( 0, count( $value ) - 1 ) ) { ksort( $value ); } foreach ( $value as $key => $item ) { $value[ $key ] = self::normalize( $item ); } } return $value; }
	private static function comment_action( string $status ): string { return match ( $status ) { 'approved' => 'approve', 'unapproved' => 'hold', 'spam' => 'spam', 'trash' => 'trash', default => 'hold' }; }
	private static function contains_sensitive_key( array $value ): bool { foreach ( $value as $key => $item ) { if ( is_string( $key ) && preg_match( '/pass(word|hash)?|secret|token|api.?key|authorization|cookie|credential/i', $key ) ) { return true; } if ( is_array( $item ) && self::contains_sensitive_key( $item ) ) { return true; } } return false; }
	private function request_id( WP_REST_Request $request ): string { return sanitize_text_field( (string) $request->get_header( 'x-animeoid-request-id' ) ); }
}
