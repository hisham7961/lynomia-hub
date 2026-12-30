<?php

namespace Tests\Feature;

use App\Models\Flow;
use App\Models\FlowRun;
use App\Models\Task;
use App\Support\Platform\FlowMonitor;
use App\Support\Platform\FlowRunner;
use Tests\TestCase;

/**
 * W1 (docs/ux-transformation/01-gap-analysis.md): فشلُ إجراءِ المسار كان يُبتلع إلى سجلّ الأخطاء
 * ولا يظهر في شاشة المسارات — مسارٌ معطوبٌ بمظهر السليم.
 */
class FlowRunLogTest extends TestCase
{
    private function flow(array $actions, array $extra = []): Flow
    {
        return Flow::create(['name' => 'مسار الاختبار', 'module' => 'tasks', 'event' => 'created',
                             'actions' => $actions, 'enabled' => true, 'runs' => 0] + $extra);
    }

    public function test_success_partial_and_failure_are_each_recorded_and_visible(): void
    {
        $this->seedCore();
        $this->actingAs($this->owner);
        $good = $this->flow([['type' => 'notify', 'to' => 'owners', 'text' => 'مهمة: {title}']]);
        $task = Task::create(['title' => 'اختبار']);

        FlowRunner::run('created', 'tasks', $task);
        $run = FlowRun::where('flow_id', $good->id)->orderByDesc('id')->first();
        $this->assertNotNull($run, 'التشغيلُ الناجح يُسجَّل');
        $this->assertSame('ok', $run->status);
        $this->assertSame((string) $task->id, $run->record_id);

        // إجراءٌ يرمي: إنشاءُ المهمة يفشل، والإشعارُ بعده ينجح
        $bad = $this->flow([['type' => 'task', 'text' => 'قنبلة'],
                            ['type' => 'notify', 'to' => 'owners', 'text' => 'بعد الفشل']], ['name' => 'مسار جزئيّ']);
        Task::creating(function ($t) { if ($t->title === 'قنبلة') throw new \RuntimeException('تعذّر الاتصال password=abc123'); });
        FlowRunner::run('created', 'tasks', $task);
        $run = FlowRun::where('flow_id', $bad->id)->orderByDesc('id')->first();
        $this->assertSame('partial', $run->status, 'فشل إجراءٌ ونجح آخر ⇒ جزئيّ لا ناجح');
        $this->assertFalse($run->steps[0]['ok']);
        $this->assertTrue($run->steps[1]['ok']);
        $this->assertStringNotContainsString('abc123', json_encode($run->steps), 'السببُ يمرّ بالمُنقّح — لا سرَّ في السجل');

        $html = $this->get('/admin/flows')->assertOk()->getContent();
        $this->assertStringContainsString('class="runs"', $html, 'نبضُ التشغيل ظاهرٌ في الشاشة');
        $this->assertStringContainsString('class="tc-track', $html, 'خريطةُ المسار ظاهرة');
        $this->assertStringContainsString('مسارات تعثّرت', $html);
    }

    public function test_recent_is_bounded_per_flow_and_oldest_first(): void
    {
        $this->seedCore();
        $f = $this->flow([]);
        for ($i = 0; $i < 25; $i++) FlowMonitor::record($f, 'tasks', "r$i", 'created', [['type' => 'notify', 'ok' => $i !== 24]], 1);
        $r = FlowMonitor::recent([$f->id], 20)[$f->id];
        $this->assertCount(20, $r);
        $this->assertSame('failed', $r->last()->status, 'الأحدثُ آخراً');
        $this->assertSame(1, FlowMonitor::daily()['failed']);
    }

    public function test_run_log_is_monitor_only(): void
    {
        $this->seedCore();
        $f = $this->flow([]);
        $this->actingAs($this->employee)->get('/admin/flows/' . $f->id . '/runs')->assertForbidden();
        $this->actingAs($this->owner)->get('/admin/flows/' . $f->id . '/runs')->assertOk()->assertSee('مسار الاختبار');
    }

    public function test_old_runs_are_pruned(): void
    {
        $this->seedCore();
        $f = $this->flow([]);
        FlowMonitor::record($f, 'tasks', 'x', 'created', [['type' => 'notify', 'ok' => true]], 1);
        FlowRun::query()->update(['created_at' => now()->subDays(200)]);
        $this->assertSame(1, FlowMonitor::prune(90));
    }
}
