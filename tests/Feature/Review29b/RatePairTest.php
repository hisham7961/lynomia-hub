<?php

namespace Tests\Feature\Review29b;

use App\Support\Finance\Currency;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** مراجعة 29ب: الملفُّ يرفض عكسَ زوجٍ مسجَّلٍ ليومه، والنموذجُ يقبله */
class RatePairTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->travelTo('2026-03-10 10:00:00');
        Currency::flush();
    }

    protected function tearDown(): void
    {
        Currency::flush();
        parent::tearDown();
    }

    public function test_النموذجُ_لا_يكتب_عكسَ_زوجٍ_مسجَّلٍ_ليومه(): void
    {
        foreach ([['USD', 'KWD', '0.3071'], ['KWD', 'USD', '4']] as [$f, $t, $r]) {
            $this->actingAs($this->owner)->identityConfirmed()->from('/admin/currency-rates')->post('/admin/currency-rates', ['from_cur' => $f, 'to_cur' => $t, 'rate' => $r, 'as_of' => '2026-03-01', 'source' => 'نشرة'])->assertRedirect();
        }
        $this->assertSame(1, DB::table('currency_rates')->count(), 'سعران لزوجٍ واحدٍ في يومٍ واحد: 0.3071 و4');
    }
}
