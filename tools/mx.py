# تحديث صفوف المصفوفة: mx.py <ملف json> حيث {id:{col:val}}؛ وبلا معامل يطبع العدّ
import glob,json,sys,os
from collections import Counter
D=os.environ.get('MX','/home/user/lynomia-hub/docs/integration/premier/matrix')
up=json.load(open(sys.argv[1],encoding='utf-8')) if len(sys.argv)>1 else {}
seen=set(); st=Counter()
for p in sorted(glob.glob(D+'/0*.tsv')):
    raw=open(p,encoding='utf-8').read(); L=raw.split('\n'); H=L[0].split('\t'); ch=False
    for i,l in enumerate(L[1:],1):
        if not l.strip(): continue
        d=dict(zip(H,l.split('\t')))
        if d['id'] in up:
            seen.add(d['id'])
            for k,v in up[d['id']].items():
                assert k in H and '\t' not in v and '\n' not in v,(k,v); d[k]=v
            L[i]='\t'.join(d[h] for h in H); ch=True
        st[d['status']]+=1
    if ch: open(p,'w',encoding='utf-8').write('\n'.join(L))
assert seen==set(up),set(up)-seen
print(dict(st),sum(st.values()))
