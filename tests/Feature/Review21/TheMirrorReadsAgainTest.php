<?php

namespace Tests\Feature\Review21;

use App\Models\Mirror\OdooSalesOrder;
use App\Models\Mirror\OdooSyncCursor;
use App\Support\Sources\Odoo\MirrorSync;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\FabricWorld;
use Tests\Concerns\FakesOdooServer;
use Tests\Concerns\ThingsOfTheWorld;
use Tests\TestCase;

/** رقمُ الطلب عند صاحبه (`client_ref`) يصل القديمَ بقراءةٍ كاملةٍ واحدةٍ بعد الترقية: أتقع دائماً؟ */
final class TheMirrorReadsAgainTest extends TestCase
{
    use FabricWorld, FakesOdooServer, RefreshDatabase, ThingsOfTheWorld;

    private const HOST = 'odoo.example.com';

    /** قراءةٌ بدأت قبل الترقية ولم تكتمل (دورةٌ على دفعات) تُختم بنسخة الحقول الجديدة، فلا يُعاد ما قُرئ قبلها أبداً */
    public function test_أوامر_أودو_القديمة_لا_تعرف_أرقامها_أبدا_إن_رقي_النظام_وقراءة_جارية(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-03-10 12:00:00', 'UTC'));
        $this->openTheFabric();
        $this->actingAs($this->owner);
        $this->bootOdooServer();
        $books = $this->odooHost(self::HOST);
        $this->odooOrder(self::HOST, 100, '2026-03-02 10:00:00', '12.5');
        $this->openOdoo($books, 1, $this->ours);
        $this->assertSame('done', MirrorSync::run($books, 30)['status']);

        // كما كان قبل الترقية: الصفُّ على نسخته القديمة، ودورةُ التعديلات مفتوحةٌ بين دفعتين
        $cursor = OdooSyncCursor::query()->where('connection_id', $books->id)->where('entity', 'orders');
        $cursor->update(['transform_version' => 2, 'cursor_write_utc' => '2026-03-10 12:30:00', 'cursor_odoo_id' => 100, 'window_from_utc' => '2026-03-10 11:50:00']);
        OdooSalesOrder::query()->update(['transform_version' => 2]);
        $this->odooExtra = ['sale.order' => ['client_order_ref']];
        $this->odoo[self::HOST]['sale.order'][100]['client_order_ref'] = '1001';
        Cache::flush();

        foreach (range(1, 3) as $time) {
            $this->travel(1)->hours();
            $this->assertSame('done', MirrorSync::run($books, 30)['status']);
        }
        $this->assertSame('1001', OdooSalesOrder::query()->sole()->client_ref);
    }
}
