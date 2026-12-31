<?php

namespace Tests\Feature\Commerce;

use App\Models\Setting;
use App\Support\Ai\Ask\AskMemory;
use App\Support\Ai\Ask\AskPipeline;
use App\Support\Ai\Ask\AskTools;
use App\Support\Ai\Ask\Tools\AskToolRegistry;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\AskHub\AskReadyCase;
use Tests\Feature\AskHub\ScriptedGenerator;
use Tests\Feature\Metrics\MirrorFixture;

/** «ماذا سينفد؟» و«من توقّف عن الشراء؟»: رقمُ المساعد رقمُ الشاشة، والمختلَقُ لا يُنشر، والحقُّ يُفحص ثانيةً */
class CommerceAskTest extends AskReadyCase
{
    use MirrorFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-31 08:25', config('app.timezone')));
        $this->co = $this->alpha;
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, (string) $this->co->id, true, 'تجربة');
        $this->src = $this->source($this->co, 'KWD');
        $this->synced($this->src);
        $this->supplied();
        Setting::updateOrCreate(['key' => 'commerce.lead_days'], ['value' => '10']);
        Cache::forget('settings:all');
        $this->item(11, 'كريم الشمس');
        $this->customer(7, 'صيدليةُ الواحة');
        foreach (['2026-10-02', '2026-10-12', '2026-10-22', '2026-11-01'] as $d) $this->order($d, [[11, '5000', ['quantity' => '45']]]);
        $this->stock(11, '6');
    }

    private function ask(string $tool, string $q, string $answer): array
    {
        $said = ['kind' => 'answer', 'answer' => $answer, 'sources' => [1]];

        return AskPipeline::ask($q, $this->asker, new ScriptedGenerator([['kind' => 'tool', 'tool' => $tool, 'args' => []], $said, $said]));
    }

    public function test_الأداتان_تقرآن_حسابَ_الشاشة(): void
    {
        $r = AskTools::run('hub_stock_cover', [], $this->asker);
        $this->assertTrue($r['ok'], (string) $r['error']);
        $this->assertSame(['كريم الشمس', '6', '2', 3, '88'], [$r['rows'][0]['item'], $r['rows'][0]['available'], $r['rows'][0]['sold_per_day'], $r['rows'][0]['days_of_cover'], $r['rows'][0]['suggested_quantity']]);
        $this->assertSame(['0', '1', '0', '0', '180'], array_column($r['measured'], 'value'), 'ومع الصنف الواحد ما بيع منه');
        $this->assertSame(['180 في 90 يوماً', 'الأساس: معدّلُ البيع والمهلة، مهلةُ التوريد المخطَّطة 10 أيّام'], array_map(fn ($k) => $r['rows'][0][$k], ['sold', 'why']));
        $this->actingAs($this->asker)->get($r['measured'][4]['source'])->assertOk()->assertSee('كريم الشمس');
        $this->actingAs($this->asker)->get($r['measured'][0]['source'])->assertOk()->assertSee('اطلب نحو 88');
        $this->assertCount(1, AskTools::run('hub_stock_cover', ['item' => 'الشمس'], $this->asker)['rows']);
        $this->assertSame([], AskTools::run('hub_stock_cover', ['item' => 'لا وجودَ له'], $this->asker)['rows']);

        $c = AskTools::run('hub_customers_stopped', [], $this->asker);
        $this->assertSame(['صيدليةُ الواحة', 59, 10, '20000.000'], [$c['rows'][0]['customer'], $c['rows'][0]['silent_days'], $c['rows'][0]['usual_gap_days'], $c['rows'][0]['sales']]);
        $this->assertSame(['1', '1', '1'], array_column($c['measured'], 'value'));
    }

    public function test_رقمٌ_لم_يُقَس_لا_يُنشر(): void
    {
        $ok = $this->ask('hub_stock_cover', 'ماذا سينفد؟', 'كريم الشمس يكفي 3 أيام ويُقترح طلب 88 وحدة [#1].');
        $this->assertTrue($ok['ok'], (string) $ok['message']);
        $this->assertStringContainsString('88', (string) $ok['answer']);
        $bad = $this->ask('hub_stock_cover', 'ماذا سينفد؟', 'كريم الشمس يكفي 41 يوماً ويُقترح طلب 737 وحدة [#1].');
        $this->assertStringNotContainsString('737', (string) $bad['answer']);
    }

    public function test_الجوابُ_المحفوظُ_يُعاد_فحصُه(): void
    {
        $r = $this->ask('hub_customers_stopped', 'من توقّف عن الشراء؟', 'توقّفت صيدليةُ الواحة منذ 59 يوماً [#1].');
        $this->assertTrue($r['ok'], (string) $r['message']);
        $t = AskMemory::record($this->asker, null, 'من توقّف عن الشراء؟', $r);
        $turn = AskMemory::turns($this->asker, $t)[0];
        $this->assertSame('customers', $turn['figures'][0]['screen']['name']);
        $role = $this->asker->role;
        $role->forceFill(['matrix' => ['clients' => ['v' => 0]] + $role->matrix])->save();
        $after = AskMemory::turns($this->asker->fresh(), $t)[0];
        $this->assertSame([], $after['figures']);
        $this->assertStringNotContainsString('الواحة', json_encode($after, JSON_UNESCAPED_UNICODE));
    }

    public function test_العزل_شركةٌ_أخرى_ودورٌ_بلا_الوحدة_وحسابان_وقدرةٌ_مطفأة(): void
    {
        $tools = fn ($u) => array_values(array_intersect(['hub_stock_cover', 'hub_customers_stopped'], array_keys(AskToolRegistry::current()->offered($u, AskTools::catalog($u)))));
        $this->assertSame(['hub_stock_cover', 'hub_customers_stopped'], $tools($this->asker));

        $s2 = $this->source($this->beta, 'KWD');
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, (string) $this->beta->id, true, 'تجربة');
        $this->synced($s2);
        $this->supplied($s2);
        $this->item(11, 'صنفُ باء', true, $s2);
        $this->stock(11, '3', '0', 8, $s2);
        $b = $this->scopedUser('b@ask.local', [$this->beta->id]);
        foreach (['hub_stock_cover', 'hub_customers_stopped'] as $t) {
            $r = AskTools::run($t, ['company' => (string) $this->alpha->name_ar], $b);
            $this->assertStringNotContainsString('ألِف', json_encode($r['rows'], JSON_UNESCAPED_UNICODE));
            $this->assertSame([], $r['measured']);
            $this->assertFalse(AskToolRegistry::current()->stillVisible($b, $t, [], ['companies' => [(string) $this->alpha->id]]));
        }
        $this->assertSame(['صنفُ باء'], array_column(AskTools::run('hub_stock_cover', ['state' => 'all'], $b)['rows'], 'item'));

        $this->assertSame([], $tools($this->scopedUser('f@ask.local', [$this->alpha->id], ['fin'])));
        $this->assertSame([], $tools($this->scopedUser('s@ask.local', [$this->alpha->id], ['stock', 'clients'])));
        CompanyFeatures::set($this->owner, 'sources.odoo_supply', (string) $this->alpha->id, false, 'إيقاف');
        $this->assertSame(['hub_customers_stopped'], $tools($this->asker->fresh()));
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, (string) $this->alpha->id, false, 'إيقاف');
        $this->assertSame([], $tools($this->asker->fresh()));
    }
}
