import subprocess, os
R='/tmp/w/t/small9'
muts=[
 ('app/Support/Ops/AppFault.php',"return $release !== null && ! version_compare($release, (string) $solvedAfter, '>');","return false;"),
 ('app/Support/Ops/AppFault.php',"usort($seen, version_compare(...));","sort($seen);"),
 ('app/Http/Controllers/Web/ErrorCenterController.php',"$e->kind === 'app' ? \\App\\Support\\Ops\\AppFault::seenUpTo($e) : (string) config('hub.version')","(string) config('hub.version')"),
 ('app/Support/Ops/ErrorLog.php',"$release ?? (string) config('hub.version')","(string) config('hub.version')"),
]
for i,(f,a,b) in enumerate(muts,1):
    p=os.path.join(R,f); s=open(p).read()
    assert s.count(a)==1,(i,f,s.count(a))
    open(p,'w').write(s.replace(a,b))
    try:
        r=subprocess.run(['./vendor/bin/phpunit','--no-coverage','--filter','test_an_old_app_still','tests/Feature/Mobile/AppFaultReportsTest.php'],cwd=R,capture_output=True,text=True,env={**os.environ,'DB_CONNECTION':'sqlite'})
        print(i,'CAUGHT' if r.returncode else 'SURVIVED',f,flush=True)
    finally:
        open(p,'w').write(s)
print('done',flush=True)
