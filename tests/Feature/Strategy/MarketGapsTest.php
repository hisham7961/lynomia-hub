<?php

namespace Tests\Feature\Strategy;

use App\Models\Strategy\Market;
use App\Models\Strategy\MarketGap;
use App\Models\Strategy\MarketPartner;
use App\Models\User;
use App\Support\Insights\Strategy\Entry\EntryDesk;
use App\Support\Insights\Strategy\Entry\Gaps;
use App\Support\Insights\Strategy\Entry\Partners;
use App\Support\Insights\Strategy\Entry\Places;
use App\Support\Insights\Strategy\Market\RivalDesk;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Research\Statistics\Countries;
use App\Support\Sources\MirrorScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/** E-027: فجواتٌ وشركاءُ وبلادٌ تُقترح، ممّا سُجّل وقُرئ وبحقِّ قارئه */
class MarketGapsTest extends TestCase
{
    use DeclaredShape, PageFixture;

    private Market $market;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPages();
        $this->market = EntryDesk::add($this->rep, (string) $this->co->id, ['name' => 'متاجر جدة', 'country' => 'السعودية', 'buyers' => 'firms']);
    }

    /** @param array<string, mixed> $x */
    private function fact(string $question, array $x = []): void
    {
        EntryDesk::fact($this->rep, $this->market, $x + ['question' => $question, 'kind' => 'source', 'source' => 'تقرير الغرفة', 'seen_on' => '2026-07-01']);
    }

    private function act(array $x, ?User $u = null)
    {
        return $this->actingAs($u ?? $this->rep)->post('/markets', $x + ['market' => $this->market->id, 'company' => $this->co->id]);
    }

    /** @return list<string> */
    private function found(?User $u = null): array
    {
        return array_column(Gaps::of($u ?? $this->rep, $this->market)['found'], 'kind');
    }

    private function say(int $n, string $to, string $note = ''): array
    {
        $f = Gaps::of($this->rep, $this->market)['found'][$n];

        return ['do' => 'gap_say', 'found' => $f['key'], 'seen' => $f['print'], 'to' => $to, 'note' => $note];
    }

    public function test_gaps_come_from_what_was_recorded_and_a_persons_word_stays(): void
    {
        $this->fact('lack', ['body' => 'توصيلٌ في اليوم نفسه', 'url' => 'https://chamber.example.test/r']);
        $this->fact('lack', ['body' => 'ضمانٌ سنتين', 'kind' => 'assumed', 'source' => 'ظنّ']);
        $i = $this->item(['name' => 'باقة جدة', 'country' => 'السعودية']);
        $this->item(['name' => 'باقة الكويت', 'country' => 'الكويت']);
        $this->assertSame(['lack', 'loose'], $this->found());
        $this->actingAs($this->rep)->get("/markets/{$this->market->id}")->assertOk()->assertSee('توصيلٌ في اليوم نفسه')->assertSee('https://chamber.example.test/r')->assertSee('«باقة جدة» من متاجر الخليج')->assertDontSee('باقة الكويت');
        $this->act($this->say(1, 'refused'))->assertSessionHasErrors('note');
        $stale = $this->say(1, 'refused', 'عندنا مثلُه');
        RivalDesk::price($this->rep, $i, ['amount' => '44', 'currency' => 'KWD', 'seen_on' => '2026-07-02', 'price_url' => 'https://rival.example.test/b']);
        $this->act($stale)->assertSessionHasErrors('note');
        $this->act($this->say(1, 'refused', 'عندنا مثلُه'))->assertSessionHasNoErrors();
        $this->act($this->say(0, 'kept', 'مخزنٌ في جدة'))->assertSessionHasNoErrors();
        $this->assertSame([], $this->found());
        RivalDesk::state($this->rep, $i, 'gone');
        $this->assertSame(['gone'], $this->found());     // سببٌ آخر، وكلمتُه في الأول باقية
        $g = MarketGap::query()->where('state', 'kept')->sole();
        $this->assertTrue(Gaps::of($this->rep, $this->market)['kept'][0]['stands']);
        EntryDesk::withdraw($this->rep, $this->market, \App\Models\Strategy\MarketFact::query()->where('kind', 'source')->sole()->id, 'قرأتُه خطأً');
        $this->assertFalse(Gaps::of($this->rep, $this->market)['kept'][0]['stands']);
        $this->get("/markets/{$this->market->id}")->assertSee('لم يعد سببُها في السجل');
        $this->act(['do' => 'gap_over', 'gap' => $g->id, 'why' => 'صار يوصل غيرُنا'])->assertSessionHasNoErrors();
        $this->act(['do' => 'gap_over', 'gap' => $g->id, 'why' => 'ثانية'])->assertSessionHasErrors('why');
        $w = ['do' => 'gap', 'kind' => 'complaint', 'said' => 'يشكون تأخّرَ الردّ', 'source' => 'مكالمات', 'seen_on' => '2026-07-01'];
        $this->act($w)->assertSessionHasNoErrors();
        $this->act($w)->assertSessionHasNoErrors();
        $this->assertSame(1, MarketGap::query()->where('kind', 'complaint')->count());
        $this->act(['seen_on' => '2026-07-03'] + $w)->assertSessionHasErrors('seen_on');
        EntryDesk::state($this->rep, $this->market, 'aside', 'لا وقت');
        $this->act(['said' => 'غيرُها'] + $w)->assertSessionHasErrors('said');
    }

    public function test_what_came_from_the_rivals_is_read_with_todays_right(): void
    {
        $this->item(['name' => 'باقة جدة', 'country' => 'السعودية', 'price_url' => 'https://rival.example.test/secret-45']);
        $this->act($this->say(0, 'kept', 'عرضٌ أوضح'))->assertSessionHasNoErrors();
        foreach ([['pricing' => 'hide'], ['name' => 'hide']] as $rule) {
            $u = $this->reader([$this->co->id], self::marketMatrix(), ['field_rules' => ['competitors' => $rule]]);
            $text = $this->actingAs($u)->get("/markets/{$this->market->id}")->assertOk()->getContent();
            $this->assertStringNotContainsString(isset($rule['name']) ? 'متاجر الخليج' : 'secret-45', $text);
            $this->assertStringNotContainsString('لم يعد سببُها', $text);
        }
        $this->act(['do' => 'gap', 'kind' => 'service', 'said' => 'س', 'source' => 'س', 'seen_on' => '2026-07-01'], $this->reader([$this->co->id], ['competitors' => ['v' => 1]]))->assertForbidden();
        $this->act($this->partnerIn(), $this->reader([$this->co->id], ['competitors' => ['v' => 1]]))->assertForbidden();
        $other = $this->company('شركة باء');
        $this->feature(SectionAccess::MARKET, $other);
        $far = $this->reader([$other->id], self::marketMatrix());
        $this->actingAs($far)->get("/markets/{$this->market->id}")->assertNotFound();
        $this->act($this->partnerIn(), $far)->assertNotFound();
        $this->feature(SectionAccess::MARKET, null, false);
        $this->act($this->partnerIn())->assertNotFound();
        $this->assertSame(0, MarketPartner::count());
    }

    /** @return array<string, mixed> */
    private function partnerIn(array $x = []): array
    {
        return $x + ['do' => 'partner', 'name' => 'شركة التوزيع الأولى', 'role' => 'distributor', 'source' => 'دليل الغرفة', 'seen_on' => '2026-07-01'];
    }

    public function test_a_partner_is_agreed_only_on_papers_that_still_stand(): void
    {
        $this->act($this->partnerIn())->assertSessionHasNoErrors();
        $this->act($this->partnerIn(['name' => 'شركه التوزيع الاولي']))->assertSessionHasErrors('name');
        $p = MarketPartner::sole();
        $all = fn (?string $until = null) => array_fill_keys(array_keys(Partners::CHECKS), ['state' => 'yes', 'paper' => 'عقد 12', 'until' => $until]);
        $go = fn (array $x) => $this->act($x + ['do' => 'partner_change', 'partner' => $p->id, 'on' => $p->refresh()->version, 'state' => 'found'] + $this->partnerIn());
        $go(['state' => 'agreed'])->assertSessionHasErrors('state');
        $go(['checks' => ['right' => ['state' => 'yes']]])->assertSessionHasErrors('checks.right.paper');
        $go(['state' => 'agreed', 'checks' => ['conflict' => ['state' => 'no']] + $all()])->assertSessionHasErrors('state');
        $go(['state' => 'dropped'])->assertSessionHasErrors('why');
        $go(['state' => 'agreed', 'checks' => $all('2026-07-20')])->assertSessionHasNoErrors();
        $go(['on' => 1, 'state' => 'dropped', 'why' => 'قديم'])->assertSessionHasErrors('state');
        $this->assertSame(['agreed', false], [$p->refresh()->state, Partners::of($this->market)[0]['lapsed']]);
        $this->travelTo('2026-07-21 09:00');
        $this->actingAs($this->rep)->get("/markets/{$this->market->id}")->assertSee('اتفاقٌ انتهى بعضُ أوراقه')->assertSee('انتهت ورقتُه في 2026-07-20');
        $go(['state' => 'agreed', 'checks' => $all('2026-07-20')])->assertSessionHasErrors('state');
        $x = $this->declared($this->phone($this->rep)->getJson("/api/mobile/v1/ops/strategy/markets/{$this->market->id}"), 'mobile.ops.strategy.entry');
        $this->assertSame([true, 5, 'past'], [$x['partners'][0]['lapsed'], count($x['partners'][0]['left']), $x['partners'][0]['checks'][0]['state']]);
    }

    /** طلبٌ من عميلٍ في بلد */
    private function bought(string $code, string $day, int $partner): void
    {
        $c = (string) DB::table('odoo_companies')->where('company_id', $this->co->id)->orderBy('id')->value('connection_id');
        $s = (string) DB::table('odoo_companies')->where('company_id', $this->co->id)->orderBy('id')->value('id');
        DB::table('odoo_partners')->insertOrIgnore(['id' => (string) Str::uuid(), 'connection_id' => $c, 'odoo_id' => $partner, 'name' => "عميل {$partner}", 'country_code' => $code]);
        DB::table('odoo_sales_orders')->insert(['id' => (string) Str::uuid(), 'connection_id' => $c, 'odoo_company_id' => $s, 'odoo_id' => random_int(10 ** 6, 10 ** 9), 'name' => 'SO' . $partner, 'state' => 'sale', 'order_day' => $day, 'currency_code' => 'KWD', 'partner_odoo_id' => $partner]);
    }

    private function mirror(): User
    {
        $this->feature(MirrorScope::FEATURE);
        $conn = \App\Models\OdooConnection::create(['name' => 'ح', 'url' => 'https://odoo.example.test', 'db' => 'x', 'username' => 'r@example.test'])->id;
        \App\Models\Mirror\OdooCompany::create(['connection_id' => $conn, 'odoo_id' => 1, 'name' => 'م', 'currency_code' => 'KWD', 'company_id' => $this->co->id]);

        return $this->reader([$this->co->id], self::marketMatrix() + ['fin' => ['v' => 1], 'clients' => ['v' => 1]]);
    }

    public function test_places_come_with_source_and_date_and_a_no_stays_until_another_kind_of_reason(): void
    {
        $sales = $this->mirror();
        $this->bought('QA', '2026-06-10', 11);
        $this->bought('QA', '2026-06-12', 12);
        $this->bought('QA', '2024-01-01', 13);       // قبل سنة
        $this->bought('SA', '2026-06-12', 14);       // ندرسه
        $new = fn (?User $u = null) => Places::of($u ?? $sales, (string) $this->co->id)['new'];
        $this->assertSame([['QA', 'اشترى منا منه عميلان في آخر سنة', 'أوامر البيع في أودو', '2026-06-12']], array_map(fn ($p) => [$p['country'], $p['reasons'][0]['said'], $p['reasons'][0]['source'], $p['reasons'][0]['on']], $new()));
        $this->assertSame([], $new($this->rep));     // لا يقرأ عملاءَ أودو
        $this->assertSame([], $new($this->reader([$this->co->id], self::marketMatrix() + ['fin' => ['v' => 1]])), 'يرى المبيعات ولا يرى العملاء');
        $this->actingAs($this->rep)->get('/markets?company=' . $this->co->id)->assertOk()->assertDontSee('بلادٌ قد تُدرس');
        $no = fn (string $why) => $this->act(['do' => 'unfit', 'country_code' => 'QA', 'seen' => $new()[0]['print'] ?? str_repeat('0', 40), 'why' => $why], $sales);
        $stale = $new()[0]['print'];
        $this->bought('QA', '2026-06-20', 15);
        $this->act(['do' => 'unfit', 'country_code' => 'QA', 'seen' => $stale, 'why' => 'بعيد'], $sales)->assertSessionHasErrors('why');
        $no('بعيدٌ عنا')->assertSessionHasNoErrors();
        $this->bought('QA', '2026-06-21', 16);
        $this->assertSame([], $new());               // من النوع نفسِه
        $this->item(['name' => 'باقة الدوحة', 'country' => 'Qatar']);
        $this->assertStringContainsString('بعيدٌ عنا', (string) $new()[0]['again']);
        $this->actingAs($sales)->get('/markets?company=' . $this->co->id)->assertSee('باقة الدوحة')->assertSee('ندرسه');
        $x = $this->declared($this->phone($sales)->getJson('/api/mobile/v1/ops/strategy/markets?company=' . $this->co->id), 'mobile.ops.strategy.markets');
        $this->assertSame(['QA', 2], [$x['places'][0]['country'], count($x['places'][0]['reasons'])]);
        $this->app['auth']->forgetGuards();
        $this->act(['do' => 'add', 'name' => 'قطر', 'country' => 'قطر'], $sales)->assertSessionHasNoErrors();
        $this->assertSame([], $new());
        $this->assertSame(2, Market::count());
    }

    public function test_a_page_that_names_a_place_is_quoted(): void
    {
        $this->web[self::PAGE] = self::html(['نشحن للإمارات وقطر والبحرين', 'ماسورة قطر 20 مم', 'باقة النمو 45 د.ك']);
        $this->watch(['facts' => '1', 'name' => 'باقات الخليج']);
        $p = collect(Places::of($this->rep, (string) $this->co->id)['new'])->keyBy('country');
        $this->assertSame(['AE', 'BH', 'QA'], $p->keys()->sort()->values()->all());
        $this->assertSame(['في صفحة «باقات الخليج»: «نشحن للإمارات وقطر والبحرين»', '2026-07-02'], [$p['QA']['reasons'][0]['said'], $p['QA']['reasons'][0]['on']]);
        $blind = $this->reader([$this->co->id], self::marketMatrix(), ['field_rules' => ['competitors' => ['pricing' => 'hide']]]);
        $this->assertSame([], Places::of($blind, (string) $this->co->id)['new']);
    }

    public function test_a_name_with_another_meaning_is_not_a_place(): void
    {
        $this->assertSame([], Countries::named('قطر الأنبوب 20 مم'));
        $this->assertSame([], Countries::named('bone china cup'));
        $this->assertSame([], Countries::named('المصريون'));
        $this->assertSame(['SA', 'QA'], Countries::named('الشحن إلى قطر والسعودية'));
        $this->assertSame(['SA', 'AE'], Countries::named('Ships to KSA, UAE'));
        $this->assertSame('QA', Countries::code('Qatar'));
    }

    public function test_before_its_migration_the_pages_work(): void
    {
        foreach (['market_gaps', 'market_partners', 'market_ideas'] as $t) Schema::drop($t);
        \App\Support\Platform\SchemaCache::flush();
        $this->actingAs($this->rep)->get("/markets/{$this->market->id}")->assertOk()->assertDontSee('فجواتُ السوق');
        $this->get('/markets?company=' . $this->co->id)->assertOk();
        $this->act($this->partnerIn())->assertNotFound();
        $this->declared($this->phone($this->rep)->getJson("/api/mobile/v1/ops/strategy/markets/{$this->market->id}"), 'mobile.ops.strategy.entry');
    }
}
