<?php

namespace Tests\Feature\Review4;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Planning\PlanningCase;

/** مراجعةٌ مستقلّة للنقد القادم: كلُّ اختبارٍ يصف المتوقَّع بحسابٍ على الورق، ويسقط على `merge4/planning` بعيبٍ قائم */
class PlanningCashDefectsTest extends PlanningCase
{
    use OnPaper;

    // ── ما يسقط ──

    public function test_فاتورةُ_مورّدٍ_لا_صلةَ_لها_لا_تبتلع_الراتب(): void
    {
        $this->capital();
        $this->payrollRun('2026-09', '2026-09-28', '500');
        $this->bill('2026-08-26', '2026-09-25', '500', null, 501, true);   // بضاعةٌ بالمبلغ نفسِه، والموعدُ يبعد ثلاثةَ أيام
        // رواتبُ سبتمبر وأكتوبر ونوفمبر 1500، والبضاعةُ 500
        $this->assertSame('8000.000', $this->recordedEnd(), '10000 − 3×500 − 500');
    }

    public function test_فاتورةُ_الشهر_الماضي_بأجل_ثلاثين_يوماً_لا_تبتلع_تجديدَ_هذا_الشهر(): void
    {
        $this->capital();
        $this->subscriptionRow('استضافة الخوادم', '2026-09-12', '75');      // كلَّ شهر
        $this->bill('2026-08-12', '2026-09-11', '75', null, 501, true);     // فاتورةُ أغسطس، ولم تُدفع بعد
        // علينا فاتورةُ أغسطس، ثم تجديدُ 12 سبتمبر وأكتوبر ونوفمبر
        $this->assertSame('9700.000', $this->recordedEnd(), '10000 − 75 − 3×75');
    }

    public function test_المصروفُ_المتكرّرُ_لا_يختفي_يومَ_استحقاقه_وهو_لم_يُدفع(): void
    {
        $this->capital();
        $this->recur('إيجار المخزن', '2026-09-08', '400');
        $this->assertSame('8400.000', $this->recordedEnd(), 'قبل العمل اليوميّ: 8 سبتمبر وأكتوبر ونوفمبر وديسمبر');
        $this->artisan('hub:automation')->assertExitCode(0);   // السادسةُ صباحاً: يقدّم الموعدَ إلى أكتوبر، ولم يُدفع شيء
        $r = $this->cash();
        $this->assertTrue($r['recorded']['end'] === '8400.000' || str_contains(implode(' ', [...$r['gaps'], ...$r['notes']]), 'إيجار المخزن'), "سقط 400 بلا كلمة: صار {$r['recorded']['end']}");
    }

    public function test_شيكٌ_صدر_ولم_يُصرف_يُحسب_أو_يُقال(): void
    {
        $this->capital();
        $this->account(10, '102', 'مدفوعاتٌ معلّقة', 'asset_current');   // حسابُ أودو الذي تمرّ به الدفعةُ حتى يصرفها البنك، ويقبل المطابقة
        DB::table('odoo_accounts')->where('odoo_id', 10)->update(['reconcile' => true]);
        [$own] = $this->entry('2026-08-20', [[3, '0', '300', ['due_day' => '2026-09-05']], [5, '300', '0']], ['partner_odoo_id' => 501, 'move_type' => 'in_invoice']);
        [$pay] = $this->entry('2026-09-08', [[3, '300', '0'], [10, '0', '300']], ['partner_odoo_id' => 501]);
        $this->reconcile($pay, $own, '300', '2026-09-08');
        $r = $this->cash();
        $this->assertTrue($r['recorded']['end'] === '9700.000' || str_contains(implode(' ', [...$r['gaps'], ...$r['notes']]), '300.000'), "300 خرجت من الذمم ولم تخرج من البنك، ولا ذكرَ لها: {$r['recorded']['end']}");
    }

    public function test_المصروفُ_المعتاد_لا_يمحوه_اشتراكٌ_سنويّ_ليس_منه(): void
    {
        $this->story('50000');   // مصروفُ كلِّ شهرٍ 100 في آخر ستّة أشهر، وليس فيها هذا الاشتراك
        $before = $this->cash()['expected']['end'];
        $this->subscriptionRow('رخصة', '2026-11-15', '1200', 'سنوي');
        $this->assertSame('-1200.000', self::gap($before, $this->cash()['expected']['end']), 'اشتراكٌ جديدٌ بـ1200 يُنقص النقدَ 1200');
    }

    public function test_شهرٌ_بلا_مسيّرٍ_بين_آخر_مسيّرٍ_واليوم_يُقال(): void
    {
        $this->capital();
        $this->payrollRun('2026-07', '2026-07-28', '500', 'مدفوع');
        $r = $this->cash();
        $this->assertStringContainsString('2026-08', implode(' ', [...$r['gaps'], ...$r['notes']]), 'أُسقط راتبُ أغسطس بلا كلمة، وافتُرض ما بعده');
    }

    public function test_لا_يُقال_لا_مسيّرَ_ومسيّرُه_محسوب(): void
    {
        $this->capital();
        $id = $this->payrollRun('2026-09', '2026-09-28', '500');
        DB::table('payroll_runs')->where('id', $id)->update(['month' => 'سبتمبر', 'month_key' => null]);   // شهرٌ كُتب بلا سنة، ويومُ صرفه معلوم
        $r = $this->cash();
        $this->assertSame(['2026-09-28', '500.000'], [$r['items'][0]['day'], $r['items'][0]['amount']], 'محسوب');
        $this->assertStringNotContainsString('لا مسيّرَ رواتبٍ لهذه الشركة', implode(' ', $r['gaps']));
    }

