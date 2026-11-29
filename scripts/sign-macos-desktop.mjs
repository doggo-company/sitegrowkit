#!/usr/bin/env node
// package-gui.mjs が作った Mac の GUI 配布物（zip）を、Developer ID で署名し、公証し、配る DMG にする。
// 認証情報は Keychain から取る（リポにもログにも出さない）。署名の名前と notarytool の profile は環境変数で渡す。
//
//   SGK_SIGN_IDENTITY="Developer ID Application: <名前> (<Team ID>)" SGK_NOTARY_PROFILE=<profile> \
//   SGK_DESKTOP_VERSION=2.7 node scripts/sign-macos-desktop.mjs <phase> [GUI の zip]
//
// phase: prepare <zip> → submit-app → staple-app → package → submit-dmg → finish
// submit-* は申請 ID を先に保存してから待つので、途中で切れても二重に申請しない（再開は同じ phase をもう一度）。
import {execFileSync,spawnSync} from 'node:child_process';
import {createHash} from 'node:crypto';
import {cpSync,existsSync,mkdirSync,openSync,readSync,closeSync,readFileSync,readdirSync,statSync,writeFileSync} from 'node:fs';
import {dirname,join,resolve,basename} from 'node:path';
import {fileURLToPath} from 'node:url';

const root=resolve(dirname(fileURLToPath(import.meta.url)),'..');
const release=join(root,'release');
const identity=process.env.SGK_SIGN_IDENTITY;
const profile=process.env.SGK_NOTARY_PROFILE;
const desktopVersion=process.env.SGK_DESKTOP_VERSION;
if(!identity||!profile||!desktopVersion){
 console.error('SGK_SIGN_IDENTITY・SGK_NOTARY_PROFILE・SGK_DESKTOP_VERSION（例: 2.7）を指定してください');process.exit(2);
}
const version=readFileSync(join(root,'VERSION'),'utf8').trim();
const stem=`sitegrowkit-desktop-${desktopVersion}-${version}-macos-arm64`;
const stage=join(release,stem), app=join(stage,'SiteGrowKit.app');
const resources=join(app,'Contents/Resources');
const stateDir=join(release,stem+'-notary');
const dmg=join(release,stem+'.dmg');
const entitlements=join(root,'packages/launcher/macos/node-entitlements.plist');
// JIT を使う実行ファイル（V8 と PHP の opcache JIT）だけに allow-jit を付ける。
const jitBinaries=new Set(['runtime/bin/node','php/bin/php']);

const run=(cmd,args,opts={})=>execFileSync(cmd,args,{cwd:root,encoding:'utf8',maxBuffer:64*1024*1024,...opts});
// spctl・codesign は結果を stderr に書くので、両方を出し、失敗なら止める。
const check=(cmd,args)=>{const r=spawnSync(cmd,args,{encoding:'utf8'});const out=(r.stdout+r.stderr).trim();if(r.status!==0)throw Error(`${cmd} が通りません（${r.status}）: ${out}`);return out;};
const hash=file=>createHash('sha256').update(readFileSync(file)).digest('hex');
const save=(name,value)=>writeFileSync(join(stateDir,name),JSON.stringify(value,null,2)+'\n');
const read=name=>JSON.parse(readFileSync(join(stateDir,name),'utf8'));

