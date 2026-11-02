// Actual owner form clicks against a disposable WordPress fixture only.
const fs=require('node:fs/promises'),path=require('node:path');
const {chromium}=require(process.env.MOEVIBE_PLAYWRIGHT);
(async()=>{
 const root=path.resolve(__dirname,'..'),latest=JSON.parse(await fs.readFile(path.join(root,'.cache/wordpress-native/latest.json'))),run=latest.run;
 const state=JSON.parse(await fs.readFile(path.join(run,'state.json'))),draft=JSON.parse(await fs.readFile(path.join(run,'draft-ui-fixture.json')));
 if(new URL(state.url).hostname!=='127.0.0.1'||!run.startsWith(path.join(root,'.cache/wordpress-native')))throw Error('Only local synthetic fixtures are permitted');
 const version=(await fs.readFile(path.join(root,'wordpress/moeart-site-bridge.php'),'utf8')).match(/^ \* Version: (.+)$/m)[1];
 const report={scope:'Actual native WordPress owner draft diff, trash, restore and CSRF forms',version,fixture:run,checks:[],production_touched:false};
 const check=(ok,name)=>{if(!ok)throw Error(name);report.checks.push(name);console.log('PASS:',name);};
 const browser=await chromium.launch({headless:true,executablePath:process.env.MOEVIBE_CHROMIUM});
 try{
  const context=await browser.newContext({storageState:path.join(run,'browser-state.json'),ignoreHTTPSErrors:true,viewport:{width:1440,height:1000}});
  await context.route('**/*',route=>{const u=route.request().url();return u.startsWith('data:')||u.startsWith('blob:')||new URL(u).origin===state.url?route.continue():route.abort();});
  const page=await context.newPage(),errors=[];page.on('pageerror',e=>errors.push(e.message));
  const url=state.url+'/wp-admin/admin.php?page=moeart-site-bridge&tab=development&workspace='+encodeURIComponent(draft.id)+'&file=README.md';
  await page.goto(url);
  const card=page.locator('[data-workspace="'+draft.id+'"]');
  check(await page.getByRole('heading',{name:'程式草稿',exact:true}).count()===1,'Native owner page exposes the draft workflow');
  check((await card.locator('.mv-diff pre').last().innerText())===draft.text,'Source comparison displays the exact proposed text');
  check(await page.evaluate(()=>window.moevibeDraftInjected===undefined),'Candidate script text remains escaped and never executes in owner UI');
  const revision=await card.locator('input[name="revision"]').inputValue();
  const nonce=await card.locator('input[name="_wpnonce"]').inputValue();
  const reject=await context.request.post(state.url+'/wp-admin/admin-post.php',{form:{action:'moevibe_control',command:'workspace_trash',id:draft.id,revision,_wpnonce:'invalid'},maxRedirects:0});
  check(reject.status()===403,'Draft trash rejects invalid CSRF tokens');
  const cross=await context.request.post(state.url+'/wp-admin/admin-post.php',{headers:{origin:'https://attacker.invalid'},form:{action:'moevibe_control',command:'workspace_trash',id:draft.id,revision,_wpnonce:nonce},maxRedirects:0});
  check(cross.status()===403,'Draft trash rejects cross-origin requests with a valid token');
  await Promise.all([page.waitForNavigation(),card.getByRole('button',{name:'移到垃圾桶',exact:true}).click()]);
  check(new URL(page.url()).searchParams.get('tab')==='development','Owner trash returns to the draft page');
  check((await card.locator('.mv-pill').innerText())==='垃圾桶','Actual owner submit moves the draft to trash');
  const stale=await context.request.post(state.url+'/wp-admin/admin-post.php',{form:{action:'moevibe_control',command:'workspace_restore',id:draft.id,revision,_wpnonce:nonce},maxRedirects:0});
  check(stale.status()===400,'A stale browser revision cannot restore a newer draft state');
  await Promise.all([page.waitForNavigation(),card.getByRole('button',{name:'恢復草稿',exact:true}).click()]);
  check((await card.locator('.mv-pill').innerText())==='編輯中','Owner can restore the retained draft');
  await page.goto(url);
  check((await card.locator('.mv-diff pre').last().innerText())===draft.text,'Restored draft preserves exact source for review');
  for(const width of [1440,390]){
   await page.setViewportSize({width,height:1000});
   check(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth),'Draft differences fit '+width+' pixels');
   await page.screenshot({path:path.join(run,'drafts-'+width+'.png'),fullPage:true});
  }
  check(errors.length===0,'Draft workflow has no browser script exceptions');
  report.passed=report.checks.length;report.checked_at=new Date().toISOString();
  await fs.writeFile(path.join(root,'docs/evidence/workspace-drafts-browser-'+version+'.json'),JSON.stringify(report,null,2)+'\n');
 }finally{await browser.close();}
})().catch(e=>{console.error(e.message);process.exitCode=1;});
