import test from 'node:test';
import assert from 'node:assert/strict';
import { mkdtemp, writeFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { createHash } from 'node:crypto';
import { uploadPluginPackage } from '../lib/plugin-upload.mjs';
const sha = data => createHash('sha256').update(data).digest('hex');
async function fixture(t) {
  const dir=await mkdtemp(join(tmpdir(),'moevibe-upload-')); t.after(()=>rm(dir,{recursive:true,force:true}));
  const bytes=Buffer.alloc(200000,17), path=join(dir,'synthetic.zip'); await writeFile(path,bytes);
  return {path,bytes,args:{path,plugin:'synthetic/main.php',sha256:sha(bytes),request_id:'synthetic-upload-01'}};
}
test('ZIP upload verifies local bytes and binds every chunk to stable identities without installing', async t=>{
  const f=await fixture(t),calls=[];
  const client={call:async(name,args)=>{calls.push({name,args});return {status:'succeeded',result:name==='begin_plugin_package_upload'?{upload_id:'upload1',chunk_bytes:98304}:name==='finish_plugin_package_upload'?{data:{package_id:'package1'},revision:'abc'}:{received_bytes:args.offset+Buffer.from(args.data_base64,'base64').length}};}};
  const result=await uploadPluginPackage(client,f.args);
  assert.equal(result.installed,false); assert.equal(result.result.data.package_id,'package1');
  assert.deepEqual(calls.slice(1,-1).map(c=>c.args.offset),[0,98304,196608]);
  assert.deepEqual(Buffer.concat(calls.slice(1,-1).map(c=>Buffer.from(c.args.data_base64,'base64'))),f.bytes);
  for(const c of calls.slice(1,-1)) assert.equal(c.args.sha256,sha(Buffer.from(c.args.data_base64,'base64')));
  const ids=calls.map(c=>c.args.request_id);calls.length=0;await uploadPluginPackage(client,f.args);assert.deepEqual(calls.map(c=>c.args.request_id),ids);
  assert.ok(calls.every(c=>!c.name.startsWith('update_')));
});
test('Changed ZIP is rejected before network and pending or unknown chunk stops the upload', async t=>{
  const f=await fixture(t);await assert.rejects(uploadPluginPackage({call:()=>assert.fail('no network')},{...f.args,sha256:'0'.repeat(64)}),e=>e.status==='invalid_input');
  for(const status of ['pending','unknown']){
    const calls=[];const result=await uploadPluginPackage({call:async(name)=>{calls.push(name);return name==='begin_plugin_package_upload'?{status:'succeeded',result:{upload_id:'upload1',chunk_bytes:98304}}:{status,operation_id:'op1'};}},f.args);
    assert.equal(result.status,status);assert.equal(result.operation_id,'op1');assert.deepEqual(calls,['begin_plugin_package_upload','append_plugin_package_upload']);
  }
});
