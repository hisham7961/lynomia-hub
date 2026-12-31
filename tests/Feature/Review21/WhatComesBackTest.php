<?php

namespace Tests\Feature\Review21;

use App\Support\Fabric\Figures\Ordered;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FabricWorld;
use Tests\Concerns\MoneyOnItsWay;
use Tests\Concerns\ThingsOfTheWorld;
use Tests\TestCase;

/** النسخةُ الاحتياطيّةُ وما في مخزن الحقائق */
class WhatComesBackTest extends TestCase
{
    use BacksUpInItsOwnRoom;
    use FabricWorld;
    use MoneyOnItsWay;
    use SpeaksForTheStores;
    use ThingsOfTheWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-02 09:00:00');
        $this->openTheFabric();
        $this->twoShops();
        $this->allWasRead();
    }

    /** نسخةُ الليل، ثم تغيّر طلبٌ واحدٌ في متجر، ثم احتيج إلى النسخة: لا يعود شيءٌ من Hub كلِّه */
    public function test_النسخة_كلها_لا_تعود_إن_تغير_بعدها_طلب_واحد_في_متجر(): void
    {
        $this->sells($this->shop, '1', ['placed_at' => '2026-05-04T09:00:00Z', 'total' => '10'], seen: '2026-05-05T10:00:00Z');
        $file = $this->backup();
        $this->sells($this->shop, '1', ['placed_at' => '2026-05-04T09:00:00Z', 'total' => '12'], seen: '2026-05-06T10:00:00Z');
        DB::table('companies')->where('id', $this->ours->id)->update(['name_ar' => 'دُهس الاسم']);

        $why = '';
        try {
            $this->artisan('hub:import', ['file' => $file])->run();
        } catch (\Throwable $e) {
            $why = class_basename($e);
        }
        $this->assertSame(['', false], [$why, DB::table('companies')->where('id', $this->ours->id)->value('name_ar') === 'دُهس الاسم']);
    }

    /** الحقائقُ وقراراتُ المالك كلُّها عادت، و«من يقول طلبات» يُسأل عنه جدولٌ لا يُنسخ */
    public function test_بعد_استعادة_كاملة_على_قاعدة_فارغة_يختفي_رقم_المتاجر_حتى_يقرأ_كل_مصدر_ثانية(): void
    {
        $this->sells($this->shop, '1', ['placed_at' => '2026-05-04T09:00:00Z', 'total' => '10'], seen: '2026-05-05T10:00:00Z');
        $this->speaks('2026-05-01', null, [$this->shop]);
        $was = Ordered::companies($this->owner);
        $this->assertSame([(string) $this->ours->id], $was);

        $file = $this->backup();
        $its = json_decode((string) file_get_contents($file), true);
        foreach ([...array_keys($its['_tables']), 'fabric_turns', 'companies'] as $table) DB::table($table)->delete();
        $this->artisan('hub:import', ['file' => $file])->assertExitCode(0);
        $this->assertSame([1, 1], [DB::table('fabric_orders')->count(), DB::table('fabric_authorities')->count()]);

        $this->assertSame($was, Ordered::companies($this->owner));
    }
}
