<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Non-destructive image derivatives and resumable read-only network audits. */
final class Animeoid_Control_Workflow_Services {
 private Animeoid_Control_Audit_Log $audit;
 public function __construct( Animeoid_Control_Audit_Log $audit ) { $this->audit = $audit; add_action( 'animeoid_control_audit_tick', array( $this, 'cron_tick' ), 10, 1 ); add_action( 'animeoid_control_workflow_cleanup', array( $this, 'cleanup_jobs' ) ); }
 private function error( string $code, string $message, int $status = 409 ) { return new WP_Error( 'animeoid_services_' . $code, $message, array( 'status' => $status ) ); }
 public function optimize_image( WP_REST_Request $r ) {
  if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'upload_files' ) ) { return $this->error( 'permission', 'Administrator media access required.', 403 ); }
  $id = absint( $r->get_param( 'media_id' ) );
  if ( ! wp_attachment_is_image( $id ) || ! current_user_can( 'edit_post', $id ) ) { return $this->error( 'image', 'Editable image attachment required.', 400 ); }
  $mime = get_post_mime_type( $id ); if ( ! in_array( $mime, array( 'image/jpeg', 'image/png', 'image/webp' ), true ) ) { return $this->error( 'format', 'Only JPEG, PNG and WebP are supported. Animated formats are left unchanged.', 400 ); }
  $file = get_attached_file( $id ); $uploads = wp_upload_dir(); $real = realpath( $file ?: '' ); $base = realpath( $uploads['basedir'] );
  if ( ! $real || ! $base || ! str_starts_with( $real, $base . DIRECTORY_SEPARATOR ) || is_link( $file ) || ! is_file( $file ) || filesize( $file ) > 20971520 ) { return $this->error( 'file', 'Readable, bounded local upload required.' ); }
  $dimensions = wp_getimagesize( $real );
  if ( ! $dimensions || $dimensions[0] * $dimensions[1] > 16777216 ) { return $this->error( 'pixels', 'Source exceeds the 16-megapixel processing limit.', 413 ); }
  $prefix = file_get_contents( $real, false, null, 0, 1048576 );
  if ( ( 'image/webp' === $mime && str_contains( $prefix, 'ANIM' ) ) || ( 'image/png' === $mime && str_contains( $prefix, 'acTL' ) ) ) { return $this->error( 'animation', 'Animated images cannot be flattened by this workflow.', 400 ); }
  $width = max( 1, min( 4096, absint( $r->get_param( 'max_width' ) ?: 1920 ) ) ); $height = max( 1, min( 4096, absint( $r->get_param( 'max_height' ) ?: 1920 ) ) ); $quality = max( 40, min( 95, absint( $r->get_param( 'quality' ) ?: 82 ) ) );
  $output = (string) ( $r->get_param( 'output_mime' ) ?: 'image/webp' ); if ( ! in_array( $output, array( 'image/jpeg', 'image/png', 'image/webp' ), true ) ) { return $this->error( 'output', 'Unsupported output format.', 400 ); }
  $alt = sanitize_text_field( (string) $r->get_param( 'alt_text' ) ); $target = absint( $r->get_param( 'featured_post_id' ) );
  if ( $target && ( ! current_user_can( 'edit_post', $target ) || 'draft' !== get_post_status( $target ) ) ) { return $this->error( 'target', 'Automatic featured-image assignment is limited to editable drafts.' ); }
  $plan = array( 'media_id' => $id, 'source_sha256' => hash_file( 'sha256', $real ), 'max_width' => $width, 'max_height' => $height, 'quality' => $quality, 'output_mime' => $output, 'alt_text' => $alt, 'featured_post_id' => $target ); $hash = hash( 'sha256', wp_json_encode( $plan ) );
  if ( ! $r->get_param( 'confirm' ) ) { return rest_ensure_response( array( 'dry_run' => true, 'plan' => $plan, 'plan_fingerprint' => $hash, 'original_preserved' => true, 'creates_new_attachment' => true ) ); }
  if ( ! hash_equals( $hash, (string) $r->get_param( 'expected_plan_fingerprint' ) ) ) { return $this->error( 'stale', 'Source image or planned settings changed. Preview again.' ); }
  $key = 'animeoid_image_result_' . hash( 'sha256', get_current_user_id() . '|' . Animeoid_Control_Security::$client_id . '|' . $hash ); $prior = get_option( $key );
  if ( is_array( $prior ) && isset( $prior['attachment_id'] ) ) { return rest_ensure_response( $prior ); }
  if ( ! add_option( $key, array( 'state' => 'started' ), '', false ) ) { return $this->error( 'unknown', 'This exact derivative already started. Inspect media before retrying.' ); }
  require_once ABSPATH . 'wp-admin/includes/image.php';
  $editor = wp_get_image_editor( $real ); if ( is_wp_error( $editor ) ) { delete_option( $key ); return $editor; }
  $editor->set_quality( $quality ); $result = $editor->resize( $width, $height, false ); if ( is_wp_error( $result ) ) { delete_option( $key ); return $result; }
  $ext = array( 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp' )[$output];
  $name = wp_unique_filename( $uploads['path'], 'animeoid-' . $id . '-' . substr( $hash, 0, 12 ) . '.' . $ext ); $saved = $editor->save( trailingslashit( $uploads['path'] ) . $name, $output );
  if ( is_wp_error( $saved ) ) { delete_option( $key ); return $saved; }
  $attachment = wp_insert_attachment( array( 'post_mime_type' => $saved['mime-type'], 'post_title' => sanitize_text_field( get_the_title( $id ) ) . ' optimized', 'post_status' => 'inherit' ), $saved['path'], 0, true );
  if ( is_wp_error( $attachment ) ) { wp_delete_file( $saved['path'] ); delete_option( $key ); return $attachment; }
  $meta = wp_generate_attachment_metadata( $attachment, $saved['path'] ); wp_update_attachment_metadata( $attachment, $meta ); update_post_meta( $attachment, '_wp_attachment_image_alt', $alt ); update_post_meta( $attachment, '_animeoid_source_attachment', $id );
  $result = array( 'created_at' => time(), 'attachment_id' => $attachment, 'source_id' => $id, 'original_preserved' => true, 'url' => wp_get_attachment_url( $attachment ), 'bytes_before' => filesize( $real ), 'bytes_after' => filesize( $saved['path'] ), 'width' => $saved['width'], 'height' => $saved['height'], 'plan_fingerprint' => $hash, 'verified' => is_file( get_attached_file( $attachment ) ) );
  update_option( $key, $result, false );
  if ( $target ) { set_post_thumbnail( $target, $attachment ); $result['featured_image_verified'] = get_post_thumbnail_id( $target ) === $attachment; update_option( $key, $result, false ); }
  $this->audit->record( 'optimize_image_workflow', 'media', $attachment, 'success', 'New optimized image created; original preserved.', array( 'source_id' => $id ) ); return rest_ensure_response( $result );
 }
 private function job_key( string $id ): string { return 'animeoid_control_audit_job_' . $id; }
 private function owner(): string { return hash( 'sha256', get_current_user_id() . '|' . Animeoid_Control_Security::$client_id ); }
 private function public_job( array $job ): array { unset( $job['owner'], $job['actor'], $job['client_id'], $job['origin'] ); return $job; }
 public function create_audit( WP_REST_Request $r ) {
  if ( ! current_user_can( 'manage_options' ) ) { return $this->error( 'permission', 'Administrator required.', 403 ); }
  global $wpdb; $count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s AND LENGTH(option_name) = %d", $wpdb->esc_like( 'animeoid_control_audit_job_' ) . '%', strlen( 'animeoid_control_audit_job_' ) + 32 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- lists this plugin's own records by name prefix; WordPress has no API for that, and the list must be current. The query is bounded.
  if ( $count >= 50 ) { return $this->error( 'capacity', 'Audit queue storage is full. Cancel or complete pending jobs and let expired receipts be cleaned up.', 429 ); }
  $sites = array_values( array_unique( array_map( 'absint', (array) ( $r->get_param( 'blog_ids' ) ?: array( get_current_blog_id() ) ) ) ) );
  if ( count( $sites ) > 20 || ! count( $sites ) ) { return $this->error( 'sites', 'Choose 1–20 network site IDs.', 400 ); }
  if ( $sites !== array( get_current_blog_id() ) && ( ! is_multisite() || ! current_user_can( 'manage_network' ) ) ) { return $this->error( 'network', 'Cross-blog audits require WordPress multisite network access. Independent websites use their own connectors.', 403 ); }
  if ( is_multisite() ) { foreach ( $sites as $id ) { if ( ! get_site( $id ) ) { return $this->error( 'site', 'Unknown network site.', 404 ); } } }
  $background = ! empty( $r->get_param( 'background' ) );
  $job = array( 'id' => bin2hex( random_bytes( 16 ) ), 'owner' => $this->owner(), 'actor' => get_current_user_id(), 'client_id' => Animeoid_Control_Security::$client_id, 'origin' => get_current_blog_id(), 'created_at' => time(), 'blog_ids' => $sites, 'site_cursor' => 0, 'after_id' => 0, 'status' => 'queued', 'pages_checked' => 0, 'issues' => array(), 'issue_count' => 0, 'background' => $background, 'scheduler_note' => ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) ? 'WP-Cron spawning disabled; use a permitted scheduler or explicit ticks.' : 'WP-Cron depends on traffic or a permitted host scheduler.', 'read_only_targets' => true, 'last_error' => '' );
  add_option( $this->job_key( $job['id'] ), $job, '', false ); if ( $background ) { wp_schedule_single_event( time() + 5, 'animeoid_control_audit_tick', array( $job['id'] ) ); }
  return rest_ensure_response( $this->public_job( $job ) );
 }
 public function audit_job( WP_REST_Request $r ) {
  if ( ! current_user_can( 'manage_options' ) ) { return $this->error( 'permission', 'Administrator required.', 403 ); }
  $id = (string) $r->get_param( 'job_id' ); if ( ! preg_match( '/^[a-f0-9]{32}$/D', $id ) ) { return $this->error( 'id', 'Invalid job ID.', 400 ); }
  $job = get_option( $this->job_key( $id ) ); if ( ! is_array( $job ) || ! hash_equals( $job['owner'], $this->owner() ) || $job['origin'] !== get_current_blog_id() ) { return $this->error( 'job', 'Job missing or belongs to another owner/client.', 404 ); }
  $action = (string) ( $r->get_param( 'action' ) ?: 'status' );
  if ( 'cancel' === $action ) { if ( get_option( $this->job_key( $id ) . '_lock' ) ) { return $this->error( 'busy', 'Wait for the current audit tick before cancelling.' ); } $job['status'] = 'cancelled'; update_option( $this->job_key( $id ), $job, false ); wp_clear_scheduled_hook( 'animeoid_control_audit_tick', array( $id ) ); }
  elseif ( 'tick' === $action ) { return $this->tick( $job ); }
  elseif ( 'status' !== $action ) { return $this->error( 'action', 'Use status, tick or cancel.', 400 ); }
  return rest_ensure_response( $this->public_job( $job ) );
 }
 private function tick( array $job ) {
  if ( in_array( $job['status'], array( 'completed', 'cancelled', 'failed' ), true ) ) { return rest_ensure_response( $this->public_job( $job ) ); }
  $key = $this->job_key( $job['id'] ); $lock = $key . '_lock'; if ( ! add_option( $lock, time(), '', false ) ) { return $this->error( 'busy', 'Audit job is running.' ); }
  $switched = false;
  try {
   $job = get_option( $key ); if ( in_array( $job['status'], array( 'completed', 'cancelled', 'failed' ), true ) ) { return rest_ensure_response( $this->public_job( $job ) ); }
   $id = $job['blog_ids'][$job['site_cursor']]; if ( $id !== get_current_blog_id() ) { switch_to_blog( $id ); $switched = true; }
   if ( ! current_user_can( 'manage_options' ) ) { $job['status'] = 'failed'; $job['last_error'] = 'Access revoked on target site.'; }
   else {
    global $wpdb;
    $ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID > %d AND post_type IN ('post','page') AND post_status = 'publish' ORDER BY ID ASC LIMIT 25", $job['after_id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- ID-cursor batch over posts for a long job; WP_Query would load full post objects and a cache would return stale pages mid-job.
    foreach ( $ids as $post_id ) { $p = get_post( $post_id ); if ( ! current_user_can( 'read_post', $post_id ) ) { continue; } ++$job['pages_checked']; $issues = array(); if ( strlen( trim( wp_strip_all_tags( $p->post_content ) ) ) < 300 ) { $issues[] = 'thin_content'; } if ( ! get_post_thumbnail_id( $post_id ) && 'post' === $p->post_type ) { $issues[] = 'missing_featured_image'; } if ( $issues ) { ++$job['issue_count']; if ( count( $job['issues'] ) < 200 ) { $job['issues'][] = array( 'blog_id' => $id, 'post_id' => (int) $post_id, 'issues' => $issues ); } } }
    if ( count( $ids ) < 25 ) { ++$job['site_cursor']; $job['after_id'] = 0; } else { $job['after_id'] = (int) end( $ids ); }
    $job['status'] = $job['site_cursor'] >= count( $job['blog_ids'] ) ? 'completed' : 'running'; $job['results_truncated'] = $job['issue_count'] > count( $job['issues'] );
   }
  } catch ( Throwable $e ) { $job['status'] = 'failed'; $job['last_error'] = 'Audit failed; check the audit log.'; }
  finally { if ( $switched ) { restore_current_blog(); } update_option( $key, $job, false ); delete_option( $lock ); }
  if ( $job['background'] && 'running' === $job['status'] ) { wp_schedule_single_event( time() + 10, 'animeoid_control_audit_tick', array( $job['id'] ) ); }
  return rest_ensure_response( $this->public_job( $job ) );
 }
 public function cleanup_jobs(): void {
  global $wpdb;
  foreach ( array( 'animeoid_control_audit_job_', 'animeoid_image_result_' ) as $prefix ) {
   $rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 100", $wpdb->esc_like( $prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- lists this plugin's own records by name prefix; WordPress has no API for that, and the list must be current. The query is bounded.
   foreach ( $rows as $row ) { $job = maybe_unserialize( $row->option_value ); if ( ! is_array( $job ) ) { continue; } if ( ! empty( $job['created_at'] ) && $job['created_at'] < time() - WEEK_IN_SECONDS && ( ! isset( $job['status'] ) || in_array( $job['status'], array( 'completed', 'cancelled', 'failed' ), true ) ) ) { delete_option( $row->option_name ); } }
  }
 }
 public function cron_tick( string $id ): void {
  if ( Animeoid_Control_Security::background_paused( 'animeoid_control_audit_tick', array( $id ) ) ) { return; }
  $job = get_option( $this->job_key( $id ) ); if ( ! is_array( $job ) || empty( $job['background'] ) ) { return; }
  $store = new Animeoid_Control_OAuth_Store();
  if ( $job['client_id'] && $store->get( 'revoked_client', 'revoked_client:' . $job['client_id'] ) ) { $job['status'] = 'failed'; $job['last_error'] = 'Authorizing client revoked.'; update_option( $this->job_key( $id ), $job, false ); return; }
  // Jobs queued by a remote AI request run with the same limits as the request: no administrative powers.
  $prior = get_current_user_id(); Animeoid_Control_Remote_Sandbox::enter(); wp_set_current_user( $job['actor'] ); kses_init();
  try { if ( ! current_user_can( 'manage_options' ) ) { $job['status'] = 'failed'; $job['last_error'] = 'Owner access revoked.'; update_option( $this->job_key( $id ), $job, false ); return; } $this->tick( $job ); }
  finally { Animeoid_Control_Remote_Sandbox::leave(); wp_set_current_user( $prior ); kses_init(); }
 }
}
