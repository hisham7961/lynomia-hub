<?php

namespace Tests\Feature\AiHub;

use App\Models\EmployeePerformanceReport;
use App\Models\ReportDigest;
use App\Models\Task;
use App\Support\Ai\Brief\ExecBrief;
use App\Support\Ai\Reports\EmployeePerformance;
use App\Support\Ai\Reports\ProjectReportDigest;
use App\Support\Ai\Routing\AiPurposes;
use Illuminate\Support\Facades\Http;
use Tests\Feature\AskHub\LiteLlmFixtures;

/** (C-062) الملخّصُ المجدول لا يُدفع له نداءٌ ثانٍ: ما نقصه يكتبه الخادمُ تحته، ولا يعود إلى النموذج. ولا يُسأل عن سند فعل. ورقمٌ لا يوجد في البيانات ولا يُحسب منها يُسمّى (C-045) */
class SummaryNotesTest extends AiGuardCase
{
    private const REPORTS = [['n' => 1, 'member' => '[P1]', 'hours' => 6.5, 'done' => 'راجعت عرضاً بقيمة 1250 د.ك'], ['n' => 2, 'member' => '[P2]', 'hours' => 4, 'done' => 'أنهيت الواجهة']];

    private const BAD = 'تم توقيع العقد بقيمة 1250، وبقي 41 بنداً.';

    private const NOTES = ['أرقام لم نجدها في البيانات ولا تُحسب منها: 41.', 'مبالغ كُتبت بلا عملتها: 1250 (د.ك).'];

    /** @param array<string, mixed> $json */
    private function replies(array $json): void
    {
        $this->answers(fn () => Http::response(LiteLlmFixtures::answer((string) json_encode($json, JSON_UNESCAPED_UNICODE), LiteLlmFixtures::usage())));
    }

    private function seen(string $html): void
    {
        foreach (self::NOTES as $note) $this->assertStringContainsString('تنبيه من Hub</span> ' . $note, $html);
    }

    public function test_ملخّصُ_تقارير_المشروع(): void
    {
        $this->replies(['overview' => 'المشروع يتقدم.', 'achievements' => [self::BAD], 'notes' => ['كلُّ شيءٍ سليم']]);
        $r = ProjectReportDigest::ask($this->trip(AiPurposes::DIGEST), [], self::REPORTS);
        $this->assertSame(self::NOTES, $r['sections']['notes'], 'وما كتبه النموذجُ في المفتاح نفسِه لا يُقبل');
        $this->seen(view('reports._digest_body', ['digest' => new ReportDigest(['sections' => $r['sections'], 'members' => []]), 'masked' => false])->render());

        // الجولةُ التالية: التنبيهُ لا يعود إلى النموذج، والسليمُ بلا تنبيه
        $this->replies(['overview' => 'رُوجع عرضٌ بقيمة 1,250 د.ك في 10.5 ساعة عمل.', 'achievements' => []]);
        $next = ProjectReportDigest::ask($this->trip(AiPurposes::DIGEST), $r['sections'], self::REPORTS);
        $this->assertArrayNotHasKey('notes', $next['sections']);
        $sent = (string) $this->sent[0]['messages'][1]['content'];
        $this->assertStringContainsString('المشروع يتقدم', $sent);
        $this->assertStringNotContainsString('بلا عملتها', $sent);
    }

    public function test_رقمٌ_لا_يوجد_في_التقارير_يُسمّى_ولا_يصير_معلوماً_في_الجولة_التالية(): void
    {
        $this->replies(['overview' => 'وصل 7300 زائر، والعرض بقيمة 1250 د.ك.', 'achievements' => [], 'next' => ['الوصول إلى 9000 زائر']]);
        $r = ProjectReportDigest::ask($this->trip(AiPurposes::DIGEST), [], self::REPORTS);
        $this->assertSame(['أرقام لم نجدها في البيانات ولا تُحسب منها: 7300.'], $r['sections']['notes'], 'والمقترحُ ليس ادّعاء');
        $next = ProjectReportDigest::ask($this->trip(AiPurposes::DIGEST), $r['sections'], self::REPORTS);
        $this->assertSame($r['sections']['notes'], $next['sections']['notes']);

        $this->replies(['summary' => 'التزامه 64%.', 'recommendations' => ['ارفع التزامه إلى 95%']]);
        $p = EmployeePerformance::ask($this->trip(AiPurposes::PERFORMANCE), ['reports' => ['compliance_pct' => 90.5]], self::REPORTS);
        $this->assertSame(['أرقام لم نجدها في البيانات ولا تُحسب منها: 64%.'], $p['narrative']['notes']);
    }

