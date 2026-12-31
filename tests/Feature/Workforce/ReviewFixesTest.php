<?php

namespace Tests\Feature\Workforce;

use App\Models\AiProposal;
use App\Models\AiRun;
use App\Models\Task;
use App\Models\User;
use App\Support\Ai\Proposals\ProposalService;
use App\Support\Ai\Workforce\Board;
use App\Support\Ai\Workforce\Door;
use App\Support\Ai\Workforce\FollowUp;
use App\Support\Ai\Workforce\HoldBook;
use App\Support\Ai\Workforce\Mind;
use App\Support\Ai\Workforce\Orders;
use App\Support\Ai\Workforce\Runner;
use App\Support\Ai\Workforce\Staff;
use Illuminate\Support\Facades\DB;

/** ما أُضيف بعد المراجعة ولا تغطّيه اختباراتُ المراجِع (`Review3`) */
class ReviewFixesTest extends DigitalCase
{
    private const FOLLOW = ['followup' => ['title' => 'مراجعة طلب كريم الشمس', 'why' => 'يكفي 3 أيام']] + self::DRAFT;

    private function told(User $u): string
    {
        return implode("\n", DB::table('notifications_hub')->where('user_id', $u->id)->pluck('text')->all());
    }

    // ── الشروط ──

    public function test_اعتمادٌ_ببصمةٍ_قديمةٍ_يُردّ_ويقول_إنها_تغيّرت(): void
    {
        $d = Staff::create($this->boss, $this->terms())['deployment'];
        $v = $d->versions()->sole();
        $seen = $v->seal();
        Staff::draft($this->boss, $d, $this->terms(['month_cap' => '9']));
        $r = Staff::approve($this->lead->fresh(), $d, $v, $seen);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('تغيّرت الشروط', (string) $r['why']);
        $this->assertTrue(Staff::approve($this->lead->fresh(), $d, $v, $v->fresh()->seal())['ok']);
    }

    public function test_المالكُ_يعتمد_عن_غيره_فيُقيَّد_باسمه_ويعلم_المسؤولُ_قبل_أيِّ_عمل(): void
    {
        $d = Staff::create($this->boss, $this->terms(['level' => 3, 'cadence' => 'daily']))['deployment'];
        $this->assertStringContainsString('تنتظر موافقتك', $this->told($this->lead));
        $this->assertTrue(Staff::approve($this->owner->fresh(), $d, $d->versions()->sole())['ok']);
        $a = DB::table('audits')->where('action', Staff::AUDIT_OWNER_FOR)->first();
        $this->assertNotNull($a);
        $this->assertStringContainsString((string) $this->lead->id, (string) json_encode($a));
        $this->assertStringContainsString('أنت المسؤول عنه', $this->told($this->lead));
        $this->assertSame(0, AiRun::query()->count());   // لم يبدأ شيءٌ بعد، والإشعارُ في معاملة الاعتماد
        $n = DB::table('notifications_hub')->where('user_id', $this->lead->id)->where('kind', 'workforce')->pluck('link')->unique()->all();
        $this->assertSame([route('ai.workforce.show', $d->id, false)], array_values($n));

        // ومن وافق بنفسه لا استثناءَ عنه
        $this->hired(['name' => 'ثانٍ']);
        $this->assertSame(1, DB::table('audits')->where('action', Staff::AUDIT_OWNER_FOR)->count());
    }

    public function test_المسؤولُ_الجديد_يجدها_في_ينتظرك_ولا_يملك_شيئاً_قبل_موافقته(): void
    {
        $d = $this->hired();
        $next = $this->person('الجديد', [$this->alpha->id]);
        $this->assertFalse(Door::open($next));
        Staff::draft($this->boss, $d, $this->terms(['responsible' => (string) $next->id]));
        $next = $next->fresh();
        $this->assertTrue(Door::open($next));
        $this->assertSame(['terms'], array_column(Board::overview($next)['waiting'], 'kind'));
        $this->assertStringContainsString('تنتظر موافقتك', $this->told($next));
        $this->assertFalse(Door::runs($next, $d));
        $this->assertNull(Board::card($next, $d)['cost']);
        $v = $d->versions()->where('state', 'draft')->sole();
        $this->assertTrue(Staff::reject($next, $d, $v, 'لست المعني')['ok']);
        $this->assertFalse(Door::open($next->fresh()));   // ردّها فلا بابَ له بعدها
    }

