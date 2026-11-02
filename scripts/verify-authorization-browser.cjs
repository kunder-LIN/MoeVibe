// Browser writes are confined to the disposable native WordPress fixture.
const { chromium } = require(process.argv[2]);
const fs = require('node:fs/promises'), path = require('node:path'), crypto = require('node:crypto');
(async () => {
 const root=path.resolve(__dirname,'..'), latest=JSON.parse(await fs.readFile(path.join(root,'.cache/wordpress-native/latest.json')));
 const cdp=JSON.parse(await fs.readFile(path.join(root,'.cache/ux-browser/latest.json'))), fixture=JSON.parse(await fs.readFile(path.join(latest.run,'admin-ux-fixture.json')));
 const out=path.join(root,'artifacts/ui-ux-discussion-20261016/browser');await fs.mkdir(out,{recursive:true});
 const report={scope:'Real Chromium on authenticated disposable WordPress; synthetic data only.',fixture:latest.run,checks:[],viewports:[],errors:0};
 const check=(ok,label)=>{if(!ok)throw new Error(label);report.checks.push(label);console.log('PASS: '+label);};
 const browser=await chromium.connectOverCDP(cdp.endpoint),context=await browser.newContext({storageState:path.join(latest.run,'browser-state.json'),ignoreHTTPSErrors:true,viewport:{width:1440,height:1000}});
 await context.route('**/*',route=>new URL(route.request().url()).origin===latest.url?route.continue():route.abort());
 const page=await context.newPage();page.on('pageerror',()=>report.errors++);
 const url=tab=>latest.url+'/wp-admin/admin.php?page=moeart-site-bridge&tab='+tab;
 const go=tab=>page.goto(url(tab),{waitUntil:'domcontentloaded'});
 const postClick=async locator=>Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),locator.click()]);
 try {
  await go('connections&view=archived');const reset=page.locator('#connection-'+fixture.inactive);
  if(await reset.count()){await reset.locator(':scope>summary').click();await postClick(reset.getByRole('button',{name:'還原顯示',exact:true}));}
  await go('connections');check(await page.locator('.mv-tabs>a').count()===6,'Six primary navigation entries render');
  check(await page.locator('details[data-connection][open]').count()===0,'All connections start collapsed');
  check(await page.locator('.mv-connection').count()<=12,'Connection list is paginated to at most twelve summaries');
  await page.screenshot({path:path.join(out,'connections-desktop.png'),scale:'css'});
  const first=page.locator('#connection-'+fixture.active), second=page.locator('.mv-connection').filter({hasText:'Claude・開發協作'});
  await first.locator(':scope>summary').focus();await page.keyboard.press('Enter');check(await first.getAttribute('open')!==null,'Keyboard Enter expands a connection');
  await second.locator(':scope>summary').click();check(await page.locator('details[data-connection][open]').count()===2,'Independent connections can remain open together');
  await first.locator('input[name="owner_label"]').fill('Codex・介面測試');
  check(await first.locator('.mv-dirty').isVisible(),'Unsaved edits show an indicator');
  await page.getByRole('button',{name:'全部收合',exact:true}).click();check(await page.locator('details[data-connection][open]').count()===0,'Collapse all closes every connection');
  await first.locator(':scope>summary').click();check(await first.locator('input[name="owner_label"]').inputValue()==='Codex・介面測試','Collapsing preserves unsaved input');
  await postClick(first.getByRole('button',{name:'儲存名稱',exact:true}));
  check(await first.getAttribute('open')!==null&&(await first.locator('summary strong').innerText())==='Codex・介面測試','Saving returns to the edited connection and persists its name');
  await first.locator('input[name="owner_label"]').fill('Codex・工作電腦');await postClick(first.getByRole('button',{name:'儲存名稱',exact:true}));
  await go('connections&view=inactive');
  let inactive=page.locator('#connection-'+fixture.inactive);
  while(await inactive.count()===0&&await page.getByRole('link',{name:'下一頁',exact:true}).count()){await page.getByRole('link',{name:'下一頁',exact:true}).click();}
  check(await inactive.count()===1,'Revoked record is discoverable in inactive pages');await inactive.locator(':scope>summary').click();
  await postClick(inactive.getByRole('button',{name:'封存紀錄',exact:true}));await go('connections&view=inactive');check(await inactive.count()===0,'Archive removes the record from inactive list');
  await go('connections&view=archived');inactive=page.locator('#connection-'+fixture.inactive);await inactive.locator(':scope>summary').click();
  check((await inactive.locator(':scope>summary').innerText()).includes('已撤銷'),'Archive retains revoked status');
  await postClick(inactive.getByRole('button',{name:'還原顯示',exact:true}));await go('connections&view=inactive');
  check(await page.locator('#connection-'+fixture.inactive).count()===1,'Unarchive returns the inactive record without reauthorization');
  await go('cli');await page.locator('#mv-cli-client').selectOption('claude');await page.locator('#mv-cli-purpose').selectOption('developer');
  check((await page.locator('#mv-cli-login').inputValue()).includes('--client claude')&&(await page.locator('#mv-cli-login').inputValue()).includes('--profile \'developer\''),'Claude full-development command uses its independent namespace');
  check((await page.locator('#mv-cli-mcp').inputValue()).includes('"claude"'),'MCP example uses the same Claude namespace');
  await page.locator('#mv-cli-client').selectOption('codex');check((await page.locator('#mv-cli-login').inputValue()).includes('--client codex'),'Switching to Codex updates the login namespace');
  await go('development&workspace='+fixture.workspace);check(await page.locator('.mv-workspace[open]').count()<=1,'Workspace detail opens only the selected draft');
  await page.screenshot({path:path.join(out,'workspace-desktop.png'),scale:'css'});
  for(const width of [1440,390,320]){
   await page.setViewportSize({width,height:width===1440?1000:844});
   for(const tab of ['overview','connections','approvals','activity','development','environment','cli']){
    await go(tab);const fit=await page.evaluate(()=>({width:innerWidth,scroll:document.documentElement.scrollWidth}));report.viewports.push({tab,...fit});
    check(fit.scroll<=fit.width,tab+' fits '+width+'px without page overflow');
   }
   await go('connections');await page.screenshot({path:path.join(out,'connections-'+width+'.png'),scale:'css'});
   await page.locator('.mv-connection>summary').first().click();const fit=await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth);
   check(fit,'Expanded connection fits '+width+'px');if(width===390)await page.screenshot({path:path.join(out,'connection-mobile-expanded.png'),scale:'css'});
  }
  // Real browser consent: a client requesting only read can receive more ONLY by explicit owner consent.
  await page.setViewportSize({width:1440,height:1000});
  const callback=latest.url+'/synthetic-client-callback';await page.route(callback+'**',route=>route.fulfill({contentType:'text/plain',body:'Synthetic client callback received.'}));
  const registration=await context.request.post(latest.url+'/moevibe/oauth/register',{data:{client_name:'ChatGPT・瀏覽器驗證',redirect_uris:[callback]}});check(registration.status()===201,'Synthetic browser client registers');const client=await registration.json();
  const verifier=crypto.randomBytes(48).toString('base64url');
  const q=new URLSearchParams({response_type:'code',client_id:client.client_id,redirect_uri:callback,scope:'read',state:crypto.randomBytes(16).toString('hex'),code_challenge:crypto.createHash('sha256').update(verifier).digest('base64url'),code_challenge_method:'S256',resource:latest.url+'/mcp'});
  await page.goto(latest.url+'/moevibe/oauth/authorize?'+q,{waitUntil:'domcontentloaded'});
  check(!(await page.locator('[data-expanded-consent]').isVisible()),'Additional consent is hidden for the original read-only selection');
  await page.locator('[data-profile="developer"]').click();check(await page.locator('[data-expanded-consent]').isVisible(),'Full development reveals explicit extra-permission consent');
  const chosen=await page.locator('input[name="scopes[]"]:checked:not(:disabled)').count();check(chosen>1,'Full development selects the actual available permission set');
  const consentUrl=page.url();await page.getByRole('button',{name:'核准這個連線',exact:true}).click();check(page.url()===consentUrl&&!(await page.locator('input[name="approve_expanded_scopes"]').isChecked()),'Browser blocks expanded authorization until owner confirms');
  await page.screenshot({path:path.join(out,'consent-desktop.png'),scale:'css'});
  await page.locator('input[name="approve_expanded_scopes"]').check();await postClick(page.getByRole('button',{name:'核准這個連線',exact:true}));
  const code=new URL(page.url()).searchParams.get('code');check(!!code,'Explicit owner approval reaches the registered callback');
  const issued=await context.request.post(latest.url+'/moevibe/oauth/token',{form:{grant_type:'authorization_code',client_id:client.client_id,redirect_uri:callback,code,code_verifier:verifier,resource:latest.url+'/mcp'}});
  check(issued.status()===200,'Browser-approved code exchanges successfully');const tokens=await issued.json();
  check(tokens.scope.split(' ').length===chosen,'Token response contains exactly the permissions selected in the browser');
  const subject=JSON.parse(Buffer.from(tokens.access_token.split('.')[1],'base64url')).sub;
  await go('connections');const row=page.locator('#connection-'+subject);check((await row.locator(':scope>summary').innerText()).includes('待首次使用'),'Issued-but-unused credential has a distinct summary state');
  const call=await context.request.post(latest.url+'/mcp',{headers:{Authorization:'Bearer '+tokens.access_token,Accept:'application/json, text/event-stream','MCP-Protocol-Version':'2025-11-25'},data:{jsonrpc:'2.0',id:1,method:'tools/call',params:{name:'inspect_site',arguments:{}}}});
  check(call.status()===200,'New credential can call the authorized site-inspection tool');await go('connections');check((await row.locator(':scope>summary').innerText()).includes('有效'),'First authenticated use updates the connection summary');
  await page.goto(latest.url+'/moevibe/oauth/authorize?'+q,{waitUntil:'domcontentloaded'});
  check(await page.locator('input[name="scopes[]"]:checked:not(:disabled)').count()===chosen,'Reauthorization with scope read preserves previously chosen permissions');
  check(await page.locator('[data-consent-target]').inputValue()!=='','Sole matching owner/client connection is preselected explicitly');
  await page.locator('[data-profile="read-only"]').click();check(!(await page.locator('input[name="approve_expanded_scopes"]').isChecked()),'Changing permissions clears an earlier extra-scope confirmation');
  check(report.errors===0,'No browser JavaScript errors');report.passed=report.checks.length;
 } finally {await fs.writeFile(path.join(out,'report.json'),JSON.stringify(report,null,2));await context.close();await browser.close();}
 console.log(JSON.stringify({passed:report.passed,report:path.join(out,'report.json')}));
})().catch(error=>{console.error(error.message);process.exitCode=1;});
