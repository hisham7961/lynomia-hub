<?php

namespace Tests\Feature\Review4;

use App\Models\Approval;
use App\Models\AuditEntry;
use App\Models\Budget;
use App\Models\BudgetVersion;
use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Planning\Basis;
use App\Support\Metrics\Planning\BudgetPlan;
use App\Support\Metrics\Planning\CashFloor;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Planning\PlanningCase;

/** مراجعةٌ مستقلّة لأبواب التخطيط: الصلاحياتُ والتدقيقُ والنسخُ والشاشة. كلُّ اختبارٍ يصف المتوقَّع، ويسقط على `merge4/planning` بعيبٍ قائم */
class PlanningDoorsDefectsTest extends PlanningCase
{
    use OnPaper;

    private const YEAR = 1481472;   // 12 × 123456

    private const FLOOR = 654321;

    // ── سجلُّ التدقيق ──

    /** المالكُ يكتب ويرسل ويعتمد لشركة أ ويضع حدَّ نقدها، ومبدّلُ الشركة في الشريط على `$active` */
    private function written(?Company $active): void
    {
        $this->story('5000');
        $this->withSession(['hub.company' => $active?->id])->actingAs($this->owner);
        $k = ['company' => $this->co->id, 'basis' => Basis::SALES, 'year' => '2026-01'];
        $seen = fn () => ['seen' => BudgetPlan::fingerprint($b = Budget::where('basis', Basis::SALES)->sole(), BudgetPlan::open($b))];
        $this->post(route('companyoutlook.budget.save'), $k + ['months' => array_fill_keys(BudgetPlan::months('2026-01'), ['amount' => '123456'])])->assertSessionHasNoErrors();
        $this->post(route('companyoutlook.budget.submit'), $k + $seen())->assertSessionHasNoErrors();
        $this->post(route('companyoutlook.budget.decide'), $k + $seen())->assertSessionHasNoErrors();
        $this->post(route('companyoutlook.floor'), ['company' => $this->co->id, 'floor' => (string) self::FLOOR])->assertSessionHasNoErrors();
        $this->assertSame((string) self::YEAR, (string) (int) Budget::where('basis', Basis::SALES)->sole()->amount);
        $this->flushSession();
    }

    /** ما يقرؤه هذا الحسابُ من صفحات التدقيق لهذه الأفعال @param list<string> $actions */
    private function audited(User $u, array $actions): string
    {
        $all = AuditEntry::query()->whereIn('action', $actions)->orderBy('id')->pluck('id');
        $this->assertNotEmpty($all);

        return $all->map(fn ($id) => str_replace(',', '', self::withoutOpaqueIds((string) $this->actingAs($u)->get(route('audit.show', $id))->getContent())))->implode("\n");
    }

    private static function auditor(array $x = []): array
    {
        return ['flags' => ['audit' => 1]] + $x;
    }

    public function test_مدقّقُ_شركةٍ_أخرى_لا_يقرأ_موازنةَ_هذه_الشركة_ولا_حدَّ_نقدها(): void
    {
        $b = $this->company('شركة باء');
        $this->written($b);   // كتب لشركة أ والمبدّلُ على ب
        $u = $this->reader([$b->id], self::fullMatrix() + ['companies' => ['v' => 1]], self::auditor());
        $this->actingAs($u)->get(route('companyoutlook.index', ['company' => $this->co->id]))->assertNotFound();
        $said = $this->audited($u, [BudgetPlan::AUDIT_WRITE, BudgetPlan::AUDIT_APPROVE, CashFloor::AUDIT_SET]);
        $this->assertSame([false, false], [str_contains($said, (string) self::YEAR), str_contains($said, (string) self::FLOOR)], '[مجموعُ الموازنة، حدُّ النقد] في تدقيقٍ مختومٍ بشركة المبدّل لا بشركة الموازنة');
    }

    public function test_من_حُجب_عنه_مبلغُ_الميزانية_لا_يقرؤه_في_التدقيق(): void
    {
        $this->written($this->co);
        $u = $this->reader([$this->co->id], self::fullMatrix(), self::auditor(['field_rules' => ['budgets' => ['amount' => 'hide']]]));
        $this->assertNotNull(BudgetPlan::denied($u));
        $this->assertFalse(str_contains($this->audited($u, [BudgetPlan::AUDIT_WRITE, BudgetPlan::AUDIT_APPROVE]), (string) self::YEAR), 'قرأ 1481472: القيدُ يكتبه بمفتاح `total`، والحجبُ على حقل `amount`');
    }

