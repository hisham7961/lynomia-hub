<?php

namespace Tests\Feature\Review4;

use App\Models\Approval;
use App\Models\Budget;
use App\Models\PlanningTrial;
use App\Models\User;
use App\Support\Ai\Ask\AskTools;
use App\Support\Metrics\Planning\Basis;
use App\Support\Metrics\Planning\BudgetPlan;
use App\Support\Metrics\Planning\Levers;
use App\Support\Metrics\Planning\Track;
use Brick\Math\BigDecimal;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\Feature\Planning\PlanningCase;

/** مراجعةٌ مستقلّة للتخطيط: ما فُحص بحسابٍ من خارج الشيفرة ولم يُوجد فيه عيب */
class PlanningSoundTest extends PlanningCase
{
    use InteractsWithMobileAuth;
    use OnPaper;

    // ── النقد وماذا لو ──

    public function test_ثلاثةَ_عشرَ_أسبوعاً_من_كلِّ_نوعٍ_تساوي_الحسابَ_على_الورق(): void
    {
        $this->capital();
        for ($i = 0; $i < 12; $i++) {   // اثنتا عشرةَ فاتورةً بعشرة، سُدّدت كلُّها: العادةُ تأخّرُ عشرة أيّام. +120
            $day = date('Y-m-d', strtotime('2025-06-01 UTC') + 86400 * 20 * $i);
            $due = date('Y-m-d', strtotime($day . ' UTC') + 86400 * 30);
            $this->bill($day, $due, '10', date('Y-m-d', strtotime($due . ' UTC') + 86400 * 10));
        }
        $this->rate('USD', 'KWD', '0.300', '2026-09-01');
        // عميلٌ عليه 500، سدّد 200 وله إشعارُ دائنٍ 50: يبقى 250 داخلة، و+200 دخلت
        [$own] = $this->entry('2026-08-16', [[2, '500', '0', ['due_day' => '2026-09-15']], [4, '0', '500']], ['partner_odoo_id' => 7, 'move_type' => 'out_invoice']);
        [$pay] = $this->entry('2026-09-01', [[2, '0', '200'], [1, '200', '0']], ['partner_odoo_id' => 7]);
        $this->reconcile($own, $pay, '200', '2026-09-01');
        [$note] = $this->entry('2026-09-02', [[2, '0', '50'], [4, '50', '0']], ['partner_odoo_id' => 7, 'move_type' => 'out_refund']);
        $this->reconcile($own, $note, '50', '2026-09-02');
        // المورّدون: 300 فات موعدُها، و120 دُفع منها مقدَّماً 20 (خرجت)، و80 رُدَّ منها 30: يخرج 300 و100 و50
        $this->bill('2026-07-01', '2026-08-01', '300', null, 501, true);
        $this->bill('2026-09-01', '2026-10-20', '120', null, 502, true);
        $this->entry('2026-09-03', [[3, '20', '0'], [1, '0', '20']], ['partner_odoo_id' => 502]);
        [$owed] = $this->entry('2026-09-01', [[3, '0', '80', ['due_day' => '2026-11-30']], [5, '80', '0']], ['partner_odoo_id' => 503, 'move_type' => 'in_invoice']);
        [$back] = $this->entry('2026-09-04', [[3, '30', '0'], [5, '0', '30']], ['partner_odoo_id' => 503, 'move_type' => 'in_refund']);
        $this->reconcile($back, $owed, '30', '2026-09-04');
        // Hub حتى 9 ديسمبر: رواتبُ 3×400، واشتراكٌ ربعيّ مرّةً 90، وإيجارٌ 60 في 30 من ثلاثة أشهر، وماءٌ 10 في آخر شهرين، وصيانةٌ 150 دولاراً = 45
        $this->payrollRun('2026-09', '2026-09-28', '400');
        $this->subscriptionRow('خادم', '2026-10-05', '90', 'ربع سنوي');
        $this->recur('إيجار المخزن', '2026-09-30', '60');
        $this->recur('ماء', '2026-10-31', '10');
        $this->obligation('عقد صيانة', 'صيانة سنوية', '2026-11-05', '150', 'دولار');
        $r = $this->cash();
        $this->assertSame('10300.000', $r['opening'], '10000 + 120 + 200 − 20');
        $this->assertSame('8565.000', $r['recorded']['end'], '10300 + 250 − 450 − 1200 − 90 − 180 − 20 − 45');
    }

