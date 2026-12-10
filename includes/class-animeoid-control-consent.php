<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * 1.8.1 connect-first consent. Animeoid Control contacts no outside service until the site owner opts in, by
 * approving an AI app, connecting the relay or a workspace, saving an outside-service setting (AI provider,
 * Cloudflare, autopilots), or turning on "Allow outside services" in WordPress → Animeoid AI. One gate covers every
 * request the plugin's own code starts, including checks the owner runs by hand. Requests to the site itself are
 * not outside services and are never blocked here. The owner can turn the permission off again at any time.
 */
final class Animeoid_Control_Consent {
	const OPTION = 'animeoid_control_outbound_consent';
	private static string $during = '';

	public static function register(): void {
		add_filter( 'pre_http_request', array( __CLASS__, 'gate' ), 0, 3 );
		add_action( 'admin_post_animeoid_control_consent', array( __CLASS__, 'admin_toggle' ) );
	}

	public static function granted(): bool {
		$v = get_option( self::OPTION, array() );
		return is_array( $v ) && ! empty( $v['on'] );
	}

	/** Record the owner's opt-in (first one wins; later opt-ins do not overwrite how it started). */
	public static function grant( string $how ): void {
		if ( self::granted() ) { return; }
		update_option( self::OPTION, array( 'on' => true, 'how' => sanitize_key( $how ), 'at' => time(), 'by' => get_current_user_id() ), false );
		( new Animeoid_Control_Audit_Log() )->record( 'outbound_consent_on', 'consent', 0, 'success', 'The site owner allowed outside services.', array( 'how' => sanitize_key( $how ) ) );
	}

	public static function revoke(): void {
		update_option( self::OPTION, array( 'on' => false, 'at' => time(), 'by' => get_current_user_id() ), false );
		( new Animeoid_Control_Audit_Log() )->record( 'outbound_consent_off', 'consent', 0, 'success', 'The site owner turned off outside services.' );
	}

	/** For features that need an outside service: a clear refusal before trying, or null when allowed. */
	public static function refusal( string $service ): ?WP_Error {
		return self::granted() ? null : new WP_Error( 'animeoid_control_not_connected', self::message( $service ), array( 'status' => 409 ) );
	}

	/**
	 * 1.8.2: wp_http_validate_url() looks the host name up in DNS, which is itself an outside request. Run it only
	 * once the owner allowed outside services; before that, return the same clear refusal as the request gate.
	 *
	 * @return true|WP_Error|false True for a public URL, false for an unsafe one, or a WP_Error (outside services off, or the host name cannot be looked up).
	 */
	public static function validate_public_url( string $url ) {
		$host    = (string) wp_parse_url( $url, PHP_URL_HOST );
		$refusal = self::refusal( $host );
		if ( $refusal ) { return $refusal; }
		// A name that cannot be looked up usually means the site is offline; say that instead of "invalid URL".
		if ( '' !== $host && false === filter_var( $host, FILTER_VALIDATE_IP ) && gethostbyname( $host ) === $host ) {
			return new WP_Error( 'animeoid_control_host_unresolved', 'Could not look up ' . $host . '. This site may be offline, or the address may be wrong. Nothing was fetched.', array( 'status' => 502 ) );
		}
		return false !== wp_http_validate_url( $url );
	}

	public static function message( string $host = '' ): string {
		return 'Animeoid Control has not contacted any outside service' . ( '' !== $host ? ' (' . $host . ')' : '' ) . ', and will not until the site owner connects: approve an AI app, or turn on "Allow outside services" in WordPress → Animeoid AI. Nothing was sent.';
	}

	/**
	 * Run one request the owner started by hand before opting in (e.g. reading the invitation they opened on the
	 * workspace approval page). Only requests made inside $fn are allowed; nothing is remembered.
	 */
	public static function during( string $purpose, callable $fn ) {
		$prev = self::$during; self::$during = $purpose;
		try { return $fn(); } finally { self::$during = $prev; }
	}

	public static function gate( $pre, $args, $url ) {
		if ( false !== $pre || self::granted() || '' !== self::$during ) { return $pre; }
		$host = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
		$self = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		if ( '' === $host || $host === $self || in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true ) ) { return $pre; }
		if ( ! self::started_by_plugin() ) { return $pre; }
		return new WP_Error( 'animeoid_control_not_connected', self::message( $host ), array( 'status' => 409 ) );
	}

	/** True when the request comes from this plugin's code (not WordPress core or another plugin on its own). */
	private static function started_by_plugin(): bool {
		$dir = wp_normalize_path( ANIMEOID_CONTROL_DIR );
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 60 ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- used only to attribute the request to this plugin.
			$file = isset( $frame['file'] ) ? wp_normalize_path( (string) $frame['file'] ) : '';
			if ( '' !== $file && 0 === strpos( $file, $dir ) && false === strpos( $file, 'class-animeoid-control-consent.php' ) ) { return true; }
		}
		return false;
	}

	/** Small panel for the Animeoid AI screen. */
	public static function panel(): string {
		$on  = self::granted();
		$out = '<section class="animeoid-ui animeoid-consent"><h2>Outside services</h2>';
		$out .= $on
			? '<p><strong>On.</strong> Animeoid Control may contact the services listed in its readme when you or your AI ask (for example WordPress.org checksums, your AI provider, the Animeoid relay).</p>'
			: '<p><strong>Off.</strong> Animeoid Control contacts no outside service. It turns on when you approve an AI app or connect the relay, or here.</p>';
		$out .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . wp_nonce_field( 'animeoid_control_consent', '_wpnonce', true, false ) . '<input type="hidden" name="action" value="animeoid_control_consent"><input type="hidden" name="consent" value="' . ( $on ? 'off' : 'on' ) . '"><button class="button">' . ( $on ? 'Turn off outside services' : 'Allow outside services' ) . '</button></form></section>';
		return $out;
	}

	public static function admin_toggle(): void {
		if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Only an administrator can change this.', 403 ); }
		check_admin_referer( 'animeoid_control_consent' );
		if ( 'on' === sanitize_key( wp_unslash( $_POST['consent'] ?? '' ) ) ) { self::grant( 'owner_switch' ); } else { self::revoke(); }
		wp_safe_redirect( wp_get_referer() ?: admin_url( 'admin.php?page=animeoid-ai' ) );
		exit;
	}
}
