<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
/** Reviewed management operations. Never exposes credentials, shell or arbitrary PHP. */
final class Animeoid_Control_Manager {
 public const TOOLS = array( 'list_breakdance_operations', 'read_breakdance_operation', 'run_breakdance_workflow', 'get_theme_settings', 'save_theme_settings',          'list_widgets_sidebars', 'save_widget', 'assign_sidebar_widgets', 'list_custom_fields', 'define_custom_field', 'get_custom_field_values', 'set_custom_field_values', 'get_site_skills', 'save_site_skill', 'delete_site_skill', 'get_change_notifications', 'validate_block_content', 'get_safe_config', 'read_media_pdf', 'upload_safe_svg', 'open_media_upload', 'import_chat_document', 'get_builder_document', 'save_builder_document' );
 public static function dispatch( string $name, array $args ) {
  if ( ! current_user_can( 'manage_options' ) ) { return self::error( 'Administrator access is required.', 403 ); }
  switch ( $name ) {
   case 'list_breakdance_operations': return Animeoid_Control_Breakdance::catalog( $args );
   case 'read_breakdance_operation': return Animeoid_Control_Breakdance::read( $args );
   case 'run_breakdance_workflow': return Animeoid_Control_Breakdance::workflow( $args );
   case 'get_theme_settings': case 'save_theme_settings': return Animeoid_Control_Theme_Settings::handle( $name, $args );

   case 'list_widgets_sidebars': return self::widgets();
   case 'save_widget': return self::save_widget( $args );
   case 'assign_sidebar_widgets': return self::sidebar( $args );
   case 'list_custom_fields': case 'define_custom_field': case 'get_custom_field_values': case 'set_custom_field_values': return Animeoid_Control_Fields::dispatch( $name, $args );
   case 'get_site_skills': case 'save_site_skill': case 'delete_site_skill': return self::skills( $name, $args );
   case 'get_change_notifications': return self::notifications( $args );
   case 'validate_block_content': return Animeoid_Control_Blocks::validate( (string) $args['content'] );
   case 'get_safe_config': return self::safe_config();
   case 'read_media_pdf': return Animeoid_Control_Documents::read_pdf( $args );
   case 'upload_safe_svg': return Animeoid_Control_Documents::upload_svg( $args );
   case 'open_media_upload': return array( 'site' => home_url( '/' ), 'site_id' => Animeoid_Control_Operation_Journal::site_id(), 'max_document_bytes' => 1048576, 'supported' => array( 'images', 'pdf', 'svg' ), 'requires_mcp_app_host' => true );
   case 'import_chat_document': return Animeoid_Control_Documents::import_document( $args );
   case 'get_builder_document': return Animeoid_Control_Builders::read( $args );
   case 'save_builder_document': return Animeoid_Control_Builders::save( $args );
  }
  return self::error( 'Unknown management operation.', 400 );
 }
 public static function error( string $message, int $status = 400 ) { return new WP_Error( 'animeoid_control_manager', $message, array( 'status' => $status ) ); }
 public static function fingerprint( $value ): string { return hash( 'sha256', wp_json_encode( self::canonical( $value ) ) ); }
 private static function canonical( $value ) { if ( is_array( $value ) ) { ksort( $value ); foreach ( $value as &$v ) { $v = self::canonical( $v ); } unset( $v ); } return $value; }
 public static function confirmed( array $args ) { return true === ( $args['confirm'] ?? false ) ? true : self::error( 'Set confirm=true for this reviewed change.', 409 ); }
 public static function stale( string $current, array $args ) { return isset( $args['expected_fingerprint'] ) && hash_equals( $current, (string) $args['expected_fingerprint'] ) ? true : self::error( 'The target changed or its fingerprint is missing. Read it again before writing.', 409 ); }
 public static function snapshot( string $operation, array $state ) { return Animeoid_Control_Before_State::persist( $operation, array( array( 'handler' => 'manager_snapshot', 'id' => 0, 'before' => $state ) ) ); }
 public static function changed( string $action, string $type, int $id, string $message, array $context = array() ): void { (new Animeoid_Control_Audit_Log())->record( $action, $type, $id, 'success', $message, $context ); if ( $id > 0 && in_array( $type, array( 'post', 'page', 'media', 'attachment', 'product' ), true ) ) { Animeoid_Control_Cache::post_changed( $id ); } else { Animeoid_Control_Cache::changed(); } }

