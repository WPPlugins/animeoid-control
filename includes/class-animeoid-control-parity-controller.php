<?php

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Bounded parity layer for builder and optional AI workflows.
 *
 * This class deliberately implements reviewed WordPress operations instead of
 * exposing shell, eval, arbitrary SQL writes, or a generic command string.
 */
final class Animeoid_Control_Parity_Controller {
	private const AUTOBLOG_OPTION = 'animeoid_control_autoblog_topics';
	private const MAX_AUTOBLOG_TOPICS = 50;
	private const MAX_AI_PROMPT_BYTES = 40000;
	private const MAX_AI_RESPONSE_BYTES = 300000;

	private Animeoid_Control_Audit_Log $audit;
	private Animeoid_Control_REST_Controller $rest;
	private Animeoid_Control_V1_Controller $v1;

	public function __construct( Animeoid_Control_Audit_Log $audit, Animeoid_Control_REST_Controller $rest, Animeoid_Control_V1_Controller $v1 ) {
		$this->audit = $audit;
		$this->rest = $rest;
		$this->v1 = $v1;

		add_action( 'animeoid_control_autoblog_run', array( $this, 'cron_autoblog_run' ), 10, 1 );
	}

	/* --------------------------------------------------------------------- */
	/* Reviewed WP-CLI-equivalent operations                                 */
	/* --------------------------------------------------------------------- */

	/* --------------------------------------------------------------------- */
	/* Generic REST / Abilities owner-policy suggestions                     */
	/* --------------------------------------------------------------------- */

	/* --------------------------------------------------------------------- */
	/* Page builders                                                          */
	/* --------------------------------------------------------------------- */

	public function builder_status( WP_REST_Request $request ): WP_REST_Response {
		$id = absint( $request->get_param( 'post_id' ) );
		$plugins = array(
			'elementor' => defined( 'ELEMENTOR_VERSION' ) || did_action( 'elementor/loaded' ),
			'divi' => defined( 'ET_CORE_VERSION' ) || defined( 'ET_BUILDER_VERSION' ),
			'beaver_builder' => class_exists( 'FLBuilder' ),
			'bricks' => defined( 'BRICKS_VERSION' ) || class_exists( '\\Bricks\\Database' ),
			'breakdance' => defined( 'BREAKDANCE_VERSION' ) || function_exists( 'Breakdance\\isRequestFromBuilderDynamicData' ),
		);
		$plugins['seedprod'] = defined( 'SEEDPROD_VERSION' ) || defined( 'SEEDPROD_PLUGIN_PATH' );
  $plugins['kadence'] = defined( 'KADENCE_BLOCKS_VERSION' ) || 'kadence' === get_template();
  $plugins['generatepress'] = 'generatepress' === get_template() || defined( 'GENERATEBLOCKS_VERSION' );
  $plugins['wpbakery'] = defined( 'WPB_VC_VERSION' ) || class_exists( 'Vc_Manager' );
		$plugins['colibri'] = in_array( 'colibri-page-builder/colibri-page-builder.php', (array) get_option( 'active_plugins', array() ), true );
		// Explicitly distinguish native save support from detection and reviewed metadata fallback.
		$data = array( 'plugins' => $plugins, 'supported_builders' => array_keys( $plugins ), 'save_support' => array( 'wordpress' => 'revisions', 'wpbakery' => 'post_content_shortcodes', 'divi' => 'post_content_shortcodes', 'elementor' => 'native_document', 'beaver_builder' => 'native_complete_document', 'bricks' => 'read_only_pending_licensed_adapter', 'breakdance' => 'reviewed_native_page_tree_and_approved_native_workflows', 'colibri' => 'native_partial_json_html', 'seedprod' => 'paired_settings_and_rendered_html', 'kadence' => 'registered_blocks_and_customizer', 'generatepress' => 'registered_blocks_and_customizer' ) );
		if ( $id ) {
			$post = get_post( $id );
			if ( $post && current_user_can( 'read_post', $id ) ) { $data['post'] = $this->builder_state( $post ); }
		}
		return rest_ensure_response( $data );
	}

	public function search_builder_content( WP_REST_Request $request ) {
		$id = absint( $request->get_param( 'post_id' ) );
		$pattern = (string) $request->get_param( 'pattern' );
		$post = get_post( $id );
		if ( ! $post || ! current_user_can( 'read_post', $id ) ) { return new WP_Error( 'animeoid_control_post_not_found', 'Post not found or not readable.', array( 'status' => 404 ) ); }
		if ( '' === $pattern || strlen( $pattern ) > 1000 ) { return new WP_Error( 'animeoid_control_builder_pattern', 'pattern must be 1–1000 bytes.', array( 'status' => 400 ) ); }
		$state = $this->builder_state( $post );
		$haystack = $this->builder_serialized_text( $state['value'] );
		$matches = array(); $offset = 0; $max = max( 1, min( 50, absint( $request->get_param( 'max_results' ) ?: 20 ) ) );
		while ( false !== ( $pos = strpos( $haystack, $pattern, $offset ) ) && count( $matches ) < $max ) {
			$start = max( 0, $pos - 160 ); $length = min( strlen( $haystack ) - $start, strlen( $pattern ) + 320 );
			$matches[] = array( 'offset' => $pos, 'snippet' => mb_substr( $haystack, $start, $length ) );
			$offset = $pos + max( 1, strlen( $pattern ) );
		}
		return rest_ensure_response( array( 'post_id' => $id, 'builder' => $state['builder'], 'storage' => $state['storage'], 'fingerprint' => $state['fingerprint'], 'matches' => $matches, 'match_count_returned' => count( $matches ) ) );
	}

