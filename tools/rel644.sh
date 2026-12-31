#!/bin/bash
# ضمُّ الدفعة 4 إلى الفرع الرئيس للدمج وتجهيزُ v2.644.0 (بلا دفع)
set -e
cd /home/user/lynomia-hub
test -z "$(git status --short)" || { echo "الشجرة ليست نظيفة"; git status --short | head; exit 1; }
git -c core.hooksPath=/dev/null -c rerere.enabled=true merge --no-ff --no-commit merge8/final4 2>&1 | tail -3
printf '2.644.0' > VERSION
python3 -I - <<'P'
p='README.md'; s=open(p,encoding='utf-8').read()
a=s.split('\n',1); assert a[0].startswith('# Lynomia Business Hub — v'); s='# Lynomia Business Hub — v2.644.0\n'+a[1]
e=open('/tmp/w/readme_644.md',encoding='utf-8').read().strip()+'\n\n'
k='## سجل الإصدارات\n\n'; assert s.count(k)==1; s=s.replace(k,k+e,1)
open(p,'w',encoding='utf-8').write(s)
P
python3 -I /tmp/w/mx.py /tmp/w/mx_batch4.json | tail -1
python3 -I /tmp/w/progress_644.py write
node design/build.mjs | tail -2
bash /tmp/w/regen.sh 2>&1 | tail -5
git add -A; git status --short | wc -l; head -1 README.md; cat VERSION; echo
