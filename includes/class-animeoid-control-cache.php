<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
/** Purge content caches after saved changes, once per request, with honest outcomes. */
final class Animeoid_Control_Cache {
 private static bool $global = false;
 /** @var int[] */
 private static array $posts = array();
 public static function register(): void {
  foreach ( array( 'save_post', 'deleted_post', 'trashed_post', 'untrashed_post', 'animeoid_control_workflow_post_saved' ) as $hook ) { add_action( $hook, array( __CLASS__, 'post_changed' ), 100 ); }
  foreach ( array( 'updated_post_meta', 'added_post_meta', 'deleted_post_meta' ) as $hook ) { add_action( $hook, array( __CLASS__, 'meta_changed' ), 100, 2 ); }
  foreach ( array( 'wp_update_nav_menu', 'switch_theme', 'customize_save_after' ) as $hook ) { add_action( $hook, array( __CLASS__, 'changed' ), 100 ); }
  add_action( 'updated_option', array( __CLASS__, 'option_changed' ), 100, 3 );
  add_action( 'shutdown', array( __CLASS__, 'shutdown' ), 5 );
 }
 /** A change that affects every page (menus, theme, front-page settings). */
 public static function changed(): void { self::$global = true; }
 /** A change to one content item: only that item is purged. */
 public static function post_changed( $post_id = 0 ): void {
  $post_id = absint( $post_id );
  if ( ! $post_id || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) { return; }
  self::$posts[ $post_id ] = $post_id;
 }
 public static function meta_changed( $meta_id = 0, $post_id = 0 ): void { self::post_changed( $post_id ); }
 public static function option_changed( string $name ): void {
  if ( in_array( $name, array( 'blogname', 'blogdescription', 'show_on_front', 'page_on_front', 'page_for_posts', 'stylesheet', 'template', 'active_plugins' ), true ) || str_starts_with( $name, 'theme_mods_' ) ) { self::changed(); }
 }
 public static function pending(): bool { return self::$global || ! empty( self::$posts ); }
 public static function shutdown(): void { if ( self::pending() ) { self::flush_pending(); } }
 /** Purge what the request changed: the changed items, or all pages after a site-wide change. The object cache is never flushed here. */
 public static function flush_pending(): array {
  $global = self::$global; $posts = self::$posts; self::$global = false; self::$posts = array();
  if ( $global ) { return self::purge( false ); }
  return self::purge_posts( $posts );
 }
 private static function purge_posts( array $posts ): array {
  $cleared = array(); $failed = array();
  foreach ( $posts as $id ) {
   $url = (string) get_permalink( $id );
   $calls = array( 'w3_total_cache' => 'w3tc_flush_post', 'wp_rocket' => 'rocket_clean_post', 'wp_super_cache' => 'wp_cache_post_change', 'wp_fastest_cache' => 'wpfc_clear_post_cache_by_id', 'cache_enabler' => array( 'Cache_Enabler', 'clear_page_cache_by_post' ), 'wp_optimize' => array( 'WPO_Page_Cache', 'delete_single_post_cache' ) );
   foreach ( $calls as $name => $function ) {
    if ( ! is_callable( $function ) ) { continue; }
    try { call_user_func( $function, $id ); $cleared[ $name ] = $name; } catch ( Throwable $error ) { $failed[ $name ] = $name; }
   }
   if ( is_callable( 'sg_cachepress_purge_cache' ) && '' !== $url ) { try { sg_cachepress_purge_cache( $url ); $cleared['siteground_optimizer'] = 'siteground_optimizer'; } catch ( Throwable $error ) { $failed['siteground_optimizer'] = 'siteground_optimizer'; } }
   if ( defined( 'LSCWP_V' ) ) { try { do_action( 'litespeed_purge_post', $id ); $cleared['litespeed_cache'] = 'litespeed_cache'; } catch ( Throwable $error ) { $failed['litespeed_cache'] = 'litespeed_cache'; } } // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- another plugin's hook, fired so that it does its own work.
  }
  // Cloudflare (optional, owner-configured): purge only the changed URLs and the home page, never the whole zone.
  if ( class_exists( 'Animeoid_Control_Extension' ) ) {
   $urls = array( home_url( '/' ) ); foreach ( $posts as $id ) { $u = (string) get_permalink( $id ); if ( '' !== $u ) { $urls[] = $u; } }
   $extra = Animeoid_Control_Extension::extra_cache( $urls ); foreach ( $extra['cleared'] as $n ) { $cleared[ $n ] = $n; } foreach ( $extra['failed'] as $n ) { $failed[ $n ] = $n; }
  }
  // Routine saves never fall back to a whole-site purge: every supported page cache is purged per item above (and those plugins also clear their own page for a saved post).
  $result = array( 'ok' => empty( $failed ), 'scope' => 'content', 'posts' => array_values( $posts ), 'cleared' => array_values( $cleared ), 'failed' => array_values( $failed ), 'render_verification_required' => true );
  self::log( $result );
  return $result;
 }
 /** Full purge. $object_cache is true only for the explicit clear_cache tool. */
 public static function purge( bool $object_cache = true ): array {
  self::$global = false; self::$posts = array(); $cleared = array(); $failed = array();
  $adapters = array( 'w3_total_cache' => $object_cache ? 'w3tc_flush_all' : 'w3tc_flush_posts', 'wp_super_cache' => 'wp_cache_clear_cache', 'wp_rocket' => 'rocket_clean_domain', 'siteground_optimizer' => 'sg_cachepress_purge_cache', 'cache_enabler' => array( 'Cache_Enabler', 'clear_complete_cache' ), 'wp_fastest_cache' => 'wpfc_clear_all_cache', 'wp_optimize' => 'wpo_cache_flush' );
  // Only the owner's clear cache tool ($object_cache) empties everything: forum data cache, W3 Total Cache "flush all" (which includes its object cache) and the WordPress object cache. After menu or theme changes only page caches are purged.
  if ( $object_cache ) { $adapters = array( 'wpforo' => 'wpforo_clean_cache' ) + $adapters; $adapters['wordpress_object_cache'] = 'wp_cache_flush'; }
  foreach ( $adapters as $name => $function ) {
   if ( ! is_callable( $function ) ) { continue; }
   try { $result = call_user_func( $function );
    if ( 'w3_total_cache' === $name && class_exists( '\\W3TC\\Dispatcher' ) ) {
     // W3 queues page-cache invalidation. Complete it before reporting the write.
     if ( function_exists( 'w3tc_flush_posts' ) ) { w3tc_flush_posts(); }
     $flush = \W3TC\Dispatcher::component( 'CacheFlush' );
     if ( method_exists( $flush, 'execute_delayed_operations' ) ) { $effects = $flush->execute_delayed_operations(); foreach ( (array) $effects as $effect ) { if ( is_array( $effect ) && ! empty( $effect['error'] ) ) { throw new RuntimeException( 'W3 delayed purge failed.' ); } } }
    }
    if ( false === $result ) { $failed[] = $name; } else { $cleared[] = $name; } }
   catch ( Throwable $error ) { $failed[] = $name; }
  }
  if ( defined( 'LSCWP_V' ) ) { try { if ( $object_cache ) { do_action( 'litespeed_purge_all' ); } else { foreach ( get_post_types( array( 'public' => true ) ) as $type ) { do_action( 'litespeed_purge_posttype', $type ); } do_action( 'litespeed_purge_url', home_url( '/' ) ); } $cleared[] = 'litespeed_cache'; } catch ( Throwable $error ) { $failed[] = 'litespeed_cache'; } } // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- this is another plugin's or WordPress core's hook, fired so that it does its own work; the name is not ours to prefix.
  if ( class_exists( 'Animeoid_Control_Extension' ) ) { $extra = Animeoid_Control_Extension::extra_cache( $object_cache ? null : array( home_url( '/' ) ) ); $cleared = array_merge( $cleared, $extra['cleared'] ); $failed = array_merge( $failed, $extra['failed'] ); }
  $result = array( 'ok' => empty( $failed ), 'scope' => $object_cache ? 'all' : 'pages', 'cleared' => $cleared, 'failed' => $failed, 'render_verification_required' => true );
  self::log( $result );
  return $result;
 }
 private static function log( array $result ): void {
  ( new Animeoid_Control_Audit_Log() )->record( 'cache_purge', 'cache', 0, empty( $result['failed'] ) ? 'success' : 'partial', empty( $result['failed'] ) ? 'Cache purge adapters completed; verify the rendered page.' : 'Content was saved but a cache adapter failed. Verify the page before retrying the original write.', $result );
 }
}
