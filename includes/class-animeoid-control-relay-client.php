<?php

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Optional Animeoid Relay client. It allows a WordPress installation to use a
 * stable public Animeoid relay when the host blocks ChatGPT's direct MCP/OAuth
 * traffic. All site operations still execute locally through Animeoid Control.
 */
final class Animeoid_Control_Relay_Client {
	private const SITE_ID_OPTION = 'animeoid_control_relay_site_id';
	private const SECRET_OPTION = 'animeoid_control_relay_secret';
	private const BASE_OPTION = 'animeoid_control_relay_base';
	private const MCP_URL_OPTION = 'animeoid_control_relay_mcp_url';
	private const OWNER_OPTION = 'animeoid_control_relay_owner_user_id';
	private const SYNC_VERSION_OPTION = 'animeoid_control_relay_synced_version';
	private const WORKER_ERROR_OPTION = 'animeoid_control_relay_worker_error';
	private const WORKER_RETRY_HOOK = 'animeoid_control_relay_retry_worker';
	private const WORKER_RETRY_COUNT = 'animeoid_control_relay_retry_failures';
	// 2.0.1: the worker rests when idle and is woken per request; constant polling only where wake-ups do not arrive.
	private const POLL_UNTIL_OPTION = 'animeoid_control_relay_poll_until';
	private const LAST_WAKE_OPTION = 'animeoid_control_relay_last_wake';
	public const HEARTBEAT_HOOK = 'animeoid_control_relay_heartbeat';
	private const WORKSPACE_ID_OPTION = 'animeoid_control_gateway_workspace_id';
	private const WORKSPACE_KEY_OPTION = 'animeoid_control_gateway_workspace_key';
	private const WORKSPACE_MCP_OPTION = 'animeoid_control_gateway_mcp_url';
	private const DEFAULT_BASE = 'https://animeoid.fun/wp-json/animeoid-relay/v1';

	private Animeoid_Control_Auth $auth;
	private Animeoid_Control_Audit_Log $audit;
	private Animeoid_Control_MCP_Server $mcp;
	private string $notice = '';
	private string $notice_type = 'info';

	public function __construct( Animeoid_Control_Auth $auth, Animeoid_Control_Audit_Log $audit, Animeoid_Control_MCP_Server $mcp ) {
		$this->auth = $auth;
		$this->audit = $audit;
		$this->mcp = $mcp;
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_init', array( $this, 'ensure_worker' ) );
		add_action( self::WORKER_RETRY_HOOK, array( $this, 'retry_worker' ) );
		add_filter( 'cron_schedules', static function ( $s ) { $s['animeoid_relay_five_minutes'] = array( 'interval' => 300, 'display' => 'Animeoid relay check-in (5 minutes)' ); return $s; } );
		add_action( self::HEARTBEAT_HOOK, array( $this, 'heartbeat' ) );
		add_action( 'init', array( $this, 'schedule_heartbeat' ), 20 );
		add_action( 'init', array( $this, 'recover_worker_on_traffic' ), 100 );
		add_action( 'wp_ajax_animeoid_relay_browser_worker', array( $this, 'browser_worker_ajax' ) );
	}

	public function register_routes(): void {
		register_rest_route( 'animeoid-control/v1', '/relay/wake', array(
			'methods' => WP_REST_Server::CREATABLE, 'callback' => array( $this, 'wake_worker' ), 'permission_callback' => '__return_true',
		) );
		register_rest_route(
			'animeoid-control/v1',
			'/relay/health',
			array( 'methods' => WP_REST_Server::READABLE, 'callback' => array( $this, 'relay_health' ), 'permission_callback' => '__return_true' )
		);
		register_rest_route(
			'animeoid-control/v1',
			'/relay/mcp',
			array( 'methods' => WP_REST_Server::CREATABLE, 'callback' => array( $this, 'relay_mcp' ), 'permission_callback' => '__return_true' )
		);
		register_rest_route(
			'animeoid-control/v1',
			'/relay/worker',
			array( 'methods' => WP_REST_Server::CREATABLE, 'callback' => array( $this, 'worker_tick' ), 'permission_callback' => '__return_true' )
		);
	}

	public function relay_health( WP_REST_Request $request ): WP_REST_Response {
		$ok = $this->verify_relay_request( $request, true );
		if ( is_wp_error( $ok ) ) { return new WP_REST_Response( array( 'ok' => false, 'error' => $ok->get_error_code() ), $this->error_status( $ok, 401 ) ); }
		return new WP_REST_Response( array( 'ok' => true, 'site_id' => $this->site_id(), 'plugin_version' => ANIMEOID_CONTROL_VERSION ), 200 );
	}

	/** Process the existing queue directly, even when self-loopback or cron is unavailable. */
	public function wake_worker( WP_REST_Request $request ): WP_REST_Response {
		if ( '{}' !== $request->get_body() || 'relay-worker-wake' !== $request->get_header( 'x-animeoid-relay-client' ) || '' !== trim( (string) $request->get_header( 'x-animeoid-relay-scope' ) ) ) {
			return new WP_REST_Response( array( 'ok' => false, 'error' => 'invalid_worker_wake' ), 400 );
		}
		$verified = $this->verify_relay_request( $request, false );
		if ( is_wp_error( $verified ) ) { return new WP_REST_Response( array( 'ok' => false, 'error' => $verified->get_error_code() ), $this->error_status( $verified, 401 ) ); }
		if ( ! $this->background_allowed() ) { return new WP_REST_Response( array( 'ok' => false, 'error' => 'background_worker_restricted' ), 409 ); }
		update_option( self::LAST_WAKE_OPTION, time(), false );
		return $this->external_worker_once( true );
	}

	public function relay_mcp( WP_REST_Request $request ): WP_REST_Response {
		$verified = $this->verify_relay_request( $request, false );
		if ( is_wp_error( $verified ) ) {
			return new WP_REST_Response( array( 'error' => $verified->get_error_code(), 'message' => $verified->get_error_message() ), $this->error_status( $verified, 401 ) );
		}
		$scope = trim( (string) $request->get_header( 'x-animeoid-relay-scope' ) );
		$client_id = sanitize_text_field( (string) $request->get_header( 'x-animeoid-relay-client' ) );
  $client_context=explode('|', $client_id,3);$display=count($client_context)===3?json_decode(base64_decode($client_context[2]),true):[];
		$token = null;
		if ( '' !== $scope ) {
			$allowed = array( 'animeoid.read', 'animeoid.write', 'offline_access' );
			$parts = preg_split( '/\s+/', $scope, -1, PREG_SPLIT_NO_EMPTY );
			if ( array_diff( $parts, $allowed ) ) {
				return new WP_REST_Response( array( 'error' => 'invalid_scope' ), 403 );
			}
			$owner = absint( get_option( self::OWNER_OPTION, 0 ) );
			if ( ! $owner || ! user_can( $owner, 'edit_posts' ) ) {
				return new WP_REST_Response( array( 'error' => 'relay_owner_invalid' ), 403 );
			}
			$token = array( 'scope' => implode( ' ', $parts ), 'user_id' => $owner, 'client_id' => $client_id ?: 'animeoid-relay', 'relay_verified' => true, 'client_name'=>sanitize_text_field($display['name']??''), 'redirect_domain'=>sanitize_text_field($display['domain']??'') );
		}
		return $this->mcp->relay_dispatch( $request, $token );
	}

