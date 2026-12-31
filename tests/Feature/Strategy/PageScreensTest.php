<?php

namespace Tests\Feature\Strategy;

use App\Models\AuditEntry;
use App\Models\Competitor;
use App\Models\Service;
use App\Models\Strategy\WatchedPage;
use App\Models\Strategy\WatchedPageChange;
use App\Models\Task;
use App\Models\User;
use App\Support\Insights\Strategy\Market\PageBook;
use App\Support\Insights\Strategy\Market\PageDesk;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Ops\AlertFindings;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** شاشةُ الصفحات المراقَبة، ومن يراها ومن يكتب فيها */
class PageScreensTest extends TestCase
{
    use PageFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPages();
    }

    private function send(array $in, ?User $u = null)
    {
        return $this->actingAs($u ?? $this->rep)->post(route('market.pages.act'), $in);
    }

    private function text(User $u): string
    {
        return html_entity_decode(strip_tags(static::withoutOpaqueIds((string) $this->actingAs($u)->get(route('market.pages'))->getContent())));
    }

    public function test_الطريقُ_كاملاً(): void
    {
        $this->item(['price_url' => 'http://www.rival.example.test/plans/?utm_source=ad']);
        $this->actingAs($this->rep)->get(route('market.rival', $this->rival->id))->assertOk()->assertSee('راقب صفحتَه');
        $this->get(route('market.pages', ['url' => self::PAGE, 'name' => 'سعر باقة النمو', 'rival' => $this->rival->id]))->assertOk()->assertSee('ابدأ بصفحةٍ تهمّك')->assertSee('value="' . self::PAGE . '"', false)->assertSee('سعر باقة النمو');
        $this->assertSame(0, WatchedPage::count(), 'الرابطُ يملأ النموذجَ ولا يحفظ');
        $r = $this->send(['do' => 'add', 'company' => $this->co->id, 'url' => self::PAGE, 'name' => 'أسعار باقاتهم', 'rival' => $this->rival->id])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('أُضيفت الصفحة. قُرئت الصفحة. نخبرك حين يتغيّر شيءٌ فيها.', $r->getSession()->get('ok'));
        $p = WatchedPage::sole();
        $this->get(route('market.pages'))->assertOk()->assertSee('لا شيء ينتظر من يقرؤه')->assertSee('كما هي منذ 2026-07-02')->assertSee('قُرئ اليوم 1 من حدِّ 60');
        $this->get(route('market.rival', $this->rival->id))->assertSee('صفحاتُه التي نراقبها');

        $this->next('2026-07-04', ['باقة البداية 20 د.ك شهرياً', 'باقة النمو <b>39</b> د.ك شهرياً', '&lt;script&gt;alert(1)&lt;/script&gt; عرض الصيف']);
        $this->get(route('market.pages'))->assertOk()->assertSeeInOrder(['ما تغيّر ولم يُقرأ', 'يوليو', 'أسعار باقاتهم', 'جدّ فيها سطران', 'باقة النمو 39 د.ك شهرياً', 'رأينا فيها سعرَ «باقة النمو»', '45.000', 'سجّل سعرَه اليوم'])->assertDontSee('<script>alert(1)', false);
        $this->send(['do' => 'task', 'page' => $p->id])->assertSessionHasNoErrors();
        $this->send(['do' => 'task', 'page' => $p->id]);
        $this->assertSame([(string) $this->co->id, 'market'], [(string) Task::sole()->company_id, Task::sole()->meta['origin']['kind']]);
        $this->send(['do' => 'done', 'page' => $p->id, 'change' => WatchedPageChange::sole()->id])->assertSessionHasNoErrors();
        $this->get(route('market.pages'))->assertSee('لا شيء ينتظر من يقرؤه')->assertSee('قرأه ' . $this->rep->name);

        $this->send(['do' => 'edit', 'page' => $p->id, 'name' => 'باقاتهم', 'words' => 'النمو', 'every' => 'week', 'rival' => ''])->assertSessionHasNoErrors();
        $this->assertSame(['باقاتهم', 'النمو', 'week', null, 'read'], [$p->refresh()->name, $p->words, $p->every, $p->competitor_id, $p->last]);
        $this->send(['do' => 'off', 'page' => $p->id])->assertSessionHasNoErrors();
        $this->get(route('market.pages'))->assertSee('متوقفة');
        // من يضيفها ثانيةً يستأنفها، ومن يضيفها وهي قائمة يُقال له
        $this->send(['do' => 'add', 'url' => 'rival.example.test/plans/', 'name' => 'أسعارهم من جديد'])->assertSessionHasNoErrors();
        $this->assertSame([1, 'on', 'أسعارهم من جديد'], [WatchedPage::count(), $p->refresh()->state, $p->name]);
        $this->assertSame('هذه الصفحةُ مراقَبةٌ من قبل باسم «أسعارهم من جديد».', $this->send(['do' => 'add', 'url' => self::PAGE, 'name' => 'ثانية'])->getSession()->get('errors')->first('url'));
        $this->assertSame(['مراقبة صفحة: أسعار باقاتهم', 'قراءة تغيُّر صفحة: أسعار باقاتهم', 'تعديل صفحةٍ مراقَبة: باقاتهم', 'إيقاف مراقبة صفحة: باقاتهم', 'استئناف مراقبة صفحة: أسعارهم من جديد'], AuditEntry::query()->where('action', PageDesk::AUDIT_ACTION)->orderBy('id')->pluck('name')->all());
    }

    /** صفحةُ أسعارٍ واحدة تحمل باقاتٍ كثيرة: تغيّرت، فيُذكر كلُّ سعرٍ رأيناه فيها ليُرى من جديد */
    public function test_كلُّ_سعرٍ_رأيناه_في_الصفحة_يُذكر_حين_تتغيّر(): void
    {
        foreach (range(1, 5) as $n) $this->item(['name' => "باقة {$n}"]);
        $this->watch();
        $this->next('2026-07-04', ['كلُّ الباقات بنصف السعر']);
        $text = $this->text($this->rep);
        foreach (range(1, 5) as $n) $this->assertStringContainsString("رأينا فيها سعرَ «باقة {$n}»", $text);
    }

    public function test_مدخلٌ_معطوب_يقول_ما_يُصلحه(): void
    {
        foreach ([['url' => ''], ['url' => 'https://127.0.0.1/'], ['name' => ''], ['every' => 'hour'], ['rival' => 'x'], ['words' => str_repeat('ك', 161)], ['url' => ['x']]] as $bad) $this->send($bad + ['do' => 'add', 'url' => self::PAGE, 'name' => 'س'])->assertSessionHasErrors(array_key_first($bad));
        $this->send(['do' => 'nothing', 'page' => $this->watch()->id])->assertStatus(422);
        $this->send(['do' => ['x']])->assertStatus(302);
        $this->get(route('market.pages', ['url' => ['x'], 'name' => '"><script>', 'rival' => ['y']]))->assertOk()->assertDontSee('"><script>', false);
        $this->assertSame([1, 2], [WatchedPage::count(), count($this->asked)]);
    }

    public function test_شركةٌ_أخرى_ودورٌ_بلا_الوحدة_وقدرةٌ_مطفأة(): void
    {
        $p = $this->watch();
        $this->next('2026-07-03', ['باقة النمو 39 د.ك شهرياً مع دعمٍ كامل']);
        $other = $this->company('شركة باء');
        $this->feature(SectionAccess::MARKET, $other);
        $far = $this->reader([$other->id], self::marketMatrix());
        $acts = [['do' => 'look'], ['do' => 'off'], ['do' => 'done', 'change' => 1], ['do' => 'task'], ['do' => 'edit', 'name' => 'س']];
        $this->assertStringContainsString('باقة النمو 39', $this->text($this->rep));
        $this->assertStringNotContainsString('أسعار باقاتهم', $this->text($far));
        $this->get(route('market.pages', ['company' => $this->co->id]))->assertNotFound();
        foreach ($acts as $in) $this->send($in + ['page' => $p->id], $far)->assertNotFound();
        $this->send(['do' => 'add', 'company' => $this->co->id, 'url' => 'https://a.example.test/', 'name' => 'س'], $far)->assertNotFound();

        $blind = $this->reader([$this->co->id], ['services' => ['v' => 1]]);
        $this->actingAs($blind)->get(route('market.pages'))->assertForbidden();
        $this->send(['do' => 'look', 'page' => $p->id], $blind)->assertForbidden();
        $eyes = $this->reader([$this->co->id], ['competitors' => ['v' => 1]]);
        $this->actingAs($eyes)->get(route('market.pages'))->assertOk()->assertSee('باقة النمو 39')->assertDontSee('قرأتُه')->assertDontSee('راقب الصفحة');
        foreach ([$acts[0], $acts[1], $acts[2], $acts[4]] as $in) $this->send($in + ['page' => $p->id], $eyes)->assertForbidden();

        $this->feature(SectionAccess::MARKET, null, false);
        $this->assertStringNotContainsString('أسعار باقاتهم', $this->text($this->rep));
        foreach ($acts as $in) $this->send($in + ['page' => $p->id])->assertNotFound();
        $this->assertSame(['on', null], [$p->refresh()->state, WatchedPageChange::sole()->done_at]);
    }

    public function test_صفحةُ_منافسٍ_لا_يقرؤه_لا_تظهر(): void
    {
        $other = $this->company('شركة باء');
        $theirs = Competitor::create(['name' => 'منافس باء', 'service_id' => Service::create(['name' => 'خدمة باء', 'company_id' => $other->id])->id]);
        // صفحةٌ لمنافسٍ لا يُتابَع في هذه الشركة لا تُكتب
        $this->send(['do' => 'add', 'url' => self::PAGE, 'name' => 'س', 'rival' => $theirs->id])->assertNotFound();
        $p = $this->watch();
        // نُقل المنافسُ إلى خدمةِ شركةٍ أخرى: صفحتُه لا تبقى ظاهرةً لمن لم يعد يقرؤه
        Competitor::query()->whereKey($this->rival->id)->update(['service_id' => $theirs->service_id]);
        $this->assertSame([], PageBook::pages($this->rep, (string) $this->co->id));
        $this->send(['do' => 'look', 'page' => $p->id])->assertNotFound();
        // ومن كتب العنوانَ نفسَه لا يُسمّى له ما لا يراه
        $this->assertSame('هذه الصفحةُ مراقَبةٌ من قبل لهذه الشركة.', $this->send(['do' => 'add', 'url' => self::PAGE, 'name' => 'ثانية'])->getSession()->get('errors')->first('url'));
    }

    public function test_من_حُجبت_عنه_الأسعارُ_لا_يرى_ما_تغيّر(): void
    {
        $this->item();
        $p = $this->watch(['words' => 'النمو']);
        $this->next('2026-07-03', ['باقة النمو 39.733 د.ك شهرياً مع دعمٍ كامل']);
        $masked = $this->reader([$this->co->id], self::marketMatrix(), ['field_rules' => ['competitors' => ['priceFrom' => 'hide']]]);
        $text = $this->text($masked);
        foreach (['39.733', '45 د.ك', '45.000'] as $secret) $this->assertStringNotContainsString($secret, $text);
        $this->assertStringContainsString('نصُّ ما تغيّر محجوبٌ عن دورك', $text);
        $this->assertStringContainsString('جدّ فيها سطر واحد', $text);
        $this->assertStringNotContainsString('39.733', (string) json_encode(PageBook::pages($masked, (string) $this->co->id), JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('39.733', $this->text($this->rep));
        // والتنبيهُ يصل كليهما: لا نصَّ من الصفحة فيه
        $this->assertSame(1, AlertFindings::visible(DB::table('alert_instances'), $masked)->where('dedup_key', 'like', 'market:page:%')->count());
        $this->assertSame($p->id, $this->shown($p, $masked)['id']);
    }

    public function test_حالاتٌ_فارغة_صادقة(): void
    {
        $eyes = $this->reader([$this->co->id], ['competitors' => ['v' => 1]]);
        $this->actingAs($eyes)->get(route('market.pages'))->assertOk()->assertSee('لا صفحةَ مراقَبةً لهذه الشركة');
        $this->feature(SectionAccess::MARKET, null, false);
        $this->get(route('market.pages'))->assertOk()->assertSee('لم تُفعَّل متابعةُ السوق');
        $this->actingAs($this->owner)->get(route('market.pages'))->assertOk()->assertSee('مركز القدرات');
    }

    public function test_شركتان_تراقبان_العنوانَ_نفسَه(): void
    {
        $other = $this->company('شركة باء');
        $this->feature(SectionAccess::MARKET, $other);
        $far = $this->reader([$other->id], self::marketMatrix());
        $this->watch();
        $this->send(['do' => 'add', 'company' => $other->id, 'url' => self::PAGE, 'name' => 'عندنا أيضاً'], $far)->assertSessionHasNoErrors();
        $this->assertSame([2, 1], [WatchedPage::count(), WatchedPage::query()->where('company_id', $other->id)->count()]);
    }
}
