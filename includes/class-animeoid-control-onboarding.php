<?php
if(!defined('ABSPATH'))exit;
final class Animeoid_Control_Onboarding{
 private Animeoid_Control_Auth $auth;private Animeoid_Control_Audit_Log $audit;private Animeoid_Control_Relay_Client $relay;
 public function __construct(Animeoid_Control_Auth $a,Animeoid_Control_Audit_Log $l,Animeoid_Control_Relay_Client $r){$this->auth=$a;$this->audit=$l;$this->relay=$r;add_action('admin_menu',[$this,'add_page']);add_action('admin_init',[$this,'maybe_redirect_to_guide']);}
 public static function activate():void{if(!get_option('animeoid_control_onboarding_seen'))update_option('animeoid_control_onboarding_pending','5',false);}
 public function add_page():void{add_menu_page('Animeoid AI','Animeoid AI','manage_options','animeoid-ai',[$this,'render'],'dashicons-format-chat',59);add_management_page('Animeoid AI','Animeoid Connect AI','manage_options','animeoid-connect-ai',[$this,'render']);}
 public function maybe_redirect_to_guide():void{if(!current_user_can('manage_options')||wp_doing_ajax()||defined('REST_REQUEST')||Animeoid_Control_Request::method()!=='GET')return;if(get_option('animeoid_control_onboarding_pending')==='5'&&!in_array(sanitize_key(wp_unslash($_GET['page']??'')),['animeoid-ai','animeoid-connect-ai'],true)){wp_safe_redirect(admin_url('admin.php?page=animeoid-ai'));exit;}} // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only decides which admin screen to show.

 /**
  * 2.0.0: AI apps connect through the owner's Animeoid account. This page sends the administrator to their account
  * with this website's address; the account then asks this website for approval (WordPress → workspace approval).
  * Nothing is sent to Animeoid before the administrator clicks Connect.
  */
 public function render():void{
  if(!current_user_can('manage_options'))return;
  update_option('animeoid_control_onboarding_seen','5',false);delete_option('animeoid_control_onboarding_pending');
  $notice='';$type='success';
  if(Animeoid_Control_Request::method()==='POST'&&isset($_POST['animeoid_leave'])){check_admin_referer('animeoid_leave','animeoid_nonce');$r=$this->relay->leave_workspace();if(is_wp_error($r)){$notice=$r->get_error_message();$type='error';}else{$notice='This website was disconnected from Animeoid. No AI app can reach it through the Animeoid service any more. You can connect it again at any time.';}}
  $account=$this->relay->hub_portal_url();$connected=$this->relay->is_account_connected();$s=$this->relay->connection_snapshot();
  echo '<div class="wrap"><h1>'.esc_html__('Animeoid AI','animeoid-control').'</h1>';
  if(isset($_GET['legacy_removed'])||get_option('animeoid_control_direct_removed_notice')){delete_option('animeoid_control_direct_removed_notice');echo '<div class="notice notice-info inline"><p>'.esc_html__('Animeoid Control 2.0 connects AI apps only through your Animeoid account. Direct connections to this website were switched off and their access was removed. Connect again below.','animeoid-control').'</p></div>';} // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
  if($notice)echo '<div class="notice notice-'.esc_attr($type).' inline"><p>'.esc_html($notice).'</p></div>';
  if($connected){
   echo '<h2>'.esc_html__('Connected to your Animeoid account','animeoid-control').'</h2><p>'.esc_html__('ChatGPT, Claude and other AI apps reach this website through your Animeoid account. Changes that need your approval still wait for you here in WordPress.','animeoid-control').'</p>';
   echo '<p><a class="button button-primary" target="_blank" rel="noopener" href="'.esc_url(add_query_arg('view','apps',$account)).'">'.esc_html__('Open your Animeoid account','animeoid-control').'</a></p>';
   if($s['hosting_notice'])echo '<div class="notice notice-warning inline"><p>'.esc_html($s['hosting_notice']).' <a href="'.esc_url(admin_url('tools.php?page=animeoid-relay')).'">'.esc_html__('Connection details','animeoid-control').'</a></p></div>';
   echo '<h3>'.esc_html__('Disconnect this website','animeoid-control').'</h3><p>'.esc_html__('Removes this website from your Animeoid account at once. AI apps lose access to it; your content and settings stay as they are.','animeoid-control').'</p>';
   echo '<form method="post" onsubmit="return confirm(\'Disconnect this website from Animeoid?\');">';wp_nonce_field('animeoid_leave','animeoid_nonce');echo '<input type="hidden" name="animeoid_leave" value="1"><button class="button">'.esc_html__('Disconnect this website','animeoid-control').'</button></form>';
  }else{
   $connect=add_query_arg('add_site',rawurlencode(untrailingslashit(home_url('/'))),$account);
   echo '<h2>'.esc_html__('Connect this website to your Animeoid account','animeoid-control').'</h2><ol>';
   echo '<li>'.esc_html__('Click the button. You sign in to your Animeoid account, or create a free one.','animeoid-control').'</li>';
   echo '<li>'.esc_html__('Your account asks this website for approval. Sign in here as an administrator and click Approve.','animeoid-control').'</li>';
   echo '<li>'.esc_html__('In your account, choose ChatGPT or Claude, copy your AI address into it, click Connect and allow access.','animeoid-control').'</li></ol>';
   echo '<p><a class="button button-primary button-hero" href="'.esc_url($connect).'">'.esc_html__('Connect with your Animeoid account','animeoid-control').'</a></p>';
   echo '<p class="description">'.esc_html__('Nothing is sent to Animeoid until you approve the connection. Then this website\'s address, name, plugin version and tool list are shared with the Animeoid service to set it up.','animeoid-control').'</p>';
  }
  echo wp_kses(Animeoid_Control_Consent::panel(),Animeoid_Control_Connection_UI::allowed_html());
  echo '</div>';
 }
}