    public function test_حسابُ_بنكٍ_أُزيل_من_الدليل_يبقى_رصيدُه_في_البداية(): void
    {
        $this->capital();
        $this->account(11, '103', 'بنكٌ قديم', 'asset_cash');
        $this->entry('2025-02-01', [[11, '3000', '0'], [8, '0', '3000']]);
        $this->assertSame('13000.000', $this->cash()['opening']);
        DB::table('odoo_accounts')->where('odoo_id', 11)->update(['removed_at' => now()]);
        $this->assertSame('13000.000', $this->cash()['opening']);
    }

    public function test_التجربةُ_الصفريّةُ_هي_الأصل_والقصوى_داخل_مداها_ولا_يُكتب_سجلّ(): void
    {
        $this->story('5000');
        $rows = fn () => array_map(fn (string $t) => DB::table($t)->count(), ['odoo_ledger_lines', 'odoo_sales_orders', 'budgets', 'budget_versions', 'planning_cash_floors', 'planning_trials', 'fin_documents', 'tasks']);
        $was = $rows();
        $base = $this->cash();
        $this->assertSame(json_encode($base), json_encode($this->cash(Levers::from(['sales' => '0', 'price' => '٠', 'delay' => '0', 'expense' => '0']))));
        foreach ([['sales' => '-90'], ['sales' => '90', 'price' => '90'], ['price' => '-90'], ['delay' => '90'], ['expense' => '999999999999'], ['sales' => '-90', 'price' => '-90', 'delay' => '90', 'expense' => '1000000']] as $in) {
            foreach ($this->cash(Levers::from($in))['weeks'] as $w) {
                $this->assertTrue(BigDecimal::of($w['low'])->isLessThanOrEqualTo($w['expected']) && BigDecimal::of($w['high'])->isGreaterThanOrEqualTo($w['expected']), json_encode($in) . " الأسبوع {$w['week']}");
            }
        }
        // ثلاثُ دفعاتٍ في 13 أسبوعاً: 10 سبتمبر وأكتوبر ونوفمبر. و10 ديسمبر بعد النهاية بيوم
        $this->assertSame('-3000.000', self::gap($base['recorded']['end'], $this->cash(Levers::from(['expense' => '1000']))['recorded']['end']));
        $this->assertSame('-1000.000', self::gap($base['recorded']['end'], $this->cash(Levers::from(['expense' => '1000', 'once' => '1']))['recorded']['end']));
        foreach (['-91', '90.001', '1e2', '--5', 'abc'] as $bad) $this->assertThrows(fn () => Levers::from(['sales' => $bad]));
        $this->assertSame($was, $rows());
        $this->assertSame(0, PlanningTrial::count());
    }

    // ── التوقع والموازنة ──

    public function test_ما_قيل_عن_شهرٍ_مضى_لا_يتبدّل_بما_وقع_بعده(): void
    {
        $months = [820, 1140, 990, 1310, 760, 1480, 1200, 930, 1010, 1370, 1090, 1660, 900, 1220, 1050, 1400, 810, 1590, 1290, 1000, 1080, 1450, 1170, 1770, 960, 1300, 1120, 1490, 870, 1690];
        $said = function (string $last) use ($months) {
            DB::table('odoo_sales_orders')->delete();
            Cache::flush();
            $this->sales([...$months, $last]);
            $f = Track::forCompany($this->co->id, Basis::SALES)->forecast(4);
            $this->assertSame('ok', $f['state'], (string) $f['reason']);

            return array_values(array_map(fn (array $t) => [$t['from'], $t['month'], $t['method'], (string) $t['said']], array_filter($f['trials'], fn (array $t) => $t['from'] < '2026-08')));
        };
        $calm = $said('1000');
        $this->assertGreaterThan(20, count($calm));
        $this->assertSame($calm, $said('987654'), 'أغسطس تبدّل من 1000 إلى 987654، وما كان يُقال قبله على حاله');
    }

