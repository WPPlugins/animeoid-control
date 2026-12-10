<?php
if ( ! defined('ABSPATH') ) { exit; }
/** New surface only; legacy controller and security behavior is left intact. */
final class Animeoid_Control_Extension {
 public const TOOLS=array('get_extension_status','get_rendered_html','list_pending_approvals','create_term','update_term','delete_term',);
 public static function register(): void {
  add_action('admin_menu',static function() { add_management_page('Animeoid Advanced Operations','Animeoid Advanced','manage_options','animeoid-control-advanced',array(__CLASS__,'settings')); });
  add_action('admin_post_animeoid_extension_settings',array(__CLASS__,'save_settings'));
 }
 public static function dispatch(string $name,array $args) {
  if(!current_user_can('manage_options')) { return Animeoid_Control_Extension_Safety::error('Administrator required.',403); }
  try {
   switch($name) {
    case 'get_extension_status': return array('version'=>ANIMEOID_CONTROL_VERSION,'release_status'=>'stable','remote_administration'=>'Not included: Animeoid Control cannot install, update, activate, deactivate or delete plugins or themes, update WordPress, manage users, change security settings, write to the database or run code.','code_tools'=>'Not included: this plugin never writes or runs code.','setting_changes'=>'Core display settings only (title, tagline, time and date formats, reading settings).','approvals'=>'Risky actions wait for the owner, on the chat approval card or in WordPress (Tools → Animeoid Security).','outside_services'=>Animeoid_Control_Consent::granted()?'allowed by the owner':'off until the owner opts in','health_limitations'=>'Unauthenticated HTTP probes can hit cache/login redirects; they do not prove an authenticated admin page is healthy.');
    case 'get_rendered_html': return Animeoid_Control_Extension_Read::html($args);

    case 'list_pending_approvals': return Animeoid_Control_Extension_Safety::approvals($args);

    case 'create_term':case 'update_term':case 'delete_term': return Animeoid_Control_Extension_Management::term($name,$args);

   }
  }catch(Throwable $e) { Animeoid_Control_Extension_Safety::audit($name,array('error_class'=>get_class($e)),'refused');return Animeoid_Control_Extension_Safety::error(Animeoid_Control_Audit_Log::redact_text($e->getMessage())); }
  return Animeoid_Control_Extension_Safety::error('Unknown extension tool.',404);
 }
 /** Cloudflare purge. $urls null = purge everything (only the owner's clear cache tool); a list = purge just those URLs. */
 public static function extra_cache( ?array $urls = null ): array {
  $out=array('cleared'=>array(),'failed'=>array());
  if(null!==$urls){$urls=array_values(array_unique(array_filter(array_map('esc_url_raw',array_map('strval',$urls)),static fn($u)=>1===preg_match('#^https?://[^/\s]+#i',$u))));if(!$urls)return $out;}
  $token_record=get_option('animeoid_ext_cloudflare_credentials');$zone=get_option('animeoid_ext_cloudflare_zone','');
  if($token_record&&preg_match('/^[a-f0-9]{32}$/D',$zone)) {
   try { $secret=Animeoid_Control_Extension_Safety::load($token_record);$bodies=null===$urls?array('{"purge_everything":true}'):array_map(static fn($chunk)=>(string)wp_json_encode(array('files'=>$chunk)),array_chunk($urls,30));$ok=true;
    foreach($bodies as $body){$response=wp_remote_post('https://api.cloudflare.com/client/v4/zones/'.$zone.'/purge_cache',array('timeout'=>15,'redirection'=>0,'limit_response_size'=>65536,'headers'=>array('Authorization'=>'Bearer '.$secret['token'],'Content-Type'=>'application/json'),'body'=>$body));
    $data=is_wp_error($response)?array():json_decode(wp_remote_retrieve_body($response),true);if(is_wp_error($response)||wp_remote_retrieve_response_code($response)!==200||($data['success']??false)!==true) { $ok=false; }}
    if($ok) { $out['cleared'][]='cloudflare'; }else { $out['failed'][]='cloudflare'; }
   }catch(Throwable $e) { $out['failed'][]='cloudflare'; }
  }return $out;
 }
 public static function settings(): void {
  if(!current_user_can('manage_options')) { return; }
  echo '<div class="wrap"><h1>Animeoid Advanced Operations</h1><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
  wp_nonce_field('animeoid_extension_settings');echo '<input type="hidden" name="action" value="animeoid_extension_settings">';echo '<p>'.esc_html__('Optional: let "clear cache" also purge your Cloudflare cache. The token is stored encrypted and is only sent to api.cloudflare.com.','animeoid-control').'</p><p><label>Cloudflare zone ID <input name="zone" value="'.esc_attr(get_option('animeoid_ext_cloudflare_zone','')).'"></label></p><p><label>Cloudflare API token (blank keeps current token) <input type="password" autocomplete="new-password" name="cloudflare_token" value=""></label></p><p><label><input type="checkbox" name="clear_cloudflare" value="1"> Remove Cloudflare credentials</label></p>';
  submit_button('Save owner settings');echo '</form></div>';
 }
 private static function remove_credential(string $id): void {
  if(!preg_match('/^[a-f0-9]{32}$/D',$id)) { return; }$record=get_option('animeoid_ext_recovery_'.$id);
  if(is_array($record)&&($record['kind']??'')==='cloudflare_credential') { delete_option('animeoid_ext_recovery_'.$id); }
 }
 public static function save_settings(): void {
  if(!current_user_can('manage_options')) { wp_die('Forbidden'); }check_admin_referer('animeoid_extension_settings');

  $zone=trim(sanitize_text_field(wp_unslash($_POST['zone']??'')));if($zone!==''&&!preg_match('/^[a-f0-9]{32}$/D',$zone)) { wp_die('Invalid Cloudflare zone.'); }
  $token=trim(sanitize_text_field(wp_unslash($_POST['cloudflare_token']??'')));if($token!==''&&!preg_match('/^[A-Za-z0-9_-]{20,256}$/D',$token)) { wp_die('Invalid token format.'); }
  $previous_credential=(string)get_option('animeoid_ext_cloudflare_credentials','');
  try { if(!empty($_POST['clear_cloudflare'])) { delete_option('animeoid_ext_cloudflare_credentials');delete_option('animeoid_ext_cloudflare_zone'); }
   elseif($token!=='') { Animeoid_Control_Consent::grant('cloudflare_configured');$id=Animeoid_Control_Extension_Safety::save('cloudflare_credential',array('token'=>$token));update_option('animeoid_ext_cloudflare_credentials',$id,false);update_option('animeoid_ext_cloudflare_zone',$zone,false); }
   else { update_option('animeoid_ext_cloudflare_zone',$zone,false); }
   $active_credential=(string)get_option('animeoid_ext_cloudflare_credentials','');if($previous_credential!==$active_credential) { self::remove_credential($previous_credential); }
   Animeoid_Control_Extension_Safety::audit('extension_settings',array('owner'=>get_current_user_id()));
  }catch(Throwable $e) { wp_die('Settings could not be saved safely.'); }
  wp_safe_redirect(admin_url('tools.php?page=animeoid-control-advanced&saved=1'));exit;
 }
}
