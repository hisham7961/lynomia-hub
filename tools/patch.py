import re
p='public/css/app.css';s=open(p,encoding='utf8').read()
def sub(a,b,n=1):
    global s
    assert s.count(a)>=1,('missing',a[:80]); s=s.replace(a,b) if n==0 else s.replace(a,b,n)
def cut(a,b):
    """يحذف من a (ضمناً) إلى b (استثناءً)"""
    global s
    i=s.index(a);j=s.index(b,i);s=s[:i]+s[j:]
def rule(sel,new):
    """يستبدل أوّل قاعدةٍ تبدأ بمحدِّدٍ في بداية سطر"""
    global s
    m=re.search(r'(?m)^'+re.escape(sel)+r'\{[^}]*\}',s);assert m,sel
    s=s[:m.start()]+new+s[m.end():]
sub("نظام التصميم v3\n   طراز SaaS مؤسسي حديث (بروح Linear / Stripe / Notion) — RTL أولاً\n   نفس عقد الأصناف تماماً: لا تغيير في أي قالب أو منطق","نظام التصميم v4 (LDS) — عقدُ الأصناف والرموز\n   المكوّناتُ الجديدة (المخطّطات، خريطة المسار، الشبكة، الخطّ الزمنيّ) في lds.css\n   المرجع: docs/ux-transformation/02-design-system.md")
# ── الرموز
i=s.index("  --p:#0E7C66");j=s.index("  /* العمق")
s=s[:i]+"""  --p:#0E7C66;--pd:#0A5F4E;--pdd:#07463A;--ps:#DDEFE9;--pss:#EFF6F4;--ac:#2FB79A;
  /* الزعفران: علامةُ «أنت هنا» و«الدورُ عليك» وحدَهما — لا يُستعمل زينةً */
  --hot:#E2A336;
  /* الأسطح والنص — رماديٌّ معدنيٌّ مائلٌ للخضرة، حبرٌ بتروليّ */
  --bg:#F1F4F3;--bg2:#E8EDEB;--cd:#FFFFFF;--ln:#DCE4E1;--lnd:#C3CFCB;--tx:#10231F;--sb:#566863;
  /* الشريط الجانبي — بتروليٌّ داكن */
  --sbbg:#0B1F1B;--sbbg2:#0B1F1B;--sbi:#A9BDB7;--sbh:#15302A;
  /* الدلالات */
  --ok:#157347;--okbg:#DFF2E7;--bad:#B3372B;--badbg:#FBE7E3;--wn:#8A5A06;--wnbg:#FBF0D5;--info:#1F5F9E;--infobg:#E1ECF7;
  /* سلسلةُ الرسوم — ستّةُ ألوانٍ مرتّبةٌ متباعدةٌ في الدرجة والإضاءة (lds.js يقرؤها) */
  --c1:#0E7C66;--c2:#E2A336;--c3:#3F6FB0;--c4:#C4553F;--c5:#7A62B3;--c6:#6B8F3A;
  --font:'Lynomia Icons','IBM Plex Sans Arabic',Tajawal,system-ui,-apple-system,sans-serif;
  /* العناوين والأرقام الكبيرة */
  --font-d:'Lynomia Icons',Alexandria,'IBM Plex Sans Arabic',Tajawal,sans-serif;
  /* نصُّ المستخدم (رسائل وتعليقات): رموزُه رموزُه — لا تُحوَّل أيقونات */
  --font-u:'IBM Plex Sans Arabic',Tajawal,system-ui,-apple-system,sans-serif;
"""+s[j:]
sub("--sh:0 1px 2px rgba(17,26,40,.05),0 2px 8px rgba(17,26,40,.05);","--sh:0 1px 2px rgba(11,31,27,.04);")
sub("--shh:0 2px 6px rgba(17,26,40,.07),0 14px 34px rgba(17,26,40,.11);","--shh:0 2px 6px rgba(11,31,27,.06),0 16px 40px rgba(11,31,27,.14);")
sub("--r:14px;--rs:10px;--t:.16s cubic-bezier(.4,0,.2,1);","--r:12px;--rs:9px;--t:.16s cubic-bezier(.4,0,.2,1);\n  /* الحركة: سريعةٌ للاستجابة، متوسّطةٌ للطبقات، بطيئةٌ للبيانات وحدَها */\n  --d1:.12s;--d2:.22s;--d3:.6s;--ease:cubic-bezier(.2,.7,.3,1);")
sub("--ring:0 0 0 3px color-mix(in srgb,var(--p) 18%,transparent);","--ring:0 0 0 2px var(--cd),0 0 0 4px color-mix(in srgb,var(--p) 65%,transparent);")
sub("body{font:14.5px/1.65 'IBM Plex Sans Arabic',Tajawal,system-ui,-apple-system,sans-serif;","body{font:14.5px/1.65 var(--font);")
s=re.sub(r"'IBM Plex Sans Arabic',Tajawal,sans-serif(?=[;}])","var(--font)",s.replace("--font-d:'Lynomia Icons',Alexandria,'IBM Plex Sans Arabic',Tajawal,sans-serif;","@@D@@")).replace("@@D@@","--font-d:'Lynomia Icons',Alexandria,'IBM Plex Sans Arabic',Tajawal,sans-serif;")
s=s.replace("font:700 12.5px Tajawal;","font:700 12.5px var(--font);").replace("font-family:Tajawal;","font-family:var(--font-d);")
# ── الهيكل
sub("max-width:1340px;width:100%;animation:pagein .3s cubic-bezier(.2,.7,.3,1)}\n@keyframes pagein{from{opacity:0;transform:translateY(6px)}to{opacity:1;transform:none}}","max-width:1440px;width:100%}")
rule(".sidebar",""".sidebar{width:256px;flex-shrink:0;position:sticky;top:0;height:100vh;overflow-y:auto;padding:0 10px 14px;display:flex;flex-direction:column;
  background:var(--sbbg);color:#fff;scrollbar-width:thin;scrollbar-color:rgba(255,255,255,.14) transparent}""")
