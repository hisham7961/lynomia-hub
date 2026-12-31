<?php

namespace Tests\Feature\Sources;

use App\Models\Mirror\OdooCheck;
use App\Models\Mirror\OdooCompany;
use App\Models\OdooConnection;
use App\Models\User;
use App\Support\Ai\Ask\AskPipeline;
use App\Support\Ai\Ask\AskTools;
use App\Support\Ai\Ask\Tools\AskToolRegistry;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Tests\Feature\AskHub\AskReadyCase;
use Tests\Feature\AskHub\ScriptedGenerator;

/** «هل يطابق أودو؟» من المساعد: أرقامُ المطابقة المحفوظة، ولمن يقرأ ذلك الرقم وحدَه */
class AskSourceCheckTest extends AskReadyCase
{
    private const TOOL = 'hub_source_check';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-15 10:00:00');
        foreach ([$this->alpha, $this->beta] as $c) {
            CompanyFeatures::set($this->owner, MirrorScope::FEATURE, (string) $c->id, true, 'تجربة');
            $conn = OdooConnection::create(['name' => 'حساب ' . $c->name_ar, 'url' => 'https://odoo.example.test', 'db' => 'x', 'username' => 'r@example.test']);
            $src = OdooCompany::create(['connection_id' => $conn->id, 'odoo_id' => 1, 'name' => 'مصدر', 'currency_code' => 'KWD', 'company_id' => $c->id]);
            $put = fn (string $measure, string $from, string $status, array $totals, array $x = []) => OdooCheck::create($x + ['connection_id' => $conn->id, 'odoo_company_id' => $src->id, 'measure' => $measure, 'from_day' => $from, 'to_day' => '2026-05-31',
                'status' => $status, 'totals' => $totals, 'source_count' => 3, 'mirror_count' => 2, 'checked_at' => '2026-06-15 04:00:00']);
            $t = fn (string $key, string $source, string $mirror) => ['key' => $key, 'source' => $source, 'mirror' => $mirror];
            $put('invoices', '2026-05-01', 'differs', [$t('KWD|out_invoice|amount_untaxed', '1500', '1200'), $t('KWD|out_refund|amount_untaxed', '100', '100'), $t('KWD|out_invoice|amount_tax', '0', '0')], ['missing' => 1]);
            $put('invoices', '2026-04-01', 'agrees', [$t('KWD|out_invoice|amount_untaxed', '900', '900')]);
            $put('ledger', '2026-05-01', 'agrees', [$t('KWD|debit', '5', '5'), $t('KWD|credit', '5', '5')]);
        }
    }

    private function offered(User $u): bool
    {
        return in_array(self::TOOL, array_map(fn ($t) => $t['function']['name'], AskTools::schema(AskTools::catalog($u), $u)), true);
    }

    public function test_the_answer_is_the_saved_comparison(): void
    {
        $r = AskTools::run(self::TOOL, [], $this->asker);
        $this->assertTrue($r['ok'], (string) $r['error']);
        $this->assertSame(['2026-05', '1,400.000', '1,100.000', '-300.000', 'مختلف'], [$r['rows'][0]['month'], $r['rows'][0]['in_odoo'], $r['rows'][0]['ours'], str_replace('−', '-', $r['rows'][0]['difference']), $r['rows'][0]['state']]);
        $this->assertSame(['2', '1', '1400.000', '1100.000', '-300.000'], array_column($r['measured'], 'value'));
        $this->actingAs($this->asker)->get($r['measured'][0]['source'])->assertOk()->assertSee('مختلف');

        $said = ['kind' => 'answer', 'answer' => 'لا يطابق في شهرٍ واحد: ينقص 300 د.ك [#1].', 'sources' => [1]];
        $a = AskPipeline::ask('هل يطابق المفوتر أودو؟', $this->asker, new ScriptedGenerator([['kind' => 'tool', 'tool' => self::TOOL, 'args' => []], $said, $said]));
        $this->assertTrue($a['ok']);
        $this->assertStringContainsString('300', (string) $a['answer']);
    }

    public function test_only_who_reads_the_figure_gets_it_and_a_saved_answer_closes_with_the_right(): void
    {
        $this->assertTrue($this->offered($this->asker));
        $sales = $this->scopedUser('sales@ask.local', [$this->alpha->id], ['fin']);
        $this->assertTrue(AskTools::run(self::TOOL, ['figure' => 'debit'], $sales)['ok'] === false, 'قرأ الدفترَ من لا يرى القيود');
        CompanyFeatures::set($this->owner, 'sources.odoo_books', (string) $this->alpha->id, true, 'تجربة');
        $this->assertFalse(AskTools::run(self::TOOL, ['figure' => 'debit'], $sales)['ok']);
        $this->assertTrue(AskTools::run(self::TOOL, ['figure' => 'debit'], $this->asker)['ok']);
        // شركةٌ ليست له: لا رقمَ، ولا اسمُها
        $foreign = AskTools::run(self::TOOL, ['company' => $this->beta->name_ar], $this->asker);
        $this->assertSame([[], [$this->alpha->name_ar]], [$foreign['measured'], array_column($foreign['rows'], 'company')]);

        $reg = AskToolRegistry::current();
        $seen = ['companies' => [(string) $this->alpha->id], 'figure' => 'debit'];
        $this->assertSame([true, false], [$reg->stillVisible($this->asker, self::TOOL, [], $seen), $reg->stillVisible($sales, self::TOOL, [], $seen)]);
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, (string) $this->alpha->id, false, 'إيقاف');
        $this->assertFalse($reg->stillVisible($this->asker->fresh(), self::TOOL, [], ['companies' => [(string) $this->alpha->id], 'figure' => 'invoiced']));
        $this->assertFalse($this->offered($this->asker->fresh()));
        $this->assertFalse($this->offered($this->scopedUser('none@ask.local', [$this->alpha->id], ['projects'])));
    }
}
