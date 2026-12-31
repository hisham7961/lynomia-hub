<?php

namespace Tests\Feature\Group;

use App\Models\Group\CompanyGroupMember;
use App\Models\User;
use App\Support\Group\Arrangements;
use App\Support\Group\Dealings;
use App\Support\Group\Entries;
use App\Support\Group\GroupDesk;
use App\Support\Group\Groups;
use App\Support\Group\Runs;
use App\Support\Group\Setups;
use App\Support\Group\StatementPage;
use App\Support\Law\EntityScope;
use App\Support\Law\Tax\TaxDesk;
use App\Support\Law\Tax\TaxPage;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Review35\ReviewWorld;
use Tests\TestCase;

/** ما طلبته مراجعةُ الدفعة ٣٣ فوق اختباراتها: السنةُ الماليّة، والاسترداد، والدفعُ الجزئيّ، ومن له يد */
class ReviewedTest extends TestCase
{
    use ReviewWorld;

    /** @return array{0: array<int, mixed>, 1: array<int, mixed>} شركتان، والثانيةُ للأولى بنسبتها */
    private function two(string $percent = '80', string $currency = 'KWD', string $closed = '2026-06-30'): array
    {
        $f = [$a, $b] = [$this->firm('أمّ خالد', closed: $closed), $this->firm('نخيل', $currency, $closed)];
        $this->owns($b[2], 'كيان أمّ خالد', $percent, $a[2]);
        if ($percent !== '100') $this->owns($b[2], 'زيد', (string) (100 - (int) $percent));
        $this->grouped('ساحل', $a[0], [$b[0]]);
        $this->policy(\App\Models\Group\CompanyGroup::query()->where('name', 'ساحل')->firstOrFail(), $f);

        return $f;
    }

    private function refused(callable $do): string
    {
        try {
            $do();
        } catch (ValidationException $e) {
            return (string) collect($e->errors())->flatten()->first();
        }

        return 'مرّ';
    }

    /** أبريل ٢٠٢٥ إلى مارس ٢٠٢٦: سنةٌ تعبر رأسَ السنة، وأشهرُها تجمعها */
    public function test_a_fiscal_year_that_is_not_the_calendar_year(): void
    {
        $this->bootGroup();
        [$a, $b] = $this->two('80', 'SAR');
        CompanyGroupMember::query()->where('group_id', $this->group->id)->get()->each(fn ($m) => DB::table('company_group_members')->where('id', $m->id)->update(['from_day' => '2025-01-01']));
        for ($m = 0; $m < 18; $m++) $this->rate('SAR', 'KWD', $m < 12 ? '0.0800' : '0.0850', now()->setDate(2025, 1 + $m, 1)->toDateString());
        $this->book($a, '2025-01-02', [[1, '1000', '0'], [6, '0', '1000']]);
        foreach (['2025-03-31' => '100', '2025-04-01' => '1000', '2025-12-31' => '2000', '2026-01-01' => '4000', '2026-03-31' => '8000', '2026-04-01' => '16000'] as $day => $v) $this->book($b, $day, [[1, $v, '0'], [4, '0', $v]]);
        $year = $this->built('2025-04-01', '2026-03-31');
        $this->sound($year);
        // 3000 × 0.08 + 12000 × 0.085
        $this->assertSame(['1260.000', '252.000', '8.000'], [self::totals($year, 'income')['ربحُ الفترة'], $year['minority']['profit'], self::totals($year, 'balance')['نتائجُ ما قبل الفترة']]);
        $halves = [$this->built('2025-04-01', '2025-12-31'), $this->built('2026-01-01', '2026-03-31')];
        $this->assertSame(['240.000', '1020.000'], array_map(fn (array $c) => self::totals($c, 'income')['ربحُ الفترة'], $halves));
        // وسنةٌ تقويميّةٌ بعدها تحمل ما قبلها كما كُسب
        $this->assertSame('248.000', self::totals($halves[1], 'balance')['نتائجُ ما قبل الفترة']);
    }

