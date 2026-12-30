<?php

namespace App\Support\Metrics;

use App\Models\Mirror\OdooCompany;
use Illuminate\Support\Collection;

/**
 * حداثةُ المصدر كما يعرّفها العقد. الربطُ في `AppServiceProvider`، ويُبدَّل بـ`Sources\MirrorFreshness` عند الجمع.
 * المؤشّراتُ تقرأ التواريخَ لا `state`، فلا تتوقّف على مفرداته.
 */
interface SourceFreshness
{
    /**
     * الأسوأُ عبر المصادر: ما لم يكتمل في واحدٍ لم يكتمل. الوقتُ لحظةٌ بمنطقتها، والنصُّ العاري عالميّ (UTC). و`since_day`
     * أوّلُ يومٍ له مستندٌ يدخل المؤشّر (null = لا مستندَ قطّ). و`held` اختياريّ: صفوفٌ وصلت ولم تُحفظ.
     *
     * @param  Collection<int, OdooCompany>  $sources
     * @param  string  $entityGroup  `orders` أو `invoices`
     * @return array{state: string, complete_through: mixed, first_completed_at: mixed, since_day: ?string, held?: int}
     */
    public function for(Collection $sources, string $entityGroup): array;
}
