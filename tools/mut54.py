import subprocess,sys,time
R='/tmp/w/t/mut54/'
ROOM='app/Support/Ops/BackupRoom.php'; RET='app/Support/Ops/BackupReturn.php'; IMP='app/Console/Commands/HubImportJson.php'; BK='app/Console/Commands/HubBackup.php'; VR='app/Support/Platform/Modules/VersionRestore.php'; MS='app/Http/Controllers/Api/MobileSyncController.php'
M=[
 (ROOM,"['doc_no', 'code', 'permit_no']","['x']"),
 (ROOM,"'-مكرر'","'-2'"),
 (ROOM,"if ($mine === null || self::print($key, $mine) !== self::print($key, (array) $now))","if ($mine === null)"),
 (ROOM,"$rows = array_values(array_filter($rows, fn ($r) => ! isset($here[self::print($key, $r)])));",""),
 (ROOM,"if (self::print($key, (array) $now) === self::print($key, $part[$now->id])) continue;","continue;"),
 (ROOM,"if ($table === 'audits') DB::table('setting_changes')",'if (false) DB::table(\'setting_changes\')'),
 (ROOM,"foreach ($key as $c) if ($columns[$c]['nullable'] && preg_match('/_(key|flag)$/', $c)) return [$c => null];",""),
 (ROOM,"($dead ? [] : ['deleted_at' => now()])","[]"),
 (ROOM,"if ($dead) return;",""),
 (ROOM,"if (! DB::table($table)->where($c, $new)->exists()) return","return"),
 (ROOM,"count(array_filter($key, fn ($c) => ($r[$c] ?? null) !== null)) === count($key)","true"),
 (ROOM,"$now->{$c}, 0, $width - mb_strlen($mark)) . $mark","$now->{$c}, 0, $width) . $mark"),
 (RET,"$this->sameChain = $sealed === [] ||","$this->sameChain = false &&"),
 (RET,"|| DB::table('audits')->where('hash', end($sealed))->exists()","|| true"),
 (RET,"'api_tokens', 'share_links',","'share_links',"),
 (RET,"'api_tokens', 'share_links',","'api_tokens',"),
 (RET,"'mobile_installations', 'mobile_sessions',","'mobile_installations',"),
 (RET,"if (empty($this->db['_meta']['columns'])) $rows = self::derived($table, $rows);",""),
 (RET,"isset($seen[$once]) ? null","false ? null"),
 (RET,"if (isset($this->people[(string) $other->id])) {","if (false) {"),
 (RET,"if ($now !== null) {\n            $this->notes[] = 'بريدُ","if (false) {\n            $this->notes[] = 'بريدُ"),
 (RET,"'deleted_at' => $other->deleted_at ?? now()","'deleted_at' => $other->deleted_at"),
 (RET,"if (! $known || empty","if (empty"),
 (RET,"in_array($table, (array) ($this->db['_meta']['tables'] ?? []), true)","false"),
 (RET,"$gone += $soft ? $at->update(['deleted_at' => now()]) : $at->delete();","$gone += 0;"),
 (RET,"foreach ($truncate ? [null] :","foreach ($truncate ? [] :"),
 (RET,"if ((int) $last <= $some[$id]) continue;","continue;"),
 (RET,"if ((int) $last <= $some[$id]) continue;",""),
 (RET,"->update(['version' => (int) $last + 1]);\n            }\n        }\n    }","->update([]);\n            }\n        }\n    }"),
 (RET,"foreach (hub_modules() as $def) foreach ($def['fields'] as $f) if (($f['ref'] ?? null) === 'accounts2') $uses[] = [$def['table'], $f['col']];",""),
 (RET,"|| ! in_array((string) $a->company_id, $codes[(string) $a->code] ?? [], true)",""),
 (RET,"if (isset($mine[(string) $a->id]) ||","if ("),
 (RET,"->whereNotIn('id', DB::table('users')->whereNull('deleted_at')->whereNotNull('role_id')->select('role_id'))",""),
 (RET,"if ($module !== null) foreach ($rows as $r) hub_audit","if (false) foreach ($rows as $r) hub_audit"),
 (RET,"$went[$label] = $label;","{}"),
 (RET,"'role_id' => 'الدور', 'companies'","'companies'"),
 (RET,"if (is_array($list) && array_is_list($list)) sort($list);",""),
 (RET,"if (! $same) $this->notes[]","if (false) $this->notes[]"),
 (RET,"$now->status !== $row['status'] ?","false ?"),
 (RET,"Setting::updateOrCreate(['key' => self::AT], ['value' => now()->toIso8601String()]);",""),
 (RET,"+ ($this->notes === [] ? [] : ['ما قيل لمن استعاد' => implode(\"\\n\", $this->notes)])",""),
 (RET,"if (! $truncate) return;\n","return;\n"),
 (IMP,"$back->settle($truncate);","$back->settle(false);"),
 (IMP,"&& ! $back->sameChain",""),
 (BK,"isset($lists[$col]) && is_string($v)","is_string($v)"),
 (BK,", 'tables' => array_values(array_filter(self::RAW_TABLES, fn ($t) => Schema::hasTable($t)))",""),
]
T='tests/Feature/BackupOverLaterWorkTest.php tests/Feature/Review20/BackupOverLaterDataTest.php tests/Feature/BackupKeepsEveryColumnTest.php'
only=[int(x) for x in sys.argv[1:]] or range(len(M))
for i in only:
    f,a,b=M[i]; p=R+f; s=open(p,encoding='utf-8').read()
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
