<?php

namespace Tests\Feature\Research;

use App\Models\Strategy\CompetitorItem;
use App\Models\Strategy\CompetitorPrice;
use App\Models\Strategy\MarketFact;
use App\Models\Strategy\PageFact;
use App\Models\Strategy\PageVersion;
use App\Models\Strategy\WatchedPage;
use App\Models\User;
use App\Support\Insights\Strategy\Entry\EntryDesk;
use App\Support\Insights\Strategy\Market\PageDesk;
use App\Support\Insights\Strategy\Market\PageFinds;
use App\Support\Insights\Strategy\Market\RivalDesk;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Research\Extraction\PriceLines;
use App\Support\Research\Extraction\StatedPrice;
use App\Support\Research\Rules\ReadingStop;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Strategy\PageFixture;
use Tests\TestCase;

/** (C-051، E-028) ما يُستخرج من صفحةٍ زرناها: بسطرها حرفاً ورابطها ويومها، ولا يُكتب حتى يقبله من رآه كما هو الآن */
class PageFindsTest extends TestCase
{
    use PageFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPages();
        $this->travelTo('2027-03-01 10:00:00');
    }

    /** @return array<string, mixed> */
    private function finds(WatchedPage $p, ?User $u = null): array
    {
        return PageFinds::of($u ?? $this->rep, [$p->id])[$p->id] ?? [];
    }

    private function send(string $do, WatchedPage $p, array $x, ?User $u = null)
    {
        return $this->actingAs($u ?? $this->rep)->post(route('market.pages.act'), $x + ['do' => $do, 'page' => $p->id]);
    }

    public function test_a_stated_price_carries_what_stated_it_and_enters_nothing_by_itself(): void
    {
        $p = $this->shop('باقة النمو', '45');
        $f = $this->finds($p)['waiting'];
        $said = '{"@type":"Product","name":"باقة النمو","offers":{"@type":"Offer","price":"45","priceCurrency":"KWD"}}';
        $this->assertSame([['باقة النمو', '45', 'KWD', $said, self::PAGE, '2027-03-01']], array_map(fn ($x) => [$x['name'], $x['amount'], $x['currency'], $x['passage'], $x['url'], $x['read_on']], $f));
        $this->assertSame([0, 0], [CompetitorPrice::count(), CompetitorItem::count()]);
        $this->actingAs($this->rep)->get(route('market.pages'))->assertOk()->assertSee('باقة النمو 45 د.ك')->assertSee($said)->assertSee('لم يُختر مزوّد بحث');

        $this->send('accept', $p, ['fact' => $f[0]['id'], 'seen' => str_repeat('a', 64), 'name' => 'باقة النمو'])->assertSessionHasErrors('fact');
        // صنفٌ سعرُه في السجلّ شهريّ: لا يُكتب عليه ثمنُ الشيء كلِّه
        $monthly = RivalDesk::add($this->rep, (string) $this->co->id, (string) $this->rival->id, ['name' => 'باقة', 'period' => 'month']);
        $this->send('accept', $p, ['fact' => $f[0]['id'], 'seen' => $f[0]['seen'], 'item' => $monthly->id])->assertSessionHasErrors('item');
        $this->send('accept', $p, ['fact' => $f[0]['id'], 'seen' => $f[0]['seen'], 'name' => 'باقة النمو'])->assertSessionHasNoErrors()->assertRedirect();
        $price = CompetitorPrice::sole();
        $this->assertSame(['45.000', 'KWD', '2027-03-01', self::PAGE, (string) $this->rep->id], [(string) $price->amount, $price->currency, $price->seen_on->toDateString(), $price->url, (string) $price->seen_by]);
        $this->assertStringContainsString($said, $price->note);
        $this->assertSame('once', CompetitorItem::where('name', 'باقة النمو')->sole()->period);
        // ضغطتان: مرّةٌ واحدة
        $this->send('accept', $p, ['fact' => $f[0]['id'], 'seen' => $f[0]['seen'], 'name' => 'باقة النمو'])->assertSessionHasErrors('fact');
        $this->assertSame(1, CompetitorPrice::count());
        $this->assertStringNotContainsString('45', (string) DB::table('audits')->where('action', PageFinds::AUDIT_ACTION)->value('name'));
    }

    /** الكلامُ لا يُقرأ منه سعر: سطرُه بما حوله، وخاناتٌ فارغةٌ يملؤها إنسان، ويُحفظ أنه كتبها */
    public function test_a_price_in_words_is_read_and_typed_by_a_person(): void
    {
        $p = $this->watch(['facts' => '1']);
        $f = $this->finds($p);
        $v = PageVersion::sole();
        $this->assertSame([[], 2], [$f['waiting'], $f['unsure']]);
        $this->assertSame([['line' => 'باقة البداية 20 د.ك شهرياً', 'before' => ['باقات متاجر الخليج'], 'after' => ['باقة النمو 45 د.ك شهرياً', 'دعمٌ على مدار الساعة لكل الباقات']], 'باقة النمو 45 د.ك شهرياً'], [$f['versions'][0]['lines'][1], $f['versions'][0]['lines'][2]['line']]);
        $html = $this->actingAs($this->rep)->get(route('market.pages'))->assertOk()->assertSee('اقرأها واكتب السعر بنفسك')->assertSee('باقة النمو 45 د.ك شهرياً')->getContent();
        foreach (['amount', 'name'] as $k) $this->assertMatchesRegularExpression('~<input class="inp[^"]*" name="' . $k . '"[^>]* value="">~', $html, 'خانةٌ مملوءة');
        $this->assertDoesNotMatchRegularExpression('~value="(?:20|45)(?:\.0+)?"~', $html);

        $in = ['version' => $v->id, 'line' => 2, 'name' => 'النمو', 'amount' => '45', 'currency' => 'KWD', 'for' => 'month'];
        foreach (['line' => 3, 'amount' => '', 'currency' => 'XXX', 'for' => '', 'name' => ''] as $k => $bad) $this->send('write', $p, [$k => $bad] + $in)->assertSessionHasErrors($k === 'name' ? 'item' : $k);
        $this->send('write', $p, ['for' => 'unit'] + $in)->assertSessionHasErrors('unit');
        // ما كتبه يبقى في خاناته وحدَها، ولا يدخل اسمَ الصفحة
        $this->get(route('market.pages'))->assertSee('name="name" maxlength="200" value="النمو"', false)->assertDontSee('maxlength="160" required value="النمو"', false);
        $this->assertSame([0, 0], [CompetitorPrice::count(), CompetitorItem::count()]);
        $this->send('write', $p, $in)->assertSessionHasNoErrors()->assertRedirect();
        $price = CompetitorPrice::sole();
        $item = CompetitorItem::sole();
        $this->assertSame(['45.000', 'KWD', '2027-03-01', self::PAGE, (string) $this->rep->id, 'كتبه قارئٌ من سطر الصفحة: باقة النمو 45 د.ك شهرياً', 'month'], [(string) $price->amount, $price->currency, $price->seen_on->toDateString(), $price->url, (string) $price->seen_by, $price->note, $item->period]);
        $t = PageFact::where('kind', 'typed')->sole();
        $this->assertSame(['accepted', (string) $this->rep->id, "competitor_prices:{$price->id}", '2027-03-01'], [$t->state, (string) $t->decided_by, $t->became, $t->read_at?->toDateString()]);
        $this->assertSame("باقات متاجر الخليج\nباقة البداية 20 د.ك شهرياً\nباقة النمو 45 د.ك شهرياً\nدعمٌ على مدار الساعة لكل الباقات", $t->passage);
        $audit = DB::table('audits')->where('action', PageFinds::AUDIT_ACTION)->sole();
        $this->assertStringNotContainsString('45', $audit->name . '');

        // الصنفُ نفسُه: لشهرٍ يُقبل، وللسنة وللوحدة لا. وضغطتان سعرٌ واحد
        $this->send('write', $p, ['item' => $item->id, 'name' => ''] + $in)->assertSessionHasNoErrors();
        foreach ([['for' => 'year'], ['for' => 'unit', 'unit' => 'كيلو']] as $x) $this->send('write', $p, $x + ['item' => $item->id, 'name' => ''] + $in)->assertSessionHasErrors('item');
        $this->assertSame([1, 1], [CompetitorPrice::count(), PageFact::where('kind', 'typed')->count()]);
        $this->send('write', $p, ['for' => 'unit', 'unit' => 'كيلو', 'name' => 'قهوة'] + $in)->assertSessionHasNoErrors();
        $kilo = CompetitorItem::where('name', 'قهوة')->sole();
        $this->assertSame(['لكل كيلو', 'once'], [$kilo->size, $kilo->period]);
        $this->send('write', $p, ['for' => 'once', 'item' => $kilo->id] + $in)->assertSessionHasErrors('item');

        // صفحةُ منافسٍ غيره، ونسخةٌ فات أوانُها، واستخراجٌ أُوقف
        $other = RivalDesk::add($this->rep, (string) $this->co->id, (string) $this->secondRival()->id, ['name' => 'غيره', 'period' => 'month']);
        $this->send('write', $p, ['item' => $other->id] + $in)->assertSessionHasErrors('item');
        $this->next('2027-03-03', ['باقة النمو 49 د.ك شهرياً', 'دعمٌ على مدار الساعة لكل الباقات']);
        $this->send('write', $p, ['line' => 1, 'name' => 'ب'] + $in)->assertSessionHasErrors('line');
        PageDesk::edit($this->rep, $p->refresh(), ['name' => $p->name, 'rival' => $this->rival->id, 'facts' => '0']);
        $this->send('write', $p, ['version' => PageVersion::max('id'), 'line' => 1, 'name' => 'ج'] + $in)->assertSessionHasErrors('line');
        $this->assertSame(2, CompetitorPrice::count());
    }

    private function secondRival(): \App\Models\Competitor
    {
        $r = $this->rival->replicate();
        $r->name = 'منافسٌ ثانٍ';
        $r->save();

        return $r;
    }

    private function shop(string $name, string $price, array $x = []): WatchedPage
    {
        $this->web[self::PAGE] = self::product($name, $price, "{$name} {$price} د.ك");

        return $this->watch($x + ['facts' => '1']);
    }

    /** تقرأ الجولةُ صفحةَ صنفٍ في يومٍ لاحق */
    private function nextProduct(string $day, string $name, string $price, string $more = ''): void
    {
        $this->travelTo($day . ' 10:00');
        $this->web[self::PAGE] = self::product($name, $price, "{$name} {$price} د.ك", more: $more);
        $this->artisan('hub:page-watch')->assertExitCode(0);
    }

    public function test_what_changed_after_it_was_shown_is_not_accepted(): void
    {
        $p = $this->shop('باقة النمو', '45');
        $f = $this->finds($p)['waiting'][0];
        $this->nextProduct('2027-03-03', 'باقة النمو', '49');
        $this->send('accept', $p, ['fact' => $f['id'], 'seen' => $f['seen'], 'name' => 'باقة النمو'])->assertSessionHasErrors('fact');
        $this->assertSame(0, CompetitorPrice::count());
        $now = $this->finds($p);
        $this->assertSame(['49'], array_column($now['waiting'], 'amount'));
        $this->assertSame([['باقة النمو 45 د.ك'], ['باقة النمو 49 د.ك'], '2027-03-01'], [$now['versions'][0]['gone'], $now['versions'][0]['added'], $now['versions'][0]['before']]);
        $this->assertSame(2, PageVersion::count());
        // أُوقف الاستخراج: لا يُقبل ما بقي، ولا يُعرض
        PageDesk::edit($this->rep, $p->refresh(), ['name' => $p->name, 'rival' => $this->rival->id, 'facts' => '0']);
        $x = $now['waiting'][0];
        $this->send('accept', $p, ['fact' => $x['id'], 'seen' => $x['seen'], 'name' => 'أ'])->assertSessionHasErrors('fact');
        $this->get(route('market.pages'))->assertDontSee('احسم أمرَه')->assertDontSee('اقرأها واكتب السعر بنفسك');
    }

    public function test_one_refused_does_not_come_back_while_the_page_says_the_same(): void
    {
        $p = $this->shop('باقة البداية', '20');
        $f = $this->finds($p)['waiting'][0];
        $this->send('refuse', $p, ['fact' => $f['id'], 'seen' => $f['seen'], 'why' => ''])->assertSessionHasErrors('why');
        $this->send('refuse', $p, ['fact' => $f['id'], 'seen' => $f['seen'], 'why' => 'لا نبيع مثلها'])->assertSessionHasNoErrors();
        $this->nextProduct('2027-03-03', 'باقة البداية', '20', '. سطرٌ جديدٌ لا سعرَ فيه');
        $this->assertSame([[], 1, 2], [$this->finds($p)['waiting'], $this->finds($p)['refused'], PageVersion::count()]);
        $this->nextProduct('2027-03-05', 'باقة البداية', '22');
        $this->assertSame(['22'], array_column($this->finds($p)['waiting'], 'amount'));
    }

    public function test_other_pages_of_the_same_site_only_and_only_in_the_round(): void
    {
        $page = self::html(['دعمٌ على مدار الساعة لكل الباقات في كل الأيام']);
        $this->web[self::PAGE] = str_replace('</body>', '<a href="/about">من نحن</a><a href="/products/1">منتج</a><a href="https://else.example.test/price">غيرهم</a><a href="/private/price">خاص</a></body>', $page);
        $this->web['https://rival.example.test/robots.txt'] = [200, "User-agent: *\nDisallow: /private", ['Content-Type' => 'text/plain']];
        $this->web['https://rival.example.test/products/1'] = self::product('عطر العود 100 مل', '18.500', '18.500 د.ك');
        $p = $this->watch(['facts' => '1', 'within' => '2']);
        $this->assertNotContains('https://rival.example.test/products/1', $this->asked, 'لا ينتظرها إنسان');
        $this->travel(2)->days();
        $this->artisan('hub:page-watch')->assertExitCode(0);
        $this->assertContains('https://rival.example.test/products/1', $this->asked);
        foreach (['https://else.example.test/price', 'https://rival.example.test/private/price'] as $no) $this->assertNotContains($no, $this->asked);
        $f = $this->finds($p)['waiting'];
        $this->assertSame([['عطر العود 100 مل', '18.5', 'https://rival.example.test/products/1']], array_map(fn ($x) => [$x['name'], $x['amount'], $x['url']], $f));

        // المفتاحُ في وسط الموقع: الصفحةُ التاليةُ لا تُطلب
        $this->travel(2)->days();
        $this->asked = [];
        $html = $this->web[self::PAGE];
        $this->web[self::PAGE] = function () use ($html) { ReadingStop::stop($this->owner, 'شكوى'); return $html; };
        $this->artisan('hub:page-watch')->assertExitCode(0);
        $this->assertSame([self::PAGE], array_values(array_filter($this->asked, fn ($u) => ! str_ends_with($u, 'robots.txt'))));
    }

    public function test_an_answer_is_the_words_of_the_page_or_is_refused(): void
    {
        $m = EntryDesk::add($this->rep, (string) $this->co->id, ['name' => 'متاجر جدة', 'country' => 'السعودية']);
        $p = $this->watch(['facts' => '1']);
        $v = PageVersion::sole();
        $this->actingAs($this->rep)->get(route('market.pages.text', ['id' => $p->id, 'version' => $v->id]))->assertOk()->assertSee('دعمٌ على مدار الساعة');
        $in = ['version' => $v->id, 'market' => $m->id, 'question' => 'price', 'passage' => 'باقة النمو 45 د.ك شهرياً', 'number' => '45', 'currency' => 'KWD', 'counts' => 'باقة شهر'];
        $this->send('quote', $p, ['passage' => 'باقة النمو 40 د.ك شهرياً'] + $in)->assertSessionHasErrors('passage');
        $this->send('quote', $p, ['number' => '40'] + $in)->assertSessionHasErrors('number');
        $this->send('quote', $p, ['number' => '4'] + $in)->assertSessionHasErrors('number');
        $this->assertSame(0, MarketFact::count());
        $this->send('quote', $p, $in)->assertSessionHasNoErrors()->assertRedirect(route('markets.show', $m->id));
        $f = MarketFact::sole();
        $this->assertSame(['source', self::PAGE, '2027-03-01'], [$f->kind, $f->url, $f->seen_on->toDateString()]);
        $this->assertSame(['باقة النمو 45 د.ك شهرياً', "market_facts:{$f->id}"], [PageFact::where('kind', 'answer')->value('passage'), PageFact::where('kind', 'answer')->value('became')]);
        // تغيّرت الصفحةُ بعد أن فُتحت
        $this->next('2027-03-03', ['باقة النمو 49 د.ك شهرياً', 'دعمٌ على مدار الساعة لكل الباقات']);
        $this->send('quote', $p, $in)->assertSessionHasErrors('passage');
    }

    public function test_who_sees_and_who_decides(): void
    {
        $p = $this->shop('باقة النمو', '45');
        $v = PageVersion::sole();
        $f = $this->finds($p)['waiting'][0];
        $typed = ['version' => $v->id, 'line' => 1, 'name' => 'أ', 'amount' => '45', 'currency' => 'KWD', 'for' => 'once'];
        $other = $this->company('شركة باء');
        $this->feature(SectionAccess::MARKET, $other);
        $far = $this->reader([$other->id], self::marketMatrix());
        $none = $this->reader([$this->co->id], ['services' => ['v' => 1]]);
        $eyes = $this->reader([$this->co->id], ['competitors' => ['v' => 1]]);
        $masked = $this->reader([$this->co->id], self::marketMatrix(), ['field_rules' => ['competitors' => ['priceFrom' => 'hide']]]);
        foreach ([[$far, 404, 404], [$none, 403, 403], [$eyes, 200, 403], [$masked, 404, 403]] as $i => [$u, $read, $write]) {
            $u = User::find($u->id);
            $this->actingAs($u)->get(route('market.pages.text', ['id' => $p->id, 'version' => $v->id]))->assertStatus($read);
            foreach (['accept' => ['name' => 'أ'], 'refuse' => ['why' => 'لا'], 'write' => $typed] as $do => $x) {
                $s = $this->send($do, $p, $x + ['fact' => $f['id'], 'seen' => $f['seen']], $u)->getStatusCode();
                $this->assertContains($s, [$write, 404], "{$i} {$do}");
            }
        }
        // يرى الأسعارَ وهي له للقراءة: لا يقبل ولا يردّ
        $reads = $this->reader([$this->co->id], self::marketMatrix(), ['field_rules' => ['competitors' => ['priceFrom' => 'ro']]]);
        $this->assertCount(1, $this->finds($p, $reads)['waiting']);
        foreach (['accept' => ['name' => 'أ'], 'refuse' => ['why' => 'لا'], 'write' => $typed] as $do => $x) $this->send($do, $p, $x + ['fact' => $f['id'], 'seen' => $f['seen']], $reads)->assertForbidden();
        $this->actingAs($reads)->get(route('market.pages'))->assertOk()->assertSee('اقرأها واكتب السعر بنفسك')->assertDontSee('اكتب السعر</button>', false)->assertDontSee('احسم أمرَه');
        $u = User::find($masked->id);
        $this->assertSame([], PageFinds::of($u, [$p->id]));
        $this->actingAs($u)->get(route('market.pages'))->assertOk()->assertDontSee('باقة النمو 45')->assertDontSee('أسعارٌ أعلنتها')->assertDontSee('فيها سعر');
        $this->assertSame(0, CompetitorPrice::count());
        $this->feature(SectionAccess::MARKET, null, false);
        $this->send('accept', $p, ['fact' => $f['id'], 'seen' => $f['seen'], 'name' => 'أ'])->assertStatus(404);
        $this->send('write', $p, $typed)->assertStatus(404);
        $this->assertSame(0, CompetitorPrice::count());
    }

    /** كلُّ ما يجعل المُعلَن غيرَ ثمن الشيء كلِّه، أو غيرَ واحد: لا يُعرض، ويُقال لماذا */
    public function test_only_one_whole_stated_price_is_offered(): void
    {
        $of = ['@type' => 'Offer', 'price' => '30', 'priceCurrency' => 'KWD'];
        $item = fn (array $o, array $x = []) => $x + ['@context' => 'https://schema.org/', '@type' => 'Product', 'name' => 'عطر العود', 'offers' => $o];
        $read = function (array $data, string $shown = 'السعر 30 د.ك'): string {
            $got = PriceLines::in($h = '<html><body><h1>عطر العود</h1><p>' . $shown . '</p><script type="application/ld+json">' . json_encode($data, JSON_UNESCAPED_UNICODE) . '</script></body></html>', PriceLines::text($h));

            return $got['prices'] === [] ? (string) array_key_first($got['why']) : "{$got['prices'][0]['name']}={$got['prices'][0]['amount']} {$got['prices'][0]['currency']}";
        };
        $yes = 'عطر العود=30.000 KWD';
        foreach ([$item($of), $item([$of]), $item(['price' => 30] + $of), $item(['price' => '30.0000'] + $of), $item(['priceCurrency' => 'kwd'] + $of), $item($of + ['availability' => 'https://schema.org/InStock', 'priceValidUntil' => '2027-12-31', 'seller' => ['@type' => 'Organization', 'name' => 'متجر']]),
            $item([$of, $of + ['url' => 'https://a.test/2']]), $item(['@type' => 'Offer', 'priceSpecification' => [['@type' => 'UnitPriceSpecification', 'price' => '30', 'priceCurrency' => 'KWD', 'valueAddedTaxIncluded' => false]]]),
            ['@context' => 'https://schema.org', '@graph' => [['@type' => 'WebPage', 'name' => 'صفحة'], ['@type' => 'https://schema.org/Product', 'name' => 'عطر العود', 'offers' => ['@id' => '#o']], ['@id' => '#o'] + $of]]] as $d) $this->assertSame($yes, $read($d), json_encode($d, JSON_UNESCAPED_UNICODE));
        $spec = ['@type' => 'UnitPriceSpecification', 'price' => '30', 'priceCurrency' => 'KWD'];
        foreach ([
            'range' => [$item(['@type' => 'AggregateOffer', 'lowPrice' => '30', 'priceCurrency' => 'KWD']), $item($of + ['lowPrice' => '20']), $item($of + ['highPrice' => '40']), $item(['@type' => ['Offer', 'AggregateOffer']] + $of)],
            'unit' => [$item($of + ['priceSpecification' => $spec + ['billingDuration' => 1, 'unitCode' => 'MON']]), $item($of + ['priceSpecification' => $spec + ['referenceQuantity' => ['@type' => 'QuantitativeValue', 'value' => '1', 'unitCode' => 'KGM']]]), $item($of + ['priceSpecification' => $spec + ['priceType' => 'https://schema.org/ListPrice']]),
                $item($of + ['eligibleQuantity' => 12]), $item($of + ['eligibleDuration' => 'P1M']), $item($of + ['unitText' => 'شهر']), $item($of + ['description' => 'الدفع شهرياً'])],
            'two' => [$item([$of, ['price' => '40'] + $of]), $item([$of, ['priceCurrency' => 'USD'] + $of]), $item($of + ['priceSpecification' => ['price' => '40'] + $spec])],
            'many' => [[$item($of), $item($of, ['name' => 'قهوة'])], $item($of, ['isRelatedTo' => ['@type' => 'Product', 'name' => 'قهوة']]), [$item($of), ['@context' => 'https://schema.org', '@type' => 'Service', 'offers' => $of]]],
            'currency' => [$item(array_diff_key($of, ['priceCurrency' => 1])), $item(['priceCurrency' => 'د.ك'] + $of), $item(['priceCurrency' => 'CAD'] + $of)],
            'amount' => [$item(['price' => '12,500'] + $of), $item(['price' => '30 د.ك'] + $of), $item(['price' => '0'] + $of), $item(['price' => '30.000', 'priceCurrency' => 'SAR'] + $of), $item(['price' => ['30', '40']] + $of), $item(['price' => -30] + $of)],
            'late' => [$item($of + ['priceValidUntil' => '2027-02-28']), $item($of + ['validFrom' => '2027-03-02']), $item($of + ['priceValidUntil' => 'قريباً'])],
            'name' => [$item($of, ['name' => '']), $item($of + ['name' => 'حجم كبير']), ['@context' => 'https://schema.org', '@type' => 'Service', 'name' => 'صيانة', 'offers' => $of]],
        ] as $why => $all) foreach ($all as $d) $this->assertSame($why, $read($d), json_encode($d, JSON_UNESCAPED_UNICODE));
        // بياناتٌ لا تُقرأ: لا يُعرف ما فيها
        $h = '<body><p>30 د.ك</p><script type="application/ld+json">{"@type":"Product","price":30,}</script></body>';
        $this->assertSame([[], ['broken' => 1]], [PriceLines::in($h, '')['prices'], PriceLines::in($h, '')['why']]);
        // النصُّ يقول غيرَها
        foreach (['25 د.ك', '<del>30 د.ك</del>', '<del>30 د.ك</del></p><p>25 د.ك', '30 د.ك</p><p>25 <i class="kwd"></i>', '30 د.ك شهرياً', '30 د.ك</p><p>شهرياً', '30 USD', 'يبدأ من 30 د.ك', 'من</p><p>30 د.ك', 'Price from 30 KD', '30 د.ك</p><p>أو 4 دفعات 7.5 د.ك', '30 د.ك / كيلو', '30 – 40 د.ك'] as $shown) $this->assertSame('apart', $read($item($of), $shown), $shown);
        // ويبقى ما يوافقها، وما لا سعرَ في نصِّه
        foreach (['30.000 د.ك', '٣٠٫٠٠٠ د.ك', '<del>40 د.ك</del></p><p>30 د.ك', 'صورةُ الصنف وحدَها', '30 دينار', '30 د.ك</p><p>أ</p><p>ب</p><p>ج</p><p>قد يعجبك: قهوة 5 د.ك'] as $shown) $this->assertSame($yes, $read($item($of), $shown), $shown);
        $this->assertSame('عطر العود=1200.000 SAR', $read($item(['price' => '1200.00', 'priceCurrency' => 'SAR'] + $of), '1,200 ر.س'));
    }

    /** المواصفةُ نفسُها مكتوبةً في وسوم الصفحة، ووسما السعر في رأسها */
    public function test_microdata_and_price_tags_are_held_to_the_same(): void
    {
        $read = function (string $h): array {
            $got = PriceLines::in($h = "<html>{$h}</html>", PriceLines::text($h));

            return $got['prices'] === [] ? [(string) array_key_first($got['why'])] : [$got['prices'][0]['name'], $got['prices'][0]['amount'], $got['prices'][0]['currency'], $got['prices'][0]['passage']];
        };
        $micro = fn (string $o, string $x = '') => '<body><div itemscope itemtype="https://schema.org/Product"><h1 itemprop="name">عطر العود</h1><div itemprop="offers" itemscope itemtype="https://schema.org/Offer">' . $o . "</div>{$x}</div></body>";
        $ok = '<span itemprop="price" content="30.000">30</span> <span itemprop="priceCurrency" content="KWD">د.ك</span>';
        $this->assertSame(['عطر العود', '30.000', 'KWD', '{"@type":"Product","name":"عطر العود","offers":{"@type":"Offer","price":"30.000","priceCurrency":"KWD"}}'], $read($micro($ok)));
        $this->assertSame(['amount'], $read($micro('<span itemprop="price">30 د.ك</span><meta itemprop="priceCurrency" content="KWD">')));
        $this->assertSame(['amount'], $read($micro($ok . '<meta itemprop="price" content="40">')));
        $this->assertSame(['unit'], $read($micro($ok . '<meta itemprop="eligibleQuantity" content="12">')));
        $this->assertSame(['range'], $read(str_replace('/Offer"', '/AggregateOffer"', $micro($ok))));
        $this->assertSame(['many'], $read($micro($ok) . '<div itemscope itemtype="https://schema.org/Product"><b itemprop="name">قهوة</b></div>'));
        $meta = fn (string $x) => "<head><meta property=\"og:title\" content=\"عطر العود\">{$x}</head><body><p>30 د.ك</p></body>";
        $tags = '<meta property="product:price:amount" content="30"><meta property="product:price:currency" content="KWD">';
        $this->assertSame(['عطر العود', '30.000', 'KWD', '<meta property="og:title" content="عطر العود"> <meta property="product:price:amount" content="30"> <meta property="product:price:currency" content="KWD">'], $read($meta($tags)));
        foreach (['two' => $tags . '<meta property="product:sale_price:amount" content="25">', 'currency' => '<meta property="product:price:amount" content="30">', 'name' => $tags . '<meta property="og:title" content="قهوة">'] as $why => $x) $this->assertSame([$why], $read($meta($x)));
        $this->assertSame(['name'], $read($meta($tags . '<meta property="og:type" content="website">')));
        // الوسمان والبياناتُ يختلفان
        $this->assertSame(['two'], $read(str_replace('"30"', '"31"', "<head><meta property=\"og:title\" content=\"عطر العود\">{$tags}</head>") . $micro($ok)));
    }

    public function test_price_lines_are_the_words_of_the_page_with_their_neighbours(): void
    {
        $lines = fn (string $h) => array_column(PriceLines::lines(PriceLines::text("<body>{$h}</body>")), 'line');
        $this->assertSame(['كان 50 د.ك وصار 40 د.ك', 'Basic plan $9.99', '١٢٫٥٠٠ د.ك', 'السعر: 99', '12.000', 'قميص 30 دينار'], $lines('<p>كان 50 د.ك وصار 40 د.ك</p><p>Basic plan $9.99</p><p>١٢٫٥٠٠ د.ك</p><p>السعر: 99</p><p>وصف</p><div>12.000</div><div>KWD</div><p>قميص 30 دينار</p>'));
        $this->assertSame([], $lines('<p>اتصل بنا على 22334455</p><p>وزنه 500 جم</p><p style="display:none">سرٌّ 10 د.ك</p><p hidden>سرٌّ 11 د.ك</p>'));
        $this->assertSame([1 => ['line' => '9 د.ك', 'before' => ['أ'], 'after' => ['ب', 'ج']]], PriceLines::lines("أ\n9 د.ك\nب\nج\nد"));
    }



    public function test_the_page_says_why_a_stated_price_was_left(): void
    {
        $this->web[self::PAGE] = self::product('باقة النمو', '45', 'باقة النمو 40 د.ك');
        $p = $this->watch(['facts' => '1']);
        $this->assertSame([[], 1, ['apart' => 1]], [$this->finds($p)['waiting'], $this->finds($p)['unsure'], $this->finds($p)['why']]);
        $this->actingAs($this->rep)->get(route('market.pages'))->assertOk()->assertSee(StatedPrice::WHY['apart']);
        Schema::table('page_versions', fn ($t) => $t->dropColumn('unsure_why'));
        \App\Support\Platform\SchemaCache::flush();
        $this->next('2027-03-03', ['باقة النمو من 45 إلى 65 د.ك', 'دعمٌ على مدار الساعة لكل الباقات']);
        $this->assertSame(1, $this->finds($p)['unsure']);
    }

    /** ما لم نعد نقرؤه لا يبقى سعرُه القديمُ معروضاً */
    public function test_prices_leave_with_the_pages_that_said_them(): void
    {
        $shop = self::html(['دعمٌ على مدار الساعة لكل الباقات في كل الأيام']);
        $with = fn (string $a) => str_replace('</body>', $a . '</body>', $shop);
        $this->web[self::PAGE] = $with('<a href="/products/1">منتج</a>');
        $this->web['https://rival.example.test/products/1'] = self::product('عطر العود', '18.500', '18.500 د.ك');
        $p = $this->watch(['facts' => '1', 'within' => '1']);
        $round = function () { $this->travel(2)->days(); $this->artisan('hub:page-watch')->assertExitCode(0); };
        $round();
        $this->assertCount(1, $this->finds($p)['waiting']);
        // تعطّل الموقعُ يوماً: السعرُ يبقى بيومه
        $this->web['https://rival.example.test/products/1'] = [503, '', []];
        $round();
        $this->assertCount(1, $this->finds($p)['waiting']);
        // خرجت الصفحةُ من روابط الموقع
        $this->web[self::PAGE] = $shop;
        $round();
        $this->assertSame([], $this->finds($p)['waiting']);
        // والصفحةُ نفسُها صارت تُحوِّل إلى موقعٍ آخر
        $this->web[self::PAGE] = self::product('باقة النمو', '45', 'باقة النمو 45 د.ك');
        $round();
        $this->assertCount(1, $this->finds($p)['waiting']);
        $this->web[self::PAGE] = [302, '', ['Location' => 'https://else.example.test/']];
        $round();
        $this->assertSame([], $this->finds($p)['waiting']);
    }

    public function test_two_companies_follow_the_same_page_each_on_its_own(): void
    {
        $other = $this->company('شركة باء');
        $this->feature(SectionAccess::MARKET, $other);
        $far = $this->reader([$other->id], self::marketMatrix());
        $mine = $this->shop('باقة البداية', '20');
        $this->travel(6)->minutes();
        $theirs = PageDesk::add($far, (string) $other->id, ['url' => self::PAGE, 'name' => 'منافسُنا', 'facts' => '1']);
        \App\Support\Insights\Strategy\Market\PageWatch::look($theirs->id);
        [$a, $b] = [$this->finds($mine)['waiting'], PageFinds::of($far, [$theirs->id])[$theirs->id]['waiting']];
        $this->assertSame([1, 1, []], [count($a), count($b), array_intersect(array_column($a, 'id'), array_column($b, 'id'))]);
        // تردُّ واحدةٌ ما تراه، ولا يتغيّر عند الأخرى. ولا تحسم سعرَ غيرها برقمه
        $this->send('refuse', $mine, ['fact' => $a[0]['id'], 'seen' => $a[0]['seen'], 'why' => 'لا نبيع مثلها'])->assertSessionHasNoErrors();
        $this->assertCount(1, PageFinds::of($far, [$theirs->id])[$theirs->id]['waiting']);
        $this->send('refuse', $mine, ['fact' => $b[0]['id'], 'seen' => $b[0]['seen'], 'why' => 'لا'])->assertNotFound();
        $this->send('refuse', $theirs, ['fact' => $b[0]['id'], 'seen' => $b[0]['seen'], 'why' => 'لا'])->assertNotFound();
        $this->nextProduct('2027-03-03', 'باقة البداية', '21');
        $this->assertSame([['21'], ['21']], [array_column($this->finds($mine)['waiting'], 'amount'), array_column(PageFinds::of($far, [$theirs->id])[$theirs->id]['waiting'], 'amount')]);
        $this->assertSame(2, PageVersion::where('company_id', $other->id)->count());
    }

    public function test_pages_read_as_before_until_the_tables_exist(): void
    {
        Schema::drop('page_facts');
        Schema::table('watched_pages', fn ($t) => $t->dropColumn(['facts', 'within']));
        \App\Support\Platform\SchemaCache::flush();
        $p = $this->watch(['facts' => '1', 'within' => '3']);
        $this->assertSame('read', $p->last);
        $this->actingAs($this->rep)->get(route('market.pages'))->assertOk()->assertDontSee('الأسعار التي فيها');
        $this->next('2027-03-03', ['باقة النمو 49 د.ك شهرياً', 'دعمٌ على مدار الساعة لكل الباقات']);
    }
}
