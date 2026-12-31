<?php

namespace Tests\Feature\Fabric;

use App\Models\Fabric\FabricEntityLink;
use Tests\Concerns\FabricWorld;
use Tests\Concerns\ThingsOfTheWorld;
use Tests\TestCase;

/** رمزٌ من أرقامٍ قليلة يرقّم به كلُّ أحدٍ أصنافَه: يُسأل عنه ما لم يقل شيءٌ آخرُ إنهما واحد */
class AShortNumberIsAskedAboutTest extends TestCase
{
    use FabricWorld;
    use ThingsOfTheWorld;

    /** @return array{0: list<string>, 1: list<string>, 2: bool} ما رُبط بغيره، وما يُسأل عنه، وأهما شيءٌ واحد */
    private function after(string $ours, string $theirs, string $code = '1001', ?string $barcode = null): array
    {
        $this->travelTo('2026-03-10 09:00:00');
        $this->openTheFabric();
        $this->offers($this->shop, 'p1', array_filter(['sku' => $code, 'name' => $ours, 'barcode' => $barcode]));
        $this->offers($this->other, 'q1', array_filter(['sku' => $code, 'name' => $theirs, 'barcode' => $barcode]));
        $this->look($this->ours, 'product');
        $linked = $this->questions($this->ours, FabricEntityLink::LINKED);

        return [$linked->pluck('rule')->unique()->values()->all(), $this->questions($this->ours)->pluck('rule')->all(), $linked->count() === 2 && $linked->pluck('fabric_entity_id')->unique()->count() === 1];
    }

    /** السؤالُ يقوم على شيءٍ ظهر أوّلَ مرّة (`first_told`)، ولا يُربط به شيء */
    public function test_a_short_number_and_two_names_is_a_question(): void
    {
        $this->assertSame([['first_told'], ['same_sku'], false], $this->after('كرسي مكتب دوّار', 'عطر عود كمبودي'));
        $this->assertStringContainsString('only_a_number', json_encode($this->questions($this->ours)->first()->against, JSON_THROW_ON_ERROR));
    }

    public function test_with_a_name_that_is_like_the_other_it_is_one(): void
    {
        $this->assertTrue($this->after('عطر عود كمبودي', 'عطر عود كمبودي 50')[2]);
    }

    public function test_with_the_same_bar_code_it_is_one(): void
    {
        $this->assertTrue($this->after('كرسي مكتب دوّار', 'Office chair', barcode: '4006381333931')[2]);
    }

    public function test_a_code_with_letters_or_a_long_one_is_enough(): void
    {
        $this->assertTrue($this->after('كرسي مكتب دوّار', 'Office chair', '10010077')[2]);
    }
}
