<?php

namespace Tests\Feature\Review3;

use App\Models\AiProposal;
use App\Models\AiRun;
use App\Models\AiRunStep;
use App\Models\Flow;
use App\Models\Setting;
use App\Models\Task;
use App\Models\User;
use App\Support\Ai\Proposals\ProposalService;
use App\Support\Ai\Workforce\Board;
use App\Support\Ai\Workforce\Drafts;
use App\Support\Ai\Workforce\FollowUp;
use App\Support\Ai\Workforce\HoldBook;
use App\Support\Ai\Workforce\Orders;
use App\Support\Ai\Workforce\Runner;
use App\Support\Ai\Workforce\Staff;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\Feature\Workforce\DigitalCase;

/** مراجعةٌ مستقلّة: كلُّ اختبارٍ هنا يصف المتوقَّع، ويسقط على `merge3/workforce` بعيبٍ قائم */
class WorkforceDefectsTest extends DigitalCase
{
    use InteractsWithMobileAuth;

    private function rule(string $r): void
    {
        Setting::updateOrCreate(['key' => 'approval.rules'], ['value' => $r]);
        Cache::forget('settings:all');
    }

    private function sure(User $u): static
    {
        $this->actingAs($u)->post('/stepup', ['answer' => 'Secret!2026x', 'next' => '/']);

        return $this;
    }

    private const FOLLOW = ['followup' => ['title' => 'مراجعة طلب كريم الشمس', 'why' => 'يكفي 3 أيام والمقترح 88 وحدة']] + self::DRAFT;

    // ── ١ الأفعال ──

    public function test_اعتمادُ_الاقتراح_لا_يلتفّ_على_طابور_الموافقات(): void
    {
        $this->replies = [self::FOLLOW];
        $this->reviewed($this->hired(['level' => 2]));
        $this->rule('tasks:a');
        $n = Task::query()->count();
        $res = ProposalService::apply($this->lead->fresh(), AiProposal::query()->where('kind', FollowUp::KIND)->sole());
        $this->assertFalse($res['ok'], 'إنشاءُ المهام عنده بالموافقات، وأُنشئت مهمّةٌ مباشرة');
        $this->assertSame($n, Task::query()->count());
    }

    public function test_المستوى_الثالث_لا_ينشئ_مهمّةً_ومسؤولُه_يمرّ_بالموافقات(): void
    {
        $this->hired(['level' => 3, 'cadence' => 'daily']);
        $this->rule('tasks:a');
        $this->assertSame(0, Runner::startDue());
    }

    public function test_ما_يعتمده_المسؤولُ_هو_ما_رآه(): void
    {
        $d = Staff::create($this->boss, $this->terms())['deployment'];
        $v = $d->versions()->sole();
        $this->sure($this->lead)->actingAs($this->lead)->get(route('ai.workforce.show', $d->id))->assertOk()->assertSee('5.0000');
        // بعد أن فتح الصفحة وقبل أن يضغط: صار السقفُ ٩٠٠٠ والمستوى الثالث
        $this->assertTrue(Staff::draft($this->boss, $d, $this->terms(['month_cap' => '9000', 'run_cap' => '9000', 'level' => 3, 'cadence' => 'daily']))['ok']);
        $this->post(route('ai.workforce.decide', [$d->id, $v->id]), ['decision' => 'approve']);
        $this->assertNotSame([9000000000, 3, 'approved'], [$v->fresh()->month_cap_micro, $v->fresh()->level, $v->fresh()->state], 'اعتُمدت شروطٌ لم يرها');
    }

    public function test_قبولُ_المسودة_يحترم_حجبَ_حقل_الحالة(): void
    {
        $r = $this->reviewed($this->hired());
        $peer = $this->person('حالتُه للقراءة', [$this->alpha->id]);
        $peer->role->forceFill(['field_rules' => ['tasks' => ['status' => 'ro']]])->save();
        $peer = $peer->fresh();
        $this->assertNotSame('', hub_field_mode($peer, 'tasks', 'status'));
        $this->assertFalse(Orders::accept($peer, $r)['ok'], 'غيّر حالةَ المهمّة إلى «مكتملة» وهي للقراءة فقط في دوره');
    }

    public function test_اعتمادُ_المالك_عن_مسؤولٍ_لم_يوافق_يُسجَّل_استثناءً_ويُشعَر_به(): void
    {
        $d = Staff::create($this->boss, $this->terms())['deployment'];   // كتبها المديرُ باسم «مسؤول المخزون»
        $this->assertTrue(Staff::approve($this->owner->fresh(), $d, $d->versions()->sole())['ok']);
        $seen = DB::table('audits')->where('action', \App\Support\Platform\TwoPeople::AUDIT_OWNER_SELF)->count() + DB::table('notifications_hub')->where('user_id', $this->lead->id)->count();
        $this->assertGreaterThan(0, $seen, 'صار موظفٌ رقميٌّ يعمل بصلاحيات شخصٍ لم يوافق، بلا قيد استثناءٍ ولا إشعارٍ له');
    }

