// node crawl.js <outdir> <viewport:desk|mob> <theme> <mode:pages|modules|list> [filter]
const {chromium}=require('playwright');const fs=require('fs');
const [,,out,vp,theme,mode,filter]=process.argv;
const B='http://127.0.0.1:8123';
const skip=/export|well-known|manifest|pwa-icon|healthz|^up$|identity\/resolve|graph\/expand|notifications\/(count|mini)|search\/mini|quoteflow|logout|messages$|login\/otp|^offline$/;
(async()=>{
 fs.mkdirSync(out,{recursive:true});
 const b=await chromium.launch();
 const ctx=await b.newContext({viewport:vp==='mob'?{width:390,height:844}:{width:1440,height:900},isMobile:vp==='mob',hasTouch:vp==='mob',locale:'ar',serviceWorkers:'block',storageState:'/tmp/w/state.json'});
 await ctx.addInitScript(t=>localStorage.setItem('lyn_theme',t),theme);
 const p0=await ctx.newPage();
 await p0.goto(B+'/profile');if(p0.url().includes('login'))throw 'login failed';
 let urls;
 if(mode==='pages'){urls=JSON.parse(fs.readFileSync('/tmp/w/routes.json')).map(r=>r.uri).filter(u=>!u.startsWith('api')&&!u.includes('{')&&!skip.test(u))}
 else if(mode==='modules'){urls=JSON.parse(fs.readFileSync('/tmp/w/modurls.json'))}
 else urls=mode.split(',');
 urls=[...new Set(urls)];if(filter)urls=urls.filter(u=>new RegExp(filter).test(u));
 if(process.env.PART){const [a,n]=process.env.PART.split('/').map(Number);urls=urls.filter((_,i)=>i%n===a)}
 const res=[];
 const work=async()=>{const p=await ctx.newPage();let errs=[];
  p.on('pageerror',e=>errs.push('JS '+e.message.slice(0,150)));p.on('console',m=>{if(m.type()==='error')errs.push(m.text().slice(0,150))});
  while(urls.length){const u=urls.shift();errs=[];try{
   const t=Date.now();const r=await p.goto(B+'/'+u.replace(/^\//,''),{waitUntil:'load',timeout:60000});const ms=Date.now()-t;
   await p.waitForTimeout(+process.env.WAIT||350);
   const info=await p.evaluate(()=>{const de=document.documentElement;
     const small=[...document.querySelectorAll('#content a.btn,#content button')].filter(e=>e.offsetParent&&!e.innerText.trim()&&!e.getAttribute('aria-label')&&!e.title).length;
     const dead=[...document.querySelectorAll('#content a')].filter(a=>['#',''].includes(a.getAttribute('href')||'')).length;
     const nolabel=[...document.querySelectorAll('#content input:not([type=hidden]):not([type=checkbox]):not([type=radio]),#content select,#content textarea')].filter(e=>e.offsetParent&&!e.labels?.length&&!e.getAttribute('aria-label')&&!e.getAttribute('aria-labelledby')&&!e.title).length;
     
     const cv=document.createElement('canvas');cv.width=cv.height=1;const cx=cv.getContext('2d',{willReadFrequently:true});const memo={};
     const rgb=c=>memo[c]||(cx.clearRect(0,0,1,1),cx.fillStyle=c,cx.fillRect(0,0,1,1),memo[c]=[...cx.getImageData(0,0,1,1).data]);
     const lum=c=>{const f=c.slice(0,3).map(v=>{v/=255;return v<=.03928?v/12.92:((v+.055)/1.055)**2.4});return .2126*f[0]+.7152*f[1]+.0722*f[2]};
     const low={},tiny={};const w=document.createTreeWalker(document.body,4);let n;
     while(n=w.nextNode()){const t=n.data.trim();if(!t||t.length<2)continue;const e=n.parentElement;if(!e.checkVisibility({opacityProperty:true,visibilityProperty:true})||e.closest('svg,script,style,noscript,.vh,:disabled,option'))continue;const cs=getComputedStyle(e);
      const key=e.tagName.toLowerCase()+'.'+[...e.classList].join('.')+'<'+(e.parentElement?.className||'').toString().split(' ').slice(0,2).join('.');
      if(parseFloat(cs.fontSize)<12)tiny[key]=cs.fontSize+' '+t.slice(0,20);
      let b=e,st=[],ok=true;while(b){const s=getComputedStyle(b);if(b.tagName==='UX-PIECE'){ok=false;break}if(s.backgroundImage!=='none'){ok=false;break}const c=rgb(s.backgroundColor);if(c[3]>0){st.push(c);if(c[3]===255)break}b=b.parentElement}
      if(!ok)continue;let bg=st.length&&st[st.length-1][3]===255?st.pop():rgb(getComputedStyle(document.documentElement).getPropertyValue('--page'));while(st.length){const c=st.pop(),a=c[3]/255;bg=bg.map((v,i)=>i<3?c[i]*a+v*(1-a):255)}
      const fc=rgb(cs.color),a=fc[3]/255,f=fc.map((v,i)=>i<3?v*a+bg[i]*(1-a):255);const L=[lum(f),lum(bg)].sort((x,y)=>y-x),r=(L[0]+.05)/(L[1]+.05);
      if(r<(parseFloat(cs.fontSize)>=24?3:4.45))low[key]=r.toFixed(2)+' '+t.slice(0,24)}
     return {low,tiny,over:de.scrollWidth-de.clientWidth,h:de.scrollHeight,dom:document.getElementsByTagName('*').length,small,dead,nolabel,h1:document.querySelectorAll('h1').length}});
   const f=u.replace(/^\/$/,'home').replace(/[\/?=&%]/g,'_')||'home';
   await p.screenshot({path:`${out}/${f}.jpg`,type:'jpeg',quality:60,fullPage:!!process.env.FULL});
   res.push({u,s:r.status(),ms,final:p.url().replace(B,''),errs:[...new Set(errs)],...info});
  }catch(e){res.push({u,err:String(e).slice(0,160)})}}};
 await Promise.all([work(),work(),work()]);
 fs.writeFileSync(out+'/report'+(process.env.PART||'').replace('/','-')+'.json',JSON.stringify(res,null,1));await b.close();
 const bad=res.filter(r=>r.err||r.s>=400||r.errs?.length||r.over>1);
 console.log(res.length,'pages; flagged',bad.length);bad.forEach(r=>console.log(r.u,r.s,r.over,r.err||'',(r.errs||[]).join(' | ')));
 const s=k=>res.filter(r=>r[k]).map(r=>r.u+':'+r[k]).join(' ');console.log('unlabelled-btn',s('small'));console.log('dead',s('dead'));console.log('nolabel',s('nolabel'));
 for(const k of ['low','tiny']){const m={};res.forEach(r=>Object.entries(r[k]||{}).forEach(([a,v])=>{(m[a]=m[a]||[v,0,r.u])[1]++}));console.log(k,'\n'+Object.entries(m).sort((a,b)=>b[1][1]-a[1][1]).slice(0,45).map(([a,v])=>'  '+v[1]+'x '+a+' '+v[0]+' @'+v[2]).join('\n'))}
 console.log('avg ms',Math.round(res.reduce((a,r)=>a+(r.ms||0),0)/res.length),'slow',res.sort((a,b)=>b.ms-a.ms).slice(0,8).map(r=>r.u+' '+r.ms).join(', '));
})().catch(e=>{console.error(e);process.exit(1)});