    // ── المهمّة ──

    public function test_حذفُ_المهمّة_ينهي_مسودتها_واستعادتُها_تعيدها_وإغلاقُها_لا_يُعيد(): void
    {
        $this->replies = [self::FOLLOW, self::FOLLOW];
        $r = $this->reviewed($d = $this->hired(['level' => 2]));
        $t = Task::query()->findOrFail($r->task_id);
        $t->delete();
        $this->assertSame(['stopped', Orders::WHY_DELETED], [$r->fresh()->state, $r->fresh()->why]);
        $this->assertSame('superseded', AiProposal::query()->sole()->status);
        $this->assertSame([], Board::waiting($this->lead->fresh(), [$d]));
        Task::withTrashed()->findOrFail($t->id)->restore();
        $this->assertSame('review', $r->fresh()->state);
        $t->fresh()->update(['status' => 'ملغاة']);
        $this->assertSame('stopped', $r->fresh()->state);
        $t->fresh()->update(['status' => 'قيد التنفيذ']);
        $res = Orders::accept($this->lead->fresh(), $r);
        $this->assertSame([false, Orders::WHY_CLOSED], [$res['ok'], $res['why']]);
    }

    public function test_إغلاقٌ_كُتب_خارج_النموذج_يلحقه_العامل(): void
    {
        $a = $this->reviewed($d = $this->hired());
        $b = $this->given($d);
        DB::table('tasks')->where('id', $a->task_id)->update(['status' => 'مكتملة']);
        $this->assertSame(1, Orders::sweep());
        $this->assertSame(['stopped', 'queued'], [$a->fresh()->state, $this->run1($b)->state]);
    }

    public function test_قبولُ_المسودة_لا_يطوي_اقتراحَها(): void
    {
        $this->replies = [self::FOLLOW];
        $r = $this->reviewed($this->hired(['level' => 2]));
        $this->assertTrue(Orders::accept($this->lead->fresh(), $r)['ok']);
        $this->assertSame('open', AiProposal::query()->sole()->status);
        $t = Task::query()->findOrFail($r->task_id);
        $this->assertSame(['مكتملة', true], [$t->status, $t->getAttribute('completed_at') !== null]);
    }

    public function test_سببُ_الإعادة_لا_يُكتب_في_قيد_النشاط_ويبقى_من_أعادها(): void
    {
        $r = $this->reviewed($this->hired());
        $this->actingAs($this->lead);
        Orders::giveBack($this->lead->fresh(), $r, 'الرصيد 45112 لا 88');
        $rows = DB::table('audits')->where('module', 'tasks')->where('record_id', $r->task_id)->get();
        $this->assertStringNotContainsString('45112', (string) json_encode($rows));
        $this->assertSame([(string) $this->lead->id], $rows->where('action', Orders::AUDIT_RETURN)->pluck('user_id')->map(fn ($x) => (string) $x)->values()->all());
        $rounds = Board::ofTask($this->lead->fresh(), $r->task_id);   // ومن يرى المسودة يقرؤه
        $this->assertSame(['الرصيد 45112 لا 88', 'الرصيد 45112 لا 88'], [$rounds[0]['note'], $rounds[1]['decision_note']]);
    }

    // ── العامل ──

