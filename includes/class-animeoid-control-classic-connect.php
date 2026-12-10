<?php
if(!defined('ABSPATH'))exit;
/** Restored administrator-session / one-time-code consent, without forced dashboard login. */
final class Animeoid_Control_Classic_Connect{
 public static function owner(array $input){
  $code=sanitize_text_field((string)($input['approval_code']??''));
  if($code!==''){
   $key='animeoid_classic_attempt_'.substr(hash('sha256',Animeoid_Control_Request::ip().'|'.gmdate('YmdHi')),0,24);$n=(int)get_transient($key);if($n>=10)return new WP_Error('too_many_attempts','Too many incorrect approval-code attempts. Generate a fresh code and try again in a few minutes.',['status'=>429]);set_transient($key,$n+1,600);
   $owner=(new Animeoid_Control_Auth())->consume_pairing_code($code);return $owner?:new WP_Error('invalid_approval_code','The one-time approval code is invalid or expired. Generate a fresh 10-minute code in WordPress → Animeoid AI.',['status'=>403]);
  }
  if(!current_user_can('manage_options'))return new WP_Error('approval_code_required','Generate a one-time approval code in WordPress → Animeoid AI and enter it here.',['status'=>403]);
  if(!wp_verify_nonce(sanitize_text_field(wp_unslash((string)($input['_animeoid_oauth_nonce']??''))),'animeoid_control_oauth_authorize'))return new WP_Error('invalid_nonce','Reload this approval page, or use a fresh one-time approval code.',['status'=>403]);
  return get_current_user_id();
 }
 /**
  * The approval screen. 1.8.1: the one-time code field is visible (it was inside a display:none wrapper, so
  * browsers refused to submit the form), errors are shown on the same screen, and one click/tap submits once.
  */
 public static function page(array $client,array $params,string $action,string $error=''):void{
  $admin=current_user_can('manage_options');$fields='';foreach($params as$k=>$v)$fields.='<input type="hidden" name="'.esc_attr($k).'" value="'.esc_attr((string)$v).'">';
  $code='';
  if($admin)$fields.=wp_nonce_field('animeoid_control_oauth_authorize','_animeoid_oauth_nonce',false,false);
  else $code='<div class="animeoid-code-box"><label class="animeoid-code-label" for="animeoid-approval-code">One-time approval code</label><input class="animeoid-code-input" id="animeoid-approval-code" name="approval_code" type="text" inputmode="text" autocomplete="one-time-code" autocapitalize="characters" spellcheck="false" enterkeyhint="go" placeholder="XXXX-XXXX-XXXX-XXXX-XXXX-XXXX" required><p class="animeoid-code-help">On a computer or phone where you are signed in to WordPress, open <strong>Animeoid AI</strong>, choose <strong>Generate one-time approval code</strong>, and type the code here. It works once and lasts 10 minutes.</p></div>';
  $err=''!==$error?'<p class="animeoid-form-error" role="alert">'.esc_html($error).'</p>':'';
  $html=Animeoid_Control_Connection_UI::render(3,['app'=>$client['client_name'],'redirect_domain'=>wp_parse_url($params['redirect_uri'],PHP_URL_HOST),'action_url'=>$action,'hidden_fields'=>$fields,'code_field'=>$code,'error_html'=>$err,'logout_url'=>wp_logout_url()]);
  if(!$admin)$html=preg_replace('~<p class="animeoid-s55">.*?</p>~s','<p class="animeoid-s55">You are not signed in to WordPress in this browser, so approve with a one-time code from your WordPress administrator screen.</p>',$html);
  $html=str_replace('No code needed.',$admin?'No code needed.':'Use your administrator session or a one-time approval code.',$html);$html=str_replace('name="decision" value="deny"','name="decision" value="deny" formnovalidate',$html);
  Animeoid_Control_Connection_UI::no_cache();status_header(''!==$error?400:200);header('Content-Type: text/html; charset=utf-8');header('X-Frame-Options: DENY');header("Content-Security-Policy: frame-ancestors 'none'; form-action 'self'; base-uri 'none'");header('Referrer-Policy: no-referrer');Animeoid_Control_Connection_UI::page_open('Approve Animeoid connection');echo wp_kses($html,Animeoid_Control_Connection_UI::allowed_html());Animeoid_Control_Connection_UI::print_approve_guard();Animeoid_Control_Connection_UI::page_close();exit;// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static inline script built from constants.
 }
 public static function setup(Animeoid_Control_Auth $auth,Animeoid_Control_Audit_Log $audit):string{
  if(!current_user_can('manage_options'))return '';$code='';$error='';
  if(Animeoid_Control_Request::method()==='POST'&&isset($_POST['animeoid_generate_classic_code'])){
   if(!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['animeoid_classic_nonce']??'')),'animeoid_generate_classic_code'))$error='Reload this page before generating a code.';
   else{$code=$auth->generate_pairing_code(get_current_user_id());$audit->record('oauth_pairing_code_generated','connection',0,'success','Administrator generated a one-time connection code.');}
  }
  $out='<section class="animeoid-ui animeoid-classic-setup"><h2>One-time connection code</h2><p>Use this when your AI browser asks for a code. It lasts 10 minutes and can be used once. For Universal Control, generate it on the website hosting your workspace, rather than on a member website.</p><form method="post">'.wp_nonce_field('animeoid_generate_classic_code','animeoid_classic_nonce',false,false).'<button class="animeoid-code-button" name="animeoid_generate_classic_code" value="1">Generate one-time approval code</button></form>';
  if($code!=='')$out.='<p><label for="animeoid-generated-code">Copy this code into the AI connection approval page</label><input class="animeoid-code-input" id="animeoid-generated-code" readonly value="'.esc_attr($code).'"></p><p>Expires '.esc_html(gmdate('H:i:s',$auth->pairing_code_expires_at())).' UTC. Generating another code replaces this one.</p>';
  if($error!=='')$out.='<p role="alert">'.esc_html($error).'</p>';return $out.'</section>';
 }
}
