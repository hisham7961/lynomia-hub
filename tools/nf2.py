import re,os,sys
root=os.environ.get('NF','/home/user/lynomia-hub')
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
n=0
for base in sys.argv[1:]:
    for dp,_,fs in os.walk(os.path.join(root,base)):
        for f in sorted(fs):
            if not f.endswith('.php'): continue
            p=os.path.join(dp,f); s=open(p,encoding='utf-8').read()
            for m in pat.finditer(s):
                a,e=args(s,m.end())
                if len(a)<2 or a[1].strip()=='0': continue
                ln=s.count('\n',0,m.start())+1
                n+=1
                after=s[e+1:e+75].replace('\n',' ')
                before=s[max(0,m.start()-45):m.start()].replace('\n',' ')
                print(f"{os.path.relpath(p,root)[16:]}:{ln} «{before}» <<{s[m.start():e+1]}>> «{after}»")
print(n)
