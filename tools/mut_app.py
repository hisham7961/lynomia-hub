import subprocess, os
R='/tmp/w/t/small9'
muts=[
 ('app/Support/Ops/AppFault.php',"        return null;\n    }\n\n    /**\n     * أسطرُ","        return $first;\n    }\n\n    /**\n     * أسطرُ"),
 ('app/Support/Ops/AppFault.php',"            } elseif (preg_match(self::ADDRESS","            } elseif ($line !== '' || preg_match(self::ADDRESS"),
 ('app/Support/Ops/AppFault.php',"ErrorLog::maskPath('/' . ltrim($s, '/'))","'/' . ltrim($s, '/')"),
 ('app/Support/Ops/ErrorLog.php',"$req = $far === null ? self::httpRequest() : null;","$req = self::httpRequest();"),
 ('app/Http/Controllers/Api/MobileFaultController.php',"if ($n > $cap)","if (false)"),
 ('app/Support/Ops/ErrorSnippet.php',"if ($forModel && in_array($e->kind, ErrorLog::REPORTED, true)) return null;",""),
 ('app/Support/Ops/ErrorLog.php',"if (! in_array($kind, self::REPORTED, true)) self::tell","if ($kind !== 'js') self::tell"),
 ('app/Http/Controllers/Web/ErrorCenterController.php',"! $e->file && ! $e->url ? collect() : ",""),
 ('app/Http/Middleware/MobilePortalGuard.php',"        'mobile.client_errors',                 // عطلُ التطبيق: كتابةٌ لا تعيد شيئاً\n",""),
]
for i,(f,a,b) in enumerate(muts,1):
    p=os.path.join(R,f); s=open(p).read()
    assert s.count(a)==1,(i,f,s.count(a))
    open(p,'w').write(s.replace(a,b))
    try:
        r=subprocess.run(['./vendor/bin/phpunit','--no-coverage','--stop-on-failure','tests/Feature/Mobile/AppFaultReportsTest.php'],cwd=R,capture_output=True,text=True,env={**os.environ,'DB_CONNECTION':'sqlite'})
        print(i,'CAUGHT' if r.returncode else 'SURVIVED',f,flush=True)
    finally:
        open(p,'w').write(s)
print('done',flush=True)
