<?php
// CLI-only contract tests. Copies only public release files into a fresh local fixture.
if (PHP_SAPI!=='cli') { exit; }
define('ABSPATH',__DIR__.'/');
require dirname(__DIR__).'/includes/store.php';
final class MoeVibe_HTTP { public static function endpoint(){return $GLOBALS['endpoint'];} }
function wp_parse_url($value){return parse_url($value);}
function wp_json_encode($value,$flags=0){return json_encode($value,$flags);}
$root=dirname(__DIR__,2);$temp=$root.'/.cache/cli-bundle-contract-'.bin2hex(random_bytes(6));
mkdir($temp.'/includes',0777,true);mkdir($temp.'/downloads');
copy(dirname(__DIR__).'/includes/cli.php',$temp.'/includes/cli.php');
copy(dirname(__DIR__).'/downloads/moevibe-cli.zip',$temp.'/downloads/moevibe-cli.zip');
$original=file_get_contents(dirname(__DIR__).'/downloads/manifest.json');
file_put_contents($temp.'/downloads/manifest.json',$original);
require $temp.'/includes/cli.php';
$checks=array();
function check($ok,$label){global $checks;if(!$ok){throw new RuntimeException($label);}$checks[]=$label;}
check(MoeVibe_CLI::package()!==null,'Valid version, size and hash allow the bundled download');
foreach(array('schema_version'=>2,'version'=>'0.3.0','sha256'=>str_repeat('0',64),'bytes'=>0)as $field=>$value){
    $data=json_decode($original,true);$data[$field]=$value;file_put_contents($temp.'/downloads/manifest.json',json_encode($data));
    check(MoeVibe_CLI::package()===null,'Reject mismatched bundle '.$field);
}
foreach(array('{broken','[]','null',json_encode(array('schema_version'=>1,'version'=>MoeVibe_Store::VERSION,'sha256'=>array())))as $index=>$data){
    file_put_contents($temp.'/downloads/manifest.json',$data);check(MoeVibe_CLI::package()===null,'Malformed manifest fails closed '.$index);
}
file_put_contents($temp.'/downloads/manifest.json',$original);
file_put_contents($temp.'/downloads/moevibe-cli.zip','truncated');
check(MoeVibe_CLI::package()===null,'Truncated ZIP cannot be offered as a valid release');
foreach(array('http://example.test/mcp','https://owner:secret@example.test/mcp','https://example.test/mcp?token=secret','https://example.test/mcp#token','https://example.test/other',"https://example.test/\nmcp")as $index=>$url){
    $GLOBALS['endpoint']=$url;check(MoeVibe_CLI::commands()===null,'Unsafe or invalid endpoint rejected '.$index);
}
$GLOBALS['endpoint']='https://example.test/subdirectory/mcp';$commands=MoeVibe_CLI::commands();
check(str_contains($commands['login'],"--url 'https://example.test/subdirectory/mcp'"),'WordPress subdirectory is preserved in the login command');
check(MoeVibe_CLI::commands()===$commands,'Same endpoint yields stable commands and alias');
check(array_keys($commands['profiles'])===array('read-only','content','management','developer','full-access'),'CLI page provides all five purpose login commands including full access');
check(str_contains($commands['profiles']['developer'],"--profile 'developer'")&&!str_contains($commands['profiles']['developer'],'--scopes'),'Developer login requests one profile without conflicting manual scopes');
check(str_contains($commands['profiles']['full-access'],"--profile 'full-access'")&&!str_contains($commands['profiles']['full-access'],'--scopes'),'Highest access login requests its explicit profile');
check(json_decode($commands['mcp'],true)['mcpServers']['moevibe']['args'][4]===$commands['alias'],'MCP configuration shares the CLI alias');
$GLOBALS['endpoint']="https://example.test/it's/mcp";$quoted=MoeVibe_CLI::commands();
check(str_contains($quoted['login'],"--url 'https://example.test/it''s/mcp'"),'Apostrophe is escaped as a PowerShell single-quoted literal');
echo json_encode(array('version'=>MoeVibe_Store::VERSION,'passed'=>count($checks),'checks'=>$checks,'quoted_command'=>$quoted['login']),JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES);
