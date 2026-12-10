<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
/**
 * In-chat approval card.
 *
 * 2.3.0: the owner can approve on the card itself. Two locks keep the assistant from approving its own request:
 * 1. decide_protected_approval is a card-only tool (MCP Apps visibility ["app"], ChatGPT openai/visibility "private"),
 *    so ChatGPT and Claude never offer it to the model.
 * 2. Approving needs a one-time secret that is issued with each card in the result's _meta, which these apps hand to
 *    the card and not to the model. Only the hash is stored; the secret works once, for this request, owner and client.
 * In-chat approval is offered only to AI apps whose verified OAuth redirect domain is known to follow those rules
 * (Claude and ChatGPT by default) and only while the owner leaves it switched on. Every other case keeps the
 * WordPress approval link, which always works. Declining never needs a secret: it can only stop an action.
 */
final class Animeoid_Control_Approval_App {
 public const URI = 'ui://animeoid/approval.html';
 public const OPTION = 'animeoid_control_chat_approval';
 private const HOSTS = array( 'claude.ai', 'claude.com', 'chatgpt.com', 'openai.com' );
 private const MAX_BATCH = 10;

 public static function review_url( string $id ): string { return admin_url( 'tools.php?page=animeoid-control-security&review=' . rawurlencode( $id ) ); }

 /** Owner switch (default on) and an AI app whose verified redirect domain follows the card rules. */
 public static function chat_allowed(): bool {
  if ( '0' === (string) get_option( self::OPTION, '1' ) ) { return false; }
  $client = ( new Animeoid_Control_OAuth_Store() )->get( 'client', Animeoid_Control_Security::$client_id );
  $domain = strtolower( (string) ( Animeoid_Control_Security::$redirect_domain ?: ( is_array( $client ) ? ( $client['redirect_domain'] ?? '' ) : '' ) ) );
  if ( '' === $domain ) { return false; }
  foreach ( (array) apply_filters( 'animeoid_control_chat_approval_hosts', self::HOSTS ) as $host ) {
   $host = strtolower( (string) $host );
   if ( '' !== $host && ( $domain === $host || str_ends_with( $domain, '.' . $host ) ) ) { return true; }
  }
  return false;
 }

 /** One card for several pending approvals (the assistant collects their IDs). */
 public static function cards( array $ids ) {
  $ids = array_values( array_unique( array_filter( array_map( 'strval', $ids ) ) ) );
  if ( ! $ids || count( $ids ) > self::MAX_BATCH ) { return self::error( 'Pass between 1 and ' . self::MAX_BATCH . ' approval IDs.', 400 ); }
  $items = array(); $secrets = array();
  foreach ( $ids as $id ) {
   $card = self::card( $id );
   if ( is_wp_error( $card ) ) { $items[] = array( 'approval_id' => $id, 'state' => 'unavailable', 'message' => $card->get_error_message() ); continue; }
   $secrets += (array) ( $card['_app_meta']['animeoid/decision_secrets'] ?? array() ); unset( $card['_app_meta'] );
   $items[] = $card;
  }
  $out = array( 'items' => $items, 'count' => count( $items ), 'chat_approval' => self::chat_allowed() );
  if ( $secrets ) { $out['_app_meta'] = array( 'animeoid/decision_secrets' => $secrets ); }
  return $out;
 }

 public static function card( string $id ) {
  $store = new Animeoid_Control_OAuth_Store(); $grant = self::owned( $store, $id );
  if ( is_wp_error( $grant ) ) { return $grant; }
  $summary = self::summary( (string) $grant['operation'], (array) $grant['arguments'] );
  $client = $store->get( 'client', $grant['client_id'] );
  $out = array(
   'approval_id' => $id, 'state' => empty( $grant['approved'] ) ? 'pending' : 'approved', 'site' => home_url( '/' ),
   'action' => $summary['action'], 'targets' => $summary['targets'], 'undo' => $summary['undo'],
   'requested_by' => sanitize_text_field( (string) ( $client['client_name'] ?? ( Animeoid_Control_Security::$client_name ?: 'Authorized AI app' ) ) ),
   'redirect_domain' => $client['redirect_domain'] ?? Animeoid_Control_Security::$redirect_domain,
   'expires_at' => $grant['expires_at'], 'parameters_hash' => $grant['digest'],
   'approval_url' => self::review_url( $id ),
  );
  if ( ! empty( $grant['approved'] ) ) { return $out + array( 'chat_approval' => false, 'next_step' => 'retry_exact_original_action' ); }
  $chat = self::chat_allowed();
  $out['chat_approval'] = $chat;
  $out['how_to_approve'] = $chat
   ? 'The owner taps Approve or No on this card. The assistant cannot approve: only the card can, with a one-time code the assistant never receives. If the card is not visible, the owner approves at approval_url in WordPress instead. After approval, retry the exact original action with this approval_id.'
   : 'The owner approves in WordPress: open approval_url while signed in and choose Approve or Deny. Then retry the exact original action with this approval_id. The assistant cannot approve its own request.';
  if ( $chat ) {
   // A fresh single-use secret per card. Only its hash is stored; the secret travels in _meta, which the apps give to the card, not the model.
   $secret = bin2hex( random_bytes( 32 ) );
   $grant['chat_secret'] = hash( 'sha256', $secret );
   $store->put( 'approval', 'approval:' . $id, $grant, max( 1, (int) $grant['expires_at'] - time() ) );
   $out['_app_meta'] = array( 'animeoid/decision_secrets' => array( $id => $secret ) );
  }
  return $out;
 }

