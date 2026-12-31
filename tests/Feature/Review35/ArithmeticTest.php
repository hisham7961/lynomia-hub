<?php

namespace Tests\Feature\Review35;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Tests\TestCase;

/** حسابٌ مستقلٌّ على الورق، ثم يُقابَل بما يخرجه النظام */
class ArithmeticTest extends TestCase
{
    use ReviewWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGroup();
    }

    /** أ تملك ب 80%، وب تملك ج 60%، وأ تملك د 100%. ج خاسرة. قرضٌ من أ إلى ب، وخدمةٌ من د إلى ج */
    public function test_a_chain_with_a_loss_a_loan_and_minorities(): void
    {
        $f = [$a, $b, $c, $d] = [$this->firm('أمّ سالم'), $this->firm('بناء'), $this->firm('جبال'), $this->firm('دروب')];
        $this->owns($b[2], 'كيان أمّ سالم', '80', $a[2]); $this->owns($b[2], 'زيد', '20');
        $this->owns($c[2], 'كيان بناء', '60', $b[2]); $this->owns($c[2], 'عمرو', '40');
        $this->owns($d[2], 'كيان أمّ سالم', '100', $a[2]);
        $g = $this->grouped('ساحل', $a[0], [$b[0], $c[0], $d[0]]);
        [$ab, $ba, $dc, $cd] = [$this->known($a, $b), $this->known($b, $a), $this->known($d, $c), $this->known($c, $d)];
        // أ: مال 2000 = نقد 1200 + استثمار ب 400 + استثمار د 300 + قرض ب 100
        $this->book($a, '2026-01-02', [[1, '1200', '0'], [7, '700', '0'], [7, '100', '0', $ab], [6, '0', '2000']]);
        // ب: مال 500 + قرض 100 = نقد 480 + استثمار ج 120. ربحُ يونيو 200
        $this->book($b, '2026-01-02', [[1, '480', '0'], [7, '120', '0'], [8, '0', '100', $ba], [6, '0', '500']]);
        $this->book($b, '2026-06-10', [[1, '200', '0'], [4, '0', '200']]);
        // ج: مال 200 نقد. خسارةُ يونيو 90 منها 30 لد
        $this->book($c, '2026-01-02', [[1, '200', '0'], [6, '0', '200']]);
        $this->book($c, '2026-06-10', [[5, '60', '0'], [1, '0', '60']]);
        $this->book($c, '2026-06-11', [[5, '30', '0', $cd], [3, '0', '30', $cd]]);
        // د: مال 300، إيرادُ 30 من ج
        $this->book($d, '2026-01-02', [[1, '300', '0'], [6, '0', '300']]);
        $this->book($d, '2026-06-11', [[2, '30', '0', $dc], [4, '0', '30', $dc]]);
        $this->policy($g, $f, said: 'carried');
        $this->groupEntry('investment', [['equity', $b[0], '400', '0'], ['asset_non_current', $a[0], '0', '400']], $f, standing: true, subject: $b[0]);
        $this->groupEntry('investment', [['equity', $c[0], '120', '0'], ['asset_non_current', $b[0], '0', '120']], $f, standing: true, subject: $c[0]);
        $this->groupEntry('investment', [['equity', $d[0], '300', '0'], ['asset_non_current', $a[0], '0', '300']], $f, standing: true, subject: $d[0]);
        $x = $this->built();
        $this->sound($x);
        // نقد 1200+680+140+300 = 2320، ولا أصلَ غيرُه، ولا التزام
        $this->assertSame('2320.000', self::totals($x, 'balance')['مجموعُ الأصول']);
        $this->assertSame('0.000', self::totals($x, 'balance')['مجموعُ الالتزامات']);
        $this->assertSame(['140.000', '200.000'], [self::totals($x, 'income')['ربحُ الفترة'], self::totals($x, 'income')['مجموعُ الإيرادات']]);
        // غيرُ المسيطرين: ب 20% من 200 = 40، وج 52% من −90 = −46.8
        $this->assertSame('-6.800', $x['minority']['profit']);
        // صافي ج 110 وصافي ب بلا استثمارها 580: 57.2 + 116
        $this->assertSame('173.200', $x['minority']['equity']);
    }

    /** سعودية 60%: متوسّطُ يونيو من سعرين، وفرقُ الترجمة على الورق */
    public function test_two_currencies_by_hand(): void
    {
        [$a, $b] = [$this->firm('أمّ خالد'), $this->firm('نخيل', 'SAR')];
        $this->owns($b[2], 'كيان أمّ خالد', '60', $a[2]); $this->owns($b[2], 'زيد', '40');
        $g = $this->grouped('ساحل', $a[0], [$b[0]]);
        [$ab, $ba] = [$this->known($a, $b), $this->known($b, $a)];
        foreach ([['0.081234', '2026-01-01'], ['0.082', '2026-05-31'], ['0.0831', '2026-06-16']] as [$r, $d]) $this->rate('SAR', 'KWD', $r, $d);
        $this->book($a, '2026-01-02', [[1, '1000', '0'], [6, '0', '1000']]);
        $this->book($a, '2026-06-05', [[2, '25', '0', $ab], [4, '0', '25', $ab]]);
        $this->book($b, '2026-01-02', [[1, '12345.67', '0'], [6, '0', '12345.67']]);
        $this->book($b, '2026-06-05', [[5, '301.50', '0', $ba], [3, '0', '301.50', $ba]]);
        $this->book($b, '2026-06-20', [[1, '7777.77', '0'], [4, '0', '7777.77']]);
        $this->policy($g, [$a, $b]);
        $x = $this->built();
        $this->sound($x);
        $z = fn (string $v) => (string) BigDecimal::of($v)->toScale(3, RoundingMode::HalfUp);
        $avg = '0.08255';   // ١٥ يوماً بكلٍّ منهما
        $m = fn (string $p, string $q) => BigDecimal::of($p)->multipliedBy($q);
        $of = [];
        foreach ($x['lines'] as $l) $of[$l['key']] = $l['cells'][(string) $b[0]->id] ?? '0.000';
        $this->assertSame([$z((string) $m('20123.44', '0.0831')), $z((string) $m('-301.50', '0.0831')), $z((string) $m('-12345.67', '0.081234')), $z((string) $m('-7777.77', $avg)), $z((string) $m('301.50', $avg))], [$of['asset_cash'], $of['liability_payable'], $of['equity'], $of['income'], $of['expense']]);
        $gap = $m('-12345.67', '0.001866')->plus($m('-7476.27', '0.00055'));
        $this->assertSame($z((string) $gap), $of['translation']);
        // دَينُ أ عند ب 25 وفي دفتر ب 25.055 (سعرُ الإقفال) وإيرادُها 25 مقابل 24.889
        $by = collect($x['matches'])->keyBy('what');
        $this->assertSame(['25.000', '-0.055'], [$by['owed']['agreed'], $by['owed']['left']]);
        $this->assertSame(['24.889', '-0.111'], [$by['trade']['agreed'], $by['trade']['left']]);
        $this->assertSame($z((string) $m('7476.27', $avg)->multipliedBy('0.4')), $x['minority']['profit']);
        $this->assertSame($z((string) $m('19821.94', '0.0831')->multipliedBy('0.4')), $x['minority']['equity']);
    }

    /** في منتصف يونيو بيعت 20% من ب: ربحُ ما قبلها 80% وما بعدها 60%. الأصلُ يقسمه (Working/DayByDay) */
    public function test_a_share_that_changed_inside_the_period_is_not_applied_to_all_of_it_in_silence(): void
    {
        [$a, $b] = [$this->firm('أمّ خالد'), $this->firm('نخيل')];
        foreach ([['80', '20', '2025-01-01', '2026-06-20'], ['60', '40', '2026-06-21', null]] as [$p, $q, $from, $to]) {
            $this->owns($b[2], 'كيان أمّ خالد', $p, $a[2], [], $from, $to);
            $this->owns($b[2], 'زيد', $q, null, [], $from, $to);
        }
        $g = $this->grouped('ساحل', $a[0], [$b[0]]);
        $this->book($a, '2026-01-02', [[1, '1000', '0'], [6, '0', '1000']]);
        $this->book($b, '2026-06-10', [[1, '1000', '0'], [4, '0', '1000']]);   // كلُّه قبل البيع
        $this->policy($g, [$a, $b]);
        $x = $this->built();
        if (self::why($x) !== []) {   // إيقافُه بسببه مقبولٌ أيضاً
            $this->assertNull($x['minority']);

            return;
        }
        $this->assertSame('200.000', $x['minority']['profit'], 'ربحٌ كُسب كلُّه وغيرُ المسيطرين يملكون 20%');
    }

    /** ربحٌ في المخزون كُتب قيدُه عن يونيو. قوائمُ أبريل–يونيو تتجاهله ولا تقول */
    public function test_a_group_entry_inside_a_longer_period_is_in_it_or_is_named(): void
    {
        $f = [$a, $b] = [$this->firm('أمّ خالد'), $this->firm('نخيل')];
        $this->owns($b[2], 'كيان أمّ خالد', '100', $a[2]);
        $g = $this->grouped('ساحل', $a[0], [$b[0]]);
        $this->book($a, '2026-06-05', [[1, '100', '0'], [4, '0', '100']]);
        $this->book($b, '2026-01-05', [[1, '100', '0'], [6, '0', '100']]);
        $this->policy($g, $f);
        $this->groupEntry('unrealised', [['income', $a[0], '40', '0'], ['asset_cash', $b[0], '0', '40']], $f, title: 'ربحٌ في المخزون');
        $this->assertSame('60.000', self::totals($this->built(), 'income')['ربحُ الفترة']);
        $q = $this->built('2026-04-01', '2026-06-30');
        $this->assertTrue($q['problems'] !== [] || self::totals($q, 'income')['ربحُ الفترة'] === '60.000', 'الربعُ مكتملٌ وربحُه ' . self::totals($q, 'income')['ربحُ الفترة'] . ' بلا كلمة');
    }

    /** قيدُ استثمار ب في ج بلا شركةٍ على سطره: نصيبُ غير المسيطرين في ب يُعدّ على أصلٍ استُبعد */
    public function test_an_elimination_that_does_not_say_whose_asset_it_is_does_not_misstate_the_minority_in_silence(): void
    {
        $f = [$a, $b, $c] = [$this->firm('أمّ خالد'), $this->firm('نخيل'), $this->firm('جبال')];
        $this->owns($b[2], 'كيان أمّ خالد', '80', $a[2]); $this->owns($b[2], 'زيد', '20');
        $this->owns($c[2], 'كيان نخيل', '60', $b[2]); $this->owns($c[2], 'عمرو', '40');
        $g = $this->grouped('ساحل', $a[0], [$b[0], $c[0]]);
        $this->book($a, '2026-01-02', [[1, '600', '0'], [7, '400', '0'], [6, '0', '1000']]);
        $this->book($b, '2026-01-02', [[1, '380', '0'], [7, '120', '0'], [6, '0', '500']]);
        $this->book($c, '2026-01-02', [[1, '200', '0'], [6, '0', '200']]);
        $this->policy($g, $f, said: 'carried');
        $this->groupEntry('investment', [['equity', $b[0], '400', '0'], ['asset_non_current', $a[0], '0', '400']], $f, standing: true, subject: $b[0]);
        $this->groupEntry('investment', [['equity', null, '120', '0'], ['asset_non_current', null, '0', '120']], $f, standing: true, subject: $c[0]);
        $x = $this->built();
        // ب: 20% من 380 = 76، وج: 52% من 200 = 104
        $this->assertTrue($x['problems'] !== [] || $x['minority']['equity'] === '180.000', 'خرج ' . ($x['minority']['equity'] ?? '—') . ' والصوابُ 180.000');
    }

    /** ربحُ يونيو المعتمدُ تُرجم بمتوسّطه. وفي يوليو يُترجم الربحُ نفسُه بسعر يوم الدخول، والفرقُ يُنقل إلى فروق الترجمة */
    public function test_what_was_earned_keeps_the_rate_it_was_earned_at(): void
    {
        $this->travelTo('2026-08-10 09:00');
        [$a, $b] = [$this->firm('أمّ خالد', closed: '2026-07-31'), $this->firm('نخيل', 'SAR', '2026-07-31')];
        $this->owns($b[2], 'كيان أمّ خالد', '100', $a[2]);
        $g = $this->grouped('ساحل', $a[0], [$b[0]]);
        foreach ([['0.0700', '2026-01-01'], ['0.0800', '2026-06-01'], ['0.0800', '2026-07-01']] as [$r, $d]) $this->rate('SAR', 'KWD', $r, $d);
        $this->book($a, '2026-01-02', [[1, '1000', '0'], [6, '0', '1000']]);
        $this->book($b, '2026-06-05', [[1, '10000', '0'], [4, '0', '10000']]);
        $this->policy($g, [$a, $b]);
        $june = self::totals($this->built(), 'income')['ربحُ الفترة'];
        $this->assertSame('800.000', $june);
        $this->assertSame($june, self::totals($this->built('2026-07-01', '2026-07-31'), 'balance')['نتائجُ ما قبل الفترة']);
    }

    /** توزيعُ أرباح: في دفتر أ إيراد، وفي ب من حقوق الملكيّة. لا يُستبعد من نفسه، ويُقال */
    public function test_a_dividend_between_members_is_named_and_an_entry_takes_it_out(): void
    {
        $f = [$a, $b] = [$this->firm('أمّ خالد'), $this->firm('نخيل')];
        $this->owns($b[2], 'كيان أمّ خالد', '80', $a[2]); $this->owns($b[2], 'زيد', '20');
        $g = $this->grouped('ساحل', $a[0], [$b[0]]);
        [$ab, $ba] = [$this->known($a, $b), $this->known($b, $a)];
        $this->book($b, '2026-01-02', [[1, '500', '0'], [6, '0', '500']]);
        $this->book($b, '2026-06-10', [[6, '80', '0', $ba], [6, '20', '0'], [3, '0', '80', $ba], [1, '0', '20']]);
        $this->book($a, '2026-06-10', [[2, '80', '0', $ab], [11, '0', '80', $ab]]);
        $this->policy($g, $f);
        $x = $this->built();
        $this->sound($x);
        $this->assertSame('-80.000', collect($x['matches'])->firstWhere('what', 'trade')['left']);
        $this->assertTrue(\App\Support\Group\Runs::hasUnmatched($x));
        $this->groupEntry('intercompany', [['income_other', $a[0], '80', '0'], ['equity', $b[0], '0', '80']], $f);
        $x = $this->built();
        $this->sound($x);
        $this->assertSame(['0.000', '0.000', '80.000'], [self::totals($x, 'income')['ربحُ الفترة'], $x['minority']['profit'], $x['minority']['equity']]);   // 20% من 400
    }

    /** مجموعاتٌ عشوائيّة: ما يخرج يُقابَل بجمعٍ كُتب هنا من جديد */
    public function test_random_groups_always_add_up(): void
    {
        mt_srand(3535);
        foreach (['2025-12-31' => '0.0811', '2026-02-10' => '0.0823', '2026-05-31' => '0.0817', '2026-06-13' => '0.0829'] as $d => $r) $this->rate('SAR', 'KWD', $r, $d);
        foreach (['2025-12-31' => '0.3011', '2026-05-31' => '0.3077', '2026-06-22' => '0.3099'] as $d => $r) $this->rate('USD', 'KWD', $r, $d);
        $rates = ['KWD' => ['1', '1', '1'], 'SAR' => ['0.0829', (string) BigDecimal::of('0.0817')->multipliedBy(12)->plus(BigDecimal::of('0.0829')->multipliedBy(18))->dividedBy(30, 12, RoundingMode::HalfUp), '0.0811'],
            'USD' => ['0.3099', (string) BigDecimal::of('0.3077')->multipliedBy(21)->plus(BigDecimal::of('0.3099')->multipliedBy(9))->dividedBy(30, 12, RoundingMode::HalfUp), '0.3011']];
        for ($round = 0; $round < 6; $round++) {
            $n = mt_rand(2, 5);
            $f = $share = $cur = [];
            for ($i = 0; $i < $n; $i++) $f[] = $this->firm("ش{$round}ق{$i}خ", $cur[] = $i === 0 ? 'KWD' : ['KWD', 'SAR', 'USD'][mt_rand(0, 2)]);
            $share[0] = BigDecimal::of(100);
            for ($i = 1; $i < $n; $i++) {
                [$p, $by] = [mt_rand(5100, 10000), mt_rand(0, $i - 1)];
                $p = (string) BigDecimal::of($p)->dividedByExact(100);
                $this->owns($f[$i][2], 'مالك', $p, $f[$by][2]);
                if ($p !== '100.00' && ! BigDecimal::of($p)->isEqualTo(100)) $this->owns($f[$i][2], 'غيرُه', (string) BigDecimal::of(100)->minus($p));
                $share[$i] = $share[$by]->multipliedBy($p)->dividedByExact(100);
            }
            $g = $this->grouped("عشوائيّة {$round}", $f[0][0], array_map(fn ($x) => $x[0], array_slice($f, 1)));
            $who = [];
            foreach ($f as $i => $x) foreach ($f as $j => $y) if ($i !== $j) $who[$i][$j] = $this->known($x, $y);
            // حسابٌ ⇒ [قبل، في الفترة]، وما بينها
            $own = $mut = [];
            for ($i = 0; $i < $n; $i++) for ($k = 0; $k < 14; $k++) {
                [$x, $y] = [mt_rand(1, 11), mt_rand(1, 11)];
                $res = [4, 5, 9, 11];
                if ($x === $y || ($x === 6 && in_array($y, $res, true)) || ($y === 6 && in_array($x, $res, true))) continue;   // دخلٌ مقابلَ حقوق ملكيّة قيدُ إقفال
                $v = (string) BigDecimal::ofUnscaledValue(mt_rand(1, 99999999), $cur[$i] === 'KWD' ? 3 : 2);
                $in = mt_rand(0, 1);
                $j = mt_rand(0, 2) === 0 ? ($i + mt_rand(1, $n - 1)) % $n : null;
                $this->book($f[$i], $in ? '2026-06-' . sprintf('%02d', mt_rand(1, 30)) : '2026-0' . mt_rand(1, 5) . '-15', [[$x, $v, '0', $j === null ? null : $who[$i][$j]], [$y, '0', $v]]);
                $own[$i][$x][$in] = ($own[$i][$x][$in] ?? BigDecimal::zero())->plus($v);
                $own[$i][$y][$in] = ($own[$i][$y][$in] ?? BigDecimal::zero())->minus($v);
                if ($j !== null) $mut[$i][$j][$x][$in] = ($mut[$i][$j][$x][$in] ?? BigDecimal::zero())->plus($v);
            }
            $this->policy($g, $f);
            $c = $this->built();
            $this->sound($c);
            $kind = fn (int $x) => self::CHART[$x][1];
            $group = ['income' => [4, 11], 'cost' => [5, 9], 'assets' => [1, 2, 7, 10], 'liabilities' => [3, 8]];
            $r3 = fn (BigDecimal $v) => $v->toScale(3, RoundingMode::HalfUp);
            $sum = array_fill_keys(array_keys($group), BigDecimal::zero());
            $mine = [BigDecimal::zero(), BigDecimal::zero()];
            for ($i = 0; $i < $n; $i++) {
                [$close, $avg] = $rates[$cur[$i]];
                [$p, $net] = [BigDecimal::zero(), BigDecimal::zero()];
                foreach ($group as $w => $some) foreach ($some as $x) {
                    $o = $own[$i][$x] ?? [];
                    $v = $w === 'income' || $w === 'cost' ? $r3(($o[1] ?? BigDecimal::zero())->multipliedBy($avg)) : $r3(($o[0] ?? BigDecimal::zero())->plus($o[1] ?? 0)->multipliedBy($close));
                    $sum[$w] = $sum[$w]->plus($v);
                    if ($w === 'income' || $w === 'cost') $p = $p->minus($v); else $net = $net->plus($v);
                }
                if ($i > 0) foreach ([$p, $net] as $q => $v) $mine[$q] = $mine[$q]->plus($r3($v->multipliedBy(BigDecimal::of(100)->minus($share[$i]))->dividedBy(100, 12, RoundingMode::HalfUp)));
            }
            // المستبعَد: أصغرُ الجانبين متى تعاكسا
            $side = function (int $i, int $j, string $w) use ($mut, $rates, $cur, $group, $r3): BigDecimal {
                $s = BigDecimal::zero();
                foreach ($group[$w] as $x) {
                    $o = $mut[$i][$j][$x] ?? [];
                    $s = $s->plus($w === 'income' || $w === 'cost' ? $r3(($o[1] ?? BigDecimal::zero())->multipliedBy($rates[$cur[$i]][1])) : $r3(($o[0] ?? BigDecimal::zero())->plus($o[1] ?? 0)->multipliedBy($rates[$cur[$i]][0])));
                }

                return $s;
            };
            for ($i = 0; $i < $n; $i++) for ($j = 0; $j < $n; $j++) if ($i !== $j) foreach ([['assets', 'liabilities'], ['income', 'cost']] as [$w, $z]) {
                [$x, $y] = [$side($i, $j, $w), $side($j, $i, $z)];
                if ($x->getSign() * $y->getSign() >= 0) continue;
                $t = BigDecimal::min($x->abs(), $y->abs());
                $sum[$w] = $sum[$w]->plus($x->isPositive() ? $t->negated() : $t);
                $sum[$z] = $sum[$z]->plus($y->isPositive() ? $t->negated() : $t);
            }
            $inc = self::totals($c, 'income');
            $bal = self::totals($c, 'balance');
            $this->assertSame([(string) $sum['income']->negated()->toScale(3), (string) $sum['income']->negated()->minus($sum['cost'])->toScale(3), (string) $sum['assets']->toScale(3), (string) $sum['liabilities']->negated()->toScale(3), (string) $mine[0]->toScale(3), (string) $mine[1]->toScale(3)],
                [$inc['مجموعُ الإيرادات'], $inc['ربحُ الفترة'], $bal['مجموعُ الأصول'], $bal['مجموعُ الالتزامات'], $c['minority']['profit'], $c['minority']['equity']], "الجولة {$round}");
        }
    }
}