	private function verify_relay_request( WP_REST_Request $request, bool $allow_empty_body ) {
		$site_id = strtolower( sanitize_text_field( (string) $request->get_header( 'x-animeoid-site-id' ) ) );
		$timestamp = (int) $request->get_header( 'x-animeoid-timestamp' );
		$nonce = strtolower( sanitize_text_field( (string) $request->get_header( 'x-animeoid-nonce' ) ) );
		$signature = strtolower( sanitize_text_field( (string) $request->get_header( 'x-animeoid-signature' ) ) );
		$scope = trim( (string) $request->get_header( 'x-animeoid-relay-scope' ) );
		$client = sanitize_text_field( (string) $request->get_header( 'x-animeoid-relay-client' ) );
		$local_site_id = $this->site_id();
		$secret = $this->secret();
		if ( ! $local_site_id || ! $secret || ! hash_equals( $local_site_id, $site_id ) ) {
			return new WP_Error( 'relay_not_configured', 'Relay is not configured for this site.', array( 'status' => 401 ) );
		}
		if ( abs( time() - $timestamp ) > 90 || ! preg_match( '/^[a-f0-9]{32}$/', $nonce ) || ! preg_match( '/^[a-f0-9]{64}$/', $signature ) ) {
			return new WP_Error( 'relay_signature_invalid', 'Relay signature metadata is invalid.', array( 'status' => 401 ) );
		}
		$nonce_key = 'animeoid_relay_nonce_' . $nonce;
		if ( get_transient( $nonce_key ) ) {
			return new WP_Error( 'relay_replay', 'Relay request replay rejected.', array( 'status' => 409 ) );
		}
		$body = (string) $request->get_body();
		if ( ! $allow_empty_body && '' === $body ) {
			return new WP_Error( 'relay_empty_body', 'Relay request body is required.', array( 'status' => 400 ) );
		}
		$canonical = $timestamp . "\n" . $nonce . "\n" . $scope . "\n" . $client . "\n" . hash( 'sha256', $body );
		$expected = hash_hmac( 'sha256', $canonical, $secret );
		if ( ! hash_equals( $expected, $signature ) ) {
			return new WP_Error( 'relay_signature_invalid', 'Relay signature verification failed.', array( 'status' => 401 ) );
		}
		if ( ! Animeoid_Atomic_Guard::claim( 'site-relay', $site_id . '|' . $nonce ) ) { return new WP_Error( 'relay_replay', 'Relay request replay rejected.', array( 'status' => 409 ) ); }
		return true;
	}

	/**
	 * Return only non-secret connection state for the onboarding/status UI.
	 * Relay secrets and the workspace Connection Key are deliberately excluded.
	 */
	public function connection_snapshot(): array {
		$universal_mcp_url = (string) get_option( self::WORKSPACE_MCP_OPTION, '' );
		$single_site_mcp_url = (string) get_option( self::MCP_URL_OPTION, '' );
		return array(
			'relay_connected'     => $this->is_connected(),
			'workspace_ready'     => $this->workspace_ready(),
			'site_id'             => $this->site_id(),
			'workspace_id'        => $this->workspace_id(),
			'universal_mcp_url'   => $this->valid_https_url( $universal_mcp_url ) ? $universal_mcp_url : '',
			'single_site_mcp_url' => $this->valid_https_url( $single_site_mcp_url ) ? $single_site_mcp_url : '',
			'worker_running'      => $this->background_allowed() && $this->worker_is_recent(),
   'unattended_supported' => $this->background_allowed(),
   'hosting_notice' => $this->background_allowed() ? '' : 'This free host restricts unattended workers. Browser fallback requires this manager to remain open. Move the site to a host that supports persistent workers for always-on management.',
			'browser_fallback_running' => (int) get_option( 'animeoid_control_relay_browser_heartbeat', 0 ) > time() - 35,
			'last_background_success' => (int) get_option( 'animeoid_control_relay_worker_heartbeat', 0 ),
			'worker_error'        => sanitize_text_field( (string) get_option( self::WORKER_ERROR_OPTION, '' ) ),
			'metadata_current'    => (string) get_option( self::SYNC_VERSION_OPTION, '' ) === ANIMEOID_CONTROL_VERSION,
			'relay_base'          => $this->relay_base(),
		);
	}