	public function patch_builder_content( WP_REST_Request $request ) {
		$id = absint( $request->get_param( 'post_id' ) );
		$post = get_post( $id );
		if ( ! $post || ! current_user_can( 'edit_post', $id ) ) { return new WP_Error( 'animeoid_control_post_not_found', 'Post not found or not editable.', array( 'status' => 404 ) ); }
		$old = (string) $request->get_param( 'old_content' ); $new = (string) $request->get_param( 'new_content' );
		if ( '' === $old || strlen( $old ) > 20000 || strlen( $new ) > 20000 ) { return new WP_Error( 'animeoid_control_builder_patch_bounds', 'old_content must be non-empty and patch strings are limited to 20 KB.', array( 'status' => 400 ) ); }
		$state = $this->builder_state( $post );
  if ( in_array( $state['builder'], array( 'bricks', 'breakdance', 'beaver_builder' ), true ) || metadata_exists( 'post', $id, 'extend_builder' ) || get_post_meta( $id, '_seedprod_page', true ) ) { return new WP_Error( 'animeoid_control_native_builder_required', 'Use get_builder_document and save_builder_document for the complete native document. Unsupported licensed adapters remain blocked.', array( 'status' => 409 ) ); }
		$expected = strtolower( trim( (string) $request->get_param( 'expected_fingerprint' ) ) );
		if ( ! preg_match( '/^[a-f0-9]{64}$/', $expected ) || ! hash_equals( $state['fingerprint'], $expected ) ) { return new WP_Error( 'animeoid_control_builder_stale', 'Builder content changed after it was read.', array( 'status' => 409, 'current_fingerprint' => $state['fingerprint'] ) ); }
		if ( ! filter_var( $request->get_param( 'confirm' ), FILTER_VALIDATE_BOOLEAN ) ) { return new WP_Error( 'animeoid_control_confirmation_required', 'Set confirm=true after reviewing the builder patch.', array( 'status' => 409 ) ); }
		$replace_all = filter_var( $request->get_param( 'replace_all' ), FILTER_VALIDATE_BOOLEAN );
		$result = $this->builder_replace_value( $state['value'], $old, $new, $replace_all );
		if ( is_wp_error( $result ) ) { return $result; }
		if ( 0 === $result['count'] ) { return new WP_Error( 'animeoid_control_builder_no_match', 'old_content was not found.', array( 'status' => 409 ) ); }
		if ( ! $replace_all && 1 !== $result['count'] ) { return new WP_Error( 'animeoid_control_builder_multiple_matches', 'old_content matched more than once. Add context or set replace_all=true.', array( 'status' => 409, 'matches' => $result['count'] ) ); }
		if ( 'post_content' === $state['storage'] ) {
			$updated = wp_update_post( array( 'ID' => $id, 'post_content' => wp_slash( (string) $result['value'] ) ), true ); if ( is_wp_error( $updated ) ) { return $updated; }
		} else {
   $elements = 'elementor' === $state['builder'] && is_string( $result['value'] ) ? json_decode( $result['value'], true ) : null;
   if ( 'elementor' === $state['builder'] && class_exists( '\\Elementor\\Plugin' ) ) {
    $document = \Elementor\Plugin::$instance->documents->get( $id );
    if ( ! $document || ! is_array( $elements ) || ! $document->save( array( 'elements' => $elements ) ) ) { return new WP_Error( 'animeoid_control_builder_save', 'Elementor could not save this document through its native API.', array( 'status' => 409 ) ); }
   } else {
    // WordPress unslashes metadata on input; preserve JSON escapes and nested string data.
    update_post_meta( $id, $state['storage'], wp_slash( $result['value'] ) );
   }
   $saved = get_post_meta( $id, $state['storage'], true );
   $wanted = $result['value'];
   if ( 'elementor' === $state['builder'] && is_string( $saved ) && is_string( $wanted ) ) { $saved = json_decode( $saved, true ); $wanted = json_decode( $wanted, true ); }
   if ( $saved !== $wanted ) {
    update_post_meta( $id, $state['storage'], wp_slash( $state['value'] ) );
    return new WP_Error( 'animeoid_control_builder_verify', 'Builder storage did not preserve the reviewed patch. Original metadata was restored; inspect native builder caches before retrying.', array( 'status' => 409 ) );
   }
   clean_post_cache( $id );
		}
		$this->audit->record( 'patch_builder_content', 'post', $id, 'success', 'Builder content patched with stale-state protection.', array( 'builder' => $state['builder'], 'storage' => $state['storage'], 'replacements' => $result['count'] ), $this->request_id( $request ) );
		return rest_ensure_response( array( 'post_id' => $id, 'builder' => $state['builder'], 'storage' => $state['storage'], 'replacements' => $result['count'], 'fingerprint' => $this->builder_state( get_post( $id ) )['fingerprint'] ) );
	}

	/* --------------------------------------------------------------------- */
	/* Optional AI provider configured in WordPress                                  */
	/* --------------------------------------------------------------------- */

	public function ai_provider_status(): WP_REST_Response {
		return rest_ensure_response( $this->article_engine_provider_status() + array( 'image_generation' => self::ai_image_ready() ) );
	}

	/** Whether the WordPress AI Client (WordPress 7.0+) has a provider the site owner configured for text. */
	public function article_engine_provider_ready(): bool {
		return self::ai_text_ready();
	}

	/** Non-secret readiness metadata. Credentials are managed by WordPress core, never by this plugin. */
	public function article_engine_provider_status(): array {
		return array(
			'configured' => self::ai_text_ready(),
			'provider' => 'WordPress AI Client',
			'available' => function_exists( 'wp_ai_client_prompt' ),
			'api_key_exposed' => false,
			'interactive_article_engine_requires_provider' => false,
			'purpose' => 'Optional: unattended/background generation uses the AI provider configured in WordPress (Settings). Interactive use hands generation to the connected assistant.',
		);
	}

	/** Run one bounded article-engine chat completion through the AI provider configured in WordPress. */
	public function article_engine_chat( string $system, string $prompt ) {
		if ( strlen( $system ) + strlen( $prompt ) > self::MAX_AI_PROMPT_BYTES * 3 ) {
			return new WP_Error( 'animoid_article_ai_bounds', 'Article Engine AI input is too large.', array( 'status' => 413 ) );
		}
		return $this->ai_chat( $system, $prompt );
	}

	public function generate_ai_content( WP_REST_Request $request ) {
		$mode = sanitize_key( (string) ( $request->get_param( 'mode' ) ?: 'article' ) );
		if ( ! in_array( $mode, array( 'article','improve','meta_description' ), true ) ) { return new WP_Error( 'animeoid_control_ai_mode', 'mode must be article, improve, or meta_description.', array( 'status' => 400 ) ); }
		$prompt = (string) $request->get_param( 'prompt' );
		$source = (string) $request->get_param( 'source_text' );
		if ( '' === trim( $prompt ) && 'improve' !== $mode ) { return new WP_Error( 'animeoid_control_ai_prompt', 'prompt is required.', array( 'status' => 400 ) ); }
		if ( 'improve' === $mode && '' === trim( $source ) ) { return new WP_Error( 'animeoid_control_ai_source', 'source_text is required for improvement.', array( 'status' => 400 ) ); }
		if ( strlen( $prompt ) + strlen( $source ) > self::MAX_AI_PROMPT_BYTES ) { return new WP_Error( 'animeoid_control_ai_bounds', 'AI input is limited to 40 KB.', array( 'status' => 413 ) ); }
		$system = 'You are an editorial assistant for a WordPress site. Return only the requested content. Never claim publication occurred.';
		if ( 'meta_description' === $mode ) { $system .= ' Produce one natural SEO meta description, normally 120-160 characters, with no quotation marks.'; }
		if ( 'improve' === $mode ) { $prompt = "Improve the following content while preserving factual meaning and HTML structure where present.\n\nInstructions: " . $prompt . "\n\nCONTENT:\n" . $source; }
		$fingerprint = hash( 'sha256', wp_json_encode( array( 'mode' => $mode, 'system' => $system, 'prompt' => $prompt ) ) );
		if ( $request->has_param( 'assistant_output' ) ) {
			$expected = strtolower( trim( (string) $request->get_param( 'request_fingerprint' ) ) );
			if ( ! preg_match( '/^[a-f0-9]{64}$/', $expected ) || ! hash_equals( $fingerprint, $expected ) ) {
				return new WP_Error( 'animeoid_control_ai_handoff_stale', 'The assistant response does not match this exact writing request. Prepare the request again.', array( 'status' => 409 ) );
			}
			$result = (string) $request->get_param( 'assistant_output' );
			$max_bytes = 'meta_description' === $mode ? 320 : self::MAX_AI_RESPONSE_BYTES;
			if ( '' === trim( $result ) || strlen( $result ) > $max_bytes ) { return new WP_Error( 'animeoid_control_ai_output_bounds', 'Assistant output is empty or exceeds the mode’s size limit.', array( 'status' => 413 ) ); }
			if ( 'meta_description' === $mode ) { $result = sanitize_text_field( $result ); }
			if ( '' === trim( $result ) ) { return new WP_Error( 'animeoid_control_ai_output_empty', 'Assistant output has no usable text after validation.', array( 'status' => 400 ) ); }
			$this->audit->record( 'generate_ai_content', 'ai', 0, 'success', 'Connected assistant returned bounded content for editorial review.', array( 'mode' => $mode, 'bytes' => strlen( $result ), 'source' => 'connected_assistant' ), $this->request_id( $request ) );
			return rest_ensure_response( array( 'mode' => $mode, 'content' => $result, 'generated' => true, 'published' => false, 'saved' => false, 'requires_review' => true, 'generation_source' => 'connected_assistant' ) );
		}
		if ( ! self::ai_text_ready() ) {
			return rest_ensure_response( array( 'mode' => $mode, 'generated' => false, 'published' => false, 'assistant_request' => array( 'system' => $system, 'prompt' => $prompt, 'request_fingerprint' => $fingerprint, 'max_output_bytes' => 'meta_description' === $mode ? 320 : self::MAX_AI_RESPONSE_BYTES ), 'next_step' => 'Use the connected assistant to write the requested content, then call again with the same arguments, assistant_output and request_fingerprint. Review before saving with a separate content tool.' ) );
		}
		$result = $this->ai_chat( $system, $prompt ); if ( is_wp_error( $result ) ) { return $result; }
		$this->audit->record( 'generate_ai_content', 'ai', 0, 'success', 'WordPress AI Client returned content.', array( 'mode' => $mode, 'bytes' => strlen( $result ) ), $this->request_id( $request ) );
		return rest_ensure_response( array( 'mode' => $mode, 'content' => $result, 'generated' => true, 'published' => false ) );
	}

