import sys
new,prev,f=sys.argv[1:4]
s=open('README.md').read(); assert s.startswith(f'# Lynomia Business Hub — v{prev}'),s[:60]
s=s.replace(f'— v{prev}',f'— v{new}',1); e=open(f).read().strip()+'\n\n'; i=s.index(f'**v{prev} — '); open('README.md','w').write(s[:i]+e+s[i:]); open('VERSION','w').write(new)
