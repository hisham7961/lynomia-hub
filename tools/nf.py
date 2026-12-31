import re,os,sys
root='/home/user/lynomia-hub'
pat=re.compile(r'number_format\(')
def args(s,i):
    d=0; out=[]; cur=''; q=None
    while i<len(s):
        c=s[i]
        if q:
            cur+=c
            if c==q and s[i-1]!='\\': q=None
        elif c in '\'"': q=c; cur+=c
        elif c in '([{': d+=1; cur+=c
        elif c in ')]}':
            if d==0: out.append(cur); return out,i
            d-=1; cur+=c
        elif c==',' and d==0: out.append(cur); cur=''
        else: cur+=c
        i+=1
    return out,i
rows=[]
for base in sys.argv[1:]:
    for dp,_,fs in os.walk(os.path.join(root,base)):
        for f in fs:
            if not f.endswith('.php'): continue
            p=os.path.join(dp,f); s=open(p,encoding='utf-8').read()
            for m in pat.finditer(s):
                a,_e=args(s,m.end())
                if len(a)<2: continue
                n=a[1].strip()
                if n in ('0',): continue
                ln=s.count('\n',0,m.start())+1
                line=s.split('\n')[ln-1].strip()
                rows.append((os.path.relpath(p,root),ln,n,line))
for r in rows: print(f'{r[0]}:{r[1]} [{r[2]}] {r[3][:190]}')
print(len(rows))
