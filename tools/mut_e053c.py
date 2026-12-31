import subprocess,sys,shutil,os,re
R='/tmp/w/mutj4/'
A='app/Support/Insights/ActionCenter.php'; O='app/Support/Insights/OneCause.php'; Q='app/Support/Insights/AttentionQueue.php'; B='app/Support/Insights/CeoBoard.php'; D='app/Console/Commands/HubDigest.php'
M=[
 ('about okr',O,"        'okr.*' => 'okrs:*:due',\n",""),
 ('about expiry okrs',O,"        'expiry:okrs:*:due' => 'okrs:*:due',\n",""),
 ('counts join',O,"            if ($its !== []) $join($i, (int) array_key_first($its));\n",""),
 ('counts gravest',O,"            uasort($its, fn ($a, $b) => self::rank($b) <=> self::rank($a));\n",""),
 ('sev of gravest',O,"        foreach ($its as $s) if (self::rank($s) > self::rank($lead)) $lead['sev'] = $s['sev'];\n",""),
 ('knowsLess',O,"        return self::passesOn($s) ? 2 : (int) str_starts_with((string) ($s['key'] ?? ''), 'expiry:');","        return 0;"),
 ('besides',O,"        return array_values(array_filter($matters, fn ($m) => array_filter([$m, ...($m['also'] ?? [])],","        if (true) return array_values($matters);\n        return array_values(array_filter($matters, fn ($m) => array_filter([$m, ...($m['also'] ?? [])],"),
 ('besides also',O,"array_filter([$m, ...($m['also'] ?? [])],","array_filter([$m],"),
 ('sort',A,"        usort($visible, fn ($a, $b) => OneCause::rank($b) <=> OneCause::rank($a));\n",""),
 ('disposition one',A,"        foreach ($its as $sig) {\n            $data = [","        foreach (array_slice($its, 0, 1) as $sig) {\n            $data = ["),
 ('dismiss any',A,"in_array('حرج', array_column($its, 'sev'), true)) return false;","$its[0]['sev'] === 'حرج') return false;"),
 ('reopen one',A,"SignalState::whereIn('skey', array_column($its, 'key'))->delete();","SignalState::where('skey', $skey)->delete();"),
 ('dismissed critical returns',A,"$st?->state === 'dismissed' && ($s['sev'] ?? '') !== 'حرج' => 'dismissed',","$st?->state === 'dismissed' => 'dismissed',"),
 ('job alerts',A,"($source === 'health.scheduler' ? 'scheduler.job' : $source)","$source"),
 ('alert counts',A," + ($counts === null ? [] : ['counts' => $counts])",""),
 ('behind security',Q,"'security' => ['bad' => ['audit.chain'], 'unknown' => ['audit.chain.unverified']][$data['chain_state'] ?? ''] ?? [],","'security' => [],"),
 ('behind scheduler',Q,"            'scheduler' => array_map(fn ($job) => 'scheduler.job:' . $job,\n                array_keys(array_filter((array) ($data['jobs'] ?? []), fn ($j) => ($j['status'] ?? '') === Health::UNAVAILABLE))),\n",""),
 ('ofSystem types',Q,"[...$signal['types'] ?? [], $signal['type'] ?? '']","[$signal['type'] ?? '']"),
 ('urgent besides',B,"OneCause::besides(array_filter(ActionCenter::signals($fresh)['visible'],","array_values(array_filter(ActionCenter::signals($fresh)['visible'],"),
 ('digest together',D,"OneCause::together(","(fn ($x) => $x)("),
 ('returns first',A,"            if (! in_array(self::standing($then), ['snoozed', 'dismissed'], true)) return $day;","            return $day;"),
 ('returns last',A,"        sort($days);\n        foreach ($days as $day) {\n            $then","        rsort($days);\n        foreach ($days as $day) {\n            $then"),
]
out=open('/tmp/w/log/mut_e053c.txt','w')
only=sys.argv[1:] 
for name,f,a,b in M:
    if only and name not in only: continue
    p=R+f; src=open(p,encoding='utf-8').read()
    if src.count(a)!=1:
        out.write(f'?? {name}: {src.count(a)}\n'); out.flush(); continue
    try:
        open(p,'w',encoding='utf-8').write(src.replace(a,b))
        r=subprocess.run(['./vendor/bin/phpunit','--no-coverage','tests/Feature/Platform/OneCauseOneLineTest.php'],cwd=R,env={**os.environ,'DB_CONNECTION':'sqlite'},capture_output=True,text=True)
        m=re.search(r'(OK \(.*|Tests: .*|PHP Parse.*|Fatal.*)',r.stdout+r.stderr)
        out.write(('ALIVE ' if r.returncode==0 else 'dead  ')+name+' | '+(m.group(1) if m else '?')+'\n'); out.flush()
    finally:
        open(p,'w',encoding='utf-8').write(src)
out.write('done\n'); out.close()
