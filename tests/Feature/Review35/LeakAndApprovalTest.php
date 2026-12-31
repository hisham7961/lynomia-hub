<?php

namespace Tests\Feature\Review35;

use App\Models\Group\CompanyGroupMember;
use App\Support\Group\Arrangements;
use App\Support\Group\Runs;
use App\Support\Group\Setups;
use App\Support\Law\EntityScope;
use App\Support\Platform\CompanyFeatures;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** من يصل ومن لا يصل، ومن يعتمد ما كتبه */
class LeakAndApprovalTest extends TestCase
{
    use ReviewWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootBooks();
    }

    /** ج خرجت في مارس وبقي قيدُها القائم. من يصل إلى أ وب وحدَهما يقرأ قوائمَ يونيو، فلا يعرف ج */
    public function test_a_member_that_left_is_not_named_by_its_entry_to_who_does_not_reach_it(): void
    {
        $m = $this->joined($this->group, $this->stranger, '2026-01-01');
        $this->ready($this->owner);
        \App\Support\Group\Entries::write($this->owner, $this->group, ['kind' => 'investment', 'title' => 'قيدُ حصّة', 'standing' => 1, 'subject' => (string) $this->stranger->id, 'note' => 'عقد',
            'lines' => [['line' => 'equity', 'company' => (string) $this->stranger->id, 'debit' => '654.321'], ['line' => 'asset_non_current', 'company' => (string) $this->head->id, 'credit' => '654.321']]],
            [(string) $this->head->id, (string) $this->sub->id, (string) $this->stranger->id], ['2026-01-01', '2026-01-31']);
        $m->update(['to_day' => '2026-03-31', 'ended_at' => now(), 'ended_by' => $this->owner->id, 'end_reason' => 'بيعت']);
        $u = $this->member();
        $this->actingAs($u)->get('/company-groups/' . $this->group->id . '?day=2026-02-15')->assertNotFound();   // لا يصل إلى أيّامها
        $page = $this->actingAs($u)->get('/company-groups/' . $this->group->id . '/statement?from=2026-06&to=2026-06')->assertOk();
        $page->assertDontSee('الغريبة')->assertDontSee('654.321');
    }

    /** وبعد خروجها لا تكتمل قوائمُ الشهر التالي إلا بسحب القيد، وسحبُه ينقض ما قبل خروجها */
    public function test_a_standing_entry_ends_with_its_company(): void
    {
        $f = [$a, $b, $c] = [$this->firm('أمّ خالد'), $this->firm('نخيل'), $this->firm('جبال')];
        foreach ([$b, $c] as $x) $this->owns($x[2], 'كيان أمّ خالد', '100', $a[2]);
        $g = $this->grouped('ساحل', $a[0], [$b[0], $c[0]]);
        $this->book($a, '2026-01-02', [[1, '600', '0'], [7, '100', '0'], [6, '0', '700']]);
        foreach ([$b, $c] as $x) $this->book($x, '2026-01-02', [[1, '100', '0'], [6, '0', '100']]);
        $this->policy($g, $f);
        Setups::save($this->owner, $g, ['currency' => 'KWD', 'flow_rate' => 'average', 'equity_rate' => 'joined', 'basis' => 'س', 'investments' => [(string) $c[0]->id => 'carried'], 'seen' => '1'], [], [(string) $b[0]->id, (string) $c[0]->id]);
        $this->groupEntry('investment', [['equity', $c[0], '100', '0'], ['asset_non_current', $a[0], '0', '100']], $f, ['2026-01-01', '2026-01-31'], true, $c[0]);
        CompanyGroupMember::query()->where('group_id', $g->id)->where('company_id', $c[0]->id)->firstOrFail()->update(['to_day' => '2026-04-30']);
        $this->assertSame([], self::why($this->built('2026-04-01', '2026-04-30')));
        $this->assertSame([], self::why($this->built('2026-06-01', '2026-06-30')));
    }

    /** من وضع الحسابات في بنودها واختار الأسعار كتب نصفَ القوائم. أيعتمدها؟ */
    public function test_who_wrote_the_policies_and_mapping_does_not_approve_alone(): void
    {
        $maker = $this->member();
        $signer = $this->member(null, ['approvals' => ['v' => 1, 'e' => 1]], ['flags' => ['approve' => 1]]);
        $this->ready($maker);
        $this->settle($signer, ['flow_rate' => 'closing', 'equity_rate' => 'closing']);
        $r = $this->submitted($maker);
        $this->expectException(HttpException::class);
        Runs::decide($signer, (string) $r->id, 'approve', $r->hash, null);
    }

    /** الضريبةُ محجوبةٌ عنه: فاتورةٌ 120 قبل الضريبة وذمّتُها 126، فالضريبةُ 6 بالطرح في الصفّ نفسِه */
    public function test_a_hidden_tax_is_not_read_by_subtraction_from_dealings(): void
    {
        foreach ([$this->head, $this->sub] as $c) foreach ([EntityScope::FEATURE, Arrangements::FEATURE] as $f) CompanyFeatures::set($this->owner, $f, (string) $c->id, true, 'تجربة');
        $this->identified($this->owner);
        $this->account(9, '2310', 'ضريبةُ المبيعات', 'liability_current', $this->of);
        $this->entry('2026-06-15', [[2, '6', '0', ['partner_odoo_id' => 20]], [9, '0', '6']], [], $this->of);
        $u = $this->member(null, [], ['field_rules' => ['fin' => ['tax' => 'hide']]]);
        $p = $this->actingAs($u)->get('/intercompany?from=2026-06&to=2026-06&company=' . $this->head->id)->assertOk();
        $html = (string) $p->getContent();
        $this->assertFalse(str_contains($html, '120.000') && str_contains($html, '126.000'), 'الإيرادُ 120 والرصيدُ 126 معاً');
    }
}
