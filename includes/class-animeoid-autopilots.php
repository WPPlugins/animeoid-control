<?php
if (!defined('ABSPATH')) { exit; }
/** Owner-managed automation; no MCP method can alter its configuration. */
final class Animeoid_Autopilots {
 const OPTION='animeoid_ap_settings';
 const TOOLS=['wpforo_create_topic','wpforo_update_topic','wpforo_list_topics','wpforo_create_forum','wpforo_update_forum','get_autopilot_status'];
 private static bool $owner_save=false;
 public static $provider=null;
 public static $engine=null;
 /** Content presets. "custom" is built in; another plugin can add its own: id => ['label'=>string,'defaults'=>array]. */
 public static function presets(): array {
  $out=['custom'=>['label'=>'My own topics, sources and forums','defaults'=>[]]];
  foreach((array)apply_filters('animeoid_autopilot_presets',[])as$id=>$def){$id=sanitize_key((string)$id);if($id!==''&&$id!=='custom'&&is_array($def))$out[$id]=['label'=>(string)($def['label']??$id),'defaults'=>(array)($def['defaults']??[])];}
  return $out;
 }
 /** Autopilot kinds. Forum and Trends are built in; another plugin can add a kind and supply its runner through the animeoid_autopilot_runner filter. */
 public static function kinds(): array {
  $out=['forum'=>'Forum','trends'=>'Trends'];
  foreach((array)apply_filters('animeoid_autopilot_kinds',[])as$id=>$label){$id=sanitize_key((string)$id);if($id!==''&&!isset($out[$id]))$out[$id]=(string)$label;}
  return $out;
 }
 /** Extra numeric limits another plugin adds: key => ['label'=>string,'default'=>int,'max'=>int]. */
 public static function extra_limits(): array {
  $out=[];foreach((array)apply_filters('animeoid_autopilot_limits',[])as$key=>$def){$key=sanitize_key((string)$key);if($key!==''&&is_array($def)&&!in_array($key,['topic_cap','edit_cap','article_cap','trend_topic_cap','editor_id','digest_hour','owner_id','author_id'],true))$out[$key]=['label'=>(string)($def['label']??$key),'default'=>max(0,(int)($def['default']??0)),'max'=>max(0,(int)($def['max']??PHP_INT_MAX))];}
  return $out;
 }
 /** True when any autopilot in these settings is switched on. */
 public static function any_enabled($s): bool {if(!is_array($s))return false;foreach($s as$v)if(is_array($v)&&!empty($v['enabled']))return true;return false;}
 private static function job_states(): array {$out=[];foreach(array_keys(self::kinds())as$kind)if($kind!=='forum')$out[$kind]=get_option('animeoid_ap_state_'.$kind,[]);return $out;}
 public static function defaults(?string $preset=null): array {
  $presets=self::presets();$preset=$preset??(string)apply_filters('animeoid_autopilot_default_preset','custom');if(!isset($presets[$preset]))$preset='custom';
  $off=['enabled'=>false,'dry_run'=>true,'review_mode'=>true];
  $base=['preset'=>$preset,'owner_id'=>0,'author_id'=>0,'editor_id'=>0,'email'=>get_option('admin_email'),'timezone'=>wp_timezone_string()?:'UTC','trends_time'=>'06:30','digest_hour'=>8,'topic'=>'','forums'=>[],'sources'=>[],'source_domains'=>[],'trend_regions'=>['US'],'topic_cap'=>6,'edit_cap'=>20,'article_cap'=>2,'trend_topic_cap'=>3,'forum'=>$off,'trends'=>$off,'official_domains'=>[],'youtube_channels'=>[],'image_domains'=>[]];
  foreach(array_keys(self::kinds())as$kind)$base[$kind]=$base[$kind]??$off;foreach(self::extra_limits()as$key=>$def)$base[$key]=$def['default'];
  return array_replace($base,$presets[$preset]['defaults']);
 }
 public static function settings(): array {
  $saved=(array)get_option(self::OPTION,[]);
  // Settings saved before 1.8.0 have no preset and ran on Europe/Rome time; a preset plugin can claim them through animeoid_autopilot_legacy_preset.
  $legacy=$saved&&!isset($saved['preset']);
  $defaults=self::defaults($legacy?(string)apply_filters('animeoid_autopilot_legacy_preset','custom'):null);if($legacy){$defaults['timezone']='Europe/Rome';}
  $out=array_replace($defaults,$saved);foreach(array_keys(self::kinds())as$kind)$out[$kind]=array_replace($defaults[$kind],(array)($saved[$kind]??[]));
  return $out;
 }
 public static function tz(): DateTimeZone { try{return new DateTimeZone((string)self::settings()['timezone']);}catch(Exception $e){return wp_timezone();} }
 /** The administrator who manages autopilots. 0 until an administrator saves the settings. */
 public static function owner_id(): int { $id=(int)self::settings()['owner_id'];return $id&&user_can($id,'manage_options')?$id:0; }
 /** The account autopilot forum posts are written as: the chosen author, otherwise the owner. */
 public static function author_id(): int { $id=(int)self::settings()['author_id'];return $id&&user_can($id,'manage_options')?$id:self::owner_id(); }
 /** Any administrator may set autopilots up until an owner is chosen; after that only the owner may change them. */
 public static function owner(): bool { if(!current_user_can('manage_options'))return false;$id=self::owner_id();return !$id||get_current_user_id()===$id; }
 /** Plain status for each autopilot: off, paused, running, waiting for review, failed or ready, with the reason. */
 public static function status(): array {
  $s=self::settings();$out=[];$paused=Animeoid_Control_Security::ai_paused();
  $review=function_exists('get_posts')?count(get_posts(['post_type'=>'post','post_status'=>['draft','pending'],'meta_key'=>'_animeoid_autopilot','fields'=>'ids','numberposts'=>50])):0; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- bounded idempotency lookup (numberposts 1-50) on a meta key this plugin writes; run once per job, not per page view.
  foreach(array_keys(self::kinds())as$kind){
   $last=(array)get_option('animeoid_ap_status_'.$kind,[]);$running=get_option('animeoid_ap_running_'.$kind);
   if(empty($s[$kind]['enabled'])){$state='off';$reason='Turned off on this page.';}
   elseif($paused){$state='paused';$reason='AI access is paused under Tools → Animeoid Security.';}
   elseif(is_array($running)){$state='running';$reason='Started '.wp_date('H:i',(int)$running['started'],self::tz()).'.';}
   elseif(($last['state']??'')==='failed'){$state='failed';$reason=(string)($last['reason']??'Unknown error.');}
   elseif($review&&!empty($s[$kind]['review_mode'])&&$kind==='trends'){$state='waiting_for_approval';$reason=$review.' article(s) are waiting for your review.';}
   else{$state='ready';$reason=($last?('Last run '.wp_date('j M H:i',(int)($last['time']??time()),self::tz()).': '.($last['reason']??$last['state']??'done')):'Has not run yet.').(!empty($s[$kind]['dry_run'])?' Dry run is on, so nothing is published.':'');}
   $out[$kind]=['state'=>$state,'reason'=>$reason,'last_run'=>$last?:null];
  }
  if(!self::owner_id())foreach($out as &$item){if($item['state']!=='off'){$item=['state'=>'failed','reason'=>'No autopilot owner is set. An administrator must open Tools → Autopilots and save once.','last_run'=>$item['last_run']];}}
  return $out;
 }
 public static function record_status(string $kind,string $state,string $reason): void { update_option('animeoid_ap_status_'.$kind,['time'=>time(),'state'=>$state,'reason'=>$reason],false); }
 public static function register(): void {
  add_action('admin_menu',static function(){add_management_page('Autopilots','Autopilots','manage_options','animeoid-autopilots',[__CLASS__,'page']);});
  add_action('admin_post_animeoid_ap_save',[__CLASS__,'save']);
  add_action('admin_post_animeoid_ap_run',[__CLASS__,'run_now']);
  add_action('admin_post_animeoid_ap_setup',[__CLASS__,'setup']);
  add_action('admin_post_animeoid_ap_action',[__CLASS__,'owner_action']);
  add_filter('pre_update_option',static function($value,$name,$old){return $name===self::OPTION&&!self::$owner_save?$old:$value;},10,3);
  add_filter('cron_schedules',static function($s){$s['animeoid_ap_five_minutes']=['interval'=>300,'display'=>'Animeoid every five minutes'];return $s;});
  // 2.0.1: the 5-minute job runs only while an autopilot is switched on; websites that never use autopilots get no background job.
  add_action('init',static function(){$s=get_option(self::OPTION,[]);$on=self::any_enabled($s)||get_option('animeoid_ap_digest',[]);if($on&&!wp_next_scheduled('animeoid_ap_tick'))wp_schedule_event(time()+300,'animeoid_ap_five_minutes','animeoid_ap_tick');elseif(!$on&&wp_next_scheduled('animeoid_ap_tick'))wp_clear_scheduled_hook('animeoid_ap_tick');});
  add_action('animeoid_ap_tick',[__CLASS__,'tick']);
  add_action('animeoid_article_engine_raw_package',['Animeoid_Autopilot_Runner','raw_package']);
  add_action('wp_mail_failed',static function($error){self::audit('mail','failed',['reason'=>$error->get_error_code()]);});
  foreach(['add_post_metadata','update_post_metadata','delete_post_metadata']as$hook)add_filter($hook,['Animeoid_Autopilot_Content','protect_proof'],10,3);
  add_filter('rank_math/json_ld',['Animeoid_Autopilot_Content','schema'],99);
  add_filter('post_thumbnail_html',['Animeoid_Autopilot_Content','featured_credit'],99,2);
  add_filter('render_block',[ 'Animeoid_Autopilot_Content','render_embed'],99,2);
  register_deactivation_hook(ANIMEOID_CONTROL_FILE,static function(){wp_clear_scheduled_hook('animeoid_ap_tick');});
 }
 public static function audit(string $kind,string $result,array $data=[]): void {
  (new Animeoid_Control_Audit_Log())->record('autopilot_'.$kind,'autopilot',(int)($data['id']??0),$result,(string)($data['reason']??'Autopilot decision.'),$data);
  // Bounded rolling digest; the existing audit log retains the complete history.
  $items=(array)get_option('animeoid_ap_digest',[]);$items[]=['time'=>gmdate('c'),'kind'=>$kind,'result'=>$result]+$data;update_option('animeoid_ap_digest',array_slice($items,-500),false);
 }
 public static function mail(string $subject,$data): bool {
  $ok=wp_mail(self::settings()['email'],'Animeoid: '.$subject,is_string($data)?$data:wp_json_encode($data,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
  if(!$ok){self::audit('email','failed',['reason'=>'WordPress mail transport did not accept the digest. Inspect the server mail configuration.']);}return $ok;
 }
 public static function counter(string $name,int $cap,callable $call) {
  return Animeoid_Control_Extension_Safety::locked('autopilot-budget',static function()use($name,$cap,$call){
   $day=(new DateTimeImmutable('now',self::tz()))->format('Y-m-d');
   $key='animeoid_ap_budget_'.$day;$budget=(array)get_option($key,[]);
   if((int)($budget[$name]??0)>=$cap){throw new RuntimeException('Owner daily cap reached: '.$name);} // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are returned as JSON tool errors or escaped where shown in HTML.
   // Reserve before the native API: interruption may consume a slot but cannot overspend it.
   $budget[$name]=(int)($budget[$name]??0)+1;update_option($key,$budget,false);
   return $call();
  });
 }
 public static function dispatch(string $name,array $args) {
  if(!current_user_can('manage_options'))return new WP_Error('autopilot_forbidden','Administrator required.');
  if(!hash_equals(Animeoid_Control_Operation_Journal::site_id(),(string)($args['expected_site_id']??'')))return new WP_Error('wrong_site','Exact expected_site_id required.');
  if(empty($args['operation_key']))return new WP_Error('operation_key_required','Fresh operation_key required.');
  if($name==='get_autopilot_status')return ['version'=>ANIMEOID_CONTROL_VERSION,'status'=>self::status(),'ai_paused'=>Animeoid_Control_Security::ai_paused(),'settings'=>self::settings(),'state'=>self::job_states(),'configuration_url'=>admin_url('tools.php?page=animeoid-autopilots'),'settings_editable_by_ai'=>false];
  try{return Animeoid_Autopilot_Forum::dispatch($name,$args);}catch(Throwable $e){self::audit('tool','refused',['tool'=>$name,'reason'=>Animeoid_Control_Audit_Log::redact_text($e->getMessage())]);return new WP_Error('autopilot_refused',$e->getMessage());}
 }
 public static function page(): void {
  if(!self::owner()){wp_die('Only the autopilot owner can manage autopilots. Ask '.esc_html((string)(get_userdata(self::owner_id())->display_name??'the owner')).' to make changes or to choose you as owner.');}$s=self::settings();
  $labels=['off'=>'Off','paused'=>'Paused','running'=>'Running','waiting_for_approval'=>'Waiting for your review','failed'=>'Needs attention','ready'=>'Ready'];
  echo '<div class="wrap"><h1>Autopilots</h1>';
  if(!self::owner_id())echo '<div class="notice notice-warning inline"><p>No autopilot owner is set yet. Saving this page makes you the owner. Autopilots only run once an owner is set.</p></div>';
  echo '<h2>Status</h2><table class="widefat striped" style="max-width:900px"><thead><tr><th>Autopilot</th><th>Status</th><th>Details</th></tr></thead><tbody>';
  foreach(self::status() as $kind=>$st)echo '<tr><td>'.esc_html(self::kinds()[$kind]??ucfirst($kind)).'</td><td><strong>'.esc_html($labels[$st['state']]??$st['state']).'</strong></td><td>'.esc_html($st['reason']).'</td></tr>';
  echo '</tbody></table>';
  echo '<p>All autopilots are off by default. Keep dry run and review mode on while you check sources and email delivery. Configure an AI provider under Animeoid Extensions; without one, only topic collection and owner emails run.</p><p>Reliable scheduling needs a server cron job every 5 minutes: <code>*/5 * * * * curl --fail --silent --show-error '.esc_html(site_url('/wp-cron.php?doing_wp_cron')).' &gt;/dev/null</code>. Your host sets this up; the plugin cannot.</p>';
  echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="animeoid_ap_save">';wp_nonce_field('animeoid_ap_save');
  echo '<h2>Your site</h2>';$presets=self::presets();if(count($presets)>1){echo '<p><label>Content preset <select name="preset">';foreach($presets as$id=>$p)echo '<option value="'.esc_attr($id).'" '.selected($s['preset'],$id,false).'>'.esc_html($p['label']).'</option>';echo '</select></label><br><span class="description">Switching to a preset fills empty lists with its feeds and forums. Your own entries are kept.</span></p>';}else{echo '<input type="hidden" name="preset" value="custom">';}
  echo '<p><label>What your site covers <input type="text" class="regular-text" name="topic" value="'.esc_attr($s['topic']).'" placeholder="e.g. home espresso machines and coffee"></label><br><span class="description">Trends only picks stories about this subject.</span></p>';
  $admins=get_users(['role'=>'administrator','fields'=>['ID','display_name']]);
  echo '<p><label>Autopilot owner <select name="owner_id">';foreach($admins as$u)echo '<option value="'.(int)$u->ID.'" '.selected(self::owner_id()?:get_current_user_id(),(int)$u->ID,false).'>'.esc_html($u->display_name).'</option>';echo '</select></label> <label style="margin-left:20px">Forum posts written as <select name="author_id"><option value="0">The owner</option>';foreach($admins as$u)echo '<option value="'.(int)$u->ID.'" '.selected((int)$s['author_id'],(int)$u->ID,false).'>'.esc_html($u->display_name).'</option>';echo '</select></label></p>';
  echo '<h2>Schedule</h2><p><label>Time zone <select name="timezone">'.wp_timezone_choice((string)$s['timezone'],get_user_locale()).'</select></label></p><p><label>Daily trend run starts at <input type="time" name="trends_time" value="'.esc_attr($s['trends_time']).'"></label> <label style="margin-left:20px">Daily email digest after <input type="number" min="0" max="23" name="digest_hour" value="'.(int)$s['digest_hour'].'">:00</label></p>';
  foreach(self::kinds() as $kind=>$title){echo '<h2>'.esc_html($title).'</h2>';foreach(['enabled'=>'On','dry_run'=>'Dry run (publish nothing)','review_mode'=>'Review before publishing']as$flag=>$label)echo '<label style="margin-right:20px"><input type="checkbox" name="'.esc_attr($kind.'['.$flag.']').'" value="1" '.checked($s[$kind][$flag],true,false).'>'.esc_html($label).'</label>';}
  $caps=['topic_cap'=>'New forum topics per day','edit_cap'=>'Forum edits per day','article_cap'=>'Trend articles per day','trend_topic_cap'=>'Trend forum topics per day','editor_id'=>'Article editor user ID'];foreach(self::extra_limits()as$key=>$def)$caps[$key]=$def['label'];
  echo '<h2>Limits</h2>';foreach($caps as$key=>$label)echo '<p><label>'.esc_html($label).' <input type="number" min="0" name="'.esc_attr($key).'" value="'.esc_attr((string)(int)$s[$key]).'"></label></p>';
  echo '<p><label>Owner email <input type="email" required name="email" value="'.esc_attr($s['email']).'"></label></p>';
  echo '<h2>Sources</h2>';foreach(['forums'=>'Allowed forum slugs','sources'=>'News feeds (RSS) to watch','source_domains'=>'Trusted news site domains','trend_regions'=>'Google Trends regions (two-letter country codes)','official_domains'=>'Verified official press domains','image_domains'=>'Official image and CDN domains','youtube_channels'=>'Official YouTube channel IDs']as$key=>$label)echo '<p><label>'.esc_html($label).' (one per line)<br><textarea rows="4" cols="85" name="'.esc_attr($key).'">'.esc_textarea(implode("\n",(array)$s[$key])).'</textarea></label></p>';
  echo '<p>Feeds must be on a trusted news site domain or a verified official domain. Image domains must be trusted image hosts. YouTube channels use exact UC… channel IDs. Only add sources you have checked.</p>';submit_button('Save owner settings');echo '</form>';
  foreach(self::kinds()as$kind=>$title){echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" style="display:inline-block;margin-right:8px"><input type="hidden" name="action" value="animeoid_ap_run"><input type="hidden" name="kind" value="'.esc_attr($kind).'">';wp_nonce_field('animeoid_ap_run');submit_button('Run '.$title.' now','secondary','submit',false);echo '</form>';}
  echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="animeoid_ap_setup">';wp_nonce_field('animeoid_ap_setup');submit_button('Run forum setup','secondary');echo '</form><p>Forum setup needs wpForo. It adds missing forums from your allowed forum slugs and skips slugs that already exist.</p></div>';
 }
 public static function save(): void {
  if(!self::owner())wp_die('Only the autopilot owner can change these settings.');check_admin_referer('animeoid_ap_save');$s=self::settings();
  $preset=sanitize_key($_POST['preset']??'custom');$s['preset']=isset(self::presets()[$preset])?$preset:'custom';
  foreach(array_keys(self::kinds())as$kind)foreach(['enabled','dry_run','review_mode']as$flag)$s[$kind][$flag]=!empty($_POST[$kind][$flag]);
  foreach(['topic_cap','edit_cap','article_cap','trend_topic_cap']as$key)if(isset($_POST[$key]))$s[$key]=min(100,max(0,(int)$_POST[$key]));
  if(isset($_POST['editor_id']))$s['editor_id']=max(0,(int)$_POST['editor_id']);foreach(self::extra_limits()as$key=>$def)if(isset($_POST[$key]))$s[$key]=min($def['max'],max(0,(int)$_POST[$key]));
  if($s['editor_id']&&(!get_userdata($s['editor_id'])||!user_can($s['editor_id'],'publish_posts')||get_userdata($s['editor_id'])->user_login==='admin'))wp_die('Choose a real editor account that can publish posts (not the "admin" login), or set the editor ID to 0.');
  $owner=absint($_POST['owner_id']??0);$s['owner_id']=$owner&&user_can($owner,'manage_options')?$owner:get_current_user_id();
  $author=absint($_POST['author_id']??0);if($author&&!user_can($author,'manage_options'))wp_die('The forum author must be an administrator.');$s['author_id']=$author;
  $s['topic']=sanitize_text_field(wp_unslash($_POST['topic']??''));
  $tz=sanitize_text_field(wp_unslash($_POST['timezone']??''));if(preg_match('/^UTC([+-]\d+(?:\.\d+)?)$/',$tz,$m)){$h=(float)$m[1];$tz=sprintf('%+03d:%02d',(int)$h,abs(($h-(int)$h)*60));}try{new DateTimeZone($tz);$s['timezone']=$tz;}catch(Exception $e){wp_die('Choose a valid time zone.');}
  $time=sanitize_text_field(wp_unslash($_POST['trends_time']??'06:30'));if(!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D',$time))wp_die('Use a time like 06:30 for the trend run.');$s['trends_time']=$time;$s['digest_hour']=min(23,max(0,isset($_POST['digest_hour'])?absint($_POST['digest_hour']):8));
  $s['email']=sanitize_email(wp_unslash($_POST['email']??''));if(!is_email($s['email']))wp_die('Enter a valid owner email address for reports.');
  foreach(['forums','official_domains','image_domains','youtube_channels','sources','source_domains','trend_regions']as$key){$s[$key]=self::posted_list($key);if(count($s[$key])>30)wp_die('Each list can hold at most 30 entries.');}
  foreach(self::presets()[$s['preset']]['defaults'] as$key=>$value){if(is_array($value)&&empty($s[$key]))$s[$key]=$value;elseif(is_string($value)&&''===($s[$key]??''))$s[$key]=$value;}
  $s['trend_regions']=array_map('strtoupper',$s['trend_regions']);foreach($s['trend_regions']as$geo)if(!preg_match('/^[A-Z]{2}$/D',$geo))wp_die('Use two-letter country codes for trend regions, such as US or IT.');
  foreach(array_merge($s['official_domains'],$s['image_domains'],$s['source_domains'])as$domain)if(!preg_match('/^(?:[a-z0-9-]+\.)+[a-z]{2,}$/D',$domain))wp_die('Enter domains like example.com, without https://, paths or wildcards.');
  foreach($s['youtube_channels']as$channel)if(!preg_match('/^UC[A-Za-z0-9_-]{22}$/D',$channel))wp_die('Use exact YouTube channel IDs (they start with UC and are 24 characters long).');
  foreach($s['sources']as$url)if(!apply_filters('animeoid_autopilot_feed_allowed',false,$url,$s)&&!Animeoid_Autopilot_Content::url_allowed($url,$s))wp_die(esc_html('The feed '.$url.' is not on a trusted news site domain. Add its domain under "Trusted news site domains" first.'));
  if(!empty($s['trends']['enabled'])&&''===$s['topic'])wp_die('Describe what your site covers before turning Trends on, so it only picks relevant stories.');
  if(self::any_enabled($s))Animeoid_Control_Consent::grant('autopilots_configured');
  self::$owner_save=true;try{update_option(self::OPTION,$s,false);}finally{self::$owner_save=false;}self::audit('settings','saved',['owner'=>get_current_user_id()]);self::redirect();
 }
 /** One entry per line, each sanitised: feed addresses with esc_url_raw (keeps encoded characters), everything else as plain text. */
 private static function posted_list(string $key): array {
  $raw=isset($_POST[$key])?(string)wp_unslash($_POST[$key]):''; // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- save() checked the nonce; each line is sanitised just below.
  $out=[];
  foreach(preg_split('/\R/',$raw)?:[] as $line){$line=trim($line);if(''===$line)continue;$clean='sources'===$key?esc_url_raw($line,['https','http']):sanitize_text_field($line);if(''===$clean)wp_die(esc_html('This entry is not valid: '.$line));$out[]=$clean;}
  return array_values(array_unique($out));
 }
 private static function redirect(): void {wp_safe_redirect(admin_url('tools.php?page=animeoid-autopilots'));exit;}
 public static function run_now(): void {if(!self::owner())wp_die('Only the autopilot owner can run autopilots.');if(Animeoid_Control_Security::ai_paused())wp_die('AI access is paused under Tools → Animeoid Security. Resume it first.');check_admin_referer('animeoid_ap_run');$kind=sanitize_key($_POST['kind']??'');if(!isset(self::kinds()[$kind]))wp_die('Invalid autopilot.');if($kind==='forum'){self::mail('Forum status',self::settings()['forum']);}else{try{Animeoid_Autopilot_Runner::run($kind,true);self::record_status($kind,'ok','Run started by the owner.');}catch(Throwable $e){self::record_status($kind,'failed',$e->getMessage());self::audit($kind,'failed',['reason'=>$e->getMessage()]);self::mail($kind.' failed',$e->getMessage());wp_die(esc_html($e->getMessage()));}}self::redirect();}
 public static function setup(): void {if(!self::owner())wp_die('Owner required.');check_admin_referer('animeoid_ap_setup');try{$r=Animeoid_Autopilot_Forum::setup();self::mail('Forum setup',$r);}catch(Throwable $e){self::audit('setup','failed',['reason'=>$e->getMessage()]);wp_die(esc_html($e->getMessage()));}self::redirect();}
 public static function action_fingerprint(string $type,int $id,string $action): string {if($action==='unpublish')return hash('sha256',$type.'|'.$id);if($type==='edit')return hash('sha256',serialize(get_option('animeoid_ap_edit_'.$id)));if($type==='article')return hash('sha256',serialize([get_post($id),get_post_thumbnail_id($id),get_post_meta($id,'rank_math_description',true)]));return hash('sha256',serialize(function_exists('WPF')?WPF()->topic->get_topic($id,false):null));}
 public static function action_url(string $type,int $id,string $action): string {
  // GET shows a confirmation form; it never mutates content (mail scanners are harmless).
  $fp=self::action_fingerprint($type,$id,$action);return html_entity_decode(wp_nonce_url(add_query_arg(['fp'=>$fp,'action'=>'animeoid_ap_action','type'=>$type,'id'=>$id,'do'=>$action],admin_url('admin-post.php')),'animeoid_ap_action_'.$type.'_'.$id.'_'.$action.'_'.$fp),ENT_QUOTES|ENT_HTML5,'UTF-8');
 }
 public static function owner_action(): void {
  if(!self::owner())wp_die('Owner required.');$type=sanitize_key(wp_unslash($_REQUEST['type']??''));$id=absint($_REQUEST['id']??0);$action=sanitize_key(wp_unslash($_REQUEST['do']??''));$fp=sanitize_text_field(wp_unslash($_REQUEST['fp']??''));check_admin_referer('animeoid_ap_action_'.$type.'_'.$id.'_'.$action.'_'.$fp);if(!hash_equals(self::action_fingerprint($type,$id,$action),$fp))wp_die('This item changed after the email was sent. Review its current version in WordPress.');
  if(!in_array($type,['topic','article','edit'],true)||!in_array($action,['publish','unpublish'],true))wp_die('Invalid action.');
  if(Animeoid_Control_Request::method()!=='POST'){echo '<h1>'.esc_html(ucfirst($action).' item '.$id).'</h1><form method="post">';echo '<pre style="white-space:pre-wrap">'.esc_html($type==='edit'?wp_json_encode(get_option('animeoid_ap_edit_'.$id),JSON_PRETTY_PRINT):($type==='article'?get_post_field('post_content',$id):wp_json_encode(WPF()->topic->get_topic($id,false),JSON_PRETTY_PRINT))).'</pre>';foreach(['action','type','id','do','fp','_wpnonce']as$key)echo '<input type="hidden" name="'.esc_attr($key).'" value="'.esc_attr(sanitize_text_field(wp_unslash($_GET[$key]??''))).'">';submit_button('Confirm '. $action);echo '</form>';return;}
  try{if($type==='edit'){if($action!=='publish')throw new RuntimeException('Invalid edit action.');Animeoid_Autopilot_Forum::apply_edit($id);}
   elseif($type==='topic'){if(!get_option('animeoid_ap_topic_'.$id))throw new RuntimeException('Not an autopilot topic.');Animeoid_Autopilot_Forum::set_status($id,$action==='unpublish'?1:0);}
   else{if(!get_post_meta($id,'_animeoid_autopilot',true))throw new RuntimeException('Not an autopilot article.');if($action==='publish'){Animeoid_Autopilot_Content::validate_saved_article($id);$id=Animeoid_Autopilot_Runner::promote_review($id);}$r=wp_update_post(['ID'=>$id,'post_status'=>$action==='publish'?'publish':'draft'],true);if(is_wp_error($r))throw new RuntimeException($r->get_error_message());}
   self::audit('owner_action',$action,['id'=>$id,'type'=>$type]);if('article'===$type){clean_post_cache($id);}self::redirect();
  }catch(Throwable $e){wp_die(esc_html($e->getMessage()));}
 }
 public static function tick(): void {
  if(Animeoid_Control_Security::ai_paused()){update_option('animeoid_ap_last_tick',['time'=>time(),'state'=>'paused','reason'=>'AI access is paused by the site owner.'],false);return;}
  if(!self::owner_id()){update_option('animeoid_ap_last_tick',['time'=>time(),'state'=>'no_owner','reason'=>'No autopilot owner is set.'],false);return;}
  foreach(array_keys(self::kinds())as$kind){if($kind==='forum')continue;try{$r=Animeoid_Autopilot_Runner::run($kind);if(empty($r['skipped'])||$r['skipped']!=='off'){self::record_status($kind,'ok',isset($r['skipped'])?'Nothing to do ('.str_replace('_',' ',$r['skipped']).').':'Completed a step.');}}catch(Throwable $e){self::record_status($kind,'failed',$e->getMessage());self::audit($kind,'failed',['reason'=>$e->getMessage()]);self::mail($kind.' failed',$e->getMessage());}}
  update_option('animeoid_ap_last_tick',['time'=>time(),'state'=>'ran'],false);
  Animeoid_Autopilot_Runner::verify_publication();
  $cfg=self::settings();if(!self::any_enabled($cfg)&&!get_option('animeoid_ap_digest',[]))return;
  $rome=new DateTimeImmutable('now',self::tz());$day=$rome->format('Y-m-d');$trend_job=(array)get_option('animeoid_ap_state_trends',[]);$trend_busy=$cfg['trends']['enabled']&&isset($trend_job['phase'])&&$trend_job['phase']!=='done';if(!$trend_busy&&(int)$rome->format('H')>=(int)$cfg['digest_hour']&&get_option('animeoid_ap_digest_day')!==$day){$items=(array)get_option('animeoid_ap_digest',[]);if(self::mail('Daily digest '.$day,$items)){update_option('animeoid_ap_digest',[],false);update_option('animeoid_ap_digest_day',$day,false);}}
 }
}
