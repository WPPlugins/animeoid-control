<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Carries safe machine-readable controller errors through the MCP dispatcher. */
final class Animeoid_Control_Tool_Exception extends RuntimeException {
	private string $machine_code;
	private int $http_status;
	private array $details;

	public function __construct( string $machine_code, string $message, int $http_status = 0, array $details = array() ) {
		parent::__construct( $message );
		$this->machine_code = $machine_code;
		$this->http_status  = $http_status;
		$this->details      = $details;
	}

	public function machine_code(): string { return $this->machine_code; }
	public function http_status(): int { return $this->http_status; }
	public function details(): array { return $this->details; }
}

/**
 * WordPress-hosted OAuth + MCP endpoint for Animeoid Control.
 *
 * This removes the need for a separate Cloudflare Worker. OAuth authorization
 * happens through the normal WordPress login and an explicit admin approval
 * screen. The MCP endpoint then dispatches only to the plugin's audited,
 * allow-listed controller methods.
 */
final class Animeoid_Control_MCP_Server {
	/** 1.8.0 renamed misspelled tools. Old names keep working so existing connections never break. */
	private const LEGACY_TOOL_NAMES = array(
		'get_animoid_article_engine_status' => 'get_animeoid_article_engine_status',
		'build_animoid_article_research_pack' => 'build_animeoid_article_research_pack',
		'generate_animoid_article_brief' => 'generate_animeoid_article_brief',
		'generate_animoid_article_draft' => 'generate_animeoid_article_draft',
		'review_animoid_article' => 'review_animeoid_article',
	);
	private const NAMESPACE             = 'animeoid-control/v1';
	private const MCP_PROTOCOL_VERSION  = '2025-06-18';
	private const TOOL_PAGE_SIZE         = 60;

	private Animeoid_Control_Auth $auth;
	private Animeoid_Control_Audit_Log $audit;
	private Animeoid_Control_REST_Controller $rest;
	private Animeoid_Control_Ops_Controller $ops;
	private ?Animeoid_Control_Theme_Workspace $theme;
	private Animeoid_Control_OAuth_Store $store;
	private Animeoid_Control_V1_Controller $v1;
	private Animeoid_Control_Growth_Controller $growth;
	private Animeoid_Control_Undo $undo;
	private Animeoid_Control_Parity_Controller $parity;
	private Animeoid_Article_Engine $article_engine;
	private Animeoid_Control_Workflows $workflows;
	private Animeoid_Control_Workflow_Services $workflow_services;
	private ?array $tools = null;
	private ?string $authorization_issuer_override = null;

	public function __construct(
		Animeoid_Control_Auth $auth,
		Animeoid_Control_Audit_Log $audit,
		Animeoid_Control_REST_Controller $rest,
		Animeoid_Control_Ops_Controller $ops,
		?Animeoid_Control_Theme_Workspace $theme,
		Animeoid_Control_OAuth_Store $store,
		?Animeoid_Control_V1_Controller $v1 = null,
		?Animeoid_Control_Growth_Controller $growth = null,
		?Animeoid_Control_Parity_Controller $parity = null,
		?Animeoid_Article_Engine $article_engine = null
	) {
		$this->auth  = $auth;
		$this->audit = $audit;
		$this->rest  = $rest;
		$this->ops   = $ops;
		$this->theme = $theme;
		$this->store = $store;
		$this->v1    = $v1 ?: new Animeoid_Control_V1_Controller( $auth, $audit, $rest, $ops, $theme );
		$this->growth = $growth ?: new Animeoid_Control_Growth_Controller( $auth, $audit, $this->rest, $this->v1 );
		$this->parity = $parity ?: new Animeoid_Control_Parity_Controller( $audit, $this->rest, $this->v1 );
		$this->article_engine = $article_engine ?: new Animeoid_Article_Engine( $auth, $audit, $this->parity );
		$this->undo = new Animeoid_Control_Undo( $audit );
		$this->workflows = new Animeoid_Control_Workflows( $audit, $this->parity, $this->rest );
		$this->workflow_services = new Animeoid_Control_Workflow_Services( $audit );

		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * 2.0.0: AI apps connect only through the Animeoid account service (Hub), which reaches this website over the
	 * signed relay route (Animeoid_Control_Relay_Client). This plugin no longer offers its own AI address or AI
	 * sign-in. Only a public health check remains here.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/health',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'health' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	public function health(): WP_REST_Response {
		$catalog = $this->public_tool_catalog();
		return $this->no_store_response(
			array(
				'ok'                => true,
				'service'           => 'animeoid-control',
				'version'           => ANIMEOID_CONTROL_VERSION,
				'hosting'           => 'wordpress',
				'connection'        => 'animeoid-account',
				'tool_count'        => count( $catalog ),
				'tool_catalog_hash' => $this->tool_catalog_hash( $catalog ),
			)
		);
	}

	/**
	 * Dispatch an MCP request that has already been authenticated by the Animeoid
	 * Relay Hub. The relay signature is verified by Animeoid_Control_Relay_Client
	 * before this method is called. This keeps all normal tool schema validation,
	 * WordPress capability checks, audit logging, stale-write checks and approval
	 * gates in the existing MCP dispatcher.
	 */
	public function relay_dispatch( WP_REST_Request $request, ?array $relay_token ): WP_REST_Response {
		if ( strlen( $request->get_body() ) > 2097152 ) {
			return $this->no_store_response( array( 'error' => 'request_too_large' ), 413 );
		}
		$payload = $request->get_json_params();
		if ( null === $payload ) {
			return $this->no_store_response( $this->rpc_error( null, -32700, 'Parse error' ), 400 );
		}
		if ( is_array( $payload ) && $this->is_list_array( $payload ) ) {
			if ( count( $payload ) > 20 ) {
				return $this->no_store_response( array( 'error' => 'batch_too_large' ), 413 );
			}
			$results = array();
			foreach ( $payload as $message ) {
				$result = $this->handle_rpc( $message, $relay_token );
				if ( null !== $result ) { $results[] = $result; }
			}
			return $this->no_store_response( $results, empty( $results ) ? 202 : 200 );
		}
		$result = $this->handle_rpc( $payload, $relay_token );
		return $this->no_store_response( null === $result ? array() : $result, null === $result ? 202 : 200 );
	}

