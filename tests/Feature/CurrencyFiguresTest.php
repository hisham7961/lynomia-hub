<?php

namespace Tests\Feature;

use App\Models\ChangeOrder;
use App\Models\Client;
use App\Models\FinDocument;
use App\Models\Quote;
use App\Models\QuoteLine;
use App\Support\Documents\ChangeOrderDoc;
use App\Support\Documents\Proposal;
use App\Support\Finance\Currency;
use App\Support\Insights\KpiCentre;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * **مُنسِّقٌ واحدٌ لكلِّ مبلغ** (F-001): منازلُه من عملته، والمجهولُ «—» لا صفر.
 *
 * كان كلُّ موضعٍ يختار منازلَه بيده: التنبيهُ بخانتين، والتوصيةُ بخانة، والمستندُ بثلاثٍ ولو كان
 * بالدولار — فالفاتورةُ ١٢٫٣٤٥ د.ك تُقرأ ١٢٫٣ في بطاقةٍ و١٢٫٣٥ في تنبيه.
 */
class CurrencyFiguresTest extends TestCase
{
    /** @return array<string, array{float|int|string|null, ?string, string}> */
    public static function amounts(): array
    {
        return [
            'الدينارُ ثلاثٌ ولو أصفاراً' => [1234.5, 'د.ك', '1,234.500 د.ك'],
            'ورمزُه مثلُ اسمه' => [1234.5, 'KWD', '1,234.500 KWD'],
            'والدولارُ خانتان' => [1234.5, 'دولار', '1,234.50 دولار'],
            'والينُّ بلا كسور' => [1234.0, 'JPY', '1,234 JPY'],
            'والريالُ العُمانيُّ ثلاث' => [5, 'ر.ع', '5.000 ر.ع'],
            '«ريال» لا يُعرف أيُّها: خانتُه الثالثةُ لا تُقرَّب' => [12.345, 'ريال', '12.345 ريال'],
            'ولا تُضاف له إن لم تكن' => [12.3, 'ريال', '12.30 ريال'],
            'والصفرُ يُكتب صفراً' => [0, 'د.ك', '0.000 د.ك'],
            'والمجهولُ لا يُكتب صفراً ولا تتبعه عملة' => [null, 'د.ك', '—'],
            'والفارغُ مجهول' => ['', 'دولار', '—'],
            'وبلا عملةٍ منازلُ عملةِ المنشأة' => [7, null, '7.000'],
        ];
    }

    #[DataProvider('amounts')]
    public function test_المبلغُ_بمنازل_عملته(float|int|string|null $amount, ?string $cur, string $shown): void
    {
        $this->assertSame($shown, Currency::text($amount, $cur));
    }

    public function test_عملةُ_المنشأة_تحكم_ما_لم_تُكتب_عملتُه(): void
    {
        $this->seedCore();
        $this->assertSame('5.000', Currency::format(5));
        $this->hubSetting('app.currency', 'دولار');
        $this->assertSame('5.00', Currency::format(5));
    }

    public function test_الرقمُ_وحدَه_يأخذ_منازلَ_العملةِ_التي_في_وحدته(): void
    {
        $this->assertSame('1.500', KpiCentre::figure(1.5, true, 'د.ك'));
        $this->assertSame('1.500', KpiCentre::figure(1.5, true, 'د.ك/شهر'));
        $this->assertSame('1.50', KpiCentre::figure(1.5, true, 'عميل (دولار)'));
        $this->assertSame('1.500', KpiCentre::figure(1.5, true, null));
        $this->assertSame('2', KpiCentre::figure(2.0, false));
        $this->assertSame('4.25', KpiCentre::figure(4.25, false, null, KpiCentre::KIND_AVG));
        $this->assertSame('—', KpiCentre::figure(null, true, 'د.ك'));
    }

    /** مستندُ الدولار كان يُطبع بثلاث خانات، ومستندُ الدينار يبقى بها */
    public function test_مستندُ_العميل_بمنازل_عملته(): void
    {
        $this->seedCore();
        $c = Client::create(['name' => 'عميل']);
        foreach (['دولار' => '1,250.50 دولار', 'د.ك' => '1,250.500 د.ك'] as $cur => $shown) {
            $q = Quote::create(['client_id' => $c->id, 'title' => 'عرض', 'total' => 0, 'currency' => $cur]);
            QuoteLine::create(['quote_id' => $q->id, 'title' => 'بند', 'kind' => 'مرحلة', 'qty' => 1, 'unit_price' => 1250.5]);
            $q->recalc();
            $html = Proposal::html($q->fresh());
            $this->assertStringContainsString($shown, $html);
            $this->assertStringContainsString('>' . explode(' ', $shown)[0] . '<', $html, 'سعرُ البند في الجدول');

            $co = ChangeOrder::create(['client_id' => $c->id, 'title' => 'أمر', 'currency' => $cur, 'value_delta' => 1250.5]);
            $this->assertStringContainsString($shown, ChangeOrderDoc::html($co->fresh()));
        }
    }

    /** «باقٍ ١٢٫٣» لفاتورةٍ باقيها ١٢٫٣٤٥ د.ك — وبلا عملةٍ تُقرأ دولاراتُها دنانير */
    public function test_التوصيةُ_بالمتأخّر_تذكر_المبلغَ_كاملاً_بعملته(): void
    {
        $this->seedCore();
        foreach (['د.ك' => 12.345, 'دولار' => 99.5] as $cur => $total) {
            FinDocument::create(['doc_no' => 'F-' . md5($cur), 'kind' => 'فاتورة مبيعات', 'partner' => 'جهة ' . $cur, 'date' => now()->subDays(40)->toDateString(),
                'due' => now()->subDays(20)->toDateString(), 'total' => $total, 'state' => 'مرسلة', 'currency' => $cur]);
        }
        $this->actingAs($this->owner);
        $why = collect(hub_recommendations(true)['items'])->pluck('why')->implode(' | ');
        $this->assertStringContainsString('باقٍ 12.345 د.ك متأخر', $why);
        $this->assertStringContainsString('باقٍ 99.50 دولار متأخر', $why);
    }
}
