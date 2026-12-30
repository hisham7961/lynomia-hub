<?php

namespace Tests\Feature\Duties;

use App\Support\Insights\Duties\DutyJudge;
use App\Support\Insights\Duties\WorkDays;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/** الحالةُ من الدليل وسريانه وموعده، والموعدُ بقاعدة المالك أو كما كُتب */
class DutyJudgeTest extends TestCase
{
    private const TODAY = '2027-03-10';

    private function judge(?string $due, array $proofs = [], ?int $every = null, string $claim = '', int $lead = 30, ?WorkDays $cal = null): array
    {
        return DutyJudge::judge(['due' => $due, 'every' => $every, 'claim' => $claim, 'lead' => $lead], array_map(fn ($p) => $p + ['stands' => true, 'until' => null, 'on' => self::TODAY, 'why' => null], $proofs), $cal ?? new WorkDays(), CarbonImmutable::parse(self::TODAY));
    }

    public function test_الحالاتُ_الخمس_من_الدليل_لا_من_المكتوب(): void
    {
        $this->assertSame('none', $this->judge('2027-06-30')['state']);
        $this->assertSame('ok', $this->judge('2027-06-30', [['until' => '2027-07-30']])['state']);
        $this->assertSame('soon', $this->judge('2027-03-25', [['until' => '2027-07-30']])['state']);
        $this->assertSame('late', $this->judge('2027-03-01')['state']);
        $this->assertSame('unknown', $this->judge(null)['state']);

        $claimed = $this->judge('2027-06-30', [], null, 'ملتزم');
        $this->assertSame('none', $claimed['state']);
        $this->assertSame('مكتوبٌ «ملتزم» بلا دليلٍ يثبته', $claimed['claim']);
        $this->assertNull($this->judge('2027-06-30', [['until' => '2027-07-30']], null, 'ملتزم')['claim']);
        // دليلٌ سقط لا يُثبت
        $this->assertSame('none', $this->judge('2027-06-30', [['stands' => false, 'why' => 'حُذف الملف']], null, 'ملتزم')['state']);
        $this->assertSame('closed', $this->judge('2027-03-01', [], null, 'معفى')['state']);
    }

    public function test_دليلُ_العام_الماضي_لا_يثبت_هذا_العام(): void
    {
        // سنويٌّ: دليلُ الدورة الماضية يغطّي حتى موعد التالية، ثم لا
        $this->assertSame('ok', $this->judge('2027-09-01', [['on' => '2026-08-20']], 12)['state']);
        $this->assertSame('none', $this->judge('2027-09-01', [['on' => '2025-08-20']], 12)['state']);
        $this->assertSame('late', $this->judge('2027-03-01', [['on' => '2026-03-01']], 12)['state']);
        // دُفع قبل موعده بأيّام: أُنجزت، والتاليةُ بعد دورة
        $done = $this->judge('2027-03-01', [['on' => '2027-02-25']], 12);
        $this->assertSame(['ok', '2028-03-01'], [$done['state'], $done['deadline']]);
        // وفات موعدُ دليلٍ بلا موعدٍ مكتوب
        $this->assertSame('late', $this->judge(null, [['stands' => false, 'until' => '2027-02-01', 'why' => 'انتهت']])['state']);
        // دليلٌ ينتهي قبل الموعد هو الموعدُ الأقرب
        $this->assertSame(['soon', '2027-03-20'], array_values(array_intersect_key($this->judge('2027-12-01', [['until' => '2027-03-20']]), ['state' => 1, 'deadline' => 1])));
        // شهريٌّ لا يبقى «قريباً» طول شهره
        $this->assertSame('ok', $this->judge('2027-04-01', [['on' => '2027-03-02']], 1)['state']);
    }

    public function test_الموعدُ_في_عطلةٍ_ينتقل_بقاعدة_المالك_وحدَها_ولا_يُجزم_بلا_قائمة(): void
    {
        $off = ['2027-02-25' => 'اليوم الوطني'];
        $years = [2027 => 'منشورٌ رسميّ'];
        $this->assertSame(['2027-02-25', false, true], array_values(array_slice((new WorkDays([5, 6], null, $off, $years))->move('2027-02-25'), 0, 3)));
        // الخميسُ عطلة، والجمعةُ والسبتُ نهايةُ الأسبوع ⇒ الأحد
        $next = (new WorkDays([5, 6], 'next', $off, $years))->move('2027-02-25');
        $this->assertSame(['2027-02-28', true], [$next['day'], $next['moved']]);
        $this->assertStringContainsString('اليوم الوطني', $next['why']);
        $this->assertSame('2027-02-24', (new WorkDays([5, 6], 'previous', $off, $years))->move('2027-02-27')['day']);
        // سنةٌ لم تُعلن: يبقى في يومه ويُقال لماذا
        $x = (new WorkDays([5, 6], 'next', $off, []))->move('2027-02-25');
        $this->assertSame(['2027-02-25', false, false], [$x['day'], $x['moved'], $x['certain']]);
        $this->assertStringContainsString('2027', $x['why']);
        $this->assertFalse((new WorkDays(null, 'next', [], $years))->move('2027-02-25')['certain']);
        // قائمةٌ كلُّها عطلٌ لا تدور بلا نهاية
        $all = [];
        for ($i = 0; $i < 60; $i++) $all[CarbonImmutable::parse('2027-02-01')->addDays($i)->toDateString()] = 'س';
        $this->assertFalse((new WorkDays([5, 6], 'next', $all, $years))->move('2027-02-01')['moved']);
        $this->assertSame('2027-04-04', $this->judge('2027-04-02', [], null, '', 30, new WorkDays([5, 6], 'next', [], $years))['deadline']);
    }
}
