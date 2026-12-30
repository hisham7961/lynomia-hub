<?php

namespace Tests\Feature\Strategy;

use App\Models\Idea;
use App\Models\Project;
use App\Models\Strategy\OpportunityLink;
use App\Models\Strategy\Plan;
use App\Support\Insights\Decisions\Evidence;
use App\Support\Insights\Strategy\ChanceDesk;
use App\Support\Insights\Strategy\PlanDesk;
use App\Support\Insights\Strategy\PlanDifference;
use App\Support\Insights\Strategy\PlanPage;
use App\Support\Insights\Strategy\PlanPrint;
use App\Support\Insights\Strategy\PlanReviewing;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** ما أُصلح بعد المراجعة ولم تغطّه اختباراتُها: الرجوعُ عن الخطأ، وما يُقال عمّا تغيّر، والحجبُ في الجديد */
class PlanFixesTest extends TestCase
{
    use StrategyFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootStrategy();
    }

    private function goalOf(Plan $p, $u = null): array
    {
        return self::line(PlanPage::now($u ?? $this->writer, $p)['lines'], 'goal');
    }

    private function hide($u, string $module, string ...$fields): void
    {
        $u->role->update(['field_rules' => [$module => array_fill_keys($fields, 'hide')]]);
        $u->unsetRelation('role');
    }

    private function refuses(callable $do): void
    {
        try {
            $do();
        } catch (ValidationException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('مرّ ما كان يجب أن يُرفض');
    }

    /** فكرةٌ بورقةٍ ودليلٍ تصلح للترقية */
    private function chance(array $x = []): Idea
    {
        $i = Idea::create($x + ['title' => 'توصيل مبرد', 'impact' => 5, 'confidence' => 5, 'ease' => 5, 'status' => 'معتمدة']);
        ChanceDesk::write($this->writer, (string) $i->id, (string) $this->co->id, ['gain_low' => '10', 'cost_high' => '5', 'currency' => 'KWD', 'figures_from' => 'x', 'serves' => 'none', 'risk' => 'x', 'risk_likelihood' => 'low', 'risk_effect' => 'low', 'known' => 'x']);
        Evidence::attach($this->writer, 'ideas', $i, ['role' => 'supports', 'kind' => 'statement', 'statement' => 'x'], (string) $this->co->id);

        return $i;
    }

    public function test_البصمةُ_لا_يغيّرها_إلا_ما_كُتب(): void
    {
        $p = $this->drafted();
        PlanDesk::submit($this->writer, $p);
        $a = PlanPrint::of(PlanDesk::latest($p));
        $this->assertSame($a, PlanPrint::of(PlanDesk::latest($p)));
        PlanDesk::withdraw($this->writer, $p);
        PlanDesk::submit($this->writer, $p);
        $this->assertSame($a, PlanPrint::of(PlanDesk::latest($p)), 'استردادٌ وإرسالٌ بلا تغيير');
        // هدفُ نتيجةٍ خُفّض في السجل بين الإرسالين يغيّر ما يُعتمد
        PlanDesk::withdraw($this->writer, $p);
        $this->kr->update(['target_value' => 50]);
        PlanDesk::submit($this->writer, $p);
        $this->assertNotSame($a, PlanPrint::of(PlanDesk::latest($p)));
        $this->refuses(fn () => PlanDesk::decide($this->approver, $p, true, null, $a));
        $this->assertSame('waiting', PlanDesk::latest($p)->state);
    }

    public function test_المسودةُ_تُلغى_بسببٍ_والنسخةُ_النافذة_باقية(): void
    {
        $p = $this->approved();
        PlanDesk::next($this->writer, $p);
        $post = route('strategy.act', $p->id);
        $other = $this->reader([$this->co->id], ['okrs' => ['v' => 1, 'e' => 1]]);
        $this->actingAs($other)->post($post, ['do' => 'cancel', 'why' => 'x'])->assertForbidden();
        $this->actingAs($this->reader([$this->company('شركة باء')->id], ['okrs' => ['v' => 1, 'e' => 1]]))->post($post, ['do' => 'cancel', 'why' => 'x'])->assertNotFound();
        $this->actingAs($this->writer)->post($post, ['do' => 'cancel'])->assertSessionHasErrors('why');
        $this->post($post, ['do' => 'cancel', 'why' => 'فُتحت خطأً'])->assertSessionHasNoErrors();
        $this->assertSame(['in_force', 'in_force', 1], [$p->fresh()->state, PlanDesk::latest($p)->state, PlanDesk::latest($p)->version]);
        $this->get(route('strategy.show', $p->id))->assertOk()->assertSee('فُتحت خطأً')->assertSee('غيّر الخطة');
        $this->get(route('strategy.difference', [$p->id, 'to' => 2]))->assertNotFound();
        $this->assertSame(1, DB::table('audits')->where('name', 'LIKE', 'إلغاء مسودة النسخة 2%')->orWhere('reason', 'فُتحت خطأً')->count());
        PlanDesk::next($this->writer, $p);
        $this->assertSame([3, 1], [PlanDesk::latest($p)->version, PlanDesk::latest($p)->base_version]);

        // وخطةٌ لم تُعتمد قط تنتهي بإلغائها، والنافذةُ لا تُلغى
        $fresh = PlanDesk::start($this->writer, (string) $this->co->id, 'أخرى', '2027-01-01', '2027-12-31');
        PlanDesk::cancel($this->writer, $fresh, 'مكررة');
        $this->assertSame('ended', $fresh->fresh()->state);
        $this->actingAs($this->writer)->get(route('strategy.show', $fresh->id))->assertOk()->assertSee('مكررة');
        PlanDesk::cancel($this->writer, $p, 'x');
        $this->refuses(fn () => PlanDesk::cancel($this->writer, $p, 'x'));
    }

    public function test_ربطٌ_خاطئ_يُفكّ_بأثره_والفكرةُ_تعود_كما_كانت(): void
    {
        $p = $this->drafted();
        $i = $this->chance();
        ChanceDesk::toInitiative($this->writer, (string) $i->id, (string) $p->id);
        $key = (string) OpportunityLink::query()->sole()->target_id;
        $x = $this->project('المخزن');
        PlanDesk::link($this->writer, $p, $key, (string) $x->id);
        $this->assertSame([(string) $x->id, 'قيد التنفيذ'], [(string) $i->fresh()->project_id, $i->fresh()->status]);

        // من لا يقرأ المشاريع لا يفكّ ولا يُقال له إن ثَمّ مشروعاً
        $blind = $this->reader([$this->co->id], ['okrs' => ['v' => 1, 'e' => 1]]);
        $this->actingAs($blind)->get(route('strategy.show', $p->id))->assertOk()->assertDontSee('فُكّ الربط');
        $this->post(route('strategy.act', $p->id), ['do' => 'unlink', 'key' => $key, 'note' => 'x'])->assertSessionHasErrors('plan');

        $this->actingAs($this->writer)->get(route('strategy.show', $p->id))->assertOk()->assertSee('فُكّ الربط');
        $this->post(route('strategy.act', $p->id), ['do' => 'unlink', 'key' => $key, 'note' => 'مشروعٌ آخر'])->assertSessionHasNoErrors();
        $this->assertSame([null, 'معتمدة'], [$i->fresh()->project_id, $i->fresh()->status]);
        $this->assertSame('قيد التنفيذ', $x->fresh()->status);
        $log = DB::table('audits')->where('reason', 'مشروعٌ آخر')->orderBy('id')->get();
        $this->assertCount(1, $log);
        $this->assertStringContainsString((string) $x->id, (string) $log[0]->before);
        PlanDesk::link($this->writer, $p, $key, (string) $this->project('الصحيح')->id);
        $this->assertSame('الصحيح', Project::find($i->fresh()->project_id)->name);
    }

    public function test_فرصةٌ_في_مسودةٍ_أُلغيت_تعود_ودرجتُها_محفوظة(): void
    {
        $p = $this->drafted();
        $i = $this->chance();
        $was = ChanceDesk::scores($this->owner, Idea::whereKey($i->id)->get())[$i->id]['score'];
        ChanceDesk::toInitiative($this->writer, (string) $i->id, (string) $p->id);
        $i->update(['impact' => 1, 'ease' => 1]);
        $now = ChanceDesk::scores($this->owner, Idea::whereKey($i->id)->get())[$i->id]['score'];
        $this->assertNotSame($was, $now);
        $said = "ودرجتُها {$was} من 100";
        $this->actingAs($this->writer)->get(route('m.show', ['ideas', $i->id]))->assertOk()->assertSee($said);
        $u = $this->reader([$this->co->id], ['okrs' => ['v' => 1], 'ideas' => ['v' => 1]]);
        $this->actingAs($u)->get(route('m.show', ['ideas', $i->id]))->assertOk()->assertSee($said);
        $this->hide($u, 'ideas', 'impact');
        $this->actingAs($u)->get(route('m.show', ['ideas', $i->id]))->assertOk()->assertDontSee($said);
        $them = $this->company('شركة باء');
        $this->on($them);
        $this->actingAs($this->reader([$them->id], ['okrs' => ['v' => 1], 'ideas' => ['v' => 1]]))->get(route('m.show', ['ideas', $i->id]))->assertOk()->assertDontSee($said);

        PlanDesk::cancel($this->writer, $p, 'x');
        $this->assertSame(0, OpportunityLink::query()->count());
    }

    public function test_ما_تغيّر_بعد_الاعتماد_يُقال_ولا_يغيّر_الحكم(): void
    {
        $two = $this->kr($this->goal, 'رضا العملاء', '0', '100', '60', ['weight' => 3]);
        $p = $this->approved();
        $was = $this->goalOf($p);
        $this->assertSame([50, []], [$was['pct'], $was['notes']]);
        $two->update(['weight' => 1]);
        $this->kr->update(['start_value' => -100]);
        $this->goal->update(['due' => '2028-12-31']);
        $g = $this->goalOf($p);
        $this->assertSame([$was['pct'], $was['expected'], $was['state']], [$g['pct'], $g['expected'], $g['state']]);
        $said = implode(' ', $g['notes']);
        foreach (['وزن', 'بداية', '2028-12-31'] as $x) $this->assertStringContainsString($x, $said);
        // ومن حُجب عنه الموعدُ لا يقرؤه في الملاحظة
        $u = $this->reader([$this->co->id], ['okrs' => ['v' => 1], 'krs' => ['v' => 1]]);
        $this->hide($u, 'okrs', 'due');
        $this->assertStringNotContainsString('2028', json_encode($this->goalOf($p, $u)));
    }

    public function test_ما_أُلغي_يبقى_في_العدّ_وبلا_تغطيةٍ_كاملة_لا_تحقق(): void
    {
        $this->kr->update(['current_value' => 100, 'weight' => 9]);
        $gone = $this->kr($this->goal, 'رضا العملاء', '0', '100', null, ['weight' => 1]);
        $p = $this->approved();
        $g = $this->goalOf($p);
        $this->assertSame([100, 'on_track', 'قيس 1 من 2 من نتائجه'], [$g['pct'], $g['state'], $g['why']]);
        $gone->forceDelete();
        $g = $this->goalOf($p);
        $this->assertSame([2, 'on_track'], [count($g['parts']), $g['state']]);
        $u = $this->reader([$this->co->id], ['okrs' => ['v' => 1]]);
        $this->assertSame([], $this->goalOf($p, $u)['parts'], 'المحذوفةُ لا تظهر لمن لا يقرأ النتائج');
    }

    public function test_هدفٌ_حُذف_من_السجل_لا_يُرسل(): void
    {
        $p = $this->drafted();
        $this->goal->delete();
        $this->assertSame(['في الخطة هدفٌ حُذف من سجل الأهداف. أخرجه منها.'], PlanDesk::lacks(PlanDesk::latest($p)));
    }

    public function test_حقولُ_النتيجة_المحجوبة_لا_تظهر_في_السطر_ولا_الفرق_ولا_النسخة(): void
    {
        $this->kr->update(['start_value' => 1717171, 'target_value' => 9393939, 'current_value' => 1717171, 'weight' => 4]);
        $p = $this->approved();
        PlanDesk::next($this->writer, $p);
        $u = $this->reader([$this->co->id], ['okrs' => ['v' => 1], 'krs' => ['v' => 1]]);
        $this->hide($u, 'krs', 'startValue', 'currentValue', 'weight');
        $this->actingAs($u);
        foreach ([['strategy.show', $p->id], ['strategy.show', [$p->id, 'version' => 1]], ['strategy.difference', [$p->id, 'to' => 2]]] as [$r, $x]) {
            $html = (string) $this->get(route($r, $x))->assertOk()->getContent();
            $this->assertMaskedValueAbsent('1717171', $html);
            $this->assertMaskedValueAbsent('1,717,171', $html);
            $this->assertStringNotContainsString('وزنها', $html);
        }
        $this->assertStringContainsString('9393939', $html = (string) $this->get(route('strategy.show', [$p->id, 'version' => 1]))->getContent());
        $this->hide($u, 'krs', 'targetValue');
        $this->assertMaskedValueAbsent('9393939', (string) $this->actingAs($u)->get(route('strategy.show', [$p->id, 'version' => 1]))->assertOk()->getContent());
        // والميزانيةُ لا تظهر في النسخة لمن لا يرى ميزانيات المشاريع
        $this->assertMaskedValueAbsent('654,321.5', $html);
        $this->actingAs($this->reader([$this->company('شركة باء')->id], ['okrs' => ['v' => 1]]))->get(route('strategy.show', [$p->id, 'version' => 1]))->assertNotFound();
    }

    public function test_مراجعةٌ_قديمة_تُقرأ_بحقّ_اليوم_ولو_حُذف_ما_فيها(): void
    {
        $p = $this->approved();
        PlanDesk::link($this->writer, $p, $this->initiativeKey($p), (string) $this->project('المخزن')->id);
        $r = PlanReviewing::take($this->writer, $p, [$this->goalOf($p)['key'] => 'تأخر الترخيص'], null, null)->fresh();
        Project::sole()->delete();
        $u = $this->reader([$this->co->id], ['okrs' => ['v' => 1]]);
        $x = self::line(PlanPage::review($u, $p, $r)['lines'], 'initiative');
        $this->assertSame(['withheld', null, null], [$x['state'], $x['pct'], $x['record_name']]);
        $this->assertStringNotContainsString('المخزن', json_encode($x, JSON_UNESCAPED_UNICODE));
    }

    public function test_النسخةُ_الثانية_تُفتح_كاملةً_ومنها_تُعتمد(): void
    {
        $p = $this->approved();
        PlanDesk::next($this->writer, $p);
        PlanDesk::save($this->writer, $p, 'initiatives', null, ['name' => 'مصنع جديد', 'person_id' => $this->writer->id, 'due_on' => '2026-11-30', 'budget' => '7770000', 'currency' => 'KWD', 'goals' => [PlanDesk::latest($p)->goals()->sole()->key]]);
        PlanDesk::draft($this->writer, $p, fn ($v) => $v->update(['because' => 'فرصة', 'trade_off' => 'نؤخر الأحمدي']));
        PlanDesk::submit($this->writer, $p);
        $this->actingAs($this->approver)->get(route('strategy.show', $p->id))->assertOk()->assertSee('راجعها واعتمدها')->assertDontSee('name="seen"', false);
        $html = (string) $this->get(route('strategy.show', [$p->id, 'version' => 2]))->assertOk()->assertSee('مصنع جديد')->assertSee('7,770,000')->assertSee('2026-11-30')->assertSee('نؤخر الأحمدي')->assertSee('فريق توصيل خاص')->getContent();
        preg_match('/name="seen" value="(\w+)"/', $html, $m);
        $this->actingAs($this->writer)->get(route('strategy.show', [$p->id, 'version' => 2]))->assertOk()->assertDontSee('name="seen"', false);
        $this->actingAs($this->approver)->post(route('strategy.act', $p->id), ['do' => 'approve', 'seen' => $m[1]])->assertSessionHasNoErrors();
        $this->assertSame(2, PlanDesk::inForce($p)->version);
        $row = array_values(array_filter(PlanDifference::between($this->approver, $p->versions()->get()[0], $p->versions()->get()[1])['rows'], fn ($r) => $r['how'] === 'added'))[0];
        $this->assertEqualsCanonicalizing(['المسؤول', 'الموعد', 'الميزانية', 'تخدم'], array_column($row['fields'], 'label'));
    }

    public function test_الفهرسُ_يسمّي_ما_تأخر_وموعدَ_المراجعة(): void
    {
        $p = $this->approved();
        PlanDesk::start($this->writer, (string) $this->co->id, 'أخرى', '2027-01-01', '2027-12-31');
        PlanReviewing::take($this->writer, $p, [$this->goalOf($p)['key'] => 'x'], null, '2026-08-02');
        $this->actingAs($this->writer)->get(route('strategy.index'))->assertOk()->assertSee('الوصول إلى مئة عميل')->assertSee('2026-08-02');
        $u = $this->reader([$this->co->id], ['okrs' => ['v' => 1]]);
        $this->hide($u, 'okrs', 'title');
        $this->actingAs($u)->get(route('strategy.index'))->assertOk()->assertDontSee('الوصول إلى مئة عميل');
    }
}
