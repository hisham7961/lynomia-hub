<?php

namespace Tests\Feature\AskHub;

use App\Models\KpiDef;
use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Ask\AskTools;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\MetricRegistry;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Tests\Feature\Metrics\MirrorFixture;
use Tests\Feature\Strategy\AsksOfSections;

/** C-028: «كيف تُحسب؟» جوابُها التعريفُ نفسُه الذي تعرضه الشاشة، لما يقرؤه السائلُ وحدَه */
class MetricGuideTest extends AskReadyCase
{
    use AsksOfSections, MirrorFixture {
        AsksOfSections::seedCore insteadof MirrorFixture;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-31 09:00');
        $this->co = $this->alpha;
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, (string) $this->co->id, true, 'تجربة');
        $this->src = $this->source($this->co, 'KWD');
        $this->synced($this->src);
        $this->booksOn();
        KpiDef::create(['name' => 'عدد المهام', 'good' => 'down', 'sort' => 1, 'formula' => ['a' => ['agg' => 'count', 'module' => 'tasks'], 'combine' => 'none']]);
        KpiDef::create(['name' => 'متوسط الرواتب', 'good' => 'down', 'sort' => 2, 'formula' => ['a' => ['agg' => 'avg', 'module' => 'hr', 'col' => 'salary'], 'combine' => 'none']]);
    }

    /** @param array<string, mixed> $r @return list<string> */
    private static function names(array $r): array
    {
        return array_column($r['rows'], 'name');
    }

    public function test_التعريفُ_نفسُه_ولا_رقمَ_فيه(): void
    {
        $u = $this->asks(['fin', 'entries', 'accounts2']);
        $r = $this->reads('hub_metric_guide', $u);
        $by = array_column($r['rows'], 'means', 'name');
        $this->assertSame(MetricRegistry::get(MetricRegistry::INVOICED)->definition, $by['صافي المبيعات المفوترة']);
        $this->assertSame(Books::NAMES['profit'][1], $by['الربح في الدفاتر']);
        $this->assertSame([], $r['measured']);
        $this->assertSame(['التحصيل'], self::names($this->reads('hub_metric_guide', $u, ['find' => 'واردة من العملاء'])));
        $none = $this->reads('hub_metric_guide', $u, ['find' => 'معدل الاحتراق']);
        $this->assertSame([], $none['rows']);
        $this->assertStringContainsString('لا تعرّفه من عندك', $none['note']);
        $this->assertNotContains('عدد المهام', self::names($r), 'مؤشراتُ المركز لمن يفتحه');
    }

    public function test_مؤشرُ_المركز_لمن_يتابعه_وما_لا_يراه_لا_يُذكر(): void
    {
        $u = $this->asks(['tasks'], role: ['flags' => [AskPolicy::FLAG => 1, 'opsAnalytics' => 1]]);
        $r = $this->reads('hub_metric_guide', $u);
        $this->assertSame(['عدد المهام'], self::names($r));
        $old = $this->saved($u, $this->says('hub_metric_guide', $u, 'يعدّ المهام كلَّها.'));
        $this->assertTrue($this->kept($u, $old));
        $u->role->update(['matrix' => ['okrs' => ['v' => 1]]]);
        $this->assertFalse($this->kept($u, $old));
    }

    public function test_من_لا_يقرأ_رقماً_لا_يُعرض_عليه_تعريفُه(): void
    {
        $this->assertFalse($this->offers('hub_metric_guide', $this->asks(['tasks'])));
        $this->assertFalse(AskTools::run('hub_metric_guide', [], $this->asks(['fin'], [$this->beta->id]))['ok']);
        $sales = $this->asks(['fin']);
        $this->assertNotContains('الربح في الدفاتر', self::names($this->reads('hub_metric_guide', $sales)));
        $u = $this->asks(['fin', 'entries', 'accounts2']);
        $old = $this->saved($u, $this->says('hub_metric_guide', $u, 'هو إيرادُ الدفاتر ناقصَ التكلفة والمصروفات.'));
        $this->assertTrue($this->kept($u, $old));
        $u->role->update(['matrix' => ['fin' => ['v' => 1]]]);
        $this->assertFalse($this->kept(User::findOrFail($u->id), $old));
    }
}
