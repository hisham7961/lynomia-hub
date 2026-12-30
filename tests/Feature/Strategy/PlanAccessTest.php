<?php

namespace Tests\Feature\Strategy;

use App\Models\OdooConnection;
use App\Models\Strategy\Plan;
use App\Models\Strategy\PlanReview;
use App\Models\User;
use App\Support\Insights\Strategy\PlanDesk;
use App\Support\Insights\Strategy\PlanPage;
use App\Support\Insights\Strategy\PlanReviewing;
use App\Support\Insights\Strategy\PlanStanding;
use App\Support\Insights\Strategy\PlanView;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Tests\TestCase;

/** من لا يقرأ الشركةَ أو الوحدةَ أو الحقل لا يعرف ما فيها، في الشاشة والمراجعة المحفوظة والفرق */
class PlanAccessTest extends TestCase
{
    use StrategyFixture;

    private const ALL = ['okrs' => ['v' => 1, 'e' => 1], 'krs' => ['v' => 1], 'projects' => ['v' => 1], 'fin' => ['v' => 1], 'decisions' => ['v' => 1, 'a' => 1]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootStrategy();
    }

    private function linked(): Plan
    {
        $p = $this->approved();
        PlanDesk::link($this->writer, $p, $this->initiativeKey($p), (string) $this->project('مشروعٌ سريّ', ['budget' => 987654])->id);

        return $p;
    }

    private function review(Plan $p): PlanReview
    {
        $key = self::line(PlanPage::now($this->writer, $p)['lines'], 'goal')['key'];

        return PlanReviewing::take($this->writer, $p, [$key => 'تأخر الترخيص'], null, null);
    }

    /** @return list<string> كلُّ صفحات الخطة */
    private function pages(Plan $p): array
    {
        return [route('strategy.show', $p->id), route('strategy.review', [$p->id, $this->review($p)->id])];
    }

