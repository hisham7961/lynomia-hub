<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\User;

/**
 * مقارنةُ مبيعاتِ شركةٍ بفترةٍ مماثلة كما تحتاجها أداةُ الذكاء — يربطها الحسابُ المركزيّ:
 *
 * ```php
 * // AppServiceProvider::register — القناةُ الواحدة إلى SalesMetrics، ولا حسابَ في الأداة
 * $this->app->bind(SalesComparison::class, fn () => new class implements SalesComparison {
 *     public function compare(User $u, array $q): array
 *     { return SalesMetrics::compare($u, new SalesQuestion(...$q))->toArray(); }
 * });
 * ```
 *
 * وبلا ربطٍ لا تُعلَن الأداةُ ولا تعمل.
 */
interface SalesComparison
{
    /**
     * @param  array{metric:string, companyId:string, from:string, to:string, comparison:string, by:?string, limit:int, span?:?string}  $question  وسائطُ `SalesQuestion` بأسمائها
     * @return array<string, mixed>  شكلُ `SalesAnswer::toArray()`
     */
    public function compare(User $u, array $question): array;
}
