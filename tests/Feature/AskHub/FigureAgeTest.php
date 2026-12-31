<?php

namespace Tests\Feature\AskHub;

use App\Contracts\AskGenerator;
use App\Models\AskThread;
use App\Models\User;
use App\Support\Ai\Ask\AskMemory;
use App\Support\Ai\Ask\AskPipeline;
use App\Support\Ai\Ask\AskTools;
use App\Support\Ai\Ask\FigureAge;
use App\Support\Ai\Ask\Tools\AskTool;
use App\Support\Ai\Ask\Tools\AskToolRegistry;
use App\Support\Ai\Ask\Tools\AskToolResult;
use App\Support\Ai\Ask\Tools\MeasuredValue;
use App\Support\Insights\Strategy\PlanDesk;
use App\Support\Mobile\MobileOpenApi;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\Feature\Strategy\StrategyFixture;

/** **العمرُ مع الرقم** (C-030): يُكتب بجانبه، وما تأخّر مصدرُه يُقال في الجواب ولو سكت عنه النموذج */
class FigureAgeTest extends AskReadyCase
{
    use InteractsWithMobileAuth;
    use StrategyFixture;

    /** اليومُ ٣١ ديسمبر ٢٠٢٦ الثانيةُ عشرةَ ظهراً بتوقيت المنشأة */
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-31 12:00:00');
        // زُرعوا بساعة الجهاز: كلمةٌ «تغيّرت» بعد الوقت المُثبَّت تُبطل كلَّ جلسةٍ فيه
        \Illuminate\Support\Facades\DB::table('users')->update(['password_changed_at' => now()->subDay()]);
    }

    private static function age(?string $asOf, ?string $to = null, ?string $asked = null): array
    {
        return array_values(FigureAge::of(['as_of' => $asOf, 'period' => $to === null ? null : ['from' => '2026-11-01', 'to' => $to]], $asked === null ? null : now()->parse($asked)));
    }

    public function test_كلُّ_عمرٍ_بكلامه(): void
    {
        $this->assertSame(['now', 'قراءةُ الآن من سجلّات Hub'], self::age('الآن'));
        $this->assertSame(['now', 'قراءةُ 2026-12-30 10:00 من سجلّات Hub'], self::age('الآن', null, '2026-12-30 10:00'));
        $this->assertSame(['known', 'البياناتُ حتى 2026-12-29'], self::age('2026-12-29'));
        $this->assertSame(['known', 'البياناتُ حتى 2026-12-31 06:01'], self::age('2026-12-31T06:01:00+03:00'));
        $this->assertSame(['late', 'البياناتُ متأخرة: حتى 2026-12-31 05:59'], self::age('2026-12-31T05:59:00+03:00'));
        $this->assertSame(['late', 'البياناتُ متأخرة: حتى 2026-12-31 01:00'], self::age('2026-12-30T22:00:00+00:00'), 'الوقتُ بتوقيت المنشأة');
        foreach (['', null, 'غيرُ معلوم'] as $x) $this->assertSame(['unknown', 'لا يُعرف حتى متى اكتملت البيانات'], self::age($x));
    }

    public function test_فترةٌ_انتهت_قبل_آخر_ما_وصل_ليست_متأخرة(): void
    {
        $through = '2026-12-28T10:00:00+03:00';
        $this->assertSame('known', self::age($through, '2026-11-30')[0], 'نوفمبر مكتمل');
        $this->assertSame('known', self::age($through, '2026-12-26')[0]);
        $this->assertSame('late', self::age($through, '2026-12-27')[0], 'قُصّت الفترةُ عند آخر يومٍ كامل');
        $this->assertSame('late', self::age($through, '2026-12-31')[0]);
        $this->assertSame('known', self::age('2026-12-27T22:00:00+00:00', '2026-12-26')[0], 'الحافّةُ يومُ المنشأة لا يومُ العالم');
        // وجوابٌ محفوظٌ يُحكم عليه بوقت سؤاله
        $this->assertSame('known', self::age($through, null, '2026-12-28 12:00')[0]);
    }

    private function tool(?string $asOf, ?array $period = null, string $value = '1234.500'): void
    {
        $this->app->instance(AskToolRegistry::class, new AskToolRegistry([new class($asOf, $period, $value) implements AskTool {
            public function __construct(private ?string $asOf, private ?array $period, private string $value) {}

            public function key(): string { return 'hub_test_age'; }

            public function modules(): array { return ['fin']; }

            public function schema(User $u, array $catalog): ?array { return ['description' => 'للاختبار', 'properties' => []]; }

            public function check(array $args): ?string { return null; }

            public function run(User $u, array $args): AskToolResult
            {
                return AskToolResult::ok([], [new MeasuredValue('المبيعات', $this->value, 'currency', 'KWD', 'https://hub.test/sales', 'أوامرُ البيع', $this->period, $this->asOf),
                    new MeasuredValue('أوامر', '3', 'count', null, 'https://hub.test/sales', 'عددُها', null, '2026-12-30')], [], null, false, []);
            }

            public function stillVisible(User $u, array $seen): bool { return true; }
        }]));
    }

    private function answer(string $said): array
    {
        $a = ['kind' => 'answer', 'answer' => $said, 'sources' => [1]];

        return AskPipeline::ask('كم بعنا؟', $this->asker, new ScriptedGenerator([['kind' => 'tool', 'tool' => 'hub_test_age', 'args' => []], $a, $a]));
    }

    public function test_رقمٌ_من_مصدرٍ_متأخرٍ_يحمل_ملاحظةَ_عمره_ولو_سكت_النموذج(): void
    {
        $this->tool('2026-12-29T10:30:00+03:00');
        $r = $this->answer('بعنا 1,234.500 د.ك [#1].');
        $this->assertTrue($r['ok'], (string) $r['message']);
        $this->assertFalse($r['partial']);
        $this->assertSame("بعنا 1,234.500 د.ك [#1].\n\n(مصدرُ بعضِ هذه الأرقام متأخر: آخرُ ما وصل منه 2026-12-29 10:30، قبل السؤال بيومين. وما حدث بعده ليس فيها.)", $r['answer']);

        $this->tool('2026-12-31T01:00:00+03:00');
        $this->assertStringContainsString('2026-12-31 01:00، قبل السؤال بـ11 ساعةً.', $this->answer('بعنا 1,234.500 د.ك [#1].')['answer']);

        $this->tool('غيرُ معلوم');
        $this->assertStringEndsWith("\n\n(لا يُعرف حتى متى اكتملت بياناتُ بعضِ هذه الأرقام.)", $this->answer('بعنا 1,234.500 د.ك [#1].')['answer']);
    }

    public function test_ولا_ملاحظةَ_على_رقمٍ_حديثٍ_أو_فترةٍ_مكتملة(): void
    {
        foreach ([['2026-12-31T09:00:00+03:00', null], ['2026-12-29T10:30:00+03:00', ['from' => '2026-11-01', 'to' => '2026-11-30']], [null, null], ['2026-12-30', null]] as [$asOf, $period]) {
            $this->tool($asOf, $period);
            $this->assertSame('بعنا 1,234.500 د.ك [#1].', $this->answer('بعنا 1,234.500 د.ك [#1].')['answer'], (string) $asOf);
        }
    }

    public function test_وتبقى_الملاحظةُ_مع_جوابٍ_حُذف_منه_رقم(): void
    {
        $this->tool('2026-12-29T10:30:00+03:00');
        $r = $this->answer("بعنا 1,234.500 د.ك [#1].\nوسنبيع 7,777 د.ك الشهر القادم.");
        $this->assertStringNotContainsString('7,777', $r['answer']);
        $this->assertStringContainsString(AskPipeline::REMOVED, $r['answer']);
        $this->assertStringContainsString('آخرُ ما وصل منه 2026-12-29 10:30', $r['answer']);
    }

    public function test_وما_كان_حديثاً_وقت_السؤال_لا_يصير_متأخراً_في_المحفوظ(): void
    {
        $this->tool('2026-12-31T09:00:00+03:00');
        $t = AskMemory::record($this->asker, null, 'كم بعنا؟', $this->answer('بعنا 1,234.500 د.ك [#1].'));
        $this->travelTo('2027-02-01 12:00:00');
        $item = AskMemory::turns($this->asker, $t)[0]['figures'][0]['items'][0];
        $this->assertSame(['known', 'البياناتُ حتى 2026-12-31 09:00'], [$item['age'], $item['as_of_text']]);
    }

    /** كلُّ أداةٍ تقرأ المرآةَ تمرّر وقتَ آخرِ ما وصل: يُعرف تأخّرُها، ولا يُدّعى على حديثها */
    public function test_أدواتُ_المرآة_كلُّها_تقول_عمرَها(): void
    {
        $this->co = $this->alpha;
        $all = array_fill_keys(['okrs', 'krs', 'projects', 'decisions', 'fin'], ['v' => 1, 'a' => 1, 'e' => 1]);
        $this->writer = $this->approver = $this->reader([$this->co->id], $all, ['flags' => ['approve' => 1]]);
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, (string) $this->co->id, true, 'تجربة');
        $this->on($this->co);
        $this->src = $this->source($this->co, 'KWD');
        $fresh = '2026-12-31 08:30:00';
        $this->all($fresh);
        foreach ([[12, '1200', 'العملاء', 'asset_receivable'], [40, '4000', 'مبيعات', 'income']] as $a) $this->account(...$a);
        $this->customer(7, 'صيدليةُ الواحة');
        $this->item(11, 'كريم الشمس');
        foreach (['2026-10-02', '2026-10-12', '2026-10-22', '2026-12-10'] as $d) $this->order($d, [[11, '5000', ['quantity' => '45']]]);
        $this->stock(11, '6');
        $this->entry('2025-11-02', [[12, '1', '0'], [40, '0', '1']]);
        $this->entry('2026-12-02', [[12, '500', '0', ['due_day' => '2026-12-12', 'partner_odoo_id' => 7]], [40, '0', '500']]);
        $this->goal = $this->objective('الوصول إلى مئة عميل');
        $p = $this->drafted();
        PlanDesk::save($this->writer, $p, 'measures', null, ['metric' => 'sales.confirmed', 'span' => 'plan', 'target' => '900000', 'currency' => 'KWD']);
        PlanDesk::save($this->writer, $p, 'measures', null, ['metric' => 'sales.confirmed', 'span' => 'month', 'target' => '90000', 'currency' => 'KWD']);

        $tools = ['hub_sales_change' => ['period' => 'this_month'], 'hub_books_profit' => ['period' => 'month'], 'hub_books_debts' => [], 'hub_customers_stopped' => [], 'hub_stock_cover' => [], 'hub_plan_standing' => []];
        $ages = function () use ($tools): array {
            $out = [];
            foreach ($tools as $t => $args) {
                $r = AskTools::run($t, $args, $this->asker);
                $this->assertTrue($r['ok'], $t . ': ' . $r['error']);
                $out[$t] = array_values(array_unique(array_map(fn (array $m) => FigureAge::of($m)['age'], $r['measured'])));
            }

            return $out;
        };
        foreach ($ages() as $t => $a) $this->assertSame([], array_diff($a, ['known']), $t);

        $this->all('2026-12-28 07:00:00');
        foreach ($ages() as $t => $a) {
            $this->assertContains('late', $a, $t);
            $this->assertNotContains('unknown', $a, $t);
        }
        // وشهرُ نوفمبر في الخطة مكتملٌ مهما تأخّر المصدر، ومجموعُها متأخر
        $m = array_column(AskTools::run('hub_plan_standing', [], $this->asker)['measured'], 'as_of');
        $this->assertContains('2026-11-30', $m);
        $this->assertContains('2026-12-27T23:59:59+03:00', $m);
    }

    private function all(string $throughUtc): void
    {
        $this->synced($this->src, $throughUtc);
        $this->booksOn(null, null, $throughUtc);
        $this->supplied(null, $throughUtc);
    }

    private function scripted(): void
    {
        $this->tool('2026-12-29T10:30:00+03:00');
        $this->app->bind(AskGenerator::class, fn () => new ScriptedGenerator([['kind' => 'tool', 'tool' => 'hub_test_age', 'args' => []], ['kind' => 'answer', 'answer' => 'بعنا 1,234.500 د.ك [#1].', 'sources' => [1]]]));
    }

    private const SHOWN = [['late', 'البياناتُ متأخرة: حتى 2026-12-29 10:30'], ['known', 'البياناتُ حتى 2026-12-30']];

    public function test_العمرُ_في_الجوال_وفي_عقده(): void
    {
        $this->scripted();
        $h = $this->bearer($this->mobileLogin($this->asker)['access_token']);
        $data = $this->postJson('/api/mobile/v1/ask', ['q' => 'كم بعنا؟'], $h)->assertOk()->json('data');
        $this->assertStringContainsString('(مصدرُ بعضِ هذه الأرقام متأخر', $data['answer']);
        $pairs = fn (array $items) => array_map(fn (array $i) => [$i['age'], $i['as_of_text']], $items);
        $this->assertSame(self::SHOWN, $pairs($data['figures'][0]['items']));
        $said = MobileOpenApi::spec()['components']['schemas']['AskFigureSet']['properties']['items']['items']['properties'];
        $this->assertSame([], array_diff(array_keys($data['figures'][0]['items'][0]), array_keys($said)), 'حقلٌ لا يصفه العقد');
        $this->assertSame(FigureAge::AGES, $said['age']['enum']);

        $turn = $this->getJson('/api/mobile/v1/ask/threads/' . $data['thread'], $h)->assertOk()->json('data.turns.0');
        $this->assertSame(self::SHOWN, $pairs($turn['figures'][0]['items']));
    }

    public function test_العمرُ_على_الشاشة_وفي_المحفوظ(): void
    {
        $this->scripted();
        $page = $this->actingAs($this->asker)->post(route('ask.run'), ['q' => 'كم بعنا؟'])->assertOk();
        $page->assertSeeText('البياناتُ متأخرة: حتى 2026-12-29 10:30')->assertSeeText('البياناتُ حتى 2026-12-30')->assertSeeText('(مصدرُ بعضِ هذه الأرقام متأخر');

        $t = AskThread::query()->where('user_id', $this->asker->id)->orderByDesc('id')->firstOrFail();
        $this->travelTo('2027-02-01 12:00:00');
        $turn = AskMemory::turns($this->asker, $t)[0];
        $this->assertStringContainsString('قبل السؤال بيومين', (string) $turn['answer']);
        $this->assertSame(self::SHOWN, array_map(fn ($i) => [$i['age'], $i['as_of_text']], $turn['figures'][0]['items']));
        $this->actingAs($this->asker)->get(route('ask.index', ['thread' => $t->id]))->assertOk()->assertSeeText('البياناتُ متأخرة: حتى 2026-12-29 10:30');
    }
}
