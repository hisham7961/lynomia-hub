<?php

namespace Tests\Feature\Connect\Screen;

use App\Models\Connect\ConnectChange;
use App\Support\Connect\Manifest\ManifestCheck;
use App\Support\Connect\Manifest\Manifests;
use App\Support\Connect\Manifest\ShippedManifests;
use App\Support\Connect\Registry\Connector;
use App\Support\Connect\Said;
use App\Support\Connect\Shown\Catalogue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\LivesWithAnAccount;
use Tests\Concerns\PlaysReadings;
use Tests\TestCase;

/**
 * دليلُ المزوّدين كما يراه الناس: ما لم يُبنَ ولماذا، وما يُطلب ليُربط، ودرجةُ إثباتٍ لا تتكلّم إلا عن شركات القارئ.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Connect/HowFarAConnectorIsProvenTest.php (the_catalogue_names…)
 */
class TheCatalogueTest extends TestCase
{
    use LivesWithAnAccount;
    use PlaysReadings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTheLife();
    }

    #[Test]
    public function the_catalogue_names_what_is_not_built_and_why(): void
    {
        $all = Arr::collapse(app(Catalogue::class)->of($this->insider));
        self::assertGreaterThan(45, count($all));

        foreach ($all as $one) {
            self::assertContains($one['area'], ManifestCheck::AREAS, $one['key']);
            self::assertTrue(Said::has('proof', $one['state']), $one['key']);
            if (in_array($one['state'], [Connector::CATALOGUED, Connector::BLOCKED], true)) {
                self::assertFalse($one['can_be_connected'], $one['key']);
                self::assertMatchesRegularExpression('/\p{Arabic}/u', (string) $one['why'], $one['key']);
                self::assertSame([], $one['datasets'], 'لا يُوعد بشيءٍ ممّا لم يُبنَ');
                self::assertNotEmpty($one['by_file'], $one['key']);
            } else {
                self::assertNotEmpty($one['datasets'], $one['key']);
            }
        }
        $page = $this->actingAs($this->insider)->get(route('connect.catalogue'))->assertOk();
        foreach ($all as $one) $page->assertSee($one['name'])->assertSee(route('connect.provider', $one['key']));
    }

    /** تُفتح صفحةُ كلِّ مزوّد، بالعربية، بلا رمزٍ على شاشةٍ ولا سببٍ بلا جملة */
    #[Test]
    public function every_provider_has_a_page_that_says_what_it_needs(): void
    {
        $this->actingAs($this->insider);
        foreach (Arr::collapse(app(Catalogue::class)->of($this->insider)) as $one) {
            $page = $this->get(route('connect.provider', $one['key']));
            self::assertSame(200, $page->status(), $one['key']);
            $page->assertDontSee(Said::why('a_code_nobody_wrote'));
            if (! $one['can_be_connected']) {
                $page->assertSee($one['why'])->assertDontSee('ابدأ الربط');
                continue;
            }
            $its = app(Catalogue::class)->one($one['key'], $this->insider);
            $page->assertSee('ابدأ الربط')->assertSee($its['connect']['how']);
            foreach ([...$its['connect']['settings'], ...array_filter($its['connect']['secrets'], static fn (array $secret): bool => ! $secret['by_itself'])] as $field) $page->assertSee($field['name']);
            foreach ($its['gaps'] as $gap) $page->assertSee($gap);
            // المفتاحُ لا يُكتب هنا: يُكتب في صفحة الحساب بعد تأكيد الهويّة
            $page->assertDontSee('name="secrets', false);
        }
        $this->get(route('connect.provider', 'nobody'))->assertNotFound();
        $this->get(route('connect.provider', '../../config/app'))->assertNotFound();
        // ومن يرى ولا يدير يقرأ الصفحةَ نفسَها بلا نموذجها
        $this->actingAs($this->personWith(['v' => 1], [$this->ours]))->get(route('connect.provider', 'shopify'))->assertOk()->assertSee('من أين يأتي المفتاح')->assertDontSee('action="'.route('connect.account.store'), false);
    }

    /** ما أثبتته شركةٌ لا يُقال لأخرى: لا الدرجةُ ولا من أكّد ولا متى */
    #[Test]
    public function how_far_a_connector_is_proven_is_told_of_the_readers_companies_only(): void
    {
        $this->provider($this->shape('shape_shop'));
        $this->app->instance(Manifests::class, new Manifests([new ShippedManifests(base_path('tests/Fixtures/connect/_shape'))]));
        [$account] = $this->shopThatIsRead();
        $said = fn ($reader): string => app(Catalogue::class)->one('shape_shop', $reader)['state'];
        $before = $said($this->insider);
        self::assertSame($before, $said($this->stranger));

        $this->actingAs($this->owner)->post(route('connect.account.test', $account->id))->assertOk();
        $this->post(route('connect.account.confirm', $account->id), ['change' => ConnectChange::query()->where('what', 'tested')->sole()->id])->assertSessionHas('ok');
        self::assertSame(Connector::LIVE_VERIFIED, $said($this->insider));
        self::assertSame($before, $said($this->stranger));
        $this->actingAs($this->stranger)->get(route('connect.provider', 'shape_shop'))->assertOk()->assertDontSee('قرأ حساباً لإحدى شركاتك');
        $this->actingAs($this->insider)->get(route('connect.provider', 'shape_shop'))->assertOk()->assertSee('قرأ حساباً لإحدى شركاتك');
    }
}
