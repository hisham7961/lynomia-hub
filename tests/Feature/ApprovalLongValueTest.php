<?php

namespace Tests\Feature;

use App\Models\Approval;
use App\Models\Project;
use App\Models\Task;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * **لا يُعتمد ما لم يُعرض.** كانت صفحةُ القرار تطبع من القيمتين أوّلَ ستين حرفاً: وصفٌ تغيّر آخرُه تتطابق خانتاه أمام المعتمِد،
 * ولا سبيلَ في الصفحة إلى الباقي، وزرُّ «اعتماد وتنفيذ» تحتهما.
 */
class ApprovalLongValueTest extends TestCase
{
    private Task $task;

    private string $same;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->hubSetting('approval.rules', 'tasks:e');
        $this->same = str_repeat('بندُ العقد كما هو. ', 45);
        $this->task = Task::create(['title' => 'مهمة', 'status' => 'جديدة', 'description' => $this->same . 'والقيمةُ مئةُ دينار',
            'project_id' => Project::create(['name' => 'مشروع', 'status' => 'قيد التنفيذ'])->id]);
    }

    /** من بابه: موظفٌ يحفظ النموذجَ فيُصفّ طلباً */
    private function ask(array $change): Approval
    {
        $this->actingAs($this->employee)->put(route('m.update', ['tasks', $this->task->id]), $change
            + ['title' => $this->task->title, 'status' => $this->task->status, 'projectId' => $this->task->project_id, 'desc' => $this->task->description]);

        return Approval::query()->where('record_id', $this->task->id)->where('status', 'معلّق')->orderBy('id')->firstOrFail();
    }

    private function page(Approval $a): string
    {
        return html_entity_decode((string) $this->actingAs($this->owner)->get(route('m.show', ['approvals', $a->id]))->assertOk()->getContent());
    }

    public function test_the_whole_of_both_values_is_on_the_page_that_approves_them(): void
    {
        $a = $this->ask(['desc' => $this->same . "والقيمةُ ألفُ دينار\nوالدفعُ مقدَّماً"]);
        $page = $this->page($a);

        $this->assertStringContainsString('اعتماد وتنفيذ', $page, 'المقدّمة: له أن يعتمد من هذه الصفحة');
        $this->assertStringContainsString($this->same . 'والقيمةُ مئةُ دينار', $page, 'الحاليةُ كاملة');
        $this->assertStringContainsString($this->same . "والقيمةُ ألفُ دينار\nوالدفعُ مقدَّماً", str_replace("\r\n", "\n", $page), 'والمطلوبةُ كاملةً بأسطرها');
        // والقرارُ منتظَرٌ منه: تُعرض مفتوحةً، ولا يُترك له أن يضغط قبل أن يعلم أنّ في الطيّ شيئاً
        $this->assertMatchesRegularExpression('/<details\s+open\s*>\s*<summary>[^<]*القيمتان كاملتين/u', $page);

        // وبعد الحسم تبقى تُقرأ، مطويّة
        $this->actingAs($this->owner)->post(route('approvals.reject', $a->id), ['note' => 'القيمةُ عالية']);
        $this->assertSame('مرفوض', $a->fresh()->status);
        $after = $this->page($a);
        $this->assertStringContainsString('والقيمةُ ألفُ دينار', $after);
        $this->assertMatchesRegularExpression('/<details\s*>\s*<summary>[^<]*القيمتان كاملتين/u', $after);
    }

    public function test_short_values_stay_in_their_cells(): void
    {
        $page = $this->page($this->ask(['title' => 'مهمةٌ أخرى']));
        $this->assertStringContainsString('مهمةٌ أخرى', $page);
        $this->assertStringNotContainsString('القيمتان كاملتين', $page);
    }

    /** الحدُّ نفسُه الذي يقصّ عنده الجدول: لا يُقصّ حرفٌ ولا كاملَ تحته */
    public function test_what_the_cell_cuts_is_what_the_fold_shows(): void
    {
        $this->assertStringNotContainsString('القيمتان كاملتين', $this->page($this->ask(['title' => Str::repeat('ب', 60)])));
        Approval::query()->where('record_id', $this->task->id)->delete();
        $page = $this->page($this->ask(['title' => Str::repeat('ب', 60) . 'ت']));
        $this->assertStringContainsString('القيمتان كاملتين', $page);
        $this->assertStringContainsString(Str::repeat('ب', 60) . 'ت', $page);
    }

    public function test_what_is_shown_is_text_not_markup(): void
    {
        $a = $this->ask(['desc' => $this->same . '<script>alert(1)</script>']);
        $raw = (string) $this->actingAs($this->owner)->get(route('m.show', ['approvals', $a->id]))->getContent();
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $raw);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $raw);
    }
}