    public function test_حالٌ_لم_تتغيّر_وأمرُها_معلَّقٌ_لا_نداءَ_لها(): void
    {
        $this->replies = array_fill(0, 5, ['act' => 'draft', 'text' => 'كريم الشمس يوشك على النفاد [#1].', 'followup' => ['title' => 'مراجعة طلب كريم الشمس', 'why' => 'قبل أن ينفد']]);
        $this->hired(['level' => 3, 'cadence' => 'daily']);
        $this->travel(1)->days();   // أوّلُ أمرٍ يخرج من التسعين يوماً هنا، فلا يتغيّر المعدّلُ بعده
        Runner::tick();
        $this->assertTrue(Orders::accept($this->lead->fresh(), AiRun::query()->sole())['ok']);   // قُبلت المسودة، واقتراحُها ما زال ينتظر
        $calls = count($this->sent);
        $this->travel(1)->days();
        $this->assertSame(1, Runner::tick()['started']);
        $r = AiRun::query()->where('state', 'stopped')->sole();
        $this->assertSame([$calls, 'ملغاة'], [count($this->sent), Task::query()->findOrFail($r->task_id)->status]);
        $this->assertStringContainsString('لم يتغير', (string) $r->why);

        // تغيّر الرصيدُ فتغيّرت الحال: يكتب
        $this->stock(11, '2');
        $this->travel(1)->days();
        Runner::tick();
        $this->assertSame($calls + 1, count($this->sent));
    }

    public function test_ما_طلبه_إنسانٌ_يُكتب_ولو_لم_تتغيّر_الحال_واقتراحُه_المكرَّر_يُقال(): void
    {
        $this->replies = [self::FOLLOW, self::FOLLOW];
        $d = $this->hired(['level' => 2]);
        $this->reviewed($d);
        $two = $this->reviewed($d);
        $this->assertSame(1, AiProposal::query()->where('status', 'open')->count());
        $this->assertStringContainsString('مراجعة طلب كريم الشمس', (string) $two->caveat);
        $this->assertStringContainsString('ينتظر الاعتماد', (string) $two->caveat);
    }

    public function test_مهمّةُ_متابعةٍ_مفتوحةٌ_لحالٍ_لا_يُقترح_لها_ثانيةً(): void
    {
        $this->replies = array_fill(0, 3, self::FOLLOW);
        $d = $this->hired(['level' => 2]);
        $this->reviewed($d);
        ProposalService::apply($this->lead->fresh(), $p = AiProposal::query()->sole());
        $this->assertStringContainsString('مفتوحة', (string) $this->reviewed($d)->caveat);
        Task::query()->findOrFail($p->fresh()->applied_value)->update(['status' => 'مكتملة']);
        $this->reviewed($d);   // أُغلقت والحالُ باقية: يُقترح من جديد
        $this->assertSame(1, AiProposal::query()->where('status', 'open')->count());
    }

    public function test_قراءةٌ_من_أمس_تُعاد_قبل_النداء_والمسودةُ_تقول_حتى_متى(): void
    {
        $t = $this->given($d = $this->hired());
        $got = Runner::claim();
        Runner::step($got['run'], $got['lease']);
        $h = HoldBook::place($this->boss->fresh(), 'deployment', 'مراجعة', null, $d)['hold'];
        Runner::step($got['run'], $got['lease']);
        $this->stock(11, '2');
        $this->travel(1)->days();
        HoldBook::lift($this->boss->fresh(), $h, 'انتهت');
        $this->replies = [['act' => 'draft', 'text' => 'المتاح 8 من كريم الشمس [#1].', 'followup' => null]];
        Runner::tick();
        $r = $this->run1($t);
        $this->assertSame(['review', 1, 1], [$r->state, count($this->sent), $r->steps()->where('kind', 'read')->where('state', 'done')->count()]);
        $this->assertStringContainsString('المتاح 8', (string) $r->result);
        $this->assertSame('2026-12-31', $r->figures_until->toDateString());
        $this->actingAs($this->lead->fresh())->get(route('m.show', ['tasks', $t->id]))->assertOk()->assertSee('الأرقام حتى');
    }

