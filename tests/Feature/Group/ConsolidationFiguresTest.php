<?php

namespace Tests\Feature\Group;

use App\Models\Group\CompanyGroupMember;
use App\Support\Group\Entries;
use App\Support\Group\Setups;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** B-044: الأرقامُ محسوبةٌ على الورق من `ConsolidationFixture` */
class ConsolidationFiguresTest extends TestCase
{
    use ConsolidationFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootBooks();
    }

    public function test_the_statements_add_up_and_what_both_sides_agree_on_is_taken_out(): void
    {
        $this->ready($this->owner);
        $c = $this->built();
        $this->assertSame([], $c['problems']);
        // إيرادٌ 200 + 250 − 100 متّفقٌ عليها (120 عند القابضة و100 عند المصنع)
        $income = self::totals($c, 'income');
        $this->assertSame(['350.000', '50.000', '300.000'], [$income['مجموعُ الإيرادات'], $income['مجموعُ التكلفة والمصروفات'], $income['ربحُ الفترة']]);
        // أصول 1400 − استثمار 400 + ذمم 300 − 100 + نقد المصنع 700 = 1900. والتزاماتُ المصنع 100 تُستبعد
        $b = self::totals($c, 'balance');
        $this->assertSame(['1900.000', '0.000', '1900.000', '1900.000'], [$b['مجموعُ الأصول'], $b['مجموعُ الالتزامات'], $b['مجموعُ حقوق الملكيّة'], $b['مجموعُ الالتزامات وحقوق الملكيّة']]);
        // لغير المسيطرين ٢٠٪ من ربح المصنع 100، ومن صافي أصوله 600
        $this->assertSame(['20.000', '120.000'], [$c['minority']['profit'], $c['minority']['equity']]);
        $this->assertSame(['280.000', '1780.000'], [$income['منه لملّاك الأمّ'], $b['منه لملّاك الأمّ']]);
        // والعشرون الزائدةُ عند القابضة تبقى وتُقال، في الذمم وفي الإيراد
        $this->assertSame([['owed', '120.000', '-100.000', '100.000', '20.000'], ['trade', '-120.000', '100.000', '100.000', '-20.000']], array_map(fn ($m) => [$m['what'], $m['a_amount'], $m['b_amount'], $m['agreed'], $m['left']], $c['matches']));
        $this->assertBalanced($c);
    }

    /** كلُّ عمودٍ مجموعُه صفر، وكلُّ سطرٍ مجموعُه جمعُ خلاياه @param array<string, mixed> $c */
    private function assertBalanced(array $c): void
    {
        $sums = [];
        foreach ($c['lines'] as $l) {
            $row = BigDecimal::zero();
            foreach ($l['cells'] as $k => $v) {
                $sums[$k] = ($sums[$k] ?? BigDecimal::zero())->plus($v);
                $row = $row->plus($v);
            }
            $this->assertTrue($row->isEqualTo($l['total']), $l['key']);
        }
        foreach ($sums as $k => $v) $this->assertTrue($v->isZero(), $k);
    }

    public function test_each_thing_missing_is_named_and_leaves_no_total(): void
    {
        $this->settle($this->owner, ['investments' => []]);
        $c = $this->built();
        $this->assertNull($c['minority']);
        foreach ($c['lines'] as $l) $this->assertNull($l['total']);
        $why = implode(' | ', [...self::why($c), ...array_filter(array_column($c['problems'], 'private'))]);
        foreach (['«شركة المصنع»', '«القابضة»', 'أفي دفاتر من يملكها حسابُ استثمار'] as $x) $this->assertStringContainsString($x, $why);

        $this->identified($this->owner);
        $this->settle($this->owner);
        $this->assertSame(['في دفاتر من يملكها استثمارٌ فيها، ولا قيدَ مجموعةٍ يستبعده مقابلَ حقوق ملكيّتها'], self::why($this->built()));
        $this->investment($this->owner);
        $this->assertSame([], self::why($this->built()));

        $this->closedThrough($this->sub, '2026-05-31');
        $this->assertSame(['دفاترُها مقفلةٌ حتى 2026-05-31 وحدَه'], self::why($this->built()));
        $this->closedThrough($this->sub, '2026-06-30');

        // نقص يومٌ من الاستيراد
        DB::table('odoo_sync_cursors')->where('connection_id', $this->by->connection_id)->where('entity', 'like', 'ledger@%')->update(['complete_through_utc' => '2026-06-29 20:59:59']);
        $this->assertSame(['المستوردُ من دفترها لا يصل إلى آخر الفترة'], self::why($this->built()));
        $this->booksOn($this->sub, $this->by);

        // سطرٌ وصل بلا مقابله
        $this->entry('2026-06-25', [[1, '5', '0']], [], $this->by);
        $this->assertSame(['دفترُها غيرُ متوازن: مدينُه لا يساوي دائنَه'], self::why($this->built()));
        $this->entry('2026-06-25', [[4, '0', '5']], [], $this->by);
        $this->assertSame([], self::why($this->built()));

        // حسابٌ بلا نوع
        $this->account(9, '9999', 'حسابٌ غريب', null, $this->by);
        $this->entry('2026-06-25', [[9, '7', '0'], [1, '0', '7']], [], $this->by);
        $this->assertSame(['حساباتٌ لا يُعرف بندُها: 9999 حسابٌ غريب'], self::why($this->built()));
        $key = $this->by->id . ':9';
        Setups::save($this->owner, $this->group, ['currency' => 'KWD', 'flow_rate' => 'average', 'equity_rate' => 'joined', 'basis' => 'x', 'seen' => (string) Setups::current($this->group)->version, 'accounts' => [$key => 'asset_current']], [$key => null], []);
        $this->assertSame([], self::why($this->built()));

        CompanyFeatures::set($this->owner, MirrorScope::AREAS['books']['feature'], (string) $this->sub->id, false, 'تجربة');
        $this->assertCount(1, self::why($this->built()));
        $this->assertNull($this->built()['minority']);
    }

    public function test_a_book_that_does_not_exist_or_a_company_that_left_is_never_dropped_in_silence(): void
    {
        $this->ready($this->owner);
        $this->joined($this->group, $this->stranger, '2026-06-15');
        $c = $this->built();
        $this->assertContains((string) $this->stranger->id, array_column($c['problems'], 'company'));
        CompanyGroupMember::query()->where('company_id', $this->stranger->id)->firstOrFail()->update(['to_day' => '2026-06-20']);
        $this->assertStringContainsString('خرجت من المجموعة في 2026-06-20', implode('|', self::why($this->built())));
        CompanyGroupMember::query()->where('company_id', $this->stranger->id)->firstOrFail()->update(['to_day' => '2026-05-31']);
        // يومٌ قبل بدايتها: لم تكن فيها قطّ، والفترةُ مكتملةٌ بغيرها
        $this->assertSame([], self::why($this->built()));
    }

    public function test_the_year_and_the_month_turn_where_they_should(): void
    {
        $this->travelTo('2027-02-10 09:00');
        foreach ([$this->of, $this->by] as $s) $this->synced($s, '2027-02-09 20:59:59');
        $this->booksOn($this->head, $this->of, '2027-02-09 20:59:59');
        $this->booksOn($this->sub, $this->by, '2027-02-09 20:59:59');
        foreach ([$this->head, $this->sub] as $c) $this->closedThrough($c, '2027-01-31');
        $this->entry('2026-12-31', [[1, '11', '0'], [4, '0', '11']], [], $this->by);
        $this->entry('2027-01-01', [[1, '13', '0'], [4, '0', '13']], [], $this->by);
        $this->entry('2027-01-31', [[1, '17', '0'], [4, '0', '17']], [], $this->by);
        $this->entry('2027-02-01', [[1, '19', '0'], [4, '0', '19']], [], $this->by);
        $this->ready($this->owner);
        $dec = $this->built('2026-12-01', '2026-12-31');
        $jan = $this->built('2027-01-01', '2027-01-31');
        $both = $this->built('2026-12-01', '2027-01-31');
        $this->assertSame([[], [], []], [self::why($dec), self::why($jan), self::why($both)]);
        $this->assertSame(['11.000', '30.000', '41.000'], [self::totals($dec, 'income')['ربحُ الفترة'], self::totals($jan, 'income')['ربحُ الفترة'], self::totals($both, 'income')['ربحُ الفترة']]);
        // ربحُ ما قبل يناير كلُّه في سطرٍ وحدَه: 200 + 100 + 11
        $this->assertSame('311.000', self::totals($jan, 'balance')['نتائجُ ما قبل الفترة']);
        // والمستبعَدُ من يونيو رصيدٌ ما زال، لا إيراد
        $this->assertSame(['owed'], array_column($jan['matches'], 'what'));
    }

    public function test_a_company_that_joined_inside_the_period_brings_only_what_followed(): void
    {
        $this->ready($this->owner);
        CompanyGroupMember::query()->where('company_id', $this->sub->id)->firstOrFail()->update(['withdrawn_at' => now(), 'withdrawn_by' => $this->owner->id]);
        $this->joined($this->group, $this->sub, '2026-06-16');
        $c = $this->built();
        $this->assertSame([], self::why($c));
        // للمصنع من يوم دخوله 250 − 50، وما قبله (−100) نتائجُ سابقة. ولا تعاملَ بينهما بعد دخوله إلا الرصيد
        $this->assertSame('400.000', self::totals($c, 'income')['ربحُ الفترة']);
        $this->assertSame('-100.000', self::totals($c, 'balance')['نتائجُ ما قبل الفترة']);
        $this->assertSame(['owed'], array_column($c['matches'], 'what'));
        $this->assertBalanced($c);
    }

    public function test_a_group_entry_balances_and_has_its_evidence(): void
    {
        $this->settle($this->owner);
        $try = function (array $with): array {
            try {
                $this->investment($this->owner, $with);
            } catch (ValidationException $e) {
                return array_keys($e->errors());
            }

            return [];
        };
        $line = fn (string $l, array $x) => ['line' => $l] + $x;
        $this->assertSame(['lines'], $try(['lines' => [$line('equity', ['debit' => '400']), $line('asset_non_current', ['credit' => '399.999'])]]));
        $this->assertSame(['lines'], $try(['lines' => [$line('equity', ['debit' => '1.0001']), $line('asset_non_current', ['credit' => '1.0001'])]]));
        $this->assertSame(['lines'], $try(['lines' => [$line('income', ['debit' => '1']), $line('asset_non_current', ['credit' => '1'])]]));   // قائمٌ ويمسّ الدخل
        $this->assertSame(['lines'], $try(['lines' => [$line('translation', ['debit' => '1']), $line('asset_non_current', ['credit' => '1'])]]));
        $this->assertSame(['note'], $try(['note' => '']));
        $this->assertSame(['subject'], $try(['subject' => (string) $this->stranger->id]));
        $this->assertSame([], $try([]));
    }

    public function test_an_unrealised_profit_moves_the_minority_of_the_company_that_made_it(): void
    {
        $this->ready($this->owner);
        Entries::write($this->owner, $this->group, ['kind' => 'unrealised', 'title' => 'بضاعةٌ لم تُبع', 'note' => 'جردُ يونيو', 'lines' => [['line' => 'income', 'company' => (string) $this->sub->id, 'debit' => '10'], ['line' => 'asset_receivable', 'company' => (string) $this->sub->id, 'credit' => '10']]],
            [(string) $this->head->id, (string) $this->sub->id], ['2026-06-01', '2026-06-30']);
        $c = $this->built();
        $this->assertSame(['18.000', '118.000'], [$c['minority']['profit'], $c['minority']['equity']]);   // ٢٠٪ من 90 ومن 590
        $this->assertSame('290.000', self::totals($c, 'income')['ربحُ الفترة']);
        // وفترةٌ أطولُ تضمّ يونيو تحمله معه كما هو
        $c = $this->built('2026-05-01', '2026-06-30');
        $this->assertSame(['290.000', '18.000'], [self::totals($c, 'income')['ربحُ الفترة'], $c['minority']['profit']]);
    }
}