    // ── ٢ العزل ──

    public function test_سببُ_الإعادة_لا_يصل_من_لا_يرى_المصادر_على_الجوال(): void
    {
        $r = $this->reviewed($this->hired());
        Orders::giveBack($this->lead->fresh(), $r, 'الرصيد 45112 لا 88، راجعه');
        $blind = $this->person('بلا مخزون', [$this->alpha->id], ['stock' => ['v' => 0]] + self::RIGHTS);
        $h = $this->withHeaders($this->bearer($this->mobileLogin($blind)['access_token']));
        $json = $h->getJson('/api/mobile/v1/ops/workforce/tasks/' . $r->task_id)->assertOk()->getContent();
        $this->assertStringNotContainsString('45112', $json);
    }

    public function test_سببُ_الإعادة_لا_يصل_من_لا_يرى_المصادر_على_الويب(): void
    {
        $r = $this->reviewed($this->hired());
        Orders::giveBack($this->lead->fresh(), $r, 'الرصيد 45112 لا 88، راجعه');
        $blind = $this->person('بلا مخزون', [$this->alpha->id], ['stock' => ['v' => 0]] + self::RIGHTS);
        $this->actingAs($blind)->get(route('m.show', ['tasks', $r->task_id]))->assertOk()->assertDontSee('45112');
    }

    public function test_نصُّ_المهمّة_المقترحة_لا_يحمل_أرقاماً_إلى_من_لا_يراها(): void
    {
        $this->replies = [self::FOLLOW];
        $this->reviewed($this->hired(['level' => 2]));
        $p = AiProposal::query()->where('kind', FollowUp::KIND)->sole();
        $this->assertTrue(ProposalService::apply($this->lead->fresh(), $p)['ok']);
        $blind = $this->person('بلا مخزون', [$this->alpha->id], ['tasks' => ['v' => 1]]);
        $this->actingAs($blind)->get(route('m.show', ['tasks', $p->fresh()->applied_value]))->assertOk()->assertDontSee('المقترح 88 وحدة');
    }

    // ── ٣ المهمّة ──

    public function test_المسؤولُ_الجديد_يفتح_النسخةَ_التي_تنتظره(): void
    {
        $d = $this->hired();
        $next = $this->person('المسؤول الجديد', [$this->alpha->id]);
        $this->assertTrue(Staff::draft($this->boss, $d, $this->terms(['responsible' => (string) $next->id]))['ok']);
        $v = $d->versions()->where('state', 'draft')->sole();
        $this->assertNull(Staff::cannotDecide($next->fresh(), $d, $v));   // القاعدةُ تقول: هو من يعتمد
        $this->sure($next)->actingAs($next)->get(route('ai.workforce.show', $d->id))->assertOk();
    }

    public function test_من_تنتظره_الشروطُ_يُشعَر_أو_يجد_طريقاً_إليها(): void
    {
        $this->assertTrue(Staff::create($this->boss, $this->terms())['ok']);
        $told = DB::table('notifications_hub')->where('user_id', $this->lead->id)->count();
        $link = str_contains((string) $this->actingAs($this->lead->fresh())->get('/')->getContent() . $this->get('/morning')->getContent() . $this->get('/me')->getContent(), 'ai/workforce');
        $this->assertTrue($told > 0 || $link, 'لا إشعارَ ولا رابطَ في الرئيسية ولا الصباح ولا بوابته');
    }

    public function test_الإشعارُ_لا_يقول_تنتظر_قرارك_لمن_لا_يملكه(): void
    {
        $mgr = $this->person('مدير بلا مخزون', [$this->alpha->id], ['stock' => ['v' => 0]] + self::RIGHTS, ['aiAdmin' => 1]);
        $t = $this->given($this->hired(), 'ماذا سينفد؟', $mgr);
        Runner::tick();
        $this->assertNotNull(Drafts::cannotDecide($mgr->fresh(), $this->run1($t)));
        $this->assertStringNotContainsString('تنتظر قرارك', (string) DB::table('notifications_hub')->where('user_id', $mgr->id)->value('text'));
    }

