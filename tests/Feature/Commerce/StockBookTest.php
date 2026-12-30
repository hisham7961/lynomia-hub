<?php

namespace Tests\Feature\Commerce;

use App\Models\Setting;
use App\Support\Metrics\Commerce\StockBook;
use App\Support\Platform\CompanyFeatures;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Metrics\MirrorFixture;
use Tests\TestCase;

/** ماذا سينفد ومتى: المتاحُ والبيعُ والقادمُ والمهلةُ والاقتراح — والمجهولُ بلا رقم */
class StockBookTest extends TestCase
{
    use MirrorFixture;

    private const SEES = ['fin' => ['v' => 1], 'stock' => ['v' => 1], 'purchases' => ['v' => 1]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-31 08:10', config('app.timezone')));
        $this->bootMirror();
        $this->supplied();
        $this->item(11, 'كريم الشمس');
    }

    private function key(int $id): string
    {
        return "p:{$this->src->connection_id}:{$id}";
    }

    private function row(int $id = 11, array $matrix = self::SEES): ?array
    {
        return StockBook::forReader($this->reader([$this->co->id], $matrix), $this->co->id)->rows()[$this->key($id)] ?? null;
    }

    private function sell(int $id, string $qty, string $day = '2026-12-01', array $x = []): void
    {
        $this->order($day, [[$id, '1', ['quantity' => $qty]]], $x);
    }

    /** معدّلٌ قديمُ البيع: يُقسم على ٩٠ يوماً */
    private function steady(int $id, string $total): void
    {
        $this->sell($id, '5', '2026-08-01');   // قبل التسعين: الصنفُ ليس جديداً
        $this->sell($id, $total);
    }

    private function policy(array $s): void
    {
        foreach ($s as $k => $v) Setting::updateOrCreate(['key' => $k], ['value' => $v]);
        Cache::forget('settings:all');
    }

    public function test_المتاحُ_والمعدّلُ_والتغطيةُ_والاقتراح(): void
    {
        $this->policy(['commerce.lead_days' => '10']);
        $this->stock(11, '40', '5');
        $this->stock(11, '10', '0', 9);
        $this->steady(11, '180');                                                                 // ١٨٠ ÷ ٩٠ = ٢ كلَّ يوم
        $this->sell(11, '900', '2026-12-05', ['state' => 'draft']);                               // عرضٌ لا أمر
        $r = $this->row();
        $this->assertSame(['50', '5', '45', '2', 90, '180', 22, '2027-01-22'], [$r['on_hand'], $r['reserved'], $r['free'], $r['rate'], $r['rate_days'], $r['sold'], $r['cover'], $r['runs_out']]);
        // يكفي ٢٢ يوماً، والمهلةُ والاحتياطُ ١٧: لا حاجةَ بعد
        $this->assertSame(['ok', null, 'لا حاجةَ بعد', 'setting'], [$r['state'], $r['suggest'], $r['suggest_why'], $r['lead_from']]);

        $this->sell(11, '90', '2026-12-10');                                                      // ٣ كلَّ يوم: يكفي ١٥
        $r = $this->row();
        $this->assertSame(['reorder', '96'], [$r['state'], $r['suggest']]);                       // ٣×(١٠+٧+٣٠) − ٤٥

        $this->sell(11, '270', '2026-12-10');                                                     // ٦ كلَّ يوم: يكفي ٧ والمهلةُ ١٠
        $this->assertSame(['short', '237'], [$this->row()['state'], $this->row()['suggest']]);

        $this->purchase('2026-12-25', '2027-01-05', [[11, '100', '20'], [11, '7', '7']]);
        $this->purchase('2026-12-25', '2027-01-05', [[11, '500', '0']], ['state' => 'sent']);     // طلبُ سعرٍ لا أمر
        $r = $this->row();
        $this->assertSame(['80', '2027-01-05', false], [$r['incoming'], $r['arrives'], $r['late']]);
        $this->assertSame('ok', $r['state'], 'يصل في الخامس قبل أن ينفد في السابع، ومعه ما يكفي');
        $this->assertSame('ما في الطريق يكفي إن وصل', $r['suggest_why']);
    }

    public function test_نفد_والقادمُ_المتأخّرُ_والميّت(): void
    {
        $this->policy(['commerce.lead_days' => '10']);
        $this->steady(11, '180');
        $this->assertSame(['out', '0', 0], [$this->row()['state'], $this->row()['free'], $this->row()['cover']], 'صنفٌ مخزنيٌّ بلا صفِّ رصيدٍ رصيدُه صفر');
        $this->stock(11, '2');
        $this->purchase('2026-12-01', '2026-12-20', [[11, '30', '0']]);
        $this->purchase('2026-01-01', '2026-02-01', [[11, '999', '0']]);
        $r = $this->row();
        $this->assertSame(['short', '30', '999', null, true], [$r['state'], $r['incoming'], $r['dead'], $r['arrives'], $r['late']]);
        $this->assertSame('62', $r['suggest'], '٢×٤٧ − (٢+٣٠): ما فات موعدُه بشهورٍ لا يُعوَّل عليه');
    }

