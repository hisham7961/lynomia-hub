const {chromium}=require('playwright');(async()=>{const [out,theme,w,url,sel]=process.argv.slice(2);
const fs=require('fs');const b=await chromium.launch();const st='/tmp/w/state8199.json';
const c=await b.newContext({viewport:{width:+w,height:900},storageState:fs.existsSync(st)?st:undefined,hasTouch:+w<600,isMobile:+w<600});
const p=await c.newPage();await p.goto('http://127.0.0.1:8199/login');if(await p.$('input[name=password]')){await p.fill('input[name=email]','owner@lynomia.com');await p.fill('input[name=password]','<DEMO_PASSWORD>');await Promise.all([p.waitForNavigation(),p.click('button[type=submit]')]);await c.storageState({path:st});}
await p.evaluate(t=>localStorage.setItem('lyn_theme',t),theme);await p.goto('http://127.0.0.1:8199'+url);await p.waitForTimeout(700);
await p.locator(sel).first().screenshot({path:out+'.png'});const ov=await p.evaluate(()=>document.documentElement.scrollWidth-innerWidth);console.log(out,ov>1?'OVERFLOW '+ov:'');await b.close()})()
