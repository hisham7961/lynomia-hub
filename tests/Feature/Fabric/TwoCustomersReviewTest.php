<?php

namespace Tests\Feature\Fabric;

use App\Models\FinDocument;
use App\Models\Mirror\OdooCompany;
use App\Support\Fabric\Keep\Forget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\FabricWorld;
use Tests\Concerns\ReadsAPage;
use Tests\Concerns\ThingsOfTheWorld;
use Tests\TestCase;

/** ما وجدته المراجعةُ المستقلّةُ في الدفعة 42: كلُّ اختبارٍ سقط قبل إصلاحه */
class TwoCustomersReviewTest extends TestCase
{
    use FabricWorld, ReadsAPage, RefreshDatabase, ThingsOfTheWorld;

    private OdooCompany $books;

    private int $noor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-05-25 09:00:00');
        $this->openTheFabric();
        $this->books = $this->booksOf($this->ours);
        $this->noor = $this->partner($this->books, 'نور المخترعة');
        $this->sells($this->shop, '2411', ['customer' => $this->customer('noor@customer.example'), 'total' => '31.250']);
        $this->booked($this->books, null, '88.125', ['partner_odoo_id' => $this->noor]);
        $this->actingAs($this->owner);
    }

    private function joinThem(string $order, int $partner, ?OdooCompany $books = null, string $why = 'سبب'): \Illuminate\Testing\TestResponse
    {
        $p = ($books ?? $this->books)->connection_id . '|' . $partner;
        $forms = self::forms($this->get(route('sourcereview.join', ['company' => $this->ours->id, 'order' => $order, 'partner' => $p]))->assertOk()->getContent(), route('sourcereview.join.save'));
        $this->assertNotEmpty($forms, 'لا نموذج');
        return $this->post(route('sourcereview.join.save'), ['why' => $why] + $forms[0]);
    }

    private function forget(string $who): int
    {
        return $this->app->make(Forget::class)->person((string) $this->ours->id, 'email', $who, $this->owner);
    }

    public function test_من_نُسي_أثناء_القرار_لا_يعود(): void
    {
        $digest = $this->customer('noor@customer.example');
        $armed = false; $did = false; $n = 0;
        DB::listen(function ($q) use (&$armed, &$did, &$n): void {
            // أوّلُ ما يُسأل عن دور العملاء قبل أخذه: غيرُه نسي الشخصَ الآن
            if ($armed && ! $did && str_contains(strtr($q->sql, ['"' => '', '`' => '']), 'from odoo_invoices') && ++$n === 3) { $did = true; $this->forget('noor@customer.example'); }
        });
        $p = $this->books->connection_id . '|' . $this->noor;
        $form = self::forms($this->get(route('sourcereview.join', ['company' => $this->ours->id, 'order' => $this->shop->id . '|2411', 'partner' => $p]))->getContent(), route('sourcereview.join.save'))[0];
        $armed = true;
        $this->post(route('sourcereview.join.save'), ['why' => 'نور أكدت'] + $form);
        $this->assertTrue($did);
        $this->assertSame(0, DB::table('fabric_entity_links')->where('key', $digest)->count(), 'عادت بصمةُ من نُسي');
    }

    public function test_السبب_يُمحى_مع_من_نُسي(): void
    {
        $this->sells($this->other, '77', ['customer' => $this->customer('noor.second@customer.example')]);
        $this->joinThem($this->shop->id . '|2411', $this->noor, null, 'الأول')->assertSessionHas('ok');
        $this->joinThem($this->other->id . '|77', $this->noor, null, 'نور المخترعة قالت إن بريدها noor@customer.example')->assertSessionHas('ok');
        $this->forget('noor@customer.example');
        $this->assertSame([], DB::table('fabric_entity_links')->where('why', 'like', '%noor@customer.example%')->pluck('why')->all());
        $this->assertSame([], DB::table('fabric_entity_changes')->where('why', 'like', '%noor@customer.example%')->pluck('why')->all());
    }

    public function test_جزء_لا_يظهر_فلا_زر(): void
    {
        $b2 = $this->booksOf($this->ours, null, 5);
        $q = $this->partner($b2, 'شخص ثان');
        $this->booked($b2, null, '5', ['partner_odoo_id' => $q]);
        $this->joinThem($this->shop->id . '|2411', $q, $b2)->assertSessionHas('ok');
        $b2->update(['company_id' => null]);
        $html = $this->get(route('sourcereview.join', ['company' => $this->ours->id, 'order' => $this->shop->id . '|2411', 'partner' => $this->books->connection_id . '|' . $this->noor]))->assertOk()->getContent();
        $forms = self::forms($html, route('sourcereview.join.save'));
        $this->assertSame([], $forms, 'زرٌّ لا يعمل');
    }

    public function test_لا_تفكّ_قاعدة_ما_قاله_شخص(): void
    {
        $me = $this->customer('noor@customer.example');
        $q = $this->partner($this->books, 'كيو'); $r = $this->partner($this->books, 'آر');
        foreach (['5101' => $q, '5102' => $q] as $n => $p) { $this->sells($this->shop, $n, ['customer' => $me]); $this->booked($this->books, $n, '12.5', ['partner_odoo_id' => $p]); }
        $this->sells($this->shop, '5104', ['customer' => $this->customer('b@customer.example')]); $this->booked($this->books, '5104', '12.5', ['partner_odoo_id' => $r]);
        $this->look($this->ours, 'order'); $this->look($this->ours, 'customer');
        $my = "source:{$this->shop->id}|{$me}"; $noor = self::odoo($this->books) . '|' . $this->noor; $kq = self::odoo($this->books) . '|' . $q;
        $h = $this->hanging($this->ours, 'customer');
        $this->assertArrayHasKey($my, $h); $this->assertSame($h[$my], $h[$kq]);
        $this->joinThem($this->shop->id . '|2411', $this->noor)->assertSessionHas('ok');
        $h = $this->hanging($this->ours, 'customer'); $this->assertSame($h[$my], $h[$noor]);
        $this->sells($this->shop, '5103', ['customer' => $me]); $this->booked($this->books, '5103', '12.5', ['partner_odoo_id' => $r]);
        $this->look($this->ours, 'order'); $this->look($this->ours, 'customer');
        $h = $this->hanging($this->ours, 'customer');
        $this->assertSame($h[$my] ?? 'my link ended', $h[$noor] ?? 'noor link ended');
    }

    private function paper(string $date, ?string $total, string $cur): void
    {
        FinDocument::create(['kind' => 'فاتورة مبيعات', 'doc_no' => 'I' . Str::random(6), 'date' => $date, 'total' => $total, 'currency' => $cur, 'state' => 'مدفوعة', 'company_id' => $this->ours->id]);
    }

    private function rules(): string
    {
        $w = self::words($this->get(route('sourcerules.index', ['company' => $this->ours->id]))->assertOk()->getContent());
        preg_match('/المفوتر من .{0,400}/u', $w, $m);
        return $m[0] ?? '';
    }

    public function test_آخر_يوم_في_الشهر_يُعدّ(): void
    {
        $this->paper('2026-04-30', '10', 'KWD');
        $this->assertStringContainsString('10.000', $this->rules());
    }

    public function test_عملة_واحدة_بكتابتين(): void
    {
        $this->paper('2026-04-10', '10', 'KWD'); $this->paper('2026-04-11', '5', 'د.ك');
        $this->assertStringContainsString('15.000', $this->rules());
    }

    public function test_عملة_لا_تُعرف_تُسمّى(): void
    {
        $this->paper('2026-04-10', '10', 'ريال');
        $this->assertStringContainsString('ريال', $this->rules());
    }

    public function test_عميل_مستنداته_على_عنوانه(): void
    {
        $main = $this->partner($this->books, 'شركة الواحة'); $address = $this->partner($this->books, 'فرع السالمية', $main);
        $this->booked($this->books, null, '9', ['partner_odoo_id' => $address]);
        $html = $this->get(route('sourcereview.join', ['company' => $this->ours->id, 'q' => 'شركة الواحة']))->getContent();
        $this->assertStringContainsString("|{$main}\"", $html);
    }

    public function test_شهر_لم_يكتمل_يُقال(): void
    {
        $this->paper('2026-04-10', '10', 'KWD');
        foreach (['invoices', 'invoice_lines'] as $e) DB::table('odoo_sync_cursors')->insert(['id' => (string) Str::uuid(), 'connection_id' => $this->books->connection_id, 'entity' => $e, 'complete_through_utc' => '2026-04-16 09:00:00', 'first_completed_at' => '2026-01-01 00:00:00', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('odoo_invoices')->insert(['id' => (string) Str::uuid(), 'connection_id' => $this->books->connection_id, 'odoo_company_id' => $this->books->id, 'odoo_id' => 900, 'name' => 'INV900', 'move_type' => 'out_invoice', 'state' => 'posted', 'invoice_day' => '2026-04-05', 'currency_code' => 'KWD', 'amount_total' => '70', 'amount_untaxed' => '70', 'partner_odoo_id' => $this->noor, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('odoo_invoices')->insert(['id' => (string) Str::uuid(), 'connection_id' => $this->books->connection_id, 'odoo_company_id' => $this->books->id, 'odoo_id' => 899, 'name' => 'INV899', 'move_type' => 'out_invoice', 'state' => 'posted', 'invoice_day' => '2026-01-05', 'currency_code' => 'KWD', 'amount_total' => '7', 'amount_untaxed' => '7', 'partner_odoo_id' => $this->noor, 'created_at' => now(), 'updated_at' => now()]);
        $w = $this->rules();
        $this->assertStringContainsString('2026-04-15', $w);
    }
}
