<?php

namespace Tests\Feature\Review21;

use App\Support\Fabric\BankWords;
use App\Support\Fabric\Intake\Persons;
use App\Support\Fabric\Keep\Forget;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FabricWorld;
use Tests\Concerns\MoneyOnItsWay;
use Tests\Concerns\ThingsOfTheWorld;
use Tests\TestCase;

/** «كلُّ ما يدلّ عليه يصير بصمةً صُنعت من لا شيء»: ما بقي من شخصٍ بعد أن نُسي */
class WhoIsForgottenTest extends TestCase
{
    use BacksUpInItsOwnRoom;
    use FabricWorld;
    use MoneyOnItsWay;
    use ThingsOfTheWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-02 09:00:00');
        $this->openTheFabric();
        $this->allWasRead();
    }

    /** حوّل له البنكُ أجرَه وكتب اسمَه بجانب الحركة، ثم طلب أن يُنسى برقم حسابه */
    public function test_بيان_البنك_يبقى_يقول_اسم_من_نسي_برقم_حسابه(): void
    {
        $bank = $this->sourceOf($this->ours, 'bank', ['kind' => 'bank_account', 'name' => 'البنك']);
        $account = 'KW81CBKU0000000000001234560101';
        $this->moves($bank, 'mv-1', '2026-05-20', '-300', ['about' => 'حوالة إلى أحمد المنصور', 'other_side' => $this->app->make(Persons::class)->digest((string) $this->ours->id, 'account', $account)]);
        $id = (int) DB::table('fabric_movements')->value('id');
        $this->assertSame([$id => 'حوالة إلى أحمد المنصور'], BankWords::of('movements', [$id], $this->owner));

        $this->assertGreaterThan(0, $this->app->make(Forget::class)->person((string) $this->ours->id, 'account', $account, $this->owner));
        $this->assertStringNotContainsString('أحمد المنصور', implode(' ', BankWords::of('movements', [$id], $this->owner)));
    }

    /** نسخةُ أمسِ أُعيدت بعد أن نُسي اليوم: لا شيءَ يذكّر بمن نُسي، ولا يقوله أحد */
    public function test_من_نسي_يعود_حين_تعاد_نسخة_احتياطية_أخذت_قبل_نسيانه(): void
    {
        $them = $this->customer('someone@mail.example');
        $this->sells($this->shop, '1', ['placed_at' => '2026-05-04T09:00:00Z', 'total' => '10', 'customer' => $them], seen: '2026-05-05T10:00:00Z');
        $file = $this->backup();
        $this->app->make(Forget::class)->person((string) $this->ours->id, 'email', 'someone@mail.example', $this->owner);
        $this->assertNotSame($them, $this->fact($this->shop, 'orders', '1')->customer);

        $this->artisan('hub:import', ['file' => $file])->assertExitCode(0);
        $this->assertNotSame($them, $this->fact($this->shop, 'orders', '1')->customer);
    }
}
