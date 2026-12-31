<?php

namespace Tests\Feature\Partials;

use App\Support\Insights\ActionCenter;
use App\Support\Insights\Duties\DutyWatch;
use Tests\Feature\Duties\DutiesFixture;
use Tests\TestCase;

/** التزامٌ حان موعدُه يقوله الراصدُ ويقوله رادارُ المواعيد: سطرٌ واحد، وتأجيلُه يُسكت الاثنين */
class DutyToldOnceTest extends TestCase
{
    use DutiesFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootDuties();
        $this->actingAs($this->owner);
    }

    /** @return list<array<string, mixed>> الأسطرُ التي تذكر الالتزام */
    private function lines(string $title): array
    {
        return array_values(array_filter(ActionCenter::signals(true)['visible'], fn (array $s) => str_contains($s['title'] . implode(' ', array_column($s['also'], 'title')), $title)));
    }

    public function test_سطر_واحد_للمتأخر_وللقريب_وتأجيله_يسكت_الاثنين(): void
    {
        foreach (['رخصة تأخرت' => today()->subDays(3), 'رخصة تقترب' => today()->addDays(4)] as $title => $due) $this->duty(['title' => $title, 'due' => $due->toDateString()]);
        (new DutyWatch())->check($this->co->id);

        foreach (['رخصة تأخرت', 'رخصة تقترب'] as $title) {
            $lines = $this->lines($title);
            $this->assertCount(1, $lines, "«{$title}» قيل " . count($lines) . ' مرّات');
            $this->assertCount(1, $lines[0]['also']);
            $key = collect([$lines[0], ...$lines[0]['also']])->firstWhere('can_act', true)['key'];
            $this->assertTrue(ActionCenter::disposition($key, 'snooze', now()->addDays(5)->toDateString()));
            $this->assertSame([], $this->lines($title), 'أُجّل فعاد من بابه الآخر');
        }
    }

    public function test_التزامان_سطران(): void
    {
        foreach (['الأول', 'الثاني'] as $t) $this->duty(['title' => "رخصة {$t}", 'due' => today()->subDays(3)->toDateString()]);
        (new DutyWatch())->check($this->co->id);
        $this->assertCount(2, $this->lines('رخصة'));
    }

    /** حالةٌ حُفظت قبل أن يُعرف السببُ المشترك لا يعود سطرُها بعد التحديث */
    public function test_ما_أُجل_قبل_التحديث_يبقى_مؤجلا(): void
    {
        foreach (['snooze', 'dismiss'] as $how) {
            $this->duty(['title' => "رخصة {$how}", 'due' => today()->addDays(4)->toDateString()]);
            $of = fn () => array_values(array_filter(ActionCenter::signals(true)['visible'], fn ($s) => str_contains($s['title'], "رخصة {$how}")));
            $this->assertTrue(ActionCenter::disposition($of()[0]['key'], $how, $how === 'snooze' ? now()->addDays(3)->toDateString() : null));
            foreach (\App\Models\SignalState::all() as $s) $s->update(['said' => array_values(array_filter((array) $s->said, fn ($c) => ! str_starts_with($c, 'compliance:')))]);
            $this->assertSame([], $of());
        }
    }
}
