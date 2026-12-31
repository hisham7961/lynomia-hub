<?php

namespace Tests\Feature\AiHub;

use App\Models\AiBudget;
use App\Models\AiBudgetPeriod;
use App\Models\AiModel;
use App\Models\AiUsageEvent;
use App\Support\Ai\Ask\AskFailures;
use App\Support\Ai\Gateway\AiBreaker;
use App\Support\Ai\Gateway\AiChat;
use App\Support\Ai\Governance\AiBills;
use App\Support\Ai\Governance\AiBudgets;
use App\Support\Ai\Governance\AiCost;
use App\Support\Ai\Governance\AiGovernance;
use App\Support\Ai\Governance\AiLedger;
use App\Support\Ai\GovernedCompletion;
use App\Support\Platform\Settings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\AskHub\LiteLlmFixtures;

/**
 * (C-006) معرّفُ النداء يُكتب قبل أن يغادر، وكلفتُه إن وصلت بعد التسوية تُعدّل الفرقَ وحدَه ومرّةً واحدة:
 * على كلِّ ميزانيّةٍ حُجز عليها، وفي فترةِ النداء، وعلى الصفِّ نفسِه.
 */
class AiLateBillTest extends AiGuardCase
{

    protected function setUp(): void
    {
        parent::setUp();
        // عشرون دقيقةً تُسافَر هنا: في آخر الشهر تعبر حدَّه، وللسقف الشهريِّ فترةٌ جديدة
        $this->travelTo(now()->startOfMonth()->addDays(14)->setTime(12, 0));
    }
    /** ثلاثُ ميزانيّاتٍ تحكم الطلبَ نفسَه @return list<AiBudget> */
    private function three(): array
    {
        $mk = fn (string $k, string $scope, ?string $id) => AiBudget::create(['key' => $k, 'label' => $k, 'scope_type' => $scope,
            'scope_id' => $id, 'period' => 'monthly', 'limit_micro' => 1_000_000, 'currency' => 'USD', 'enforce' => true, 'enabled' => true]);

        return [$mk('g', 'global', null), $mk('p', 'purpose', 'general'), $mk('u', 'user', (string) $this->owner->id)];
    }

    /** @return array{event: AiUsageEvent, holds: list<array>} */
    private function admitted(?int $est = 400_000): array
    {
        $gov = ['hub_allowed' => true] + AiGovernance::context($this->owner, 'general', 'ask');
        $a = AiGovernance::admit($gov, AiModel::query()->where('litellm_model_name', 'hub-first')->sole(), $est, 100);
        $this->assertTrue($a['ok'], (string) $a['why']);

        return $a;
    }

    /** مهلةٌ انقضت: سُوّيت بتقديرها */
    private function timedOut(?int $est = 400_000): AiUsageEvent
    {
        $a = $this->admitted($est);
        AiGovernance::settleFailed($a['event'], $a['holds'], AskFailures::TIMEOUT, 'transient', null, 10);

        return $a['event']->fresh();
    }

    /** @return list<array{0: int, 1: int, 2: int, 3: int, 4: int}> محجوزٌ · مُنفَقٌ · طلباتٌ · رموزٌ · بلا كلفةٍ مُقاسة */
    private function state(array $budgets): array
    {
        return array_map(function ($b) {
            $s = AiBudgets::status($b->fresh());

            return [$s['reserved_micro'], $s['spent_micro'], $s['requests'], $s['tokens'], $s['unknown_cost_events']];
        }, $budgets);
    }

    // ═══ الفرقُ وحدَه، ومرّةً واحدة ═══

