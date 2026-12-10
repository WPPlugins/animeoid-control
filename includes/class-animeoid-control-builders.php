<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
/** Version-aware document adapters; a native save path is required for proprietary data. */
final class Animeoid_Control_Builders {
 public static function read( array $args ) {
  $id = absint( $args['post_id'] ); $post = get_post( $id );
  if ( ! $post || ! current_user_can( 'read_post', $id ) ) { return Animeoid_Control_Manager::error( 'The builder document is not readable.', 403 ); }
  $builder = (string) ( $args['builder'] ?? 'auto' );
  if ( 'auto' === $builder ) {
   if ( metadata_exists( 'post', $id, 'extend_builder' ) ) { $builder = 'colibri'; }
   elseif ( metadata_exists( 'post', $id, '_fl_builder_data' ) ) { $builder = 'beaver_builder'; }
   elseif ( get_post_meta( $id, '_seedprod_page', true ) || get_post_meta( $id, '_seedprod_edited_with_seedprod', true ) ) { $builder = 'seedprod'; }
   elseif ( metadata_exists( 'post', $id, '_bricks_page_content_2' ) ) { $builder = 'bricks'; }
   elseif ( metadata_exists( 'post', $id, '_breakdance_data' ) ) { $builder = 'breakdance'; }
   elseif ( str_contains( $post->post_content, 'wp:kadence/' ) ) { $builder = 'kadence'; }
   elseif ( str_contains( $post->post_content, 'wp:generateblocks/' ) || 'generatepress' === get_template() ) { $builder = 'generatepress'; }
   else { $builder = 'wordpress'; }
  }
  $editable = true; $reason = ''; $document = array();
  switch ( $builder ) {
   case 'colibri':
    if ( ! class_exists( '\\ExtendBuilder\\PostData' ) || ! function_exists( 'ExtendBuilder\\update_partial' ) ) { return Animeoid_Control_Manager::error( 'The Colibri native document API is unavailable.', 409 ); }
    $data = new \ExtendBuilder\PostData( $id ); $raw = $data->get_data( 'json', false, false );
    $document = array( 'json' => is_string( $raw ) ? json_decode( $raw, true ) : $raw, 'html' => $post->post_content, 'meta' => $data->get_meta_value( 'meta', array() ) );
    if ( ! is_array( $document['json'] ) ) { return Animeoid_Control_Manager::error( 'The Colibri JSON document is unavailable or malformed.', 422 ); } break;
   case 'beaver_builder':
    if ( ! class_exists( 'FLBuilderModel' ) || ! is_callable( array( 'FLBuilderModel', 'update_layout_data' ) ) ) { return Animeoid_Control_Manager::error( 'The Beaver Builder native save API is unavailable.', 409 ); }
    $document = json_decode( wp_json_encode( FLBuilderModel::get_layout_data( 'published', $id ) ), true ); break;
   case 'seedprod':
    $document = array( 'settings' => json_decode( $post->post_content_filtered, true ), 'html' => $post->post_content );
    if ( ! is_array( $document['settings'] ) ) { return Animeoid_Control_Manager::error( 'SeedProd settings are not a readable JSON document.', 422 ); } break;
   case 'breakdance':
    if ( ! function_exists( 'Breakdance\\Data\\get_tree' ) || ! function_exists( 'Breakdance\\Data\\save_document' ) ) { return Animeoid_Control_Manager::error( 'The native Breakdance document API is unavailable.', 409 ); }
    $document = \Breakdance\Data\get_tree( $id );
    if ( ! is_array( $document ) && metadata_exists( 'post', $id, '_breakdance_data' ) ) { return Animeoid_Control_Manager::error( 'Existing Breakdance data is malformed; refusing to replace it with a blank tree.', 422 ); }
    if ( is_array( $document ) ) { $document = array( 'root' => $document['root'], '_nextNodeId' => $document['_nextNodeId'] ?? 0 ); }
    if ( ! is_array( $document ) ) { $document = array( 'root' => array( 'id' => 1, 'data' => array( 'type' => 'root', 'properties' => array() ), 'children' => array() ), '_nextNodeId' => 2 ); }
    $editable = defined( '__BREAKDANCE_VERSION' ) && '3.0.0-rc.2' === __BREAKDANCE_VERSION;
    $reason = $editable ? 'Reviewed native page tree only; shared styles, templates and executable/custom elements are excluded.' : 'This Breakdance version has not been reviewed for native writes.'; break;
   case 'bricks':
    $document = get_post_meta( $id, 'bricks' === $builder ? '_bricks_page_content_2' : '_breakdance_data', true );
    $editable = false; $reason = 'Native save and asset regeneration require review of the installed licensed vendor package. Raw metadata replacement is not full builder editing.'; break;
   case 'wordpress': case 'kadence': case 'generatepress': $document = array( 'content' => $post->post_content ); break;
   default: return Animeoid_Control_Manager::error( 'Unsupported document adapter.' );
  }
  if ( strlen( wp_json_encode( $document ) ) > 1048576 ) { return Animeoid_Control_Manager::error( 'The builder document exceeds 1 MB.' ); }
  return array( 'post_id' => $id, 'builder' => $builder, 'document' => $document, 'write_supported' => $editable, 'reason' => $reason, 'fingerprint' => Animeoid_Control_Manager::fingerprint( array( 'id' => $id, 'builder' => $builder, 'document' => $document, 'modified' => $post->post_modified_gmt ) ) );
 }
 public static function save( array $args ) {
  $id = absint( $args['post_id'] ); if ( ! current_user_can( 'edit_post', $id ) ) { return Animeoid_Control_Manager::error( 'The document is not editable.', 403 ); }
  $before = self::read( $args ); if ( is_wp_error( $before ) ) { return $before; }
  if ( ! $before['write_supported'] ) { return Animeoid_Control_Manager::error( $before['reason'], 409 ); }
  foreach ( array( Animeoid_Control_Manager::confirmed( $args ), Animeoid_Control_Manager::stale( $before['fingerprint'], $args ) ) as $r ) { if ( is_wp_error( $r ) ) { return $r; } }
  $doc = $args['document']; if ( ! is_array( $doc ) || strlen( wp_json_encode( $doc ) ) > 1048576 ) { return Animeoid_Control_Manager::error( 'A bounded structured document is required.' ); }
  $safe = self::safe_document( $doc ); if ( is_wp_error( $safe ) ) { return $safe; }
  $builder = $before['builder'];
  if ( in_array( $builder, array( 'wordpress', 'kadence', 'generatepress' ), true ) ) {
   if ( array_keys( $doc ) !== array( 'content' ) || ! is_string( $doc['content'] ) ) { return Animeoid_Control_Manager::error( 'Supply exactly the block content field.' ); }
   $valid = Animeoid_Control_Blocks::guard( $doc['content'] ); if ( is_wp_error( $valid ) ) { return $valid; }
  } elseif ( 'colibri' === $builder ) {
   if ( ! isset( $doc['json'], $doc['html'], $doc['meta'] ) || ! is_array( $doc['json'] ) || ! is_string( $doc['html'] ) || ! is_array( $doc['meta'] ) || array_diff( array_keys( $doc ), array( 'json', 'html', 'meta' ) ) ) { return Animeoid_Control_Manager::error( 'Colibri needs matched json, html and meta fields.' ); }
  } elseif ( 'seedprod' === $builder ) {
   if ( ! isset( $doc['settings'], $doc['html'] ) || ! is_array( $doc['settings'] ) || ! is_string( $doc['html'] ) || array_diff( array_keys( $doc ), array( 'settings', 'html' ) ) ) { return Animeoid_Control_Manager::error( 'SeedProd needs its structured settings and corresponding rendered HTML.' ); }
  } elseif ( 'breakdance' === $builder ) {
   $valid = self::breakdance_validate( $doc ); if ( is_wp_error( $valid ) ) { return $valid; }
  } elseif ( 'beaver_builder' === $builder ) {
   $valid = self::beaver_validate( $doc ); if ( is_wp_error( $valid ) ) { return $valid; }
  }
  $approval = Animeoid_Control_Security::require_approval( 'save_builder_document', $args ); if ( is_wp_error( $approval ) ) { return $approval; }
  $snapshot = Animeoid_Control_Manager::snapshot( 'save_builder_document', $before ); if ( is_wp_error( $snapshot ) ) { return $snapshot; }
  wp_save_post_revision( $id );
  $result = self::write( $id, $builder, $doc ); if ( is_wp_error( $result ) ) { self::write( $id, $builder, $before['document'] ); return $result; }
  $after = self::read( array( 'post_id' => $id, 'builder' => $builder ) );
  if ( is_wp_error( $after ) || Animeoid_Control_Manager::fingerprint( $after['document'] ) !== Animeoid_Control_Manager::fingerprint( $doc ) ) {
   self::write( $id, $builder, $before['document'] ); return Animeoid_Control_Manager::error( 'Native save changed the reviewed document. Restoration was attempted; inspect the builder before retrying.', 409 );
  }
  Animeoid_Control_Manager::changed( 'save_builder_document', 'post', $id, 'Builder document saved through its reviewed adapter.', array( 'builder' => $builder, 'snapshot_id' => $snapshot['id'] ) );
  $after['render_verification_required'] = true; return $after;
 }
 private static function write( int $id, string $builder, array $doc ) {
  if ( 'colibri' === $builder ) {
   // Avoid modifying a JSON partial that another page shares.
   if ( function_exists( 'ExtendBuilder\\maybe_deduplicate_post' ) ) { \ExtendBuilder\maybe_deduplicate_post( $id ); }
   $result = \ExtendBuilder\update_partial( $id, array( 'json' => wp_json_encode( $doc['json'] ), 'html' => wp_slash( $doc['html'] ), 'meta' => wp_slash( $doc['meta'] ) ) );
   return $result ? true : Animeoid_Control_Manager::error( 'Colibri could not save the partial.', 500 );
  }
  if ( 'breakdance' === $builder ) {
   try { \Breakdance\Data\save_document( wp_json_encode( $doc ), '', '', '', '', '', '', '', '', $id ); return true; } catch ( Throwable $e ) { return Animeoid_Control_Manager::error( 'Breakdance native save or asset generation failed. Inspect the document before retrying.', 500 ); }
  }
  if ( 'beaver_builder' === $builder ) {
   $nodes = json_decode( wp_json_encode( $doc ) ); $nodes = (array) $nodes;
   FLBuilderModel::update_layout_data( $nodes, 'published', $id );
   FLBuilderModel::delete_all_asset_cache( $id ); return true;
  }
  $update = array( 'ID' => $id, 'post_content' => wp_slash( $doc['html'] ?? $doc['content'] ?? '' ) );
  if ( 'seedprod' === $builder ) { $update['post_content_filtered'] = wp_slash( wp_json_encode( $doc['settings'] ) ); }
  $result = wp_update_post( $update, true ); return is_wp_error( $result ) ? $result : true;
 }
 private static function safe_document( $node, int $depth = 0 ) {
  if ( $depth > 50 ) { return Animeoid_Control_Manager::error( 'Builder document is too deeply nested.' ); }
  if ( is_array( $node ) ) {
   foreach ( $node as $key => $value ) {
    if ( preg_match( '/^on[a-z]+$/i', (string) $key ) && ! empty( $value ) ) { return Animeoid_Control_Manager::error( 'Event handler attributes are not allowed in routine documents.' ); }
    if ( preg_match( '/(^|_)(php|javascript|code|code_execution|custom_js|custom_php|events|event_handlers|password|secret|token)($|_)/i', (string) $key ) && ! empty( $value ) ) { return Animeoid_Control_Manager::error( 'Executable code and credential fields cannot be changed through the document adapter.' ); }
    $r = self::safe_document( $value, $depth + 1 ); if ( is_wp_error( $r ) ) { return $r; }
   }
  } elseif ( is_string( $node ) && preg_match( '/<\?(?:php|=)|<\s*(?:script|iframe|object|embed)\b|\bon[a-z]+\s*=|javascript\s*:/i', $node ) ) { return Animeoid_Control_Manager::error( 'Active code is not supported in a routine document change.' ); }
  return true;
 }
 private static function breakdance_validate( array $doc ) {
  if ( array_diff( array_keys( $doc ), array( 'root', '_nextNodeId' ) ) || ! is_array( $doc['root'] ?? null ) || ! is_int( $doc['_nextNodeId'] ?? null ) ) { return Animeoid_Control_Manager::error( 'Breakdance needs exactly root and integer _nextNodeId.' ); }
  $seen = array(); $count = 0; $max = 0;
  $walk = static function( $node, $depth, $root = false ) use ( &$walk, &$seen, &$count, &$max ) {
   if ( $depth > 40 || ++$count > 1000 || ! is_array( $node ) || ! is_int( $node['id'] ?? null ) || $node['id'] < 1 || isset( $seen[$node['id']] ) || ! is_array( $node['data'] ?? null ) || ! is_array( $node['data']['properties'] ?? null ) || ! is_array( $node['children'] ?? null ) || ! array_is_list( $node['children'] ) || array_diff( array_keys( $node ), array( 'id', 'data', 'children' ) ) || array_diff( array_keys( $node['data'] ), array( 'type', 'properties' ) ) ) { return Animeoid_Control_Manager::error( 'Malformed, duplicate or oversized Breakdance node tree.' ); }
   $seen[$node['id']] = true; $max = max( $max, $node['id'] );
   $type = $node['data']['type'] ?? '';
   $allowed = array( 'EssentialElements\\Section', 'EssentialElements\\Div', 'EssentialElements\\Heading', 'EssentialElements\\Text', 'EssentialElements\\Image', 'EssentialElements\\Button' );
   if ( $root ? ( 'root' !== $type || ! empty( $node['data']['properties'] ) ) : ( ! in_array( $type, $allowed, true ) || ! class_exists( $type ) ) ) { return Animeoid_Control_Manager::error( 'Only reviewed stock layout, heading, text, image and button elements are supported. Root properties must be empty.' ); }
   foreach ( $node['children'] as $child ) { $r = $walk( $child, $depth + 1 ); if ( is_wp_error( $r ) ) { return $r; } }
   return true;
  };
  $r = $walk( $doc['root'], 0, true ); if ( is_wp_error( $r ) ) { return $r; }
  return $doc['_nextNodeId'] > $max ? true : Animeoid_Control_Manager::error( 'Breakdance next node ID must exceed all existing IDs.' );
 }
 private static function beaver_validate( array $nodes ) {
  if ( count( $nodes ) > 1000 ) { return Animeoid_Control_Manager::error( 'Beaver layout exceeds 1,000 nodes.' ); }
  foreach ( $nodes as $key => $node ) {
   if ( ! is_array( $node ) || ( $node['node'] ?? '' ) !== (string) $key || ! in_array( $node['type'] ?? '', array( 'row', 'column-group', 'column', 'module' ), true ) || ! is_array( $node['settings'] ?? null ) ) { return Animeoid_Control_Manager::error( 'Each Beaver node needs an exact ID, supported type and settings.' ); }
   if ( 'module' === $node['type'] ) { $type = $node['settings']['type'] ?? ''; $module = FLBuilderModel::$modules[$type] ?? null; if ( ! is_object( $module ) || ! defined( 'FL_BUILDER_DIR' ) || ! str_starts_with( wp_normalize_path( (string) $module->dir ), wp_normalize_path( FL_BUILDER_DIR ) . 'modules/' ) ) { return Animeoid_Control_Manager::error( 'Only registered stock Beaver modules are reviewed for routine document saves. Third-party executable modules need their own adapter.' ); } }
   $parent = $node['parent'] ?? null; if ( $parent && ! isset( $nodes[$parent] ) ) { return Animeoid_Control_Manager::error( 'A Beaver node points to a missing parent.' ); }
   $seen = array( (string) $key ); while ( $parent ) { if ( in_array( (string) $parent, $seen, true ) ) { return Animeoid_Control_Manager::error( 'Beaver parent links contain a cycle.' ); } $seen[] = (string) $parent; $parent = $nodes[$parent]['parent'] ?? null; }
  }
  return true;
 }
}
