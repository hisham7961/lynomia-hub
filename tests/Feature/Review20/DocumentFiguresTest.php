<?php

namespace Tests\Feature\Review20;

use App\Models\Quote;
use App\Models\QuoteLine;
use App\Support\Documents\Proposal;
use Tests\TestCase;

/** مراجعةٌ مستقلّة للدفعة ٢٠ — الأرقامُ في ما يخرج إلى العميل. كلُّ اختبارٍ هنا عيبٌ قائم، ويفشل حتى يُصلَح. */
class DocumentFiguresTest extends TestCase
{
    public function test_سعر_وحدة_باجزاء_السنت_يطبع_في_عرض_العميل_مقربا_فلا_يساوي_اجماليه(): void
    {
        $this->seedCore();
        $this->actingAs($this->owner);
        $q = Quote::create(['title' => 'رسائل', 'currency' => 'دولار', 'status' => 'مسودة']);
        $this->post(route('quotes.line.store', $q->id), ['title' => 'رسالة نصّية', 'qty' => 1000, 'unit_price' => 0.045])->assertSessionHasNoErrors();
        $line = QuoteLine::where('quote_id', $q->id)->sole();
        $this->assertSame(['0.045', 45.0], [$line->unit_price, (float) $line->line_total], 'التمهيد: حُفظ السعرُ بأجزاء السنت');

        $doc = Proposal::html($q->fresh());
        $this->assertTrue(str_contains($doc, '>0.045<'), 'يقرأ العميلُ في العرض الذي يقبله «1000 × 0.05 = 45.00»، والسعرُ المتّفقُ عليه 0.045. وكان يُطبع بثلاث منازل');
    }
}