	public function generate_ai_image( WP_REST_Request $request ) {
		$prompt = trim( (string) $request->get_param( 'prompt' ) );
		if ( '' === $prompt || strlen( $prompt ) > 8000 ) { return new WP_Error( 'animeoid_control_ai_prompt', 'Image prompt must contain 1–8000 bytes.', array( 'status' => 400 ) ); }
		$size = sanitize_text_field( (string) ( $request->get_param( 'size' ) ?: '1024x1024' ) );
		if ( ! preg_match( '/^\d{2,4}x\d{2,4}$/', $size ) ) { return new WP_Error( 'animeoid_control_ai_image_size', 'size must look like 1024x1024.', array( 'status' => 400 ) ); }
		$size_parts = array_map( 'intval', explode( 'x', $size ) );
		if ( min( $size_parts ) < 256 || max( $size_parts ) > 2048 ) { return new WP_Error( 'animeoid_control_ai_image_size_bounds', 'Each image dimension must be between 256 and 2048 pixels.', array( 'status' => 400 ) ); }
		$title = sanitize_text_field( (string) ( $request->get_param( 'title' ) ?: 'AI generated image' ) );
		$alt = sanitize_text_field( (string) $request->get_param( 'alt_text' ) );
		$webp = filter_var( $request->get_param( 'convert_to_webp' ), FILTER_VALIDATE_BOOLEAN );
		$fingerprint = hash( 'sha256', wp_json_encode( array( $prompt, $size, $title, $alt, $webp ) ) );
		$assistant_url = trim( (string) $request->get_param( 'assistant_image_url' ) );
		$assistant_b64 = trim( (string) $request->get_param( 'assistant_image_base64' ) );
		$assistant_upload = strtolower( trim( (string) $request->get_param( 'assistant_upload_id' ) ) );
		if ( '' !== $assistant_url || '' !== $assistant_b64 || '' !== $assistant_upload ) {
			if ( ! filter_var( $request->get_param( 'confirm_import' ), FILTER_VALIDATE_BOOLEAN ) || ! filter_var( $request->get_param( 'import_to_media' ), FILTER_VALIDATE_BOOLEAN ) ) { return new WP_Error( 'animeoid_control_image_import_confirmation', 'Confirm image import and set import_to_media=true.', array( 'status' => 409 ) ); }
			if ( ! current_user_can( 'upload_files' ) ) { return new WP_Error( 'animeoid_control_image_upload_forbidden', 'Media upload permission required.', array( 'status' => 403 ) ); }
			$expected = strtolower( trim( (string) $request->get_param( 'request_fingerprint' ) ) );
			if ( ! preg_match( '/^[a-f0-9]{64}$/', $expected ) || ! hash_equals( $fingerprint, $expected ) ) { return new WP_Error( 'animeoid_control_image_handoff_stale', 'The image does not match the prepared request.', array( 'status' => 409 ) ); }
			if ( (int) ( '' !== $assistant_url ) + (int) ( '' !== $assistant_b64 ) + (int) ( '' !== $assistant_upload ) !== 1 ) { return new WP_Error( 'animeoid_control_image_source_ambiguous', 'Provide exactly one image URL, base64 source or completed upload ID.', array( 'status' => 400 ) ); }
			$completed_media = null;
			if ( '' !== $assistant_url ) {
				if ( 'https' !== wp_parse_url( $assistant_url, PHP_URL_SCHEME ) ) { return new WP_Error( 'animeoid_control_image_https', 'Only HTTPS image URLs are allowed.', array( 'status' => 400 ) ); }
				$completed_media = $this->rest->completed_ai_image_from_url( $assistant_url, $fingerprint );
				if ( is_wp_error( $completed_media ) ) { return $completed_media; }
			}
			if ( '' !== $assistant_upload || is_array( $completed_media ) ) {
				$media = is_array( $completed_media ) ? $completed_media : $this->rest->completed_ai_image_upload( $assistant_upload, $fingerprint );
				if ( is_wp_error( $media ) ) { return $media; }
				if ( (string) ( $media['title'] ?? '' ) !== $title || (string) ( $media['alt_text'] ?? '' ) !== $alt || ( $webp && 'image/webp' !== ( $media['mime_type'] ?? '' ) ) ) { return new WP_Error( 'animeoid_control_image_handoff_stale', 'Upload metadata does not match the prepared image request.', array( 'status' => 409 ) ); }
				$this->audit->record( 'generate_ai_image_handoff', 'media', (int) $media['id'], 'success', 'Verified request-bound assistant upload accepted without copying or URL fetch.', array( 'origin' => 'connected_assistant', 'upload_id' => $assistant_upload ), $this->request_id( $request ) );
				return rest_ensure_response( array( 'generated_by' => 'connected_assistant', 'imported' => true, 'reused_completed_upload' => true, 'media' => $media, 'published' => false ) );
			}
			$upload = new WP_REST_Request( 'POST', '/animeoid-control/v1/internal-ai-image' );
			$upload->set_param( 'title', $title ); $upload->set_param( 'alt_text', $alt ); $upload->set_param( 'convert_to_webp', $webp );
			if ( '' !== $assistant_url ) {
				if ( 'https' !== wp_parse_url( $assistant_url, PHP_URL_SCHEME ) ) { return new WP_Error( 'animeoid_control_image_https', 'Only HTTPS image URLs are allowed.', array( 'status' => 400 ) ); }
				$upload->set_param( 'image_url', esc_url_raw( $assistant_url ) );
				$import = $this->rest->upload_media_from_url( $upload );
			} else {
				if ( strlen( $assistant_b64 ) > 1398112 || false === base64_decode( $assistant_b64, true ) ) { return new WP_Error( 'animeoid_control_image_base64', 'Invalid or oversized encoded image (1 MB decoded limit).', array( 'status' => 413 ) ); }
				$mime = sanitize_mime_type( (string) $request->get_param( 'assistant_image_mime' ) );
				if ( ! in_array( $mime, array( 'image/png', 'image/jpeg', 'image/webp' ), true ) ) { return new WP_Error( 'animeoid_control_image_mime', 'Only PNG, JPEG and WebP image data are supported.', array( 'status' => 400 ) ); }
				$extension = 'image/jpeg' === $mime ? 'jpg' : ( 'image/webp' === $mime ? 'webp' : 'png' );
				$upload->set_param( 'data_base64', $assistant_b64 ); $upload->set_param( 'mime_type', $mime );
				$upload->set_param( 'filename', 'animeoid-assistant-' . time() . '.' . $extension );
				$import = $this->rest->upload_media_from_base64( $upload );
			}
			if ( is_wp_error( $import ) ) { return $import; }
			$this->audit->record( 'generate_ai_image_handoff', 'media', 0, 'success', 'Owner-confirmed assistant image imported to media.', array( 'origin' => 'connected_assistant' ), $this->request_id( $request ) );
			return rest_ensure_response( array( 'generated_by' => 'connected_assistant', 'imported' => true, 'media' => $import instanceof WP_REST_Response ? $import->get_data() : $import, 'published' => false ) );
		}
		$paused = Animeoid_Control_Security::paused_error(); if ( $paused ) { return $paused; }
		if ( ! self::ai_image_ready() ) {
			$this->rest->remember_ai_image_request( $fingerprint, $title, $alt, $webp );
			return rest_ensure_response( array( 'generated' => false, 'imported' => false, 'published' => false, 'assistant_request' => array( 'prompt' => $prompt, 'size' => $size, 'request_fingerprint' => $fingerprint, 'chunked_upload' => array( 'ai_request_fingerprint' => $fingerprint, 'title' => $title, 'alt_text' => $alt, 'convert_to_webp' => $webp ), 'chunked_upload_max_bytes' => 10 * 1024 * 1024, 'completion_receipt_seconds' => 600, 'cached_client_upload' => array( 'title' => $title, 'alt_text' => $alt, 'convert_to_webp' => $webp ), 'cached_client_finish_field' => 'assistant_image_url', 'instruction' => 'For clients with older tool definitions: prepare this request, start begin_media_upload within ten minutes with the exact cached_client_upload metadata, upload chunks and complete, then finish within ten minutes using assistant_image_url set to the exact URL returned by completion, with the same prepared arguments, request_fingerprint and explicit import confirmation. The server reuses the verified attachment without fetching that URL. Concurrent requests with identical upload metadata bind to the most recent preparation; older requests are rejected. For clients with the new fields, generate a real image externally. For images larger than 1 MB, call begin_media_upload with ai_request_fingerprint set to this request fingerprint and the same title, alt_text and convert_to_webp, upload chunks, complete, then submit assistant_upload_id within ten minutes. Smaller images may use PNG/JPEG/WebP base64 or a fetchable HTTPS URL. Keep the prepared arguments unchanged and explicitly confirm import.' ), 'requires_image_creation' => true, 'provider_config_url' => admin_url( 'options-general.php' ) ) );
		}

		try { $file = wp_ai_client_prompt( $prompt . ( $size ? "\n\nImage size: " . $size : '' ) )->generate_image(); }
		catch ( Throwable $e ) { $file = new WP_Error( 'animeoid_control_ai_image_failed', 'The WordPress AI Client could not generate the image.' ); }
		if ( is_wp_error( $file ) ) { return new WP_Error( 'animeoid_control_ai_image_failed', 'The WordPress AI Client could not generate the image: ' . $file->get_error_message(), array( 'status' => 502 ) ); }
		$url = esc_url_raw( (string) ( $file->getUrl() ?? '' ) ); $b64 = (string) ( $file->getBase64Data() ?? '' );
		if ( '' === $url && '' === $b64 ) { return new WP_Error( 'animeoid_control_ai_image_empty', 'Image provider returned no image data.', array( 'status' => 502 ) ); }
		$out = array( 'generated' => true, 'imported' => false, 'url' => $url, 'revised_prompt' => '' );
		if ( filter_var( $request->get_param( 'import_to_media' ), FILTER_VALIDATE_BOOLEAN ) ) {
			$upload = new WP_REST_Request( 'POST', '/animeoid-control/v1/internal-ai-image' );
			$upload->set_param( 'title', sanitize_text_field( (string) ( $request->get_param( 'title' ) ?: 'AI generated image' ) ) );
			$upload->set_param( 'alt_text', sanitize_text_field( (string) $request->get_param( 'alt_text' ) ) );
			$upload->set_param( 'convert_to_webp', filter_var( $request->get_param( 'convert_to_webp' ), FILTER_VALIDATE_BOOLEAN ) );
			if ( $url ) { $upload->set_param( 'image_url', $url ); $import = $this->rest->upload_media_from_url( $upload ); }
			elseif ( $b64 && strlen( $b64 ) <= 1400000 ) { $upload->set_param( 'data_base64', $b64 ); $upload->set_param( 'mime_type', 'image/png' ); $upload->set_param( 'filename', 'animeoid-ai-' . time() . '.png' ); $import = $this->rest->upload_media_from_base64( $upload ); }
			else { $import = new WP_Error( 'animeoid_control_ai_image_import', 'The provider did not return an importable public URL or bounded base64 image.', array( 'status' => 502 ) ); }
			if ( is_wp_error( $import ) ) { $out['import_error'] = $import->get_error_message(); }
			else { $out['imported'] = true; $out['media'] = $import instanceof WP_REST_Response ? $import->get_data() : $import; }
		}
		$this->audit->record( 'generate_ai_image', 'ai', 0, 'success', 'WordPress AI Client returned an image.', array( 'imported' => $out['imported'] ), $this->request_id( $request ) );
		return rest_ensure_response( $out );
	}

