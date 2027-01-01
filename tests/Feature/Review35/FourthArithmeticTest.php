<?php

namespace Tests\Feature\Review35;

use App\Support\Group\Entries;
use Tests\TestCase;

/** الجولةُ الرابعة: القيدُ الواحد يجمع أموراً، والبرهانُ بعد القيود لا يردّ صحيحاً */
class FourthArithmeticTest extends TestCase
{
    use ReviewWorld;

    /**
     * نخيل: للأمِّ ٨٠٪. جبال: لنخيل ٧٥٪ ولعمرو ٢٥٪، فللأمِّ منها ٦٠٪ ولغيرهم ٤٠٪. ولكلٍّ 500.
     * ربحت نخيل 50 وجبال 200، ووزّعت جبال 100 في آخر يونيو: 75 لنخيل في الطريق.
     * قيدٌ واحد: التوزيعُ في الطريق 75، وربحٌ لم يتحقّق 10 باعته نخيل للأمّ، ومصروفٌ مستحقٌّ على جبال 8، ونقلٌ 29 بين بندين عندها.
     *
     *   الربح: 50 + 200 − 10 − 8 = 232. ولغيرهم (50 − 10) × ٢٠٪ + (200 − 8) × ٤٠٪ = 8 + 76.8 = 84.8
     *   صافي نخيل 550 + 75 − 10 = 615 × ٢٠٪ = 123، وصافي جبال 600 − 8 = 592 × ٤٠٪ = 236.8. لغيرهم 359.8
     *   الأصول: 500 + 550 + 600 + 75 − 10 = 1715. وللأمِّ 1707 − 359.8 = 1347.2
     */
    public function test_a_dividend_in_transit_an_adjustment_and_a_part_owned_company_in_one_entry(): void
    {
        $this->bootGroup();
        $f = [$a, $b, $c] = [$this->firm('أمّ خالد', closed: '2026-07-31'), $this->firm('نخيل', closed: '2026-07-31'), $this->firm('جبال', closed: '2026-07-31')];
        $this->owns($b[2], 'كيان أمّ خالد', '80', $a[2]);
        $this->owns($b[2], 'زيد', '20');
        $this->owns($c[2], 'كيان نخيل', '75', $b[2]);
        $this->owns($c[2], 'عمرو', '25');
        $this->policy($this->grouped('ساحل', $a[0], [$b[0], $c[0]]), $f);
        foreach ($f as $x) $this->book($x, '2026-01-02', [[1, '500', '0'], [6, '0', '500']]);
        $this->book($b, '2026-06-05', [[1, '50', '0'], [4, '0', '50']]);
        $this->book($c, '2026-06-05', [[1, '200', '0'], [4, '0', '200']]);
        $this->book($c, '2026-06-30', [[6, '100', '0'], [1, '0', '100']]);
        $this->groupEntry('other', [
            ['income', $b[0], '10', '0'], ['asset_cash', $b[0], '75', '0'], ['liability_payable', $c[0], '0', '8'], ['asset_receivable', $c[0], '29', '0'],
            ['asset_current', $a[0], '0', '10'], ['equity', $c[0], '0', '75'], ['expense', $c[0], '8', '0'], ['asset_current', $c[0], '0', '29'],
        ], $f, title: 'كلُّها');
        $x = $this->built();
        $this->sound($x);
        $b2 = self::totals($x, 'balance');
        $this->assertSame(['232.000', '84.800', '359.800', '1715.000', '1347.200'], [self::totals($x, 'income')['ربحُ الفترة'], $x['minority']['profit'], $x['minority']['equity'], $b2['مجموعُ الأصول'], $b2['منه لملّاك الأمّ']]);
        // وفي يوليو يبقى أثرُه ولا يُعاد في الربح
        $july = $this->built('2026-07-01', '2026-07-31');
        $this->sound($july);
        $this->assertSame(['0.000', '359.800'], [$july['minority']['profit'], $july['minority']['equity']]);
    }

