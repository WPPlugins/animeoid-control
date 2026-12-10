<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
if ( ! class_exists( 'Animeoid_Atomic_Guard', false ) ) {
/** Database-backed one-use reservations; no get-then-set replay window. */
final class Animeoid_Atomic_Guard {
 public static function reserve_option( string $name, $value ): bool {
  global $wpdb; $prior = $wpdb->suppress_errors( true );
  try { $inserted = 1 === (int) $wpdb->insert( $wpdb->options, array( 'option_name'=>$name, 'option_value'=>maybe_serialize($value), 'autoload'=>'no' ), array('%s','%s','%s') ); } // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- single-row compare-and-swap on wp_options; the Options API cannot do this atomically. The option cache is cleared right after.
  finally { $wpdb->suppress_errors( $prior ); }
  wp_cache_delete( $name, 'options' ); wp_cache_delete( 'notoptions', 'options' ); return $inserted;
 }
 public static function claim( string $namespace, string $identity, int $ttl = 120 ): bool {
  return self::reserve_option( 'animeoid_once_' . hash( 'sha256', $namespace . '|' . $identity ), (string) ( time() + max( 120, $ttl ) ) );
 }
 public static function rate( string $namespace, string $identity, int $limit = 60, int $window = 60 ): bool {
  global $wpdb; $limit = max( 1, min( 900, $limit ) ); $window = max( 10, $window ); $bucket = (int) floor( time() / $window );
  $name = 'animeoid_rate_' . hash( 'sha256', $namespace . '|' . $identity . '|' . $bucket );
  $base = ( ( $bucket + 1 ) * $window + 120 ) * 1000;
  self::reserve_option( $name, (string) $base );
  $updated = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = CAST(option_value AS UNSIGNED) + 1 WHERE option_name = %s AND CAST(option_value AS UNSIGNED) >= %d AND CAST(option_value AS UNSIGNED) < %d", $name, $base, $base + $limit ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- single-row compare-and-swap on wp_options; the Options API cannot do this atomically. The option cache is cleared right after.
  wp_cache_delete( $name, 'options' ); return 1 === (int) $updated;
 }
 public static function cleanup(): void {
  global $wpdb;
  $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d LIMIT 2000", $wpdb->esc_like( 'animeoid_once_' ) . '%', time() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- single-row compare-and-swap on wp_options; the Options API cannot do this atomically. The option cache is cleared right after.
  $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d LIMIT 2000", $wpdb->esc_like( 'animeoid_rate_' ) . '%', time() * 1000 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- single-row compare-and-swap on wp_options; the Options API cannot do this atomically. The option cache is cleared right after.
 }
 public static function register(): void {
  if ( has_action( 'animeoid_cleanup_one_use', array( __CLASS__, 'cleanup' ) ) ) { return; }
  add_action( 'animeoid_cleanup_one_use', array( __CLASS__, 'cleanup' ) );
  add_action( 'init', static function () { if ( ! wp_next_scheduled( 'animeoid_cleanup_one_use' ) ) { wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'animeoid_cleanup_one_use' ); } } );
 }
}
Animeoid_Atomic_Guard::register();
}
