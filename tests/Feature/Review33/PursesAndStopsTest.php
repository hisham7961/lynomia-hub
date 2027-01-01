<?php

namespace Tests\Feature\Review33;

use App\Models\{AiBudget, AiOffice, AiPlan, AiRun, AiUsageEvent, Client, Flow, Task};
use App\Support\Ai\Governance\AiLedger;
use App\Support\Ai\Workforce\{Heard, HoldBook, Orders, Plans, Runner};
use App\Support\Platform\{BusinessDate, FlowRunner};
use Tests\Feature\Workforce\DigitalCase;

/** مراجعة ثانية للدفعة: السقوفُ والإيقافُ وما لا يُعرف */
class PursesAndStopsTest extends DigitalCase
{
    /** مديرُ ذكاءٍ في شركةٍ أخرى: لا يقرأ سقفَ مكتبٍ لا يراه، ولا يعطّله ولا يحذفه */
    public function test_سقفُ_مكتب_شركةٍ_أخرى_لا_يُقرأ_ولا_يُعطَّل_ولا_يُحذف(): void
    {
        $o = AiOffice::query()->forceCreate(['company_id' => $this->alpha->id, 'name' => 'مكتب ألفا', 'responsible_user_id' => $this->lead->id, 'state' => 'open']);
        $b = fn (string $k) => AiBudget::create(['key' => $k, 'label' => 'سقف نخلة ألفا', 'scope_type' => 'office', 'scope_id' => $o->id, 'period' => 'monthly', 'limit_micro' => 2_000, 'enforce' => true, 'enabled' => true]);
        [$one, $two] = [$b('o1'), $b('o2')];
        $far = $this->person('مدير ذكاء في شركة أخرى', [$this->beta->id], self::RIGHTS, ['aiAdmin' => 1, 'finAnalytics' => 1]);
        $this->setRole($far, ['flags' => ['aiAdmin' => 1, 'monitor' => 1, 'monFinAnalytics' => 1, 'finAnalytics' => 1]]);
        $this->actingAs($far->fresh())->identityConfirmed();
        $this->post(route('ai.budgets.toggle', $one->id));
        $this->delete(route('ai.budgets.destroy', $two->id));
        $page = $this->get(route('ai.budgets.index'));
        $this->assertSame([true, true, false], [(bool) $one->fresh()->enabled, AiBudget::query()->whereKey($two->id)->exists(), str_contains((string) $page->getContent(), 'سقف نخلة ألفا')],
            'الحالة: ' . $page->status());
    }

    /** مفتاحُ سقف المهمّة من معرّفها: «مستعمَل» تقول إنها بيد موظفٍ رقميّ */
    public function test_مفتاحُ_السقف_لا_يقول_إن_المهمة_موجودة(): void
    {
        $t = Orders::place($this->lead, $this->hired(), ['title' => 'سر', 'cap' => '0.5'])['task'];
        $key = AiBudget::query()->where('scope_type', 'order')->sole()->key;
        $far = $this->person('مدير ذكاء في شركة أخرى', [$this->beta->id], self::RIGHTS, ['aiAdmin' => 1]);
        $this->actingAs($far)->identityConfirmed();
        $said = [];
        foreach ([$t->id, (string) \Illuminate\Support\Str::uuid()] as $id) {
            $this->post(route('ai.budgets.store'), ['key' => str_replace($t->id, $id, $key), 'label' => 'س', 'scope_type' => 'order', 'scope_id' => $id, 'period' => 'total', 'limit_amount' => '1']);
            $said[] = array_keys(session('errors')->getMessages());
            session()->forget('errors');
        }
        $this->assertSame($said[1], $said[0]);
    }

    /** نداءٌ دُفع ومات عاملُه: كلفتُه مجهولةٌ تُحسب بتقديرها على سقف المهمّة، كما تُحسب على الجولة والشهر */
    public function test_نداءٌ_مجهولُ_الكلفة_يبقى_محسوباً_على_سقف_المهمة(): void
    {
        $this->unknownThenAgain(true);
    }

