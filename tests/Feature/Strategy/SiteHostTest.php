<?php

namespace Tests\Feature\Strategy;

use App\Models\AuditEntry;
use App\Models\User;
use App\Models\Website;
use App\Support\Assets\SiteHosts;
use App\Support\Platform\WebHost;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/** **لا موقعان لنطاقٍ واحد** من كلِّ بابٍ يكتب موقعاً، وما كان مكرَّراً قبله يبقى ويُعدَّل */
class SiteHostTest extends TestCase
{
    use InteractsWithMobileAuth, PresenceFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPresence();
    }

    private function add(string $url, string $name = 'سجلٌّ ثانٍ', ?User $u = null)
    {
        return $this->actingAs($u ?? $this->keeper)->post(route('m.store', 'websites'), ['name' => $name, 'url' => $url]);
    }

    /** سجلٌّ كُتب قبل القاعدة: صفٌّ خامٌ بلا نطاقٍ محسوب */
    private function old(string $name, string $url, array $x = []): Website
    {
        $id = (string) Str::uuid();
        DB::table('websites')->insert($x + ['id' => $id, 'name' => $name, 'url' => $url, 'company_id' => $this->co->id, 'version' => 1, 'created_at' => '2026-01-05 10:00:00', 'updated_at' => '2026-01-05 10:00:00']);

        return Website::findOrFail($id);
    }

    public function test_النموذجُ_يردّ_نطاقاً_له_سجلّ(): void
    {
        foreach (['https://shop.example.test/', 'http://WWW.Shop.Example.test:8443/ar?x=1', 'shop.example.test', 'https://shop.example.test./about'] as $same) {
            $this->assertSame('«shop.example.test» مسجَّلٌ من قبل باسم «متجر الشركة». عدّل ذلك السجلَّ بدل سجلٍّ ثانٍ للموقع نفسِه.', $this->add($same)->getSession()->get('errors')?->first('url'), $same);
        }
        $this->assertSame(1, Website::count());
        // نطاقٌ فرعيٌّ موقعٌ آخر
        $this->add('https://blog.example.test/')->assertSessionHasNoErrors();
        $this->assertSame(['blog.example.test', 'blog.example.test', (string) $this->co->id], Website::where('name', 'سجلٌّ ثانٍ')->get(['site_host', 'host_key', 'company_id'])->map(fn ($w) => [$w->site_host, $w->host_key, $w->company_id])->sole());
        // وحروفُ النطاق العربي وصورتُه اللاتينية واحدة
        $this->add('https://متجر.example.test/', 'متجرٌ عربي')->assertSessionHasNoErrors();
        $this->add('https://xn--' . substr((string) idn_to_ascii('متجر'), 4) . '.example.test/')->assertSessionHasErrors('url');
        $this->assertStringContainsString('«متجر.example.test»', (string) session('errors')->first('url'));
        // وما ليس نطاقاً لا يُقاس بهذه القاعدة
        foreach (['http://10.0.0.5/a', 'http://10.0.0.5/b'] as $ip) $this->add($ip, 'لوحة ' . $ip)->assertSessionHasNoErrors();
        $this->assertSame(5, Website::count());
    }

    public function test_متجران_على_منصةٍ_واحدة_موقعان(): void
    {
        $this->add('https://salla.sa/first-shop', 'المتجر الأول')->assertSessionHasNoErrors();
        $this->add('https://salla.sa/second-shop', 'المتجر الثاني')->assertSessionHasNoErrors();
        $this->add('https://www.salla.sa/First-Shop/?utm=1')->assertSessionHasErrors('url');
        $this->assertStringContainsString('«salla.sa/first-shop» مسجَّلٌ من قبل باسم «المتجر الأول»', (string) session('errors')->first('url'));
    }

    public function test_كلُّ_بابٍ_آخر(): void
    {
        // تعديلُ سجلٍّ آخر إلى نطاقٍ مسجَّل
        $blog = $this->site('المدوّنة', 'https://blog.example.test/');
        $this->actingAs($this->keeper)->put(route('m.update', ['websites', $blog->id]), ['name' => 'المدوّنة', 'url' => 'https://shop.example.test/blog', 'version' => $blog->version])->assertSessionHasErrors('url');
        $this->assertSame('blog.example.test', $blog->refresh()->host_key);
        // مفتاحُ التكامل
        $h = ['Authorization' => 'Bearer ' . $this->apiToken($this->owner)];
        $this->withHeaders($h)->postJson('/api/v1/websites', ['name' => 'س', 'url' => 'https://shop.example.test'])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonStructure(['errors' => ['url']]);
        // الجوال
        $m = $this->bearer($this->mobileLogin($this->keeper)['access_token']);
        $this->withHeaders($m)->postJson('/api/mobile/v1/websites', ['name' => 'س', 'url' => 'https://shop.example.test'], ['Idempotency-Key' => (string) Str::uuid()])->assertStatus(422)->assertJsonStructure(['errors' => ['url']]);
        // الاستيراد: صفٌّ يُردّ وما حوله يمضي، ومكرَّرُ الملفِّ نفسِه يُردّ
        $csv = "الاسم,الرابط\nأول,https://one.example.test\nثانٍ,https://shop.example.test/x\nثالث,http://www.one.example.test/\n";
        $this->actingAs($this->keeper)->post(route('m.import.map', 'websites'), ['file' => UploadedFile::fake()->createWithContent('w.csv', $csv)])->assertOk();
        $r = $this->post(route('m.import.run', 'websites'), ['map' => [0 => 'name', 1 => 'url']])->assertOk();
        $this->assertSame([1, 2], [$r->viewData('ok'), count($r->viewData('skipped'))]);
        // استعادةُ نسخةٍ قديمةٍ كان رابطُها ما صار لغيره
        $blog->update(['url' => 'https://news.example.test/']);
        $this->site('مدوّنةٌ جديدة', 'https://blog.example.test/');
        $this->post(route('m.version.restore', ['websites', $blog->id, 1]))->assertSessionHasErrors('url');
        $this->assertSame('https://news.example.test/', $blog->refresh()->url);
        $this->assertSame([], DB::table('websites')->whereNull('deleted_at')->where('site_host', '!=', '')->groupBy('site_host')->havingRaw('count(*) > 1')->pluck('site_host')->all());
    }

    public function test_نموذجان_معاً_يُحفظ_أحدُهما(): void
    {
        $this->actingAs($this->keeper);
        // يُكتب الآخرُ بعد الفحص وقبل الإدراج
        $raced = false;
        Website::creating(function () use (&$raced) {
            if ($raced) return;
            $raced = true;
            DB::table('websites')->insert(['id' => (string) Str::uuid(), 'name' => 'سبق غيرَه', 'url' => 'https://race.example.test', 'site_host' => 'race.example.test', 'host_key' => 'race.example.test', 'company_id' => $this->co->id, 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        });
        $this->add('https://race.example.test/')->assertSessionHasErrors('url');
        $this->assertStringContainsString('باسم «سبق غيرَه»', (string) session('errors')->first('url'));
        // فعلُ من تحدّه شركةٌ معاملةٌ تُردّ كلُّها، والسابقُ هنا كُتب بداخلها فيذهب معها؛ وفي الواقع كتبه اتصالٌ آخر. والمهمّ أن الثاني لم يُحفظ
        $this->assertSame(0, Website::where('site_host', 'race.example.test')->where('name', '!=', 'سبق غيرَه')->count());
    }

    public function test_المكرَّرُ_القائم_يبقى_ويُعدَّل(): void
    {
        $first = $this->old('الأقدم', 'https://two.example.test/', ['created_at' => '2025-01-05 10:00:00']);
        $second = $this->old('الأحدث', 'http://www.two.example.test/en');
        SiteHosts::fill();
        $this->assertSame([['two.example.test', 'two.example.test'], ['two.example.test', null]], [[$first->refresh()->site_host, $first->host_key], [$second->refresh()->site_host, $second->host_key]]);
        $this->assertSame([1, 1], [$first->version, $second->version], 'حسابُ النطاق لا يرفع النسخة');
        $this->actingAs($this->keeper);
        foreach ([$first, $second] as $w) $this->put(route('m.update', ['websites', $w->id]), ['name' => $w->name . ' معدَّل', 'url' => $w->url, 'version' => $w->version])->assertSessionHasNoErrors();
        $this->put(route('m.update', ['websites', $second->id]), ['name' => 'مسارٌ آخر', 'url' => 'https://two.example.test/ar', 'version' => $second->refresh()->version])->assertSessionHasNoErrors();
        $this->assertSame(['مسارٌ آخر', null, 'الأقدم معدَّل', 'two.example.test'], [$second->refresh()->name, $second->host_key, $first->refresh()->name, $first->host_key]);
        // ولا يُضاف ثالث
        $this->add('https://two.example.test/')->assertSessionHasErrors('url');
        // حُذف الأقدم: يأخذ الباقي مكانَه عند أول حفظ
        $first->delete();
        $second->refresh()->update(['name' => 'الباقي']);
        $this->assertSame('two.example.test', $second->refresh()->host_key);
    }

    public function test_الاسمُ_لا_يُقال_لمن_لا_يراه(): void
    {
        $far = $this->reader([$this->company('شركة باء')->id], self::presenceMatrix());
        $said = (string) $this->add('https://shop.example.test/', 'س', $far)->assertSessionHasErrors('url')->getSession()->get('errors')->first('url');
        $this->assertSame('«shop.example.test» مسجَّلٌ من قبل في سجلٍّ لا تراه. اسأل من يدير المواقع عنه.', $said);
        $masked = $this->reader([$this->co->id], self::presenceMatrix(), ['field_rules' => ['websites' => ['name' => 'hide']]]);
        $this->assertStringNotContainsString('متجر الشركة', (string) $this->actingAs($masked)->post(route('m.store', 'websites'), ['url' => 'https://shop.example.test/'])->getSession()->get('errors')?->first('url'));
    }

    public function test_السلةُ_لا_تحجز_نطاقاً_والاستعادةُ_لا_تُمنع(): void
    {
        $this->actingAs($this->keeper);
        $this->delete(route('m.destroy', ['websites', $this->site->id]))->assertSessionHasNoErrors();
        $this->add('https://shop.example.test/', 'السجلُّ الجديد')->assertSessionHasNoErrors();
        $new = Website::where('name', 'السجلُّ الجديد')->sole();
        $this->post(route('m.restore', ['websites', $this->site->id]))->assertSessionHasNoErrors();
        $back = Website::findOrFail($this->site->id);
        $this->assertSame([['shop.example.test', 'shop.example.test'], ['shop.example.test', null]], [[$new->refresh()->site_host, $new->host_key], [$back->site_host, $back->host_key]]);
        // وما استُعيد وحدَه يستعيد مكانَه
        $new->delete();
        $back->delete();
        Website::withTrashed()->findOrFail($back->id)->restore();
        $this->assertSame('shop.example.test', $back->fresh()->host_key);
    }

    public function test_ما_يحسبه_النظامُ_لا_يُرسَل_ولا_يدخل_التدقيقَ_والنسخ(): void
    {
        $this->actingAs($this->keeper)->post(route('m.store', 'websites'), ['name' => 'س', 'url' => 'https://own.example.test', 'site_host' => 'x', 'host_key' => 'shop.example.test']);
        $w = Website::where('name', 'س')->sole();
        $this->assertSame(['own.example.test', 'own.example.test'], [$w->site_host, $w->host_key]);
        $w->update(['url' => 'https://moved.example.test']);
        $this->assertSame('moved.example.test', $w->refresh()->host_key);
        foreach (AuditEntry::query()->where('record_id', $w->id)->get() as $a) $this->assertDoesNotMatchRegularExpression('/site_host|host_key/', json_encode([$a->before, $a->after]));
        $this->assertSame(2, $w->versions()->count());
        foreach ($w->versions()->get() as $v) $this->assertArrayNotHasKey('host_key', (array) $v->snapshot);
    }

    public function test_بلا_إنسان_لا_يُردّ_ويُعرض_مكرَّراً(): void
    {
        auth()->logout();
        $w = Website::create(['name' => 'من بذرة', 'url' => 'https://shop.example.test']);
        $this->assertSame(['shop.example.test', null], [$w->refresh()->site_host, $w->host_key]);
    }

    public function test_هويةُ_الموقع(): void
    {
        foreach (['https://Shop.Example.COM/' => 'shop.example.com', 'www.example.com' => 'example.com', 'https://www.co/' => 'www.co', 'http://127.0.0.1/' => null, 'https://[::1]/' => null, 'http://localhost/' => null, 'مواقع بلا رابط' => null, '' => null, 'javascript:alert(1)' => null, 'https://user:pw@example.com/a' => 'example.com', 'https://apps.apple.com/kw/app/x/id1?mt=8' => 'apps.apple.com/kw/app/x/id1', 'https://play.google.com/store/apps/details?id=com.a.b&hl=ar' => 'play.google.com/store/apps/details?id=com.a.b'] as $url => $site) {
            $this->assertSame($site, WebHost::site((string) $url), (string) $url);
        }
        $this->assertNull(WebHost::site(null));
        $this->assertSame(['salla.sa/متجر-نور', 'متجر.example.test', 'example.com'], array_map(fn ($u) => WebHost::shown((string) WebHost::site($u)), ['https://salla.sa/متجر-نور/', 'https://متجر.example.test/a', 'https://www.example.com/a']));
        $long = WebHost::site('https://salla.sa/' . str_repeat('ك', 300));
        $this->assertStringStartsWith('salla.sa/ككك', WebHost::shown((string) $long));
        $this->assertStringNotContainsString('#', WebHost::shown((string) $long));
        $this->assertLessThanOrEqual(191, strlen((string) $long));
        $this->assertNotSame($long, WebHost::site('https://salla.sa/' . str_repeat('ك', 299) . 'ل'));
    }
}