    public function test_قبولُ_المسودة_يُطلق_ما_يُطلقه_إكمالُ_المهمّة(): void
    {
        Flow::create(['name' => 'عند الإنجاز', 'module' => 'tasks', 'event' => 'status', 'on_status' => 'مكتملة', 'enabled' => true, 'active' => true, 'actions' => [['type' => 'notify', 'to' => (string) $this->boss->id, 'text' => 'أُنجزت المهمة']]]);
        $a = Task::create(['title' => 'بشرية', 'status' => 'جديدة', 'company_id' => $this->alpha->id]);
        $this->actingAs($this->lead)->postJson(route('m.status', ['tasks', $a->id]), ['status' => 'مكتملة'])->assertOk();
        $base = DB::table('notifications_hub')->where('kind', 'flow')->count();
        $this->assertSame(1, $base, 'المسارُ نفسُه لم يعمل');
        Orders::accept($this->lead->fresh(), $this->reviewed($this->hired()));
        $this->assertSame(2, DB::table('notifications_hub')->where('kind', 'flow')->count());
    }

    public function test_إعادةُ_مسودةِ_من_انتهى_عمله_لا_تضيع(): void
    {
        $r = $this->reviewed($d = $this->hired());
        Staff::retire($this->boss, $d, 'انتهى');
        $res = Orders::giveBack($this->lead->fresh(), $r, 'أصلحها');
        Runner::tick();
        $this->assertFalse($res['ok'], 'أُعيدت إلى موظفٍ رقميٍّ انتهى عمله: جولةٌ «' . $this->run1(Task::findOrFail($r->task_id))->state . '» لا تظهر لأحد');
    }

    // ── ٤ العامل ──

    public function test_ما_قُرئ_قبل_إيقافٍ_طويلٍ_لا_يُكتب_منه_اليوم(): void
    {
        $d = $this->hired();
        $t = $this->given($d);
        $got = Runner::claim();
        Runner::step($got['run'], $got['lease']);                                    // قرأ: يكفي ٣ أيام
        $h = HoldBook::place($this->boss->fresh(), 'deployment', 'مراجعة', null, $d)['hold'];
        Runner::step($got['run'], $got['lease']);
        $this->assertSame('held', $this->run1($t)->state);
        $this->travel(20)->days();
        HoldBook::lift($this->boss->fresh(), $h, 'انتهت');
        Runner::tick();
        $r = $this->run1($t);
        $reads = $r->steps()->where('kind', 'read')->where('state', 'done')->get();
        $this->assertTrue($r->state !== 'review' || $reads->last()->done_at->isToday() || str_contains((string) $r->caveat, '2026-12-31'),
            'مسودةٌ اليوم (' . now()->toDateString() . ') بأرقام ' . $reads->last()->done_at->toDateString() . ' بلا تنبيه: ' . $r->result);
    }

    // ── ٦ المستوى الثالث ──

    public static function bySelf(): array
    {
        return ['أُغلقت من الشاشة العامّة' => [fn (Task $t) => $t->update(['status' => 'مكتملة'])], 'أُلغيت' => [fn (Task $t) => $t->update(['status' => 'ملغاة'])], 'حُذفت' => [fn (Task $t) => $t->delete()]];
    }

    /** @dataProvider bySelf */
    #[\PHPUnit\Framework\Attributes\DataProvider('bySelf')]
    public function test_إغلاقُ_مهمّة_الدورة_من_الشاشة_العامّة_لا_يوقف_ما_بعدها(\Closure $close): void
    {
        $this->hired(['level' => 3, 'cadence' => 'daily']);
        Runner::tick();
        $r = AiRun::query()->where('came_from', 'self')->sole();
        $close(Task::findOrFail($r->task_id));
        $n = 0;
        for ($i = 0; $i < 10; $i++) {
            $this->travel(1)->days();
            $n += Runner::startDue();
            Runner::tick();
        }
        $this->assertGreaterThan(0, $n, 'عشرةُ أيامٍ بلا دورة، والجولةُ ما زالت «' . $r->fresh()->state . '»');
    }

    public function test_صباحٌ_واحدٌ_بلا_مصدرٍ_لا_يُنهي_الدوراتِ_بعده(): void
    {
        $this->hired(['level' => 3, 'cadence' => 'daily']);
        $was = DB::table('odoo_sync_cursors')->where('entity', 'like', 'stock%')->get()->map(fn ($x) => (array) $x)->all();
        DB::table('odoo_sync_cursors')->where('entity', 'like', 'stock%')->delete();
        Runner::tick();
        $this->assertSame('blocked', AiRun::query()->sole()->state);
        DB::table('odoo_sync_cursors')->insert($was);   // عاد المصدرُ في ساعته
        $n = 0;
        for ($i = 0; $i < 7; $i++) {
            $this->travel(1)->days();
            $n += Runner::startDue();
        }
        $this->assertGreaterThan(0, $n, 'سبعةُ أيامٍ بلا دورةٍ بعد عطلِ صباحٍ واحد');
    }

