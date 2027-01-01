<?php

namespace Tests\Feature\Sources;

use App\Support\Sources\MirrorScope;
use App\Support\Sources\SourceQuality;
use App\Support\Sources\SourceTwins;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Metrics\MirrorFixture;
use Tests\TestCase;

class SourceTwinsEdgesTest extends TestCase
{
    use MirrorFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootMirror();
        $this->travelTo('2026-12-31 09:00');
    }

    public function test_numeric_codes_differing_by_a_leading_zero_are_both_told(): void
    {
        foreach ([11 => '007', 12 => '007', 13 => '7', 14 => '7'] as $id => $code) {
            $this->item($id, 'صنف ' . $id);
            DB::table('odoo_products')->where('odoo_id', $id)->update(['default_code' => $code]);
        }
        $this->order('2026-12-10', [[11, '1'], [12, '1'], [13, '1'], [14, '1']]);
        $gaps = array_column(SourceQuality::rows($this->owner, (string) $this->co->id), null, 'key')['products']['gaps'];
        $this->assertCount(2, $gaps, json_encode($gaps, JSON_UNESCAPED_UNICODE));
    }

    public function test_an_app_not_installed_in_odoo_is_not_a_quality_problem(): void
    {
        CompanyFeatures::set($this->owner, MirrorScope::AREAS['purchases']['feature'], (string) $this->co->id, true, 'تجربة');
        foreach (['purchases', 'purchase_lines'] as $e) DB::table('odoo_sync_cursors')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'connection_id' => $this->src->connection_id, 'entity' => $e . '@' . $this->src->odoo_id,
            'complete_through_utc' => '2026-12-31 05:00:00', 'first_completed_at' => '2026-01-01 00:00:00', 'absent_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->owner);
        $told = array_map(fn ($x) => $x['part'] . ': ' . $x['state'], SourceTwins::open($this->owner));
        // المخزونُ لم يكتمل استيرادُه فيُذكر، وما لم يُثبَّت في أودو ليس نقصاً
        $this->assertSame(['المخزون: أوّلُ استيرادٍ لم يكتمل'], $told);
    }
}
