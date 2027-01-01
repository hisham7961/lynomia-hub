<?php

namespace Tests\Feature\Strategy;

use App\Models\Strategy\CompetitorItem;
use App\Models\Strategy\CompetitorPrice;
use App\Models\Strategy\RivalAnswer;
use App\Models\User;
use App\Support\Insights\Strategy\Market\PriceAhead;
use App\Support\Insights\Strategy\Market\RivalAnswers;
use App\Support\Insights\Strategy\Market\RivalBook;
use App\Support\Insights\Strategy\Market\RivalDesk;
use App\Support\Insights\Strategy\SectionAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** E-026: سعرٌ متوقَّعٌ من أسعارٍ سُجّلت بأيامها، وردٌّ يختاره إنسانٌ على ما قرأه */
class RivalAheadTest extends TestCase
{
    use DeclaredShape, MarketFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootMarket();
    }

    /** أسعارٌ معلنةٌ في آخر كلِّ شهر، آخرُها يونيو @param array<string, string> $of الشهرُ ⇒ السعر @param array<string, mixed> $x */
    private function priced(array $of, array $x = []): CompetitorItem
    {
        $i = $this->item(['amount' => '', 'currency' => null, 'seen_on' => null, 'price_url' => null, 'name' => 'باقة ' . count($of) . CompetitorItem::count()]);
        foreach ($of as $m => $amount) $this->saw($i, $m . '-20', $amount, $x);

        return $i->refresh();
    }

    /** @param array<string, mixed> $x */
    private function saw(CompetitorItem $i, string $day, string $amount, array $x = []): CompetitorPrice
    {
        return RivalDesk::price($this->rep, $i, $x + ['amount' => $amount, 'currency' => 'KWD', 'seen_on' => $day, 'price_url' => 'https://rival.example.test/plans?d=' . $day]);
    }

    /** @return array<string, mixed> */
    private function ahead(CompetitorItem $i): array
    {
        return PriceAhead::of($i->refresh()->prices, today()->toDateString());
    }

    /** @return array<string, mixed> */
    private function row(CompetitorItem $i, ?User $u = null): array
    {
        return RivalBook::items($u ?? $this->rep, (string) $this->co->id, null, $i->id)['rows'][0];
    }

    private const RISING = ['2025-11' => '40', '2025-12' => '41', '2026-01' => '42', '2026-02' => '43', '2026-03' => '44', '2026-04' => '45', '2026-05' => '46', '2026-06' => '47'];

    public function test_a_forecast_says_its_basis_and_range_and_only_as_far_as_it_was_tried(): void
    {
        $a = $this->ahead($this->priced(self::RISING));
        $this->assertSame('ok', $a['state']);
        $this->assertSame([['2026-07', '48.000', '48.000', '48.000'], ['2026-08', '49.000', '49.000', '49.000'], ['2026-09', '50.000', '50.000', '50.000']], array_map(fn ($m) => [$m['month'], $m['value']->toString(), $m['low']->toString(), $m['high']->toString()], $a['months']));
        $this->assertStringContainsString('من أسعار 8 أشهرٍ، 2025-11 إلى 2026-06', (string) $a['basis']);
        // بالورقة: الخطُّ يخطئ 2 و3.5 و1.2، وآخرُ سعرٍ يخطئ 1 و4 و2
        // ستّةُ أشهرٍ جُرّب فيها شهرٌ واحدٌ قادمٌ ثلاثَ مرات: لا يُقال ما بعده. والمدى أبعدُ خطأٍ وقع
        $a = $this->ahead($this->priced(['2026-01' => '40', '2026-02' => '42', '2026-03' => '41', '2026-04' => '40', '2026-05' => '44', '2026-06' => '42']));
        $m = $a['months'][0];
        $this->assertSame(['ok', 1, '2026-07', '43.000', '39.500', '46.500', 3], [$a['state'], count($a['months']), $m['month'], $m['value']->toString(), $m['low']->toString(), $m['high']->toString(), $m['tries']]);
    }

    public function test_what_is_not_enough_says_how_many_more(): void
    {
        $a = $this->ahead($this->priced(['2026-03' => '44', '2026-04' => '45', '2026-05' => '46', '2026-06' => '47']));
        $this->assertSame(['short', 2, []], [$a['state'], $a['missing'], $a['months']]);
        $this->assertStringContainsString('4، ويلزم التوقعَ 6. بقي 2.', $a['said']);
        $this->assertSame(6, $this->ahead($this->priced([]))['missing']);
        // الشهرُ الجاري لم ينتهِ، والعرضُ ليس سعراً معلناً، والمسحوبُ لم يُرَ
        $i = $this->priced(array_slice(self::RISING, -5, null, true));
        $this->saw($i, '2026-07-01', '47');
        $this->saw($i, '2026-01-20', '30', ['kind' => 'offer']);
        $gone = $this->saw($i, '2026-01-21', '42');
        $this->assertSame('ok', $this->ahead($i)['state']);
        RivalDesk::withdraw($this->rep, $i, $gone->id, 'قرأتُه خطأً');
        $this->assertSame(['short', 1], [$this->ahead($i)['state'], $this->ahead($i)['missing']]);
        // فجوةٌ لا تُملأ: خمسةُ أشهرٍ مسجّلةٌ من سبعة
        $this->assertSame('short', $this->ahead($this->priced(array_diff_key(self::RISING, ['2026-02' => 1, '2026-04' => 1, '2025-11' => 1])))['state']);
    }

    public function test_a_price_that_gives_no_ground_gets_no_number(): void
    {
        $flat = array_map(fn () => '45', self::RISING);
        $this->assertSame(['steady', []], [$this->ahead($i = $this->priced($flat))['state'], $this->ahead($i)['months']]);
        $i = $this->priced(self::RISING);
        $this->saw($i, '2026-07-01', '39');
        $this->assertSame('moved', $this->ahead($i)['state']);
        $this->assertSame('unsure', $this->ahead($this->priced(['2026-01' => '10', '2026-02' => '60', '2026-03' => '10', '2026-04' => '60', '2026-05' => '10', '2026-06' => '60']))['state']);
        $this->assertSame('ok', $this->ahead($i = $this->priced(self::RISING))['state']);
        $this->travelTo('2026-08-02 09:00');
        $this->assertSame(['old', []], [$this->ahead($i)['state'], $this->ahead($i)['months']]);
    }

    /** @param array<string, mixed> $x @return array<string, mixed> */
    private function in(CompetitorItem $i, array $x = []): array
    {
        return $x + ['do' => 'answer', 'item' => $i->id, 'answer' => 'differ', 'why' => 'عملاؤنا يسألون عن الضمان', 'look_on' => '2026-08-05', 'read' => RivalAnswers::print($this->row($i))];
    }

    public function test_an_answer_is_to_what_was_read_and_is_looked_at_later(): void
    {
        $i = $this->priced(self::RISING);
        $page = '/market/rivals/' . $this->rival->id . '?company=' . $this->co->id;
        $this->actingAs($this->rep)->get($page)->assertOk()->assertSee('48.000')->assertSee('إن بقي الحالُ كما كان')->assertSee('لا تفعل شيئاً')->assertSee('أبرز ما يميّزك');
        $in = $this->in($i);
        $this->saw($i, '2026-07-02', '47');     // كتب غيرُه سعراً بعد أن فُتحت الصفحة
        $this->post('/market', $in)->assertSessionHasErrors('answer');
        $this->assertSame(0, RivalAnswer::count());
        $this->post('/market', $this->in($i))->assertRedirect()->assertSessionHasNoErrors();
        $a = RivalAnswer::sole();
        $this->assertSame(['47.000', '48.000'], [$a->stood['price'], $a->stood['months'][0]['value']]);
        $this->post('/market', $this->in($i, ['answer' => 'nothing']))->assertSessionHasErrors('answer');
        $turn = fn (string $to, string $said = '') => $this->actingAs($this->rep)->post('/market', ['do' => 'answered', 'item' => $i->id, 'reply' => $a->id, 'to' => $to, 'outcome' => $said]);
        $turn('looked', 'بقيت المبيعات')->assertSessionHasErrors('outcome');    // لم يُنفَّذ بعد
        $turn('done')->assertSessionHasNoErrors();
        $this->artisan('hub:strategy-watch')->assertSuccessful();
        $open = fn () => DB::table('alert_instances')->where('dedup_key', 'market:answer:' . $a->id)->where('status', '!=', 'resolved')->count();
        $this->assertSame(0, $open());
        $this->travelTo('2026-08-05 09:00');
        $this->saw($i, '2026-07-28', '52');
        $this->artisan('hub:strategy-watch')->assertSuccessful();
        $this->assertSame(1, $open());
        $this->assertStringNotContainsString('47', (string) DB::table('alert_instances')->where('dedup_key', 'market:answer:' . $a->id)->value('body'));
        $this->actingAs($this->rep)->get($page)->assertSee('حان أن يُراجع')->assertSee('خارج المدى')->assertSee('52.000');
        $turn('looked')->assertSessionHasErrors('outcome');
        $turn('looked', 'لم تتغيّر مبيعاتُنا')->assertSessionHasNoErrors();
        $this->assertSame(0, $open());
        $this->get($page)->assertSee('لم تتغيّر مبيعاتُنا')->assertSee('ولا يُثبت السبب');
        $turn('dropped', 'لا')->assertSessionHasErrors('outcome');
        $this->assertSame(0, DB::table('audits')->where('action', RivalAnswers::AUDIT)->where(fn ($q) => $q->where('after', 'like', '%47.0%')->orWhere('after', 'like', '%48.0%'))->count());
        $this->expectException(\LogicException::class);
        $a->refresh()->update(['outcome' => 'غيرُه']);
    }

    public function test_with_nothing_to_answer_only_waiting_is_offered(): void
    {
        $i = $this->priced(['2026-05' => '45', '2026-06' => '45']);
        $this->assertSame(['nothing', 'watch'], RivalAnswers::open($this->row($i)));
        $this->actingAs($this->rep)->post('/market', $this->in($i))->assertSessionHasErrors('answer');
        $this->post('/market', $this->in($i, ['answer' => 'watch']))->assertSessionHasNoErrors();
        $this->saw($j = $this->priced(['2026-05' => '45']), '2026-06-20', '40');
        $this->assertCount(7, RivalAnswers::open($this->row($j)));     // تحرّكٌ رُئي يُردّ عليه
        $this->assertSame([], RivalAnswers::open(['price' => null] + $this->row($j)));
    }

    public function test_who_does_not_see_their_prices_sees_neither_the_forecast_nor_the_answers(): void
    {
        $i = $this->priced(self::RISING);
        RivalAnswers::choose($this->rep, $i, $in = ['why' => 'ضمانُنا أطول'] + $this->in($i));
        $page = '/market/rivals/' . $this->rival->id . '?company=' . $this->co->id;
        $blind = $this->reader([$this->co->id], self::marketMatrix(), ['field_rules' => ['competitors' => ['pricing' => 'hide']]]);
        $this->assertSame([null, []], [$this->row($i, $blind)['ahead'], RivalAnswers::of($blind, [$this->row($i, $blind)])]);
        $text = self::plainText($this->actingAs($blind)->get($page)->assertOk()->getContent());
        foreach (['المتوقَّع', 'ضمانُنا أطول', '48.000', 'أبرز'] as $no) $this->assertStringNotContainsString($no, $text);
        $this->post('/market', $in)->assertForbidden();
        $x = $this->declared($this->phone($blind)->getJson('/api/mobile/v1/ops/strategy/market/rivals/' . $this->rival->id . '?company=' . $this->co->id), 'mobile.ops.strategy.rival');
        $this->assertSame([null, []], [$x['items'][0]['ahead'], $x['items'][0]['answers']]);
        $readOnly = $this->reader([$this->co->id], ['competitors' => ['v' => 1]]);
        $this->app['auth']->forgetGuards();
        $this->actingAs($readOnly)->get($page)->assertOk()->assertSee('48.000')->assertSee('ضمانُنا أطول')->assertDontSee('سجّل الردّ');
        $this->post('/market', $in)->assertForbidden();
        $far = $this->company('شركة باء');
        $this->feature(SectionAccess::MARKET, $far);
        $this->actingAs($this->reader([$far->id], self::marketMatrix()))->post('/market', $in)->assertNotFound();
        $this->feature(SectionAccess::MARKET, null, false);
        $this->actingAs($this->rep)->post('/market', $in)->assertNotFound();
    }

    public function test_the_phone_reads_what_the_screen_says(): void
    {
        $i = $this->priced(self::RISING);
        RivalAnswers::choose($this->rep, $i, $this->in($i));
        $this->travelTo('2026-08-02 09:00');
        $x = $this->declared($this->phone($this->rep)->getJson('/api/mobile/v1/ops/strategy/market/rivals/' . $this->rival->id . '?company=' . $this->co->id), 'mobile.ops.strategy.rival')['items'][0];
        $this->assertSame(['old', [], '47.000', '2026-07', null, null], [$x['ahead']['state'], $x['ahead']['months'], $x['answers'][0]['price_then']['amount'], $x['answers'][0]['came'][0]['month'], $x['answers'][0]['came'][0]['seen'], $x['answers'][0]['came'][0]['within']]);
    }

    public function test_before_its_migration_the_page_works(): void
    {
        $i = $this->priced(self::RISING);
        Schema::drop('rival_answers');
        \App\Support\Platform\SchemaCache::flush();
        $this->actingAs($this->rep)->get('/market/rivals/' . $this->rival->id . '?company=' . $this->co->id)->assertOk()->assertSee('48.000')->assertDontSee('سجّل الردّ');
        $this->post('/market', $this->in($i))->assertNotFound();
        $this->artisan('hub:strategy-watch')->assertSuccessful();
    }
}
