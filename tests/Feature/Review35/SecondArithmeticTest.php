<?php

namespace Tests\Feature\Review35;

use App\Models\Group\CompanyGroup;
use App\Models\Group\CompanyGroupMember;
use App\Support\Group\Arrangements;
use App\Support\Group\Dealings;
use App\Support\Group\Entries;
use App\Support\Platform\CompanyFeatures;
use Brick\Math\BigDecimal;
use Tests\TestCase;

/** الجولةُ الثانية: كلُّ رقمٍ هنا محسوبٌ باليد في تعليقه */
class SecondArithmeticTest extends TestCase
{
    use ReviewWorld;

    /** @param array<int, array{0: string, 1: string, 2: string}> $with الاسمُ والنسبةُ والعملة @return list<array<int, mixed>> */
    private function world(array $with, bool $shares = true): array
    {
        $f = [$this->firm('أمّ خالد')];
        foreach ($with as [$name, $percent, $currency]) {
            $f[] = $x = $this->firm($name, $currency);
            if (! $shares) continue;
            $this->owns($x[2], 'كيان أمّ خالد', $percent, $f[0][2]);
            if ($percent !== '100') $this->owns($x[2], 'زيد', (string) (100 - (int) $percent));
        }
        $this->policy($this->grouped('ساحل', $f[0][0], array_map(fn ($x) => $x[0], array_slice($f, 1))), $f);

        return $f;
    }

    /** ٨٠ ثم ٦٠ من مايو ثم ٧٠ من ١٦ يونيو، ولكلِّ شهرٍ سعرُه */
    public function test_a_share_that_changes_twice_with_a_rate_for_each_month(): void
    {
        $this->bootGroup();
        [$a, $b] = $this->world([['نخيل', '0', 'SAR']], false);
        foreach ([['80', '2025-01-01', '2026-04-30'], ['60', '2026-05-01', '2026-06-15'], ['70', '2026-06-16', null]] as [$p, $from, $to]) {
            $this->owns($b[2], 'كيان أمّ خالد', $p, $a[2], [], $from, $to);
            $this->owns($b[2], 'زيد', (string) (100 - (int) $p), null, [], $from, $to);
        }
        foreach (['2026-01-01' => '0.0800', '2026-02-01' => '0.0800', '2026-03-01' => '0.0800', '2026-04-01' => '0.0800', '2026-05-01' => '0.0900', '2026-06-01' => '0.0850'] as $d => $r) $this->rate('SAR', 'KWD', $r, $d);
        $this->book($a, '2026-01-02', [[1, '10', '0'], [6, '0', '10']]);
        foreach (['2026-04-30' => '1000', '2026-05-01' => '2000', '2026-06-15' => '3000', '2026-06-16' => '4000'] as $d => $v) $this->book($b, $d, [[1, $v, '0'], [4, '0', $v]]);
        $q = $this->built('2026-04-01', '2026-06-30');
        $this->sound($q);
        // 80 + 180 + 255 + 340 = 855. لغيرهم 16 + 72 + 102 + 102 = 292. وصافي الأصول 10000 × 0.085 = 850 بـ٣٠٪ = 255
        $this->assertSame(['855.000', '292.000', '255.000'], [self::totals($q, 'income')['ربحُ الفترة'], $q['minority']['profit'], $q['minority']['equity']]);
        $months = array_map(fn (string $m) => $this->built("2026-{$m}-01", ['04' => '2026-04-30', '05' => '2026-05-31', '06' => '2026-06-30'][$m]), ['04', '05', '06']);
        $this->assertSame(['16.000', '72.000', '204.000'], array_map(fn ($c) => $c['minority']['profit'], $months));
        $this->assertSame('260.000', self::totals($months[2], 'balance')['نتائجُ ما قبل الفترة']);
    }

