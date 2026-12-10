<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Animeoid_Control_Auth {
	private const KEY_HASH_OPTION = 'animeoid_control_key_hash';
	private const OWNER_OPTION    = 'animeoid_control_owner_user_id';
	private const RATE_PREFIX         = 'animeoid_control_rate_';
	private const MAX_PER_MINUTE      = 240;
	private const PAIR_HASH_OPTION    = 'animeoid_control_pair_hash';
	private const PAIR_OWNER_OPTION   = 'animeoid_control_pair_owner_user_id';
	private const PAIR_EXPIRES_OPTION = 'animeoid_control_pair_expires_at';
	private const PAIR_TTL            = 600;

	/**
	 * Generate a new raw key and persist only its salted digest.
	 */
	public function rotate_key( int $owner_user_id ): string {
		$raw_key = 'ac_' . bin2hex( random_bytes( 32 ) );
		update_option( self::KEY_HASH_OPTION, $this->digest( $raw_key ), false );
		update_option( self::OWNER_OPTION, $owner_user_id, false );

		return $raw_key;
	}


	/**
	 * Generate a short-lived, one-time approval code for OAuth pairing.
	 * Only a salted digest is persisted; the raw code is returned once.
	 */
	public function generate_pairing_code( int $owner_user_id ): string {
		$raw = strtoupper( bin2hex( random_bytes( 12 ) ) );
		set_transient( 'animeoid_control_registration_window', $owner_user_id, self::PAIR_TTL );
		update_option( self::PAIR_HASH_OPTION, $this->digest( $raw ), false );
		update_option( self::PAIR_OWNER_OPTION, absint( $owner_user_id ), false );
		update_option( self::PAIR_EXPIRES_OPTION, time() + self::PAIR_TTL, false );

		return implode( '-', str_split( $raw, 4 ) );
	}

	public function pairing_code_expires_at(): int {
		return absint( get_option( self::PAIR_EXPIRES_OPTION, 0 ) );
	}

	/**
	 * Validate and consume a one-time pairing code. Returns the WordPress owner
	 * user ID on success, or 0 on failure.
	 */
	public function consume_pairing_code( string $provided ): int {
		$normalized = preg_replace( '/[^A-F0-9]/', '', strtoupper( $provided ) );
		$stored     = (string) get_option( self::PAIR_HASH_OPTION, '' );
		$expires    = $this->pairing_code_expires_at();
		$owner_id   = absint( get_option( self::PAIR_OWNER_OPTION, 0 ) );

		if ( 24 !== strlen( $normalized ) || '' === $stored || $expires < time() || ! $owner_id ) {
			return 0;
		}
		if ( ! hash_equals( $stored, $this->digest( $normalized ) ) ) {
			return 0;
		}
		if ( ! user_can( $owner_id, 'manage_options' ) ) {
			return 0;
		}

		global $wpdb;
		$removed = $wpdb->delete( $wpdb->options, array( 'option_name' => self::PAIR_HASH_OPTION, 'option_value' => $stored ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- single-row compare-and-swap on wp_options; the Options API cannot do this atomically. The option cache is cleared right after.
		wp_cache_delete( self::PAIR_HASH_OPTION, 'options' );
		if ( 1 !== (int) $removed ) { return 0; }
		delete_option( self::PAIR_OWNER_OPTION );
		delete_option( self::PAIR_EXPIRES_OPTION );
		return $owner_id;
	}

	public function revoke_key(): void {
		delete_option( self::KEY_HASH_OPTION );
	}

	public function has_key(): bool {
		return '' !== (string) get_option( self::KEY_HASH_OPTION, '' );
	}

	public function owner_user_id(): int {
		return absint( get_option( self::OWNER_OPTION, 0 ) );
	}

	public function set_owner_user_id( int $owner_user_id ): void {
		update_option( self::OWNER_OPTION, absint( $owner_user_id ), false );
	}

	public function permission_read( WP_REST_Request $request ) {
		return $this->permission( $request, 'edit_posts' );
	}

	public function permission_write( WP_REST_Request $request ) {
		return $this->permission( $request, 'edit_others_posts' );
	}

	public function permission_admin( WP_REST_Request $request ) {
		return $this->permission( $request, 'manage_options' );
	}

	/** Media library listing: the same capability WordPress requires for the media library. */
	public function permission_media( WP_REST_Request $request ) {
		return $this->permission( $request, 'upload_files' );
	}

	/** WooCommerce product list and draft creation: WooCommerce's own product capability. */
	public function permission_products( WP_REST_Request $request ) {
		return $this->permission( $request, 'edit_products' );
	}

	/** One WooCommerce product: the product capability plus access to that exact product. */
	public function permission_product( WP_REST_Request $request ) {
		$allowed = $this->permission( $request, 'edit_products' );
		if ( true !== $allowed ) { return $allowed; }
		$id = absint( $request['id'] ?? 0 );
		if ( ! $id || 'product' !== get_post_type( $id ) || ! current_user_can( 'edit_post', $id ) ) {
			return new WP_Error( 'animeoid_control_forbidden', 'You cannot access this product.', array( 'status' => 403 ) );
		}
		return true;
	}

	/** WooCommerce orders contain customer data: WooCommerce's order capability. */
	public function permission_orders( WP_REST_Request $request ) {
		return $this->permission( $request, 'edit_shop_orders' );
	}

	private function permission( WP_REST_Request $request, string $capability ) {
		if ( ! defined( 'ANIMEOID_CONTROL_ENABLE_LEGACY_KEY' ) || ! ANIMEOID_CONTROL_ENABLE_LEGACY_KEY ) {
			return new WP_Error( 'animeoid_control_legacy_disabled', 'Legacy key authentication is disabled. Use OAuth.', array( 'status' => 403 ) );
		}
		if ( ! is_ssl() && ! $this->is_local_request() ) {
			return new WP_Error(
				'animeoid_control_https_required',
				'Animeoid Control accepts authenticated requests over HTTPS only.',
				array( 'status' => 403 )
			);
		}

		$provided = trim( (string) $request->get_header( 'x-animeoid-control-key' ) );
		$stored   = (string) get_option( self::KEY_HASH_OPTION, '' );

		if ( '' === $provided || '' === $stored || ! hash_equals( $stored, $this->digest( $provided ) ) ) {
			return new WP_Error(
				'animeoid_control_unauthorized',
				'Invalid Animeoid Control key.',
				array( 'status' => 401 )
			);
		}

		$owner_id = $this->owner_user_id();
		if ( ! $owner_id || ! user_can( $owner_id, $capability ) ) {
			return new WP_Error(
				'animeoid_control_forbidden',
				'The connection owner no longer has the required WordPress capability.',
				array( 'status' => 403 )
			);
		}

		if ( ! $this->within_rate_limit( $provided ) ) {
			return new WP_Error(
				'animeoid_control_rate_limited',
				'Too many Animeoid Control requests. Try again in one minute.',
				array( 'status' => 429 )
			);
		}

		wp_set_current_user( $owner_id );
		return true;
	}

	private function digest( string $raw_key ): string {
		return hash_hmac( 'sha256', $raw_key, wp_salt( 'auth' ) );
	}

	private function within_rate_limit( string $raw_key ): bool {
		$bucket = gmdate( 'YmdHi' );
		$name   = self::RATE_PREFIX . substr( hash( 'sha256', $raw_key . $bucket ), 0, 24 );
		$count  = (int) get_transient( $name );

		if ( $count >= self::MAX_PER_MINUTE ) {
			return false;
		}

		set_transient( $name, $count + 1, 90 );
		return true;
	}

	private function is_local_request(): bool {
		$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		return in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true );
	}
}
