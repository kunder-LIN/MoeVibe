// Native client discovery against the disposable, OAuth-protected PHP MCP.
// No LLM turn, persistent MCP settings, or production site is used.
import { spawn } from 'node:child_process';
import { mkdir, readFile, writeFile } from 'node:fs/promises';
import { createHash } from 'node:crypto';
import { once } from 'node:events';
import { resolve, join } from 'node:path';
import { createInterface } from 'node:readline';
import { Client } from '@modelcontextprotocol/sdk/client/index.js';
import { StreamableHTTPClientTransport } from '@modelcontextprotocol/sdk/client/streamableHttp.js';

const root=resolve(import.meta.dirname,'..');
const latest=JSON.parse(await readFile(join(root,'.cache/wordpress-native/latest.json'),'utf8'));
const fixture=JSON.parse(await readFile(join(latest.run,'state.json'),'utf8'));
const version=(await readFile(join(root,'wordpress/moeart-site-bridge.php'),'utf8')).match(/^ \* Version: (.+)$/m)[1];
const codex=join(process.env.APPDATA,'npm/node_modules/@openai/codex/node_modules/@openai/codex-win32-x64/vendor/x86_64-pc-windows-msvc/bin/codex.exe');
const claude=join(process.env.USERPROFILE,'.local/bin/claude.exe');
const env={...process.env,MOEVIBE_TEST_BEARER:fixture.access_token,CLAUDE_CONFIG_DIR:join(latest.run,'claude-profile-'+Date.now()),CLAUDE_CODE_DISABLE_NONESSENTIAL_TRAFFIC:'1',NODE_EXTRA_CA_CERTS:join(latest.run,'ca.pem'),SSL_CERT_FILE:join(latest.run,'ca.pem')};
const files=[join(process.env.USERPROFILE,'.codex/config.toml'),join(process.env.USERPROFILE,'.claude.json')];
const hashes=()=>Promise.all(files.map(async p=>{try{return createHash('sha256').update(await readFile(p)).digest('hex')}catch(e){if(e.code==='ENOENT')return null;throw e}}));
const before=await hashes();
const override=`mcp_servers={moevibe={url="${fixture.url}/mcp",bearer_token_env_var="MOEVIBE_TEST_BEARER"}}`;
async function command(file,args){
  const child=spawn(file,args,{cwd:latest.run,env,windowsHide:true,stdio:['ignore','pipe','pipe']});let stdout='',stderr='';
  child.stdout.on('data',d=>stdout+=d);child.stderr.on('data',d=>stderr+=d);const timer=setTimeout(()=>child.kill(),45000);
  const [code]=await once(child,'exit');clearTimeout(timer);if(code!==0)throw new Error('Native client command failed: '+stderr.slice(-500));return stdout;
}
let child;
const report={checkedAt:new Date().toISOString(),scope:'Native clients using a synthetic OAuth token against the actual PHP WordPress MCP over local HTTPS. OAuth owner flow is verified separately. No LLM turn or Claude Desktop cloud test.',clients:{}};
try{
  const listed=JSON.parse(await command(codex,['mcp','list','--json','-c',override]));
  if(listed.some(x=>!/^[A-Za-z0-9_-]+$/.test(x.name)))throw new Error('Unsupported configuration name');
  const overrides=['-c',override,...listed.filter(x=>x.name!=='moevibe').flatMap(x=>['-c',`mcp_servers.${x.name}=${x.transport?.type==='stdio'?'{enabled=false,command="moevibe-disabled-check"}':`{enabled=false,url="${fixture.url}/disabled"}`}`])];
  const effective=JSON.parse(await command(codex,['mcp','list','--json',...overrides]));
  if(effective.filter(x=>x.enabled!==false).some(x=>x.name!=='moevibe'))throw new Error('Unrelated server enabled');
  child=spawn(codex,['app-server','--stdio',...overrides,'-c','plugins={}','-c','analytics.enabled=false'],{cwd:latest.run,env,windowsHide:true,stdio:['pipe','pipe','pipe']});
  const pending=new Map();let sequence=0;const lines=createInterface({input:child.stdout});
  lines.on('line',line=>{try{const m=JSON.parse(line),p=pending.get(m.id);if(p){pending.delete(m.id);clearTimeout(p.timer);m.error?p.reject(new Error('Codex RPC failed')):p.resolve(m.result)}}catch{}});
  child.stderr.on('data',()=>{});
  const rpc=(method,params)=>new Promise((resolve,reject)=>{const id=++sequence,timer=setTimeout(()=>{pending.delete(id);reject(new Error('Codex '+method+' timeout'))},40000);pending.set(id,{resolve,reject,timer});child.stdin.write(JSON.stringify({id,method,params})+'\n')});
  await rpc('initialize',{clientInfo:{name:'moevibe_wordpress_verification',title:'MoeVibe PHP MCP verification',version:'0.3.0'},capabilities:{experimentalApi:true}});
  child.stdin.write(JSON.stringify({method:'initialized'})+'\n');
  const inventory=await rpc('mcpServerStatus/list',{serverName:'moevibe',detail:'toolsAndAuthOnly'});
  const names=Object.values(inventory.data?.find(x=>x.name==='moevibe')?.tools??{}).map(x=>x.name).sort();
  if(!names.includes('scaffold_code')||!names.includes('create_content')||names.includes('deploy_code')) throw new Error('Codex effective tool discovery mismatch');
  report.clients.codex={version:(await command(codex,['--version'])).trim(),tools:names};
  const ephemeral=await rpc('thread/start',{cwd:latest.run,ephemeral:true});
  const call=await rpc('mcpServer/tool/call',{threadId:ephemeral.thread.id,server:'moevibe',tool:'inspect_site',arguments:{}});
  if(call.isError||JSON.parse(call.content.find(c=>c.type==='text').text).moevibe_version!==version)throw new Error('Codex actual MCP call failed');
  report.clients.codex.actualToolCall='inspect_site';
  await command(claude,['mcp','add-json','--scope','user','moevibe',JSON.stringify({type:'http',url:fixture.url+'/mcp',headers:{Authorization:'Bearer ${MOEVIBE_TEST_BEARER}'}})]);
  if(!/Connected/i.test(await command(claude,['mcp','get','moevibe'])))throw new Error('Claude Code failed HTTPS MCP connection');
  report.clients.claudeCode={version:(await command(claude,['--version'])).trim(),health:'Connected'};
  // This process must be launched with NODE_EXTRA_CA_CERTS set for the fixture.
  const client=new Client({name:'moevibe-sdk-verification',version:'0.3.0'});
  const transport=new StreamableHTTPClientTransport(new URL(fixture.url+'/mcp'),{requestInit:{headers:{Authorization:'Bearer '+fixture.access_token}}});
  await client.connect(transport);
  const sdkNames=(await client.listTools()).tools.map(t=>t.name).sort();if(JSON.stringify(sdkNames)!==JSON.stringify(names))throw new Error('SDK tools mismatch');
  const info=await client.callTool({name:'site_info',arguments:{}});
  if(info.isError||JSON.parse(info.content[0].text).draft_only)throw new Error('SDK tool call or management policy mismatch');
  report.clients.officialSdk={initialized:true,tools:names.length,siteInfoRead:true};await client.close();
  report.userConfigUnchanged=JSON.stringify(before)===JSON.stringify(await hashes());
  if(!report.userConfigUnchanged)throw new Error('User settings unexpectedly changed');
  await mkdir(join(root,'docs/evidence'),{recursive:true});
  await writeFile(join(root,`docs/evidence/wordpress-clients-${version}.json`),JSON.stringify(report,null,2)+'\n');
  console.log(JSON.stringify(report,null,2));
}finally{child?.kill()}
