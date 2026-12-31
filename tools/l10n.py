import json,sys,re
def add(rows):
    d='/home/user/lynomia-hub-app/lib/l10n/app_%s.arb'
    ar=json.load(open(d%'ar',encoding='utf8'));en=json.load(open(d%'en',encoding='utf8'))
    for r in rows.strip().split('\n'):
        if not r.strip(): continue
        k,a,e=[x.strip() for x in r.split('|')]
        ar[k]=a;en[k]=e
        ph=list(dict.fromkeys(re.findall(r'\{(\w+)\}',a)))
        if ph: ar['@'+k]={'placeholders':{p:{'type':'int' if p in('n','m') else 'String'} for p in ph}}
    for l,x in(('ar',ar),('en',en)): open(d%l,'w',encoding='utf8').write(json.dumps(x,ensure_ascii=False,indent=2)+'\n')
if __name__=='__main__': add(sys.stdin.read())