    /**
     * نخيل: للأمِّ ٨٠٪. جبال: للأمِّ ٥٠٪ ولنخيل ٤٠٪ ولعمرو ١٠٪، فلغيرهم ١٨٪. وزّعت جبال 100: وصل نخيل 40، وللأمِّ 50 في الطريق.
     * وتحقّق ربحُ ثلاث بضائعَ باعتها نخيل للأمِّ من قبل: 4 و3 و3. ومصروفٌ على جبال 8، ونقلٌ 29 عندها. أربعةَ عشرَ سطراً.
     *
     *   صافي نخيل 500 + 50 + 40 + 10 = 600 × ٢٠٪ = 120، وصافي جبال 592 × ١٨٪ = 106.56. لغيرهم 226.56، في قيدٍ أو في قيود
     */
    public function test_an_entry_of_fourteen_lines_is_what_it_is_in_several(): void
    {
        $this->bootGroup();
        $f = [$a, $b, $c] = [$this->firm('أمّ خالد'), $this->firm('نخيل'), $this->firm('جبال')];
        $this->owns($b[2], 'كيان أمّ خالد', '80', $a[2]);
        $this->owns($b[2], 'زيد', '20');
        $this->owns($c[2], 'كيان أمّ خالد', '50', $a[2]);
        $this->owns($c[2], 'كيان نخيل', '40', $b[2]);
        $this->owns($c[2], 'عمرو', '10');
        $this->policy($this->grouped('ساحل', $a[0], [$b[0], $c[0]]), $f);
        foreach ($f as $x) $this->book($x, '2026-01-02', [[1, '500', '0'], [6, '0', '500']]);
        $this->book($b, '2026-06-05', [[1, '50', '0'], [4, '0', '50']]);
        $this->book($b, '2026-06-30', [[1, '40', '0'], [11, '0', '40']]);
        $this->book($c, '2026-06-05', [[1, '200', '0'], [4, '0', '200']]);
        $this->book($c, '2026-06-30', [[6, '100', '0'], [1, '0', '100']]);
        $matters = [
            'وصل' => [['income_other', $b[0], '40', '0'], ['equity', $c[0], '0', '40']],
            'في الطريق' => [['asset_cash', $a[0], '50', '0'], ['equity', $c[0], '0', '50']],
            'تحقّق' => [['asset_current', $a[0], '4', '0'], ['expense_direct_cost', $b[0], '0', '4'], ['asset_current', $a[0], '3', '0'], ['expense_direct_cost', $b[0], '0', '3'], ['asset_current', $a[0], '3', '0'], ['expense_direct_cost', $b[0], '0', '3']],
            'مصروف' => [['expense', $c[0], '8', '0'], ['liability_payable', $c[0], '0', '8']],
            'نقل' => [['asset_receivable', $c[0], '29', '0'], ['asset_current', $c[0], '0', '29']],
        ];
        $made = [];
        foreach ($matters as $title => $lines) $made[] = $this->groupEntry('other', $lines, $f, title: $title);
        $apart = $this->built();
        $this->sound($apart);
        $this->assertSame(['46.560', '226.560'], [$apart['minority']['profit'], $apart['minority']['equity']]);
        foreach ($made as $e) Entries::withdraw($this->owner, $this->group, (string) $e->id, 'تُجمع');
        $this->groupEntry('other', array_merge(...array_values($matters)), $f, title: 'استبعاداتُ يونيو');
        $one = $this->built();
        // إمّا الرقمُ نفسُه وإمّا لا رقم
        if ($one['minority'] !== null) $this->assertSame(['46.560', '226.560'], [$one['minority']['profit'], $one['minority']['equity']]);
        else $this->assertNotSame([], self::why($one));
    }

    /** توزيعٌ 80 وربحٌ 80 في قيد: يقف، ويُقال ماذا يُفعل، وبه تكتمل: صافي نخيل 450 ناقص 80 */
    public function test_an_entry_that_reads_two_ways_stops_and_writing_it_apart_completes_the_run(): void
    {
        $this->bootGroup();
        $f = [$a, $b] = [$this->firm('أمّ خالد'), $this->firm('نخيل')];
        $this->owns($b[2], 'كيان أمّ خالد', '80', $a[2]);
        $this->owns($b[2], 'زيد', '20');
        $this->policy($this->grouped('ساحل', $a[0], [$b[0]]), $f);
        foreach ($f as $x) $this->book($x, '2026-01-02', [[1, '500', '0'], [6, '0', '500']]);
        $this->book($b, '2026-06-05', [[1, '50', '0'], [4, '0', '50']]);
        $this->book($b, '2026-06-10', [[6, '100', '0'], [1, '0', '100']]);
        $this->book($a, '2026-06-10', [[1, '80', '0'], [11, '0', '80']]);
        $one = [['income_other', $a[0], '80', '0'], ['equity', $b[0], '0', '80']];
        $two = [['income', $b[0], '80', '0'], ['asset_current', $a[0], '0', '80']];
        $e = $this->groupEntry('other', [...$one, ...$two], $f, title: 'الاثنان معاً');
        $x = $this->built();
        $this->assertNull($x['minority']);
        $this->assertCount(1, $x['problems']);
        $this->assertSame('«الاثنان معاً»', $x['problems'][0]['private']);
        $url = '/company-groups/' . $this->group->id . '/statement?from=2026-06&to=2026-06';
        $this->actingAs($this->owner)->get($url)->assertOk()->assertSee('اكتب كلَّ أمرٍ في قيد')->assertSee('الاثنان معاً');
        Entries::withdraw($this->owner, $this->group, (string) $e->id, 'يُفصلان');
        $this->groupEntry('intercompany', $one, $f, title: 'التوزيع');
        $this->groupEntry('unrealised', $two, $f, title: 'البضاعة');
        $x = $this->built();
        $this->sound($x);
        $this->assertSame(['-6.000', '74.000'], [$x['minority']['profit'], $x['minority']['equity']]);
    }