    /** ما قيل في فترةٍ يبقى أثرُه بعدها، ويُعكس بقيدٍ لا بالنسيان. وما قُطعت فترتُه يُسمّى */
    public function test_a_period_entry_goes_on_after_its_period_and_is_not_cut(): void
    {
        $this->bootGroup();
        $this->travelTo('2026-08-10 09:00');
        $f = [$a, $b] = $this->two('80', 'KWD', '2026-07-31');
        $this->book($a, '2026-01-02', [[1, '100', '0'], [6, '0', '100']]);
        $this->book($b, '2026-06-05', [[1, '100', '0'], [4, '0', '100']]);
        $this->groupEntry('unrealised', [['income', $b[0], '40', '0'], ['asset_cash', $b[0], '0', '40']], $f, title: 'ربحٌ في المخزون');
        $this->assertSame('60.000', self::totals($this->built(), 'income')['ربحُ الفترة']);
        $july = $this->built('2026-07-01', '2026-07-31');
        $this->sound($july);
        $this->assertSame(['0.000', '60.000', '0.000', '12.000'], [self::totals($july, 'income')['ربحُ الفترة'], self::totals($july, 'balance')['نتائجُ ما قبل الفترة'], $july['minority']['profit'], $july['minority']['equity']]);
        // بيعت البضاعةُ في يوليو
        $this->groupEntry('unrealised', [['asset_cash', $b[0], '40', '0'], ['income', $b[0], '0', '40']], $f, ['2026-07-01', '2026-07-31'], title: 'بيعت');
        $july = $this->built('2026-07-01', '2026-07-31');
        $this->assertSame(['40.000', '200.000'], [self::totals($july, 'income')['ربحُ الفترة'], self::totals($july, 'balance')['مجموعُ حقوق الملكيّة']]);
        // قيدُ ربعٍ في قوائم شهرٍ منه
        $this->groupEntry('unrealised', [['income', $b[0], '9', '0'], ['asset_cash', $b[0], '0', '9']], $f, ['2026-04-01', '2026-06-30'], title: 'قيدُ ربع 654321');
        $c = $this->built();
        $this->assertStringContainsString('2026-04-01 — 2026-06-30', implode('|', self::why($c)));
        $this->assertStringNotContainsString('654321', implode('|', self::why($c)));   // عنوانُه لمن يقرأ القيود
        $this->assertNull($c['minority']);
    }

    public function test_the_same_entry_arrangement_group_or_tax_is_not_written_twice(): void
    {
        $this->bootBooks();
        foreach ([$this->head, $this->sub] as $c) foreach ([EntityScope::FEATURE, Arrangements::FEATURE, TaxDesk::FEATURE] as $f) CompanyFeatures::set($this->owner, $f, (string) $c->id, true, 'تجربة');
        $this->settle($this->owner);
        $twice = function (callable $do): string {
            $do();

            return $this->refused($do);
        };
        $this->assertStringContainsString('مكتوبٌ من قبل', $twice(fn () => $this->investment($this->owner)));
        $this->assertStringContainsString('مكتوبٌ من قبل', $twice(fn () => Arrangements::write($this->owner, ['provider' => (string) $this->head->id, 'receiver' => (string) $this->sub->id, 'kind' => 'services', 'title' => 'إدارة', 'starts' => '2026-01-01', 'price_kind' => 'cost_plus', 'price_basis' => 'وقت'])));
        $this->assertStringContainsString('مكتوبةٌ من قبل', $twice(fn () => GroupDesk::start($this->owner, ['name' => 'جديدة', 'head' => (string) $this->head->id, 'members' => [(string) $this->sub->id], 'from' => '2026-01-01', 'basis' => 'أصوات'])));
        $this->assertStringContainsString('مكتوبةٌ من قبل', $twice(fn () => TaxDesk::open($this->owner, $this->entity['sub'], ['name' => 'الدخل', 'currency' => 'KWD'], [])));
    }

    /** تبدّلت عملةُ القوائم بين قراءة الإعداد والقفل: لا يُكتب القيدُ بالعملة القديمة */
    public function test_an_entry_is_not_written_on_a_setup_that_changed_meanwhile(): void
    {
        $this->bootBooks();
        $this->settle($this->owner);
        $did = false;
        DB::listen(function ($q) use (&$did) {
            if ($did || ! str_contains($q->sql, 'company_group_setups')) return;
            $did = true;
            $this->settle($this->owner, ['currency' => 'USD']);
        });
        $this->assertStringContainsString('غيّر زميلٌ', $this->refused(fn () => $this->investment($this->owner)));
        $this->assertSame(0, DB::table('company_group_entries')->count());
    }

