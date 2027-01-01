<?php

namespace Tests\Feature\Review42;

use App\Models\Company;
use App\Models\Strategy\CapitalOption;
use App\Models\User;
use App\Support\Insights\Strategy\Capital\CapitalBook;
use App\Support\Insights\Strategy\Capital\CapitalDesk;
use App\Support\Insights\Strategy\Capital\CapitalTies;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Group\ConsolidationFixture;
use Tests\TestCase;

/** مراجعةُ الدفعة 42: صلاتُ الخيارات */
class CapitalTest extends TestCase
{
    use ConsolidationFixture;

    private const WITH = ['okrs' => ['v' => 1, 'e' => 1], 'projects' => ['v' => 1, 'fieldsec' => 1], 'ideas' => ['v' => 1]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootBooks();
        foreach ([$this->head, $this->sub, $this->stranger] as $c) CompanyFeatures::set($this->owner, SectionAccess::GROUP, (string) $c->id, true, 'تجربة');
    }

    private function option(string $title, string $need, ?string $back, ?Company $c = null, string $cur = 'KWD', ?User $by = null): CapitalOption
    {
        return CapitalDesk::write($by ?? $this->owner, (string) ($c ?? $this->head)->id, ['act' => 'start', 'title' => $title, 'need' => $need, 'yearly_return' => $back, 'currency' => $cur, 'basis' => 'estimated', 'source' => 'س']);
    }

    private function tie(CapitalOption $a, CapitalOption $b, string $kind): void
    {
        CapitalTies::tie($this->owner, (string) $a->id, (string) $b->id, $kind, null);
    }

    private function decider(): User
    {
        return $this->member(null, self::WITH, ['flags' => ['approve' => 1]]);
    }

    private function seen(CapitalOption $o): string
    {
        return CapitalTies::print($o, CapitalTies::of([(string) $this->head->id, (string) $this->sub->id, (string) $this->stranger->id]));
    }

    /** @return array<string, ?bool> */
    private function fits(string $available): array
    {
        $o = CapitalBook::of($this->owner, $available, 'KWD')['order'];

        return collect($o['rows'])->mapWithKeys(fn ($r) => [$r['option']->title => $r['fits']])->all() + ['total' => $o['total'], 'left' => $o['left']];
    }

    /** الخطُّ يلزمه المخزن، والمخزنُ مكتوبٌ مرّتين وأُخذ بأحدهما: فما يلزم الخطَّ حاصل، والمتاحُ 200 يسع الخطَّ بـ100 */
    public function test_what_it_needs_was_taken_under_its_other_name(): void
    {
        $line = $this->option('خط', '100', '100');
        $store = $this->option('مخزن', '50', '10');
        $again = $this->option('مخزن ثانيةً', '50', '10', $this->sub);
        $this->tie($line, $store, 'needs');
        $this->tie($store, $again, 'same');
        $this->assertSame(['خط' => true, 'total' => '150.000', 'left' => '50.000'], array_intersect_key($this->fits('200'), ['خط' => 1, 'total' => 1, 'left' => 1]));
        CapitalDesk::close($this->decider(), (string) $again->id, 'taken', 'نعم', $this->seen($again));
        $f = $this->fits('200');
        $this->assertSame('100.000', $f['total']);
        $this->assertTrue($f['خط'], 'أُخذ بالمخزن فعلاً، فلا شيءَ ينقص الخط');
    }

    public function test_cycles_and_contradictions_end(): void
    {
        [$a, $b, $c] = [$this->option('أ', '10', '10'), $this->option('ب', '20', '10'), $this->option('ج', '30', '10')];
        $this->tie($a, $b, 'needs');
        $this->tie($b, $c, 'needs');
        $this->tie($c, $a, 'needs');
        $this->assertSame(['أ' => true, 'ب' => true, 'ج' => true, 'total' => '60.000', 'left' => '0.000'], $this->fits('60'));
        $this->assertSame(['أ' => false, 'ب' => false, 'ج' => false, 'total' => '60.000', 'left' => '59.000'], $this->fits('59'));
        $d = $this->option('د', '5', '1');
        $this->tie($a, $d, 'either');
        $this->tie($c, $d, 'needs');       // يلزمه بديلُ ما يلزمه: لا يُؤخذ أبداً
        $f = $this->fits('900');
        $this->assertSame([false, false, false, true, null], [$f['أ'], $f['ب'], $f['ج'], $f['د'], $f['total']]);
    }

    /** أ = ب = ج شيءٌ واحد، بعملتين تتساويان: 100 د.ك و325 دولاراً بسعر 1/3.25 */
    public function test_one_thing_in_two_currencies(): void
    {
        $a = $this->option('أ', '100', '100');
        $b = $this->option('ب', '100', '100', $this->sub);
        $u = $this->option('ج', '325', '10', $this->sub, 'USD');
        $this->tie($a, $b, 'same');
        $this->assertSame([true, true, null, null], [$this->fits('100')['أ'], $this->fits('100')['ب'], $this->fits('100')['ج'], $this->fits('100')['total']]);
        $this->tie($b, $u, 'same');
        $this->assertNull($this->fits('900')['total']);   // لا سعرَ صرف: لا مجموع
    }

    /** ما قُرّر فيه لا يُعدَّل بعده */
    public function test_a_decided_option_cannot_be_rewritten_and_a_rewrite_needs_a_new_word(): void
    {
        $w = $this->decider();
        $a = $this->option('أ', '100', '50', null, 'KWD', $w);
        $b = $this->option('ب', '90', '50');
        $this->tie($a, $b, 'either');
        $seen = $this->seen($b);
        $new = CapitalDesk::rewrite($w, (string) $a->id, ['act' => 'start', 'title' => 'أ', 'need' => '9000', 'yearly_return' => '50', 'currency' => 'KWD', 'basis' => 'estimated', 'source' => 'س']);
        try {
            CapitalDesk::close($w, (string) $b->id, 'taken', 'نعم', $seen);
            $this->fail('قُرّر في «ب» وبديلُه تبدّل من 100 إلى 9000 بعد أن فُتحت الصفحة');
        } catch (\Illuminate\Validation\ValidationException) {
        }
        $this->assertSame('open', $new->state === CapitalOption::OPEN ? 'open' : $new->state);
    }

    public function test_the_audit_of_one_company_never_names_the_others_option(): void
    {
        $a = $this->option('مخزن', '100', '50');
        $z = $this->option('سرُّ المصنع', '654321', '5', $this->sub);
        CapitalTies::tie($this->owner, (string) $a->id, (string) $z->id, 'needs', 'لأن سرَّ المصنع يلزمه');
        $w = CapitalDesk::rewrite($this->owner, (string) $a->id, ['act' => 'start', 'title' => 'مخزنٌ أكبر', 'need' => '200', 'yearly_return' => '50', 'currency' => 'KWD', 'basis' => 'estimated', 'source' => 'س']);
        $one = $this->member([$this->head], self::WITH, ['flags' => ['approve' => 1]]);
        $json = json_encode(DB::table('audits')->where('company_id', $this->head->id)->get(), JSON_UNESCAPED_UNICODE);
        foreach ([(string) $z->id, 'سرُّ المصنع', '654321'] as $no) $this->assertStringNotContainsString($no, $json);
        $html = $this->actingAs($one)->get('/capital?available=500')->assertOk()->getContent();
        foreach ([(string) $z->id, 'سرُّ المصنع', 'سرَّ المصنع', '654321'] as $no) $this->assertStringNotContainsString($no, $html);
        $this->assertNotNull($w->id);
    }
}