 public function workspace_hub():string{return $this->gateway_base();}
 /** Signed bridge only after the requesting site's administrator authorized a client. */
 public function workspace_operation(string $operation,array $args=[]){
  // 2.0.0: a website joins a workspace only through its owner's Animeoid account.
  if(!$this->workspace_ready())return new WP_Error('workspace_not_ready','Connect this website to your Animeoid account first: WordPress → Animeoid AI → Connect with your Animeoid account.');
  $client=Animeoid_Control_Security::$client_id?:'wordpress-admin-'.get_current_user_id();
  $body=wp_json_encode(['operation'=>$operation,'arguments'=>$args,'workspace_id'=>Animeoid_Control_Security::$workspace_id?:$this->workspace_id(),'client_id'=>$client,'client_name'=>Animeoid_Control_Security::$client_name?:'WordPress administrator','user_id'=>get_current_user_id()]);
  $r=$this->gateway_signed_post('/workspace/action',$body,25);if(is_wp_error($r))return $r;$d=json_decode(wp_remote_retrieve_body($r),true);if(wp_remote_retrieve_response_code($r)>=400||!is_array($d))return new WP_Error('workspace_failed',is_array($d)?($d['error_description']??$d['message']??'Workspace request failed.'):'Workspace returned an invalid response.');return $d;
 }
 public function workspace_rpc(array $rpc,array $token):?WP_REST_Response{
  if(!$this->workspace_ready())return null;
  $body=wp_json_encode(['workspace_id'=>$token['workspace_id']??$this->workspace_id(),'rpc'=>$rpc,'client_id'=>$token['client_id'],'scope'=>$token['scope'],'client_name'=>$token['client_name']??'Authorized AI app','redirect_domain'=>$token['redirect_domain']??'']);
  $r=$this->gateway_signed_post('/workspace/rpc',$body,35);if(is_wp_error($r))return new WP_REST_Response(['jsonrpc'=>'2.0','id'=>$rpc['id']??null,'result'=>['content'=>[['type'=>'text','text'=>$r->get_error_message()]],'isError'=>true]],200);
  $d=json_decode(wp_remote_retrieve_body($r));
  if(!is_object($d)||($d->jsonrpc??'')!=='2.0')return new WP_REST_Response(['jsonrpc'=>'2.0','id'=>$rpc['id']??null,'result'=>['content'=>[['type'=>'text','text'=>'The workspace returned an invalid response. Inspect the operation receipt before retrying a write.']],'isError'=>true]],200);
  // Preserve empty protocol objects while exposing the envelope to internal callers.
  $data=(array)$d;if(isset($d->result)&&is_object($d->result)){$data['result']=(array)$d->result;if(isset($d->result->structuredContent)&&is_object($d->result->structuredContent))$data['result']['structuredContent']=(array)$d->result->structuredContent;}
  return new WP_REST_Response($data,200);
 }
 public function accept_workspace_invitation(string $hub,string $ticket,array $info){
  if(!current_user_can('manage_options')||!hash_equals($this->gateway_base(),$hub))return new WP_Error('forbidden','Administrator approval required.');
  $keys=[self::SITE_ID_OPTION,self::SECRET_OPTION,self::MCP_URL_OPTION,self::OWNER_OPTION,self::WORKSPACE_ID_OPTION,self::WORKSPACE_KEY_OPTION,self::WORKSPACE_MCP_OPTION,self::SYNC_VERSION_OPTION];$old=[];foreach($keys as$k)$old[$k]=get_option($k,false);
  $site=!empty($info['site_id'])?$info['site_id']:($this->site_id()?:bin2hex(random_bytes(16)));$secret=$this->secret()?:bin2hex(random_bytes(32));$encrypted=$this->encrypt_secret($secret);if($encrypted==='')return new WP_Error('crypto_required','OpenSSL is required.');
  // Stage the target's credentials before the hub's signed callback proves possession.
  update_option(self::SITE_ID_OPTION,$site,false);update_option(self::SECRET_OPTION,$encrypted,false);update_option(self::OWNER_OPTION,get_current_user_id(),false);
  $body=$this->registration_payload($site,$secret);$body['ticket']=$ticket;
  $r=wp_safe_remote_post($hub.'/join/complete',['timeout'=>25,'redirection'=>0,'sslverify'=>true,'headers'=>['Content-Type'=>'application/json'],'body'=>wp_json_encode($body)]);
  if(is_wp_error($r)){$r=wp_safe_remote_post($hub.'/join/complete',['timeout'=>25,'redirection'=>0,'sslverify'=>true,'headers'=>['Content-Type'=>'application/json'],'body'=>wp_json_encode($body)]);}
  $d=is_wp_error($r)?null:json_decode(wp_remote_retrieve_body($r),true);
  if(is_wp_error($r)||wp_remote_retrieve_response_code($r)!==200||!is_array($d)||($d['workspace_id']??'')!==$info['workspace_id']){
   foreach($old as$k=>$v){if($v===false)delete_option($k);else update_option($k,$v,false);}return new WP_Error('join_unconfirmed','The workspace did not confirm this join. Existing credentials were kept. Request Reconnect with your AI; do not disconnect the website.');
  }
  update_option(self::MCP_URL_OPTION,$d['site_mcp_url'],false);update_option(self::WORKSPACE_ID_OPTION,$d['workspace_id'],false);update_option(self::WORKSPACE_MCP_OPTION,$d['universal_mcp_url'],false);update_option(self::SYNC_VERSION_OPTION,ANIMEOID_CONTROL_VERSION,false);
  // Keep the existing link key if available; new joins never expose one to the AI.
  
  $this->audit->record('workspace_site_joined','connection',0,'success','Administrator approved a signed workspace join.',['site_id'=>$site,'workspace_id'=>$d['workspace_id']]);$this->spawn_worker();return $d;
 }

	public function add_page(): void {
		add_management_page( 'Animeoid Relay', 'Animeoid Relay', 'manage_options', 'animeoid-relay', array( $this, 'render' ) );
	}

	/** Browser fallback worker for hosts that block background workers; loaded only on the relay page. */
	public function enqueue_assets( string $hook ): void {
		if ( 'tools_page_animeoid-relay' !== $hook || ! current_user_can( 'manage_options' ) ) { return; }
		$s = $this->connection_snapshot();
		if ( ! $s['workspace_ready'] || $s['unattended_supported'] ) { return; }
		wp_enqueue_script( 'animeoid-relay-browser-worker', plugins_url( 'assets/relay-browser-worker.js', ANIMEOID_CONTROL_FILE ), array(), ANIMEOID_CONTROL_VERSION, true );
		wp_add_inline_script( 'animeoid-relay-browser-worker', 'window.animeoidRelayWorker = ' . wp_json_encode( array( 'url' => admin_url( 'admin-ajax.php' ), 'nonce' => wp_create_nonce( 'animeoid_relay_browser_worker' ) ) ) . ';', 'before' );
	}

