# يكمل الأجزاء الأربعة من أوّل ملفٍّ لم يكتمل: عددُ العلامات المطبوعة هو عددُ ما انتهى، وترتيبُ التنفيذ ترتيبُ القائمة
import re,os
R='/tmp/w/copy'
for i in range(4):
    log=open(f'/tmp/w/res643/sqlite{i}.txt',encoding='utf8',errors='replace').read()
    body=log.split('phpunit',1)[-1]
    done=0; bad=''
    for line in log.splitlines():
        m=re.match(r'^([.FEWNRSDI]+)(\s+\d+ / \d+ \(\s*\d+%\))?\s*$',line)
        if m:
            done+=len(m.group(1)); bad+=re.sub(r'[.]','',m.group(1))
    tests=[l[3:].strip() for l in open(f'/tmp/w/sh/list{i}.txt',encoding='utf8') if l.startswith(' - ')]
    cls=tests[done].split('::')[0]
    x=open(f'/tmp/w/sh/sqlite{i}.xml',encoding='utf8').read()
    files=re.findall(r'<file>(.*?)</file>',x)
    want=R+'/'+cls.replace('\\','/').replace('Tests/','tests/',1)+'.php'
    k=files.index(want)
    first=sum(1 for t in tests if False)
    rest=files[k:]
    y=re.sub(r'<testsuites>.*?</testsuites>',lambda m:'<testsuites><testsuite name="s">'+''.join(f'<file>{f}</file>' for f in rest)+'</testsuite></testsuites>',x,flags=re.S)
    open(f'/tmp/w/sh/resume{i}.xml','w',encoding='utf8').write(y)
    print(i,'done',done,'of',len(tests),'marks other than dot:',repr(bad),'resume at',cls,'files left',len(rest),'of',len(files))