    /** أسعارٌ وكسورٌ ونسبٌ وخسائرُ تفوق رأسَ المال، بعملاتِ عرضٍ من ٣ منازل ومنزلتين وبلا منازل: لا تُردّ صحيحة */
    public function test_the_proof_never_refuses_a_sound_run(): void
    {
        $negative = 0;
        foreach ([['KWD', '0.0813457', 'average', 'joined'], ['BHD', '0.1003391', 'closing', 'closing'], ['USD', '0.2666611', 'average', 'joined'], ['JPY', '39.871357', 'average', 'closing']] as $n => [$into, $rate, $flow, $equity]) {
            mt_srand(350 + $n);
            if ($n > 0) {
                $this->tearDown();
                $this->setUp();
            }
            $this->bootGroup();
            $f = [$a, $b, $c] = [$this->firm('أمّ خالد', 'SAR'), $this->firm('نخيل', 'SAR'), $this->firm('جبال', 'KWD')];
            $this->owns($b[2], 'كيان أمّ خالد', '66.67', $a[2]);
            $this->owns($b[2], 'زيد', '33.33');
            $this->owns($c[2], 'كيان أمّ خالد', '12.5', $a[2]);
            $this->owns($c[2], 'كيان نخيل', '71.43', $b[2]);
            $this->owns($c[2], 'عمرو', '16.07');
            $g = $this->grouped('ساحل', $a[0], [$b[0]]);
            $this->joined($g, $c[0], '2026-04-17');
            $this->policy($g, $f, $flow, $equity, 'none', $into);
            foreach (['2026-01-01' => 0, '2026-04-01' => 1, '2026-04-17' => 3, '2026-05-01' => 2, '2026-05-20' => 5, '2026-06-01' => 1, '2026-06-19' => 7, '2026-06-30' => 4] as $d => $k) {
                $this->rate('SAR', $into, (string) round((float) $rate * (1 + $k / 97), 7), $d);
                if ($into !== 'KWD') $this->rate('KWD', $into, (string) round((float) $rate * 12.19 * (1 + $k / 89), 7), $d);
            }
            $v = fn (int $most = 99999) => mt_rand(1, $most) . '.' . mt_rand(10, 99);
            foreach ($f as $x) $this->book($x, '2026-01-02', [[1, $s = $v(3000), '0'], [6, '0', $s]]);
            $ab = $this->known($a, $b);
            $ba = $this->known($b, $a);
            $s = $v();
            $this->book($a, '2026-05-09', [[2, $s, '0', $ab], [4, '0', $s, $ab]]);
            $this->book($b, '2026-05-09', [[5, $s, '0', $ba], [3, '0', $s, $ba]]);   // خسارةٌ تفوق رأسَ المال
            foreach ($f as $x) foreach (['2026-03-03', '2026-04-11', '2026-05-23', '2026-06-07', '2026-06-22'] as $d) {
                $this->book($x, $d, [[5, $s = $v(), '0'], [1, '0', $s]]);
                $this->book($x, $d, [[1, $s = $v(20000), '0'], [4, '0', $s]]);
            }
            $t = fn (int $m) => $into === 'JPY' ? (string) mt_rand(1, $m) : mt_rand(1, $m) . '.' . mt_rand(10, 99);
            [$p, $q, $r] = [$t(900), $t(900), $t(900)];
            $this->groupEntry('other', [['asset_cash', $b[0], $p, '0'], ['equity', $c[0], '0', $p], ['income', $b[0], $q, '0'], ['asset_current', $a[0], '0', $q], ['expense', $c[0], $r, '0'], ['liability_payable', $c[0], '0', $r]], $f, title: 'مخلوط');
            foreach ([['2026-04-01', '2026-06-30'], ['2026-06-01', '2026-06-30']] as [$from, $to]) {
                $x = $this->built($from, $to);
                $this->assertSame([], self::why($x), $into);
                $this->sound($x);
                $negative += str_starts_with($x['minority']['equity'], '-') ? 1 : 0;
            }
        }
        $this->assertGreaterThan(0, $negative, 'لم تفُق خسارةٌ رأسَ المال');
    }
}
