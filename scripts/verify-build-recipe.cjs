const {spawnSync}=require('node:child_process');
const {resolve}=require('node:path');
const {writeFileSync}=require('node:fs');
const root=resolve(__dirname,'..'), checks=[];
function run(files,entry='src/main.tsx') {
  const p=spawnSync(process.execPath,[resolve(root,'runner/build.cjs')],{input:JSON.stringify({files,entry,output:'build/app.js',recipe:'wordpress-browser-v1'}),encoding:'utf8',env:{...process.env,MOEVIBE_COMPILER_ROOT:resolve(root,'node_modules')},timeout:30000,maxBuffer:2000000});
  if(p.status!==0)throw Error('Compiler harness failed');return JSON.parse(p.stdout);
}
function expect(ok,label){if(!ok)throw Error(label);checks.push(label);}
const good={'src/main.tsx':'import {value} from "./value"; const el=<div>{value}</div>; wp.element.render(el,document.body);','src/value.ts':'export const value: string="Typed JSX works";'};
let value=run(good);expect(value.passed&&value.files['build/app.js'].includes('wp.element.createElement'),'Relative TypeScript imports and JSX produce browser JavaScript');
expect(value.compiler.typescript==='5.9.3'&&value.compiler.esbuild==='0.28.2','Exact locked compiler versions used');
expect(!run({...good,'src/value.ts':'export const value: number="invalid type";'}).passed,'Semantic TypeScript error rejected');
expect(!run({...good,'src/unreferenced.ts':'const bad: number="invalid";'}).passed,'Unreferenced TypeScript file is also checked');
expect(!run({'src/main.tsx':'import fs from "node:fs"; fs.readFileSync("/etc/passwd");'}).passed,'Host modules cannot be imported');
expect(!run({'src/main.tsx':'import value from "../../outside"; console.log(value);'}).passed,'Imports outside workspace rejected');
expect(!run({'src/main.tsx':'import React from "react"; console.log(React);'}).passed,'Unprovided package imports rejected without downloading dependencies');
expect(!run({'src/main.tsx':'const x=<div>'}).passed,'Malformed JSX rejected');
expect(run({'src/main.jsx':'throw new Error("candidate must never execute during compilation"); const x=<div/>;','package.json':'{"scripts":{"build":"invalid executable"}}'},'src/main.jsx').passed,'Candidate code and package scripts are not executed while compiling');
expect(!run({...good,'src/unreferenced.jsx':'const broken=<;'}).passed,'Unreferenced JSX syntax is checked');
const report={passed:checks.length,checks,scope:'Fixed compiler checks on host; isolated container and WordPress runtime verified separately.'};
writeFileSync(resolve(root,'docs/evidence/build-recipe-unit.json'),JSON.stringify(report,null,2)+'\n');console.log(JSON.stringify(report));
