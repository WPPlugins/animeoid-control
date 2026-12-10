<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
/** Registered Customizer settings, using each theme's own validation/sanitization. */
final class Animeoid_Control_Theme_Settings {
 private static array $instances = array();
 private static function manager() {
  $theme = get_current_blog_id() . '|' . get_stylesheet(); if ( isset( self::$instances[$theme] ) ) { return self::$instances[$theme]; }
  wp_raise_memory_limit( 'admin' );
  require_once ABSPATH . WPINC . '/class-wp-customize-manager.php';
  $manager = new WP_Customize_Manager( array( 'settings_previewed' => false, 'theme' => get_stylesheet(), 'messenger_channel' => 'animeoid-control' ) );
  $prior = $GLOBALS['wp_customize'] ?? null; $GLOBALS['wp_customize'] = $manager;
  try { do_action( 'customize_register', $manager ); } finally { if ( null === $prior ) { unset( $GLOBALS['wp_customize'] ); } else { $GLOBALS['wp_customize'] = $prior; } } self::$instances[$theme] = $manager; return $manager; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- this is another plugin's or WordPress core's hook, fired so that it does its own work; the name is not ours to prefix.
 }
 private static function allowed( $setting ): bool {
  if ( ! current_user_can( $setting->capability ) || preg_match( '/password|secret|token|api.?key|license|auth/i', $setting->id ) ) { return false; }
  if ( 'theme_mod' === $setting->type ) { return true; }
  return 'option' === $setting->type && ( ( 'generatepress' === get_template() && str_starts_with( $setting->id, 'generate_settings[' ) ) || ( 'kadence' === get_template() && str_starts_with( $setting->id, 'kadence_settings[' ) ) );
 }
 public static function handle( string $name, array $args ) {
  if ( ! current_user_can( 'edit_theme_options' ) ) { return Animeoid_Control_Manager::error( 'Theme settings permission is required.', 403 ); }
  $manager = self::manager(); $prior = $GLOBALS['wp_customize'] ?? null; $GLOBALS['wp_customize'] = $manager;
  try {
  $state = array();
  foreach ( $manager->settings() as $id => $setting ) { if ( self::allowed( $setting ) ) { $state[$id] = $setting->value(); } }
  ksort( $state ); $hash = Animeoid_Control_Manager::fingerprint( array( 'theme' => get_stylesheet(), 'settings' => $state ) );
  if ( 'get_theme_settings' === $name ) { return array( 'theme' => get_stylesheet(), 'settings' => $state, 'fingerprint' => $hash, 'save_method' => 'Registered Customizer validation and theme save callbacks.' ); }
  foreach ( array( Animeoid_Control_Manager::confirmed( $args ), Animeoid_Control_Manager::stale( $hash, $args ) ) as $r ) { if ( is_wp_error( $r ) ) { return $r; } }
  $values = (array) $args['settings']; $clean_values = array(); if ( ! $values || count( $values ) > 20 || strlen( wp_json_encode( $values ) ) > 65536 ) { return Animeoid_Control_Manager::error( 'Choose 1–20 settings within 64 KB.' ); }
  foreach ( $values as $id => $value ) {
   $setting = $manager->get_setting( $id ); if ( ! $setting || ! self::allowed( $setting ) || ! array_key_exists( $id, $state ) ) { return Animeoid_Control_Manager::error( 'The setting is not an editable registered theme setting.' ); }
   if ( preg_match( '/<\?(?:php|=)|<\s*script\b|javascript\s*:|\bon[a-z]+\s*=/i', wp_json_encode( $value ) ) ) { return Animeoid_Control_Manager::error( 'Active code is not allowed in routine theme settings.' ); }
   $valid = $setting->validate( $value ); if ( is_wp_error( $valid ) && $valid->has_errors() ) { return Animeoid_Control_Manager::error( 'Theme validation rejected: ' . $id, 422 ); }
   $clean = $setting->sanitize( $value ); if ( null === $clean || is_wp_error( $clean ) ) { return Animeoid_Control_Manager::error( 'Theme sanitization rejected: ' . $id, 422 ); }
   $manager->set_post_value( $id, $clean ); $clean_values[$id] = $clean;
  }
  $approval = Animeoid_Control_Security::require_approval( 'save_theme_settings', $args ); if ( is_wp_error( $approval ) ) { return $approval; }
  $snapshot = Animeoid_Control_Manager::snapshot( 'save_theme_settings', array( 'theme' => get_stylesheet(), 'settings' => array_intersect_key( $state, $values ) ) ); if ( is_wp_error( $snapshot ) ) { return $snapshot; }
  foreach ( $values as $id => $_ ) { $setting = $manager->get_setting( $id ); if ( false === $setting->save() ) { foreach ( $values as $old_id => $_old ) { $manager->set_post_value( $old_id, $state[$old_id] ); $manager->get_setting( $old_id )->save(); } return Animeoid_Control_Manager::error( 'A native theme setting save was rejected. Restoration was attempted.', 409 ); } }
  Animeoid_Control_Manager::changed( 'save_theme_settings', 'theme', 0, 'Registered theme settings saved.', array( 'theme' => get_stylesheet(), 'settings' => array_keys( $values ) ) );
  return self::handle( 'get_theme_settings', array() );
  } finally { if ( null === $prior ) { unset( $GLOBALS['wp_customize'] ); } else { $GLOBALS['wp_customize'] = $prior; } }
 }
}