    public function test_من_لا_يرى_رصيدَ_البنوك_لا_يقرأ_حدَّ_النقد_في_التدقيق(): void
    {
        $this->written($this->co);
        $u = $this->reader([$this->co->id], ['banks' => ['v' => 1], 'companies' => ['v' => 1]] + self::fullMatrix(), self::auditor());
        $this->assertFalse(Books::seesCash($u));
        $this->assertFalse(str_contains($this->audited($u, [CashFloor::AUDIT_SET]), (string) self::FLOOR), 'قرأ 654321: القيدُ على وحدة الشركات، فلا يسأل عن رصيد البنوك');
    }

    public function test_مدقّقُ_الشركة_نفسِها_يجد_قيدَ_موازنتها(): void
    {
        $this->written(null);   // ولا شركةَ مختارةً في الشريط
        $u = $this->reader([$this->co->id], self::fullMatrix(), self::auditor());
        $id = AuditEntry::query()->where('action', BudgetPlan::AUDIT_APPROVE)->sole()->id;
        $this->actingAs($u)->get(route('audit.show', $id))->assertOk();
    }

    // ── النسخُ والاستعادة ──

    public function test_الاستعادةُ_من_النسخة_الاحتياطيّة_تحفظ_موازنةَ_المؤشّر_موازنةَ_مؤشّر(): void
    {
        $this->sales(array_fill(0, 24, 1000));
        $b = $this->planned(self::twelve('1000'));
        Budget::create(['name' => 'سقف التسويق', 'scope' => 'شركة', 'company_id' => $this->co->id, 'amount' => '500', 'currency' => 'د.ك', 'status' => 'نشطة']);
        $caps = fn () => (float) hub_kpi_metric(['module' => 'budgets', 'agg' => 'sum', 'col' => 'amount']);
        $this->assertSame(500.0, $caps());
        $had = glob(storage_path('app/backups/hub-*')) ?: [];
        $this->artisan('hub:backup')->assertExitCode(0);
        $new = array_values(array_diff(glob(storage_path('app/backups/hub-*')) ?: [], $had));
        try {
            foreach (['budget_months', 'budget_versions', 'budgets'] as $t) DB::table($t)->delete();
            $this->artisan('hub:import', ['file' => $new[0]])->assertExitCode(0);
        } finally {
            foreach ($new as $f) @unlink($f);
        }
        $this->assertSame([1, 12], [DB::table('budget_versions')->count(), DB::table('budget_months')->count()], 'النسخُ وشهورُها عادت');
        $this->assertSame([true, 500.0], [BudgetPlan::find($this->co->id, Basis::SALES, '2026-01')?->id === $b->id, $caps()], '[أهي موازنةُ المبيعات؟، مجموعُ سقوف الإنفاق]: عاد السجلُّ بلا `basis` فصار 12000 سقفَ إنفاق');
    }

    // ── حقُّ الاعتماد ──

    public function test_صلاحيةُ_اعتماد_الميزانيات_تُمنح_من_شاشة_الأدوار(): void
    {
        $r = Role::create(['name' => 'معتمدُ الموازنات', 'scope' => 'all', 'flags' => [], 'matrix' => ['budgets' => ['v' => 1]]]);
        $u = User::create(['name' => 'المعتمِد', 'email' => 'approver@example.test', 'password' => 'Secret!2026x', 'role_id' => $r->id, 'status' => 'نشط', 'password_changed_at' => now(), 'companies' => [$this->co->id]]);
        $this->actingAs($this->owner)->put(route('roles.update', $r->id), ['name' => $r->name, 'scope' => 'all', 'matrix_submitted' => 1, 'matrix' => ['budgets' => ['v' => 1, 'approve' => 1], 'quotes' => ['v' => 1, 'approve' => 1]]])->assertSessionHasNoErrors();
        $u = $u->fresh();
        $this->assertTrue(hub_can($u, 'quotes', 'approve'), 'وهي تُمنح لعروض الأسعار');
        $this->assertTrue(hub_can($u, 'budgets', 'approve'), '`BudgetPlan::mayNotDecide` تسأل عنها، والحفظُ يمحوها: لا تُمنح إلا بعَلَم `approve` العامّ على كلِّ الوحدات');
    }

    public function test_طلبُ_موافقةٍ_على_تعديل_موازنة_مؤشّر_لا_يُنشأ_وهو_لا_يُنفَّذ(): void
    {
        $this->sales(array_fill(0, 24, 1000));
        $b = $this->planned(self::twelve('1000'));
        $this->hubSetting('approval.rules', 'budgets:e');
        $this->actingAs($this->planner())->put(route('m.update', ['budgets', $b->id]), ['name' => $b->name, 'scope' => 'شركة', 'companyId' => $this->co->id, 'period' => 'سنوي', 'from' => '2026-01-01', 'to' => '2026-12-31', 'amount' => '99999', 'currency' => 'د.ك', 'status' => 'نشطة']);
        $ap = Approval::query()->orderByDesc('id')->first();
        if ($ap !== null) $this->actingAs($this->owner)->post(route('approvals.approve', $ap->id), ['seen' => $ap->version]);
        $this->assertSame('12000.000', (string) $b->fresh()->amount);
        $this->assertNotSame('معلّق', $ap?->fresh()->status, 'قُبل الطلبُ، ثم رفضه الحارسُ عند الموافقة، فبقي معلّقاً لا يُنفَّذ أبداً');
    }

