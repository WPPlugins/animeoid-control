<?php
if (!defined('ABSPATH')) { exit; }
final class Animeoid_Autopilot_Content {
 private static bool $proof_write=false;
 public static function protect_proof($check,$object_id,$key){return $key==='_animeoid_ap_image'&&!self::$proof_write?false:$check;}
 private static function proof(int $id,array $proof): void {self::$proof_write=true;try{update_post_meta($id,'_animeoid_ap_image',$proof);}finally{self::$proof_write=false;}}
 /** Publisher domains trusted with every preset: this website and YouTube. A preset plugin can add its own through animeoid_autopilot_known_domains. */
 public static function known_domains(?array $settings=null): array {return array_values(array_unique(array_filter(array_map('strval',array_merge([(string)wp_parse_url(home_url(),PHP_URL_HOST),'youtube.com'],(array)apply_filters('animeoid_autopilot_known_domains',[],$settings??Animeoid_Autopilots::settings()))))));}
 public static function host_allowed(string $host,array $domains): bool {foreach($domains as $d)if($host===$d||str_ends_with($host,'.'.$d))return true;return false;}
 public static function url_allowed(string $url,?array $settings=null): bool {
  $s=$settings??Animeoid_Autopilots::settings();$p=wp_parse_url(html_entity_decode($url,ENT_QUOTES|ENT_HTML5,'UTF-8'));
  return is_array($p)&&($p['scheme']??'')==='https'&&!isset($p['user'])&&!isset($p['pass'])&&(!isset($p['port'])||(int)$p['port']===443)&&self::host_allowed(strtolower($p['host']??''),array_merge(self::known_domains($s),(array)($s['source_domains']??[]),(array)$s['official_domains']));
 }
 public static function fetch(string $url): string {
  $cache=Animeoid_Autopilot_Runner::cached($url);if($cache!==null)return $cache;
  $original=$url;$deadline=microtime(true)+15;for($hop=0;$hop<3;$hop++){
   $remaining=max(1,(int)ceil($deadline-microtime(true)));$r=wp_safe_remote_get($url,['timeout'=>$remaining,'redirection'=>0,'limit_response_size'=>524288,'headers'=>['User-Agent'=>'Animeoid editorial source reader']]);
   if(is_wp_error($r))throw new RuntimeException('Source unavailable: '.esc_url_raw($original));$code=wp_remote_retrieve_response_code($r);
   if($code>=300&&$code<400){$next=WP_Http::make_absolute_url(wp_remote_retrieve_header($r,'location'),$url);if(!self::url_allowed($next)&&wp_parse_url($next,PHP_URL_HOST)!==wp_parse_url($original,PHP_URL_HOST))throw new RuntimeException('Untrusted source redirect.');if(wp_parse_url($next,PHP_URL_SCHEME)!=='https'||microtime(true)>=$deadline)throw new RuntimeException('Source redirect deadline exceeded.');$url=$next;continue;}
   if($code!==200)throw new RuntimeException('Source unavailable: '.esc_url_raw($original));$body=(string)wp_remote_retrieve_body($r);Animeoid_Autopilot_Runner::remember($original,$body);return $body;
  }throw new RuntimeException('Too many source redirects.');
 }
 private static function dom(string $html): DOMDocument {if(!class_exists('DOMDocument'))throw new RuntimeException('PHP DOM required.');$d=new DOMDocument();$previous=libxml_use_internal_errors(true);try{$d->loadHTML('<?xml encoding="utf-8" ?>'.$html,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);}finally{libxml_clear_errors();libxml_use_internal_errors($previous);}return $d;}
 public static function normalized(string $text): string {return trim(preg_replace('/[^\p{L}\p{N}]+/u',' ',mb_strtolower(html_entity_decode(wp_strip_all_tags($text),ENT_QUOTES|ENT_HTML5,'UTF-8'))));}
 public static function validate(string $html,string $type,array $sources=[]): void {
  if(preg_match('/\[(?!\/?spoiler(?:\s|\]))[a-zA-Z][^\]]*\]/',$html))throw new RuntimeException('Only spoiler shortcodes are allowed.');
  if(strlen($html)>200000)throw new RuntimeException('Content exceeds 200 KB.');
  if(preg_match('/<\s*(script|iframe|object|embed|video|audio|form|svg|math|style|link|meta|base)\b|\son\w+\s*=|\sstyle\s*=|\[(?:attach|img|iframe|video|embed|gallery|audio)\b/i',$html))throw new RuntimeException('Scripts, raw frames, active content and attachment shortcodes are forbidden.');
  $d=self::dom($html);$xp=new DOMXPath($d);$s=Animeoid_Autopilots::settings();
  $allowed=['html','head','body','p','br','strong','b','em','i','u','s','a','ul','ol','li','h2','h3','h4','blockquote','pre','code','span','div','figure','figcaption'];if($type==='article')$allowed[]='img';
  foreach($d->getElementsByTagName('*')as$node){if(!in_array(strtolower($node->tagName),$allowed,true))throw new RuntimeException('Unsupported HTML element: '.$node->tagName);foreach(iterator_to_array($node->attributes)as$attr){if(!in_array(strtolower($attr->name),['href','title','class','id','alt','src','width','height','rel','target'],true))throw new RuntimeException('Unsupported HTML attribute.');}} // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are returned as JSON tool errors or escaped where shown in HTML.
  foreach($d->getElementsByTagName('a')as$a){$url=$a->getAttribute('href');if(!self::url_allowed($url))throw new RuntimeException('Non-allowlisted link.');if($type!=='article'&&preg_match('#/wp-content/uploads/|\.(?:pdf|jpe?g|png|webp|gif|zip)(?:$|[?\#])#i',$url))throw new RuntimeException('Forum attachment links are forbidden.');if(self::host_allowed(strtolower(wp_parse_url($url,PHP_URL_HOST)??''),['youtube.com']))self::youtube($url);}
  $images=$d->getElementsByTagName('img');if($type!=='article'&&$images->length)throw new RuntimeException('Forum threads are text only.');if($images->length>2)throw new RuntimeException('At most two inline images.');
  foreach($images as$img){$id=attachment_url_to_postid($img->getAttribute('src'));if(!$id)throw new RuntimeException('Inline image must be a validated WordPress attachment.');self::image_valid($id);$proof=get_post_meta($id,'_animeoid_ap_image',true);if(($proof['kind']??'')==='official'&&!str_contains($img->parentNode->textContent,'Image: © '.$proof['rights_holder']))throw new RuntimeException('Inline official image credit caption missing.');if(!$img->getAttribute('alt'))throw new RuntimeException('Image alt text required.');}
  $blocks=parse_blocks($html);self::blocks($blocks,$type);
  // Remove only short, linked official quotations before checking copied source prose.
  $copy=clone $d;$cx=new DOMXPath($copy);foreach(iterator_to_array($cx->query('//blockquote'))as$q){$words=str_word_count($q->textContent);$official=false;foreach($q->getElementsByTagName('a')as$a)if(self::host_allowed(strtolower(wp_parse_url($a->getAttribute('href'),PHP_URL_HOST)??''),$s['official_domains']))$official=true;if($official&&$words<=25)$q->parentNode->removeChild($q);}
  $out=' '.self::normalized($copy->textContent).' ';
  foreach($sources as$source){$plain=html_entity_decode(wp_strip_all_tags((string)($source['text']??'')),ENT_QUOTES|ENT_HTML5,'UTF-8');$words=explode(' ',self::normalized($plain));for($i=0;$i+12<=count($words);$i++){if(str_contains($out,' '.implode(' ',array_slice($words,$i,12)).' '))throw new RuntimeException('Copied source passage rejected.');}foreach(preg_split('/[.!?]+\s+/u',$plain)as$sentence){$n=self::normalized($sentence);if(count(explode(' ',$n))>=6&&str_contains($out,' '.$n.' '))throw new RuntimeException('Copied source sentence rejected.');}}
 }
 private static function blocks(array $blocks,string $type): void {
  foreach($blocks as$b){$name=$b['blockName'];if($name==='core/embed'){if($type!=='article')throw new RuntimeException('Forum embeds forbidden.');$url=(string)($b['attrs']['url']??'');self::youtube($url);if(($b['attrs']['providerNameSlug']??'')!=='youtube')throw new RuntimeException('Only official YouTube embeds allowed.');}elseif($name!==null&&!in_array($name,['core/paragraph','core/heading','core/list','core/list-item','core/image','core/quote','core/group','core/separator'],true))throw new RuntimeException('Unsupported block or shortcode.');self::blocks($b['innerBlocks']??[],$type);}
 }
 public static function youtube(string $url): array {
  $p=wp_parse_url($url);if(($p['scheme']??'')!=='https'||!in_array(strtolower($p['host']??''),['youtube.com','www.youtube.com'],true)||($p['path']??'')!=='/watch')throw new RuntimeException('Use an official youtube.com/watch URL.');parse_str($p['query']??'',$q);$id=$q['v']??'';if(!is_string($id)||!preg_match('/^[A-Za-z0-9_-]{11}$/D',$id))throw new RuntimeException('Invalid YouTube video.');
  $key='animeoid_ap_video_'.hash('sha256',$id);$channel=get_transient($key);if(!$channel){$page=self::fetch('https://www.youtube.com/watch?v='.$id);if(!preg_match('/"channelId"\s*:\s*"(UC[A-Za-z0-9_-]{22})"/',$page,$m))throw new RuntimeException('YouTube channel identity could not be verified.');$channel=$m[1];set_transient($key,$channel,HOUR_IN_SECONDS);}
  if(!in_array($channel,Animeoid_Autopilots::settings()['youtube_channels'],true))throw new RuntimeException('YouTube channel is not owner-allowlisted.');return ['video'=>$id,'channel'=>$channel];
 }
 public static function render_embed($html,array $block) {
  if(($block['blockName']??'')!=='core/embed'||!get_post_meta(get_the_ID(),'_animeoid_autopilot',true))return $html;
  $url=$block['attrs']['url']??'';try{$v=self::youtube($url);return '<p class="animeoid-trailer"><a rel="noopener noreferrer nofollow" target="_blank" href="https://www.youtube-nocookie.com/embed/'.esc_attr($v['video']).'">Load official trailer on YouTube (external content)</a></p>';}catch(Throwable $e){return '<p>Trailer unavailable pending channel verification.</p>';}
 }
 public static function image_valid(int $id): void {
  $meta=wp_get_attachment_metadata($id);$alt=get_post_meta($id,'_wp_attachment_image_alt',true);$proof=get_post_meta($id,'_animeoid_ap_image',true);$post=get_post($id);$path=get_attached_file($id);
  if(!$post||!wp_attachment_is_image($id)||empty($meta['width'])||$meta['width']<1200||!$alt||!is_array($proof)||!is_file($path)||!hash_equals($proof['sha256']??'',hash_file('sha256',$path)))throw new RuntimeException('Image provenance, 1200px width and alt text are required.');
  if(($proof['kind']??'')==='branded'){if(($proof['template']??'')!=='animeoid-fixed-v1')throw new RuntimeException('Unknown branded template.');return;}
  if(($proof['kind']??'')!=='official'||empty($proof['rights_holder'])||$post->post_excerpt!=='Image: © '.$proof['rights_holder'])throw new RuntimeException('Official image needs its rights-holder credit caption.');
  $host=strtolower(wp_parse_url($proof['source_url']??'',PHP_URL_HOST)??'');if(!self::url_allowed($proof['source_url']??'')||!self::host_allowed($host,Animeoid_Autopilots::settings()['official_domains']))throw new RuntimeException('Image must originate from an owner-verified official press page.');
  $page=self::fetch($proof['source_url']);if(!str_contains(html_entity_decode($page,ENT_QUOTES|ENT_HTML5,'UTF-8'),$proof['original_url']??'__missing__'))throw new RuntimeException('Image URL missing from the official press page.');
 }
 public static function branded(string $title): int {
  if(!function_exists('imagecreatetruecolor'))throw new RuntimeException('GD is required for the branded fallback.');require_once ABSPATH.'wp-admin/includes/image.php';
  $font=ANIMEOID_CONTROL_DIR.'assets/autopilots/DejaVuSans-Bold.ttf';if(!function_exists('imagettftext')||!is_readable($font))throw new RuntimeException('The fixed branded template requires GD FreeType and its bundled font.');
  $im=imagecreatetruecolor(1200,675);imagefill($im,0,0,imagecolorallocate($im,18,22,38));$white=imagecolorallocate($im,248,249,255);$muted=imagecolorallocate($im,164,174,197);$accent=imagecolorallocate($im,250,101,75);imagefilledrectangle($im,0,0,1199,15,$accent);imagefilledrectangle($im,66,176,1133,178,imagecolorallocate($im,50,59,80));
  imagettftext($im,30,0,66,105,$accent,$font,'ANIMEOID');imagettftext($im,14,0,66,145,$muted,$font,'ANIME / MANGA / ANIMATION');
  $lines=[];$line='';foreach(preg_split('/\s+/u',wp_strip_all_tags($title))as$word){$candidate=trim($line.' '.$word);$box=imagettfbbox(40,0,$font,$candidate);if($line!==''&&$box[2]-$box[0]>1065){$lines[]=$line;$line=$word;}else{$line=$candidate;}}if($line!=='')$lines[]=$line;foreach(array_slice($lines,0,4)as$i=>$text)imagettftext($im,40,0,66,270+$i*70,$white,$font,$text);
  imagettftext($im,13,0,66,615,$muted,$font,'ANIMEOID EDITORIAL GRAPHIC');imagettftext($im,13,0,925,615,$accent,$font,'animeoid.fun');
  ob_start();imagepng($im);$bytes=ob_get_clean();imagedestroy($im);$up=wp_upload_bits('animeoid-'.substr(hash('sha256',$title),0,14).'.png',null,$bytes);if($up['error'])throw new RuntimeException('Branded image could not be saved.');$id=wp_insert_attachment(['post_title'=>$title,'post_mime_type'=>'image/png','post_status'=>'inherit','post_excerpt'=>'Animeoid editorial graphic'],$up['file'],0,true);if(is_wp_error($id))throw new RuntimeException($id->get_error_message());wp_update_attachment_metadata($id,wp_generate_attachment_metadata($id,$up['file']));update_post_meta($id,'_wp_attachment_image_alt','Animeoid editorial graphic: '.$title);self::proof($id,['kind'=>'branded','template'=>'animeoid-fixed-v1','sha256'=>hash_file('sha256',$up['file'])]);return $id; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are returned as JSON tool errors or escaped where shown in HTML.
 }
 public static function official_image(array $image): int {
  $source=(string)($image['source_url']??'');$url=(string)($image['url']??'');$holder=sanitize_text_field($image['rights_holder']??'');$alt=sanitize_text_field($image['alt']??'');$s=Animeoid_Autopilots::settings();
  if(!$holder||!$alt||!self::url_allowed($source)||!self::host_allowed(strtolower(wp_parse_url($source,PHP_URL_HOST)??''),$s['official_domains'])||!self::host_allowed(strtolower(wp_parse_url($url,PHP_URL_HOST)??''),array_merge($s['official_domains'],$s['image_domains']))||wp_parse_url($url,PHP_URL_SCHEME)!=='https')throw new RuntimeException('Official press image metadata or trusted domain missing.');
  $page=self::fetch($source);$press_path=(string)wp_parse_url($source,PHP_URL_PATH);if(!preg_match('/press|news|media|release/i',$press_path)||preg_match('/scan|fan.?art|chapter/i',$url)||!preg_match('/©\s*'.preg_quote($holder,'/').'/iu',html_entity_decode(wp_strip_all_tags($page),ENT_QUOTES|ENT_HTML5,'UTF-8')))throw new RuntimeException('Explicit rights credit and a verified press-page context are required.');if(!str_contains(html_entity_decode($page,ENT_QUOTES|ENT_HTML5,'UTF-8'),$url))throw new RuntimeException('Image is not linked from the verified press page.');
  $r=wp_safe_remote_get($url,['timeout'=>15,'redirection'=>0,'limit_response_size'=>5242880]);if(is_wp_error($r)||wp_remote_retrieve_response_code($r)!==200)throw new RuntimeException('Image download failed.');$bytes=wp_remote_retrieve_body($r);$size=@getimagesizefromstring($bytes);if(!$size||$size[0]<1200||!in_array($size['mime'],['image/jpeg','image/png','image/webp'],true))throw new RuntimeException('Official image must be a raster image at least 1200px wide.');
  require_once ABSPATH.'wp-admin/includes/image.php';$extension=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'][$size['mime']];$up=wp_upload_bits('animeoid-official-'.substr(hash('sha256',$bytes),0,16).'.'.$extension,null,$bytes);if($up['error'])throw new RuntimeException('Image upload failed.');$id=wp_insert_attachment(['post_title'=>$alt,'post_excerpt'=>'Image: © '.$holder,'post_mime_type'=>$size['mime'],'post_status'=>'inherit'],$up['file'],0,true);if(is_wp_error($id))throw new RuntimeException('Image attachment failed.');wp_update_attachment_metadata($id,wp_generate_attachment_metadata($id,$up['file']));update_post_meta($id,'_wp_attachment_image_alt',$alt);self::proof($id,['kind'=>'official','source_url'=>$source,'original_url'=>$url,'rights_holder'=>$holder,'sha256'=>hash_file('sha256',$up['file'])]);return $id;
 }
 public static function validate_saved_article(int $id): void {
  $p=get_post($id);$proof=get_post_meta($id,'_animeoid_ap_research',true);if(!$p||!is_array($proof)||count($proof)<2)throw new RuntimeException('Research evidence missing.');self::validate($p->post_content,'article',$proof);self::image_valid((int)get_post_thumbnail_id($id));if(str_word_count(wp_strip_all_tags($p->post_content))<600||!get_post_meta($id,'rank_math_description',true))throw new RuntimeException('Article needs 600 words and a meta description.');
 }
 public static function schema(array $data): array {
  $id=get_the_ID();if(!get_post_meta($id,'_animeoid_autopilot',true))return $data;
  $kind=get_post_meta($id,'_animeoid_ap_article_type',true)==='news'?'NewsArticle':'Article';
  foreach($data as&$item){if(is_array($item)&&in_array($item['@type']??'', ['Article','BlogPosting','NewsArticle'],true))$item['@type']=$kind;}unset($item);
  $faq=self::faq(get_post_field('post_content',$id));if($faq)$data['animeoid_faq']=['@type'=>'FAQPage','mainEntity'=>$faq];return $data;
 }
 public static function faq(string $html): array {
  $d=self::dom($html);$out=[];foreach((new DOMXPath($d))->query('//h3')as$h){if(!str_ends_with(trim($h->textContent),'?'))continue;$answer='';for($n=$h->nextSibling;$n;$n=$n->nextSibling){if($n instanceof DOMElement&&in_array(strtolower($n->tagName),['h2','h3']))break;if($n instanceof DOMElement&&$n->tagName==='p')$answer.=trim($n->textContent).' ';}if(trim($answer))$out[]=['@type'=>'Question','name'=>trim($h->textContent),'acceptedAnswer'=>['@type'=>'Answer','text'=>trim($answer)]];}return array_slice($out,0,4);
 }
 public static function featured_credit(string $html,int $post_id): string {
  if(!get_post_meta($post_id,'_animeoid_autopilot',true))return $html;$image=get_post(get_post_thumbnail_id($post_id));if($image&&str_starts_with($image->post_excerpt,'Image: © '))$html.='<p class="animeoid-image-credit">'.esc_html($image->post_excerpt).'</p>';return $html;
 }

}
