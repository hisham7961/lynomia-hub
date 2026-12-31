<?php

namespace Tests\Feature\Planning;

use App\Models\PlanningCashFloor;
use App\Models\PlanningTrial;
use App\Support\Ai\Ask\AskMemory;
use App\Support\Ai\Ask\AskPipeline;
use App\Support\Ai\Ask\AskTools;
use App\Support\Ai\Ask\Tools\AskToolRegistry;
use App\Support\Insights\Planning\Outlook;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\AskHub\AskReadyCase;
use Tests\Feature\AskHub\ScriptedGenerator;
use Tests\Feature\Metrics\MirrorFixture;

/** «كم نتوقع؟» و«هل يكفي النقد؟» و«ماذا لو؟»: أرقامُ الشاشة، وكلُّ متوقَّعٍ موسوم، والحقُّ يُفحص ثانيةً */
class OutlookAskTest extends AskReadyCase
{
    use MirrorFixture;
    use Story;

    private const TOOLS = ['hub_sales_forecast', 'hub_cash_ahead', 'hub_what_if'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-09-10 09:00', config('app.timezone')));
        $this->co = $this->alpha;
        foreach ([MirrorScope::FEATURE, Outlook::BUDGETS, Outlook::FORECAST] as $k) CompanyFeatures::set($this->owner, $k, (string) $this->co->id, true, 'تجربة');
        $this->src = $this->source($this->co, 'KWD');
        $this->synced($this->src, '2026-09-09 20:59:59', '2023-01-01');
        DB::table('odoo_sales_orders')->where('name', 'أوّلُ مستند')->update(['lines_subtotal' => '0']);
        $this->story('5000', $this->src, $this->co);
        $this->asker = $this->grant([]);
    }

    /** @param array<string, array<string, int>> $over */
    private function grant(array $over, ?string $company = null): \App\Models\User
    {
        $u = $this->scopedUser(uniqid() . '@ask.local', [$company ?? $this->alpha->id]);
        $u->role->forceFill(['matrix' => $over + self::booksMatrix(true, true) + $u->role->matrix])->save();

        return $u->fresh();
    }

    /** @param array<string, mixed> $r @return array<string, string> */
    private static function byLabel(array $r): array
    {
        return array_column($r['measured'], 'value', 'label');
    }

    public function test_the_tools_say_the_screen_s_numbers_and_mark_every_expected_one(): void
    {
        $o = Outlook::read($this->asker, $this->co->id, ['delay' => '30']);
        $f = AskTools::run('hub_sales_forecast', [], $this->asker);
        $this->assertTrue($f['ok'], (string) $f['error']);
        $v = self::byLabel($f);
        $this->assertSame(['1000.000', '12000.000'], [$v['متوقَّع: المبيعات المؤكدة في الشهر الجاري كاملاً'], $v['متوقَّع: المبيعات المؤكدة في نهاية السنة']]);
        $this->assertStringContainsString('أخطأت', $f['measured'][1]['definition']);

        $c = AskTools::run('hub_cash_ahead', [], $this->asker);
        $this->assertTrue($c['ok'], (string) $c['error']);
        $v = self::byLabel($c);
        $this->assertSame([$o['cash']['opening'], $o['cash']['expected']['lowest']['amount'], $o['cash']['expected']['end']], [$v['نقدُ الدفاتر'], $v['متوقَّع: أدنى نقطةٍ للنقد'], $v['متوقَّع: النقدُ بعد 13 أسبوعاً']]);
        $this->assertCount(13, $c['rows']);

        $w = AskTools::run('hub_what_if', ['delay' => '30'], $this->asker);
        $this->assertTrue($w['ok'], (string) $w['error']);
        $v = self::byLabel($w);
        $this->assertSame($o['cash_trial']['expected']['end'], $v['متوقَّع بعد التجربة: النقدُ بعد 13 أسبوعاً']);
        $this->assertSame($o['cash']['expected']['end'], $v['متوقَّع بلا تجربة: النقدُ بعد 13 أسبوعاً']);
        foreach ([[], ['delay' => '-1'], ['sales' => 'كثير']] as $bad) $this->assertFalse(AskTools::run('hub_what_if', $bad, $this->asker)['ok']);
        $this->assertSame(0, PlanningTrial::count());
        $this->assertSame('30', \App\Support\Collaboration\NotificationLink::screenOf($w['measured'][0]['source'])['params']['delay'], 'والهاتفُ يفتح التجربةَ نفسَها');
        foreach ([$f, $c, $w] as $r) $this->actingAs($this->asker)->get($r['measured'][0]['source'])->assertOk();
    }