 public static function decide( string $id, string $secret, string $decision ) {
  $store = new Animeoid_Control_OAuth_Store(); $grant = self::owned( $store, $id );
  if ( is_wp_error( $grant ) ) { return $grant; }
  if ( 'yes' === $decision ) { return self::approve( $store, $grant, $id, $secret ); }
  if ( 'no' !== $decision ) { return self::error( 'Choose yes or no. Nothing ran.', 400 ); }
  if ( ! Animeoid_Atomic_Guard::claim( 'approval_decision', $id, 86400 ) ) { return self::error( 'This approval already has a decision. Refresh its status; do not repeat it.', 409 ); }
  $store->delete( 'approval', 'approval:' . $id );
  $store->put( 'approval_cooldown', 'cooldown:' . ( $grant['cooldown_digest'] ?? $grant['digest'] ), array( 'declined' => true ), 600 );
  Animeoid_Control_Security::approval_status( $store, $id, 'denied' );
  (new Animeoid_Control_Audit_Log())->record( 'approval_decision', 'security', 0, 'denied', 'The request was declined from the approval card. Nothing ran.', array( 'approval_id' => $id, 'operation' => $grant['operation'], 'parameters_hash' => $grant['digest'], 'channel' => 'in_chat_app' ) );
  return array( 'approval_id' => $id, 'state' => 'denied', 'executed' => false, 'next_step' => 'stop' );
 }

 private static function approve( Animeoid_Control_OAuth_Store $store, array $grant, string $id, string $secret ) {
  $url = self::review_url( $id );
  if ( ! self::chat_allowed() ) {
   return new WP_Error( 'animeoid_control_approve_in_wordpress', 'This AI app cannot approve in the chat. Open ' . $url . ' while signed in as the site owner and choose Approve.', array( 'status' => 403, 'approval_url' => $url, 'next_step' => 'owner_opens_approval_url' ) );
  }
  if ( ! empty( $grant['approved'] ) ) { return array( 'approval_id' => $id, 'state' => 'approved', 'executed' => false, 'next_step' => 'retry_exact_original_action' ); }
  if ( time() >= (int) $grant['expires_at'] ) { return self::error( 'This approval has expired. Nothing ran. Ask again to get a new card.', 410 ); }
  $hash = (string) ( $grant['chat_secret'] ?? '' );
  if ( '' === $hash || ! preg_match( '/^[a-f0-9]{64}$/', $secret ) || ! hash_equals( $hash, hash( 'sha256', $secret ) ) ) {
   (new Animeoid_Control_Audit_Log())->record( 'approval_decision', 'security', 0, 'refused', 'An approval without the card code was refused. Nothing ran.', array( 'approval_id' => $id, 'operation' => $grant['operation'], 'channel' => 'in_chat_app' ) );
   return new WP_Error( 'animeoid_control_card_code_required', 'Only the owner can approve, with the Approve button on the approval card or in WordPress (' . $url . '). Nothing ran.', array( 'status' => 403, 'approval_url' => $url ) );
  }
  if ( ! Animeoid_Atomic_Guard::claim( 'approval_decision', $id, 86400 ) ) { return self::error( 'This approval already has a decision. Refresh its status; do not repeat it.', 409 ); }
  unset( $grant['chat_secret'] );
  $grant['approved'] = true; $grant['approved_via'] = 'chat_card';
  if ( ! $store->put( 'approval', 'approval:' . $id, $grant, max( 1, (int) $grant['expires_at'] - time() ) ) ) { return self::error( 'The approval could not be saved. Nothing ran.', 500 ); }
  Animeoid_Control_Security::approval_status( $store, $id, 'approved', array( 'channel' => 'chat_card' ) );
  (new Animeoid_Control_Audit_Log())->record( 'approval_decision', 'security', 0, 'approved', 'The owner approved this exact request on the chat approval card.', array( 'approval_id' => $id, 'operation' => $grant['operation'], 'parameters_hash' => $grant['digest'], 'channel' => 'in_chat_app', 'app' => sanitize_text_field( Animeoid_Control_Security::$client_name ), 'domain' => sanitize_text_field( Animeoid_Control_Security::$redirect_domain ) ) );
  return array( 'approval_id' => $id, 'state' => 'approved', 'executed' => false, 'next_step' => 'retry_exact_original_action', 'message' => 'Approved by the owner. Retry the exact original action with this approval_id and the same operation_key; it runs once.' );
 }

