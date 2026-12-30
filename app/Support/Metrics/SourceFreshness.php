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
     * الأسوأُ عبر المصادر: ما لم يكتمل في واحدٍ لم يكتمل. الأوقاتُ عالميّة (UTC)، و`since_day` أوّلُ يومٍ مستورد
     * (null = التاريخُ كلُّه).
     *
     * @param  Collection<int, OdooCompany>  $sources
     * @return array{state: string, complete_through: mixed, first_completed_at: mixed, since_day: ?string}
     */
    public function for(Collection $sources, string $entityGroup): array;
}