    /** من ردّ حساباً إلى بندٍ في نسخةٍ قديمةٍ ما زال قائماً له يد، ومن بُدِّل كلُّ ما كتبه فلا */
    public function test_the_hands_in_a_setup_are_those_whose_choice_still_stands(): void
    {
        $this->bootBooks();
        [$one, $two, $three] = [$this->member(), $this->member(), $this->member()];
        $this->settle($one);
        $save = fn (User $u, array $with) => Setups::save($u, $this->group, $with + ['currency' => 'KWD', 'flow_rate' => 'average', 'equity_rate' => 'joined', 'basis' => 'سياسةُ المدقّق', 'seen' => (string) Setups::current($this->group)->version], [$this->by->id . ':1' => 'asset_cash'], [(string) $this->sub->id]);
        $save($two, ['accounts' => [$this->by->id . ':1' => 'asset_current']]);
        $save($three, ['basis' => 'قولٌ آخر']);
        $sorted = fn (User ...$u) => collect($u)->pluck('id')->map('strval')->sort()->values()->all();
        $hands = fn () => collect(Setups::hands($this->group))->sort()->values()->all();
        $this->assertSame($sorted($one, $two, $three), $hands());
        $save($three, ['basis' => 'قولٌ آخر', 'accounts' => [$this->by->id . ':1' => 'asset_receivable']]);
        $this->assertSame($sorted($one, $three), $hands());
        $this->actingAs($three)->get('/company-groups/' . $this->group->id . '/setup')->assertOk()->assertSee('لا يعتمد القوائمَ التي تُبنى عليه');
    }

    public function test_who_mapped_an_account_is_told_why_and_a_clean_hand_approves(): void
    {
        $this->bootBooks();
        $approver = fn () => $this->member(null, ['approvals' => ['v' => 1, 'e' => 1]], ['flags' => ['approve' => 1]]);
        [$maker, $mapper, $clean] = [$this->member(), $approver(), $approver()];
        $this->ready($maker);
        $this->settle($mapper, ['basis' => 'قولُ المدقّق']);
        $r = $this->submitted($maker);
        $this->assertStringContainsString('كتبتَ إعدادَ', (string) Runs::whyNotApprove($mapper, $r, Runs::companiesOf($r)));
        $this->assertSame('approved', Runs::decide($clean, (string) $r->id, 'approve', $r->hash, null)->state);
    }

