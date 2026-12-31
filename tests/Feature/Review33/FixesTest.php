<?php

namespace Tests\Feature\Review33;

use App\Models\AiBudget;
use App\Models\AiOffice;
use App\Models\AiUsageEvent;
use App\Models\Flow;
use App\Models\User;
use App\Support\Ai\Governance\AiBudgets;
use App\Support\Ai\Governance\AiGovernance;
use App\Support\Ai\Governance\AiLedger;
use App\Support\Ai\Governance\BudgetSight;
use App\Support\Ai\Workforce\HoldBook;
use App\Support\Ai\Workforce\Orders;
use App\Support\Ai\Workforce\Plans;
use App\Support\Ai\Workforce\Runner;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Workforce\DigitalCase;

/** ما فوق ملفّ المراجع: كلُّ نطاقٍ للسقوف، والكلفةُ التي تصل بعد انتهاء الحجز، وإيقافُ شركةٍ لا غيرِها، وإجراءُ المسار المحفوظ */
class FixesTest extends DigitalCase
{
    public function test_كلُّ_نطاقٍ_له_جوابٌ_والمقيَّدُ_لا_يرى_ما_يجمع_الشركات(): void
    {
        $o = AiOffice::query()->forceCreate(['company_id' => $this->alpha->id, 'name' => 'مكتب', 'responsible_user_id' => $this->lead->id, 'state' => 'open']);
        $t = $this->given($this->hired());
        $wide = $this->person('في الشركتين', [$this->alpha->id, $this->beta->id]);
        $of = ['global' => null, 'company' => (string) $this->alpha->id, 'user' => (string) $this->lead->id, 'role' => 'x', 'purpose' => 'workforce', 'office' => (string) $o->id, 'order' => (string) $t->id, 'research' => 'nothing'];
        $this->assertSame([], array_diff(AiBudgets::SCOPES, array_keys($of)), 'نطاقٌ جديدٌ بلا حكم');
        $all = [];
        foreach ($of as $type => $id) $all[$type] = AiBudget::create(['key' => $type, 'label' => $type, 'scope_type' => $type, 'scope_id' => $id, 'period' => 'monthly', 'limit_micro' => 5]);
        $all['two'] = AiBudget::create(['key' => 'two', 'label' => 'x', 'scope_type' => 'user', 'scope_id' => (string) $wide->id, 'period' => 'monthly', 'limit_micro' => 5]);
        $all['boss'] = AiBudget::create(['key' => 'boss', 'label' => 'x', 'scope_type' => 'user', 'scope_id' => (string) $this->owner->id, 'period' => 'monthly', 'limit_micro' => 5]);
        $sees = function (User $u) use ($all): array {
            $seen = BudgetSight::among($u->fresh(), $all);
            $out = array_keys(array_filter($all, fn (AiBudget $b) => isset($seen[(string) $b->id])));
            foreach ($all as $k => $b) $this->assertSame(in_array($k, $out, true), BudgetSight::sees($u->fresh(), $b), $k);   // القائمةُ والبابُ جوابٌ واحد

            return $out;
        };
        $this->assertSame(['company', 'user', 'office', 'order'], $sees($this->boss));
        $this->assertSame([], $sees($this->person('بعيد', [$this->beta->id], self::RIGHTS, ['aiAdmin' => 1])));
        $this->assertSame(['global', 'company', 'user', 'role', 'purpose', 'office', 'order', 'two', 'boss'], $sees($this->owner));
    }

    public function test_مديرٌ_في_شركةٍ_لا_يضع_سقفاً_على_ما_يجمع_الشركات_ولا_على_غيرها(): void
    {
        $this->actingAs($this->boss->fresh())->identityConfirmed();
        $new = fn (string $type, ?string $id) => $this->post(route('ai.budgets.store'), ['key' => 'k-' . $type . substr(md5((string) $id), 0, 6), 'label' => 'س', 'scope_type' => $type, 'scope_id' => $id, 'period' => 'monthly', 'limit_amount' => '1']);
        foreach ([['global', null], ['role', 'x'], ['purpose', 'workforce'], ['company', (string) $this->beta->id], ['company', 'nothing']] as [$type, $id]) {
            $new($type, $id)->assertSessionHasErrors();
            session()->forget('errors');
        }
        $this->assertSame(0, AiBudget::query()->count());
        $new('company', (string) $this->alpha->id)->assertSessionHasNoErrors();
        $this->assertSame(1, AiBudget::query()->count());
    }

    /** نداءٌ مات عاملُه وانتهى حجزُه، وله سقفُ مهمّةٍ وسقفٌ عامّ @return array{0: AiUsageEvent, 1: \Closure(): array<string, list<int>>} */
    private function dead(): array
    {
        AiBudget::create(['key' => 'g', 'label' => 'g', 'scope_type' => 'global', 'period' => 'monthly', 'limit_micro' => 90_000_000, 'enforce' => true, 'enabled' => true]);
        Orders::place($this->lead, $this->hired(), ['title' => 'ماذا سينفد؟', 'cap' => '1']);
        $die = true;
        AiUsageEvent::updated(function () use (&$die) { if ($die) throw new \Error('مات العامل'); });
        try { Runner::tick(); $this->fail('لم يمت'); } catch (\Error) { $die = false; }
        $this->travel(5)->hours();
        $this->assertSame(1, AiLedger::expireStale());

        return [AiUsageEvent::query()->sole(), function (): array {
            $out = [];
            foreach (DB::table('ai_budget_periods as p')->leftJoin('ai_budgets as b', 'b.id', '=', 'p.budget_id')->orderBy('p.id')->get(['b.scope_type', 'p.reserved_micro', 'p.spent_micro', 'p.requests', 'p.unknown_cost_events']) as $p) {
                $out[$p->scope_type ?? 'purse'] = [(int) $p->reserved_micro, (int) $p->spent_micro, (int) $p->requests, (int) $p->unknown_cost_events];
            }
            ksort($out);

            return $out;
        }];
    }

