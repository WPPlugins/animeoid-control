<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
final class Animeoid_Control_Notifications {
 public static function register(): void {
  add_action( 'rest_api_init', static function() {
   register_rest_route( 'animeoid-control/v1', '/change-notifications', array( 'methods' => 'GET', 'permission_callback' => static fn() => current_user_can( 'manage_options' ), 'callback' => static fn( $request ) => rest_ensure_response( Animeoid_Control_Manager::dispatch( 'get_change_notifications', array( 'after_id' => absint( $request->get_param( 'after_id' ) ) ) ) ) ) );
  } );
  add_action( 'admin_enqueue_scripts', static function() {
   if ( ! current_user_can( 'manage_options' ) ) { return; }
   wp_enqueue_script( 'animeoid-change-notifications', plugins_url( 'assets/change-notifications.js', ANIMEOID_CONTROL_FILE ), array(), ANIMEOID_CONTROL_VERSION, true );
   wp_localize_script( 'animeoid-change-notifications', 'AnimeoidChanges', array( 'url' => rest_url( 'animeoid-control/v1/change-notifications' ), 'nonce' => wp_create_nonce( 'wp_rest' ), 'site' => home_url( '/' ) ) );
  } );
  add_action( 'admin_notices', static function() {
   if ( ! current_user_can( 'manage_options' ) || empty( $_GET['page'] ) || ! str_starts_with( sanitize_key( wp_unslash( $_GET['page'] ) ), 'animeoid-control' ) ) { return; } // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only decides which admin screen, notice or stylesheet to show; nothing is changed, so there is no form to protect with a nonce.
   echo '<div class="notice notice-info"><p>Animeoid change alerts: <button type="button" class="button" id="animeoid-alert-permission">Enable browser alerts</button> <span id="animeoid-alert-status">Alerts run while this dashboard is open.</span></p></div>';
  } );
 }
}
