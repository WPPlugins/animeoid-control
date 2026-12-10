<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Animeoid Control v1.0 capability layer.
 *
 * Provides purpose-built SEO, media, analytics, bulk-operation, recovery,
 * diagnostics and user-role tools without exposing a
 * generic shell, SQL runner, REST proxy, PHP evaluator, or Abilities runner.
 */
final class Animeoid_Control_V1_Controller {
	private const MAX_REPORT_ROWS      = 100;
	private const MAX_BULK_ITEMS       = 25;
	private const MAX_RENDERED_BYTES   = 2097152;
	private const MAX_UPDATE_BYTES     = 15728640;
	private const SNAPSHOT_SCHEMA      = 1;
	private const RANKING_HISTORY_OPTION = 'animeoid_control_ranking_history';
	private const MAX_RANKING_SNAPSHOTS = 52;
	private const POST_PREVIEW_TRANSIENT_PREFIX = 'animeoid_control_post_preview_';

	private Animeoid_Control_Auth $auth;
	private Animeoid_Control_Audit_Log $audit;
	private Animeoid_Control_REST_Controller $rest;
	private Animeoid_Control_Ops_Controller $ops;
	private ?Animeoid_Control_Theme_Workspace $theme;

	public function __construct(
		Animeoid_Control_Auth $auth,
		Animeoid_Control_Audit_Log $audit,
		Animeoid_Control_REST_Controller $rest,
		Animeoid_Control_Ops_Controller $ops,
		?Animeoid_Control_Theme_Workspace $theme = null
	) {
		$this->auth  = $auth;
		$this->audit = $audit;
		$this->rest  = $rest;
		$this->ops   = $ops;
		$this->theme = $theme;
		add_action( 'template_redirect', array( $this, 'render_post_visual_preview' ), 0 );
	}

	/** Create a short-lived, noindex visual preview suitable for browser screenshots. */
	public function create_post_visual_preview( WP_REST_Request $request ) {
		if ( ! filter_var( $request->get_param( 'confirm' ), FILTER_VALIDATE_BOOLEAN ) ) { return new WP_Error( 'animeoid_control_confirmation_required', 'Set confirm=true to expose a 10-minute visual preview URL.', array( 'status' => 409 ) ); }
		$post = $this->managed_post( absint( $request->get_param( 'post_id' ) ), false ); if ( is_wp_error( $post ) ) { return $post; }
		if ( ! current_user_can( 'edit_post', $post->ID ) ) { return new WP_Error( 'animeoid_control_permission_denied', 'Editing permission is required to preview this content.', array( 'status' => 403 ) ); }
		$token = bin2hex( random_bytes( 24 ) ); $fingerprint = $this->post_visual_fingerprint( $post );
		set_transient( self::POST_PREVIEW_TRANSIENT_PREFIX . hash( 'sha256', $token ), array( 'post_id' => (int) $post->ID, 'user_id' => get_current_user_id(), 'fingerprint' => $fingerprint ), 10 * MINUTE_IN_SECONDS );
		$url = add_query_arg( 'animeoid_post_preview', rawurlencode( $token ), home_url( '/' ) );
		$this->audit->record( 'create_post_visual_preview', $post->post_type, $post->ID, 'success', 'Short-lived noindex visual preview created.', array( 'expires_in' => 600 ), $this->request_id( $request ) );
		return rest_ensure_response( array( 'url' => $url, 'expires_in' => 600, 'post_id' => (int) $post->ID, 'fingerprint' => $fingerprint, 'instructions' => 'Open this URL in the cloud browser and capture a screenshot before it expires. It is a sanitized content-layout preview, not a pixel-perfect active-theme render.' ) );
	}