    public function test_شركةٌ_أخرى_وقدرةٌ_مطفأة_ودورٌ_بلا_الأهداف(): void
    {
        $p = $this->linked();
        [$show, $review] = $this->pages($p);
        $other = $this->company('شركة باء');
        $this->on($other);
        $them = $this->reader([$other->id], self::ALL);
        foreach ([$show, $review, route('strategy.edit', $p->id)] as $url) $this->actingAs($them)->get($url)->assertNotFound();
        $this->actingAs($them)->post($show, ['do' => 'next'])->assertNotFound();
        $this->actingAs($them)->get(route('strategy.index'))->assertOk()->assertDontSee('خطة النمو')->assertDontSee($this->co->name_ar);
        $this->actingAs($them)->post(route('strategy.store'), ['company' => $this->co->id, 'name' => 'x', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31'])->assertNotFound();

        $this->actingAs($this->reader([$this->co->id], ['projects' => ['v' => 1], 'fin' => ['v' => 1]]))->get($show)->assertForbidden();
        $this->actingAs($this->reader([$this->co->id], self::ALL, ['scope' => 'proj']))->get($show)->assertForbidden();
        $reader = $this->reader([$this->co->id], ['okrs' => ['v' => 1]]);
        $this->actingAs($reader)->get($show)->assertOk();
        $this->actingAs($reader)->get(route('strategy.edit', $p->id))->assertForbidden();
        $this->actingAs($reader)->post($show, ['do' => 'next'])->assertForbidden();
        $this->actingAs($reader)->post($show, ['do' => 'review'])->assertForbidden();

        $this->on($this->co, false);
        foreach ([$this->writer, $this->owner] as $u) foreach ([$show, $review] as $url) $this->actingAs($u)->get($url)->assertNotFound();
        $this->assertSame([], PlanPage::plans($this->writer)->all());
    }

    public function test_من_لا_يقرأ_المشاريع_لا_يرى_اسمَ_المشروع_ولا_حالَه_حيّاً_ولا_محفوظاً(): void
    {
        $p = $this->linked();
        $pages = $this->pages($p);
        foreach ($pages as $url) $this->actingAs($this->writer)->get($url)->assertOk()->assertSee('مشروعٌ سريّ');
        $blind = $this->reader([$this->co->id], ['projects' => []] + self::ALL);
        foreach ($pages as $url) {
            $html = (string) $this->actingAs($blind)->get($url)->assertOk()->assertSee('فتح فرع الجهراء')->assertSee('حالُها من مشروعٍ لا يظهر لحسابك')->getContent();
            $this->assertStringNotContainsString('مشروعٌ سريّ', $html);
            $this->assertStringNotContainsString('قيد التنفيذ', $html);
        }
        $i = self::line(PlanPage::now($blind, $p)['lines'], 'initiative');
        $this->assertSame([null, null, null, 'withheld'], [$i['pct'], $i['record_id'], $i['record_name'], $i['state']]);

        // والسطرُ بلا حارسه يحمل الاسم: الحجبُ هو الذي يمنعه لا غيابُه
        $raw = self::line(PlanStanding::of(PlanDesk::inForce($p)), 'initiative');
        $this->assertSame('مشروعٌ سريّ', $raw['record_name']);
    }

    public function test_ميزانيةُ_المبادرة_تتبع_ميزانيةَ_المشروع(): void
    {
        $p = $this->approved();
        $sees = $this->reader([$this->co->id], ['projects' => ['v' => 1, 'fieldsec' => 1]] + self::ALL);
        $this->actingAs($sees)->get(route('strategy.show', $p->id))->assertSee('654,321.5');
        $no = $this->reader([$this->co->id], self::ALL);
        $this->assertSame('hide', hub_field_mode($no, 'projects', 'budget'));
        $this->assertMaskedValueAbsent((string) $this->actingAs($no)->get(route('strategy.show', $p->id))->assertOk()->getContent(), '654,321');

        // ومن لا يراها يعدّل المبادرةَ فلا يمحوها
        PlanDesk::next($this->writer, $p);
        $key = $this->initiativeKey($p);
        $this->assertMaskedValueAbsent((string) $this->actingAs($no)->get(route('strategy.edit', $p->id))->assertOk()->getContent(), '654321');
        $this->actingAs($no)->post(route('strategy.act', $p->id), ['do' => 'initiatives', 'key' => $key, 'name' => 'فتح فرعين', 'budget' => '1', 'currency' => 'USD'])->assertRedirect();
        $i = PlanDesk::latest($p)->initiatives()->first();
        $this->assertSame(['فتح فرعين', '654321.500', 'KWD'], [$i->name, $i->budget, $i->currency]);
        $this->assertMaskedValueAbsent((string) $this->actingAs($no)->get(route('strategy.difference', $p->id))->assertOk()->getContent(), '654,321');
    }

    public function test_النتائجُ_وقيمُها_لمن_يقرؤها(): void
    {
        $this->kr->update(['title' => 'عقودُ وزارة الصحة', 'current_value' => 20]);
        $p = $this->approved();
        $url = route('strategy.show', $p->id);
        $this->actingAs($this->writer)->get($url)->assertSee('عقودُ وزارة الصحة');
        $this->actingAs($this->reader([$this->co->id], ['krs' => []] + self::ALL))->get($url)->assertOk()->assertDontSee('عقودُ وزارة الصحة');
        $masked = $this->reader([$this->co->id], self::ALL, ['field_rules' => ['krs' => ['currentValue' => 'hide']]]);
        $this->assertSame('hide', hub_field_mode($masked, 'krs', 'currentValue'));
        $part = self::line(PlanPage::now($masked, $p)['lines'], 'goal')['parts'][0];
        $this->assertSame([null, null, 'قيمتُها محجوبةٌ عن دورك'], [$part['value'], $part['pct'], $part['why']]);
    }

    public function test_حسابان_لهما_المعرّفاتُ_نفسُها_لا_يختلطان(): void
    {
        $p = $this->drafted();
        PlanDesk::save($this->writer, $p, 'measures', null, ['metric' => 'sales.confirmed', 'span' => 'plan', 'target' => '1000', 'currency' => 'KWD']);
        $other = $this->company('شركة باء');
        $this->on($other);
        // حسابُ أودو آخر، رقمُ شركته فيه ورقمُ أمره كالأول
        $theirs = $this->source($other, 'KWD', (int) $this->src->odoo_id, OdooConnection::create(['name' => 'ثانٍ', 'url' => 'https://b.example.test', 'db' => 'y', 'username' => 'b@example.test'])->id);
        $this->synced($theirs);
        $this->order('2026-03-01', [[1, '700']], ['odoo_id' => 555]);
        $this->order('2026-03-01', [[1, '99999']], ['odoo_id' => 555], $theirs);
        $this->assertSame('700', PlanStanding::plain(self::line(PlanPage::now($this->writer, $p)['lines'], 'measure')['value']));

        // ومن لا يقرأ المبيعات يعرف أن فيها مؤشراً مالياً، لا أيَّه ولا رقمَه
        $no = $this->reader([$this->co->id], ['fin' => []] + self::ALL);
        $m = self::line(PlanPage::now($no, $p)['lines'], 'measure');
        $this->assertSame(['مؤشر مالي', null, null, 'withheld'], [$m['name'], $m['value'], $m['target'], $m['state']]);
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, (string) $this->co->id, false, 'تجربة');
        $this->assertSame('withheld', self::line(PlanPage::now($this->writer, $p)['lines'], 'measure')['state']);
    }

    public function test_العدُّ_ممّا_يظهر_وحدَه(): void
    {
        $p = $this->linked();
        $blind = $this->reader([$this->co->id], ['projects' => []] + self::ALL);
        $this->assertSame('تأخر 1 من 1. وفي الخطة ما لا يظهر لحسابك.', PlanPage::now($blind, $p)['sentence']);
        $this->assertSame(['behind' => 1, 'withheld' => 1], PlanView::counts(PlanPage::now($blind, $p)['lines']));
    }

    public function test_قرارُ_المراجعة_لمن_يقرأ_القرارات(): void
    {
        $p = $this->linked();
        $r = $this->review($p);
        $url = route('strategy.review', [$p->id, $r->id]);
        $this->actingAs($this->reader([$this->co->id], ['decisions' => []] + self::ALL))->post(route('strategy.act', $p->id), ['do' => 'decision', 'review' => $r->id, 'title' => 'قرار'])->assertForbidden();
        $this->actingAs($this->writer)->post(route('strategy.act', $p->id), ['do' => 'decision', 'review' => $r->id, 'title' => 'إيقافُ خطّ العناية'])->assertRedirect($url);
        $this->actingAs($this->writer)->get($url)->assertSee('إيقافُ خطّ العناية');
        $this->actingAs($this->reader([$this->co->id], ['decisions' => []] + self::ALL))->get($url)->assertOk()->assertDontSee('إيقافُ خطّ العناية')->assertSee('لا يظهر لحسابك');
    }
}
