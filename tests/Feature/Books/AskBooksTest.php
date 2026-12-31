<?php

namespace Tests\Feature\Books;

use App\Models\AskTurn;
use App\Models\Mirror\OdooCompany;
use App\Models\OdooConnection;
use App\Models\User;
use App\Support\Ai\Ask\AskMemory;
use App\Support\Ai\Ask\AskPipeline;
use App\Support\Ai\Ask\AskTools;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Tests\Feature\AskHub\AskReadyCase;
use Tests\Feature\AskHub\ScriptedGenerator;
use Tests\Feature\Metrics\MirrorFixture;

/** المساعدُ على الدفاتر: رقمُه رقمُ الشاشة، وبابُه بابُها، والاسمُ لمن يراه */
class AskBooksTest extends AskReadyCase
{
    use MirrorFixture;

    private const TOOLS = ['hub_books_profit', 'hub_books_debts'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-15 10:00:00');
        $this->co = $this->alpha;
        foreach ([$this->beta, $this->alpha] as $c) {
            CompanyFeatures::set($this->owner, MirrorScope::FEATURE, (string) $c->id, true, 'تجربة');
            $conn = OdooConnection::create(['name' => 'حساب ' . $c->name_ar, 'url' => 'https://odoo.example.test', 'db' => 'x', 'username' => 'r@example.test']);
            // المعرّفاتُ نفسُها في الحسابين
            $this->src = OdooCompany::create(['connection_id' => $conn->id, 'odoo_id' => 1, 'name' => 'مصدر', 'currency_code' => 'KWD', 'company_id' => $c->id]);
            $this->booksOn($c, $this->src, '2026-06-15 06:00:00');
            foreach ([[10, '1010', 'البنك', 'asset_cash'], [12, '1200', 'العملاء', 'asset_receivable'], [40, '4000', 'مبيعات', 'income'], [60, '6000', 'إيجار', 'expense']] as $a) $this->account(...$a);
            $x = $c->is($this->alpha) ? '1' : '9';
            $this->partner(7, $x === '1' ? 'شركة النور' : 'سرُّ باء');
            $this->entry('2026-03-10', [[10, '1', '0'], [40, '0', '1']]);
            $this->entry('2026-04-10', [[10, "{$x}000", '0'], [40, '0', "{$x}000"]]);
            $this->entry('2026-05-02', [[12, "{$x}500", '0', ['due_day' => '2026-05-12', 'partner_odoo_id' => 7]], [40, '0', "{$x}500"]]);
            $this->entry('2026-05-20', [[60, '300', '0'], [10, '0', '300']]);
        }
    }

    /** @return list<string> */
    private function offered(User $u): array
    {
        return array_values(array_intersect(self::TOOLS, array_map(fn ($t) => $t['function']['name'], AskTools::schema(AskTools::catalog($u), $u))));
    }

    private function script(string $tool, string $answer): ScriptedGenerator
    {
        $said = ['kind' => 'answer', 'answer' => $answer, 'sources' => [1]];

        return new ScriptedGenerator([['kind' => 'tool', 'tool' => $tool, 'args' => []], $said, $said]);
    }