    public function test_من_يعدّل_الميزانيات_ولا_يعتمدها_لا_يُسكت_تجاوزَها_بلا_أثر(): void
    {
        $this->story('5000');
        $b = $this->planned(self::twelve('10'), Basis::EXPENSE);   // المصروفُ 100 في الشهر والموازنةُ 10
        $this->artisan('hub:outlook-watch')->assertExitCode(0);
        $open = fn () => DB::table('alert_instances')->where('status', '<>', 'resolved')->count();
        $this->assertSame(1, $before = $open());
        $e = $this->planner(null, [], ['budgets' => ['v' => 1, 'e' => 1]] + self::fullMatrix());
        $this->assertNotNull(BudgetPlan::mayNotDecide($e, BudgetVersion::query()->where('budget_id', $b->id)->sole()));
        $this->actingAs($e)->post(route('m.status', ['budgets', $b->id]), ['status' => 'مغلقة']);
        $this->artisan('hub:outlook-watch')->assertExitCode(0);
        $html = (string) $this->actingAs($this->owner)->get(route('companyoutlook.index', ['company' => $this->co->id, 'basis' => Basis::EXPENSE]))->assertOk()->getContent();
        $this->assertTrue($open() === $before || str_contains($html, 'مغلقة'), 'أغلقها من لا يعتمد، فانحلَّ التنبيهُ والشاشةُ تعرضها نافذةً ولا تقول إنها أُغلقت');
    }

    // ── الشاشة ──

    public function test_لا_زرَّ_إلى_صفحةٍ_لا_تُفتح(): void
    {
        $this->sales(array_fill(0, 24, 1000));
        $b = $this->planned(self::twelve('1000'));
        $url = route('companyoutlook.budget', ['company' => $this->co->id, 'basis' => Basis::SALES, 'year' => '2026-01']);
        CompanyFeatures::set($this->owner, 'planning.budgets', $this->co->id, false, 'إيقاف');
        Cache::flush();
        $this->actingAs($this->owner)->get($url)->assertNotFound();
        $html = html_entity_decode((string) $this->get(route('m.show', ['budgets', $b->id]))->assertOk()->getContent());
        $this->assertFalse(str_contains($html, $url), 'القدرةُ مطفأة، و«افتح الموازنة ونسخها» يفتح 404');
    }

    public function test_لا_معرّفَ_مكرّرَ_حين_تظهر_المتابعتان(): void
    {
        $this->story('100');
        $this->planned(self::twelve('10'), Basis::EXPENSE);
        $this->actingAs($this->owner)->post(route('companyoutlook.floor'), ['company' => $this->co->id, 'floor' => '1000000'])->assertSessionHasNoErrors();
        $this->artisan('hub:outlook-watch')->assertExitCode(0);
        Cache::flush();
        preg_match_all('/\sid="([^"]+)"/', (string) $this->get(route('companyoutlook.index', ['company' => $this->co->id, 'basis' => Basis::EXPENSE]))->assertOk()->getContent(), $m);
        $this->assertSame([], array_keys(array_filter(array_count_values($m[1]), fn (int $n) => $n > 1)), 'رابطُ `#followup` يقف عند الأوّل، وعنوانُ القسم الثاني يُقرأ من الأوّل');
    }

    public function test_لا_يُقال_تأخّرت_أكثرَ_من_كلِّ_ما_سُدّد_ولم_يُسدَّد_شيءٌ_من_قبل(): void
    {
        $this->capital();
        $this->bill('2026-08-20', '2026-09-05', '100');   // تأخّرت أربعةَ أيّام، ولا فاتورةَ سُدّدت قبلها قطّ
        $r = $this->cash();
        $this->assertSame(['100.000', 1], [$r['stuck']['amount'], $r['stuck']['documents']]);
        $html = (string) $this->actingAs($this->owner)->get(route('companyoutlook.index', ['company' => $this->co->id]))->assertOk()->getContent();
        $this->assertFalse(str_contains($html, 'تأخّرت أكثرَ من كلِّ ما سُدّد من قبل'), 'سببٌ غيرُ صحيح: لم تُقَس عادةٌ بعد، وتحت الرسم يُقال السببُ الصحيح');
    }
}
