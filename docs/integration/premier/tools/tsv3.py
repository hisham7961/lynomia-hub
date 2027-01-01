import subprocess,sys
def g(st,p): return subprocess.run(['git','show',f':{st}:{p}'],capture_output=True,text=True,check=True).stdout.rstrip('\n').split('\n')
for p in sys.argv[1:]:
    b,o,t=[{l.split('\t')[0]:l.split('\t') for l in g(i,p)} for i in (1,2,3)]
    out=[]
    for l in g(2,p):
        k=l.split('\t')[0]; B,O,T=b.get(k),o[k],t.get(k)
        if T is None or T==B or T==O: out.append(O); continue
        if O==B: out.append(T); continue
        n=max(len(B),len(O),len(T)); r=[]
        for i in range(n):
            x,y,z=[(c[i] if i<len(c) else '') for c in (B,O,T)]
            if y==z or z==x: r.append(y)
            elif y==x: r.append(z)
            else: print(p,k,i,'\n  base',x,'\n  ours',y,'\n  them',z); r.append(y)
        out.append(r)
    open(p,'w').write('\n'.join('\t'.join(r) for r in out)+'\n')
