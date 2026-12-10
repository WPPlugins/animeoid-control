<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
/** First-party typed fields, with no dependency on ACF Pro or arbitrary private meta. */
final class Animeoid_Control_Fields {
 private const OPTION = 'animeoid_control_field_definitions';
 public static function dispatch( string $name, array $args ) {
  $defs = (array) get_option( self::OPTION, array() );
  if ( 'list_custom_fields' === $name ) { return array( 'items' => array_values( $defs ), 'fingerprint' => Animeoid_Control_Manager::fingerprint( $defs ), 'storage' => 'Animeoid typed public post metadata; does not rewrite external ACF/Pods field groups.' ); }
  if ( 'define_custom_field' === $name ) {
   foreach ( array( Animeoid_Control_Manager::confirmed( $args ), Animeoid_Control_Manager::stale( Animeoid_Control_Manager::fingerprint( $defs ), $args ) ) as $r ) { if ( is_wp_error( $r ) ) { return $r; } }
   $field = (array) $args['field']; $key = (string) ( $field['name'] ?? '' );
   if ( ! preg_match( '/^animeoid_[a-z][a-z0-9_]{0,50}$/', $key ) || ! in_array( $field['type'] ?? '', array( 'text', 'number', 'boolean', 'image', 'gallery', 'color', 'repeater' ), true ) ) { return Animeoid_Control_Manager::error( 'Use an animeoid_ public field name and a supported type.' ); }
   if ( count( $defs ) >= 100 && ! isset( $defs[$key] ) ) { return Animeoid_Control_Manager::error( 'At most 100 field definitions are supported.' ); }
   if ( isset( $defs[$key] ) && $defs[$key]['type'] !== $field['type'] ) { return Animeoid_Control_Manager::error( 'An existing field type cannot be changed without migrating its values.' ); }
   $field['label'] = sanitize_text_field( $field['label'] ?? $key ); $types = (array) ( $field['post_types'] ?? array( 'post', 'page' ) );
   foreach ( $types as $type ) { if ( ! post_type_exists( $type ) || in_array( $type, array( 'attachment', 'revision' ), true ) ) { return Animeoid_Control_Manager::error( 'Choose existing content post types.' ); } }
   if ( ! $types || count( $types ) > 20 ) { return Animeoid_Control_Manager::error( 'Choose 1–20 post types.' ); }
   $field['post_types'] = array_values( array_unique( $types ) );
   if ( 'repeater' === $field['type'] ) {
    $children = (array) ( $field['fields'] ?? array() ); if ( ! $children || count( $children ) > 20 ) { return Animeoid_Control_Manager::error( 'A repeater needs 1–20 typed child fields.' ); }
    $names = array(); foreach ( $children as &$child ) {
     if ( ! preg_match( '/^[a-z][a-z0-9_]{0,40}$/', $child['name'] ?? '' ) || ! in_array( $child['type'] ?? '', array( 'text', 'number', 'boolean', 'image', 'gallery', 'color' ), true ) || in_array( $child['name'], $names, true ) ) { return Animeoid_Control_Manager::error( 'Invalid or duplicate repeater child field.' ); }
     $names[] = $child['name']; $child = array( 'name' => $child['name'], 'type' => $child['type'], 'label' => sanitize_text_field( $child['label'] ?? $child['name'] ) );
    } unset( $child ); $field['fields'] = $children;
   }
   $field = array_intersect_key( $field, array_flip( array( 'name', 'type', 'label', 'post_types', 'fields' ) ) );
   $approval = Animeoid_Control_Security::require_approval( $name, $args ); if ( is_wp_error( $approval ) ) { return $approval; }
  $snapshot = Animeoid_Control_Manager::snapshot( $name, array( self::OPTION => $defs ) ); if ( is_wp_error( $snapshot ) ) { return $snapshot; }
   $defs[$key] = $field; update_option( self::OPTION, $defs, false ); Animeoid_Control_Manager::changed( $name, 'field', 0, 'Typed custom field registered.' ); return self::dispatch( 'list_custom_fields', array() );
  }
  $id = absint( $args['post_id'] ); $post = get_post( $id ); if ( ! $post || ! current_user_can( 'get_custom_field_values' === $name ? 'read_post' : 'edit_post', $id ) ) { return Animeoid_Control_Manager::error( 'This content is unavailable.', 403 ); }
  $values = array(); foreach ( $defs as $key => $field ) { if ( in_array( $post->post_type, $field['post_types'], true ) ) { $values[$key] = metadata_exists( 'post', $id, $key ) ? self::read_value( $field, get_post_meta( $id, $key, true ) ) : null; } }
  $hash = Animeoid_Control_Manager::fingerprint( array( 'definitions' => $defs, 'post_id' => $id, 'values' => $values ) );
  if ( 'get_custom_field_values' === $name ) { return array( 'post_id' => $id, 'values' => $values, 'fingerprint' => $hash ); }
  foreach ( array( Animeoid_Control_Manager::confirmed( $args ), Animeoid_Control_Manager::stale( $hash, $args ) ) as $r ) { if ( is_wp_error( $r ) ) { return $r; } }
  $new = (array) $args['values']; if ( ! $new || count( $new ) > 100 || strlen( wp_json_encode( $new ) ) > 131072 ) { return Animeoid_Control_Manager::error( 'Field updates are limited to 100 keys / 128 KB.' ); }
  foreach ( $new as $key => &$value ) { if ( ! array_key_exists( $key, $values ) ) { return Animeoid_Control_Manager::error( 'The field is not defined for this post type.' ); } $value = self::validate( $defs[$key], $value ); if ( is_wp_error( $value ) ) { return $value; } } unset( $value );
  $approval = Animeoid_Control_Security::require_approval( $name, $args ); if ( is_wp_error( $approval ) ) { return $approval; }
  $snapshot = Animeoid_Control_Manager::snapshot( $name, array( 'post_id' => $id, 'values' => $values ) ); if ( is_wp_error( $snapshot ) ) { return $snapshot; }
  foreach ( $new as $key => $value ) { update_post_meta( $id, $key, wp_slash( $value ) ); }
  foreach ( $new as $key => $value ) { if ( self::read_value( $defs[$key], get_post_meta( $id, $key, true ) ) !== $value ) { foreach ( $new as $rollback_key => $_ ) { if ( null === $values[$rollback_key] ) { delete_post_meta( $id, $rollback_key ); } else { update_post_meta( $id, $rollback_key, wp_slash( $values[$rollback_key] ) ); } } return Animeoid_Control_Manager::error( 'Field persistence failed; original values were restored.', 500 ); } }
  Animeoid_Control_Manager::changed( $name, 'post', $id, 'Typed field values saved.' ); return self::dispatch( 'get_custom_field_values', array( 'post_id' => $id ) );
 }
 private static function read_value( array $field, $value ) {
  if ( 'boolean' === $field['type'] ) { return in_array( $value, array( true, 1, '1', 'true' ), true ); }
  if ( 'number' === $field['type'] ) { return is_numeric( $value ) ? 0 + $value : null; }
  if ( 'image' === $field['type'] ) { return absint( $value ); }
  return $value;
 }
 public static function validate( array $field, $value ) {
  switch ( $field['type'] ) {
   case 'text': return is_string( $value ) && strlen( $value ) <= 10000 ? sanitize_textarea_field( $value ) : Animeoid_Control_Manager::error( 'Text fields accept at most 10 KB.' );
   case 'number': return is_int( $value ) || ( is_float( $value ) && is_finite( $value ) ) ? $value : Animeoid_Control_Manager::error( 'Use a finite JSON number.' );
   case 'boolean': return is_bool( $value ) ? $value : Animeoid_Control_Manager::error( 'Use a JSON boolean.' );
   case 'color': return is_string( $value ) && preg_match( '/^#[a-f0-9]{6}(?:[a-f0-9]{2})?$/i', $value ) ? strtolower( $value ) : Animeoid_Control_Manager::error( 'Use a hex color.' );
   case 'image': return is_int( $value ) && $value >= 0 && ( 0 === $value || ( wp_attachment_is_image( $value ) && current_user_can( 'read_post', $value ) ) ) ? $value : Animeoid_Control_Manager::error( 'Use an accessible image attachment ID or zero.' );
   case 'gallery':
    if ( ! is_array( $value ) || $value !== array_values( $value ) || count( $value ) > 100 ) { return Animeoid_Control_Manager::error( 'A gallery accepts at most 100 image IDs.' ); }
    foreach ( $value as $v ) { $r = self::validate( array( 'type' => 'image' ), $v ); if ( is_wp_error( $r ) || 0 === $r ) { return Animeoid_Control_Manager::error( 'Every gallery item must be an accessible image.' ); } } return array_values( array_unique( $value ) );
   case 'repeater':
    if ( ! is_array( $value ) || $value !== array_values( $value ) || count( $value ) > 100 ) { return Animeoid_Control_Manager::error( 'A repeater accepts at most 100 rows.' ); }
    $out = array(); foreach ( $value as $row ) { if ( ! is_array( $row ) || array_diff( array_keys( $row ), array_column( $field['fields'], 'name' ) ) ) { return Animeoid_Control_Manager::error( 'Unknown repeater child.' ); } $clean = array(); foreach ( $field['fields'] as $child ) { if ( ! array_key_exists( $child['name'], $row ) ) { return Animeoid_Control_Manager::error( 'Every repeater row must supply its defined fields.' ); } $v = self::validate( $child, $row[$child['name']] ); if ( is_wp_error( $v ) ) { return $v; } $clean[$child['name']] = $v; } $out[] = $clean; } return $out;
  }
  return Animeoid_Control_Manager::error( 'Unknown field type.' );
 }
 public static function register(): void {
  foreach ( (array) get_option( self::OPTION, array() ) as $key => $field ) {
   foreach ( $field['post_types'] as $type ) { register_post_meta( $type, $key, array( 'single' => true, 'type' => in_array( $field['type'], array( 'gallery', 'repeater' ), true ) ? 'array' : ( in_array( $field['type'], array( 'number', 'boolean' ), true ) ? $field['type'] : ( 'image' === $field['type'] ? 'integer' : 'string' ) ), 'show_in_rest' => false, 'auth_callback' => static fn() => current_user_can( 'edit_posts' ) ) ); }
  }
 }
}