	/* --------------------------------------------------------------------- */
	/* Draft-only AI autoblog                                                 */
	/* --------------------------------------------------------------------- */

	public function autoblog_add_topics( WP_REST_Request $request ) {
		$topics = $request->get_param( 'topics' ); if ( ! is_array( $topics ) || empty( $topics ) ) { return new WP_Error( 'animeoid_control_autoblog_topics', 'topics must be a non-empty array.', array( 'status' => 400 ) ); }
		// Reject an unsupported unattended schedule before enqueuing any items or cron events.
		foreach ( $topics as $candidate ) {
			if ( is_array( $candidate ) && ! empty( $candidate['scheduled_at'] ) ) {
				if ( ! self::ai_text_ready() ) {
					return new WP_Error( 'animeoid_control_autoblog_schedule_provider_required', 'Unattended scheduled generation needs an text provider configured in WordPress. Unscheduled assistant-assisted drafts remain available.', array( 'status' => 409 ) );
				}
			}
		}
		$items = $this->autoblog_items(); $added = array();
		foreach ( array_slice( $topics, 0, 10 ) as $entry ) {
			if ( count( $items ) >= self::MAX_AUTOBLOG_TOPICS ) { break; }
			$entry = is_array( $entry ) ? $entry : array( 'topic' => (string) $entry ); $topic = sanitize_text_field( (string) ( $entry['topic'] ?? '' ) ); if ( '' === $topic ) { continue; }
			$id = strtolower( wp_generate_uuid4() ); $scheduled_at = isset( $entry['scheduled_at'] ) ? strtotime( (string) $entry['scheduled_at'] ) : 0; if ( $scheduled_at && $scheduled_at < time() + 60 ) { $scheduled_at = time() + 60; }
			$items[ $id ] = array( 'id' => $id, 'topic' => $topic, 'instructions' => sanitize_textarea_field( (string) ( $entry['instructions'] ?? '' ) ), 'post_type' => in_array( $entry['post_type'] ?? 'post', array( 'post','page' ), true ) ? ( $entry['post_type'] ?? 'post' ) : 'post', 'status' => 'queued', 'created_at' => gmdate( DATE_ATOM ), 'scheduled_at' => $scheduled_at ?: 0, 'creator_id' => get_current_user_id(), 'draft_id' => 0, 'last_error' => '' );
			if ( $scheduled_at ) { wp_schedule_single_event( $scheduled_at, 'animeoid_control_autoblog_run', array( $id ) ); }
			$added[] = $items[ $id ];
		}
		$this->save_autoblog_items( $items );
		$this->audit->record( 'autoblog_add_topics', 'editorial_job', 0, 'success', 'Draft-only AI autoblog topics queued.', array( 'added' => count( $added ) ), $this->request_id( $request ) );
		return rest_ensure_response( array( 'added' => $added, 'total' => count( $items ), 'publication_policy' => 'draft_only' ) );
	}

