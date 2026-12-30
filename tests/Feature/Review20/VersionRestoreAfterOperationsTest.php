<?php

namespace Tests\Feature\Review20;

use App\Models\Facility;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * مراجعةٌ مستقلّة للدفعة ٢٠ — **استعادةُ نسخةِ سجلٍّ بعد ما حرّكته عمليّة** (`VersionRestore`).
 *
 * كلُّ اختبارٍ هنا عيبٌ قائم، ويفشل حتى يُصلَح. ولا يفشل إلا على MySQL: هي التي تقرّب العددَ إلى منازل عموده.
 */
class VersionRestoreAfterOperationsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->actingAs($this->owner);
    }

    private function restore(Model $m, int $version): string
    {
        $this->from('/')->post('/m/' . $m::MODULE . "/{$m->id}/versions/{$version}")->assertRedirect('/');

        return implode(' ', array_filter([session('ok'), session('err'), session('warn')]));
    }

    /** موقعٌ كُتب بأدقَّ من منازل عموده: لا يعود، ويُقال «كتبته عمليّة» ولم تكتبه إلا يدُ صاحبه */
    public function test_عدد_ادق_من_عموده_لا_يستعاد_وينسب_الى_عملية(): void
    {
        $f = Facility::create(['name' => 'منشأة', 'lat' => 29.37591234567, 'lng' => 47.97741234567]);
        $f->update(['lat' => 29.11111234567]);

        $said = $this->restore($f, 1);
        $this->assertEqualsWithDelta(29.3759123, (float) DB::table('facilities')->where('id', $f->id)->value('lat'), 0.0001, $said);
        $this->assertStringNotContainsString('كتبته', $said);
    }
}
