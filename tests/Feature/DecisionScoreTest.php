<?php

namespace Tests\Feature;

use App\Models\DecisionOption;
use App\Models\DecisionRound;
use App\Models\EvidenceLink;
use App\Support\Insights\Decisions\Criteria;
use App\Support\Insights\Decisions\DecisionCase;
use App\Support\Insights\Decisions\Evidence;
use App\Support\Insights\Decisions\Score;
use App\Support\Insights\Decisions\Weighing;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Strategy/Scoring/ScoreDeskTest.php وBoard/ADecisionLivesTest.php
 * الأرقامُ محسوبةٌ باليد في الأصل ومنقولةٌ كما هي.
 */
class DecisionScoreTest extends TestCase
{
    private const THREE = ['reach' => '50', 'trust' => '30', 'price' => '20'];

    public static function scores(): array
    {
        return [
            'كلُّها معروفة'          => [['reach' => '80', 'trust' => '60', 'price' => '10'], '60.00', '100.00'],
            'المجهولُ يُخرج وزنَه'     => [['reach' => '80', 'trust' => '60', 'price' => null], '72.50', '80.00'],
            'والصفرُ ليس مجهولاً'      => [['reach' => '80', 'trust' => '60', 'price' => '0'], '58.00', '100.00'],
            'وتحت أقلِّ تغطية لا قيمة' => [['trust' => '60'], null, '30.00'],
            'ولا شيء معروف'          => [[], null, '0.00'],
        ];
    }

    #[DataProvider('scores')]
    public function test_an_unknown_part_lowers_the_coverage_and_is_never_a_zero(array $inputs, ?string $value, string $coverage): void
    {
        $score = Score::weigh(self::THREE, '50', $inputs);

        $this->assertSame([$value, $coverage], [$score->value, $score->coverage]);
    }

    public function test_what_each_part_adds_makes_up_the_whole(): void
    {
        $score = Score::weigh(self::THREE, '50', ['reach' => '80', 'trust' => '60', 'price' => '10'], ['ممنوع']);

        $this->assertSame(['40.0000', '18.0000', '2.0000'], array_column($score->parts, 'adds'));
        $this->assertSame(['60.00', ['ممنوع']], [$score->value, $score->blockers], 'المانعُ يُقال بجانب الرصيد ولا يُطوى فيه');
        $this->assertSame('50.00', Score::weigh(['a' => '1', 'b' => '1', 'c' => '1'], '66.67', ['a' => '100', 'b' => '0', 'c' => '50'])->value);
        $this->assertNull(Score::weigh(['a' => '1', 'b' => '1', 'c' => '1'], '66.67', ['a' => '100', 'b' => '0'])->value);
    }

