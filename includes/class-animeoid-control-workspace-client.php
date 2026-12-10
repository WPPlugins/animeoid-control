<?php
if(!defined('ABSPATH'))exit;
/** Owner-approved, target-bound workspace joining; no copied connection secrets. */
final class Animeoid_Control_Workspace_Client{
 private Animeoid_Control_Relay_Client $relay;
 public function __construct(Animeoid_Control_Relay_Client $relay){$this->relay=$relay;add_action('rest_api_init',[$this,'routes']);add_action('parse_request',[$this,'browser_request'],0);}
 public function routes():void{
  register_rest_route('animeoid-control/v1','/workspace/approve',['methods'=>['GET','POST'],'callback'=>[$this,'approve'],'permission_callback'=>'__return_true']);
 }
 public function browser_request($wp):void{
  foreach(['workspace/approve'=>'approve']as$route=>$callback){
   if(!Animeoid_Control_Connection_UI::matches_browser_route('animeoid-control/v1',$route))continue;
   $r=new WP_REST_Request(Animeoid_Control_Request::method());$r->set_query_params(self::fields($_GET));$r->set_body_params(self::fields($_POST)); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.NonceVerification.Recommended -- only the four known fields are copied, each sanitized; approve() verifies the nonce.
   $result=$this->$callback($r);if(is_wp_error($result))Animeoid_Control_Connection_UI::error($result);exit;
  }
 }
 /** The only fields the join page uses, each sanitized: ticket, hub URL, decision and the form nonce. */
 private static function fields(array $source):array{
  $out=[];
  if(isset($source['ticket']))$out['ticket']=preg_replace('/[^A-Za-z0-9_-]/','',sanitize_text_field(wp_unslash((string)$source['ticket'])));
  if(isset($source['hub']))$out['hub']=esc_url_raw(wp_unslash((string)$source['hub']));
  if(isset($source['decision']))$out['decision']=sanitize_key(wp_unslash((string)$source['decision']));
  if(isset($source['_animeoid_oauth_nonce']))$out['_animeoid_oauth_nonce']=sanitize_text_field(wp_unslash((string)$source['_animeoid_oauth_nonce']));
  return $out;
 }
 public function approve(WP_REST_Request $r){
  Animeoid_Control_Connection_UI::no_cache();$ticket=(string)$r->get_param('ticket');$hub=untrailingslashit(esc_url_raw((string)$r->get_param('hub')));
  // Only the configured owner-pinned hub may issue joins. It cannot be changed by the link.
  if(!hash_equals(untrailingslashit($this->relay->workspace_hub()),$hub)||!preg_match('/^[A-Za-z0-9_-]{43}$/',$ticket))return new WP_Error('invalid_invitation','This invitation is not from your configured Animeoid workspace host.',['status'=>400]);
  $return=add_query_arg(['ticket'=>$ticket,'hub'=>$hub],rest_url('animeoid-control/v1/workspace/approve'));
  if(!is_user_logged_in()){wp_safe_redirect(wp_login_url($return));exit;}
  if(!current_user_can('manage_options'))return new WP_Error('forbidden','Sign in as a website administrator.',['status'=>403]);
  // The administrator opened this approval link themselves; reading the invitation is part of that action.
  $response=Animeoid_Control_Consent::during('workspace_invitation',static fn()=>wp_safe_remote_get($hub.'/join/inspect?'.http_build_query(['ticket'=>$ticket,'site_url'=>home_url('/')]),['timeout'=>15,'redirection'=>0,'sslverify'=>true]));
  if(is_wp_error($response))return $response;$info=json_decode(wp_remote_retrieve_body($response),true);if(wp_remote_retrieve_response_code($response)!==200||!is_array($info)||($info['target_url']??'')!==untrailingslashit(home_url('/')))return new WP_Error('expired','This link expired. Ask your AI for a new website approval link.',['status'=>400]);
  if($r->get_method()==='POST'){
   if(!wp_verify_nonce(sanitize_text_field((string)$r->get_param('_animeoid_oauth_nonce')),'animeoid_workspace_join'))return new WP_Error('invalid_nonce','Reload the approval page.',['status'=>403]);
   if($r->get_param('decision')!=='approve'){
    Animeoid_Control_Connection_UI::no_cache();header('Content-Type: text/html; charset=utf-8');Animeoid_Control_Connection_UI::page_open('Connection declined');echo '<main class="animeoid-error-page"><h1>Connection declined</h1><p>Adding the website was declined. Nothing changed.</p></main>';Animeoid_Control_Connection_UI::page_close();exit;
   }
   Animeoid_Control_Consent::grant('workspace_joined');
   $result=$this->relay->accept_workspace_invitation($hub,$ticket,$info);
   if(is_wp_error($result))return $result;
   // 2.0.0: back to the Animeoid account, where the owner chooses ChatGPT or Claude and copies the AI address.
   $account=$this->relay->hub_portal_url();Animeoid_Control_Connection_UI::no_cache();header('Content-Type: text/html; charset=utf-8');Animeoid_Control_Connection_UI::page_open('Website connected');echo '<main class="animeoid-error-page"><h1>'.esc_html__('Website connected','animeoid-control').'</h1><p>'.esc_html__('This website is now in your Animeoid account. Next, choose your AI app in your account and connect it.','animeoid-control').'</p><p><a class="animeoid-return-link" href="'.esc_url(add_query_arg('view','apps',$account)).'">'.esc_html__('Continue in your Animeoid account','animeoid-control').'</a></p></main>';Animeoid_Control_Connection_UI::page_close();exit;
  }
  Animeoid_Control_Connection_UI::document(5,['workspace'=>$info['workspace_name'],'site_count'=>$info['site_count'],'action_url'=>$return,'hidden_fields'=>Animeoid_Control_Connection_UI::fields(['ticket'=>$ticket,'hub'=>$hub],'animeoid_workspace_join')]);
 }
}
