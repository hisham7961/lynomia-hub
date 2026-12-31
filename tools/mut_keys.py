import subprocess,re
R='/tmp/w/mutp8/'
def run(files):
    r=subprocess.run(['./vendor/bin/phpunit','--no-coverage',*files],cwd=R,capture_output=True,text=True,env={**__import__('os').environ,'DB_CONNECTION':'sqlite'})
    t=r.stdout+r.stderr
    m=re.findall(r'^(OK .*|Tests: .*)$',t,re.M)
    return r.returncode,(m or [t[-200:]])[-1]
T=['tests/Feature/Sealing/KeyRotationTest.php','tests/Feature/HeldSecretsTest.php']
K='app/Support/Security/KeyRotation.php'; H='app/Support/Platform/Approvals/HeldSecrets.php'
M=[
('as typed',K," && ! str_starts_with($plain, EncryptedOrPlain::AS_TYPED)",""),
('no approvals row',K,"        $found['approvals'] = $this->rows(","        if (false) $found['approvals'] = $this->rows("),
('no approvals snapshots',K,"[...array_keys($of), 'approvals']","array_keys($of)"),
('waiting unwraps',K,"(string) ($approval['mod'] ?? '')))), false);","(string) ($approval['mod'] ?? '')))), true);"),
('no digest carry',H,"            if (is_string($row[$digest] ?? null) && hash_equals($row[$digest], ApprovalContent::digest($was))) $set[$digest] = ApprovalContent::digest($is);","            unset($digest);"),
('digest healed',H," && hash_equals($row[$digest], ApprovalContent::digest($was))",""),
('sealKept no carry',H,"update(self::rewritten((array) $row, $sealed))","update(['payload' => $sealed])"),
('row flag',K,"$row ? HeldSecrets::rewritten($approval, $again) : ['payload' => $again]","['payload' => $again]"),
]
for n,f,a,b in M:
    s=open(R+f,encoding='utf-8').read(); assert s.count(a)==1,(n,s.count(a))
    open(R+f,'w',encoding='utf-8').write(s.replace(a,b))
    try: c,m=run(T)
    finally: open(R+f,'w',encoding='utf-8').write(s)
    print('dead ' if c else 'ALIVE',n,'|',m,flush=True)
print('done')