    public function test_تقريرُ_الأداء(): void
    {
        $facts = ['attendance' => ['present' => 19, 'absent' => 2], 'reports' => ['compliance_pct' => 90.5]];
        $this->replies(['summary' => 'حضر 19 يوماً وغاب يومين، والتزامه 90.5%.', 'improve' => [self::BAD]]);
        $r = EmployeePerformance::ask($this->trip(AiPurposes::PERFORMANCE), $facts, self::REPORTS);
        $this->assertSame(self::NOTES, $r['narrative']['notes']);

        $row = new EmployeePerformanceReport(['period' => '2026-09', 'period_kind' => 'month', 'narrative' => $r['narrative'], 'facts' => [], 'status' => 'ok']);
        $this->seen(view('reports._performance_body', ['pf' => ['row' => $row, 'rows' => [$row], 'masked' => false, 'enabled' => true, 'why' => null, 'projects' => []], 'emp' => (object) ['name' => 'س'], 'pfAction' => '#'])->render());

        $this->replies(['summary' => 'حضر 19 يوماً.', 'improve' => []]);
        $this->assertArrayNotHasKey('notes', EmployeePerformance::ask($this->trip(AiPurposes::PERFORMANCE), $facts, self::REPORTS)['narrative']);
    }

    /** وفي موجز الأسبوع لكلِّ بندٍ ما يخصّه، وبندٌ بلا تنبيهٍ وراءه يُقال */
    public function test_موجزُ_الأسبوع(): void
    {
        $clean = ['n' => 1, 'title' => 'راجع الميزانية', 'why' => 'تنتهي الدورة قريباً', 'decision' => 'وافق أو عدّل'];
        $this->replies(['items' => [['n' => 1, 'title' => 'الدفعة', 'why' => 'المبلغ 4250 متأخر', 'decision' => 'ادفع'], ['n' => null, 'title' => 'العقد', 'why' => 'تم توقيع العقد', 'decision' => 'قرّر'],
            ['n' => null, 'title' => 'البنود', 'why' => 'بقي 7741 بنداً', 'decision' => 'قرّر'], $clean]]);
        $this->hubSetting('reports.project_digest_profile', 'general');
        Task::create(['title' => 'دفعة المورد 4250 د.ك', 'status' => 'جديدة', 'due' => now()->subDays(40)->toDateString(), 'assignee_id' => $this->owner->id]);
        $this->assertNull(ExecBrief::build($this->owner)['code']);
        $items = (array) json_decode((string) ExecBrief::latest($this->owner)?->items, true);
        $this->assertSame(['لا تنبيه وراء هذا البند، فتحقق منه قبل القرار.'], $items[1]['notes']);
        $this->assertStringContainsString('sev', (string) $this->sent[0]['messages'][1]['content'], 'وفي الموجز تنبيهٌ يُحال إليه');
        $this->assertSame(['مبالغ كُتبت بلا عملتها: 4250 (د.ك).'], $items[0]['notes']);
        $this->assertCount(2, $items, 'رقمٌ لم يُرسل إليه بلا تنبيهٍ وراءه يسقط، وتنبيهٌ ذُكر لا يُكرَّر');
        $this->actingAs($this->owner)->get(route('ai.brief'))->assertOk()->assertSee('لا تنبيه وراء هذا البند، فتحقق منه قبل القرار.');

        $this->replies(['items' => [$clean]]);
        ExecBrief::build($this->owner);
        $this->assertSame([], json_decode((string) ExecBrief::latest($this->owner)?->items, true)[0]['notes']);
    }
}
