<?php

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Animeoid Article Engine.
 *
 * A multi-stage editorial layer inside Animeoid Control. The engine is
 * intentionally draft-first: research, briefs, generation and review can be
 * automated, but public publication still goes through the existing reviewed
 * Animeoid Control publication workflow.
 */
final class Animeoid_Article_Engine {
	private const ENGINE_VERSION = '0.3.0';
	private const MAX_SOURCES = 8;
	private const MAX_SOURCE_BYTES = 262144;
	private const MAX_SOURCE_EXCERPT = 3500;
	private const MAX_NOTES_BYTES = 16000;
	private const MAX_BRIEF_BYTES = 30000;
	private const MAX_CONTENT_BYTES = 300000;

	private Animeoid_Control_Auth $auth;
	private Animeoid_Control_Audit_Log $audit;
	private Animeoid_Control_Parity_Controller $parity;

	public function __construct( Animeoid_Control_Auth $auth, Animeoid_Control_Audit_Log $audit, Animeoid_Control_Parity_Controller $parity ) {
		$this->auth = $auth;
		$this->audit = $audit;
		$this->parity = $parity;
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * First-party Article Engine REST bridge.
	 *
	 * These exact routes exist so older/cached MCP clients can reach the Article
	 * Engine through its own REST routes. The generic
	 * REST allowlist remains required for every other plugin/core route.
	 */
	public function register_routes(): void {
		$namespace = 'animeoid-control/v1';
		register_rest_route( $namespace, '/article-engine/status', array(
			'methods' => WP_REST_Server::READABLE,
			'callback' => array( $this, 'status' ),
			'permission_callback' => array( $this, 'permission_read' ),
		) );
		register_rest_route( $namespace, '/article-engine/research', array(
			'methods' => WP_REST_Server::CREATABLE,
			'callback' => array( $this, 'research_pack' ),
			'permission_callback' => array( $this, 'permission_read' ),
		) );
		register_rest_route( $namespace, '/article-engine/brief', array(
			'methods' => WP_REST_Server::CREATABLE,
			'callback' => array( $this, 'generate_brief' ),
			'permission_callback' => array( $this, 'permission_write' ),
		) );
		register_rest_route( $namespace, '/article-engine/draft', array(
			'methods' => WP_REST_Server::CREATABLE,
			'callback' => array( $this, 'generate_draft' ),
			'permission_callback' => array( $this, 'permission_write' ),
		) );
		register_rest_route( $namespace, '/article-engine/review', array(
			'methods' => WP_REST_Server::CREATABLE,
			'callback' => array( $this, 'review_article' ),
			'permission_callback' => array( $this, 'permission_read' ),
		) );
	}

	/**
	 * Permission callbacks for the first-party Article Engine REST bridge.
	 *
	 * The outer Animeoid MCP request has already authenticated the connected
	 * owner through OAuth and set the current WordPress user. Requiring the
	 * legacy X-Animeoid-Control-Key again inside rest_do_request() broke the
	 * cached-schema compatibility bridge whenever legacy-key auth was disabled.
	 * These callbacks therefore use normal WordPress capabilities. Anonymous
	 * requests remain denied, and the outer bridge still enforces its exact-route
	 * allowlist, confirmation rules, payload limits and audit logging.
	 */
	public function permission_read( WP_REST_Request $request ) {
		if ( current_user_can( 'edit_posts' ) ) { return true; }
		return new WP_Error( 'animoid_article_forbidden', 'Authenticated WordPress editor access is required.', array( 'status' => 403 ) );
	}

	public function permission_write( WP_REST_Request $request ) {
		if ( current_user_can( 'edit_others_posts' ) ) { return true; }
		return new WP_Error( 'animoid_article_forbidden', 'Authenticated WordPress editor write access is required.', array( 'status' => 403 ) );
	}

	public function status(): WP_REST_Response {
		$provider = $this->parity->article_engine_provider_status();
		return rest_ensure_response(
			array(
				'engine' => 'Animeoid Article Engine',
				'version' => self::ENGINE_VERSION,
				'generation_modes' => array(
					'chatgpt_assisted' => array(
						'available' => true,
						'separate_provider_required' => false,
						'uses_current_assistant' => true,
						'description' => 'The connected AI assistant can use a returned generation request, then submit its JSON output back to the same Article Engine stage for validation and draft saving.',
					),
					'external_provider' => array(
						'available' => ! empty( $provider['configured'] ),
						'optional' => true,
						'purpose' => 'Unattended/background generation when the owner chooses to configure a separate provider.',
					),
				),
				'provider' => $provider,
				'stages' => array(
					'research_pack' => true,
					'editorial_brief' => true,
					'structured_draft' => true,
					'editorial_review' => true,
					'seo_package' => true,
					'wordpress_draft_save' => true,
					'auto_publish' => false,
				),
				'limits' => array(
					'max_sources' => self::MAX_SOURCES,
					'max_source_excerpt_chars' => self::MAX_SOURCE_EXCERPT,
					'max_target_words' => 5000,
				),
				'publication_policy' => 'draft_first_owner_reviewed_publication',
				'external_provider_configuration_url' => admin_url( 'options-general.php' ),
			)
		);
	}

	public function research_pack( WP_REST_Request $request ) {
		$topic = sanitize_text_field( (string) $request->get_param( 'topic' ) );
		$urls = $this->source_urls( $request->get_param( 'source_urls' ) );
		$notes = $this->bounded_text( (string) $request->get_param( 'notes' ), self::MAX_NOTES_BYTES );
		if ( '' === $topic && empty( $urls ) && '' === trim( $notes ) ) {
			return new WP_Error( 'animoid_article_research_input', 'Provide a topic, source_urls, or notes.', array( 'status' => 400 ) );
		}
		$pack = $this->build_research_pack( $urls );
		$data = array(
			'topic' => $topic,
			'sources' => $pack['sources'],
			'source_errors' => $pack['errors'],
			'notes' => $notes,
			'source_count' => count( $pack['sources'] ),
			'generated_at' => gmdate( DATE_ATOM ),
			'fingerprint' => hash( 'sha256', wp_json_encode( array( $topic, $urls, $notes, $pack['sources'] ) ) ),
		);
		$this->audit->record( 'animoid_article_research_pack', 'editorial', 0, 'success', 'Animeoid Article Engine built a bounded research pack.', array( 'source_count' => $data['source_count'] ) );
		return rest_ensure_response( $data );
	}

	public function generate_brief( WP_REST_Request $request ) {
		$topic = sanitize_text_field( (string) $request->get_param( 'topic' ) );
		if ( '' === $topic ) { return new WP_Error( 'animoid_article_topic', 'topic is required.', array( 'status' => 400 ) ); }
		$urls = $this->source_urls( $request->get_param( 'source_urls' ) );
		$notes = $this->bounded_text( (string) $request->get_param( 'notes' ), self::MAX_NOTES_BYTES );
		$instructions = $this->bounded_text( (string) $request->get_param( 'instructions' ), 12000 );
		$audience = sanitize_text_field( (string) ( $request->get_param( 'audience' ) ?: 'general readers' ) );
		$article_type = sanitize_key( (string) ( $request->get_param( 'article_type' ) ?: 'news_feature' ) );
		$focus_keyword = sanitize_text_field( (string) $request->get_param( 'focus_keyword' ) );
		$target_words = max( 400, min( 5000, absint( $request->get_param( 'target_word_count' ) ?: 1200 ) ) );
		$pack = $this->build_research_pack( $urls );
		$source_context = $this->research_context( $pack['sources'] );
		$system = 'You are the Article Engine editorial planner for ' . wp_strip_all_tags( get_bloginfo( 'name' ) ?: 'this website' ) . '. Build a rigorous article brief from the supplied research only. Do not invent facts, quotes, dates, sources or release information. Flag anything that still needs verification. Return valid JSON only.';
		$prompt = "TOPIC: {$topic}\nARTICLE TYPE: {$article_type}\nAUDIENCE: {$audience}\nTARGET WORDS: {$target_words}\nFOCUS KEYWORD: {$focus_keyword}\nINSTRUCTIONS: {$instructions}\nEDITOR NOTES: {$notes}\n\nRESEARCH SOURCES:\n{$source_context}\n\nReturn a JSON object with keys: angle, search_intent, focus_keyword, secondary_keywords, headline_options, dek, outline (array of objects with heading and purpose), facts_to_verify, source_map, internal_link_topics, image_plan, and writing_notes.";
		$resolved = $this->resolve_generation( $request, $system, $prompt, 60000, 'brief' );
		if ( is_wp_error( $resolved ) ) { return $resolved; }
		if ( null === $resolved['result'] ) {
			$this->audit->record( 'animoid_article_brief_handoff', 'editorial', 0, 'success', 'Animeoid Article Engine prepared an assistant-generation brief request.', array( 'source_count' => count( $pack['sources'] ) ) );
			return rest_ensure_response( array(
				'engine' => 'Animeoid Article Engine', 'stage' => 'brief', 'topic' => $topic,
				'generation_mode' => 'chatgpt_assisted', 'generation_required' => true,
				'assistant_request' => $resolved['assistant_request'],
				'sources' => array_map( array( $this, 'source_summary' ), $pack['sources'] ), 'source_errors' => $pack['errors'], 'published' => false,
			) );
		}
		$brief = $this->parse_json_result( $resolved['result'] );
		if ( ! is_array( $brief ) ) { return new WP_Error( 'animoid_article_brief_json', 'The generated brief must be valid JSON. Submit the assistant JSON as assistant_output.', array( 'status' => 422 ) ); }
		$out = array(
			'engine' => 'Animeoid Article Engine', 'stage' => 'brief', 'topic' => $topic,
			'generation_mode' => $resolved['mode'], 'generation_required' => false, 'brief' => $brief,
			'sources' => array_map( array( $this, 'source_summary' ), $pack['sources'] ), 'source_errors' => $pack['errors'], 'published' => false,
		);
		$this->audit->record( 'animoid_article_brief', 'editorial', 0, 'success', 'Animeoid Article Engine generated an editorial brief.', array( 'generation_mode' => $resolved['mode'], 'source_count' => count( $pack['sources'] ), 'topic_hash' => substr( hash( 'sha256', $topic ), 0, 12 ) ) );
		return rest_ensure_response( $out );
	}

	public function generate_draft( WP_REST_Request $request ) {
		$topic = sanitize_text_field( (string) $request->get_param( 'topic' ) );
		if ( '' === $topic ) { return new WP_Error( 'animoid_article_topic', 'topic is required.', array( 'status' => 400 ) ); }
		$urls = $this->source_urls( $request->get_param( 'source_urls' ) );
		$notes = $this->bounded_text( (string) $request->get_param( 'notes' ), self::MAX_NOTES_BYTES );
		$brief = $this->bounded_text( (string) $request->get_param( 'brief' ), self::MAX_BRIEF_BYTES );
		$instructions = $this->bounded_text( (string) $request->get_param( 'instructions' ), 12000 );
		$focus_keyword = sanitize_text_field( (string) $request->get_param( 'focus_keyword' ) );
		$target_words = max( 400, min( 5000, absint( $request->get_param( 'target_word_count' ) ?: 1200 ) ) );
		$post_type = sanitize_key( (string) ( $request->get_param( 'post_type' ) ?: 'post' ) );
		if ( ! in_array( $post_type, array( 'post','page' ), true ) ) { return new WP_Error( 'animoid_article_post_type', 'post_type must be post or page.', array( 'status' => 400 ) ); }
		$pack = $this->build_research_pack( $urls );
		$source_context = $this->research_context( $pack['sources'] );
		$system = 'You are the Article Engine, a careful editorial writer for ' . wp_strip_all_tags( get_bloginfo( 'name' ) ?: 'this website' ) . '. Write original, natural, publication-quality copy. Use only supportable facts from the supplied research and editor notes. Never fabricate quotes, dates, credits, release information, statistics or sources. Clearly avoid presenting uncertain claims as confirmed. Return valid JSON only. The article body must be clean WordPress-ready HTML without script, style, iframe or form tags.';
		$prompt = "TOPIC: {$topic}\nTARGET WORDS: {$target_words}\nFOCUS KEYWORD: {$focus_keyword}\nEDITOR INSTRUCTIONS: {$instructions}\nEDITOR NOTES: {$notes}\nARTICLE BRIEF: {$brief}\n\nRESEARCH SOURCES:\n{$source_context}\n\nReturn a JSON object with keys: title, excerpt, seo_title, meta_description, focus_keyword, content_html, fact_check_notes (array), source_urls_used (array). Use descriptive H2/H3 headings, useful context, and natural keyword placement. When a supplied source materially supports a claim, link to it naturally in the article where appropriate. Do not add a generic Sources section unless the brief calls for one.";
		$resolved = $this->resolve_generation( $request, $system, $prompt, self::MAX_CONTENT_BYTES, 'draft' );
		if ( is_wp_error( $resolved ) ) { return $resolved; }
		if ( null === $resolved['result'] ) {
			$this->audit->record( 'animoid_article_draft_handoff', 'editorial', 0, 'success', 'Animeoid Article Engine prepared an assistant-generation draft request.', array( 'source_count' => count( $pack['sources'] ) ) );
			return rest_ensure_response( array(
				'engine' => 'Animeoid Article Engine', 'stage' => 'draft', 'topic' => $topic,
				'generation_mode' => 'chatgpt_assisted', 'generation_required' => true,
				'assistant_request' => $resolved['assistant_request'],
				'sources' => array_map( array( $this, 'source_summary' ), $pack['sources'] ), 'source_errors' => $pack['errors'], 'draft_id' => 0, 'published' => false,
			) );
		}
		$package = $this->parse_json_result( $resolved['result'] );
		if ( ! is_array( $package ) ) { return new WP_Error( 'animoid_article_draft_json', 'The generated draft package must be valid JSON. Submit the assistant JSON as assistant_output.', array( 'status' => 422 ) ); }
		do_action('animeoid_article_engine_raw_package', $package);
		// 1.8.2: the earlier misspelt hook name still fires for any code that used it.
		do_action_deprecated('animoid_article_engine_raw_package', array( $package ), '1.8.2', 'animeoid_article_engine_raw_package'); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- kept only for backward compatibility; marked deprecated.
        $package['title'] = sanitize_text_field( (string) ( $package['title'] ?? $topic ) );
		$package['excerpt'] = sanitize_textarea_field( (string) ( $package['excerpt'] ?? '' ) );
		$package['seo_title'] = sanitize_text_field( (string) ( $package['seo_title'] ?? '' ) );
		$package['meta_description'] = sanitize_textarea_field( (string) ( $package['meta_description'] ?? '' ) );
		$package['focus_keyword'] = sanitize_text_field( (string) ( $package['focus_keyword'] ?? $focus_keyword ) );
		$package['content_html'] = $this->sanitize_article_html( (string) ( $package['content_html'] ?? '' ) );
		$package['fact_check_notes'] = is_array( $package['fact_check_notes'] ?? null ) ? array_slice( $package['fact_check_notes'], 0, 100 ) : array();
		$package['source_urls_used'] = $this->source_urls( is_array( $package['source_urls_used'] ?? null ) ? $package['source_urls_used'] : array() );
		if ( '' === trim( wp_strip_all_tags( $package['content_html'] ) ) ) { return new WP_Error( 'animoid_article_empty_draft', 'The generated package contains no usable article body.', array( 'status' => 422 ) ); }
		$draft_id = 0;
		if ( filter_var( $request->get_param( 'save_as_draft' ), FILTER_VALIDATE_BOOLEAN ) ) {
			if ( ! current_user_can( 'edit_posts' ) ) { return new WP_Error( 'animoid_article_forbidden', 'You cannot create drafts.', array( 'status' => 403 ) ); }
			$draft_id = wp_insert_post( array( 'post_type' => $post_type, 'post_status' => 'draft', 'post_title' => $package['title'], 'post_excerpt' => $package['excerpt'], 'post_content' => wp_slash( $package['content_html'] ), 'post_author' => get_current_user_id() ), true );
			if ( is_wp_error( $draft_id ) ) { return $draft_id; }
			update_post_meta( $draft_id, '_animoid_article_engine', self::ENGINE_VERSION );
			update_post_meta( $draft_id, '_animoid_article_generation_mode', $resolved['mode'] );
			update_post_meta( $draft_id, '_animoid_article_sources', wp_json_encode( $urls ) );
			if ( '' !== $package['seo_title'] ) { update_post_meta( $draft_id, 'rank_math_title', $package['seo_title'] ); }
			if ( '' !== $package['meta_description'] ) { update_post_meta( $draft_id, 'rank_math_description', $package['meta_description'] ); }
			if ( '' !== $package['focus_keyword'] ) { update_post_meta( $draft_id, 'rank_math_focus_keyword', $package['focus_keyword'] ); }
		}
		$out = array(
			'engine' => 'Animeoid Article Engine', 'stage' => 'draft', 'generation_mode' => $resolved['mode'], 'generation_required' => false,
			'package' => $package, 'sources' => array_map( array( $this, 'source_summary' ), $pack['sources'] ), 'source_errors' => $pack['errors'],
			'draft_id' => is_int( $draft_id ) ? $draft_id : 0, 'draft_url' => is_int( $draft_id ) && $draft_id ? get_edit_post_link( $draft_id, 'raw' ) : '',
			'published' => false, 'publication_policy' => 'draft_first',
		);
		$this->audit->record( 'animoid_article_draft', 'post', is_int( $draft_id ) ? $draft_id : 0, 'success', 'Animeoid Article Engine generated a draft package.', array( 'generation_mode' => $resolved['mode'], 'saved' => (bool) $draft_id, 'source_count' => count( $pack['sources'] ) ) );
		return rest_ensure_response( $out );
	}

	public function review_article( WP_REST_Request $request ) {
		$post_id = absint( $request->get_param( 'post_id' ) );
		$title = sanitize_text_field( (string) $request->get_param( 'title' ) );
		$content = (string) $request->get_param( 'content_html' );
		if ( $post_id ) {
			$post = get_post( $post_id );
			if ( ! $post || ! current_user_can( 'read_post', $post_id ) ) { return new WP_Error( 'animoid_article_not_found', 'Post not found or not readable.', array( 'status' => 404 ) ); }
			$title = $post->post_title; $content = $post->post_content;
		}
		if ( '' === trim( wp_strip_all_tags( $content ) ) ) { return new WP_Error( 'animoid_article_review_input', 'Provide post_id or content_html.', array( 'status' => 400 ) ); }
		if ( strlen( $content ) > self::MAX_CONTENT_BYTES ) { return new WP_Error( 'animoid_article_review_bounds', 'Article content is limited to 300 KB.', array( 'status' => 413 ) ); }
		$urls = $this->source_urls( $request->get_param( 'source_urls' ) );
		$pack = $this->build_research_pack( $urls );
		$plain = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $content ) ) );
		$words = str_word_count( html_entity_decode( $plain, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		$h2 = preg_match_all( '/<h2\b/i', $content, $m2 ); $h3 = preg_match_all( '/<h3\b/i', $content, $m3 );
		$links = preg_match_all( '/<a\b[^>]*href=["\']([^"\']+)["\']/i', $content, $lm );
		$internal = 0; $external = 0;
		foreach ( $lm[1] ?? array() as $href ) { if ( 0 === strpos( $href, home_url() ) || 0 === strpos( $href, '/' ) ) { $internal++; } elseif ( preg_match( '#^https?://#i', $href ) ) { $external++; } }
		$checks = array(
			'word_count' => $words, 'h2_count' => (int) $h2, 'h3_count' => (int) $h3, 'link_count' => (int) $links,
			'internal_link_count' => $internal, 'external_link_count' => $external, 'has_intro' => $words >= 80, 'has_structure' => $h2 >= 2,
			'has_sources_supplied' => ! empty( $pack['sources'] ), 'contains_script_or_form' => (bool) preg_match( '/<(?:script|form|iframe)\b/i', $content ),
		);
		$editorial_review = null; $assistant_request = null; $generation_mode = 'deterministic_only';
		$use_ai = ! $request->has_param( 'use_ai_review' ) || filter_var( $request->get_param( 'use_ai_review' ), FILTER_VALIDATE_BOOLEAN );
		if ( $use_ai ) {
			$source_context = $this->research_context( $pack['sources'] );
			$system = 'You are the Animeoid Article Engine quality editor. Review the supplied draft against the supplied research. Do not claim to detect AI authorship or plagiarism. Identify unsupported or risky factual claims, unclear sourcing, SEO/structure weaknesses and concrete edits. Return valid JSON only.';
			$prompt = "TITLE: {$title}\n\nARTICLE:\n" . $this->cut( $content, 100000 ) . "\n\nRESEARCH SOURCES:\n{$source_context}\n\nReturn JSON with keys: overall_score (0-100), factual_risk (low|medium|high), unsupported_claims (array), verification_needed (array), structure_issues (array), seo_issues (array), clarity_edits (array), source_coverage_notes (array), ready_for_editor_review (boolean).";
			$resolved = $this->resolve_generation( $request, $system, $prompt, 60000, 'review' );
			if ( is_wp_error( $resolved ) ) { return $resolved; }
			$generation_mode = $resolved['mode'];
			if ( null === $resolved['result'] ) { $assistant_request = $resolved['assistant_request']; }
			else {
				$editorial_review = $this->parse_json_result( $resolved['result'] );
				if ( ! is_array( $editorial_review ) ) { return new WP_Error( 'animoid_article_review_json', 'The generated editorial review must be valid JSON. Submit the assistant JSON as assistant_output.', array( 'status' => 422 ) ); }
			}
		}
		$out = array(
			'engine' => 'Animeoid Article Engine', 'stage' => 'review', 'post_id' => $post_id, 'title' => $title,
			'deterministic_checks' => $checks, 'generation_mode' => $generation_mode, 'generation_required' => null !== $assistant_request,
			'editorial_review' => $editorial_review, 'assistant_request' => $assistant_request,
			'sources' => array_map( array( $this, 'source_summary' ), $pack['sources'] ), 'source_errors' => $pack['errors'], 'published' => false,
		);
		$this->audit->record( 'animoid_article_review', 'post', $post_id, 'success', 'Animeoid Article Engine reviewed article readiness.', array( 'word_count' => $words, 'generation_mode' => $generation_mode, 'editorial_review' => null !== $editorial_review ) );
		return rest_ensure_response( $out );
	}

	/**
	 * Resolve one generation stage without requiring a second paid AI provider.
	 *
	 * If assistant_output is supplied, it is treated as the connected assistant's
	 * response. Otherwise an AI provider configured in WordPress is used when available.
	 * If neither exists, return the exact bounded request for the connected AI
	 * assistant to answer and submit back to this same tool.
	 */
	private function resolve_generation( WP_REST_Request $request, string $system, string $prompt, int $max_output_bytes, string $stage ) {
		$assistant_output = $this->bounded_text( (string) $request->get_param( 'assistant_output' ), $max_output_bytes );
		if ( '' !== trim( $assistant_output ) ) {
			return array( 'mode' => 'chatgpt_assisted', 'result' => $assistant_output, 'assistant_request' => null );
		}
		if ( $this->parity->article_engine_provider_ready() ) {
			$result = $this->parity->article_engine_chat( $system, $prompt );
			if ( is_wp_error( $result ) ) { return $result; }
			return array( 'mode' => 'external_provider', 'result' => $result, 'assistant_request' => null );
		}
		return array(
			'mode' => 'chatgpt_assisted', 'result' => null,
			'assistant_request' => array(
				'stage' => $stage,
				'system' => $system,
				'prompt' => $prompt,
				'response_format' => 'json',
				'next_step' => 'Generate the requested JSON in the current connected assistant, then call this same Article Engine tool again with assistant_output set to that JSON. No external API key is required for this interactive mode.',
			),
		);
	}

	private function build_research_pack( array $urls ): array {
		$sources = array(); $errors = array();
		foreach ( array_slice( $urls, 0, self::MAX_SOURCES ) as $url ) {
			$source = $this->fetch_source( $url );
			if ( is_wp_error( $source ) ) { $errors[] = array( 'url' => $url, 'error' => $source->get_error_message() ); continue; }
			$sources[] = $source;
		}
		return array( 'sources' => $sources, 'errors' => $errors );
	}

	private function fetch_source( string $url ) {
		$public = Animeoid_Control_Consent::validate_public_url( $url );
		if ( is_wp_error( $public ) ) { return $public; }
		if ( 'https' !== strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) || true !== $public ) {
			return new WP_Error( 'animoid_article_source_url', 'Only public HTTPS source URLs are allowed.' );
		}
		$video_id = $this->youtube_video_id( $url );
		if ( $video_id ) { return $this->fetch_youtube_source( $url, $video_id ); }
		$response = wp_safe_remote_get( $url, array( 'timeout' => 12, 'redirection' => 0, 'limit_response_size' => self::MAX_SOURCE_BYTES, 'headers' => array( 'Accept' => 'text/html,application/xhtml+xml' ) ) );
		if ( is_wp_error( $response ) ) { return $response; }
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) { return new WP_Error( 'animoid_article_source_http', 'Source returned HTTP ' . $code . '.' ); }
		$type = strtolower( (string) wp_remote_retrieve_header( $response, 'content-type' ) );
		if ( $type && false === strpos( $type, 'text/html' ) && false === strpos( $type, 'application/xhtml' ) && false === strpos( $type, 'text/plain' ) ) { return new WP_Error( 'animoid_article_source_type', 'Source is not readable HTML/text.' ); }
		$body = (string) wp_remote_retrieve_body( $response );
		$title = '';
		if ( preg_match( '/<title[^>]*>(.*?)<\/title>/is', $body, $m ) ) { $title = sanitize_text_field( html_entity_decode( wp_strip_all_tags( $m[1] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ); }
		$description = '';
		if ( preg_match( '/<meta\s+[^>]*(?:name|property)=["\'](?:description|og:description)["\'][^>]*content=["\']([^"\']*)["\']/is', $body, $m ) || preg_match( '/<meta\s+[^>]*content=["\']([^"\']*)["\'][^>]*(?:name|property)=["\'](?:description|og:description)["\']/is', $body, $m ) ) {
			$description = sanitize_textarea_field( html_entity_decode( $m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		}
		$clean = preg_replace( '#<(script|style|noscript|svg|form|nav|footer|header)[^>]*>.*?</\1>#is', ' ', $body );
		// A bounded HTTP response may end inside a script; never expose its code as prose.
		$clean = preg_replace( '#<(script|style|noscript|svg|form|nav|footer|header)\b[^>]*>.*$#is', ' ', (string) $clean );
		$plain = trim( preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( (string) $clean ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
		$excerpt = $this->cut( $plain, self::MAX_SOURCE_EXCERPT );
		return array(
			'id' => substr( hash( 'sha256', $url ), 0, 12 ),
			'url' => $url,
			'host' => (string) wp_parse_url( $url, PHP_URL_HOST ),
			'title' => $title,
			'description' => $this->cut( $description, 1000 ),
			'excerpt' => $excerpt,
			'fetched_at' => gmdate( DATE_ATOM ),
		);
	}


	/** Resolve only exact YouTube hosts and complete eleven-character video IDs. */
	private function youtube_video_id( string $url ): string {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$id = '';
		if ( 'youtu.be' === $host ) { $id = trim( $path, '/' ); }
		elseif ( in_array( $host, array( 'youtube.com', 'www.youtube.com', 'm.youtube.com' ), true ) ) {
			if ( '/watch' === $path ) { parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query ); $id = isset( $query['v'] ) && is_string( $query['v'] ) ? $query['v'] : ''; }
			elseif ( preg_match( '#^/(?:embed|shorts|live)/([A-Za-z0-9_-]{11})/?$#', $path, $match ) ) { $id = $match[1]; }
		}
		return preg_match( '/^[A-Za-z0-9_-]{11}$/D', $id ) ? $id : '';
	}

	/** Read first-party structured metadata, without claiming the uploader is official. */
	private function fetch_youtube_source( string $original_url, string $video_id ) {
		$canonical = 'https://www.youtube.com/watch?v=' . $video_id;
		$endpoint = 'https://www.youtube.com/oembed?url=' . rawurlencode( $canonical ) . '&format=json';
		$response = wp_safe_remote_get( $endpoint, array( 'timeout' => 12, 'redirection' => 0, 'limit_response_size' => 32768, 'headers' => array( 'Accept' => 'application/json' ) ) );
		if ( is_wp_error( $response ) ) { return $response; }
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) { return new WP_Error( 'animoid_article_video_http', 'YouTube metadata returned HTTP ' . $code . '. The video may be unavailable or embedding restricted.' ); }
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) || 'video' !== ( $data['type'] ?? '' ) || ! is_string( $data['title'] ?? null ) || '' === trim( $data['title'] ) || ! is_string( $data['author_name'] ?? null ) || '' === trim( $data['author_name'] ) ) {
			return new WP_Error( 'animoid_article_video_metadata', 'YouTube returned incomplete or invalid video metadata.' );
		}
		$title = $this->cut( sanitize_text_field( $data['title'] ), 500 );
		$author = $this->cut( sanitize_text_field( $data['author_name'] ), 300 );
		$author_url = is_string( $data['author_url'] ?? null ) ? esc_url_raw( $data['author_url'] ) : '';
		if ( 'https' !== wp_parse_url( $author_url, PHP_URL_SCHEME ) || ! in_array( strtolower( (string) wp_parse_url( $author_url, PHP_URL_HOST ) ), array( 'youtube.com', 'www.youtube.com' ), true ) ) { $author_url = ''; }
		$thumbnail = is_string( $data['thumbnail_url'] ?? null ) ? esc_url_raw( $data['thumbnail_url'] ) : '';
		if ( 'https' !== wp_parse_url( $thumbnail, PHP_URL_SCHEME ) || 'i.ytimg.com' !== strtolower( (string) wp_parse_url( $thumbnail, PHP_URL_HOST ) ) ) { $thumbnail = ''; }
		$description = 'YouTube video uploaded by ' . $author . '. Metadata identifies the uploader; official status and image reuse rights must be verified separately. No transcript or release date is provided by oEmbed.';
		return array( 'id' => substr( hash( 'sha256', $original_url ), 0, 12 ), 'url' => $canonical, 'host' => 'www.youtube.com', 'title' => $title, 'description' => $description, 'excerpt' => $title . ' — ' . $description, 'source_type' => 'youtube_video', 'video_id' => $video_id, 'author_name' => $author, 'author_url' => $author_url, 'thumbnail_url' => $thumbnail, 'embed_url' => 'https://www.youtube.com/embed/' . $video_id, 'metadata_url' => $endpoint, 'official_status' => 'unverified', 'fetched_at' => gmdate( DATE_ATOM ) );
	}

	private function source_urls( $value ): array {
		if ( ! is_array( $value ) ) { return array(); }
		$out = array();
		foreach ( array_slice( $value, 0, self::MAX_SOURCES ) as $url ) {
			$url = esc_url_raw( trim( (string) $url ) );
			if ( $url && 'https' === strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) ) { $out[ $url ] = true; }
		}
		return array_keys( $out );
	}

	private function research_context( array $sources ): string {
		$parts = array();
		foreach ( $sources as $source ) {
			$parts[] = "SOURCE {$source['id']}\nURL: {$source['url']}\nTITLE: {$source['title']}\nDESCRIPTION: {$source['description']}\nEXCERPT: {$source['excerpt']}";
		}
		return implode( "\n\n", $parts );
	}

	private function source_summary( array $source ): array {
		return array_intersect_key( $source, array_flip( array( 'id', 'url', 'host', 'title', 'description', 'source_type', 'video_id', 'author_name', 'author_url', 'thumbnail_url', 'embed_url', 'metadata_url', 'official_status' ) ) );
	}

	private function bounded_text( string $value, int $limit ): string {
		return $this->cut( wp_check_invalid_utf8( $value ), $limit );
	}

	private function cut( string $value, int $limit ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $limit ) : substr( $value, 0, $limit );
	}

	private function parse_json_result( string $value ) {
		$value = trim( $value );
		$value = preg_replace( '/^```(?:json)?\s*/i', '', $value );
		$value = preg_replace( '/\s*```$/', '', (string) $value );
		$data = json_decode( (string) $value, true );
		return JSON_ERROR_NONE === json_last_error() ? $data : null;
	}

	private function sanitize_article_html( string $html ): string {
		$html = $this->cut( $html, self::MAX_CONTENT_BYTES );
		return wp_kses_post( $html );
	}
}