function verifyIntegrity(){
 const manifest=JSON.parse(readFileSync(join(resources,'integrity.json'),'utf8'));
 for(const file of manifest.files)if(hash(join(resources,file.path))!==file.sha256)throw Error('同梱ファイル不一致: '+file.path);
 return manifest;
}
// Mach-O（単体・ユニバーサル）だけを拾う。0xcafebabe は Java の class と同じなので、中の数で見分ける。
function isMachO(file){
 const fd=openSync(file,'r'),buf=Buffer.alloc(8);
 try{if(readSync(fd,buf,0,8,0)<8)return false;}finally{closeSync(fd);}
 const m=buf.readUInt32BE(0);
 if([0xfeedface,0xfeedfacf,0xcefaedfe,0xcffaedfe].includes(m))return true;
 if(m===0xcafebabe)return buf.readUInt32BE(4)<20;
 return false;
}
function machOFiles(dir){
 const out=[];
 const walk=d=>{for(const item of readdirSync(d,{withFileTypes:true})){
  const file=join(d,item.name);
  if(item.isSymbolicLink())continue;
  if(item.isDirectory())walk(file);
  else if(item.isFile()&&isMachO(file))out.push(file);
 }};
 walk(dir);return out;
}
function sign(file,withJit){
 const args=['--force','--options','runtime','--timestamp'];
 if(withJit)args.push('--entitlements',entitlements);
 run('codesign',[...args,'--sign',identity,file]);
}
function submit(file,name){
 if(existsSync(join(stateDir,name)))console.log('申請記録があるので、その結果を待ちます: '+name);
 else{
  const result=JSON.parse(run('xcrun',['notarytool','submit',file,'--keychain-profile',profile,'--output-format','json']));
  save(name,result);console.log(JSON.stringify(result));
 }
 const {id}=read(name);
 try{run('xcrun',['notarytool','wait',id,'--keychain-profile',profile,'--timeout','30m'],{stdio:'inherit'});}
 catch(e){console.error('待ちが切れました。もう一度同じ phase を流すと続きから待ちます');throw e;}
 return accepted(name);
}
function accepted(name){
 const {id}=read(name);
 const result=JSON.parse(run('xcrun',['notarytool','info',id,'--keychain-profile',profile,'--output-format','json']));
 save(name.replace('.json','-status.json'),result);
 const log=JSON.parse(run('xcrun',['notarytool','log',id,'--keychain-profile',profile]));
 save(name.replace('.json','-log.json'),log);
 if(result.status!=='Accepted')throw Error('公証は未完了: '+result.status+' / '+id+'（'+join(stateDir,name.replace('.json','-log.json'))+' を見てください）');
 if(log.issues?.length)throw Error('公証ログに指摘があります: '+JSON.stringify(log.issues).slice(0,500));
 return result;
}

