<?php

namespace Tests\Feature\Strategy;

use App\Models\Client;
use App\Models\Competitor;
use App\Models\Service;
use App\Models\Strategy\CompetitorItem;
use App\Models\Strategy\CompetitorPrice;
use App\Models\User;
use App\Support\Insights\Strategy\Market\RivalBook;
use App\Support\Insights\Strategy\Market\RivalDesk;
use App\Support\Insights\Strategy\SectionAccess;
use Tests\TestCase;

/** من يرى ماذا: شركةٌ أخرى، ودورٌ بلا الوحدة، وقدرةٌ مطفأة، وحقلُ سعرٍ محجوب من كلِّ جهة */
class MarketAccessTest extends TestCase
{
    use MarketFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootMarket();
    }

    private function sees(User $u, string $what = 'باقة النمو'): bool
    {
        return str_contains((string) $this->actingAs($u)->get(route('market.index'))->getContent(), $what);
    }

    public function test_شركةٌ_أخرى_لا_ترى_ولا_تكتب(): void
    {
        $i = $this->link($this->item());
        $other = $this->company('شركة باء');
        $this->feature(SectionAccess::MARKET, $other);
        $far = $this->reader([$other->id], self::marketMatrix());
        $this->assertTrue($this->sees($this->rep));
        $this->assertFalse($this->sees($far));
        $this->assertSame([], RivalBook::items($far, (string) $this->co->id)['rows']);
        $this->get(route('market.index', ['company' => $this->co->id]))->assertNotFound();
        $this->get(route('market.rival', ['id' => $this->rival->id, 'company' => $this->co->id]))->assertNotFound();
        // المنافسُ بلا شركةٍ يفتحه كلاهما، ولا يرى أحدٌ أصنافَ الآخر
        $this->get(route('market.rival', $this->rival->id))->assertOk()->assertDontSee('باقة النمو');
        foreach ([['do' => 'price', 'amount' => '1', 'currency' => 'KWD', 'seen_on' => '2026-07-01', 'price_url' => 'https://a.example.test'], ['do' => 'state', 'state' => 'gone'], ['do' => 'unlink'], ['do' => 'task']] as $in) $this->post(route('market.act'), $in + ['item' => $i->id])->assertNotFound();
        $this->post(route('market.act'), ['do' => 'add', 'company' => $this->co->id, 'rival' => $this->rival->id, 'name' => 'x', 'period' => 'once'])->assertNotFound();
        $this->assertSame(['shown', 1], [$i->refresh()->state, CompetitorPrice::count()]);
    }

    public function test_منافسٌ_لخدمة_شركةٍ_لا_تتابعه_غيرُها(): void
    {
        $other = $this->company('شركة باء');
        $this->feature(SectionAccess::MARKET, $other);
        $theirs = Competitor::create(['name' => 'منافس باء وحدها', 'service_id' => Service::create(['name' => 'خدمة باء', 'company_id' => $other->id])->id]);
        $both = $this->reader([$this->co->id, $other->id], self::marketMatrix());
        $this->assertFalse(RivalBook::rivals($both, (string) $this->co->id)->contains('id', $theirs->id));
        $this->assertTrue(RivalBook::rivals($both, (string) $other->id)->contains('id', $theirs->id));
        $this->actingAs($both)->get(route('market.rival', ['id' => $theirs->id, 'company' => $this->co->id]))->assertNotFound();
        $this->post(route('market.act'), ['do' => 'add', 'company' => $this->co->id, 'rival' => $theirs->id, 'name' => 'x', 'period' => 'once'])->assertNotFound();
        $this->assertSame(0, CompetitorItem::count());
    }

    public function test_سجلُّ_المنافس_يدلُّ_على_أصنافه_لمن_يقرؤها(): void
    {
        $this->item();
        $record = route('m.show', ['competitors', $this->rival->id]);
        $this->actingAs($this->rep)->get($record)->assertOk()->assertSee('أصنافُه وأسعارُها')->assertSee('صنف واحد');
        $far = $this->reader([$this->company('شركة باء')->id], self::marketMatrix());
        $this->actingAs($far)->get($record)->assertOk()->assertDontSee('أصنافُه وأسعارُها');
        $this->feature(SectionAccess::MARKET, null, false);
        $this->actingAs($this->rep)->get($record)->assertOk()->assertDontSee('أصنافُه وأسعارُها');
    }

    public function test_بلا_الوحدة_أو_بقدرةٍ_مطفأة(): void
    {
        $this->link($this->item());
        $blind = $this->reader([$this->co->id], ['services' => ['v' => 1]]);
        $this->actingAs($blind)->get(route('market.index'))->assertForbidden();
        $this->assertSame([], SectionAccess::companyIds(SectionAccess::MARKET, $blind));
        $this->actingAs($this->reader([$this->co->id], self::marketMatrix(), ['scope' => 'proj']))->get(route('market.index'))->assertForbidden();
        $oneClient = $this->reader([$this->co->id], self::marketMatrix());
        $oneClient->update(['clients' => [(string) Client::create(['name' => 'عميل', 'company_id' => $this->co->id])->id]]);
        $this->actingAs($oneClient->refresh())->get(route('market.index'))->assertForbidden();

        $this->assertTrue(SectionAccess::offers(SectionAccess::MARKET, $this->rep));
        $this->feature(SectionAccess::MARKET, null, false);
        $this->assertFalse(SectionAccess::offers(SectionAccess::MARKET, $this->rep));
        $this->assertTrue(SectionAccess::offers(SectionAccess::MARKET, $this->owner), 'المالكُ يجده ليفعّله');
        $this->assertFalse($this->sees($this->rep));
        $this->get(route('market.index'))->assertOk()->assertSee('لم تُفعَّل متابعةُ السوق');
        $this->get(route('market.rival', $this->rival->id))->assertNotFound();
        $this->post(route('market.act'), ['do' => 'state', 'item' => CompetitorItem::sole()->id, 'state' => 'gone'])->assertNotFound();
        $this->assertSame('shown', CompetitorItem::sole()->state);
    }

    public function test_من_يقرأ_ولا_يعدّل(): void
    {
        $i = $this->link($this->item());
        $eyes = $this->reader([$this->co->id], ['competitors' => ['v' => 1], 'services' => ['v' => 1]]);
        $this->actingAs($eyes)->get(route('market.rival', $this->rival->id))->assertOk()->assertSee('أرخص منا بـ10٪')->assertDontSee('سجّل سعراً')->assertDontSee('أضف الصنف');
        foreach ([['do' => 'price', 'item' => $i->id, 'amount' => '1', 'currency' => 'KWD', 'seen_on' => '2026-07-01', 'price_url' => 'https://a.example.test'], ['do' => 'add', 'rival' => $this->rival->id, 'name' => 'x', 'period' => 'once'], ['do' => 'unlink', 'item' => $i->id]] as $in) $this->post(route('market.act'), $in)->assertForbidden();
        $this->assertSame([1, 1], [CompetitorItem::count(), CompetitorPrice::count()]);
    }

    public function test_حجبُ_أسعارهم_يحجب_كلَّ_ما_يدلُّ_عليها(): void
    {
        $this->rival->update(['pricing' => 'من 733 في الشهر', 'price_from' => '733', 'currency' => 'د.ك']);
        $i = $this->link($this->item(['amount' => '44.733']));
        foreach (['priceFrom', 'priceTo', 'currency', 'pricing'] as $f) {
            $u = $this->reader([$this->co->id], self::marketMatrix(), ['field_rules' => ['competitors' => [$f => 'hide']]]);
            foreach ([route('market.index'), route('market.rival', $this->rival->id)] as $url) {
                $html = (string) $this->actingAs($u)->get($url)->assertOk()->getContent();
                foreach (['44.733', '733', 'أرخص منا'] as $secret) $this->assertStringNotContainsString($secret, self::plainText($html), $f);
                $this->assertStringContainsString('أسعارُ المنافسين محجوبةٌ عن دورك', $html);
            }
            $this->post(route('market.act'), ['do' => 'price', 'item' => $i->id, 'amount' => '1', 'currency' => 'KWD', 'seen_on' => '2026-07-01', 'price_url' => 'https://a.example.test'])->assertForbidden();
        }
        // للقراءة فقط: يرى ولا يسجّل
        $ro = $this->reader([$this->co->id], self::marketMatrix(), ['field_rules' => ['competitors' => ['priceFrom' => 'ro']]]);
        $this->actingAs($ro)->get(route('market.rival', $this->rival->id))->assertSee('44.733')->assertDontSee('سجّل سعراً');
        $this->post(route('market.act'), ['do' => 'price', 'item' => $i->id, 'amount' => '1', 'currency' => 'KWD', 'seen_on' => '2026-07-01', 'price_url' => 'https://a.example.test'])->assertForbidden();
        $this->assertSame(1, CompetitorPrice::count());
    }

    public function test_حالُ_المنافس_وبلدُه_لمن_يراهما(): void
    {
        $this->rival->update(['market' => 'أسواق المشرق', 'status' => 'خرج من السوق']);
        $this->item();
        $this->actingAs($this->rep)->get(route('market.rival', $this->rival->id))->assertSee('أسواق المشرق');
        $this->get(route('market.index'))->assertSee('خرج من السوق');
        $u = $this->reader([$this->co->id], self::marketMatrix(), ['field_rules' => ['competitors' => ['market' => 'hide', 'status' => 'hide']]]);
        $this->actingAs($u)->get(route('market.rival', $this->rival->id))->assertOk()->assertSee('باقة النمو')->assertDontSee('أسواق المشرق');
        $this->get(route('market.index'))->assertOk()->assertSee('متاجر الخليج')->assertDontSee('خرج من السوق');
    }

    public function test_حجبُ_سعرنا_لا_يُستنتج_من_الفرق(): void
    {
        $this->service->update(['price' => '51.717']);
        $this->link($this->item());
        $u = $this->reader([$this->co->id], self::marketMatrix(), ['field_rules' => ['services' => ['price' => 'hide']]]);
        foreach ([route('market.index'), route('market.rival', $this->rival->id)] as $url) {
            $text = self::plainText((string) $this->actingAs($u)->get($url)->assertOk()->getContent());
            foreach (['51.717', 'أرخص منا', 'أغلى منا', '13٪'] as $secret) $this->assertStringNotContainsString($secret, $text);
            $this->assertStringContainsString('سعرُنا محجوبٌ عن دورك', $text);
            $this->assertStringContainsString('45.000', $text);
        }
        // ومن لا يرى الخدمةَ أصلاً لا يُسمّى له ما رُبط به
        $none = $this->reader([$this->co->id], ['competitors' => ['v' => 1]]);
        $text = self::plainText((string) $this->actingAs($none)->get(route('market.rival', $this->rival->id))->assertOk()->getContent());
        $this->assertStringNotContainsString('باقة المتاجر', $text);
        $this->assertStringNotContainsString('أرخص منا', $text);
    }

    public function test_لا_يُربط_بصنفٍ_لا_يراه_أو_لشركةٍ_أخرى(): void
    {
        $i = $this->item();
        $other = Service::create(['name' => 'خدمة باء', 'company_id' => $this->company('شركة باء')->id, 'price' => '9']);
        $noService = $this->reader([$this->co->id], ['competitors' => ['v' => 1, 'e' => 1]]);
        foreach ([[$this->rep, $other->id], [$noService, $this->service->id]] as [$u, $id]) {
            try {
                $this->link($i, [], 'services:' . $id, $u);
                $this->fail('رُبط بما لا يراه');
            } catch (\Illuminate\Validation\ValidationException $e) {
                $this->assertSame(['ours'], array_keys($e->errors()));
            }
        }
        $this->assertNull($i->refresh()->our_id);
    }

    public function test_التدقيقُ_بلا_مبلغ(): void
    {
        $i = $this->link($this->item(['amount' => '44.733']));
        RivalDesk::withdraw($this->rep, $i, CompetitorPrice::sole()->id, 'السعرُ 54.733 لا 44.733');
        $log = \App\Models\AuditEntry::query()->where('action', RivalDesk::AUDIT_ACTION)->orderBy('id')->get();
        $this->assertSame(['إضافة صنف: باقة النمو', 'تسجيل سعر: باقة النمو', 'ربط بصنفٍ لنا: باقة النمو', 'سحب سعر: باقة النمو'], $log->pluck('name')->all());
        $this->assertSame([(string) $this->co->id], $log->pluck('company_id')->unique()->values()->all());
        foreach (['44.733', '54.733'] as $no) $this->assertStringNotContainsString($no, (string) $log->toJson());
        $this->assertSame([$i->id], $log->map(fn ($a) => $a->after['item'] ?? null)->unique()->values()->all());
    }

    /** المنافسُ سجلٌّ مشترك: تاريخُه لا يقول لشركةٍ من عمل فيه في أخرى ولا لماذا سحب سعراً */
    public function test_تاريخُ_المنافس_لا_يحمل_ما_فعلته_شركةٌ_أخرى(): void
    {
        $this->rep->update(['name' => 'هند المطيري']);
        $this->actingAs($this->rep);
        RivalDesk::withdraw($this->rep, $this->item(['amount' => '44.733']), CompetitorPrice::sole()->id, 'السعرُ 54.733 لا 44.733');
        \App\Support\Insights\Strategy\Market\PageDesk::add($this->rep, (string) $this->co->id, ['url' => 'https://rival.example.test/plans', 'name' => 'أسعارُ باقاتهم', 'every' => 'day', 'rival' => $this->rival->id]);
        $masked = $this->reader([$this->co->id], self::marketMatrix(), ['field_rules' => ['competitors' => ['priceFrom' => 'hide']]]);
        foreach ([$this->reader([$this->company('شركة باء')->id], self::marketMatrix()), $masked] as $u) {
            $html = (string) $this->actingAs($u)->get(route('m.show', ['competitors', $this->rival->id]))->assertOk()->assertSee('ما جرى على هذا السجل')->getContent();
            foreach (['44.733', '54.733', RivalDesk::AUDIT_ACTION, 'مراقبة الصفحات'] as $no) $this->assertStringNotContainsString($no, $html, $no);
            $this->assertStringNotContainsString('هند المطيري', \Illuminate\Support\Str::betweenFirst($html, 'ما جرى على هذا السجل', '</section>'));
        }
    }
}