    /** كان المعرّفُ العشوائيُّ يحسم بينهما، فتسبق الدورةُ طلبَ إنسانٍ مرّةً وتتأخّر مرّة */
    public function test_في_الثانية_نفسها_ما_طلبه_إنسانٌ_قبل_دورته(): void
    {
        $t = $this->given($this->hired(['level' => 3, 'cadence' => 'daily']));
        $this->assertSame(1, Runner::startDue());
        DB::table('ai_runs')->where('came_from', 'self')->update(['id' => '00000000-0000-4000-8000-000000000001']);
        DB::table('ai_runs')->update(['created_at' => now()]);
        $this->assertSame((string) $this->run1($t)->id, Runner::claim()['run'] ?? null);
    }

    public function test_كلُّ_قولٍ_بلا_مصدرٍ_يُوسم_في_موضعه(): void
    {
        $say = ['act' => 'draft', 'text' => "ما سينفد:\n- كريم الشمس يكفي 3 أيام. [#1]\n- المورّد متعثّر مالياً. والمقترح 88 وحدة [#1].\nالمنافس خفّض أسعاره", 'followup' => null];
        $this->replies = [$say];
        $r = $this->reviewed($this->hired());
        $x = Mind::NO_SOURCE;
        $this->assertSame("ما سينفد:\n- كريم الشمس يكفي 3 أيام. [#1]\n- المورّد متعثّر مالياً. {$x} والمقترح 88 وحدة [#1].\nالمنافس خفّض أسعاره {$x}", $r->result);
        $this->assertStringContainsString('(2)', (string) $r->caveat);
        $this->actingAs($this->lead->fresh())->get(route('m.show', ['tasks', $r->task_id]))->assertOk()->assertSee('<mark>بلا مصدر</mark>', false);
    }

    public function test_مهارةٌ_نُزعت_سببُ_توقّفها_هو_النزع(): void
    {
        $both = ['role' => 'sales_follower', 'skills' => ['hub_sales_change', 'hub_customers_stopped']];
        $t = $this->given($d = $this->hired($both));
        $got = Runner::claim();
        Runner::step($got['run'], $got['lease']);
        Runner::step($got['run'], $got['lease']);
        Staff::draft($this->boss, $d, $this->terms(['skills' => ['hub_sales_change']] + $both));
        Staff::approve($this->lead->fresh(), $d, $d->versions()->where('state', 'draft')->sole());
        Runner::step($got['run'], $got['lease']);
        $this->assertStringContainsString('نُزعت من شروطه مهارة', (string) $this->run1($t)->why);
        $this->replies = [['act' => 'draft', 'text' => 'هبطت المبيعات من 5000.000 د.ك إلى 0 [#1].', 'followup' => null]];
        Orders::again($this->lead->fresh(), $this->run1($t));
        Runner::tick();
        $this->assertSame('review', $this->run1($t)->state);
    }

    // ── الشاشات ──

