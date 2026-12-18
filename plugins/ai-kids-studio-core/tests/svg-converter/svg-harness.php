<?php
// WordPress stubs sufficient to exercise AKS_Core_Svg_Converter end to end.
define('ABSPATH', '/'); define('AKS_CORE_REST_NAMESPACE','ai-kids-studio/v1');
$UP = getenv('UPLOAD_DIR') ?: sys_get_temp_dir().'/aks-svg-test'; @mkdir($UP,0777,true);
$G = ['opts'=>[], 'meta'=>[], 'posts'=>[], 'transients'=>[], 'events'=>[], 'next'=>100, 'filters'=>[]];
class WP_Error { function __construct(public $c='',public $m='',public $d=null){} function get_error_code(){return $this->c;} function get_error_message(){return $this->m;} function add_data($d){$this->d=$d;} }
class WP_REST_Server { const READABLE='GET'; const CREATABLE='POST'; }
class WP_REST_Response { function __construct(public $data=null,public $status=200){} }
class WP_REST_Request implements ArrayAccess { function __construct(public $p=[]){} function offsetGet($k):mixed{return $this->p[$k]??null;} function offsetExists($k):bool{return isset($this->p[$k]);} function offsetSet($k,$v):void{$this->p[$k]=$v;} function offsetUnset($k):void{unset($this->p[$k]);} function has_param($k){return isset($this->p[$k]);} }
function is_wp_error($x){return $x instanceof WP_Error;}
function __($s,$d=null){return $s;}
function add_filter($t,$cb){global $G;$G['filters'][$t][]=$cb;} function remove_filter($t,$cb){global $G;$G['filters'][$t]=array_values(array_filter($G['filters'][$t]??[],fn($x)=>$x!==$cb));}
function add_action(...$a){} function register_rest_route(...$a){}
function untrailingslashit($s){return rtrim($s,'/');}
function get_option($k,$d=false){global $G;return $G['opts'][$k]??$d;}
function wp_json_encode($v){return json_encode($v,JSON_UNESCAPED_UNICODE);}
function wp_generate_uuid4(){$h=bin2hex(random_bytes(16));return substr($h,0,8).'-'.substr($h,8,4).'-4'.substr($h,13,3).'-a'.substr($h,17,3).'-'.substr($h,20,12);}
function set_transient($k,$v,$t){global $G;$G['transients'][$k]=$v;} function get_transient($k){global $G;return $G['transients'][$k]??false;}
function wp_schedule_single_event($t,$h,$a){global $G;$G['events'][]=[$h,$a];} function spawn_cron(){}
function get_post($id){global $G;return isset($G['posts'][$id])?(object)($G['posts'][$id]+['post_type'=>'attachment']):null;}
function get_post_mime_type($id){global $G;return $G['posts'][$id]['mime']??false;}
function get_attached_file($id){global $G;return $G['posts'][$id]['file']??false;}
function get_the_title($id){global $G;return $G['posts'][$id]['title']??'';}
function get_post_meta($id,$k,$s=false){global $G;return $G['meta'][$id][$k]??'';} function update_post_meta($id,$k,$v){global $G;$G['meta'][$id][$k]=$v;}
function sanitize_title($s){return trim(preg_replace('/[^a-z0-9]+/','-',strtolower($s)),'-');}
function sanitize_file_name($s){return preg_replace('/[^A-Za-z0-9._-]/','',$s);}
function mb_substr_x(){}
function wp_upload_bits($name,$d,$bits){global $G,$UP; $allowed=false; foreach(($G['filters']['upload_mimes']??[]) as $cb){ $m=$cb([]); if(isset($m['svg']))$allowed=true;} if(!$allowed) return ['error'=>'Sorry, you are not allowed to upload this file type.']; $f="$UP/$name"; file_put_contents($f,$bits); return ['file'=>$f,'url'=>"http://wp.test/uploads/$name",'error'=>false];}
function wp_insert_attachment($args,$file){global $G; $id=$G['next']++; $G['posts'][$id]=['type'=>'attachment','mime'=>$args['post_mime_type'],'file'=>$file,'title'=>$args['post_title']]; return $id;}
function wp_remote_post($url,$args){$ch=curl_init($url);curl_setopt_array($ch,[CURLOPT_POST=>1,CURLOPT_RETURNTRANSFER=>1,CURLOPT_TIMEOUT=>$args['timeout'],CURLOPT_HTTPHEADER=>array_map(fn($k,$v)=>"$k: $v",array_keys($args['headers']),$args['headers']),CURLOPT_POSTFIELDS=>$args['body']]);$b=curl_exec($ch);$e=curl_error($ch);$c=curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);return $b===false?new WP_Error('http_request_failed',$e):['code'=>$c,'body'=>$b];}
function wp_remote_retrieve_response_code($r){return $r['code'];} function wp_remote_retrieve_body($r){return $r['body'];}
class AKS_Core_Rest_Api { static function can_write(){return true;} }
function str_starts_with_x(){}
require getenv('PLUGIN_DIR').'/includes/class-svg-converter.php';

