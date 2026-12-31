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

    // ── ما وجدته مراجعةُ الإصلاحات ──

    public function test_فاتورةٌ_بعد_جوابٍ_متأخرٍ_تُصحّح_المسجَّل_لا_التقدير(): void
    {
        [$e, $now] = $this->dead();
        $pricing = (array) \App\Models\AiModel::query()->findOrFail($e->model_id)->pricing;
        AiGovernance::settleOk($e, AiLedger::holdsOf($e), ['prompt' => 100, 'completion' => 10, 'tokens' => 110], $pricing, 10);
        $said = (int) $e->fresh()->cost_micro;
        $this->assertGreaterThan(0, $said);
        $this->assertNotSame((int) $e->reserved_micro, $said);
        $this->assertSame($said, $now()['order'][1]);
        // وعلى السقف كلفةُ غيره: لا تأكلها الفاتورة
        DB::table('ai_budget_periods')->increment('spent_micro', 5_000);
        $this->assertTrue(AiGovernance::billed($e->fresh(), 777, 110));
        $this->assertSame([5_777, 5_777, 5_777], array_column(array_values($now()), 1));
        $this->assertSame([1, 1, 1], array_column(array_values($now()), 2));
        $this->assertSame([0, 0, 0], array_column(array_values($now()), 3));
        $this->assertFalse(AiGovernance::billed($e->fresh(), 999, 110));
    }

    public function test_المحجوبُ_والمعدومُ_جوابٌ_واحدٌ_قبل_التأكيد_وبعده(): void
    {
        config(['app.debug' => false]);
        $b = AiBudget::create(['key' => 'g', 'label' => 'g', 'scope_type' => 'global', 'period' => 'monthly', 'limit_micro' => 9]);
        $far = $this->person('بعيد', [$this->beta->id], self::RIGHTS, ['aiAdmin' => 1]);
        $ask = function () use ($b): array {
            $out = [];
            foreach ([(string) $b->id, (string) \Illuminate\Support\Str::uuid()] as $id) {
                foreach ([['post', 'ai.budgets.toggle'], ['delete', 'ai.budgets.destroy']] as [$verb, $name]) {
                    $json = $this->{$verb . 'Json'}(route($name, $id));
                    $out[$id][] = [$this->{$verb}(route($name, $id))->status(), $json->status(), self::withoutOpaqueIds((string) $json->getContent())];
                }
            }

            return array_values($out);
        };
        $this->actingAs($far->fresh());
        [$hidden, $none] = $ask();
        $this->assertSame($none, $hidden);
        $this->identityConfirmed();
        [$hidden, $none] = $ask();
        $this->assertSame($none, $hidden);
        $this->assertSame(404, $hidden[0][0]);
        $this->assertTrue($b->fresh()->enabled);
    }

    public function test_سقفُ_مكتبٍ_أُغلق_يبقى_لمن_يراه_أن_يحذفه(): void
    {
        $o = AiOffice::query()->forceCreate(['company_id' => $this->alpha->id, 'name' => 'مكتب', 'responsible_user_id' => $this->lead->id, 'state' => 'closed']);
        $b = AiBudget::create(['key' => 'o', 'label' => 'o', 'scope_type' => 'office', 'scope_id' => $o->id, 'period' => 'monthly', 'limit_micro' => 9]);
        $this->assertTrue(BudgetSight::sees($this->owner->fresh(), $b));
        $this->assertTrue(BudgetSight::sees($this->boss->fresh(), $b));
        $this->assertFalse(BudgetSight::sees($this->person('بعيد', [$this->beta->id], self::RIGHTS, ['aiAdmin' => 1])->fresh(), $b));
    }

    public function test_الإعدادُ_السريع_لا_يضع_سقفاً_عامّاً_بيد_المقيَّد(): void
    {
        $this->actingAs($this->boss->fresh())->identityConfirmed();
        $this->get(route('ai.index'))->assertOk()->assertDontSee('name="usd" min="0"', false);
        $this->post('/admin/ai/quick-setup', ['usd' => 50])->assertSessionHasNoErrors();
        $this->assertSame(0, AiBudget::query()->count());
        $this->actingAs($this->owner->fresh())->identityConfirmed();
        $this->post('/admin/ai/quick-setup', ['usd' => 50])->assertSessionHasNoErrors();
        $this->assertGreaterThan(0, AiBudget::query()->where('scope_type', 'global')->count());
    }

    /** البابُ نفسُه لا الفحصُ الذي قبله: الإيقافُ يُكتب بعد أن حُجز السؤال */
    public function test_إيقافٌ_بعد_حجز_السؤال_يمنعه_عند_باب_النداء_ولا_يستهلكه(): void
    {
        $this->hired();
        $p = Plans::propose($this->lead, (string) $this->alpha->id, 'الرفوف تكاد تفرغ')['plan'];
        $this->replies = [['playbook' => ['reorder']]];
        $on = true;
        \App\Models\AuditEntry::created(function ($a) use (&$on, $p) {
            if (! $on || (string) $a->record_id !== (string) $p->id) return;
            $on = false;
            $this->assertNotNull($p->fresh()->model_asked_at);
            $this->assertTrue(HoldBook::place($this->owner, 'everything', 'توقفوا')['ok']);
        });
        $this->assertFalse(Plans::askModel($this->lead->fresh(), $p)['ok']);
        $this->assertFalse($on, 'لم يُكتب الإيقاف في وسطه');
        $this->assertSame([], $this->sent);
        $this->assertNull($p->fresh()->model_asked_at);
    }

    public function test_سؤالٌ_لم_يُفتح_له_اتصالٌ_لا_يُستهلك(): void
    {
        $this->hired();
        $p = Plans::propose($this->lead, (string) $this->alpha->id, 'الرفوف تكاد تفرغ')['plan'];
        \Illuminate\Support\Facades\Http::swap(new \Illuminate\Http\Client\Factory);
        \Illuminate\Support\Facades\Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('cURL error 7: Failed to connect to gateway'));
        $this->assertFalse(Plans::askModel($this->lead->fresh(), $p)['ok']);
        $this->assertSame('released', AiUsageEvent::query()->sole()->status);
        $this->assertNull($p->fresh()->model_asked_at);
    }

    public function test_إضافةُ_موظفٍ_آخرَ_لا_تحذف_عملَ_من_لا_يُختار(): void
    {
        $old = $this->hired(['level' => 3, 'cadence' => 'weekly']);
        $new = $this->hired(['level' => 3, 'cadence' => 'weekly', 'name' => 'ليلى']);
        $f = Flow::create(['name' => 'مسار', 'module' => 'clients', 'event' => 'created', 'enabled' => true, 'created_by' => (string) $this->boss->id,
            'actions' => [['type' => 'digital', 'by' => (string) $this->boss->id, 'deployment' => $old->id, 'text' => 'القديم']]]);
        DB::table('ai_deployment_versions')->where('id', $old->version_id)->update(['level' => 2]);
        $this->actingAs($this->owner->fresh())->identityConfirmed();
        $form = ['name' => 'مسار', 'm' => 'clients', 'event' => 'created', 'a_digital_shown' => 1];
        $texts = fn () => array_column((array) $f->fresh()->actions, 'text');

        $this->put(route('flows.update', $f->id), ['a_digital' => 1, 'a_digital_who' => $new->id, 'a_digital_text' => 'الجديد'] + $form)->assertSessionHas('ok', fn (string $s) => str_contains($s, 'لا يعمل الآن'));
        $this->assertSame(['الجديد', 'القديم'], $texts());
        // وإن عاد القديمُ يُختار فلأحدهما خانةٌ والآخرُ يُعرض، ولا يُحذف بحفظ الأول
        DB::table('ai_deployment_versions')->where('id', $old->version_id)->update(['level' => 3]);
        session()->forget('ok');
        $this->get(route('flows.edit', $f->id))->assertSee('value="الجديد"', false)->assertSee('القديم')->assertDontSee('لا يعمل الآن');
        $this->put(route('flows.update', $f->id), ['a_digital' => 1, 'a_digital_who' => $new->id, 'a_digital_text' => 'الجديد'] + $form);
        $this->assertSame(['الجديد', 'القديم'], $texts());
        $this->put(route('flows.update', $f->id), $form);
        $this->assertSame(['القديم'], $texts());
    }

    /** بابا المعرفة في `Exceptions::SILENT`: فحجبُ عنوان المقال ونصِّه يُثبت هنا */
    public function test_من_حُجب_عنه_عنوانُ_المقال_أو_نصُّه_لا_يرى_منه_شيئاً(): void
    {
        $co = (string) $this->alpha->id;
        $this->hired();
        $a = \App\Models\KbArticle::query()->forceCreate(['title' => 'سياسة زبرجد', 'body' => 'نطلب حين يبقى أسبوعان.', 'cat' => 'سياسة', 'company_id' => $co, 'status' => 'منشور', 'archived' => false, 'created_by' => $this->owner->id]);
        $this->assertTrue(\App\Support\Ai\Workforce\OfficeKnowledge::approve($this->owner->fresh(), $co, null, (string) $a->id, \App\Support\Ai\Workforce\OfficeKnowledge::digest($a), '2027-06-30')['ok']);
        $rights = self::RIGHTS + ['kb' => ['v' => 1, 'a' => 1, 'e' => 1]];
        $this->setRole($this->boss, ['matrix' => $rights]);
        $page = fn (): string => (string) $this->actingAs($this->boss->fresh())->get(route('ai.workforce.knowledge', ['company' => $co]))->assertOk()->getContent();
        $this->assertStringContainsString('زبرجد', $page());
        foreach (['title', 'body'] as $f) {
            $this->setRole($this->boss, ['matrix' => $rights, 'field_rules' => ['kb' => [$f => 'hide']]]);
            $this->assertStringNotContainsString('زبرجد', $page(), $f);
            $this->assertSame([], \App\Support\Ai\Workforce\OfficeKnowledge::of($this->boss->fresh(), $co), $f);
        }
    }

    /** «المفتاح مستعمل» لا تُقال إلا عن سقفٍ يراه: والمستعملُ في سقفٍ محجوبٍ كأيِّ مفتاحٍ لم يُستعمل */
    public function test_مفتاحٌ_مستعملٌ_في_سقفٍ_محجوبٍ_لا_يُعرف_من_الردّ(): void
    {
        $budget = fn (array $x) => AiBudget::create($x + ['label' => 'x', 'period' => 'monthly', 'limit_micro' => 5]);
        $budget(['key' => 'alpha-secret', 'scope_type' => 'company', 'scope_id' => (string) $this->alpha->id]);
        $budget(['key' => 'all-secret', 'scope_type' => 'global']);
        $far = $this->person('بعيد', [$this->beta->id], self::RIGHTS, ['aiAdmin' => 1]);
        $this->actingAs($far->fresh())->identityConfirmed();
        $say = function (string $key, string $company): array {
            session()->forget(['errors', 'ok']);
            $r = $this->post(route('ai.budgets.store'), ['key' => $key, 'label' => 'س', 'scope_type' => 'company', 'scope_id' => $company, 'period' => 'monthly', 'limit_amount' => '1']);

            return [$r->status(), session('errors')?->getMessages(), session('ok')];
        };
        [$a, $b] = [(string) $this->alpha->id, (string) $this->beta->id];
        // على شركةٍ لا يراها: المستعملُ والجديدُ جوابٌ واحد
        $this->assertSame($say('fresh-1', $a), $say('alpha-secret', $a));
        // وعلى شركته: كلُّها تُحفظ
        $ok = $say('fresh-2', $b);
        $this->assertNull($ok[1]);
        $this->assertSame([$ok, $ok], [$say('alpha-secret', $b), $say('all-secret', $b)]);
        $this->assertSame(3, AiBudget::query()->where('scope_id', $b)->count());
        // ومرّتين على النطاق نفسِه: يُردّ، ولو حُذف الأوّل
        $this->assertArrayHasKey('key', $say('fresh-2', $b)[1]);
        AiBudget::query()->where('scope_id', $b)->where('key', 'fresh-2')->sole()->delete();
        $this->assertArrayHasKey('key', $say('fresh-2', $b)[1]);
        $this->assertSame('alpha-secret', AiBudget::query()->where('scope_id', $a)->sole()->key);
    }

    public function test_قبل_هجرة_المفتاح_يُردّ_المكرّرُ_ولا_تسقط_الشاشة(): void
    {
        $m = require database_path('migrations/2027_01_12_000112_budget_key_within_its_scope.php');
        $m->down();
        AiBudget::create(['key' => 'k', 'label' => 'x', 'scope_type' => 'global', 'period' => 'monthly', 'limit_micro' => 5]);
        $this->actingAs($this->owner->fresh())->identityConfirmed();
        $send = fn () => $this->post(route('ai.budgets.store'), ['key' => 'k', 'label' => 'س', 'scope_type' => 'company', 'scope_id' => (string) $this->alpha->id, 'period' => 'monthly', 'limit_amount' => '1']);
        $send()->assertSessionHasErrors('key');
        $m->up();
        session()->forget('errors');
        $send()->assertSessionHasNoErrors();
        // والتراجعُ مع مفتاحٍ في نطاقين لا يسقط ولا يحذف
        $m->down();
        $this->assertSame(2, AiBudget::query()->where('key', 'k')->count());
    }

    public function test_السقفُ_العامّ_لا_يُكتب_مفتاحُه_مرّتين_ولو_تجاوز_الفحص(): void
    {
        $new = fn () => AiBudget::create(['key' => 'k', 'label' => 'x', 'scope_type' => 'global', 'scope_id' => null, 'period' => 'monthly', 'limit_micro' => 5]);
        $b = $new();
        $twice = false;
        try { DB::transaction($new); } catch (\Illuminate\Database\UniqueConstraintViolationException) { $twice = true; }
        $this->assertTrue($twice);
        // والقديمُ الفارغُ يُملأ، والمكرّرُ منه يبقى ولا يُحذف
        $row = (array) DB::table('ai_budgets')->where('id', $b->id)->first();
        DB::table('ai_budgets')->where('id', $b->id)->update(['scope_id' => null]);
        DB::table('ai_budgets')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'scope_id' => null] + $row);
        $m = require database_path('migrations/2027_01_12_000113_general_budgets_say_their_scope.php');
        $m->up();
        $m->up();
        $this->assertSame(2, AiBudget::query()->where('key', 'k')->count());
        $this->assertSame(1, AiBudget::query()->where('key', 'k')->where('scope_id', 'all')->count());
        $this->actingAs($this->owner->fresh())->get(route('ai.budgets.index'))->assertOk();
    }
}
