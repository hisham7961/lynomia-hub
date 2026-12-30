<?php

namespace Tests\Feature\Review3;

use App\Models\Client;
use App\Models\Engagement;
use App\Models\FinDocument;
use App\Models\Project;
use App\Models\Purchase;
use App\Support\Finance\Currency;
use App\Support\Finance\Engagements;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** المراجعة المستقلّة لـv2.635.3 — ربحيةُ الارتباط: محسوبةٌ باليد لكلِّ عملة، والمحوَّلُ يُعلَن */
class MoneyEngagementTest extends TestCase
{
    private Client $client;

    private Engagement $eng;

    protected function setUp(): void
    {
        parent::setUp();
        Currency::flush();
        $this->seedCore();
        $this->client = Client::create(['name' => 'عميل']);
        $this->eng = Engagement::create(['name' => 'ارتباط', 'client_id' => $this->client->id, 'status' => 'نشط', 'revenue' => 9000, 'currency' => 'د.ك']);
    }

    protected function tearDown(): void
    {
        Currency::flush();
        parent::tearDown();
    }

    private function project(string $name): Project
    {
        return Project::create(['name' => $name, 'client_id' => $this->client->id, 'engagement_id' => $this->eng->id]);
    }

    private function fin(Project $p, string $kind, float $total, ?float $paid, string $cur, string $state = 'مرسلة'): void
    {
        FinDocument::create(['doc_no' => 'ME-' . Str::random(8), 'kind' => $kind, 'project_id' => $p->id, 'date' => now()->toDateString(),
            'total' => $total, 'paid' => $paid, 'state' => $state, 'currency' => $cur]);
    }

    private function rate(string $from, float $rate): void
    {
        DB::table('currency_rates')->insert(['id' => (string) Str::uuid(), 'from_cur' => $from, 'to_cur' => 'د.ك', 'rate' => $rate,
            'as_of' => now()->subYear()->toDateString(), 'source' => 'اختبار', 'created_at' => now(), 'updated_at' => now()]);
        Currency::flush();
        Cache::flush();
    }

    /**
     * مشروع أ: فاتورة ١٠٠٠٫٥ د.ك (دُفع ٤٠٠) · مرتجعٌ −١٠٠٫٢٥ · ملغاةٌ ٩٩٩ · شراء ٥٠٫١٢٥ KWD ⇒ إيراد ٩٠٠٫٢٥، تكلفة ٥٠٫١٢٥، صافي ٨٥٠٫١٢٥
     * مشروع ب: فاتورة ٣٠٠٠ دولار (دُفعت) · دفعةٌ واردة ٥٠٠ دولار بلا «مدفوع» · مصروف ٧٠٠ دولار ⇒ ٣٥٠٠ · ٣٥٠٠ · ٧٠٠ · ٢٨٠٠
     */
    public function test_كلُّ_عملةٍ_وحدَها_كما_تُحسب_باليد(): void
    {
        $a = $this->project('أ');
        $this->fin($a, 'فاتورة مبيعات', 1000.5, 400, 'د.ك');
        $this->fin($a, 'فاتورة مبيعات', -100.25, 0, 'KWD');
        $this->fin($a, 'فاتورة مبيعات', 999, 999, 'د.ك', 'ملغاة');
        Purchase::create(['doc_no' => 'PO-1', 'project_id' => $a->id, 'amount' => 50.125, 'currency' => 'KWD', 'status' => 'معتمد', 'date' => now()->toDateString()]);
        $b = $this->project('ب');
        $this->fin($b, 'فاتورة مبيعات', 3000, 3000, 'دولار');
        $this->fin($b, 'دفعة واردة', 500, null, 'USD');
        $this->fin($b, 'مصروف', 700, 0, 'دولار');

        $pl = Engagements::pl($this->eng);
        $pick = fn (string $c) => array_map(fn ($k) => (float) $pl['byCurrency'][$c][$k], ['revenue', 'collected', 'cost', 'net']);
        $this->assertSame([900.25, 400.0, 50.125, 850.125], $pick('د.ك'));
        $this->assertSame([3500.0, 3500.0, 700.0, 2800.0], $pick('دولار'));
        $this->assertNull($pl['profit']);
        $this->assertNull($pl['margin']);
    }

    /**
     * سعرُ الدولار مسجَّلٌ ولا سعرَ لليورو: مشروعُ الدولار (١٠٠٠ دولار) حُوِّل وحدَه إلى ٣٠٠ د.ك ودخل سطرَ الدينار،
     * والشاشةُ تقول «كلُّ عملةٍ وحدَها» ولا تذكر دولاراً. وعقدُ `Currency`: لا نصفَ تحويل، والمحوَّلُ يُعلَن.
     */
    public function test_لا_نصفَ_تحويلٍ_ولا_محوَّلَ_بلا_إعلان(): void
    {
        $this->rate('دولار', 0.3);
        $this->fin($this->project('أ'), 'فاتورة مبيعات', 200, 0, 'د.ك');
        $this->fin($this->project('ب'), 'فاتورة مبيعات', 1000, 0, 'دولار');
        $this->fin($this->project('ج'), 'فاتورة مبيعات', 500, 0, 'يورو');

        $pl = Engagements::pl($this->eng);
        $html = (string) $this->actingAs($this->owner)->get('/m/engagements/' . $this->eng->id)->assertOk()->getContent();
        $shown = array_map(fn ($b) => (float) $b['revenue'], $pl['byCurrency']);
        ksort($shown);
        $this->assertTrue($shown == ['د.ك' => 200.0, 'دولار' => 1000.0, 'يورو' => 500.0] || str_contains($html, 'محوَّل'),
            'سطرُ الدينار يضمّ دولاراً محوَّلاً بلا إعلان: ' . json_encode($shown, JSON_UNESCAPED_UNICODE));
    }

    /**
     * فاتورةٌ بألفِ دولار (سعرُه ٠٫٣٠ مسجَّل) وأمرُ شراءٍ بمئةِ دينار — والمشترياتُ لا تعرض للدينار إلّا `KWD`.
     * الجواب: ٣٠٠ − ١٠٠ = ٢٠٠ د.ك. والمحرّكُ يطلب سعراً من «KWD» إلى «د.ك» فلا يجده، فتقول الصفحةُ «لا أسعارَ صرفٍ تكفي».
     */
    public function test_شراءٌ_بالدينار_باسم_KWD_لا_يمنع_التحويل(): void
    {
        $this->rate('دولار', 0.3);
        $p = $this->project('أ');
        $this->fin($p, 'فاتورة مبيعات', 1000, 0, 'دولار');
        Purchase::create(['doc_no' => 'PO-K', 'project_id' => $p->id, 'amount' => 100, 'currency' => 'KWD', 'status' => 'معتمد', 'date' => now()->toDateString()]);

        $pl = Engagements::pl($this->eng);
        $html = (string) $this->actingAs($this->owner)->get('/m/engagements/' . $this->eng->id)->assertOk()->getContent();
        $this->assertSame([200.0, 'د.ك'], [$pl['profit'], $pl['currency']],
            (str_contains($html, 'ولا أسعارَ صرفٍ تكفي') ? 'والصفحةُ تقول «لا أسعارَ صرفٍ تكفي»: ' : '') . json_encode($pl['byCurrency'], JSON_UNESCAPED_UNICODE));
    }
}
