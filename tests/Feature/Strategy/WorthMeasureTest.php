<?php

namespace Tests\Feature\Strategy;

use App\Models\AuditEntry;
use App\Models\Change;
use App\Models\Idea;
use App\Models\Service;
use App\Models\Strategy\Improvement;
use App\Models\Strategy\ImprovementValue;
use App\Models\Task;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Insights\Strategy\Worth\Stage;
use App\Support\Insights\Strategy\Worth\WorthBook;
use App\Support\Insights\Strategy\Worth\WorthDesk;
use App\Support\Insights\Strategy\Worth\WorthWatch;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** خطُّ الأساس قبل التنفيذ، والقياسُ بعد أيامه، وما لم يُقَس غيرُ معلوم */
class WorthMeasureTest extends TestCase
{
    use WorthFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootWorth();
    }

    public function test_خطُّ_الأساس_يقرؤه_النظام(): void
    {
        $i = $this->improve();
        $this->assertSame(['300.000000', '2026-06-02', '2026-07-01', 'KWD', 'up', 30, $this->keeper->id], [$i->base, $i->base_from?->toDateString(), $i->base_to->toDateString(), $i->unit, $i->better, $i->days, $i->created_by]);
        $page = WorthBook::page($this->keeper, $i);
        $this->assertSame(['waiting', 'لم تُنفَّذ المهمةُ بعد.', '300.000 د.ك', 'أفضل بـ90.000 د.ك', null, null], [$page['stage'], $page['said'], $page['base']['said'], $page['expected'], $page['measured'], $page['attested']]);
        $this->assertSame([2, 'خطُّ أساس'], [AuditEntry::where('action', WorthDesk::AUDIT_ACTION)->count(), AuditEntry::where('action', WorthDesk::AUDIT_ACTION)->orderBy('id')->value('name')]);
        // لا يُعدَّل ولا يُحذف
        foreach ([fn () => $i->update(['base' => '1']), fn () => $i->delete(), fn () => ImprovementValue::firstOrFail()->update(['amount' => '1']), fn () => ImprovementValue::firstOrFail()->delete()] as $do) {
            try {
                $do();
                $this->fail('كُتب فوق ما كان');
            } catch (\LogicException) {
                $i->refresh();
            }
        }
        $this->assertSame(['300.000000', '90.000000'], [Improvement::firstOrFail()->base, ImprovementValue::firstOrFail()->amount]);
    }

    public function test_يُعلَّق_بما_لم_يبدأ_وحدَه(): void
    {
        $task = fn (string $status, array $x = []) => Task::create($x + ['title' => 'عمل', 'company_id' => $this->co->id, 'status' => $status])->id;
        $try = fn (array $x) => $this->whyNot(fn () => $this->improve($x));
        $this->assertStringContainsString('بدأ العملُ على المهمة', $try(['record' => $task('قيد التنفيذ')]));
        $this->assertStringContainsString('نُفِّذت المهمة', $try(['record' => $task('مكتملة')]));
        $this->assertStringContainsString('أُلغيت المهمة', $try(['record' => $task('ملغاة')]));
        // نُفِّذت ثم أُعيد فتحُها: الرقمُ اليومَ بعدها لا قبلها
        $this->does('2026-07-03');
        $this->task->update(['status' => 'جديدة', 'completed_at' => null]);
        $this->assertStringContainsString('أُعيد فتحُه', $try([]));
        // ما لا يقرؤه، وما ليس من الأنواع الثلاثة، وشركةٌ أخرى
        $far = $this->company('شركة باء');
        $theirs = Task::create(['title' => 'سرّ', 'company_id' => $far->id, 'status' => 'جديدة'])->id;
        $gone = Task::create(['title' => 'محذوفة', 'company_id' => $this->co->id, 'status' => 'جديدة']);
        $gone->delete();
        foreach ([['record' => $theirs], ['record' => $gone->id], ['module' => 'tickets', 'record' => Ticket::create(['subject' => 'x', 'company_id' => $this->co->id, 'status' => 'جديدة'])->id]] as $x) $this->assertSame('اختر السجلَّ من القائمة.', $try($x));
        // ومن لا يقرأ حالَ المهام لا يعلّق بها: التحسينُ يقول أبدأت أم لا
        $blind = $this->reader([$this->co->id], self::worthMatrix(), ['field_rules' => ['tasks' => ['status' => 'hide']]]);
        $this->assertSame('اختر السجلَّ من القائمة.', $this->whyNot(fn () => $this->improve(['record' => $task('جديدة')], $blind)));
        // مقياسٌ واحدٌ لكلِّ سجل، وله أن يُقاس بغيره
        $new = $task('جديدة');
        $this->improve(['record' => $new]);
        $this->assertStringContainsString('تحسينٌ مفتوحٌ بالمقياس نفسِه', $try(['record' => $new]));
        $this->improve(['record' => $new, 'gauge' => 'kpi:' . $this->kpi()->id]);
        $this->assertSame(2, Improvement::count());
    }

    /** اختيارُ المقياس إفشاءٌ له، واختيارُ السجل قولٌ عن حاله */
    public function test_لا_يُختار_إلا_ممّا_يقرؤه_صاحبُه(): void
    {
        $co = (string) $this->co->id;
        $two = $this->company('شركة باء');
        $kpi = 'kpi:' . $this->kpi()->id;
        $count = ['source' => 'count', 'src_module' => 'tickets', 'src_status' => 'جديدة'];
        $goal = $this->objective('خدمةٌ أسرع');
        [$auto, $typed, $theirs] = [$this->kr($goal, 'تذاكرُ لم تُحلّ', '10', '2', null, $count), $this->kr($goal, 'رضا العملاء', '1', '5', '3'), $this->kr($this->objective('هدفُ باء', $two), 'تذاكرُ باء', '10', '2', null, $count)];
        $picks = fn (User $u) => array_map(array_keys(...), array_diff_key(WorthBook::choices($u, $co)['gauges'], ['figure' => 1]));
        $role = fn (array $less = [], array $x = []) => $this->reader([$this->co->id, $two->id], $less + self::worthMatrix(), $x);
        $this->assertSame(['kpi' => [$kpi], 'result' => ["result:{$auto->id}"]], $picks($role()));
        // والمالكُ يقرأ كلَّ شيء، ولا يقيس بما يكتبه إنسان
        $this->assertSame(['kpi' => [$kpi], 'result' => ["result:{$auto->id}"]], $picks($this->owner));
        $this->assertSame('اختر المقياسَ من القائمة.', $this->whyNot(fn () => $this->improve(['gauge' => "result:{$typed->id}"], $this->owner)));
        // نتيجةٌ حُجب رقمُها أو لا يقرأ وحدتَها: يبقى المؤشر
        foreach ([$role(x: ['field_rules' => ['krs' => ['currentValue' => 'hide']]]), $role(x: ['field_rules' => ['krs' => ['title' => 'hide']]]), $role(['krs' => []])] as $u) {
            $this->assertSame(['kpi' => [$kpi]], $picks($u));
            $this->assertSame('اختر المقياسَ من القائمة.', $this->whyNot(fn () => $this->improve(['gauge' => "result:{$auto->id}"], $u)));
        }
        // ومن لا يقرأ التذاكرَ لا يختار ما يعدّها
        $this->assertSame([], $picks($role(['tickets' => []])));
        // ما يُكتب بيدٍ وما يقيس شركةً أخرى لا يصلحان، ولو أُرسل مفتاحُهما
        foreach (["result:{$typed->id}", "result:{$theirs->id}", 'kpi:لا شيء', 'figure:nope', 'x'] as $key) $this->assertSame('اختر المقياسَ من القائمة.', $this->whyNot(fn () => $this->improve(['gauge' => $key], $role())), $key);
        // وسجلٌّ حُجب عنوانُه أو حالُه لا يُعرض للاختيار
        $offered = fn (User $u) => array_keys(WorthBook::choices($u, $co)['records']['tasks'] ?? []);
        $this->assertSame([(string) $this->task->id], $offered($role()));
        foreach (['title', 'status'] as $f) $this->assertSame([], $offered($role(x: ['field_rules' => ['tasks' => [$f => 'hide']]])), $f);
        $this->assertSame(0, Improvement::count());
    }

    /** ما يُعرض للاختيار كلُّه، أو يُقال إنه بعضُه */
    public function test_لا_يُقصّ_ما_يُختار_منه_بصمت(): void
    {
        $co = (string) $this->co->id;
        $two = $this->company('شركة باء');
        $u = $this->reader([$this->co->id, $two->id], self::worthMatrix());
        $count = ['source' => 'count', 'src_module' => 'tickets', 'src_status' => 'جديدة'];
        $far = $this->objective('هدفُ باء', $two);
        foreach (range(1, 110) as $n) $this->kr($far, sprintf('أ %03d', $n), '10', '2', null, $count);
        $mine = $this->kr($this->objective('خدمةٌ أسرع'), 'ي تذاكرُ لم تُحلّ', '10', '2', null, $count);
        foreach (range(1, 110) as $n) $this->kpi(['name' => sprintf('مؤشر %03d', $n), 'sort' => $n]);
        $all = WorthBook::choices($u, $co);
        $this->assertSame([["result:{$mine->id}"], 110, false], [array_keys($all['gauges']['result']), count($all['gauges']['kpi']), $all['cut']]);
        $this->actingAs($u)->get(route('value.index', ['company' => $co]))->assertOk()->assertDontSee('تُعرض أحدثُ');

        $row = fn (int $n) => ['id' => (string) Str::uuid(), 'title' => sprintf('مهمة %03d', $n), 'company_id' => $co, 'status' => 'جديدة', 'version' => 1, 'created_at' => now()->addMinute(), 'updated_at' => now()->addMinute()];
        foreach (array_chunk(array_map($row, range(1, 100)), 50) as $some) DB::table('tasks')->insert($some);
        $all = WorthBook::choices($u, $co);
        $this->assertSame([true, 100, false], [$all['cut'], count($all['records']['tasks']), isset($all['records']['tasks'][$this->task->id])]);
        $this->get(route('value.index', ['company' => $co]))->assertOk()->assertSee('تُعرض أحدثُ 100 من كلِّ نوع. ولغيرها اضغط «قِس أثرَه» في صفحة السجل نفسِه.');
        // وما ليس من أحدثها يُختار من صفحته
        $this->assertTrue(isset(WorthBook::choices($u, $co, 'tasks', (string) $this->task->id)['records']['tasks'][$this->task->id]));
    }

    public function test_مقياسٌ_لا_يُقرأ_اليوم_لا_يُعلَّق_به(): void
    {
        $new = $this->company('شركة باء');
        $this->feature(SectionAccess::VALUE, $new);
        $u = $this->reader([$new->id], self::worthMatrix());
        $t = Task::create(['title' => 'عمل', 'company_id' => $new->id, 'status' => 'جديدة']);
        $this->assertStringContainsString('لا يُقرأ هذا المقياسُ الآن: ', $this->whyNot(fn () => WorthDesk::open($u, (string) $new->id, ['name' => 'بلا مصدر', 'module' => 'tasks', 'record' => $t->id, 'gauge' => self::SALES, 'days' => 30])));
        $this->assertSame(0, Improvement::count());
    }

    public function test_يُقاس_بعد_أيامه_بالأيام_نفسِها(): void
    {
        $i = $this->improve();
        $this->does('2026-07-10');
        $this->sells('2026-07-11', '2026-08-09', '12');
        $this->travelTo('2026-08-09 09:00');
        $s = Stage::of($i);
        $this->assertSame(['running', '2026-07-10', '2026-07-11', '2026-08-09'], [$s->name, $s->doneOn, $s->from, $s->to]);
        $this->assertSame('fine', WorthWatch::check($i->id));
        $this->assertSame('لم تنتهِ أيامُ القياس بعد.', $this->whyNot(fn () => WorthDesk::measure($this->keeper, $i)));
        $this->assertSame(0, ImprovementValue::where('kind', 'measured')->count());

        $this->travelTo('2026-08-10 09:00');
        $this->assertSame('raised', WorthWatch::check($i->id));
        $this->assertSame('updated', WorthWatch::check($i->id), 'فحصُ الغد لا يكتب القراءةَ نفسَها ثانية');
        $m = ImprovementValue::where('kind', 'measured')->sole();
        $this->assertSame(['60.000000', null, '300', '360', '2026-07-11', '2026-08-09'], [$m->amount, $m->written_by, $m->ground['before']['value'], $m->ground['after']['value'], $m->ground['after']['from'], $m->ground['after']['to']]);
        // قيس ولم يُصدَّق: المتحقِّقُ غيرُ معلوم
        $row = WorthBook::all($this->keeper, (string) $this->co->id)['groups']['measured'][0];
        $this->assertSame(['أفضل بـ90.000 د.ك', 'أفضل بـ60.000 د.ك', null, false], [$row['expected'], $row['measured'], $row['attested'], $row['yours']]);
        $this->assertTrue(WorthBook::all($this->judge, (string) $this->co->id)['groups']['measured'][0]['yours']);
    }

    public function test_ما_لم_يكتمل_مصدرُه_يُقال_ولا_يصير_صفراً(): void
    {
        $i = $this->improve();
        $this->does('2026-07-10');
        $this->sells('2026-07-11', '2026-07-25', '12');
        $this->synced($this->src, '2026-07-25 21:00:00');
        $this->travelTo('2026-08-10 09:00');
        $this->assertSame(['fine', 'unread', 0], [WorthWatch::check($i->id), Stage::of($i)->name, ImprovementValue::where('kind', 'measured')->count()]);
        $page = WorthBook::page($this->keeper, $i);
        $this->assertStringContainsString('وصل المصدرُ حتى 2026-07-25', (string) $page['blocked']);
        $this->assertSame([null, null], [$page['measured'], $page['attested']]);
        // بعد ثلاثة أيامٍ من الانتظار يُقال لمن علّقه، مرةً واحدة
        $this->travelTo('2026-08-14 09:00');
        $this->assertSame(['raised', 'updated', ['unread']], [WorthWatch::check($i->id), WorthWatch::check($i->id), $this->alerts()]);
        $this->assertStringContainsString('وصل المصدرُ حتى', $this->whyNot(fn () => WorthDesk::measure($this->keeper, $i)));
        // اكتمل: يُقاس وحدَه ويُغلق التنبيه
        $this->synced($this->src);
        WorthWatch::check($i->id);
        $this->assertSame(['measured', ['attest'], '-120.000000'], [Stage::of($i)->name, $this->alerts(), ImprovementValue::where('kind', 'measured')->sole()->amount]);
    }

    public function test_ما_يُقرأ_في_يومه_يُقرأ_مرةً(): void
    {
        $this->tickets(5);
        $k = $this->kpi();
        $i = $this->improve(['gauge' => "kpi:{$k->id}", 'days' => 7, 'expected' => '3', 'note' => 'رأيُ الفريق']);
        $this->assertSame(['5.000000', null, '2026-07-02', 'تذكرة', 'down'], [$i->base, $i->base_from, $i->base_to->toDateString(), $i->unit, $i->better]);
        $this->does('2026-07-05');
        Ticket::query()->limit(3)->get()->each->update(['status' => 'مغلقة']);
        $this->travelTo('2026-07-13 09:00');
        WorthWatch::check($i->id);
        $this->assertSame('أفضل بـ3 تذكرة', WorthBook::page($this->keeper, $i)['measured'], 'نقصت، ونقصانُها تحسّن');
        // تذاكرُ الأسبوع التالي ليست أثرَ هذا الأسبوع
        $this->tickets(9);
        $this->travelTo('2026-07-15 09:00');
        WorthWatch::check($i->id);
        $this->assertSame('3.000000', ImprovementValue::where('kind', 'measured')->sole()->amount);
    }

    /** نتيجةٌ تُقرأ من سلسلةٍ مسجَّلة: نقطةٌ في وسط الأيام ليست جواباً عنها كلِّها */
    public function test_نقطةٌ_قبل_نهاية_الأيام_ليست_قياساً(): void
    {
        $u = $this->reader([$this->co->id], ['services' => ['v' => 1]] + self::worthMatrix());
        $s = Service::create(['name' => 'دعمٌ شهري', 'company_id' => $this->co->id, 'status' => 'نشطة']);
        hub_metric_put('services', (string) $s->id, 'nps', 60, now());
        $kr = $this->kr($this->objective('رضا العملاء'), 'مؤشرُ الرضا', '0', '80', null, ['source' => 'metric', 'src_module' => 'services', 'src_record' => $s->id, 'src_metric' => 'nps']);
        $i = $this->improve(['gauge' => "result:{$kr->id}", 'days' => 7, 'expected' => null, 'note' => null], $u);
        $this->does('2026-07-05', null, $u);
        hub_metric_put('services', (string) $s->id, 'nps', 70, Carbon::parse('2026-07-08 10:00'));
        $this->travelTo('2026-07-13 09:00');
        WorthWatch::check($i->id);
        $this->assertSame(['unread', 'آخرُ ما سُجّل منه في 2026-07-08، قبل نهاية أيام القياس'], [Stage::of($i)->name, WorthBook::page($u, $i)['blocked']]);
        hub_metric_put('services', (string) $s->id, 'nps', 72, Carbon::parse('2026-07-12 22:00'));
        WorthWatch::check($i->id);
        $this->assertSame('12.000000', ImprovementValue::where('kind', 'measured')->sole()->amount);
    }

    public function test_ما_فات_وقتُه_لا_يُقاس_بقيمة_اليوم(): void
    {
        $this->tickets(5);
        $i = $this->improve(['gauge' => 'kpi:' . $this->kpi()->id, 'days' => 7, 'expected' => null]);
        $this->does('2026-07-05');
        $this->travelTo('2026-07-27 09:00');
        WorthWatch::check($i->id);
        $this->assertStringContainsString('فاتت أيامُه', (string) WorthBook::page($this->keeper, $i)['blocked']);
        $this->assertSame(['unread', 0, ['unread']], [Stage::of($i)->name, ImprovementValue::count(), $this->alerts()]);
    }

    public function test_مقياسٌ_تغيّر_لا_يُقارن_بنفسه(): void
    {
        $k = $this->kpi();
        $i = $this->improve(['gauge' => "kpi:{$k->id}", 'days' => 7]);
        $why = function () use ($i) {
            WorthWatch::check($i->id);

            return (string) WorthBook::page($this->keeper, $i)['blocked'];
        };
        $this->does('2026-07-05');
        $this->travelTo('2026-07-13 09:00');
        $k->update(['formula' => ['a' => ['agg' => 'count', 'module' => 'tickets', 'col' => '', 'st' => 'مغلقة'], 'combine' => 'none']]);
        $this->assertStringContainsString('تغيّر ما يحسبه المقياسُ', $why());
        // والمعادلةُ نفسُها كُتبت بشكلٍ آخر لم تتغيّر: خانةٌ فارغة، ومقياسٌ ثانٍ لا يُجمع به
        $k->update(['formula' => ['combine' => 'none', 'b' => ['agg' => 'sum', 'module' => 'fin'], 'a' => ['st' => 'جديدة', 'module' => 'tickets', 'col' => null]], 'unit' => 'ساعة']);
        $this->assertStringContainsString('تغيّرت وحدةُ المقياس', $why());
        $k->delete();
        $this->actingAs($this->owner);
        $this->assertStringContainsString('لم يعد قائماً', (string) WorthBook::page($this->owner, $i)['blocked']);
        $this->assertSame(0, ImprovementValue::where('kind', 'measured')->count());
    }

    public function test_يومُ_التنفيذ_من_السجل_أو_من_تدقيقه(): void
    {
        // المهمةُ من الجوال أو الكانبان: لا يومَ في عمودها، ويومُها في التدقيق
        $i = $this->improve();
        $this->travelTo('2026-07-09 12:00');
        $this->actingAs($this->keeper);
        $this->task->update(['status' => 'منجزة']);
        $this->assertSame('2026-07-09', Stage::of($i)->doneOn);
        // الفكرةُ لا عمودَ ليوم تنفيذها
        $idea = Idea::create(['title' => 'فكرة', 'company_id' => $this->co->id, 'status' => 'معتمدة']);
        $j = $this->improve(['module' => 'ideas', 'record' => $idea->id]);
        $this->travelTo('2026-07-12 12:00');
        $idea->update(['status' => 'مُنجزة']);
        $this->assertSame('2026-07-12', Stage::of($j)->doneOn);
        // التغييرُ بيومه المكتوب. ويومٌ قبل خطِّ الأساس لا قبلَ له ولا بعد
        $change = Change::create(['title' => 'نقل الخادم', 'company_id' => $this->co->id, 'status' => 'مجدول']);
        $k = $this->improve(['module' => 'changes', 'record' => $change->id]);
        $change->update(['status' => 'منفّذ', 'done_at' => '2026-06-20 10:00']);
        $s = Stage::of($k);
        $this->assertSame(['unread', null], [$s->name, $s->from]);
        $this->assertStringContainsString('قبل خطِّ الأساس', (string) $s->why);
        // لا يومَ في سجله ولا في تدقيقه
        DB::table('audits')->where('module', 'ideas')->delete();
        $s = Stage::of($j);
        $this->assertSame(['unread', null], [$s->name, $s->doneOn]);
        $this->assertStringContainsString('لا يُعرف في أيِّ يوم', (string) $s->why);
        $this->assertSame(['raised', ['unread']], [WorthWatch::check($j->id), $this->alerts()]);
    }

    public function test_ما_تغيّر_رقمُه_بعد_التصديق_يُقال_ولا_يُبدَّل(): void
    {
        $i = $this->measured();
        $this->attests($i);
        $this->assertSame(['attested', []], [Stage::of($i)->name, $this->alerts()]);
        // فاتورةٌ متأخرةٌ دخلت أيامَ القياس
        $this->order('2026-08-01', [[1, '40']]);
        $this->assertSame(['raised', 'updated', ['moved']], [WorthWatch::check($i->id), WorthWatch::check($i->id), $this->alerts()]);
        $page = WorthBook::page($this->judge, $i);
        $this->assertSame(['moved', 'أفضل بـ60.000 د.ك', 'أفضل بـ100.000 د.ك'], [$page['stage'], $page['attested'], $page['values']['measured'][0]['moved_to']]);
        $this->assertStringContainsString('اقرأه من جديد', $this->whyNot(fn () => $this->attests($i)));
        // من يقرؤه من جديد يكتب نسخةً تنتظر تصديقاً، وما صُدِّق باقٍ
        WorthDesk::measure($this->keeper, $i);
        $this->assertSame(['measured', ['attest'], 2], [Stage::of($i)->name, $this->alerts(), ImprovementValue::where('kind', 'measured')->count()]);
        $this->attests($i);
        $this->assertSame(['60.000000', '100.000000'], ImprovementValue::where('kind', 'attested')->orderBy('id')->pluck('amount')->all());
        // عاد المصدرُ إلى ما كان عليه: لا خبر
        $this->order('2026-08-02', [[1, '5']]);
        WorthWatch::check($i->id);
        $this->assertSame(['moved'], $this->alerts());
        $this->order('2026-08-02', [[1, '-5']]);
        WorthWatch::check($i->id);
        $this->assertSame([[], null], [$this->alerts(), Stage::of($i)->measured?->moved_at]);
    }

    public function test_المجدولُ_يقيس_ما_فُعِّل_ويُغلق_ما_أُطفئ(): void
    {
        $i = $this->improve();
        $this->does('2026-07-10');
        $this->sells('2026-07-11', '2026-08-09', '8');
        $this->travelTo('2026-08-10 08:25');
        $this->feature(SectionAccess::VALUE, null, false);
        $this->artisan('hub:strategy-watch')->assertExitCode(0);
        $this->assertSame([0, []], [ImprovementValue::where('kind', 'measured')->count(), $this->alerts()]);
        $this->feature(SectionAccess::VALUE);
        $this->artisan('hub:strategy-watch')->assertExitCode(0);
        $this->assertSame(['أسوأ بـ60.000 د.ك', ['attest']], [WorthBook::page($this->keeper, $i)['measured'], $this->alerts()]);
        $this->feature(SectionAccess::VALUE, null, false);
        $this->artisan('hub:strategy-watch')->assertExitCode(0);
        $this->assertSame([], $this->alerts());
    }
}