	public function autoblog_list_topics( WP_REST_Request $request ): WP_REST_Response {
		$limit = max( 1, min( 50, absint( $request->get_param( 'limit' ) ?: 25 ) ) ); return rest_ensure_response( array( 'items' => array_slice( array_values( $this->autoblog_items() ), 0, $limit ), 'publication_policy' => 'draft_only' ) );
	}

	public function autoblog_remove_topic( WP_REST_Request $request ) {
		$id = sanitize_text_field( (string) $request->get_param( 'id' ) ); $items = $this->autoblog_items(); if ( ! isset( $items[ $id ] ) ) { return rest_ensure_response( array( 'removed' => false, 'unchanged' => true ) ); }
		if ( ! empty( $items[ $id ]['scheduled_at'] ) ) { wp_unschedule_event( (int) $items[ $id ]['scheduled_at'], 'animeoid_control_autoblog_run', array( $id ) ); }
		unset( $items[ $id ] ); $this->save_autoblog_items( $items ); return rest_ensure_response( array( 'removed' => true, 'id' => $id ) );
	}

	public function autoblog_run_once( WP_REST_Request $request ) {
		if ( ! filter_var( $request->get_param( 'confirm' ), FILTER_VALIDATE_BOOLEAN ) ) { return new WP_Error( 'animeoid_control_confirmation_required', 'Set confirm=true to generate a draft from the queued AI topic.', array( 'status' => 409 ) ); }
		$id = sanitize_text_field( (string) $request->get_param( 'id' ) );
		$items = $this->autoblog_items();
		if ( '' === $id ) { foreach ( $items as $key => $item ) { if ( 'queued' === ( $item['status'] ?? '' ) ) { $id = $key; break; } } }
		if ( ! isset( $items[ $id ] ) ) { return new WP_Error( 'animeoid_control_autoblog_not_found', 'Queued topic not found.', array( 'status' => 404 ) ); }
		if ( ! empty( $items[ $id ]['draft_id'] ) ) { return rest_ensure_response( array( 'id' => $id, 'status' => 'complete', 'draft_id' => $items[ $id ]['draft_id'], 'unchanged' => true ) ); }
		$prompt = $this->autoblog_prompt( $items[ $id ] );
		$fingerprint = $this->autoblog_fingerprint( $id, $items[ $id ], $prompt );
		if ( $request->has_param( 'assistant_output' ) ) {
			$expected = strtolower( (string) $request->get_param( 'request_fingerprint' ) );
			if ( ! preg_match( '/^[a-f0-9]{64}$/', $expected ) || ! hash_equals( $fingerprint, $expected ) ) { return new WP_Error( 'animeoid_control_autoblog_stale', 'The queued topic changed since preparation.', array( 'status' => 409 ) ); }
			$output = (string) $request->get_param( 'assistant_output' );
			if ( strlen( $output ) < 100 || strlen( $output ) > 200000 ) { return new WP_Error( 'animeoid_control_autoblog_output_bounds', 'Draft HTML must be 100–200000 bytes.', array( 'status' => 413 ) ); }
			$output = wp_kses_post( $output );
			if ( '' === trim( wp_strip_all_tags( $output ) ) ) { return new WP_Error( 'animeoid_control_autoblog_output_empty', 'Draft has no usable text.', array( 'status' => 400 ) ); }
			return $this->run_autoblog_item( $id, true, $output );
		}
		if ( ! self::ai_text_ready() ) {
			return rest_ensure_response( array( 'id' => $id, 'status' => 'awaiting_assistant', 'draft_created' => false, 'assistant_request' => array( 'system' => 'Write original, factually defensible WordPress draft HTML. Do not fabricate sources or say it is published.', 'prompt' => $prompt, 'request_fingerprint' => $fingerprint ), 'next_step' => 'Provide assistant_output and request_fingerprint in an unchanged confirmed call to save a draft.' ) );
		}
		return $this->run_autoblog_item( $id, true );
	}

	public function cron_autoblog_run( string $id ): void {
		if ( Animeoid_Control_Security::background_paused( 'animeoid_control_autoblog_run', array( $id ) ) ) {
			$items = $this->autoblog_items(); $id = sanitize_text_field( $id );
			if ( isset( $items[ $id ] ) && empty( $items[ $id ]['draft_id'] ) ) { $items[ $id ]['status'] = 'queued'; $items[ $id ]['last_error'] = 'Waiting: AI access is paused by the site owner.'; $this->save_autoblog_items( $items ); }
			return;
		}
		$id     = sanitize_text_field( $id );
		$result = $this->run_autoblog_item( $id, false );
		// 1.8.2: when the AI provider cannot be reached (network down, provider outage), the topic waits and is retried
		// later instead of failing: 15 and 30 minutes, then 1, 2, 4 and 8 hours. After that it stays failed for the owner.
		if ( is_wp_error( $result ) && 'animeoid_control_ai_failed' === $result->get_error_code() ) {
			$items = $this->autoblog_items();
			if ( isset( $items[ $id ] ) && empty( $items[ $id ]['draft_id'] ) ) {
				$n = (int) ( $items[ $id ]['network_retries'] ?? 0 ) + 1;
				if ( $n <= 6 ) {
					$delay = min( 8 * HOUR_IN_SECONDS, 15 * MINUTE_IN_SECONDS * ( 2 ** ( $n - 1 ) ) );
					$items[ $id ]['status']          = 'queued';
					$items[ $id ]['network_retries'] = $n;
					$items[ $id ]['last_error']      = sprintf( 'Waiting: the AI provider could not be reached. Retry %1$d of 6 at %2$s.', $n, wp_date( 'Y-m-d H:i', time() + $delay ) );
					$this->save_autoblog_items( $items );
					if ( ! wp_next_scheduled( 'animeoid_control_autoblog_run', array( $id ) ) ) { wp_schedule_single_event( time() + $delay, 'animeoid_control_autoblog_run', array( $id ) ); }
				}
			}
		}
	}

	/* --------------------------------------------------------------------- */
	/* WordPress multisite fleet                                              */
	/* --------------------------------------------------------------------- */

	public function fleet_status( WP_REST_Request $request ): WP_REST_Response {
		if ( ! is_multisite() ) { return rest_ensure_response( array( 'mode' => 'single_site', 'network' => false, 'site_count' => 1, 'items' => array( array( 'blog_id' => get_current_blog_id(), 'url' => home_url( '/' ), 'name' => get_bloginfo( 'name' ), 'wordpress' => get_bloginfo( 'version' ) ) ) ) ); }
		if ( ! current_user_can( 'manage_network' ) ) { return rest_ensure_response( array( 'mode' => 'multisite', 'network' => true, 'authorized' => false ) ); }
		$limit = max( 1, min( 100, absint( $request->get_param( 'limit' ) ?: 50 ) ) ); $offset = max( 0, absint( $request->get_param( 'offset' ) ?: 0 ) ); $sites = get_sites( array( 'number' => $limit, 'offset' => $offset, 'orderby' => 'id' ) ); $items = array();
		foreach ( $sites as $site ) { $items[] = array( 'blog_id' => (int) $site->blog_id, 'domain' => $site->domain, 'path' => $site->path, 'public' => (bool) $site->public, 'archived' => (bool) $site->archived, 'spam' => (bool) $site->spam, 'deleted' => (bool) $site->deleted ); }
		return rest_ensure_response( array( 'mode' => 'multisite', 'network' => true, 'authorized' => true, 'items' => $items, 'limit' => $limit, 'offset' => $offset ) );
	}