rule(".brand",""".brand{padding:16px 12px 13px;margin:0 -10px 4px;position:sticky;top:0;z-index:2;background:var(--sbbg)}""")
sub(".brand a{color:#fff;font-weight:700;font-size:16px;",".brand a{color:#fff;font:600 16px var(--font-d);")
rule(".brand .dot",".brand .dot{width:9px;height:9px;border-radius:50%;background:var(--hot);box-shadow:0 0 0 4px color-mix(in srgb,var(--hot) 22%,transparent)}")
sub("padding:8px 12px 5px;font-size:11px;font-weight:700;\n  color:rgba(255,255,255,.45);letter-spacing:.6px;","padding:7px 12px;font-size:13px;font-weight:600;\n  color:rgba(255,255,255,.74);")
sub(".sidebar summary:hover{color:rgba(255,255,255,.85)}",".sidebar summary:hover{color:#fff;background:var(--sbh)}")
rule(".ni",".ni{display:flex;gap:9px;align-items:center;padding:6.5px 12px;margin:1px 0;color:rgba(255,255,255,.72);\n  font-size:13.5px;border-radius:var(--rs);position:relative;transition:background var(--t),color var(--t)}")
rule(".ni::before","""/* الخيط: أبناءُ المجموعة على سكّةٍ واحدة، وعقدةُ الزعفران حيث أنت */
.sidebar details>.ni{margin-inline-start:19px;padding-inline-start:16px;border-radius:0 var(--rs) var(--rs) 0;border-inline-start:1.5px solid rgba(255,255,255,.13)}
[dir="rtl"] .sidebar details>.ni{border-radius:var(--rs) 0 0 var(--rs)}
.sidebar details>.ni::before{content:"";position:absolute;inset-inline-start:-5px;top:50%;margin-top:-4.5px;width:8px;height:8px;border-radius:50%;
  background:transparent;transition:background var(--t),box-shadow var(--t)}""")
