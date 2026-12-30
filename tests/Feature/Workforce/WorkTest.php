<?php

namespace Tests\Feature\Workforce;

use App\Models\AiProposal;
use App\Models\AiRun;
use App\Models\AiRunStep;
use App\Models\AiUsageEvent;
use App\Models\Task;
use App\Support\Ai\Proposals\ProposalService;
use App\Support\Ai\Workforce\Drafts;
use App\Support\Ai\Workforce\FollowUp;
use App\Support\Ai\Workforce\HoldBook;
use App\Support\Ai\Workforce\Money;
use App\Support\Ai\Workforce\Orders;
use App\Support\Ai\Workforce\Runner;
use App\Support\Ai\Workforce\Staff;
use Illuminate\Support\Facades\DB;

/** العملُ من المهمّة إلى المسودة إلى قرار الإنسان، بلا تكرارٍ ولا كلفةٍ خارج السقف */
class WorkTest extends DigitalCase
{
    public function test_مهمّةٌ_تصير_مسودةً_يقبلها_إنسان(): void
    {
        $d = $this->hired();
        $t = $this->given($d);
        $this->assertSame([null, $d->id], [$t->assignee_id, $t->assignee_deployment_id]);
        Runner::tick();

        $r = $this->run1($t);
        $this->assertSame('review', $r->state, (string) $r->why);
        $this->assertStringContainsString('88', (string) $r->result);
        $this->assertNull($r->caveat);
        $this->assertSame(['read', 'think'], $r->steps()->pluck('kind')->all());
        $this->assertSame([null, null], $r->steps()->get()->map(fn ($s) => $s->result)->all());   // ما قُرئ مُحي وبقي مصدرُه
        $this->assertSame('hub_stock_cover', $r->result_sources[0]['tool']);
        $this->assertStringNotContainsString('88', (string) DB::table('ai_runs')->where('id', $r->id)->value('result'));   // مشفَّرة
        $this->assertCount(1, $this->sent);
        $this->assertSame('قيد التنفيذ', $t->fresh()->status);
        $this->assertSame(1, DB::table('notifications_hub')->where('user_id', $this->lead->id)->where('record_id', $t->id)->count());

        $this->assertTrue(Orders::accept($this->lead->fresh(), $r)['ok']);
        $this->assertSame(['accepted', 'مكتملة'], [$r->fresh()->state, $t->fresh()->status]);
        $this->assertNotNull(DB::table('tasks')->where('id', $t->id)->value('completed_at'));
        $this->assertFalse(Orders::accept($this->lead->fresh(), $r)['ok']);
        $this->assertSame(1, DB::table('audits')->where('action', Orders::AUDIT_ACCEPT)->where('user_id', null)->orWhere('action', Orders::AUDIT_ACCEPT)->count());
    }

    public function test_الإعادةُ_بسببٍ_جولةٌ_جديدةٌ_تحمله(): void
    {
        $r = $this->reviewed($this->hired());
        $this->assertFalse(Orders::giveBack($this->lead->fresh(), $r, '  ')['ok']);
        $this->assertTrue(Orders::giveBack($this->lead->fresh(), $r, 'اذكر متى ينفد')['ok']);
        Runner::tick();
        $two = AiRun::query()->where('task_id', $r->task_id)->where('number', 2)->firstOrFail();
        $this->assertSame(['returned', 'review'], [$r->fresh()->state, $two->state]);
        $this->assertStringContainsString('اذكر متى ينفد', $this->sent[1]['messages'][1]['content']);
    }

    public function test_الكلفةُ_من_دفتر_الاستهلاك_نفسِه(): void
    {
        $d = $this->hired();
        $r = $this->reviewed($d);
        $e = AiUsageEvent::query()->where('correlation', $r->id)->get();
        $this->assertCount(1, $e);
        $this->assertSame([(string) $this->alpha->id, 'workforce', (string) $this->lead->id, $r->steps()->where('kind', 'think')->value('id')],
            [$e[0]->company_id, $e[0]->feature, $e[0]->user_id, $e[0]->request_id]);
        $this->assertSame(485, (int) $e[0]->cost_micro);   // (٤٢٠ + ٦٥) رمزاً بسعر ٠٫٠٠١ للألف
        $this->assertSame(['0.0005', '0.0005', '5.0000', 0], array_values(array_intersect_key(Money::of($d), ['month' => 1, 'total' => 1, 'cap' => 1, 'unknown' => 1])));
    }