	public function run_fleet_health( WP_REST_Request $request ) {
		if ( ! is_multisite() ) { return rest_ensure_response( array( 'items' => array( $this->local_health_row( get_current_blog_id() ) ) ) ); }
		if ( ! current_user_can( 'manage_network' ) ) { return new WP_Error( 'animeoid_control_network_forbidden', 'Network administration capability is required.', array( 'status' => 403 ) ); }
		$ids = $request->get_param( 'site_ids' ); $ids = is_array( $ids ) && $ids ? array_slice( array_values( array_unique( array_map( 'absint', $ids ) ) ), 0, 20 ) : array_map( static fn( $s ) => (int) $s->blog_id, get_sites( array( 'number' => 20, 'orderby' => 'id' ) ) ); $items = array();
		foreach ( $ids as $id ) { if ( ! get_site( $id ) ) { continue; } switch_to_blog( $id ); $items[] = $this->local_health_row( $id ); restore_current_blog(); }
		return rest_ensure_response( array( 'items' => $items, 'read_only' => true ) );
	}

	/* --------------------------------------------------------------------- */
	/* Deeper conditional WooCommerce                                        */
	/* --------------------------------------------------------------------- */

	public function woocommerce_search_products( WP_REST_Request $request ) {
		if ( ! function_exists( 'wc_get_products' ) ) { return new WP_Error( 'animeoid_control_woocommerce_unavailable', 'WooCommerce is not active.', array( 'status' => 404 ) ); }
		$args = array( 'limit' => max( 1, min( 50, absint( $request->get_param( 'limit' ) ?: 20 ) ) ), 'return' => 'objects', 'status' => array( 'publish','draft','pending','private' ) );
		if ( $request->get_param( 'search' ) ) { $args['s'] = sanitize_text_field( (string) $request->get_param( 'search' ) ); }
		if ( $request->get_param( 'sku' ) ) { $args['sku'] = sanitize_text_field( (string) $request->get_param( 'sku' ) ); }
		if ( $request->get_param( 'category' ) ) { $args['category'] = array( sanitize_title( (string) $request->get_param( 'category' ) ) ); }
		$items = array_map( array( $this, 'woo_product_row' ), wc_get_products( $args ) ); return rest_ensure_response( array( 'items' => $items ) );
	}

