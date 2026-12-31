<?php

namespace Tests\Feature\Review19;

use App\Models\Client;
use App\Models\Employee;
use App\Models\Project;
use App\Models\ReportDigest;
use Tests\Support\HiddenFields\MasksReader;
use Tests\TestCase;

/** اسمٌ محجوبٌ عن القارئ لا يُبحث به: صندوقُ البحث يجيبه «نعم» أو «لا» حرفاً حرفاً حتى يعرفه */
class SearchByHiddenNameTest extends TestCase
{
    use MasksReader;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
    }

    /** أيفرّق الباب بين اسمٍ موجودٍ واسمٍ لا وجود له؟ */
    private function tells(\App\Models\User $u, string $url, string $real, string $fake): bool
    {
        $page = fn (string $q) => str_replace([$q, rawurlencode($q)], '؟', $this->seenBy($u, $url . rawurlencode($q)));

        return $page($real) !== $page($fake);
    }

    public function test_مركز_التقارير_يجد_الموظف_باسمه_المحجوب(): void
    {
        Employee::create(['name' => 'نورة الكندري', 'status' => 'نشط']);
        $this->assertTrue($this->tells($this->owner, '/reports?q=', 'نورة', 'هيفاء'), 'المالك يبحث بالاسم');
        $u = $this->reader(['hr' => ['name']]);
        $this->assertStringNotContainsString('نورة الكندري', $this->seenBy($u, '/reports'));
        $this->assertFalse($this->tells($u, '/reports?q=', 'نورة', 'هيفاء'), '`/reports?q=` يقول أنّ في الموظفين اسماً محجوباً عن السائل');
    }

    public function test_تقارير_المشاريع_تطبع_اسم_المشروع_المحجوب_وتجده(): void
    {
        $p = Project::create(['name' => 'مشروع الصقر']);
        ReportDigest::create(['project_id' => $p->id, 'sections' => ['overview' => 'نظرة'], 'members' => [], 'reports_count' => 1, 'status' => 'ok', 'generated_at' => now()]);
        $this->assertTrue($this->tells($this->owner, '/reports/projects?q=', 'الصقر', 'العقاب'), 'المالك يبحث بالاسم');
        $u = $this->reader(['projects' => ['name']]);
        $this->assertStringNotContainsString('مشروع الصقر', $this->seenBy($u, "/m/projects/{$p->id}"), 'صفحة المشروع');
        $this->assertFalse($this->tells($u, '/reports/projects?q=', 'الصقر', 'العقاب'), '`/reports/projects?q=` يقول أنّ في المشاريع اسماً محجوباً عن السائل');
        $this->assertFalse(mb_strpos($this->seenBy($u, '/reports/projects'), 'مشروع الصقر'), '`/reports/projects` يطبع اسم المشروع المحجوب');
    }

    public function test_قائمة_الوحدة_تجد_السجل_باسمه_المحجوب(): void
    {
        Client::create(['name' => 'شركة الدانة', 'status' => 'نشط']);
        $this->assertTrue($this->tells($this->owner, '/m/clients?q=', 'الدانة', 'الزمرد'), 'المالك يبحث بالاسم');
        $u = $this->reader(['clients' => ['name']]);
        $this->assertStringNotContainsString('شركة الدانة', $this->seenBy($u, '/m/clients'));
        $this->assertFalse($this->tells($u, '/m/clients?q=', 'الدانة', 'الزمرد'), '`/m/clients?q=` يقول أنّ في العملاء اسماً محجوباً عن السائل');
    }
}