    public function test_profit_is_the_figure_of_the_screen_and_an_invented_one_is_caught(): void
    {
        $r = AskTools::run('hub_books_profit', [], $this->asker);
        $this->assertTrue($r['ok'], (string) $r['error']);
        $v = array_column($r['measured'], 'value', 'label');
        $this->assertSame(['1200.000', '1000.000', '200.000', '20.00', '1500.000', '300.000'],
            [$v['الربح في الدفاتر'], $v['الربح في الدفاتر — الفترةُ المقابلة'], $v['الفرقُ في الربح'], $v['نسبةُ تغيّر الربح'], $v['إيراد الدفاتر'], $v['المصروفات']]);
        $this->assertSame(['1500.000', '1000.000', '500.000'], [$v['إيراد الدفاتر'], $v['إيراد الدفاتر — الفترةُ المقابلة'], $v['الفرقُ في إيراد الدفاتر']], 'إيرادُ الشهر مقارنةً بالسابق (C-028)');
        $this->assertArrayNotHasKey('الفرقُ في الربح الإجماليّ', $v);
        $this->assertArrayNotHasKey('الربح الإجماليّ', $v, 'لا تكلفةَ مرحّلة: المجهولُ لا يُقال');
        $this->assertSame(['4000 مبيعات', '500.000'], [$r['rows'][0]['account'], $r['rows'][0]['delta']]);
        $this->actingAs($this->asker)->get($r['measured'][0]['source'])->assertOk()->assertSee('1,200.000');

        $good = 'الربح في الدفاتر 1,200 د.ك، أكثر من الفترة السابقة بـ200 د.ك (20%) [#1].';
        $a = AskPipeline::ask('كم ربحنا في الدفاتر؟', $this->asker, $this->script('hub_books_profit', $good));
        $this->assertSame([true, $good, false], [$a['ok'], $a['answer'], $a['partial']]);
        $a = AskPipeline::ask('كم ربحنا في الدفاتر؟', $this->asker, $this->script('hub_books_profit', $good . "\nوسنربح 7,777 د.ك الشهر القادم."));
        $this->assertStringNotContainsString('7,777', (string) $a['answer']);
    }

    public function test_who_owes_us_and_since_when(): void
    {
        $r = AskTools::run('hub_books_debts', [], $this->asker);
        $this->assertTrue($r['ok'], (string) $r['error']);
        $this->assertSame([['شركة النور', '1500.000', '2026-05-12', 34]], array_map(fn ($x) => [$x['party'], $x['total'], $x['oldest_due'], $x['days_late']], $r['rows']));
        $this->assertSame(['1500.000', '1500.000', '1', '1', '0.000', '0.000', '1500.000', '0.000', '0.000'], array_column($r['measured'], 'value'));
        $good = 'لنا على شركة النور 1,500 د.ك، متأخّرةٌ 34 يوماً [#1].';
        $a = AskPipeline::ask('من يدين لنا ومنذ متى؟', $this->asker, $this->script('hub_books_debts', $good));
        $this->assertSame([true, $good, false], [$a['ok'], $a['answer'], $a['partial']]);

        // قبل الفاتورة لا ذمّة: صفرٌ معلوم، لا مجهول
        $this->assertSame('0.000', AskTools::run('hub_books_debts', ['day' => '2026-05-01'], $this->asker)['measured'][0]['value']);
    }

    public function test_the_door_is_the_door_of_the_books(): void
    {
        $this->assertSame(self::TOOLS, $this->offered($this->asker));
        $all = array_keys(config('hub.modules'));
        foreach (['fin', 'entries', 'accounts2'] as $m) {
            $u = $this->scopedUser("no-{$m}@ask.local", [$this->alpha->id], array_values(array_diff($all, [$m])));
            $this->assertSame([], $this->offered($u), $m);
            foreach (self::TOOLS as $t) $this->assertFalse(AskTools::run($t, [], $u)['ok'], $m);
        }

        foreach (self::TOOLS as $t) {
            $r = AskTools::run($t, ['company' => (string) $this->beta->id], $this->asker);
            $this->assertSame([], $r['measured']);
            $json = json_encode($r, JSON_UNESCAPED_UNICODE) . json_encode(AskTools::run($t, [], $this->asker), JSON_UNESCAPED_UNICODE);
            foreach (['سرُّ باء', '9500.000', '9200.000', (string) $this->beta->name_ar] as $x) $this->assertStringNotContainsString($x, $json);
        }
        // شركتان: تُسأل أيُّهما
        $both = $this->scopedUser('both@ask.local', [$this->alpha->id, $this->beta->id]);
        $this->assertSame([[], 2], [($r = AskTools::run('hub_books_debts', [], $both))['measured'], count($r['rows'])]);

        CompanyFeatures::set($this->owner, MirrorScope::AREAS['books']['feature'], (string) $this->alpha->id, false, 'إيقاف');
        $this->assertSame([], $this->offered($this->asker));
        foreach (self::TOOLS as $t) $this->assertFalse(AskTools::run($t, [], $this->asker)['ok']);
    }

