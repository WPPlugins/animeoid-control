<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Durable request receipts. Unknown outcomes are never automatically executed again. */
final class Animeoid_Control_Operation_Journal {
	private const PREFIX = 'animeoid_control_receipt_';

	public static function begin( string $key, string $tool, array $args, int $user, string $client ) {
		if ( ! preg_match( '/^([0-9]{10})\.([a-f0-9]{32})$/', $key, $match ) || (int) $match[1] > time() + 60 || (int) $match[1] < time() - DAY_IN_SECONDS ) { return new WP_Error( 'operation_key_expired', 'Use a fresh operation_key from animeoid_get_active_site. Keys are valid for 24 hours.' ); }
		$name = self::PREFIX . hash( 'sha256', $user . '|' . $client . '|' . $key );
		unset( $args['approval_id'] );
		$hash = hash( 'sha256', wp_json_encode( array( 'tool' => $tool, 'arguments' => self::canonical( $args ) ) ) );
		$record = array( 'created_at' => time(), 'expires_at' => (int) $match[1] + 2 * DAY_IN_SECONDS, 'hash' => $hash, 'state' => 'started' );
		if ( Animeoid_Atomic_Guard::reserve_option( $name, $record ) ) { return array( 'name' => $name, 'record' => $record ); }
		$existing = get_option( $name, array() );
		if ( ! is_array( $existing ) || ! hash_equals( (string) ( $existing['hash'] ?? '' ), $hash ) ) { return new WP_Error( 'operation_key_conflict', 'This operation_key was already used with different arguments. Read the result before using a fresh key.' ); }
		if ( 'completed' === ( $existing['state'] ?? '' ) && array_key_exists( 'output', $existing ) ) { return array( 'cached_output' => $existing['output'] ); }
		return new WP_Error( 'operation_outcome_unknown', 'This operation already started and its outcome is not confirmed. Inspect the target and audit log before starting another operation.' );
	}

	public static function site_id(): string {
		$relay = (string) get_option( 'animeoid_control_relay_site_id', '' );
		return preg_match( '/^[a-f0-9]{32}$/', $relay ) ? $relay : substr( hash( 'sha256', home_url( '/' ) . '|' . get_current_blog_id() ), 0, 32 );
	}
	public static function lookup( string $key, int $user, string $client ) {
		if ( ! current_user_can( 'manage_options' ) || '' === $client || ! preg_match( '/^[0-9]{10}\.[a-f0-9]{32}$/', $key ) ) { return new WP_Error( 'animeoid_control_receipt_forbidden', 'A valid key and authenticated administrator are required.', array( 'status' => 403 ) ); }
		$record = get_option( self::PREFIX . hash( 'sha256', $user . '|' . $client . '|' . $key ), null );
		if ( ! is_array( $record ) ) { return new WP_Error( 'animeoid_control_receipt_not_found', 'No receipt is available for this client and key. Absence is not proof that an earlier write never ran.', array( 'status' => 404 ) ); }
		return array( 'state' => $record['state'], 'created_at' => $record['created_at'], 'retry_policy' => 'completed' === $record['state'] ? 'retry_same_key_returns_saved_result' : 'reconcile_target_do_not_replay', 'output' => 'completed' === $record['state'] ? ( $record['output'] ?? null ) : null );
	}

	private static function canonical( array $args ): array {
  if ( array_keys( $args ) !== range( 0, count( $args ) - 1 ) ) { ksort( $args ); }
  foreach ( $args as &$value ) { if ( is_array( $value ) ) { $value = self::canonical( $value ); } } unset( $value ); return $args;
 }

 public static function complete( array $receipt, $output ): void {
		$record = $receipt['record']; $record['state'] = 'completed'; $record['output'] = $output;
		update_option( $receipt['name'], $record, false );
	}

	public static function release_unexecuted( array $receipt ): void { delete_option( $receipt['name'] ); }

	public static function cleanup(): void {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id ASC LIMIT 1000", $wpdb->esc_like( self::PREFIX ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- lists this plugin's own records by name prefix; WordPress has no API for that, and the list must be current. The query is bounded.
		foreach ( (array) $rows as $row ) { $record = maybe_unserialize( $row->option_value ); if ( is_array( $record ) && (int) ( $record['expires_at'] ?? PHP_INT_MAX ) < time() ) { delete_option( $row->option_name ); } }
	}
}