$pass=0;$fail=0;
function check($name,$cond,$extra=''){global $pass,$fail; if($cond){$pass++;echo "  PASS  $name\n";}else{$fail++;echo "  FAIL  $name $extra\n";}}

echo "== Sanitizer (pure) ==\n";
$hostile = file_get_contents(getenv('HOSTILE_FILE'));
$r = AKS_Core_Svg_Converter::sanitize_svg($hostile);
check('hostile svg accepted after cleaning', is_array($r), is_wp_error($r)?$r->get_error_message():'');
if(is_array($r)){ $o=$r['svg']; echo "      sanitized: ".preg_replace('/\s+/',' ',$o)."\n";
  check('no <script>', stripos($o,'<script')===false);
  check('no foreignObject', stripos($o,'foreignObject')===false);
  check('no onload/onclick', !preg_match('/\son(load|click)=/i',$o));
  check('no javascript:', stripos($o,'javascript:')===false);
  check('no external host evil.example', stripos($o,'evil.example')===false);
  check('no @import', stripos($o,'@import')===false);
  check('no <animate>', stripos($o,'<animate')===false);
  check('internal use kept', strpos($o,'id="ok-use"')!==false);
  check('external use removed', strpos($o,'sprite.svg')===false);
  check('local gradient url(#g) kept', strpos($o,'.b{fill:url(#g)}')!==false);
  check('has viewBox', strpos($o,'viewBox="0 0 100 100"')!==false);
}
$d = AKS_Core_Svg_Converter::sanitize_svg('<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/passwd">]><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"><text>&x;</text></svg>');
check('DOCTYPE/ENTITY rejected', is_wp_error($d) && $d->get_error_code()==='aks_svg_unsafe');
check('truncated svg rejected', is_wp_error(AKS_Core_Svg_Converter::sanitize_svg('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"><g><rect/>')));
check('no viewBox/size rejected', is_wp_error(AKS_Core_Svg_Converter::sanitize_svg('<svg xmlns="http://www.w3.org/2000/svg"><rect width="1" height="1"/></svg>')));
check('non-svg root rejected', is_wp_error(AKS_Core_Svg_Converter::sanitize_svg('<html xmlns="http://www.w3.org/1999/xhtml"/>')));
$big = AKS_Core_Svg_Converter::sanitize_svg('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1">'.str_repeat('<g/>',1400000).'</svg>');
check('>5MB rejected', is_wp_error($big));
$ok = AKS_Core_Svg_Converter::sanitize_svg('<svg width="200" height="100"><rect id="a" width="1" height="1"/></svg>');
check('missing xmlns repaired + viewBox derived', is_array($ok) && strpos($ok['svg'],'viewBox="0 0 200 100"')!==false && strpos(explode('>',$ok['svg'])[0],' width=')===false, is_wp_error($ok)?$ok->get_error_message():'');
check('extract_svg finds block in markdown', !is_wp_error(AKS_Core_Svg_Converter::extract_svg("text ```svg\n<svg><g/></svg>\n``` end")));
check('extract_svg errors without svg', is_wp_error(AKS_Core_Svg_Converter::extract_svg('no svg here')));

echo "== Config / not configured ==\n";
check('not configured by default', !AKS_Core_Svg_Converter::is_configured());
$e = AKS_Core_Svg_Converter::create_job_handler(new WP_REST_Request(['source_attachment_id'=>1]));
check('create job -> aks_svg_not_configured (503)', is_wp_error($e) && $e->get_error_code()==='aks_svg_not_configured' && $e->d['status']===503);