    public function test_كلفةٌ_تصل_بعد_انتهاء_الحجز_تحلّ_محلَّ_التقدير_ولا_تُزاد_عليه(): void
    {
        [$e, $now] = $this->dead();
        $est = (int) $e->reserved_micro;
        $this->assertGreaterThan(0, $est);
        $this->assertSame(['global' => [0, 0, 0, 0], 'order' => [0, $est, 1, 1], 'purse' => [0, $est, 1, 1]], $now());

        $this->assertTrue(AiGovernance::billed($e, 777, 40));
        $this->assertSame(array_fill_keys(['global', 'order', 'purse'], [0, 777, 1, 0]), $now());
        $this->assertSame(0, AiLedger::expireStale());
        $this->assertSame(777, $now()['order'][1]);
    }

    public function test_جوابٌ_يصل_بعد_انتهاء_الحجز_يُحسب_مرّةً_وما_لم_يقع_يُرفع(): void
    {
        [$e, $now] = $this->dead();
        $holds = array_map(fn (array $h) => array_diff_key($h, ['kept' => 1]), AiLedger::holdsOf($e));   // ما في يد العامل نسخةٌ قديمة
        DB::beginTransaction();
        AiGovernance::settleOk($e, $holds, ['cost' => 0.0005], ['total' => 40], 10);
        $this->assertSame(array_fill_keys(['global', 'order', 'purse'], [0, 500, 1, 0]), $now());
        DB::rollBack();

        AiGovernance::abandon(AiUsageEvent::query()->findOrFail($e->id), $holds, 'x');
        $this->assertSame(array_fill_keys(['global', 'order', 'purse'], [0, 0, 0, 0]), $now());
    }

    public function test_إيقافُ_شركةٍ_يمنع_سؤالَها_ولا_يستهلكه_وغيرُها_لا_يمنع(): void
    {
        $this->hired();
        $p = Plans::propose($this->lead, (string) $this->alpha->id, 'الرفوف تكاد تفرغ')['plan'];
        $this->replies = [['playbook' => ['reorder']]];
        $h = HoldBook::place($this->owner, 'company', 'مراجعة', companyId: (string) $this->alpha->id);
        $this->assertTrue($h['ok'], (string) ($h['why'] ?? ''));
        $this->assertStringContainsString('موقوف', Plans::askModel($this->lead->fresh(), $p)['why']);
        $this->assertNull($p->fresh()->model_asked_at);
        $this->assertSame([], $this->sent);
        $this->assertNull(HoldBook::on((string) $this->beta->id));
        HoldBook::lift($this->owner, $h['hold'], 'انتهت');
        $this->assertTrue(Plans::askModel($this->lead->fresh(), $p->fresh())['ok']);
        $this->assertCount(1, $this->sent);
    }

    public function test_عملُ_المسار_المحفوظ_يُعرض_ويبقى_ويُحذف_إن_طُلب(): void
    {
        $d = $this->hired(['level' => 3, 'cadence' => 'weekly']);
        $act = ['type' => 'digital', 'by' => (string) $this->boss->id, 'deployment' => $d->id, 'text' => 'ما الذي سينفد؟'];
        $f = Flow::create(['name' => 'مسار', 'module' => 'clients', 'event' => 'created', 'enabled' => true, 'created_by' => (string) $this->boss->id, 'actions' => [$act]]);
        $form = ['name' => 'مسار', 'm' => 'clients', 'event' => 'created', 'a_notify' => 1, 'a_notify_to' => 'owners', 'a_notify_text' => 'خبر'];
        $this->actingAs($this->owner->fresh())->identityConfirmed();
        $digital = fn () => array_values(array_filter((array) $f->fresh()->actions, fn (array $a) => $a['type'] === 'digital'));
        DB::table('ai_deployment_versions')->where('id', $d->version_id)->update(['level' => 2]);

        $this->get(route('flows.edit', $f->id))->assertOk()->assertSee('مستواه لا يبدأ عملاً بنفسه')->assertSee('ما الذي سينفد؟')->assertSee('name="a_digital_drop"', false);
        $this->put(route('flows.update', $f->id), $form)->assertSessionHas('ok', fn (string $s) => str_contains($s, 'لا يعمل الآن'));
        $this->assertSame([$d->id, (string) $this->boss->id], [$digital()[0]['deployment'], $digital()[0]['by']]);
        // حدثٌ آخر: يبدؤه حقُّ من غيّره
        $this->put(route('flows.update', $f->id), ['event' => 'updated'] + $form);
        $this->assertSame((string) $this->owner->id, $digital()[0]['by']);
        $this->put(route('flows.update', $f->id), ['a_digital_drop' => 1] + $form);
        $this->assertSame([], $digital());

        // ومن رآه في النموذج ورفع إشارتَه حذفه
        DB::table('ai_deployment_versions')->where('id', $d->version_id)->update(['level' => 3]);
        $f->update(['actions' => [$act]]);
        $this->get(route('flows.edit', $f->id))->assertSee('name="a_digital_shown"', false)->assertDontSee('name="a_digital_drop"', false);
        $this->put(route('flows.update', $f->id), ['a_digital_shown' => 1] + $form);
        $this->assertSame([], $digital());
    }
}
