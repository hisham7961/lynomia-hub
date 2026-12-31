<?php

namespace Tests\Feature\Changes;

use App\Models\Mirror\OdooCompany;
use App\Models\OdooConnection;
use App\Models\User;
use App\Support\Ai\Ask\AskPipeline;
use App\Support\Ai\Ask\AskTools;
use App\Support\Ai\Ask\Tools\AskToolRegistry;
use App\Support\Insights\Changes\ChangeCatalogue;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Tests\Feature\AskHub\AskReadyCase;
use Tests\Feature\AskHub\ScriptedGenerator;
use Tests\Feature\Metrics\MirrorFixture;

/** المساعدُ على «ما تغيّر»: ما على الشاشة لهذا القارئ الآن، وجوابٌ قديمٌ لا يبقى بعد سحب حقّه */
class AskChangesTest extends AskReadyCase
{
    use MirrorFixture;

    private const TOOL = 'hub_company_changes';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-15 10:00:00');
        foreach ([$this->beta, $this->alpha] as $c) {
            $this->co = $c;
            CompanyFeatures::set($this->owner, MirrorScope::FEATURE, (string) $c->id, true, 'تجربة');
            CompanyFeatures::set($this->owner, ChangeCatalogue::FEATURE, (string) $c->id, true, 'تجربة');
            $conn = OdooConnection::create(['name' => 'حساب ' . $c->name_ar, 'url' => 'https://odoo.example.test', 'db' => 'x', 'username' => 'r@example.test']);
            $this->src = OdooCompany::create(['connection_id' => $conn->id, 'odoo_id' => 1, 'name' => 'مصدر', 'currency_code' => 'KWD', 'company_id' => $c->id]);
            $this->booksOn($c, $this->src, '2026-06-15 06:00:00');
            $this->synced($this->src, '2026-06-15 06:00:00');
            foreach ([[10, '1010', 'البنك', 'asset_cash'], [30, '3000', 'رأس المال', 'equity'], [40, '4000', 'مبيعات', 'income'], [50, '5000', 'تكلفة', 'expense_direct_cost']] as $a) $this->account(...$a);
            $this->entry('2026-03-01', [[10, '9000', '0'], [30, '0', '9000']]);
            foreach (['2026-04' => '400', '2026-05' => $c->is($this->alpha) ? '500' : '617'] as $m => $cost) {
                $this->entry("{$m}-10", [[10, '1000', '0'], [40, '0', '1000']]);
                $this->entry("{$m}-12", [[50, $cost, '0'], [10, '0', $cost]]);
            }
            $this->customer(7, $c->is($this->alpha) ? 'شركة الواحة' : 'عميلُ باء');
            $this->product(1, 'مولّد');
            $this->invoice('2025-12-10', '100', [[1, '100']]);
            $this->invoice('2026-04-05', '250', [[1, '250']]);
        }
    }

    private function offered(User $u): bool
    {
        return in_array(self::TOOL, array_map(fn ($t) => $t['function']['name'], AskTools::schema(AskTools::catalog($u), $u)), true);
    }

    public function test_the_answer_is_what_the_screen_says_for_this_reader(): void
    {
        $this->assertTrue($this->offered($this->asker));
        $r = AskTools::run(self::TOOL, [], $this->asker);
        $this->assertTrue($r['ok'], (string) $r['error']);
        $this->assertSame(['هامش الربح الإجماليّ', 'اعتماد على عميل واحد', 'اعتماد على صنف واحد'], array_column($r['rows'], 'about'));
        $this->assertStringNotContainsString('باء', json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertMaskedValueAbsent((string) json_encode($r, JSON_UNESCAPED_UNICODE), '617');   // والمعرّفاتُ العشوائية قد تحوي «617»
        $this->actingAs($this->asker)->get($r['rows'][0]['in_hub'])->assertOk()->assertSee('50.0%');

        // رقمٌ من الأداة يمرّ، ورقمٌ اختُلق يُردّ
        $say = fn (string $n) => ['kind' => 'answer', 'answer' => "نزل هامشُ الربح إلى {$n}% في مايو [#1].", 'sources' => [1]];
        $a = AskPipeline::ask('ما الذي تغيّر ولم ننتبه له؟', $this->asker, new ScriptedGenerator([['kind' => 'tool', 'tool' => self::TOOL, 'args' => []], $say('50'), $say('50')]));
        $this->assertTrue($a['ok']);
        $this->assertStringContainsString('50%', (string) $a['answer']);
        $a = AskPipeline::ask('ما الذي تغيّر ولم ننتبه له؟', $this->asker, new ScriptedGenerator([['kind' => 'tool', 'tool' => self::TOOL, 'args' => []], $say('37'), $say('37')]));
        $this->assertStringNotContainsString('37%', (string) ($a['answer'] ?? ''));

        $one = AskTools::run(self::TOOL, ['about' => 'margin'], $this->asker);
        $this->assertCount(1, $one['rows']);
        $this->assertFalse(AskTools::run(self::TOOL, ['about' => 'مختلق'], $this->asker)['ok']);
    }

    public function test_a_hidden_source_is_named_hidden_and_a_saved_answer_follows_the_right(): void
    {
        $sales = $this->scopedUser('sales@ask.local', [$this->alpha->id], ['fin', 'projects']);
        $r = AskTools::run(self::TOOL, [], $sales);
        $this->assertSame(['اعتماد على صنف واحد'], array_column($r['rows'], 'about'));
        $this->assertStringContainsString('محجوبٌ عن هذا القارئ: هامش الربح الإجماليّ', (string) $r['note']);
        $this->assertStringNotContainsString('الواحة', json_encode($r, JSON_UNESCAPED_UNICODE));
        $no = AskTools::run(self::TOOL, ['about' => 'margin'], $sales);
        $this->assertFalse($no['ok']);

        $reg = AskToolRegistry::current();
        $see = fn (User $u, array $x = []) => $reg->stillVisible($u, self::TOOL, [], $x + ['companies' => [(string) $this->alpha->id], 'about' => ['product_share'], 'plan' => []]);
        $this->assertSame([true, false, true], [$see($sales), $see($sales, ['about' => ['margin']]), $see($this->asker, ['about' => ['margin']])]);
        // سطرُ خطةٍ أو موازنةٍ قيل له من قبل يلزمه حقُّه الآن
        $this->assertSame([false, false, false], [$see($sales, ['plan' => ['plan']]), $see($sales, ['plan' => ['budget', 'books']]), $see($this->asker, ['plan' => ['?']])]);
        $this->assertFalse($see($this->scopedUser('beta@ask.local', [$this->beta->id])));
        CompanyFeatures::set($this->owner, ChangeCatalogue::FEATURE, (string) $this->alpha->id, false, 'إيقاف');
        $this->assertSame([false, false], [$this->offered($this->asker->fresh()), $see($sales)]);
    }
}