rule(".ni.on",".ni.on{background:var(--sbh);color:#fff;font-weight:600}")
rule(".ni.on::before",".sidebar details>.ni.on::before{background:var(--hot);box-shadow:0 0 0 3px var(--sbbg),0 0 0 4.5px color-mix(in srgb,var(--hot) 45%,transparent)}\n.sidebar nav>.ni.on,.pinrow .ni.on{box-shadow:inset 3px 0 0 var(--hot)}\n[dir=\"rtl\"] .sidebar nav>.ni.on,[dir=\"rtl\"] .pinrow .ni.on{box-shadow:inset -3px 0 0 var(--hot)}")
sub(".ni.top{margin:2px 0;font-weight:700}",".ni.top{margin:2px 0;font-weight:600}")
rule(".topbar",".topbar{display:flex;align-items:center;gap:10px;background:var(--cd);border-bottom:1px solid var(--ln);padding:9px 22px;\n  position:sticky;top:0;z-index:20}")
sub(".crumb{font-weight:700;font-size:15.5px;",".crumb{font:600 15px var(--font-d);")
rule(".ava",".ava{width:32px;height:32px;border-radius:50%;display:inline-flex;align-items:center;justify-content:center;\n  font-weight:700;font-size:13px;flex-shrink:0;color:#fff;background:var(--p)}")
# ── البطاقات والمؤشّرات
rule(".hero",""".hero{display:flex;align-items:flex-end;justify-content:space-between;gap:12px;margin-bottom:18px;flex-wrap:wrap;position:relative}""")
rule(".hero::after","")
sub(".hero h2{font-size:21px;font-weight:700;letter-spacing:-.02em}",".hero h2{font:600 24px/1.45 var(--font-d);letter-spacing:-.01em}")
rule(".cards","""/* شريطُ المؤشّرات: خلايا متّصلةٌ في لوحٍ واحدٍ تفصلها شعرة — تُقرأ سطراً لا بطاقاتٍ متناثرة */
.cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(164px,1fr));margin-bottom:18px;
  background:var(--cd);border:1px solid var(--ln);border-radius:var(--r);overflow:hidden}""")
rule(".stat",""".stat{--st:var(--p);padding:15px 17px 13px;display:flex;flex-direction:column;gap:1px;position:relative;
  box-shadow:0 0 0 .5px var(--ln);transition:background var(--t)}""")