    public function test_a_reader_without_names_gets_totals_only_and_a_saved_answer_closes_with_the_right(): void
    {
        $blind = $this->scopedUser('blind@ask.local', [$this->alpha->id], array_values(array_diff(array_keys(config('hub.modules')), ['clients'])));
        $r = AskTools::run('hub_books_debts', [], $blind);
        $this->assertSame([[], '1500.000'], [$r['rows'], $r['measured'][0]['value']]);
        $this->assertStringNotContainsString('النور', json_encode($r, JSON_UNESCAPED_UNICODE));

        $turn = function (User $u, string $tool, string $answer) {
            $t = AskMemory::record($u, null, 'سؤال', AskPipeline::ask('سؤال عن الدفاتر', $u, $this->script($tool, $answer)));

            return AskTurn::query()->where('thread_id', $t->id)->sole();
        };
        $debts = $turn($this->asker, 'hub_books_debts', 'لنا 1,500 د.ك [#1].');
        $profit = $turn($this->asker, 'hub_books_profit', 'الربح في الدفاتر 1,200 د.ك [#1].');
        $visible = fn (AskTurn $t) => AskMemory::answerVisible($this->asker->fresh(), $t);
        $this->assertSame([true, true], [$visible($debts), $visible($profit)]);

        $matrix = $this->asker->role->matrix;
        $this->asker->role->update(['matrix' => ['clients' => []] + $matrix]);
        $this->assertSame([false, true], [$visible($debts), $visible($profit)], 'سُحبت الأسماءُ فأُغلق ما فيه أسماء');
        $this->asker->role->update(['matrix' => ['entries' => []] + $matrix]);
        $this->assertSame([false, false], [$visible($debts), $visible($profit)]);
        $this->asker->role->update(['matrix' => $matrix]);
        $this->assertTrue($visible($profit));
        // صار في شركةٍ أخرى وله أدواتُها: جوابُ الأولى يُغلق
        $this->asker->forceFill(['companies' => [$this->beta->id]])->save();
        $this->assertSame(self::TOOLS, $this->offered($this->asker->fresh()));
        $this->assertSame([false, false], [$visible($debts), $visible($profit)]);
        $tool = app(\App\Support\Ai\Ask\Tools\BooksProfitTool::class);   // والأداةُ نفسُها ترفض، ولو لم يرفض غيرُها
        $seen = fn (array $ids) => $tool->stillVisible($this->asker->fresh(), ['companies' => $ids, 'names' => false]);
        $this->assertSame([false, true, false], [$seen([(string) $this->alpha->id]), $seen([(string) $this->beta->id]), $seen([])]);
        $this->asker->forceFill(['companies' => [$this->alpha->id]])->save();
        $this->assertTrue($visible($profit));
        CompanyFeatures::set($this->owner, MirrorScope::AREAS['books']['feature'], (string) $this->alpha->id, false, 'إيقاف');
        $this->assertSame([false, false], [$visible($debts), $visible($profit)]);
    }

    public function test_arguments_are_checked_and_an_unread_book_says_why(): void
    {
        foreach ([['from' => '2026-05-01'], ['from' => '2026-02-30', 'to' => '2026-03-01'], ['from' => '2026-05-05', 'to' => '2026-05-01'], ['from' => '2026-05-01', 'to' => '2999-01-01'], ['from' => '2019-01-01', 'to' => '2026-01-01'],
            ['period' => 'year', 'from' => '2026-05-01', 'to' => '2026-05-02'], ['period' => 'x']] as $args) {
            $r = AskTools::run('hub_books_profit', $args, $this->asker);
            $this->assertSame([false, []], [$r['ok'], $r['measured']], json_encode($args));
        }
        foreach ([['day' => '2999-01-01'], ['day' => 'x'], ['side' => 'both']] as $args) $this->assertFalse(AskTools::run('hub_books_debts', $args, $this->asker)['ok'], json_encode($args));
        $this->assertTrue(AskTools::run('hub_books_profit', ['from' => '2026-05-01', 'to' => '2026-05-10', 'comparison' => 'last_year'], $this->asker)['ok']);

        \DB::table('odoo_sync_cursors')->delete();
        foreach (self::TOOLS as $t) {
            $r = AskTools::run($t, [], $this->asker);
            $this->assertSame([false, []], [$r['ok'], $r['measured']]);
            $this->assertNotSame('', trim((string) $r['error']));
        }
    }
}
