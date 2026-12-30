<?php

namespace Tests\Feature\Review15;

use App\Support\Ai\Reports\EmployeePerformance;
use App\Support\Ai\Reports\ProjectReportDigest;
use App\Support\Ai\Routing\AiPurposes;
use Illuminate\Support\Facades\Http;
use Tests\Feature\AiHub\AiGuardCase;
use Tests\Feature\AskHub\LiteLlmFixtures;

/** مراجعة C-062: تنبيهُ الخادم تحت ملخّصٍ سليمٍ يقول ما ليس صحيحاً، ولا مفتاحَ يُطفئه */
class QualitySummaryTest extends AiGuardCase
{
    /** @param array<string, mixed> $json */
    private function replies(array $json): void
    {
        $this->answers(fn () => Http::response(LiteLlmFixtures::answer((string) json_encode($json, JSON_UNESCAPED_UNICODE), LiteLlmFixtures::usage())));
    }

    /** الأرقامُ الثلاثةُ مكتوبةٌ في التقرير كما هي، وما تغيّر إلا إعرابُ المعدود وترتيبُ الكلام */
    public function test_رقمٌ_مكتوبٌ_في_التقرير_يُقال_تحت_الملخّص_إننا_لم_نجده(): void
    {
        $this->replies(['overview' => 'تواصل الفريق مع 12 عميلاً، وسُجّل 15 طلباً، وحُلّت التذكرة 55.', 'achievements' => []]);
        $r = ProjectReportDigest::ask($this->trip(AiPurposes::DIGEST), [], [['n' => 1, 'member' => '[P1]', 'done' => 'تواصلت مع 12 عميل وسجلنا 15 طلب وحليت التذكرة رقم 55']]);
        $this->assertSame([], $r['sections']['notes'] ?? []);
    }

    /** «قفلت» و«رسلت» و«كنسلنا» و«خلصت» كلامُ التقارير اليوميّة، والتنبيهُ تحت تقرير أداء من كتبها */
    public function test_عملٌ_كتبه_الموظفُ_بلهجته_يُقال_في_تقرير_أدائه_إنه_بلا_سند(): void
    {
        $this->replies(['summary' => 'أُغلقت تذكرة الدفع، وأُرسل العرض إلى العميل، وأُلغي الطلب القديم.', 'improve' => []]);
        $r = EmployeePerformance::ask($this->trip(AiPurposes::PERFORMANCE), ['attendance' => ['present' => 19]],
            [['n' => 1, 'done' => 'قفلت تذكرة الدفع'], ['n' => 2, 'done' => 'رسلت العرض للعميل'], ['n' => 3, 'done' => 'كنسلنا الطلب القديم']]);
        $this->assertSame([], $r['narrative']['notes'] ?? []);
    }
}
