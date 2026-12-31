<?php

namespace Tests\Feature\Books;

use App\Models\Mirror\OdooCompany;
use App\Models\OdooConnection;
use App\Models\User;
use App\Support\Ai\Ask\AskPipeline;
use App\Support\Ai\Ask\AskTools;
use App\Support\Ai\Ask\Tools\AskToolRegistry;
use App\Support\Insights\Books\Audit\BooksAudit;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Tests\Feature\AskHub\AskReadyCase;
use Tests\Feature\AskHub\ScriptedGenerator;
use Tests\Feature\Metrics\MirrorFixture;

/** المساعدُ على ملاحظات التدقيق: ما على الشاشة وحدَه، ولمن يفتحها */
class AskBooksAuditTest extends AskReadyCase
{
    use MirrorFixture;

    private const TOOL = 'hub_books_findings';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-15 10:00:00');
        $this->co = $this->alpha;
        foreach ([$this->beta, $this->alpha] as $c) {
            CompanyFeatures::set($this->owner, MirrorScope::FEATURE, (string) $c->id, true, 'تجربة');
            CompanyFeatures::set($this->owner, BooksAudit::FEATURE, (string) $c->id, true, 'تجربة');
            $conn = OdooConnection::create(['name' => 'حساب ' . $c->name_ar, 'url' => 'https://odoo.example.test', 'db' => 'x', 'username' => 'r@example.test']);
            $this->src = OdooCompany::create(['connection_id' => $conn->id, 'odoo_id' => 1, 'name' => 'مصدر', 'currency_code' => 'KWD', 'company_id' => $c->id]);
            $this->booksOn($c, $this->src, '2026-06-15 06:00:00');
            foreach ([[10, '1010', 'البنك', 'asset_cash'], [30, '3000', 'رأس المال', 'equity'], [60, '6000', 'إيجار', 'expense']] as $a) $this->account(...$a);
            $x = $c->is($this->alpha) ? '1' : '9';
            $this->entry('2026-05-02', [[60, "{$x}77", '0'], [30, '0', "{$x}00"]], ['move_name' => "TILT-{$x}"]);
            $this->entry('2026-05-03', [[60, "{$x}500", '0'], [10, '0', "{$x}500"]]);
            BooksAudit::run((string) $c->id);
        }
    }

    private function offered(User $u): bool
    {
        return in_array(self::TOOL, array_map(fn ($t) => $t['function']['name'], AskTools::schema(AskTools::catalog($u), $u)), true);
    }

    public function test_the_answer_is_what_waits_on_the_screen(): void
    {
        $r = AskTools::run(self::TOOL, ['check' => 'entries_balance'], $this->asker);
        $this->assertTrue($r['ok'], (string) $r['error']);
        $this->assertSame([['TILT-1', '77', 'KWD']], array_map(fn (array $x) => [$x['record'], $x['amount'], $x['currency']], $r['rows']));
        $this->assertStringNotContainsString('TILT-9', json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->actingAs($this->asker)->get($r['rows'][0]['in_hub'])->assertOk()->assertSee('TILT-1');

        $said = ['kind' => 'answer', 'answer' => 'قيدٌ واحدٌ مدينُه غيرُ دائنه بفرق 77 د.ك [#1].', 'sources' => [1]];
        $a = AskPipeline::ask('ما الذي لا يستقيم في الدفاتر؟', $this->asker, new ScriptedGenerator([['kind' => 'tool', 'tool' => self::TOOL, 'args' => []], $said, $said]));
        $this->assertTrue($a['ok']);
        $this->assertStringContainsString('77', (string) $a['answer']);
    }

    public function test_cash_findings_and_saved_answers_follow_the_right(): void
    {
        $this->assertTrue($this->offered($this->asker));
        $cashier = $this->scopedUser('cash@ask.local', [$this->alpha->id]);
        $cashier->role->forceFill(['matrix' => ['banks' => ['v' => 1, 'fieldsec' => 1]] + $cashier->role->matrix])->save();
        $all = AskTools::run(self::TOOL, [], $cashier->fresh());
        $this->assertContains('نقد دفتريّ سالب', array_column($all['rows'], 'check'));
        $r = AskTools::run(self::TOOL, [], $blind = $this->asker);   // يرى الدفاترَ لا رصيدَ البنوك
        $this->assertNotContains('نقد دفتريّ سالب', array_column($r['rows'], 'check'));
        $this->assertStringNotContainsString('1500', json_encode($r['rows'] + $r['measured'], JSON_UNESCAPED_UNICODE));
        $this->assertFalse(AskTools::run(self::TOOL, ['check' => 'cash_negative'], $blind)['ok']);

        $reg = AskToolRegistry::current();
        $seen = ['companies' => [(string) $this->alpha->id], 'names' => true, 'cash' => true];
        $this->assertSame([true, false], [$reg->stillVisible($cashier->fresh(), self::TOOL, [], $seen), $reg->stillVisible($blind, self::TOOL, [], $seen)]);
        $this->assertFalse($this->offered($this->scopedUser('sales@ask.local', [$this->alpha->id], ['fin', 'projects'])));
        CompanyFeatures::set($this->owner, BooksAudit::FEATURE, (string) $this->alpha->id, false, 'إيقاف');
        $this->assertFalse($this->offered($this->asker->fresh()));
        $this->assertFalse($reg->stillVisible($cashier->fresh(), self::TOOL, [], $seen));
    }
}
