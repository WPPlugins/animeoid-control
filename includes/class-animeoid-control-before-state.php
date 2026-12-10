<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
/** Persist recoverable target state before approved mutations, then register exact inverse actions. */
final class Animeoid_Control_Before_State {
 private static array $pending = array();
 public static function prepare( string $operation, array $args ) {
  if ( ! Animeoid_Control_Security::critical_operation( $operation, $args ) ) { return true; }
  $records = array();
  if ( 'bulk_update_posts' === $operation ) {
   foreach ( (array) ( $args['items'] ?? array() ) as $item ) { $post = get_post( absint( $item['id'] ?? 0 ) ); if ( $post && current_user_can( 'edit_post', $post->ID ) ) { $records[] = array( 'handler' => 'post', 'id' => $post->ID, 'before' => Animeoid_Control_Undo::post_state( $post ) ); } }
  }
  elseif ( 'admin_content_search_replace' === $operation ) {
   $ids = array_slice( array_map( 'absint', (array) ( $args['_binding']['post_ids'] ?? array() ) ), 0, 100 );
   foreach ( $ids as $id ) { $post = get_post( $id ); if ( $post && current_user_can( 'edit_post', $id ) ) { $records[] = array( 'handler' => 'post', 'id' => (int) $id, 'before' => Animeoid_Control_Undo::post_state( $post ) ); } }
  }
  // Unsupported effects never get a false undo promise. File recovery for plugins and themes relies on WordPress.org packages and the site's own backups.
  if ( empty( $records ) ) { return true; }
  if ( in_array( $operation, array( 'admin_content_search_replace', 'bulk_update_posts' ), true ) && $records ) { $batch = array(); foreach ( $records as $record ) { $batch[ $record['id'] ] = $record['before']; } $records = array( array( 'handler' => 'batch_posts', 'id' => 0, 'before' => array( 'posts' => $batch ) ) ); }
  $snapshot = self::persist( $operation, $records ); if ( is_wp_error( $snapshot ) ) { return $snapshot; }
  self::$pending[] = $snapshot;
  (new Animeoid_Control_Audit_Log())->record( 'before_state_saved', 'recovery', 0, 'success', 'Bounded recovery state saved before the approved change.', array( 'snapshot_id' => $snapshot['id'], 'operation' => $operation, 'targets' => count( $records ), 'retention_days' => 30 ) );
  return true;
 }
 public static function persist( string $operation, array $records ) {
  $id = 'pre-' . bin2hex( random_bytes( 16 ) );
  $snapshot = array( 'id' => $id, 'operation' => $operation, 'user_id' => get_current_user_id(), 'client_id' => Animeoid_Control_Security::$client_id, 'created_at' => time(), 'records' => $records );
  if ( strlen( (string) wp_json_encode( $snapshot ) ) > 1048576 || ! (new Animeoid_Control_OAuth_Store())->put( 'before_state', $id, $snapshot, 30 * DAY_IN_SECONDS ) ) { return new WP_Error( 'animeoid_control_snapshot_failed', 'The before-state snapshot could not be saved. Nothing ran.', array( 'status' => 503 ) ); }
  return $snapshot;
 }

 public static function finish(): void {
  $snapshots = self::$pending; self::$pending = array();
  foreach ( $snapshots as $snapshot ) {
   foreach ( $snapshot['records'] as $record ) {
    $after = self::current( $record );
    if ( is_array( $after ) && Animeoid_Control_Undo::state_hash( $after ) !== Animeoid_Control_Undo::state_hash( $record['before'] ) ) { Animeoid_Control_Undo::commit( $record['handler'], $snapshot['operation'], 'post' === $record['handler'] ? 'post' : 'security', $record['id'], $record['before'], $after ); }
   }
  }
 }
 private static function current( array $record ) {
  if ( 'batch_posts' === $record['handler'] ) { $posts = array(); foreach ( array_keys( $record['before']['posts'] ) as $id ) { $post = get_post( $id ); if ( ! $post ) { return null; } $posts[ $id ] = Animeoid_Control_Undo::post_state( $post ); } return array( 'posts' => $posts ); }
  if ( 'post' === $record['handler'] ) { $post = get_post( $record['id'] ); return $post ? Animeoid_Control_Undo::post_state( $post ) : null; }
  if ( 'user_role' === $record['handler'] ) { $user = get_userdata( $record['id'] ); return $user ? array( 'roles' => array_values( $user->roles ) ) : null; }
  if ( 'role_caps' === $record['handler'] ) { $role = get_role( $record['before']['role'] ); return $role ? array( 'role' => $record['before']['role'], 'capabilities' => $role->capabilities ) : null; }
  if ( 'settings' === $record['handler'] ) { $out = array(); foreach ( array_keys( $record['before'] ) as $key ) { $out[ $key ] = get_option( $key ); } return $out; }
  return null;
 }
}
