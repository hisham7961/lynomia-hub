const {chromium}=require('playwright');(async()=>{const b=await chromium.launch();const U=process.argv[2].split(',');
for(const mode of ['with','without']){const c=await b.newContext({viewport:{width:390,height:844},storageState:'/tmp/w/state.json',serviceWorkers:'block'});const p=await c.newPage();
if(mode=='without')await p.route('**/ux-pages*.css*',r=>r.fulfill({body:'',contentType:'text/css'}));
const s=await c.newCDPSession(p);await s.send('Performance.enable');await s.send('Emulation.setCPUThrottlingRate',{rate:4});
for(const u of U){let a=[];for(let k=0;k<5;k++){await p.goto('http://127.0.0.1:8123/'+u,{waitUntil:'load'});await p.waitForTimeout(300);const m=Object.fromEntries((await s.send('Performance.getMetrics')).metrics.map(x=>[x.name,x.value]));const f=await p.evaluate(()=>[performance.getEntriesByName('first-contentful-paint')[0]?.startTime,performance.getEntriesByType('navigation')[0].responseEnd]);a.push([m.RecalcStyleDuration*1e3,m.LayoutDuration*1e3,f[0]-f[1]])}
const med=i=>Math.round(a.map(x=>x[i]).sort((x,y)=>x-y)[2]);console.log(mode,u||'/','style',med(0),'layout',med(1),'fcp-after-html',med(2))}await c.close()}await b.close()})()
