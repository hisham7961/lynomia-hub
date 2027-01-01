<?php

namespace App\Support\Metrics\Commerce;

use App\Models\Mirror\OdooCompany;
use App\Support\Metrics\DateRange;
use App\Support\Metrics\SalesFacts;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * مجاميعُ سنةٍ أو سنتين تُقرأ مرّةً بعد كلِّ استيرادٍ لا مع كلِّ فتحةِ شاشة: قراءتُها ثوانٍ على مئات آلاف الأوامر.
 *
 * المفتاحُ يحمل ما تتبدّل به: شركاتُ المصدر، والأيّام، ولحظةُ اكتمال الاستيراد، وعملةُ العرض (ما سواها يُفصَّل بيومه)،
 * وعددُ المستندات (المحذوفُ في أودو يُخفى بلا أن يتقدّم المؤشّر). والمحفوظُ أعدادٌ ومعرّفاتٌ بلا اسمٍ ولا تحويل، ولا يُقرأ إلا بعد فحص حقِّ القارئ وتفعيلِ القدرة.
 */
final class Kept
{
    private const MINUTES = 60;

    /** @var array<string, int> يُعدّ مرّةً لكلِّ فترةٍ في عمر الشاشة */
    private array $counted = [];

    /** @param Collection<int, OdooCompany> $sources */
    public function __construct(private readonly Collection $sources, private readonly Coverage $coverage, private readonly SalesFacts $facts)
    {
    }

    /** @param \Closure(): Collection<int, \stdClass> $read @return Collection<int, \stdClass> */
    public function rows(string $what, DateRange $range, \Closure $read): Collection
    {
        $key = 'commerce:' . sha1(implode('|', [$what, $range->from(), $range->to(), (string) $this->coverage->through?->toIso8601String(), $this->counted[$range->from() . $range->to()] ??= $this->facts->documents($range)->count(), $this->facts->currency,
            ...$this->sources->pluck('id')->sort()->values()->all()]));
        $rows = Cache::remember($key, now()->addMinutes(self::MINUTES), fn (): array => $read()->map(fn ($r) => (array) $r)->all());

        return collect($rows)->map(fn (array $r) => (object) $r);
    }
}