 private static function owned( Animeoid_Control_OAuth_Store $store, string $id ) {
  if ( ! current_user_can( 'manage_options' ) || '' === Animeoid_Control_Security::$client_id || ! preg_match( '/^[a-f0-9]{32}$/', $id ) ) { return self::error( 'This approval is unavailable to this account.', 403 ); }
  $grant = $store->get( 'approval', 'approval:' . $id );
  if ( ! $grant ) { $status = $store->get( 'approval_status', 'approval_status:' . $id ); if ( in_array( $status['state'] ?? '', array( 'pending', 'approved' ), true ) ) { Animeoid_Control_Security::approval_status( $store, $id, 'expired' ); (new Animeoid_Control_Audit_Log())->record( 'approval_expired', 'security', 0, 'expired', 'Approval expired without executing the action.', array( 'approval_id' => $id ) ); } return self::error( 'This approval is expired, declined or already used. Nothing will run.', 410 ); }
  if ( (int) $grant['user_id'] !== get_current_user_id() || ! hash_equals( (string) $grant['client_id'], Animeoid_Control_Security::$client_id ) ) { return self::error( 'This approval belongs to another owner or connected client.', 403 ); }
  return $grant;
 }
 private static function error( string $message, int $status ): WP_Error { return new WP_Error( 'animeoid_control_approval_card_unavailable', $message, array( 'status' => $status ) ); }

 /** What exactly will happen, in words an owner can check before tapping Approve. */
 public static function summary( string $operation, array $args ): array {
  $labels = array( 'delete_post' => 'Permanently delete content', 'delete_comment' => 'Permanently delete a comment', 'delete_media_permanent' => 'Permanently delete a media file', 'delete_navigation' => 'Permanently delete a menu', 'extension_delete_term' => 'Permanently delete a category or tag', 'delete_term' => 'Permanently delete a category or tag', 'workspace_remove_site' => 'Remove a website from your Animeoid account', 'replace_navigation' => 'Replace the items of a menu', 'bulk_update_posts' => 'Change several posts or pages at once', 'run_breakdance_workflow' => 'Run a Breakdance operation', 'upload_safe_svg' => 'Add an SVG image', 'import_chat_document' => 'Import a document from the chat' );
  $action = $labels[ $operation ] ?? 'Approve protected action: ' . str_replace( '_', ' ', $operation );
  $targets = array(); $id = absint( $args['id'] ?? $args['user_id'] ?? 0 );
  if ( in_array( $operation, array( 'delete_navigation', 'replace_navigation' ), true ) ) { $targets[] = self::describe_menu( (string) ( $args['kind'] ?? '' ), absint( $args['id'] ?? $args['navigation_id'] ?? 0 ) ); }
  elseif ( isset( $args['term_id'], $args['taxonomy'] ) ) { $targets[] = self::describe_term( absint( $args['term_id'] ), sanitize_key( (string) $args['taxonomy'] ) ); }
  elseif ( $id ) { $targets[] = self::describe_post( $id ); }
  foreach ( array( 'target', 'slug', 'name', 'find', 'replace', 'search', 'replacement' ) as $field ) {
   if ( isset( $args[ $field ] ) && is_scalar( $args[ $field ] ) ) { $targets[] = $field . ': ' . (string) $args[ $field ]; }
  }
  if ( ! empty( $args['permanent'] ) && 'delete_post' === $operation ) { $targets[] = 'Skips the trash: it cannot be restored.'; }
  foreach ( (array) ( $args['steps'] ?? array() ) as $step ) { if ( 'run_breakdance_workflow' === $operation ) { $targets[] = (string) ( $step['ability'] ?? '' ) . ( isset( $step['input']['post_id'] ) ? ' (Post ID ' . absint( $step['input']['post_id'] ) . ')' : ' (vendor configuration or content)' ) . ( isset( $step['input']['template'] ) ? ' — ' . sanitize_text_field( $step['input']['template'] ) : '' ) . ( isset( $step['input']['code'] ) ? ' — includes executable PHP source' : '' ); } }
  $ids = (array) ( $args['_binding']['post_ids'] ?? array() ); foreach ( $ids as $target_id ) { $targets[] = self::describe_post( absint( $target_id ) ); }
  foreach ( (array) ( $args['items'] ?? array() ) as $item ) { $target_id = absint( $item['id'] ?? 0 ); if ( $target_id ) { $targets[] = self::describe_post( $target_id ) . ': ' . (string) ( $item['status'] ?? 'update' ); } }
  $undo = in_array( $operation, array( 'delete_post', 'delete_comment', 'delete_media_permanent', 'delete_navigation', 'extension_delete_term', 'delete_term' ), true ) ? 'Permanent: this cannot be undone. Choose No to keep it.' : 'Recovery depends on the operation. External effects and access already used cannot be recalled.';
  return array( 'action' => $action, 'targets' => array_values( array_filter( $targets ) ), 'undo' => $undo );
 }

