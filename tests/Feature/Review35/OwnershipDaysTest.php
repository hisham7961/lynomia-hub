<?php

namespace Tests\Feature\Review35;

use App\Models\Group\CompanyGroupMember;
use App\Support\Insights\Strategy\Capital\GroupComparison;
use Tests\TestCase;

/** ما كان من صنف عيوب الجولة الثانية: عضويّةٌ غيرُ عضويّة، وشهرٌ بملكيّةِ غيره، وقيدٌ في غير موضعه. باليد */
class OwnershipDaysTest extends TestCase
{
    use ReviewWorld;

    /** @return list<array<int, mixed>> الأمُّ، ونخيل ٨٠٪، وجبال ٦٠٪، لكلٍّ 500 */
    private function three(string $said = 'none'): array
    {
        $this->bootGroup();
        $f = [$a, $b, $c] = [$this->firm('أمّ خالد'), $this->firm('نخيل'), $this->firm('جبال')];
        foreach ([[$b, 80], [$c, 60]] as [$x, $p]) {
            $this->owns($x[2], 'كيان أمّ خالد', (string) $p, $a[2]);
            $this->owns($x[2], 'زيد', (string) (100 - $p));
        }
        $this->policy($this->grouped('ساحل', $a[0], [$b[0], $c[0]]), $f, said: $said);
        foreach ($f as $x) $this->book($x, '2026-01-02', [[1, '500', '0'], [6, '0', '500']]);

        return $f;
    }

    /** جبال خرجت في مارس وعادت في يونيو: ربحُ بضاعة فبراير لا يعود معها */
    public function test_an_unrealised_profit_ends_with_the_ownership_it_was_made_in(): void
    {
        $f = [$a, $b, $c] = $this->three();
        $this->groupEntry('unrealised', [['income', $b[0], '40', '0'], ['asset_current', $c[0], '0', '40']], $f, ['2026-02-01', '2026-02-28']);
        $this->assertSame('1460.000', self::totals($this->built('2026-02-01', '2026-02-28'), 'balance')['مجموعُ الأصول']);
        CompanyGroupMember::query()->where('group_id', $this->group->id)->where('company_id', $c[0]->id)->sole()->update(['to_day' => '2026-03-31', 'ended_at' => now(), 'ended_by' => $this->owner->id, 'end_reason' => 'بيعت']);
        $this->assertSame('1000.000', self::totals($this->built('2026-04-01', '2026-04-30'), 'balance')['مجموعُ الأصول']);
        $this->joined($this->group, $c[0], '2026-06-01');
        $now = $this->built();
        $this->sound($now);
        $this->assertSame(['1500.000', '300.000'], [self::totals($now, 'balance')['مجموعُ الأصول'], $now['minority']['equity']]);
        // وفبرايرُ كما كان
        $this->assertSame('1460.000', self::totals($this->built('2026-02-01', '2026-02-28'), 'balance')['مجموعُ الأصول']);
        $html = (string) $this->actingAs($this->owner)->get('/company-groups/' . $this->group->id . '/entries?from=2026-06&to=2026-06')->assertOk()->getContent();
        $this->assertStringContainsString('خرج من هذه الفترة مع شركته', $html);
    }

    /** شراءٌ ثانٍ بقيده: الأوّلُ لا يُحسب معه، ولكلِّ فترةٍ قيدُها */
    public function test_each_purchase_has_its_own_entry(): void
    {
        $f = [$a, $b, $c] = $this->three('carried');
        $lines = fn (array $x, string $v) => [['equity', $x[0], $v, '0'], ['asset_cash', $a[0], '0', $v]];
        $jan = ['2026-01-01', '2026-01-31'];
        $this->groupEntry('investment', $lines($b, '100'), $f, $jan, true, $b[0], 'نخيل');
        $this->groupEntry('investment', $lines($c, '200'), $f, $jan, true, $c[0], 'جبال');
        CompanyGroupMember::query()->where('group_id', $this->group->id)->where('company_id', $c[0]->id)->sole()->update(['to_day' => '2026-03-31', 'ended_at' => now(), 'ended_by' => $this->owner->id, 'end_reason' => 'بيعت']);
        $this->joined($this->group, $c[0], '2026-06-01');
        $this->assertStringContainsString('لا قيدَ مجموعةٍ يستبعده', implode('|', self::why($this->built())));
        $this->groupEntry('investment', $lines($c, '250'), $f, ['2026-06-01', '2026-06-30'], true, $c[0], 'جبال ثانيةً');
        $at = fn (string $from, string $to) => self::totals($this->built($from, $to), 'balance')['مجموعُ الأصول'];
        $this->assertSame(['1150.000', '1200.000'], [$at('2026-06-01', '2026-06-30'), $at('2026-02-01', '2026-02-28')]);
    }

