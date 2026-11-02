// Owned local QA browser; no persistent user browser/profile is attached.
const fs = require('node:fs');
const path = require('node:path');
const net = require('node:net');
const { chromium } = require(process.argv[2]);
(async () => {
  const root = path.resolve(__dirname, '..', '.cache', 'ux-browser');
  fs.mkdirSync(root, { recursive: true });
  const run = path.join(root, String(Date.now())); fs.mkdirSync(run);
  const socket = net.createServer();
  await new Promise(resolve => socket.listen(0, '127.0.0.1', resolve));
  const port = socket.address().port; await new Promise(resolve => socket.close(resolve));
  const browser = await chromium.launch({ headless: true, chromiumSandbox: true, executablePath: process.argv[3], args: ['--remote-debugging-address=127.0.0.1', '--remote-debugging-port=' + port] });
  fs.writeFileSync(path.join(root, 'latest.json'), JSON.stringify({ run, endpoint: 'http://127.0.0.1:' + port }));
  console.log('Owned QA browser ready on loopback; create STOP in ' + run + ' to close.');
  try { for (let i = 0; i < 3600 && !fs.existsSync(path.join(run, 'STOP')); i++) await new Promise(resolve => setTimeout(resolve, 1000)); }
  finally { await browser.close(); }
})().catch(e => { console.error(e.message); process.exitCode = 1; });
