<?php
use App\Models\AlertRule; use App\Support\Ops\{AlertEngine,Health}; use Illuminate\Support\Facades\DB; use Illuminate\Support\Str;
if (! str_contains(config('database.connections.sqlite.database'), 'join4b')) { echo "WRONG DB\n"; return; }
$o = App\Models\User::whereHas('role', fn ($q) => $q->where('is_owner', true))->orderBy('id')->first(); auth()->login($o);
$now = now();
DB::table('audits')->orderByDesc('id')->skip(3)->take(1)->get()->each(fn ($a) => DB::table('audits')->where('id', $a->id)->update(['action' => 'عُبث به']));
DB::table('audit_verifications')->insert(['mode'=>'auto','started_at'=>$now->copy()->subHours(2),'finished_at'=>$now->copy()->subHours(2),'duration_ms'=>900,'result'=>'fail','checked_rows'=>400,'mismatch_rows'=>0,'first_bad_id'=>17,'message'=>'قيدٌ لا تطابق بصمتُه محتواه — عُدّل مباشرةً في القاعدة']);
DB::table('security_findings')->insertOrIgnore(['id'=>(string) Str::uuid(),'code'=>'audit_chain','entity_type'=>'org','entity_id'=>'','severity'=>'critical','title'=>'سلسلة التدقيق مكسورة','description'=>'آخر ثلاثين قيداً لا تتّصل بصماتها.','remediation'=>'افتح مركز نزاهة التدقيق وشغّل التحقّق الكامل.','status'=>'open','first_seen_at'=>$now,'last_seen_at'=>$now,'created_at'=>$now,'updated_at'=>$now]);
foreach (['alerts','digest'] as $j) App\Support\Platform\Settings::put('heartbeat.'.$j, $now->copy()->subDays(40)->toDateTimeString(), 'internal');
if (! AlertRule::where('source','health.scheduler')->exists()) AlertRule::create(['name'=>'المجدولات الواقفة','mod'=>'','field'=>'x','op'=>'يساوي','val'=>'1','status'=>'مفعّلة','source'=>'health.scheduler','window_min'=>240,'cooldown_min'=>60]);
(new AlertEngine())->evaluate(Health::check());
$v = App\Support\Insights\ActionCenter::signals(true);
foreach ($v['visible'] as $m) echo $m['sev'], ' | ', $m['key'], ' | ', $m['title'], ' | +', count($m['also']), "\n";
