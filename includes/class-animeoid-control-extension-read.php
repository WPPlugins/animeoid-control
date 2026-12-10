<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
/** Additive, administrator-only inspection. Never evaluates supplied SQL or code. */
final class Animeoid_Control_Extension_Read {
 public static function sensitive( string $name ): bool {
  return (bool) preg_match('/pass|secret|token|nonce|credential|api.?key|private.?key|activation.?key|session|salt|authorization|cookie|email|phone|address|(^|_)ip($|_)|(?:^|[_-])keys?(?:$|[_-])/i', $name);
 }
 public static function redact( $value, string $name = '', int $depth = 0 ) {
  if ( self::sensitive($name) || $depth > 12 ) { return '[redacted]'; }
  if ( is_object($value) ) { return '[object redacted]'; }
  if ( is_array($value) ) {
   $out = array(); foreach ($value as $k => $v) { $out[$k] = self::redact($v, (string)$k, $depth+1); } return $out;
  }
  if ( ! is_string($value) ) { return $value; }
  // Decoding may instantiate objects; explicitly prohibit classes.
  if ( is_serialized($value) ) { return self::redact(unserialize($value, array('allowed_classes'=>false)), '', $depth+1); }
  $json = json_decode($value, true); if ( is_array($json) ) { return self::redact($json, '', $depth+1); }
  return self::text($value);
 }
 /** Do not let a quoted credential or Basic authorization leak after its first space. */
 public static function text(string $value): string {
  $value=preg_replace('/-----BEGIN[^\r\n]*PRIVATE KEY-----.*?-----END[^\r\n]*PRIVATE KEY-----/s','[redacted]',$value);
  $value=preg_replace('/\bAuthorization\s*[:=]\s*(?:Basic|Bearer)\s+[^\r\n,;<>]+/i','Authorization: [redacted]',$value);
  $value=preg_replace('/\bBearer\s+[^\s<>]+/i','Bearer [redacted]',$value);
  $value=preg_replace('/((?:password|passwd|secret|token|nonce|credential|api[_-]?key|authorization|["\x27]key["\x27])["\x27\s]*(?:=>|[:=])\s*)(["\x27])[^\r\n]*?\2/i','$1"[redacted]"',$value);
  $value=Animeoid_Control_Audit_Log::redact_text($value);
  $value=preg_replace('/((?:password|passwd|secret|token|nonce|credential|api[_-]?key)["\x27\s]*(?:=>|[:=])["\x27\s]*)[^\s,;<>"\x27]+/i','$1[redacted]',$value);
  $value=preg_replace('#(https?://)[^/\s:@]+:[^/\s@]+@#i','$1[redacted]@',$value);
  $value=preg_replace('/\b(?:sk-|ghp_|github_pat_|AKIA)[A-Za-z0-9_\-]{12,}/i','[redacted]',$value);
  return preg_replace('/[A-Za-z0-9_+\/-]{32,}={0,2}/','[opaque value redacted]',$value);
 }

  // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- owner-approved database tool on a reviewed operation or a read the owner allowed; results must be live, and writes run inside a transaction with a recovery snapshot.

 public static function html( array $args ): array {
  $url=$args['url'];$home=wp_parse_url(home_url('/'));$parsed=wp_parse_url($url);
  if(!$parsed||!in_array($parsed['scheme']??'',array('http','https'),true)||isset($parsed['user'])||isset($parsed['pass'])||strtolower($parsed['host']??'')!==strtolower($home['host'])||($parsed['port']??(($parsed['scheme']??'')==='http'?80:443))!==($home['port']??(($home['scheme']??'')==='http'?80:443))||($parsed['scheme']??'')!==($home['scheme']??'')) { throw new RuntimeException('Exact same-origin URL required.'); }
  $path=rawurldecode($parsed['path']??'/'); if(preg_match('#wp-admin|wp-login|wp-cron|wp-json|xmlrpc|\.php|\.env|backup|config|credential|secret|token|\.\.#i',$path)||isset($parsed['query'])) { throw new RuntimeException('Only public page URLs without query parameters are eligible.'); }
  $response=wp_safe_remote_get($url,array('timeout'=>15,'redirection'=>0,'limit_response_size'=>2097152,'cookies'=>array()));
  if(is_wp_error($response)||wp_remote_retrieve_response_code($response)!==200) { throw new RuntimeException('Page fetch failed; redirects are not followed.'); }
  if(!class_exists('DOMDocument')) { throw new RuntimeException('DOM extension required for safe HTML redaction.'); }
  $doc=new DOMDocument();$previous=libxml_use_internal_errors(true); $doc->loadHTML(wp_remote_retrieve_body($response),LIBXML_NONET);libxml_clear_errors();libxml_use_internal_errors($previous);$xp=new DOMXPath($doc);
  foreach($xp->query('//script|//input|//textarea|//meta') as $node) { $node->parentNode->removeChild($node); }
  foreach($xp->query('//*') as $node) { $remove=array();foreach($node->attributes as $attr) { if(preg_match('/^on|nonce|token|secret|password|credential|^data-/i',$attr->name)||preg_match('/nonce|token|secret|password|api.?key/i',$attr->value)) { $remove[]=$attr->name; } }foreach($remove as $attr) { $node->removeAttribute($attr); } }
  $selector=$args['selector']??''; $html='';
  if($selector==='') { $html=$doc->saveHTML(); } else {
   if(!preg_match('/^(?:[a-zA-Z][a-zA-Z0-9-]*|[.#][a-zA-Z_][a-zA-Z0-9_-]*)$/D',$selector)) { throw new RuntimeException('Use one tag, .class or #id selector.'); }
   if($selector[0]==='#') { $query='//*[@id="'.substr($selector,1).'"]'; } elseif($selector[0]==='.') { $query='//*[contains(concat(" ",normalize-space(@class)," ")," '.substr($selector,1).' ")]'; } else { $query='//'.$selector; }
   foreach($xp->query($query) as $node) { $html.=$doc->saveHTML($node); }
  }
  $html=self::redact($html);$offset=$args['offset']??0;$length=$args['max_length']??20000;
  return array('url'=>$url,'html'=>mb_strcut($html,$offset,$length,'UTF-8'),'offset'=>$offset,'total_length'=>strlen($html),'next_offset'=>$offset+$length,'has_more'=>$offset+$length<strlen($html),'server_rendered'=>true,'javascript_executed'=>false);
 }
 
}