    /** قيدُ مايو في ربعٍ، وعكسُه في يونيو، وسحبُ العكس */
    public function test_an_entry_inside_a_quarter_then_reversed_then_the_reversal_withdrawn(): void
    {
        $this->bootGroup();
        $f = [$a, $b] = $this->world([['نخيل', '80', 'KWD']]);
        $this->book($a, '2026-01-02', [[1, '10', '0'], [6, '0', '10']]);
        $this->book($b, '2026-04-05', [[1, '500', '0'], [4, '0', '500']]);
        $this->groupEntry('unrealised', [['income', $b[0], '40', '0'], ['asset_current', $b[0], '0', '40']], $f, ['2026-05-01', '2026-05-31']);
        $say = fn (array $c) => [self::totals($c, 'income')['ربحُ الفترة'], self::totals($c, 'balance')['مجموعُ الأصول'], $c['minority']['profit'], $c['minority']['equity']];
        $q = fn () => $say($this->built('2026-04-01', '2026-06-30'));
        $this->assertSame(['460.000', '470.000', '92.000', '92.000'], $q());
        $back = $this->groupEntry('unrealised', [['asset_current', $b[0], '40', '0'], ['income', $b[0], '0', '40']], $f, title: 'عكسُه');
        $this->assertSame(['500.000', '510.000', '100.000', '100.000'], $q());
        $this->assertSame(['40.000', '510.000', '8.000', '100.000'], $say($this->built()));
        $this->assertSame(['-40.000', '470.000', '-8.000', '92.000'], $say($this->built('2026-05-01', '2026-05-31')));
        Entries::withdraw($this->owner, $this->group, (string) $back->id, 'خطأ');
        $this->assertSame(['460.000', '470.000', '92.000', '92.000'], $q());
        $this->assertSame(['0.000', '470.000', '0.000', '92.000'], $say($this->built()));
    }

    /**
     * نخيل (٨٠٪) باعت جبال (٦٠٪) بضاعةً فيها ربحٌ 40 لم يتحقّق: إيرادُ البائعة مدين، وبضاعةُ المشترية دائن.
     * لغير المسيطرين في الربح −40 × 20٪ = −8، فيجب أن ينقص نصيبُهم من صافي الأصول 8 نفسُها (الأصل: GroupEntries::about).
     */
    public function test_an_elimination_across_two_members_takes_the_same_from_their_profit_and_their_equity(): void
    {
        $this->bootGroup();
        $f = [$a, $b, $c] = $this->world([['نخيل', '80', 'KWD'], ['جبال', '60', 'KWD']]);
        foreach ([$a, $b, $c] as $x) $this->book($x, '2026-01-02', [[1, '500', '0'], [6, '0', '500']]);
        $this->book($b, '2026-06-05', [[1, '100', '0'], [4, '0', '100']]);
        $before = $this->built();
        $this->assertSame(['20.000', '320.000'], [$before['minority']['profit'], $before['minority']['equity']]);
        $this->groupEntry('unrealised', [['income', $b[0], '40', '0'], ['asset_current', $c[0], '0', '40']], $f);
        $after = $this->built();
        $this->sound($after);
        $this->assertSame(['12.000', '312.000'], [$after['minority']['profit'], $after['minority']['equity']]);
    }

    /** والبائعةُ ابنةٌ والمشتريةُ الأمّ: لا ينقص من نصيبهم في صافي الأصول شيء */
    public function test_an_upstream_unrealised_profit_reaches_the_equity_of_the_others(): void
    {
        $this->bootGroup();
        $f = [$a, $b] = $this->world([['نخيل', '80', 'KWD']]);
        foreach ([$a, $b] as $x) $this->book($x, '2026-01-02', [[1, '500', '0'], [6, '0', '500']]);
        $this->book($b, '2026-06-05', [[1, '100', '0'], [4, '0', '100']]);
        $this->groupEntry('unrealised', [['income', $b[0], '40', '0'], ['asset_current', $a[0], '0', '40']], $f);
        $c = $this->built();
        $this->assertSame(['12.000', '112.000'], [$c['minority']['profit'], $c['minority']['equity']]);
    }