	public function render_post_visual_preview(): void {
		$token = isset( $_GET['animeoid_post_preview'] ) ? sanitize_text_field( wp_unslash( $_GET['animeoid_post_preview'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only preview link: the token itself is the credential and is checked with hash_equals; there is no form, so no nonce.
		if ( '' === $token ) { return; }
		if ( ! preg_match( '/^[a-f0-9]{48}$/', $token ) ) { status_header( 404 ); exit; }
		$preview = get_transient( self::POST_PREVIEW_TRANSIENT_PREFIX . hash( 'sha256', $token ) );
		$post = is_array( $preview ) ? get_post( absint( $preview['post_id'] ?? 0 ) ) : null;
		if ( ! $post || ! in_array( $post->post_type, array( 'post', 'page' ), true ) || ! user_can( absint( $preview['user_id'] ?? 0 ), 'edit_post', $post->ID ) || ! hash_equals( (string) ( $preview['fingerprint'] ?? '' ), $this->post_visual_fingerprint( $post ) ) ) { status_header( 404 ); nocache_headers(); exit; }
		if ( ! defined( 'DONOTCACHEPAGE' ) ) { define( 'DONOTCACHEPAGE', true ); } // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- standard constant that caching plugins (WP Super Cache, W3 Total Cache, LiteSpeed and others) read; the name is fixed by them.
		nocache_headers(); header( 'X-Robots-Tag: noindex, nofollow, noarchive', true ); header( 'Referrer-Policy: no-referrer', true ); header( "Content-Security-Policy: default-src 'none'; img-src https: data:; style-src 'self' https:; font-src https: data:;", true ); header( 'Content-Type: text/html; charset=' . get_bloginfo( 'charset' ), true );
		$title = get_the_title( $post ); $content = do_blocks( (string) $post->post_content ); $featured = get_the_post_thumbnail_url( $post, 'large' );
		echo '<!doctype html><html><head><meta charset="' . esc_attr( get_bloginfo( 'charset' ) ) . '"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . esc_html( $title ) . '</title>' ; if ( ! wp_style_is( 'animeoid-preview', 'registered' ) ) { wp_register_style( 'animeoid-preview', plugins_url( 'assets/preview.css', ANIMEOID_CONTROL_FILE ), array(), ANIMEOID_CONTROL_VERSION ); } wp_print_styles( 'animeoid-preview' ); echo '</head><body><div class="bar">Private Animeoid Control visual preview — expires shortly — noindex</div><article class="wrap"><h1>' . esc_html( $title ) . '</h1><div class="meta">' . esc_html( ucfirst( $post->post_type ) . ' · ' . ucfirst( $post->post_status ) ) . '</div>';
		if ( $featured ) { echo '<img src="' . esc_url( $featured ) . '" alt="">'; }
		echo wp_kses_post( $content ); echo '</article></body></html>'; exit;
	}

	/* --------------------------------------------------------------------- */
	/* Advanced Rank Math SEO                                                */
	/* --------------------------------------------------------------------- */

	public function get_advanced_seo( WP_REST_Request $request ) {
		$post = $this->managed_post( absint( $request->get_param( 'id' ) ), false );
		if ( is_wp_error( $post ) ) { return $post; }
		return rest_ensure_response( $this->seo_state( $post->ID ) );
	}

	public function update_advanced_seo( WP_REST_Request $request ) {
		$post = $this->managed_post( absint( $request->get_param( 'id' ) ), true );
		if ( is_wp_error( $post ) ) { return $post; }

		$expected = strtolower( trim( (string) $request->get_param( 'expected_seo_fingerprint' ) ) );
		$current  = $this->seo_fingerprint( $post->ID );
		if ( ! preg_match( '/^[a-f0-9]{64}$/', $expected ) ) {
			return new WP_Error( 'animeoid_control_invalid_seo_fingerprint', 'A valid expected_seo_fingerprint from get_advanced_seo is required.', array( 'status' => 428 ) );
		}
		if ( ! hash_equals( $current, $expected ) ) {
			return new WP_Error( 'animeoid_control_stale_seo', 'SEO metadata changed after it was read. Re-read it before writing.', array( 'status' => 409, 'current_seo_fingerprint' => $current ) );
		}

		$map = array(
			'seo_title'            => 'rank_math_title',
			'meta_description'     => 'rank_math_description',
			'focus_keyword'        => 'rank_math_focus_keyword',
			'canonical_url'        => 'rank_math_canonical_url',
			'facebook_title'       => 'rank_math_facebook_title',
			'facebook_description' => 'rank_math_facebook_description',
			'facebook_image'       => 'rank_math_facebook_image',
			'twitter_title'        => 'rank_math_twitter_title',
			'twitter_description'  => 'rank_math_twitter_description',
			'twitter_image'        => 'rank_math_twitter_image',
		);
		$changed = array(); $prepared = array();
		foreach ( $map as $param => $meta_key ) {
			if ( ! $request->has_param( $param ) ) { continue; }
			$value = (string) $request->get_param( $param );
			if ( str_ends_with( $param, '_image' ) || 'canonical_url' === $param ) {
				$value = '' === trim( $value ) ? '' : esc_url_raw( $value );
				if ( '' !== trim( (string) $request->get_param( $param ) ) && '' === $value ) {
					return new WP_Error( 'animeoid_control_invalid_seo_url', $param . ' must be a valid URL or empty.', array( 'status' => 400 ) );
				}
			} else {
				$value = sanitize_text_field( $value );
			}
			$prepared[ $meta_key ] = $value;
			$changed[] = $param;
		}

		if ( $request->has_param( 'robots' ) ) {
			$robots = $this->sanitize_robots( $request->get_param( 'robots' ) );
			if ( is_wp_error( $robots ) ) { return $robots; }
			$prepared['rank_math_robots'] = $robots;
			$changed[] = 'robots';
		}
		if ( $request->has_param( 'pillar_content' ) ) {
			$prepared['rank_math_pillar_content'] = filter_var( $request->get_param( 'pillar_content' ), FILTER_VALIDATE_BOOLEAN ) ? 'on' : '';
			$changed[] = 'pillar_content';
		}
		if ( empty( $changed ) ) {
			return new WP_Error( 'animeoid_control_no_changes', 'No supported advanced SEO fields were provided.', array( 'status' => 400 ) );
		}
		$meta_to_param = array_flip( $map ); $meta_to_param['rank_math_robots'] = 'robots'; $meta_to_param['rank_math_pillar_content'] = 'pillar_content'; $effective = array(); $effective_changed = array();
		foreach ( $prepared as $meta_key => $value ) {
			$current_value = get_post_meta( $post->ID, $meta_key, true ); if ( 'rank_math_robots' === $meta_key && '' === $current_value ) { $current_value = array(); }
			if ( wp_json_encode( $current_value ) === wp_json_encode( $value ) ) { continue; }
			$effective[ $meta_key ] = $value; $effective_changed[] = $meta_to_param[ $meta_key ];
		}
		if ( empty( $effective ) ) { $state = $this->seo_state( $post->ID ); $state['unchanged'] = true; return rest_ensure_response( $state ); }
		$prepared = $effective; $changed = $effective_changed;
		$undo_before = array();
		foreach ( $prepared as $meta_key => $value ) { $undo_before[ $meta_key ] = metadata_exists( 'post', $post->ID, $meta_key ) ? get_post_meta( $post->ID, $meta_key, true ) : null; }
		foreach ( $prepared as $meta_key => $value ) { update_post_meta( $post->ID, $meta_key, $value ); }
		$undo_after = array(); foreach ( array_keys( $undo_before ) as $meta_key ) { $undo_after[ $meta_key ] = get_post_meta( $post->ID, $meta_key, true ); }
		Animeoid_Control_Undo::commit( 'post_meta', 'update_advanced_seo', $post->post_type, $post->ID, $undo_before, $undo_after, array( 'fields' => $changed ) );

		$this->audit->record( 'update_advanced_seo', $post->post_type, $post->ID, 'success', 'Advanced Rank Math metadata updated.', array( 'fields' => $changed ), $this->request_id( $request ) );
		return rest_ensure_response( $this->seo_state( $post->ID ) );
	}

	public function audit_post_seo( WP_REST_Request $request ) {
		$post = $this->managed_post( absint( $request->get_param( 'id' ) ), false );
		if ( is_wp_error( $post ) ) { return $post; }
		return rest_ensure_response( $this->seo_audit_for_post( $post ) );
	}

	public function audit_site_seo( WP_REST_Request $request ) {
		$type = sanitize_key( (string) ( $request->get_param( 'type' ) ?: 'any' ) );
		if ( ! in_array( $type, array( 'any', 'post', 'page' ), true ) ) {
			return new WP_Error( 'animeoid_control_invalid_type', 'type must be any, post, or page.', array( 'status' => 400 ) );
		}
		$page = max( 1, absint( $request->get_param( 'page' ) ?: 1 ) );
		$per_page = max( 1, min( 50, absint( $request->get_param( 'per_page' ) ?: 20 ) ) );
		$q = new WP_Query(
			array(
				'post_type'      => 'any' === $type ? array( 'post', 'page' ) : $type,
				'post_status'    => 'publish',
				'posts_per_page' => $per_page,
				'paged'          => $page,
				'orderby'        => 'modified',
				'order'          => 'DESC',
			)
		);
		$items = array();
		$summary = array( 'critical' => 0, 'warning' => 0, 'good' => 0 );
		foreach ( $q->posts as $post ) {
			if ( ! current_user_can( 'read_post', $post->ID ) ) { continue; }
			$audit = $this->seo_audit_for_post( $post );
			$items[] = $audit;
			foreach ( $audit['issues'] as $issue ) {
				$severity = $issue['severity'];
				if ( isset( $summary[ $severity ] ) ) { $summary[ $severity ]++; }
			}
			if ( empty( $audit['issues'] ) ) { $summary['good']++; }
		}
		return rest_ensure_response( array( 'items' => $items, 'summary' => $summary, 'page' => $page, 'per_page' => $per_page, 'total' => (int) $q->found_posts, 'total_pages' => (int) $q->max_num_pages ) );
	}

	public function audit_rendered_page( WP_REST_Request $request ) {
		$url = esc_url_raw( (string) $request->get_param( 'url' ) );
		$post_id = absint( $request->get_param( 'post_id' ) );
		if ( ! $url && $post_id ) {
			$post = $this->managed_post( $post_id, false );
			if ( is_wp_error( $post ) ) { return $post; }
			$url = get_permalink( $post );
		}
		if ( ! $this->is_same_site_url( $url ) ) {
			return new WP_Error( 'animeoid_control_same_site_only', 'Rendered-page auditing is restricted to this WordPress site.', array( 'status' => 400 ) );
		}
		$started = microtime( true );
		$response = wp_safe_remote_get( $url, array( 'timeout' => 15, 'redirection' => 3, 'limit_response_size' => self::MAX_RENDERED_BYTES ) );
		if ( is_wp_error( $response ) ) { return $response; }
		$html = (string) wp_remote_retrieve_body( $response );
		$status = (int) wp_remote_retrieve_response_code( $response );
		$result = array(
			'url' => $url,
			'http_status' => $status,
			'duration_ms' => (int) round( ( microtime( true ) - $started ) * 1000 ),
			'bytes' => strlen( $html ),
			'title' => '',
			'meta_description' => '',
			'canonical' => '',
			'robots' => '',
			'h1_count' => 0,
			'open_graph' => array(),
			'twitter' => array(),
		);
		if ( class_exists( 'DOMDocument' ) && '' !== $html ) {
			$previous = libxml_use_internal_errors( true );
			$dom = new DOMDocument();
			$dom->loadHTML( $html, LIBXML_NOWARNING | LIBXML_NOERROR | LIBXML_NONET );
			libxml_clear_errors(); libxml_use_internal_errors( $previous );
			$titles = $dom->getElementsByTagName( 'title' );
			if ( $titles->length ) { $result['title'] = trim( (string) $titles->item( 0 )->textContent ); }
			$result['h1_count'] = $dom->getElementsByTagName( 'h1' )->length;
			foreach ( $dom->getElementsByTagName( 'meta' ) as $meta ) {
				$name = strtolower( trim( (string) $meta->getAttribute( 'name' ) ) );
				$property = strtolower( trim( (string) $meta->getAttribute( 'property' ) ) );
				$content = trim( (string) $meta->getAttribute( 'content' ) );
				if ( 'description' === $name ) { $result['meta_description'] = $content; }
				if ( 'robots' === $name ) { $result['robots'] = $content; }
				if ( str_starts_with( $property, 'og:' ) ) { $result['open_graph'][ $property ] = $content; }
				if ( str_starts_with( $name, 'twitter:' ) ) { $result['twitter'][ $name ] = $content; }
			}
			foreach ( $dom->getElementsByTagName( 'link' ) as $link ) {
				if ( 'canonical' === strtolower( trim( (string) $link->getAttribute( 'rel' ) ) ) ) { $result['canonical'] = esc_url_raw( (string) $link->getAttribute( 'href' ) ); break; }
			}
		}
		$result['issues'] = array();
		if ( $status < 200 || $status >= 400 ) { $result['issues'][] = array( 'severity' => 'critical', 'code' => 'http_status', 'message' => 'The page did not return a successful HTTP status.' ); }
		if ( '' === $result['title'] ) { $result['issues'][] = array( 'severity' => 'critical', 'code' => 'missing_title', 'message' => 'Rendered HTML has no title element.' ); }
		if ( '' === $result['meta_description'] ) { $result['issues'][] = array( 'severity' => 'warning', 'code' => 'missing_description', 'message' => 'Rendered HTML has no meta description.' ); }
		if ( 1 !== $result['h1_count'] ) { $result['issues'][] = array( 'severity' => 'warning', 'code' => 'h1_count', 'message' => 'The rendered page should normally have one primary H1.' ); }
		if ( '' === $result['canonical'] ) { $result['issues'][] = array( 'severity' => 'warning', 'code' => 'missing_canonical', 'message' => 'Rendered HTML has no canonical link.' ); }
		return rest_ensure_response( $result );
	}

	public function inspect_sitemap( WP_REST_Request $request ) {
		$url = esc_url_raw( (string) ( $request->get_param( 'url' ) ?: home_url( '/sitemap_index.xml' ) ) );
		if ( ! $this->is_same_site_url( $url ) ) { return new WP_Error( 'animeoid_control_same_site_only', 'Sitemap inspection is restricted to this WordPress site.', array( 'status' => 400 ) ); }
		$response = wp_safe_remote_get( $url, array( 'timeout' => 15, 'redirection' => 3, 'limit_response_size' => self::MAX_RENDERED_BYTES ) );
		if ( is_wp_error( $response ) ) { return $response; }
		$body = (string) wp_remote_retrieve_body( $response );
		$locations = array();
		if ( preg_match_all( '#<loc>\s*(.*?)\s*</loc>#i', $body, $matches ) ) {
			foreach ( array_slice( $matches[1], 0, 200 ) as $loc ) { $locations[] = esc_url_raw( html_entity_decode( $loc, ENT_QUOTES | ENT_XML1, 'UTF-8' ) ); }
		}
		return rest_ensure_response( array( 'url' => $url, 'http_status' => (int) wp_remote_retrieve_response_code( $response ), 'content_type' => (string) wp_remote_retrieve_header( $response, 'content-type' ), 'location_count_in_response' => count( $locations ), 'locations' => $locations, 'truncated' => count( $locations ) >= 200 ) );
	}

	/* --------------------------------------------------------------------- */
	/* Media                                                                 */
	/* --------------------------------------------------------------------- */

	public function get_media( WP_REST_Request $request ) {
		$id = absint( $request->get_param( 'id' ) );
		$post = get_post( $id );
		if ( ! $post || 'attachment' !== $post->post_type || ! current_user_can( 'read_post', $id ) ) { return new WP_Error( 'animeoid_control_media_not_found', 'Media item not found.', array( 'status' => 404 ) ); }
		return rest_ensure_response( $this->media_state( $id ) );
	}

	public function audit_media( WP_REST_Request $request ) {
		$page = max( 1, absint( $request->get_param( 'page' ) ?: 1 ) );
		$per_page = max( 1, min( 50, absint( $request->get_param( 'per_page' ) ?: 25 ) ) );
		$kind = sanitize_key( (string) ( $request->get_param( 'media_type' ) ?: 'image' ) );
		$mime = $this->mime_query_for_kind( $kind );
		if ( is_wp_error( $mime ) ) { return $mime; }
		$q = new WP_Query( array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => $mime, 'posts_per_page' => $per_page, 'paged' => $page, 'orderby' => 'date', 'order' => 'DESC' ) );
		$items = array(); $hashes = array();
		foreach ( $q->posts as $attachment ) {
			$state = $this->media_state( $attachment->ID );
			$issues = array();
			if ( str_starts_with( $state['mime_type'], 'image/' ) && '' === trim( $state['alt_text'] ) ) { $issues[] = 'missing_alt_text'; }
			if ( '' === trim( $state['title'] ) ) { $issues[] = 'missing_title'; }
			if ( 0 === $state['parent_id'] ) { $issues[] = 'unattached'; }
			if ( $state['file_size'] > 2097152 ) { $issues[] = 'file_over_2mb'; }
			if ( str_starts_with( $state['mime_type'], 'image/' ) && $state['width'] && $state['height'] && ( $state['width'] < 300 || $state['height'] < 200 ) ) { $issues[] = 'small_dimensions'; }
			$state['issues'] = $issues;
			if ( filter_var( $request->get_param( 'include_duplicate_hashes' ), FILTER_VALIDATE_BOOLEAN ) && $state['local_sha256'] ) { $hashes[ $state['local_sha256'] ][] = $state['id']; }
			$items[] = $state;
		}
		$duplicates = array(); foreach ( $hashes as $hash => $ids ) { if ( count( $ids ) > 1 ) { $duplicates[] = array( 'sha256' => $hash, 'ids' => $ids ); } }
		return rest_ensure_response( array( 'items' => $items, 'duplicates' => $duplicates, 'page' => $page, 'per_page' => $per_page, 'total' => (int) $q->found_posts, 'total_pages' => (int) $q->max_num_pages ) );
	}

	public function update_media_safe( WP_REST_Request $request ) {
		$id = absint( $request->get_param( 'id' ) );
		$post = get_post( $id );
		if ( ! $post || 'attachment' !== $post->post_type ) { return new WP_Error( 'animeoid_control_media_not_found', 'Media item not found.', array( 'status' => 404 ) ); }
		if ( ! current_user_can( 'edit_post', $id ) ) { return new WP_Error( 'animeoid_control_forbidden', 'You cannot edit this media item.', array( 'status' => 403 ) ); }
		$check = $this->check_media_fingerprint( $request, $id ); if ( is_wp_error( $check ) ) { return $check; }
		$undo_before = Animeoid_Control_Undo::media_state( $post );
		$update = array( 'ID' => $id ); $changed = array();
		foreach ( array( 'title' => 'post_title', 'caption' => 'post_excerpt', 'description' => 'post_content' ) as $param => $field ) {
			if ( $request->has_param( $param ) ) { $update[ $field ] = 'description' === $param ? wp_kses_post( (string) $request->get_param( $param ) ) : sanitize_text_field( (string) $request->get_param( $param ) ); $changed[] = $param; }
		}
		if ( count( $update ) > 1 ) { $result = wp_update_post( $update, true ); if ( is_wp_error( $result ) ) { return $result; } }
		if ( $request->has_param( 'alt_text' ) ) { update_post_meta( $id, '_wp_attachment_image_alt', sanitize_text_field( (string) $request->get_param( 'alt_text' ) ) ); $changed[] = 'alt_text'; }
		if ( empty( $changed ) ) { return new WP_Error( 'animeoid_control_no_changes', 'No supported media fields were provided.', array( 'status' => 400 ) ); }
		$updated_media = get_post( $id ); if ( $updated_media ) { Animeoid_Control_Undo::commit( 'media', 'update_media_safe', 'attachment', $id, $undo_before, Animeoid_Control_Undo::media_state( $updated_media ), array( 'fields' => $changed ) ); }
		$this->audit->record( 'update_media_safe', 'attachment', $id, 'success', 'Media metadata updated with stale-state protection.', array( 'fields' => $changed ), $this->request_id( $request ) );
		return rest_ensure_response( $this->media_state( $id ) );
	}

	public function delete_media( WP_REST_Request $request ) {
		$id = absint( $request->get_param( 'id' ) );
		$post = get_post( $id );
		if ( ! $post || 'attachment' !== $post->post_type ) { return new WP_Error( 'animeoid_control_media_not_found', 'Media item not found.', array( 'status' => 404 ) ); }
		if ( ! current_user_can( 'delete_post', $id ) ) { return new WP_Error( 'animeoid_control_forbidden', 'You cannot delete this media item.', array( 'status' => 403 ) ); }
		if ( ! filter_var( $request->get_param( 'confirm' ), FILTER_VALIDATE_BOOLEAN ) ) { return new WP_Error( 'animeoid_control_confirmation_required', 'Set confirm=true after reviewing this media item.', array( 'status' => 409 ) ); }
		$check = $this->check_media_fingerprint( $request, $id ); if ( is_wp_error( $check ) ) { return $check; }
		$permanent = filter_var( $request->get_param( 'permanent' ), FILTER_VALIDATE_BOOLEAN );
		if ( $permanent ) {
			$approval = Animeoid_Control_Security::require_approval( 'delete_media_permanent', $request->get_params() ); if ( is_wp_error( $approval ) ) { return $approval; }
			$result = wp_delete_attachment( $id, true );
		} else {
			if ( ! defined( 'MEDIA_TRASH' ) || ! MEDIA_TRASH || ! EMPTY_TRASH_DAYS ) {
				if ( 'private' === $post->post_status && metadata_exists( 'post', $id, '_animeoid_quarantine_status' ) ) { return rest_ensure_response( array( 'id' => $id, 'quarantined' => true, 'permanent' => false ) ); }
				$undo_before = array( 'status' => $post->post_status, 'quarantine_status' => null );
				update_post_meta( $id, '_animeoid_quarantine_status', $post->post_status );
				$result = wp_update_post( array( 'ID' => $id, 'post_status' => 'private' ), true );
				if ( is_wp_error( $result ) || 'private' !== get_post( $id )->post_status ) { return new WP_Error( 'animeoid_control_quarantine_failed', 'Media quarantine did not verify. File bytes were retained.', array( 'status' => 503 ) ); }
				Animeoid_Control_Undo::commit( 'media_quarantine', 'quarantine_media', 'attachment', $id, $undo_before, array( 'status' => 'private', 'quarantine_status' => $post->post_status ) );
				$this->audit->record( 'quarantine_media', 'attachment', $id, 'success', 'Media retained in quarantine; file bytes were not deleted.', array(), $this->request_id( $request ) );
				return rest_ensure_response( array( 'id' => $id, 'quarantined' => true, 'permanent' => false, 'restore_tool' => 'restore_quarantined_media' ) );
			}
			$result = wp_trash_post( $id );
		}
		if ( ! $result ) { return new WP_Error( 'animeoid_control_media_delete_failed', 'WordPress could not delete this media item.', array( 'status' => 500 ) ); }
		$this->audit->record( 'delete_media', 'attachment', $id, 'success', $permanent ? 'Media permanently deleted after owner approval.' : 'Media moved to trash.', array( 'permanent' => $permanent ), $this->request_id( $request ) );
		return rest_ensure_response( array( 'id' => $id, 'deleted' => true, 'permanent' => $permanent ) );
	}

	public function restore_quarantined_media( WP_REST_Request $request ) {
		$id = absint( $request->get_param( 'id' ) ); $post = get_post( $id );
		if ( ! $post || 'attachment' !== $post->post_type || ! current_user_can( 'edit_post', $id ) ) { return new WP_Error( 'animeoid_control_forbidden', 'Media item is unavailable.', array( 'status' => 403 ) ); }
		if ( ! filter_var( $request->get_param( 'confirm' ), FILTER_VALIDATE_BOOLEAN ) ) { return new WP_Error( 'animeoid_control_confirmation_required', 'Confirm media restoration.', array( 'status' => 409 ) ); }
		$check = $this->check_media_fingerprint( $request, $id ); if ( is_wp_error( $check ) ) { return $check; }
		if ( 'private' !== $post->post_status || ! metadata_exists( 'post', $id, '_animeoid_quarantine_status' ) ) { return new WP_Error( 'animeoid_control_not_quarantined', 'This media item is not in quarantine.', array( 'status' => 409 ) ); }
		$status = get_post_meta( $id, '_animeoid_quarantine_status', true );
		$undo_before = array( 'status' => 'private', 'quarantine_status' => $status );
		if ( ! in_array( $status, array( 'inherit', 'private', 'publish' ), true ) ) { $status = 'inherit'; }
		$result = wp_update_post( array( 'ID' => $id, 'post_status' => $status ), true ); if ( is_wp_error( $result ) ) { return $result; }
		delete_post_meta( $id, '_animeoid_quarantine_status' );
		Animeoid_Control_Undo::commit( 'media_quarantine', 'restore_quarantined_media', 'attachment', $id, $undo_before, array( 'status' => $status, 'quarantine_status' => null ) );
		$this->audit->record( 'restore_quarantined_media', 'attachment', $id, 'success', 'Quarantined media restored without recreating or duplicating files.', array(), $this->request_id( $request ) );
		return rest_ensure_response( array( 'id' => $id, 'restored' => true, 'status' => $status ) );
	}

	/* --------------------------------------------------------------------- */
	/* Google Site Kit / Search Console / GA4                               */
	/* --------------------------------------------------------------------- */

	public function site_kit_status() {
		if ( ! $this->site_kit_available() ) { return new WP_Error( 'animeoid_control_site_kit_unavailable', 'Google Site Kit is not active.', array( 'status' => 404 ) ); }
		$modules = $this->site_kit_get( '/google-site-kit/v1/core/modules/data/list' );
		$connection = $this->site_kit_get( '/google-site-kit/v1/core/site/data/connection' );
		$authentication = $this->site_kit_runtime_auth_state();
		$search = $this->site_kit_get( '/google-site-kit/v1/modules/search-console/data/settings' );
		$analytics = $this->site_kit_get( '/google-site-kit/v1/modules/analytics-4/data/settings' );
		$connected = is_array( $connection ) && ! empty( $connection['connected'] ) && ! empty( $connection['setupCompleted'] );
		$granted_scopes = is_array( $authentication ) && is_array( $authentication['grantedScopes'] ?? null ) ? $authentication['grantedScopes'] : array();
		$authenticated = is_array( $authentication ) && ! empty( $authentication['authenticated'] );
		$unsatisfied = is_array( $authentication ) && is_array( $authentication['unsatisfiedScopes'] ?? null ) ? $authentication['unsatisfiedScopes'] : array();
		$reauthorization_required = $connected && ( ! $authenticated || ! empty( $unsatisfied ) );
		return rest_ensure_response( array(
			'connection' => $connection,
			'authentication' => $authentication,
			'modules' => $modules,
			'search_console' => $search,
			'analytics_4' => $analytics,
			'integration_readiness' => array(
				'connected' => $connected,
				'authenticated' => $authenticated,
				'granted_scope_count' => count( $granted_scopes ),
				'reauthorization_required' => $reauthorization_required,
				'action' => $reauthorization_required ? 'Open Google Site Kit in WordPress and reconnect/reauthorize the owner account so every requested Google scope is granted.' : '',
				'admin_url' => admin_url( 'admin.php?page=googlesitekit-dashboard' ),
				'late_bound_owner_runtime' => true,
			),
		) );
	}

	public function search_console_report( WP_REST_Request $request ) {
		$date = $this->validated_date_range( $request, 93 ); if ( is_wp_error( $date ) ) { return $date; }
		$dimension = sanitize_key( (string) ( $request->get_param( 'dimension' ) ?: 'query' ) );
		if ( ! in_array( $dimension, array( 'query', 'page', 'country', 'device', 'date' ), true ) ) { return new WP_Error( 'animeoid_control_invalid_dimension', 'Unsupported Search Console dimension.', array( 'status' => 400 ) ); }
		$params = array( 'startDate' => $date['start'], 'endDate' => $date['end'], 'dimensions' => array( $dimension ), 'limit' => max( 1, min( self::MAX_REPORT_ROWS, absint( $request->get_param( 'limit' ) ?: 25 ) ) ) );
		if ( $request->get_param( 'url' ) ) {
			$url = esc_url_raw( (string) $request->get_param( 'url' ) ); if ( ! $this->is_same_site_url( $url ) ) { return new WP_Error( 'animeoid_control_same_site_only', 'Search Console URL filters are restricted to this site.', array( 'status' => 400 ) ); }
			$params['url'] = $url;
		}
		$result = $this->site_kit_module_get( 'search-console', 'searchanalytics', $params );
		if ( is_wp_error( $result ) ) { return $result; }
		return rest_ensure_response( array( 'source' => 'google-site-kit/search-console', 'start_date' => $date['start'], 'end_date' => $date['end'], 'dimension' => $dimension, 'rows' => is_array( $result ) ? array_slice( $result, 0, self::MAX_REPORT_ROWS ) : $result ) );
	}

	/** Store a bounded daily Search Console snapshot without credentials. */
	public function capture_search_console_snapshot( WP_REST_Request $request ) {
		$requested_limit = max( 1, min( 25, absint( $request->get_param( 'limit' ) ?: 25 ) ) );
		$request->set_param( 'limit', $requested_limit );
		$response = $this->search_console_report( $request );
		if ( is_wp_error( $response ) ) { return $response; }
		$data = $response instanceof WP_REST_Response || $response instanceof WP_HTTP_Response ? $response->get_data() : $response;
		if ( ! is_array( $data ) ) { return new WP_Error( 'animeoid_control_search_console_invalid', 'Search Console returned an unexpected response.', array( 'status' => 502 ) ); }

		$key_data = array(
			'date' => gmdate( 'Y-m-d' ),
			'start_date' => (string) ( $data['start_date'] ?? '' ),
			'end_date' => (string) ( $data['end_date'] ?? '' ),
			'dimension' => (string) ( $data['dimension'] ?? '' ),
			'url' => esc_url_raw( (string) $request->get_param( 'url' ) ),
		);
		$id = 'rank-' . str_replace( '-', '', $key_data['date'] ) . '-' . substr( hash( 'sha256', wp_json_encode( $key_data ) ), 0, 12 );
		$snapshot = array(
			'id' => $id,
			'captured_at' => gmdate( DATE_ATOM ),
			'start_date' => $key_data['start_date'],
			'end_date' => $key_data['end_date'],
			'dimension' => $key_data['dimension'],
			'url' => $key_data['url'],
			'rows' => is_array( $data['rows'] ?? null ) ? array_slice( $data['rows'], 0, 25 ) : array(),
		);
		$snapshot['checksum'] = hash( 'sha256', wp_json_encode( $snapshot['rows'] ) );

		$history = get_option( self::RANKING_HISTORY_OPTION, array() );
		$history = is_array( $history ) ? $history : array();
		$unchanged = isset( $history[ $id ]['checksum'] ) && hash_equals( (string) $history[ $id ]['checksum'], $snapshot['checksum'] );
		$history[ $id ] = $snapshot;
		uasort( $history, static fn( $a, $b ) => strcmp( (string) ( $b['captured_at'] ?? '' ), (string) ( $a['captured_at'] ?? '' ) ) );
		$history = array_slice( $history, 0, self::MAX_RANKING_SNAPSHOTS, true );
		update_option( self::RANKING_HISTORY_OPTION, $history, false );
		$this->audit->record( 'capture_search_console_snapshot', 'ranking_history', 0, $unchanged ? 'unchanged' : 'success', 'Bounded Search Console ranking snapshot stored.', array( 'snapshot_id' => $id, 'row_count' => count( $snapshot['rows'] ) ), $this->request_id( $request ) );
		$snapshot['unchanged'] = $unchanged;
		$snapshot['stored_snapshots'] = count( $history );
		return rest_ensure_response( $snapshot );
	}

	/** Read saved Search Console snapshots. Rows are opt-in to keep responses small. */
	public function get_ranking_history( WP_REST_Request $request ) {
		$limit = max( 1, min( self::MAX_RANKING_SNAPSHOTS, absint( $request->get_param( 'limit' ) ?: 12 ) ) );
		$dimension = sanitize_key( (string) $request->get_param( 'dimension' ) );
		if ( '' !== $dimension && ! in_array( $dimension, array( 'query', 'page', 'country', 'device', 'date' ), true ) ) { return new WP_Error( 'animeoid_control_invalid_dimension', 'Unsupported Search Console dimension.', array( 'status' => 400 ) ); }
		$url = esc_url_raw( (string) $request->get_param( 'url' ) );
		if ( '' !== $url && ! $this->is_same_site_url( $url ) ) { return new WP_Error( 'animeoid_control_same_site_only', 'Ranking history URL filters are restricted to this site.', array( 'status' => 400 ) ); }
		$include_rows = filter_var( $request->get_param( 'include_rows' ), FILTER_VALIDATE_BOOLEAN );
		$history = get_option( self::RANKING_HISTORY_OPTION, array() );
		$items = array();
		foreach ( is_array( $history ) ? $history : array() as $snapshot ) {
			if ( ! is_array( $snapshot ) ) { continue; }
			if ( '' !== $dimension && $dimension !== (string) ( $snapshot['dimension'] ?? '' ) ) { continue; }
			if ( '' !== $url && untrailingslashit( $url ) !== untrailingslashit( (string) ( $snapshot['url'] ?? '' ) ) ) { continue; }
			$item = $snapshot;
			$item['row_count'] = count( (array) ( $snapshot['rows'] ?? array() ) );
			if ( ! $include_rows ) { unset( $item['rows'] ); }
			$items[] = $item;
			if ( count( $items ) >= $limit ) { break; }
		}
		return rest_ensure_response( array( 'items' => $items, 'limit' => $limit, 'retention' => self::MAX_RANKING_SNAPSHOTS, 'includes_rows' => $include_rows ) );
	}

	/** Return a bounded editorial calendar plus optionally stale unpublished work. */
	public function editorial_calendar( WP_REST_Request $request ) {
		$date = $this->validated_date_range( $request, 366 ); if ( is_wp_error( $date ) ) { return $date; }
		$limit = max( 1, min( 100, absint( $request->get_param( 'limit' ) ?: 50 ) ) );
		$type = sanitize_key( (string) ( $request->get_param( 'post_type' ) ?: 'any' ) );
		if ( ! in_array( $type, array( 'post', 'page', 'any' ), true ) ) { return new WP_Error( 'animeoid_control_invalid_post_type', 'post_type must be post, page, or any.', array( 'status' => 400 ) ); }
		$statuses = $this->string_list( $request->get_param( 'statuses' ), 5 );
		$allowed_statuses = array( 'future', 'draft', 'pending', 'private', 'publish' );
		if ( empty( $statuses ) ) { $statuses = $allowed_statuses; }
		foreach ( $statuses as $status ) { if ( ! in_array( $status, $allowed_statuses, true ) ) { return new WP_Error( 'animeoid_control_invalid_status', 'Unsupported editorial status: ' . $status, array( 'status' => 400 ) ); } }
		$query = new WP_Query( array(
			'post_type' => 'any' === $type ? array( 'post', 'page' ) : $type,
			'post_status' => $statuses,
			'posts_per_page' => $limit,
			'orderby' => 'date',
			'order' => 'ASC',
			'date_query' => array( array( 'after' => $date['start'] . ' 00:00:00', 'before' => $date['end'] . ' 23:59:59', 'inclusive' => true ) ),
		) );
		$items = array();
		foreach ( $query->posts as $post ) { if ( current_user_can( 'read_post', $post->ID ) ) { $items[] = $this->editorial_item( $post, false ); } }

		$stale = array();
		if ( filter_var( $request->get_param( 'include_stale' ), FILTER_VALIDATE_BOOLEAN ) ) {
			$stale_days = max( 7, min( 365, absint( $request->get_param( 'stale_days' ) ?: 30 ) ) );
			$stale_query = new WP_Query( array( 'post_type' => 'any' === $type ? array( 'post', 'page' ) : $type, 'post_status' => array( 'draft', 'pending' ), 'posts_per_page' => min( 50, $limit ), 'orderby' => 'modified', 'order' => 'ASC', 'date_query' => array( array( 'column' => 'post_modified_gmt', 'before' => gmdate( 'Y-m-d H:i:s', time() - $stale_days * DAY_IN_SECONDS ), 'inclusive' => true ) ) ) );
			foreach ( $stale_query->posts as $post ) { if ( current_user_can( 'read_post', $post->ID ) ) { $stale[] = $this->editorial_item( $post, true ); } }
		}
		return rest_ensure_response( array( 'start_date' => $date['start'], 'end_date' => $date['end'], 'items' => $items, 'stale' => $stale, 'total' => (int) $query->found_posts, 'bounded' => (int) $query->found_posts > $limit ) );
	}

	public function ga4_report( WP_REST_Request $request ) {
		$date = $this->validated_date_range( $request, 93 ); if ( is_wp_error( $date ) ) { return $date; }
		$metric_allowed = array( 'totalUsers', 'activeUsers', 'newUsers', 'sessions', 'screenPageViews', 'eventCount', 'engagementRate', 'averageSessionDuration' );
		$dimension_allowed = array( 'date', 'pagePath', 'pageTitle', 'sessionDefaultChannelGroup', 'country', 'deviceCategory' );
		$metrics = $this->string_list( $request->get_param( 'metrics' ), 4 );
		$dimensions = $this->string_list( $request->get_param( 'dimensions' ), 2 );
		if ( empty( $metrics ) ) { $metrics = array( 'totalUsers', 'sessions', 'screenPageViews' ); }
		foreach ( $metrics as $metric ) { if ( ! in_array( $metric, $metric_allowed, true ) ) { return new WP_Error( 'animeoid_control_invalid_metric', 'Unsupported GA4 metric: ' . $metric, array( 'status' => 400 ) ); } }
		foreach ( $dimensions as $dimension ) { if ( ! in_array( $dimension, $dimension_allowed, true ) ) { return new WP_Error( 'animeoid_control_invalid_dimension', 'Unsupported GA4 dimension: ' . $dimension, array( 'status' => 400 ) ); } }
		$params = array( 'startDate' => $date['start'], 'endDate' => $date['end'], 'metrics' => array_map( static fn( $name ) => array( 'name' => $name ), $metrics ), 'dimensions' => array_map( static fn( $name ) => array( 'name' => $name ), $dimensions ), 'limit' => max( 1, min( self::MAX_REPORT_ROWS, absint( $request->get_param( 'limit' ) ?: 25 ) ) ) );
		$result = $this->site_kit_module_get( 'analytics-4', 'report', $params );
		if ( is_wp_error( $result ) ) { return $result; }
		return rest_ensure_response( array( 'source' => 'google-site-kit/analytics-4', 'start_date' => $date['start'], 'end_date' => $date['end'], 'metrics' => $metrics, 'dimensions' => $dimensions, 'report' => $this->bounded_value( $result, self::MAX_REPORT_ROWS ) ) );
	}

	public function pagespeed_report( WP_REST_Request $request ) {
		$url = esc_url_raw( (string) ( $request->get_param( 'url' ) ?: home_url( '/' ) ) );
		if ( ! $this->is_same_site_url( $url ) ) { return new WP_Error( 'animeoid_control_same_site_only', 'PageSpeed auditing is restricted to this site.', array( 'status' => 400 ) ); }
		$strategy = sanitize_key( (string) ( $request->get_param( 'strategy' ) ?: 'mobile' ) );
		if ( ! in_array( $strategy, array( 'mobile', 'desktop' ), true ) ) { return new WP_Error( 'animeoid_control_invalid_strategy', 'strategy must be mobile or desktop.', array( 'status' => 400 ) ); }
		$result = $this->site_kit_module_get( 'pagespeed-insights', 'pagespeed', array( 'url' => $url, 'strategy' => $strategy ) );
		if ( is_wp_error( $result ) ) { return $result; }
		// Site Kit's PageSpeed datapoint returns a Google Model object. Its public
		// properties are nested models, so convert through the model's serializer.
		if ( is_object( $result ) && method_exists( $result, 'toSimpleObject' ) ) {
			$result = json_decode( wp_json_encode( $result->toSimpleObject() ), true );
		}
		if ( ! is_array( $result ) || ! is_array( $result['lighthouseResult'] ?? null ) ) {
			return new WP_Error( 'animeoid_control_pagespeed_invalid', 'Site Kit did not return a usable PageSpeed report.', array( 'status' => 502 ) );
		}
		$lighthouse = is_array( $result['lighthouseResult'] ?? null ) ? $result['lighthouseResult'] : array();
		$categories = array();
		foreach ( array( 'performance', 'accessibility', 'best-practices', 'seo' ) as $category ) {
			$score = $lighthouse['categories'][ $category ]['score'] ?? null;
			$categories[ $category ] = is_numeric( $score ) ? (int) round( (float) $score * 100 ) : null;
		}
		$audits = is_array( $lighthouse['audits'] ?? null ) ? $lighthouse['audits'] : array();
		$metric_ids = array( 'first-contentful-paint', 'largest-contentful-paint', 'cumulative-layout-shift', 'speed-index', 'total-blocking-time', 'interaction-to-next-paint', 'server-response-time' );
		$metrics = array();
		foreach ( $metric_ids as $id ) {
			if ( empty( $audits[ $id ] ) || ! is_array( $audits[ $id ] ) ) { continue; }
			$a = $audits[ $id ];
			$metrics[ $id ] = array( 'score' => isset( $a['score'] ) && is_numeric( $a['score'] ) ? (float) $a['score'] : null, 'numeric_value' => isset( $a['numericValue'] ) && is_numeric( $a['numericValue'] ) ? (float) $a['numericValue'] : null, 'numeric_unit' => sanitize_text_field( (string) ( $a['numericUnit'] ?? '' ) ), 'display_value' => sanitize_text_field( (string) ( $a['displayValue'] ?? '' ) ) );
		}
		$opportunities = array(); $failing = array();
		foreach ( $audits as $id => $a ) {
			if ( ! is_array( $a ) ) { continue; }
			$score = $a['score'] ?? null; if ( ! is_numeric( $score ) || (float) $score >= 0.9 ) { continue; }
			$row = array( 'id' => sanitize_key( (string) $id ), 'title' => sanitize_text_field( (string) ( $a['title'] ?? $id ) ), 'score' => (float) $score, 'display_value' => sanitize_text_field( (string) ( $a['displayValue'] ?? '' ) ) );
			if ( 'opportunity' === ( $a['details']['type'] ?? '' ) ) {
				$row['overall_savings_ms'] = isset( $a['details']['overallSavingsMs'] ) && is_numeric( $a['details']['overallSavingsMs'] ) ? (float) $a['details']['overallSavingsMs'] : null;
				$row['overall_savings_bytes'] = isset( $a['details']['overallSavingsBytes'] ) && is_numeric( $a['details']['overallSavingsBytes'] ) ? (int) $a['details']['overallSavingsBytes'] : null;
				$opportunities[] = $row;
			} elseif ( count( $failing ) < 25 ) { $failing[] = $row; }
		}
		usort( $opportunities, static fn( $a, $b ) => (float) ( $b['overall_savings_ms'] ?? 0 ) <=> (float) ( $a['overall_savings_ms'] ?? 0 ) );
		$field = is_array( $result['loadingExperience']['metrics'] ?? null ) ? $result['loadingExperience']['metrics'] : array();
		$field_out = array(); foreach ( array( 'LARGEST_CONTENTFUL_PAINT_MS', 'CUMULATIVE_LAYOUT_SHIFT_SCORE', 'INTERACTION_TO_NEXT_PAINT' ) as $key ) { if ( isset( $field[ $key ] ) ) { $field_out[ $key ] = $field[ $key ]; } }
		return rest_ensure_response( array( 'source' => 'google-site-kit/pagespeed-insights', 'url' => $url, 'strategy' => $strategy, 'analysis_utc' => sanitize_text_field( (string) ( $result['analysisUTCTimestamp'] ?? $lighthouse['fetchTime'] ?? '' ) ), 'final_url' => esc_url_raw( (string) ( $lighthouse['finalUrl'] ?? $url ) ), 'categories' => $categories, 'lab_metrics' => $metrics, 'field_metrics' => $field_out, 'opportunities' => array_slice( $opportunities, 0, 12 ), 'failing_audits' => $failing ) );
	}

	/* --------------------------------------------------------------------- */
	/* Full-site backup adapter (All-in-One WP Migration)                    */
	/* --------------------------------------------------------------------- */

	/* --------------------------------------------------------------------- */
	/* Bounded bulk operations                                               */
	/* --------------------------------------------------------------------- */

	public function bulk_update_posts( WP_REST_Request $request ) {
		$items = $this->bounded_items( $request->get_param( 'items' ) ); if ( is_wp_error( $items ) ) { return $items; }
		$dry = filter_var( $request->get_param( 'dry_run' ), FILTER_VALIDATE_BOOLEAN );
		if ( ! $dry && Animeoid_Control_Security::critical_operation( 'bulk_update_posts', $request->get_params() ) ) { $approval = Animeoid_Control_Security::require_approval( 'bulk_update_posts', $request->get_params() ); if ( is_wp_error( $approval ) ) { return $approval; } }
		$results = array();
		foreach ( $items as $index => $item ) {
			if ( ! is_array( $item ) || empty( $item['id'] ) ) { $results[] = array( 'index' => $index, 'ok' => false, 'error' => 'Each item needs an id.' ); continue; }
			$sub = new WP_REST_Request( 'POST', '/animeoid-control/v1/internal-bulk' );
			foreach ( $item as $key => $value ) { $sub->set_param( $key, $value ); }
			$sub['id'] = absint( $item['id'] ); $sub->set_header( 'x-animeoid-request-id', $this->request_id( $request ) );
			if ( $dry ) {
				$get = new WP_REST_Request( 'GET', '/animeoid-control/v1/internal-bulk' ); $get['id'] = absint( $item['id'] );
				$value = $this->rest->get_post( $get );
			} elseif ( 'trash' === ( $item['status'] ?? '' ) ) { $sub['permanent'] = false; $value = $this->rest->delete_post( $sub ); } else { $value = $this->rest->update_post( $sub ); }
			$results[] = $this->result_row( $index, absint( $item['id'] ), $value );
		}
		if ( ! $dry ) { $this->audit->record( 'bulk_update_posts', 'bulk', 0, 'success', 'Bounded bulk content update completed.', array( 'count' => count( $items ) ), $this->request_id( $request ) ); }
		return rest_ensure_response( array( 'dry_run' => $dry, 'results' => $results ) );
	}

	public function bulk_update_seo( WP_REST_Request $request ) {
		$items = $this->bounded_items( $request->get_param( 'items' ) ); if ( is_wp_error( $items ) ) { return $items; }
		$dry = filter_var( $request->get_param( 'dry_run' ), FILTER_VALIDATE_BOOLEAN ); $results = array();
		foreach ( $items as $index => $item ) {
			if ( ! is_array( $item ) || empty( $item['id'] ) ) { $results[] = array( 'index' => $index, 'ok' => false, 'error' => 'Each item needs an id.' ); continue; }
			$sub = new WP_REST_Request( 'POST', '/animeoid-control/v1/internal-bulk' ); foreach ( $item as $key => $value ) { $sub->set_param( $key, $value ); } $sub->set_header( 'x-animeoid-request-id', $this->request_id( $request ) );
			$value = $dry ? $this->get_advanced_seo( $sub ) : $this->update_advanced_seo( $sub );
			$results[] = $this->result_row( $index, absint( $item['id'] ), $value );
		}
		if ( ! $dry ) { $this->audit->record( 'bulk_update_seo', 'bulk', 0, 'success', 'Bounded bulk SEO update completed.', array( 'count' => count( $items ) ), $this->request_id( $request ) ); }
		return rest_ensure_response( array( 'dry_run' => $dry, 'results' => $results ) );
	}

	public function bulk_update_media( WP_REST_Request $request ) {
		$items = $this->bounded_items( $request->get_param( 'items' ) ); if ( is_wp_error( $items ) ) { return $items; }
		$dry = filter_var( $request->get_param( 'dry_run' ), FILTER_VALIDATE_BOOLEAN ); $results = array();
		foreach ( $items as $index => $item ) {
			if ( ! is_array( $item ) || empty( $item['id'] ) ) { $results[] = array( 'index' => $index, 'ok' => false, 'error' => 'Each item needs an id.' ); continue; }
			$sub = new WP_REST_Request( 'POST', '/animeoid-control/v1/internal-bulk' ); foreach ( $item as $key => $value ) { $sub->set_param( $key, $value ); } $sub->set_header( 'x-animeoid-request-id', $this->request_id( $request ) );
			$value = $dry ? $this->get_media( $sub ) : $this->update_media_safe( $sub );
			$results[] = $this->result_row( $index, absint( $item['id'] ), $value );
		}
		if ( ! $dry ) { $this->audit->record( 'bulk_update_media', 'bulk', 0, 'success', 'Bounded bulk media metadata update completed.', array( 'count' => count( $items ) ), $this->request_id( $request ) ); }
		return rest_ensure_response( array( 'dry_run' => $dry, 'results' => $results ) );
	}

	/* --------------------------------------------------------------------- */
	/* Recovery snapshots                                                    */
	/* --------------------------------------------------------------------- */

	/* --------------------------------------------------------------------- */
	/* Diagnostics / cron / rewrites / user roles                           */
	/* --------------------------------------------------------------------- */

	public function site_health() {
		global $wpdb;
		$upload = wp_upload_dir();
		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( wp_upload_dir( null, false )['basedir'] ) : false;
		return rest_ensure_response(
			array(
				'wordpress' => get_bloginfo( 'version' ), 'php' => PHP_VERSION, 'database' => $wpdb->db_version(), 'environment' => function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'unknown',
				'https' => is_ssl(), 'site_url_https' => 'https' === wp_parse_url( site_url(), PHP_URL_SCHEME ), 'home_url_https' => 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME ),
				'file_modifications_allowed' => wp_is_file_mod_allowed( 'animeoid_control' ), 'disallow_file_edit' => defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT, 'wp_cron_disabled' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
				'debug' => defined( 'WP_DEBUG' ) && WP_DEBUG, 'memory_limit' => ini_get( 'memory_limit' ), 'max_execution_time' => ini_get( 'max_execution_time' ), 'uploads_error' => (string) ( $upload['error'] ?? '' ),
				'content_disk_free_bytes' => false === $free ? null : (int) $free, 'object_cache_external' => wp_using_ext_object_cache(), 'multisite' => is_multisite(),
				'extensions' => array( 'curl' => extension_loaded( 'curl' ), 'dom' => extension_loaded( 'dom' ), 'sodium' => extension_loaded( 'sodium' ) || function_exists( 'sodium_crypto_sign_verify_detached' ), 'imagick' => extension_loaded( 'imagick' ), 'gd' => extension_loaded( 'gd' ) ),
			)
		);
	}

	/**
	 * Run bounded, production-safe diagnostics against Animeoid Control itself.
	 *
	 * Read checks never mutate site content. The optional write probe creates one
	 * private draft marked with a random UUID, verifies it, and removes it in the
	 * same request. External Google calls are opt-in and only run in full mode.
	 */
	public function run_system_test( WP_REST_Request $request ) {
		global $wpdb;

		$mode = sanitize_key( (string) ( $request->get_param( 'mode' ) ?: 'standard' ) );
		if ( ! in_array( $mode, array( 'quick', 'standard', 'full' ), true ) ) {
			return new WP_Error( 'animeoid_control_invalid_argument', 'mode must be quick, standard or full.', array( 'status' => 400 ) );
		}

		$include_external = filter_var( $request->get_param( 'include_external_integrations' ), FILTER_VALIDATE_BOOLEAN );
		$include_writes   = filter_var( $request->get_param( 'include_safe_write_tests' ), FILTER_VALIDATE_BOOLEAN );
		$confirm_writes   = filter_var( $request->get_param( 'confirm_safe_write_tests' ), FILTER_VALIDATE_BOOLEAN );
		$results          = array();
		$summary          = array( 'passed' => 0, 'warnings' => 0, 'failed' => 0, 'skipped' => 0 );
		$categories       = array();

		$add = static function ( string $id, string $category, string $status, string $message, array $data = array() ) use ( &$results, &$summary, &$categories ): void {
			$status = strtoupper( $status );
			$map = array( 'PASS' => 'passed', 'WARNING' => 'warnings', 'FAIL' => 'failed', 'SKIP' => 'skipped' );
			if ( ! isset( $map[ $status ] ) ) { $status = 'FAIL'; }
			$key = $map[ $status ];
			$summary[ $key ]++;
			if ( ! isset( $categories[ $category ] ) ) { $categories[ $category ] = array( 'passed' => 0, 'warnings' => 0, 'failed' => 0, 'skipped' => 0 ); }
			$categories[ $category ][ $key ]++;
			$row = array( 'id' => sanitize_key( $id ), 'category' => sanitize_key( $category ), 'status' => $status, 'message' => sanitize_text_field( $message ) );
			if ( ! empty( $data ) ) { $row['data'] = $data; }
			$results[] = $row;
		};

		$add( 'authorization', 'security', get_current_user_id() && current_user_can( 'manage_options' ) ? 'PASS' : 'FAIL', 'The caller is authenticated and authorized for administrator diagnostics.' );
		$add( 'plugin_version', 'core', defined( 'ANIMEOID_CONTROL_VERSION' ) && ANIMEOID_CONTROL_VERSION ? 'PASS' : 'FAIL', 'Animeoid Control loaded with a declared version.', array( 'version' => defined( 'ANIMEOID_CONTROL_VERSION' ) ? ANIMEOID_CONTROL_VERSION : '' ) );

		$manifest_path = ANIMEOID_CONTROL_DIR . 'includes/mcp-tools.json';
		$manifest = is_readable( $manifest_path ) ? json_decode( (string) file_get_contents( $manifest_path ), true ) : null;
		$names = array();
		if ( is_array( $manifest ) ) {
			foreach ( $manifest as $tool ) { if ( is_array( $tool ) && isset( $tool['name'] ) ) { $names[] = (string) $tool['name']; } }
		}
		$internal_definitions = is_array( $manifest ) ? count( $manifest ) : 0;
		$woocommerce_tools = count( array_filter( $names, static function ( $name ) { return 0 === strpos( $name, 'woocommerce_' ); } ) );
		$multisite_tools = in_array( 'get_multisite_summary', $names, true ) ? 1 : 0;
		$woocommerce_active = class_exists( 'WooCommerce' ) && function_exists( 'wc_get_product' );
		$hide_unavailable = (bool) apply_filters( 'animeoid_control_hide_unavailable_tools', false );
		// Derive counts from this release; conditional tools are hidden only by owner opt-in.
		$expected_exposed = $internal_definitions - ( $hide_unavailable ? ( ( $woocommerce_active ? 0 : $woocommerce_tools ) + ( is_multisite() ? 0 : $multisite_tools ) ) : 0 );
		$catalog_ok = $internal_definitions > 0 && count( $names ) === $internal_definitions && count( $names ) === count( array_unique( $names ) );
		if ( $catalog_ok ) {
			foreach ( $manifest as $tool ) {
				if ( empty( $tool['name'] ) || ! is_string( $tool['name'] ) || ! isset( $tool['description'], $tool['inputSchema'] ) || ! is_string( $tool['description'] ) || ! is_array( $tool['inputSchema'] ) || 'object' !== ( $tool['inputSchema']['type'] ?? '' ) ) { $catalog_ok = false; break; }
			}
		}
		$add( 'tool_catalog', 'discovery', $catalog_ok ? 'PASS' : 'FAIL', $catalog_ok ? sprintf( 'The %d-definition catalog is readable and tool names are unique.', $internal_definitions ) : 'The MCP catalog is missing, malformed, or contains duplicate tool names.', array( 'internal_definitions' => $internal_definitions, 'expected_exposed' => $expected_exposed, 'conditional_woocommerce_tools' => $woocommerce_tools, 'conditional_multisite_tools' => $multisite_tools, 'woocommerce_active' => $woocommerce_active, 'unavailable_tools_hidden' => $hide_unavailable ) );

		$db_ok = '1' === (string) $wpdb->get_var( 'SELECT 1' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- live database or table check; caching would defeat it.
		$add( 'database_connection', 'database', $db_ok ? 'PASS' : 'FAIL', $db_ok ? 'WordPress can execute a bounded database read.' : 'The bounded database health read failed.' );
		foreach ( array( 'audit_log' => $wpdb->prefix . 'animeoid_control_log', 'oauth_store' => $wpdb->prefix . 'animeoid_control_oauth' ) as $id => $table ) {
			$exists = $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- live database or table check; caching would defeat it.
			$add( $id, 'database', $exists ? 'PASS' : 'FAIL', $exists ? 'Required Animeoid Control table is present.' : 'A required Animeoid Control table is missing.' );
		}

		$health_request = new WP_REST_Request( 'GET', '/animeoid-control/v1/health' );
		$health_response = rest_do_request( $health_request );
		$health_ok = ! is_wp_error( $health_response ) && method_exists( $health_response, 'get_status' ) && $health_response->get_status() < 400;
		$add( 'rest_health', 'core', $health_ok ? 'PASS' : 'FAIL', $health_ok ? 'The internal Animeoid Control REST health route responds successfully.' : 'The internal Animeoid Control REST health route failed.' );

		$routes_now   = rest_get_server()->get_routes();
		$direct_found = array_values( array_filter( array( '/animeoid-control/v1/mcp', '/animeoid-control/v1/oauth/authorize', '/animeoid-control/v1/oauth/token', '/animeoid-control/v1/oauth/register', '/animeoid-control/v1/token', '/animeoid-control/v1/register' ), static fn( $r ) => isset( $routes_now[ $r ] ) ) );
		$add( 'hub_only_connection', 'discovery', $direct_found ? 'FAIL' : 'PASS', $direct_found ? 'Direct AI routes are still registered: ' . implode( ', ', $direct_found ) : 'AI apps connect only through the Animeoid account service; this website offers no direct AI address or AI sign-in.' );

		/* Release-candidate bridge probes: these are read-only and exercise the exact
		 * paths that previously failed only after installation. They deliberately run
		 * through the already-exposed Ops controller instead of calling the Article
		 * Engine class directly, so nested REST authentication is covered. */
		$registered_routes = rest_get_server()->get_routes();
		$required_article_routes = array(
			'/animeoid-control/v1/article-engine/status',
			'/animeoid-control/v1/article-engine/research',
			'/animeoid-control/v1/article-engine/brief',
			'/animeoid-control/v1/article-engine/draft',
			'/animeoid-control/v1/article-engine/review',
		);
		$article_routes_ok = true;
		foreach ( $required_article_routes as $article_route ) { $article_routes_ok = $article_routes_ok && isset( $registered_routes[ $article_route ] ); }
		$add( 'article_engine_routes', 'article_engine', $article_routes_ok ? 'PASS' : 'FAIL', $article_routes_ok ? 'All five first-party Article Engine REST bridge routes are registered.' : 'One or more Article Engine REST bridge routes are missing.' );

		$article_status = rest_do_request( new WP_REST_Request( 'GET', '/animeoid-control/v1/article-engine/status' ) );
		$article_status = $article_status->is_error() ? $article_status->as_error() : $article_status;
		$article_status_data = is_wp_error( $article_status ) ? array() : (array) $article_status->get_data();
		$article_status_ok = ! is_wp_error( $article_status ) && 'Animeoid Article Engine' === ( $article_status_data['engine'] ?? '' ) && empty( $article_status_data['stages']['auto_publish'] );
		$add( 'article_engine_oauth_bridge', 'article_engine', $article_status_ok ? 'PASS' : 'FAIL', $article_status_ok ? 'The cached-schema Article Engine bridge succeeds under the current OAuth-authenticated WordPress user without legacy-key authentication.' : 'The Article Engine compatibility bridge could not complete its authenticated status call.' );

		$plugin_readable = is_readable( ANIMEOID_CONTROL_FILE );
		$add( 'filesystem_read', 'filesystem', $plugin_readable ? 'PASS' : 'FAIL', $plugin_readable ? 'Animeoid Control source is readable.' : 'Animeoid Control source is not readable.' );

		if ( 'quick' !== $mode ) {
			$rank_math = defined( 'RANK_MATH_VERSION' ) || class_exists( 'RankMath\\Helper' );
			$add( 'rank_math', 'seo', $rank_math ? 'PASS' : 'WARNING', $rank_math ? 'Rank Math is available.' : 'Rank Math is not active; native Animeoid audits remain available.' );
			$add( 'media', 'media', post_type_exists( 'attachment' ) && current_user_can( 'upload_files' ) ? 'PASS' : 'WARNING', 'Media library registration and caller capability were checked.' );
			$add( 'navigation', 'navigation', function_exists( 'wp_get_nav_menus' ) || post_type_exists( 'wp_navigation' ) ? 'PASS' : 'WARNING', 'Classic or block navigation support was checked.' );

			$cron = _get_cron_array();
			$add( 'cron', 'cron', is_array( $cron ) ? 'PASS' : 'WARNING', is_array( $cron ) ? 'WordPress cron events are readable.' : 'WordPress cron events could not be read.' );
			$rules = get_option( 'rewrite_rules', array() );
			$add( 'rewrite_rules', 'rewrites', is_array( $rules ) ? 'PASS' : 'WARNING', is_array( $rules ) ? 'Permalink rewrite rules are readable.' : 'Permalink rewrite rules are unavailable.' );
			$users = get_users( array( 'number' => 1, 'fields' => 'ID' ) );
			$add( 'users', 'users', is_array( $users ) ? 'PASS' : 'FAIL', is_array( $users ) ? 'Bounded user listing is available.' : 'Bounded user listing failed.' );

			$parity_methods = array( 'builder_status', 'ai_provider_status', 'fleet_status', 'woocommerce_search_products' );
			$parity_ready = class_exists( 'Animeoid_Control_Parity_Controller' ) && class_exists( 'Animeoid_Article_Engine' );
			foreach ( $parity_methods as $parity_method ) { $parity_ready = $parity_ready && method_exists( 'Animeoid_Control_Parity_Controller', $parity_method ); }
			$add( 'parity_expansion', 'parity', $parity_ready ? 'PASS' : 'FAIL', $parity_ready ? 'The control and editorial modules are loaded.' : 'The editorial modules are missing one or more required components.', array( 'modules' => array( 'builders', 'ai_provider', 'autoblog', 'fleet', 'woocommerce' ) ) );

			$site_kit = $this->site_kit_status();
			$add( 'site_kit', 'integrations', is_wp_error( $site_kit ) ? 'WARNING' : 'PASS', is_wp_error( $site_kit ) ? 'Google Site Kit is unavailable or not configured.' : 'Google Site Kit is available and its local status can be read.' );
			$add( 'woocommerce', 'woocommerce', class_exists( 'WooCommerce' ) ? 'PASS' : 'SKIP', class_exists( 'WooCommerce' ) ? 'WooCommerce is active.' : 'WooCommerce is not active; WooCommerce tools stay listed and answer integration_unavailable on this site.' );
		}

		if ( 'full' === $mode && $include_external ) {
			$start = gmdate( 'Y-m-d', time() - ( 6 * DAY_IN_SECONDS ) );
			$end = gmdate( 'Y-m-d' );
			$external_tests = array(
				'search_console' => array( 'method' => 'search_console_report', 'params' => array( 'start_date' => $start, 'end_date' => $end, 'dimension' => 'query', 'limit' => 1 ) ),
				'ga4' => array( 'method' => 'ga4_report', 'params' => array( 'start_date' => $start, 'end_date' => $end, 'metrics' => array( 'totalUsers' ), 'dimensions' => array( 'date' ), 'limit' => 1 ) ),
				'pagespeed' => array( 'method' => 'pagespeed_report', 'params' => array( 'url' => home_url( '/' ), 'strategy' => 'mobile' ) ),
			);
			foreach ( $external_tests as $id => $test ) {
				$probe = new WP_REST_Request( 'POST', '/animeoid-control/v1/system-test-probe' );
				$probe->set_body_params( $test['params'] );
				$outcome = $this->{$test['method']}( $probe );
				if ( is_wp_error( $outcome ) ) {
					$error_data = $outcome->get_error_data();
					$source_code = is_array( $error_data ) ? sanitize_key( (string) ( $error_data['source_code'] ?? '' ) ) : '';
					$error_code = sanitize_key( (string) $outcome->get_error_code() );
					$missing_scopes = 'missing_required_scopes' === $source_code || str_contains( strtolower( $outcome->get_error_message() ), 'granted all permissions' );
					$message = $missing_scopes
						? ucfirst( str_replace( '_', ' ', $id ) ) . ' requires Google Site Kit reauthorization to grant the requested scopes.'
						: ucfirst( str_replace( '_', ' ', $id ) ) . ' returned a bounded integration error.';
					$data = array( 'error_code' => $error_code );
					if ( '' !== $source_code ) { $data['source_code'] = $source_code; }
					if ( $missing_scopes ) { $data['owner_action_url'] = admin_url( 'admin.php?page=googlesitekit-dashboard' ); }
					$add( $id, 'external_integrations', 'WARNING', $message, $data );
				} else {
					$add( $id, 'external_integrations', 'PASS', ucfirst( str_replace( '_', ' ', $id ) ) . ' completed a bounded live read.' );
				}
			}
		} elseif ( 'full' === $mode ) {
			$add( 'external_integrations', 'external_integrations', 'SKIP', 'External integration calls were not requested.' );
		}

		if ( $include_writes && ! $confirm_writes ) {
			$add( 'safe_write_confirmation', 'safe_write', 'SKIP', 'Set confirm_safe_write_tests=true to authorize the isolated draft probe.' );
		} elseif ( $include_writes ) {
			$marker = wp_generate_uuid4();
			$post_id = wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Animeoid Control self-test ' . $marker, 'post_content' => '<!-- animeoid-control-self-test:' . esc_html( $marker ) . ' -->', 'meta_input' => array( '_animeoid_control_self_test' => $marker ) ), true );
			if ( is_wp_error( $post_id ) ) {
				$add( 'temporary_draft', 'safe_write', 'FAIL', 'The isolated draft could not be created.' );
			} else {
				$created = get_post( $post_id );
				$updated = wp_update_post( array( 'ID' => $post_id, 'post_excerpt' => 'Animeoid Control isolated self-test.' ), true );
				$verified = $created && 'draft' === $created->post_status && ! is_wp_error( $updated );
				$deleted = wp_delete_post( $post_id, true );
				$clean = null !== $deleted && null === get_post( $post_id );
				$add( 'temporary_draft', 'safe_write', $verified && $clean ? 'PASS' : 'FAIL', $verified && $clean ? 'An isolated draft was created, updated, verified and removed.' : 'The isolated draft probe or its cleanup failed.', $clean ? array() : array( 'cleanup_post_id' => (int) $post_id ) );
			}
			/* End-to-end Article Engine safe-write probe. No external AI call is made: a
			 * deterministic assistant_output package is submitted through
			 * the Article Engine draft REST route. */
			$engine_marker = wp_generate_uuid4();
			$engine_package = array(
				'title' => 'Animeoid Article Engine self-test ' . $engine_marker,
				'excerpt' => 'Temporary Article Engine release-candidate probe.',
				'seo_title' => 'Article Engine self-test',
				'meta_description' => 'Temporary metadata created only for the Animeoid Control release-candidate self-test.',
				'focus_keyword' => 'article engine self test',
				'content_html' => '<h2>Bridge validation</h2><p>This temporary draft validates the connected-assistant pipeline.</p><script>alert(1)</script>',
				'fact_check_notes' => array( 'Self-test fixture; no factual publication claim.' ),
				'source_urls_used' => array(),
			);
			$engine_req = new WP_REST_Request( 'POST', '/animeoid-control/v1/article-engine/draft' );
			$engine_req->set_body_params( array(
				'topic' => 'Animeoid Control release-candidate self-test',
				'notes' => 'Local deterministic fixture only.',
				'assistant_output' => wp_json_encode( $engine_package ),
				'save_as_draft' => true,
				'confirm' => true,
			) );
			$engine_result = rest_do_request( $engine_req );
			$engine_result = $engine_result->is_error() ? $engine_result->as_error() : $engine_result;
			$engine_data = is_wp_error( $engine_result ) ? array() : (array) $engine_result->get_data();
			$engine_draft_id = absint( $engine_data['draft_id'] ?? 0 );
			$engine_post = $engine_draft_id ? get_post( $engine_draft_id ) : null;
			$engine_draft_ok = $engine_post && 'draft' === $engine_post->post_status && '0.3.0' === (string) get_post_meta( $engine_draft_id, '_animoid_article_engine', true ) && false === stripos( (string) $engine_post->post_content, '<script' ) && 'chatgpt_assisted' === (string) get_post_meta( $engine_draft_id, '_animoid_article_generation_mode', true );
			$engine_deleted = $engine_draft_id ? wp_delete_post( $engine_draft_id, true ) : null;
			$engine_clean = $engine_draft_id && null !== $engine_deleted && null === get_post( $engine_draft_id );
			$add( 'article_engine_draft_bridge', 'article_engine', $engine_draft_ok && $engine_clean ? 'PASS' : 'FAIL', $engine_draft_ok && $engine_clean ? 'Connected-assistant output created a sanitized temporary WordPress draft through the cached-schema bridge and cleanup succeeded; nothing was published.' : 'The Article Engine draft bridge probe or its cleanup failed.', $engine_clean ? array() : array( 'cleanup_post_id' => $engine_draft_id ) );

			$this->audit->record( 'run_system_test_probe', 'diagnostic', 0, 'success', 'Isolated Animeoid Control write probe completed.', array( 'marker_hash' => hash( 'sha256', $marker ) ), $this->request_id( $request ) );
			$recent = $this->audit->recent( 10 );
			$audit_found = false;
			foreach ( $recent as $entry ) { if ( 'run_system_test_probe' === ( $entry['action'] ?? '' ) ) { $audit_found = true; break; } }
			$add( 'audit_write', 'audit', $audit_found ? 'PASS' : 'FAIL', $audit_found ? 'The diagnostic audit entry was written and read back.' : 'The diagnostic audit entry could not be verified.' );
		} else {
			$add( 'safe_write_tests', 'safe_write', 'SKIP', 'Safe write tests were not requested.' );
		}

		$add( 'owner_approval_round_trip', 'approvals', 'SKIP', 'A full approval round trip requires an owner decision and is intentionally not self-approved.' );
		$report = array(
			'plugin_version' => ANIMEOID_CONTROL_VERSION,
			'tested_at' => gmdate( DATE_ATOM ),
			'mode' => $mode,
			'options' => array( 'include_external_integrations' => $include_external, 'include_safe_write_tests' => $include_writes ),
			'summary' => $summary,
			'categories' => $categories,
			'results' => $results,
		);
		$this->audit->record( 'run_system_test', 'diagnostic', 0, $summary['failed'] ? 'failed' : ( $summary['warnings'] ? 'warning' : 'success' ), 'Animeoid Control system test completed.', array( 'mode' => $mode, 'summary' => $summary, 'external' => $include_external, 'safe_writes' => $include_writes ), $this->request_id( $request ) );
		return rest_ensure_response( $report );
	}

	public function list_cron_events( WP_REST_Request $request ) {
		$limit = max( 1, min( 100, absint( $request->get_param( 'limit' ) ?: 50 ) ) ); $filter = sanitize_text_field( (string) $request->get_param( 'hook' ) ); $events = array();
		$cron = _get_cron_array();
		foreach ( is_array( $cron ) ? $cron : array() as $timestamp => $hooks ) {
			foreach ( $hooks as $hook => $instances ) {
				if ( $filter && false === stripos( $hook, $filter ) ) { continue; }
				foreach ( $instances as $event ) {
					$args = array_values( (array) ( $event['args'] ?? array() ) );
					$key = hash( 'sha256', wp_json_encode( array( 'hook' => $hook, 'timestamp' => (int) $timestamp, 'schedule' => (string) ( $event['schedule'] ?? '' ), 'args' => $args ) ) );
					$events[] = array( 'hook' => $hook, 'timestamp' => (int) $timestamp, 'scheduled_at_utc' => gmdate( DATE_ATOM, (int) $timestamp ), 'schedule' => (string) ( $event['schedule'] ?? '' ), 'interval' => (int) ( $event['interval'] ?? 0 ), 'args_count' => count( $args ), 'event_key' => $key );
					if ( count( $events ) >= $limit ) { break 3; }
				}
			}
		}
		return rest_ensure_response( array( 'items' => $events ) );
	}

	public function rewrite_status( WP_REST_Request $request ) {
		global $wp_rewrite; $rules = get_option( 'rewrite_rules', array() ); $sample = max( 0, min( 20, absint( $request->get_param( 'sample' ) ?: 10 ) ) );
		return rest_ensure_response( array( 'permalink_structure' => get_option( 'permalink_structure' ), 'category_base' => get_option( 'category_base' ), 'tag_base' => get_option( 'tag_base' ), 'rule_count' => is_array( $rules ) ? count( $rules ) : 0, 'sample' => is_array( $rules ) ? array_slice( $rules, 0, $sample, true ) : array(), 'use_verbose_page_rules' => (bool) $wp_rewrite->use_verbose_page_rules ) );
	}

	public function flush_rewrites( WP_REST_Request $request ) {
		if ( ! filter_var( $request->get_param( 'confirm' ), FILTER_VALIDATE_BOOLEAN ) ) { return new WP_Error( 'animeoid_control_confirmation_required', 'Set confirm=true to flush rewrite rules.', array( 'status' => 409 ) ); }
		flush_rewrite_rules( false ); $this->audit->record( 'flush_rewrites', 'site', 0, 'success', 'WordPress rewrite rules flushed.', array(), $this->request_id( $request ) ); return $this->rewrite_status( $request );
	}

	/* --------------------------------------------------------------------- */
	/* Helpers                                                               */
	/* --------------------------------------------------------------------- */

	private function managed_post( int $id, bool $write ) {
		$post = get_post( $id ); if ( ! $post ) { return new WP_Error( 'animeoid_control_not_found', 'Managed content item not found.', array( 'status' => 404 ) ); }
		$type = get_post_type_object( $post->post_type );
		if ( ! $type || in_array( $post->post_type, array( 'attachment', 'revision', 'nav_menu_item', 'wp_navigation', 'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_block', 'wp_font_family', 'wp_font_face' ), true ) || ( ! $type->show_ui && ! in_array( $post->post_type, array( 'post', 'page' ), true ) ) ) { return new WP_Error( 'animeoid_control_not_found', 'Managed content item not found.', array( 'status' => 404 ) ); }
		if ( ! current_user_can( $write ? 'edit_post' : 'read_post', $id ) ) { return new WP_Error( 'animeoid_control_forbidden', 'You cannot access this content item.', array( 'status' => 403 ) ); }
		return $post;
	}

	private function seo_state( int $post_id ): array {
		$robots = get_post_meta( $post_id, 'rank_math_robots', true ); if ( ! is_array( $robots ) ) { $robots = array_filter( array_map( 'trim', explode( ',', (string) $robots ) ) ); }
		$score_raw = get_post_meta( $post_id, 'rank_math_seo_score', true );
		$rank_math_score = '' !== (string) $score_raw && is_numeric( $score_raw ) ? (int) $score_raw : null;
		$state = array(
			'post_id' => $post_id,
			'seo_title' => (string) get_post_meta( $post_id, 'rank_math_title', true ),
			'meta_description' => (string) get_post_meta( $post_id, 'rank_math_description', true ),
			'focus_keyword' => (string) get_post_meta( $post_id, 'rank_math_focus_keyword', true ),
			'canonical_url' => (string) get_post_meta( $post_id, 'rank_math_canonical_url', true ),
			'robots' => array_values( $robots ),
			'pillar_content' => 'on' === get_post_meta( $post_id, 'rank_math_pillar_content', true ),
			'facebook_title' => (string) get_post_meta( $post_id, 'rank_math_facebook_title', true ),
			'facebook_description' => (string) get_post_meta( $post_id, 'rank_math_facebook_description', true ),
			'facebook_image' => (string) get_post_meta( $post_id, 'rank_math_facebook_image', true ),
			'twitter_title' => (string) get_post_meta( $post_id, 'rank_math_twitter_title', true ),
			'twitter_description' => (string) get_post_meta( $post_id, 'rank_math_twitter_description', true ),
			'twitter_image' => (string) get_post_meta( $post_id, 'rank_math_twitter_image', true ),
			'rank_math_score' => $rank_math_score,
			'rank_math_score_stored' => null !== $rank_math_score,
		);
		$fingerprint_state = $state;
		unset( $fingerprint_state['rank_math_score'], $fingerprint_state['rank_math_score_stored'] );
		$state['seo_fingerprint'] = hash( 'sha256', wp_json_encode( $fingerprint_state ) ); return $state;
	}

	private function seo_fingerprint( int $post_id ): string { return $this->seo_state( $post_id )['seo_fingerprint']; }

	private function sanitize_robots( $raw ) {
		if ( ! is_array( $raw ) ) { return new WP_Error( 'animeoid_control_invalid_robots', 'robots must be an array.', array( 'status' => 400 ) ); }
		$allowed = array( 'index', 'noindex', 'follow', 'nofollow', 'noarchive', 'nosnippet', 'noimageindex' ); $out = array();
		foreach ( array_slice( $raw, 0, 10 ) as $value ) { $value = sanitize_key( (string) $value ); if ( ! in_array( $value, $allowed, true ) ) { return new WP_Error( 'animeoid_control_invalid_robots', 'Unsupported robots directive: ' . $value, array( 'status' => 400 ) ); } $out[] = $value; }
		return array_values( array_unique( $out ) );
	}

	private function seo_audit_for_post( WP_Post $post ): array {
		$seo = $this->seo_state( $post->ID ); $issues = array(); $title = trim( $seo['seo_title'] ?: $post->post_title ); $desc = trim( $seo['meta_description'] ); $focus = trim( $seo['focus_keyword'] );
		if ( '' === $title ) { $issues[] = array( 'severity' => 'critical', 'code' => 'missing_title', 'message' => 'SEO title is empty.' ); }
		elseif ( ( function_exists( 'mb_strlen' ) ? mb_strlen( $title ) : strlen( $title ) ) < 25 || ( function_exists( 'mb_strlen' ) ? mb_strlen( $title ) : strlen( $title ) ) > 65 ) { $issues[] = array( 'severity' => 'warning', 'code' => 'title_length', 'message' => 'SEO title length is outside the usual 25–65 character range.' ); }
		if ( '' === $desc ) { $issues[] = array( 'severity' => 'critical', 'code' => 'missing_description', 'message' => 'Meta description is empty.' ); }
		elseif ( ( function_exists( 'mb_strlen' ) ? mb_strlen( $desc ) : strlen( $desc ) ) < 100 || ( function_exists( 'mb_strlen' ) ? mb_strlen( $desc ) : strlen( $desc ) ) > 170 ) { $issues[] = array( 'severity' => 'warning', 'code' => 'description_length', 'message' => 'Meta description length is outside the usual 100–170 character range.' ); }
		if ( '' === $focus ) { $issues[] = array( 'severity' => 'warning', 'code' => 'missing_focus_keyword', 'message' => 'No Rank Math focus keyword is stored.' ); }
		if ( 'publish' === $post->post_status && in_array( 'noindex', $seo['robots'], true ) ) { $issues[] = array( 'severity' => 'warning', 'code' => 'noindex', 'message' => 'This published content is configured noindex.' ); }
		if ( strlen( $post->post_name ) > 75 ) { $issues[] = array( 'severity' => 'warning', 'code' => 'long_slug', 'message' => 'The URL slug is longer than 75 characters.' ); }
		if ( has_post_thumbnail( $post ) ) { $thumb = get_post_thumbnail_id( $post ); if ( '' === trim( (string) get_post_meta( $thumb, '_wp_attachment_image_alt', true ) ) ) { $issues[] = array( 'severity' => 'warning', 'code' => 'featured_image_alt', 'message' => 'Featured image has no alt text.' ); } }
		else { $issues[] = array( 'severity' => 'warning', 'code' => 'missing_featured_image', 'message' => 'No featured image is set.' ); }
		$words = str_word_count( wp_strip_all_tags( strip_shortcodes( $post->post_content ) ) ); if ( $words < 250 ) { $issues[] = array( 'severity' => 'warning', 'code' => 'thin_content', 'message' => 'Content contains fewer than about 250 words.' ); }
		return array( 'id' => $post->ID, 'type' => $post->post_type, 'title' => $post->post_title, 'url' => get_permalink( $post ), 'seo' => $seo, 'content_word_count' => $words, 'issues' => $issues );
	}

	private function is_same_site_url( string $url ): bool {
		// 1.8.2: decided from the address alone (no DNS lookup).
		if ( '' === $url || ! in_array( strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ), array( 'http', 'https' ), true ) ) { return false; }
		$home = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ); $host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ); return '' !== $home && hash_equals( $home, $host );
	}

	private function media_state( int $id ): array {
		$post = get_post( $id ); $meta = wp_get_attachment_metadata( $id ); $file = get_attached_file( $id ); $size = $file && is_file( $file ) ? (int) filesize( $file ) : 0; $mtime = $file && is_file( $file ) ? (int) filemtime( $file ) : 0; $sha = '';
		if ( $file && is_file( $file ) && $size > 0 && $size <= 8388608 ) { $sha = (string) hash_file( 'sha256', $file ); }
		$state = array( 'id' => $id, 'status' => (string) $post->post_status, 'quarantined' => metadata_exists( 'post', $id, '_animeoid_quarantine_status' ), 'title' => (string) $post->post_title, 'alt_text' => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ), 'caption' => (string) $post->post_excerpt, 'description' => (string) $post->post_content, 'mime_type' => (string) get_post_mime_type( $id ), 'url' => (string) wp_get_attachment_url( $id ), 'filename' => $file ? wp_basename( $file ) : '', 'file_size' => $size, 'file_modified' => $mtime, 'local_sha256' => $sha, 'width' => (int) ( $meta['width'] ?? 0 ), 'height' => (int) ( $meta['height'] ?? 0 ), 'parent_id' => (int) $post->post_parent, 'modified' => get_post_modified_time( DATE_ATOM, false, $post ) );
		$state['fingerprint'] = hash( 'sha256', wp_json_encode( $state ) ); return $state;
	}

	private function check_media_fingerprint( WP_REST_Request $request, int $id ) {
		$expected = strtolower( trim( (string) $request->get_param( 'expected_fingerprint' ) ) ); $current = $this->media_state( $id )['fingerprint'];
		if ( ! preg_match( '/^[a-f0-9]{64}$/', $expected ) ) { return new WP_Error( 'animeoid_control_invalid_fingerprint', 'A valid expected_fingerprint from get_media is required.', array( 'status' => 428 ) ); }
		if ( ! hash_equals( $current, $expected ) ) { return new WP_Error( 'animeoid_control_stale_media', 'The media item changed after it was read.', array( 'status' => 409, 'current_fingerprint' => $current ) ); } return true;
	}

	private function mime_query_for_kind( string $kind ) {
		return match ( $kind ) { 'image' => 'image', 'video' => 'video', 'audio' => 'audio', 'document' => array( 'application', 'text' ), 'all' => '', default => new WP_Error( 'animeoid_control_invalid_media_type', 'media_type must be image, video, audio, document, or all.', array( 'status' => 400 ) ) };
	}

	private function site_kit_available(): bool { return defined( 'GOOGLESITEKIT_VERSION' ) || defined( 'GOOGLE_SITE_KIT_VERSION' ) || class_exists( 'Google\\Site_Kit\\Plugin' ); }

	/**
	 * Build Site Kit objects after Animeoid OAuth has selected the WordPress user.
	 * Site Kit normally binds User_Options during early init, before MCP authentication.
	 */
	private function site_kit_user_runtime() {
		$required = array(
			'Google\\Site_Kit\\Plugin',
			'Google\\Site_Kit\\Core\\Storage\\Options',
			'Google\\Site_Kit\\Core\\Storage\\User_Options',
			'Google\\Site_Kit\\Core\\Storage\\Transients',
			'Google\\Site_Kit\\Core\\Authentication\\Authentication',
			'Google\\Site_Kit\\Core\\Modules\\Modules',
		);
		foreach ( $required as $class ) {
			if ( ! class_exists( $class ) ) {
				return new WP_Error( 'animeoid_control_site_kit_runtime_unavailable', 'Google Site Kit runtime classes are unavailable.', array( 'status' => 404 ) );
			}
		}
		$user_id = get_current_user_id();
		if ( ! $user_id ) { return new WP_Error( 'animeoid_control_site_kit_user', 'A WordPress user must be authenticated before Site Kit data can be read.', array( 'status' => 401 ) ); }
		try {
			$plugin = \Google\Site_Kit\Plugin::instance();
			if ( ! $plugin || ! method_exists( $plugin, 'context' ) ) { throw new RuntimeException( 'Site Kit context unavailable.' ); }
			$context = $plugin->context();
			$options = new \Google\Site_Kit\Core\Storage\Options( $context );
			$user_options = new \Google\Site_Kit\Core\Storage\User_Options( $context, $user_id );
			$transients = new \Google\Site_Kit\Core\Storage\Transients( $context );
			$authentication = new \Google\Site_Kit\Core\Authentication\Authentication( $context, $options, $user_options, $transients );
			if ( method_exists( $authentication, 'do_refresh_user_token' ) ) { $authentication->do_refresh_user_token(); }
			$modules = new \Google\Site_Kit\Core\Modules\Modules( $context, $options, $user_options, $authentication );
			return array(
				'context' => $context,
				'options' => $options,
				'user_options' => $user_options,
				'authentication' => $authentication,
				'modules' => $modules,
			);
		} catch ( Throwable $error ) {
			return new WP_Error( 'animeoid_control_site_kit_runtime', 'Animeoid Control could not initialize the current owner Site Kit runtime.', array( 'status' => 500, 'source_code' => sanitize_key( get_class( $error ) ) ) );
		}
	}

	private function site_kit_runtime_auth_state(): array {
		$runtime = $this->site_kit_user_runtime();
		if ( is_wp_error( $runtime ) ) {
			return array(
				'authenticated' => false,
				'requiredScopes' => array(),
				'grantedScopes' => array(),
				'unsatisfiedScopes' => array(),
				'needsReauthentication' => false,
				'runtime_error' => $runtime->get_error_code(),
				'runtime_user_id' => get_current_user_id(),
			);
		}
		try {
			$authentication = $runtime['authentication'];
			$client = $authentication->get_oauth_client();
			$authenticated = (bool) $authentication->is_authenticated();
			$required = method_exists( $client, 'get_required_scopes' ) ? (array) $client->get_required_scopes() : array();
			$granted = $authenticated && method_exists( $client, 'get_granted_scopes' ) ? (array) $client->get_granted_scopes() : array();
			$unsatisfied = $authenticated && method_exists( $client, 'get_unsatisfied_scopes' ) ? (array) $client->get_unsatisfied_scopes() : array_values( array_diff( $required, $granted ) );
			return array(
				'authenticated' => $authenticated,
				'requiredScopes' => array_values( array_unique( array_map( 'strval', $required ) ) ),
				'grantedScopes' => array_values( array_unique( array_map( 'strval', $granted ) ) ),
				'unsatisfiedScopes' => array_values( array_unique( array_map( 'strval', $unsatisfied ) ) ),
				'needsReauthentication' => method_exists( $client, 'needs_reauthentication' ) ? (bool) $client->needs_reauthentication() : ! empty( $unsatisfied ),
				'runtime_user_id' => get_current_user_id(),
			);
		} catch ( Throwable $error ) {
			return array(
				'authenticated' => false,
				'requiredScopes' => array(),
				'grantedScopes' => array(),
				'unsatisfiedScopes' => array(),
				'needsReauthentication' => false,
				'runtime_error' => sanitize_key( get_class( $error ) ),
				'runtime_user_id' => get_current_user_id(),
			);
		}
	}

	private function site_kit_module_get( string $module_slug, string $datapoint, array $params = array() ) {
		$runtime = $this->site_kit_user_runtime();
		if ( is_wp_error( $runtime ) ) { return $runtime; }
		try {
			$module = $runtime['modules']->get_module( $module_slug );
			if ( ! $module || ! method_exists( $module, 'get_data' ) ) {
				return new WP_Error( 'animeoid_control_site_kit_module_unavailable', 'The requested Site Kit module is unavailable.', array( 'status' => 404 ) );
			}
			$result = $module->get_data( $datapoint, $params );
			return is_wp_error( $result ) ? $result : $result;
		} catch ( Throwable $error ) {
			return new WP_Error( 'animeoid_control_site_kit_module', 'Google Site Kit could not complete the requested module read.', array( 'status' => 502, 'source_code' => sanitize_key( get_class( $error ) ) ) );
		}
	}

	private function site_kit_get( string $route, array $params = array() ) {
		if ( ! $this->site_kit_available() ) { return new WP_Error( 'animeoid_control_site_kit_unavailable', 'Google Site Kit is not active.', array( 'status' => 404 ) ); }
		if ( ! str_starts_with( $route, '/google-site-kit/v1/' ) ) { return new WP_Error( 'animeoid_control_site_kit_route', 'Only dedicated Site Kit read routes are allowed.', array( 'status' => 403 ) ); }
		$req = new WP_REST_Request( 'GET', $route ); foreach ( $params as $key => $value ) { $req->set_param( $key, $value ); }
		$response = rest_do_request( $req ); if ( $response->is_error() ) { return $response->as_error(); } return $response->get_data();
	}

	private function validated_date_range( WP_REST_Request $request, int $max_days ) {
		$end_raw = sanitize_text_field( (string) ( $request->get_param( 'end_date' ) ?: gmdate( 'Y-m-d', time() - DAY_IN_SECONDS ) ) ); $start_raw = sanitize_text_field( (string) ( $request->get_param( 'start_date' ) ?: gmdate( 'Y-m-d', time() - 28 * DAY_IN_SECONDS ) ) );
		$start = DateTimeImmutable::createFromFormat( '!Y-m-d', $start_raw, new DateTimeZone( 'UTC' ) ); $end = DateTimeImmutable::createFromFormat( '!Y-m-d', $end_raw, new DateTimeZone( 'UTC' ) );
		if ( ! $start || ! $end || $start->format( 'Y-m-d' ) !== $start_raw || $end->format( 'Y-m-d' ) !== $end_raw || $start > $end || (int) $start->diff( $end )->format( '%a' ) > $max_days ) { return new WP_Error( 'animeoid_control_invalid_date_range', 'Use valid YYYY-MM-DD dates with a range no longer than ' . $max_days . ' days.', array( 'status' => 400 ) ); }
		return array( 'start' => $start_raw, 'end' => $end_raw );
	}

	private function string_list( $value, int $max ): array {
		if ( ! is_array( $value ) ) { return array(); } $out = array(); foreach ( array_slice( $value, 0, $max ) as $item ) { $item = sanitize_text_field( (string) $item ); if ( '' !== $item ) { $out[] = $item; } } return array_values( array_unique( $out ) );
	}

	private function bounded_value( $value, int $max_rows ) {
		if ( is_array( $value ) ) { foreach ( array( 'rows' ) as $key ) { if ( isset( $value[ $key ] ) && is_array( $value[ $key ] ) ) { $value[ $key ] = array_slice( $value[ $key ], 0, $max_rows ); } } } return $value;
	}

	private function bounded_items( $items ) {
		if ( ! is_array( $items ) || empty( $items ) || count( $items ) > self::MAX_BULK_ITEMS ) { return new WP_Error( 'animeoid_control_bulk_bounds', 'items must contain between 1 and ' . self::MAX_BULK_ITEMS . ' operations.', array( 'status' => 400 ) ); } return array_values( $items );
	}

	private function result_row( int $index, int $id, $value ): array {
		if ( is_wp_error( $value ) ) { return array( 'index' => $index, 'id' => $id, 'ok' => false, 'error_code' => $value->get_error_code(), 'error' => $value->get_error_message() ); }
		if ( $value instanceof WP_REST_Response || $value instanceof WP_HTTP_Response ) { $value = $value->get_data(); }
		return array( 'index' => $index, 'id' => $id, 'ok' => true, 'result' => $value );
	}

	private function user_fingerprint( WP_User $user ): string { return hash( 'sha256', wp_json_encode( array( 'id' => $user->ID, 'login' => $user->user_login, 'roles' => array_values( $user->roles ), 'registered' => $user->user_registered ) ) ); }

	private function bounded_backup_value( $value ) {
		if ( is_string( $value ) ) { return substr( sanitize_textarea_field( $value ), 0, 4000 ); }
		if ( ! is_array( $value ) ) { return $value; }
		$out = array(); $count = 0;
		foreach ( $value as $key => $item ) { if ( ++$count > 100 ) { break; } $safe_key = is_string( $key ) ? sanitize_key( $key ) : $key; if ( is_scalar( $item ) || null === $item ) { $out[ $safe_key ] = is_string( $item ) ? substr( sanitize_textarea_field( $item ), 0, 2000 ) : $item; } elseif ( is_array( $item ) ) { $out[ $safe_key ] = $this->bounded_backup_value( $item ); } }
		return $out;
	}

	private function editorial_item( WP_Post $post, bool $stale ): array {
		$state = array(
			'id' => (int) $post->ID,
			'post_type' => $post->post_type,
			'status' => $post->post_status,
			'title' => get_the_title( $post ),
			'date_gmt' => mysql2date( DATE_ATOM, $post->post_date_gmt ?: $post->post_date, false ),
			'modified_gmt' => mysql2date( DATE_ATOM, $post->post_modified_gmt ?: $post->post_modified, false ),
			'author_id' => (int) $post->post_author,
			'category_ids' => array_map( 'intval', wp_get_post_categories( $post->ID, array( 'fields' => 'ids' ) ) ),
			'tag_ids' => array_map( 'intval', wp_get_post_tags( $post->ID, array( 'fields' => 'ids' ) ) ),
			'url' => in_array( $post->post_status, array( 'publish', 'future' ), true ) ? get_permalink( $post ) : '',
			'stale' => $stale,
		);
		$state['fingerprint'] = hash( 'sha256', wp_json_encode( array( $post->ID, $post->post_status, $post->post_title, $post->post_date_gmt, $post->post_modified_gmt ) ) );
		return $state;
	}

	private function post_visual_fingerprint( WP_Post $post ): string {
		return hash( 'sha256', wp_json_encode( array( 'id' => (int) $post->ID, 'type' => $post->post_type, 'status' => $post->post_status, 'title' => $post->post_title, 'content' => $post->post_content, 'excerpt' => $post->post_excerpt, 'modified_gmt' => $post->post_modified_gmt, 'thumbnail_id' => (int) get_post_thumbnail_id( $post ) ) ) );
	}

	private function request_id( WP_REST_Request $request ): string { return sanitize_text_field( (string) $request->get_header( 'x-animeoid-request-id' ) ); }
}
