<?php

namespace Tests\Feature\HiddenFields;

use App\Models\Asset;
use App\Models\ComplianceItem;
use App\Models\Employee;
use App\Models\Engagement;
use App\Models\PricingPlan;
use App\Models\Product;
use App\Models\Role;
use App\Models\Service;
use App\Models\User;
use App\Support\Assets\AssetLife;
use App\Support\Assets\Custody;
use App\Support\Finance\Pricing;
use App\Support\Insights\Compliance;
use App\Support\Workforce\TeamDirectory;
use Tests\TestCase;

/**
 * «قراءةٌ فقط» غيرُ «مخفي»: صاحبُها يرى القيمةَ ولا يعدّلها.
 *
 * كانت ثمانيةُ مواضعَ تعامل الاثنين معاملةً واحدة، فمن ضُبط له الحقلُ قراءةً فقط لا يراه أصلاً.
 */
class ReadOnlyFieldIsStillReadableTest extends TestCase
{
    /** @param array<string, array<string, string>> $rules */
    private function reader(array $rules): User
    {
        $ops = ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 0, 'fieldsec' => 1];
        $role = Role::create(['name' => 'قارئ', 'scope' => 'all', 'field_rules' => $rules,
            'matrix' => collect(array_keys(hub_modules()))->mapWithKeys(fn ($m) => [$m => $ops])->all()]);

        return User::create(['name' => 'قارئ', 'email' => uniqid() . '@t.local', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now()]);
    }

    private const FIELDS = [
        'compliance' => ['fee'], 'services' => ['cost'], 'plans' => ['unitCost'], 'assets' => ['price', 'serial'],
        'engagements' => ['revenue'], 'hr' => ['salary', 'iqamaExp', 'passExp'],
    ];

    /** @return array<string, array<string, string>> */
    private static function rules(string $mode): array
    {
        return array_map(fn ($keys) => array_fill_keys($keys, $mode), self::FIELDS);
    }

    public function test_read_only_is_not_hidden(): void
    {
        $this->seedCore();
        $this->actingAs($this->reader(self::rules('ro')));
        foreach (self::FIELDS as $m => $keys) foreach ($keys as $k) $this->assertFalse(hub_masked($m, $k), "$m.$k قراءةٌ فقط لا مخفيّ");
        $this->assertTrue(Compliance::seesFee() && Pricing::seesCost() && AssetLife::seesPrice() && Custody::seesPrice());

        $this->actingAs($this->reader(self::rules('hide')));
        foreach (self::FIELDS as $m => $keys) foreach ($keys as $k) $this->assertTrue(hub_masked($m, $k), "$m.$k مخفيّ");
        $this->assertFalse(Compliance::seesFee() || Pricing::seesCost() || AssetLife::seesPrice() || Custody::seesPrice());
    }

    public function test_the_screens_print_it_for_a_read_only_holder_and_not_for_a_masked_one(): void
    {
        $this->seedCore();
        $product = Product::create(['name' => 'طراز', 'code' => 'PRD-77']);
        $asset = Asset::create(['name' => 'حاسوب', 'type' => 'لابتوب', 'code' => 'AST-77', 'serial' => 'SER-771177', 'price' => 733, 'product_id' => $product->id, 'holder_id' => $this->employee->id, 'status' => 'مستخدم']);
        $eng = Engagement::create(['name' => 'ارتباط', 'title' => 'ارتباط', 'client_id' => \App\Models\Client::create(['name' => 'ع'])->id, 'status' => 'نشط', 'value' => 100]);
        $emp = Employee::create(['name' => 'موظفة', 'dept' => 'التقنية', 'status' => 'نشط', 'salary' => 1733, 'iqama_exp' => now()->addDays(11)->toDateString(), 'pass_exp' => now()->addDays(13)->toDateString()]);

        $doors = [
            '/m/products/' . $product->id => 'SER-771177',
            '/identity/resolve?q=AST-77' => 'SER-771177',
            '/m/engagements/' . $eng->id => 'ربحية الارتباط',
        ];
        foreach (['ro' => true, 'hide' => false] as $mode => $sees) {
            $this->actingAs($this->reader(self::rules($mode)));
            foreach ($doors as $url => $value) {
                $html = $this->get($url)->assertOk()->getContent();
                $this->assertSame($sees, str_contains($html, $value), "$mode $url");
            }
            $card = collect(TeamDirectory::all(true)['depts'])->flatten(1)->firstWhere('id', $emp->id);
            $this->assertSame($sees ? [1733.0, 11, 13] : [null, null, null], [$card['salary'], $card['idDays'], $card['passDays']], $mode);
        }
        $this->assertNotNull($asset->id);
    }
}