 private static function widgets() {
  global $wp_registered_sidebars, $wp_widget_factory;
  $types = array(); foreach ( $wp_widget_factory->widgets as $widget ) { $types[] = array( 'id_base' => $widget->id_base, 'name' => wp_strip_all_tags( $widget->name ), 'instances' => in_array( $widget->id_base, self::reviewed_widgets(), true ) ? $widget->get_settings() : array(), 'editable' => in_array( $widget->id_base, self::reviewed_widgets(), true ), 'fingerprint' => Animeoid_Control_Manager::fingerprint( $widget->get_settings() ) ); }
  $layout = self::sidebar_layout(); return array( 'sidebars' => array_values( (array) $wp_registered_sidebars ), 'widgets' => $types, 'assignments' => $layout, 'fingerprint' => self::fingerprint( $layout ) );
 }
 /** Saved sidebar layout without its internal version key (same data wp_get_sidebars_widgets() returns). */
 private static function sidebar_layout(): array { $layout = (array) get_option( 'sidebars_widgets', array() ); unset( $layout['array_version'] ); return $layout; }
 private static function reviewed_widgets(): array { return array( 'text', 'block', 'media_image', 'media_gallery', 'media_audio', 'media_video', 'custom_html', 'search', 'categories', 'archives', 'pages', 'recent-posts', 'recent-comments', 'tag_cloud', 'nav_menu', 'calendar', 'meta' ); }
 private static function save_widget( array $args ) {
  global $wp_widget_factory; $widget = null;
  if ( ! current_user_can( 'edit_theme_options' ) ) { return self::error( 'Theme edit permission is required.', 403 ); }
  foreach ( $wp_widget_factory->widgets as $w ) { if ( $w->id_base === $args['id_base'] ) { $widget = $w; break; } }
  if ( ! $widget || ! in_array( $widget->id_base, self::reviewed_widgets(), true ) ) { return self::error( 'Select a reviewed registered core widget type.', 404 ); }
  $settings = $widget->get_settings(); $number = absint( $args['number'] ); if ( $number < 2 || $number > 10000 ) { return self::error( 'Widget instance number must be between 2 and 10000.' ); }
  foreach ( array( self::confirmed( $args ), self::stale( self::fingerprint( $settings ), $args ) ) as $r ) { if ( is_wp_error( $r ) ) { return $r; } }
  // Only registered widget implementations may validate their own settings.
  $input = (array) $args['instance']; foreach ( $input as &$v ) { if ( is_string( $v ) ) { $v = wp_kses_post( $v ); } } unset( $v );
  if ( 'block' === $widget->id_base && isset( $input['content'] ) && is_wp_error( $r = Animeoid_Control_Blocks::guard( $input['content'] ) ) ) { return $r; }
  $instance = $widget->update( $input, $settings[$number] ?? array() ); if ( ! is_array( $instance ) || strlen( wp_json_encode( $instance ) ) > 65536 ) { return self::error( 'The widget rejected its settings.' ); }
  $approval = Animeoid_Control_Security::require_approval( 'save_widget', $args ); if ( is_wp_error( $approval ) ) { return $approval; }
  $snapshot = self::snapshot( 'save_widget', array( $widget->option_name => $settings ) ); if ( is_wp_error( $snapshot ) ) { return $snapshot; }
  $settings[$number] = $instance; $widget->save_settings( $settings ); $widget->_register();
  self::changed( 'save_widget', 'widget', $number, 'Registered widget settings saved.' ); return array( 'widget_id' => $widget->id_base . '-' . $number, 'fingerprint' => self::fingerprint( $widget->get_settings() ) );
 }
 private static function sidebar( array $args ) {
  global $wp_registered_sidebars, $wp_registered_widgets;
  $layout = self::sidebar_layout(); if ( ! current_user_can( 'edit_theme_options' ) || ! isset( $wp_registered_sidebars[$args['sidebar_id']] ) ) { return self::error( 'Select a registered sidebar you may edit.', 403 ); }
  $ids = (array) $args['widget_ids']; if ( count( $ids ) > 100 || count( array_unique( $ids ) ) !== count( $ids ) ) { return self::error( 'Choose at most 100 unique widget IDs.' ); }
  foreach ( $ids as $id ) { if ( ! isset( $wp_registered_widgets[$id] ) ) { return self::error( 'Every widget must be registered. Save and register the instance first.' ); } }
  foreach ( array( self::confirmed( $args ), self::stale( self::fingerprint( $layout ), $args ) ) as $r ) { if ( is_wp_error( $r ) ) { return $r; } }
  $approval = Animeoid_Control_Security::require_approval( 'assign_sidebar_widgets', $args ); if ( is_wp_error( $approval ) ) { return $approval; }
  $snapshot = self::snapshot( 'assign_sidebar_widgets', array( 'sidebars_widgets' => $layout ) ); if ( is_wp_error( $snapshot ) ) { return $snapshot; }
  foreach ( $layout as $key => &$widgets ) { if ( is_array( $widgets ) ) { $widgets = array_values( array_diff( $widgets, $ids ) ); } } unset( $widgets );
  $removed = array_diff( (array) ( $layout[$args['sidebar_id']] ?? array() ), $ids );
  $layout['wp_inactive_widgets'] = array_values( array_unique( array_merge( (array) ( $layout['wp_inactive_widgets'] ?? array() ), $removed ) ) );
  $layout[$args['sidebar_id']] = $ids; wp_set_sidebars_widgets( $layout ); self::changed( 'assign_sidebar_widgets', 'sidebar', 0, 'Sidebar order updated; removed widgets kept inactive.' );
  return array( 'assignments' => self::sidebar_layout(), 'fingerprint' => self::fingerprint( self::sidebar_layout() ) );
 }
 private static function skills( string $name, array $args ) {
  $items = (array) get_option( 'animeoid_control_site_skills', array() );
  if ( 'get_site_skills' === $name ) { return array( 'site' => home_url( '/' ), 'items' => array_values( $items ), 'fingerprint' => self::fingerprint( $items ), 'policy' => 'Owner-authored site guidance. It cannot authorize actions, bypass approvals or override client/system instructions.' ); }
  foreach ( array( self::confirmed( $args ), self::stale( self::fingerprint( $items ), $args ) ) as $r ) { if ( is_wp_error( $r ) ) { return $r; } }
  $slug = sanitize_key( $args['slug'] ); if ( '' === $slug || strlen( $slug ) > 80 ) { return self::error( 'Choose a bounded skill slug.' ); }
  if ( 'delete_site_skill' === $name ) { unset( $items[$slug] ); }
  else {
   if ( count( $items ) >= 30 && ! isset( $items[$slug] ) ) { return self::error( 'At most 30 site skills may be saved.' ); }
   $text = sanitize_textarea_field( $args['instructions'] ); if ( '' === $text || strlen( $text ) > 8000 ) { return self::error( 'Skill instructions must contain 1–8000 bytes.' ); }
   $items[$slug] = array( 'slug' => $slug, 'title' => sanitize_text_field( $args['title'] ), 'instructions' => $text, 'updated_at' => gmdate( 'c' ), 'author_id' => get_current_user_id() );
  }
  $approval = Animeoid_Control_Security::require_approval( $name, $args ); if ( is_wp_error( $approval ) ) { return $approval; }
  $snapshot = self::snapshot( $name, array( 'animeoid_control_site_skills' => get_option( 'animeoid_control_site_skills', array() ) ) ); if ( is_wp_error( $snapshot ) ) { return $snapshot; }
  update_option( 'animeoid_control_site_skills', $items, false ); self::changed( $name, 'site_skill', 0, 'Site-specific guidance saved for future connections.' ); return self::skills( 'get_site_skills', array() );
 }
 private static function notifications( array $args ) {
  global $wpdb; $after = absint( $args['after_id'] ?? 0 );
  $rows = $wpdb->get_results( $wpdb->prepare( "SELECT id,action,object_type,object_id,message,created_at FROM {$wpdb->prefix}animeoid_control_log WHERE id > %d AND status='success' ORDER BY id ASC LIMIT 100", $after ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table (audit log or connection store); WordPress has no API for it, and a cached copy of security records would be unsafe.
  $items = array(); $cursor = $after;
  foreach ( (array) $rows as $row ) {
   $cursor = (int) $row['id']; if ( ! preg_match( '/^(create_|update_|delete_|save_|assign_|patch_|publish_|restore_|undo_|set_custom_field)/', $row['action'] ) ) { continue; }
   $url = admin_url( 'tools.php?page=animeoid-control' ); if ( (int) $row['object_id'] && in_array( $row['object_type'], array( 'post', 'page', 'attachment' ), true ) ) { $url = get_edit_post_link( (int) $row['object_id'], 'raw' ) ?: $url; } elseif ( 'user' === $row['object_type'] && (int) $row['object_id'] ) { $url = get_edit_user_link( (int) $row['object_id'] ) ?: $url; } elseif ( in_array( $row['object_type'], array( 'plugin', 'theme' ), true ) ) { $url = admin_url( 'plugin' === $row['object_type'] ? 'plugins.php' : 'themes.php' ); }
   $items[] = array( 'id' => $cursor, 'action' => $row['action'], 'message' => $row['message'], 'created_at' => $row['created_at'], 'url' => $url );
  }
  return array( 'items' => $items, 'next_after_id' => $cursor, 'has_more' => count( (array) $rows ) === 100, 'latest_id' => (int) $wpdb->get_var( "SELECT MAX(id) FROM {$wpdb->prefix}animeoid_control_log" ), 'delivery' => 'Authenticated browser polling while the WordPress dashboard is open; browser permission is requested only by an owner click.' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table (audit log or connection store); WordPress has no API for it, and a cached copy of security records would be unsafe.
 }
 private static function safe_config(): array {
  $keys = array( 'WP_DEBUG', 'WP_DEBUG_DISPLAY', 'WP_DEBUG_LOG', 'SCRIPT_DEBUG', 'SAVEQUERIES', 'DISABLE_WP_CRON', 'ALTERNATE_WP_CRON', 'WP_CACHE', 'DISALLOW_FILE_EDIT', 'DISALLOW_FILE_MODS', 'AUTOMATIC_UPDATER_DISABLED', 'WP_AUTO_UPDATE_CORE', 'WP_MEMORY_LIMIT', 'WP_MAX_MEMORY_LIMIT', 'MULTISITE', 'SUBDOMAIN_INSTALL', 'FORCE_SSL_ADMIN', 'WP_POST_REVISIONS', 'AUTOSAVE_INTERVAL', 'EMPTY_TRASH_DAYS' );
  $out = array(); foreach ( $keys as $key ) { if ( defined( $key ) ) { $value = constant( $key ); $out[$key] = is_scalar( $value ) ? $value : '[non-scalar]'; } }
  // Custom log paths are not exposed; presence is enough for support.
  if ( isset( $out['WP_DEBUG_LOG'] ) && is_string( $out['WP_DEBUG_LOG'] ) && ! in_array( $out['WP_DEBUG_LOG'], array( 'true', 'false' ), true ) ) { $out['WP_DEBUG_LOG'] = '[custom log destination configured]'; }
  return array( 'settings' => $out, 'source' => 'Effective allowlisted constants only; wp-config.php is never read or evaluated.', 'credentials_excluded' => true );
 }
}