    private function unknownThenAgain(bool $expire): void
    {
        $t = Orders::place($this->lead, $this->hired(), ['title' => 'ماذا سينفد؟', 'cap' => '1'])['task'];
        $die = true;
        AiUsageEvent::updated(function () use (&$die) { if ($die) throw new \Error('مات العامل'); });
        try { Runner::tick(); $this->fail('لم يمت'); } catch (\Error $e) { $this->assertSame('مات العامل', $e->getMessage()); }
        $die = false;
        $held = (int) AiUsageEvent::query()->sole()->reserved_micro;
        $this->assertGreaterThan(0, $held);
        // سقفٌ يسع نداءً واحداً ولا يسع اثنين
        AiBudget::query()->where('scope_type', 'order')->update(['limit_micro' => (int) ($held * 1.5)]);
        $this->travel(30)->minutes();
        if ($expire) { AiUsageEvent::query()->update(['started_at' => now()->subHours(5), 'created_at' => now()->subHours(5)]); $this->assertSame(1, AiLedger::expireStale()); }
        else AiUsageEvent::query()->update(['started_at' => now()]);
        Runner::tick(); Runner::tick();
        $r = $this->run1($t);
        $this->assertSame('blocked', $r->state);
        $this->assertTrue(Orders::again($this->lead->fresh(), $r)['ok']);
        Runner::tick();
        $this->assertCount(1, $this->sent, 'دُفع نداءٌ ثانٍ فوق سقف المهمّة، والأوّلُ مجهولُ الكلفة');
    }

    /** الضابط: الحجزُ نفسُه ما دام قائماً يمنع الثاني */
    public function test_ضابط_حجزٌ_قائمٌ_يمنع_النداءَ_الثاني(): void
    {
        $this->unknownThenAgain(false);
    }

    /** أُوقف كلُّ شيء: لا نداءَ مدفوعاً بغرض القوّة الرقمية، ومنه سؤالُ النموذج عن الكتيّب */
    public function test_الإيقافُ_العامّ_يمنع_سؤالَ_النموذج_عن_الخطة(): void
    {
        $this->hired();
        $p = Plans::propose($this->lead, (string) $this->alpha->id, 'الرفوف تكاد تفرغ')['plan'];
        $this->assertTrue(HoldBook::place($this->owner, 'everything', 'توقفوا')['ok']);
        $this->replies = [['playbook' => ['reorder']]];
        Plans::askModel($this->lead->fresh(), $p);
        $this->assertSame([], $this->sent);
    }

    public function test_كلفةٌ_كلُّها_مجهولة_لا_تُعرض_صفراً_في_الملخّص(): void
    {
        $t = $this->given($this->hired());
        Runner::tick();
        AiUsageEvent::query()->update(['cost_micro' => null, 'cost_source' => 'unknown']);
        $html = (string) $this->actingAs($this->owner)->get(route('ai.workforce'))->assertOk()->getContent();
        $this->assertSame(1, preg_match('/الكلفة هذا الشهر:[^<]*/u', $html, $m), 'لا ملخّص');
        $this->assertMatchesRegularExpression('/غير معلوم/u', $m[0]);
    }

    // ── العمل من حدث ──

    private function starter(): \App\Models\AiDeployment
    {
        $d = $this->hired(['level' => 3, 'cadence' => 'weekly']);
        AiRun::create(['task_id' => 'x', 'deployment_id' => $d->id, 'company_id' => $d->company_id, 'number' => 1, 'came_from' => 'self', 'period_key' => 'weekly:' . BusinessDate::now()->startOfWeek(\Carbon\CarbonInterface::SUNDAY)->toDateString(), 'state' => 'accepted']);

        return $d;
    }

