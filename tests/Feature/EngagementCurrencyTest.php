<?php

namespace Tests\Feature;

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

/**
 * **ربحيةُ الارتباط: مشروعٌ بالدينار ومشروعٌ بالدولار ليسا رقماً واحداً.** كلٌّ منهما غيرُ مخلوطٍ
 * في نفسِه، فكان المجموعُ `mixed=false` بربحٍ وهامشٍ لا عملةَ لهما.
 */
class EngagementCurrencyTest extends TestCase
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

    private function project(string $name, ?string $cur, float $invoice, ?float $paid = null, bool $mine = true): Project
    {
        $p = Project::create(['name' => $name, 'client_id' => $this->client->id, 'engagement_id' => $mine ? $this->eng->id : null, 'currency' => $cur]);
        if ($invoice > 0) {
            FinDocument::create(['doc_no' => 'EC-' . $name, 'kind' => 'فاتورة مبيعات', 'project_id' => $p->id, 'date' => now()->toDateString(),
                'total' => $invoice, 'paid' => $paid ?? 0, 'state' => 'مرسلة', 'currency' => $cur]);
        }

        return $p;
    }

    private function buy(Project $p, float $amount, string $cur, bool $forClient = false): void
    {
        Purchase::create(['doc_no' => 'PO-' . Str::random(6), 'project_id' => $p->id, 'client_id' => $forClient ? $this->client->id : null,
            'amount' => $amount, 'currency' => $cur, 'status' => 'معتمد', 'date' => now()->toDateString()]);
    }

    private function page(): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->owner)->get('/m/engagements/' . $this->eng->id)->assertOk();
    }

    public function test_مشروعان_بعملتين_كلُّ_عملةٍ_وحدَها_بلا_ربحٍ_مجموع(): void
    {
        $this->project('أ', 'د.ك', 1000, 400);
        $this->project('ب', 'دولار', 3000, 3000);

        $pl = Engagements::pl($this->eng);
        $this->assertTrue($pl['mixed']);
        foreach (['profit', 'margin', 'revenue', 'cost', 'collected', 'currency'] as $k) $this->assertNull($pl[$k], $k);
        $this->assertSame(1000.0, $pl['byCurrency']['د.ك']['revenue']);
        $this->assertSame(400.0, $pl['byCurrency']['د.ك']['collected']);
        $this->assertSame(3000.0, $pl['byCurrency']['دولار']['net']);

        $this->page()->assertSee('عملات مختلطة')->assertSee('كلُّ عملةٍ وحدَها')->assertSee('3,000.00')->assertDontSee('4,000.00')->assertDontSee('هامش 100');
    }

    public function test_مشروعٌ_واحدٌ_ومشترياتُه_بعملةٍ_أخرى(): void
    {
        $this->buy($this->project('أ', 'د.ك', 1000), 200, 'USD');
        $pl = Engagements::pl($this->eng);
        $this->assertTrue($pl['mixed']);
        $this->assertNull($pl['profit']);
        $this->assertSame(200.0, $pl['byCurrency']['دولار']['cost']);
        $this->assertSame(1000.0, $pl['byCurrency']['د.ك']['net']);
    }

    public function test_عملةٌ_واحدةٌ_باسمين_تبقى_رقماً_واحداً_بخاناته(): void
    {
        $this->buy($this->project('أ', 'د.ك', 1000.5, 600), 200.125, 'KWD');
        $this->project('ب', null, 500);
        $pl = Engagements::pl($this->eng);
        $this->assertSame([false, 'د.ك', 1500.5, 200.125, 1300.375], [$pl['mixed'], $pl['currency'], $pl['revenue'], $pl['cost'], $pl['profit']]);
        $this->assertSame(86.7, $pl['margin']);
        $this->page()->assertSee('1,300.375')->assertDontSee('عملات مختلطة');
    }

    public function test_الربحُ_بعملتِه_لا_بعملة_الارتباط(): void
    {
        $this->project('أ', 'دولار', 3000);
        $pl = Engagements::pl($this->eng);
        $this->assertSame([false, 'دولار', 3000.0], [$pl['mixed'], $pl['currency'], $pl['profit']]);
        // ٩٠٠٠ د.ك تعاقديّةٌ لا يُطرَح منها دولارٌ مفوتَر
        // وكلُّ مبلغٍ بمنازل عملته: الدينارُ ثلاث، والدولارُ اثنتان ولو كان الارتباطُ بالدينار
        $this->page()->assertSee('دولار ربحاً')->assertSee('9,000.000 د.ك')->assertDontSee('غير مفوتَر')
            ->assertSee('3,000.00')->assertDontSee('3,000.000');
    }

    public function test_مشترياتُ_العميل_خارج_المشاريع_بعملةٍ_أخرى_تُكشف_ولا_تُفسد_الربح(): void
    {
        $this->project('أ', 'د.ك', 1000);
        $this->buy($this->project('خارج', 'د.ك', 0, null, false), 70, 'EUR', true);
        $pl = Engagements::pl($this->eng);
        $this->assertSame([true, 1000.0, 70.0], [$pl['mixed'], $pl['profit'], $pl['byCurrency']['يورو']['extraUnbilled']]);
        $this->page()->assertSee('70.00 يورو');
    }

    public function test_بأسعارٍ_مسجَّلةٍ_يُوحَّد_كما_يُوحَّد_المشروع(): void
    {
        DB::table('currency_rates')->insert(['id' => (string) Str::uuid(), 'from_cur' => 'دولار', 'to_cur' => 'د.ك', 'rate' => 0.3,
            'as_of' => now()->subYear()->toDateString(), 'source' => 'اختبار', 'created_at' => now(), 'updated_at' => now()]);
        Currency::flush();
        Cache::flush();
        $this->project('أ', 'د.ك', 1000);
        $this->project('ب', 'دولار', 1000);
        $pl = Engagements::pl($this->eng);
        $this->assertSame([false, 'د.ك', 1300.0], [$pl['mixed'], $pl['currency'], $pl['profit']]);
    }
}