    /** إشعارٌ دائن ودفعةٌ جزئيّة: يُستبعد ما بقي، وما قيّده طرفٌ وحدَه يبقى ويُقال */
    public function test_refunds_and_partial_payments_between_members(): void
    {
        $this->bootGroup();
        [$a, $b] = $this->two();
        [$ab, $ba] = [$this->known($a, $b), $this->known($b, $a)];
        $this->book($a, '2026-01-02', [[1, '1000', '0'], [6, '0', '1000']]);
        $this->book($b, '2026-01-02', [[1, '500', '0'], [6, '0', '500']]);
        $this->book($a, '2026-06-05', [[2, '100', '0', $ab], [4, '0', '100', $ab]]);
        $this->book($b, '2026-06-05', [[5, '100', '0', $ba], [3, '0', '100', $ba]]);
        $this->book($a, '2026-06-10', [[4, '30', '0', $ab], [2, '0', '30', $ab]]);   // رُدَّ بعضُها
        $this->book($b, '2026-06-10', [[3, '30', '0', $ba], [5, '0', '30', $ba]]);
        $this->book($b, '2026-06-20', [[3, '25', '0', $ba], [1, '0', '25']]);          // دُفع بعضُها
        $say = fn (array $c) => collect($c['matches'])->mapWithKeys(fn (array $m) => [$m['what'] => $m['agreed'] . ' ' . $m['left']])->sortKeys()->all();
        $c = $this->built();
        $this->sound($c);
        $m = $say($c);
        $this->assertSame(['45.000 25.000', '70.000 0.000'], [$m['owed'], $m['trade']]);   // القبضُ لم يُقيَّد عند أ بعد
        $this->assertTrue(Runs::hasUnmatched($c));
        $this->book($a, '2026-06-21', [[1, '25', '0'], [2, '0', '25', $ab]]);
        $c = $this->built();
        $this->sound($c);
        $this->assertSame('45.000 0.000', $say($c)['owed']);
        $this->assertSame(['0.000', '0.000', '1500.000'], [self::totals($c, 'income')['مجموعُ الإيرادات'], self::totals($c, 'income')['ربحُ الفترة'], self::totals($c, 'balance')['مجموعُ الأصول']]);

        // وشهرٌ ليس فيه إلا ردٌّ: إيرادٌ سالبٌ يقابله مصروفٌ سالب
        foreach ([$a, $b] as $x) CompanyFeatures::set($this->owner, Arrangements::FEATURE, (string) $x[0]->id, true, 'تجربة');
        $this->travelTo('2026-08-10 09:00');
        foreach ([$a, $b] as $x) [$this->closedThrough($x[0], '2026-07-31'), $this->synced($x[1]), $this->booksOn($x[0], $x[1], '2026-08-09 20:59:59')];
        $this->book($a, '2026-07-03', [[4, '10', '0', $ab], [2, '0', '10', $ab]]);
        $this->book($b, '2026-07-03', [[3, '10', '0', $ba], [5, '0', '10', $ba]]);
        $c = $this->built('2026-07-01', '2026-07-31');
        $this->sound($c);
        $this->assertSame(['10.000 0.000', '35.000 0.000'], [$say($c)['trade'], $say($c)['owed']]);
        $mine = [(string) $a[0]->id, (string) $b[0]->id];
        $row = collect(Dealings::of($this->owner, $mine[0], $mine, collect(), '2026-07-01', '2026-07-31')['pairs'])->firstWhere('provider', $mine[0]);
        $this->assertSame(['-10.000', '-10.000', '35.000'], array_map(fn (string $k) => (string) $row[$k]['amount']->toScale(3), ['income', 'expense', 'owed']));
        $this->assertSame(['تعاملٌ في الدفاتر بلا اتفاقٍ مكتوب'], array_column($row['says'], 1));
    }

    /** ضريبةٌ دُفعت زائدةً ثم رُدَّ زائدُها: تُسدَّد، ويتّفق الدفتر */
    public function test_a_tax_refund_settles_what_was_overpaid(): void
    {
        $this->bootBooks();
        foreach ([EntityScope::FEATURE, TaxDesk::FEATURE] as $f) CompanyFeatures::set($this->owner, $f, (string) $this->sub->id, true, 'تجربة');
        $this->account(8, '2300', 'ضريبةٌ مستحقّة', 'liability_current', $this->by);
        $e = $this->entity['sub'];
        $t = TaxDesk::open($this->owner, $e, ['name' => 'ضريبةُ الدخل', 'currency' => 'KWD', 'accounts' => [$this->by->id . ':8']], array_keys(TaxPage::accounts($this->owner, $e)));
        $say = fn (string $kind, string $amount, string $on) => TaxDesk::record($this->owner, $e, (string) $t->id, ['kind' => $kind, 'from' => '2026-01-01', 'to' => '2026-03-31', 'on' => $on, 'amount' => $amount, 'source' => 'إيصال'], [(string) $this->sub->id]);
        $say('due', '100', '2026-04-30');
        $say('paid', '130', '2026-04-10');
        $this->entry('2026-03-31', [[5, '100', '0'], [8, '0', '100']], [], $this->by);
        $this->entry('2026-04-10', [[8, '130', '0'], [1, '0', '130']], [], $this->by);
        $row = fn () => TaxPage::of($this->owner, $e, '2026-06')['rows'][0];
        $this->assertSame('-30.000', (string) $row()['periods'][0]['left']->toScale(3));
        $say('refunded', '30', '2026-05-20');
        $this->entry('2026-05-20', [[1, '30', '0'], [8, '0', '30']], [], $this->by);
        $this->assertTrue($row()['periods'][0]['left']->isZero());
        $this->assertSame([[], '0.000', '0.000'], [$row()['ledger']['why'], (string) $row()['ledger']['ledger']->toScale(3), (string) $row()['ledger']['gap']->toScale(3)]);
        $this->assertStringContainsString('مكتوبةٌ من قبل', $this->refused(fn () => $say('refunded', '30.000', '2026-05-20')));
    }