    // ── ما يُعدّ مرّتين ──

    public function test_فاتورةٌ_سُدّد_بعضُها_هي_اشتراكُ_Hub_نفسُه(): void
    {
        $this->capital();
        $this->subscriptionRow('استضافة الخوادم', '2026-09-18', '75', 'سنوي');
        [$own] = $this->entry('2026-09-01', [[3, '0', '75', ['due_day' => '2026-09-20']], [5, '75', '0']], ['partner_odoo_id' => 501, 'move_type' => 'in_invoice']);
        $this->assertSame('9925.000', $this->recordedEnd(), 'قبل السداد: عُدّت مرّةً واحدة');
        [$pay] = $this->entry('2026-09-05', [[3, '25', '0'], [1, '0', '25']], ['partner_odoo_id' => 501]);
        $this->reconcile($pay, $own, '25', '2026-09-05');
        $this->assertSame('9925.000', $this->recordedEnd(), 'سدادُ بعضها لا يزيد ما علينا: 9975 − 50');
    }

    public function test_فاتورةٌ_سُدّدت_قبل_موعدها_لا_تُعدّ_ثانية(): void
    {
        $this->capital();
        $this->subscriptionRow('استضافة الخوادم', '2026-09-18', '75', 'سنوي');
        [$own] = $this->entry('2026-09-01', [[3, '0', '75', ['due_day' => '2026-09-08']], [5, '75', '0']], ['partner_odoo_id' => 501, 'move_type' => 'in_invoice']);
        $this->assertSame('9925.000', $this->recordedEnd(), 'وهي قائمة: عُدّت مرّةً واحدة');
        [$pay] = $this->entry('2026-09-05', [[3, '75', '0'], [1, '0', '75']], ['partner_odoo_id' => 501]);
        $this->reconcile($pay, $own, '75', '2026-09-05');
        $this->assertSame('9925.000', $this->recordedEnd(), 'دُفعت، فلا يبقى علينا شيءٌ منها');
    }

    public function test_فاتورةُ_الاشتراك_بأجل_ثلاثين_يوماً_هي_الاشتراكُ_نفسُه(): void
    {
        $this->capital();
        $this->subscriptionRow('استضافة الخوادم', '2026-09-12', '75', 'سنوي');
        $this->bill('2026-09-07', '2026-10-07', '75', null, 501, true);     // صدرت قبل التجديد بخمسة أيّام، وتُستحقّ بعد شهر
        $this->assertSame('9925.000', $this->recordedEnd(), '10000 − 75');
    }

    public function test_فاتورةٌ_بالدينار_لاشتراكٍ_بالدولار_شيءٌ_واحد(): void
    {
        $this->capital();
        $this->rate('USD', 'KWD', '0.300', '2026-09-01');
        $this->subscriptionRow('AWS', '2026-09-18', '100', 'سنوي', true, null, 'دولار');   // 30.000
        $this->bill('2026-09-05', '2026-09-20', '30.500', null, 501, true);                  // وسعرُ يوم الفاتورة غيرُ سعر أمس
        $this->assertSame('9969.500', $this->recordedEnd());
    }

    public function test_مسيّرٌ_قيدُه_سطرٌ_لكلِّ_موظّف_يُحسب_مرّة(): void
    {
        $this->capital();
        $this->payrollRun('2026-08', '2026-09-10', '900');
        // أغسطس يُدفع في 10 سبتمبر، ومثلُه سبتمبرُ وأكتوبر: ثلاثة. وقيدُ أغسطس في الدفاتر سطرٌ واحدٌ، ثم هو نفسُه ثلاثةُ أسطر
        foreach (['سطرٌ واحد' => [[601, '900']], 'سطرٌ لكلِّ موظّف' => [[601, '300'], [602, '300'], [603, '300']]] as $how => $lines) {
            DB::table('odoo_ledger_lines')->where('entry_day', '2026-08-31')->delete();
            $this->entry('2026-08-31', [[6, '900', '0'], ...array_map(fn (array $l) => [3, '0', $l[1], ['due_day' => '2026-08-31', 'partner_odoo_id' => $l[0]]], $lines)]);
            $this->assertSame('7300.000', $this->recordedEnd(), "10000 − 3×900، والقيدُ {$how}");
        }
    }

    public function test_إيجارٌ_في_العقد_وفي_المتكرّرات_يُحسب_مرّةً_أو_يُقال(): void
    {
        $this->capital();
        $this->obligation('عقد إيجار المكتب', 'الدفعة الأولى', '2026-10-01', '400');
        $this->recur('إيجار المكتب', '2026-10-01', '400', 'سنوي');
        $r = $this->cash();
        $this->assertTrue($r['recorded']['end'] === '9600.000' || $r['twice'] !== [], "المبلغُ واليومُ والاسمُ واحد، فصار {$r['recorded']['end']} بلا تنبيه");
    }

    public function test_إيجارٌ_وصلت_فاتورتُه_لا_يعود_في_المصروف_المعتاد(): void
    {
        $this->story('50000');
        $this->recur('إيجار المخزن', '2026-09-20', '75');
        $before = $this->cash()['expected']['end'];
        $this->entry('2026-09-05', [[3, '0', '75', ['due_day' => '2026-09-20']], [6, '75', '0']], ['partner_odoo_id' => 501, 'move_type' => 'in_invoice']);
        $this->assertSame('0.000', self::gap($before, $this->cash()['expected']['end']), 'الإيجارُ هو هو، وصلت فاتورتُه فقط');
    }
}
