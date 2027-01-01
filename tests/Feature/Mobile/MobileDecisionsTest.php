<?php

namespace Tests\Feature\Mobile;

use App\Models\Decision;
use App\Models\EvidenceLink;
use App\Models\Project;
use App\Models\User;
use App\Support\Insights\Decisions\DecisionCase;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Metrics\MirrorFixture;
use Tests\TestCase;

/** ما تنتظره شاشاتُ الهاتف: المبيعاتُ يوماً يوماً، والشركاتُ جنباً إلى جنب (F-021)، وقضيةُ القرار (F-022). بعين الويب نفسِها */
class MobileDecisionsTest extends TestCase
{
    use InteractsWithMobileAuth, MirrorFixture;

    private const M = '/api/mobile/v1/ops';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-09-15 08:10:00');
        Cache::flush();
        $this->bootMirror();
        $this->synced($this->src, '2026-09-14 20:59:59');
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders($this->bearer($this->mobileLogin($u, (string) $u->id)['access_token']));
    }

    private function sales(User $u, array $q = [])
    {
        return $this->as($u)->getJson(self::M . '/sales?' . http_build_query($q + ['company' => $this->co->id]));
    }

    // ── الأيّام ──

    public function test_the_days_are_the_web_calendar_and_a_day_not_arrived_is_null(): void
    {
        $this->synced($this->src, '2026-09-12 20:59:59', '2026-08-01');
        $this->order('2026-09-10', [[null, '41.125']]);
        $this->order('2026-09-11', [[null, '5']], ['currency_code' => 'USD']);
        $d = $this->sales($this->owner, ['period' => 'custom', 'from' => '2026-09-01', 'to' => '2026-09-10'])->assertOk()->json('data');
        $by = array_column($d['days'], null, 'day');
        $this->assertCount(91, $by);
        $this->assertSame(['2026-06-16', '2026-09-14'], [array_key_first($by), array_key_last($by)]);
        $this->assertSame(['41.125', '0.000', null, null, null], [$by['2026-09-10']['value'], $by['2026-09-09']['value'], $by['2026-09-11']['value'], $by['2026-09-13']['value'], $by['2026-07-31']['value']]);
        $this->assertNull($by['2026-09-13']['open']);
        $this->assertSame('سبق أوّلَ مستندٍ مستورد، أو لم يكتمل استيرادُه بعد، أو ينقصه سعرُ صرف', $d['days_gap']);
        // و`open` وسائطُ الأدلّة كما هي
        $this->getJson(self::M . '/sales/evidence?' . http_build_query($by['2026-09-10']['open']))->assertOk()->assertJsonPath('data.count', 1)->assertJsonPath('data.total', '41.125');
    }

    public function test_no_days_where_the_web_shows_no_calendar(): void
    {
        $this->order('2026-09-10', [[null, '41.125']]);
        $other = $this->company('شركة باء');
        $this->sales($this->reader([$other->id]))->assertNotFound();
        $this->sales($this->reader([$this->co->id], ['tasks' => ['v' => 1]]))->assertForbidden();
        $this->sales($this->reader([$this->co->id]))->assertOk()->assertJsonCount(91, 'data.days');
        // رقمُ الرأس مجهولٌ ⇒ لا أيّامَ هنا كما لا تقويمَ على الويب
        $this->synced($this->src, '2026-07-01 20:59:59');
        Cache::flush();
        $r = $this->sales($this->owner)->assertOk();
        $this->assertSame([null, []], [$r->json('data.answer.current'), $r->json('data.days')]);
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, $this->co->id, false, 'تجربة');
        $this->assertStringNotContainsString('41.125', (string) $this->sales($this->owner)->getContent());
    }

    // ── الشركات ──

    public function test_companies_side_by_side_for_the_owner_and_never_summed(): void
    {
        $b = $this->company('شركة باء');
        $this->synced($s = $this->source($b, 'KWD', 2), '2026-09-14 20:59:59');
        $this->order('2026-09-14', [[null, '70.250']]);
        $this->order('2026-09-14', [[null, '35.125']], [], $s);
        $d = $this->as($this->owner)->getJson(self::M . '/companies')->assertOk()->json('data');
        $of = array_column($d['items'], null, 'id');
        $this->assertSame(['70.250', '35.125'], [$of[$this->co->id]['figures'][0]['current'], $of[$b->id]['figures'][0]['current']]);
        $this->assertArrayNotHasKey('source_link', $of[$b->id]['figures'][0]);
        $this->assertCount(1, $d['sets']);
        $this->assertCount(13, $d['weeks']);
        $last = array_map(fn ($x) => [count($x['values']), end($x['values'])], array_column($d['sets'][0]['items'], null, 'id'));
        $this->assertSame([[13, '70.250'], [13, '35.125']], [$last[$this->co->id], $last[$b->id]]);
        $this->assertStringNotContainsString('105.375', json_encode($d));
        $this->getJson(self::M . '/overview')->assertOk()->assertJsonPath('data.access.companies', true);

        // القدرةُ مطفأةٌ لإحداهما: لا اسمَ ولا رقم. وغيرُ المالك لا يقرأ
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, $b->id, false, 'تجربة');
        $r = $this->as($this->owner)->getJson(self::M . '/companies')->assertOk()->assertJsonPath('data.sets', []);
        $this->assertStringNotContainsString('35.125', $r->getContent());
        $this->as($this->reader([$this->co->id, $b->id], ['fin' => ['v' => 1], 'decisions' => ['v' => 1]]))->getJson(self::M . '/companies')->assertForbidden();
        $this->getJson(self::M . '/overview')->assertOk()->assertJsonPath('data.access.companies', false);
    }

    // ── القرار ──

    private function decision(): Decision
    {
        $d = Decision::create(['title' => 'افتتاح فرع', 'reason' => 'الطلب يزيد', 'exec_id' => $this->employee->id, 'owner_id' => $this->owner->id, 'company_id' => $this->co->id]);
        $this->actingAs($this->owner);
        DecisionCase::draft($this->owner, $d, function ($round) {
            $one = DecisionCase::saveOption($round, null, ['name' => 'فرع في الشمال', 'gain' => '900.125', 'worst' => '10', 'cash_need' => '100', 'risk' => 'تأخر الترخيص', 'law' => 'clear', 'goals' => 'serves', 'ability' => 'enough', 'reaction' => 'none', 'risk_likelihood' => 'low', 'risk_effect' => 'low']);
            $round->update(['cash_available' => '1000', 'measure' => 'الإيراد الشهري', 'measure_unit' => 'د.ك', 'before_value' => '100', 'expected_value' => '200.500', 'tolerance' => '10', 'review_on' => '2026-10-01', 'currency' => 'د.ك',
                'chosen_option_id' => $one->id, 'chosen_why' => 'أقرب إلى العملاء']);
        });
        DecisionCase::agree($this->owner, $d);

        return $d;
    }

    public function test_the_case_says_what_the_web_page_says(): void
    {
        $d = $this->decision();
        $this->travelTo('2026-10-02 08:10:00');
        $list = $this->as($this->owner)->getJson(self::M . '/decisions')->assertOk()->json('data');
        $this->assertSame([1, 1, [['id' => $d->id, 'title' => 'افتتاح فرع', 'review_on' => '2026-10-01', 'due' => true]]], [$list['due'], $list['count'], $list['items']]);

        $x = $this->getJson(self::M . "/decisions/{$d->id}")->assertOk()->json('data');
        $this->assertSame(['agreed', 'نافذ', 'أقرب إلى العملاء', false], [$x['state'], $x['state_label'], $x['chosen_why'], $x['words_hidden']]);
        $one = $x['options'][1];
        $this->assertSame([true, 'فرع في الشمال', '900.125', $x['chosen'], 'unknown', 'بلا دليل'], [$x['options'][0]['nothing'], $one['name'], $one['gain'], $one['id'], $one['evidence'], $one['evidence_label']]);
        $this->assertSame(['200.500', null, true, 'الإيراد الشهري'], [$x['expected']['expected'], $x['expected']['actual'], $x['expected']['due'], $x['expected']['measure']]);
        $web = (string) $this->actingAs($this->owner)->get(route('m.show', ['decisions', $d->id]))->assertOk()->getContent();
        $this->assertStringContainsString(e($x['says']), $web);
        $this->assertStringContainsString($one['score'], $web);

        DecisionCase::outcome($this->owner, $d, '150', 'د.ك', 'موسم ضعيف');
        $x = $this->as($this->owner)->getJson(self::M . "/decisions/{$d->id}")->json('data.expected');
        $this->assertSame(['150.000', 'worse', 'أسوأ من المتوقع', 'موسم ضعيف', false], [$x['actual'], $x['outcome'], $x['outcome_label'], $x['note'], $x['due']]);
        $this->getJson(self::M . '/decisions')->assertJsonPath('data.count', 0);
    }

    public function test_the_case_hides_what_the_web_hides(): void
    {
        $d = $this->decision();
        $project = Project::create(['name' => 'مشروع السرّ', 'company_id' => $this->co->id, 'budget' => 77123]);
        EvidenceLink::create(['module' => 'decisions', 'record_id' => $d->id, 'role' => 'supports', 'kind' => 'record', 'source_module' => 'projects', 'source_id' => $project->id, 'source_field' => 'budget', 'source_value' => '77123', 'digest' => 'a', 'added_by' => $this->owner->id]);
        EvidenceLink::create(['module' => 'decisions', 'record_id' => $d->id, 'role' => 'contradicts', 'kind' => 'statement', 'statement' => 'قال المورّد', 'digest' => 'b', 'added_by' => $this->owner->id]);
        $url = self::M . "/decisions/{$d->id}";
        $seen = $this->as($this->owner)->getJson($url)->assertOk()->json('data');
        $this->assertSame([['module' => 'projects', 'id' => $project->id], false], [array_column($seen['evidence'], 'target', 'role')['supports'], $seen['evidence_withheld']]);

        // بلا وحدة المشاريع والمهامّ، وحُجب عنه السبب
        $r = $this->as($this->reader([$this->co->id], ['decisions' => ['v' => 1]], ['field_rules' => ['decisions' => ['reason' => 'hide']]]))->getJson($url)->assertOk();
        $x = $r->json('data');
        $this->assertSame([true, true, null, null, null, null], [$x['words_hidden'], $x['evidence_withheld'], $x['chosen_why'], $x['expected']['measure'], $x['options'][1]['risk'], $x['tasks']]);
        foreach (['مشروع السرّ', '77123', 'قال المورّد', 'أقرب إلى العملاء', 'تأخر الترخيص', '•••'] as $said) $this->assertStringNotContainsString($said, json_encode($x, JSON_UNESCAPED_UNICODE));
        // يرى المشاريعَ وميزانيتُها محجوبة: الاسمُ يُقال والرقمُ `null`
        $x = $this->as($this->reader([$this->co->id], ['decisions' => ['v' => 1], 'projects' => ['v' => 1]], ['field_rules' => ['projects' => ['budget' => 'hide']]]))->getJson($url)->assertOk()->json('data.evidence');
        $x = array_column($x, null, 'role')['supports'];
        $this->assertStringContainsString('مشروع السرّ', $x['label']);
        $this->assertSame(['label', 'value'], array_keys($x['figure']));
        $this->assertNull($x['figure']['value']);

        $b = $this->company('شركة باء');
        $this->as($this->reader([$b->id], ['decisions' => ['v' => 1]]))->getJson($url)->assertNotFound();
        $this->getJson(self::M . '/decisions')->assertOk()->assertJsonPath('data.items', [])->assertJsonPath('data.due', 0);
        $this->as($this->reader([$this->co->id]))->getJson($url)->assertForbidden();
        $this->getJson(self::M . '/decisions')->assertForbidden();
        Schema::drop('evidence_links');
        Schema::drop('decision_options');
        Schema::drop('decision_rounds');
        Cache::flush();
        $this->as($this->owner)->getJson($url)->assertNotFound();
        $this->getJson(self::M . '/decisions')->assertOk()->assertJsonPath('data.items', []);
    }
}
