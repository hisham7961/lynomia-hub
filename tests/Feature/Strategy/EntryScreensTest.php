<?php

namespace Tests\Feature\Strategy;

use App\Models\Decision;
use App\Models\Strategy\Market;
use App\Models\Strategy\MarketFact;
use App\Models\Strategy\MarketPaper;
use App\Support\Collaboration\NotificationLink;
use App\Support\Insights\Strategy\Entry\EntryBook;
use App\Support\Insights\Strategy\Entry\EntryDesk;
use App\Support\Insights\Strategy\Entry\EntryWatch;
use App\Support\Insights\Strategy\Entry\Questions;
use App\Support\Insights\Strategy\SectionAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** شاشاتُ الأسواق، ومن يفتحها، وتنبيهُ ما قدُم من ورقتها */
class EntryScreensTest extends TestCase
{
    use EntryFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootEntry();
    }

    public function test_الطريقُ_كاملاً(): void
    {
        $this->actingAs($this->rep)->get(route('market.index'))->assertSee(route('markets.index', ['company' => $this->co->id]));
        $this->post(route('markets.act'), ['do' => 'add', 'company' => $this->co->id, 'name' => 'مقاهي الدوحة', 'country' => 'قطر', 'buyers' => 'firms', 'about' => 'المقاهي المستقلة'])->assertSessionHasNoErrors();
        $m = Market::query()->where('name', 'مقاهي الدوحة')->firstOrFail();
        $post = fn (array $in) => $this->post(route('markets.act'), $in + ['market' => $m->id]);
        // أرقامٌ عربيةٌ وفواصلُ آلاف كما يكتبها الناس
        $post(['do' => 'fact', 'question' => 'size', 'kind' => 'source', 'number' => '٣١٠٬٠٠٠٬٠٠٠', 'currency' => 'QAR', 'counts' => 'ما يُنفق على الأنظمة', 'year' => '2025', 'source' => 'تقرير الغرفة', 'url' => 'https://report.example.test', 'seen_on' => '2026-07-01'])->assertSessionHasNoErrors()->assertRedirect(route('markets.show', $m->id) . '#q-size');
        $this->assertSame('310000000.000000', (string) MarketFact::query()->firstOrFail()->value);
        $post(['do' => 'fact', 'question' => 'growth', 'kind' => 'source', 'number' => '−3.5', 'counts' => 'عددُ المقاهي', 'year' => '2025', 'source' => 'تقرير الغرفة', 'seen_on' => '2026-07-01'])->assertSessionHasNoErrors();
        $this->get(route('markets.show', $m->id))->assertOk()->assertSee('310,000,000')->assertSee('−3.5٪')->assertSee('https://report.example.test')->assertSee('لا نعرف 12');
        $post(['do' => 'paper', 'on' => 0, 'offer' => 'نظامُ طلبات', 'asks' => array_fill_keys(array_keys(Questions::ASKS), ['state' => 'done', 'note' => 'حُسم في اجتماع يونيو']), 'stops' => "عشرون مقهى في الشهر الرابع\nخسارةُ عشرة آلاف"])->assertSessionHasNoErrors();
        $this->get(route('markets.show', $m->id))->assertSee('عشرون مقهى في الشهر الرابع')->assertSee('حُسم في اجتماع يونيو')->assertSee('النسخة 1');
        $this->actingAs($this->decider)->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp]);
        $post(['do' => 'decide', 'verdict' => 'go', 'why' => 'السوقُ أكبر مما نبيع فيه اليوم', 'due' => '2026-09-01', 'seen' => EntryBook::page($this->decider, $m->refresh())['seen']])->assertSessionHasNoErrors();
        $this->assertSame('2026-09-01', \Illuminate\Support\Carbon::parse(Decision::query()->firstOrFail()->due)->toDateString());
        $this->get(route('markets.index'))->assertSee('مقاهي الدوحة')->assertSee('ندخل')->assertSee('بلا ورقة');
    }

    public function test_مدخلٌ_معطوب_يقول_ما_يُصلحه(): void
    {
        $this->actingAs($this->rep);
        $post = fn (array $in) => $this->from(route('markets.show', $this->market->id))->post(route('markets.act'), $in + ['market' => $this->market->id]);
        $fact = ['do' => 'fact', 'question' => 'size', 'kind' => 'source', 'number' => '5', 'currency' => 'SAR', 'counts' => 'x', 'year' => '2025', 'source' => 'x', 'seen_on' => '2026-07-01'];
        $post(['question' => 'none'] + $fact)->assertSessionHasErrors('question');
        $post(['seen_on' => '2026-07-03'] + $fact)->assertSessionHasErrors('seen_on');
        $post(['url' => 'javascript:alert(1)'] + $fact)->assertSessionHasErrors('url');
        $post(['number' => 'كثير'] + $fact)->assertSessionHasErrors(['number' => 'اكتب «الرقم» بلا فواصل آلاف ولا رموز، مثل 2500 أو -3.5']);
        $post(['number' => '1e9'] + $fact)->assertSessionHasErrors('number');
        $post(['currency' => 'XXX'] + $fact)->assertSessionHasErrors('currency');
        $post(['do' => 'paper', 'on' => 0, 'offer' => 'x', 'asks' => ['unknown' => ['state' => 'done']]])->assertSessionHasErrors('asks');
        $post(['do' => 'paper', 'on' => 0, 'offer' => 'x', 'asks' => ['permits' => ['state' => 'later']]])->assertSessionHasErrors('asks.permits.state');
        $post(['do' => 'aside'])->assertSessionHasErrors('why');
        $post(['do' => 'nothing'])->assertStatus(422);
        $this->assertSame([0, 0], [MarketFact::count(), MarketPaper::count()]);
        // ما كُتب يبقى في النموذج بعد الردّ
        $this->from(route('markets.show', $this->market->id))->followingRedirects()->post(route('markets.act'), ['number' => '12,5x'] + $fact + ['market' => $this->market->id])->assertSee('12,5x');
        // وجوابُ سوقٍ آخرَ لا يُسحب من هذا
        $theirs = $this->fact('lack');
        $two = EntryDesk::add($this->rep, (string) $this->co->id, ['name' => 'متاجر دبي', 'country' => 'الإمارات']);
        $this->actingAs($this->rep)->post(route('markets.act'), ['do' => 'withdraw', 'market' => $two->id, 'fact' => $theirs->id, 'why' => 'خطأ'])->assertNotFound();
        $this->assertNull($theirs->fresh()?->withdrawn_at);
    }

    public function test_شركةٌ_أخرى_ودورٌ_بلا_الوحدة_وقدرةٌ_مطفأة(): void
    {
        $f = $this->fact('buyers', ['body' => 'سرُّ السوق']);
        $this->paper();
        $seen = $this->seen();
        $acts = [['do' => 'edit', 'name' => 'x'], ['do' => 'aside', 'why' => 'x'], ['do' => 'fact', 'question' => 'lack', 'kind' => 'source', 'body' => 'x', 'source' => 'x', 'seen_on' => '2026-07-01'], ['do' => 'withdraw', 'fact' => $f->id, 'why' => 'x'], ['do' => 'paper', 'on' => 1, 'offer' => 'x'], ['do' => 'decide', 'verdict' => 'no', 'why' => 'x', 'seen' => $seen], ['do' => 'task', 'question' => 'lack']];
        $all = function (int $status) use ($acts) {
            foreach ($acts as $in) $this->post(route('markets.act'), $in + ['market' => $this->market->id])->assertStatus($status);
            $this->assertSame([1, 1, 0, 'open', 0], [MarketFact::whereNull('withdrawn_at')->count(), MarketPaper::count(), Decision::count(), $this->market->fresh()->state, DB::table('tasks')->count()]);
        };
        $far = $this->far();
        $this->actingAs($far)->get(route('markets.index'))->assertOk()->assertDontSee('متاجر جدة');
        $this->get(route('markets.index', ['company' => $this->co->id]))->assertNotFound();
        $this->get(route('markets.show', $this->market->id))->assertNotFound()->assertDontSee('سرُّ السوق');
        $all(404);
        $this->post(route('markets.act'), ['do' => 'add', 'company' => $this->co->id, 'name' => 'x'])->assertNotFound();
        // والقارئُ والكاتبُ يردّان بأنفسهما: الجوالُ والأدواتُ تناديهما بلا هذه الشاشة
        $this->assertSame(['rows' => [], 'more' => 0], EntryBook::markets($far, (string) $this->co->id));
        $status = function (callable $do): int {
            try {
                $do();
            } catch (HttpException $e) {
                return $e->getStatusCode();
            }

            return 200;
        };
        $this->assertSame([404, 404, 404], array_map($status, [fn () => EntryDesk::add($far, (string) $this->co->id, ['name' => 'x']), fn () => EntryDesk::demandDecide($far, $this->market, 'wait'), fn () => EntryDesk::task($far, $this->market, 'lack')]));
        // دورٌ بلا المنافسين، وحسابٌ محدودٌ بمشاريع
        foreach ([$this->reader([$this->co->id], ['okrs' => ['v' => 1, 'e' => 1]]), $this->reader([$this->co->id], self::marketMatrix(), ['scope' => 'proj'])] as $u) {
            $this->actingAs($u)->get(route('markets.show', $this->market->id))->assertForbidden();
            $all(403);
        }
        // يقرأ ولا يكتب
        $eyes = $this->reader([$this->co->id], ['competitors' => ['v' => 1]]);
        $this->actingAs($eyes)->get(route('markets.show', $this->market->id))->assertOk()->assertSee('سرُّ السوق')->assertDontSee('أجب')->assertDontSee('اكتب نسخةً جديدة')->assertDontSee('افتح مهمة');
        $this->get(route('markets.index'))->assertDontSee('أضف السوق');
        foreach (array_slice($acts, 0, 6) as $in) $this->post(route('markets.act'), $in + ['market' => $this->market->id])->assertForbidden();
        $this->post(route('markets.act'), ['do' => 'add', 'name' => 'x'])->assertForbidden();
        $this->assertSame(1, Market::count());
        $this->feature(SectionAccess::MARKET, null, false);
        $this->actingAs($this->rep)->get(route('markets.show', $this->market->id))->assertNotFound();
        $this->get(route('markets.index'))->assertOk()->assertSee('لم تُفعَّل متابعةُ السوق')->assertDontSee('متاجر جدة');
        $all(404);
    }

    public function test_من_نعرف_أنه_يبيع_هناك(): void
    {
        $this->rival->update(['market' => 'السعوديّة والإمارات']);
        $this->item(['country' => 'السعودية', 'amount' => '44.733']);
        $see = fn ($u) => self::plainText((string) $this->actingAs($u)->get(route('markets.show', $this->market->id))->assertOk()->getContent());
        $html = $see($this->rep);
        foreach (['من نعرف أنه يبيع هناك', 'متاجر الخليج', 'باقة النمو', '44.733'] as $s) $this->assertStringContainsString($s, $html);
        $this->assertStringContainsString('لا نعرف 14', $html, 'سجلُّ المنافس لا يُجيب وحدَه عن سؤال');
        foreach (range(1, 4) as $n) $this->item(['name' => "باقة {$n}", 'country' => 'السعودية']);
        $this->assertMatchesRegularExpression('/باقة 3 45\.000 د\.ك في 2026-07-01 ?، وغيرُها صنفان/u', $see($this->rep));
        // محجوبُ الأسعار: يرى الصنفَ بلا سعر. ومحجوبُ السوق: لا يُقال له إن المنافس هناك من ذلك الحقل
        $this->assertStringNotContainsString('44.733', $see($this->reader([$this->co->id], self::marketMatrix(), ['field_rules' => ['competitors' => ['priceFrom' => 'hide']]])));
        $this->item(['country' => null, 'name' => 'صنفٌ بلا بلد']);
        DB::table('competitor_items')->update(['country' => null]);
        $this->assertStringContainsString('متاجر الخليج', $see($this->rep));
        $this->assertStringNotContainsString('متاجر الخليج', $see($this->reader([$this->co->id], self::marketMatrix(), ['field_rules' => ['competitors' => ['market' => 'hide']]])));
    }

    public function test_عنوانُ_القرار_لمن_يقرأ_القرارات(): void
    {
        $this->paper();
        $this->decides('wait');
        $this->actingAs($this->decider)->get(route('markets.show', $this->market->id))->assertSee('سجلُّ القرار');
        $this->actingAs($this->rep)->get(route('markets.show', $this->market->id))->assertOk()->assertSee('نؤجّل')->assertDontSee('سجلُّ القرار');
        // ومن حُجب عنه عنوانُ القرار يقرأ الورقةَ بلا عنوانه
        $reads = fn (array $role) => $this->actingAs($this->reader([$this->co->id], ['competitors' => ['v' => 1], 'decisions' => ['v' => 1]], $role))->get(route('markets.show', $this->market->id))->assertOk()->assertSee('نؤجّل');
        $reads([])->assertSee('سجلُّ القرار');
        $reads(['field_rules' => ['decisions' => ['title' => 'hide']]])->assertDontSee('سجلُّ القرار');
    }

    public function test_ما_قدُم_من_ورقةٍ_لم_تُحسم_تنبيهٌ_واحد(): void
    {
        $this->fact('buyers');
        $this->fact('start_cost', ['kind' => 'assumed']);
        $this->paper();
        $run = fn () => $this->artisan('hub:strategy-watch')->assertExitCode(0);
        $run();
        $this->assertSame([], $this->alerts());
        $this->travelTo('2027-07-05 09:00');
        $run();
        $run();
        $this->assertSame(['ورقةُ دخول سوق «متاجر جدة» قامت على ما قدُم'], $this->alerts());
        $body = (string) DB::table('alert_instances')->where('dedup_key', 'like', 'market:paper:%')->value('body');
        $this->assertStringContainsString('جوابُ سؤال واحد', $body, 'المفترضُ لم يكن معروفاً ليقدُم');
        $n = DB::table('notifications_hub')->where('user_id', $this->rep->id)->where('text', 'like', '%قامت على ما قدُم%');
        $this->assertSame(1, $n->count());
        // خبرُه لمن يقرأ السوقَ اليوم وحدَه
        $row = (array) $n->orderBy('id')->first();
        $this->assertSame(['name' => 'market_entry', 'params' => ['id' => $this->market->id, 'company' => (string) $this->co->id]], NotificationLink::screenOf((string) $row['link']));
        $this->assertFalse(NotificationLink::withheld($this->rep, $row));
        $this->assertTrue(NotificationLink::withheld($this->far(), $row));
        // رآه من جديد: يُغلق الآن لا غداً
        $this->fact('buyers', ['seen_on' => '2027-07-05']);
        $this->assertSame([], $this->alerts());
    }

    public function test_لا_يُنبَّه_على_ورقةٍ_صارت_تاريخاً(): void
    {
        $this->fact('buyers');
        $this->paper();
        $this->travelTo('2027-07-05 09:00');
        $run = fn () => $this->artisan('hub:strategy-watch')->assertExitCode(0);
        $run();
        $this->assertCount(1, $this->alerts());
        EntryDesk::state($this->rep, $this->market, 'aside', 'أُجّل الملفّ');
        $this->assertSame([], $this->alerts(), 'تُرك السوق');
        EntryDesk::state($this->rep, $this->market->refresh(), 'open', null);
        $this->assertCount(1, $this->alerts());
        $this->feature(SectionAccess::MARKET, null, false);
        $run();
        $this->assertSame(['fine', []], [EntryWatch::check($this->market->id), $this->alerts()], 'أُطفئت القدرة');
        $this->feature(SectionAccess::MARKET);
        $this->fact('buyers', ['seen_on' => '2027-07-04']);
        $this->paper(['offer' => 'بعد المراجعة']);
        $this->decides('go');
        $this->travelTo('2028-08-05 09:00');
        $run();
        $this->assertSame([], $this->alerts(), 'دخلناه');
    }

    public function test_عددُ_الاستعلامات_لا_يزيد_بعدد_الأسواق(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            EntryBook::markets($this->rep, (string) $this->co->id);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $this->fact('buyers');
        $this->paper();
        $count();
        $one = $count();
        foreach (range(1, 6) as $i) EntryDesk::add($this->rep, (string) $this->co->id, ['name' => "سوق {$i}"]);
        $this->assertSame($one, $count());
        $this->assertCount(7, EntryBook::markets($this->rep, (string) $this->co->id)['rows']);
    }

    public function test_حالاتٌ_فارغة_صادقة(): void
    {
        $empty = $this->company('شركة جيم');
        $this->feature(SectionAccess::MARKET, $empty);
        $this->actingAs($this->reader([$empty->id], ['competitors' => ['v' => 1]]))->get(route('markets.index'))->assertOk()->assertSee('لا سوقَ تدرسه هذه الشركة بعد');
        $this->actingAs($this->reader([$empty->id], self::marketMatrix()))->get(route('markets.index'))->assertSee('ابدأ بسوقٍ تفكّر في دخوله');
        $this->actingAs($this->rep)->get(route('markets.show', '00000000-0000-4000-8000-000000000000'))->assertNotFound();
        $this->actingAs($this->rep)->get(route('markets.show', $this->market->id))->assertSee('لم تُكتب بعد')->assertSee('لا نعرف 14')->assertDontSee('سجّل القرار');
    }
}
