<?php

namespace Tests\Feature\AiHub;

use App\Models\AiBudget;
use App\Models\AiModel;
use App\Models\AiProvider;
use App\Models\AiUsageEvent;
use App\Support\Ai\Governance\AiBudgets;
use App\Support\Ai\Governance\AiCost;
use App\Support\Ai\Governance\AiGovernance;
use App\Support\Ai\Governance\AiLedger;
use Tests\TestCase;

/**
 * **التسويةُ والحجوزات** (عيوبُ الجرد D-04 وD-05 وD-08).
 *
 * الحجزُ يُحفظ لكلِّ ميزانيّةٍ حاكمة، والمجهولُ يُنزل تقديرَه موسوماً `estimated`،
 * والحدثُ الواحدُ لا يُحاسَب مرّتين — ولو تأخّر ردُّه حتى أُفرج عن حجزِه.
 */
class AiSettlementTest extends TestCase
{
    private AiModel $model;

    protected function setUp(): void
    {
        parent::setUp();
        // عشرون دقيقةً تُسافَر هنا: في آخر الشهر تعبر حدَّه، وللسقف الشهريِّ فترةٌ جديدة
        $this->travelTo(now()->startOfMonth()->addDays(14)->setTime(12, 0));
        $this->seedCore();
        $provider = AiProvider::create(['catalog_key' => 'openai', 'label' => 'م', 'enabled' => true,
            'credential_name' => 'hub-settle', 'credential_state' => 'configured']);
        $this->model = AiModel::create(['provider_id' => $provider->id, 'litellm_model_name' => 'hub-general',
            'upstream_model' => 'fake/one', 'display_name' => 'hub-general', 'enabled' => true, 'health' => 'UNKNOWN',
            'pricing' => ['input_per_1k' => ['v' => 0.001, 'src' => 'litellm'], 'output_per_1k' => ['v' => 0.001, 'src' => 'litellm']]]);
    }

    /** ثلاثُ ميزانيّاتٍ تحكم الطلبَ نفسَه: عامّةٌ ومستخدمٌ وغرض @return list<AiBudget> */
    private function three(): array
    {
        $mk = fn (string $k, string $scope, ?string $id) => AiBudget::create(['key' => $k, 'label' => $k, 'scope_type' => $scope,
            'scope_id' => $id, 'period' => 'monthly', 'limit_micro' => 1_000_000, 'currency' => 'USD', 'enforce' => true, 'enabled' => true]);

        return [$mk('g', 'global', null), $mk('p', 'purpose', 'general'), $mk('u', 'user', (string) $this->owner->id)];
    }

    private function admit(?int $est = 400_000): array
    {
        $ctx = AiGovernance::context($this->owner, 'general', 'ask');
        $ctx['hub_allowed'] = true;
        $a = AiGovernance::admit($ctx, $this->model, $est, 100);
        $this->assertTrue($a['ok'], (string) $a['why']);

        return $a;
    }

    /** @return list<array{0:int,1:int,2:int}> محجوزٌ · مُنفَقٌ · طلبات */
    private function state(array $budgets): array
    {
        return array_map(function ($b) {
            $s = AiBudgets::status($b->fresh());

            return [$s['reserved_micro'], $s['spent_micro'], $s['requests']];
        }, $budgets);
    }

    public function test_عمليّةٌ_ماتت_وعليها_ثلاثُ_ميزانيّاتٍ_يُفرَج_عنها_كلِّها(): void
    {
        $b = $this->three();
        $e = $this->admit()['event'];
        $this->assertCount(3, (array) $e->fresh()->holds, 'الدفترُ يحفظ كلَّ الحجوزات');
        $this->travel(20)->minutes();

        $this->assertSame(1, AiLedger::expireStale());
        $this->assertSame([[0, 0, 0], [0, 0, 0], [0, 0, 0]], $this->state($b));
        $this->assertSame('expired', (string) $e->fresh()->status);
    }