    public function test_كلفةٌ_وصلت_بعد_التسوية_تُعدّل_الفرقَ_وحدَه_ومرّةً_واحدة(): void
    {
        $b = $this->three();
        $this->timedOut(100_000);   // نداءٌ آخر لا تصل كلفتُه: لا يمسّه شيء
        $e = $this->timedOut();
        $this->assertSame(array_fill(0, 3, [0, 500_000, 2, 0, 2]), $this->state($b));

        $this->assertTrue(AiGovernance::billed($e, 250_000, 120));
        $this->assertSame(array_fill(0, 3, [0, 350_000, 2, 120, 1]), $this->state($b), 'الفرقُ وحدَه، ورموزُه، ولم يعد بلا كلفةٍ مُقاسة');
        $row = $e->fresh();
        $this->assertSame([250_000, AiCost::REPORTED, 120, 'failed'], [$row->cost_micro, $row->cost_source, $row->total_tokens, $row->status]);
        $this->assertNotNull($row->billed_at);

        $this->assertFalse(AiGovernance::billed($e, 250_000, 120), 'الكلفةُ نفسُها ثانيةً');
        $this->assertFalse(AiGovernance::billed($row, 900_000), 'ولا رقمٌ آخر بعدها');
        $this->assertSame(array_fill(0, 3, [0, 350_000, 2, 120, 1]), $this->state($b));
        $this->assertSame(250_000, $e->fresh()->cost_micro);
    }

    public function test_كلفةٌ_أعلى_من_التقدير_تُقيَّد_كلُّها_ولو_جاوزت_السقف(): void
    {
        $b = $this->three();
        AiGovernance::billed($this->timedOut(), 1_300_000);

        $this->assertSame(array_fill(0, 3, [0, 1_300_000, 1, 0, 0]), $this->state($b), 'ما أُنفق أُنفق، والسقفُ يمنع ما بعده');
    }

    public function test_محسوبةٌ_من_رموزها_تُصحَّح_ولا_تُعدّ_رموزُها_مرّتين(): void
    {
        $b = $this->three();
        $this->timedOut(100_000);   // بلا كلفةٍ مُقاسة، ولا ينقص عددُه بغيره
        $a = $this->admitted();
        AiGovernance::settleOk($a['event'], $a['holds'], ['prompt' => 100, 'completion' => 100, 'tokens' => 200],
            (array) AiModel::query()->where('litellm_model_name', 'hub-first')->sole()->pricing, 10);
        $this->assertSame([0, 100_200, 2, 200, 1], $this->state($b)[0]);

        $this->assertTrue(AiGovernance::billed($a['event']->fresh(), 150, 230));
        $this->assertSame(array_fill(0, 3, [0, 100_150, 2, 200, 1]), $this->state($b));
        $this->assertSame(200, $a['event']->fresh()->total_tokens, 'ما عدّه الجوابُ نفسُه يبقى');
    }

    public function test_ما_أبلغته_البوّابةُ_مع_جوابه_لا_يُمسّ(): void
    {
        $b = $this->three();
        $a = $this->admitted();
        AiGovernance::settleOk($a['event'], $a['holds'], ['cost' => 0.1], [], 10);

        $this->assertFalse(AiGovernance::billed($a['event']->fresh(), 990_000));
        $this->assertSame(array_fill(0, 3, [0, 100_000, 1, 0, 0]), $this->state($b));
    }

    /** مسارٌ مات في وسط ندائه: أُفرج عن حجزه ولم يُحسب منه شيء، فتُحسب كلفتُه كلُّها وطلبُه */
    public function test_منتهٍ_حجزُه_تُحسب_كلفتُه_وطلبُه_وجوابٌ_يصل_بعدها_لا_يُحسب_ثانية(): void
    {
        $b = $this->three();
        $this->timedOut(100_000);
        $a = $this->admitted();
        $this->travel(20)->minutes();
        AiLedger::expireStale();
        $this->assertSame(array_fill(0, 3, [0, 100_000, 1, 0, 1]), $this->state($b));

        $this->assertTrue(AiGovernance::billed($a['event']->fresh(), 250_000, 90));
        $after = array_fill(0, 3, [0, 350_000, 2, 90, 1]);
        $this->assertSame($after, $this->state($b));

        AiGovernance::settleOk($a['event']->fresh(), $a['holds'], ['cost' => 0.25, 'tokens' => 90], [], 10);
        $this->assertSame($after, $this->state($b), 'جوابٌ وصل بعد كلفته');
        $this->assertSame(250_000, $a['event']->fresh()->cost_micro);
    }