    public function test_السقفُ_يُفحص_قبل_النداء(): void
    {
        $t = $this->given($this->hired(['run_cap' => '0.0010', 'month_cap' => '1']));
        Runner::tick();
        $this->assertSame(['blocked', 0], [$this->run1($t)->state, count($this->sent)]);
        $this->assertStringContainsString('سقف', (string) $this->run1($t)->why);
    }

    public function test_نموذجٌ_بلا_سعرٍ_لا_يُعمل_به(): void
    {
        DB::table('ai_models')->update(['pricing' => '[]']);
        $t = $this->given($this->hired());
        Runner::tick();
        $this->assertSame(['blocked', 0], [$this->run1($t)->state, count($this->sent)]);
    }

    public function test_لا_شيءَ_يُقرأ_فلا_يُدفع(): void
    {
        $d = $this->hired();
        DB::table('odoo_sync_cursors')->where('entity', 'like', 'stock%')->delete();
        $t = $this->given($d);
        Runner::tick();
        $this->assertSame(['blocked', 0], [$this->run1($t)->state, count($this->sent)]);
        $this->assertStringContainsString('لا رقم متاح', (string) $this->run1($t)->why);
    }

    public function test_موتُ_العامل_أثناء_نداءٍ_مدفوعٍ_لا_يكرّره(): void
    {
        $t = $this->given($this->hired());
        // أسوأُ لحظة: النداءُ وقع ودُفع، ولم يُكتب ردُّه بعد
        $die = true;
        AiUsageEvent::updated(function () use (&$die) {
            if ($die) throw new \Error('مات العامل');
        });
        try {
            Runner::tick();
            $this->fail('لم يمت');
        } catch (\Error $e) {
            $this->assertSame('مات العامل', $e->getMessage());
        }
        $die = false;
        $this->assertSame(['running', 'running'], [$this->run1($t)->state, $this->run1($t)->steps()->get()->last()->state]);
        Runner::tick();
        $this->assertCount(1, $this->sent);   // العقدُ قائمٌ: لا أحدَ يأخذها

        $this->travel(30)->minutes();
        Runner::tick();
        Runner::tick();
        $r = $this->run1($t);
        $this->assertSame(['blocked', 1, 1], [$r->state, count($this->sent), AiUsageEvent::query()->count()]);
        $this->assertSame(['done', 'unclear'], $r->steps()->pluck('state')->all());

        $this->assertTrue(Orders::again($this->lead->fresh(), $r)['ok']);
        Runner::tick();
        $this->assertSame(['review', 2], [$r->fresh()->state, count($this->sent)]);
    }

    public function test_موتُ_العامل_بين_خطوتين_يُستأنف_بلا_تكرار(): void
    {
        $t = $this->given($this->hired());
        $got = Runner::claim();
        $this->assertNotNull($got);
        $this->assertTrue(Runner::step($got['run'], $got['lease']));   // قرأ، ثم مات
        $this->assertNull(Runner::claim());
        $this->travel(30)->minutes();
        Runner::tick();
        $r = $this->run1($t);
        $this->assertSame(['review', ['read', 'think'], 1], [$r->state, $r->steps()->pluck('kind')->all(), count($this->sent)]);
    }

    public function test_قراءةٌ_انقطعت_تُعاد_في_صفِّها(): void
    {
        $t = $this->given($this->hired());
        $got = Runner::claim();
        AiRunStep::create(['run_id' => $got['run'], 'position' => 1, 'kind' => 'read', 'act' => 'read_figures', 'skill' => 'hub_stock_cover', 'state' => 'running', 'started_at' => now()]);
        $this->travel(30)->minutes();
        Runner::tick();
        $this->assertSame([['read', 'think'], ['done', 'done']], [$this->run1($t)->steps()->pluck('kind')->all(), $this->run1($t)->steps()->pluck('state')->all()]);
    }

    public function test_من_انتهى_عقدُه_لا_يكتب_فوق_من_أخذها(): void
    {
        $t = $this->given($this->hired());
        $this->replies = [function () use ($t) {
            AiRun::query()->where('task_id', $t->id)->update(['lease' => 'عاملٌ آخر']);

            return self::DRAFT;
        }];
        Runner::tick();
        $r = $this->run1($t);
        $this->assertSame(['running', 'عاملٌ آخر', 'running'], [$r->state, $r->lease, $r->steps()->get()->last()->state]);
    }