    /** قيدُ أبريل عن شركةٍ دخلت في يونيو ليس من قوائم الربع كما ليس من قوائم أبريل */
    public function test_an_entry_of_days_before_a_company_joined_is_not_its(): void
    {
        $f = [$a, $b, $c] = $this->three();
        CompanyGroupMember::query()->where('group_id', $this->group->id)->where('company_id', $c[0]->id)->sole()->update(['withdrawn_at' => now(), 'withdrawn_by' => $this->owner->id]);
        $this->joined($this->group, $c[0], '2026-06-01');
        $this->groupEntry('unrealised', [['income', $c[0], '30', '0'], ['asset_current', $b[0], '0', '30']], $f, ['2026-04-01', '2026-04-30']);
        foreach ([['2026-04-01', '2026-04-30'], ['2026-04-01', '2026-06-30'], ['2026-06-01', '2026-06-30']] as [$from, $to]) {
            $x = $this->built($from, $to);
            $this->sound($x);
            $this->assertSame([], $x['entries'], $from . $to);
        }
    }

    /** ما حُمل من قيدٍ بين عضوين يبقى على من حمل ربحَه، والبضاعةُ وحدَها لا تنقل نصيباً */
    public function test_a_carried_entry_and_one_of_balances_only(): void
    {
        $f = [$a, $b, $c] = $this->three();
        $this->groupEntry('unrealised', [['income', $b[0], '40', '0'], ['asset_current', $c[0], '0', '40']], $f, ['2026-04-01', '2026-04-30']);
        $this->groupEntry('intercompany', [['liability_payable', $b[0], '70', '0'], ['asset_receivable', $c[0], '0', '70']], $f, title: 'دينٌ بينهما');
        $x = $this->built();
        $this->sound($x);
        // 100 + 200 = 300، ناقص 40 × 20٪
        $this->assertSame(['0.000', '292.000'], [$x['minority']['profit'], $x['minority']['equity']]);
    }

    /** شهرةُ شراء جبال من شأن الأمّ، وما دفعته نخيل في جبال ينقص صافيَ أصول نخيل */
    public function test_a_purchase_is_the_groups_own_affair_and_a_holder_is_without_what_it_paid(): void
    {
        $f = [$a, $b, $c] = $this->three();
        $this->groupEntry('investment', [['equity', $c[0], '300', '0'], ['asset_non_current', $c[0], '50', '0'], ['asset_cash', $b[0], '0', '350']], $f, ['2026-01-01', '2026-01-31'], true, $c[0]);
        $x = $this->built();
        $this->sound($x);
        // نخيل (500 − 350) × 20٪ = 30، وجبال 500 × 40٪ = 200
        $of = array_column($x['minority']['companies'], 'equity', 'company');
        $this->assertSame(['30.000', '200.000'], [$of[$b[0]->id], $of[$c[0]->id]]);
    }

    /** توزيعٌ من جبال إلى نخيل: يخرج من ربح نخيل، ولا يتغيّر صافي أصول واحدةٍ منهما، في فترته وبعدها */
    public function test_a_dividend_between_two_members_moves_no_net_worth(): void
    {
        $f = [$a, $b, $c] = $this->three();
        $this->book($c, '2026-05-10', [[6, '100', '0'], [1, '0', '100']]);
        $this->book($b, '2026-05-10', [[1, '100', '0'], [11, '0', '100']]);
        $this->groupEntry('intercompany', [['income_other', $b[0], '100', '0'], ['equity', $c[0], '0', '100']], $f, ['2026-05-01', '2026-05-31']);
        foreach ([['2026-05-01', '2026-05-31'], ['2026-06-01', '2026-06-30']] as [$from, $to]) {
            $x = $this->built($from, $to);
            $this->sound($x);
            // نخيل 600 × ٢٠٪، وجبال 400 × ٤٠٪
            $this->assertSame(['0.000', '280.000'], [$x['minority']['profit'], $x['minority']['equity']]);
        }
    }

    /** ملكيّةٌ لا يقول القيدُ لمن هي، وبين الشركات غيرُ مسيطرين: لا تُحسب للأمِّ بصمت */
    public function test_equity_that_names_nobody_stops_where_others_share(): void
    {
        $f = [$a, $b] = $this->three();
        $this->groupEntry('other', [['equity', null, '10', '0'], ['asset_cash', $b[0], '0', '6'], ['asset_cash', $a[0], '0', '4']], $f);
        $this->assertStringContainsString('لا يقول لأيِّ شركةٍ', implode('|', self::why($this->built())));
    }

    /** شركةٌ دخلت في آخر ربع السنة الماضية: إيرادُ شهرٍ بجانب إيرادِ ثلاثةٍ ليس نموّاً */
    public function test_growth_is_not_said_where_a_company_was_in_for_part_of_the_months(): void
    {
        $was = ['period' => ['from' => '2025-04-01'], 'members' => [['company' => 'a', 'from' => '2025-04-01'], ['company' => 'b', 'from' => '2025-06-01']]];
        $now = ['period' => ['from' => '2026-04-01'], 'members' => [['company' => 'a', 'from' => '2026-04-01'], ['company' => 'b', 'from' => '2026-04-01']]];
        $this->assertSame([['a'], ['a', 'b']], [GroupComparison::whole($was), GroupComparison::whole($now)]);
        $this->assertSame([true, false, false], array_map(fn (string $k) => GroupComparison::isAlike($k, $now, $was), ['a', 'b', 'total']));
        $this->assertSame([true, true], array_map(fn (string $k) => GroupComparison::isAlike($k, $now, $now), ['b', 'total']));
    }
}