    public function test_جزءا_الفرق_يساويانه_مع_المرتجع_والصفر(): void
    {
        $this->item(1, 'صنف', true);
        $this->order('2026-01-15', [[1, '-100', ['quantity' => '-10']]], ['lines_subtotal' => '-100']);   // يناير: مرتجعٌ صافٍ
        $this->order('2026-03-15', [[1, '600', ['quantity' => '50']]], ['lines_subtotal' => '600']);      // وفبراير: لا شيء
        foreach (range(4, 8) as $m) $this->order("2026-0{$m}-15", [[1, '1000', ['quantity' => '100']]], ['lines_subtotal' => '1000']);
        $r = $this->reading($this->planned(self::twelve('1000', '100')));
        // حصل 5500 من 540 قطعة، ووُوزن 8000 لـ800: الكميّة (540 − 800) × 10 = −2600، والباقي 100
        $this->assertSame(['5500.000', '8000.000', '-2500.000'], [$r['so_far']['actual'], $r['so_far']['plan'], $r['so_far']['difference']]);
        $this->assertSame(['-2600.000', '100.000', '540', '800'], [$r['parts']['quantity'], $r['parts']['price'], $r['parts']['units'], $r['parts']['planned_units']]);
    }

    // ── الأبواب ──

    /** @return array{0: Budget, 1: User, 2: array<string, string>} */
    private function drafted(): array
    {
        $this->sales(array_fill(0, 24, 1000));
        $m = self::fullMatrix();
        $m['budgets'] = ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1, 'export' => 1, 'import' => 1];
        $w = $this->planner(null, ['approve' => 1], $m);
        $b = Budget::findOrFail(BudgetPlan::save($w, $this->co->id, Basis::SALES, '2026-01', 'KWD', self::twelve('1000'), null)->budget_id);
        BudgetPlan::submit($w, $b);