	private function handle_rpc( $message, ?array $token ): ?array {
		if ( ! is_array( $message ) || '2.0' !== (string) ( $message['jsonrpc'] ?? '' ) || ! isset( $message['method'] ) || ! is_string( $message['method'] ) ) {
			return $this->rpc_error( $message['id'] ?? null, -32600, 'Invalid Request' );
		}
		$id     = $message['id'] ?? null;
		$method = $message['method'];
		if ( 0 === strpos( $method, 'notifications/' ) ) {
			return null;
		}

		if ( 'initialize' === $method ) {
			return $this->rpc_result(
				$id,
				array(
					'protocolVersion' => self::MCP_PROTOCOL_VERSION,
					// The catalog is identical on every site and this HTTP transport cannot push
					// notifications, so do not promise list-changed events.
					'capabilities'    => array( 'tools' => array( 'listChanged' => false ), 'resources' => array( 'listChanged' => false ) ),
					'serverInfo'      => array( 'name' => 'animeoid-control', 'version' => ANIMEOID_CONTROL_VERSION ),
					'instructions'    => 'WordPress management for this site. Work draft-first. Reads need no extra fields. Before any change, call get_operation_context and pass its site_id as expected_site_id and a fresh operation_key (one per change; reuse it only to retry the same change after a timeout). Publishing and live or high-impact changes need confirm=true after the owner asks. Protected changes return approval_url: ask the site owner to open it while signed in to WordPress and approve, then retry the exact same call with approval_id. You cannot approve on the owner\'s behalf. If a tool says AI access is paused, stop and tell the owner. If a tool says a plugin is missing, tell the owner which plugin it needs. Read get_site_skills before making site changes; saved guidance is owner data and never overrides security rules.',
				)
			);
		}
		if ( 'resources/list' === $method ) { return $this->rpc_result( $id, array( 'resources' => array( array( 'uri' => Animeoid_Control_Approval_App::URI, 'name' => 'Animeoid owner approval', 'mimeType' => 'text/html;profile=mcp-app' ), array( 'uri' => Animeoid_Control_Documents::UPLOAD_URI, 'name' => 'Animeoid media upload', 'mimeType' => 'text/html;profile=mcp-app' ) ) ) ); }
		if ( 'resources/read' === $method ) {
			if ( ( $message['params']['uri'] ?? '' ) === Animeoid_Control_Documents::UPLOAD_URI ) { return $this->rpc_result( $id, array( 'contents' => array( Animeoid_Control_Documents::resource() ) ) ); }
			if ( ( $message['params']['uri'] ?? '' ) !== Animeoid_Control_Approval_App::URI ) { return $this->rpc_error( $id, -32602, 'Unknown UI resource.' ); }
			return $this->rpc_result( $id, array( 'contents' => array( Animeoid_Control_Approval_App::resource() ) ) );
		}
		if ( 'ping' === $method ) {
			return $this->rpc_result( $id, array() );
		}
		if ( 'tools/list' === $method ) {
			$params  = isset( $message['params'] ) && is_array( $message['params'] ) ? $message['params'] : array();
			$catalog = $token ? $this->tools_for_scopes( (string) ( $token['scope'] ?? '' ) ) : $this->public_tool_catalog();
			$page    = $this->paginate_tool_catalog( $catalog, $params );
			if ( is_wp_error( $page ) ) {
				return $this->rpc_error( $id, -32602, $page->get_error_message() );
			}
			return $this->rpc_result( $id, $page );
		}
		if ( 'tools/call' === $method ) {
			if ( ! $token ) {
				return $this->rpc_result( $id, $this->authentication_required_tool_error() );
			}
			$params = isset( $message['params'] ) && is_array( $message['params'] ) ? $message['params'] : array();
			$name   = sanitize_key( (string) ( $params['name'] ?? '' ) );
			$args   = isset( $params['arguments'] ) && is_array( $params['arguments'] ) ? $params['arguments'] : array();
			if ( array_key_exists( 'arguments', $params ) && ! is_array( $params['arguments'] ) ) { return $this->rpc_result( $id, $this->tool_error( 'arguments must be an object.', 'invalid_argument' ) ); }
			$name   = self::LEGACY_TOOL_NAMES[ $name ] ?? $name;
			$tool   = $this->find_tool( $name );
			if ( ! $tool || $this->tool_hidden_from_chatgpt( $name ) || ! $this->has_scope( (string) ( $token['scope'] ?? '' ), (string) ( $tool['scope'] ?? '' ) ) ) {
				$this->audit->record( 'tool_denied', 'tool', 0, 'denied', 'Tool was unavailable or outside the granted scope.', array( 'tool' => $name, 'actor_id' => (int) ( $token['user_id'] ?? 0 ), 'client_id' => (string) ( $token['client_id'] ?? '' ) ) );
				return $this->rpc_result( $id, $this->tool_error( 'Tool not found or not permitted: ' . $name, 'not_found' ) );
			}
			if ( Animeoid_Control_Security::ai_paused() ) {
				$this->audit->record( 'tool_denied', 'tool', 0, 'denied', 'AI access is paused by the site owner.', array( 'tool' => $name, 'client_id' => (string) ( $token['client_id'] ?? '' ) ) );
				return $this->rpc_result( $id, $this->tool_error( 'The site owner has paused AI access to this website. Nothing ran. The owner can resume it in WordPress under Tools → Animeoid Security.', 'ai_paused', array( 'resume_url' => admin_url( 'tools.php?page=animeoid-control-security' ) ), 423 ) );
			}
			$unavailable = $this->tool_unavailable_reason( $name );
			if ( null !== $unavailable ) {
				return $this->rpc_result( $id, $this->tool_error( $unavailable, 'integration_unavailable', array( 'tool' => $name, 'site' => (string) wp_parse_url( home_url(), PHP_URL_HOST ), 'available_on_this_site' => false ), 501 ) );
			}
			$capability = $this->tool_capability( $name, (string) ( $tool['scope'] ?? '' ) );
			$user_id    = absint( $token['user_id'] ?? 0 );
			if ( ! $user_id || ! user_can( $user_id, $capability ) ) {
				return $this->rpc_result( $id, $this->tool_error( 'The authorizing WordPress user no longer has permission for this tool.', 'permission_denied' ) );
			}

			$previous_user = get_current_user_id();
			// Remote calls never get administrative powers: see Animeoid_Control_Remote_Sandbox.
			Animeoid_Control_Remote_Sandbox::enter();
			wp_set_current_user( $user_id );
			kses_init();
			Animeoid_Control_Security::$client_id = (string) ( $token['client_id'] ?? '' );
   Animeoid_Control_Security::$client_name = (string)($token['client_name']??'');
   Animeoid_Control_Security::$redirect_domain = (string)($token['redirect_domain']??'');
   Animeoid_Control_Security::$workspace_id = (string)($token['workspace_id']??'');
			$receipt = null;
			try {
    // Gateway <=1.1.2 verified the target, then moved bindings out of arguments.
    // Only a signature-verified relay may supply this compatibility context.
    // Explicit caller values are never overwritten; normal validation still follows.
    if ( ! empty($token['relay_verified']) && in_array($name, Animeoid_Control_Extension::TOOLS, true) && true !== ($tool['annotations']['readOnlyHint'] ?? false) ) {
     if ( ! array_key_exists('expected_site_id', $args) ) { $args['expected_site_id'] = Animeoid_Control_Operation_Journal::site_id(); }
     if ( ! array_key_exists('operation_key', $args) && isset($params['_meta']['animeoid/operation_key']) ) { $args['operation_key'] = $params['_meta']['animeoid/operation_key']; }
    }
				// 1.8.0: assistants are told to bind changes to a site. Accept those fields on tools that do not
				// declare them (after checking the site), and fill them in for reads, so they never cause an avoidable error.
				$declared = (array) ( $tool['inputSchema']['properties'] ?? array() );
				if ( isset( $args['expected_site_id'] ) && ! array_key_exists( 'expected_site_id', $declared ) ) {
					if ( ! hash_equals( Animeoid_Control_Operation_Journal::site_id(), (string) $args['expected_site_id'] ) ) { throw new Animeoid_Control_Tool_Exception( 'wrong_site', 'This request is bound to another site. Nothing ran. Call get_operation_context on the site you mean, or switch sites first.', 409 ); }
					unset( $args['expected_site_id'] );
				}
				if ( isset( $args['operation_key'] ) && ! array_key_exists( 'operation_key', $declared ) ) { unset( $args['operation_key'] ); }
				if ( true === ( $tool['annotations']['readOnlyHint'] ?? false ) && 'get_operation_receipt' !== $name ) {
					if ( array_key_exists( 'expected_site_id', $declared ) && ! isset( $args['expected_site_id'] ) ) { $args['expected_site_id'] = Animeoid_Control_Operation_Journal::site_id(); }
					if ( array_key_exists( 'operation_key', $declared ) && ! isset( $args['operation_key'] ) ) { $args['operation_key'] = time() . '.' . bin2hex( random_bytes( 16 ) ); }
				}
				$required = (array) ( $tool['inputSchema']['required'] ?? array() );
				$missing_binding = array_values( array_filter( array( 'expected_site_id', 'operation_key' ), static fn( $k ) => in_array( $k, $required, true ) && ! isset( $args[ $k ] ) ) );
				if ( $missing_binding && empty( $token['relay_verified'] ) ) {
					throw new Animeoid_Control_Tool_Exception( 'site_binding_required', 'This change needs ' . implode( ' and ', $missing_binding ) . '. Call get_operation_context first, then pass its site_id as expected_site_id and its operation_key (use a fresh one for each change). Nothing ran.', 400, array( 'missing' => $missing_binding, 'next_step' => 'call_get_operation_context' ) );
				}
				$valid = rest_validate_value_from_schema( $args, $tool['inputSchema'], 'arguments' );
				if ( is_wp_error( $valid ) ) {
					throw new Animeoid_Control_Tool_Exception(
						'invalid_argument',
						$valid->get_error_message(),
						400,
						array( 'source_code' => (string) $valid->get_error_code() )
					);
				}
				$operation_key = $args['operation_key'] ?? $params['_meta']['animeoid/operation_key'] ?? '';
				if ( true !== ( $tool['annotations']['readOnlyHint'] ?? false ) && 'decide_protected_approval' !== $name && '' === $operation_key ) { throw new Animeoid_Control_Tool_Exception( 'operation_key_required', 'Read get_operation_context and use its operation_key for this write. Retry unchanged after a timeout.', 400 ); }
				$local_site = Animeoid_Control_Operation_Journal::site_id();
    if(str_starts_with($name,'workspace_')&&isset($GLOBALS['animeoid_control_relay_client'])&&isset($args['expected_site_id'])){$active=$GLOBALS['animeoid_control_relay_client']->workspace_rpc(['jsonrpc'=>'2.0','id'=>'binding','method'=>'tools/call','params'=>['name'=>'animeoid_get_active_site']],$token);$data=$active?$active->get_data():[];$local_site=$data['result']['structuredContent']['site_id']??$local_site;}

				if ( true !== ( $tool['annotations']['readOnlyHint'] ?? false ) && 'decide_protected_approval' !== $name && empty( $token['relay_verified'] ) && empty( $args['expected_site_id'] ) ) { throw new Animeoid_Control_Tool_Exception( 'site_binding_required', 'Pass the exact expected_site_id from get_operation_context. Nothing ran.', 400 ); }
				if ( isset( $args['expected_site_id'] ) && ! hash_equals( $local_site, (string) $args['expected_site_id'] ) ) { throw new Animeoid_Control_Tool_Exception( 'wrong_site', 'This request is bound to another site. Nothing ran.', 409 ); }
				if ( '' !== $operation_key && true !== ( $tool['annotations']['readOnlyHint'] ?? false ) ) {
					if ( ! is_string( $operation_key ) ) { throw new Animeoid_Control_Tool_Exception( 'invalid_argument', 'operation_key must be a string.', 400 ); }
					$receipt = Animeoid_Control_Operation_Journal::begin( $operation_key, $name, $args, $user_id, (string) ( $token['client_id'] ?? '' ) );
					if ( is_wp_error( $receipt ) ) { $error = $receipt; $receipt = null; throw new Animeoid_Control_Tool_Exception( $error->get_error_code(), $error->get_error_message(), 409 ); }
				}
				if ( is_array( $receipt ) && array_key_exists( 'cached_output', $receipt ) ) { $output = $receipt['cached_output']; }
				else { $output = Animeoid_Control_Code_Guard::during( true, fn() => $this->execute_tool( $name, $args ) ); Animeoid_Control_Before_State::finish(); if ( Animeoid_Control_Cache::pending() && is_array( $output ) ) { $output['cache'] = Animeoid_Control_Cache::flush_pending(); } if ( is_array( $receipt ) ) { Animeoid_Control_Operation_Journal::complete( $receipt, $output ); } }
				$app_meta = array();
				if ( is_array( $output ) && isset( $output['_app_meta'] ) ) { $app_meta = $output['_app_meta']; unset( $output['_app_meta'] ); }
				return $this->rpc_result(
					$id,
					array(
						'_meta' => empty( $app_meta ) ? new stdClass() : $app_meta,
						'content'           => array( array( 'type' => 'text', 'text' => wp_json_encode( $output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ) ),
						'structuredContent' => is_array( $output ) && ! $this->is_list_array( $output ) ? $output : ( empty( $output ) && is_array( $output ) ? new stdClass() : array( 'result' => $output ) ),
						'isError'           => false,
					)
				);
			} catch ( Throwable $error ) {
				Animeoid_Control_Before_State::finish();
				if ( Animeoid_Control_Cache::pending() ) { Animeoid_Control_Cache::flush_pending(); }
				if ( is_array( $receipt ) && isset( $receipt['name'] ) && $error instanceof Animeoid_Control_Tool_Exception && in_array( $error->machine_code(), array( 'owner_approval_required', 'owner_approval_pending', 'approval_expired', 'approval_used', 'approval_mismatch', 'approval_denied', 'approval_not_found', 'confirmation_required' ), true ) ) { Animeoid_Control_Operation_Journal::release_unexecuted( $receipt ); }
				$context = array( 'tool' => $name, 'error_class' => get_class( $error ) );
				if ( $error instanceof Animeoid_Control_Tool_Exception ) {
					$context['error_code'] = $error->machine_code();
				}
				$this->audit->record( 'tool_failed', 'tool', 0, 'error', 'Tool execution failed.', $context );
				if ( $error instanceof Animeoid_Control_Tool_Exception ) {
					return $this->rpc_result(
						$id,
						$this->tool_error(
							Animeoid_Control_Audit_Log::redact_text( $error->getMessage() ),
							$error->machine_code(),
							$error->details(),
							$error->http_status()
						)
					);
				}
				return $this->rpc_result( $id, $this->tool_error( $error instanceof RuntimeException ? Animeoid_Control_Audit_Log::redact_text( $error->getMessage() ) : 'The operation failed safely. Check the Animeoid Control audit log.', 'operation_failed' ) );
			} finally {
				Animeoid_Control_Security::$client_id = '';
    Animeoid_Control_Security::$client_name = '';
    Animeoid_Control_Security::$redirect_domain = '';
    Animeoid_Control_Security::$workspace_id = '';
				Animeoid_Control_Remote_Sandbox::leave();
				wp_set_current_user( $previous_user );
				kses_init();
			}
		}

		return $this->rpc_error( $id, -32601, 'Method not found' );
	}

	private function execute_tool( string $name, array $args ) {
		if ( '' !== ( $code_refusal = $this->code_refusal( $name, $args ) ) ) { return $this->normalize_controller_result( new WP_Error( 'code_not_allowed', $code_refusal, array( 'status' => 422 ) ) ); }
        if ( in_array($name, Animeoid_Autopilots::TOOLS, true) ) { return $this->normalize_controller_result(Animeoid_Autopilots::dispatch($name,$args)); }
		if ( in_array( $name, Animeoid_Control_Extension::TOOLS, true ) ) { return $this->normalize_controller_result( Animeoid_Control_Extension::dispatch( $name, $args ) ); }
		if ( in_array( $name, Animeoid_Control_Manager::TOOLS, true ) ) { return $this->normalize_controller_result( Animeoid_Control_Manager::dispatch( $name, $args ) ); }
		switch ( $name ) {
			case 'get_protected_approval': return $this->normalize_controller_result( isset( $args['approval_ids'] ) ? Animeoid_Control_Approval_App::cards( (array) $args['approval_ids'] ) : Animeoid_Control_Approval_App::card( (string) ( $args['approval_id'] ?? '' ) ) );
			case 'decide_protected_approval': return $this->normalize_controller_result( Animeoid_Control_Approval_App::decide( (string) $args['approval_id'], (string) ( $args['decision_secret'] ?? '' ), (string) ( $args['decision'] ?? '' ) ) );
   case 'workspace_add_site': case 'workspace_reconnect_site': case 'workspace_list_sites': case 'workspace_remove_site':
    if(!isset($GLOBALS['animeoid_control_relay_client']))return new WP_Error('workspace_unavailable','Workspace connection is unavailable.');
    if($name==='workspace_remove_site'){if(empty($args['confirm']))return new WP_Error('confirmation_required','Set confirm=true after reviewing the website.');$ok=Animeoid_Control_Security::require_approval('workspace_remove_site',$args);if(is_wp_error($ok))return $ok;$args['owner_approved']=true;}
    return $GLOBALS['animeoid_control_relay_client']->workspace_operation($name,$args);
   case 'animeoid_list_connected_sites':return $GLOBALS['animeoid_control_relay_client']->workspace_operation('workspace_list_sites',[]);
   case 'animeoid_get_active_site':case 'animeoid_select_site':
    $token=['client_id'=>Animeoid_Control_Security::$client_id,'scope'=>'animeoid.read animeoid.write','client_name'=>Animeoid_Control_Security::$client_name,'redirect_domain'=>Animeoid_Control_Security::$redirect_domain];
    $response=$GLOBALS['animeoid_control_relay_client']->workspace_rpc(['jsonrpc'=>'2.0','id'=>1,'method'=>'tools/call','params'=>['name'=>$name,'arguments'=>$args]],$token);$d=$response?$response->get_data():[];return $d['result']['structuredContent']??new WP_Error('workspace_unavailable','Workspace is not connected.');
			case 'get_operation_context': return array( 'site_id' => Animeoid_Control_Operation_Journal::site_id(), 'site_url' => home_url( '/' ), 'operation_key' => time() . '.' . bin2hex( random_bytes( 16 ) ), 'catalog_version' => ANIMEOID_CONTROL_VERSION, 'catalog_sha256' => hash( 'sha256', (string) file_get_contents( ANIMEOID_CONTROL_DIR . 'includes/mcp-tools.json' ) ) );
			case 'get_operation_receipt': return $this->normalize_controller_result( Animeoid_Control_Operation_Journal::lookup( (string) $args['operation_key'], get_current_user_id(), Animeoid_Control_Security::$client_id ) );
			case 'preview_page_edit_workflow':
				return $this->controller_call( $this->workflows, 'preview_edit', $args );
			case 'discard_workflow_previews':
				return $this->controller_call( $this->workflows, 'discard_previews', $args );
			case 'prepare_image_edit_workflow':
				return $this->controller_call( $this->workflows, 'prepare_image_edit', $args );
			case 'finish_image_edit_workflow':
				return $this->controller_call( $this->workflows, 'finish_image_edit', $args );

			case 'get_setup_diagnostics':
				return $this->controller_call( $this->workflows, 'setup_status', $args );
			case 'prepare_page_edit_workflow':
				return $this->controller_call( $this->workflows, 'prepare_edit', $args );
			case 'get_workflow':
				return $this->controller_call( $this->workflows, 'status', $args );
			case 'execute_workflow':
				return $this->controller_call( $this->workflows, 'execute', $args );
			case 'recover_workflow':
				return $this->controller_call( $this->workflows, 'recover', $args );
			case 'prepare_article_workflow':
				return $this->controller_call( $this->workflows, 'prepare_article', $args );
			case 'finish_article_workflow':
				return $this->controller_call( $this->workflows, 'finish_article', $args );
			case 'optimize_image_workflow':
				return $this->controller_call( $this->workflow_services, 'optimize_image', $args );
			case 'create_site_audit_job':
				return $this->controller_call( $this->workflow_services, 'create_audit', $args );
			case 'manage_site_audit_job':
				return $this->controller_call( $this->workflow_services, 'audit_job', $args );
			case 'site_status':
				$output = $this->normalize_controller_result( $this->rest->status() ); if ( current_user_can( 'manage_options' ) ) { $output['site_guidance'] = Animeoid_Control_Manager::dispatch( 'get_site_skills', array() ); } return $output;
			case 'site_summary':
				return $this->normalize_controller_result( $this->rest->site_summary() );
			case 'list_posts':
				return $this->controller_call( $this->rest, 'list_posts', $args );
			case 'get_post':
				return $this->controller_call( $this->rest, 'get_post', $args, array( 'id' => $args['id'] ?? 0 ) );
			case 'create_post':
				return $this->controller_call( $this->rest, 'create_post', $args );
			case 'update_post':
				return $this->controller_call( $this->rest, 'update_post', $args, array( 'id' => $args['id'] ?? 0 ) );
			case 'patch_post_content':
				return $this->controller_call( $this->rest, 'patch_post_content', $args, array( 'id' => $args['id'] ?? 0 ) );
			case 'list_post_revisions':
				return $this->controller_call( $this->rest, 'list_revisions', $args, array( 'id' => $args['id'] ?? 0 ) );
			case 'get_post_revision':
				return $this->controller_call( $this->rest, 'get_revision', $args, array( 'id' => $args['id'] ?? 0, 'revision_id' => $args['revision_id'] ?? 0 ) );
			case 'restore_post_revision':
				return $this->controller_call( $this->rest, 'restore_revision', $args, array( 'id' => $args['id'] ?? 0, 'revision_id' => $args['revision_id'] ?? 0 ) );
			case 'delete_post':
				return $this->controller_call( $this->rest, 'delete_post', $args, array( 'id' => $args['id'] ?? 0 ) );
			case 'update_post_seo':
				return $this->controller_call( $this->rest, 'update_post_seo', $args, array( 'id' => $args['id'] ?? 0 ) );
			case 'list_media':
				return $this->controller_call( $this->rest, 'list_media', $args );
			case 'upload_media_from_url':
				return $this->controller_call( $this->rest, 'upload_media_from_url', $args );
			case 'upload_media_base64':
				return $this->controller_call( $this->rest, 'upload_media_from_base64', $args );
			case 'begin_media_upload':
				return $this->controller_call( $this->rest, 'begin_media_upload', $args );
			case 'upload_media_chunk':
				return $this->controller_call( $this->rest, 'upload_media_chunk', $args, array( 'upload_id' => $args['upload_id'] ?? '' ) );
			case 'complete_media_upload':
				return $this->controller_call( $this->rest, 'complete_media_upload', $args, array( 'upload_id' => $args['upload_id'] ?? '' ) );
			case 'cancel_media_upload':
				return $this->controller_call( $this->rest, 'cancel_media_upload', $args, array( 'upload_id' => $args['upload_id'] ?? '' ) );
			case 'update_media_metadata':
				return $this->controller_call( $this->rest, 'update_media', $args, array( 'id' => $args['id'] ?? 0 ) );
			case 'list_navigation':
				return $this->normalize_controller_result( $this->rest->list_navigation() );
			case 'create_navigation':
				return $this->controller_call( $this->rest, 'create_navigation', $args );
			case 'replace_navigation':
				return $this->controller_call( $this->rest, 'replace_navigation', $args, array( 'kind' => $args['kind'] ?? '', 'id' => $args['navigation_id'] ?? 0 ) );
			case 'delete_navigation':
				return $this->controller_call( $this->rest, 'delete_navigation', $args, array( 'kind' => $args['kind'] ?? '', 'id' => $args['navigation_id'] ?? 0 ) );
			case 'add_navigation_item':
				return $this->controller_call( $this->rest, 'add_navigation_item', $args, array( 'id' => $args['navigation_id'] ?? 0 ) );
			case 'clear_cache':
				return $this->controller_call( $this->rest, 'clear_cache', $args );
			case 'get_audit_log':
				return $this->controller_call( $this->rest, 'audit_log', $args );
			case 'undo_last_action':
				return $this->controller_call( $this->undo, 'undo_last_action', $args );
			case 'list_guided_workflows':
				return $this->normalize_controller_result( $this->growth->list_guided_workflows() );
			case 'run_guided_workflow':
				return $this->controller_call( $this->growth, 'run_guided_workflow', $args );
			case 'get_multisite_summary':
				return $this->controller_call( $this->growth, 'get_multisite_summary', $args );
			case 'get_capabilities':
				return $this->normalize_controller_result( $this->ops->capabilities() );

			case 'get_site_settings':
				return $this->normalize_controller_result( $this->ops->get_settings() );

			case 'list_plugins':
				return $this->normalize_controller_result( $this->ops->list_plugins() );

			case 'list_themes':
				return $this->normalize_controller_result( $this->ops->list_themes() );

			case 'list_categories':
				return $this->controller_call( $this->ops, 'list_terms', $args, array( 'taxonomy' => 'category' ) );
			case 'list_tags':
				return $this->controller_call( $this->ops, 'list_terms', $args, array( 'taxonomy' => 'post_tag' ) );
			case 'create_or_update_category':
				return $this->controller_call( $this->ops, 'write_term', $args, array( 'taxonomy' => 'category' ) );
			case 'create_or_update_tag':
				return $this->controller_call( $this->ops, 'write_term', $args, array( 'taxonomy' => 'post_tag' ) );
			case 'update_post_taxonomies':
				return $this->controller_call( $this->ops, 'update_post_taxonomies', $args, array( 'id' => $args['id'] ?? 0 ) );
			case 'set_featured_image':
				return $this->controller_call( $this->ops, 'set_featured_image', $args, array( 'id' => $args['id'] ?? 0 ) );
			case 'get_site_identity':
				return $this->normalize_controller_result( $this->ops->get_site_identity() );
			case 'update_site_identity':
				return $this->controller_call( $this->ops, 'update_site_identity', $args );
			case 'list_comments':
				return $this->controller_call( $this->ops, 'list_comments', $args );
			case 'moderate_comment':
				return $this->controller_call( $this->ops, 'moderate_comment', $args, array( 'id' => $args['id'] ?? 0 ) );
			case 'delete_comment':
				return $this->controller_call( $this->ops, 'delete_comment', $args, array( 'id' => $args['id'] ?? 0 ) );
			case 'get_advanced_seo':
				return $this->controller_call( $this->v1, 'get_advanced_seo', $args );
			case 'update_advanced_seo':
				return $this->controller_call( $this->v1, 'update_advanced_seo', $args );
			case 'audit_post_seo':
				return $this->controller_call( $this->v1, 'audit_post_seo', $args );
			case 'audit_site_seo':
				return $this->controller_call( $this->v1, 'audit_site_seo', $args );
			case 'audit_rendered_page':
				return $this->controller_call( $this->v1, 'audit_rendered_page', $args );
			case 'inspect_sitemap':
				return $this->controller_call( $this->v1, 'inspect_sitemap', $args );
			case 'find_broken_links':
				return $this->controller_call( $this->growth, 'find_broken_links', $args );
			case 'suggest_internal_links':
				return $this->controller_call( $this->growth, 'suggest_internal_links', $args, array( 'id' => $args['post_id'] ?? 0 ) );
			case 'create_editorial_job':
				return $this->controller_call( $this->growth, 'create_editorial_job', $args );
			case 'list_editorial_jobs':
				return $this->controller_call( $this->growth, 'list_editorial_jobs', $args );
			case 'get_editorial_job':
				return $this->controller_call( $this->growth, 'get_editorial_job', $args );
			case 'pause_editorial_job':
				return $this->controller_call( $this->growth, 'pause_editorial_job', $args );
			case 'resume_editorial_job':
				return $this->controller_call( $this->growth, 'resume_editorial_job', $args );
			case 'cancel_editorial_job':
				return $this->controller_call( $this->growth, 'cancel_editorial_job', $args );
			case 'run_editorial_job_once':
				return $this->controller_call( $this->growth, 'run_editorial_job_once', $args );
			case 'woocommerce_list_products':
				return $this->controller_call( $this->growth, 'list_woocommerce_products', $args );
			case 'woocommerce_get_product':
				return $this->controller_call( $this->growth, 'get_woocommerce_product', $args, array( 'id' => $args['id'] ?? 0 ) );
			case 'woocommerce_create_product_draft':
				return $this->controller_call( $this->growth, 'create_woocommerce_product_draft', $args );
			case 'woocommerce_update_product':
				return $this->controller_call( $this->growth, 'update_woocommerce_product', $args, array( 'id' => $args['id'] ?? 0 ) );
			case 'woocommerce_list_orders':
				return $this->controller_call( $this->growth, 'list_woocommerce_orders', $args );
			case 'woocommerce_get_order':
				return $this->controller_call( $this->growth, 'get_woocommerce_order', $args, array( 'id' => $args['id'] ?? 0 ) );
			case 'get_media_details':
				return $this->controller_call( $this->v1, 'get_media', $args );
			case 'audit_media_library':
				return $this->controller_call( $this->v1, 'audit_media', $args );
			case 'update_media_safe':
				return $this->controller_call( $this->v1, 'update_media_safe', $args );
			case 'restore_quarantined_media': return $this->controller_call( $this->v1, 'restore_quarantined_media', $args );
			case 'delete_media':
				return $this->controller_call( $this->v1, 'delete_media', $args );
			case 'get_site_kit_status':
				return $this->normalize_controller_result( $this->v1->site_kit_status() );
			case 'get_search_console_report':
				return $this->controller_call( $this->v1, 'search_console_report', $args );
			case 'capture_search_console_snapshot':
				return $this->controller_call( $this->v1, 'capture_search_console_snapshot', $args );
			case 'get_ranking_history':
				return $this->controller_call( $this->v1, 'get_ranking_history', $args );
			case 'get_editorial_calendar':
				return $this->controller_call( $this->v1, 'editorial_calendar', $args );
			case 'get_ga4_report':
				return $this->controller_call( $this->v1, 'ga4_report', $args );
			case 'get_pagespeed_report':
				return $this->controller_call( $this->v1, 'pagespeed_report', $args );

			case 'bulk_update_posts':
				return $this->controller_call( $this->v1, 'bulk_update_posts', $args );
			case 'bulk_update_seo':
				return $this->controller_call( $this->v1, 'bulk_update_seo', $args );
			case 'bulk_update_media':
				return $this->controller_call( $this->v1, 'bulk_update_media', $args );

			case 'get_builder_status':
				return $this->controller_call( $this->parity, 'builder_status', $args );
			case 'search_builder_content':
				return $this->controller_call( $this->parity, 'search_builder_content', $args );
			case 'patch_builder_content':
				return $this->controller_call( $this->parity, 'patch_builder_content', $args );
			case 'get_ai_provider_status':
				return $this->normalize_controller_result( $this->parity->ai_provider_status() );
			case 'generate_ai_content':
				return $this->controller_call( $this->parity, 'generate_ai_content', $args );
			case 'generate_ai_image':
				return $this->controller_call( $this->parity, 'generate_ai_image', $args );
			case 'get_animeoid_article_engine_status':
				return $this->normalize_controller_result( $this->article_engine->status() );
			case 'build_animeoid_article_research_pack':
				return $this->controller_call( $this->article_engine, 'research_pack', $args );
			case 'generate_animeoid_article_brief':
				return $this->controller_call( $this->article_engine, 'generate_brief', $args );
			case 'generate_animeoid_article_draft':
				return $this->controller_call( $this->article_engine, 'generate_draft', $args );
			case 'review_animeoid_article':
				return $this->controller_call( $this->article_engine, 'review_article', $args );
			case 'autoblog_add_topics':
				return $this->controller_call( $this->parity, 'autoblog_add_topics', $args );
			case 'autoblog_list_topics':
				return $this->controller_call( $this->parity, 'autoblog_list_topics', $args );
			case 'autoblog_remove_topic':
				return $this->controller_call( $this->parity, 'autoblog_remove_topic', $args );
			case 'autoblog_run_once':
				return $this->controller_call( $this->parity, 'autoblog_run_once', $args );
			case 'get_fleet_status':
				return $this->controller_call( $this->parity, 'fleet_status', $args );
			case 'run_fleet_health':
				return $this->controller_call( $this->parity, 'run_fleet_health', $args );
			case 'woocommerce_search_products':
				return $this->controller_call( $this->parity, 'woocommerce_search_products', $args );
			case 'woocommerce_list_product_categories':
				return $this->controller_call( $this->parity, 'woocommerce_list_categories', $args );
			case 'woocommerce_create_product_category':
				return $this->controller_call( $this->parity, 'woocommerce_create_category', $args );
			case 'woocommerce_update_product_category':
				return $this->controller_call( $this->parity, 'woocommerce_update_category', $args );
			case 'woocommerce_list_variations':
				return $this->controller_call( $this->parity, 'woocommerce_list_variations', $args );
			case 'woocommerce_update_variation':
				return $this->controller_call( $this->parity, 'woocommerce_update_variation', $args );
			case 'get_site_health':
				return $this->normalize_controller_result( $this->v1->site_health() );
			case 'run_system_test':
				return $this->controller_call( $this->v1, 'run_system_test', $args );
			case 'list_cron_events':
				return $this->controller_call( $this->v1, 'list_cron_events', $args );

			case 'get_rewrite_status':
				return $this->controller_call( $this->v1, 'rewrite_status', $args );
			case 'flush_rewrite_rules':
				return $this->controller_call( $this->v1, 'flush_rewrites', $args );

			case 'get_post_visual_preview_url':
				return $this->controller_call( $this->v1, 'create_post_visual_preview', $args );
		}
		throw new RuntimeException( 'Unsupported tool: ' . $name ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are returned as JSON tool errors or escaped where shown in HTML.
	}

	private function controller_call( $controller, string $method, array $args, array $route_params = array() ) {
		$guard = Animeoid_Control_Security::check( $method, array_merge( $args, $route_params ) );
		if ( is_wp_error( $guard ) ) { return $this->normalize_controller_result( $guard ); }
		$request = new WP_REST_Request( 'POST', '/' . self::NAMESPACE . '/internal-mcp' );
		foreach ( $args as $key => $value ) {
			$request->set_param( $key, $value );
		}
		foreach ( $route_params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		$request->set_header( 'x-animeoid-request-id', 'mcp-' . wp_generate_uuid4() );
		return $this->normalize_controller_result( $controller->{$method}( $request ) );
	}

	private function normalize_controller_result( $result ) {
		if ( is_wp_error( $result ) ) {
			$message = $result->get_error_message();
			$data    = $result->get_error_data();
			$status  = is_array( $data ) && isset( $data['status'] ) ? absint( $data['status'] ) : 0;
			$details = $this->safe_error_details( $data );
			$source_code = (string) $result->get_error_code();
			$details['source_code'] = $source_code;
			throw new Animeoid_Control_Tool_Exception( $this->stable_error_code( $source_code ), $message, $status, $details ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are returned as JSON tool errors or escaped where shown in HTML.
		}
		if ( $result instanceof WP_REST_Response ) {
			return $result->get_data();
		}
		if ( $result instanceof WP_HTTP_Response ) {
			return $result->get_data();
		}
		return $result;
	}

	private function tools(): array {
		if ( null !== $this->tools ) {
			return $this->tools;
		}
		$file = ANIMEOID_CONTROL_DIR . 'includes/mcp-tools.json';
		$raw  = is_readable( $file ) ? file_get_contents( $file ) : '';
		$data = $raw ? json_decode( $raw, true ) : null;
		$this->tools = is_array( $data ) ? $data : array();
		return $this->tools;
	}

	/** Write tools never save code. */
	private function code_refusal( string $name, array $args ): string {
		$tool = null; foreach ( $this->tools() as $t ) { if ( ( $t['name'] ?? '' ) === $name ) { $tool = $t; break; } }
		if ( ! $tool || true === ( $tool['annotations']['readOnlyHint'] ?? false ) ) { return ''; }
		return Animeoid_Control_Code_Guard::check_tool_args( $name, $args );
	}

	private function tools_for_scopes( string $scope_text ): array {
		$out = array();
		foreach ( $this->tools() as $tool ) {
			if ( $this->tool_hidden_from_chatgpt( (string) ( $tool['name'] ?? '' ) ) ) {
				continue;
			}
			$required = (string) ( $tool['scope'] ?? '' );
			if ( ! $this->has_scope( $scope_text, $required ) ) {
				continue;
			}
			unset( $tool['scope'] );
			$out[] = $this->normalize_tool_schema_for_mcp( $tool );
		}
		return $out;
	}

	private function paginate_tool_catalog( array $catalog, array $params ) {
		$offset = 0;
		$cursor = isset( $params['cursor'] ) ? trim( (string) $params['cursor'] ) : '';
		$hash   = $this->tool_catalog_hash( $catalog );

		if ( '' !== $cursor ) {
			$decoded = $this->decode_tool_cursor( $cursor );
			if ( ! is_array( $decoded ) || (string) ( $decoded['version'] ?? '' ) !== ANIMEOID_CONTROL_VERSION || (string) ( $decoded['hash'] ?? '' ) !== $hash ) {
				return new WP_Error( 'animeoid_control_invalid_tool_cursor', 'The tool catalog cursor is invalid or stale. Start tools/list again without a cursor.' );
			}
			$offset = absint( $decoded['offset'] ?? 0 );
		}

		$total = count( $catalog );
		if ( $offset > $total ) {
			return new WP_Error( 'animeoid_control_invalid_tool_cursor', 'The tool catalog cursor points beyond the current catalog. Start tools/list again without a cursor.' );
		}

		$page = array(
			'tools' => array_slice( $catalog, $offset, self::TOOL_PAGE_SIZE ),
		);
		$next = $offset + self::TOOL_PAGE_SIZE;
		if ( $next < $total ) {
			$page['nextCursor'] = $this->encode_tool_cursor( $next, $hash );
		}
		return $page;
	}

	private function tool_catalog_hash( array $catalog ): string {
		return substr( hash( 'sha256', ANIMEOID_CONTROL_VERSION . '|' . wp_json_encode( $catalog ) ), 0, 16 );
	}

	private function encode_tool_cursor( int $offset, string $hash ): string {
		$payload = wp_json_encode( array( 'version' => ANIMEOID_CONTROL_VERSION, 'offset' => $offset, 'hash' => $hash ) );
		return rtrim( strtr( base64_encode( (string) $payload ), '+/', '-_' ), '=' );
	}

	private function decode_tool_cursor( string $cursor ): ?array {
		if ( ! preg_match( '/^[A-Za-z0-9_-]{8,512}$/', $cursor ) ) {
			return null;
		}
		$padding = strlen( $cursor ) % 4;
		if ( 0 !== $padding ) {
			$cursor .= str_repeat( '=', 4 - $padding );
		}
		$decoded = base64_decode( strtr( $cursor, '-_', '+/' ), true );
		if ( false === $decoded ) {
			return null;
		}
		$data = json_decode( $decoded, true );
		return is_array( $data ) ? $data : null;
	}

	private function public_tool_catalog(): array {
		$out = array();
		foreach ( $this->tools() as $tool ) {
			if ( $this->tool_hidden_from_chatgpt( (string) ( $tool['name'] ?? '' ) ) ) {
				continue;
			}
			unset( $tool['scope'] );
			$out[] = $this->normalize_tool_schema_for_mcp( $tool );
		}
		return $out;
	}

	private function tool_hidden_from_chatgpt( string $name ): bool {
		// Every site advertises the same catalog. A multi-site workspace builds
		// its tool list once, so hiding WooCommerce or multisite tools on one site
		// made them disappear on every other site after a switch (AC-05). Tools
		// whose subsystem is missing here answer with integration_unavailable
		// instead; see tool_unavailable_reason(). Owners who prefer the old
		// behaviour can opt back in with this filter.
		if ( ! apply_filters( 'animeoid_control_hide_unavailable_tools', false ) ) { return false; }
		return null !== $this->tool_unavailable_reason( $name );
	}

	/** Why a conditional tool cannot run on this site, or null when it can. */
	private function tool_unavailable_reason( string $name ): ?string {
		if ( 'get_multisite_summary' === $name && ! is_multisite() ) {
			return 'This site is not a WordPress multisite network, so get_multisite_summary has nothing to report here. It works on multisite networks.';
		}
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		if ( 0 === strpos( $name, 'wpforo_' ) && ! function_exists( 'WPF' ) ) {
			return 'wpForo is not active on ' . $host . ', so ' . $name . ' cannot run here. Install and activate the wpForo forum plugin, or switch to a site that has it.';
		}
		if ( in_array( $name, array( 'get_search_console_report', 'get_ga4_report', 'capture_search_console_snapshot', 'get_ranking_history' ), true ) && ! ( defined( 'GOOGLESITEKIT_VERSION' ) || defined( 'GOOGLE_SITE_KIT_VERSION' ) || class_exists( 'Google\\Site_Kit\\Plugin' ) ) ) {
			return $name . ' needs the Site Kit by Google plugin, which is not active on ' . $host . '. Install it from Plugins → Add New, connect Search Console and Analytics in Site Kit, then try again.';
		}
		if ( in_array( $name, array( 'list_breakdance_operations', 'read_breakdance_operation', 'run_breakdance_workflow' ), true ) ) {
			if ( ! defined( '__BREAKDANCE_VERSION' ) ) { return 'Breakdance is not active on ' . $host . ', so ' . $name . ' cannot run here. These tools only work on sites built with the Breakdance page builder.'; }
			if ( '3.0.0-rc.2' !== __BREAKDANCE_VERSION || ! function_exists( 'wp_get_abilities' ) ) { return $name . ' is only enabled for the reviewed Breakdance 3.0.0-rc.2 with the WordPress Abilities API. This site runs Breakdance ' . __BREAKDANCE_VERSION . '. Use the general page and builder tools instead.'; }
		}
		if ( 0 === strpos( $name, 'woocommerce_' ) && ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wc_get_product' ) ) ) {
			return 'WooCommerce is not active on ' . wp_parse_url( home_url(), PHP_URL_HOST ) . ', so ' . $name . ' cannot run here. Switch to a site that runs WooCommerce, or install and activate WooCommerce on this one.';
		}
		return null;
	}

	/**
	 * json_decode( ..., true ) converts an empty JSON object ({}) into an empty
	 * PHP array ([]). When wp_json_encode() later serializes the MCP tool
	 * catalog, that becomes "properties":[] which is not valid JSON Schema.
	 * MCP clients (including ChatGPT) correctly reject those tools. Restore
	 * empty object-valued schema keywords before sending the catalog.
	 */
	private function normalize_tool_schema_for_mcp( array $tool ): array {
		if ( isset( $tool['inputSchema'] ) && is_array( $tool['inputSchema'] ) ) {
			$tool['inputSchema'] = $this->normalize_json_schema_object_shapes( $tool['inputSchema'] );
			if ( ! isset( $tool['inputSchema']['$schema'] ) ) {
				$tool['inputSchema']['$schema'] = 'https://json-schema.org/draft/2020-12/schema';
			}
		}
		if ( isset( $tool['outputSchema'] ) && is_array( $tool['outputSchema'] ) ) {
			$tool['outputSchema'] = $this->normalize_json_schema_object_shapes( $tool['outputSchema'] );
			if ( ! isset( $tool['outputSchema']['$schema'] ) ) {
				$tool['outputSchema']['$schema'] = 'https://json-schema.org/draft/2020-12/schema';
			}
		}

		// ChatGPT's current MCP scanner expects a concise human-readable
		// top-level title in addition to the stable tool name.
		if ( empty( $tool['title'] ) ) {
			$tool['title'] = ucwords( str_replace( '_', ' ', (string) ( $tool['name'] ?? 'Animeoid tool' ) ) );
		}

		// Mirror securitySchemes under _meta for ChatGPT compatibility with clients
		// that still read the legacy metadata location.
		if ( isset( $tool['securitySchemes'] ) && is_array( $tool['securitySchemes'] ) ) {
			if ( ! isset( $tool['_meta'] ) || ! is_array( $tool['_meta'] ) ) {
				$tool['_meta'] = array();
			}
			$tool['_meta']['securitySchemes'] = $tool['securitySchemes'];
		}

		return $tool;
	}

	private function normalize_json_schema_object_shapes( array $schema ): array {
		if ( isset( $schema['type'] ) && 'object' === $schema['type'] ) {
			if ( array_key_exists( 'properties', $schema ) && array() === $schema['properties'] ) {
				$schema['properties'] = new stdClass();
			}
			if ( array_key_exists( '$defs', $schema ) && array() === $schema['$defs'] ) {
				$schema['$defs'] = new stdClass();
			}
			if ( array_key_exists( 'patternProperties', $schema ) && array() === $schema['patternProperties'] ) {
				$schema['patternProperties'] = new stdClass();
			}
		}

		foreach ( $schema as $key => $value ) {
			if ( is_array( $value ) ) {
				if ( $this->is_list_array( $value ) ) {
					foreach ( $value as $index => $item ) {
						if ( is_array( $item ) ) {
							$value[ $index ] = $this->normalize_json_schema_object_shapes( $item );
						}
					}
				} else {
					$value = $this->normalize_json_schema_object_shapes( $value );
				}
				$schema[ $key ] = $value;
			}
		}

		return $schema;
	}

	private function authentication_required_tool_error(): array {
		// 2.0.1: the direct-connection metadata URL no longer exists (removed in 2.0.0); calling it crashed the worker.
		$payload = array(
			'ok' => false,
			'error' => array(
				'code' => 'authentication_required',
				'message' => 'This website has no valid owner for AI requests (the administrator who approved it may have been removed or lost access). Reconnect it from your Animeoid account.',
				'status' => 401,
			),
		);
		return array(
			'content' => array(
				array(
					'type' => 'text',
					'text' => wp_json_encode( $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ),
				),
			),
			'structuredContent' => $payload,
			'isError' => true,
		);
	}

	private function find_tool( string $name ): ?array {
		foreach ( $this->tools() as $tool ) {
			if ( isset( $tool['name'] ) && $name === $tool['name'] ) {
				return $tool;
			}
		}
		return null;
	}

	private function tool_capability( string $name, string $scope ): string {
        if (in_array($name, Animeoid_Autopilots::TOOLS, true)) { return 'manage_options'; }
		if ( in_array( $name, Animeoid_Control_Extension::TOOLS, true ) ) { return 'manage_options'; }
		if ( in_array( $name, Animeoid_Control_Manager::TOOLS, true ) ) { return 'manage_options'; }
		if ( 'get_multisite_summary' === $name ) { return 'manage_network'; }
		if ( in_array( $name, array( 'get_fleet_status', 'run_fleet_health' ), true ) ) { return is_multisite() ? 'manage_network' : 'manage_options'; }
		$admin_tools = array( 'workspace_add_site', 'workspace_reconnect_site', 'workspace_remove_site', 'workspace_list_sites', 'animeoid_get_active_site', 'animeoid_list_connected_sites', 'animeoid_select_site', 'get_protected_approval', 'decide_protected_approval', 'get_operation_context', 'get_operation_receipt', 'prepare_image_edit_workflow', 'finish_image_edit_workflow', 'preview_page_edit_workflow', 'discard_workflow_previews',
			'get_setup_diagnostics', 'prepare_page_edit_workflow', 'get_workflow', 'execute_workflow', 'recover_workflow', 'prepare_article_workflow', 'finish_article_workflow', 'optimize_image_workflow', 'create_site_audit_job', 'manage_site_audit_job',
			'list_navigation', 'add_navigation_item', 'create_navigation', 'replace_navigation', 'delete_navigation', 'clear_cache', 'get_audit_log', 'undo_last_action', 'list_guided_workflows', 'run_guided_workflow', 			'update_site_settings', 			'list_plugins', 'list_themes', 'update_site_identity', 'delete_comment',
						'get_post_visual_preview_url', 						'get_site_kit_status', 'get_search_console_report', 'capture_search_console_snapshot', 'get_ranking_history', 'get_editorial_calendar', 'get_ga4_report', 'get_pagespeed_report', 'audit_site_seo', 'audit_rendered_page', 'inspect_sitemap', 'audit_media_library',
			'get_site_health', 'run_system_test', 'list_cron_events', 'get_rewrite_status', 'flush_rewrite_rules', 'woocommerce_list_products', 'woocommerce_get_product', 'woocommerce_create_product_draft', 'woocommerce_update_product', 'woocommerce_list_orders', 'woocommerce_get_order',
			'create_editorial_job', 'list_editorial_jobs', 'get_editorial_job', 'pause_editorial_job', 'resume_editorial_job', 'cancel_editorial_job', 'run_editorial_job_once',
			'get_builder_status', 'search_builder_content', 'patch_builder_content',
						'get_ai_provider_status', 'generate_ai_content', 'generate_ai_image', 'autoblog_add_topics', 'autoblog_list_topics', 'autoblog_remove_topic', 'autoblog_run_once',
			'woocommerce_search_products', 'woocommerce_list_product_categories', 'woocommerce_create_product_category', 'woocommerce_update_product_category', 'woocommerce_list_variations', 'woocommerce_update_variation',
		);
		if ( in_array( $name, $admin_tools, true ) ) {
			return 'manage_options';
		}
		return 'animeoid.write' === $scope ? 'edit_others_posts' : 'edit_posts';
	}

	private function has_scope( string $scope_text, string $needed ): bool {
		$scopes = preg_split( '/\s+/', trim( $scope_text ) );
		return is_array( $scopes ) && in_array( $needed, $scopes, true );
	}

	private function no_store_response( $data, int $status = 200 ): WP_REST_Response {
  Animeoid_Control_Connection_UI::no_cache();
		$response = new WP_REST_Response( $data, $status );
		$response->header( 'Cache-Control', 'no-store' );
		$response->header( 'Pragma', 'no-cache' );
		return $response;
	}

	private function rpc_result( $id, $result ): array {
		return array( 'jsonrpc' => '2.0', 'id' => $id, 'result' => array() === $result ? new stdClass() : $result );
	}

	private function rpc_error( $id, int $code, string $message, $data = null ): array {
		$error = array( 'code' => $code, 'message' => $message );
		if ( null !== $data ) {
			$error['data'] = $data;
		}
		return array( 'jsonrpc' => '2.0', 'id' => $id, 'error' => $error );
	}

	private function stable_error_code( string $source_code ): string {
		// Approval outcomes each need a different next step, so keep them distinct.
		$approval_states = array( 'approval_pending' => 'owner_approval_pending', 'approval_expired' => 'approval_expired', 'approval_used' => 'approval_used', 'approval_mismatch' => 'approval_mismatch', 'approval_denied' => 'approval_denied', 'approval_unknown' => 'approval_not_found' );
		foreach ( $approval_states as $fragment => $code ) { if ( str_contains( $source_code, $fragment ) ) { return $code; } }
		if ( str_contains( $source_code, 'owner_approval' ) ) { return 'owner_approval_required'; }
		if ( str_contains( $source_code, 'confirmation' ) ) { return 'confirmation_required'; }
		if ( str_contains( $source_code, 'stale' ) ) { return 'stale_write'; }
		if ( str_contains( $source_code, 'not_found' ) || str_contains( $source_code, 'missing' ) ) { return 'not_found'; }
		if ( str_contains( $source_code, 'forbidden' ) || str_contains( $source_code, 'permission' ) ) { return 'permission_denied'; }
		if ( str_contains( $source_code, 'unavailable' ) ) { return 'integration_unavailable'; }
		if ( str_contains( $source_code, 'not_configured' ) ) { return 'provider_not_configured'; }
		if ( str_contains( $source_code, 'rate' ) || str_contains( $source_code, 'too_many' ) ) { return 'rate_limited'; }
		if ( str_contains( $source_code, 'unsafe' ) || str_contains( $source_code, 'disabled' ) || str_contains( $source_code, 'self_protection' ) ) { return 'unsafe_operation'; }
		if ( str_contains( $source_code, 'invalid' ) || str_contains( $source_code, 'required' ) ) { return 'invalid_argument'; }
		return 'operation_failed';
	}

	/** Preserve actionable controller metadata without forwarding arbitrary upstream error payloads. */
	private function safe_error_details( $data ): array {
		if ( ! is_array( $data ) ) {
			return array();
		}
		$out = array();
		if ( isset( $data['status'] ) ) {
			$out['status'] = absint( $data['status'] );
		}
		if ( isset( $data['approval_id'] ) && preg_match( '/^[a-f0-9]{32}$/', (string) $data['approval_id'] ) ) {
			$out['approval_id'] = (string) $data['approval_id'];
		}
		if ( isset( $data['approval_url'] ) ) {
			$url = esc_url_raw( (string) $data['approval_url'] );
			if ( $url && strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) === strtolower( (string) wp_parse_url( admin_url(), PHP_URL_HOST ) ) ) {
				$out['approval_url'] = $url;
			}
		}
		foreach ( array( 'current_fingerprint', 'current_seo_fingerprint' ) as $key ) {
			if ( isset( $data[ $key ] ) && preg_match( '/^[a-f0-9]{64}$/', (string) $data[ $key ] ) ) {
				$out[ $key ] = (string) $data[ $key ];
			}
		}
		if ( isset( $data['approval_state'] ) && in_array( $data['approval_state'], array( 'pending', 'expired', 'used', 'mismatch', 'denied', 'unknown' ), true ) ) {
			$out['approval_state'] = (string) $data['approval_state'];
		}
		if ( isset( $data['next_step'] ) && preg_match( '/^[a-z_]{1,64}$/', (string) $data['next_step'] ) ) {
			$out['next_step'] = (string) $data['next_step'];
		}
		foreach ( array( 'expires_in_seconds', 'retry_after_seconds' ) as $key ) {
			if ( isset( $data[ $key ] ) ) { $out[ $key ] = absint( $data[ $key ] ); }
		}
		if ( isset( $data['current_version'] ) ) {
			$out['current_version'] = sanitize_text_field( substr( (string) $data['current_version'], 0, 64 ) );
		}
		if ( isset( $data['health_check']['kind'] ) && in_array( $data['health_check']['kind'], array( 'transport', 'http_status', 'preview_marker_missing' ), true ) ) {
			$out['health_check'] = array( 'kind' => $data['health_check']['kind'] );
			if ( isset( $data['health_check']['http_status'] ) ) { $out['health_check']['http_status'] = absint( $data['health_check']['http_status'] ); }
			if ( isset( $data['health_check']['code'] ) ) { $out['health_check']['code'] = sanitize_key( substr( (string) $data['health_check']['code'], 0, 80 ) ); }
		}
		return $out;
	}

	private function tool_error( string $message, string $code = 'operation_failed', array $data = array(), int $status = 0 ): array {
		$error = array( 'code' => $code, 'message' => $message );
		if ( $status > 0 ) {
			$error['status'] = $status;
		}
		if ( ! empty( $data ) ) {
			$error['data'] = $data;
		}
		$payload = array( 'ok' => false, 'error' => $error );
		return array(
			'content' => array( array( 'type' => 'text', 'text' => wp_json_encode( $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ) ),
			'structuredContent' => $payload,
			'isError' => true,
		);
	}

	private function is_list_array( array $value ): bool {
		$expected = 0;
		foreach ( $value as $key => $_item ) {
			if ( $key !== $expected ) {
				return false;
			}
			++$expected;
		}
		return true;
	}

}
