// Fixed owner-installed recipe. Candidate files are data in a virtual filesystem.
// No project config, package scripts, plugins, node_modules or runtime imports run.
'use strict';
const fs = require('node:fs');
const path = require('node:path').posix;
const crypto = require('node:crypto');
const base = process.env.MOEVIBE_COMPILER_ROOT || '/opt/compiler/node_modules';
const ts = require(base + '/typescript/lib/typescript.js');
const esbuild = require(base + '/esbuild/lib/main.js');
if (ts.version !== '5.9.3' || esbuild.version !== '0.28.2') throw Error('Compiler version mismatch');
const payload = JSON.parse(fs.readFileSync(0, 'utf8'));
const files = payload.files;
const checks = [];
let diagnostics = [];
const hash = value => crypto.createHash('sha256').update(value).digest('hex');
function check(name, ok) { checks.push({ name, status: ok ? 'passed' : 'failed' }); if (!ok) throw Error(name); }
const globalTypes = 'declare const wp: any; declare namespace JSX { interface IntrinsicElements { [name: string]: any; } }';
function resolveLocal(specifier, importer) {
  if (!specifier.startsWith('./') && !specifier.startsWith('../')) throw Error('Only relative workspace imports are supported');
  const name = path.normalize(path.join(path.dirname(importer), specifier));
  if (name.startsWith('../') || path.isAbsolute(name)) throw Error('Import outside workspace');
  for (const candidate of [name, ...['.ts', '.tsx', '.js', '.jsx', '.json', '/index.ts', '/index.tsx', '/index.js'].map(ext => name + ext)]) {
    if (Object.hasOwn(files, candidate) && candidate !== payload.output) return candidate;
  }
  throw Error('Missing workspace import');
}
async function main() {
  check('fixed_compiler_versions', true);
  check('fixed_browser_recipe', payload.recipe === 'wordpress-browser-v1' && /\.(?:ts|tsx|jsx|js)$/.test(payload.entry) && Object.hasOwn(files, payload.entry) && /^[A-Za-z0-9_][A-Za-z0-9_./-]*\.js$/.test(payload.output) && payload.output !== payload.entry);
  const sources = Object.keys(files).filter(name => /\.(?:ts|tsx|jsx|js)$/.test(name) && name !== payload.output);
  const options = { noEmit: true, strict: true, allowJs: true, checkJs: false, skipLibCheck: true,
    target: ts.ScriptTarget.ES2018, module: ts.ModuleKind.ESNext, moduleResolution: ts.ModuleResolutionKind.Bundler,
    jsx: ts.JsxEmit.React, jsxFactory: 'wp.element.createElement', jsxFragmentFactory: 'wp.element.Fragment',
    resolveJsonModule: true, esModuleInterop: true, types: [] };
  const host = ts.createCompilerHost(options);
  const libRoot = path.dirname(ts.getDefaultLibFilePath(options)).replaceAll('\\', '/');
  const isLib = name => name.replaceAll('\\', '/').startsWith(libRoot + '/lib.') && name.endsWith('.d.ts') && path.dirname(name.replaceAll('\\', '/')) === libRoot;
  const originalRead = host.readFile;
  host.readFile = name => name === '/workspace/moevibe-global.d.ts' ? globalTypes : name.startsWith('/workspace/') ? files[name.slice(11)] : isLib(name) ? originalRead(name) : undefined;
  host.fileExists = name => host.readFile(name) !== undefined;
  host.getCurrentDirectory = () => '/workspace';
  host.getSourceFile = (name, languageVersion) => { const text = host.readFile(name); return text === undefined ? undefined : ts.createSourceFile(name, text, languageVersion, true); };
  host.writeFile = () => { throw Error('Compiler writes are disabled'); };
  host.resolveModuleNames = (names, containing) => names.map(spec => {
    try { const name = resolveLocal(spec, containing.slice(11)); return { resolvedFileName: '/workspace/' + name, isExternalLibraryImport: false }; }
    catch { return undefined; }
  });
  const program = ts.createProgram([...sources.map(name => '/workspace/' + name), '/workspace/moevibe-global.d.ts'], options, host);
  diagnostics = ts.getPreEmitDiagnostics(program).slice(0,20).map(d => ({
    code: d.code, path: d.file?.fileName.startsWith('/workspace/') ? d.file.fileName.slice(11) : '',
    line: d.file && d.start !== undefined ? d.file.getLineAndCharacterOfPosition(d.start).line + 1 : 0,
    message: ts.flattenDiagnosticMessageText(d.messageText,' ').slice(0,300) }));
  check('typescript_typecheck', diagnostics.length === 0);
  const result = await esbuild.build({ entryPoints: [payload.entry], bundle: true, write: false, logLevel: 'silent',
    platform: 'browser', format: 'iife', target: 'es2018', legalComments: 'none', charset: 'utf8',
    jsxFactory: 'wp.element.createElement', jsxFragment: 'wp.element.Fragment',
    plugins: [{ name: 'fixed-workspace-only', setup(build) {
      build.onResolve({ filter: /.*/ }, args => {
        const name = args.kind === 'entry-point' ? args.path : resolveLocal(args.path, args.importer);
        if (!Object.hasOwn(files, name) || name === payload.output) throw Error('Unknown workspace file');
        return { path: name, namespace: 'workspace' };
      });
      build.onLoad({ filter: /.*/, namespace: 'workspace' }, args => {
        const loader = path.extname(args.path).slice(1);
        if (!['ts','tsx','js','jsx','json'].includes(loader)) throw Error('Unsupported import');
        return { contents: files[args.path], loader };
      });
    } }] });
  check('browser_bundle', result.outputFiles.length === 1);
  const text = result.outputFiles[0].text;
  check('compiled_output_bounds', Buffer.byteLength(text) <= 262144);
  return { passed: true, checks, recipe: payload.recipe, entry: payload.entry, output: payload.output,
    compiler: { esbuild: esbuild.version, typescript: ts.version }, files: { [payload.output]: text }, sha256: hash(text) };
}
main().then(value => process.stdout.write(JSON.stringify(value))).catch(() => {
  if (!checks.some(x => x.status === 'failed')) checks.push({ name: 'fixed_build_recipe', status: 'failed' });
  process.stdout.write(JSON.stringify({ passed: false, checks, files: {}, diagnostics }));
});
