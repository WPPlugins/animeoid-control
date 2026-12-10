<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
/**
 * Every remote (MCP) tool call runs inside this sandbox. While it is active, WordPress itself refuses
 * administrative work for any user: plugins, themes, core and translation updates, file edits,
 * unfiltered HTML/uploads, user accounts and roles, network administration, privacy-data export/erase,
 * and changes to critical settings or to this plugin's own security settings. Content, media, SEO,
 * menus, widgets, comments and store products keep working through their normal capabilities.
 * The sandbox does not depend on which tools exist: even a bug or a third-party hook running during a
 * remote call cannot perform these actions.
 */
final class Animeoid_Control_Remote_Sandbox {
	public const DENIED_CAPS = array(
		'activate_plugins', 'install_plugins', 'update_plugins', 'delete_plugins', 'edit_plugins', 'upload_plugins', 'resume_plugins',
		'install_themes', 'update_themes', 'delete_themes', 'edit_themes', 'switch_themes', 'upload_themes', 'resume_themes',
		'update_core', 'update_languages', 'install_languages', 'edit_files', 'unfiltered_upload', 'unfiltered_html',
		'create_users', 'edit_users', 'delete_users', 'promote_users', 'remove_users', 'add_users', 'list_users',
		'import', 'export', 'manage_privacy_options', 'export_others_personal_data', 'erase_others_personal_data',
		'manage_network', 'manage_network_users', 'manage_network_plugins', 'manage_network_themes', 'manage_network_options',
		'manage_sites', 'create_sites', 'delete_sites', 'delete_site', 'setup_network', 'upgrade_network',
	);
	/** Settings a remote call may never add, change or delete. */
	public const PROTECTED_OPTIONS = array(
		'siteurl', 'home', 'admin_email', 'new_admin_email', 'users_can_register', 'default_role', 'active_plugins', 'recently_activated',
		'uninstall_plugins', 'template', 'stylesheet', 'upload_path', 'upload_url_path',
		'permalink_structure', 'WPLANG', 'blog_public', 'auth_key', 'auth_salt', 'secure_auth_key', 'secure_auth_salt', 'logged_in_key',
		'logged_in_salt', 'nonce_key', 'nonce_salt', 'animeoid_control_trusted_automation_policy', 'animeoid_control_outbound_consent',
		'animeoid_control_ai_paused', 'animeoid_control_relay_secret', 'animeoid_control_relay_owner_user_id', 'animeoid_control_gateway_workspace_key',
	);
	private static int $depth = 0;

	public static function active(): bool { return self::$depth > 0; }

	/** Call before switching to the connected user, so kses (unfiltered_html) is initialised inside the sandbox. */
	public static function enter(): void {
		if ( 0 === self::$depth++ ) {
			add_filter( 'user_has_cap', array( __CLASS__, 'deny_caps' ), PHP_INT_MAX );
			add_filter( 'map_meta_cap', array( __CLASS__, 'deny_meta' ), PHP_INT_MAX, 2 );
			add_filter( 'pre_update_option', array( __CLASS__, 'guard_update_option' ), 0, 3 );
			add_action( 'add_option', array( __CLASS__, 'guard_option' ), 0 );
			add_action( 'delete_option', array( __CLASS__, 'guard_option' ), 0 );
			add_filter( 'update_user_metadata', array( __CLASS__, 'guard_user_meta' ), 0, 3 );
			add_filter( 'add_user_metadata', array( __CLASS__, 'guard_user_meta' ), 0, 3 );
			add_filter( 'delete_user_metadata', array( __CLASS__, 'guard_user_meta' ), 0, 3 );
			add_filter( 'wp_pre_insert_user_data', array( __CLASS__, 'refuse_user' ), 0 );
			add_action( 'delete_user', array( __CLASS__, 'refuse_user' ), 0 );
			add_action( 'activate_plugin', array( __CLASS__, 'refuse_software' ), 0 );
			add_action( 'deactivate_plugin', array( __CLASS__, 'refuse_software' ), 0 );
			add_filter( 'upgrader_pre_download', array( __CLASS__, 'refuse_upgrader' ), 0 );
			add_filter( 'upgrader_pre_install', array( __CLASS__, 'refuse_upgrader' ), 0 );
		}
	}

