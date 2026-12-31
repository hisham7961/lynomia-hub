// node shot.js out.png|dir theme width url [height] [full] [js]
const {chromium}=require('playwright');(async()=>{const [out,theme,w,urls,h='900',full='',js='']=process.argv.slice(2);
const fs=require('fs');const b=await chromium.launch();const st='/tmp/w/state8203.json';
const c=await b.newContext({viewport:{width:+w,height:+h},storageState:fs.existsSync(st)?st:undefined,hasTouch:+w<600,isMobile:+w<600});
const p=await c.newPage();p.on('pageerror',e=>console.log('ERR',e.message));p.on('console',m=>m.type()==='error'&&console.log('CON',m.text().slice(0,200)));
await p.goto('http://127.0.0.1:8203/login');if(await p.$('input[name=password]')){await p.fill('input[name=email]','owner@lynomia.com');await p.fill('input[name=password]','<DEMO_PASSWORD>');await Promise.all([p.waitForNavigation(),p.click('button[type=submit]')]);await c.storageState({path:st});}
await p.evaluate(t=>localStorage.setItem('lyn_theme',t),theme);
let i=0;for(const u of urls.split(',')){await p.goto('http://127.0.0.1:8203'+u);await p.waitForTimeout(500);if(js){await p.evaluate(js);await p.waitForTimeout(900);}else await p.waitForTimeout(900);
const f=urls.includes(',')?`${out}-${i++}.png`:`${out}.png`;await p.screenshot({path:f,fullPage:!!full&&full!=='0'});
const ov=await p.evaluate(()=>document.documentElement.scrollWidth-innerWidth);console.log(f,u,ov>1?'OVERFLOW '+ov:'')}
await b.close()})()
