<?php

namespace Tests\Feature\Review22;

use App\Models\Connect\ConnectSource;
use App\Support\Connect\Life\AccountDesk;
use App\Support\Connect\Life\NotSo;
use App\Support\Connect\Manifest\Manifest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\ConnectWorld;
use Tests\Concerns\PlaysAProvider;
use Tests\TestCase;

/**
 * أوّلُ ما يُسأل عنه حسابٌ جديد: «ما في الحساب؟». إجاباتُه في `tests/Fixtures/connect/<الموصل>/{probe,source}.json` من يوم
 * كُتب البيان، ولا يشغّلها اختبارٌ على موصلٍ حقيقيّ واحد.
 */
class FirstQuestionTest extends TestCase
{
    use ConnectWorld;
    use PlaysAProvider;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTheWorld();
        $this->openTheWire();
    }

    private function lookedInto(string $provider): string
    {
        $manifest = Manifest::of(require resource_path("connect/{$provider}.php"));
        [$account] = $this->connected($manifest, $this->ours);
        ConnectSource::query()->delete();
        $this->provider($manifest);
        app(AccountDesk::class)->findSources($account, $this->owner);

        return (string) $account->id;
    }

    /** `probe` يجيب {"code": "EGP"…}، و`errors.body` يقول: كلُّ جوابٍ فيه `code` خطأ */
    public function test_ووكومرس_لا_يربط_ابدا_لان_جواب_سؤاله_الاول_يعد_خطأ(): void
    {
        try {
            $this->lookedInto('woocommerce');
        } catch (NotSo $not) {
            $this->fail('الجوابُ الصحيحُ رُدّ: '.$not->getMessage());
        }
        $this->assertSame('https://shop.invented-woo.example', ConnectSource::query()->sole()->source_key);
    }

    /** `sources.one.ask` في بيانَي شوبيفاي وووكومرس لا يسأله أحد: `FirstLook::sources()` يسأل `probe` وحدَه */
    public function test_شوبيفاي_يذكر_عملة_المتجر_ومنطقته_ولا_يسأل_عنهما_فتحسب_ايامه_بUTC(): void
    {
        $this->lookedInto('shopify');
        $found = ConnectSource::query()->sole();
        $this->assertSame(['AED', 'Asia/Dubai', true], [$found->currency, $found->zone, $found->is_tax_inside]);
    }

    /** ثلاثةَ عشرَ موصلاً لا تذكر المنطقة: سترايب وتابي وتمارا ونون وباي بال… يُكتب UTC ويُقال إنّ المزوّدَ قاله */
    public function test_منطقة_لم_يذكرها_المزود_تعرض_UTC_ويقال_كما_ذكرها_المزود(): void
    {
        $account = $this->lookedInto('stripe');
        $page = $this->actingAs($this->owner)->get(route('connect.account', $account))->assertOk()->assertSee(route('connect.source.give', ConnectSource::query()->sole()->id));
        $this->assertFalse(str_contains($page->getContent(), 'كما ذكرها المزود'), 'سترايب لا يذكر منطقةَ الحساب، والمعروضُ «'.ConnectSource::query()->sole()->zone.' كما ذكرها المزود»');
    }

    /** `FirstLook::found()` يقبل كلَّ اسمٍ تعرفه PHP، و`SourceDesk::give()` يقبل القائمةَ القصيرة: Asia/Istanbul وGMT وAsia/Calcutta… */
    public function test_منطقة_ذكرها_المزود_توضع_في_الحقل_ثم_يرفضها_زر_الاسناد_نفسه(): void
    {
        $manifest = Manifest::of(require base_path('tests/Fixtures/connect/_shape/shape_shop.php'));
        [$account] = $this->connected($manifest, $this->ours);
        ConnectSource::query()->delete();
        $told = json_decode((string) file_get_contents(base_path('tests/Fixtures/connect/_shape/shape_shop/probe.json')), true);
        data_set($told, 'shop.zone', 'Asia/Istanbul');
        $this->provider($manifest, ['probe' => [Http::response($told)]]);
        app(AccountDesk::class)->findSources($account, $this->owner);
        $found = ConnectSource::query()->sole();
        $this->assertSame('Asia/Istanbul', $found->zone);

        $this->actingAs($this->owner)->from(route('connect.account', $account->id))->post(route('connect.source.give', $found->id), ['of' => $found->id, 'company' => $this->ours->id, 'zone' => $found->zone, 'currency' => '']);
        $this->assertSame(ConnectSource::GIVEN, $found->refresh()->state, 'رُدّ: '.session('err'));
    }
}