    /** ردٌّ بلا كلفةٍ ولا رموز، وانقطاعٌ بعد الإرسال: التقديرُ يُقيَّد لا الصفر */
    public function test_الكلفةُ_المجهولةُ_تُسوّى_بالتقديرِ_موسوماً(): void
    {
        $b = $this->three();
        $a = $this->admit();
        AiGovernance::settleOk($a['event'], $a['holds'], [], (array) $this->model->pricing, 10);
        $x = $this->admit();
        AiGovernance::settleFailed($x['event'], $x['holds'], 'TIMEOUT', 'transient', null, 10);

        foreach ([$a, $x] as $r) {
            $row = $r['event']->fresh();
            $this->assertSame([400_000, AiCost::ESTIMATED], [(int) $row->cost_micro, $row->cost_source]);
        }
        $this->assertSame(array_fill(0, 3, [0, 800_000, 2]), $this->state($b));
        $this->assertSame(2, AiBudgets::status($b[0]->fresh())['unknown_cost_events'], 'ويبقى معدوداً «بلا كلفةٍ مُقاسة»');
    }

    /** رفضٌ قبل أن يراه نموذج (اعتمادٌ أو حدُّ معدّل) لا يُنزل كلفةَ توليدٍ لم يقع */
    public function test_رفضٌ_قبل_النموذجِ_لا_يُنزل_تقديراً(): void
    {
        $b = $this->three();
        foreach ([401, 402, 429] as $status) {
            $a = $this->admit();
            AiGovernance::settleFailed($a['event'], $a['holds'], 'X', 'auth', $status, 5);
            $this->assertSame([null, AiCost::UNKNOWN], [$a['event']->fresh()->cost_micro, $a['event']->fresh()->cost_source]);
        }
        $this->assertSame([0, 0, 3], $this->state($b)[0], 'والمحاولاتُ معدودةٌ في الحصّة');
        $this->assertSame(3, AiBudgets::status($b[0]->fresh())['unknown_cost_events']);
    }

    public function test_تسويةُ_الحدثِ_مرّتين_لا_تُنفق_مرّتين(): void
    {
        $b = $this->three();
        $a = $this->admit();
        $usage = ['cost' => 0.1];
        AiGovernance::settleOk($a['event'], $a['holds'], $usage, [], 10);
        AiGovernance::settleOk($a['event'], $a['holds'], $usage, [], 10);
        AiGovernance::settleFailed(AiUsageEvent::findOrFail($a['event']->id), $a['holds'], 'TIMEOUT', null, null, 10);
        AiGovernance::abandon(AiUsageEvent::findOrFail($a['event']->id), $a['holds']);

        $this->assertSame(array_fill(0, 3, [0, 100_000, 1]), $this->state($b));
        $this->assertSame(['ok', 100_000], [$a['event']->fresh()->status, (int) $a['event']->fresh()->cost_micro]);
    }

    /** ردٌّ وصل بعد أن أُفرج عن حجزِه: يُقيَّد إنفاقُه وطلبُه، ولا يأكل حجزَ طلبٍ آخر */
    public function test_تسويةٌ_متأخّرةٌ_بعد_الإفراجِ_تُقيَّد_ولا_تخصم_حجزَ_غيرِها(): void
    {
        $b = $this->three();
        $late = $this->admit(300_000);
        $this->travel(20)->minutes();
        AiLedger::expireStale();
        $this->admit(200_000);   // حجزٌ حيٌّ لطلبٍ آخر

        AiGovernance::settleOk($late['event'], $late['holds'], ['cost' => 0.25], [], 10);

        $this->assertSame(array_fill(0, 3, [200_000, 250_000, 2]), $this->state($b));
        $this->assertSame('ok', (string) $late['event']->fresh()->status);
    }

    /** الحجزُ العالقُ لا يخنق السقفَ حتى المِقصِّ اليوميّ: يُفرَج عنه لحظةَ يمنع طلباً */
    public function test_حجزٌ_عالقٌ_لا_يمنع_طلباً_جديداً(): void
    {
        $b = $this->three();
        $this->admit(900_000);
        $this->travel(20)->minutes();

        $this->admit(500_000);

        $this->assertSame(array_fill(0, 3, [500_000, 0, 1]), $this->state($b));
    }

    public function test_المِقصُّ_مجدولٌ_كلَّ_خمسِ_دقائق(): void
    {
        $this->admit();
        $this->travel(20)->minutes();
        $this->artisan('hub:ai-holds')->assertSuccessful();
        $this->assertSame('expired', (string) AiUsageEvent::query()->sole()->status);

        $ev = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->first(fn ($e) => str_contains((string) $e->command, 'hub:ai-holds'));
        $this->assertNotNull($ev);
        $this->assertSame('*/5 * * * *', $ev->expression);
    }
}
