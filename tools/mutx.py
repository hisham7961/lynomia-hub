# mutx.py <شجرة> <ملف الطفرات .py> [أرقام]: M = [(ملف، قديم، جديد، اختبارات)]
import subprocess,sys,time,runpy
R=sys.argv[1].rstrip('/')+'/'; M=runpy.run_path(sys.argv[2])['M']
for i in [int(x) for x in sys.argv[3:]] or range(len(M)):
    f,a,b,T=M[i]; p=R+f; s=open(p,encoding='utf-8').read()
    if s.count(a)<1: print(i,'لا يوجد',a[:70],flush=True); continue
    open(p,'w',encoding='utf-8').write(s.replace(a,b,1))
    try:
        t=time.time()
        r=subprocess.run('DB_CONNECTION=sqlite ./vendor/bin/phpunit --no-coverage --stop-on-failure --stop-on-error '+T,shell=True,cwd=R,capture_output=True,text=True)
        ok=r.returncode==0
        first=[l for l in r.stdout.split('\n') if l.startswith('1) ')]
        print(i,'صمد' if ok else 'سقط',round(time.time()-t),a[:60].replace('\n',' '),'|',(first[0][-90:] if first else '' if ok else r.stdout[-200:].replace('\n',' ')),flush=True)
    finally: open(p,'w',encoding='utf-8').write(s)
print('انتهى',flush=True)
