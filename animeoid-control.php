<?php
/**
 * Plugin Name: Animeoid Control
 * Plugin URI: https://animeoid.fun/control/
 * Description: Secure, audited WordPress management for ChatGPT, Claude, and other supported MCP clients.
 * Version: 2.4.1
 * Requires at least: 6.6
 * Requires PHP: 8.0
 * Author: Animeoid
 * Author URI: https://animeoid.fun/
 * License: MIT
 * License URI: https://opensource.org/licenses/MIT
 * Text Domain: animeoid-control
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/includes/class-animeoid-atomic-guard.php';

define( 'ANIMEOID_CONTROL_VERSION', '2.4.1' );
define( 'ANIMEOID_CONTROL_FILE', __FILE__ );
define( 'ANIMEOID_CONTROL_DIR', plugin_dir_path( __FILE__ ) );

require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-control-auth.php';
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-control-audit-log.php';
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-control-admin.php';
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-control-undo.php';
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-control-rest-controller.php';
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-control-ops-controller.php';
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-control-code-guard.php';
Animeoid_Control_Code_Guard::boot();
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-control-oauth-store.php';
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-control-v1-controller.php';
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-control-growth-controller.php';
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-control-parity-controller.php';
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-article-engine.php';
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-control-operation-journal.php';
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-control-workflows.php';
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-control-workflow-services.php';
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-control-remote-sandbox.php';
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-control-mcp-server.php';
add_action( 'animeoid_control_cleanup_receipts', array( 'Animeoid_Control_Operation_Journal', 'cleanup' ) );
add_action( 'init', static function () { if ( ! wp_next_scheduled( 'animeoid_control_cleanup_receipts' ) ) { wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'animeoid_control_cleanup_receipts' ); } } );
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-control-request.php';
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-control-security.php';
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-control-consent.php';
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-control-approval-app.php';
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-control-before-state.php';
add_filter( 'rest_post_dispatch', static function ( $response ) { Animeoid_Control_Before_State::finish(); return $response; }, 100 );
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-control-cache.php';
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-control-manager.php';
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-control-fields.php';
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-control-blocks.php';
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-control-documents.php';
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-control-builders.php';
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-control-breakdance.php';
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-control-theme-settings.php';
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-control-notifications.php';
Animeoid_Control_Cache::register();
Animeoid_Control_Notifications::register();
add_action( 'init', array( 'Animeoid_Control_Fields', 'register' ) );
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-control-relay-client.php';
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-control-connection-ui.php';
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-control-classic-connect.php';
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-control-connection-cache.php';
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-control-workspace-client.php';
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-control-onboarding.php';
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-control-extension-read.php';
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-control-extension-safety.php';
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-control-extension-management.php';
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-control-extension.php';
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-autopilots.php';
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-autopilot-content.php';
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-autopilot-forum.php';
require_once ANIMEOID_CONTROL_DIR . 'includes/class-animeoid-autopilot-runner.php';
Animeoid_Autopilots::register();
Animeoid_Control_Extension::register();
Animeoid_Control_Security::register();
Animeoid_Control_Consent::register();
add_action( 'after_password_reset', array( 'Animeoid_Control_OAuth_Store', 'password_changed' ) );
add_action( 'profile_update', array( 'Animeoid_Control_OAuth_Store', 'profile_changed' ), 10, 2 );
add_action( 'wp_set_password', static function ( $unused_password, $user_id ) { Animeoid_Control_OAuth_Store::password_changed( $user_id ); }, 10, 2 );
register_deactivation_hook( __FILE__, static function () {
	(new Animeoid_Control_OAuth_Store())->revoke_all();
	(new Animeoid_Control_Auth())->revoke_key();
	delete_transient( 'animeoid_control_registration_window' );
	wp_clear_scheduled_hook( 'animeoid_control_cleanup_receipts' );
	wp_clear_scheduled_hook( 'animeoid_control_workflow_cleanup' );
	wp_unschedule_hook( 'animeoid_control_audit_tick' );
	wp_unschedule_hook( 'animeoid_control_maintenance_tick' );
 wp_clear_scheduled_hook( 'animeoid_control_license_refresh' );
	wp_clear_scheduled_hook( 'animeoid_control_relay_retry_worker' );
	// 2.0.1: also the relay check-in, the one-use clean-up and the autopilot job.
	wp_clear_scheduled_hook( 'animeoid_control_relay_heartbeat' );
	wp_clear_scheduled_hook( 'animeoid_cleanup_one_use' );
	wp_clear_scheduled_hook( 'animeoid_ap_tick' );
} );

register_activation_hook( __FILE__, array( 'Animeoid_Control_Audit_Log', 'activate' ) );
register_activation_hook( __FILE__, array( 'Animeoid_Control_OAuth_Store', 'activate' ) );
register_activation_hook( __FILE__, array( 'Animeoid_Control_Security', 'initialize_install_defaults' ) );
register_activation_hook( __FILE__, array( 'Animeoid_Control_Onboarding', 'activate' ) );

add_action(
	'plugins_loaded',
	static function () {
		Animeoid_Control_OAuth_Store::maybe_upgrade();
		// 2.0.1: the action-history table was only created on first activation; create or repair it once on update.
		if ( '1' !== (string) get_option( 'animeoid_control_log_db', '' ) ) { Animeoid_Control_Audit_Log::activate(); update_option( 'animeoid_control_log_db', '1', false ); }
		Animeoid_Control_Security::initialize_install_defaults();
		// 1.8.0 one-time upgrade: retire the self-hosted update channel and local licence checks.
		// Updates now come only from WordPress.org; plans are enforced by the Animeoid Hub service.
		if ( version_compare( (string) get_option( 'animeoid_control_upgraded_to', '0' ), '1.8.0', '<' ) ) {
			foreach ( array( 'animeoid_control_update_channel', 'animeoid_control_self_update_result', 'animeoid_control_native_update_pending', 'animeoid_control_native_update_result', 'animeoid_control_update_lock', 'animeoid_control_everyday_policy_version' ) as $retired ) { delete_option( $retired ); }
			wp_clear_scheduled_hook( 'animeoid_control_license_refresh' );
			update_option( 'animeoid_control_upgraded_to', '1.8.0', false );
		}
		// 1.8.1 one-time upgrade: sites that were already connected keep working; their owner opted in by connecting.
		if ( version_compare( (string) get_option( 'animeoid_control_upgraded_to', '0' ), '1.8.1', '<' ) ) {
			$animeoid_connected = '' !== (string) get_option( 'animeoid_control_relay_site_id', '' );
			foreach ( ( new Animeoid_Control_OAuth_Store() )->clients() as $animeoid_client ) { if ( ! empty( $animeoid_client['connected_at'] ) || ! empty( $animeoid_client['approved_at'] ) ) { $animeoid_connected = true; break; } }
			if ( $animeoid_connected ) { Animeoid_Control_Consent::grant( 'existing_connection' ); }
			update_option( 'animeoid_control_upgraded_to', '1.8.1', false );
		}
		// 2.0.0 one-time upgrade: AI apps connect only through the Animeoid account service. Tokens of direct
		// connections to this website are removed (they no longer have a route) and the owner is told once.
		if ( version_compare( (string) get_option( 'animeoid_control_upgraded_to', '0' ), '2.0.0', '<' ) ) {
			$animeoid_store  = new Animeoid_Control_OAuth_Store();
			$animeoid_direct = array_filter( $animeoid_store->clients(), static fn( $c ) => ! empty( $c['connected_at'] ) && empty( $c['workspace_id'] ) );
			$animeoid_removed = $animeoid_store->remove_direct_tokens();
			if ( $animeoid_direct ) { update_option( 'animeoid_control_direct_removed_notice', '1', false ); }
			( new Animeoid_Control_Audit_Log() )->record( 'direct_connections_removed', 'connection', 0, 'success', 'Animeoid Control 2.0: AI apps connect only through the Animeoid account service. Direct-connection tokens were removed.', array( 'direct_apps' => count( $animeoid_direct ), 'tokens_removed' => $animeoid_removed ) );
			update_option( 'animeoid_control_upgraded_to', '2.0.0', false );
		}

		$auth  = new Animeoid_Control_Auth();
		$audit = new Animeoid_Control_Audit_Log();
		$store = new Animeoid_Control_OAuth_Store();

		$rest   = new Animeoid_Control_REST_Controller( $auth, $audit );
		$ops    = new Animeoid_Control_Ops_Controller( $auth, $audit );
		$theme  = null;
		$v1     = new Animeoid_Control_V1_Controller( $auth, $audit, $rest, $ops, $theme );
		$growth = new Animeoid_Control_Growth_Controller( $auth, $audit, $rest, $v1 );
		$parity = new Animeoid_Control_Parity_Controller( $audit, $rest, $v1 );
		$article_engine = new Animeoid_Article_Engine( $auth, $audit, $parity );
		Animeoid_Autopilot_Runner::$v1 = $v1;
        Animeoid_Autopilots::$provider = $parity;
        Animeoid_Autopilots::$engine = $article_engine;
		$mcp = new Animeoid_Control_MCP_Server( $auth, $audit, $rest, $ops, $theme, $store, $v1, $growth, $parity, $article_engine );
		$relay = new Animeoid_Control_Relay_Client( $auth, $audit, $mcp );
		new Animeoid_Control_Admin( $auth, $audit );
		new Animeoid_Control_Onboarding( $auth, $audit, $relay );
  new Animeoid_Control_Workspace_Client($relay);
  $GLOBALS['animeoid_control_relay_client']=$relay;
  if ( defined( 'WP_CLI' ) && WP_CLI ) {
   WP_CLI::add_command( 'animeoid relay work', static function ( $args, $assoc ) use ( $relay ) {
    $once = isset( $assoc['once'] ); $failures = 0;
    do {
     $response = $relay->external_worker_once(); $data = $response->get_data();
     $ok = 200 === $response->get_status(); $failures = $ok ? 0 : min( 6, $failures + 1 );
     WP_CLI::log( wp_json_encode( array( 'time' => gmdate( 'c' ), 'status' => $response->get_status(), 'busy' => ! empty( $data['busy'] ), 'error' => sanitize_key( (string) ( $data['error'] ?? '' ) ) ) ) );
     if ( ! $ok && 401 === $response->get_status() ) { WP_CLI::error( 'Connect the site before starting the worker.' ); }
     if ( ! $once ) { sleep( $ok ? 2 : min( 60, 2 ** $failures ) ); }
    } while ( ! $once );
   } );
  }
	}
);