        return [$b, $w, ['name' => $b->name, 'scope' => 'شركة', 'companyId' => $this->co->id, 'period' => 'سنوي', 'from' => '2026-01-01', 'to' => '2026-12-31', 'currency' => 'د.ك']];
    }

    public function test_كاتبُ_الموازنة_لا_يعتمدها_من_أيِّ_باب(): void
    {
        [$b, $w, $f] = $this->drafted();
        $k = ['company' => $this->co->id, 'basis' => Basis::SALES, 'year' => '2026-01'];
        $seen = fn () => ['seen' => BudgetPlan::fingerprint($b->fresh(), BudgetPlan::open($b->fresh()))];
        $still = function (string $door) use ($b) {
            $x = $b->fresh();
            $this->assertSame(['0.000', 'مسودة', Basis::SALES, 0], [(string) $x->amount, $x->status, $x->basis, count(BudgetPlan::inForce($x))], $door);
        };
        $this->actingAs($w)->post(route('companyoutlook.budget.decide'), $k + $seen())->assertForbidden();
        $still('شاشتُها');
        $this->put(route('m.update', ['budgets', $b->id]), $f + ['amount' => '999999', 'status' => 'نشطة']);
        $still('التعديل');
        $this->put(route('m.update', ['budgets', $b->id]), $f + ['amount' => '0', 'status' => 'نشطة']);
        $still('حالُها من التعديل');
        $this->post(route('m.status', ['budgets', $b->id]), ['status' => 'نشطة']);
        $still('شارةُ الحال');
        $this->post(route('m.bulk', ['budgets']), ['do' => 'status', 'ids' => [$b->id], 'status' => 'نشطة']);
        $still('الجملة');
        // يرسلها غيرُه، ثم يعيد كتابتَها غيرُه: وهو ممّن كتب فيها
        $c = $this->planner(null, ['approve' => 1]);
        $this->actingAs($c)->post(route('companyoutlook.budget.save'), $k + $seen() + ['months' => self::twelve('1100')])->assertSessionHasNoErrors();
        $this->post(route('companyoutlook.budget.submit'), $k + $seen())->assertSessionHasNoErrors();
        foreach ([$w, $c] as $u) $this->actingAs($u)->post(route('companyoutlook.budget.decide'), $k + $seen())->assertForbidden();
        $still('كتبها اثنان');
        // المفتاحُ البرمجيّ والجوال
        $this->app['auth']->forgetGuards();
        $api = ['Authorization' => 'Bearer ' . $this->apiToken($w)];
        foreach ([['amount' => 999999], ['status' => 'نشطة']] as $x) $this->withHeaders($api)->patchJson('/api/v1/budgets/' . $b->id, $x)->assertStatus(422);
        $still('api/v1');
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $t = $this->mobileLogin($w)['access_token'];
        foreach ([['amount' => 999999], ['status' => 'نشطة']] as $x) $this->withHeaders($this->bearer($t))->patchJson('/api/mobile/v1/budgets/' . $b->id, $x + ['version' => $b->fresh()->version], ['Idempotency-Key' => (string) Str::uuid()])->assertStatus(422);
        $still('الجوال');
    }

    public function test_الاستيرادُ_وطابورُ_الموافقات_لا_يبدّلان_موازنةً_معتمدة(): void
    {
        $this->sales(array_fill(0, 24, 1000));
        $b = $this->planned(self::twelve('1000'));
        $csv = "الاسم,النطاق,الشركة,المبلغ,basis,basis_key,id\nسقف مستورد,شركة,{$this->co->name},777,sales.confirmed,{$b->basis_key},{$b->id}\n";
        $this->actingAs($this->owner)->post(route('m.import.map', ['budgets']), ['file' => UploadedFile::fake()->createWithContent('b.csv', $csv)]);
        $this->post(route('m.import.run', ['budgets']), ['map' => [0 => 'name', 1 => 'scope', 2 => 'companyId', 3 => 'amount', 4 => 'basis', 5 => 'basis_key', 6 => 'id']]);
        $this->assertSame([null, null], [($x = Budget::where('name', 'سقف مستورد')->sole())->basis, $x->basis_key], 'سجلٌّ عاديٌّ جديد');
        $this->hubSetting('approval.rules', 'budgets:e');
        $this->actingAs($this->planner())->put(route('m.update', ['budgets', $b->id]), ['name' => $b->name, 'scope' => 'شركة', 'companyId' => $this->co->id, 'period' => 'سنوي', 'from' => '2026-01-01', 'to' => '2026-12-31', 'amount' => '99999', 'currency' => 'د.ك', 'status' => 'نشطة']);
        $ap = Approval::query()->orderByDesc('id')->first();
        if ($ap !== null) $this->actingAs($this->owner)->post(route('approvals.approve', $ap->id), ['seen' => $ap->version]);
        $this->assertSame(['12000.000', 12], [(string) $b->fresh()->amount, count(BudgetPlan::inForce($b->fresh()))]);
    }

    public function test_قارئُ_الواجهة_البرمجيّة_والجوال_يعرف_أنها_موازنةُ_مبيعات(): void
    {
        $this->sales(array_fill(0, 24, 1000));
        $b = $this->planned(self::twelve('1000'));
        $u = $this->planner();
        $this->assertSame(Basis::SALES, $this->withHeaders(['Authorization' => 'Bearer ' . $this->apiToken($u)])->getJson('/api/v1/budgets/' . $b->id)->assertOk()->json('data.basis'));
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->assertSame(Basis::SALES, $this->withHeaders($this->bearer($this->mobileLogin($u)['access_token']))->getJson('/api/mobile/v1/budgets/' . $b->id)->assertOk()->json('data.basis'));
    }

    public function test_المنتهيةُ_صلاحيتُه_وحسابُ_العميل_وشركةٌ_أخرى_لا_يفتحون_باباً(): void
    {
        $this->story('5000');
        $b = $this->company('شركة باء');
        $gone = $this->planner();
        $t = $this->mobileLogin($gone)['access_token'];
        $gone->forceFill(['expires_at' => '2026-09-09'])->save();
        $this->app['auth']->forgetGuards();
        $this->withHeaders($this->bearer($t))->getJson('/api/mobile/v1/ops/outlook?company=' . $this->co->id)->assertForbidden();
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $url = route('companyoutlook.index', ['company' => $this->co->id]);
        $this->assertNotSame(200, $this->actingAs($gone->fresh())->get($url)->getStatusCode());
        $client = $this->planner();
        $client->forceFill(['account_type' => 'client'])->save();
        $other = $this->planner($b);
        foreach (['عميل' => $client->fresh(), 'شركةٌ أخرى' => $other] as $who => $u) {
            $this->app['auth']->forgetGuards();
            foreach ([$url, route('companyoutlook.budget', ['company' => $this->co->id])] as $door) $this->assertContains($this->actingAs($u)->get($door)->getStatusCode(), [302, 403, 404], $who);
            foreach (['hub_sales_forecast', 'hub_cash_ahead', 'hub_what_if'] as $tool) $this->assertFalse(AskTools::run($tool, ['company' => $this->co->name] + ($tool === 'hub_what_if' ? ['delay' => '30'] : []), $u)['ok'] ?? false, "{$who} {$tool}");
        }
    }
}
