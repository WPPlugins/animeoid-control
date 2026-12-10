<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
final class Animeoid_Control_Blocks {
 public static function validate( string $content ) {
  if ( strlen( $content ) > 1048576 ) { return Animeoid_Control_Manager::error( 'Block content is limited to 1 MB.' ); }
  $stack = array(); $issues = array(); $warnings = array(); $count = 0;
  preg_match_all( '/<!--\s*(\/?)wp:([a-z0-9_-]+(?:\/[a-z0-9_-]+)?)(.*?)-->/s', $content, $matches, PREG_SET_ORDER );
  foreach ( $matches as $m ) {
   $name = str_contains( $m[2], '/' ) ? $m[2] : 'core/' . $m[2]; $tail = trim( $m[3] );
   if ( '/' === $m[1] ) { if ( $tail || array_pop( $stack ) !== $name ) { $issues[] = 'Mismatched closing block: ' . $name; } continue; }
   $self_close = str_ends_with( $tail, '/' ); if ( $self_close ) { $tail = trim( substr( $tail, 0, -1 ) ); }
   $attrs = '' === $tail ? array() : json_decode( $tail, true ); if ( ( '' !== $tail && ! is_object( json_decode( $tail ) ) ) || ! is_array( $attrs ) || ( '' !== $tail && JSON_ERROR_NONE !== json_last_error() ) ) { $issues[] = 'Malformed block attributes: ' . $name; continue; }
   $block = WP_Block_Type_Registry::get_instance()->get_registered( $name );
   if ( ! $block ) { $issues[] = 'Unregistered block: ' . $name; }
   else { foreach ( $attrs as $key => $value ) { $schema = $block->attributes[$key] ?? null; if ( ! $schema ) { $warnings[] = 'Attribute has no installed server schema: ' . $name . '.' . $key; } if ( $schema && is_wp_error( rest_validate_value_from_schema( $value, $schema, $name . '.' . $key ) ) ) { $issues[] = 'Invalid attribute: ' . $name . '.' . $key; } } }
   if ( ! $self_close ) { $stack[] = $name; }
   if ( count( $stack ) > 50 || ++$count > 2000 ) { return Animeoid_Control_Manager::error( 'Block nesting or count exceeds the validation bound.' ); }
  }
  if ( $stack ) { $issues[] = 'Unclosed block comments.'; }
  $open = preg_match_all( '/<!--\s*\/?wp:/', $content ); if ( $open !== count( $matches ) ) { $issues[] = 'Malformed block delimiter.'; }
  return array( 'valid' => empty( $issues ), 'issues' => array_values( array_unique( $issues ) ), 'warnings' => array_values( array_unique( $warnings ) ), 'blocks' => $count, 'scope' => 'Server structural, registered-block and attribute checks. Static save-markup equivalence requires the installed editor block JavaScript.', 'editor_validation_required' => $count > 0 );
 }
 public static function guard( string $content ) {
  if ( ! str_contains( $content, 'wp:' ) ) { return true; }
  $result = self::validate( $content ); return is_wp_error( $result ) ? $result : ( $result['valid'] ? true : Animeoid_Control_Manager::error( implode( '; ', $result['issues'] ), 422 ) );
 }
}
