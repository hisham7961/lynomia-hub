<?php

namespace Tests\Feature\Review19;

use App\Models\Employee;
use App\Models\PayrollLine;
use App\Models\PayrollRun;
use Tests\Support\HiddenFields\MasksReader;
use Tests\TestCase;

/** ردُّ الأفعال (POST) لا يقول ما حجبته الصفحة */
class WritesByMaskedUserTest extends TestCase
{
    use MasksReader;

    public function test_رفض_خصم_المسير_يفصح_عن_راتب_محجوب(): void
    {
        $this->seedCore();
        $e = Employee::create(['name' => 'موظف أ', 'status' => 'نشط']);
        $run = PayrollRun::create(['name' => 'مسيّر', 'month' => '2026-05', 'month_key' => '2026-05', 'status' => 'مسودة', 'total' => 7391]);
        $l = PayrollLine::create(['run_id' => $run->id, 'emp_id' => $e->id, 'base' => 7391, 'allow' => 0, 'net' => 7391]);
        $u = $this->reader(['payroll' => ['total'], 'hr' => ['salary']]);
        $this->assertShows($this->seenBy($u, "/m/payroll/{$run->id}"), ['7,391'], [], 'صفحةُ المسيّر');

        // خصمٌ بعشرة ملايين: الصافي السالبُ = الراتب − 10,000,000
        $r = $this->actingAs($u)->post("/payroll/{$run->id}/act", ['do' => 'adjust', 'de' => [$l->id => 10000000]]);
        $body = $r->getContent() . json_encode(session()->all(), JSON_UNESCAPED_UNICODE);
        $this->assertSame(7391.0, (float) $l->fresh()->net, 'لا كتابةَ عند الرفض');
        $this->assertShows($body, ['9,992,609'], [], 'رسالةُ الرفض');
    }
}
