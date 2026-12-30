<?php

namespace App\Support\Metrics\Commerce;

use App\Models\Mirror\OdooCompany;
use Illuminate\Support\Facades\Cache;

/**
 * **ما يُفتح يُحسب بعد كلِّ استيرادٍ لا عند فتحه**: قراءاتُ السنة والسنتين ثوانٍ، والاستيرادُ كلَّ ربع ساعةٍ يبطل
 * محفوظَها (`Kept`). فيُعاد حسابُها في عمله هو، لكلِّ شركةٍ فتح أحدٌ شاشتَها في آخر يوم. ولا يتبدّل رقمٌ ولا تاريخُه.
 */
final class Warm
{
    private const HOURS = 24;

    public static function opened(string $what, string $companyId): void
    {
        Cache::put("commerce:opened:{$what}:{$companyId}", true, now()->addHours(self::HOURS));
    }

    /** @param int $seconds لا تبدأ شركةٌ بعدها @return int كم كتاباً حُسب */
    public static function books(int $seconds): int
    {
        $until = microtime(true) + $seconds;
        $n = 0;
        foreach (OdooCompany::query()->whereNotNull('company_id')->orderBy('company_id')->distinct()->pluck('company_id') as $id) {
            foreach (['customers' => fn () => self::customers((string) $id), 'stock' => fn () => StockBook::forCompany((string) $id)->rows(), 'classes' => fn () => ProductClasses::forCompany((string) $id)] as $what => $read) {
                if (! Cache::has("commerce:opened:{$what}:{$id}")) continue;
                if (microtime(true) > $until) return $n;
                try {
                    $read();
                    $n++;
                } catch (\Throwable $e) {
                    report($e);   // تهيئةٌ لا غير: من يفتح الشاشةَ يحسبها، والاستيرادُ لا يفشل بها
                }
            }
        }

        return $n;
    }

    private static function customers(string $id): void
    {
        $b = CustomerBook::forCompany($id);
        $b->lapsed();
        $b->segments();
    }
}
