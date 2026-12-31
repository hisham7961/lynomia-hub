// pix.js <out> <vp> : لقطةُ أول 1800 بكسل من كل صفحة بلا حركة
const {chromium}=require('playwright');const fs=require('fs');(async()=>{const [o,vp]=process.argv.slice(2);const [a,n]=process.env.PART.split('/').map(Number);
const skip=/export|well-known|manifest|pwa-icon|healthz|^up$|identity\/resolve|graph\/expand|notifications\/(count|mini)|search\/mini|quoteflow|logout|messages$|login\/otp|^offline$|^login/;
let r=JSON.parse(fs.readFileSync('/tmp/w/routes.json')).map(x=>x.uri).filter(u=>!u.includes('{')&&!u.startsWith('api')&&!skip.test(u));const ids=JSON.parse(fs.readFileSync('/tmp/w/ids.json'));
for(const m in ids){r.push('m/'+m,'m/'+m+'/'+ids[m])}
r.push('m/tasks/create','m/contracts/create','admin/audit/165','admin/security/ips/127.0.0.1','employee/'+ids.hr,'journey/'+ids.clients,'trace/tasks/'+ids.tasks,'admin/fields?m=clients','m/tasks?shape=table');
r=r.filter((_,i)=>i%n==a);const b=await chromium.launch();const c=await b.newContext({viewport:{width:vp=='mob'?390:1360,height:900},storageState:'/tmp/w/state.json',serviceWorkers:'block',reducedMotion:'reduce'});const p=await c.newPage();
await p.clock.install({time:new Date()});
for(const u of r){try{await p.goto('http://127.0.0.1:8123/'+u,{waitUntil:'load',timeout:20000});await p.clock.runFor(1500);await p.waitForTimeout(250);await p.screenshot({path:o+'/'+vp+'_'+u.replace(/[^a-z0-9]+/gi,'_')+'.png',clip:{x:0,y:0,width:vp=='mob'?390:1360,height:1800},fullPage:true,animations:'disabled'})}catch(e){console.log(u,String(e).slice(0,90))}}await b.close()})()
