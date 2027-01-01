<?php

namespace Tests\Feature\Review42;

use App\Support\Insights\Strategy\Entry\Places;
use App\Support\Research\Statistics\Countries;
use App\Support\Sources\MirrorScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Strategy\PageFixture;
use Tests\TestCase;

/** مراجعةُ الدفعة 42: الفجواتُ والبلادُ المقترحة */
class EntryTest extends TestCase
{
    use PageFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPages();
    }

    /** شركةٌ واحدةٌ في قطر بثلاثة عناوين: عميلٌ واحد، كما تعدّه شاشةُ المبيعات */
    public function test_three_contacts_of_one_customer_are_one_customer(): void
    {
        $this->feature(MirrorScope::FEATURE);
        $conn = \App\Models\OdooConnection::create(['name' => 'ح', 'url' => 'https://odoo.example.test', 'db' => 'x', 'username' => 'r@example.test'])->id;
        $s = \App\Models\Mirror\OdooCompany::create(['connection_id' => $conn, 'odoo_id' => 1, 'name' => 'م', 'currency_code' => 'KWD', 'company_id' => $this->co->id])->id;
        foreach ([11, 12, 13] as $p) {
            DB::table('odoo_partners')->insert(['id' => (string) Str::uuid(), 'connection_id' => $conn, 'odoo_id' => $p, 'commercial_odoo_id' => 11, 'name' => "عنوان {$p}", 'country_code' => 'QA']);
            DB::table('odoo_sales_orders')->insert(['id' => (string) Str::uuid(), 'connection_id' => $conn, 'odoo_company_id' => $s, 'odoo_id' => 1000 + $p, 'name' => 'SO' . $p, 'state' => 'sale', 'order_day' => '2026-06-10', 'currency_code' => 'KWD', 'partner_odoo_id' => $p]);
        }
        $u = $this->reader([$this->co->id], self::marketMatrix() + ['fin' => ['v' => 1], 'clients' => ['v' => 1]]);
        $this->assertStringContainsString('عميل واحد', Places::of($u, (string) $this->co->id)['new'][0]['reasons'][0]['said']);
    }

    public function test_words_that_are_not_places(): void
    {
        $this->assertSame([], Countries::named('زيت جوز الهند العضوي 500 مل'));
    }
}
