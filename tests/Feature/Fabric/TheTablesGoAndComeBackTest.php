<?php

namespace Tests\Feature\Fabric;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\FabricWorld;
use Tests\TestCase;

/**
 * الجداولُ تذهب بما فيها وتعود كما كانت، وتبقى المصادر.
 *
 * على SQLite وحدها: تغييرُ الجداول على MySQL يُودع معاملةَ الاختبار، فيبقى ما فيها لما بعده. وهجرةُ الصعود على MySQL
 * تُختبر مع كلِّ تشغيل، و`EveryDatasetHasItsTableTest` يقارن أعمدتَها.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Fabric/TheTablesGoAndComeBackTest.php
 */
class TheTablesGoAndComeBackTest extends TestCase
{
    use FabricWorld;

    public function test_with_rows_in_them_the_tables_go_and_come_back_as_they_were_and_the_sources_stay(): void
    {
        if (DB::getDriverName() !== 'sqlite') $this->markTestSkipped('تغييرُ الجداول يُودع معاملةَ الاختبار على MySQL');

        $this->openTheFabric();
        $this->takeIn($this->shop, 'orders', $this->order());
        $files = glob(database_path('migrations/2027_01_05_0002*.php')) ?: [];
        $steps = array_map(static fn (string $file): object => require $file, $files);
        $before = $this->shape();
        $this->assertGreaterThan(200, count($before));

        foreach (array_reverse($steps) as $step) $step->down();
        $this->assertSame([], $this->shape());
        $this->assertFalse(Schema::hasTable('fabric_orders'));
        $this->assertSame(2, DB::table('connect_sources')->where('company_id', $this->ours->id)->count());

        foreach ($steps as $step) $step->up();
        $this->assertSame($before, $this->shape());
        // وتشغيلُها ثانيةً لا يغيّر شيئاً
        foreach ($steps as $step) $step->up();
        $this->assertSame($before, $this->shape());
        $this->assertTaken(['fresh' => 1], $this->takeIn($this->shop, 'orders', $this->order()));
    }

    /** @return list<string> الجداولُ وفهارسُها كما كُتبت */
    private function shape(): array
    {
        return DB::table('sqlite_master')->whereRaw("tbl_name like 'fabric~_%' escape '~'")->whereNotNull('sql')->orderBy('name')->pluck('sql')->all();
    }
}
