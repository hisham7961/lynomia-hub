<?php

namespace Tests\Feature\Review21;

use App\Models\Connect\ConnectStream;
use App\Support\Connect\Runs\Covers;
use App\Support\Fabric\Contracts\Covered;
use App\Support\Fabric\Contracts\TellsHowFarASourceGoes;
use App\Support\Fabric\Keep\Retention;
use App\Support\Platform\BusinessDate;
use Carbon\CarbonImmutable;
use Tests\Concerns\FabricWorld;
use Tests\Concerns\MoneyOnItsWay;
use Tests\Concerns\ThingsOfTheWorld;
use Tests\TestCase;

/** «المجهولُ ليس صفراً»: ما لم يُقرأ وما حُذف */
class WhatWasNotReadTest extends TestCase
{
    use FabricWorld;
    use MoneyOnItsWay;
    use SpeaksForTheStores;
    use ThingsOfTheWorld;

    private const NOTHING_IS_MISSING = 'لا بيانات ناقصة';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-02 09:00:00');
        $this->openTheFabric();
        $this->twoShops();
    }

    /** المتجرُ المعتمدُ لم يُقرأ لهذه الأيّام قط، والشاشةُ تعرف ذلك وتقوله في سطرٍ وتقول عكسَه في الذي بعده */
    public function test_الشاشة_تقول_لا_بيانات_ناقصة_عن_أيام_لم_يقرأ_فيها_المتجر_قط(): void
    {
        $this->sells($this->shop, '1', ['placed_at' => '2026-01-04T09:00:00Z', 'total' => '10'], seen: '2026-01-05T10:00:00Z');
        $this->app->instance(TellsHowFarASourceGoes::class, new class implements TellsHowFarASourceGoes
        {
            public function of(string $company, array $sources, string $dataset): array
            {
                return array_combine($sources, array_map(static fn (string $one): Covered => new Covered($one, $dataset, Covered::NEVER, why: 'لم يبدأ'), $sources));
            }
        });
        $this->speaks('2026-01-01', null, [$this->shop]);

        $this->assertSame(['المتجر'], $this->figure('2026-05-01', '2026-05-31')['missing']);
        $this->assertFalse(str_contains($this->screen('2026-05-01', '2026-05-31'), self::NOTHING_IS_MISSING));
    }

    /** ثلاثةُ أيّامٍ من فبراير انتهت مدّتُها فذهب ما فيها: لا يُقال «لم يُطلب فيها شيء» ولا «لا ينقص شيء» */
    public function test_أيام_حذفتها_مدة_الحفظ_تعرض_كأن_لم_يطلب_فيها_شيء_ولا_ينقصها_شيء(): void
    {
        $this->allWasRead();
        $this->sells($this->shop, '1', ['placed_at' => '2026-02-04T09:00:00Z', 'total' => '10'], seen: '2026-02-05T10:00:00Z');
        $this->sells($this->shop, '2', ['placed_at' => '2026-02-24T09:00:00Z', 'total' => '7'], seen: '2026-02-25T10:00:00Z');
        $this->speaks('2026-01-01', null, [$this->shop]);
        $this->assertSame(['amounts' => ['KWD' => '17.000'], 'orders' => 2, 'missing' => []], $this->figure('2026-02-01', '2026-02-28'));

        $this->app->make(Retention::class)->choose((string) $this->ours->id, 'orders', 100, 'نحفظ مئة يوم', $this->owner);
        $this->artisan('hub:fabric-clear')->assertSuccessful();
        $now = $this->figure('2026-02-01', '2026-02-28');
        $this->assertSame(['KWD' => '7.000'], $now['amounts']);
        $this->assertSame([['المتجر'], false], [$now['missing'], str_contains($this->screen('2026-02-01', '2026-02-10'), self::NOTHING_IS_MISSING)]);
    }

    /** المحرّكُ يكتب آخرَ اليوم بالثانية (٢٣:٥٩:٥٩)، والرقمُ يسأل عن آخر جزءٍ من مليونٍ فيها. وهنا محرّكُ القراءة نفسُه لا بديلُه */
    public function test_مايو_قرئ_كله_من_أول_يوم_إلى_آخره_ويقال_إنه_ناقص(): void
    {
        [$from, $to] = [CarbonImmutable::parse('2026-05-01', BusinessDate::tz()), CarbonImmutable::parse('2026-05-31', BusinessDate::tz())->endOfDay()];
        ConnectStream::query()->create(['company_id' => $this->ours->id, 'connect_source_id' => $this->shop->id, 'dataset' => 'orders', 'every_minutes' => 60, 'state' => ConnectStream::WELL, 'covers' => Covers::read(null)->with($from, $to)->kept()]);
        $this->sells($this->shop, '1', ['placed_at' => '2026-05-04T09:00:00Z', 'total' => '10'], seen: '2026-05-05T10:00:00Z');
        $this->speaks('2026-01-01', null, [$this->shop]);

        $this->assertSame(['amounts' => ['KWD' => '10.000'], 'orders' => 1, 'missing' => []], $this->figure('2026-05-01', '2026-05-31'));
    }
}
