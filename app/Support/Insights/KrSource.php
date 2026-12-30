<?php

namespace App\Support\Insights;

use App\Models\KeyResult;
use App\Models\KpiDef;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * **مصدرُ النتيجة الرئيسية — لا يُختار ما لا يقرؤه كاتبُه.**
 *
 * القيمةُ الآليةُ يحسبها المجدولُ في سياق النظام ويكتبها في `current_value`، وهو عمودٌ يقرؤه كلُّ من
 * يرى النتيجة. فاختيارُ المصدرِ **إفشاءٌ يقرّره كاتبُه**: من يرى الفواتيرَ يقرّر أن يُعلن مجموعَها على
 * هدفٍ مشترك، ومن لا يراها لا يفتحها لنفسه بنتيجةٍ يكتبها هو.
 */
final class KrSource
{
    private const PICKED = ['source', 'src_module', 'src_col', 'src_status', 'src_record', 'src_metric', 'kpi_id'];

    /** يُنادى قبل الحفظ من أيِّ باب (الويب والـAPI والجوال والاستيراد) — ولا يمسّ من لم يغيّر المصدر، ولا سياقَ النظام */
    public static function guard(KeyResult $kr): void
    {
        $user = auth()->user();
        if (! $user || ! $kr->isDirty(self::PICKED) || self::readable($kr, $user)) return;

        throw ValidationException::withMessages(['srcModule' =>
            'مصدر القياس يقرأ وحدةً أو حقلاً أو سجلاً ليس في صلاحيتك، وقيمته تُعرض لكل من يرى النتيجة. اختر مصدراً تراه']);
    }

    public static function readable(KeyResult $kr, $user): bool
    {
        $src = hub_kr_source($kr);

        return match (true) {
            $src === 'kpi' => KpiMath::bars((array) (KpiDef::query()->whereKey((string) $kr->kpi_id)->first()->formula ?? []), $user) === [],
            in_array($src, ['count', 'sum', 'avg'], true) => KpiMath::bars(['a' => self::metric($kr)], $user) === [],
            $src === 'metric' => self::seesRecord((string) $kr->src_module, (string) $kr->src_record, $user),
            default => true,
        };
    }

    /** مقياسُ النتيجة بشكلِ مقياسِ المؤشّر */
    public static function metric(KeyResult $kr): array
    {
        return ['agg' => hub_kr_source($kr), 'module' => $kr->src_module, 'col' => $kr->src_col, 'st' => $kr->src_status];
    }

    private static function seesRecord(string $module, string $record, $user): bool
    {
        $def = hub_mod($module);
        if (! $def || ! hub_can($user, $module, 'v')) return false;

        return hub_scope(DB::table($def['table'])->whereNull('deleted_at'), $module, $user)->where('id', $record)->exists();
    }
}