    public function test_موظفٌ_واحدٌ_لا_يعمل_على_جولتين_معاً(): void
    {
        $d = $this->hired();
        $this->given($d);
        $this->given($d, 'مهمةٌ ثانية');
        $this->assertNotNull(Runner::claim());
        $this->assertNull(Runner::claim());
    }

    public function test_عطلُ_المزوّد_يؤجّل_ثم_يُكمل(): void
    {
        $t = $this->given($this->hired());
        $this->replies = [500, 500];
        Runner::tick();
        $r = $this->run1($t);
        $this->assertSame('queued', $r->state, (string) $r->why);
        $this->assertNotNull($r->not_before);
        $n = count($this->sent);
        Runner::tick();
        $this->assertCount($n, $this->sent);
        \Illuminate\Support\Facades\Cache::flush();
        $this->travel(Runner::REST_MINUTES + 1)->minutes();
        Runner::tick();
        $this->assertSame('review', $r->fresh()->state, (string) $r->fresh()->why);
    }

    public function test_رقمٌ_لم_يُقَس_يُعاد_مرّةً_ثم_يُحذف_ويُقال(): void
    {
        $bad = ['act' => 'draft', 'text' => 'كريم الشمس يكفي 3 أيام [#1]. والمقترح 737 وحدة [#1].', 'followup' => null];
        $this->replies = [$bad, $bad];
        $t = $this->given($this->hired());
        Runner::tick();
        $r = $this->run1($t);
        $this->assertSame(['review', 2], [$r->state, count($this->sent)]);
        $this->assertStringContainsString('737', $this->sent[1]['messages'][1]['content']);
        $this->assertStringNotContainsString('737', (string) $r->result);
        $this->assertStringContainsString('لم تُقَس', (string) $r->caveat);
    }

    public function test_قولٌ_بلا_مصدرٍ_يُوسم(): void
    {
        $this->replies = array_fill(0, 2, ['act' => 'draft', 'text' => 'كريم الشمس يوشك على النفاد.', 'followup' => null]);
        $r = $this->reviewed($this->hired());
        $this->assertStringContainsString('لا تذكر مصدراً', (string) $r->caveat);
    }

    public function test_ما_يريد_فعلَه_اقتراحٌ_يعتمده_إنسان(): void
    {
        $this->replies = [['followup' => ['title' => 'مراجعة طلب كريم الشمس', 'why' => 'يكفي 3 أيام']] + self::DRAFT];
        $r = $this->reviewed($this->hired(['level' => 2]));
        $before = Task::query()->count();
        $p = AiProposal::query()->where('kind', FollowUp::KIND)->sole();
        $this->assertSame([$r->task_id, 'open', true], [$p->record_id, $p->status, str_starts_with((string) $p->current_value, $r->deployment_id . ':')]);   // بصمتُه الموظفُ مع الحال لا الجولة
        $this->assertSame($before, Task::query()->count());   // لم يُكتب شيء

        $reader = $this->person('زميل', [$this->alpha->id], ['tasks' => ['v' => 1, 'a' => 1, 'e' => 1]]);
        $this->assertFalse(ProposalService::canAct($reader, $p));   // لا يرى مصدرَها فلا يراها
        $this->assertTrue(ProposalService::apply($this->lead->fresh(), $p)['ok']);
        $new = Task::query()->findOrFail($p->fresh()->applied_value);
        $this->assertSame([(string) $this->alpha->id, null, null], [(string) $new->company_id, $new->assignee_id, $new->assignee_deployment_id]);
        // المهمّةُ الجديدةُ يراها من لا يرى المخزون: لا اسمَ صنفٍ فيها ولا رقمَه، والتفصيلُ في المهمّة الأصل
        $this->assertStringNotContainsString('كريم الشمس', $new->title . $new->description);
        $this->assertStringContainsString($r->task_id, (string) data_get($new->meta, 'origin.link'));
        $this->actingAs($this->lead->fresh())->get(route('m.show', ['tasks', $r->task_id]))->assertOk()->assertSee('اقترح متابعة: مراجعة طلب كريم الشمس — يكفي 3 أيام');
    }

    public function test_المستوى_الأوّل_لا_يقترح_والإعادةُ_تطوي_الاقتراح(): void
    {
        $draft = ['followup' => ['title' => 'مراجعة الطلب', 'why' => '']] + self::DRAFT;
        $this->replies = [$draft, $draft];
        $r = $this->reviewed($this->hired());
        $this->assertSame(0, AiProposal::query()->count());
        $this->assertSame('refused', $r->steps()->where('kind', 'propose')->value('state'));

        $two = $this->reviewed($this->hired(['name' => 'ثانٍ', 'level' => 2]));
        Orders::giveBack($this->lead->fresh(), $two, 'ليست هذه');
        $this->assertSame('superseded', AiProposal::query()->sole()->status);
    }

