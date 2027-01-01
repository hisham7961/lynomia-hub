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

/** (C-051، E-028) ما يُستخرج من صفحةٍ زرناها: بسطرها حرفاً ورابطها ويومها، ولا يدخل السجلَّ إلا ما كتبه إنسانٌ قرأها كما هي الآن */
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

    /** ما أعلنته بياناً يُعرض كما كُتب بجانب سطرها، ولا يُقبل بضغطة ولا تُملأ به خانة */
    public function test_what_the_page_states_is_shown_beside_its_words_and_never_ready(): void
    {
        $p = $this->shop('باقة النمو', '45.500');
        $v = $this->finds($p)['versions'][0];
        $said = 'name: باقة النمو · @type: Offer · price: 45.500 · priceCurrency: KWD';
        $this->assertSame([[$said], ['باقة النمو 45.500 د.ك'], 0], [$v['stated'], array_column($v['lines'], 'line'), $v['apart']]);
        $html = $this->actingAs($this->rep)->get(route('market.pages'))->assertOk()->assertSeeInOrder(['بيان الصفحة', $said, 'نص الصفحة', 'باقة النمو 45.500 د.ك'])->assertDontSee('مختلفين')->assertDontSee('اقبل السعر')->assertSee('لم يُختر مزوّد بحث')->getContent();
        foreach (['amount', 'name'] as $k) $this->assertMatchesRegularExpression('~<input class="inp[^"]*" name="' . $k . '"[^>]* value="">~', $html, 'خانةٌ مملوءة');
        $this->assertDoesNotMatchRegularExpression('~value="(?:45|باقة النمو)~u', $html);
        $form = substr($html, (int) strpos($html, 'value="write"'));
        $this->assertDoesNotMatchRegularExpression('~<(?:option|input)[^>]* (?:selected|checked)~', substr($form, 0, (int) strpos($form, '</form>')), 'اختيارٌ جاهز');
        foreach (['accept', 'refuse'] as $do) $this->send($do, $p, ['fact' => (string) \Illuminate\Support\Str::uuid(), 'seen' => str_repeat('a', 64), 'name' => 'أ', 'why' => 'ب']);
        $this->assertSame([0, 0, 0], [CompetitorPrice::count(), CompetitorItem::count(), PageFact::count()]);

        $in = $this->typed($p, ['line' => 'd0', 'name' => 'باقة النمو', 'amount' => '45.5', 'for' => 'once']);
        foreach (['d1', 'd', 'x0', '-1', '99'] as $bad) $this->send('write', $p, ['line' => $bad] + $in)->assertSessionHasErrors('line');
        $this->send('write', $p, $in)->assertSessionHasNoErrors()->assertRedirect();
        $price = CompetitorPrice::sole();
        $this->assertSame(['45.500', 'KWD', 'كتبه قارئٌ من بيان الصفحة: ' . $said], [(string) $price->amount, $price->currency, $price->note]);
        $this->assertSame([$said, 'typed'], [PageFact::sole()->passage, PageFact::sole()->kind]);
    }

    /** ما ليس في الصفحة يُسأل عنه مرّة، والتأكيدُ للمبلغ الذي كُتب لا لغيره */
    public function test_an_amount_the_page_does_not_say_is_asked_about_then_allowed(): void
    {
        $this->web[self::PAGE] = self::product('كرسي', '30', 'كرسي 20 د.ك');
        $p = $this->watch(['facts' => '1']);
        $this->actingAs($this->rep)->get(route('market.pages'))->assertOk()->assertSee('الصفحة تقول رقمين مختلفين')->assertDontSee('name="confirm"', false);
        $in = $this->typed($p, ['line' => 1, 'name' => 'كرسي', 'amount' => '25', 'for' => 'once']);
        $this->send('write', $p, ['confirm' => ''] + $in)->assertSessionHasErrors('confirm');
        $this->get(route('market.pages'))->assertSee('ليس في بيان الصفحة ولا في ما عُرض من نصِّها')->assertSee('name="confirm" value="25"', false)->assertDontSee('name="confirm" value="25" checked', false);
        $this->send('write', $p, ['amount' => '26', 'confirm' => '25'] + $in)->assertSessionHasErrors('confirm');
        $this->assertSame([0, 0], [CompetitorPrice::count(), CompetitorItem::count()]);
        $this->send('write', $p, ['confirm' => '25'] + $in)->assertSessionHasNoErrors();
        $this->assertSame(['25.000', 'كتبه قارئٌ وأكّده، وليس في الصفحة كما قُرئت. ما اختاره من نصّ الصفحة: كرسي 20 د.ك'], [(string) CompetitorPrice::sole()->amount, CompetitorPrice::sole()->note]);
        // ما في البيان أو في السطر لا يُسأل عنه
        foreach (['30', '20.000'] as $n) $this->send('write', $p, ['amount' => $n, 'name' => "ص {$n}"] + $in)->assertSessionHasNoErrors();
        $audits = DB::table('audits')->where('action', PageFinds::AUDIT_ACTION)->get();
        $this->assertCount(3, $audits);
        foreach ($audits as $a) $this->assertStringNotContainsString('25', $a->name);
    }

    /** تغيّر ما أعلنته ونصُّها كما هو: لا تُكتب كتابةٌ على بيانٍ لم يعد يقوله */
    public function test_data_that_changed_under_the_same_words_is_read_again_first(): void
    {
        $this->web[self::PAGE] = self::product('كرسي', '30', 'كرسي 30 د.ك');
        $p = $this->watch(['facts' => '1']);
        $in = $this->typed($p, ['line' => 'd0', 'name' => 'كرسي', 'amount' => '30', 'for' => 'once']);
        $this->travelTo('2027-03-03 10:00');
        $this->web[self::PAGE] = self::product('كرسي', '35', 'كرسي 30 د.ك');
        $this->artisan('hub:page-watch')->assertExitCode(0);
        $this->assertSame([1, 2], [PageVersion::count(), $this->finds($p)['versions'][0]['apart']]);
        $this->send('write', $p, $in)->assertSessionHasErrors('line');
        $this->send('write', $p, $this->typed($p) + $in)->assertSessionHasNoErrors();
    }

    /** العملةُ كالرقم. وعلامةٌ تُقرأ لأكثر من عملة لا تُعدّ خلافاً، ويُقال إنها غيرُ واضحة */
    public function test_when_the_currencies_differ_or_are_not_clear(): void
    {
        [$two, $vague] = ['الصفحة تقول عملتين مختلفتين', 'نصُّ الصفحة لا يسمّي عملتَه بوضوح'];
        foreach ([
            ['30 د.ك', 'KWD', []], ['KD 30', 'KWD', []], ['السعر 30</p><p>د.ك', 'KWD', []], ['30 د.ك', 'kwd', []], ['30 د.ك', 'د.ك', []],
            ['US$30', 'KWD', [$two]], ['30 ر.س', 'KWD', [$two]], ['30</p><p>ر.س', 'KWD', [$two]], ['30 CAD', 'USD', [$two]], ['30 دولار كندي', 'USD', [$two]], ['30 د.ك (30 USD)', 'KWD', [$two]],
            ['$30', 'KWD', [$vague]], ['30 ريال', 'KWD', [$vague]], ['30 دينار', 'KWD', [$vague]], ['$30', 'USD', [$vague]], ['السعر: 30', 'KWD', [$vague]], ['30 د.ك</p><p>وصف</p><p>30 دينار', 'KWD', [$vague]],
            ['20 ر.س', 'KWD', ['الصفحة تقول رقمين مختلفين وعملتين مختلفتين']], ['30 ر.س</p><p>30 د.إ', 'KWD', ['الصفحة تقول عملاتٍ مختلفة']],
            ['30 ر.س', '', []], ['بلا سعر', 'KWD', []],
        ] as $i => [$words, $code, $want]) {
            $this->web[self::PAGE . $i] = self::product('كرسي', '30', $words, $code);
            $p = $this->watch(['facts' => '1', 'url' => self::PAGE . $i, 'name' => "ص{$i}"]);
            $this->assertSame($want, $this->finds($p)['versions'][0]['notes'], "{$words} | {$code}");
            $this->travel(10)->minutes();
        }
        // ووسومُ السعر تسمّي عملتَها أيضاً
        $this->assertSame(['SAR'], PriceLines::in('<html><head><meta property="product:price:amount" content="30"><meta property="product:price:currency" content="SAR"></head></html>', '')['stated'][0]['currencies']);
        $this->actingAs($this->rep)->get(route('market.pages'))->assertOk()->assertSee($two)->assertSee($vague);
    }

    public function test_when_data_and_words_differ(): void
    {
        foreach ([['30', '20 د.ك', 2], ['30', '30.000 د.ك', 0], ['30', '٣٠ د.ك', 0], ['1200', '1,200 د.ك', 0], ['18.500', 'عطر 100 مل 18.500 د.ك', 0], ['30', 'كان 40 د.ك وصار 30 د.ك', 2], ['30', 'من 40 إلى 60 د.ك', 2], ['30', '10 د.ك أو 20 د.ك', 3], ['30', 'بلا سعر', 0]] as $i => [$data, $words, $n]) {
            $this->web[self::PAGE . $i] = self::product('كرسي', $data, $words);
            $p = $this->watch(['facts' => '1', 'url' => self::PAGE . $i, 'name' => "ص{$i}"]);
            $this->assertSame($n, $this->finds($p)['versions'][0]['apart'], "{$data} | {$words}");
            $this->travel(10)->minutes();
        }
    }

    /** الكلامُ لا يُقرأ منه سعر: سطرُه بما حوله، وخاناتٌ فارغةٌ يملؤها إنسان، ويُحفظ أنه كتبها */
    public function test_a_price_in_words_is_read_and_typed_by_a_person(): void
    {
        $p = $this->watch(['facts' => '1']);
        $f = $this->finds($p);
        $v = PageVersion::sole();
        $this->assertSame([[], 2], [$f['versions'][0]['stated'], $f['unsure']]);
        $this->assertSame([['line' => 'باقة البداية 20 د.ك شهرياً', 'before' => ['باقات متاجر الخليج'], 'after' => ['باقة النمو 45 د.ك شهرياً', 'دعمٌ على مدار الساعة لكل الباقات']], 'باقة النمو 45 د.ك شهرياً'], [$f['versions'][0]['lines'][1], $f['versions'][0]['lines'][2]['line']]);
        $html = $this->actingAs($this->rep)->get(route('market.pages'))->assertOk()->assertSee('اقرأها واكتب السعر بنفسك')->assertSee('باقة النمو 45 د.ك شهرياً')->getContent();
        foreach (['amount', 'name'] as $k) $this->assertMatchesRegularExpression('~<input class="inp[^"]*" name="' . $k . '"[^>]* value="">~', $html, 'خانةٌ مملوءة');
        $this->assertDoesNotMatchRegularExpression('~value="(?:20|45)(?:\.0+)?"~', $html);

        $in = $this->typed($p, ['line' => 2, 'name' => 'النمو']);
        $this->send('write', $p, ['seen' => str_repeat('a', 64)] + $in)->assertSessionHasErrors('line');
        $this->assertSame($v->id, $in['version']);
        foreach (['line' => 3, 'amount' => '', 'currency' => 'XXX', 'for' => '', 'name' => ''] as $k => $bad) $this->send('write', $p, [$k => $bad] + $in)->assertSessionHasErrors($k === 'name' ? 'item' : $k);
        $this->send('write', $p, ['for' => 'unit'] + $in)->assertSessionHasErrors('unit');
        // ما كتبه يبقى في خاناته وحدَها، ولا يدخل اسمَ الصفحة
        $this->get(route('market.pages'))->assertSee('name="name" maxlength="200" value="النمو"', false)->assertDontSee('maxlength="160" required value="النمو"', false);
        $this->assertSame([0, 0], [CompetitorPrice::count(), CompetitorItem::count()]);
        $this->send('write', $p, $in)->assertSessionHasNoErrors()->assertRedirect();
        $price = CompetitorPrice::sole();
        $item = CompetitorItem::sole();
        $this->assertSame(['45.000', 'KWD', '2027-03-01', self::PAGE, (string) $this->rep->id, 'كتبه قارئٌ من نصّ الصفحة: باقة النمو 45 د.ك شهرياً', 'month'], [(string) $price->amount, $price->currency, $price->seen_on->toDateString(), $price->url, (string) $price->seen_by, $price->note, $item->period]);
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
        $this->send('write', $p, ['line' => 1, 'name' => 'ب', 'amount' => '49'] + $in)->assertSessionHasErrors('line');
        PageDesk::edit($this->rep, $p->refresh(), ['name' => $p->name, 'rival' => $this->rival->id, 'facts' => '0']);
        $this->send('write', $p, ['version' => PageVersion::max('id'), 'line' => 1, 'name' => 'ج'] + $in)->assertSessionHasErrors('line');
        $this->assertSame(2, CompetitorPrice::count());
    }

    /** ما يرسله النموذجُ كما عُرض الآن @param array<string, mixed> $x @return array<string, mixed> */
    private function typed(WatchedPage $p, array $x = []): array
    {
        $v = $this->finds($p)['versions'][0];

        return $x + ['version' => $v['id'], 'seen' => $v['seen']] + ($x === [] ? [] : ['amount' => '45', 'currency' => 'KWD', 'for' => 'month']);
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

    public function test_what_changed_after_it_was_shown_is_not_written(): void
    {
        $p = $this->shop('باقة النمو', '45');
        $in = $this->typed($p, ['line' => 'd0', 'name' => 'باقة النمو']);
        $this->nextProduct('2027-03-03', 'باقة النمو', '49');
        $this->send('write', $p, $in)->assertSessionHasErrors('line');
        $now = $this->finds($p);
        $this->assertStringContainsString('price: 49', $now['versions'][0]['stated'][0]);
        $this->assertSame([['باقة النمو 45 د.ك'], ['باقة النمو 49 د.ك'], '2027-03-01'], [$now['versions'][0]['gone'], $now['versions'][0]['added'], $now['versions'][0]['before']]);
        $this->assertSame(2, PageVersion::count());
        // أُوقف الاستخراج: لا يُكتب مما بقي، ولا يُعرض
        $in = $this->typed($p, ['line' => 'd0', 'name' => 'أ', 'amount' => '49']);
        PageDesk::edit($this->rep, $p->refresh(), ['name' => $p->name, 'rival' => $this->rival->id, 'facts' => '0']);
        $this->send('write', $p, $in)->assertSessionHasErrors('line');
        $this->assertSame(0, CompetitorPrice::count());
        $this->get(route('market.pages'))->assertDontSee('بيان الصفحة')->assertDontSee('اقرأها واكتب السعر بنفسك');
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
        $f = array_column($this->finds($p)['versions'], 'stated', 'url');
        $this->assertSame([[], ['name: عطر العود 100 مل · @type: Offer · price: 18.500 · priceCurrency: KWD']], [$f[self::PAGE], $f['https://rival.example.test/products/1']]);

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
        $typed = $this->typed($p, ['line' => 1, 'name' => 'أ']);
        $unsaid = ['amount' => '7'] + $typed;   // رقمٌ ليس فيها: من لا يكتب لا يُقال له إنه ليس فيها
        $other = $this->company('شركة باء');
        $this->feature(SectionAccess::MARKET, $other);
        $far = $this->reader([$other->id], self::marketMatrix());
        $none = $this->reader([$this->co->id], ['services' => ['v' => 1]]);
        $eyes = $this->reader([$this->co->id], ['competitors' => ['v' => 1]]);
        $masked = $this->reader([$this->co->id], self::marketMatrix(), ['field_rules' => ['competitors' => ['priceFrom' => 'hide']]]);
        foreach ([[$far, 404, 404], [$none, 403, 403], [$eyes, 200, 403], [$masked, 404, 403]] as $i => [$u, $read, $write]) {
            $u = User::find($u->id);
            $this->actingAs($u)->get(route('market.pages.text', ['id' => $p->id, 'version' => $v->id]))->assertStatus($read);
            foreach ([$typed, $unsaid] as $x) $this->assertContains($this->send('write', $p, $x, $u)->getStatusCode(), [$write, 404], (string) $i);
        }
        // يرى الأسعارَ وهي له للقراءة: لا يكتب
        $reads = $this->reader([$this->co->id], self::marketMatrix(), ['field_rules' => ['competitors' => ['priceFrom' => 'ro']]]);
        $this->assertCount(1, $this->finds($p, $reads)['versions'][0]['stated']);
        foreach ([$typed, $unsaid] as $x) $this->send('write', $p, $x, $reads)->assertForbidden();
        $this->actingAs($reads)->get(route('market.pages'))->assertOk()->assertSee('اقرأها واكتب السعر بنفسك')->assertDontSee('اكتب السعر</button>', false)->assertDontSee('name="line"', false);
        $u = User::find($masked->id);
        $this->assertSame([], PageFinds::of($u, [$p->id]));
        $this->actingAs($u)->get(route('market.pages'))->assertOk()->assertDontSee('باقة النمو 45')->assertDontSee('price: 45')->assertDontSee('بيان الصفحة')->assertDontSee('ما تقوله عن الأسعار');
        $this->assertSame(0, CompetitorPrice::count());
        $this->feature(SectionAccess::MARKET, null, false);
        $this->send('write', $p, $typed)->assertStatus(404);
        $this->assertSame(0, CompetitorPrice::count());
    }

    /** ما أعلنته كلُّه وما حوله، كما كُتب: المدّةُ والكميّةُ والمدى والصنفُ الآخر تُرى ولا يُحكم عليها */
    public function test_stated_data_is_shown_as_it_is_written(): void
    {
        $of = ['@type' => 'Offer', 'price' => '30', 'priceCurrency' => 'KWD'];
        $item = fn (array $o, array $x = []) => $x + ['@context' => 'https://schema.org/', '@type' => 'Product', 'name' => 'عطر العود', 'offers' => $o];
        $o = 'name: عطر العود · @type: Offer · price: 30 · priceCurrency: KWD';
        $spec = ['@type' => 'UnitPriceSpecification', 'price' => '30', 'priceCurrency' => 'KWD'];
        foreach ([
            [$item($of), [$o]], [$item([$of, $of]), [$o]],
            [$item([$of, ['price' => '40'] + $of]), [$o, 'name: عطر العود · price: 40 · @type: Offer · priceCurrency: KWD']],
            [$item($of, ['category' => 'Subscription', 'description' => 'اشتراك يُجدَّد']), ['name: عطر العود · category: Subscription · description: اشتراك يُجدَّد · @type: Offer · price: 30 · priceCurrency: KWD']],
            [$item(['@type' => 'AggregateOffer', 'lowPrice' => '30', 'highPrice' => '60', 'priceCurrency' => 'KWD', 'offers' => [$of]]), ['name: عطر العود · @type: AggregateOffer · lowPrice: 30 · highPrice: 60 · priceCurrency: KWD', $o]],
            [$item(['@type' => 'Offer', 'priceSpecification' => $spec + ['billingDuration' => 1, 'unitCode' => 'MON', 'priceType' => 'https://schema.org/ListPrice']]), ['name: عطر العود · @type: Offer · @type: UnitPriceSpecification · price: 30 · priceCurrency: KWD · billingDuration: 1 · unitCode: MON · priceType: https://schema.org/ListPrice']],
            [$item($of + ['eligibleQuantity' => 12, 'priceValidUntil' => '2020-01-01', 'seller' => ['name' => 'متجر'], 'url' => 'https://a.test', 'shippingDetails' => ['shippingRate' => ['value' => 2]]]), ["{$o} · eligibleQuantity: 12 · priceValidUntil: 2020-01-01"]],
            [[$item($of), $item(['price' => '5'] + $of, ['name' => 'قهوة'])], [$o, 'name: قهوة · price: 5 · @type: Offer · priceCurrency: KWD']],
            [['@graph' => [['@type' => 'WebPage', 'name' => 'صفحة'], $item($of)]], [$o]],
            [['@type' => 'WebPage', 'name' => 'بلا سعر'], []],
        ] as [$data, $want]) $this->assertSame($want, $this->said('<script type="application/ld+json">' . json_encode($data, JSON_UNESCAPED_UNICODE) . '</script>'), json_encode($data, JSON_UNESCAPED_UNICODE));
        // رقمٌ بلا علامتَي تنصيص يبقى بأصفاره، ووسمٌ في اسمٍ يُنزع
        $this->assertSame(['name: أ b · price: 12.500'], $this->said('<script type="application/ld+json">{"name":"أ <i>b</i>","price": 12.500 }</script>'));
        $this->assertSame([[], ['broken' => 1]], [$this->said($h = '<script type="application/ld+json">{"@type":"Product","price":30,}</script>'), PriceLines::in($h, '')['why']]);
        $many = PriceLines::in('<script type="application/ld+json">' . json_encode(array_map(fn ($i) => ['name' => "ص{$i}", 'price' => $i], range(1, 25))) . '</script>', '');
        $this->assertSame([20, ['more' => 5]], [count($many['stated']), $many['why']]);
    }

    /** @return list<string> */
    private function said(string $h): array
    {
        $got = PriceLines::in("<html><body><p>30 د.ك</p>{$h}</body></html>", '');
        $this->assertSame([], $got['prices']);

        return array_column($got['stated'], 'text');
    }

    public function test_microdata_and_price_tags_are_shown_too(): void
    {
        $this->assertSame(['name: عطر العود · @type: Offer · price: 30.000 · price: 40 · priceCurrency: KWD'], $this->said('<div itemscope itemtype="https://schema.org/Product"><h1 itemprop="name">عطر العود</h1><div itemprop="offers" itemscope itemtype="https://schema.org/Offer"><span itemprop="price" content="30.000">30</span> <span itemprop="priceCurrency" content="KWD">د.ك</span><meta itemprop="price" content="40"></div></div>'));
        $got = PriceLines::in('<html><head><meta property="og:title" content="عطر العود"><meta property="og:type" content="product"><meta property="product:price:amount" content="30"><meta property="product:price:currency" content="KWD"><meta property="product:sale_price:amount" content="25"></head><body></body></html>', '')['stated'];
        $this->assertSame([['text' => 'og:title: عطر العود · product:price:amount: 30 · product:price:currency: KWD · product:sale_price:amount: 25', 'numbers' => ['30', '25'], 'currencies' => ['KWD']]], $got);
    }

    public function test_price_lines_are_the_words_of_the_page_with_their_neighbours(): void
    {
        $lines = fn (string $h) => array_column(PriceLines::lines(PriceLines::text("<body>{$h}</body>")), 'line');
        $this->assertSame(['كان 50 د.ك وصار 40 د.ك', 'Basic plan $9.99', '١٢٫٥٠٠ د.ك', 'السعر: 99', '12.000', 'قميص 30 دينار'], $lines('<p>كان 50 د.ك وصار 40 د.ك</p><p>Basic plan $9.99</p><p>١٢٫٥٠٠ د.ك</p><p>السعر: 99</p><p>وصف</p><div>12.000</div><div>KWD</div><p>قميص 30 دينار</p>'));
        $this->assertSame([], $lines('<p>اتصل بنا على 22334455</p><p>وزنه 500 جم</p><p style="display:none">سرٌّ 10 د.ك</p><p hidden>سرٌّ 11 د.ك</p>'));
        $this->assertSame([1 => ['line' => '9 د.ك', 'before' => ['أ'], 'after' => ['ب', 'ج']]], PriceLines::lines("أ\n9 د.ك\nب\nج\nد"));
    }

    public function test_data_that_is_not_read_is_said_and_old_columns_still_work(): void
    {
        $this->web[self::PAGE] = self::html(['باقة النمو 40 د.ك', 'دعمٌ على مدار الساعة لكل الباقات في كل الأيام']) . '<script type="application/ld+json">{"price":30,}</script>';
        $p = $this->watch(['facts' => '1']);
        $this->actingAs($this->rep)->get(route('market.pages'))->assertOk()->assertSee(StatedPrice::WHY['broken'])->assertSee('لا سعرَ في بياناتها');
        // قبل الهجرة: السطورُ تُعرض ويُكتب منها
        foreach (['unsure_why', 'stated', 'left_at'] as $c) Schema::table('page_versions', fn ($t) => $t->dropColumn($c));
        \App\Support\Platform\SchemaCache::flush();
        $this->web[self::PAGE] = self::product('كرسي', '45', 'كرسي 45 د.ك');
        $this->travelTo('2027-03-03 10:00');
        $this->artisan('hub:page-watch')->assertExitCode(0);
        $this->assertSame([1, []], [$this->finds($p)['unsure'], $this->finds($p)['versions'][0]['stated']]);
        $this->send('write', $p, $this->typed($p, ['line' => 1, 'name' => 'كرسي']))->assertSessionHasNoErrors();
        $this->assertSame(1, CompetitorPrice::count());
    }

    /** ما لم نعد نقرؤه لا يبقى سعرُه القديمُ معروضاً */
    public function test_prices_leave_with_the_pages_that_said_them(): void
    {
        $shop = self::html(['دعمٌ على مدار الساعة لكل الباقات في كل الأيام']);
        $with = fn (string $a) => str_replace('</body>', $a . '</body>', $shop);
        $this->web[self::PAGE] = $with('<a href="/products/1">منتج</a>');
        $this->web['https://rival.example.test/products/1'] = self::product('عطر العود', '18.500', '18.500 د.ك');
        $p = $this->watch(['facts' => '1', 'within' => '1']);
        $n = fn () => count(array_merge(...array_column($this->finds($p)['versions'], 'stated')));
        $round = function () { $this->travel(2)->days(); $this->artisan('hub:page-watch')->assertExitCode(0); };
        $round();
        $this->assertSame(1, $n());
        // تعطّل الموقعُ يوماً: السعرُ يبقى بيومه
        $this->web['https://rival.example.test/products/1'] = [503, '', []];
        $round();
        $this->assertSame(1, $n());
        $old = collect($this->finds($p)['versions'])->firstWhere('url', 'https://rival.example.test/products/1');
        // خرجت الصفحةُ من روابط الموقع
        $this->web[self::PAGE] = $shop;
        $round();
        $this->assertSame([0, 0], [$n(), $this->finds($p)['unsure']]);
        // ولا يُكتب مما كان معروضاً، ويبقى نصُّها بيومه
        $this->send('write', $p, ['version' => $old['id'], 'seen' => $old['seen'], 'line' => array_key_first($old['lines']), 'name' => 'عطر', 'amount' => '18.5', 'currency' => 'KWD', 'for' => 'once'])->assertSessionHasErrors('line');
        $this->assertSame(0, CompetitorPrice::count());
        $this->actingAs($this->rep)->get(route('market.pages'))->assertSee('لم نعد نقرؤها منذ');
        // والصفحةُ نفسُها صارت تُحوِّل إلى موقعٍ آخر
        $this->web[self::PAGE] = self::product('باقة النمو', '45', 'باقة النمو 45 د.ك');
        $round();
        $this->assertSame(1, $n());
        $this->web[self::PAGE] = [302, '', ['Location' => 'https://else.example.test/']];
        $round();
        $this->assertSame([0, 0], [$n(), $this->finds($p)['unsure']]);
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
        $b = PageFinds::of($far, [$theirs->id])[$theirs->id]['versions'][0];
        $this->assertSame([1, 1], [count($this->finds($mine)['versions'][0]['stated']), count($b['stated'])]);
        // لا تكتب واحدةٌ من نسخةِ غيرها برقمها
        $x = ['version' => $b['id'], 'seen' => $b['seen'], 'line' => 'd0', 'name' => 'أ', 'amount' => '20', 'currency' => 'KWD', 'for' => 'once'];
        $this->send('write', $mine, $x)->assertNotFound();
        $this->send('write', $theirs, $x)->assertNotFound();
        $this->nextProduct('2027-03-03', 'باقة البداية', '21');
        foreach ([$this->finds($mine), PageFinds::of($far, [$theirs->id])[$theirs->id]] as $f) $this->assertStringContainsString('price: 21', $f['versions'][0]['stated'][0]);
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
