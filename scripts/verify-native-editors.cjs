// Real editor saves against a disposable local WordPress. No public-site access.
const fs=require('node:fs/promises'),path=require('node:path');
const {chromium}=require(process.env.MOEVIBE_PLAYWRIGHT);
(async()=>{
 const root=path.resolve(__dirname,'..'),latest=JSON.parse(await fs.readFile(path.join(root,'.cache/wordpress-native/latest.json'))),run=process.env.MOEVIBE_NATIVE_RUN||latest.run;
 const state=JSON.parse(await fs.readFile(path.join(run,'state.json'))),ids=JSON.parse(await fs.readFile(path.join(run,'editor-fixture.json')));
 if(new URL(state.url).hostname!=='127.0.0.1'||!run.startsWith(path.join(root,'.cache')))throw Error('Only synthetic loopback fixtures allowed');
 const report={scope:'Actual Gutenberg and CF7 browser edit/save/reopen/frontend on synthetic local WordPress',checks:[],production_touched:false,fixture:run};
 const check=(condition,label)=>{if(!condition)throw Error(label);report.checks.push(label);console.log('PASS:',label);};
 const browser=await chromium.launch({executablePath:process.env.MOEVIBE_CHROMIUM,headless:true});
 try{
  const context=await browser.newContext({storageState:path.join(run,'browser-state.json'),ignoreHTTPSErrors:true,viewport:{width:1440,height:1000}});
  await context.route('**/*',route=>{const u=route.request().url();return u.startsWith('blob:')||u.startsWith('data:')||new URL(u).origin===state.url?route.continue():route.abort();});
  const page=await context.newPage(),errors=[];page.on('pageerror',e=>errors.push(e.message));
  await page.goto(state.url+'/wp-admin/post.php?post='+ids.post_id+'&action=edit');
  const welcome=page.getByRole('button',{name:'Close',exact:true}).first();
  const saveDraft=page.getByRole('button',{name:'Save draft',exact:true});
  await Promise.race([welcome.waitFor({state:'visible',timeout:20000}),saveDraft.waitFor({state:'visible',timeout:20000})]);
  if(await welcome.isVisible())await welcome.click();
  const paragraph=page.frameLocator('iframe[name="editor-canvas"]').getByRole('document',{name:'Block: Paragraph'});
  await paragraph.waitFor();check((await paragraph.innerText()).includes('Synthetic adapter paragraph.'),'Gutenberg loads content created through the MoeVibe adapter');
  await paragraph.fill('Synthetic visual editor roundtrip passed.');
  const save=saveDraft;await save.waitFor({timeout:20000});
  const responsePromise=page.waitForResponse(r=>r.request().method()==='POST'&&decodeURIComponent(r.url()).includes('/wp/v2/pages/'+ids.post_id),{timeout:20000});
  await save.click();const response=await responsePromise;check(response.ok(),'Native Gutenberg saves through the real WordPress API');
  await page.reload();await paragraph.waitFor();check((await paragraph.innerText())==='Synthetic visual editor roundtrip passed.','Reopened native editor preserves the saved paragraph');
  await page.goto(state.url+'/?page_id='+ids.post_id+'&preview=true');check((await page.locator('body').innerText()).includes('Synthetic visual editor roundtrip passed.'),'Authenticated frontend preview renders the saved Gutenberg content');
  await page.goto(state.url+'/wp-admin/admin.php?page=wpcf7&post='+ids.form_id+'&action=edit');
  const form=page.locator('#wpcf7-form');check((await form.inputValue()).includes('Synthetic adapter footer.'),'Native CF7 editor loads the adapter-written template');
  const original=await form.inputValue();await form.fill(original+'\n<p>Synthetic browser form roundtrip passed.</p>');
  await Promise.all([page.waitForNavigation(),page.getByRole('button',{name:'Save',exact:true}).first().click()]);
  check((await page.locator('#wpcf7-form').inputValue()).includes('Synthetic browser form roundtrip passed.'),'CF7 saves the modified template through its native admin form');
  await page.reload();check((await page.locator('#wpcf7-form').inputValue()).includes('Synthetic browser form roundtrip passed.'),'CF7 native editor reopens the exact saved template');
  if(ids.form_page_id){await page.goto(state.url+'/?page_id='+ids.form_page_id+'&preview=true');check((await page.locator('body').innerText()).includes('Synthetic browser form roundtrip passed.')&&await page.locator('.wpcf7 form').count()===1,'CF7 frontend renders the saved template with native form fields');}
  await page.goto(state.url+'/wp-admin/admin.php?page=moeart-site-bridge&tab=environment');
  check(await page.getByRole('heading',{name:'設定引導',exact:true}).count()===1,'Owner environment setup guide renders in native WordPress');
  const capacity=page.locator('input[name="media_bytes"]');check((await capacity.inputValue())==='16','Capacity setting displays readable MiB values');
  await capacity.fill('8');await Promise.all([page.waitForNavigation(),page.getByRole('button',{name:'儲存容量設定',exact:true}).click()]);
  await page.goto(state.url+'/wp-admin/admin.php?page=moeart-site-bridge&tab=environment');check((await capacity.inputValue())==='8','Owner capacity change survives an actual authenticated save and reload');
  await capacity.fill('16');await Promise.all([page.waitForNavigation(),page.getByRole('button',{name:'儲存容量設定',exact:true}).click()]);
  check(errors.length===0,'No browser JavaScript exceptions during native editor and settings workflows');
  report.passed=report.checks.length;report.checked_at=new Date().toISOString();
  await fs.writeFile(path.join(root,'docs/evidence/native-editors.json'),JSON.stringify(report,null,2)+'\n');
 }finally{await browser.close();}
})().catch(e=>{console.error(e.message);process.exitCode=1;});
