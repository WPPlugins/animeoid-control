<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** 1.8.2: one place that reads request metadata from $_SERVER, unslashed and sanitised. */
final class Animeoid_Control_Request {
	public static function method(): string {
		return isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
	}

	/** The request URI (path and query) as sent, with unsafe characters removed. */
	public static function uri( string $fallback = '/' ): string {
		return isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : $fallback;
	}

	public static function server( string $key, string $fallback = '' ): string {
		return isset( $_SERVER[ $key ] ) ? sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) ) : $fallback;
	}

	public static function ip(): string {
		$ip = self::server( 'REMOTE_ADDR', 'unknown' );
		return false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : 'unknown';
	}

	/** Authorization header, including the copy some servers pass through mod_rewrite. */
	public static function authorization(): string {
		$h = self::server( 'HTTP_AUTHORIZATION' );
		return '' !== $h ? $h : self::server( 'REDIRECT_HTTP_AUTHORIZATION' );
	}
}