    /** سنةٌ بسعرٍ لكلِّ شهر، وهي مجموعُ أشهرها، وصافي الأصول بسعر آخر يوم */
    public function test_a_year_is_the_sum_of_its_months(): void
    {
        $this->bootGroup('2027-01-20 09:00');
        [$a, $b] = $this->world([['نخيل', '75', 'SAR']]);
        foreach ([$a, $b] as $x) [$this->closedThrough($x[0], '2026-12-31'), $this->synced($x[1]), $this->booksOn($x[0], $x[1], '2027-01-19 20:59:59')];
        $want = BigDecimal::zero();
        for ($m = 1; $m <= 12; $m++) {
            $this->rate('SAR', 'KWD', $r = '0.0' . (800 + $m), sprintf('2026-%02d-01', $m));
            $this->book($b, sprintf('2026-%02d-15', $m), [[1, (string) ($m * 1000), '0'], [4, '0', (string) ($m * 1000)]]);
            $want = $want->plus(BigDecimal::of($r)->multipliedBy($m * 1000));
        }
        $this->book($a, '2026-01-02', [[1, '10', '0'], [6, '0', '10']]);
        $y = $this->built('2026-01-01', '2026-12-31');
        $this->sound($y);
        $profit = self::totals($y, 'income')['ربحُ الفترة'];
        $this->assertSame((string) $want->toScale(3), $profit);
        $sum = BigDecimal::zero();
        for ($q = 0; $q < 4; $q++) $sum = $sum->plus(self::totals($this->built(sprintf('2026-%02d-01', $q * 3 + 1), ['2026-03-31', '2026-06-30', '2026-09-30', '2026-12-31'][$q]), 'income')['ربحُ الفترة']);
        $this->assertSame($profit, (string) $sum);
        $this->assertSame('6343.600', self::totals($y, 'balance')['مجموعُ الأصول']);   // 78000 × 0.0812 = 6333.6، و10
    }

    /** مارس بلا سعر: خارجَ الفترة لا يغيّر ربحاً ولا أصولاً ولا نصيباً، ويُقال. وداخلَها يوقف */
    public function test_a_month_without_a_rate_before_the_period_only_moves_between_two_equity_lines(): void
    {
        $this->bootGroup();
        [$a, $b] = $this->world([['نخيل', '80', 'SAR']]);
        foreach (['2026-01-01' => '0.0800', '2026-05-01' => '0.0900', '2026-06-01' => '0.0850'] as $d => $r) $this->rate('SAR', 'KWD', $r, $d);
        $this->book($a, '2026-01-02', [[1, '10', '0'], [6, '0', '10']]);
        $this->book($b, '2026-03-20', [[1, '1000', '0'], [4, '0', '1000']]);
        $this->book($b, '2026-06-20', [[1, '2000', '0'], [4, '0', '2000']]);
        $c = $this->built();
        $this->sound($c);
        $b1 = self::totals($c, 'balance');
        $this->assertSame(['170.000', '265.000', '34.000', '51.000'], [self::totals($c, 'income')['ربحُ الفترة'], $b1['مجموعُ حقوق الملكيّة'], $c['minority']['profit'], $c['minority']['equity']]);
        $this->assertStringContainsString('2026-03', implode('|', array_column($c['notes'], 'text')));
        $this->rate('SAR', 'KWD', '0.0700', '2026-03-01');
        $d = $this->built();
        $this->assertSame([[], '170.000', '265.000', '51.000'], [$d['notes'], self::totals($d, 'income')['ربحُ الفترة'], self::totals($d, 'balance')['مجموعُ حقوق الملكيّة'], $d['minority']['equity']]);
        $this->assertNotSame([], self::why($this->built('2026-04-01', '2026-06-30')));   // أبريل فيها بلا سعر
    }

    /** دخلت ١٦ مايو: ما قبله بسعر يومِ دخولها، وما بعده بمتوسّط أيّامها فيه */
    public function test_a_company_that_joins_inside_a_month(): void
    {
        $this->bootGroup();
        [$a, $b] = $this->world([['نخيل', '80', 'SAR']]);
        CompanyGroupMember::query()->where('group_id', $this->group->id)->where('is_head', false)->firstOrFail()->update(['to_day' => '2026-02-28']);
        $this->joined($this->group, $b[0], '2026-05-16');
        foreach (['2026-04-01' => '0.0800', '2026-05-01' => '0.0800', '2026-05-24' => '0.1000', '2026-06-01' => '0.0850'] as $d => $r) $this->rate('SAR', 'KWD', $r, $d);
        $this->book($a, '2026-01-02', [[1, '10', '0'], [6, '0', '10']]);
        foreach (['2026-02-10' => '500', '2026-04-10' => '1000', '2026-05-15' => '2000', '2026-05-16' => '4000', '2026-06-10' => '8000'] as $d => $v) $this->book($b, $d, [[1, $v, '0'], [4, '0', $v]]);
        $q = $this->built('2026-04-01', '2026-06-30');
        $this->sound($q);
        // 4000 × 0.09 + 8000 × 0.085 = 1040، وما قبلها 3500 × 0.08 = 280
        $this->assertSame(['1040.000', '208.000', '280.000'], [self::totals($q, 'income')['ربحُ الفترة'], $q['minority']['profit'], self::totals($q, 'balance')['نتائجُ ما قبل الفترة']]);
        $this->assertSame('640.000', self::totals($this->built(), 'balance')['نتائجُ ما قبل الفترة']);
    }

