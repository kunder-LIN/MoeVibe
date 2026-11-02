// Loopback-only UI inspection. Synthetic credentials stay in the excluded fixture.
const fs=require('node:fs/promises'), path=require('node:path');
const {chromium}=require(process.env.MOEVIBE_PLAYWRIGHT);
(async()=>{
 const root=path.resolve(__dirname,'..'),latest=JSON.parse(await fs.readFile(path.join(root,'.cache/wordpress-native/latest.json'))),run=process.env.MOEVIBE_NATIVE_RUN||latest.run;
 const state=JSON.parse(await fs.readFile(path.join(run,'state.json'))),ids=JSON.parse(await fs.readFile(path.join(run,'editor-fixture.json')));
 if(new URL(state.url).hostname!=='127.0.0.1'||!run.startsWith(path.join(root,'.cache')))throw Error('Only synthetic loopback fixtures allowed');
 const browser=await chromium.launch({executablePath:process.env.MOEVIBE_CHROMIUM,headless:true});
 try{
  const context=await browser.newContext({storageState:path.join(run,'browser-state.json'),ignoreHTTPSErrors:true});
  await context.route('**/*',route=>new URL(route.request().url()).origin===state.url?route.continue():route.abort());
  const page=await context.newPage();await page.goto(state.url+'/wp-admin/post.php?post='+ids.post_id+'&action=edit');await page.waitForTimeout(2500);
  console.log('BUTTONS',await page.getByRole('button').evaluateAll(nodes=>nodes.map(n=>({name:n.getAttribute('aria-label')||n.textContent,id:n.id})))); console.log('FRAMES',page.frames().map(f=>({name:f.name(),url:f.url()}))); for(const frame of page.frames()){console.log('FRAME_EDITABLES',await frame.locator('[contenteditable],textarea').evaluateAll(nodes=>nodes.map(n=>({label:n.getAttribute('aria-label'),role:n.getAttribute('role'),text:n.textContent,tag:n.tagName}))));}
  console.log('EDITABLES',await page.locator('[contenteditable],textarea,input[type=text]').evaluateAll(nodes=>nodes.map(n=>({tag:n.tagName,label:n.getAttribute('aria-label'),name:n.name,id:n.id,placeholder:n.getAttribute('placeholder')}))));
  await page.goto(state.url+'/wp-admin/admin.php?page=wpcf7&post='+ids.form_id+'&action=edit');
  console.log('FORM_BUTTONS',await page.locator('button,input[type=submit]').evaluateAll(nodes=>nodes.map(n=>({label:n.getAttribute('aria-label')||n.textContent||n.value,id:n.id,name:n.name}))));
  
 }finally{await browser.close();}
})().catch(e=>{console.error(e.message);process.exitCode=1;});
