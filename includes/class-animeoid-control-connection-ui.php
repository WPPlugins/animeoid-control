<?php
if(!defined('ABSPATH'))exit;
/** Six views derived from the owner-supplied HTML. No mock data is rendered. */
final class Animeoid_Control_Connection_UI {
 /** Browser consent must execute before REST cookie authentication clears a nonce-less session. */
 public static function matches_browser_route(string $namespace,string $suffix):bool{
  if(!in_array(Animeoid_Control_Request::method(),['GET','POST'],true))return false;
  $route='/'.trim($namespace,'/').'/'.trim($suffix,'/');
  $rest_route=isset($_GET['rest_route'])&&is_string($_GET['rest_route'])?sanitize_text_field(wp_unslash($_GET['rest_route'])):''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only compares the route to decide which screen to show; nothing is changed.
  if(''!==$rest_route&&rtrim($rest_route,'/')===$route)return true;
  $path=rtrim((string)wp_parse_url(Animeoid_Control_Request::uri(''),PHP_URL_PATH),'/');
  $expected=rtrim((string)wp_parse_url(rest_url($route),PHP_URL_PATH),'/');
  // In plain-permalink mode the path alone is insufficient; rest_route must match.
  return !str_contains(rest_url($route),'rest_route=')&&$path===$expected;
 }
 public static function error(WP_Error $error):void{
  $data=$error->get_error_data();$status=is_array($data)?(int)($data['status']??400):400;self::no_cache();status_header($status);header('Content-Type: text/html; charset=utf-8');header('X-Frame-Options: DENY');header("Content-Security-Policy: frame-ancestors 'none'; base-uri 'none'");
  self::page_open('Connection unavailable');echo '<main class="animeoid-error-page"><h1>Connection unavailable</h1><p>'.esc_html($error->get_error_message()).'</p></main>';self::page_close();exit;
 }
 /** Prints the bundled stylesheet for standalone connection pages through WordPress's style API. */
 public static function print_style():void{if(!wp_style_is('animeoid-connection','registered')){wp_register_style('animeoid-connection',plugins_url('assets/connection.css',ANIMEOID_CONTROL_FILE),array(),ANIMEOID_CONTROL_VERSION);}wp_print_styles('animeoid-connection');}
 public static function page_open(string $title):void{echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.esc_html($title).'</title>';self::print_style();echo '</head><body class="animeoid-standalone-body">';}
 public static function page_close():void{echo '</body></html>';}
 