    public function test_المستوى_الثالث_يبدأ_دورةً_واحدةً_في_يومها(): void
    {
        $d = $this->hired(['level' => 3, 'cadence' => 'daily']);
        $this->hired(['name' => 'لا يبدأ وحده']);
        $this->assertSame(1, Runner::tick()['started']);
        $this->assertSame(0, Runner::tick()['started']);
        $r = AiRun::query()->where('came_from', 'self')->sole();
        $this->assertSame([$d->id, 'review', 'daily:2026-12-31'], [$r->deployment_id, $r->state, $r->period_key]);
        $this->travel(1)->days();
        $this->assertSame(0, Runner::startDue());   // مسودةُ أمسِ لم يقرأها أحد
        Orders::take($this->lead->fresh(), $r->task_id);
        $this->assertSame(1, Runner::startDue());
        $this->travelTo(now()->addDay()->setTime(5, 0));
        $this->assertSame(0, Runner::startDue());
    }

    public function test_سحبُ_المهمّة_وإغلاقُها_يوقفان_ما_بدأ(): void
    {
        $d = $this->hired();
        $a = $this->given($d);
        $got = Runner::claim();
        Runner::step($got['run'], $got['lease']);
        $this->assertTrue(Orders::take($this->lead->fresh(), (string) $a->id)['ok']);
        $this->assertFalse(Runner::step($got['run'], $got['lease']));
        $this->assertSame(['stopped', null], [$this->run1($a)->state, $a->fresh()->assignee_deployment_id]);

        $b = $this->given($d);
        $b->update(['status' => 'ملغاة']);
        Runner::tick();
        $this->assertSame(['stopped', 0], [$this->run1($b)->state, count($this->sent)]);
    }

    public function test_مهمّةٌ_من_اللوحة_تُسند_إليه_ولا_يجتمع_مسؤولان(): void
    {
        $d = $this->hired();
        $t = Task::create(['title' => 'راجع المخزون', 'status' => 'جديدة', 'company_id' => $this->alpha->id]);
        $hers = Task::create(['title' => 'لزميل', 'status' => 'جديدة', 'company_id' => $this->alpha->id, 'assignee_id' => $this->boss->id]);
        $private = Task::create(['title' => 'خاصة', 'status' => 'جديدة', 'company_id' => $this->alpha->id, 'private' => true]);
        $private->forceFill(['created_by' => $this->lead->id])->save();
        $this->assertFalse(Orders::hand($this->lead->fresh(), $d, (string) $hers->id)['ok']);
        $this->assertFalse(Orders::hand($this->lead->fresh(), $d, (string) $private->id)['ok']);
        $this->assertTrue(Orders::hand($this->lead->fresh(), $d, (string) $t->id)['ok']);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $t->fresh()->update(['assignee_id' => $this->lead->id]);
    }

    public function test_الأدوارُ_الثلاثةُ_تعمل(): void
    {
        $this->booksOn();
        $ar = $this->account(1200, '1200', 'ذمم العملاء', 'asset_receivable');
        $rev = $this->account(4000, '4000', 'المبيعات', 'income');
        $this->entry('2026-10-01', [[$ar, '900', '0', ['due_day' => '2026-10-31', 'partner_odoo_id' => 7]], [$rev, '0', '900']]);
        $this->replies = [['act' => 'draft', 'text' => 'المجموع المفتوح 900 د.ك [#1].', 'followup' => null], ['act' => 'draft', 'text' => 'توقفت صيدليةُ الواحة منذ 59 يوماً [#2].', 'followup' => null]];
        $debts = $this->reviewed($this->hired(['name' => 'عمر', 'role' => 'receivables_follower', 'skills' => ['hub_books_debts']]));
        $this->assertNull($debts->caveat, (string) $debts->result);
        $sales = $this->reviewed($this->hired(['name' => 'فهد', 'role' => 'sales_follower', 'skills' => ['hub_sales_change', 'hub_customers_stopped']]));
        $this->assertNull($sales->caveat, (string) $sales->result);
        $this->assertSame(['hub_sales_change', 'hub_customers_stopped'], array_column((array) $sales->result_sources, 'tool'));
        $this->assertTrue(Drafts::readable($this->lead->fresh(), $sales));
    }
}