    public function test_المجهولُ_لا_يُقترح_له_رقم(): void
    {
        $this->stock(11, '40');
        $this->assertSame(['idle', null, null, null], [$this->row()['state'], $this->row()['rate'], $this->row()['cover'], $this->row()['suggest']]);
        $this->steady(11, '180');
        $r = $this->row();
        $this->assertSame(['unknown', 'مهلةُ التوريد غيرُ معلومة', null, 20], [$r['state'], $r['why'], $r['suggest'], $r['cover']]);

        $this->policy(['commerce.lead_days' => '10']);
        $this->purchase('2026-12-25', '2027-02-05', [[11, '3', null]]);
        $this->assertSame([null, 'أمرُ شراءٍ قائمٌ لم يقل المصدرُ ما وصل منه'], [$this->row()['suggest'], $this->row()['suggest_why']]);

        $this->item(12, 'صنفٌ جديد');
        $this->stock(12, '5');
        $this->sell(12, '50', '2026-12-28');
        $this->assertSame(['unknown', null], [$this->row(12)['state'], $this->row(12)['rate']]);
        $this->assertStringContainsString('أوّلُ بيعه', $this->row(12)['why']);

        $this->item(13, 'استشارة', false);
        $this->item(14, 'لم يقل المصدر', null);
        $this->steady(13, '9');
        $this->steady(14, '9');
        $this->assertNull($this->row(13));
        $this->assertNull($this->row(14));
        $this->assertSame(1, StockBook::forCompany($this->co->id)->unclassified());

        $this->stock(11, '1', null, 9);
        $this->assertNull($this->row()['reserved'], 'موقعٌ لم يقل محجوزَه: لا يُعرض محجوزٌ ناقص');
    }

    public function test_المهلةُ_من_أوامرَ_وصلت_ثم_من_المورّد_ثم_الإعداد(): void
    {
        $this->policy(['commerce.lead_days' => '40']);
        $this->stock(11, '40');
        $this->steady(11, '180');
        $this->item(12, 'شامبو');
        foreach (['2026-05-01' => '2026-05-11', '2026-06-01' => '2026-06-13'] as $a => $z) $this->purchase($a, $z, [[11, '5', '5']]);
        $this->purchase('2026-07-01', '2026-07-01', [[11, '5', '5']]);                    // موعدٌ لم يُدخَل
        $this->purchase('2026-07-02', '2026-09-30', [[11, '5', '1']]);                    // لم يصل كاملاً
        $this->assertSame([40, 'setting'], [$this->row()['lead'], $this->row()['lead_from']]);
        $this->purchase('2026-08-01', '2026-08-21', [[12, '5', '5']]);
        $this->assertSame([14, 'vendor', 3], [$this->row()['lead'], $this->row()['lead_from'], $this->row()['lead_orders']]);
        $this->purchase('2026-08-05', '2026-08-13', [[11, '5', '5'], [11, '2', '2']]);
        $this->assertSame([10, 'item', 3], [$this->row()['lead'], $this->row()['lead_from'], $this->row()['lead_orders']]);
    }

    public function test_العزل_شركةٌ_أخرى_ودورٌ_بلا_الوحدة_وحسابان_وقدرةٌ_مطفأة(): void
    {
        $this->stock(11, '40');
        $this->purchase('2026-12-25', '2027-01-05', [[11, '100', '20']]);
        $other = $this->company('شركة باء');
        $s2 = $this->source($other, 'KWD');
        $this->synced($s2);
        $this->supplied($s2);
        $this->item(11, 'صنفُ باء', true, $s2);
        $this->stock(11, '3', '0', 8, $s2);

        $u = $this->reader([$other->id], self::SEES);
        $this->assertSame([], StockBook::forReader($u, $this->co->id)->rows());
        $b = StockBook::forReader($u, $other->id);
        $this->assertSame(["p:{$s2->connection_id}:11" => '3'], array_map(fn ($r) => $r['on_hand'], $b->rows()));
        $this->assertSame(["p:{$s2->connection_id}:11" => 'صنفُ باء'], $b->labels(array_keys($b->rows())));
        $this->assertNull($b->records($this->key(11), true));
        $this->assertSame('40', $this->row()['on_hand']);

        foreach ([['fin' => ['v' => 1]], ['stock' => ['v' => 1]]] as $matrix) {
            $no = StockBook::forReader($this->reader([$this->co->id], $matrix), $this->co->id);
            $this->assertSame(['not_permitted', []], [$no->stock->state, $no->rows()]);
        }
        $r = $this->row(11, ['fin' => ['v' => 1], 'stock' => ['v' => 1]]);
        $this->assertSame(['40', null], [$r['on_hand'], $r['incoming']], 'المشترياتُ بإذنها هي');

        CompanyFeatures::set($this->owner, 'sources.odoo_supply', $this->co->id, false, 'إيقاف');
        $this->assertSame('no_supply', StockBook::forReader($this->reader([$this->co->id], self::SEES), $this->co->id)->stock->state);
    }

