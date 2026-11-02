<?php
// Public package integrity and connection prompt contracts; no database or remote access.
if(PHP_SAPI!=='cli'){exit;}
define('ABSPATH',__DIR__.'/');
require dirname(__DIR__).'/includes/store.php';
final class MoeVibe_HTTP { public static function endpoint(){return $GLOBALS['endpoint'];} }
function wp_parse_url($value){return parse_url($value);}
function wp_json_encode($value,$flags=0){return json_encode($value,$flags);}
$root=dirname(__DIR__,2);$temp=$root.'/.cache/codex-bundle-contract-'.bin2hex(random_bytes(6));
mkdir($temp.'/includes',0777,true);mkdir($temp.'/downloads');
foreach(array('cli','codex')as $name){copy(dirname(__DIR__).'/includes/'.$name.'.php',$temp.'/includes/'.$name.'.php');require $temp.'/includes/'.$name.'.php';}
copy(dirname(__DIR__).'/downloads/moevibe-codex.zip',$temp.'/downloads/moevibe-codex.zip');
$original=file_get_contents(dirname(__DIR__).'/downloads/codex-manifest.json');file_put_contents($temp.'/downloads/codex-manifest.json',$original);
$checks=array();function check($ok,$label){global $checks;if(!$ok){throw new RuntimeException($label);}$checks[]=$label;}
check(MoeVibe_Codex::package()!==null,'Valid paired desktop package is available for download');
foreach(array('schema_version'=>2,'version'=>'0.0.0','sha256'=>str_repeat('0',64),'bytes'=>0)as $field=>$value){
    $data=json_decode($original,true);$data[$field]=$value;file_put_contents($temp.'/downloads/codex-manifest.json',json_encode($data));
    check(MoeVibe_Codex::package()===null,'Reject mismatched Codex bundle '.$field);
}
foreach(array('{broken','[]','null',json_encode(array('schema_version'=>1,'version'=>MoeVibe_Store::VERSION,'sha256'=>array())))as $index=>$data){
    file_put_contents($temp.'/downloads/codex-manifest.json',$data);check(MoeVibe_Codex::package()===null,'Malformed Codex manifest fails closed '.$index);
}
file_put_contents($temp.'/downloads/codex-manifest.json',$original);file_put_contents($temp.'/downloads/moevibe-codex.zip','truncated');
check(MoeVibe_Codex::package()===null,'Corrupt Codex ZIP is not advertised as valid');
$GLOBALS['endpoint']='https://example.test/subdirectory/mcp';$prompts=MoeVibe_Codex::prompts();
check(count($prompts)===3,'Three connection purposes are available');
$alias=MoeVibe_CLI::commands('codex')['alias'];
foreach($prompts as $mode=>$prompt){check(str_contains($prompt,$GLOBALS['endpoint'])&&str_contains($prompt,$alias)&&str_contains($prompt,$mode),'Codex prompt retains subdirectory, shared CLI alias and purpose '.$mode);}
$GLOBALS['endpoint']='https://user:secret@example.test/mcp';check(MoeVibe_Codex::prompts()===null,'No connection prompt exposes embedded credentials');
echo json_encode(array('version'=>MoeVibe_Store::VERSION,'passed'=>count($checks),'checks'=>$checks),JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES);
