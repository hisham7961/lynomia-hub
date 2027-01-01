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
        $this->web['https://rival.example.test/products/1'] = self::html(['18.500 د.ك', 'يصلك خلال يومين إلى باب البيت في كل الكويت'], 'عطر العود 100 مل');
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
        $no = fn (string $l) => [$in([$l])['prices'], $in([$l])['why']];
        $this->assertSame([[], ['old' => 1]], $no('كان 50 د.ك وصار 40 د.ك'));
        $this->assertSame([[], ['amount' => 1]], $no('قميص قطني 1.200 ر.س'), 'ألفٌ ومئتان أم واحد؟');
        $this->assertSame([[], ['name' => 1]], $no('45 د.ك'), 'سعرٌ بلا اسم');
        $this->assertSame([[], []], $no('اتصل بنا على 22334455'));
        $this->assertSame([[], []], $no('وزنه 500 جم'), 'غراماتٌ لا جنيهات');
        $one = fn (string $l) => array_values(array_slice($in([$l])['prices'][0], 0, 3));
        $this->assertSame(['قميص قطني', '1200.500', 'SAR'], $one('قميص قطني: 1,200.50 ر.س'));
        $this->assertSame(['قميص قطني', '12.500', 'KWD'], $one('قميص قطني ١٢٫٥٠٠ د.ك'));
        // عملةٌ لم تُعيَّن لا يُعرض سعرُها أصلاً
        foreach (['قميص قطني 30 دينار', 'Basic plan $9.99', 'باقة 45 دولار', 'باقة 45 دولار كندي', 'باقة C$45', 'باقة 45 CAD', 'باقة 45 دينار جزائري', 'باقة £9'] as $l) $this->assertSame([[], ['currency' => 1]], $no($l), $l);
        // بياناتُ الصفحة تعطي الاسمَ والعملة، ولا تُصدَّق وحدَها
        $ld = '<script type="application/ld+json">{"@type":"Product","name":"عطر العود الملكي","offers":{"@type":"Offer","price":"30","priceCurrency":"KWD"}}</script>';
        $this->assertSame([['name' => 'عطر العود الملكي', 'amount' => '30.000', 'currency' => 'KWD', 'passage' => 'العود 30 دينار']], $in(['العود 30 دينار'], $ld)['prices']);
        $this->assertSame([], $in(['لا سعرَ في هذه الصفحة'], $ld)['prices'], 'لا سطرَ يراه الزائر');
    }

    /** كلُّ وجهٍ يصير به السعرُ غيرَ ما قالته الصفحة: لا يُعرض، ويُقال لماذا */
    public function test_a_price_that_is_not_certain_is_never_offered(): void
    {
        $card = fn (string $in) => "<div class=\"card\"><h3>عطر العود</h3>{$in}</div>";
        $off = [
            'old' => ['<p>عطر <del>10 د.ك</del></p>', $card('<span class="old-price">10 د.ك</span>'), $card('<span class="oldPrice">10 د.ك</span>'), $card('<p style="text-decoration: line-through">10 د.ك</p>'), '<style>.x{color:red;text-decoration:line-through}</style>' . $card('<p class="x">10 د.ك</p>'),
                $card('<p>السعر السابق</p><p>10 د.ك</p>'), '<p>عطر العود بدلاً من 10 د.ك</p>', '<p>Oud, was 10 KWD</p>'],
            'range' => ['<p>باقة من 10 إلى 20 د.ك</p>', '<p>باقة 10–20 د.ك</p>', '<p>باقة تبدأ من 10 د.ك</p>', '<p>Plan from 10 KWD</p>', '<p>باقة حتى 10 د.ك</p>', '<p>باقة 10 د.ك أو 12</p>', $card('<p>يبدأ من</p><p>10 د.ك</p>')],
            'amount' => ["<p>باقة 1\u{202F}200 د.ك</p>", '<p>باقة 1&nbsp;200 د.ك</p>', "<p>باقة 1'200 KWD</p>", '<p>باقة ١٢،٥٠٠ د.ك</p>', '<p>باقة 12,500 د.ك</p>', '<p>عطر 12<sup>500</sup> د.ك</p>', '<p>باقة 5 آلاف د.ك</p>', '<p>عطر 3 × 10 د.ك</p>', '<p>Shoe EUR 42</p>'],
            'two' => ['<p>عطر 10 د.ك 8 د.ك</p>'],
            'name' => ['<p>قهوة 10 د.ك شاي نفد</p>', '<div><h3>قهوة</h3><h3>شاي</h3><p>10 د.ك</p></div>', '<p>السعر الآن 10 د.ك</p>', '<p>حجم كبير 3 د.ك</p>'],
            'other' => ['<p>التوصيل 2 د.ك</p>', '<p>وفّر 5 د.ك</p>', '<p>خصم 5 د.ك</p>', $card('<p>رسوم التوصيل</p><p>2 د.ك</p>')],
        ];
        foreach ($off as $why => $pages) foreach ($pages as $h) {
            $got = PriceLines::in("<body>{$h}</body>", '');
            $this->assertSame([[], [$why => 1]], [$got['prices'], $got['why']], $h);
        }
        // ما أخفته الصفحةُ عن زائرها ليس في الصفحة
        $this->assertSame([[], 0], [PriceLines::in($h = '<body><p style="display:none">سرٌّ 10 د.ك</p><p hidden>سرٌّ 11 د.ك</p></body>', '')['prices'], PriceLines::in($h, '')['unsure']]);
        // سطورٌ متتاليةٌ بلا صناديق: السعرُ لما فوقه أم لما تحته؟
        $this->assertSame([], PriceLines::in('<body><h2>منتجاتنا</h2><p>10 د.ك</p><p>قهوة</p><p>12 د.ك</p><p>شاي</p></body>', '')['prices']);
        // الصنفُ نفسُه بسعرين
        $this->assertSame([], PriceLines::in('<body><p>باقة النمو 10 د.ك</p><p>باقة النمو 12 د.ك</p></body>', '')['prices']);
    }

    /** وما عُرف بيقينٍ يبقى معروضاً: جداولُ وبطاقاتٌ وقوائم، والاسمُ فوق السعر أو تحته */
    public function test_a_certain_price_is_still_offered(): void
    {
        $say = fn (string $h) => array_map(fn ($p) => "{$p['name']}={$p['amount']}", PriceLines::in("<body>{$h}</body>", '')['prices']);
        $this->assertSame(['قهوة=10.000', 'شاي=12.500'], $say('<ul><li>قهوة 10 د.ك</li><li>شاي 12.500 KD</li></ul>'));
        $this->assertSame(['iphone 1=200.000', 'قهوة=10.000'], $say('<table><tr><td>iphone 1</td><td>200 د.ك</td></tr><tr><td>قهوة</td><td>10 د.ك</td></tr></table>'), 'خليتان لا رقمٌ واحد');
        $this->assertSame(['قهوة=10.000', 'شاي=12.000'], $say('<div><a><div>قهوة</div><div>10 د.ك</div></a><a><div>12 د.ك</div><div>شاي</div></a></div>'));
        $this->assertSame(['عطر العود=8.000'], $say('<div><h3>عطر العود</h3><div><del>10 د.ك</del></div><div><ins>8 د.ك</ins></div><p>التوصيل 2 د.ك</p><button>أضف إلى السلة</button></div>'));
        $this->assertSame(['عطر=12.500'], $say('<p>عطر <span>12</span><span>.500</span> <b>د.ك</b></p>'));
        $this->assertSame(['باقة=10.000', 'باقة=100.000'], $say('<p>باقة 10 د.ك شهرياً</p><p>باقة 100 د.ك سنوياً</p>'));
        // منتجان أعلنت الصفحةُ لهما السعرَ نفسَه: لا يُسمّى به أحدُهما
        $ld = '<script type="application/ld+json">[{"@type":"Product","name":"عطر العود","offers":{"price":"30","priceCurrency":"KWD"}},{"@type":"Product","name":"قهوة","offers":{"price":"30","priceCurrency":"KWD"}}]</script>';
        $this->assertSame([], $say($ld . '<p>30 دينار</p>'));
    }

    public function test_the_page_says_why_a_price_was_left(): void
    {
        $this->web[self::PAGE] = self::html(['باقة البداية 20 دينار شهرياً', 'باقة النمو من 45 إلى 60 د.ك', 'دعمٌ على مدار الساعة لكل الباقات']);
        $p = $this->watch(['facts' => '1']);
        $this->assertSame([[], 2], [$this->finds($p)['waiting'], $this->finds($p)['unsure']]);
        $this->actingAs($this->rep)->get(route('market.pages'))->assertOk()->assertSee(PriceLines::WHY['currency'])->assertSee(PriceLines::WHY['range']);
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
        $this->web['https://rival.example.test/products/1'] = self::html(['18.500 د.ك', 'يصلك خلال يومين إلى باب البيت في كل الكويت'], 'عطر العود');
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
        $this->web[self::PAGE] = self::html(['باقة النمو 45 د.ك شهرياً', 'دعمٌ على مدار الساعة لكل الباقات']);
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
        $mine = $this->watch(['facts' => '1']);
        $this->travel(6)->minutes();
        $theirs = PageDesk::add($far, (string) $other->id, ['url' => self::PAGE, 'name' => 'منافسُنا', 'facts' => '1']);
        \App\Support\Insights\Strategy\Market\PageWatch::look($theirs->id);
        [$a, $b] = [$this->finds($mine)['waiting'], PageFinds::of($far, [$theirs->id])[$theirs->id]['waiting']];
        $this->assertSame([2, 2, []], [count($a), count($b), array_intersect(array_column($a, 'id'), array_column($b, 'id'))]);
        // تردُّ واحدةٌ ما تراه، ولا يتغيّر عند الأخرى. ولا تحسم سعرَ غيرها برقمه
        $this->send('refuse', $mine, ['fact' => $a[0]['id'], 'seen' => $a[0]['seen'], 'why' => 'لا نبيع مثلها'])->assertSessionHasNoErrors();
        $this->assertCount(2, PageFinds::of($far, [$theirs->id])[$theirs->id]['waiting']);
        $this->send('refuse', $mine, ['fact' => $b[0]['id'], 'seen' => $b[0]['seen'], 'why' => 'لا'])->assertNotFound();
        $this->send('refuse', $theirs, ['fact' => $b[0]['id'], 'seen' => $b[0]['seen'], 'why' => 'لا'])->assertNotFound();
        $this->next('2027-03-03', ['باقة البداية 21 د.ك شهرياً', 'دعمٌ على مدار الساعة لكل الباقات']);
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
