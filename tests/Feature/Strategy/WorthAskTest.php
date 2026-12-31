<?php

namespace Tests\Feature\Strategy;

use App\Models\Task;
use App\Support\Ai\Ask\AskPipeline;
use App\Support\Ai\Ask\AskTools;
use App\Support\Insights\Strategy\SectionAccess;
use Tests\Feature\AskHub\AskReadyCase;

/** «ماذا أفادتنا التحسينات؟»: المتوقَّعُ والمقيسُ والمصدَّقُ ثلاثةٌ لا تُجمع، وغيرُ المعلوم لا يصير صفراً */
class WorthAskTest extends AskReadyCase
{
    use AsksOfSections, WorthFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootWorth();
    }

    public function test_المتوقَّعُ_والمقيسُ_والمصدَّق(): void
    {
        $i = $this->measured();
        $this->attests($i, null, ['amount' => '45', 'note' => 'ربعُه من عرضٍ آخر']);
        $this->improve(['name' => 'ينتظر', 'record' => Task::create(['title' => 'لم تبدأ', 'company_id' => $this->co->id, 'status' => 'جديدة'])->id, 'expected' => null, 'note' => null]);
        $u = $this->asks(['okrs', 'tasks', 'fin']);
        $r = $this->reads('hub_improvements', $u);
        $this->assertSame([['صفحةُ دفعٍ أقصر', 'صُدِّقت قيمتُه', 'أفضل بـ90.000 د.ك', 'أفضل بـ60.000 د.ك', 'أفضل بـ45.000 د.ك'], ['ينتظر', 'ينتظر التنفيذ', null, null, null]],
            array_map(fn ($x) => [$x['improvement'], $x['stage'], $x['expected'], $x['measured'], $x['attested']], $r['rows']));
        $this->assertSame(['90', '60', '45'], array_slice(array_values(self::figures($r)), 2));
        $this->assertSame(['KWD', ['from' => '2026-07-11', 'to' => '2026-08-09'], '2026-08-09', 'الآن'], [$r['measured'][3]['currency'], $r['measured'][3]['period'], $r['measured'][3]['as_of'], $r['measured'][2]['as_of']]);
        $say = fn (string $a) => (string) ($this->says('hub_improvements', $u, $a)['answer'] ?? '');
        $this->assertStringContainsString('45', $say('صُدِّق من أثر صفحة الدفع 45 د.ك.'));
        $this->assertStringNotContainsString('195', $say('الأثر كله 195 د.ك.'), 'لا مجموعَ لما لا يُجمع');
    }

    /** وما ننتظره إن قاله النموذجُ حاصلاً قيل إنه متوقَّع، ولو كان آخرَ القائمة */
    public function test_المتوقَّعُ_لا_يُنشر_حاصلاً(): void
    {
        $this->measured();
        foreach (range(1, 12) as $n) $this->improve(['name' => "تحسين {$n}", 'record' => Task::create(['title' => "مهمة {$n}", 'company_id' => $this->co->id, 'status' => 'جديدة'])->id, 'expected' => (string) (1000 + $n)]);
        $u = $this->asks(['okrs', 'tasks', 'fin']);
        $said = fn (string $a) => (string) $this->says('hub_improvements', $u, $a)['answer'];
        $all = implode('، ', [...array_map(fn (int $n) => sprintf('1,0%02d.000', $n), range(1, 12)), '90.000']);
        $this->assertStringEndsWith(AskPipeline::EXPECTED . "{$all}.", $said("ربحنا {$all} د.ك."));
        $this->assertStringNotContainsString(AskPipeline::EXPECTED, $said("المتوقَّعُ {$all} د.ك."));
        $this->assertStringNotContainsString(AskPipeline::EXPECTED, $said('ربحنا من صفحة الدفع 60.000 د.ك.'), 'قيس');
    }

    public function test_من_لا_يقرأ_المقياسَ_لا_يصله_رقمه(): void
    {
        $this->measured();
        $u = $this->asks(['okrs', 'tasks']);
        $this->assertTrue($this->kept($u, $this->saved($u, $this->says('hub_improvements', $u, 'قيس تحسينٌ واحد.'))), 'جوابُه بلا رقمٍ يبقى له');
        $r = $this->reads('hub_improvements', $u);
        $this->assertSame([null, null, null, 'مقياسُه لا يظهر لحساب السائل'], [$r['rows'][0]['gauge'], $r['rows'][0]['expected'], $r['rows'][0]['measured'], $r['rows'][0]['why_no_numbers']]);
        foreach (['90', '60.000', 'المبيعات المؤكدة'] as $no) $this->assertStringNotContainsString($no, self::raw($r), $no);
        // ولا يقرأ المهامَّ: لا يعرف أن هناك تحسيناً
        $r = $this->reads('hub_improvements', $this->asks(['okrs', 'fin']));
        $this->assertSame([[], []], [$r['rows'], $r['measured']]);
    }

    public function test_لمن_يقرأ_القسمَ_الآن_وحدَه(): void
    {
        $this->measured();
        $u = $this->asks(['okrs', 'tasks', 'fin']);
        $far = $this->company('شركة باء');
        $this->assertTrue($this->offers('hub_improvements', $u));
        foreach ([$this->asks(['tasks', 'fin']), $this->asks(['okrs', 'tasks', 'fin'], [$far->id]), $this->asks(['okrs', 'tasks'], role: ['scope' => 'proj'])] as $no) $this->assertFalse($this->offers('hub_improvements', $no));
        $old = $this->saved($u, $this->says('hub_improvements', $u, 'قيس من أثر صفحة الدفع 60 د.ك.'));
        $this->assertTrue($this->kept($u, $old));
        // سُحبت منه المبيعات: مقياسُ التحسين لم يعد له، والمهمةُ ما زالت
        $u->role->update(['matrix' => ['okrs' => ['v' => 1], 'tasks' => ['v' => 1]]]);
        $this->assertFalse($this->kept($u, $old));
        $u->role->update(['matrix' => ['okrs' => ['v' => 1], 'tasks' => ['v' => 1], 'fin' => ['v' => 1]]]);
        $this->assertTrue($this->kept($u, $old));
        $this->hides($u, 'tasks', 'title');
        $this->assertFalse($this->kept($u, $old), 'اسمُ المهمة في الجواب');
        $u->role->update(['field_rules' => []]);
        $this->assertTrue($this->kept($u, $old));
        $this->task->delete();
        $this->assertFalse($this->kept($u, $old), 'حُذفت المهمة');
        $this->feature(SectionAccess::VALUE, null, false);
        $this->assertFalse(AskTools::run('hub_improvements', [], $u)['ok']);
    }
}
