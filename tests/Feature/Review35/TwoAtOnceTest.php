<?php

namespace Tests\Feature\Review35;

use App\Models\Group\GroupRun;
use App\Support\Group\Runs;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * معتمِدان في اللحظة نفسِها، باتصالين حقيقيّين. `Runs::decide` يقرأ صفَّ القوائم قبل القفل، فتثبت لقطةُ المعاملة على ما قبل قرار غيره:
 * يأخذ القفلَ بعده ثم يقرأ «تنتظر» من لقطته القديمة، فيكتب فوق المعتمَد.
 */
class TwoAtOnceTest extends TestCase
{
    use ReviewWorld;

    public function test_a_refusal_does_not_land_on_what_was_just_approved(): void
    {
        if (DB::getDriverName() !== 'mysql') $this->markTestSkipped('يحتاج خادمَ قاعدة');
        config(['database.connections.race' => config('database.connections.mysql')]);
        try {
            $this->bootBooks();
            $maker = $this->member();
            $of = fn () => $this->member(null, ['approvals' => ['v' => 1, 'e' => 1]], ['flags' => ['approve' => 1]]);
            [$one, $two] = [$of(), $of()];
            $this->ready($maker);
            $r = $this->submitted($maker);
            while (DB::transactionLevel() > 0) DB::commit();   // ليراها الاتصالُ الثاني. والقاعدةُ تُبنى من جديد بعد هذا الاختبار
            $did = false;
            DB::listen(function ($q) use (&$did, $one, $r) {
                if ($did || $q->connectionName !== 'mysql' || ! str_contains($q->sql, 'group_id') || ! str_contains($q->sql, 'company_group_runs')) return;
                $did = true;
                DB::setDefaultConnection('race');
                Runs::decide($one, (string) $r->id, 'approve', $r->hash, null);
                DB::setDefaultConnection('mysql');
            });
            $said = 'مرّ';
            try {
                Runs::decide($two, (string) $r->id, 'refuse', $r->hash, 'لا أوافق');
            } catch (\Throwable $e) {
                $said = $e::class . ': ' . $e->getMessage();
            }
            $this->assertTrue($did);
            $this->assertSame(['approved', (string) $one->id], [GroupRun::query()->findOrFail($r->id)->state, (string) GroupRun::query()->findOrFail($r->id)->decided_by], 'القرارُ الثاني: ' . $said);
        } finally {
            DB::setDefaultConnection('mysql');
            DB::purge('race');
            RefreshDatabaseState::$migrated = false;
        }
    }
}
