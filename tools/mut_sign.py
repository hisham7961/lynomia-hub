import subprocess,sys,os
root='/tmp/w/t/final4'
os.chdir(root)
muts=[
 ('app/Support/Platform/ApprovalService.php',"            self::tellSigned($ap, $signer, $decision, $note);\n","",['tests/Feature/ApprovalSignatureRightTest.php']),
 ('app/Support/Platform/ApprovalService.php',"                self::tellSigned($ap, $u, $decision, $note);\n","",['tests/Feature/Platform/ApprovalChainTest.php']),
 ('app/Support/Platform/Approvals/SignedDecision.php',"return self::may($u, $ap) && ($decision === 'reject' || TwoPeople::oneOf($u, $ap) === null);","return self::may($u, $ap);",['tests/Feature/Platform/WhoKnowsAPasswordTest.php']),
 ('app/Support/Platform/Approvals/SignedDecision.php',"if (self::counts($sender, $ap, $decision)) return [null, null];","if (self::may($sender, $ap)) return [null, null];",['tests/Feature/Platform/WhoKnowsAPasswordTest.php']),
]
env=dict(os.environ,DB_CONNECTION='sqlite')
for f,a,b,t in muts:
    s=open(f,encoding='utf-8').read()
    assert s.count(a)==1,(f,a,s.count(a))
    try:
        open(f,'w',encoding='utf-8').write(s.replace(a,b))
        r=subprocess.run(['./vendor/bin/phpunit','--no-coverage',*t],env=env,capture_output=True,text=True)
        print('CAUGHT' if r.returncode else 'SURVIVED',a.strip()[:90],'|',[l for l in r.stdout.splitlines() if l.startswith(('Tests:','OK'))])
    finally:
        open(f,'w',encoding='utf-8').write(s)
