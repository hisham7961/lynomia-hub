<?php

namespace Tests\Feature\Group;

use App\Models\Group\Arrangement;
use App\Models\User;
use App\Support\Group\Arrangements;
use App\Support\Group\Dealings;
use App\Support\Law\EntityScope;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** E-072: الاتفاقُ لمن يصل إلى طرفيه وحدَه، وبجانبه ما في دفتر كلٍّ منهما. والأرقامُ من `ConsolidationFixture` */
class IntercompanyTest extends TestCase
{
    use ConsolidationFixture;

    private User $u;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootBooks();
        foreach ([$this->head, $this->sub, $this->stranger] as $c) foreach ([EntityScope::FEATURE, Arrangements::FEATURE] as $f) CompanyFeatures::set($this->owner, $f, (string) $c->id, true, 'تجربة');
        $this->u = $this->member();
    }

    /** القابضةُ تقدّم خدمةً للمصنع @param array<string, mixed> $with */
    private function agreed(array $with = []): Arrangement
    {
        return Arrangements::write($this->owner, $with + ['provider' => (string) $this->head->id, 'receiver' => (string) $this->sub->id, 'kind' => 'services', 'title' => 'إدارةٌ مشتركة', 'starts' => '2026-01-01', 'price_kind' => 'cost_plus', 'price_basis' => 'كلفةُ الموظفين موزّعةً على الوقت', 'amount' => '654321.000', 'currency' => 'KWD', 'per' => 'month']);
    }

    /** @return array<string, mixed> صفُّ ما تقدّمه القابضةُ للمصنع */
    private function row(string $from = '2026-06-01', string $to = '2026-06-30'): array
    {
        $mine = Arrangements::reach($this->u);
        $rows = Arrangements::query($mine)->orderBy('id')->get()->toBase();

        return collect(Dealings::of($this->u, (string) $this->head->id, $mine, $rows, $from, $to)['pairs'])->firstWhere('provider', (string) $this->head->id);
    }

    private function says(array $row): string
    {
        return implode(' | ', array_column($row['says'], 1));
    }

    public function test_who_may_not_combine_companies_is_told_so(): void
    {
        $this->agreed();
        $u = $this->member(null, [], ['flags' => ['combine' => 0]]);
        $this->assertSame([], Arrangements::reach($u));
        $this->actingAs($u)->withSession(['hub.company' => (string) $this->head->id])->get('/intercompany')->assertForbidden()->assertSee(\App\Support\Group\Groups::ONE)->assertDontSee('إدارةٌ مشتركة');
    }

    public function test_only_who_reaches_both_sides_reads_an_arrangement(): void
    {
        $x = $this->agreed();
        $see = fn (User $u) => $this->actingAs($u)->get('/intercompany?company=' . $this->head->id);
        $see($this->u)->assertOk()->assertSee('إدارةٌ مشتركة')->assertSee('654,321.000');
        foreach ([[$this->head], [$this->sub], [$this->head, $this->stranger]] as $some) {
            $see($u = $this->member($some))->assertOk()->assertDontSee('إدارةٌ مشتركة')->assertDontSee('المصنع')->assertDontSee('654,321');
            $this->actingAs($u)->post("/intercompany/{$x->id}", ['do' => 'withdraw', 'reason' => 'x'])->assertNotFound();
        }
        $see($this->member(null, ['companies' => ['v' => 1]]))->assertForbidden();
        $see($this->member(null, ['contracts' => ['v' => 1, 'fieldsec' => 1]], ['field_rules' => ['contracts' => ['value' => 'hide']]]))->assertOk()->assertSee('مبلغٌ محجوبٌ عن دورك')->assertDontSee('654,321');
        CompanyFeatures::set($this->owner, Arrangements::FEATURE, (string) $this->sub->id, false, 'تجربة');
        $see($this->u)->assertOk()->assertDontSee('إدارةٌ مشتركة')->assertDontSee('654,321');
        $see($this->owner)->assertDontSee('إدارةٌ مشتركة');
    }

    public function test_the_books_are_for_who_reads_books(): void
    {
        $this->identified($this->owner);
        $this->agreed();
        $this->actingAs($this->u)->get('/intercompany?from=2026-06&to=2026-06&company=' . $this->head->id)->assertSee('120.000')->assertSee('الدفتران لا يتّفقان');
        $page = $this->actingAs($this->member(null, ['fin' => [], 'entries' => []]))->get('/intercompany?from=2026-06&to=2026-06&company=' . $this->head->id)->assertOk();
        $page->assertSee('إدارةٌ مشتركة')->assertDontSee('120.000')->assertDontSee('الدفتران لا يتّفقان');
    }

    public function test_what_is_not_known_is_not_zero(): void
    {
        $this->agreed();
        $row = $this->row();
        $this->assertNull($row['income']['amount']);
        $this->assertSame('لم تُعرف جهةُ اتصال الأخرى في دفترها', $row['income']['why']);
        $this->assertSame('', $this->says($row));
    }

    public function test_dealings_are_put_beside_what_was_agreed(): void
    {
        $this->identified($this->owner);
        $row = $this->row();
        $this->assertSame(['120.000000', '100.000000', '120.000000'], array_map(fn ($k) => (string) $row[$k]['amount']->toScale(6), ['income', 'expense', 'owed']));
        $this->assertSame('تعاملٌ في الدفاتر بلا اتفاقٍ مكتوب | الدفتران لا يتّفقان: الفرق 20.000 د.ك | رصيدُ كلٍّ منهما عند الأخرى لا يتّفق: الفرق 20.000 د.ك', $this->says($row));

        $x = $this->agreed(['amount' => '60']);
        $this->assertStringContainsString('المتّفقُ عليه للفترة 60.000 د.ك، وفي دفتر من يقدّم 120.000 د.ك', $this->says($this->row()));
        $this->assertStringContainsString('إيرادُ من يقدّم هو المتّفقُ عليه للفترة', $this->says($this->row('2026-05-01', '2026-06-30')));
        // انتهى في وسط الشهر: لا يُقدَّر نصفُه
        Arrangements::act($this->owner, (string) $x->id, 'end', ['ends' => '2026-06-15', 'reason' => 'انتقلت الإدارة']);
        $this->assertStringContainsString('لا تقع على أشهرٍ كاملة', $this->says($this->row()));
        // والعملةُ الأخرى لا تُقارن
        Arrangements::act($this->owner, (string) $x->id, 'withdraw', ['reason' => 'خطأ']);
        $this->agreed(['amount' => '60', 'currency' => 'USD']);
        $this->assertStringContainsString('بعملةٍ غيرِ عملة الدفتر', $this->says($this->row()));
    }

    public function test_a_yearly_amount_waits_for_a_whole_year(): void
    {
        $this->identified($this->owner);
        $this->agreed(['starts' => '2025-01-01', 'amount' => '120', 'per' => 'year']);
        $this->assertStringContainsString('لا تقع على سنةٍ كاملة', $this->says($this->row()));
        $this->assertStringContainsString('هو المتّفقُ عليه', $this->says($this->row('2025-07-01', '2026-06-30')));
    }

    public function test_the_terms_stay_as_written(): void
    {
        $x = $this->agreed(['ends' => '2026-12-31']);
        $try = function (callable $do): array {
            try {
                $do();
            } catch (ValidationException $e) {
                return array_keys($e->errors());
            }

            return [];
        };
        $this->assertSame(['receiver'], $try(fn () => $this->agreed(['receiver' => (string) $this->head->id])));
        $this->assertSame(['ends'], $try(fn () => $this->agreed(['ends' => '2025-12-31'])));
        $this->assertSame(['amount'], $try(fn () => $this->agreed(['amount' => '1.2345'])));
        $this->assertSame(['price_basis'], $try(fn () => $this->agreed(['price_basis' => ''])));
        $this->assertSame(['document'], $try(fn () => $this->agreed(['document' => 'x'])));
        $this->assertSame(['ends'], $try(fn () => Arrangements::act($this->owner, (string) $x->id, 'end', ['ends' => '2027-01-31', 'reason' => 'تمديد'])));
        $this->actingAs($this->member(null, ['companies' => ['v' => 1, 'lawView' => 1]]))->post('/intercompany', [])->assertForbidden();
        $this->expectException(\LogicException::class);
        $x->update(['amount' => '1']);
    }
}
