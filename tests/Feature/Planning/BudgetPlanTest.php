<?php

namespace Tests\Feature\Planning;

use App\Models\AuditEntry;
use App\Models\Budget;
use App\Models\BudgetVersion;
use App\Models\User;
use App\Support\Metrics\Planning\Basis;
use App\Support\Metrics\Planning\BudgetPlan;
use App\Support\Metrics\Planning\BudgetReading;
use App\Support\Metrics\Planning\CashFloor;
use App\Support\Metrics\Planning\Track;
use App\Support\Platform\TwoPeople;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class BudgetPlanTest extends PlanningCase
{
    /** @return array<string, array{amount: string, quantity: ?string}> */
    private static function twelve(string $amount, ?string $quantity = null, array $x = []): array
    {
        return array_replace(array_fill_keys(BudgetPlan::months('2026-01'), ['amount' => $amount, 'quantity' => $quantity]), $x);
    }

    private function write(User $u, array $rows, string $basis = Basis::SALES): Budget
    {
        return Budget::findOrFail(BudgetPlan::save($u, $this->co->id, $basis, '2026-01', 'KWD', $rows, null)->budget_id);
    }

    private function approve(User $by, Budget $b): void
    {
        BudgetPlan::approve($by, $b, ($v = BudgetPlan::open($b)) === null ? 'x' : BudgetPlan::fingerprint($b, $v));
    }

    private function approver(): User
    {
        return $this->planner(null, ['approve' => 1]);
    }

    private function refused(callable $do, string $why): void
    {
        try {
            $do();
        } catch (ValidationException|HttpException $e) {
            $this->assertStringContainsString($why, $e instanceof ValidationException ? implode(' ', array_merge(...array_values($e->errors()))) : $e->getMessage());

            return;
        }
        $this->fail('قُبل ما كان يُرفض: ' . $why);
    }

    public function test_a_version_is_approved_by_someone_else_on_exactly_what_they_saw(): void
    {
        [$writer, $other] = [$this->approver(), $this->approver()];
        $b = $this->write($writer, self::twelve('1000'));
        $this->assertSame(['مسودة', '0.000', []], [$b->status, $b->amount, BudgetPlan::inForce($b)]);
        $this->refused(fn () => $this->approve($other, $b), 'لا نسخةَ تنتظر');
        BudgetPlan::submit($writer, $b);
        $this->refused(fn () => $this->approve($writer, $b), TwoPeople::WHY);
        $this->refused(fn () => $this->approve($this->planner(), $b), 'لا تملك اعتماد');

        $seen = BudgetPlan::fingerprint($b, BudgetPlan::open($b));
        $this->write($writer, self::twelve('1000', null, ['2026-12' => ['amount' => '9000']]));
        $this->assertSame(BudgetVersion::DRAFT, BudgetPlan::open($b)->state, 'التعديلُ يُسقط الإرسال');
        BudgetPlan::submit($writer, $b);
        $this->refused(fn () => BudgetPlan::approve($other, $b, $seen), 'تبدّلت الموازنة');
        $this->approve($other, $b);
        $b->refresh();
        $this->assertSame(['نشطة', '20000.000'], [$b->status, $b->amount]);
        $this->assertSame(1, AuditEntry::where('action', BudgetPlan::AUDIT_APPROVE)->where('record_id', $b->id)->count());
        $this->refused(fn () => $this->approve($other, $b), 'لا نسخةَ تنتظر');
    }

    /** لو حُذف شرطُ «ليس ممّن كتبها» لاعتمدها من عدّل سطراً فيها بعد غيره */
    public function test_whoever_touched_the_draft_cannot_approve_it_but_the_owner_may_and_it_is_written_down(): void
    {
        [$writer, $helper] = [$this->planner(), $this->approver()];
        $b = $this->write($writer, self::twelve('1000'));
        $this->write($helper, self::twelve('1001'));
        BudgetPlan::submit($writer, $b);
        $this->refused(fn () => $this->approve($helper, $b), TwoPeople::WHY);
        $this->write($this->owner, self::twelve('1002'));
        BudgetPlan::submit($this->owner, $b);
        $this->approve($this->owner, $b);
        $this->assertSame(1, AuditEntry::where('action', TwoPeople::AUDIT_OWNER_SELF)->where('record_id', $b->id)->count());
    }

    public function test_a_later_version_holds_from_its_month_and_the_past_keeps_what_was_in_force(): void
    {
        [$writer, $other] = [$this->planner(), $this->approver()];
        $b = $this->write($writer, self::twelve('1000'));
        BudgetPlan::submit($writer, $b);
        $this->approve($other, $b);
        $this->write($writer, self::twelve('500'));
        $this->assertSame('1000', (string) BudgetPlan::inForce($b)['2026-10']['amount']->toScale(0), 'المسودةُ لا تسري');
        BudgetPlan::submit($writer, $b);
        $this->approve($other, $b);
        $now = BudgetPlan::inForce($b);
        $this->assertSame([1, 1, 2, 2], array_map(fn ($m) => $now[$m]['version'], ['2026-01', '2026-08', '2026-09', '2026-12']));
        $this->assertSame('10000.000', $b->refresh()->amount);   // 8 × 1000 + 4 × 500
        $this->expectException(\LogicException::class);
        BudgetVersion::where('budget_id', $b->id)->orderBy('number')->first()->update(['note' => 'x']);
    }

    /** النموذجُ العامّ والاستيرادُ واستعادةُ نسخةٍ أبوابٌ إلى المبلغ بلا معتمِد */
    public function test_no_other_door_writes_the_amount_and_ordinary_budgets_are_untouched(): void
    {
        $plain = Budget::create(['name' => 'تسويق', 'scope' => 'شركة', 'company_id' => $this->co->id, 'amount' => '500', 'currency' => 'د.ك', 'status' => 'نشطة', 'date_from' => '2026-01-01', 'date_to' => '2026-12-31']);
        DB::table('fin_documents')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'kind' => 'مصروف', 'company_id' => $this->co->id, 'date' => '2026-03-01', 'total' => '125', 'currency' => 'د.ك', 'state' => 'مدفوعة', 'version' => 1, 'archived' => false, 'created_at' => now(), 'updated_at' => now()]);
        $was = hub_budget_actual($plain);
        $kpi = fn (string $agg) => hub_kpi_metric(['module' => 'budgets', 'agg' => $agg, 'col' => 'amount', 'st' => 'نشطة'], $this->owner);
        $this->assertSame([500.0, 500.0, 1.0], [$kpi('sum'), $kpi('avg'), $kpi('count')]);
        $writer = $this->planner();
        $b = $this->write($writer, self::twelve('1000'));
        foreach (['amount' => '9', 'company_id' => null, 'currency' => 'دولار', 'date_to' => '2027-01-31'] as $k => $v) $this->refused(fn () => Budget::findOrFail($b->id)->update([$k => $v]), 'موازنةُ مؤشّر');
        $this->refused(fn () => Budget::findOrFail($b->id)->update(['status' => 'نشطة']), 'لم تُعتمد لهذه الموازنة نسخةٌ بعد');   // تبدّل النصّ: صار يقول ما ينقصها، والمنعُ كما كان
        Budget::findOrFail($b->id)->update(['notes' => 'ملاحظة', 'alert_pct' => 80]);
        $plain->update(['amount' => '600', 'status' => 'مسودة']);
        $this->assertSame($was['spent'], hub_budget_actual($plain->refresh())['spent']);
        $plain->update(['amount' => '500', 'status' => 'نشطة']);
        BudgetPlan::submit($writer, $b->refresh());
        $this->approve($this->owner, $b);
        $this->assertSame([500.0, 500.0, 2.0], [$kpi('sum'), $kpi('avg'), $kpi('count')]);   // هدفُ مبيعاتٍ لا يُجمع على سقوف الإنفاق

        $b->refresh()->delete();
        $again = $this->write($writer, self::twelve('7'));
        $this->assertNotSame($b->id, $again->id);
        $this->refused(fn () => Budget::withTrashed()->findOrFail($b->id)->restore(), 'كُتبت موازنةٌ أخرى');
    }

    /** نسخةُ الأمس على قاعدةٍ تبدّلت بعدها: مسودةٌ حُفظت ثانيةً، وموازنةٌ حُذفت وكُتبت غيرُها. تُستعاد كلُّها، والنافذةُ اليوم تبقى نافذة */
    public function test_a_backup_comes_back_over_a_changed_database(): void
    {
        $u = $this->planner();
        $approved = function (string $amount) use ($u): Budget {
            $b = $this->write($u, self::twelve($amount));
            BudgetPlan::submit($u, $b);
            $this->approve($this->owner, $b);

            return $b;
        };
        $old = $approved('1000');
        $draft = $this->write($u, self::twelve('50'), Basis::EXPENSE);
        $had = glob(storage_path('app/backups/hub-*')) ?: [];
        $this->artisan('hub:backup')->assertExitCode(0);
        $files = array_values(array_diff(glob(storage_path('app/backups/hub-*')) ?: [], $had));
        try {
            $this->write($u, self::twelve('60'), Basis::EXPENSE);
            $old->delete();
            $new = $approved('7');
            $this->artisan('hub:import', ['file' => $files[0]])->expectsOutputToContain('عادت إلى المحذوفات')->assertExitCode(0);
        } finally {
            array_map('unlink', $files);
        }
        $this->assertSame('600.000', BudgetPlan::total(BudgetPlan::rows(BudgetPlan::open($draft))));
        $find = fn () => BudgetPlan::find($this->co->id, Basis::SALES, '2026-01')?->id;
        $this->assertSame([$new->id, true], [$find(), Budget::withTrashed()->findOrFail($old->id)->trashed()]);
        $new->delete();
        Budget::withTrashed()->findOrFail($old->id)->restore();
        $this->assertSame($old->id, $find());
    }

    /** قيدُ التدقيق بشركة الموازنة لا بالمختارة في الشريط، وفي حدِّ النقد ما كان وما صار، وبلا رابطٍ إلى سجلٍّ ليس له */
    public function test_audit_entries_carry_their_company_and_the_name_of_the_field(): void
    {
        $this->story('5000');
        $other = $this->company('شركة باء');
        $this->withSession(['hub.company' => $other->id])->actingAs($this->owner);
        $k = ['company' => $this->co->id, 'basis' => Basis::SALES, 'year' => '2026-01'];
        $seen = fn () => ['seen' => BudgetPlan::fingerprint($b = Budget::where('basis', Basis::SALES)->sole(), BudgetPlan::open($b))];
        $this->post(route('companyoutlook.budget.save'), $k + ['months' => self::twelve('123456')])->assertSessionHasNoErrors();
        $this->post(route('companyoutlook.budget.submit'), $k + $seen())->assertSessionHasNoErrors();
        $this->post(route('companyoutlook.budget.decide'), $k + $seen() + ['do' => 'return', 'why' => 'راجع مارس'])->assertSessionHasNoErrors();
        $this->post(route('companyoutlook.budget.submit'), $k + $seen())->assertSessionHasNoErrors();
        $this->post(route('companyoutlook.budget.decide'), $k + $seen())->assertSessionHasNoErrors();
        foreach (['700', '900'] as $v) $this->post(route('companyoutlook.floor'), ['company' => $this->co->id, 'floor' => $v])->assertSessionHasNoErrors();
        $all = AuditEntry::whereIn('action', [BudgetPlan::AUDIT_WRITE, BudgetPlan::AUDIT_SUBMIT, BudgetPlan::AUDIT_RETURN, BudgetPlan::AUDIT_APPROVE, TwoPeople::AUDIT_OWNER_SELF, CashFloor::AUDIT_SET])->orderBy('id')->get();
        $this->assertSame([$this->co->id], $all->pluck('company_id')->unique()->values()->all());
        $this->assertCount(8, $all);
        $floor = $all->last();
        $this->assertSame(['banks', null, '700.000', '900.000'], [$floor->module, $floor->record_id, $floor->before['balance'], $floor->after['balance']]);
        $html = (string) $this->get(route('audit.show', $floor->id))->assertOk()->assertSee('الحدُّ الأدنى لنقد')->getContent();
        $this->assertStringNotContainsString(route('m.show', ['banks', $this->co->id]), $html);
    }

    public function test_the_general_automation_never_measures_a_metric_budget_by_hub_documents(): void
    {
        $writer = $this->planner();
        $b = $this->write($writer, self::twelve('10'));
        BudgetPlan::submit($writer, $b);
        $this->approve($this->owner, $b);
        Budget::findOrFail($b->id)->update(['alert_pct' => 50]);
        DB::table('fin_documents')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'kind' => 'مصروف', 'company_id' => $this->co->id, 'date' => '2026-03-01', 'total' => '99999', 'currency' => 'د.ك', 'state' => 'مدفوعة', 'version' => 1, 'archived' => false, 'created_at' => now(), 'updated_at' => now()]);
        $this->artisan('hub:automation');
        $this->assertSame(0, DB::table('notifications_hub')->where('kind', 'budget:' . $b->id)->count());
    }

    /**
     * على الورق: وُوزن 1000 و100 قطعة كلَّ شهر. حصل 900.500 بمئةٍ وخمسين قطعةً في يناير، ثم 1100 بتسعين في كلِّ شهر. والفرقُ يُفصل بلا باقٍ.
     */
    public function test_the_difference_splits_into_quantity_and_average_price_with_nothing_left_over(): void
    {
        $this->product(1, 'صنف');
        foreach (range(1, 8) as $m) $this->order("2026-0{$m}-15", [[1, $m === 1 ? '900.500' : '1100', ['quantity' => $m === 1 ? '150' : '90']]], ['lines_subtotal' => $m === 1 ? '900.500' : '1100']);
        $u = $this->planner();
        $b = $this->write($u, self::twelve('1000', '100'));
        BudgetPlan::submit($u, $b);
        $this->approve($this->owner, $b);
        $r = BudgetReading::for($u, Track::for($u, $this->co->id, Basis::SALES), $b, '2026-01');
        $this->assertSame(['from' => '2026-01', 'to' => '2026-08', 'actual' => '8600.500', 'plan' => '8000.000', 'difference' => '600.500', 'pct' => '7.5', 'standing' => 'better'], $r['so_far']);
        // القطعُ 780 مقابل 800 بسعر 10: −200. والباقي سعر: 800.500
        // و`rest` و`other` أُضيفا حين صار ما بيع بلا قطعٍ لا يُنسب إلى السعر: كلُّ ما بيع هنا قطع
        $this->assertSame(['quantity' => '-200.000', 'rest' => '800.500', 'price' => '800.500', 'other' => '0.000', 'units' => '780', 'planned_units' => '800'], $r['parts']);
        // كان 849.875 = 3399.500 ÷ 4، فعدّ ما بقي من سبتمبر شهراً كاملاً وقد مضى منه 9 أيّام. والباقي 3.7 شهر: 3399.500 ÷ 3.7
        $this->assertSame(['amount' => '3399.500', 'months' => 4, 'days' => 113, 'monthly' => '918.784', 'done' => '8600.500'], $r['left']);
        $this->assertStringContainsString('2026-09-10', implode(' ', $r['notes']), 'اعتُمدت بعد وقوع الشهور');
        $this->assertSame('too_short', $r['forecast']['state']);

        DB::table('odoo_sales_order_lines')->where('quantity', '150')->update(['uom_odoo_id' => 99]);
        \Illuminate\Support\Facades\Cache::flush();   // المحفوظُ يتبدّل مع الاستيراد، وهنا كُتب من ورائه
        $r = BudgetReading::for($u, Track::for($u, $this->co->id, Basis::SALES), $b, '2026-01');
        $this->assertNull($r['parts']);
        $this->assertStringContainsString('لا تُحوَّل', (string) $r['parts_reason']);
    }

    public function test_reaching_the_year_is_yes_no_or_maybe_by_the_range(): void
    {
        $this->sales(array_fill(0, 30, 1000), '0');
        $u = $this->planner();
        $say = function (string $amount) use ($u) {
            $b = $this->write($u, self::twelve($amount));
            BudgetPlan::submit($u, $b);
            $this->approve($this->owner, $b);
            $r = BudgetReading::for($u, Track::for($u, $this->co->id, Basis::SALES), $b, '2026-01');
            $b->delete();

            return [$r['so_far']['standing'], $r['year_end']['reach'], $r['year_end']['expected']];
        };
        $this->assertSame(['on', 'yes', '12000.000'], $say('1000'));
        $this->assertSame(['worse', 'no', '12000.000'], $say('1100'));
        $this->assertSame(['better', 'yes', '12000.000'], $say('900'));
    }

    /** التوقعُ يبدأ من الشهر الجاري: لا يُجمع لسنةٍ لم تبدأ، ولا لسنةٍ انتهت */
    public function test_only_the_running_year_is_given_the_forecast(): void
    {
        $this->sales(array_fill(0, 30, 1000));
        $t = Track::forCompany($this->co->id, Basis::SALES);
        $of = fn (string $year) => BudgetReading::of($t, null, $year);
        $this->assertSame('12000.000', $of('2026-01')['year_end']['expected']);
        $this->assertSame([null, null, []], [$of('2027-01')['forecast'], $of('2027-01')['year_end'], array_filter(array_column($of('2027-01')['months'], 'expected'))]);
        $this->assertSame([null, null, '12000.000'], [$of('2025-01')['forecast'], $of('2025-01')['year_end']['expected'], $of('2025-01')['year_end']['actual']]);
    }

    public function test_spreading_keeps_the_total_and_follows_last_year(): void
    {
        $this->sales([...array_fill(0, 12, 100), ...array_fill(0, 11, 100), 300, ...array_fill(0, 8, 100)]);   // ديسمبر 2025 ثلاثةُ أمثال غيره
        $t = Track::for($this->planner(), $this->co->id, Basis::SALES);
        $even = BudgetPlan::spread('2026-01', '1000', 'even', $t);
        $this->assertSame(['83.333', '83.337', '1000.000'], [$even['2026-01']['amount'], $even['2026-12']['amount'], BudgetPlan::total($even)]);
        $like = BudgetPlan::spread('2026-01', '1400', 'last_year', $t);
        $this->assertSame(['100.000', '300.000'], [$like['2026-05']['amount'], $like['2026-12']['amount']]);
        $this->refused(fn () => BudgetPlan::spread('2027-01', '1000', 'last_year', $t), 'غيرُ معلومٍ كاملاً');
    }

    public function test_who_may_not_see_budget_amounts_sees_none_of_the_budget_and_who_may_not_write_writes_nothing(): void
    {
        $this->sales(array_fill(0, 20, 1000));
        $b = $this->write($this->planner(), self::twelve('771177'));
        BudgetPlan::submit($this->owner, $b);
        $this->approve($this->owner, $b);
        $no = $this->planner(matrix: array_diff_key(self::fullMatrix(), ['budgets' => 1]));
        $r = BudgetReading::for($no, Track::for($no, $this->co->id, Basis::SALES), $b, '2026-01');
        $this->assertStringNotContainsString('771177', json_encode($r));
        $this->assertSame([false, null, null], [$r['budget'], $r['left'], $r['so_far']]);
        $this->assertNotNull($r['budget_reason']);
        $this->refused(fn () => $this->write($this->planner(matrix: ['budgets' => ['v' => 1]] + self::fullMatrix()), self::twelve('5')), 'تحتاج إضافةَ');
        $this->refused(fn () => $this->write($this->planner(), self::twelve('5', '3', ['2026-04' => ['amount' => '5', 'quantity' => null]])), 'لكلِّ الشهور');
        $this->refused(fn () => $this->write($this->planner(), self::twelve('5', null, ['2026-04' => ['amount' => '']])), 'اكتب مبلغَ 2026-04');
        $this->refused(fn () => $this->write($this->planner(), self::twelve('-5')), 'سالب');
    }
}
