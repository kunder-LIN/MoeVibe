// Actual rendered native fixture HTML. All mutation targets/nonces were removed
// by preview-cli-admin.py; authenticated API behavior is tested separately.
const { chromium } = require(process.env.MOEVIBE_PLAYWRIGHT);
const fs = require('node:fs/promises');
const path = require('node:path');
const crypto = require('node:crypto');
(async()=>{
 const root=path.resolve(__dirname,'..'),latest=JSON.parse(await fs.readFile(path.join(root,'.cache/wordpress-native/latest.json')));
 const preview=JSON.parse(await fs.readFile(path.join(latest.run,'preview.json'))),origin=new URL(preview.url).origin;
 const version=(await fs.readFile(path.join(root,'wordpress/moeart-site-bridge.php'),'utf8')).match(/^ \* Version: (.+)$/m)[1];
 const report={scope:'Real Chromium clicks on native WP rendered HTML; no cookies or live writes. OAuth/CSRF verified separately.',version,checks:[],viewports:[]};
 const check=(ok,label)=>{if(!ok)throw new Error(label);report.checks.push(label);};
 const browser=await chromium.launch({headless:true,executablePath:process.env.MOEVIBE_CHROMIUM});
 try{
  const context=await browser.newContext({viewport:{width:1440,height:1000},permissions:['clipboard-read','clipboard-write']});
  const page=await context.newPage(),errors=[];page.on('pageerror',e=>errors.push(e.message));
  await page.goto(origin+'/connections.html');const field=page.locator('.mv-scopes').first();
  check(await field.locator('[data-profile]').count()===4,'Four purpose buttons are visible');
  for(const id of ['read-only','content','management','developer']){
   const button=field.locator(`[data-profile="${id}"]`);await button.click();
   const selection=await field.evaluate(f=>({chosen:[...f.querySelectorAll('input[name="scopes[]"]:checked')].map(i=>i.value).sort(),expected:JSON.parse(f.querySelector('[aria-pressed="true"]').dataset.scopes).filter(s=>!!f.querySelector(`input[value="${s}"]:not(:disabled)`)).sort(),profile:f.querySelector('input[name="profile"]').value}));
   check(selection.profile===id&&JSON.stringify(selection.chosen)===JSON.stringify(selection.expected),'One click selects exactly '+id+' permissions');
  }
  await field.locator('summary').click();const cancel=field.locator('input[value="content:publish"]');await cancel.uncheck();
  check(!(await cancel.isChecked()),'Custom exclusion survives deselecting a permission');
  await field.locator('input[name="limits[post_ids]"]').fill('12,34');check(await field.locator('input[name="limits[post_ids]"]').inputValue()==='12,34','Object range accepts explicit IDs');
  await field.locator('[data-named-preset]').selectOption({label:'Synthetic developer preset'});
  check(await field.locator('input[value="content:publish"]').isChecked(),'Saved purpose restores its selected scopes');
  await field.locator('.mv-profile-grid').screenshot({path:path.join(root,'docs/evidence/management-desktop.png')});
  const tabs=['overview','connections','development','environment','cli'];
  for(const width of [1440,390]){
   await page.setViewportSize({width,height:width===390?844:1000});
   for(const tab of tabs){await page.goto(origin+'/'+tab+'.html');const fit=await page.evaluate(()=>({width:innerWidth,scroll_width:document.documentElement.scrollWidth}));report.viewports.push({tab,...fit});check(fit.width===fit.scroll_width,tab+' fits '+width+' pixels');}
  }
  await page.goto(origin+'/connections.html');await page.locator('.mv-profile-grid').first().screenshot({path:path.join(root,'docs/evidence/management-mobile.png')});
  await page.goto(origin+'/cli.html');await page.locator('#mv-cli-purpose').selectOption('developer');
  check((await page.locator('#mv-cli-login').inputValue()).includes("--profile 'developer'"),'Backend generates a complete developer login command from one purpose selection');
  await page.locator('[data-copy="mv-cli-login"]').click();
  report.copy_matches=await page.evaluate(async()=>await navigator.clipboard.readText()===document.getElementById('mv-cli-login').value);check(report.copy_matches,'CLI copy button copies the exact command');
  await page.evaluate(()=>Object.defineProperty(navigator,'clipboard',{value:{writeText:async()=>{throw new Error('synthetic denied')}}}));await page.locator('[data-copy="mv-cli-login"]').click();
  report.fallback_selects_all=await page.locator('#mv-cli-login').evaluate(i=>i.selectionStart===0&&i.selectionEnd===i.value.length);check(report.fallback_selects_all,'Clipboard denial selects the full command for manual copying');
  const [download]=await Promise.all([page.waitForEvent('download',{timeout:10000}),page.locator('a[download]').click()]);
  report.download_sha256=crypto.createHash('sha256').update(await fs.readFile(await download.path())).digest('hex');
  const manifest=JSON.parse(await fs.readFile(path.join(root,'wordpress/downloads/manifest.json')));check(report.download_sha256===manifest.sha256,'Browser download matches the bundled CLI digest');
  check(errors.length===0,'No JavaScript exceptions during page rendering and interaction');
  report.passed=report.checks.length;report.checked_at=new Date().toISOString();
  await fs.writeFile(path.join(root,`docs/evidence/cli-browser-${version}.json`),JSON.stringify(report,null,2)+'\n');console.log(JSON.stringify(report));
 }finally{await browser.close();}
})().catch(e=>{console.error(e.message);process.exitCode=1;});