    /** بيعت في مارس بقيد استثمارٍ 400، وعادت في يونيو بـ450. القيدُ القديمُ ليس لشرائها الثاني */
    public function test_the_first_purchase_entry_does_not_come_back_in_silence_when_the_company_is_bought_again(): void
    {
        $this->bootBooks();
        $this->ready($this->owner);
        CompanyGroupMember::query()->where('group_id', $this->group->id)->where('company_id', $this->sub->id)->firstOrFail()->update(['to_day' => '2026-03-31', 'ended_at' => now(), 'ended_by' => $this->owner->id, 'end_reason' => 'بيعت']);
        $this->entry('2026-04-01', [[1, '400', '0'], [7, '0', '400']], [], $this->of);
        $this->entry('2026-06-01', [[7, '450', '0'], [1, '0', '450']], [], $this->of);
        $this->joined($this->group, $this->sub, '2026-06-01');
        $c = $this->built();
        $this->assertNotSame([[], []], [self::why($c), $c['notes']], 'استُبعد 400 من 450 بقيد الشراء الأوّل بلا كلمة. البنود: ' . json_encode(self::byLine($c)));
    }

    /** جبال لنخيل ٤٠٪ وللأمّ ٦٠٪، ونخيل لم تدخل إلا في يونيو: نصيبُ أبريل في قوائم أبريل هو نصيبُه في الربع */
    public function test_a_holder_that_joins_later_does_not_rewrite_the_share_of_earlier_months(): void
    {
        $this->bootGroup();
        $f = [$a, $b, $c] = [$this->firm('أمّ خالد'), $this->firm('نخيل'), $this->firm('جبال')];
        $this->owns($b[2], 'كيان أمّ خالد', '50', $a[2]);
        $this->owns($b[2], 'زيد', '50');
        $this->owns($c[2], 'كيان أمّ خالد', '60', $a[2]);
        $this->owns($c[2], 'كيان نخيل', '40', $b[2]);
        $g = $this->grouped('ساحل', $a[0], [$c[0]]);
        $this->joined($g, $b[0], '2026-06-01');
        $this->policy($g, $f);
        $this->book($a, '2026-01-02', [[1, '10', '0'], [6, '0', '10']]);
        $this->book($b, '2026-01-02', [[1, '10', '0'], [6, '0', '10']]);
        $this->book($c, '2026-04-10', [[1, '100', '0'], [4, '0', '100']]);
        $april = $this->built('2026-04-01', '2026-04-30');
        $q = $this->built('2026-04-01', '2026-06-30');
        $this->assertSame([[], []], [self::why($april), self::why($q)]);
        $this->assertSame($april['minority']['profit'], $q['minority']['profit']);
    }

    /** دفترُ واحدةٍ متأخّر: لا مجموعَ ولا نصيب، والأخرى كما هي، وما بينهما مجهولٌ من جهتها وحدَها */
    public function test_books_late_in_one_member_only(): void
    {
        $this->bootBooks();
        $this->ready($this->owner);
        foreach ([$this->head, $this->sub] as $c) CompanyFeatures::set($this->owner, Arrangements::FEATURE, (string) $c->id, true, 'تجربة');
        $this->booksOn($this->sub, $this->by, '2026-06-10 20:59:59');
        $c = $this->built();
        $this->assertSame([(string) $this->sub->id], array_values(array_unique(array_column($c['problems'], 'company'))));
        $this->assertNull($c['minority']);
        $this->assertSame([null, null], [self::totals($c, 'income')['ربحُ الفترة'], self::totals($c, 'balance')['مجموعُ الأصول']]);
        $ids = [(string) $this->head->id, (string) $this->sub->id];
        $row = collect(Dealings::of($this->owner, $ids[0], $ids, collect(), '2026-06-01', '2026-06-30')['pairs'])->firstWhere('provider', $ids[0]);
        $this->assertSame('120.000', (string) $row['income']['amount']->toScale(3));
        $this->assertNull($row['expense']['amount']);
        $this->assertNotNull($row['expense']['why']);
        $this->assertSame([], array_values(array_filter($row['says'], fn ($s) => str_contains((string) json_encode($s, JSON_UNESCAPED_UNICODE), 'فرق'))));
    }
}
