<?php

namespace Tests\Feature\Strategy;

use App\Models\Client;
use App\Models\Company;
use App\Models\Competitor;
use App\Models\Contract;
use App\Models\Employee;
use App\Models\FinDocument;
use App\Models\Project;
use App\Models\Task;
use App\Support\Ai\Brief\BriefSections;
use App\Support\Ai\Brief\ExecBrief;
use App\Support\Insights\CompanyHealth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** E-033: كلُّ رقمٍ في لوحة المدير وفي موجز الأسبوع يفتح سجلَّه، ولا يفتح بابٌ منها فارغاً */
class EveryFigureOpensTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->travelTo('2026-12-20 10:00');
        $co = Company::create(['name_ar' => 'ألِف']);
        $rival = Competitor::create(['name' => 'منافسٌ أول', 'company_id' => $co->id]);
        $a = Client::create(['name' => 'عميلُ ألف', 'company_id' => $co->id, 'stage' => 'تفاوض', 'value' => 900, 'prob' => 50]);
        $b = Client::create(['name' => 'عميلُ باء', 'company_id' => $co->id, 'stage' => 'فوز', 'value' => 300]);
        Client::create(['name' => 'خاسر', 'company_id' => $co->id, 'stage' => 'خسارة', 'value' => 77, 'lost_reason' => 'السعر', 'competitor_id' => $rival->id]);
        Client::create(['name' => 'خاسرٌ بلا سبب', 'company_id' => $co->id, 'stage' => 'خسارة', 'value' => 66]);
        foreach ([[$a, 5000, '2026-12-05'], [$b, 700, '2026-12-06'], [$a, 900, '2026-09-01']] as $i => [$c, $t, $d]) {
            FinDocument::create(['doc_no' => 'ف-' . $i, 'kind' => 'فاتورة مبيعات', 'state' => 'مرسلة', 'date' => $d, 'due' => $d, 'total' => $t, 'client_id' => $c->id, 'partner' => $c->name, 'company_id' => $co->id, 'currency' => 'د.ك']);
        }
        FinDocument::create(['doc_no' => 'م-1', 'kind' => 'فاتورة مشتريات', 'state' => 'مدفوعة', 'date' => '2026-12-04', 'total' => 250, 'company_id' => $co->id, 'currency' => 'د.ك']);
        $p = Project::create(['name' => 'مشروعٌ جارٍ', 'status' => 'قيد التنفيذ', 'company_id' => $co->id, 'budget' => 100, 'cost' => 180]);
        Task::create(['title' => 'مهمّةٌ متأخّرة', 'status' => 'جديدة', 'due' => '2026-12-01', 'project_id' => $p->id, 'company_id' => $co->id]);
        Employee::create(['name' => 'موظّف', 'status' => 'نشط', 'company_id' => $co->id]);
        Contract::create(['title' => 'عقد', 'company_id' => $co->id, 'type' => 'خدمات', 'date_end' => '2026-11-01', 'status' => 'ساري']);
        DB::table('issues')->insert(['id' => (string) Str::uuid(), 'title' => 'عطلٌ حرج', 'severity' => 'حرجة', 'status' => 'مفتوحة', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function dom(string $html): \DOMXPath
    {
        $d = new \DOMDocument();
        @$d->loadHTML('<?xml encoding="utf-8"?>' . $html);

        return new \DOMXPath($d);
    }

    public function test_كلُّ_رقمٍ_في_لوحة_المدير_يفتح_سجلَّه(): void
    {
        $x = $this->dom((string) $this->actingAs($this->owner)->get(route('ceo'))->assertOk()->getContent());
        $c = fn (string $cls) => "contains(concat(' ', normalize-space(@class), ' '), ' {$cls} ')";
        $dz = "//section[{$c('dz')}]";
        $spots = $x->query("{$dz}//dd | {$dz}//li | {$dz}//div[{$c('dz-health')}]/* | {$dz}//p[{$c('dz-say')}] | {$dz}//div[{$c('dlegend')}]/span");
        $seen = 0;
        $urls = [];
        foreach ($spots as $n) {
            if (preg_match('/\d/', (string) $n->textContent) !== 1) continue;
            $links = $x->query('self::a[@href] | .//a[@href]', $n);
            $this->assertGreaterThan(0, $links->length, 'رقمٌ لا يفتح شيئاً: ' . trim((string) preg_replace('/\s+/u', ' ', (string) $n->textContent)));
            foreach ($links as $a) $urls[$a->getAttribute('href')] = true;
            $seen++;
        }
        $this->assertGreaterThan(25, $seen, 'لم تُعرض أرقامٌ تكفي للحكم');
        foreach (array_keys($urls) as $u) $this->get($u)->assertOk();
        $this->get(route('m.index', ['tasks', 'status' => 'جديدة']))->assertOk()->assertSee('مهمّةٌ متأخّرة');
        $this->get(route('m.index', ['tasks', 'status' => 'مكتملة']))->assertOk()->assertDontSee('مهمّةٌ متأخّرة');
        // والمنفصلُ منها يفتح ما عُدّ بعينه
        $this->get(route('m.index', ['clients', 'status' => 'خسارة', 'fl' => [['f' => 'lostReason', 'o' => 'eq', 'v' => 'السعر']]]))->assertOk()->assertSee('خاسر')->assertDontSee('خاسرٌ بلا سبب')->assertDontSee('عميلُ ألف');
        $this->get(route('m.index', ['clients', 'status' => 'خسارة', 'fl' => [['f' => 'lostReason', 'o' => 'empty']]]))->assertOk()->assertSee('خاسرٌ بلا سبب')->assertDontSee('عميلُ ألف');
    }

    public function test_كلُّ_بُعدٍ_في_صحة_الشركة_له_بابُه(): void
    {
        $this->actingAs($this->owner);
        $this->assertSame([], array_diff(array_keys(CompanyHealth::compute(true)), array_keys(CompanyHealth::OPENS)));
    }

    public function test_كلُّ_رقمٍ_في_الموجز_يفتح_سجلَّه(): void
    {
        $this->actingAs($this->owner);
        ExecBrief::build($this->owner);
        $b = ExecBrief::shown($this->owner);
        $this->assertNotNull($b);
        $this->assertNotSame([], $b['sections']);
        $urls = [];
        foreach ($b['items'] as $it) {
            $this->assertNotEmpty($it['url'], $it['title']);
            $urls[] = $it['url'];
        }
        foreach ($b['sections'] as $s) {
            $this->assertNotSame(BriefSections::FAILED, $s['state'], $s['label']);
            $urls[] = $s['url'];
            if ($s['says'] !== null && preg_match('/\d/', $s['says']) === 1) $this->assertTrue($s['url'] !== null || ($s['lines'] !== [] && ! in_array(null, array_column($s['lines'], 'url'), true)), $s['says']);
            foreach ($s['lines'] as $l) {
                $urls[] = $l['url'];
                $this->assertTrue($l['url'] !== null || $s['url'] !== null, $l['text']);
            }
        }
        foreach (array_unique(array_filter($urls)) as $u) $this->get($u)->assertOk();
    }
}