	public function woocommerce_list_categories( WP_REST_Request $request ) {
		if ( ! taxonomy_exists( 'product_cat' ) ) { return new WP_Error( 'animeoid_control_woocommerce_unavailable', 'WooCommerce product categories are unavailable.', array( 'status' => 404 ) ); }
		$terms = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false, 'number' => max( 1, min( 100, absint( $request->get_param( 'limit' ) ?: 50 ) ) ), 'search' => sanitize_text_field( (string) $request->get_param( 'search' ) ) ) ); if ( is_wp_error( $terms ) ) { return $terms; }
		return rest_ensure_response( array( 'items' => array_map( static fn( $t ) => array( 'id' => $t->term_id, 'name' => $t->name, 'slug' => $t->slug, 'parent' => $t->parent, 'count' => $t->count ), $terms ) ) );
	}

	public function woocommerce_create_category( WP_REST_Request $request ) {
		if ( ! taxonomy_exists( 'product_cat' ) ) { return new WP_Error( 'animeoid_control_woocommerce_unavailable', 'WooCommerce product categories are unavailable.', array( 'status' => 404 ) ); }
		$name = sanitize_text_field( (string) $request->get_param( 'name' ) ); if ( '' === $name ) { return new WP_Error( 'animeoid_control_category_name', 'name is required.', array( 'status' => 400 ) ); }
		$gate = $this->confirm_and_approve( $request, 'woocommerce_create_category', array( 'name' => $name, 'slug' => sanitize_title( (string) $request->get_param( 'slug' ) ), 'parent' => absint( $request->get_param( 'parent' ) ) ) ); if ( is_wp_error( $gate ) ) { return $gate; }
		$result = wp_insert_term( $name, 'product_cat', array( 'slug' => sanitize_title( (string) $request->get_param( 'slug' ) ), 'parent' => absint( $request->get_param( 'parent' ) ), 'description' => sanitize_textarea_field( (string) $request->get_param( 'description' ) ) ) ); if ( is_wp_error( $result ) ) { return $result; }
		$this->audit->record( 'woocommerce_create_category', 'product_cat', $result['term_id'], 'success', 'WooCommerce product category created.', array(), $this->request_id( $request ) ); return rest_ensure_response( get_term( $result['term_id'], 'product_cat' ) );
	}

	public function woocommerce_update_category( WP_REST_Request $request ) {
		$id = absint( $request->get_param( 'id' ) ); $term = get_term( $id, 'product_cat' ); if ( ! $term || is_wp_error( $term ) ) { return new WP_Error( 'animeoid_control_category_not_found', 'Product category not found.', array( 'status' => 404 ) ); }
		$gate = $this->confirm_and_approve( $request, 'woocommerce_update_category', array( 'id' => $id, 'before' => array( 'name' => $term->name, 'slug' => $term->slug, 'parent' => $term->parent ) ) ); if ( is_wp_error( $gate ) ) { return $gate; }
		$args = array(); foreach ( array( 'name','description' ) as $k ) { if ( $request->has_param( $k ) ) { $args[ $k ] = 'description' === $k ? sanitize_textarea_field( (string) $request->get_param( $k ) ) : sanitize_text_field( (string) $request->get_param( $k ) ); } } if ( $request->has_param( 'slug' ) ) { $args['slug'] = sanitize_title( (string) $request->get_param( 'slug' ) ); } if ( $request->has_param( 'parent' ) ) { $args['parent'] = absint( $request->get_param( 'parent' ) ); }
		$result = wp_update_term( $id, 'product_cat', $args ); if ( is_wp_error( $result ) ) { return $result; } return rest_ensure_response( get_term( $id, 'product_cat' ) );
	}

	public function woocommerce_list_variations( WP_REST_Request $request ) {
		if ( ! function_exists( 'wc_get_product' ) ) { return new WP_Error( 'animeoid_control_woocommerce_unavailable', 'WooCommerce is not active.', array( 'status' => 404 ) ); }
		$product = wc_get_product( absint( $request->get_param( 'product_id' ) ) ); if ( ! $product || ! $product->is_type( 'variable' ) ) { return new WP_Error( 'animeoid_control_variable_product', 'Choose a variable WooCommerce product.', array( 'status' => 400 ) ); }
		$items = array(); foreach ( array_slice( $product->get_children(), 0, max( 1, min( 100, absint( $request->get_param( 'limit' ) ?: 50 ) ) ) ) as $child_id ) { $v = wc_get_product( $child_id ); if ( $v ) { $items[] = $this->woo_variation_row( $v ); } } return rest_ensure_response( array( 'product_id' => $product->get_id(), 'items' => $items ) );
	}

	public function woocommerce_update_variation( WP_REST_Request $request ) {
		if ( ! function_exists( 'wc_get_product' ) ) { return new WP_Error( 'animeoid_control_woocommerce_unavailable', 'WooCommerce is not active.', array( 'status' => 404 ) ); }
		$id = absint( $request->get_param( 'variation_id' ) ); $v = wc_get_product( $id ); if ( ! $v || ! $v->is_type( 'variation' ) ) { return new WP_Error( 'animeoid_control_variation_not_found', 'Variation not found.', array( 'status' => 404 ) ); }
		$product_id = absint( $request->get_param( 'product_id' ) ); if ( ! $product_id || $product_id !== (int) $v->get_parent_id() ) { return new WP_Error( 'animeoid_control_variation_parent', 'The variation does not belong to the supplied parent product.', array( 'status' => 409 ) ); }
		$before = $this->woo_variation_row( $v ); $gate = $this->confirm_and_approve( $request, 'woocommerce_update_variation', array( 'variation_id' => $id, 'before_hash' => hash( 'sha256', wp_json_encode( $before ) ) ) ); if ( is_wp_error( $gate ) ) { return $gate; }
		if ( $request->has_param( 'regular_price' ) ) { $v->set_regular_price( wc_format_decimal( (string) $request->get_param( 'regular_price' ) ) ); }
		if ( $request->has_param( 'sale_price' ) ) { $v->set_sale_price( wc_format_decimal( (string) $request->get_param( 'sale_price' ) ) ); }
		if ( $request->has_param( 'sku' ) ) { try { $v->set_sku( sanitize_text_field( (string) $request->get_param( 'sku' ) ) ); } catch ( Exception $e ) { return new WP_Error( 'animeoid_control_sku', $e->getMessage(), array( 'status' => 400 ) ); } }
		if ( $request->has_param( 'manage_stock' ) ) { $v->set_manage_stock( filter_var( $request->get_param( 'manage_stock' ), FILTER_VALIDATE_BOOLEAN ) ); }
		if ( $request->has_param( 'stock_quantity' ) ) { $v->set_stock_quantity( wc_stock_amount( $request->get_param( 'stock_quantity' ) ) ); }
		if ( $request->has_param( 'stock_status' ) ) { $status = sanitize_key( (string) $request->get_param( 'stock_status' ) ); if ( in_array( $status, array( 'instock','outofstock','onbackorder' ), true ) ) { $v->set_stock_status( $status ); } }
		$v->save(); $this->audit->record( 'woocommerce_update_variation', 'product_variation', $id, 'success', 'WooCommerce variation updated after owner approval.', array(), $this->request_id( $request ) ); return rest_ensure_response( $this->woo_variation_row( wc_get_product( $id ) ) );
	}

	/* --------------------------------------------------------------------- */
	/* Owner settings and admin UI                                            */
	/* --------------------------------------------------------------------- */

	/* --------------------------------------------------------------------- */
	/* Helpers                                                                */
	/* --------------------------------------------------------------------- */

	private function confirm_and_approve( WP_REST_Request $request, string $operation, array $binding ) {
		if ( ! filter_var( $request->get_param( 'confirm' ), FILTER_VALIDATE_BOOLEAN ) ) { return new WP_Error( 'animeoid_control_confirmation_required', 'Set confirm=true after reviewing this operation.', array( 'status' => 409 ) ); }
		$args = $request->get_params(); $args['_binding'] = $binding; return Animeoid_Control_Security::require_approval( $operation, $args );
	}

	private function request_id( WP_REST_Request $request ): string { return sanitize_text_field( (string) $request->get_header( 'x-animeoid-request-id' ) ); }

	private function builder_state( WP_Post $post ): array {
		$candidates = array( 'elementor' => '_elementor_data', 'bricks' => '_bricks_page_content_2', 'beaver_builder' => '_fl_builder_data', 'breakdance' => '_breakdance_data' );
		foreach ( $candidates as $builder => $key ) { if ( metadata_exists( 'post', $post->ID, $key ) ) { $value = get_post_meta( $post->ID, $key, true ); return array( 'builder' => $builder, 'storage' => $key, 'value' => $value, 'fingerprint' => hash( 'sha256', wp_json_encode( array( 'id' => $post->ID, 'storage' => $key, 'value' => $value ) ) ) ); } }
		$builder = ( str_contains( $post->post_content, '[et_pb_' ) || str_contains( $post->post_content, 'wp:divi/' ) ) ? 'divi' : ( ( str_contains( $post->post_content, '[vc_row' ) || str_contains( $post->post_content, '[vc_section' ) ) ? 'wpbakery' : 'wordpress' );
		return array( 'builder' => $builder, 'storage' => 'post_content', 'value' => $post->post_content, 'fingerprint' => hash( 'sha256', wp_json_encode( array( 'id' => $post->ID, 'storage' => 'post_content', 'modified' => $post->post_modified_gmt, 'value' => $post->post_content ) ) ) );
	}

	private function builder_serialized_text( $value ): string { if ( is_string( $value ) ) { return $value; } return (string) wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); }
	private function builder_replace_value( $value, string $old, string $new, bool $all ) {
		// Count every occurrence before mutating any value, including duplicates in one leaf.
		$matches = 0;
		$count_matches = function ( $node ) use ( &$count_matches, $old, &$matches ) {
			if ( is_string( $node ) ) { $matches += substr_count( $node, $old ); }
			elseif ( is_array( $node ) || is_object( $node ) ) { foreach ( $node as $child ) { $count_matches( $child ); } }
		};
		$count_matches( $value );
		if ( ! $all && $matches > 1 ) { return new WP_Error( 'animeoid_control_builder_multiple_matches', 'old_content matched more than once. Add context or set replace_all=true.', array( 'status' => 409, 'matches' => $matches ) ); }
		$walk = function ( $node ) use ( &$walk, $old, $new ) {
			if ( is_string( $node ) ) { return str_replace( $old, $new, $node ); }
			if ( is_object( $node ) ) { $node = clone $node; }
			if ( is_array( $node ) || is_object( $node ) ) { foreach ( $node as $key => $child ) { if ( is_array( $node ) ) { $node[ $key ] = $walk( $child ); } else { $node->{$key} = $walk( $child ); } } }
			return $node;
		};
		$updated = $walk( $value );
		if ( is_string( $value ) && $matches ) {
			json_decode( $value, true ); $was_json = JSON_ERROR_NONE === json_last_error();
			if ( $was_json ) { json_decode( $updated, true ); if ( JSON_ERROR_NONE !== json_last_error() ) { return new WP_Error( 'animeoid_control_builder_json_invalid', 'The patch would invalidate builder JSON.', array( 'status' => 409 ) ); } }
		}
		return array( 'value' => $updated, 'count' => $matches );
	}

	private function ai_chat( string $system, string $prompt ) {
		$paused = Animeoid_Control_Security::paused_error(); if ( $paused ) { return $paused; }
		if ( ! self::ai_text_ready() ) { return new WP_Error( 'animeoid_control_ai_unconfigured', 'No AI provider is configured in WordPress (requires WordPress 7.0 or later). The connected assistant can write this instead.', array( 'status' => 409 ) ); }
		try { $content = wp_ai_client_prompt( $prompt )->using_system_instruction( $system )->generate_text(); }
		catch ( Throwable $e ) { return new WP_Error( 'animeoid_control_ai_failed', 'The WordPress AI Client could not generate text.', array( 'status' => 502 ) ); }
		if ( is_wp_error( $content ) ) { return new WP_Error( 'animeoid_control_ai_failed', 'The WordPress AI Client could not generate text: ' . $content->get_error_message(), array( 'status' => 502 ) ); }
		$content = (string) $content; if ( '' === trim( $content ) ) { return new WP_Error( 'animeoid_control_ai_empty', 'The AI provider returned no usable text.', array( 'status' => 502 ) ); } return mb_substr( $content, 0, self::MAX_AI_RESPONSE_BYTES );
	}

	/** WordPress 7.0+ AI Client with a text provider configured by the site owner. */
	private static function ai_text_ready(): bool {
		if ( ! function_exists( 'wp_ai_client_prompt' ) || ( function_exists( 'wp_supports_ai' ) && ! wp_supports_ai() ) ) { return false; }
		try { return true === wp_ai_client_prompt( 'Ready?' )->is_supported_for_text_generation(); } catch ( Throwable $e ) { return false; }
	}

	/** WordPress 7.0+ AI Client with an image provider configured by the site owner. */
	private static function ai_image_ready(): bool {
		if ( ! function_exists( 'wp_ai_client_prompt' ) || ( function_exists( 'wp_supports_ai' ) && ! wp_supports_ai() ) ) { return false; }
		try { return true === wp_ai_client_prompt( 'Ready?' )->is_supported_for_image_generation(); } catch ( Throwable $e ) { return false; }
	}

	private function autoblog_items(): array { $items = get_option( self::AUTOBLOG_OPTION, array() ); return is_array( $items ) ? $items : array(); }
	private function save_autoblog_items( array $items ): void { update_option( self::AUTOBLOG_OPTION, array_slice( $items, -self::MAX_AUTOBLOG_TOPICS, null, true ), false ); }
	private function autoblog_prompt( array $item ): string {
		return 'Write a high-quality WordPress article draft about: ' . (string) $item['topic'] . ".\n" . (string) $item['instructions'] . "\nReturn accessible, original HTML suitable for the WordPress editor. Cite verifiable sources in context, never invent citations, and do not claim publication.";
	}

	private function autoblog_fingerprint( string $id, array $item, string $prompt ): string {
		return hash( 'sha256', wp_json_encode( array( $id, (int) $item['creator_id'], (string) $item['post_type'], $prompt ) ) );
	}

	private function run_autoblog_item( string $id, bool $manual, ?string $assistant_content = null ) {
		$items = $this->autoblog_items(); if ( '' === $id ) { foreach ( $items as $candidate_id => $item ) { if ( 'queued' === ( $item['status'] ?? '' ) ) { $id = $candidate_id; break; } } }
		if ( ! isset( $items[ $id ] ) ) { return new WP_Error( 'animeoid_control_autoblog_not_found', 'Queued topic not found.', array( 'status' => 404 ) ); }
		if ( ! empty( $items[ $id ]['draft_id'] ) ) { return rest_ensure_response( array( 'id' => $id, 'status' => 'complete', 'draft_id' => $items[ $id ]['draft_id'], 'unchanged' => true ) ); }
		$lock = 'animeoid_autoblog_lock_' . hash( 'sha256', $id );
		if ( ! add_option( $lock, time(), '', false ) ) { return new WP_Error( 'animeoid_control_autoblog_busy', 'This topic is already being generated. Retry after the running worker finishes.', array( 'status' => 409 ) ); }
		$previous = get_current_user_id();
		$sandboxed = false;
		try {
		// Refresh after locking: another worker may have completed before acquisition.
		$items = $this->autoblog_items();
		if ( ! isset( $items[ $id ] ) ) { return new WP_Error( 'animeoid_control_autoblog_not_found', 'Queued topic was removed.', array( 'status' => 404 ) ); }
		if ( ! empty( $items[ $id ]['draft_id'] ) ) { return rest_ensure_response( array( 'id' => $id, 'draft_id' => $items[ $id ]['draft_id'], 'unchanged' => true ) ); }
		$creator = absint( $items[ $id ]['creator_id'] ); if ( ! $creator || ! get_userdata( $creator ) ) { $items[ $id ]['status'] = 'failed'; $items[ $id ]['last_error'] = 'Creator account is unavailable.'; $this->save_autoblog_items( $items ); return new WP_Error( 'animeoid_control_autoblog_creator', 'The queued topic owner is unavailable.', array( 'status' => 409 ) ); }
		// Topics queued by a remote AI request run with the same limits as the request: no administrative powers.
		$previous = get_current_user_id(); Animeoid_Control_Remote_Sandbox::enter(); $sandboxed = true; wp_set_current_user( $creator ); kses_init();
		$type = get_post_type_object( $items[ $id ]['post_type'] );
		if ( ! $type || ! current_user_can( $type->cap->create_posts ) ) { return new WP_Error( 'animeoid_control_autoblog_permission', 'Topic creator no longer has permission to create this content.', array( 'status' => 403 ) ); }
		$prompt = $this->autoblog_prompt( $items[ $id ] );
		$content = null === $assistant_content ? $this->ai_chat( 'You create careful, original editorial drafts for Animeoid. Keep factual claims defensible and return only article HTML.', $prompt ) : $assistant_content;
		if ( is_wp_error( $content ) ) { wp_set_current_user( $previous ); $items[ $id ]['status'] = 'failed'; $items[ $id ]['last_error'] = $content->get_error_message(); $this->save_autoblog_items( $items ); return $content; }
		$content = wp_kses_post( (string) $content );
		if ( strlen( $content ) > 200000 || strlen( trim( wp_strip_all_tags( $content ) ) ) < 100 ) { return new WP_Error( 'animeoid_control_autoblog_content', 'Generated draft must contain at least 100 bytes of text and at most 200000 bytes of HTML.', array( 'status' => 422 ) ); }
		$post_id = wp_insert_post( array( 'post_type' => $items[ $id ]['post_type'], 'post_status' => 'draft', 'post_title' => $items[ $id ]['topic'], 'post_content' => wp_slash( $content ), 'post_author' => $creator ), true ); wp_set_current_user( $previous );
		if ( is_wp_error( $post_id ) ) { $items[ $id ]['status'] = 'failed'; $items[ $id ]['last_error'] = $post_id->get_error_message(); $this->save_autoblog_items( $items ); return $post_id; }
		update_post_meta( $post_id, '_animeoid_ai_draft', '1' ); update_post_meta( $post_id, '_animeoid_ai_topic_id', $id ); $items[ $id ]['status'] = 'complete'; $items[ $id ]['draft_id'] = $post_id; $items[ $id ]['completed_at'] = gmdate( DATE_ATOM ); $items[ $id ]['last_error'] = ''; $items[ $id ]['network_retries'] = 0; $this->save_autoblog_items( $items );
		$this->audit->record( 'autoblog_draft_created', 'post', $post_id, 'success', 'AI autoblog created a WordPress draft only.', array( 'topic_id' => $id, 'manual' => $manual ) ); return rest_ensure_response( array( 'id' => $id, 'status' => 'complete', 'draft_id' => $post_id, 'draft_url' => get_edit_post_link( $post_id, 'raw' ), 'published' => false ) );
		} finally { if ( ! empty( $sandboxed ) ) { Animeoid_Control_Remote_Sandbox::leave(); } wp_set_current_user( $previous ); kses_init(); delete_option( $lock ); }
	}

	private function local_health_row( int $blog_id ): array { return array( 'blog_id' => $blog_id, 'url' => home_url( '/' ), 'name' => get_bloginfo( 'name' ), 'wordpress' => get_bloginfo( 'version' ), 'theme' => get_stylesheet(), 'https' => is_ssl() || 'https' === wp_parse_url( home_url( '/' ), PHP_URL_SCHEME ), 'cron_disabled' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ); }
	public function woo_product_row( $product ): array { return array( 'id' => $product->get_id(), 'name' => $product->get_name(), 'type' => $product->get_type(), 'status' => $product->get_status(), 'sku' => $product->get_sku(), 'regular_price' => $product->get_regular_price(), 'sale_price' => $product->get_sale_price(), 'stock_status' => $product->get_stock_status(), 'stock_quantity' => $product->get_stock_quantity(), 'permalink' => $product->get_permalink() ); }
	private function woo_variation_row( $v ): array { return array( 'id' => $v->get_id(), 'parent_id' => $v->get_parent_id(), 'sku' => $v->get_sku(), 'regular_price' => $v->get_regular_price(), 'sale_price' => $v->get_sale_price(), 'manage_stock' => $v->get_manage_stock(), 'stock_quantity' => $v->get_stock_quantity(), 'stock_status' => $v->get_stock_status(), 'attributes' => $v->get_attributes(), 'fingerprint' => hash( 'sha256', wp_json_encode( array( $v->get_id(), $v->get_date_modified() ? $v->get_date_modified()->getTimestamp() : 0, $v->get_sku(), $v->get_regular_price(), $v->get_sale_price(), $v->get_stock_quantity(), $v->get_stock_status(), $v->get_attributes() ) ) ) ); }
}
