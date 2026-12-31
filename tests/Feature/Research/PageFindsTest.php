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
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Research\Extraction\PriceLines;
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

    public function test_a_price_carries_the_line_that_said_it_and_enters_nothing_by_itself(): void
    {
        $p = $this->watch(['facts' => '1']);
        $f = $this->finds($p)['waiting'];
        $this->assertSame([['باقة البداية', '20', 'KWD', 'باقة البداية 20 د.ك شهرياً', self::PAGE, '2027-03-01'], ['باقة النمو', '45', 'KWD', 'باقة النمو 45 د.ك شهرياً', self::PAGE, '2027-03-01']],
            array_map(fn ($x) => [$x['name'], $x['amount'], $x['currency'], $x['passage'], $x['url'], $x['read_on']], $f));
        $this->assertSame([0, 0], [CompetitorPrice::count(), CompetitorItem::count()]);
        $this->actingAs($this->rep)->get(route('market.pages'))->assertOk()->assertSee('باقة النمو 45 د.ك شهرياً')->assertSee('لم يُختر مزوّد بحث');

        $this->send('accept', $p, ['fact' => $f[1]['id'], 'seen' => $f[0]['seen'], 'name' => 'باقة النمو'])->assertSessionHasErrors('fact');
        $this->send('accept', $p, ['fact' => $f[1]['id'], 'seen' => $f[1]['seen'], 'name' => 'باقة النمو'])->assertSessionHasNoErrors()->assertRedirect();
        $price = CompetitorPrice::sole();
        $this->assertSame(['45.000', 'KWD', '2027-03-01', self::PAGE, (string) $this->rep->id], [(string) $price->amount, $price->currency, $price->seen_on->toDateString(), $price->url, (string) $price->seen_by]);
        $this->assertStringContainsString('باقة النمو 45 د.ك شهرياً', $price->note);
        $this->assertSame('month', CompetitorItem::sole()->period);
        // ضغطتان: مرّةٌ واحدة
        $this->send('accept', $p, ['fact' => $f[1]['id'], 'seen' => $f[1]['seen'], 'name' => 'باقة النمو'])->assertSessionHasErrors('fact');
        $this->assertSame(1, CompetitorPrice::count());
        $this->assertStringNotContainsString('45', (string) DB::table('audits')->where('action', PageFinds::AUDIT_ACTION)->value('name'));
    }

    public function test_what_changed_after_it_was_shown_is_not_accepted(): void
    {
        $p = $this->watch(['facts' => '1']);
        $f = $this->finds($p)['waiting'][1];
        $this->next('2027-03-03', ['باقة البداية 20 د.ك شهرياً', 'باقة النمو 49 د.ك شهرياً', 'دعمٌ على مدار الساعة لكل الباقات']);
        $this->send('accept', $p, ['fact' => $f['id'], 'seen' => $f['seen'], 'name' => 'باقة النمو'])->assertSessionHasErrors('fact');
        $this->assertSame(0, CompetitorPrice::count());
        $now = $this->finds($p);
        $this->assertSame(['20', '49'], array_column($now['waiting'], 'amount'));
        $this->assertSame([['باقة النمو 45 د.ك شهرياً'], ['باقة النمو 49 د.ك شهرياً'], '2027-03-01'], [$now['versions'][0]['gone'], $now['versions'][0]['added'], $now['versions'][0]['before']]);
        $this->assertSame(2, PageVersion::count());
        // أُوقف الاستخراج: لا يُقبل ما بقي، ولا يُعرض
        PageDesk::edit($this->rep, $p->refresh(), ['name' => $p->name, 'rival' => $this->rival->id, 'facts' => '0']);
        $x = $now['waiting'][0];
        $this->send('accept', $p, ['fact' => $x['id'], 'seen' => $x['seen'], 'name' => 'أ'])->assertSessionHasErrors('fact');
        $this->get(route('market.pages'))->assertDontSee('احسم أمرَه');
    }

    public function test_one_refused_does_not_come_back_while_the_page_says_the_same(): void
    {
        $p = $this->watch(['facts' => '1']);
        $f = $this->finds($p)['waiting'][0];
        $this->send('refuse', $p, ['fact' => $f['id'], 'seen' => $f['seen'], 'why' => ''])->assertSessionHasErrors('why');
        $this->send('refuse', $p, ['fact' => $f['id'], 'seen' => $f['seen'], 'why' => 'لا نبيع مثلها'])->assertSessionHasNoErrors();
        $this->next('2027-03-03', ['باقة البداية 20 د.ك شهرياً', 'سطرٌ جديدٌ لا سعرَ فيه', 'دعمٌ على مدار الساعة لكل الباقات']);
        $this->assertSame([[], 1], [$this->finds($p)['waiting'], $this->finds($p)['refused']]);
        $this->next('2027-03-05', ['باقة البداية 22 د.ك شهرياً', 'دعمٌ على مدار الساعة لكل الباقات والمتاجر']);
        $this->assertSame(['22'], array_column($this->finds($p)['waiting'], 'amount'));
    }

    public function test_other_pages_of_the_same_site_only_and_only_in_the_round(): void
    {
        $page = self::html(['دعمٌ على مدار الساعة لكل الباقات في كل الأيام']);
        $this->web[self::PAGE] = str_replace('</body>', '<a href="/about">من نحن</a><a href="/products/1">منتج</a><a href="https://else.example.test/price">غيرهم</a><a href="/private/price">خاص</a></body>', $page);
        $this->web['https://rival.example.test/robots.txt'] = [200, "User-agent: *\nDisallow: /private", ['Content-Type' => 'text/plain']];
        $this->web['https://rival.example.test/products/1'] = self::html(['عطر العود 100 مل', '18.500 د.ك', 'يصلك خلال يومين إلى باب البيت في كل الكويت']);
        $p = $this->watch(['facts' => '1', 'within' => '2']);
        $this->assertNotContains('https://rival.example.test/products/1', $this->asked, 'لا ينتظرها إنسان');
        $this->travel(2)->days();
        $this->artisan('hub:page-watch')->assertExitCode(0);
        $this->assertContains('https://rival.example.test/products/1', $this->asked);
        foreach (['https://else.example.test/price', 'https://rival.example.test/private/price'] as $no) $this->assertNotContains($no, $this->asked);
        $f = $this->finds($p)['waiting'];
        $this->assertSame([['عطر العود 100 مل', '18.5', '18.500 د.ك', 'https://rival.example.test/products/1']], array_map(fn ($x) => [$x['name'], $x['amount'], $x['passage'], $x['url']], $f));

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
        $p = $this->watch(['facts' => '1']);
        $v = PageVersion::sole();
        $f = $this->finds($p)['waiting'][0];
        $other = $this->company('شركة باء');
        $this->feature(SectionAccess::MARKET, $other);
        $far = $this->reader([$other->id], self::marketMatrix());
        $none = $this->reader([$this->co->id], ['services' => ['v' => 1]]);
        $eyes = $this->reader([$this->co->id], ['competitors' => ['v' => 1]]);
        $masked = $this->reader([$this->co->id], self::marketMatrix(), ['field_rules' => ['competitors' => ['priceFrom' => 'hide']]]);
        foreach ([[$far, 404, 404], [$none, 403, 403], [$eyes, 200, 403], [$masked, 404, 403]] as $i => [$u, $read, $write]) {
            $u = User::find($u->id);
            $this->actingAs($u)->get(route('market.pages.text', ['id' => $p->id, 'version' => $v->id]))->assertStatus($read);
            foreach (['accept' => ['name' => 'أ'], 'refuse' => ['why' => 'لا']] as $do => $x) {
                $s = $this->send($do, $p, $x + ['fact' => $f['id'], 'seen' => $f['seen']], $u)->getStatusCode();
                $this->assertContains($s, [$write, 404], "{$i} {$do}");
            }
        }
        // يرى الأسعارَ وهي له للقراءة: لا يقبل ولا يردّ
        $reads = $this->reader([$this->co->id], self::marketMatrix(), ['field_rules' => ['competitors' => ['priceFrom' => 'ro']]]);
        $this->assertCount(2, $this->finds($p, $reads)['waiting']);
        foreach (['accept' => ['name' => 'أ'], 'refuse' => ['why' => 'لا']] as $do => $x) $this->send($do, $p, $x + ['fact' => $f['id'], 'seen' => $f['seen']], $reads)->assertForbidden();
        $u = User::find($masked->id);
        $this->assertSame([], PageFinds::of($u, [$p->id]));
        $this->actingAs($u)->get(route('market.pages'))->assertOk()->assertDontSee('باقة النمو 45')->assertDontSee('أسعارٌ قرأناها');
        $this->assertSame(0, CompetitorPrice::count());
        $this->feature(SectionAccess::MARKET, null, false);
        $this->send('accept', $p, ['fact' => $f['id'], 'seen' => $f['seen'], 'name' => 'أ'])->assertStatus(404);
    }

    public function test_prices_that_cannot_be_told_are_counted_and_never_guessed(): void
    {
        $in = fn (array $lines, string $html = '') => PriceLines::in($html, implode("\n", $lines));
        $this->assertSame([[], 1], array_values($in(['كان 50 د.ك وصار 40 د.ك'])));
        $this->assertSame([[], 1], array_values($in(['قميص قطني 1.200 ر.س'])), 'ألفٌ ومئتان أم واحد؟');
        $this->assertSame([[], 1], array_values($in(['45 د.ك'])), 'سعرٌ بلا اسم');
        $this->assertSame([[], 0], array_values($in(['اتصل بنا على 22334455', 'منذ 2019', '100 مل'])));
        $one = fn (string $l) => array_values(array_slice($in([$l])['prices'][0], 0, 3));
        $this->assertSame(['قميص قطني', '1200.500', 'SAR'], $one('قميص قطني: 1,200.50 ر.س'));
        $this->assertSame(['قميص قطني', '12.500', 'KWD'], $one('قميص قطني ١٢٫٥٠٠ د.ك'));
        $this->assertSame(['قميص قطني', '30.000', null], $one('قميص قطني 30 دينار'), 'دينارُ مَن؟');
        $this->assertSame(['Basic plan', '9.990', null], $one('Basic plan $9.99'));
        // بياناتُ الصفحة تعطي الاسمَ والعملة، ولا تُصدَّق وحدَها
        $ld = '<script type="application/ld+json">{"@type":"Product","name":"عطر العود الملكي","offers":{"@type":"Offer","price":"30","priceCurrency":"KWD"}}</script>';
        $this->assertSame([['name' => 'عطر العود الملكي', 'currency' => 'KWD', 'amount' => '30.000', 'passage' => 'العود 30 دينار']], $in(['العود 30 دينار'], $ld)['prices']);
        $this->assertSame([], $in(['لا سعرَ في هذه الصفحة'], $ld)['prices'], 'لا سطرَ يراه الزائر');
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
