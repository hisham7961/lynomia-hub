<?php

namespace Tests\Feature\Review35;

use App\Models\Group\CompanyGroupMember;
use App\Support\Group\Runs;
use App\Support\Group\Statement;
use App\Support\Insights\Strategy\Capital\GroupComparison;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Platform\CompanyFeatures;
use Tests\TestCase;

/** الجولةُ الثالثة: ما صُحِّح مخلوطاً بعضُه ببعض، باليد */
class ThirdArithmeticTest extends TestCase
{
    use ReviewWorld;

    /** @return list<array<int, mixed>> الأمُّ والشركةُ بنسبتها، ولكلٍّ 500 */
    private function two(string $percent = '80'): array
    {
        $this->bootGroup();
        $f = [$a, $b] = [$this->firm('أمّ خالد'), $this->firm('نخيل')];
        $this->owns($b[2], 'كيان أمّ خالد', $percent, $a[2]);
        $this->owns($b[2], 'زيد', (string) (100 - (int) $percent));
        $this->policy($this->grouped('ساحل', $a[0], [$b[0]]), $f);
        foreach ($f as $x) $this->book($x, '2026-01-02', [[1, '500', '0'], [6, '0', '500']]);

        return $f;
    }

    /**
     * جبال (ريال): للأمِّ ٦٠٪ ولنخيل ٤٠٪. خرجت في فبراير واشتُريت ثانيةً أوّلَ مايو. ونخيل للأمِّ نصفُها، ودخلت ١٦ يونيو.
     * السعر: أبريل 0.08، مايو 0.09، يونيو 0.10 ثم 0.12 من ١٦ (متوسّطُه 0.11).
     *
     *   جبال: أبريل 100 قبل عودتها (× 0.09 = 9)؛ مايو −2000 = −180؛ ١٠ يونيو 500 = 55؛ ٢٠ يونيو −1000 = −110. ربحُها −235
     *   لغيرهم: (−180 + 55) × 40٪ = −50، ثم −110 × 20٪ = −22. وصافي أصولها −1400 × 0.12 = −168، فلهم −33.6
     *   نخيل: 100 قبل دخولها، ثم −40: لغيرهم −20. وصافيها 560، فلهم 280
     *   وجبال باعت نخيل بربحٍ 10 لم يتحقّق: −2 من الاثنين
     */
    public function test_all_three_together_with_a_rate_change_and_a_loss(): void
    {
        $this->bootGroup();
        $f = [$p, $b, $c] = [$this->firm('أمّ خالد'), $this->firm('نخيل'), $this->firm('جبال', 'SAR')];
        $this->owns($b[2], 'كيان أمّ خالد', '50', $p[2]);
        $this->owns($b[2], 'زيد', '50');
        $this->owns($c[2], 'كيان أمّ خالد', '60', $p[2]);
        $this->owns($c[2], 'كيان نخيل', '40', $b[2]);
        $g = $this->grouped('ساحل', $p[0], [$c[0]]);
        CompanyGroupMember::query()->where('group_id', $g->id)->where('company_id', $c[0]->id)->sole()->update(['to_day' => '2026-02-28']);
        $this->joined($g, $c[0], '2026-05-01');
        $this->joined($g, $b[0], '2026-06-16');
        $this->policy($g, $f);
        foreach (['2026-01-01' => '0.08', '2026-02-01' => '0.08', '2026-04-01' => '0.08', '2026-05-01' => '0.09', '2026-06-01' => '0.10', '2026-06-16' => '0.12'] as $d => $r) $this->rate('SAR', 'KWD', $r, $d);
        $this->book($p, '2026-01-02', [[1, '1000', '0'], [6, '0', '1000']]);
        $this->book($c, '2026-01-02', [[1, '1000', '0'], [6, '0', '1000']]);
        $this->book($b, '2026-01-02', [[1, '500', '0'], [6, '0', '500']]);
        foreach ([[$c, '2026-04-10', 100], [$c, '2026-05-10', -2000], [$c, '2026-06-10', 500], [$c, '2026-06-20', -1000], [$b, '2026-04-10', 30], [$b, '2026-06-10', 70], [$b, '2026-06-25', -40]] as [$x, $d, $v]) {
            $this->book($x, $d, $v > 0 ? [[1, (string) $v, '0'], [4, '0', (string) $v]] : [[5, (string) -$v, '0'], [1, '0', (string) -$v]]);
        }
        // من عضويّتها الأولى: لا يعودان
        $this->groupEntry('unrealised', [['income', $c[0], '25', '0'], ['asset_current', $p[0], '0', '25']], $f, ['2026-02-01', '2026-02-28'], title: 'فبراير');
        $this->groupEntry('investment', [['equity', $c[0], '300', '0'], ['asset_cash', $p[0], '0', '300']], $f, ['2026-01-01', '2026-01-31'], true, $c[0], 'الأوّل');
        $this->groupEntry('investment', [['equity', $c[0], '60', '0'], ['asset_cash', $p[0], '0', '60']], $f, ['2026-05-01', '2026-05-31'], true, $c[0], 'الثاني');
        $this->groupEntry('unrealised', [['income', $c[0], '10', '0'], ['asset_current', $b[0], '0', '10']], $f, title: 'يونيو');
        $say = fn (array $x) => [self::totals($x, 'income')['ربحُ الفترة'], $x['minority']['profit'], $x['minority']['equity'], self::totals($x, 'balance')['مجموعُ الأصول'], self::totals($x, 'balance')['نتائجُ ما قبل الفترة']];
        $q = $this->built('2026-04-01', '2026-06-30');
        $this->sound($q);
        $this->assertSame(['-285.000', '-94.000', '244.400', '1322.000', '109.000'], $say($q));
        $may = $this->built('2026-05-01', '2026-05-31');
        $june = $this->built();
        $this->sound($may);
        $this->sound($june);
        $this->assertSame(['-72.000', '-22.000', '244.400'], [$may['minority']['profit'], $june['minority']['profit'], $june['minority']['equity']]);
        $this->assertSame(['-180.000', '-105.000'], [self::totals($may, 'income')['ربحُ الفترة'], self::totals($june, 'income')['ربحُ الفترة']]);
    }

