<?php
/**
 * Keeps the assistant from saving code that would run on the site.
 *
 * WordPress.org does not accept plugins that let users or AI tools insert
 * arbitrary PHP, JavaScript or CSS. Every write that reaches Animeoid Control
 * through an AI connection passes through this guard: script, PHP, inline
 * event handlers, javascript: links and <style> blocks are refused, and so
 * are fields whose names say they store code. This plugin has no code tools.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class Animeoid_Control_Code_Guard {


	/** True while an AI request is being carried out; the save-time checks below run only then. */
	public static bool $active = false;
	private static bool $hooked = false;

	private const CODE_VALUE = '/<\s*\?(php|=)|<\s*script\b|<\s*style\b|javascript\s*:|vbscript\s*:|<[^>]*\son[a-z]+\s*=/i';
	private const CODE_REGIONS = array(
		'/<\s*script\b.*?(?:<\s*\/\s*script\s*>|$)/is',
		'/<\s*style\b.*?(?:<\s*\/\s*style\s*>|$)/is',
		'/<\s*\?(?:php|=).*?(?:\?>|$)/is',
	);
	private const CODE_NAME  = '/(^|[^a-z])(snippets?|custom[-_]?(css|js|code|script)|code[-_]?snippets?|php|javascript|scripts?|file[-_]?manager|theme[-_]?editor|plugin[-_]?editor|wpcode|header[-_]?footer[-_]?code|insert[-_]?headers)([^a-z]|$)/i';
	/** Argument names that describe what to find or what was there before, not what will be saved. */
	private const SKIP_KEYS  = array( 'old_content', 'old_text', 'search', 'find', 'pattern' );

	/** Returns a refusal message, or '' when the arguments of a write tool contain no code. */
	public static function check_tool_args( string $tool, array $args ): string {
		$found = self::scan( $args, 0, '' );
		return '' === $found ? '' : 'Animeoid Control does not save code (PHP, JavaScript, CSS blocks or inline event handlers) through AI tools. Found in "' . $found . '". Nothing was saved. Code changes can only be made by you in WordPress.';
	}

	/** True when a REST route or Ability name says it stores or runs code. */
	public static function code_name( string $name ): bool {
		return (bool) preg_match( self::CODE_NAME, strtolower( rawurldecode( $name ) ) );
	}


	/** Run $fn with the save-time checks switched on . */
	public static function during( bool $on, callable $fn ) {
		$previous = self::$active; self::$active = $on || $previous;
		try { return $fn(); } finally { self::$active = $previous; }
	}

	/**
	 * Save-time checks: whatever path an AI request takes (tool, REST, Ability, builder adapter), the value
	 * WordPress is about to store may not add code that was not there before. Values are decoded first
	 * (JSON escapes, HTML entities, serialized arrays), so encoded scripts are caught too.
	 */
	public static function boot(): void {
		if ( self::$hooked ) { return; } self::$hooked = true;
		add_filter( 'wp_insert_post_data', static function ( $data, $postarr ) {
			if ( ! self::$active || 'revision' === ( $data['post_type'] ?? '' ) ) { return $data; } // revisions copy content that was already checked
			$old = ! empty( $postarr['ID'] ) ? get_post( (int) $postarr['ID'] ) : null;
			// In post fields, entity-encoded tags are visible text, not markup; block attributes still have their \uXXXX escapes decoded.
			$text = static fn( $v ) => str_ireplace( array( '&lt;', '&gt;', '&#60;', '&#62;', '&#x3c;', '&#x3e;' ), '\u{00B7}', (string) $v );
			// A new post may copy code that already exists on this site (for example a preview copy of a page); only code found nowhere else counts as new.
			foreach ( array( 'post_content', 'post_excerpt', 'post_title', 'post_content_filtered' ) as $f ) { $new = $text( wp_unslash( (string) ( $data[ $f ] ?? '' ) ) ); self::assert_no_new_code( $old ? $text( $old->$f ) : self::existing_code( $new ), $new, $f ); }
			return $data;
		}, 99, 2 );
		foreach ( array( 'post', 'user', 'term', 'comment' ) as $type ) {
			$check = static function ( $short, $id, $key, $value ) use ( $type ) {
				if ( self::$active ) { self::assert_no_new_code( get_metadata_raw( $type, (int) $id, (string) $key, true ), $value, (string) $key ); }
				return $short;
			};
			add_filter( "update_{$type}_metadata", $check, 99, 4 );
			add_filter( "add_{$type}_metadata", $check, 99, 4 );
		}
		add_filter( 'pre_update_option', static function ( $value, $option, $old ) { if ( self::$active ) { self::assert_no_new_code( $old, $value, (string) $option ); } return $value; }, 99, 3 );
		add_action( 'add_option', static function ( $option, $value ) { if ( self::$active ) { self::assert_no_new_code( '', $value, (string) $option ); } }, 99, 2 );
	}

	/** The code regions of $text that already exist verbatim in another post on this site. */
	private static function existing_code( string $text ): array {
		global $wpdb; $found = array();
		foreach ( self::regions( self::decode( $text ) ) as $region ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one bounded existence check per code region, only while an AI request saves a new post.
			if ( strlen( $region ) <= 20000 && $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type <> 'revision' AND post_content LIKE %s LIMIT 1", '%' . $wpdb->esc_like( $region ) . '%' ) ) ) { $found[] = $region; }
		}
		return array( '__animeoid_existing_regions' => $found );
	}

	/** Throws when $new contains a code token (or a code-named field) that $old did not have. */
	public static function assert_no_new_code( $old, $new, string $where ): void {
		// Animeoid's own records (snapshots, journal, approvals), transients and caches copy existing content; they never run it.
		if ( preg_match( '/^(animeoid|_?transient_|_site_transient_|_animeoid)|cache/i', $where ) ) { return; }
		$before = self::tokens( $old ); $added = array();
		foreach ( self::tokens( $new ) as $t ) { $i = array_search( $t, $before, true ); if ( false === $i ) { $added[] = $t; } else { unset( $before[ $i ] ); } }
		if ( $added ) {
			$message = 'Animeoid Control does not save code through AI requests (PHP, JavaScript, CSS blocks, inline event handlers or code fields), found in "' . $where . '". Nothing was saved.';
			throw class_exists( 'Animeoid_Control_Tool_Exception' ) ? new Animeoid_Control_Tool_Exception( 'code_not_allowed', $message, 422 ) : new RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- returned as a JSON tool error.
		}
	}

	/** Code tokens in a value: each script/PHP/handler/style/javascript: hit with its context, and each non-empty code-named field. */
	public static function tokens( $value ): array {
		$out = array(); self::collect( $value, 0, $out ); return $out;
	}

	private static function collect( $value, int $depth, array &$out ): void {
		if ( $depth > 64 ) { $out[] = 'too-deep'; return; }
		if ( is_object( $value ) ) { $out[] = 'object:' . get_class( $value ); return; }
		if ( is_array( $value ) && isset( $value['__animeoid_existing_regions'] ) && 1 === count( $value ) ) { foreach ( (array) $value['__animeoid_existing_regions'] as $region ) { $out[] = 'code:' . hash( 'sha256', (string) $region ); } return; }
		if ( is_array( $value ) ) {
			foreach ( $value as $k => $child ) {
				if ( is_string( $k ) && self::code_name( $k ) && ! is_bool( $child ) && ! is_int( $child ) && ! ( is_string( $child ) && ( '' === trim( $child ) || ctype_digit( $child ) ) ) && ! in_array( $child, array( null, array() ), true ) ) { $out[] = 'field:' . strtolower( $k ) . ':' . hash( 'sha256', (string) wp_json_encode( $child ) ); }
				self::collect( $child, $depth + 1, $out );
			}
			return;
		}
		if ( ! is_string( $value ) || '' === $value ) { return; }
		// Serialized data is inspected without creating objects: object payloads are refused outright.
		if ( is_serialized( $value ) ) {
			if ( preg_match( '/(^|[;{:])[OCE]:\d+:"/', $value ) ) { $out[] = 'serialized-object:' . hash( 'sha256', $value ); return; }
			$un = @unserialize( $value, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- inspection only; classes are never instantiated.
			if ( is_array( $un ) ) { self::collect( $un, $depth + 1, $out ); return; }
		}
		$text = self::decode( $value );
		if ( '{' === ( $text[0] ?? '' ) || '[' === ( $text[0] ?? '' ) ) { $json = json_decode( $value, true ); if ( is_array( $json ) ) { self::collect( $json, $depth + 1, $out ); return; } }
		// Each executable region counts as a whole, so any change inside it is a new region.
		foreach ( self::regions( $text ) as $region ) { $out[] = 'code:' . hash( 'sha256', $region ); }
	}

	/** Every executable region of a decoded text: full script, style and PHP blocks, every event-handler attribute of every tag, and every complete script URL. */
	private static function regions( string $text ): array {
		$out = array();
		foreach ( self::CODE_REGIONS as $re ) { if ( preg_match_all( $re, $text, $m ) ) { foreach ( $m[0] as $region ) { $out[] = $region; } } }
		// Attributes are read with WordPress's HTML tokenizer, which follows the HTML spec (quoted ">" and all), so every handler and URL is seen in full.
		if ( false !== strpos( $text, '<' ) && class_exists( 'WP_HTML_Tag_Processor' ) ) {
			$p = new WP_HTML_Tag_Processor( $text );
			while ( $p->next_tag() ) {
				foreach ( (array) $p->get_attribute_names_with_prefix( '' ) as $name ) {
					$v = $p->get_attribute( $name ); $v = is_string( $v ) ? $v : '';
					if ( 0 === strpos( $name, 'on' ) ) { $out[] = strtolower( (string) $p->get_tag() ) . ' ' . $name . '=' . $v; }
					elseif ( self::script_url( $v ) ) { $out[] = $name . '=' . $v; }
				}
			}
		}
		if ( self::script_url( $text ) ) { $out[] = $text; } // a whole value that is a script URL, e.g. a link field in builder data
		return $out;
	}

	/** True for javascript:, vbscript: and data:text/html URLs, ignoring the whitespace and control characters browsers ignore. */
	private static function script_url( string $v ): bool {
		$n = strtolower( (string) preg_replace( '/[\x00-\x20]+/', '', $v ) );
		return str_starts_with( $n, 'javascript:' ) || str_starts_with( $n, 'vbscript:' ) || str_starts_with( $n, 'data:text/html' );
	}

	/** Undo the encodings a value can be hidden behind: JSON \uXXXX escapes, escaped slashes, HTML entities, percent-encoding. */
	private static function decode( string $s ): string {
		for ( $i = 0; $i < 3; $i++ ) {
			$prev = $s;
			$s = preg_replace_callback( '/\\\\{1,2}u([0-9a-fA-F]{4})/', static fn( $m ) => html_entity_decode( '&#x' . $m[1] . ';', ENT_QUOTES | ENT_HTML5, 'UTF-8' ), $s );
			$s = str_replace( array( '\\/', '\\"' ), array( '/', '"' ), $s );
			$s = html_entity_decode( $s, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			if ( preg_match( '/%3c|%3e|%3a/i', $s ) ) { $s = rawurldecode( $s ); }
			if ( $s === $prev ) { break; }
		}
		return $s;
	}

	private static function scan( $value, int $depth, string $key ): string {
		if ( $depth > 30 ) { return '' === $key ? 'value' : $key; } // too deep to check: refuse
		if ( in_array( strtolower( $key ), self::SKIP_KEYS, true ) || str_starts_with( strtolower( $key ), 'old_' ) ) { return ''; }
		if ( is_array( $value ) ) {
			foreach ( $value as $k => $child ) {
				if ( is_string( $k ) && $depth > 0 && self::code_name( $k ) ) { return $k; }
				$hit = self::scan( $child, $depth + 1, is_string( $k ) ? $k : $key );
				if ( '' !== $hit ) { return $hit; }
			}
			return '';
		}
		if ( ! is_string( $value ) || '' === $value ) { return ''; }
		if ( in_array( strtolower( $key ), array( 'meta_key', 'key', 'field', 'field_name', 'option_name', 'setting' ), true ) && self::code_name( $value ) ) { return $key; }
		if ( preg_match( self::CODE_VALUE, self::decode( $value ) ) ) { return '' === $key ? 'value' : $key; }
		// Builder documents arrive as JSON strings; their keys count too.
		if ( ( '{' === $value[0] || '[' === $value[0] ) && strlen( $value ) < 4194304 ) {
			$decoded = json_decode( $value, true );
			if ( is_array( $decoded ) ) { return self::scan( $decoded, $depth + 1, $key ); }
		}
		return '';
	}
}