    public function test_كلفةُ_نداءِ_الشهر_الماضي_تُعدّل_شهرَه_هو(): void
    {
        $this->travelTo(now()->startOfMonth()->addMonth()->endOfMonth()->setTime(20, 0));
        [$b] = $this->three();
        $e = $this->timedOut();
        $was = AiBudgets::periodKey('monthly');
        $this->travel(1)->days();
        $this->timedOut(100_000);

        AiGovernance::billed($e, 250_000);

        $spent = AiBudgetPeriod::query()->where('budget_id', $b->id)->pluck('spent_micro', 'period_key')->map(fn ($v) => (int) $v)->all();
        $this->assertSame(250_000, $spent[$was]);
        $this->assertSame(100_000, $spent[AiBudgets::periodKey('monthly')]);
    }

    public function test_رفضٌ_قبل_النموذج_لا_ينتظر_كلفةً_وحجبُ_المحتوى_ينتظرها(): void
    {
        foreach ([[401, 'X', false], [429, AskFailures::RATE_LIMITED, false], [400, AskFailures::CONTENT_FILTERED, true], [500, AskFailures::PROVIDER_FAILURE, true]] as [$status, $failure, $waits]) {
            $a = $this->admitted();
            AiGovernance::settleFailed($a['event'], $a['holds'], $failure, 'x', $status, 5);
            $this->assertSame($waits, AiGovernance::billed($a['event']->fresh(), 10), $status . ' ' . $failure);
        }
    }

    // ═══ من البوّابة إلى الميزانية ═══

    /** أوّلُ نداءٍ تنقضي مهلتُه، والبوّابةُ أتمّته. وما تكتبه في سجلِّها `$log` */
    private function gateway(\Closure $log): void
    {
        Http::swap(new Factory());
        Http::fake(function ($req) use ($log) {
            if (str_contains($req->url(), '/spend/logs/v2')) return $log($req);
            $this->sent[] = $req->header(AiChat::CALL_ID)[0] ?? null;
            if (count($this->sent) === 1) throw new ConnectionException('cURL error 28: Operation timed out after 60001 milliseconds with 0 bytes received');

            return Http::response(LiteLlmFixtures::answer('{"ok":true}', LiteLlmFixtures::usage()), 200, ['x-litellm-response-cost' => '0.002']);
        });
    }

    /** صفٌّ في سجلِّ البوّابة، ومعرّفُه `request_id` لا يتكرّر فيها ولو كان النداءُ واحداً */
    private function line(string $call, mixed $spend, array $more = []): array
    {
        return $more + ['request_id' => 'chatcmpl-' . Str::random(8), 'spend' => $spend, 'total_tokens' => 70, 'metadata' => ['litellm_call_id' => $call]];
    }

    private function lookups(): int
    {
        return Http::recorded(fn ($r) => str_contains($r->url(), '/spend/logs/v2'))->count();
    }

