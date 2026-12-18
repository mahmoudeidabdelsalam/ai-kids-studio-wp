<?php
// Minimal WordPress stubs to exercise AKS_Core_AI_Provider outside WP.
define('ABSPATH', '/');
define('AKS_CORE_REST_NAMESPACE', 'ai-kids-studio/v1');
$GLOBALS['opts'] = [];
class WP_Error { public $c; public $m; function __construct($c='',$m=''){$this->c=$c;$this->m=$m;} function get_error_code(){return $this->c;} function get_error_message(){return $this->m;} }
class WP_REST_Server { const READABLE='GET'; }
class WP_REST_Response { function __construct(public $d=null,public $s=200){} }
function is_wp_error($x){ return $x instanceof WP_Error; }
function __($s,$d=null){ return $s; }
function add_filter(...$a){} function add_action(...$a){} function register_rest_route(...$a){}
function current_user_can($c){return true;}
function untrailingslashit($s){ return rtrim($s,'/'); }
function get_option($k,$d=false){ return $GLOBALS['opts'][$k] ?? $d; }
function wp_json_encode($v){ return json_encode($v, JSON_UNESCAPED_UNICODE); }
function wp_remote_post($url,$args){
  $ch=curl_init($url); curl_setopt_array($ch,[CURLOPT_POST=>1,CURLOPT_RETURNTRANSFER=>1,CURLOPT_TIMEOUT=>$args['timeout'],
    CURLOPT_HTTPHEADER=>array_map(fn($k,$v)=>"$k: $v",array_keys($args['headers']),$args['headers']),CURLOPT_POSTFIELDS=>$args['body']]);
  $body=curl_exec($ch); $err=curl_error($ch); $code=curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
  if($body===false) return new WP_Error('http_request_failed',$err);
  return ['code'=>$code,'body'=>$body];
}
function wp_remote_retrieve_response_code($r){ return $r['code']; }
function wp_remote_retrieve_body($r){ return $r['body']; }
require getenv('PLUGIN_DIR').'/includes/class-ai-provider.php';

$GLOBALS['opts'] = ['aks_ai_provider'=>'openai','aks_ai_base_url'=>'http://127.0.0.1:4545/v1','aks_ai_model'=>'gpt-4o-mini'];
$ctx = ['story_text'=>'قصة قصيرة','characters'=>[['id'=>6,'name'=>'Robo','animations'=>['idle','walk','talk']],['id'=>7,'name'=>'Pip','animations'=>['idle','wave']]],'backgrounds'=>[['id'=>8,'name'=>'Park']]];
foreach (['sk-test-valid','sk-wrong','sk-test-500','sk-test-badjson','sk-test-invalid-json'] as $key) {
  $GLOBALS['opts']['aks_ai_api_key']=$key;
  $t=microtime(true);
  $r = AKS_Core_AI_Provider::test_connection();
  $line = is_wp_error($r) ? "ERR ".$r->get_error_code() : "OK tokens=".$r['usage']['total_tokens'];
  $p = AKS_Core_AI_Provider::plan_scenes(null,$ctx);
  $pl = is_wp_error($p) ? "ERR ".$p->get_error_code() : (is_array($p)? "OK scenes=".count($p['scenes']) : 'null');
  printf("%-22s test_connection: %-28s plan_scenes: %-28s (%.1fs)\n",$key,$line,$pl,microtime(true)-$t);
}