 private static function describe_post( int $id ): string {
  $post = $id ? get_post( $id ) : null;
  if ( ! $post ) { return 'Item ID ' . $id . ' (not found)'; }
  $type_object = get_post_type_object( $post->post_type );
  $type = 'attachment' === $post->post_type ? 'Media file' : ( $type_object ? $type_object->labels->singular_name : $post->post_type );
  $title = wp_strip_all_tags( get_the_title( $post ) ); $title = '' === $title ? '(no title)' : $title;
  $extra = 'attachment' === $post->post_type ? wp_basename( (string) get_attached_file( $id ) ) : $post->post_status;
  return $type . ': "' . $title . '" (ID ' . $id . ', ' . $extra . ')';
 }

 private static function describe_term( int $term_id, string $taxonomy ): string {
  $term = get_term( $term_id, $taxonomy ); $tax = get_taxonomy( $taxonomy );
  $label = $tax ? $tax->labels->singular_name : $taxonomy;
  if ( ! $term || is_wp_error( $term ) ) { return $label . ' ID ' . $term_id . ' (not found)'; }
  return $label . ': "' . $term->name . '" (ID ' . $term_id . ', used by ' . (int) $term->count . ' item' . ( 1 === (int) $term->count ? '' : 's' ) . ')';
 }

 private static function describe_menu( string $kind, int $id ): string {
  if ( 'block' === $kind ) { $post = get_post( $id ); return $post && 'wp_navigation' === $post->post_type ? 'Menu: "' . wp_strip_all_tags( get_the_title( $post ) ) . '" (ID ' . $id . ')' : 'Menu ID ' . $id . ' (not found)'; }
  $menu = wp_get_nav_menu_object( $id );
  if ( ! $menu ) { return 'Menu ID ' . $id . ' (not found)'; }
  $locations = array_keys( array_filter( (array) get_nav_menu_locations(), static fn( $menu_id ) => (int) $menu_id === $id ) );
  return 'Menu: "' . $menu->name . '" (ID ' . $id . ', ' . (int) $menu->count . ' items, ' . ( $locations ? 'shown in: ' . implode( ', ', $locations ) : 'not shown on the site' ) . ')';
 }

 public static function resource(): array {
  return array( 'uri' => self::URI, 'mimeType' => 'text/html;profile=mcp-app', 'text' => str_replace( '/* SDK_BUNDLE */', str_replace( '</script', '<\/script', (string) file_get_contents( ANIMEOID_CONTROL_DIR . 'assets/mcp-app-sdk.js' ) ), (string) file_get_contents( ANIMEOID_CONTROL_DIR . 'assets/approval.html' ) ), '_meta' => array( 'ui' => array( 'prefersBorder' => true, 'csp' => array( 'connectDomains' => array(), 'resourceDomains' => array() ) ), 'openai/widgetDescription' => 'Animeoid owner approval. Shows exactly what will change. The owner taps Approve or No; the assistant cannot approve. Nothing runs until the owner approves.' ) );
 }
}