    /** خطأٌ في حقلٍ لا يمحو ما كُتب في غيره، ولا يملأ نموذجَ ضريبةٍ أخرى */
    public function test_a_refused_tax_form_keeps_what_was_typed(): void
    {
        $this->bootBooks();
        foreach ([EntityScope::FEATURE, TaxDesk::FEATURE] as $f) CompanyFeatures::set($this->owner, $f, (string) $this->sub->id, true, 'تجربة');
        $e = $this->entity['sub'];
        [$one] = [TaxDesk::open($this->owner, $e, ['name' => 'الدخل', 'currency' => 'KWD'], []), TaxDesk::open($this->owner, $e, ['name' => 'المضافة', 'currency' => 'KWD'], [])];
        $at = '/entity-taxes?entity=' . $e->id;
        $html = (string) $this->actingAs($this->owner)->from($at)->followingRedirects()->post('/entity-taxes/' . $e->id, ['do' => 'record', 'tax' => (string) $one->id, 'kind' => 'paid', 'from' => '2026-01-01', 'to' => '2025-01-01', 'on' => '2026-04-20', 'amount' => '654.321', 'source' => 'إيصال 998877'])->assertOk()->getContent();
        $this->assertSame([1, 1, 1], [substr_count($html, 'value="654.321"'), substr_count($html, 'value="إيصال 998877"'), substr_count($html, 'name="on" required value="2026-04-20"')]);
    }

    /** من حُجبت عنه الضريبةُ لا يعرف رصيداً ولا فرقَه ولا لمن هو؛ ومن يراها يراه */
    public function test_the_hidden_balance_leaves_no_trace_beside_what_is_seen(): void
    {
        $this->bootBooks();
        foreach ([$this->head, $this->sub] as $c) foreach ([EntityScope::FEATURE, Arrangements::FEATURE] as $f) CompanyFeatures::set($this->owner, $f, (string) $c->id, true, 'تجربة');
        $this->identified($this->owner);
        $this->account(9, '2310', 'ضريبةُ المبيعات', 'liability_current', $this->of);
        $this->entry('2026-06-15', [[2, '654321', '0', ['partner_odoo_id' => 20]], [9, '0', '654321']], [], $this->of);
        $at = '/intercompany?from=2026-06&to=2026-06&company=' . $this->head->id;
        $html = (string) $this->actingAs($this->member(null, [], ['field_rules' => ['fin' => ['tax' => 'hide']]]))->get($at)->assertOk()->assertSee('120.000')->assertSee('الأرصدةُ بينها لا تُعرض لك')->assertDontSee('رصيدُ كلٍّ منهما')->getContent();
        self::assertMaskedValueAbsent('654', $html);
        $this->actingAs($this->member())->get($at)->assertOk()->assertSee('654,441.000')->assertSee('رصيدُ كلٍّ منهما');
    }