    /** نخيل وزّعت 100: للأمِّ 80 ولزيد 20. قيدُ التوزيع وحدَه لا يغيّر نصيبَ زيد (400 × ٢٠٪ = 80)، ومعه ربحٌ لم يتحقّق 10 ينقصه 2 */
    public function test_a_dividend_and_an_unrealised_profit_in_one_entry_are_what_they_are_in_two(): void
    {
        $f = [$a, $b] = $this->two();
        $this->book($b, '2026-06-05', [[1, '50', '0'], [4, '0', '50']]);
        $this->book($b, '2026-06-10', [[6, '100', '0'], [1, '0', '100']]);
        $this->book($a, '2026-06-10', [[1, '80', '0'], [11, '0', '80']]);
        $dividend = [['income_other', $a[0], '80', '0'], ['equity', $b[0], '0', '80']];
        $stock = [['income', $b[0], '10', '0'], ['asset_current', $a[0], '0', '10']];
        $one = $this->groupEntry('intercompany', $dividend, $f, title: 'توزيع');
        $two = $this->groupEntry('unrealised', $stock, $f, title: 'بضاعة');
        $apart = $this->built();
        $this->sound($apart);
        $this->assertSame(['8.000', '88.000'], [$apart['minority']['profit'], $apart['minority']['equity']]);
        foreach ([$one, $two] as $e) \App\Support\Group\Entries::withdraw($this->owner, $this->group, (string) $e->id, 'يُجمعان');
        $this->groupEntry('other', [...$dividend, ...$stock], $f, title: 'الاثنان');
        $together = $this->built();
        $this->sound($together);
        $this->assertSame([$apart['minority']['profit'], $apart['minority']['equity']], [$together['minority']['profit'], $together['minority']['equity']]);
    }

    /** نخيل دفعت للأمّ 80 في آخر يونيو ولم تصلها بعد: النقدُ في الطريق للأمِّ وحدَها، ونصيبُ زيد 400 × ٢٠٪ = 80 */
    public function test_a_dividend_on_its_way_is_not_shared_with_the_others(): void
    {
        $f = [$a, $b] = $this->two();
        $this->book($b, '2026-06-30', [[6, '100', '0'], [1, '0', '100']]);
        $this->assertSame('80.000', $this->built()['minority']['equity']);
        $this->groupEntry('intercompany', [['asset_cash', $a[0], '80', '0'], ['equity', $b[0], '0', '80']], $f, title: 'توزيعٌ في الطريق');
        $c = $this->built();
        $this->sound($c);
        $this->assertSame(['980.000', '80.000'], [self::totals($c, 'balance')['مجموعُ الأصول'], $c['minority']['equity']]);
    }

    /** الشركةُ دخلت ١٦ مايو ٢٠٢٥: نموُّ الأمِّ وحدَها يُقال من قوائمَ معتمدةٍ حقّاً، لا نموُّها ولا نموُّ المجموعة */
    public function test_growth_from_approved_runs_where_one_was_in_for_part_of_last_years_quarter(): void
    {
        $f = [$a, $b] = $this->two();
        foreach ($f as $x) CompanyFeatures::set($this->owner, SectionAccess::GROUP, (string) $x[0]->id, true, 'تجربة');
        CompanyGroupMember::query()->where('group_id', $this->group->id)->orderBy('id')->get()->each(fn ($m) => \DB::table('company_group_members')->where('id', $m->id)->update(['from_day' => $m->is_head ? '2025-01-01' : '2025-05-16']));
        foreach ($f as $x) {
            $this->book($x, '2025-01-02', [[1, '1', '0'], [6, '0', '1']]);
            foreach (['2025-04-10' => '100', '2025-06-10' => '100', '2026-04-10' => '150', '2026-06-10' => '150'] as $d => $v) $this->book($x, $d, [[1, $v, '0'], [4, '0', $v]]);
        }
        $both = [$a[0], $b[0]];
        $maker = $this->member($both);
        $signer = $this->member($both, ['approvals' => ['v' => 1, 'e' => 1]], ['flags' => ['approve' => 1]]);
        foreach ([['2025-04-01', '2025-06-30'], ['2026-04-01', '2026-06-30']] as [$from, $to]) {
            $r = Runs::submit($maker, $this->group->fresh(), $from, $to, Statement::live($this->group->fresh(), $from, $to)['hash'], 'x');
            Runs::decide($signer, (string) $r->id, 'approve', $r->hash, null);
        }
        $rows = collect(GroupComparison::of($this->owner))->firstWhere('group', 'ساحل')['rows'];
        $this->assertSame(['50.0', null, null], array_column($rows, 'grew'));
    }
}
