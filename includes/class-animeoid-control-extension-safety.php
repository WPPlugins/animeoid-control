<?php
if ( ! defined('ABSPATH') ) { exit; }
/** Recovery material is encrypted before entering WordPress options. No public backup files. */
final class Animeoid_Control_Extension_Safety {
 public static function error(string $message, int $status=400): WP_Error { return new WP_Error('animeoid_extension_refused',$message,array('status'=>$status)); }
 public static function check($result) { if(is_wp_error($result)) { throw new RuntimeException($result->get_error_message()); } return $result; } // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are returned as JSON tool errors or escaped where shown in HTML.
 public static function save(string $kind, array $data): string {
  if(!function_exists('sodium_crypto_secretbox')) { throw new RuntimeException('Sodium encryption is required for recovery backups.'); }
  $plain=serialize($data); if(strlen($plain)>8388608) { throw new RuntimeException('Recovery state exceeds 8 MiB; operation refused.'); }
  $id=bin2hex(random_bytes(16));$nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);$key=hash('sha256',wp_salt('auth').'animeoid-extension-v160',true);
  $record=array('kind'=>$kind,'time'=>time(),'actor'=>get_current_user_id(),'cipher'=>base64_encode($nonce.sodium_crypto_secretbox($plain,$nonce,$key)));
  if(!add_option('animeoid_ext_recovery_'.$id,$record,'',false)) { throw new RuntimeException('Recovery snapshot could not be saved.'); }
  return $id;
 }
 public static function load(string $id): array {
  if(!preg_match('/^[a-f0-9]{32}$/D',$id)) { throw new RuntimeException('Invalid recovery ID.'); }$record=get_option('animeoid_ext_recovery_'.$id);
  if(!is_array($record)) { throw new RuntimeException('Recovery snapshot missing.'); }$raw=base64_decode($record['cipher'],true);if(!$raw) { throw new RuntimeException('Recovery snapshot invalid.'); }
  $plain=sodium_crypto_secretbox_open(substr($raw,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),substr($raw,0,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),hash('sha256',wp_salt('auth').'animeoid-extension-v160',true));
  if($plain===false) { throw new RuntimeException('Recovery authentication failed.'); }$data=unserialize($plain,array('allowed_classes'=>false)); if(!is_array($data)) { throw new RuntimeException('Invalid recovery payload.'); }return $data;
 }

 /** Releasable cross-worker mutex; unlike single-use operation keys, this is not a replay receipt. */
 public static function locked(string $resource, callable $callback) {
  global $wpdb;$name='animeoid-ext-'.substr(hash('sha256',DB_NAME.'|'.$wpdb->prefix.'|'.$resource),0,48);
  if('1'!==(string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)',$name))) { throw new RuntimeException('This target is busy. No change was made.'); } // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL named lock that serialises one approved change; there is no WordPress API for it.
  try { return $callback(); } finally { $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$name)); } // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL named lock that serialises one approved change; there is no WordPress API for it.
 }

 public static function audit(string $name,array $data,string $state='success'): void { (new Animeoid_Control_Audit_Log())->record($name,'extension',0,$state,'Animeoid advanced operation.',$data); }
 public static function health(): array {
  $out=array();foreach(array('homepage'=>home_url('/'),'wp_admin'=>admin_url()) as $key=>$url) {
   $response=wp_safe_remote_get($url,array('timeout'=>3,'redirection'=>0,'limit_response_size'=>262144,'cookies'=>array(),'headers'=>array('Cache-Control'=>'no-cache')));
   $status=is_wp_error($response)?0:wp_remote_retrieve_response_code($response);$body=is_wp_error($response)?'':wp_remote_retrieve_body($response);
   $out[$key]=array('status'=>$status,'ok'=>$status>=200&&$status<400&&!preg_match('/Fatal error|Parse error|critical error on this website/i',$body));
  }
  return array('ok'=>$out['homepage']['ok']&&$out['wp_admin']['ok'],'checks'=>$out,'authenticated_admin_verified'=>false,'cache_bypass_guaranteed'=>false);
 }
 public static function approve(string $name,array $args,bool $routine=false) {
  if(empty($args['confirm'])) { return new WP_Error('confirmation_required','Set confirm=true after reviewing the exact action.',array('status'=>400)); }
  if($routine && !empty(Animeoid_Control_Security::trusted_automation_policy()['enabled'])) { self::audit('trusted_automation_used',array('operation'=>$name));return true; }
  $result=Animeoid_Control_Security::require_explicit_approval('extension_'.$name,$args);
  if(is_wp_error($result)) {
   $data=(array)$result->get_error_data();$id=$data['approval_id']??($args['approval_id']??'');
   if(preg_match('/^[a-f0-9]{32}$/D',$id)) {
    $data['approval_url']=admin_url('tools.php?page=animeoid-control-security&review='.$id);
    $pending=($data['approval_state']??'')==='pending';
    if($pending) { $data['next_step']='show_approval_card_then_retry'; $data['approval_card']='get_protected_approval'; }
    $message=$pending&&isset($data['approval_id'])?Animeoid_Control_Security::approval_needed_message((string)$data['approval_id'],(string)$data['approval_url']):($pending?'Owner approval required. Open '.$data['approval_url'].' then retry this exact action.':$result->get_error_message());
    $result=new WP_Error($result->get_error_code(),$message,$data);
   }
  }return $result;
 }
 public static function approvals(array $args): array {
  global $wpdb;$table=$wpdb->prefix.'animeoid_control_oauth';
  $rows=$wpdb->get_results($wpdb->prepare("SELECT record_type, record_key, payload, expires_at FROM %i WHERE record_type IN ('approval','approval_status') ORDER BY id DESC LIMIT %d OFFSET %d",$table,(int)($args['limit']??100),(int)($args['offset']??0)),ARRAY_A);$items=array(); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table (audit log or connection store); WordPress has no API for it, and a cached copy of security records would be unsafe.
  foreach($rows as $row) { $payload=json_decode($row['payload'],true);$id=substr($row['record_key'],strrpos($row['record_key'],':')+1);if(!is_array($payload)) { continue; }
   // Status records lack actor identity; expose only after a matching grant or our own request index.
   if($row['record_type']==='approval') {
    if(($payload['user_id']??0)!==get_current_user_id() || ($payload['client_id']??'')!==Animeoid_Control_Security::$client_id) { continue; }
    $expired=($payload['expires_at']??0)<=time();$items[$id]=array('approval_id'=>$id,'operation'=>$payload['operation'],'state'=>$expired?'expired':(!empty($payload['approved'])?'approved':'pending'),'expires_at'=>$payload['expires_at'],'approval_url'=>admin_url('tools.php?page=animeoid-control-security&review='.$id));
   } elseif(!isset($items[$id])) {
    $index=get_option('animeoid_ext_approval_index_'.$id);if(!is_array($index)||$index['user_id']!==get_current_user_id()||$index['client_id']!==Animeoid_Control_Security::$client_id) { continue; }
    $items[$id]=array('approval_id'=>$id,'operation'=>$payload['operation']??$index['operation'],'state'=>in_array($payload['state']??'',array('pending','approved'),true)&&($payload['expires_at']??0)<=time()?'expired':($payload['state']??'expired'),'approval_url'=>admin_url('tools.php?page=animeoid-control-security&review='.$id));
   }
  }
  if(($args['state']??'all')!=='all') { $items=array_filter($items,static fn($item)=>$item['state']===$args['state']); }
  return array('items'=>array_values($items),'next_offset'=>($args['offset']??0)+count($rows),'has_more'=>count($rows)===($args['limit']??100),'pagination'=>'offset counts raw approval/status records before owner and state filtering','historical_status_scope'=>'Requests made since 1.6.0 are listed with their outcome; current approvals include older tools');
 }
}
