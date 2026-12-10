<?php
if(!defined('ABSPATH'))exit;
/** Mark sensitive URLs before later plugins run and configure supported cache exclusions. */
final class Animeoid_Control_Connection_Cache{
 public static function paths():array{$rest='/'.trim(rest_get_url_prefix(),'/');return [$rest.'/animeoid-control/',$rest.'/animeoid-gateway/','/.well-known/oauth-','/.well-known/openid-configuration'];}
 public static function sensitive(string $uri):bool{foreach(self::paths()as$p)if(str_contains($uri,$p))return true;return str_contains($uri,'rest_route=')&&(str_contains($uri,'animeoid-control')||str_contains($uri,'animeoid-gateway'));}
 public static function boot():void{
  if(self::sensitive(Animeoid_Control_Request::uri(''))){if(!defined('DONOTCACHEPAGE'))define('DONOTCACHEPAGE',true);if(!defined('DONOTCACHEDB'))define('DONOTCACHEDB',true);if(!defined('DONOTCACHEOBJECT'))define('DONOTCACHEOBJECT',true);add_action('init',[Animeoid_Control_Connection_UI::class,'no_cache'],0);} // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- standard constant that caching plugins (WP Super Cache, W3 Total Cache, LiteSpeed and others) read; the name is fixed by them.
  add_filter('rocket_cache_reject_uri',static fn($urls)=>array_values(array_unique(array_merge((array)$urls,array_map(static fn($p)=>$p.'(.*)',self::paths())))));
  add_action('init',[__CLASS__,'configure'],0);
 }
 /** Runtime exclusions only. Never rewrite a cache plugin's PHP configuration. */
 public static function configure():void{
  if(isset($GLOBALS['cache_rejected_uri'])&&is_array($GLOBALS['cache_rejected_uri']))$GLOBALS['cache_rejected_uri']=array_values(array_unique(array_merge($GLOBALS['cache_rejected_uri'],self::paths()))); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WP Super Cache's own global list of URIs it must not cache; the name is fixed by that plugin.
 }
}
Animeoid_Control_Connection_Cache::boot();