    public function test_من_مهلةٍ_انقضت_إلى_كلفتها_من_سجلِّ_البوّابة(): void
    {
        $b = $this->three();
        $asked = null;
        $this->gateway(function ($req) use (&$asked) {
            $asked = $req;

            return Http::response(['data' => [
                $this->line('00000000-aaaa-4aaa-8aaa-000000000000', 9.5),          // نداءُ غيرنا
                $this->line((string) $this->sent[0], 0.00002),                        // محاولةٌ قُطعت عند نشرة
                $this->line((string) $this->sent[0], 0.0001),                         // ثم أتمّتها أخرى: كلفتُه مجموعُهما
                $this->line((string) $this->sent[1], 7.0),                            // وما بُلّغ مع جوابه لا يُمسّ
            ], 'total' => 4, 'page' => 1, 'page_size' => 500, 'total_pages' => 1]);
        });

        $gc = GovernedCompletion::open($this->profile, GovernedCompletion::authorize($this->owner, $this->profile, 'ask')['gov'],
            ['feature' => 'ask', 'max_calls' => 4, 'max_output' => 200, 'in_tokens' => 50]);
        $this->assertTrue($this->say($gc)['ok']);

        $rows = AiUsageEvent::query()->orderBy('attempt')->get();
        $this->assertSame($rows->pluck('id')->all(), $this->sent, 'معرّفُ كلِّ محاولةٍ خرج معها');
        $this->assertSame($rows->pluck('id')->all(), $rows->pluck('call_id')->all());
        $this->assertSame([AiCost::ESTIMATED, AiCost::REPORTED], $rows->pluck('cost_source')->all());
        $est = (int) $rows[0]->cost_micro;
        $this->assertSame([$est + 2000, 2, 1], [$this->state($b)[0][1], $this->state($b)[0][2], $this->state($b)[0][4]]);

        $this->artisan('hub:ai-bills')->assertSuccessful();
        $this->assertSame(0, $this->lookups(), 'لا يُسأل عن نداءٍ لم يُكتب في السجلِّ بعد');

        $this->travel(5)->minutes();
        $this->artisan('hub:ai-bills')->expectsOutputToContain('نداءاتٌ تنتظر كلفتَها: 1، ووصلت كلفةُ 1')->assertSuccessful();
        $late = $rows[0]->fresh();
        $this->assertSame([120, AiCost::REPORTED, 140], [$late->cost_micro, $late->cost_source, $late->total_tokens]);
        $this->assertSame(2000, $rows[1]->fresh()->cost_micro);
        foreach ($this->state($b) as $s) $this->assertSame([0, 2120, 2, 0], [$s[0], $s[1], $s[2], $s[4]]);

        parse_str((string) parse_url($asked->url(), PHP_URL_QUERY), $q);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $q['start_date']);
        $this->assertTrue($q['start_date'] < $rows[0]->started_at->copy()->utc()->format('Y-m-d H:i:s') && $q['end_date'] > $q['start_date']);
        $this->assertSame('startTime', $q['sort_by']);