const phase=process.argv[2];
if(phase==='prepare'){
 const source=process.argv[3]&&resolve(process.argv[3]);
 if(!source||!existsSync(source))throw Error('package-gui.mjs が作った macOS の zip を渡してください');
 if(existsSync(stage)||existsSync(stateDir))throw Error('作業先が既にあります。既存の配布物を上書きしません: '+stage);
 const sidecar=source+'.sha256';
 if(existsSync(sidecar)&&readFileSync(sidecar,'utf8').split(/\s+/)[0]!==hash(source))throw Error('zip の sha256 が .sha256 と一致しません');
 mkdirSync(stage,{recursive:true});mkdirSync(stateDir);
 run('ditto',['-x','-k',source,stage]);
 const manifest=verifyIntegrity();
 const plist=join(app,'Contents/Info.plist');
 run('/usr/libexec/PlistBuddy',['-c',`Set :CFBundleShortVersionString ${desktopVersion}`,plist]);
 run('/usr/libexec/PlistBuddy',['-c',`Set :CFBundleVersion ${desktopVersion}.0`,plist]);
 const index=join(resources,'desktop/assets/index.html');
 if(existsSync(index))writeFileSync(index,readFileSync(index,'utf8').replaceAll('Desktop 2.1',`Desktop ${desktopVersion}`));
 // 中の実行ファイル（ランチャー以外）を先に署名する。外側の .app は最後。
 const launcher=join(app,'Contents/MacOS/agent-cms-kit');
 const inner=machOFiles(app).filter(f=>f!==launcher);
 const signed=[];
 for(const file of inner){
  const rel=file.slice(resources.length+1);
  sign(file,jitBinaries.has(rel));signed.push(rel);
 }
 // 署名で中身が変わった物と書き換えた画面だけ、整合性の値を取り直す。
 for(const file of manifest.files){
  if(signed.includes(file.path)||file.path==='desktop/assets/index.html'){
   file.sha256=hash(join(resources,file.path));file.size=statSync(join(resources,file.path)).size;
  }
 }
 writeFileSync(join(resources,'integrity.json'),JSON.stringify(manifest,null,2)+'\n');
 verifyIntegrity();
 sign(app,false);
 console.log(check('codesign',['--verify','--deep','--strict','--verbose=2',app]));
 const node=join(resources,'runtime/bin/node');
 console.log(run(node,['-e','let n=0;for(let i=0;i<100000;i++)n+=i;if(n!==4999950000||new Function("return 42")()!==42)process.exit(1);console.log("Signed Node JIT OK")']));
 const php=join(resources,'php/bin/php');
 if(existsSync(php))console.log(run(php,['-n','-r','echo "Signed PHP OK ".PHP_VERSION.PHP_EOL;']));
 run('ditto',['-c','-k','--keepParent',app,join(stateDir,'app-submit.zip')]);
 save('source.json',{file:basename(source),sha256:hash(source),identity,desktopVersion,coreVersion:version,integrityFiles:manifest.files.length,signed});
 console.log(`署名済みアプリを準備しました（中の実行ファイル ${signed.length} 件）: ${app}`);
}else if(phase==='submit-app'){
 console.log(JSON.stringify(submit(join(stateDir,'app-submit.zip'),'app-submission.json')));
}else if(phase==='staple-app'){
 accepted('app-submission.json');
 console.log(run('xcrun',['stapler','staple',app]));
 console.log(run('xcrun',['stapler','validate',app]));
 console.log(check('spctl',['--assess','--type','execute','--verbose=2',app]));
}else if(phase==='package'){
 accepted('app-submission.json');verifyIntegrity();
 console.log(run('xcrun',['stapler','validate',app]));
 if(existsSync(dmg))throw Error('DMG が既にあります: '+dmg);
 const imageRoot=join(stateDir,'image');
 if(existsSync(imageRoot))throw Error('DMG の作業先が既にあります: '+imageRoot);
 mkdirSync(imageRoot);
 run('ditto',[app,join(imageRoot,'SiteGrowKit.app')]);
 // 使い方ガイドは、確かめた版（README_FIRST.html）が配布物にあるときだけ入れる。
 if(existsSync(join(stage,'README_FIRST.html')))cpSync(join(stage,'README_FIRST.html'),join(imageRoot,'使い方ガイド.html'));
 else console.log('• README_FIRST.html が無いので、DMG に使い方ガイドは入れません');
 run('ln',['-s','/Applications',join(imageRoot,'Applications')]);
 cpSync(join(resources,'SiteGrowKit.icns'),join(imageRoot,'.VolumeIcon.icns'));
 run('xcrun',['SetFile','-a','C',imageRoot]);
 run('hdiutil',['create','-volname','SiteGrowKit','-srcfolder',imageRoot,'-format','UDZO',dmg]);
 run('codesign',['--force','--timestamp','--sign',identity,dmg]);
 console.log('署名済み DMG を作成しました: '+dmg);
}else if(phase==='submit-dmg'){
 console.log(JSON.stringify(submit(dmg,'dmg-submission.json')));
}else if(phase==='finish'){
 const application=accepted('app-submission.json'),diskImage=accepted('dmg-submission.json');
 console.log(run('xcrun',['stapler','staple',dmg]));
 console.log(run('xcrun',['stapler','validate',dmg]));
 console.log(check('spctl',['--assess','--type','open','--context','context:primary-signature','--verbose=2',dmg]));
 console.log(check('codesign',['--verify','--deep','--strict','--verbose=2',app]));verifyIntegrity();
 const file={file:basename(dmg),sha256:hash(dmg),bytes:statSync(dmg).size};
 writeFileSync(dmg+'.sha256',`${file.sha256}  ${file.file}\n`);
 const report={...read('source.json'),application,diskImage,files:[file],stapler:'validated app and DMG'};
 save('report.json',report);
 console.log(JSON.stringify(report,null,2));
}else throw Error('phase: prepare <zip> | submit-app | staple-app | package | submit-dmg | finish');