echo "== Preprocessing ==\n";
$img = imagecreatetruecolor(300,600); imagesavealpha($img,true); imagealphablending($img,false);
imagefill($img,0,0,imagecolorallocatealpha($img,0,0,0,127)); imagealphablending($img,true);
imagefilledellipse($img,150,300,200,400,imagecolorallocate($img,200,30,30));
ob_start(); imagepng($img); $png=ob_get_clean();
$src="$UP/source.png"; file_put_contents($src,$png);
$G['posts'][5]=['type'=>'attachment','mime'=>'image/png','file'=>$src,'title'=>'Hero'];
$G['posts'][6]=['type'=>'attachment','mime'=>'image/svg+xml','file'=>$src,'title'=>'Nope'];
$du = AKS_Core_Svg_Converter::prepare_image_bytes($png);
$out = imagecreatefromstring(base64_decode(explode(',',$du)[1]));
check('prepared image is 2048x2048', imagesx($out)===2048 && imagesy($out)===2048);
$corner = imagecolorsforindex($out, imagecolorat($out,5,1024)); $mid = imagecolorsforindex($out, imagecolorat($out,1024,1024)); $topInside=imagecolorsforindex($out, imagecolorat($out,1024+ -400,50));
check('side padding is gray 127', $corner['red']===127 && $corner['green']===127);
check('subject preserved (red center)', $mid['red']>150 && $mid['green']<80);
// transparent area inside the 300x600 frame becomes white, not black
$tp = imagecolorsforindex($out, imagecolorat($out, 1024-500, 120)); // inside scaled image, transparent corner area
check('transparent pixels composited on white', $tp['red']>240 && $tp['green']>240 && $tp['blue']>240, json_encode($tp));
check('SVG source rejected', is_wp_error(AKS_Core_Svg_Converter::check_source_attachment(6)));

echo "== End-to-end against mock endpoint ==\n";
$G['opts']=['aks_svg_base_url'=>'http://127.0.0.1:4546/v1','aks_svg_model'=>'Unlimited-SVG','aks_svg_timeout'=>60];
foreach (['sk-svg-valid'=>'completed','sk-svg-hostile'=>'completed','sk-svg-doctype'=>'failed','sk-svg-truncated'=>'failed','sk-svg-nosvg'=>'failed','sk-svg-500'=>'failed','sk-wrong'=>'failed'] as $key=>$expect){
  $G['opts']['aks_svg_api_key']=$key;
  $resp = AKS_Core_Svg_Converter::create_job_handler(new WP_REST_Request(['source_attachment_id'=>5,'target'=>'character']));
  $job=$resp->data['data']; $queued = $job['status']==='queued' && $resp->status===202 && count($G['events'])>0;
  AKS_Core_Svg_Converter::run_job($job['id']);
  $j=AKS_Core_Svg_Converter::get_job_handler(new WP_REST_Request(['id'=>$job['id']]))->data['data'];
  check("$key: queued(202) then $expect", $queued && $j['status']===$expect, "status={$j['status']} err={$j['error']}");
  if($j['status']==='failed') echo "      error: {$j['error']}\n";
  if($j['status']==='completed'){
    $id=$j['result']['attachment_id'];
    check("$key: stored as sanitized svg attachment", AKS_Core_Svg_Converter::is_sanitized_svg($id) && file_exists($G['posts'][$id]['file']));
    if($key==='sk-svg-valid'){ copy($G['posts'][$id]['file'], getenv('OUT_SVG')); echo "      layers: ".implode(',',$j['result']['layers'])." elements={$j['result']['elements']} bytes={$j['result']['bytes']}\n"; }
  }
}
check('job lookup rejects bad id', AKS_Core_Svg_Converter::get_job_handler(new WP_REST_Request(['id'=>'../../etc/passwd']))->get_error_code()==='aks_not_found');
$G['opts']['aks_svg_api_key']='sk-svg-valid';
$t=AKS_Core_Svg_Converter::test_connection();
check('test_connection ok', is_array($t) && $t['elements']>0, is_wp_error($t)?$t->get_error_message():'');
$G['opts']['aks_svg_model']='Wrong-Name';
$t=AKS_Core_Svg_Converter::test_connection();
check('wrong model name -> aks_svg_model_not_found', is_wp_error($t) && $t->get_error_code()==='aks_svg_model_not_found');
$G['opts']['aks_svg_base_url']='http://127.0.0.1:1/v1'; $G['opts']['aks_svg_model']='Unlimited-SVG';
$t=AKS_Core_Svg_Converter::test_connection();
check('unreachable endpoint -> aks_svg_network', is_wp_error($t) && $t->get_error_code()==='aks_svg_network');
echo "\n$pass passed, $fail failed\n"; exit($fail?1:0);
