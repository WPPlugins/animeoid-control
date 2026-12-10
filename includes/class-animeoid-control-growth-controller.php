<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Bounded growth/editorial integrations that do not require generic execution.
 *
 * Link inspection is read-only and capped. WooCommerce support is conditional,
 * simple-product first, fingerprint guarded, and intentionally excludes private
 * customer/contact/payment data from order responses.
 */
final class Animeoid_Control_Growth_Controller {
	private const NAMESPACE = 'animeoid-control/v1';
	private const MAX_LINK_POSTS = 20;
	private const MAX_LINKS = 60;
	private const MAX_NETWORK_CHECKS = 30;
	private const EDITORIAL_JOBS_OPTION = 'animeoid_control_editorial_jobs';
	private const MAX_EDITORIAL_JOBS = 100;

	private Animeoid_Control_Auth $auth;
	private Animeoid_Control_Audit_Log $audit;
	private Animeoid_Control_REST_Controller $rest;
	private Animeoid_Control_V1_Controller $v1;

	public function __construct( Animeoid_Control_Auth $auth, Animeoid_Control_Audit_Log $audit, Animeoid_Control_REST_Controller $rest, Animeoid_Control_V1_Controller $v1 ) {
		$this->auth  = $auth;
		$this->audit = $audit;
		$this->rest  = $rest;
		$this->v1    = $v1;
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'animeoid_control_run_editorial_job', array( $this, 'run_editorial_job_cron' ), 10, 1 );
	}

	public function register_routes(): void {
		register_rest_route( self::NAMESPACE, '/links/broken', array( 'methods' => WP_REST_Server::READABLE, 'callback' => array( $this, 'find_broken_links' ), 'permission_callback' => array( $this->auth, 'permission_read' ) ) );
		register_rest_route( self::NAMESPACE, '/links/suggestions/(?P<id>\d+)', array( 'methods' => WP_REST_Server::READABLE, 'callback' => array( $this, 'suggest_internal_links' ), 'permission_callback' => array( $this->auth, 'permission_read' ) ) );
		register_rest_route( self::NAMESPACE, '/woocommerce/products', array(
			array( 'methods' => WP_REST_Server::READABLE, 'callback' => array( $this, 'list_woocommerce_products' ), 'permission_callback' => array( $this->auth, 'permission_products' ) ),
			array( 'methods' => WP_REST_Server::CREATABLE, 'callback' => array( $this, 'create_woocommerce_product_draft' ), 'permission_callback' => array( $this->auth, 'permission_products' ) ),
		) );
		register_rest_route( self::NAMESPACE, '/woocommerce/products/(?P<id>\d+)', array(
			array( 'methods' => WP_REST_Server::READABLE, 'callback' => array( $this, 'get_woocommerce_product' ), 'permission_callback' => array( $this->auth, 'permission_product' ) ),
			array( 'methods' => WP_REST_Server::EDITABLE, 'callback' => array( $this, 'update_woocommerce_product' ), 'permission_callback' => array( $this->auth, 'permission_product' ) ),
		) );
		register_rest_route( self::NAMESPACE, '/woocommerce/orders', array( 'methods' => WP_REST_Server::READABLE, 'callback' => array( $this, 'list_woocommerce_orders' ), 'permission_callback' => array( $this->auth, 'permission_orders' ) ) );
		register_rest_route( self::NAMESPACE, '/woocommerce/orders/(?P<id>\d+)', array( 'methods' => WP_REST_Server::READABLE, 'callback' => array( $this, 'get_woocommerce_order' ), 'permission_callback' => array( $this->auth, 'permission_orders' ) ) );
		register_rest_route( self::NAMESPACE, '/workflows', array( 'methods' => WP_REST_Server::READABLE, 'callback' => array( $this, 'list_guided_workflows' ), 'permission_callback' => array( $this->auth, 'permission_admin' ) ) );
		register_rest_route( self::NAMESPACE, '/workflows/run', array( 'methods' => WP_REST_Server::CREATABLE, 'callback' => array( $this, 'run_guided_workflow' ), 'permission_callback' => array( $this->auth, 'permission_admin' ) ) );
		register_rest_route( self::NAMESPACE, '/multisite/summary', array( 'methods' => WP_REST_Server::READABLE, 'callback' => array( $this, 'get_multisite_summary' ), 'permission_callback' => array( $this->auth, 'permission_admin' ) ) );
	}

	/** Reviewed workflow catalog. Workflows orchestrate dedicated tools; they never enable generic execution. */
	public function list_guided_workflows(): WP_REST_Response {
		return rest_ensure_response( array( 'items' => array(
			array( 'id' => 'article_readiness', 'risk_level' => 0, 'writes' => false, 'description' => 'Review content, featured image and Rank Math readiness for one post or page.', 'required' => array( 'post_id' ) ),
			array( 'id' => 'seo_fix', 'risk_level' => 2, 'writes' => true, 'description' => 'Preview or apply explicit Rank Math fields, then rerun the dedicated SEO audit.', 'required' => array( 'post_id', 'expected_seo_fingerprint', 'at_least_one_seo_field' ) ),
			array( 'id' => 'publish_article', 'risk_level' => 2, 'writes' => true, 'description' => 'Preview article readiness or publish one reviewed draft using its current fingerprint.', 'required' => array( 'post_id', 'expected_fingerprint' ) ),
			array( 'id' => 'site_health_review', 'risk_level' => 0, 'writes' => false, 'description' => 'Run bounded site-health and quick Animeoid Control diagnostics.', 'required' => array() ),
		), 'safety' => 'Write workflows default to dry-run. They reuse dedicated schema, capability, stale-write, confirmation, audit and undo controls.' ) );
	}

	public function run_guided_workflow( WP_REST_Request $request ) {
		$workflow = sanitize_key( (string) $request->get_param( 'workflow' ) );
		if ( ! in_array( $workflow, array( 'article_readiness', 'seo_fix', 'publish_article', 'site_health_review' ), true ) ) {
			return new WP_Error( 'animeoid_control_invalid_workflow', 'Use article_readiness, seo_fix, publish_article, or site_health_review.', array( 'status' => 400 ) );
		}
		if ( 'site_health_review' === $workflow ) {
			$health = $this->v1->site_health(); if ( is_wp_error( $health ) ) { return $health; }
			$test_request = new WP_REST_Request( 'POST', '/animeoid-control/v1/system-test' ); $test_request->set_param( 'mode', 'quick' );
			$test = $this->v1->run_system_test( $test_request ); if ( is_wp_error( $test ) ) { return $test; }
			return rest_ensure_response( array( 'workflow' => $workflow, 'dry_run' => true, 'site_health' => $health->get_data(), 'system_test' => $test->get_data() ) );
		}

		$post_id = absint( $request->get_param( 'post_id' ) );
		$readiness = $this->article_readiness( $post_id ); if ( is_wp_error( $readiness ) ) { return $readiness; }
		if ( 'article_readiness' === $workflow ) { return rest_ensure_response( array( 'workflow' => $workflow, 'dry_run' => true ) + $readiness ); }
		$dry_run = ! $request->has_param( 'dry_run' ) || filter_var( $request->get_param( 'dry_run' ), FILTER_VALIDATE_BOOLEAN );

		if ( 'seo_fix' === $workflow ) {
			$seo_fields = array( 'seo_title', 'meta_description', 'focus_keyword', 'canonical_url', 'robots', 'pillar_content' ); $provided = array();
			foreach ( $seo_fields as $field ) { if ( $request->has_param( $field ) ) { $provided[] = $field; } }
			if ( empty( $provided ) ) { return new WP_Error( 'animeoid_control_no_changes', 'Provide at least one explicit SEO field for the SEO workflow.', array( 'status' => 400 ) ); }
			$expected = strtolower( trim( (string) $request->get_param( 'expected_seo_fingerprint' ) ) );
			if ( ! preg_match( '/^[a-f0-9]{64}$/', $expected ) ) { return new WP_Error( 'animeoid_control_invalid_seo_fingerprint', 'A current expected_seo_fingerprint is required.', array( 'status' => 428 ) ); }
			if ( ! hash_equals( (string) $readiness['seo_fingerprint'], $expected ) ) { return new WP_Error( 'animeoid_control_stale_seo', 'SEO metadata changed after it was read. Run article_readiness again.', array( 'status' => 409, 'current_seo_fingerprint' => $readiness['seo_fingerprint'] ) ); }
			if ( $dry_run ) { return rest_ensure_response( array( 'workflow' => $workflow, 'dry_run' => true, 'would_change' => $provided, 'requires_confirmation' => true, 'before' => $readiness ) ); }
			if ( ! filter_var( $request->get_param( 'confirm' ), FILTER_VALIDATE_BOOLEAN ) ) { return new WP_Error( 'animeoid_control_confirmation_required', 'Set confirm=true with dry_run=false after reviewing the SEO changes.', array( 'status' => 409 ) ); }
			$args = array( 'id' => $post_id, 'expected_seo_fingerprint' => $expected ); foreach ( $provided as $field ) { $args[ $field ] = $request->get_param( $field ); }
			$result = $this->v1->update_advanced_seo( $this->workflow_request( $args ) ); if ( is_wp_error( $result ) ) { return $result; }
			$after = $this->article_readiness( $post_id ); if ( is_wp_error( $after ) ) { return $after; }
			$this->audit->record( 'run_guided_workflow', 'post', $post_id, 'success', 'Guided SEO workflow applied explicit reviewed metadata.', array( 'workflow' => $workflow, 'fields' => $provided ), $this->request_id( $request ) );
			return rest_ensure_response( array( 'workflow' => $workflow, 'dry_run' => false, 'changed' => $provided, 'seo' => $result->get_data(), 'after' => $after ) );
		}

		$post = get_post( $post_id );
		if ( 'publish' === $post->post_status ) { return rest_ensure_response( array( 'workflow' => $workflow, 'dry_run' => $dry_run, 'post_id' => $post_id, 'status' => 'publish', 'unchanged' => true, 'readiness' => $readiness ) ); }
		$provided_fingerprint = strtolower( trim( (string) $request->get_param( 'expected_fingerprint' ) ) );
		if ( '' !== $provided_fingerprint && ( ! preg_match( '/^[a-f0-9]{64}$/', $provided_fingerprint ) || ! hash_equals( (string) $readiness['fingerprint'], $provided_fingerprint ) ) ) { return new WP_Error( 'animeoid_control_stale_post', 'The article changed after it was read. Run article_readiness again.', array( 'status' => 409, 'current_fingerprint' => $readiness['fingerprint'] ) ); }
		if ( $dry_run ) { return rest_ensure_response( array( 'workflow' => $workflow, 'dry_run' => true, 'would_publish' => $post_id, 'requires_confirmation' => true, 'readiness' => $readiness ) ); }
		if ( ! empty( $readiness['blocking_issues'] ) ) { return new WP_Error( 'animeoid_control_workflow_blocked', 'The article has blocking readiness issues. Resolve them before publishing.', array( 'status' => 409 ) ); }
		if ( ! empty( $readiness['warnings'] ) && ! filter_var( $request->get_param( 'acknowledge_warnings' ), FILTER_VALIDATE_BOOLEAN ) ) { return new WP_Error( 'animeoid_control_workflow_warnings', 'Review the dry-run warnings, then set acknowledge_warnings=true if publication should continue.', array( 'status' => 409 ) ); }
		if ( ! filter_var( $request->get_param( 'confirm' ), FILTER_VALIDATE_BOOLEAN ) ) { return new WP_Error( 'animeoid_control_confirmation_required', 'Set confirm=true with dry_run=false to publish the reviewed article.', array( 'status' => 409 ) ); }
		$expected = strtolower( trim( (string) $request->get_param( 'expected_fingerprint' ) ) ); if ( ! preg_match( '/^[a-f0-9]{64}$/', $expected ) ) { return new WP_Error( 'animeoid_control_invalid_fingerprint', 'A current expected_fingerprint is required.', array( 'status' => 428 ) ); }
		$result = $this->rest->update_post( $this->workflow_request( array( 'id' => $post_id, 'status' => 'publish', 'expected_fingerprint' => $expected, 'confirm_publish' => true ) ) );
		if ( is_wp_error( $result ) ) { return $result; }
		$this->audit->record( 'run_guided_workflow', 'post', $post_id, 'success', 'Guided article publication completed after readiness review and confirmation.', array( 'workflow' => $workflow, 'warnings_acknowledged' => ! empty( $readiness['warnings'] ) ), $this->request_id( $request ) );
		return rest_ensure_response( array( 'workflow' => $workflow, 'dry_run' => false, 'published' => true, 'post' => $result->get_data(), 'pre_publish_readiness' => $readiness ) );
	}

	/** Conditional, privacy-minimized fleet summary for a WordPress multisite owned by the same installation. */
	public function get_multisite_summary( WP_REST_Request $request ) {
		if ( ! is_multisite() ) { return new WP_Error( 'animeoid_control_integration_unavailable', 'WordPress multisite is not enabled on this installation.', array( 'status' => 404 ) ); }
		if ( ! current_user_can( 'manage_network' ) ) { return new WP_Error( 'animeoid_control_forbidden', 'Network administration capability is required.', array( 'status' => 403 ) ); }
		$limit = max( 1, min( 100, absint( $request->get_param( 'limit' ) ?: 50 ) ) ); $offset = max( 0, absint( $request->get_param( 'offset' ) ) );
		$sites = get_sites( array( 'number' => $limit, 'offset' => $offset, 'orderby' => 'id', 'order' => 'ASC' ) ); $items = array();
		foreach ( $sites as $site ) { $items[] = array( 'site_id' => (int) $site->blog_id, 'domain' => (string) $site->domain, 'path' => (string) $site->path, 'registered' => (string) $site->registered, 'last_updated' => (string) $site->last_updated, 'public' => (bool) $site->public, 'archived' => (bool) $site->archived, 'spam' => (bool) $site->spam, 'deleted' => (bool) $site->deleted ); }
		return rest_ensure_response( array( 'network_id' => (int) get_current_network_id(), 'current_site_id' => (int) get_current_blog_id(), 'items' => $items, 'limit' => $limit, 'offset' => $offset, 'next_offset' => count( $items ) === $limit ? $offset + $limit : null, 'read_only' => true, 'note' => 'Each external installation still requires independent OAuth authorization; this tool never reuses tokens across sites.' ) );
	}

	private function article_readiness( int $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || ! in_array( $post->post_type, array( 'post', 'page' ), true ) || ! current_user_can( 'read_post', $post_id ) ) { return new WP_Error( 'animeoid_control_not_found', 'A readable post or page is required.', array( 'status' => 404 ) ); }
		$post_response = $this->rest->get_post( $this->workflow_request( array( 'id' => $post_id ) ) ); if ( is_wp_error( $post_response ) ) { return $post_response; }
		$seo_response = $this->v1->get_advanced_seo( $this->workflow_request( array( 'id' => $post_id ) ) ); if ( is_wp_error( $seo_response ) ) { return $seo_response; }
		$audit_response = $this->v1->audit_post_seo( $this->workflow_request( array( 'id' => $post_id ) ) ); if ( is_wp_error( $audit_response ) ) { return $audit_response; }
		$blocking = array(); $warnings = array();
		if ( '' === trim( wp_strip_all_tags( $post->post_title ) ) ) { $blocking[] = 'missing_title'; }
		if ( '' === trim( wp_strip_all_tags( strip_shortcodes( $post->post_content ) ) ) ) { $blocking[] = 'missing_content'; }
		if ( ! in_array( $post->post_status, array( 'draft', 'pending', 'future', 'private', 'publish' ), true ) ) { $blocking[] = 'unsupported_status'; }
		if ( ! has_post_thumbnail( $post_id ) ) { $warnings[] = 'missing_featured_image'; }
		$seo = $seo_response->get_data(); if ( '' === trim( (string) ( $seo['seo_title'] ?? '' ) ) ) { $warnings[] = 'missing_seo_title'; } if ( '' === trim( (string) ( $seo['meta_description'] ?? '' ) ) ) { $warnings[] = 'missing_meta_description'; }
		return array( 'post_id' => $post_id, 'post_type' => $post->post_type, 'status' => $post->post_status, 'fingerprint' => (string) ( $post_response->get_data()['fingerprint'] ?? '' ), 'seo_fingerprint' => (string) ( $seo['seo_fingerprint'] ?? '' ), 'blocking_issues' => array_values( array_unique( $blocking ) ), 'warnings' => array_values( array_unique( $warnings ) ), 'ready_to_publish' => empty( $blocking ), 'seo_audit' => $audit_response->get_data() );
	}

	private function workflow_request( array $args ): WP_REST_Request { $request = new WP_REST_Request( 'POST', '/animeoid-control/v1/workflows/internal' ); foreach ( $args as $key => $value ) { $request->set_param( $key, $value ); } return $request; }

	/**
	 * Scan published content for broken links, resumably.
	 *
	 * Each call checks at most MAX_LINKS links and MAX_NETWORK_CHECKS network
	 * requests. When either budget runs out, even in the middle of one post, the
	 * response carries next_cursor pointing at the first unchecked link, and
	 * complete=false. A scan is only finished when complete=true, so a partial
	 * call can never be read as "0 broken links on the site".
	 */
	public function find_broken_links( WP_REST_Request $request ) {
		$types = $this->link_scan_post_types( sanitize_key( (string) ( $request->get_param( 'post_type' ) ?: 'any' ) ) );
		if ( is_wp_error( $types ) ) { return $types; }
		$per_page         = max( 1, min( self::MAX_LINK_POSTS, absint( $request->get_param( 'per_page' ) ?: 10 ) ) );
		$include_external = filter_var( $request->get_param( 'include_external' ), FILTER_VALIDATE_BOOLEAN );
		$only_problems    = filter_var( $request->get_param( 'only_problems' ), FILTER_VALIDATE_BOOLEAN );
		$raw_cursor       = trim( (string) $request->get_param( 'cursor' ) );
		$cursor           = self::parse_link_cursor( $raw_cursor );
		if ( '' !== $raw_cursor && null === $cursor ) {
			return new WP_Error( 'animeoid_control_invalid_cursor', 'cursor must be the next_cursor value from a previous find_broken_links response.', array( 'status' => 400 ) );
		}
		// Legacy page numbers still work for the first post of each page; the
		// cursor is the reliable way to continue and is returned either way.
		$page = max( 1, absint( $request->get_param( 'page' ) ?: 1 ) );

		global $wpdb;
		$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$where = "post_type IN ($in) AND post_status = 'publish'";
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE $where", $types ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- ID-cursor batch over posts for a long job; WP_Query would load full post objects and a cache would return stale pages mid-job. the IN() list is made only of %s placeholders, one per value, all passed to prepare(); the sniff cannot count a runtime-built list.
		if ( $cursor ) {
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE $where AND ID >= %d ORDER BY ID ASC LIMIT %d", array_merge( $types, array( $cursor['post_id'], $per_page + 1 ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- ID-cursor batch over posts for a long job; WP_Query would load full post objects and a cache would return stale pages mid-job. the IN() list is made only of %s placeholders, one per value, all passed to prepare(); the sniff cannot count a runtime-built list.
		} else {
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE $where ORDER BY ID ASC LIMIT %d OFFSET %d", array_merge( $types, array( $per_page + 1, ( $page - 1 ) * $per_page ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- ID-cursor batch over posts for a long job; WP_Query would load full post objects and a cache would return stale pages mid-job. the IN() list is made only of %s placeholders, one per value, all passed to prepare(); the sniff cannot count a runtime-built list.
		}
		$ids        = array_map( 'intval', (array) $ids );
		$more_posts = count( $ids ) > $per_page;
		$ids        = array_slice( $ids, 0, $per_page );

		$posts = array();
		$notes = array();
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( ! $post ) { continue; }
			$content = (string) $post->post_content;
			$posts[] = array( 'id' => (int) $post->ID, 'links' => $this->extract_links( $content ), 'hash' => self::content_hash( $content ), 'post' => $post );
		}
		$resume_id = $cursor ? $cursor['post_id'] : 0;
		$resume_offset = $cursor ? $cursor['offset'] : 0;
		if ( $cursor && ! empty( $posts ) && $posts[0]['id'] === $cursor['post_id'] && '' !== $cursor['hash'] && $cursor['hash'] !== $posts[0]['hash'] ) {
			$resume_offset = 0;
			$notes[] = 'Post ' . $cursor['post_id'] . ' changed since the previous call, so its links were checked again from the start.';
		}

		$network_checks = 0;
		$by_id = array();
		foreach ( $posts as $p ) { $by_id[ $p['id'] ] = $p['post']; }
		$walk = self::walk_links(
			$posts,
			$resume_id,
			$resume_offset,
			self::MAX_LINKS,
			function ( string $href, int $post_id ) use ( $include_external, &$network_checks, $by_id ) {
				$result = $this->inspect_link( $href, $include_external, $network_checks );
				if ( null === $result ) { return null; }
				$result['source_id']    = $post_id;
				$result['source_title'] = get_the_title( $by_id[ $post_id ] );
				$result['source_url']   = get_permalink( $by_id[ $post_id ] );
				return $result;
			}
		);

		$summary = array( 'links_found' => 0, 'ok' => 0, 'broken' => 0, 'redirected' => 0, 'unverified' => 0, 'skipped' => 0 );
		foreach ( $walk['items'] as $result ) {
			$summary['links_found']++;
			$status = (string) ( $result['status'] ?? 'unverified' );
			if ( isset( $summary[ $status ] ) ) { $summary[ $status ]++; } else { $summary['unverified']++; }
		}
		$items = $only_problems ? array_values( array_filter( $walk['items'], static function ( $r ) { return 'ok' !== ( $r['status'] ?? '' ); } ) ) : $walk['items'];

		$next = null;
		if ( $walk['next'] ) {
			$hash = '';
			foreach ( $posts as $p ) { if ( $p['id'] === $walk['next']['post_id'] ) { $hash = $p['hash']; } }
			$next = $walk['next']['post_id'] . ':' . $walk['next']['offset'] . ':' . $hash;
		} elseif ( $more_posts ) {
			$last = end( $posts );
			$next = ( $last ? $last['id'] + 1 : $resume_id + 1 ) . ':0';
		}
		$complete = null === $next;
		$last_checked_id = $walk['next'] ? $walk['next']['post_id'] : ( empty( $posts ) ? $resume_id : end( $posts )['id'] );
		$posts_not_started = $complete ? 0 : (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE $where AND ID > %d", array_merge( $types, array( $last_checked_id ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- ID-cursor batch over posts for a long job; WP_Query would load full post objects and a cache would return stale pages mid-job. the IN() list is made only of %s placeholders, one per value, all passed to prepare(); the sniff cannot count a runtime-built list.

		$response = array(
			'items'          => $items,
			'summary'        => $summary,
			'complete'       => $complete,
			'next_cursor'    => $next,
			'stopped_because'=> $walk['next'] ? $walk['stopped_because'] : ( $more_posts ? 'post_limit' : null ),
			'progress'       => array(
				'posts_in_call'              => count( $posts ),
				'posts_finished_in_call'     => $walk['posts_completed'],
				'links_left_in_current_post' => $walk['links_left_in_post'],
				'posts_not_started'          => $posts_not_started,
				'total_posts'                => $total,
			),
			'post_types'     => $types,
			'post_status'    => 'publish',
			'page'           => $page,
			'per_page'       => $per_page,
			'total_posts'    => $total,
			'total_pages'    => (int) ceil( $total / $per_page ),
			'network_checks' => $network_checks,
			'bounded'        => ! $complete,
		);
		if ( ! $complete ) {
			$response['warning'] = 'This scan is not finished. The summary covers only the links checked in this call. Call find_broken_links again with cursor=' . $next . ' (same post_type and include_external) until complete is true before reporting a site-wide result.';
		}
		if ( $notes ) { $response['notes'] = $notes; }
		return rest_ensure_response( $response );
	}

	/** post, page, any (post + page), or one registered public content type. */
	private function link_scan_post_types( string $type ) {
		if ( 'any' === $type ) { return array( 'post', 'page' ); }
		if ( in_array( $type, array( 'post', 'page' ), true ) ) { return array( $type ); }
		$object = '' !== $type && 'attachment' !== $type ? get_post_type_object( $type ) : null;
		if ( ! $object || ! is_post_type_viewable( $object ) ) {
			return new WP_Error( 'animeoid_control_invalid_post_type', 'post_type must be post, page, any, or a registered public content type.', array( 'status' => 400 ) );
		}
		if ( ! current_user_can( $object->cap->edit_posts ) ) {
			return new WP_Error( 'animeoid_control_forbidden', 'Your WordPress role cannot read this content type.', array( 'status' => 403 ) );
		}
		return array( $type );
	}

	/** Parse "post_id:offset[:hash]". Returns null for anything else. */
	public static function parse_link_cursor( string $cursor ): ?array {
		if ( ! preg_match( '/^([1-9][0-9]{0,18}):([0-9]{1,6})(?::([a-f0-9]{8}))?$/D', $cursor, $m ) ) { return null; }
		return array( 'post_id' => (int) $m[1], 'offset' => (int) $m[2], 'hash' => (string) ( $m[3] ?? '' ) );
	}

	public static function content_hash( string $content ): string { return substr( md5( $content ), 0, 8 ); }

	/**
	 * Walk posts (ascending ID) and their links in order until a budget runs out.
	 *
	 * $inspect returns a result row, or null when its own budget (network checks)
	 * is spent; the walk then stops before that link so the next call retries it.
	 * The resume offset only applies to the post whose ID equals $resume_id.
	 *
	 * @param array<int, array{id:int, links:string[]}> $posts
	 * @return array{items: array, next: ?array{post_id:int, offset:int}, stopped_because: ?string, posts_completed: int, links_left_in_post: int}
	 */
	public static function walk_links( array $posts, int $resume_id, int $resume_offset, int $max_links, callable $inspect ): array {
		$items = array();
		$completed = 0;
		foreach ( $posts as $post ) {
			$id    = (int) $post['id'];
			$links = array_values( (array) $post['links'] );
			$count = count( $links );
			$start = $id === $resume_id ? min( max( 0, $resume_offset ), $count ) : 0;
			for ( $i = $start; $i < $count; $i++ ) {
				$reason = null;
				if ( count( $items ) >= $max_links ) { $reason = 'link_limit'; }
				else {
					$row = $inspect( (string) $links[ $i ], $id );
					if ( null === $row ) { $reason = 'network_check_limit'; }
					else { $items[] = $row; }
				}
				if ( null !== $reason ) {
					return array( 'items' => $items, 'next' => array( 'post_id' => $id, 'offset' => $i ), 'stopped_because' => $reason, 'posts_completed' => $completed, 'links_left_in_post' => $count - $i );
				}
			}
			$completed++;
		}
		return array( 'items' => $items, 'next' => null, 'stopped_because' => null, 'posts_completed' => $completed, 'links_left_in_post' => 0 );
	}

	public function suggest_internal_links( WP_REST_Request $request ) {
		$post_id = absint( $request['id'] );
		$post = get_post( $post_id );
		if ( ! $post || ! in_array( $post->post_type, array( 'post', 'page' ), true ) || ! current_user_can( 'read_post', $post_id ) ) {
			return new WP_Error( 'animeoid_control_not_found', 'A readable post or page is required.', array( 'status' => 404 ) );
		}
		$limit = max( 1, min( 15, absint( $request->get_param( 'limit' ) ?: 8 ) ) );
		$source_tokens = $this->text_tokens( $post->post_title . ' ' . wp_strip_all_tags( strip_shortcodes( $post->post_content ) ) );
		$source_categories = wp_get_post_categories( $post_id, array( 'fields' => 'ids' ) );
		$existing_urls = array();
		foreach ( $this->extract_links( (string) $post->post_content ) as $url ) {
			$existing_urls[] = untrailingslashit( $this->absolute_internal_url( $url ) );
		}
		$candidates = get_posts( array(
			'post_type' => array( 'post', 'page' ),
			'post_status' => 'publish',
			'posts_per_page' => 201, // 1.8.2: one extra instead of post__not_in; the post itself is skipped below.
			'orderby' => 'modified',
			'order' => 'DESC',
		) );
		$suggestions = array();
		foreach ( $candidates as $candidate ) {
			if ( (int) $candidate->ID === (int) $post_id ) { continue; }
			$url = (string) get_permalink( $candidate );
			if ( in_array( untrailingslashit( $url ), $existing_urls, true ) ) { continue; }
			$title_tokens = $this->text_tokens( $candidate->post_title );
			$context_tokens = $this->text_tokens( $candidate->post_title . ' ' . $candidate->post_excerpt . ' ' . wp_strip_all_tags( strip_shortcodes( $candidate->post_content ) ) );
			$title_overlap = array_values( array_intersect( $source_tokens, $title_tokens ) );
			$context_overlap = array_values( array_intersect( $source_tokens, $context_tokens ) );
			$category_overlap = array_values( array_intersect( $source_categories, wp_get_post_categories( $candidate->ID, array( 'fields' => 'ids' ) ) ) );
			$score = ( count( $title_overlap ) * 4 ) + min( 6, count( $context_overlap ) ) + ( count( $category_overlap ) * 3 );
			if ( $score < 2 ) { continue; }
			$suggestions[] = array(
				'post_id' => (int) $candidate->ID,
				'title' => get_the_title( $candidate ),
				'url' => $url,
				'suggested_anchor' => get_the_title( $candidate ),
				'score' => $score,
				'shared_terms' => array_slice( array_values( array_unique( array_merge( $title_overlap, $context_overlap ) ) ), 0, 8 ),
				'shared_category_ids' => array_map( 'intval', $category_overlap ),
			);
		}
		usort( $suggestions, static function ( array $a, array $b ): int { return $b['score'] <=> $a['score']; } );
		return rest_ensure_response( array(
			'source' => array( 'id' => $post_id, 'title' => get_the_title( $post ), 'url' => get_permalink( $post ), 'fingerprint' => $this->post_fingerprint( $post ) ),
			'items' => array_slice( $suggestions, 0, $limit ),
			'candidate_count' => count( $candidates ),
			'note' => 'Suggestions are deterministic relevance hints. Review context and anchor wording before editing the article.',
		) );
	}

	/** Queue prepared content for draft creation. This never generates or publishes content. */
	public function create_editorial_job( WP_REST_Request $request ) {
		$title = sanitize_text_field( (string) $request->get_param( 'title' ) );
		if ( '' === $title || strlen( $title ) > 200 ) { return new WP_Error( 'animeoid_control_editorial_title', 'A title between 1 and 200 bytes is required.', array( 'status' => 400 ) ); }
		$post_type = sanitize_key( (string) ( $request->get_param( 'post_type' ) ?: 'post' ) );
		if ( ! in_array( $post_type, array( 'post', 'page' ), true ) ) { return new WP_Error( 'animeoid_control_invalid_post_type', 'Editorial jobs support post or page.', array( 'status' => 400 ) ); }
		$content = (string) $request->get_param( 'content_html' );
		if ( strlen( $content ) > 200000 ) { return new WP_Error( 'animeoid_control_editorial_content_limit', 'Prepared content is limited to 200,000 bytes.', array( 'status' => 413 ) ); }
		$content = wp_kses_post( $content );
		$excerpt = sanitize_textarea_field( (string) $request->get_param( 'excerpt' ) );
		if ( strlen( $excerpt ) > 2000 ) { return new WP_Error( 'animeoid_control_editorial_excerpt_limit', 'Excerpt is limited to 2,000 bytes.', array( 'status' => 413 ) ); }
		$scheduled = $this->editorial_schedule_time( (string) $request->get_param( 'scheduled_at' ) );
		if ( is_wp_error( $scheduled ) ) { return $scheduled; }
		$taxonomies = $this->editorial_taxonomies( $request, $post_type );
		if ( is_wp_error( $taxonomies ) ) { return $taxonomies; }
		$sources = $this->editorial_sources( $request->get_param( 'source_urls' ) );
		if ( is_wp_error( $sources ) ) { return $sources; }

		$jobs = $this->editorial_jobs();
		foreach ( $jobs as $job ) {
			if ( ! in_array( (string) ( $job['status'] ?? '' ), array( 'cancelled', 'failed' ), true ) && 0 === strcasecmp( $title, (string) ( $job['title'] ?? '' ) ) ) { return new WP_Error( 'animeoid_control_duplicate_title', 'An active editorial job already uses this title.', array( 'status' => 409, 'job_id' => (string) ( $job['id'] ?? '' ) ) ); }
		}
		// Preserve the old exact-title/all-status lookup without the deprecated API.
		global $wpdb;
		$existing_id = $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_title = %s AND post_type IN ('post','page')", $title ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- exact-title duplicate check before creating a page; must see the live table.
		$existing = $existing_id ? get_post( (int) $existing_id ) : null;
		if ( $existing ) { return new WP_Error( 'animeoid_control_duplicate_title', 'Existing WordPress content already uses this title.', array( 'status' => 409, 'post_id' => (int) $existing->ID ) ); }
		if ( count( $jobs ) >= self::MAX_EDITORIAL_JOBS ) { return new WP_Error( 'animeoid_control_editorial_job_limit', 'The editorial job registry is full. Cancelled or completed records must expire before more can be created.', array( 'status' => 409 ) ); }

		$id = 'editorial-' . gmdate( 'Ymd-His' ) . '-' . substr( bin2hex( random_bytes( 8 ) ), 0, 12 );
		$job = array(
			'id' => $id,
			'status' => 'queued',
			'created_at' => gmdate( DATE_ATOM ),
			'updated_at' => gmdate( DATE_ATOM ),
			'scheduled_at' => gmdate( DATE_ATOM, $scheduled ),
			'creator_user_id' => get_current_user_id(),
			'title' => $title,
			'post_type' => $post_type,
			'content_html' => $content,
			'excerpt' => $excerpt,
			'category_ids' => $taxonomies['category_ids'],
			'tag_ids' => $taxonomies['tag_ids'],
			'source_urls' => $sources,
			'post_id' => 0,
			'last_error' => '',
		);
		$job['fingerprint'] = $this->editorial_job_fingerprint( $job );
		$jobs[ $id ] = $job;
		$this->save_editorial_jobs( $jobs );
		wp_schedule_single_event( max( time() + 5, $scheduled ), 'animeoid_control_run_editorial_job', array( $id ) );
		$this->audit->record( 'create_editorial_job', 'editorial_job', 0, 'success', 'Draft-only editorial job queued.', array( 'job_id' => $id, 'scheduled_at' => $job['scheduled_at'] ), $this->request_id( $request ) );
		return new WP_REST_Response( $this->prepare_editorial_job( $job, true ), 201 );
	}

	public function list_editorial_jobs( WP_REST_Request $request ) {
		$status = sanitize_key( (string) $request->get_param( 'status' ) );
		$allowed = array( '', 'queued', 'paused', 'running', 'completed', 'cancelled', 'failed' );
		if ( ! in_array( $status, $allowed, true ) ) { return new WP_Error( 'animeoid_control_invalid_status', 'Unsupported editorial job status.', array( 'status' => 400 ) ); }
		$limit = max( 1, min( 50, absint( $request->get_param( 'limit' ) ?: 20 ) ) );
		$items = array();
		foreach ( $this->editorial_jobs() as $job ) { if ( '' !== $status && $status !== (string) ( $job['status'] ?? '' ) ) { continue; } $items[] = $this->prepare_editorial_job( $job, false ); if ( count( $items ) >= $limit ) { break; } }
		return rest_ensure_response( array( 'items' => $items, 'limit' => $limit ) );
	}

	public function get_editorial_job( WP_REST_Request $request ) {
		$job = $this->editorial_job( (string) $request->get_param( 'job_id' ) );
		return is_wp_error( $job ) ? $job : rest_ensure_response( $this->prepare_editorial_job( $job, true ) );
	}

	public function pause_editorial_job( WP_REST_Request $request ) { return $this->set_editorial_job_state( $request, 'paused' ); }
	public function resume_editorial_job( WP_REST_Request $request ) { return $this->set_editorial_job_state( $request, 'queued' ); }
	public function cancel_editorial_job( WP_REST_Request $request ) { return $this->set_editorial_job_state( $request, 'cancelled' ); }

	public function run_editorial_job_once( WP_REST_Request $request ) {
		if ( ! filter_var( $request->get_param( 'confirm' ), FILTER_VALIDATE_BOOLEAN ) ) { return new WP_Error( 'animeoid_control_confirmation_required', 'Set confirm=true to create the prepared WordPress draft now.', array( 'status' => 409 ) ); }
		$result = $this->execute_editorial_job( (string) $request->get_param( 'job_id' ), true );
		return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
	}

	public function run_editorial_job_cron( string $job_id ): void {
		if ( Animeoid_Control_Security::background_paused( 'animeoid_control_run_editorial_job', array( $job_id ) ) ) { return; }
		$this->execute_editorial_job( $job_id, false );
	}

	public function list_woocommerce_products( WP_REST_Request $request ) {
		$available = $this->woocommerce_available();
		if ( is_wp_error( $available ) ) { return $available; }
		$page = max( 1, absint( $request->get_param( 'page' ) ?: 1 ) );
		$limit = max( 1, min( 50, absint( $request->get_param( 'per_page' ) ?: 20 ) ) );
		$status = sanitize_key( (string) ( $request->get_param( 'status' ) ?: 'any' ) );
		if ( ! in_array( $status, array( 'any', 'draft', 'pending', 'private', 'publish' ), true ) ) { return new WP_Error( 'animeoid_control_invalid_status', 'Unsupported product status.', array( 'status' => 400 ) ); }
		$args = array( 'limit' => $limit, 'page' => $page, 'paginate' => true, 'orderby' => 'date', 'order' => 'DESC' );
		if ( 'any' !== $status ) { $args['status'] = $status; }
		$search = sanitize_text_field( (string) $request->get_param( 'search' ) );
		if ( '' !== $search ) { $args['search'] = '*' . $search . '*'; }
		$result = wc_get_products( $args );
		$products = is_object( $result ) && isset( $result->products ) ? $result->products : ( is_array( $result ) ? $result : array() );
		$items = array(); foreach ( $products as $product ) { if ( $product instanceof WC_Product ) { $items[] = $this->prepare_product( $product, false ); } }
		return rest_ensure_response( array( 'items' => $items, 'page' => $page, 'per_page' => $limit, 'total' => (int) ( $result->total ?? count( $items ) ), 'total_pages' => (int) ( $result->max_num_pages ?? 1 ) ) );
	}

	public function get_woocommerce_product( WP_REST_Request $request ) {
		$available = $this->woocommerce_available(); if ( is_wp_error( $available ) ) { return $available; }
		$product = wc_get_product( absint( $request['id'] ) );
		if ( ! $product ) { return new WP_Error( 'animeoid_control_not_found', 'Product not found.', array( 'status' => 404 ) ); }
		return rest_ensure_response( $this->prepare_product( $product, true ) );
	}

	public function create_woocommerce_product_draft( WP_REST_Request $request ) {
		$available = $this->woocommerce_available(); if ( is_wp_error( $available ) ) { return $available; }
		$name = sanitize_text_field( (string) $request->get_param( 'name' ) );
		if ( '' === $name ) { return new WP_Error( 'animeoid_control_product_name', 'A product name is required.', array( 'status' => 400 ) ); }
		$product = new WC_Product_Simple();
		$product->set_name( $name );
		$product->set_status( 'draft' );
		$prepared = $this->apply_product_fields( $product, $request, true );
		if ( is_wp_error( $prepared ) ) { return $prepared; }
		$product_id = $product->save();
		if ( ! $product_id ) { return new WP_Error( 'animeoid_control_product_save_failed', 'WooCommerce could not save the draft product.', array( 'status' => 500 ) ); }
		$this->audit->record( 'create_woocommerce_product_draft', 'product', $product_id, 'success', 'Simple WooCommerce draft product created.', array( 'fields' => $prepared ), $this->request_id( $request ) );
		// Reload persisted dates and hook-adjusted state before issuing the next write fingerprint.
		return new WP_REST_Response( $this->prepare_product( wc_get_product( $product_id ), true ), 201 );
	}

	public function update_woocommerce_product( WP_REST_Request $request ) {
		$available = $this->woocommerce_available(); if ( is_wp_error( $available ) ) { return $available; }
		$product = wc_get_product( absint( $request['id'] ) );
		if ( ! $product ) { return new WP_Error( 'animeoid_control_not_found', 'Product not found.', array( 'status' => 404 ) ); }
		if ( ! $product->is_type( 'simple' ) ) { return new WP_Error( 'animeoid_control_product_type', 'This release updates simple WooCommerce products only.', array( 'status' => 409 ) ); }
		$expected = strtolower( trim( (string) $request->get_param( 'expected_fingerprint' ) ) );
		$current = $this->product_fingerprint( $product );
		if ( ! preg_match( '/^[a-f0-9]{64}$/', $expected ) ) { return new WP_Error( 'animeoid_control_fingerprint_required', 'A valid expected_fingerprint from get_woocommerce_product is required.', array( 'status' => 428 ) ); }
		if ( ! hash_equals( $current, $expected ) ) { return new WP_Error( 'animeoid_control_stale_product', 'The product changed after it was read. Re-read it before updating.', array( 'status' => 409, 'current_fingerprint' => $current ) ); }
		$status = $request->has_param( 'status' ) ? sanitize_key( (string) $request->get_param( 'status' ) ) : $product->get_status();
		$live_mutation = 'publish' === $product->get_status() || 'publish' === $status || $request->has_param( 'stock_quantity' ) || $request->has_param( 'regular_price' ) || $request->has_param( 'sale_price' );
		if ( $live_mutation && ! filter_var( $request->get_param( 'confirm' ), FILTER_VALIDATE_BOOLEAN ) ) { return new WP_Error( 'animeoid_control_confirmation_required', 'Set confirm=true to change a live product, price, or stock level.', array( 'status' => 409 ) ); }
		if ( 'publish' === $status && 'publish' !== $product->get_status() && ! filter_var( $request->get_param( 'confirm_publish' ), FILTER_VALIDATE_BOOLEAN ) ) { return new WP_Error( 'animeoid_control_confirmation_required', 'Set confirm_publish=true to publish this product.', array( 'status' => 409 ) ); }
		$prepared = $this->apply_product_fields( $product, $request, false );
		if ( is_wp_error( $prepared ) ) { return $prepared; }
		if ( empty( $prepared ) ) { $payload = $this->prepare_product( $product, true ); $payload['unchanged'] = true; return rest_ensure_response( $payload ); }
		$product->save();
		$this->audit->record( 'update_woocommerce_product', 'product', $product->get_id(), 'success', 'Simple WooCommerce product updated.', array( 'fields' => $prepared ), $this->request_id( $request ) );
		// Match a subsequent fresh read, including the database modification time.
		return rest_ensure_response( $this->prepare_product( wc_get_product( $product->get_id() ), true ) );
	}

	public function list_woocommerce_orders( WP_REST_Request $request ) {
		$available = $this->woocommerce_available(); if ( is_wp_error( $available ) ) { return $available; }
		$page = max( 1, absint( $request->get_param( 'page' ) ?: 1 ) );
		$limit = max( 1, min( 50, absint( $request->get_param( 'per_page' ) ?: 20 ) ) );
		$args = array( 'limit' => $limit, 'page' => $page, 'paginate' => true, 'orderby' => 'date', 'order' => 'DESC', 'return' => 'objects' );
		$status = sanitize_key( (string) $request->get_param( 'status' ) ); if ( '' !== $status && 'any' !== $status ) { $args['status'] = $status; }
		$result = wc_get_orders( $args );
		$orders = is_object( $result ) && isset( $result->orders ) ? $result->orders : ( is_array( $result ) ? $result : array() );
		$items = array(); foreach ( $orders as $order ) { if ( $order instanceof WC_Order ) { $items[] = $this->prepare_order( $order ); } }
		return rest_ensure_response( array( 'items' => $items, 'page' => $page, 'per_page' => $limit, 'total' => (int) ( $result->total ?? count( $items ) ), 'total_pages' => (int) ( $result->max_num_pages ?? 1 ), 'privacy' => 'Customer names, emails, addresses, IPs, payment details, notes, and transaction IDs are intentionally omitted.' ) );
	}

	public function get_woocommerce_order( WP_REST_Request $request ) {
		$available = $this->woocommerce_available(); if ( is_wp_error( $available ) ) { return $available; }
		$order = wc_get_order( absint( $request['id'] ) );
		if ( ! $order ) { return new WP_Error( 'animeoid_control_not_found', 'Order not found.', array( 'status' => 404 ) ); }
		$data = $this->prepare_order( $order );
		$data['privacy'] = 'Customer names, emails, addresses, IPs, payment details, notes, and transaction IDs are intentionally omitted.';
		return rest_ensure_response( $data );
	}

	private function extract_links( string $html ): array {
		$links = array();
		if ( preg_match_all( '/<a\b[^>]*\bhref\s*=\s*(["\'])(.*?)\1/is', $html, $matches ) ) {
			foreach ( $matches[2] as $href ) {
				$href = trim( html_entity_decode( wp_strip_all_tags( (string) $href ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
				if ( '' === $href || '#' === $href[0] || preg_match( '#^(mailto|tel|javascript|data):#i', $href ) ) { continue; }
				$links[ $href ] = true;
			}
		}
		return array_keys( $links );
	}

	/** Returns null when the link needs a network check and this call's budget is spent. */
	private function inspect_link( string $href, bool $include_external, int &$network_checks ): ?array {
		$url = $this->absolute_internal_url( $href );
		$internal = $this->is_same_site_url( $url );
		$result = array( 'href' => $href, 'resolved_url' => $url, 'kind' => $internal ? 'internal' : 'external', 'status' => 'unverified', 'http_status' => 0, 'reason' => '' );
		if ( ! $internal && ! $include_external ) { $result['status'] = 'skipped'; $result['reason'] = 'External checks were not requested.'; return $result; }
		if ( ! $internal && ! Animeoid_Control_Consent::granted() ) { $result['status'] = 'unverified'; $result['reason'] = Animeoid_Control_Consent::message( (string) wp_parse_url( $url, PHP_URL_HOST ) ); return $result; }
		if ( ! $internal && ( 'https' !== strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) || ! wp_http_validate_url( $url ) ) ) { $result['status'] = 'unverified'; $result['reason'] = 'External URL is not a public HTTPS target and was not fetched.'; return $result; }
		if ( $internal ) {
			$post_id = url_to_postid( $url );
			if ( $post_id ) {
				$status = get_post_status( $post_id );
				$result['status'] = 'publish' === $status ? 'ok' : 'broken';
				$result['reason'] = 'publish' === $status ? 'Resolved to published WordPress content.' : 'Resolved to non-public WordPress content.';
				$result['target_post_id'] = $post_id;
				return $result;
			}
		}
		if ( $network_checks >= self::MAX_NETWORK_CHECKS ) { return null; }
		$network_checks++;
		$response = wp_safe_remote_head( $url, array( 'timeout' => 6, 'redirection' => 3, 'user-agent' => 'Animeoid-Control-Link-Audit/' . ANIMEOID_CONTROL_VERSION ) );
		$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		if ( 405 === $code ) { $response = wp_safe_remote_get( $url, array( 'timeout' => 6, 'redirection' => 3, 'limit_response_size' => 2048, 'user-agent' => 'Animeoid-Control-Link-Audit/' . ANIMEOID_CONTROL_VERSION ) ); $code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response ); }
		$result['http_status'] = $code;
		if ( is_wp_error( $response ) ) { $result['status'] = 'unverified'; $result['reason'] = sanitize_text_field( $response->get_error_message() ); }
		elseif ( $code >= 200 && $code < 300 ) { $result['status'] = 'ok'; $result['reason'] = 'HTTP success.'; }
		elseif ( $code >= 300 && $code < 400 ) { $result['status'] = 'redirected'; $result['reason'] = 'HTTP redirect.'; }
		elseif ( in_array( $code, array( 401, 403, 429 ), true ) ) { $result['status'] = 'unverified'; $result['reason'] = 'Target blocked or rate-limited automated checking.'; }
		else { $result['status'] = 'broken'; $result['reason'] = 'HTTP error status.'; }
		return $result;
	}

	private function absolute_internal_url( string $url ): string {
		$url = trim( $url );
		if ( 0 === strpos( $url, '//' ) ) { return 'https:' . $url; }
		if ( 0 === strpos( $url, '/' ) ) { return home_url( $url ); }
		if ( ! wp_parse_url( $url, PHP_URL_SCHEME ) ) { return home_url( '/' . ltrim( $url, '/' ) ); }
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$site = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		if ( preg_replace( '/^www\./', '', $host ) === preg_replace( '/^www\./', '', $site ) && 'https' === wp_parse_url( home_url( '/' ), PHP_URL_SCHEME ) && 'http' === wp_parse_url( $url, PHP_URL_SCHEME ) ) {
			$url = set_url_scheme( $url, 'https' );
		}
		return esc_url_raw( $url );
	}

	private function is_same_site_url( string $url ): bool {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$site = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		return '' !== $host && preg_replace( '/^www\./', '', $host ) === preg_replace( '/^www\./', '', $site );
	}

	private function text_tokens( string $text ): array {
		$text = strtolower( remove_accents( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
		preg_match_all( '/[a-z0-9]{3,}/', $text, $matches );
		$stop = array_flip( array( 'the','and','for','that','with','this','from','your','you','are','was','were','have','has','had','not','but','what','when','where','how','why','into','about','our','out','can','will','all','more','than','its','their','they','them','then','also','just','over','under','new','best','guide','article','anime','animation' ) );
		$out = array(); foreach ( $matches[0] as $token ) { if ( ! isset( $stop[ $token ] ) ) { $out[ $token ] = true; } }
		return array_keys( $out );
	}

	private function post_fingerprint( WP_Post $post ): string {
		return hash( 'sha256', wp_json_encode( array( 'id' => (int) $post->ID, 'status' => $post->post_status, 'title' => $post->post_title, 'content' => $post->post_content, 'modified_gmt' => $post->post_modified_gmt ) ) );
	}

	private function woocommerce_available() {
		if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wc_get_product' ) || ! function_exists( 'wc_get_products' ) ) {
			return new WP_Error( 'animeoid_control_integration_unavailable', 'WooCommerce is not active; conditional product and order tools are unavailable.', array( 'status' => 501 ) );
		}
		return true;
	}

	private function prepare_product( WC_Product $product, bool $full ): array {
		$data = array(
			'id' => $product->get_id(), 'type' => $product->get_type(), 'status' => $product->get_status(), 'name' => $product->get_name(), 'slug' => $product->get_slug(), 'url' => $product->is_visible() ? get_permalink( $product->get_id() ) : '',
			'sku' => $product->get_sku(), 'regular_price' => $product->get_regular_price(), 'sale_price' => $product->get_sale_price(), 'price' => $product->get_price(), 'manage_stock' => $product->get_manage_stock(), 'stock_quantity' => $product->get_stock_quantity(), 'stock_status' => $product->get_stock_status(),
			'image_id' => $product->get_image_id(), 'category_ids' => array_map( 'intval', $product->get_category_ids() ), 'tag_ids' => array_map( 'intval', $product->get_tag_ids() ), 'date_modified' => $product->get_date_modified() ? $product->get_date_modified()->date( DATE_ATOM ) : '',
			'fingerprint' => $this->product_fingerprint( $product ),
		);
		if ( $full ) { $data['description'] = $product->get_description(); $data['short_description'] = $product->get_short_description(); $data['gallery_image_ids'] = array_map( 'intval', $product->get_gallery_image_ids() ); }
		return $data;
	}

	private function product_fingerprint( WC_Product $product ): string {
		return hash( 'sha256', wp_json_encode( array( 'id' => $product->get_id(), 'type' => $product->get_type(), 'status' => $product->get_status(), 'name' => $product->get_name(), 'description' => $product->get_description(), 'short_description' => $product->get_short_description(), 'slug' => $product->get_slug(), 'sku' => $product->get_sku(), 'regular_price' => $product->get_regular_price(), 'sale_price' => $product->get_sale_price(), 'manage_stock' => $product->get_manage_stock(), 'stock_quantity' => $product->get_stock_quantity(), 'stock_status' => $product->get_stock_status(), 'image_id' => $product->get_image_id(), 'gallery' => $product->get_gallery_image_ids(), 'categories' => $product->get_category_ids(), 'tags' => $product->get_tag_ids(), 'modified' => $product->get_date_modified() ? $product->get_date_modified()->getTimestamp() : 0 ) ) );
	}

	private function apply_product_fields( WC_Product $product, WP_REST_Request $request, bool $creating ) {
		$changed = array();
		$text_fields = array( 'name' => 'set_name', 'slug' => 'set_slug', 'description' => 'set_description', 'short_description' => 'set_short_description' );
		foreach ( $text_fields as $field => $setter ) {
			if ( ! $request->has_param( $field ) ) { continue; }
			$value = in_array( $field, array( 'description', 'short_description' ), true ) ? wp_kses_post( (string) $request->get_param( $field ) ) : sanitize_text_field( (string) $request->get_param( $field ) );
			$product->{$setter}( $value ); $changed[] = $field;
		}
		foreach ( array( 'regular_price', 'sale_price' ) as $field ) {
			if ( ! $request->has_param( $field ) ) { continue; }
			$value = trim( (string) $request->get_param( $field ) );
			if ( '' !== $value && ( ! is_numeric( $value ) || (float) $value < 0 ) ) { return new WP_Error( 'animeoid_control_invalid_price', $field . ' must be empty or a non-negative number.', array( 'status' => 400 ) ); }
			$method = 'set_' . $field; $product->{$method}( '' === $value ? '' : wc_format_decimal( $value ) ); $changed[] = $field;
		}
		if ( $request->has_param( 'sku' ) ) {
			$sku = sanitize_text_field( (string) $request->get_param( 'sku' ) );
			if ( '' !== $sku && function_exists( 'wc_product_has_unique_sku' ) && ! wc_product_has_unique_sku( $product->get_id(), $sku ) ) { return new WP_Error( 'animeoid_control_duplicate_sku', 'That SKU is already assigned to another product.', array( 'status' => 409 ) ); }
			$product->set_sku( $sku ); $changed[] = 'sku';
		}
		if ( $request->has_param( 'manage_stock' ) ) { $product->set_manage_stock( filter_var( $request->get_param( 'manage_stock' ), FILTER_VALIDATE_BOOLEAN ) ); $changed[] = 'manage_stock'; }
		if ( $request->has_param( 'stock_quantity' ) ) { $stock = (int) $request->get_param( 'stock_quantity' ); if ( $stock < 0 ) { return new WP_Error( 'animeoid_control_invalid_stock', 'stock_quantity cannot be negative.', array( 'status' => 400 ) ); } $product->set_manage_stock( true ); $product->set_stock_quantity( $stock ); $changed[] = 'stock_quantity'; }
		if ( $request->has_param( 'stock_status' ) ) { $stock_status = sanitize_key( (string) $request->get_param( 'stock_status' ) ); if ( ! in_array( $stock_status, array( 'instock', 'outofstock', 'onbackorder' ), true ) ) { return new WP_Error( 'animeoid_control_invalid_stock', 'Unsupported stock_status.', array( 'status' => 400 ) ); } $product->set_stock_status( $stock_status ); $changed[] = 'stock_status'; }
		if ( $request->has_param( 'status' ) && ! $creating ) { $status = sanitize_key( (string) $request->get_param( 'status' ) ); if ( ! in_array( $status, array( 'draft', 'pending', 'private', 'publish' ), true ) ) { return new WP_Error( 'animeoid_control_invalid_status', 'Unsupported product status.', array( 'status' => 400 ) ); } $product->set_status( $status ); $changed[] = 'status'; }
		foreach ( array( 'category_ids' => 'product_cat', 'tag_ids' => 'product_tag' ) as $field => $taxonomy ) {
			if ( ! $request->has_param( $field ) ) { continue; }
			$ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $request->get_param( $field ) ) ) ) );
			if ( count( $ids ) > 50 ) { return new WP_Error( 'animeoid_control_term_limit', 'Product taxonomy assignments are limited to 50 IDs.', array( 'status' => 400 ) ); }
			foreach ( $ids as $id ) { if ( ! term_exists( $id, $taxonomy ) ) { return new WP_Error( 'animeoid_control_term_not_found', 'A requested product taxonomy term does not exist.', array( 'status' => 400 ) ); } }
			$method = 'category_ids' === $field ? 'set_category_ids' : 'set_tag_ids'; $product->{$method}( $ids ); $changed[] = $field;
		}
		foreach ( array( 'image_id' => 'set_image_id', 'gallery_image_ids' => 'set_gallery_image_ids' ) as $field => $setter ) {
			if ( ! $request->has_param( $field ) ) { continue; }
			$ids = 'image_id' === $field ? array( absint( $request->get_param( $field ) ) ) : array_values( array_unique( array_filter( array_map( 'absint', (array) $request->get_param( $field ) ) ) ) );
			if ( count( $ids ) > 20 ) { return new WP_Error( 'animeoid_control_image_limit', 'Product gallery is limited to 20 images.', array( 'status' => 400 ) ); }
			foreach ( $ids as $id ) { if ( $id && ( 'attachment' !== get_post_type( $id ) || 0 !== strpos( (string) get_post_mime_type( $id ), 'image/' ) ) ) { return new WP_Error( 'animeoid_control_invalid_image', 'Every product image ID must identify a WordPress image attachment.', array( 'status' => 400 ) ); } }
			$product->{$setter}( 'image_id' === $field ? (int) ( $ids[0] ?? 0 ) : $ids ); $changed[] = $field;
		}
		return array_values( array_unique( $changed ) );
	}

	private function prepare_order( WC_Order $order ): array {
		$items = array(); foreach ( $order->get_items( 'line_item' ) as $item ) { $items[] = array( 'product_id' => (int) $item->get_product_id(), 'variation_id' => (int) $item->get_variation_id(), 'name' => sanitize_text_field( $item->get_name() ), 'quantity' => (int) $item->get_quantity(), 'subtotal' => (string) $item->get_subtotal(), 'total' => (string) $item->get_total() ); if ( count( $items ) >= 100 ) { break; } }
		return array( 'id' => $order->get_id(), 'status' => $order->get_status(), 'currency' => $order->get_currency(), 'total' => $order->get_total(), 'subtotal' => $order->get_subtotal(), 'discount_total' => $order->get_discount_total(), 'shipping_total' => $order->get_shipping_total(), 'tax_total' => $order->get_total_tax(), 'item_count' => $order->get_item_count(), 'date_created' => $order->get_date_created() ? $order->get_date_created()->date( DATE_ATOM ) : '', 'date_modified' => $order->get_date_modified() ? $order->get_date_modified()->date( DATE_ATOM ) : '', 'items' => $items );
	}

	private function editorial_schedule_time( string $raw ) {
		if ( '' === trim( $raw ) ) { return time() + 60; }
		try { $date = new DateTimeImmutable( $raw ); } catch ( Throwable $error ) { return new WP_Error( 'animeoid_control_editorial_schedule', 'scheduled_at must be a valid ISO 8601 timestamp.', array( 'status' => 400 ) ); }
		$timestamp = $date->getTimestamp();
		if ( $timestamp < time() - 300 || $timestamp > time() + 180 * DAY_IN_SECONDS ) { return new WP_Error( 'animeoid_control_editorial_schedule', 'scheduled_at must be between now and 180 days from now.', array( 'status' => 400 ) ); }
		return max( time() + 5, $timestamp );
	}

	private function editorial_taxonomies( WP_REST_Request $request, string $post_type ) {
		$out = array( 'category_ids' => array(), 'tag_ids' => array() );
		if ( 'page' === $post_type && ( $request->has_param( 'category_ids' ) || $request->has_param( 'tag_ids' ) ) ) { return new WP_Error( 'animeoid_control_editorial_taxonomy', 'Category and tag assignments are supported for posts only.', array( 'status' => 400 ) ); }
		foreach ( array( 'category_ids' => 'category', 'tag_ids' => 'post_tag' ) as $field => $taxonomy ) {
			$ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $request->get_param( $field ) ) ) ) );
			if ( count( $ids ) > 25 ) { return new WP_Error( 'animeoid_control_editorial_taxonomy', 'Editorial taxonomy assignments are limited to 25 IDs per taxonomy.', array( 'status' => 400 ) ); }
			foreach ( $ids as $id ) { if ( ! term_exists( $id, $taxonomy ) ) { return new WP_Error( 'animeoid_control_term_not_found', 'A requested editorial taxonomy term does not exist.', array( 'status' => 400 ) ); } }
			$out[ $field ] = $ids;
		}
		return $out;
	}

	private function editorial_sources( $raw ) {
		$items = is_array( $raw ) ? array_slice( $raw, 0, 10 ) : array(); $out = array();
		foreach ( $items as $url ) {
			$url = esc_url_raw( trim( (string) $url ) );
			$public = '' === $url ? false : Animeoid_Control_Consent::validate_public_url( $url );
			if ( is_wp_error( $public ) ) { return $public; }
			if ( '' === $url || 'https' !== strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) || true !== $public ) { return new WP_Error( 'animeoid_control_editorial_source', 'Every source URL must be a public HTTPS URL.', array( 'status' => 400 ) ); }
			$out[] = $url;
		}
		return array_values( array_unique( $out ) );
	}

	private function editorial_jobs(): array {
		$jobs = get_option( self::EDITORIAL_JOBS_OPTION, array() );
		$jobs = is_array( $jobs ) ? $jobs : array();
		uasort( $jobs, static fn( $a, $b ) => strcmp( (string) ( $b['created_at'] ?? '' ), (string) ( $a['created_at'] ?? '' ) ) );
		return $jobs;
	}

	private function save_editorial_jobs( array $jobs ): void {
		$cutoff = time() - 180 * DAY_IN_SECONDS;
		foreach ( $jobs as $id => $job ) { if ( in_array( (string) ( $job['status'] ?? '' ), array( 'completed', 'cancelled', 'failed' ), true ) && strtotime( (string) ( $job['updated_at'] ?? '' ) ) < $cutoff ) { unset( $jobs[ $id ] ); } }
		$jobs = array_slice( $jobs, 0, self::MAX_EDITORIAL_JOBS, true );
		update_option( self::EDITORIAL_JOBS_OPTION, $jobs, false );
	}

	private function editorial_job( string $id ) {
		$id = sanitize_text_field( $id );
		if ( ! preg_match( '/^editorial-[0-9]{8}-[0-9]{6}-[a-f0-9]{12}$/', $id ) ) { return new WP_Error( 'animeoid_control_editorial_job_id', 'Invalid editorial job ID.', array( 'status' => 400 ) ); }
		$jobs = $this->editorial_jobs();
		return isset( $jobs[ $id ] ) && is_array( $jobs[ $id ] ) ? $jobs[ $id ] : new WP_Error( 'animeoid_control_not_found', 'Editorial job not found.', array( 'status' => 404 ) );
	}

	private function set_editorial_job_state( WP_REST_Request $request, string $state ) {
		$id = (string) $request->get_param( 'job_id' ); $job = $this->editorial_job( $id ); if ( is_wp_error( $job ) ) { return $job; }
		$current = (string) ( $job['status'] ?? '' );
		if ( $state === $current ) { $out = $this->prepare_editorial_job( $job, false ); $out['unchanged'] = true; return rest_ensure_response( $out ); }
		if ( in_array( $current, array( 'completed', 'cancelled' ), true ) ) { return new WP_Error( 'animeoid_control_editorial_state', 'Completed or cancelled editorial jobs cannot be changed.', array( 'status' => 409 ) ); }
		if ( 'queued' === $state && 'paused' !== $current ) { return new WP_Error( 'animeoid_control_editorial_state', 'Only a paused editorial job can be resumed.', array( 'status' => 409 ) ); }
		if ( 'paused' === $state && 'queued' !== $current ) { return new WP_Error( 'animeoid_control_editorial_state', 'Only a queued editorial job can be paused.', array( 'status' => 409 ) ); }
		wp_clear_scheduled_hook( 'animeoid_control_run_editorial_job', array( $id ) );
		$job['status'] = $state; $job['updated_at'] = gmdate( DATE_ATOM ); $job['fingerprint'] = $this->editorial_job_fingerprint( $job );
		$jobs = $this->editorial_jobs(); $jobs[ $id ] = $job; $this->save_editorial_jobs( $jobs );
		if ( 'queued' === $state ) { wp_schedule_single_event( max( time() + 5, strtotime( (string) $job['scheduled_at'] ) ), 'animeoid_control_run_editorial_job', array( $id ) ); }
		$this->audit->record( $state . '_editorial_job', 'editorial_job', 0, 'success', ucfirst( $state ) . ' editorial job.', array( 'job_id' => $id ), $this->request_id( $request ) );
		return rest_ensure_response( $this->prepare_editorial_job( $job, false ) );
	}

	private function execute_editorial_job( string $id, bool $manual ) {
		$job = $this->editorial_job( $id ); if ( is_wp_error( $job ) ) { return $job; }
		if ( 'completed' === (string) $job['status'] && ! empty( $job['post_id'] ) ) { $out = $this->prepare_editorial_job( $job, false ); $out['unchanged'] = true; return $out; }
		if ( 'queued' !== (string) $job['status'] ) { return new WP_Error( 'animeoid_control_editorial_state', 'Only a queued editorial job can run.', array( 'status' => 409 ) ); }
		if ( ! $manual && strtotime( (string) $job['scheduled_at'] ) > time() + 5 ) { return new WP_Error( 'animeoid_control_editorial_not_due', 'The editorial job is not due yet.', array( 'status' => 409 ) ); }
		$job['status'] = 'running'; $job['updated_at'] = gmdate( DATE_ATOM ); $jobs = $this->editorial_jobs(); $jobs[ $id ] = $job; $this->save_editorial_jobs( $jobs );
		$post_id = wp_insert_post( array( 'post_type' => $job['post_type'], 'post_status' => 'draft', 'post_title' => wp_slash( $job['title'] ), 'post_content' => wp_slash( $job['content_html'] ), 'post_excerpt' => wp_slash( $job['excerpt'] ), 'post_author' => absint( $job['creator_user_id'] ) ), true );
		if ( is_wp_error( $post_id ) ) { $job['status'] = 'failed'; $job['last_error'] = sanitize_text_field( $post_id->get_error_message() ); $job['updated_at'] = gmdate( DATE_ATOM ); $jobs[ $id ] = $job; $this->save_editorial_jobs( $jobs ); $this->audit->record( 'run_editorial_job', 'editorial_job', 0, 'error', 'Editorial job could not create its draft.', array( 'job_id' => $id, 'error_class' => (string) $post_id->get_error_code() ) ); return new WP_Error( 'animeoid_control_editorial_failed', 'The editorial job could not create its WordPress draft.', array( 'status' => 500 ) ); }
		if ( 'post' === $job['post_type'] ) { wp_set_post_terms( $post_id, $job['category_ids'], 'category', false ); wp_set_post_terms( $post_id, $job['tag_ids'], 'post_tag', false ); }
		update_post_meta( $post_id, '_animeoid_control_editorial_job_id', $id );
		update_post_meta( $post_id, '_animeoid_control_source_urls', $job['source_urls'] );
		$job['status'] = 'completed'; $job['post_id'] = (int) $post_id; $job['updated_at'] = gmdate( DATE_ATOM ); $job['last_error'] = ''; $job['fingerprint'] = $this->editorial_job_fingerprint( $job );
		$jobs = $this->editorial_jobs(); $jobs[ $id ] = $job; $this->save_editorial_jobs( $jobs );
		$this->audit->record( 'run_editorial_job', 'post', $post_id, 'success', 'Editorial job created a draft for human review.', array( 'job_id' => $id, 'manual' => $manual ) );
		return $this->prepare_editorial_job( $job, false );
	}

	private function editorial_job_fingerprint( array $job ): string { $copy = $job; unset( $copy['fingerprint'] ); return hash( 'sha256', wp_json_encode( $copy ) ); }

	private function prepare_editorial_job( array $job, bool $include_content ): array {
		$out = $job; if ( ! $include_content ) { unset( $out['content_html'] ); $out['content_bytes'] = strlen( (string) ( $job['content_html'] ?? '' ) ); }
		$out['guarantee'] = 'This job can create a WordPress draft only. It cannot generate or publish content.';
		return $out;
	}

	private function request_id( WP_REST_Request $request ): string {
		return sanitize_text_field( (string) $request->get_header( 'x-animeoid-request-id' ) );
	}
}