 /** Prevents a double click/tap from sending the approval twice; the server also treats a repeat as the same approval. */
 public static function print_approve_guard():void{if(!wp_script_is('animeoid-connection-approve','registered')){wp_register_script('animeoid-connection-approve',plugins_url('assets/connection-approve.js',ANIMEOID_CONTROL_FILE),array(),ANIMEOID_CONTROL_VERSION,true);}wp_print_scripts('animeoid-connection-approve');}
 /** Tags and attributes used by the bundled connection templates in views/. */
 public static function allowed_html():array{
  $common=['class'=>true,'id'=>true,'role'=>true,'hidden'=>true,'aria-hidden'=>true,'aria-labelledby'=>true,'aria-selected'=>true,'aria-pressed'=>true,'aria-controls'=>true,'aria-live'=>true,'aria-label'=>true,'data-*'=>true];
  $svg=['viewbox'=>true,'width'=>true,'height'=>true,'fill'=>true,'stroke'=>true,'stroke-width'=>true,'stroke-linejoin'=>true,'stroke-linecap'=>true,'xmlns'=>true,'focusable'=>true];
  $tags=[];foreach(['div','span','strong','em','small','code','p','ul','ol','li','h1','h2','h3','main','section','table','thead','tbody','tr','td','br'] as$t)$tags[$t]=$common;
  $tags['th']=$common+['scope'=>true];$tags['a']=$common+['href'=>true,'target'=>true,'rel'=>true,'type'=>true];$tags['form']=$common+['method'=>true,'action'=>true];$tags['label']=$common+['for'=>true];
  $tags['input']=$common+['type'=>true,'name'=>true,'value'=>true,'placeholder'=>true,'autocomplete'=>true,'required'=>true,'autofocus'=>true,'inputmode'=>true,'readonly'=>true,'maxlength'=>true,'pattern'=>true,'autocapitalize'=>true,'spellcheck'=>true,'enterkeyhint'=>true];
  $tags['button']=$common+['type'=>true,'name'=>true,'value'=>true,'formnovalidate'=>true,'disabled'=>true];
  $tags['svg']=$common+$svg;$tags['path']=['d'=>true]+$svg;
  return $tags;
 }
 public static function safe(string $html):string{return wp_kses($html,self::allowed_html());}
 public static function query_url(string $url,array $params):string{return add_query_arg(array_map(static fn($v)=>rawurlencode((string)$v),$params),$url);}
 public static function assets(): string { return plugins_url('assets/connection.css',ANIMEOID_CONTROL_FILE).'?ver='.rawurlencode(ANIMEOID_CONTROL_VERSION); }
 public static function render(int $screen,array $data=[]):string{
  $s=(string)file_get_contents(ANIMEOID_CONTROL_DIR.'views/screen-'.$screen.'.html');
  $defaults=['site'=>get_bloginfo('name'),'site_domain'=>wp_parse_url(home_url(),PHP_URL_HOST),'owner'=>wp_get_current_user()->display_name,'app'=>'AI app','redirect_domain'=>'','connect_url'=>admin_url('admin.php?page=animeoid-ai&connect=1'),'logout_url'=>wp_logout_url(),'workspace'=>'','site_count'=>0,'action_url'=>'','hidden_fields'=>'','code_field'=>'','error_html'=>'','apps_rows'=>'','sites_rows'=>''];
  foreach(array_merge($defaults,$data)as$k=>$v){$s=str_replace('{{'.$k.'}}',in_array($k,['hidden_fields','code_field','error_html','apps_rows','sites_rows'],true)?(string)$v:esc_attr((string)$v),$s);}return $s;
 }
 public static function document(int $screen,array $data=[],int $status=200):void{
  self::no_cache();status_header($status);header('Content-Type: text/html; charset=UTF-8');header('X-Frame-Options: DENY');header("Content-Security-Policy: frame-ancestors 'none'; form-action 'self'; base-uri 'none'");header('Referrer-Policy: no-referrer');
  self::page_open('Animeoid AI');echo wp_kses(self::render($screen,$data),self::allowed_html());self::page_close();exit;
 }
 public static function no_cache():void{if(!defined('DONOTCACHEPAGE'))define('DONOTCACHEPAGE',true);if(!defined('DONOTCACHEDB'))define('DONOTCACHEDB',true);nocache_headers();if(!headers_sent())header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');do_action('litespeed_control_set_nocache','Animeoid authenticated connection');} // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound,WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- standard constant that caching plugins (WP Super Cache, W3 Total Cache, LiteSpeed and others) read; the name is fixed by them. this is another plugin's or WordPress core's hook, fired so that it does its own work; the name is not ours to prefix.
 public static function fields(array $params,string $nonce_action,string $ticket=''):string{
  $s=wp_nonce_field($nonce_action,'_animeoid_oauth_nonce',false,false);
  foreach($params as$k=>$v)$s.='<input type="hidden" name="'.esc_attr($k).'" value="'.esc_attr((string)$v).'">';
  if($ticket)$s.='<input type="hidden" name="animeoid_request" value="'.esc_attr($ticket).'">';return $s;
 }
 public static function encrypt(array $value):string{ $iv=random_bytes(12);$tag='';$c=openssl_encrypt(wp_json_encode($value),'aes-256-gcm',hash('sha256',wp_salt('auth').'|oauth-retry',true),OPENSSL_RAW_DATA,$iv,$tag);return $c===false?'':base64_encode($iv.$tag.$c); }
 public static function decrypt(string $value):?array{$b=base64_decode($value,true);if($b===false||strlen($b)<28)return null;$raw=openssl_decrypt(substr($b,28),'aes-256-gcm',hash('sha256',wp_salt('auth').'|oauth-retry',true),OPENSSL_RAW_DATA,substr($b,0,12),substr($b,12,16));$d=$raw===false?null:json_decode($raw,true);return is_array($d)?$d:null;}
}
