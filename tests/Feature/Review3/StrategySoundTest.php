<?php

namespace Tests\Feature\Review3;

use App\Models\Decision;
use App\Models\Idea;
use App\Models\Project;
use App\Models\Strategy\OpportunityLink;
use App\Support\Insights\Decisions\Evidence;
use App\Support\Insights\Decisions\Weights;
use App\Support\Insights\Strategy\ChanceDesk;
use App\Support\Insights\Strategy\ChanceScore;
use App\Support\Insights\Strategy\PlanDesk;
use App\Support\Insights\Strategy\PlanPage;
use App\Support\Insights\Strategy\PlanReviewing;
use App\Support\Insights\Strategy\PlanStanding;
use Tests\Feature\Strategy\StrategyFixture;
use Tests\TestCase;

/** ما فُحص وصحّ: أرقامٌ حُسبت خارجَ الكود، وأبوابٌ جُرّبت فأُغلقت */
class StrategySoundTest extends TestCase
{
    use StrategyFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootStrategy();
    }

    /** @return array<string, array{0: list<?string>, 1: list<string>, 2: array{0: ?int, 1: ?int, 2: string}}> [بداية، هدف، الآن] · [من، إلى، اليوم] · [نسبة، منتظر، حال] */
    public static function goals(): array
    {
        return [
            'أقلُّ أفضل: من ٢٠ إلى ٥ والآن ١٢ = ٨/١٥' => [['20', '5', '12'], ['2026-01-01', '2026-12-31', '2026-07-02 09:00'], [53, 50, 'on_track']],
            'أقلُّ أفضل وساء: ٢٥' => [['20', '5', '25'], ['2026-01-01', '2026-12-31', '2026-07-02 09:00'], [0, 50, 'behind']],
            'هدفٌ صفر: من ٢٠ إلى ٠ والآن ٥ = ١٥/٢٠' => [['20', '0', '5'], ['2026-01-01', '2026-12-31', '2026-07-02 09:00'], [75, 50, 'on_track']],
            'فوق الهدف بلا بداية: لا نعرف' => [[null, '5', '20'], ['2026-01-01', '2026-12-31', '2026-07-02 09:00'], [null, 50, 'unknown']],
            'لم تبدأ' => [['0', '100', '0'], ['2026-08-01', '2026-12-31', '2026-07-02 09:00'], [0, 0, 'not_started']],
            'يومُ الموعد نفسُه ليس فائتاً' => [['0', '100', '99'], ['2026-01-01', '2026-07-02', '2026-07-02 23:30'], [99, 100, 'on_track']],
            'بعده بدقيقةٍ في الكويت فائت (وفي غرينتش أمس)' => [['0', '100', '99'], ['2026-01-01', '2026-07-02', '2026-07-03 00:01'], [99, 100, 'late']],
            'حدُّ الهامش: ٤٥ والمنتظر ٥٠' => [['0', '100', '45'], ['2026-01-01', '2026-12-31', '2026-07-02 09:00'], [45, 50, 'on_track']],
            'تحته: ٤٤' => [['0', '100', '44'], ['2026-01-01', '2026-12-31', '2026-07-02 09:00'], [44, 50, 'behind']],
            'سنةٌ كبيسة: ٦٠ من ٣٦٥ يوماً' => [['0', '100', '10'], ['2028-01-01', '2028-12-31', '2028-03-01 09:00'], [10, 16, 'behind']],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('goals')]
    public function test_حالُ_الهدف_كما_حُسب_على_الورق(array $kr, array $days, array $want): void
    {
        $this->travelTo($days[2]);
        $o = $this->objective('هدف', null, ['date_start' => $days[0], 'due' => $days[1]]);
        $this->kr($o, 'نتيجة', ...$kr);
        $p = PlanDesk::start($this->writer, (string) $this->co->id, 'خطة', $days[0], $days[1]);
        PlanDesk::save($this->writer, $p, 'goals', null, ['objective_id' => $o->id]);
        $g = self::line(PlanPage::now($this->writer, $p)['lines'], 'goal');
        $this->assertSame($want, [$g['pct'], $g['expected'], $g['state']]);
    }

    public function test_مبيعاتٌ_بعملتين_بسعر_يومها_وشهرُ_التقصير(): void
    {
        $this->rate('USD', 'KWD', '0.30', '2026-06-28');
        $this->order('2026-06-10', [[1, '100']]);
        $this->order('2026-06-30', [[1, '1000']], ['currency_code' => 'USD']);   // ٣٠٠ د.ك
        $this->order('2026-07-02', [[1, '9999']]);                               // اليومُ لا يُحسب: لم يكتمل
        $p = $this->drafted();
        foreach (['plan', 'month'] as $span) PlanDesk::save($this->writer, $p, 'measures', null, ['metric' => 'sales.confirmed', 'span' => $span, 'target' => '500', 'currency' => 'KWD']);
        $m = array_values(array_filter(PlanPage::now($this->writer, $p)['lines'], fn ($l) => $l['kind'] === 'measure'));
        $this->assertSame([['400', 80, 'on_track', '2026-07-01'], ['400', 80, 'behind', '2026-06-30']], array_map(fn ($l) => [PlanStanding::plain($l['value']), $l['pct'], $l['state'], $l['as_of']], $m));
    }

    public function test_المجهولُ_في_المؤشر_ليس_صفراً(): void
    {
        $p = $this->drafted();
        PlanDesk::save($this->writer, $p, 'measures', null, ['metric' => 'sales.confirmed', 'span' => 'plan', 'target' => '500', 'currency' => 'KWD']);
        $this->synced($this->src, '2026-12-31 20:59:59', '2026-03-01');   // المستوردُ يبدأ في مارس والخطةُ في يناير
        $m = self::line(PlanPage::now($this->writer, $p)['lines'], 'measure');
        $this->assertSame([null, null, 'unknown'], [$m['value'], $m['pct'], $m['state']]);
        $this->assertNotEmpty($m['why']);
    }

    public function test_قاعدةُ_الموافقات_لا_يُلتفّ_عليها(): void
    {
        $this->hubSetting('approval.rules', 'projects:a decisions:a');
        $p = $this->approved();
        $key = $this->initiativeKey($p);
        PlanDesk::ask($this->writer, $p, $key);
        $url = route('strategy.act', $p->id);
        $this->actingAs($this->writer)->post($url, ['do' => 'project_yes', 'key' => $key])->assertForbidden();
        $r = PlanReviewing::take($this->writer, $p, [self::line(PlanPage::now($this->writer, $p)['lines'], 'goal')['key'] => 'x'], null, null);
        $this->post($url, ['do' => 'decision', 'review' => $r->id, 'title' => 'قرار'])->assertForbidden();
        $i = Idea::create(['title' => 'فكرة']);
        $this->post(route('opportunities.act', $i->id), ['do' => 'decision'])->assertForbidden();
        $this->assertSame([0, 0], [Project::count(), Decision::count()]);
    }

    public function test_المؤشرُ_المالي_لا_يبلغ_من_لا_يرى_المال_من_أيِّ_باب(): void
    {
        $p = $this->drafted();
        PlanDesk::save($this->writer, $p, 'measures', null, ['metric' => 'sales.confirmed', 'span' => 'plan', 'target' => '864213', 'currency' => 'KWD']);
        $this->order('2026-03-01', [[1, '753159']]);
        PlanDesk::submit($this->writer, $p);
        PlanDesk::decide($this->approver, $p, true, null);
        $lines = PlanPage::now($this->writer, $p)['lines'];
        $r = PlanReviewing::take($this->writer, $p, PlanReviewing::asks($lines), null, null);
        PlanDesk::next($this->writer, $p);
        PlanDesk::save($this->writer, $p, 'measures', self::line($lines, 'measure')['key'], ['metric' => 'sales.confirmed', 'span' => 'plan', 'target' => '642197', 'currency' => 'KWD']);
        $u = $this->reader([$this->co->id], ['okrs' => ['v' => 1, 'e' => 1], 'krs' => ['v' => 1], 'projects' => ['v' => 1]]);
        $this->actingAs($u);
        foreach ([route('strategy.show', $p->id), route('strategy.edit', $p->id), route('strategy.review', [$p->id, $r->id]), route('strategy.difference', [$p->id, 'to' => 2]), route('strategy.index', ['all' => 1])] as $url) {
            $html = (string) $this->get($url)->assertOk()->getContent();
            foreach (['864,213', '753,159', '642,197', '654,321', '864213', '753159', '642197', '654321'] as $n) $this->assertMaskedValueAbsent($html, $n, $url);
        }
    }

    public function test_تغييرُ_الأوزان_نسخةٌ_والمجموعُ_بالورق(): void
    {
        $i = Idea::create(['title' => 'فكرة', 'impact' => 10, 'confidence' => 1, 'ease' => 5]);
        ChanceDesk::write($this->writer, (string) $i->id, (string) $this->co->id, ['gain_low' => '150', 'cost_high' => '100', 'currency' => 'KWD', 'serves' => 'none', 'risk' => 'x', 'risk_likelihood' => 'high', 'risk_effect' => 'high']);
        $s = fn () => ChanceDesk::scores($this->writer, Idea::whereKey($i->id)->get())[$i->id];
        // بلا دليل: التغطيةُ ٨٥. ‏(١٠٠×٢٠ + ١٠×١٠ + ٥٠×١٥ + ٥٠×٢٠ + ٠×١٠ + ١٠×١٠)/٨٥ = ٣٩٥٠/٨٥ = ٤٦.٤٧
        $this->assertSame(['46.47', '85', ['الدليل'], 1], [$s()['score'], $s()['coverage'], $s()['missing'], $s()['version']]);
        [$a, $b] = [$this->reader([], ['ideas' => ['v' => 1, 'e' => 1]], ['flags' => ['approve' => 1]]), $this->reader([], ['ideas' => ['v' => 1, 'e' => 1]], ['flags' => ['approve' => 1]])];
        $w = Weights::propose($a, ['impact' => '50', 'confidence' => '0', 'ease' => '0', 'money' => '0', 'goals' => '0', 'evidence' => '50', 'risk' => '0'], 'تجربة', ChanceScore::MODEL);
        $this->assertSame('46.47', $s()['score'], 'المقترحُ لا يعمل قبل اعتماده');
        Weights::decide($b, (string) $w->id, true, ChanceScore::MODEL);
        $this->assertSame([null, '50', 2], [$s()['score'], $s()['coverage'], $s()['version']], 'تغطيةٌ ٥٠ دون الستين: بلا درجة');
        $this->assertSame(1, Weights::inForce()['version']);
    }

    public function test_التساوي_في_الدرجة_يُحسم_بترتيبٍ_ثابت(): void
    {
        foreach (range(1, 8) as $n) Idea::create(['title' => "متساوية {$n}", 'impact' => 5, 'confidence' => 5, 'ease' => 5]);
        $order = function () {
            preg_match_all('/متساوية \d/u', (string) $this->actingAs($this->writer)->get(route('innovation'))->assertOk()->getContent(), $m);

            return array_values(array_unique($m[0]));
        };
        $this->assertCount(8, $order());
        $this->assertSame($order(), $order());
    }

    public function test_حذفُ_المشروع_المرتبط_لا_يُنشئ_ثانياً_بلا_طلب(): void
    {
        $p = $this->approved();
        $key = $this->initiativeKey($p);
        PlanDesk::link($this->writer, $p, $key, (string) $this->project('أول')->id);
        Project::query()->first()->delete();
        $i = self::line(PlanPage::now($this->writer, $p)['lines'], 'initiative');
        $this->assertSame(['unknown', 'المشروعُ المرتبط حُذف'], [$i['state'], $i['why']]);
        $this->assertSame(0, OpportunityLink::count());
    }
}
