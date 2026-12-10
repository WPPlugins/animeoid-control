<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Animeoid_Control_Audit_Log {
	public static function activate(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = $wpdb->prefix . 'animeoid_control_log';
		$charset = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_at datetime NOT NULL,
			action varchar(100) NOT NULL,
			object_type varchar(50) NOT NULL DEFAULT '',
			object_id bigint(20) unsigned NOT NULL DEFAULT 0,
			request_id varchar(100) NOT NULL DEFAULT '',
			status varchar(20) NOT NULL DEFAULT 'success',
			message text NOT NULL,
			context longtext NULL,
			PRIMARY KEY  (id),
			KEY created_at (created_at),
			KEY action (action)
		) {$charset};";

		dbDelta( $sql );
	}

	public function record(
		string $action,
		string $object_type = '',
		int $object_id = 0,
		string $status = 'success',
		string $message = '',
		array $context = array(),
		string $request_id = ''
	): void {
		global $wpdb;

		$table = $wpdb->prefix . 'animeoid_control_log';
		$context['actor_id'] = $context['actor_id'] ?? get_current_user_id();
		$context['client_id'] = $context['client_id'] ?? Animeoid_Control_Security::$client_id;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- this plugin's own table (audit log or connection store); WordPress has no API for it, and a cached copy of security records would be unsafe.
			$table,
			array(
				'created_at'  => current_time( 'mysql', true ),
				'action'      => sanitize_key( $action ),
				'object_type' => sanitize_key( $object_type ),
				'object_id'   => absint( $object_id ),
				'request_id'  => sanitize_text_field( $request_id ),
				'status'      => sanitize_key( $status ),
				'message'     => self::redact_text( sanitize_text_field( $message ) ),
				'context'     => wp_json_encode( $this->redact( $context ) ),
			),
			array( '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s' )
		);

		$this->trim();
	}

	public function recent( int $limit = 50 ): array {
		global $wpdb;

		$limit = max( 1, min( 100, $limit ) );
		$table = $wpdb->prefix . 'animeoid_control_log';
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table (audit log or connection store); WordPress has no API for it, and a cached copy of security records would be unsafe.
			$wpdb->prepare(
				'SELECT id, created_at, action, object_type, object_id, request_id, status, message, context
				FROM %i ORDER BY id DESC LIMIT %d',
				$table,
				$limit
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	private function redact( array $context ): array {
		$blocked = array( 'key', 'token', 'password', 'authorization', 'secret' );
		foreach ( $context as $name => $value ) {
			$normalized = strtolower( (string) $name );
			foreach ( $blocked as $needle ) {
				if ( false !== strpos( $normalized, $needle ) ) {
					$context[ $name ] = '[redacted]';
					continue 2;
				}
			}
			if ( is_array( $value ) ) {
				$context[ $name ] = $this->redact( $value );
			} elseif ( is_string( $value ) ) {
				$context[ $name ] = self::redact_text( $value );
			}
		}

		return $context;
	}

	public static function redact_text( string $text ): string {
		$text = preg_replace( '/(Bearer\s+)[^\s<>]+/i', '$1[redacted]', $text );
		return preg_replace( '/((?:access_token|refresh_token|password|secret|api_key|authorization|approval_code)[\s"\x27]*[:=][\s"\x27]*)[^\s&"\x27<>]+/i', '$1[redacted]', $text );
	}

	private function trim(): void {
		global $wpdb;

		if ( 1 !== random_int( 1, 25 ) ) {
			return;
		}

		$table = $wpdb->prefix . 'animeoid_control_log';
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table (audit log or connection store); WordPress has no API for it, and a cached copy of security records would be unsafe.
			$wpdb->prepare(
				'DELETE FROM %i WHERE id NOT IN (
				SELECT id FROM (
					SELECT id FROM %i ORDER BY id DESC LIMIT 1000
				) AS recent_rows
			)',
				$table,
				$table
			)
		);
	}
}