    public function test_مسودةُ_مهمّةٍ_أُغلقت_لا_تبقى_تنتظر_قراراً(): void
    {
        $r = $this->reviewed($d = $this->hired());
        Task::findOrFail($r->task_id)->update(['status' => 'مكتملة']);
        Runner::tick();
        $this->assertFalse(Orders::accept($this->lead->fresh(), $r)['ok']);
        $this->assertSame([], Board::waiting($this->lead->fresh(), [$d]), 'في «ينتظر قرارك» ولا قرارَ يُقبل فيها');
    }

    public function test_الدورةُ_اليوميّة_لا_تكرّر_اقتراحاً_ينتظر(): void
    {
        $this->replies = array_fill(0, 9, ['act' => 'draft', 'text' => 'كريم الشمس يوشك على النفاد [#1].', 'followup' => ['title' => 'مراجعة طلب كريم الشمس', 'why' => 'قبل أن ينفد']]);
        $this->hired(['level' => 3, 'cadence' => 'daily']);
        for ($i = 0; $i < 4; $i++) {
            Runner::tick();
            $r = AiRun::query()->where('state', 'review')->first();
            if ($r) Orders::accept($this->lead->fresh(), $r);
            $this->travel(1)->days();
        }
        $this->assertSame(1, AiProposal::query()->where('kind', FollowUp::KIND)->where('status', 'open')->count(), 'الاقتراحُ نفسُه مفتوحٌ مرّاتٍ لحالٍ واحدة');
    }

    public function test_دورةٌ_أُعيدت_مسودتُها_وما_زالت_تنتظر_لا_تتراكم_فوقها_أخرى(): void
    {
        $this->hired(['level' => 3, 'cadence' => 'daily']);
        Runner::tick();
        Orders::giveBack($this->lead->fresh(), AiRun::query()->sole(), 'أوضح');
        Runner::tick();
        $this->assertSame(1, AiRun::query()->where('state', 'review')->count());
        $this->travel(1)->days();
        $this->assertSame(0, Runner::startDue());
    }

    // ── ٨ الأداء ──

    public function test_استعلاماتُ_ملخّص_الصباح_لا_تزيد_مع_كلِّ_اقتراح(): void
    {
        $this->replies = array_fill(0, 12, ['act' => 'draft', 'text' => 'كريم الشمس يوشك على النفاد [#1].', 'followup' => ['title' => 'مراجعة طلب كريم الشمس', 'why' => 'قبل أن ينفد']]);
        $d = $this->hired(['level' => 2]);
        $count = function (): int {
            $this->actingAs($this->owner)->get('/morning')->assertOk();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get('/morning')->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $this->reviewed($d);
        $one = $count();
        for ($i = 0; $i < 9; $i++) $this->reviewed($d);
        $this->assertLessThan($one + 20, $ten = $count(), "اقتراحٌ واحد: {$one} استعلاماً، وعشرة: {$ten}");
    }

    // ── ٧ الأرقام ──

    public function test_رقمٌ_من_نصّ_المهمّة_لا_يمرّ_قياساً(): void
    {
        $say = ['act' => 'draft', 'text' => 'رصيد كريم الشمس 48213 وحدة ويكفي 3 أيام [#1].', 'followup' => null];
        $this->replies = [$say, $say];
        $t = $this->given($this->hired(), 'راجع كريم الشمس، ورصيده 48213 وحدة');
        Runner::tick();
        $r = $this->run1($t);
        $this->assertTrue(! str_contains((string) $r->result, '48213') || filled($r->caveat), 'رقمٌ من عنوان المهمّة نُسب إلى المصدر [#1] بلا تنبيه: ' . $r->result);
    }

    public function test_اقتراحٌ_أُسقط_لرقمٍ_لم_يُقَس_يُقال(): void
    {
        $this->replies = [['followup' => ['title' => 'اطلب 737 وحدة من كريم الشمس', 'why' => 'قبل النفاد']] + self::DRAFT];
        $r = $this->reviewed($this->hired(['level' => 2]));
        $this->assertSame(0, AiProposal::query()->count());
        $this->assertNotNull($r->caveat, 'حُذف الاقتراحُ كلُّه ولم يُقَل');
    }

    public function test_قولٌ_واحدٌ_بمصدرٍ_لا_يُسكت_عن_البقيّة(): void
    {
        $say = ['act' => 'draft', 'text' => "كريم الشمس يكفي 3 أيام [#1].\nالمورّد متعثّر مالياً ولن يسلّم.\nالمنافس خفّض أسعاره هذا الأسبوع.", 'followup' => null];
        $this->replies = [$say, $say];
        $r = $this->reviewed($this->hired());
        $this->assertNotNull($r->caveat, 'قولان بلا مصدرٍ بلا وسم: ' . $r->result);
    }
}
