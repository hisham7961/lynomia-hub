# يولّد icons.js من lucide-static (رخصة ISC). التشغيل: python3 design/kit/icons.py <مجلد icons>
import re,sys,json,os
D=sys.argv[1]
N=dict(home='house',ok='check',no='x',bell='bell',task='list-checks',stamp='stamp',users='users',user='user',flow='workflow',ask='sparkles',gear='settings',search='search',sun='sun',moon='moon',go='arrow-up-left',back='chevron-right',fwd='chevron-left',down='chevron-down',plus='plus',filter='sliders-horizontal',clock='clock',warn='triangle-alert',wallet='wallet',box='package',ticket='ticket',doc='file-text',cal='calendar',menu='menu',play='play',bolt='zap',branch='git-branch',send='send-horizontal',lock='lock',eye='eye',map='map',globe='globe',server='server',scale='scale',book='book-open',shield='shield-check',laptop='laptop',phone='smartphone',key='key-round',grid='layout-grid',rows='rows-3',chat='message-circle',undo='undo-2',pin='pin',building='building-2',plane='plane',palette='palette',link='link',out='log-out',more='ellipsis',desktop='monitor',mail='mail',car='car',id='id-card')
o={}
for k,n in N.items():
    s=open(os.path.join(D,n+'.svg')).read();o[k]=''.join(re.sub(r'\s+',' ',x) for x in re.findall(r'<(?:path|circle|rect|line|polyline|polygon|ellipse)\b[^>]*/>',s))
open(os.path.join(os.path.dirname(__file__),'icons.js'),'w').write('// lucide-static، رخصة ISC. مولَّد بـ icons.py\nexport default '+json.dumps(o)+';\n')