i=s.index("/* شريط علوي متدرج");j=s.index(".stat b{");s=s[:i]+s[j:]
rule(".stat b",".stat b{font:600 27px/1.35 var(--font-d);color:var(--tx);font-variant-numeric:tabular-nums;letter-spacing:-.01em}")
i=s.index(".stat .stico{");j=s.index("/* توافق: بطاقات قديمة");s=s[:i]+".stat .stico{position:absolute;inset-inline-end:14px;top:15px;font-size:18px;color:var(--st)}\n"+s[j:]
sub(".stat:hover .ico{opacity:.85;transform:scale(1.12)}",".stat:hover .ico{opacity:.85}")
rule(".stat:hover","a.stat:hover{background:color-mix(in srgb,var(--st) 5%,var(--cd))}")
rule(".stat:hover .stico","/* بطاقةٌ مفردةٌ خارج الشريط تحمل حدَّها بنفسها */\n:not(.cards)>.stat{background:var(--cd);border:1px solid var(--ln);border-radius:var(--r);box-shadow:none}")
sub(".kpi .val{font-size:21px;font-weight:700;line-height:1.15;",".kpi .val{font:600 21px/1.3 var(--font-d);")
i=s.index("/* ═ ترويسة الترحيب");j=s.index("/* ═ روابط سريعة")
s=s[:i]+"""/* ═ ترويسة الترحيب — سطرُ اليوم: تحيّةٌ وما ينتظرك، بلا لوحةٍ زخرفيّة ═ */
.welcome{display:flex;align-items:flex-end;justify-content:space-between;gap:14px;flex-wrap:wrap;margin:4px 0 20px}
.welcome h2{font:600 28px/1.4 var(--font-d);letter-spacing:-.01em}
.welcome .wsub{font-size:15px;margin-top:3px}
.welcome .wdate{font-size:12.5px;color:var(--sb);margin-top:2px}
.welcome .btn.ghost.on{background:var(--ps);color:var(--pd)}

"""+s[j:]
i=s.index(".ql{--ql");j=s.index("/* ═ سيل النشاطات")
s=s[:i]+""".ql{--ql:var(--p);display:flex;align-items:center;gap:10px;padding:10px 12px;border-radius:var(--rs);color:var(--tx);font-size:13px;font-weight:600;
  border:1px solid var(--ln);transition:border-color var(--t),background var(--t)}
.ql .qlico{font-size:18px;color:var(--ql);line-height:1}
.ql:hover{border-color:color-mix(in srgb,var(--ql) 45%,var(--ln));background:color-mix(in srgb,var(--ql) 5%,transparent);color:var(--tx)}

"""+s[j:]
sub("minmax(118px,1fr));gap:9px}","minmax(132px,1fr));gap:8px}")
sub("background:linear-gradient(135deg,var(--av),color-mix(in srgb,var(--av) 60%,#000 12%));\n  box-shadow:0 0 0 3px color-mix(in srgb,var(--av) 14%,transparent)}","background:var(--av)}")
# ── الجداول والأزرار
sub(".tbl th{background:var(--bg2);color:var(--sb);text-align:right;",".tbl th{background:var(--cd);color:var(--sb);text-align:start;")
sub("font-size:11.5px;font-weight:700;letter-spacing:.4px;white-space:nowrap;position:sticky;top:0;","font-size:12px;font-weight:600;white-space:nowrap;position:sticky;top:0;")
rule(".btn.p",".btn.p{background:var(--p);border-color:var(--p);color:#fff}")
rule(".btn.p:hover",".btn.p:hover{background:var(--pd);border-color:var(--pd);color:#fff}")
sub("color:var(--p);background:color-mix(in srgb,var(--p) 3%,var(--cd));box-shadow:var(--sh)}","color:var(--p);background:color-mix(in srgb,var(--p) 3%,var(--cd))}")
sub("border-radius:10px;padding:7.5px 15px;","border-radius:var(--rs);padding:7px 15px;")
sub("linear-gradient(180deg,color-mix(in srgb,var(--p) 92%,#fff),var(--p))","var(--p)",0)
sub('html[data-theme="dark"] .btn.p{background:linear-gradient(180deg,color-mix(in srgb,var(--p) 85%,#fff),var(--p))}\n','')
sub(".nbdg{background:var(--bad);",".nbdg{background:var(--bad);font-variant-numeric:tabular-nums;")
sub("margin-inline-start:4px;box-shadow:0 1px 4px color-mix(in srgb,var(--bad) 45%,transparent)}","margin-inline-start:4px}\n/* عدّادُ المساحة في الشريط الجانبي معلومةٌ لا إنذار — الأحمرُ للجرس وصندوقك */\n.sidebar .nbdg{background:rgba(255,255,255,.12);color:#fff;font-weight:600}\n.sidebar .ni .nbdg{margin-inline-start:auto;background:color-mix(in srgb,var(--hot) 88%,#fff);color:#2A1D02}")
# ── الإدارة: كانت كبسولاتٍ تفيض أفقيّاً في كلِّ صفحة ⇒ لوحةٌ بأعمدة
i=s.index("/* ═ شريط الإدارة");j=s.index("/* ═ النوافذ المنبثقة ═ */")
s=s[:i]+"""/* ═ لوحة الإدارة — كتالوجُ الإدارة أعمدةً في لوحةٍ واحدة تفتح من البار، وسطرُ العائلة الحاليّة داخل صفحاتها ═ */
.adminpanel{position:fixed;inset:58px 0 auto 0;margin:0 auto;width:min(900px,calc(100vw - 24px));max-height:calc(100vh - 76px);overflow:auto;
  border:1px solid var(--ln);border-radius:16px;background:var(--cd);color:var(--tx);box-shadow:var(--shh);padding:18px}
.adminbar{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:16px}
.seg{--seg:var(--p);display:flex;flex-direction:column;gap:1px;padding:0}
.seglbl{font-size:12px;font-weight:600;color:var(--sb);padding:0 10px 7px;display:flex;align-items:center;gap:7px}
.seglbl::before{content:"";width:8px;height:8px;border-radius:50%;background:var(--seg)}
.seg a{display:block;padding:7px 10px;border-radius:8px;color:var(--tx);font-size:13.5px;transition:background var(--t)}
.seg a:hover{background:color-mix(in srgb,var(--seg) 9%,transparent)}
.seg a.on{background:color-mix(in srgb,var(--seg) 14%,transparent);font-weight:700}
.ctxbar{display:flex;gap:2px;padding:0 22px;border-bottom:1px solid var(--ln);background:var(--cd);overflow-x:auto;scrollbar-width:none}
.ctxbar::-webkit-scrollbar{display:none}
.ctxbar a{padding:9px 12px;font-size:13px;color:var(--sb);white-space:nowrap;border-bottom:2px solid transparent}
.ctxbar a:hover{color:var(--tx)}
.ctxbar a.on{color:var(--tx);font-weight:600;border-color:var(--hot)}
@media (max-width:760px){.ctxbar{padding:0 8px}}
@media print{.adminpanel,.ctxbar{display:none!important}}

"""+s[j:]
# ── الوضع الليلي
i=s.index("  --bg:#0C1220");j=s.index("html[data-theme=\"dark\"] .topbar")
s=s[:i]+"""  --bg:#0A1412;--bg2:#0E1B18;--cd:#101E1B;--ln:#20332E;--lnd:#32483F;--tx:#E4EEEA;--sb:#93A7A0;
  --ps:#12352B;--pss:#122722;--ok:#5BD79B;--okbg:#103323;--bad:#F08A7A;--badbg:#3A1A15;--wn:#EFC04B;--wnbg:#382C0E;--info:#7FB5EA;--infobg:#142C44;
  --sbbg:#07110F;--sbbg2:#07110F;--sbi:#93A7A0;--sbh:#122723;
  --c1:#35B495;--c2:#E9B04C;--c3:#6F9FDD;--c4:#E27E68;--c5:#A48EDB;--c6:#9BBE62;
  --sh:0 1px 2px rgba(0,0,0,.35);--shh:0 4px 14px rgba(0,0,0,.45),0 18px 44px rgba(0,0,0,.5)}
/* لونُ الهوية كما ضُبط قد يغمق عن الخلفيّة الداكنة — النصُّ والروابط ترتفع درجةً */
html[data-theme="dark"] a:not(.btn):not(.ni):not(.pg),html[data-theme="dark"] .lnk{color:color-mix(in srgb,var(--p) 55%,#fff)}
html[data-theme="dark"] :is(.stat,.ql,.seg a,.ctxbar a,.crumbs a,.palitem,.gitem,.kcard a,.lx-link,.tbl th a,.userbox a,.pathnode):not(.btn){color:var(--tx)}
html[data-theme="dark"] :is(.bdg:not(.ok):not(.bad):not(.wn):not(.g):not(.i),.chip,.tlv,.vrow .n){color:var(--ac)}
"""+s[j:]
sub('html[data-theme="dark"] .topbar{background:color-mix(in srgb,var(--cd) 80%,transparent)}\n','')
sub('{background-color:#0F1726}','{background-color:#0C1815}')
sub('html[data-theme="dark"] .tbl th{background:var(--bg2)}\n','')
sub('html[data-theme="dark"] .stat b{color:var(--tx)}\nhtml[data-theme="dark"] .stat::after{background:linear-gradient(180deg,var(--ac),var(--p))}\n','')
sub('html[data-theme="dark"] .kcol{background:#101917}','html[data-theme="dark"] .kcol{background:var(--bg2)}')
# ── عناوين الشريط الجانبي
sub(".navsection{font-size:9.5px;font-weight:700;letter-spacing:.11em;color:rgba(255,255,255,.30);\n  padding:15px 12px 5px;margin-top:4px;text-transform:uppercase;\n  border-top:1px solid rgba(255,255,255,.055)}",".navsection{font-size:12px;color:rgba(255,255,255,.5);padding:16px 12px 5px}")
sub(".navsection:first-of-type{border-top:0;margin-top:2px}\n","")
sub(".sidebar details[open]>summary{color:rgba(255,255,255,.72)}",".sidebar details[open]>summary{color:#fff}")
# ── الدخول
i=s.index("/* ── شاشة الدخول: خلفيةٌ");j=s.index("/* ═══ طبقة الحيوية")
s=s[:i]+"""/* ── شاشات الدخول: لوحُ النموذج، وخلفه خيطُ العُقد (lds.css › .lds-thread) ── */
.loginbg{position:relative;overflow:hidden;background:var(--sbbg)}
.logincard{padding:36px 34px 32px;border-radius:18px;box-shadow:0 30px 90px rgba(0,0,0,.35);position:relative}
.loginmark{width:48px;height:48px;border-radius:13px;display:flex;align-items:center;justify-content:center;margin-bottom:16px;font-size:23px;color:#fff;background:var(--p)}
.logincard h1{font:600 23px/1.5 var(--font-d);color:var(--tx)}
.logincard form{margin-top:6px}
.logincard .btn.p{margin-top:22px;padding:11px;font-size:15px}

"""+s[j:]
# ── طبقة الحركة: يبقى ما يقول شيئاً
i=s.index("/* ═══ طبقة الحيوية");j=s.index("/* البطاقات تتنفس")
s=s[:i]+"""/* ═══ الحركة — الانتقالُ بين الصفحات (lds.css) يحمل الدخولَ؛ فلا صعودَ متدرّجاً لكلِّ بطاقة ═══ */
@keyframes rise{from{opacity:0;transform:translateY(8px)}to{opacity:1;transform:none}}
.main{position:relative}
.main>.content{position:relative;z-index:1}

"""+s[j:]
sub(".card.kid{transition:box-shadow .22s,transform .22s,border-color .22s}\n.card.kid:hover{box-shadow:var(--shh);transform:translateY(-2px)}",".card.kid{transition:border-color var(--t)}\na.card.kid:hover{border-color:var(--lnd)}")
sub("/* البطاقات تتنفس: رفعة خفيفة عند الحوم */\n","")
sub("/* الجانبي: العنصر ينزاح نحو المحتوى عند الحوم */\n.ni{transition:background var(--t),color var(--t),transform .18s}\n.ni:hover{transform:translateX(-3px)}\n\n","")
sub('.empty::before{content:"🍃";','.empty::before{content:"📭";')
sub("  .welcome,.cards>*,.kids>.card,.bgrid>.bcell,.flash{animation:none}\n","  .flash{animation:none}\n")
sub("  .ni:hover,.card.kid:hover,.stat:hover{transform:none}\n","")
i=s.index("/* دخول متتابع لأول عشرة أحداث */");j=s.index("/* ═ حيوية النماذج");s=s[:i]+s[j:]
i=s.index("/* حقول النموذج تدخل بتتابع خاطف */");j=s.index("/* ═ نافذة اشتباه");s=s[:i]+s[j:]
sub(".rechead{--mh:var(--p);margin-bottom:16px;animation:rise .45s cubic-bezier(.2,.75,.3,1) backwards}",".rechead{--mh:var(--p);margin-bottom:16px}")
sub(".rh-id h2{font-size:21px;font-weight:700;letter-spacing:-.015em;",".rh-id h2{font:600 22px/1.45 var(--font-d);")
# ── رأس الوحدة
i=s.index("  border-radius:16px;border:1px solid var(--ln);position:relative;overflow:hidden;\n  background:linear-gradient(135deg");j=s.index(".lx-ico,.mhico{")
s=s[:i].replace(".lx-head,.modhero{--mh:var(--p);display:flex;align-items:center;gap:14px;padding:14px 18px;margin-bottom:14px;\n",".lx-head,.modhero{--mh:var(--p);display:flex;align-items:center;gap:13px;margin-bottom:16px;position:relative}\n")+s[j:]
rule(".lx-ico,.mhico",".lx-ico,.mhico{width:44px;height:44px;border-radius:12px;display:flex;align-items:center;justify-content:center;font-size:22px;flex-shrink:0;\n  color:var(--mh);background:color-mix(in srgb,var(--mh) 13%,var(--cd))}")
sub(".lx-head h2,.modhero h2{font-size:19px;font-weight:700;letter-spacing:-.02em;",".lx-head h2,.modhero h2{font:600 22px/1.45 var(--font-d);")
sub(".modhero,.lx-head{gap:10px;margin-bottom:8px;padding:11px 13px}",".modhero,.lx-head{gap:10px;margin-bottom:10px}")
sub(".modhero h2,.lx-head h2{font-size:16.5px}",".modhero h2,.lx-head h2{font-size:18px}")
sub(".hero h2{font-size:18px}",".hero h2{font-size:20px}")
# نموذج: بلا شريطٍ متدرّج
i=s.index("/* الشريطُ العلويّ الرفيع بلون الوحدة");j=s.index("/* ═ مركز التوقيع");s=s[:i]+s[j:]
sub(".lx-form .inp{background:color-mix(in srgb,var(--tx) 3.5%,transparent);border-color:transparent;",".lx-form .inp{background-color:var(--cd);border-color:var(--lnd);")
sub(".lx-form .inp:hover{background:color-mix(in srgb,var(--tx) 6%,transparent);border-color:transparent}",".lx-form .inp:hover{border-color:var(--sb)}")
sub(".lx-form .inp:focus{background:var(--cd);border-color",".lx-form .inp:focus{border-color")
sub(".demoband{background:repeating-linear-gradient(45deg,#7c3aed,#7c3aed 14px,#6d28d9 14px,#6d28d9 28px);\n  color:#fff;text-align:center;padding:6px 12px;font-size:13px;font-weight:700}",".demoband{background:repeating-linear-gradient(45deg,#5B4A93,#5B4A93 14px,#54438A 14px,#54438A 28px);\n  color:#fff;text-align:center;padding:4px 12px;font-size:12.5px;font-weight:600}")
# نصُّ المستخدم
sub(".cbody{margin:6px 0 4px;",".cbody{font-family:var(--font-u);margin:6px 0 4px;")
sub(".pbar span::after{content:\"\";position:absolute;inset:0;background:linear-gradient(90deg,transparent,rgba(255,255,255,.28),transparent);\n  animation:shimmer 2.6s infinite}\n","")
sub("background:linear-gradient(90deg,var(--p),var(--pd));border-radius:99px;\n  transition:width .5s","background:var(--p);border-radius:99px;\n  transition:width .5s")
sub(".cbar.i{background:linear-gradient(180deg,var(--ac),var(--p))}\n.cbar.e{background:linear-gradient(180deg,#EBB56B,#D89A4A)}",".cbar.i{background:var(--c1)}\n.cbar.e{background:var(--c2)}")
sub(".dot.i{background:var(--p)}\n.dot.e{background:#D89A4A}",".dot.i{background:var(--c1)}\n.dot.e{background:var(--c2)}")
open(p,'w',encoding='utf8').write(s)