    public function test_an_invented_number_is_not_published(): void
    {
        $ask = function (string $answer) {
            $said = ['kind' => 'answer', 'answer' => $answer, 'sources' => [1]];

            return AskPipeline::ask('كم نتوقع هذا الشهر؟', $this->asker, new ScriptedGenerator([['kind' => 'tool', 'tool' => 'hub_sales_forecast', 'args' => []], $said, $said]));
        };
        $ok = $ask('نتوقع 1,000.000 د.ك هذا الشهر [#1].');
        $this->assertTrue($ok['ok'], (string) $ok['message']);
        $this->assertStringContainsString('1,000', (string) $ok['answer']);
        $this->assertStringNotContainsString(AskPipeline::EXPECTED, (string) $ok['answer'], 'قال «نتوقع»، فلا يُكرَّر');
        $flat = $ask('مبيعاتُ هذا الشهر 1,000.000 د.ك [#1].');
        $this->assertStringContainsString(AskPipeline::EXPECTED . '1,000.000.', (string) $flat['answer']);
        $this->assertStringNotContainsString('8,765', (string) $ask('نتوقع 8,765.000 د.ك هذا الشهر [#1].')['answer']);
    }

    public function test_a_saved_answer_closes_when_a_right_behind_it_is_taken(): void
    {
        $said = ['kind' => 'answer', 'answer' => 'الخطُّ لا ينزل عن الصفر [#1].', 'sources' => [1]];
        $r = AskPipeline::ask('هل يكفي النقد؟', $this->asker, new ScriptedGenerator([['kind' => 'tool', 'tool' => 'hub_cash_ahead', 'args' => []], $said, $said]));
        $this->assertTrue($r['ok'], (string) $r['message']);
        $t = AskMemory::record($this->asker, null, 'هل يكفي النقد؟', $r);
        $this->assertNotSame([], AskMemory::turns($this->asker, $t)[0]['figures']);
        // حقُّ الرواتب وحدَه: بعضُ الخطّ منها
        $role = $this->asker->role;
        $role->forceFill(['matrix' => ['payroll' => ['v' => 0]] + $role->matrix])->save();
        $this->assertSame([], AskMemory::turns($this->asker->fresh(), $t)[0]['figures']);
    }

    public function test_the_tools_are_offered_only_to_whoever_sees_what_they_read(): void
    {
        $offered = fn ($u) => array_values(array_intersect(self::TOOLS, array_keys(AskToolRegistry::current()->offered($u, AskTools::catalog($u)))));
        $this->assertSame(self::TOOLS, $offered($this->asker));
        PlanningCashFloor::create(['company_id' => $this->co->id, 'amount' => '654321', 'currency' => 'KWD', 'set_by' => $this->owner->id]);
        // رصيدُ البنوك محجوبٌ عن الأوّل، والثاني يراه ولا يرى الرواتب
        foreach ([['banks' => ['v' => 1]], ['payroll' => ['v' => 0]]] as $i => $over) {
            $u = $this->grant($over);
            $this->assertSame(['hub_sales_forecast', 'hub_what_if'], $offered($u), "حالة {$i}");
            $all = json_encode([AskTools::run('hub_cash_ahead', [], $u), AskTools::run('hub_what_if', ['delay' => '30', 'sales' => '5'], $u)], JSON_UNESCAPED_UNICODE);
            $this->assertStringNotContainsString('654321', $all);
            $this->assertStringNotContainsString('النقدُ بعد 13', $all);
        }
        $b = $this->grant([], $this->beta->id);
        $this->assertSame([], $offered($b));
        foreach (self::TOOLS as $t) $this->assertFalse(AskToolRegistry::current()->stillVisible($b, $t, [], ['companies' => [(string) $this->alpha->id], 'needs' => ['sales']]));
        $this->assertFalse(AskToolRegistry::current()->stillVisible($this->asker, 'hub_cash_ahead', [], ['companies' => [(string) $this->alpha->id]]), 'بلا بيانِ ما كُتب لا يُفتح');
        CompanyFeatures::set($this->owner, Outlook::FORECAST, (string) $this->alpha->id, false, 'إيقاف');
        $this->assertSame([], $offered($this->asker->fresh()));
    }
}