    #[DataProvider('refused')]
    public function test_a_strange_part_or_value_is_refused(array $inputs): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Score::weigh(self::THREE, '50', $inputs);
    }

    public static function refused(): array
    {
        return [[['luck' => '50']], [['reach' => '101']], [['reach' => '-1']]];
    }

    public static function marks(): array
    {
        return [
            'لم يُحسب'            => [[], 'money', null],
            'يخسر'               => [['gain' => '-1'], 'money', '10'],
            'لا يربح ولا يخسر'    => [['gain' => '0'], 'money', '50'],
            'بلا حالة سيئة'       => [['gain' => '9'], 'money', '70'],
            'يخسر في السيئة'      => [['gain' => '9', 'worst' => '-1'], 'money', '70'],
            'يربح في السيئة'      => [['gain' => '9', 'worst' => '0'], 'money', '100'],
            'لا نقد يلزم'         => [['cash_need' => '0'], 'cash', '50'],
            'يبقى النصف'          => [['cash_need' => '500'], 'cash', '40'],
            'يبقى الربع'          => [['cash_need' => '750'], 'cash', '25'],
            'يبقى القليل'         => [['cash_need' => '1000'], 'cash', '10'],
            'لا يكفي'             => [['cash_need' => '1000.001'], 'cash', '0'],
            'القانون لم يُحسم'     => [['law' => 'open'], 'law', null],
            'لم تُذكر القدرة'      => [[], 'ability', null],
            'بصعوبة'              => [['ability' => 'tight'], 'ability', '25'],
            'لم يُكتب خطر'        => [[], 'risk', null],
            'كبيرٌ ومتوسط'         => [['risk' => 'خ', 'risk_likelihood' => 'high', 'risk_effect' => 'medium'], 'risk', '10'],
            'كبيرٌ ومنخفض'         => [['risk' => 'خ', 'risk_likelihood' => 'high', 'risk_effect' => 'low'], 'risk', '30'],
            'متوسطٌ ومنخفض'        => [['risk' => 'خ', 'risk_likelihood' => 'medium', 'risk_effect' => 'low'], 'risk', '45'],
        ];
    }

    #[DataProvider('marks')]
    public function test_what_is_not_written_is_unknown_and_never_fifty(array $option, string $criterion, ?string $value): void
    {
        $this->assertSame($value, Criteria::marks(new DecisionOption($option), '1000')[$criterion]['value']);
    }

    public function test_cash_that_nobody_told_is_unknown_and_not_missing(): void
    {
        $mark = Criteria::marks(new DecisionOption(['cash_need' => '5']), null)['cash'];
        $this->assertSame([null, false], [$mark['value'], $mark['blocks']]);
    }

    /* ── أيُّها يتقدّم ── */

    private const GOOD = ['gain' => '900', 'worst' => '10', 'cash_need' => '0', 'law' => 'clear', 'goals' => 'serves', 'ability' => 'enough',
        'reaction' => 'none', 'risk' => 'تأخير', 'risk_likelihood' => 'low', 'risk_effect' => 'low'];

    private function weigh(array ...$options): array
    {
        $rows = collect([new DecisionOption(['name' => 'كما هي', 'is_nothing' => true]), ...array_map(fn ($o) => new DecisionOption($o), $options)]);
        $rows->each(fn ($o, $i) => $o->id = "o{$i}");

        return Weighing::of($rows, Criteria::WEIGHTS, '60', '1000');
    }

    public function test_the_better_option_leads_and_doing_nothing_stands_at_fifty(): void
    {
        $w = $this->weigh(['name' => 'توسّع'] + self::GOOD);

        // 100×25 + 50×15 + 50×15 + 100×15 + 50×10 + 50×10 + 45×10 = 6950
        $this->assertSame(['50.00', '69.50', 'o1'], [$w['rows']['o0']['score'], $w['rows']['o1']['score'], $w['best']]);
        $this->assertSame(Evidence::HIGH, $w['sure']);
        $this->assertStringContainsString('19.50', $w['says']);
    }

    public function test_nothing_leads_while_an_unknown_may_come_first(): void
    {
        $open = $this->weigh(['name' => 'توسّع', 'law' => 'open'] + self::GOOD);
        $this->assertNull($open['best']);
        $this->assertStringContainsString('وضعه القانوني غير محسوم', $open['says']);

        $dark = $this->weigh(['name' => 'توسّع'] + self::GOOD, ['name' => 'شراكة', 'ability' => 'enough']);
        $this->assertNull($dark['best']);
        $this->assertStringContainsString('المعروف قليل عن «شراكة»', $dark['says']);

        $rival = $this->weigh(['name' => 'توسّع'] + self::GOOD, ['name' => 'بيع', 'gain' => null, 'worst' => null] + self::GOOD);
        $this->assertNull($rival['best']);
        $this->assertStringContainsString('وقد يسبقه', $rival['says']);
    }

    public function test_two_that_are_close_and_one_that_is_forbidden_do_not_lead(): void
    {
        $close = $this->weigh(['name' => 'أ'] + self::GOOD, ['name' => 'ب', 'reaction' => 'mild'] + self::GOOD);
        $this->assertNull($close['best']);
        $this->assertStringContainsString('الفارق 1.00 نقطة', $close['says']);

        $barred = $this->weigh(['name' => 'توسّع', 'law' => 'blocked'] + self::GOOD);
        $this->assertSame('o0', $barred['best']);
        $this->assertSame(['القانون يمنعه'], $barred['rows']['o1']['blockers']);
    }

    /* ── النتيجة ── */

    public static function outcomes(): array
    {
        return [
            'ضمن الهامش'            => ['100', true, '10', '91', 'as_expected', '-9.00'],
            'على حدّ الهامش'         => ['100', true, '10', '110', 'as_expected', '10.00'],
            'أعلى والأعلى أفضل'      => ['100', true, '10', '111', 'better', '11.00'],
            'أعلى والأقلُّ أفضل'      => ['100', false, '10', '111', 'worse', '11.00'],
            'أقلُّ والأقلُّ أفضل'       => ['100', false, '10', '50', 'better', '-50.00'],
            'من صفرٍ لا نسبة'        => ['0', true, '10', '5', 'better', null],
            'من سالب'               => ['-100', true, '10', '-50', 'better', '50.00'],
        ];
    }

    #[DataProvider('outcomes')]
    public function test_an_outcome_is_judged_by_the_span_agreed_before(string $expected, bool $higher, string $tolerance, string $actual, string $outcome, ?string $off): void
    {
        $round = new DecisionRound(['expected_value' => $expected, 'higher_is_better' => $higher, 'tolerance' => $tolerance]);
        $judged = DecisionCase::judge($round, $actual);

        $this->assertSame([$outcome, $off], [$judged['outcome'], $judged['off_percent']]);
    }

    /* ── قوةُ الدليل ── */

    public static function strengths(): array
    {
        $record = fn (string $id, string $role = 'supports') => [$role, 'record', $id];

        return [
            'لا دليل'                 => [[], [], 'unknown'],
            'سياقٌ وحدَه ليس دليلاً'     => [[$record('a', 'context')], [], 'unknown'],
            'قولٌ وحدَه'                => [[['supports', 'statement', null]], [], 'low'],
            'سجلٌّ واحد'                => [[$record('a')], [], 'medium'],
            'السجلُّ نفسُه مرتين'        => [[$record('a'), $record('a')], [], 'medium'],
            'سجلّان'                   => [[$record('a'), $record('b')], [], 'high'],
            'سجلّان وما يعارضهما'       => [[$record('a'), $record('b'), $record('c', 'contradicts')], [], 'medium'],
            'سجلٌّ وما يعارضه'          => [[$record('a'), $record('c', 'contradicts')], [], 'low'],
            'أحدُهما قديم'              => [[$record('a'), $record('b')], [1], 'low'],
            'كلُّه قديم'                 => [[$record('a')], [0], 'low'],
            'معارضةٌ بلا تأييد'          => [[$record('c', 'contradicts')], [], 'unknown'],
        ];
    }

    #[DataProvider('strengths')]
    public function test_evidence_is_as_strong_as_what_can_be_opened_and_checked(array $links, array $old, string $level): void
    {
        $rows = collect($links)->map(function ($l, $i) {
            $e = new EvidenceLink(['role' => $l[0], 'kind' => $l[1], 'source_module' => 'projects', 'source_id' => $l[2]]);
            $e->id = "e{$i}";

            return $e;
        });
        $stale = $rows->mapWithKeys(fn ($e, $i) => [$e->id => in_array($i, $old, true) ? 'قديم' : null]);
        $read = Evidence::strength($rows, $stale);

        $this->assertSame($level, $read['level']);
        $this->assertNotSame('', $read['because'], 'الدرجةُ بلا سببها ادّعاء');
    }
}
