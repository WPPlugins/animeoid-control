<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
/** Version-pinned bridge to the vendor's validated native WordPress abilities. */
final class Animeoid_Control_Breakdance {
 public const READ = array( 'breakdance/get-woocommerce-template', 'breakdance/get-woocommerce-templates', 'breakdance/list-design-libraries', 'breakdance/get-design-library-item', 'breakdance/get-design-library-items', 'breakdance/get-instructions', 'breakdance/get-ecommerce-instructions', 'breakdance/site-info', 'breakdance/get-global-settings', 'breakdance/preview-global-settings-css', 'breakdance/get-settings', 'breakdance/get-post-details', 'breakdance/search-posts', 'breakdance/get-template-conditions', 'breakdance/get-dynamic-fields', 'breakdance/get-dynamic-data-categories', 'breakdance/get-maintenance-mode', 'breakdance/get-css-selectors', 'breakdance/get-post-css-files', 'breakdance/get-css-variables', 'breakdance/get-media-sizes', 'breakdance/get-breakpoints', 'breakdance/get-element-slugs', 'breakdance/get-element-schemas', 'breakdance/get-element-css', 'breakdance/get-dropdown-options', 'breakdance/get-post-tree', 'breakdance/preview-post', 'breakdance/preview-element', 'breakdance/get-element-conditions', 'breakdance/search-condition-values', 'breakdance/get-form-submissions', 'breakdance/get-form-submission', 'breakdance/design-system-init', 'breakdance/get-skill' ); // Generated from the reviewed vendor inventory.
 public const WRITE = array( 'breakdance/delete-woocommerce-template', 'breakdance/create-post', 'breakdance/change-post-status', 'breakdance/set-home-page', 'breakdance/create-template', 'breakdance/set-template-conditions', 'breakdance/create-popup', 'breakdance/set-popup-settings', 'breakdance/create-reusable-global-block', 'breakdance/edit-post', 'breakdance/set-element-conditions', 'breakdance/set-element-variable-overrides', 'breakdance/mark-submission-read', 'breakdance/set-element-animations', 'breakdance/html-to-page' );
 /** Content-only writes; operations that can write CSS, code, global settings or imported library content are not available. */
 public static function writes(): array { return self::WRITE; }
 private static function available() {
  if ( ! defined( '__BREAKDANCE_VERSION' ) || '3.0.0-rc.2' !== __BREAKDANCE_VERSION || ! function_exists( 'wp_get_abilities' ) ) { return Animeoid_Control_Manager::error( 'Native Breakdance workflows require the reviewed 3.0.0-rc.2 package and WordPress abilities API.', 409 ); }
  return true;
 }
 private static function ability( string $name, bool $write ) {
  $ready = self::available(); if ( is_wp_error( $ready ) ) { return $ready; }
  if ( ! in_array( $name, $write ? self::writes() : self::READ, true ) ) { return Animeoid_Control_Manager::error( 'The operation is outside the reviewed Breakdance read/write allowlist.', 403 ); }
  $registered = wp_get_abilities(); $a = $registered[$name] ?? null; return $a ?: Animeoid_Control_Manager::error( 'This native operation is unavailable; required vendor integration may be inactive.', 409 );
 }
 public static function catalog( array $args ) {
  $r = self::available(); if ( is_wp_error( $r ) ) { return $r; }
  $all = array();
  foreach ( array_merge( self::READ, self::writes() ) as $name ) {
   $registered = wp_get_abilities(); $a = $registered[$name] ?? null; if ( ! $a ) { continue; }
   $all[] = array( 'name' => $name, 'description' => $a->get_description(), 'input_schema' => $a->get_input_schema(), 'read_only' => in_array( $name, self::READ, true ) );
  }
  $offset = min( 100, max( 0, (int) ( $args['offset'] ?? 0 ) ) );
  $state = self::state( $args ); if ( is_wp_error( $state ) ) { return $state; }
  return array( 'vendor_version' => __BREAKDANCE_VERSION, 'total' => count( $all ), 'items' => array_slice( $all, $offset, 10 ), 'next_offset' => $offset + 10 < count( $all ) ? $offset + 10 : null, 'fingerprint' => Animeoid_Control_Manager::fingerprint( $state ), 'policy' => 'Native permissions and input validation remain enforced. Mutations use one exact in-chat approval for the entire bounded workflow. External bug reporting is excluded. Recovery snapshots do not provide automatic full-site rollback.' );
 }
 public static function read( array $args ) {
  $a = self::ability( (string) $args['ability'], false ); if ( is_wp_error( $a ) ) { return $a; }
  return $a->execute( (array) ( $args['input'] ?? array() ) );
 }
 /** Hash bounded vendor-owned configuration and referenced native document state without returning secrets. */
 private static function state( array $args ) {
  global $wpdb;
  $rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name LIMIT 501", $wpdb->esc_like( 'breakdance_' ) . '%' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- lists this plugin's own records by name prefix; WordPress has no API for that, and the list must be current. The query is bounded.
  if ( count( $rows ) > 500 ) { return Animeoid_Control_Manager::error( 'Vendor settings exceed the bounded workflow state limit.' ); }
  // Exclude ephemeral generated caches, logs and transient data from stale-edit detection.
  $options = array(); foreach ( $rows as $row ) { if ( ! preg_match( '/cache|transient|log|revision|last_run|last_update/i', $row['option_name'] ) ) { $options[$row['option_name']] = $row['option_value']; } }
  $posts = array();
  $ids = array_values( array_unique( array_map( 'absint', (array) ( $args['post_ids'] ?? array() ) ) ) );
  if ( count( $ids ) > 20 || in_array( 0, $ids, true ) ) { return Animeoid_Control_Manager::error( 'Specify at most 20 positive workflow target IDs.' ); }
  foreach ( $ids as $id ) { $post = get_post( $id ); if ( ! $post || ! current_user_can( 'edit_post', $id ) ) { return Animeoid_Control_Manager::error( 'A workflow target is unavailable or not editable.', 403 ); } $posts[] = $post; }
  $documents = array(); foreach ( $posts as $post ) { $documents[$post->ID] = array( 'post' => $post, 'meta' => get_post_meta( $post->ID ) ); }
  $templates = array(); foreach ( (array) ( $args['templates'] ?? array() ) as $template ) { if ( ! is_string( $template ) || count( $templates ) >= 20 ) { return Animeoid_Control_Manager::error( 'Specify at most 20 exact WooCommerce template paths.' ); } $a = self::ability( 'breakdance/get-woocommerce-template', false ); if ( is_wp_error( $a ) ) { return $a; } $data = $a->execute( array( 'template' => $template ) ); if ( is_wp_error( $data ) ) { return $data; } $templates[$template] = $data; }
  $state = array( 'templates' => $templates, 'options' => $options, 'documents' => $documents, 'front_page' => get_option( 'page_on_front' ), 'posts_page' => get_option( 'page_for_posts' ), 'show_on_front' => get_option( 'show_on_front' ) );
  if ( strlen( wp_json_encode( $state ) ) > 2097152 ) { return Animeoid_Control_Manager::error( 'Vendor state exceeds the 2 MB workflow snapshot limit.' ); }
  return $state;
 }
 public static function workflow( array $args ) {
  $r = self::available(); if ( is_wp_error( $r ) ) { return $r; }
  $steps = $args['steps'] ?? null;
  if ( ! is_array( $steps ) || ! array_is_list( $steps ) || ! $steps || count( $steps ) > 20 || strlen( wp_json_encode( $steps ) ) > 524288 ) { return Animeoid_Control_Manager::error( 'Provide 1–20 exact native operations within 512 KB.' ); }
  $abilities = array();
  foreach ( $steps as $step ) {
   if ( ! is_array( $step ) || array_diff( array_keys( $step ), array( 'ability', 'input' ) ) || ! is_string( $step['ability'] ?? null ) || ! is_array( $step['input'] ?? null ) ) { return Animeoid_Control_Manager::error( 'Each step requires exactly an ability and input object.' ); }
   $a = self::ability( $step['ability'], true ); if ( is_wp_error( $a ) ) { return $a; }
   $r = $a->validate_input( $step['input'] ); if ( is_wp_error( $r ) ) { return $r; }
   $r = $a->check_permissions( $step['input'] ); if ( is_wp_error( $r ) ) { return $r; } if ( ! $r ) { return Animeoid_Control_Manager::error( 'The vendor denied permission for a workflow step.', 403 ); }
   $target = (int) ( $step['input']['post_id'] ?? $step['input']['id'] ?? 0 );
   if ( $target && ! in_array( $target, array_map( 'absint', (array) ( $args['post_ids'] ?? array() ) ), true ) ) { return Animeoid_Control_Manager::error( 'Include each native target ID in post_ids when reading the catalog and executing the exact workflow.' ); }
   if ( in_array( $step['ability'], array( 'breakdance/set-woocommerce-template', 'breakdance/delete-woocommerce-template' ), true ) && ! in_array( $step['input']['template'] ?? '', (array) ( $args['templates'] ?? array() ), true ) ) { return Animeoid_Control_Manager::error( 'Bind WooCommerce template paths in templates before approving a workflow.' ); }
   $abilities[] = $a;
  }
  $state = self::state( $args ); if ( is_wp_error( $state ) ) { return $state; }
  foreach ( array( Animeoid_Control_Manager::confirmed( $args ), Animeoid_Control_Manager::stale( Animeoid_Control_Manager::fingerprint( $state ), $args ) ) as $r ) { if ( is_wp_error( $r ) ) { return $r; } }
  $r = Animeoid_Control_Security::require_approval( 'run_breakdance_workflow', $args ); if ( is_wp_error( $r ) ) { return $r; }
  $snapshot_state = $state; foreach ( $snapshot_state['options'] as $key => $value ) { if ( preg_match( '/key|password|secret|token|license|credential/i', $key ) ) { $snapshot_state['options'][$key] = '[redacted]'; } }
  $snapshot = Animeoid_Control_Manager::snapshot( 'run_breakdance_workflow', $snapshot_state ); if ( is_wp_error( $snapshot ) ) { return $snapshot; }
  $results = array();
  foreach ( $steps as $index => $step ) {
   try { $result = $abilities[$index]->execute( $step['input'] ); }
   catch ( Throwable $e ) { $result = Animeoid_Control_Manager::error( 'The native operation threw an error; inspect its outcome before another operation.', 500 ); }
   if ( is_wp_error( $result ) ) { return array( 'completed' => false, 'completed_steps' => count( $results ), 'failed_step' => $index, 'results' => $results, 'error' => array( 'code' => $result->get_error_code(), 'message' => $result->get_error_message() ), 'snapshot_id' => $snapshot['id'], 'automatic_rollback' => false, 'retry_policy' => 'Do not repeat the entire workflow with a new key. Reconcile the failed step; earlier completed steps were not rolled back.' ); }
   $results[] = array( 'ability' => $step['ability'], 'result' => $result );
  }
  Animeoid_Control_Manager::changed( 'run_breakdance_workflow', 'post', 0, 'Owner-approved native Breakdance workflow completed.', array( 'steps' => count( $results ), 'snapshot_id' => $snapshot['id'] ) );
  return array( 'completed' => true, 'results' => $results, 'snapshot_id' => $snapshot['id'], 'render_verification_required' => true );
 }
}
