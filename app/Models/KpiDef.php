<?php

namespace App\Models;

use App\Support\Insights\FigureKpi;
use App\Support\Insights\KpiMath;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

class KpiDef extends Model
{
    use HasUuid;

    protected $table = 'kpi_defs';
    protected $guarded = ['id'];
    protected $casts = ['formula' => 'array', 'target' => 'float',
        // نسبُ الهدف (v2.539): متى قِيس خطُّ الأساس — تاريخٌ لا نصّ، فيُقرأ عمرُه
        'baseline_at' => 'datetime',
        'rule_version' => 'integer', 'rule_since' => 'datetime', 'rules_before' => 'array'];

    /** كم قاعدةً سابقةً يحفظ الصفّ — وما قبلها في سجلِّ التدقيق */
    public const RULES_KEPT = 20;

    protected static function booted(): void
    {
        // **كلُّ كاتبٍ يمرّ من هنا** (الباني · إصلاحُ المكتبة · أيُّ أمرٍ لاحق): رقمٌ لا تتغيّر نسختُه مع قاعدته يكذب
        static::updating(function (self $k) {
            if (! $k->isDirty('formula') || ! hub_has_col('kpi_defs', 'rule_version')) return;
            $was = (array) $k->getOriginal('formula');
            if (KpiMath::same($was, (array) $k->formula)) return;

            $v = (int) $k->getOriginal('rule_version') ?: 1;
            $k->rules_before = array_slice([...(array) $k->getOriginal('rules_before'),
                // قاعدةٌ تسمّي شركةً تُقال لكلِّ قارئٍ بما يراه، فتُحفظ هي لا كلامُها
                ['v' => $v] + (FigureKpi::within($was) ? ['was' => $was] : ['words' => hub_kpi_explain($was)]) + [ 'until' => now()->toDateTimeString(), 'by' => auth()->id()]], -self::RULES_KEPT);
            $k->rule_version = $v + 1;
            $k->rule_since = now();
        });
    }
}
