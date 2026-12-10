<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Small durable OAuth record store for Animeoid Control.
 *
 * Secrets are never stored in plaintext as lookup keys. Authorization codes,
 * access tokens, and refresh tokens are keyed by SHA-256 digests. Payloads are
 * JSON and every record carries an explicit expiry time.
 */
final class Animeoid_Control_OAuth_Store {
	private const TABLE_SUFFIX = 'animeoid_control_oauth';
	private const DB_VERSION   = '0.3.1';
	private const DB_OPTION    = 'animeoid_control_db_version';

	public static function activate(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = $wpdb->prefix . self::TABLE_SUFFIX;
		$charset = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			record_type varchar(24) NOT NULL,
			record_key varchar(191) NOT NULL,
			payload longtext NOT NULL,
			created_at datetime NOT NULL,
			expires_at datetime NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY record_key (record_key),
			KEY record_type (record_type),
			KEY expires_at (expires_at)
		) {$charset};";

		dbDelta( $sql );
		update_option( self::DB_OPTION, self::DB_VERSION, false );
	}

	public static function maybe_upgrade(): void {
		if ( version_compare( (string) get_option( self::DB_OPTION, '0' ), self::DB_VERSION, '<' ) ) {
			self::activate();
		}
	}

	public function put( string $type, string $key, array $payload, int $ttl_seconds = 0 ): bool {
		global $wpdb;

		$table      = $wpdb->prefix . self::TABLE_SUFFIX;
		$created_at = gmdate( 'Y-m-d H:i:s', time() );
		$expires_at = $ttl_seconds > 0 ? gmdate( 'Y-m-d H:i:s', time() + $ttl_seconds ) : null;
		$result     = $wpdb->replace( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table (audit log or connection store); WordPress has no API for it, and a cached copy of security records would be unsafe.
			$table,
			array(
				'record_type' => sanitize_key( $type ),
				'record_key'  => substr( $key, 0, 191 ),
				'payload'     => wp_json_encode( $payload ),
				'created_at'  => $created_at,
				'expires_at'  => $expires_at,
			),
			array( '%s', '%s', '%s', '%s', '%s' )
		);

		if ( 1 === random_int( 1, 30 ) ) {
			$this->purge_expired();
		}

		return false !== $result;
	}

	public function get( string $type, string $key ): ?array {
		global $wpdb;

		$table = $wpdb->prefix . self::TABLE_SUFFIX;
		$row   = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table (audit log or connection store); WordPress has no API for it, and a cached copy of security records would be unsafe.
			$wpdb->prepare(
				'SELECT payload, expires_at FROM %i WHERE record_type = %s AND record_key = %s LIMIT 1',
				$table,
				sanitize_key( $type ),
				substr( $key, 0, 191 )
			),
			ARRAY_A
		);

		if ( ! is_array( $row ) ) {
			return null;
		}

		if ( ! empty( $row['expires_at'] ) && strtotime( $row['expires_at'] . ' UTC' ) <= time() ) {
			$this->delete( $type, $key );
			return null;
		}

		$payload = json_decode( (string) $row['payload'], true );
		return is_array( $payload ) ? $payload : null;
	}

	/** Compare-and-swap a live grant. A concurrent decline/expiry cannot be overwritten. */
	public function compare_and_swap( string $type, string $key, array $expected, array $next ): bool {
		global $wpdb;
		return 1 === (int) $wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table (audit log or connection store); WordPress has no API for it, and a cached copy of security records would be unsafe.
			"UPDATE {$wpdb->prefix}animeoid_control_oauth SET payload = %s WHERE record_type = %s AND record_key = %s AND payload = %s AND expires_at > %s",
			wp_json_encode( $next ), $type, $key, wp_json_encode( $expected ), gmdate( 'Y-m-d H:i:s' )
		) );
	}

	public function delete( string $type, string $key ): void {
		global $wpdb;
		$wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table (audit log or connection store); WordPress has no API for it, and a cached copy of security records would be unsafe.
			$wpdb->prefix . self::TABLE_SUFFIX,
			array(
				'record_type' => sanitize_key( $type ),
				'record_key'  => substr( $key, 0, 191 ),
			),
			array( '%s', '%s' )
		);
	}

	/** Atomic redemption; only the request which deletes the record can succeed. */
	public function consume( string $type, string $key, bool $remember = false ): ?array {
		$record = $this->get( $type, $key );
		if ( ! $record ) { return null; }
		global $wpdb;
		$table = $wpdb->prefix . self::TABLE_SUFFIX;
		$where = array( 'record_type' => $type, 'record_key' => $key );
		$n = $remember ? $wpdb->update( $table, array( 'record_type' => 'used_refresh' ), $where ) : $wpdb->delete( $table, $where ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table (audit log or connection store); WordPress has no API for it, and a cached copy of security records would be unsafe.
		return 1 === (int) $n ? $record : null;
	}

	public function revoke_all(): void {
		// The epoch also invalidates a request that raced with revocation.
		update_option( 'animeoid_control_auth_epoch', wp_generate_uuid4(), false );
		foreach ( array( 'animeoid_control_pair_hash', 'animeoid_control_pair_owner_user_id', 'animeoid_control_pair_expires_at' ) as $option ) { delete_option( $option ); }
		delete_transient( 'animeoid_control_registration_window' );
		global $wpdb;
		$table = $wpdb->prefix . self::TABLE_SUFFIX;
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE record_type IN ('access','refresh','used_refresh','code')", $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table (audit log or connection store); WordPress has no API for it, and a cached copy of security records would be unsafe.
	}

	/**
	 * Removes what direct AI connections to this website left behind (2.0 has no route for them any more).
	 * Unlike revoke_all(), the authorization epoch is kept, so grants the Animeoid service itself holds on this website stay valid.
	 */
	public function remove_direct_tokens(): int {
		foreach ( array( 'animeoid_control_pair_hash', 'animeoid_control_pair_owner_user_id', 'animeoid_control_pair_expires_at' ) as $option ) { delete_option( $option ); }
		delete_transient( 'animeoid_control_registration_window' );
		global $wpdb;
		$table = $wpdb->prefix . self::TABLE_SUFFIX;
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE record_type IN ('access','refresh','used_refresh','code')", $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table (audit log or connection store); WordPress has no API for it, and a cached copy of security records would be unsafe.
	}

	public function revoke_client( string $client_id ): void {
		$this->put( 'revoked_client', 'revoked_client:' . $client_id, array( 'revoked' => true ), 0 );
		$this->delete( 'client', $client_id );
  do_action('animeoid_control_client_revoked',$client_id);
	}

	public function revoke_family( string $family ): void {
		if ( '' !== $family ) { $this->put( 'revoked_family', 'revoked_family:' . $family, array( 'revoked' => true ), 15552000 ); }
	}

	public function valid_grant( array $record ): bool {
		$client = (string) ( $record['client_id'] ?? '' );
		$user = absint( $record['user_id'] ?? 0 );
		return $user && user_can( $user, 'manage_options' ) && $this->get( 'client', $client )
			&& ! $this->get( 'revoked_client', 'revoked_client:' . $client )
			&& ! $this->get( 'revoked_family', 'revoked_family:' . ( $record['family'] ?? '' ) )
			&& hash_equals( (string) get_option( 'animeoid_control_auth_epoch', '' ), (string) ( $record['epoch'] ?? '' ) )
			&& hash_equals( (string) get_user_meta( $user, 'animeoid_control_auth_epoch', true ), (string) ( $record['user_epoch'] ?? '' ) );
	}

	public function clients(): array {
		global $wpdb;
		$table = $wpdb->prefix . self::TABLE_SUFFIX;
		$rows = $wpdb->get_col( $wpdb->prepare( "SELECT payload FROM %i WHERE record_type='client' ORDER BY id DESC LIMIT 50", $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table (audit log or connection store); WordPress has no API for it, and a cached copy of security records would be unsafe.
		return array_values( array_filter( array_map( static fn( $row ) => json_decode( $row, true ), $rows ?: array() ), 'is_array' ) );
	}

	public static function password_changed( $user ): void {
		$id = is_object( $user ) ? (int) $user->ID : (int) $user;
		if ( $id ) { update_user_meta( $id, 'animeoid_control_auth_epoch', wp_generate_uuid4() ); }
	}

	public static function profile_changed( int $id, $old ): void {
		$now = get_userdata( $id );
		if ( $now && $now->user_pass !== $old->user_pass ) { self::password_changed( $id ); }
	}

	public function count_type( string $type ): int {
		global $wpdb;
		$table = $wpdb->prefix . self::TABLE_SUFFIX;
		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table (audit log or connection store); WordPress has no API for it, and a cached copy of security records would be unsafe.
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE record_type = %s', $table, sanitize_key( $type ) )
		);
	}

	public function delete_oldest( string $type, int $keep ): void {
		global $wpdb;
		$table = $wpdb->prefix . self::TABLE_SUFFIX;
		$keep  = max( 1, $keep );
		$ids   = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table (audit log or connection store); WordPress has no API for it, and a cached copy of security records would be unsafe.
			$wpdb->prepare(
				'SELECT id FROM %i WHERE record_type = %s ORDER BY id DESC LIMIT 18446744073709551615 OFFSET %d',
				$table,
				sanitize_key( $type ),
				$keep
			)
		);
		if ( empty( $ids ) ) {
			return;
		}
		$ids = array_map( 'absint', $ids );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $table ), $ids ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table (audit log or connection store); WordPress has no API for it, and a cached copy of security records would be unsafe.
	}

	public function purge_expired(): void {
		global $wpdb;
		$table = $wpdb->prefix . self::TABLE_SUFFIX;
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table (audit log or connection store); WordPress has no API for it, and a cached copy of security records would be unsafe.
			$wpdb->prepare(
				'DELETE FROM %i WHERE expires_at IS NOT NULL AND expires_at <= %s',
				$table,
				gmdate( 'Y-m-d H:i:s', time() )
			)
		);
	}

	public function wipe(): void {
		global $wpdb;
		$table = $wpdb->prefix . self::TABLE_SUFFIX;
		$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $table ) );
	}
}
