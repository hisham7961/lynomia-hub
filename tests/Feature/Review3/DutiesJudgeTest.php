<?php

namespace Tests\Feature\Review3;

use App\Support\Insights\Duties\DutyJudge;
use App\Support\Insights\Duties\WorkDays;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/** مراجعةٌ مستقلّة: الحالةُ والدوريةُ والتقويم. التواريخُ حُسبت باليد خارج الكود */
class DutiesJudgeTest extends TestCase
{
    private function judge(string $today, ?string $due, array $proofs = [], ?int $every = null, string $claim = '', int $lead = 30, ?WorkDays $cal = null): array
    {
        return DutyJudge::judge(['due' => $due, 'every' => $every, 'claim' => $claim, 'lead' => $lead], array_map(fn ($p) => $p + ['stands' => true, 'until' => null, 'on' => $today, 'why' => null], $proofs),
            $cal ?? new WorkDays(), CarbonImmutable::parse($today));
    }

    /** `every_months` عمودٌ جديدٌ فارغٌ في كلِّ سجلٍّ قائم: إيصالٌ عمرُه ثلاث سنواتٍ لا يثبت موعداً قادماً */
    public function test_دليلٌ_قديمٌ_جداً_لا_يثبت_موعداً_قادماً_بلا_دورية(): void
    {
        $this->assertNotSame('ok', $this->judge('2027-03-10', '2027-12-31', [['on' => '2024-01-15']])['state'], 'إيصالُ ٢٠٢٤ جعل موعدَ ٢٠٢٧ «ملتزم»');
    }

    /** نُفّذت الدورتان بدليليهما ولم يُنقل الموعدُ المكتوب */
    public function test_دليلُ_الدورة_التالية_موجودٌ_فلا_يُقال_لا_دليلَ_عليها(): void
    {
        $j = $this->judge('2027-03-10', '2027-01-31', [['on' => '2027-01-30'], ['on' => '2027-02-27']], 1);
        $this->assertNotSame('late', $j['state'], $j['why']);
    }

    /** أسند دليلَ اليوم لالتزامٍ شهريٍّ بقي موعدُه المكتوب من ثلاثة أشهر */
    public function test_دليلُ_اليوم_لا_يترك_الشهريَّ_متأخّراً_بلا_سبب_مفهوم(): void
    {
        $j = $this->judge('2027-03-10', '2026-12-31', [['on' => '2026-12-30'], ['on' => '2027-01-30'], ['on' => '2027-02-27']], 1);
        $this->assertNotSame('late', $j['state'], json_encode($j, JSON_UNESCAPED_UNICODE));
    }

    /** نهايةُ الشهر: ٣١ يناير ← ٢٨ فبراير، والربعيُّ من ٣٠ نوفمبر ← ٢٨ فبراير، و٢٩ فبراير ٢٠٢٨ ← ٢٨ فبراير ٢٠٢٩ */
    public function test_نهايةُ_الشهر_والكبيسة(): void
    {
        $this->assertSame('2027-02-28', $this->judge('2027-02-10', '2027-01-31', [['on' => '2027-01-31']], 1)['deadline']);
        $this->assertSame('2028-02-29', $this->judge('2028-02-10', '2028-01-31', [['on' => '2028-01-31']], 1)['deadline']);
        $this->assertSame('2027-02-28', $this->judge('2026-12-10', '2026-11-30', [['on' => '2026-11-30']], 3)['deadline']);
        $this->assertSame('2029-02-28', $this->judge('2028-03-10', '2028-02-29', [['on' => '2028-02-28']], 12)['deadline']);
    }

    public function test_عطلةٌ_متصلةٌ_بنهاية_الأسبوع_وحدودُ_السنة(): void
    {
        // 2026-12-31 خميس. 2027-01-01 جمعة، 2 سبت، 3 أحد
        $c = fn (string $rule, array $years = [2026 => 'م', 2027 => 'م']) => new WorkDays([5, 6], $rule, ['2026-12-31' => 'ع', '2027-01-03' => 'ع'], $years);
        $this->assertSame('2027-01-04', $c('next')->move('2026-12-31')['day']);
        $this->assertSame('2026-12-30', $c('previous')->move('2027-01-03')['day']);
        $this->assertSame('2027-01-03', $c('none')->move('2027-01-03')['day']);
        $this->assertSame([false, '2026-12-31'], array_values(array_intersect_key($c('next', [2026 => 'م'])->move('2026-12-31'), ['day' => 1, 'certain' => 1])) === ['2026-12-31', false] ? [false, '2026-12-31'] : []);
    }

    /** قاعدةُ «السابق»: الموعدُ الفعليُّ قبل المكتوب، فيتأخّر من يوم العمل السابق */
    public function test_قاعدةُ_السابق_تُقدّم_التأخّر(): void
    {
        $cal = new WorkDays([5, 6], 'previous', [], [2027 => 'م']);
        $this->assertSame('late', $this->judge('2027-04-02', '2027-04-03', [], null, '', 30, $cal)['state']);
        $this->assertSame('none', $this->judge('2027-04-01', '2027-04-03', [], null, '', 30, $cal)['state']);
    }

    /** الموعدُ المنقولُ إلى الأحد لا يُنقص الدورةَ التالية: التالي من المكتوب لا من المنقول */
    public function test_التاليةُ_من_المكتوب_لا_من_المنقول(): void
    {
        $cal = new WorkDays([5, 6], 'next', [], [2027 => 'م']);
        // 2027-04-02 جمعة ← 04-04. بعد شهر: 2027-05-02 أحد
        $this->assertSame('2027-05-02', $this->judge('2027-04-06', '2027-04-02', [['on' => '2027-04-04']], 1, '', 30, $cal)['deadline']);
    }

    /** «مكتمل» بدليلٍ قديمٍ وموعدٍ قادم */
    public function test_معفى_بلا_دليل_لا_يُعدّ_ملتزماً(): void
    {
        $this->assertSame('closed', $this->judge('2027-03-10', '2027-01-01', [], null, 'معفى')['state']);
        $this->assertNotNull($this->judge('2027-03-10', '2027-01-01', [], null, 'معفى')['claim']);
    }
}