        $this->artisan('hub:ai-bills')->assertSuccessful();
        $this->assertSame(1, $this->lookups(), 'لا ينتظر شيء، فلا اتّصال');
    }

    public function test_صفرُ_البوّابة_ليس_فاتورة_والسجلُّ_يُقرأ_صفحةً_صفحة(): void
    {
        $free = $this->timedOut();
        $paid = $this->timedOut();
        $dead = $this->timedOut();
        $pages = [];
        Http::swap(new Factory());
        Http::fake(function ($req) use (&$pages, $free, $paid) {
            parse_str((string) parse_url($req->url(), PHP_URL_QUERY), $q);
            $pages[] = (int) $q['page'];
            $lines = [1 => [$this->line($free->id, 0), $this->line('x', '')],
                // وإصدارٌ يعيد `metadata` نصّاً، والمبلغَ نصّاً
                2 => [$this->line($paid->id, '0.05', ['metadata' => json_encode(['litellm_call_id' => $paid->id])])]];

            return Http::response(['data' => $lines[$q['page']], 'total_pages' => 2]);
        });
        $this->travel(5)->minutes();

        $this->artisan('hub:ai-bills')->assertSuccessful();

        $this->assertSame([1, 2], $pages, 'قراءةٌ واحدةٌ للمدّة لا نداءٌ لكلِّ صفّ');
        $this->assertSame([400_000, AiCost::ESTIMATED, null], [$free->fresh()->cost_micro, $free->fresh()->cost_source, $free->fresh()->billed_at]);
        $this->assertSame([50_000, AiCost::REPORTED], [$paid->fresh()->cost_micro, $paid->fresh()->cost_source]);
        $this->assertNull($dead->fresh()->billed_at, 'وما لم يظهر بعد يُسأل عنه في الجولة التالية');
    }

    /** نداءٌ صفوفُه في صفحتين، وانقطعت القراءةُ بينهما: لا تُكتب نصفُ كلفته ثم تبقى */
    public function test_قراءةٌ_انقطعت_لا_تكتب_نصفَ_كلفة(): void
    {
        $whole = $this->timedOut();
        $split = $this->timedOut();
        $first = $this->line($split->id, 0.03);   // وعاد في الثانية، فلا يُظنّ أنّ نداءَه اكتمل في الأولى
        $pages = [1 => [$this->line($whole->id, 0.05), $first], 2 => [$first], 3 => [$this->line($split->id, 0.02)]];
        $broken = true;
        Http::swap(new Factory());
        Http::fake(function ($req) use (&$broken, $pages) {
            parse_str((string) parse_url($req->url(), PHP_URL_QUERY), $q);

            return $broken && $q['page'] === '3' ? Http::response('', 500) : Http::response(['data' => $pages[$q['page']], 'total_pages' => 3]);
        });
        $this->travel(5)->minutes();

        $r = AiBills::collect();
        $this->assertSame([2, 1, true], [$r['waiting'], $r['billed'], $r['why'] !== null]);
        $this->assertSame([50_000, null], [$whole->fresh()->cost_micro, $split->fresh()->billed_at]);

        $broken = false;
        $this->assertSame(['why' => null, 'waiting' => 1, 'billed' => 1], AiBills::collect());
        $this->assertSame(50_000, $split->fresh()->cost_micro);
    }

    /** صفٌّ كُتب بين قراءة صفحتين يزيح ما بعده، فيعود آخرُ الأولى في أوّل الثانية */
    public function test_صفٌّ_عاد_في_الصفحة_التالية_لا_يُحسب_مرّتين(): void
    {
        $e = $this->timedOut();
        $row = $this->line($e->id, 0.05);
        $nameless = $this->line($e->id, 0.01, ['request_id' => null]);   // بلا معرّفٍ لا يُعرف أهو المعاد، فيُعدّ
        Http::swap(new Factory());
        Http::fake(function ($req) use ($row, $nameless) {
            parse_str((string) parse_url($req->url(), PHP_URL_QUERY), $q);

            return Http::response(['data' => $q['page'] === '1' ? [$row] : [$row, $nameless, $nameless], 'total_pages' => 2]);
        });
        $this->travel(5)->minutes();

        $this->assertSame(1, AiBills::collect()['billed']);
        $this->assertSame([70_000, 210], [$e->fresh()->cost_micro, $e->fresh()->total_tokens]);
    }

    /** البوّابةُ لا تعدّ بعد عشرة آلاف صفّ وتقول إن الصفحةَ العشرين آخرُها */
    public function test_سجلٌّ_بلغ_سقفَ_عدِّ_البوّابة_لا_يُقال_إنه_قُرئ_كلُّه(): void
    {
        $e = $this->timedOut();
        $others = array_fill(0, 499, $this->line('x', 1.0));
        $busy = true;
        Http::swap(new Factory());
        Http::fake(function ($req) use (&$busy, $others, $e) {
            parse_str((string) parse_url($req->url(), PHP_URL_QUERY), $q);
            if (! $busy) return Http::response(['data' => [$this->line($e->id, 0.03), $this->line($e->id, 0.02)], 'total_pages' => 1]);

            return Http::response(['data' => [...$others, $this->line($q['page'] === '20' ? $e->id : 'x', 0.03)], 'total_pages' => 20]);
        });
        $this->travel(5)->minutes();

        $r = AiBills::collect();
        $this->assertSame([0, true], [$r['billed'], str_contains((string) $r['why'], 'وفيه أكثر')]);
        $busy = false;
        $this->assertSame(1, AiBills::collect()['billed']);
        $this->assertSame(50_000, $e->fresh()->cost_micro);
    }

    public function test_لا_اتّصال_حيث_لا_ينفع(): void
    {
        $this->artisan('hub:ai-bills')->assertSuccessful();
        Http::assertNothingSent();

        $e = $this->timedOut();
        $this->travel(5)->minutes();
        Settings::put('ai.enabled', '0', 'test');
        $this->artisan('hub:ai-bills')->expectsOutputToContain('مطفأ')->assertSuccessful();
        Http::assertNothingSent();

        Settings::put('ai.enabled', '1', 'test');
        for ($i = 0; $i < AiBreaker::FAILURES; $i++) AiBreaker::heard(false);
        $this->artisan('hub:ai-bills')->expectsOutputToContain('متوقّفة')->assertSuccessful();
        Http::assertNothingSent();

        $this->travel(AiBreaker::COOLDOWN + 1)->seconds();
        $this->answers(fn () => Http::response(['error' => ['message' => 'Prisma Client is not initialized']], 401));
        $this->artisan('hub:ai-bills')->expectsOutputToContain('HTTP 401')->assertSuccessful();
        $this->assertCount(1, $this->sent, 'بوّابةٌ بلا سجلّ: قيل السببُ وبقي التقدير');
        $this->assertSame(400_000, $e->fresh()->cost_micro);

        $this->travel(3)->days();
        $this->artisan('hub:ai-bills')->assertSuccessful();
        $this->assertCount(1, $this->sent, 'وما مضى عليه يومان لا يُسأل عنه');
    }

    /** بوّابةٌ تردّ بمعرّفها هي: يُحفظ ما ردّت به. وفحصُ الاعتماد لا معرّفَ له فلا ينتظر */
    public function test_المعرّفُ_ما_تعرفه_البوّابة(): void
    {
        $this->answers(fn () => Http::response(LiteLlmFixtures::answer('{"ok":true}'), 200, [AiChat::CALL_ID => 'gw-77']));
        $this->say($this->trip('digest'));
        $this->assertSame('gw-77', AiUsageEvent::query()->sole()->call_id);

        GovernedCompletion::testCredential(AiModel::query()->where('litellm_model_name', 'hub-first')->sole(), ['model' => 'fake/x'], 'chat');
        $this->assertNull(AiUsageEvent::query()->where('feature', 'probe')->sole()->call_id);
    }

    public function test_مجدولةٌ_كلَّ_ساعة(): void
    {
        $ev = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->first(fn ($e) => str_contains((string) $e->command, 'hub:ai-bills'));
        $this->assertNotNull($ev);
        $this->assertSame('20 * * * *', $ev->expression);
    }

    // ═══ الشاشة ═══

    public function test_صفحةُ_الاستهلاك_تقول_كم_عُدّل_وكم_ينتظر_ولا_تعدّ_لغير_شركتك(): void
    {
        $this->actingAs($this->owner)->get(route('ai.usage'))->assertOk()->assertDontSee('data-late-bills', false);

        AiGovernance::billed($this->timedOut(), 250_000);
        $this->timedOut();
        $this->timedOut();
        $html = (string) $this->actingAs($this->owner)->get(route('ai.usage'))->assertOk()->getContent();
        $this->assertStringContainsString('عُدّل: <b>نداء واحد</b>', $html);
        $this->assertStringContainsString('وينتظر: <b>نداءان</b>', $html);

        $company = \App\Models\Company::create(['name_ar' => 'شركةٌ أخرى']);
        $role = \App\Models\Role::create(['name' => 'قارئ الاستهلاك', 'scope' => 'all', 'flags' => ['aiView' => 1, 'monitor' => 1]]);
        $other = \App\Models\User::create(['name' => 'قارئ', 'email' => 'late-bills@test.local', 'password' => 'Xy7!plokMnb', 'role_id' => $role->id,
            'status' => 'نشط', 'password_changed_at' => now(), 'companies' => [$company->id]]);
        $this->actingAs($other)->get(route('ai.usage'))->assertOk()->assertDontSee('data-late-bills', false);

        $this->timedOut()->forceFill(['company_id' => $company->id])->save();
        $html = (string) $this->actingAs($other)->get(route('ai.usage'))->assertOk()->getContent();
        $this->assertStringContainsString('وينتظر: <b>نداء واحد</b>', $html, 'ما يخصّ شركتَه وحدَه');
        $this->assertStringNotContainsString('عُدّل:', $html);
    }
}