    public function test_القائمةُ_واللوحةُ_تسمّيانه_بوسمه_بلا_استعلامٍ_لكلِّ_صفّ(): void
    {
        $d = $this->hired(['name' => 'راصد المخزون']);
        $n = function (string $url): int {
            $this->actingAs($this->owner)->get($url)->assertOk()->assertSee('راصد المخزون، موظف رقمي');
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get($url);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $this->given($d);
        $one = [$n('/m/tasks'), $n('/m/tasks/board')];
        for ($i = 0; $i < 6; $i++) $this->given($d, 'مهمة ' . $i);
        $this->assertSame($one, [$n('/m/tasks'), $n('/m/tasks/board')]);
    }

    /** ما في `WorkforceSoundTest` بعد سطر الاسم: القائمةُ واللوحةُ تسمّيانه بطلبٍ صريح، وما عداهما لا يسمّيه */
    public function test_اسمُه_في_القائمة_واللوحة_وحدَهما_ومهمّتُه_تُصدَّر_وتُحذف_وتُستعاد(): void
    {
        $r = $this->reviewed($d = $this->hired(['name' => 'سَعدان']));
        $t = Task::query()->findOrFail($r->task_id);
        $t->update(['due' => '2026-12-01']);
        $this->actingAs($this->owner);
        foreach (['/', '/morning', '/team', '/me'] as $url) $this->get($url)->assertOk()->assertDontSee('سَعدان')->assertDontSee($d->id);
        foreach (['/m/tasks', '/m/tasks/board'] as $url) $this->get($url)->assertOk()->assertSee('سَعدان، موظف رقمي')->assertDontSee($d->id);
        $this->assertSame(200, $this->get('/m/tasks/export')->baseResponse->getStatusCode());
        $p = \App\Models\Project::query()->where('company_id', $this->alpha->id)->firstOrFail();
        $this->from('/x')->put(route('m.update', ['tasks', $t->id]), ['title' => $t->title, 'projectId' => $p->id, 'assigneeId' => $this->lead->id])->assertSessionHasErrors('assigneeId');
        $this->assertNull($t->fresh()->assignee_id);
        $this->delete(route('m.destroy', ['tasks', $t->id]));
        $this->assertNull(Task::query()->find($t->id));
        $this->post(route('m.restore', ['tasks', $t->id]));
        $this->assertSame($d->id, Task::query()->findOrFail($t->id)->assignee_deployment_id);
        $this->assertTrue(Orders::accept($this->lead->fresh(), $r)['ok']);
    }

    public function test_صفحةُ_المهمّة_القرارُ_أوّلاً_وزرٌّ_رئيسيٌّ_واحد(): void
    {
        $this->replies = [self::FOLLOW];
        $r = $this->reviewed($this->hired(['level' => 2]));
        $html = $this->actingAs($this->lead->fresh())->get(route('m.show', ['tasks', $r->task_id]))->assertOk()
            ->assertSeeInOrder(['عمل الموظف الرقمي', 'والمقترح طلب 88 وحدة', '✓ اقبلها وأكمل المهمة', 'ما يقترحه: مراجعة طلب كريم الشمس', '✓ افتح مهمة المتابعة', '<h3 class="cardtitle">البيانات</h3>'], false)->getContent();
        $this->assertSame(1, substr_count($html, 'عمل الموظف الرقمي</h3>'));
        $this->assertSame(1, preg_match_all('/<button class="btn p">✓/u', (string) $html));
        // ومن لا قرارَ له يرى حقولَ المهمّة أوّلاً
        $reader = $this->person('قارئ', [$this->alpha->id], ['tasks' => ['v' => 1]] + self::RIGHTS);
        $this->actingAs($reader)->get(route('m.show', ['tasks', $r->task_id]))->assertOk()->assertSeeInOrder(['<h3 class="cardtitle">البيانات</h3>', 'عمل الموظف الرقمي'], false);
    }

    public function test_الكلفةُ_تُقرأ_بالدولار_والصفرُ_صفر(): void
    {
        $d = $this->hired();
        $this->actingAs($this->lead)->get(route('ai.workforce.show', $d->id))->assertOk()->assertSee('<b>0</b>', false)->assertSee('5.0000 دولار')->assertDontSee('USD')->assertDontSee('0.0000');
    }

    public function test_من_يمرّ_إنشاؤه_بالموافقات_لا_يُعرض_عليه_الاقتراح(): void
    {
        $this->replies = [self::FOLLOW];
        $this->reviewed($this->hired(['level' => 2]));
        $this->assertCount(1, ProposalService::openFor($this->lead->fresh()));
        \App\Models\Setting::updateOrCreate(['key' => 'approval.rules'], ['value' => 'tasks:a']);
        \Illuminate\Support\Facades\Cache::forget('settings:all');
        $this->assertCount(0, ProposalService::openFor($this->lead->fresh()));
        $this->assertFalse((new FollowUp())->canAct($this->lead->fresh(), AiProposal::query()->sole()));
    }
}
