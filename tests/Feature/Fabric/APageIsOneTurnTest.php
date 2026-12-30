<?php

namespace Tests\Feature\Fabric;

use App\Support\Fabric\Contracts\Row;
use App\Support\Fabric\Contracts\Taking;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Concerns\FabricWorld;
use Tests\TestCase;

/** كلفةُ الصفحة لا تكبر بصفوفها، ومن لفّها بمعاملته يحكم عليها: موضعُ القراءة وحقائقُها يُودعان معاً أو لا شيء. */
class APageIsOneTurnTest extends TestCase
{
    use FabricWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-03-20 09:00:00');
        $this->openTheFabric();
    }

    public function test_a_page_asks_as_often_for_a_hundred_as_for_five(): void
    {
        $page = fn (int $from, int $many, string $seen, string $state): array => array_map(fn (int $nth): Row => $this->order((string) $nth, $seen, ['state' => $state], [['key' => 'a', 'sku' => 'A', 'quantity' => 1]]), range($from, $from + $many - 1));
        $cost = function (callable $do): int {
            $asked = 0;
            DB::listen(function () use (&$asked): void {
                $asked++;
            });
            $do();

            return $asked;
        };
        // أوّلُ مرّةٍ تصنع الدور، فلا تُقاس
        $this->takeIn($this->shop, 'orders', $page(9000, 1, '2026-03-02T10:00:00Z', 'placed'));

        foreach (['جديدة' => ['2026-03-02T10:00:00Z', 'placed'], 'كما هي' => ['2026-03-02T10:00:00Z', 'placed'], 'تغيّرت' => ['2026-03-04T10:00:00Z', 'shipped'], 'أقدم' => ['2026-03-03T10:00:00Z', 'confirmed']] as $what => [$seen, $state]) {
            $few = $cost(fn () => $this->takeIn($this->shop, 'orders', $page(1, 5, $seen, $state)));
            $many = $cost(fn () => $this->takeIn($this->shop, 'orders', $page(100, 100, $seen, $state)));
            $this->assertSame($few, $many, $what);
            $this->assertLessThan(30, $many, $what);
        }
    }

    public function test_the_one_who_wraps_a_page_decides_for_all_of_it(): void
    {
        $this->takeIn($this->shop, 'orders', $this->order('1'));
        $before = [DB::table('fabric_orders')->count(), DB::table('fabric_records')->count(), DB::table('fabric_turns')->value('n')];
        try {
            DB::transaction(function (): void {
                $this->assertTaken(['fresh' => 1, 'changed' => 1], $this->takeIn($this->shop, 'orders', [$this->order('1', '2026-03-05T10:00:00Z', ['state' => 'shipped']), $this->order('2')]));
                throw new RuntimeException('انتهت الإجارةُ قبل الإيداع');
            });
            $this->fail('لم يُرمَ شيء');
        } catch (RuntimeException) {
        }
        $this->assertSame($before, [DB::table('fabric_orders')->count(), DB::table('fabric_records')->count(), DB::table('fabric_turns')->value('n')]);
        // وتُعاد كما هي فتدخل كأنها أوّلُ مرّة
        $this->assertTaken(['fresh' => 1, 'changed' => 1], $this->takeIn($this->shop, 'orders', [$this->order('1', '2026-03-05T10:00:00Z', ['state' => 'shipped']), $this->order('2')]));
    }

    /** شخصٌ عُرف في معاملةٍ لم تُودع يُصنع مفتاحُه من جديد، فلا تبقى بصمةٌ بمفتاحٍ لم يعد موجوداً */
    public function test_a_key_that_was_rolled_back_is_not_used_again(): void
    {
        $told = fn (): Row => $this->order('1', values: ['customer' => $this->customer('someone@invented.example')]);
        DB::beginTransaction();
        $first = $told()->values['customer'];
        DB::rollBack();
        $this->takeIn($this->shop, 'orders', $told(), Taking::MESSAGE);
        $kept = $this->fact($this->shop, 'orders', '1')->customer;
        $this->assertSame($told()->values['customer'], $kept);
        $this->assertSame(1, DB::table('fabric_person_keys')->where('company_id', $this->ours->id)->count());
        $this->assertNotSame($first, $kept);
    }
}
