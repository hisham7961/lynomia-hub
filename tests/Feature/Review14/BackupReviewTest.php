<?php

namespace Tests\Feature\Review14;

use App\Support\Platform\Approvals\ApprovalChain;
use App\Support\Platform\ApprovalService;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesApprovals;
use Tests\TestCase;

/** مراجعةٌ مستقلّة للدفعة ١٤ — ما تحفظه النسخةُ الاحتياطية من الطلب. الاختبارُ هنا عيبٌ قائم، ويفشل حتى يُصلَح */
class BackupReviewTest extends TestCase
{
    use MakesApprovals;

    /** @var list<string> */
    private array $made = [];

    protected function tearDown(): void
    {
        foreach ($this->made as $f) @unlink($f);
        parent::tearDown();
    }

    public function test_طلب_متتابع_يعود_من_النسخة_الاحتياطية_بلا_سلسلته_فيعتمده_واحد(): void
    {
        $this->seedCore();
        $this->hubSetting('approval.chain_ordered', '1');
        [$first, $second] = [$this->approver('first@test.local'), $this->approver('second@test.local')];
        $a = $this->workRequest($this->employee, $second, ['chain' => [$first->id, $second->id]]);
        $this->assertSame(403, ApprovalService::decide($a->id, 'approve', $second)->status, 'المقدّمة: الدورُ للأوّل');

        // اسمُ النسخة بدقيقتها، وقد يكتب اختبارٌ قبله في الدقيقة نفسها فلا يزيد عددُ الملفّات: يُسأل عنها باسمها
        $this->travelTo(now()->startOfMinute());
        $this->made = [storage_path('app/backups/hub-' . now()->format('Y-m-d-Hi') . '.json')];
        $this->artisan('hub:backup')->assertExitCode(0);
        $this->assertFileExists($this->made[0]);
        DB::table('approvals')->delete();
        $this->artisan('hub:import', ['file' => $this->made[0]])->assertExitCode(0);
        $back = $a->fresh();
        $this->assertSame([$first->id, $second->id], array_values((array) $back->chain), 'المقدّمة: عاد الطلبُ بمساره');

        $this->actingAs($second);
        ApprovalService::decide($a->id, 'approve', $second);
        $this->assertSame('معلّق', $a->fresh()->status, 'عاد بلا ترتيبه، فاعتمده الثاني وحدَه');
        $this->assertSame((string) $first->id, ApprovalChain::turn($a->fresh()));
    }
}