    /** القيدُ الذي خرج مع شركته يراه من يصلها ويُقال له، ولا يراه غيرُه */
    public function test_an_entry_that_left_is_explained_only_to_who_reaches_its_company(): void
    {
        $this->bootBooks();
        $m = $this->joined($this->group, $this->stranger, '2026-01-01');
        $this->ready($this->owner);
        Entries::write($this->owner, $this->group, ['kind' => 'other', 'title' => 'قسمةٌ على ثلاث', 'note' => 'x', 'standing' => 1, 'lines' => [['line' => 'asset_cash', 'company' => (string) $this->head->id, 'debit' => '3'], ['line' => 'asset_cash', 'company' => (string) $this->sub->id, 'credit' => '1'], ['line' => 'asset_cash', 'company' => (string) $this->stranger->id, 'credit' => '2']]],
            [(string) $this->head->id, (string) $this->sub->id, (string) $this->stranger->id], ['2026-01-01', '2026-01-31']);
        $m->update(['to_day' => '2026-03-31', 'ended_at' => now(), 'ended_by' => $this->owner->id, 'end_reason' => 'بيعت']);
        // بقي طرفان منه معاً: لا يُسقَط ولا يُسمّى
        $why = implode('|', self::why($this->built()));
        $this->assertStringContainsString('عن أكثرَ من شركتين', $why);
        $this->assertStringNotContainsString('قسمةٌ على ثلاث', $why);
        $at = '/company-groups/' . $this->group->id . '/entries?from=2026-06&to=2026-06';
        $this->actingAs($this->owner)->get($at)->assertOk()->assertSee('قسمةٌ على ثلاث')->assertSee('فيه شركةٌ ليست في هذه الفترة');
        $this->actingAs($this->member())->get($at)->assertForbidden()->assertDontSee('قسمةٌ على ثلاث')->assertDontSee('الغريبة');   // ملّاكُ من خرجت ليسوا له
    }

    /** تبدّلُ الملّاك لا يعرفه من لا يراهم، ولو كملاحظةٍ بجانب القوائم */
    public function test_a_change_of_owners_is_not_noted_to_who_does_not_see_them(): void
    {
        $this->bootBooks();
        DB::table('legal_entity_facts')->where('legal_entity_id', $this->entity['sub']->id)->update(['effective_to' => '2026-06-20 00:00:00']);
        $this->owns($this->entity['sub'], 'القابضة', '60', $this->entity['head'], [], '2026-06-21');
        $this->owns($this->entity['sub'], 'شريك', '40', null, [], '2026-06-21');
        $this->ready($this->owner);
        Entries::write($this->owner, $this->group, ['kind' => 'unrealised', 'title' => 'بضاعة', 'note' => 'x', 'lines' => [['line' => 'income', 'company' => (string) $this->sub->id, 'debit' => '10'], ['line' => 'asset_receivable', 'company' => (string) $this->sub->id, 'credit' => '10']]], [(string) $this->head->id, (string) $this->sub->id], ['2026-06-01', '2026-06-30']);
        $c = $this->built();
        // حتى العشرين −100 + 200 = 100 بـ٢٠٪، والقيدُ بحصّة آخر يوم: −10 بـ٤٠٪
        $this->assertSame(['16.000', '236.000'], [$c['minority']['profit'], $c['minority']['equity']]);
        $this->assertSame(['80', '60'], array_column(collect($c['members'])->firstWhere('company', (string) $this->sub->id)['shares'], 'percent'));
        $page = fn (User $u) => StatementPage::live($u, $this->group->fresh(), '2026-06-01', '2026-06-30')['c']['notes'];
        $this->assertCount(1, $page($this->member()));
        $this->assertSame([], $page($this->member(null, ['companies' => ['v' => 1, 'groupView' => 1, 'lawView' => 1]])));
        $at = '/company-groups/' . $this->group->id . '/statement?from=2026-06&to=2026-06';
        $this->actingAs($this->member(null, ['companies' => ['v' => 1, 'groupView' => 1, 'lawView' => 1]]))->get($at)->assertOk()->assertDontSee('تغيّرت حصّةُ')->assertDontSee('2026-06-20');
        $this->actingAs($this->member())->get($at)->assertOk()->assertSee('تغيّرت حصّةُ')->assertSee('2026-06-20');
    }

    public function test_the_advice_after_an_exit_leads_to_complete_statements(): void
    {
        $this->bootBooks();
        $this->ready($this->owner);
        $this->joined($this->group, $this->stranger, '2026-05-01', '2026-05-31');
        $why = implode('|', self::why($this->built('2026-05-01', '2026-06-30')));
        $this->assertStringContainsString('حتى شهر 2026-05، أو من شهر 2026-06', $why);
        $this->assertSame([], self::why($this->built('2026-06-01', '2026-06-30')));
        $this->assertStringNotContainsString('خرجت', implode('|', self::why($this->built('2026-05-01', '2026-05-31'))));
        $this->assertNotSame([], Groups::members($this->group, '2026-05-01', '2026-05-31')->all());
    }
}