	/** 2.0.0: the relay page is diagnostics only; connecting happens through the owner's Animeoid account. */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) { return; }
		$this->handle_admin_post();
		$s = $this->connection_snapshot();
		echo '<div class="wrap"><h1>' . esc_html__( 'Animeoid connection details', 'animeoid-control' ) . '</h1>';
		if ( $this->notice ) { echo '<div class="notice notice-' . esc_attr( $this->notice_type ) . ' inline"><p>' . esc_html( $this->notice ) . '</p></div>'; }
		echo '<table class="widefat striped" style="max-width:900px;margin:20px 0"><tbody>';
		echo '<tr><th style="width:240px">' . esc_html__( 'Animeoid account', 'animeoid-control' ) . '</th><td>' . ( $s['workspace_ready'] ? '<strong>' . esc_html__( 'Connected', 'animeoid-control' ) . '</strong>' : esc_html__( 'Not connected', 'animeoid-control' ) ) . '</td></tr>';
		echo '<tr><th>' . esc_html__( 'Animeoid service', 'animeoid-control' ) . '</th><td><code>' . esc_html( $this->relay_base() ) . '</code></td></tr>';
		if ( $s['site_id'] ) { echo '<tr><th>' . esc_html__( 'Website ID', 'animeoid-control' ) . '</th><td><code>' . esc_html( $s['site_id'] ) . '</code></td></tr>'; }
		echo '<tr><th>' . esc_html__( 'Background worker', 'animeoid-control' ) . '</th><td>' . ( $s['worker_running'] ? esc_html__( 'Running', 'animeoid-control' ) : esc_html__( 'Not running', 'animeoid-control' ) ) . ( $s['worker_error'] ? ' <span style="color:#a00">(' . esc_html( $s['worker_error'] ) . ')</span>' : '' ) . '</td></tr>';
		echo '</tbody></table>';
		if ( $s['hosting_notice'] ) { echo '<div class="notice notice-warning inline"><p>' . esc_html( $s['hosting_notice'] ) . '</p></div>'; }
		echo '<form method="post">';
		wp_nonce_field( 'animeoid_control_relay_admin' );
		echo '<p><button class="button" name="animeoid_relay_action" value="restart_worker">' . esc_html__( 'Restart background worker', 'animeoid-control' ) . '</button> <a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=animeoid-ai' ) ) . '">' . esc_html__( 'Animeoid AI', 'animeoid-control' ) . '</a></p></form>';
		if ( $s['workspace_ready'] && ! $s['unattended_supported'] ) {
			echo '<p><em>' . esc_html__( 'This page keeps a browser-based worker alive as a fallback while it stays open.', 'animeoid-control' ) . '</em></p>';
		}
		echo '</div>';
	}

	/** The owner's Animeoid account page on the configured service (normally https://animeoid.fun/control/). */
	public function hub_portal_url(): string {
		$relay  = $this->relay_base();
		$scheme = (string) wp_parse_url( $relay, PHP_URL_SCHEME ); $host = (string) wp_parse_url( $relay, PHP_URL_HOST ); $port = wp_parse_url( $relay, PHP_URL_PORT );
		$url    = ( $scheme && $host ) ? $scheme . '://' . $host . ( $port ? ':' . absint( $port ) : '' ) . '/control/' : 'https://animeoid.fun/control/';
		return (string) apply_filters( 'animeoid_control_account_url', $url );
	}

	public function is_account_connected(): bool { return $this->workspace_ready(); }

	/**
	 * 2.0.0: the website administrator disconnects this website from Animeoid. Signed with the website's own key; the
	 * service removes it from every account at once. The website keeps its key so it can be added again later.
	 */
	public function leave_workspace() {
		if ( ! current_user_can( 'manage_options' ) ) { return new WP_Error( 'forbidden', 'Administrator required.' ); }
		if ( ! $this->workspace_ready() ) { return true; }
		$r = $this->gateway_signed_post( '/site/leave', '{}', 20 );
		if ( is_wp_error( $r ) ) { return $r; }
		$code = (int) wp_remote_retrieve_response_code( $r );
		if ( 200 !== $code && 404 !== $code ) { return new WP_Error( 'leave_failed', 'The Animeoid service did not confirm the disconnection (HTTP ' . $code . '). Nothing changed on this website. Try again.' ); }
		foreach ( array( self::WORKSPACE_ID_OPTION, self::WORKSPACE_KEY_OPTION, self::WORKSPACE_MCP_OPTION ) as $k ) { delete_option( $k ); }
		$this->audit->record( 'workspace_site_left', 'connection', get_current_user_id(), 'success', 'Administrator disconnected this website from the Animeoid account service.', array( 'site_id' => $this->site_id() ) );
		return true;
	}

	private function handle_admin_post(): void {
		if ( 'POST' !== Animeoid_Control_Request::method() || empty( $_POST['animeoid_relay_action'] ) ) { return; }
		check_admin_referer( 'animeoid_control_relay_admin' );
		if ( 'restart_worker' === sanitize_key( wp_unslash( $_POST['animeoid_relay_action'] ) ) ) { $this->spawn_worker( true ); $this->notice = 'Background worker restart requested.'; $this->notice_type = 'success'; }
	}

	public function browser_worker_ajax(): void {
		if(!current_user_can('manage_options'))wp_send_json_error(array('message'=>'forbidden'),403);
		check_ajax_referer('animeoid_relay_browser_worker','nonce');
		$r=new WP_REST_Request('POST','/animeoid-control/v1/relay/worker');$r->set_header('X-Animeoid-Worker-Token',$this->worker_token());$r->set_header('X-Animeoid-Worker-Mode','browser');$r->set_body('{}');
		$response=$this->worker_tick($r);wp_send_json_success(array('status'=>$response->get_status(),'data'=>$response->get_data()));
	}

	public function ensure_worker(): void {
		if ( ! $this->is_connected() ) { return; }
		$this->maybe_sync_registration();
		if ( ! $this->worker_is_recent() ) { $this->spawn_worker(); }
	}
	/** Restart after a transient HTTP failure without a tight failure loop. */
	public function retry_worker(): void {
		if ( $this->is_connected() && ( ! $this->worker_is_recent() || (string) get_option( self::WORKER_ERROR_OPTION, '' ) !== '' ) ) {
			$this->spawn_worker( true );
		}
	}

	/** WP-Cron requires traffic; uncached normal requests provide a fallback. */
	public function recover_worker_on_traffic(): void {
		// A worker request must not recursively spawn another worker during bootstrap.
		$uri = Animeoid_Control_Request::uri( '' );
		if ( preg_match( '#/relay/(worker|wake)(?:[/?]|$)#', $uri ) || isset( $_SERVER['HTTP_X_ANIMEOID_WORKER_TOKEN'] ) || 'relay-worker-wake' === Animeoid_Control_Request::server( 'HTTP_X_ANIMEOID_RELAY_CLIENT' ) ) { return; }
		if ( ! $this->is_connected() || ! $this->background_allowed() || wp_doing_cron() ) { return; }
		$failed = '' !== (string) get_option( self::WORKER_ERROR_OPTION, '' );
		if ( $this->worker_is_recent() && ! $failed ) { return; }
		// Avoid starting a new worker during every request to a busy website.
		if ( get_transient( 'animeoid_relay_worker_recovery_throttle' ) ) { return; }
		set_transient( 'animeoid_relay_worker_recovery_throttle', 1, 25 );
		$this->spawn_worker( $failed );
	}

	private function retry_after_failure(): void {
		$failures = min( 6, max( 0, (int) get_option( self::WORKER_RETRY_COUNT, 0 ) ) + 1 );
		update_option( self::WORKER_RETRY_COUNT, $failures, false );
		// 10, 20, 40, 80, then at most 120 seconds between retries.
		$delay = min( 120, 10 * ( 2 ** ( $failures - 1 ) ) );
		if ( ! wp_next_scheduled( self::WORKER_RETRY_HOOK ) ) {
			wp_schedule_single_event( time() + $delay, self::WORKER_RETRY_HOOK );
		}
	}

	private function worker_failed( string $error, string $code, int $status = 502 ): WP_REST_Response {
		$this->set_worker_error( $error );
		$this->retry_after_failure();
		return new WP_REST_Response( array( 'ok'=>false, 'error'=>$code ), $status );
	}

	private function worker_recovered( bool $browser = false ): void {
		update_option( $browser ? 'animeoid_control_relay_browser_heartbeat' : 'animeoid_control_relay_worker_heartbeat', time(), false );
		if ( ! $browser ) { delete_option( self::WORKER_ERROR_OPTION ); }
		if ( ! $browser && (int) get_option( self::WORKER_RETRY_COUNT, 0 ) > 0 ) {
			delete_option( self::WORKER_RETRY_COUNT );
			wp_clear_scheduled_hook( self::WORKER_RETRY_HOOK );
		}
	}

	private function background_allowed(): bool {
  $host = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
  $restricted = 'free.nf' === $host || str_ends_with( $host, '.free.nf' );
  return (bool) apply_filters( 'animeoid_control_background_worker_allowed', ! $restricted );
 }

 private function worker_token(): string { $secret=$this->secret(); return $secret?hash_hmac('sha256','animeoid-outbound-worker',$secret):''; }
	/** 2.0.1: poll steadily until a wake-up from the service has been seen (then rest when idle), and for an hour whenever
	 *  a request turns up without a recent wake-up. Wake-ups that stop for 7 days bring steady polling back. */
	private function polling(): bool { return (int) get_option( self::POLL_UNTIL_OPTION, 0 ) > time() || (int) get_option( self::LAST_WAKE_OPTION, 0 ) < time() - 7 * DAY_IN_SECONDS; }
	/** 2.0.1: a resting worker checks in every 5 minutes; a polling one every few seconds. */
	private function worker_is_recent(): bool { return (int)get_option('animeoid_control_relay_worker_heartbeat',0) > time()-( $this->polling() ? 35 : 420 ); }
	public function schedule_heartbeat(): void { if ( $this->is_connected() && $this->background_allowed() && ! wp_next_scheduled( self::HEARTBEAT_HOOK ) ) { wp_schedule_event( time() + 300, 'animeoid_relay_five_minutes', self::HEARTBEAT_HOOK ); } }
	public function heartbeat(): void { if ( $this->is_connected() ) { $this->spawn_worker( true ); } }
	private function spawn_worker( bool $force=false ): void {
  if ( ! $this->background_allowed() ) { return; }
		if(!$this->is_connected())return;if(!$force&&$this->worker_is_recent())return;$token=$this->worker_token();if(!$token)return;
		wp_remote_post(rest_url('animeoid-control/v1/relay/worker'),array('timeout'=>0.5,'blocking'=>false,'redirection'=>0,'sslverify'=>true,'headers'=>array('X-Animeoid-Worker-Token'=>$token,'Accept'=>'application/json'),'body'=>'{}','user-agent'=>'Animeoid-Control-Worker/'.ANIMEOID_CONTROL_VERSION));
	}
	public function worker_tick( WP_REST_Request $request ): WP_REST_Response {
		$token=strtolower(sanitize_text_field((string)$request->get_header('x-animeoid-worker-token')));$expected=$this->worker_token();$browser='browser'===sanitize_key((string)$request->get_header('x-animeoid-worker-mode'));
		if(!$this->is_connected()||!$expected||!preg_match('/^[a-f0-9]{64}$/',$token)||!hash_equals($expected,$token))return new WP_REST_Response(array('ok'=>false,'error'=>'worker_unauthorized'),401);
		$lock = $this->acquire_worker_lock();
		if ( ! $lock ) { return new WP_REST_Response( array( 'ok' => true, 'busy' => true ), 200 ); }
		$finished = false;
		// If this request dies (fatal error, host time limit) the worker chain would
		// otherwise stop until someone visits wp-admin, and every call would time
		// out (AC-06). Free the lock and get a worker going again.
		register_shutdown_function( function () use ( &$finished, $lock ): void {
			if ( $finished ) { return; }
			$this->release_worker_lock( $lock );
			$this->set_worker_error( 'worker request ended unexpectedly' );
			$this->retry_after_failure();
			$this->spawn_worker( true );
		} );
		try { $response = $this->run_worker_tick( $browser, '1' === $request->get_header( 'x-animeoid-worker-woken' ) ); $finished = true; }
		finally { $this->release_worker_lock( $lock ); }
		// 2.0.1: keep going only while there is work, or where wake-ups do not reach this website.
		$more = ! empty( $response->get_data()['processed'] ) || $this->polling();
		if ( ! $browser && 'external' !== $request->get_header( 'x-animeoid-worker-mode' ) && 200 === $response->get_status() && $more ) { $this->spawn_worker( true ); }
		return $response;
	}

 public function external_worker_once( bool $woken = false ): WP_REST_Response {
  $request = new WP_REST_Request( 'POST', '/animeoid-control/v1/relay/worker' );
  $request->set_header( 'X-Animeoid-Worker-Token', $this->worker_token() );
  $request->set_header( 'X-Animeoid-Worker-Mode', 'external' );
  if ( $woken ) { $request->set_header( 'X-Animeoid-Worker-Woken', '1' ); }
  return $this->worker_tick( $request );
 }

 private function acquire_worker_lock(): string {
		global $wpdb;
		$name = 'animeoid_control_worker_lock';
		$token = bin2hex( random_bytes( 16 ) ); $value = array( 'token' => $token, 'expires' => time() + 180 );
		if ( Animeoid_Atomic_Guard::reserve_option( $name, $value ) ) { return $token; }
		$old = get_option( $name );
		if ( is_array( $old ) && (int) ( $old['expires'] ?? 0 ) < time() ) {
			// Compare-and-delete avoids stealing a lock renewed by another worker.
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, maybe_serialize( $old ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- single-row compare-and-swap on wp_options; the Options API cannot do this atomically. The option cache is cleared right after.
			wp_cache_delete( $name, 'options' );
			if ( Animeoid_Atomic_Guard::reserve_option( $name, $value ) ) { return $token; }
		}
		return '';
	}

	private function release_worker_lock( string $token ): void {
		global $wpdb; $name = 'animeoid_control_worker_lock'; $old = get_option( $name );
		if ( is_array( $old ) && hash_equals( (string) ( $old['token'] ?? '' ), $token ) ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, maybe_serialize( $old ) ) ); wp_cache_delete( $name, 'options' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- single-row compare-and-swap on wp_options; the Options API cannot do this atomically. The option cache is cleared right after.
		}
	}

	/** Resend a completed response before taking another job; never rerun the write. */
	private function push_pending_response() {
		$saved = get_option( 'animeoid_control_relay_pending_response', array() );
		if ( ! is_array( $saved ) || empty( $saved['encrypted'] ) ) { return true; }
		if ( (int) ( $saved['expires'] ?? 0 ) < time() ) { delete_option( 'animeoid_control_relay_pending_response' ); return true; }
		$body = $this->decrypt_secret( (string) $saved['encrypted'] );
		if ( '' === $body ) { return new WP_Error( 'relay_response_crypto', 'A pending response cannot be decrypted. Inspect the audit log before retrying the operation.' ); }
		$result = $this->signed_post( '/sites/' . $this->site_id() . '/push', $body, 10 );
		if ( is_wp_error( $result ) || wp_remote_retrieve_response_code( $result ) < 200 || wp_remote_retrieve_response_code( $result ) >= 300 ) { return new WP_Error( 'relay_response_push', 'The completed response could not be delivered; it will be retried without executing the operation again.' ); }
		delete_option( 'animeoid_control_relay_pending_response' ); return true;
	}

	private function run_worker_tick( bool $browser, bool $woken = false ): WP_REST_Response {
		ignore_user_abort(true);if(function_exists('set_time_limit')){@set_time_limit(150);} // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- the outbound relay worker long-polls for up to two minutes; set_time_limit is guarded and silenced where hosts disable it.
		$this->maybe_sync_registration();
		$pending = $this->push_pending_response(); if ( is_wp_error( $pending ) ) { return $this->worker_failed( $pending->get_error_message(), $pending->get_error_code() ); }
		// 2.0.1: run every waiting request in this cycle (up to about 20 s), not one per cycle.
		$budget=microtime(true)+20.0;$processed=0;
		do {
		$pull_body=wp_json_encode(array('site_id'=>$this->site_id()));$response=$this->signed_post('/sites/'.$this->site_id().'/pull',$pull_body,22);
		if(is_wp_error($response)){if($processed)break;return $this->worker_failed('pull failed: '.$response->get_error_message(),'relay_pull_failed');}
		$status=wp_remote_retrieve_response_code($response);$data=json_decode(wp_remote_retrieve_body($response),true);
		if($status<200||$status>=300||!is_array($data)){if($processed)break;return $this->worker_failed('pull HTTP '.$status,'relay_pull_rejected');}
		if(empty($data['request_id'])||!preg_match('/^[a-f0-9]{32}$/',(string)$data['request_id']))break;
		// A request found without a recent wake-up means wake-ups do not reach this website: poll steadily for an hour.
		if(!$woken&&!$browser&&(int)get_option(self::LAST_WAKE_OPTION,0)<time()-60){update_option(self::POLL_UNTIL_OPTION,time()+HOUR_IN_SECONDS,false);}

			$rpc=new WP_REST_Request('POST','/animeoid-control/v1/relay/mcp');$rpc->set_body((string)($data['body']??''));$rpc->set_header('Content-Type','application/json');$rpc->set_header('X-Animeoid-Relay-Scope',(string)($data['scope']??''));$rpc->set_header('X-Animeoid-Relay-Client',(string)($data['client_id']??''));
			$scope=trim((string)($data['scope']??''));$client=sanitize_text_field((string)($data['client_id']??''));$parts=explode('|',$client,3);$display=count($parts)===3?json_decode(base64_decode($parts[2]),true):[];$relay_token=null;if(''!==$scope){$owner=absint(get_option(self::OWNER_OPTION,0));if($owner&&user_can($owner,'edit_posts'))$relay_token=array('scope'=>$scope,'user_id'=>$owner,'client_id'=>$client?:'animeoid-relay','relay_verified'=>true,'client_name'=>sanitize_text_field($display['name']??''),'redirect_domain'=>sanitize_text_field($display['domain']??''));}
			$result=$this->mcp->relay_dispatch($rpc,$relay_token);$raw=wp_json_encode($result->get_data());$push_body=wp_json_encode(array('request_id'=>(string)$data['request_id'],'status'=>$result->get_status(),'response_body'=>$raw));
			$encrypted = $this->encrypt_secret( (string) $push_body );
			if ( '' === $encrypted ) { return $this->worker_failed( 'The operation completed but its response could not be protected. Inspect the audit log before retrying.', 'relay_response_crypto' ); }
			update_option( 'animeoid_control_relay_pending_response', array( 'encrypted' => $encrypted, 'expires' => time() + 300 ), false );
			$pending = $this->push_pending_response(); if ( is_wp_error( $pending ) ) { return $this->worker_failed( $pending->get_error_message(), $pending->get_error_code() ); }
			$processed++;
		} while(microtime(true)<$budget);
		$this->worker_recovered( $browser );return new WP_REST_Response(array('ok'=>true,'continued'=>!$browser&&($processed>0||$this->polling()),'browser'=>$browser,'processed'=>$processed),200);
	}

	private function set_worker_error( string $message ): void {
		update_option( self::WORKER_ERROR_OPTION, sanitize_text_field( substr( $message, 0, 220 ) ), false );
	}

	private function registration_payload( string $site_id, string $secret ): array {
		return array(
			'site_id' => $site_id,
			'site_url' => home_url( '/' ),
			'relay_endpoint' => rest_url( 'animeoid-control/v1/relay/mcp' ),
			'plugin_version' => ANIMEOID_CONTROL_VERSION,
			'secret' => $secret,
			'site_name' => get_bloginfo( 'name' ),
			'transport' => 'pull',
			'bootstrap' => $this->relay_bootstrap(),
		);
	}

	private function relay_bootstrap(): array {
		$init_request = new WP_REST_Request( 'POST', '/animeoid-control/v1/relay/mcp' );
		$init_request->set_header( 'Content-Type', 'application/json' );
		$init_request->set_body( wp_json_encode( array( 'jsonrpc'=>'2.0', 'id'=>'relay-bootstrap-init', 'method'=>'initialize', 'params'=>array( 'protocolVersion'=>'2025-06-18', 'capabilities'=>new stdClass(), 'clientInfo'=>array( 'name'=>'animeoid-relay-bootstrap', 'version'=>ANIMEOID_CONTROL_VERSION ) ) ) ) );
		$init_response = $this->mcp->relay_dispatch( $init_request, null );
		$init_data = $init_response->get_data();
		$init_result = is_array( $init_data ) && isset( $init_data['result'] ) && is_array( $init_data['result'] ) ? $init_data['result'] : array();
		$complete = $init_response->get_status() < 400 && isset( $init_result['serverInfo']['version'] );
		$tools = array(); $cursor = ''; $guard = 0; $seen = array();
		do {
			$params = array(); if ( '' !== $cursor ) { $params['cursor'] = $cursor; }
			$message = array( 'jsonrpc'=>'2.0', 'id'=>'relay-bootstrap-tools-' . $guard, 'method'=>'tools/list' ); if ( $params ) { $message['params'] = $params; }
			$req = new WP_REST_Request( 'POST', '/animeoid-control/v1/relay/mcp' ); $req->set_body( wp_json_encode( $message ) );
			$req->set_header( 'Content-Type', 'application/json' );
			$resp = $this->mcp->relay_dispatch( $req, null ); $data = $resp->get_data();
			$result = is_array( $data ) && isset( $data['result'] ) && is_array( $data['result'] ) ? $data['result'] : array();
			if ( $resp->get_status() >= 400 || ! isset( $result['tools'] ) || ! is_array( $result['tools'] ) ) { $complete = false; break; }
			$page_tools = isset( $result['tools'] ) && is_array( $result['tools'] ) ? $result['tools'] : array();
			foreach ( $page_tools as $tool ) { if ( is_array( $tool ) ) { $tools[] = $tool; } }
			$cursor = $result['nextCursor'] ?? ''; $guard++;
			if ( ! is_string( $cursor ) || ( '' !== $cursor && isset( $seen[$cursor] ) ) ) { $complete = false; break; }
			if ( '' !== $cursor ) { $seen[$cursor] = true; }
		} while ( '' !== $cursor && $guard < 10 && count( $tools ) < 300 );
		return array(
			'catalog_complete' => $complete && '' === $cursor && count( $tools ) > 0 && count( $tools ) <= 300,
			'protocolVersion' => (string) ( $init_result['protocolVersion'] ?? '2025-06-18' ),
			'capabilities' => isset( $init_result['capabilities'] ) && is_array( $init_result['capabilities'] ) ? $init_result['capabilities'] : array( 'tools'=>array( 'listChanged'=>false ) ),
			'serverInfo' => isset( $init_result['serverInfo'] ) && is_array( $init_result['serverInfo'] ) ? $init_result['serverInfo'] : array( 'name'=>'animeoid-control', 'version'=>ANIMEOID_CONTROL_VERSION ),
			'instructions' => sanitize_text_field( (string) ( $init_result['instructions'] ?? 'Private WordPress operations for Animeoid Control.' ) ),
			'tools' => $tools,
		);
	}

	/**
	 * After an update, report the new version and tool list from the first worker
	 * tick instead of waiting for an admin to open wp-admin, so the workspace
	 * stops showing the old version (AC-06). Throttled so a relay outage cannot
	 * slow every tick.
	 */
	private function maybe_sync_registration(): void {
		if ( (string) get_option( self::SYNC_VERSION_OPTION, '' ) === ANIMEOID_CONTROL_VERSION ) { return; }
		// 1.8.2: the throttle remembers which version it tried, so an upgrade re-registers at once instead of up to 5 minutes later.
		if ( ANIMEOID_CONTROL_VERSION === (string) get_transient( 'animeoid_relay_sync_attempt' ) ) { return; }
		set_transient( 'animeoid_relay_sync_attempt', ANIMEOID_CONTROL_VERSION, 300 );
		$this->refresh_registration_if_needed();
	}

	/** Explicit repair preserves site identity, workspace and credentials. */
	public function refresh_connection_metadata(): bool {
		if ( ! current_user_can( 'manage_options' ) ) { return false; }
		return $this->refresh_registration_if_needed( true );
	}

	private function refresh_registration_if_needed( bool $force = false ): bool {
		if ( ! $this->is_connected() ) { return false; }
		if ( ! $force && (string) get_option( self::SYNC_VERSION_OPTION, '' ) === ANIMEOID_CONTROL_VERSION ) { return true; }
		$secret = $this->secret(); if ( ! $secret ) { return false; }
		$body = $this->registration_payload( $this->site_id(), $secret );
		if ( empty( $body['bootstrap']['catalog_complete'] ) ) { $this->set_worker_error( 'Local tool discovery is incomplete; connection metadata was not replaced.' ); return false; }
		$response = wp_remote_post( $this->relay_base() . '/sites/register', array( 'timeout'=>25, 'redirection'=>0, 'headers'=>array('Content-Type'=>'application/json','Accept'=>'application/json'), 'body'=>wp_json_encode($body), 'user-agent'=>'Animeoid-Control/' . ANIMEOID_CONTROL_VERSION ) );
		if ( is_wp_error( $response ) ) { $this->set_worker_error( 'metadata sync failed: ' . $response->get_error_message() ); return false; }
		$status = wp_remote_retrieve_response_code( $response ); $data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $status >= 200 && $status < 300 && is_array( $data ) && ! empty( $data['mcp_url'] ) ) {
			if ( ! $this->valid_https_url( (string) $data['mcp_url'] ) ) { $this->set_worker_error( 'metadata sync returned an invalid connection address' ); return false; }
			update_option( self::MCP_URL_OPTION, esc_url_raw( $data['mcp_url'] ), false );
			$this->audit->record( 'relay_metadata_synced', 'connection', 0, 'success', 'Relay bootstrap metadata was refreshed.', array( 'site_id'=>$this->site_id(), 'tool_count'=>count((array)($body['bootstrap']['tools']??array())) ) );
			if ( $this->workspace_id() && ! $this->register_workspace( $this->workspace_key(), true ) ) {
				$this->set_worker_error( 'Workspace metadata refresh failed. Retry Refresh connection details in Connect AI.' );
				delete_option( self::SYNC_VERSION_OPTION );
				return false;
			}
			update_option( self::SYNC_VERSION_OPTION, ANIMEOID_CONTROL_VERSION, false ); delete_option( self::WORKER_ERROR_OPTION );
			return true;
		} else { $detail=is_array($data)?(string)($data['error_description']??$data['error']??''):''; $this->set_worker_error( 'metadata sync rejected' . ( $detail ? ': '.$detail : '' ) ); return false; }
	}

	private function register_workspace( string $workspace_link_key = '', bool $quiet = false ): bool {
		if ( ! $this->is_connected() ) {
			if ( ! $quiet ) { $this->notice='Connect this website to the Animeoid Relay first.'; $this->notice_type='error'; }
			return false;
		}
		$workspace_link_key = trim( $workspace_link_key );
		if ( '' !== $workspace_link_key && ! preg_match( '/^[A-Za-z0-9_-]{32,128}$/', $workspace_link_key ) ) {
			if ( ! $quiet ) { $this->notice='The Animeoid Connection Key format is invalid.'; $this->notice_type='error'; }
			return false;
		}
		$body = array( 'site_id' => $this->site_id(), 'workspace_id'=>$this->workspace_id() );
		if ( '' !== $workspace_link_key ) { $body['workspace_link_key'] = $workspace_link_key; }
		$response = $this->gateway_signed_post( '/workspaces/register-site', wp_json_encode( $body ), 25 );
		if ( is_wp_error( $response ) ) {
			$this->audit->record( 'multisite_workspace_register', 'connection', 0, 'error', 'Multi-site workspace registration failed.', array( 'site_id'=>$this->site_id(), 'reason'=>$response->get_error_message() ) );
			if ( ! $quiet ) { $this->notice='Multi-website registration failed: ' . $response->get_error_message(); $this->notice_type='error'; }
			return false;
		}
		$status = wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $status < 200 || $status >= 300 || ! is_array( $data ) || empty( $data['workspace_id'] ) || empty( $data['universal_mcp_url'] ) ) {
			$detail = is_array($data) ? (string)($data['error_description'] ?? $data['error'] ?? '') : '';
			$this->audit->record( 'multisite_workspace_register', 'connection', 0, 'error', 'Multi-site workspace registration was rejected.', array( 'site_id'=>$this->site_id(), 'status'=>$status, 'detail'=>$detail ) );
			if ( ! $quiet ) { $this->notice='Multi-website registration was rejected' . ( $detail ? ': ' . $detail : '.' ); $this->notice_type='error'; }
			return false;
		}
		$workspace_id = strtolower( sanitize_text_field( (string) $data['workspace_id'] ) );
		$mcp_url = esc_url_raw( (string) $data['universal_mcp_url'] );
		if ( ! preg_match( '/^[a-f0-9]{32}$/', $workspace_id ) || ! $this->valid_https_url( $mcp_url ) ) {
			if ( ! $quiet ) { $this->notice='The gateway returned invalid multi-site workspace metadata.'; $this->notice_type='error'; }
			return false;
		}
		$key_to_store = trim( (string) ( $data['workspace_link_key'] ?? $workspace_link_key ) );
		if ( '' !== $key_to_store && ! preg_match( '/^[A-Za-z0-9_-]{32,128}$/', $key_to_store ) ) {
			if ( ! $quiet ) { $this->notice='The gateway did not return a valid Animeoid Connection Key.'; $this->notice_type='error'; }
			return false;
		}
		$protected_key = $key_to_store !== '' ? $this->encrypt_secret( $key_to_store ) : ''; 
		if ( $key_to_store !== '' && '' === $protected_key ) {
			if ( ! $quiet ) { $this->notice='This host could not protect the Animeoid Connection Key.'; $this->notice_type='error'; }
			return false;
		}
		update_option( self::WORKSPACE_ID_OPTION, $workspace_id, false );
		if($protected_key!=='')update_option( self::WORKSPACE_KEY_OPTION, $protected_key, false );
		update_option( self::WORKSPACE_MCP_OPTION, $mcp_url, false );
		$this->audit->record( 'multisite_workspace_register', 'connection', 0, 'success', 'This site joined an Animeoid multi-site workspace.', array( 'site_id'=>$this->site_id(), 'workspace_id'=>$workspace_id, 'site_count'=>absint($data['site_count']??0) ) );
		if ( ! $quiet ) { $this->notice='Multi-website connection enabled. Use the Universal MCP URL for ChatGPT, Claude, or another supported MCP client.'; $this->notice_type='success'; }
		return true;
	}

	private function gateway_signed_post( string $path, string $body, int $timeout = 20 ) {
		return $this->signed_post_to_base( $this->gateway_base(), $path, $body, $timeout );
	}

	private function signed_post( string $path, string $body, int $timeout = 20 ) {
		return $this->signed_post_to_base( $this->relay_base(), $path, $body, $timeout );
	}

	private function signed_post_to_base( string $base, string $path, string $body, int $timeout = 20 ) {
		$secret = $this->secret(); if ( ! $secret ) return new WP_Error('relay_secret_missing','Relay secret missing.');
		$timestamp = time(); $nonce = bin2hex( random_bytes( 16 ) ); $scope=''; $client='site-control';
		$canonical = $timestamp . "\n" . $nonce . "\n" . $scope . "\n" . $client . "\n" . hash('sha256',$body);
		$signature = hash_hmac('sha256',$canonical,$secret);
		return wp_remote_post( untrailingslashit( $base ) . $path, array('timeout'=>$timeout,'redirection'=>0,'sslverify'=>true,'headers'=>array('Content-Type'=>'application/json','Accept'=>'application/json','X-Animeoid-Site-ID'=>$this->site_id(),'X-Animeoid-Timestamp'=>(string)$timestamp,'X-Animeoid-Nonce'=>$nonce,'X-Animeoid-Relay-Scope'=>$scope,'X-Animeoid-Relay-Client'=>$client,'X-Animeoid-Signature'=>$signature),'body'=>$body,'user-agent'=>'Animeoid-Control/' . ANIMEOID_CONTROL_VERSION ) );
	}

	private function error_status( WP_Error $error, int $default ): int {
		$data = $error->get_error_data();
		return is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : $default;
	}
	private function is_connected(): bool { return (bool) ( $this->site_id() && $this->secret() && get_option( self::MCP_URL_OPTION, '' ) ); }
	private function site_id(): string { $id=strtolower((string)get_option(self::SITE_ID_OPTION,'')); return preg_match('/^[a-f0-9]{32}$/',$id)?$id:''; }
	private function relay_base(): string { $base=(string)get_option(self::BASE_OPTION,self::DEFAULT_BASE); return untrailingslashit((string)apply_filters('animeoid_control_relay_base_url',$base)); }
	private function gateway_base(): string {
		$relay = $this->relay_base();
		if ( str_ends_with( $relay, '/animeoid-relay/v1' ) ) { return substr( $relay, 0, -strlen('/animeoid-relay/v1') ) . '/animeoid-gateway/v1'; }
		$scheme = (string) wp_parse_url( $relay, PHP_URL_SCHEME ); $host = (string) wp_parse_url( $relay, PHP_URL_HOST ); $port = wp_parse_url( $relay, PHP_URL_PORT );
		if ( $scheme && $host ) { return $scheme . '://' . $host . ( $port ? ':' . absint( $port ) : '' ) . '/wp-json/animeoid-gateway/v1'; }
		return untrailingslashit( rest_url( 'animeoid-gateway/v1' ) );
	}
	private function workspace_id(): string { $id=strtolower((string)get_option(self::WORKSPACE_ID_OPTION,'')); return preg_match('/^[a-f0-9]{32}$/',$id)?$id:''; }
	private function workspace_key(): string { $enc=(string)get_option(self::WORKSPACE_KEY_OPTION,''); $key=$enc?$this->decrypt_secret($enc):''; return preg_match('/^[A-Za-z0-9_-]{32,128}$/',$key)?$key:''; }
	private function workspace_ready(): bool { return (bool) ( $this->workspace_id() && $this->valid_https_url( (string)get_option(self::WORKSPACE_MCP_OPTION,'') ) ); }
	private function secret(): string { $enc=(string)get_option(self::SECRET_OPTION,''); return $enc ? $this->decrypt_secret($enc) : ''; }
	private function valid_https_url( string $url ): bool { return 'https' === strtolower((string)wp_parse_url($url,PHP_URL_SCHEME)) && (bool)wp_parse_url($url,PHP_URL_HOST); }
	private function crypto_key(): string { return hash('sha256', wp_salt('auth') . '|animeoid-relay-client', true); }
	private function encrypt_secret( string $secret ): string {
		if ( ! function_exists('openssl_encrypt') ) { return ''; }
		$iv=random_bytes(12); $tag=''; $cipher=openssl_encrypt($secret,'aes-256-gcm',$this->crypto_key(),OPENSSL_RAW_DATA,$iv,$tag,'animeoid-relay');
		return 'gcm:' . base64_encode($iv.$tag.$cipher);
	}
	private function decrypt_secret( string $value ): string {
		if ( ! str_starts_with($value,'gcm:') || ! function_exists('openssl_decrypt') ) return '';
		$raw=base64_decode(substr($value,4),true); if(false===$raw||strlen($raw)<29)return''; $iv=substr($raw,0,12);$tag=substr($raw,12,16);$cipher=substr($raw,28);
		$out=openssl_decrypt($cipher,'aes-256-gcm',$this->crypto_key(),OPENSSL_RAW_DATA,$iv,$tag,'animeoid-relay'); return is_string($out)?$out:'';
	}
}