    /** خُفّض مستواه مؤقّتاً فغاب من الشاشة: تصحيحُ اسم المسار لا يحذف إجراءه ساكتاً */
    public function test_تعديلُ_اسم_المسار_لا_يحذف_عملَ_الموظف_الرقميّ_ساكتاً(): void
    {
        $d = $this->starter();
        $f = Flow::create(['name' => 'مسار', 'module' => 'clients', 'event' => 'created', 'enabled' => true, 'created_by' => (string) $this->owner->id,
            'actions' => [['type' => 'notify', 'to' => 'owners', 'text' => 'خبر'], ['type' => 'digital', 'by' => (string) $this->owner->id, 'deployment' => $d->id, 'text' => 'ما الذي سينفد؟']]]);
        \Illuminate\Support\Facades\DB::table('ai_deployment_versions')->where('id', $d->version_id)->update(['level' => 2]);
        $this->actingAs($this->owner->fresh())->identityConfirmed();
        $this->assertStringNotContainsString('name="a_digital"', (string) $this->get(route('flows.edit', $f->id))->assertOk()->getContent());   // لا خانةَ له، فلا يُرسَل
        $this->put(route('flows.update', $f->id), ['name' => 'مسار مصحح', 'm' => 'clients', 'event' => 'created', 'a_notify' => 1, 'a_notify_to' => 'owners', 'a_notify_text' => 'خبر'])->assertRedirect();
        $this->assertSame('مسار مصحح', $f->fresh()->name);
        $said = (string) session('ok') . session('warn') . session('err');
        $this->assertTrue(str_contains($said, 'رقمي') || in_array('digital', array_column((array) $f->fresh()->actions, 'type'), true), 'حُذف الإجراء ولم يُقل: ' . $said);
    }

    public function test_ما_أُوقف_بعد_أن_دخل_الطابور_لا_يُنادى(): void
    {
        $d = $this->starter();
        Flow::create(['name' => 'مسار', 'module' => 'clients', 'event' => 'created', 'enabled' => true, 'created_by' => (string) $this->boss->id, 'actions' => [['type' => 'digital', 'by' => (string) $this->boss->id, 'deployment' => $d->id, 'text' => 'ما الذي سينفد؟']]]);
        FlowRunner::fire('created', 'clients', Client::create(['name' => 'أ', 'company_id' => (string) $this->alpha->id]));
        $this->travel(6)->minutes();
        $this->assertSame(1, Heard::goOver());
        $this->assertSame(0, Heard::goOver());
        HoldBook::place($this->owner, 'everything', 'توقفوا');
        Runner::tick(); Runner::tick();
        $this->assertSame([], $this->sent);
    }

    /** وثيقةٌ سرّيةٌ مهنياً لا يعرف بها المسؤول: لا يبدأ بها عملٌ يحمل رقمَها */
    public function test_وثيقةٌ_سريةٌ_مهنياً_لا_تبلغ_من_لا_يعرف_بها(): void
    {
        $d = $this->starter();
        $this->setRole($this->lead, ['matrix' => self::RIGHTS + ['files' => ['v' => 1]]]);
        Flow::create(['name' => 'مسار', 'module' => 'files', 'event' => 'created', 'enabled' => true, 'created_by' => (string) $this->boss->id, 'actions' => [['type' => 'digital', 'by' => (string) $this->boss->id, 'deployment' => $d->id, 'text' => 'ما الذي سينفد؟']]]);
        $doc = \App\Models\Document::create(['name' => 'رأي قانوني', 'company_id' => (string) $this->alpha->id]);
        FlowRunner::fire('created', 'files', $doc);
        \Illuminate\Support\Facades\DB::table('documents')->where('id', $doc->id)->update(['privileged_at' => now()]);
        $this->travel(6)->minutes();
        $this->assertSame(0, Heard::goOver());
        \Illuminate\Support\Facades\DB::table('documents')->where('id', $doc->id)->update(['privileged_at' => null]);
        $this->travel(11)->minutes();
        $this->assertSame(1, Heard::goOver());   // والمسارُ نفسُه يعمل لغير السريّ
    }
}