    public function test_مصدرٌ_لم_يكتمل_أو_توقّف(): void
    {
        $this->stock(11, '40');
        $this->supplied(null, '2026-12-20 20:59:59');
        $b = StockBook::forCompany($this->co->id);
        $this->assertSame([false, '2026-12-20'], [$b->isWhole(), $b->stock->asOf]);
        DB::table('odoo_sync_cursors')->where('entity', 'purchase_lines@1')->delete();
        $this->assertSame(['never_synced', null], [StockBook::forCompany($this->co->id)->purchases->state, $this->row()['incoming']]);
        DB::table('odoo_sync_cursors')->where('entity', 'stock@1')->delete();
        $this->assertNull($this->row());
    }

    public function test_ما_ليس_مثبّتاً_في_المصدر_يُسمّى_ولا_يصير_صفراً(): void
    {
        $this->policy(['commerce.lead_days' => '30']);
        $this->stock(11, '4');
        $this->steady(11, '180');
        $this->absent(['purchases', 'purchase_lines']);
        $b = StockBook::forCompany($this->co->id);
        $this->assertSame(['not_installed', false], [$b->purchases->state, $b->isWhole()]);
        $this->assertStringContainsString('غيرُ مثبّتٍ في المصدر', (string) $b->purchases->reason);
        $r = $this->row();
        $this->assertSame(['unknown', null, null], [$r['state'], $r['incoming'], $r['suggest']]);
        $this->absent(['stock']);
        $this->assertSame(['not_installed', []], [StockBook::forCompany($this->co->id)->stock->state, StockBook::forCompany($this->co->id)->rows()]);
    }

    public function test_حسابٌ_واحدٌ_فيه_شركتان_مؤشّرُ_كلٍّ_لها(): void
    {
        $two = $this->company('شركة جيم');
        $s2 = $this->source($two, 'KWD', 2, $this->src->connection_id);
        CompanyFeatures::set($this->owner, 'sources.odoo_supply', $two->id, true, 'تجربة');
        $this->assertSame(['ok', 'never_synced'], [StockBook::forCompany($this->co->id)->stock->state, StockBook::forCompany($two->id)->stock->state], 'اكتمالُ شركةٍ ليس اكتمالَ أختها');
        $this->supplied($s2);
        $this->assertSame('ok', StockBook::forCompany($two->id)->stock->state);
    }

    public function test_شركةٌ_من_حسابين_لا_يختلط_صنفُ_أحدهما_بالآخر(): void
    {
        $s2 = $this->source($this->co, 'KWD', 5);
        $this->synced($s2);
        $this->supplied($s2);
        $this->item(11, 'صنفُ الحساب الثاني', true, $s2);
        $this->stock(11, '40');
        $this->stock(11, '3', '0', 8, $s2);
        $b = StockBook::forCompany($this->co->id);
        $two = "p:{$s2->connection_id}:11";
        $this->assertSame(['40', '3'], [$b->rows()[$this->key(11)]['on_hand'], $b->rows()[$two]['on_hand']]);
        $this->assertEquals([$this->key(11) => 'كريم الشمس', $two => 'صنفُ الحساب الثاني'], $b->labels([$this->key(11), $two]));
        $this->assertSame(['3'], array_column($b->records($two, true)['levels'], 'quantity'));
    }

    public function test_اكتمالُ_شركةٍ_في_المصدر_لا_يُحسب_لأختها_في_الحساب_نفسه(): void
    {
        $this->stock(11, '40');
        $this->assertSame('ok', StockBook::forCompany($this->co->id)->stock->state);
        // شركةُ Hub نفسُها يغذّيها الآن مصدران من حسابٍ واحد، ولم يكتمل مخزونُ الثاني قطّ
        $this->source($this->co, 'KWD', 2, $this->src->connection_id);
        $b = StockBook::forCompany($this->co->id);
        $this->assertSame(['never_synced', []], [$b->stock->state, $b->rows()], 'نصفُ المخزون عُرض كأنه كلُّه');
    }
}
