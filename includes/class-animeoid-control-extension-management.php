<?php
if ( ! defined('ABSPATH') ) { exit; }
final class Animeoid_Control_Extension_Management {

 public static function no_code_value($value,int $depth=0): void {
  if($depth>20) { return; }
  if(is_array($value)) { foreach($value as $child) { self::no_code_value($child,$depth+1); } return; }
  if(is_string($value)&&preg_match('/<\s*\?(php|=)|<\s*script|<\s*iframe|<\s*object|<\s*embed|javascript\s*:|\bon[a-z]+\s*=|\beval\s*\(|base64_decode\s*\(|\bassert\s*\(|\bsystem\s*\(|\bexec\s*\(|shell_exec|passthru|\$_(GET|POST|REQUEST|COOKIE|SERVER)/i',$value)) {
   throw new RuntimeException('This value looks like code or a script, so it was not saved. Change it yourself in WordPress admin if it is intended.');
  }
 }
 private static function normal_key(string $key): void {
  if(Animeoid_Control_Extension_Read::sensitive($key)||preg_match('/capabil|permission|roles|user_level|security|firewall|auth/i',$key)||in_array($key,array('__proto__','constructor','prototype'),true)) { throw new RuntimeException('Sensitive patch key blocked; use its dedicated adapter.'); }
 }
 private static function normal_value($value,int $depth=0): void {
  if($depth>20||is_object($value)) { throw new RuntimeException('Object/deep patch values are not supported.'); }
  if(is_array($value)) { foreach($value as $key=>$child) { self::normal_key((string)$key);self::normal_value($child,$depth+1); } }
 }
 public static function term(string $name,array $args) {
  $taxonomy=get_taxonomy($args['taxonomy']);if(!$taxonomy||!current_user_can($name==='delete_term'?$taxonomy->cap->delete_terms:$taxonomy->cap->manage_terms)) { throw new RuntimeException('Taxonomy permission required.'); }
  $before=null;if($name!=='create_term') { $before=get_term($args['term_id'],$args['taxonomy']);if(!$before||is_wp_error($before)) { throw new RuntimeException('Term missing.'); } }
  $binding=$args;$binding['before']=$before?array('term_id'=>$before->term_id,'name'=>$before->name,'slug'=>$before->slug,'description'=>$before->description,'parent'=>$before->parent):null;
  $gate=Animeoid_Control_Extension_Safety::approve($name,$binding,$name!=='delete_term');if(is_wp_error($gate)) { return $gate; }
  $details=$args['details']??array();$snapshot=Animeoid_Control_Extension_Safety::save('term',array('taxonomy'=>$args['taxonomy'],'before'=>$binding['before']));
  if($name==='create_term') { $result=wp_insert_term($args['name'],$args['taxonomy'],$details); }elseif($name==='update_term') { $result=wp_update_term($args['term_id'],$args['taxonomy'],$details); }else { $result=wp_delete_term($args['term_id'],$args['taxonomy']); }
  if(is_wp_error($result)) { return $result; }if(!$result) { throw new RuntimeException('Term operation failed.'); }clean_term_cache((int)(is_array($result)?($result['term_id']??0):($args['term_id']??0)),$args['taxonomy']);Animeoid_Control_Extension_Safety::audit($name,array('taxonomy'=>$args['taxonomy'],'result'=>$result,'snapshot_id'=>$snapshot));return array('result'=>$result,'snapshot_id'=>$snapshot);
 }

}
