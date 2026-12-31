import re,json,glob,os,subprocess
R='/home/user/lynomia-hub/';V=R+'resources/views/'
m=json.load(open(R+'resources/page-styles.json'))
rl=json.load(open('/tmp/w/rl.json'))
chg=set(open('/tmp/w/chg').read().split())
fam={'access':'الوصول والأمن والإعدادات','papers':'الأوراق والمال والأصول','people':'الأشخاص والتسليم','rest':'الأدوات','talk':'التواصل والمعرفة والذكاء الاصطناعي','tech':'التقنية والتشغيل'}
def cls(s):
    c=set()
    for x in re.findall(r'class="([^"]*)"',s): c|=set(re.findall(r'[\w-]+',x))
    return c
def f(c): return [k for k,v in m.items() if any(x in v['names'] or any(x.startswith(p+'-') for p in v['pre']) for x in c)]
rows={}
for p in sorted(glob.glob(V+'**/*.blade.php',recursive=True)):
    n=p[len(V):-10];s=open(p).read();t=re.search(r"@section\('title',\s*(.+?)\)\s*$",s,re.M) or re.search(r'<title>(.*?)</title>',s)
    t=t[1].strip().strip("'\"") if t else ''
    if '$' in t or '{{' in t: h=re.search(r'<h[123][^>]*>\s*([^<{]+)',s);t=h[1].strip() if h else ''
    ff=f(cls(s));ch='resources/views/'+n+'.blade.php' in chg
    rows[n]=(t[:60],ff,ch)
page=lambda n:not re.search(r'(^|/)_|^partials/|/parts/|/tabs/|^modules/(faces|custom|notice)|^layouts|^lds/|^errors/(?!layout)|^mail|^emails|^vendor',n)
o=['# سجل تغطية صفحات الويب','','يولَّد من قوالب النظام نفسها، لا من الذاكرة. «العائلة» هي ملف التركيب الذي تحمله الصفحة فعلاً (`public/css/pages/`).','','- **أُعيد تركيبها:** تغيّر ترتيب الصفحة وعناصرها.','- **بالأنماط فقط:** بقي القالب، وتغيّر شكله من الطبقة المشتركة.','']
A=[n for n in rows if page(n)];B=[n for n in rows if not page(n)]
o+=[f'**الحصيلة:** {len(rows)} قالباً: {len(A)} صفحة و{len(B)} جزءاً. أُعيد تركيب {sum(rows[n][2] for n in A)} صفحة و{sum(rows[n][2] for n in B)} جزءاً.','','ووحدات الأعمال كلها تمر بأربع شاشات عامة (قائمة، سجل، نموذج، كانبان)، ولكل وحدة منها شكلها كما في القسم الثاني.','','## الصفحات','']
g={}
for n in A: g.setdefault(rows[n][1][0] if rows[n][1] else '-',[]).append(n)
for k in list(fam)+['-']:
    if k not in g: continue
    o+=[f"### {fam.get(k,'المحرك العام والهيكل')}",'','| القالب | الصفحة | الحالة |','|---|---|---|']+[f"| `{n}` | {rows[n][0].replace('|','/') or '—'} | {'أُعيد تركيبها' if rows[n][2] else 'بالأنماط فقط'} |" for n in g[k]]+['']
src=open(R+'app/Support/Platform/Modules/Face.php').read()
fc=re.findall(r"^\s+'(\w+)' => \['(\w+)', \[",src,re.M);lab=dict(re.findall(r"'(\w+)' => '([^']+)'",src[src.index('LABEL'):] if 'LABEL' in src else ''))
import collections
d=collections.defaultdict(list)
for a,b in fc:d[b].append(a)
o+=['## أشكال الوحدات','',f'{len(fc)} وحدة على {len(d)} شكلاً، ومعها دائماً مفتاح العودة إلى الجدول.','','| الشكل | الوحدات |','|---|---|']+[f"| `{k}` | {'، '.join('`'+x+'`' for x in v)} |" for k,v in sorted(d.items())]+['']
o+=['## الأجزاء المشتركة','','| الجزء | الحالة |','|---|---|']+[f"| `{n}` | {'أُعيد تركيبه' if rows[n][2] else 'بالأنماط فقط'} |" for n in B]+['']
open(R+'docs/ux-transformation/03-coverage.md','w').write('\n'.join(o));print(o[7]);print(len(fc),{k:len(v) for k,v in d.items()});print([n for n in A if not rows[n][2]])