	/** Call after switching back to the previous user. */
	public static function leave(): void {
		if ( self::$depth > 0 && 0 === --self::$depth ) {
			remove_filter( 'user_has_cap', array( __CLASS__, 'deny_caps' ), PHP_INT_MAX );
			remove_filter( 'map_meta_cap', array( __CLASS__, 'deny_meta' ), PHP_INT_MAX );
			remove_filter( 'pre_update_option', array( __CLASS__, 'guard_update_option' ), 0 );
			remove_action( 'add_option', array( __CLASS__, 'guard_option' ), 0 );
			remove_action( 'delete_option', array( __CLASS__, 'guard_option' ), 0 );
			remove_filter( 'update_user_metadata', array( __CLASS__, 'guard_user_meta' ), 0 );
			remove_filter( 'add_user_metadata', array( __CLASS__, 'guard_user_meta' ), 0 );
			remove_filter( 'delete_user_metadata', array( __CLASS__, 'guard_user_meta' ), 0 );
			remove_filter( 'wp_pre_insert_user_data', array( __CLASS__, 'refuse_user' ), 0 );
			remove_action( 'delete_user', array( __CLASS__, 'refuse_user' ), 0 );
			remove_action( 'activate_plugin', array( __CLASS__, 'refuse_software' ), 0 );
			remove_action( 'deactivate_plugin', array( __CLASS__, 'refuse_software' ), 0 );
			remove_filter( 'upgrader_pre_download', array( __CLASS__, 'refuse_upgrader' ), 0 );
			remove_filter( 'upgrader_pre_install', array( __CLASS__, 'refuse_upgrader' ), 0 );
		}
	}

	/** Runs $fn inside the sandbox and always leaves it. */
	public static function run( callable $fn ) {
		self::enter();
		try { return $fn(); } finally { self::leave(); }
	}

	public static function deny_caps( $allcaps ) {
		foreach ( self::DENIED_CAPS as $cap ) { $allcaps[ $cap ] = false; }
		return $allcaps;
	}

	public static function deny_meta( $caps, $cap ) {
		return in_array( $cap, self::DENIED_CAPS, true ) || in_array( $cap, array( 'edit_user', 'delete_user', 'promote_user', 'remove_user', 'edit_user_meta', 'add_user_meta', 'delete_user_meta' ), true ) ? array( 'do_not_allow' ) : $caps;
	}

	private static function is_protected( string $option ): bool {
		global $wpdb;
		return in_array( $option, self::PROTECTED_OPTIONS, true ) || $wpdb->prefix . 'user_roles' === $option;
	}

	public static function guard_update_option( $value, $option, $old_value ) {
		if ( self::is_protected( (string) $option ) && $value !== $old_value ) { self::refuse( 'change the WordPress setting ' . $option ); }
		return $value;
	}

	public static function guard_option( $option ): void {
		if ( self::is_protected( (string) $option ) ) { self::refuse( 'change the WordPress setting ' . $option ); }
	}

	public static function guard_user_meta( $check, $object_id, $meta_key ) {
		global $wpdb;
		if ( in_array( (string) $meta_key, array( $wpdb->prefix . 'capabilities', $wpdb->prefix . 'user_level', 'session_tokens' ), true ) ) { self::refuse( 'change user roles or sessions' ); }
		return $check;
	}

	public static function refuse_user( $data = null ) { self::refuse( 'create, change or delete user accounts' ); return $data; }
	public static function refuse_software(): void { self::refuse( 'activate or deactivate plugins' ); }
	public static function refuse_upgrader() { return new WP_Error( 'animeoid_control_remote_refused', 'Remote AI requests cannot install or update software.' ); }

	private static function refuse( string $what ): void {
		throw new RuntimeException( esc_html( 'Refused: remote AI requests cannot ' . $what . '. Nothing was changed. Only an administrator can do this, directly in WordPress.' ) );
	}
}
