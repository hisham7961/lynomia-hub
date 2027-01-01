<?php

namespace App\Support\Research\Way;

/**
 * لأيِّ شركةٍ هذه القراءة؟ وأتُحسب من حدود اليوم؟ `robots.txt` لا يُحسب: يُسأل عنه لنعرف ما يُسمح به.
 * و`own` لمن يباعد بين محاولاته بنفسه (صفحةٌ مراقَبة): لا توقفه راحةٌ جاء بها تعثّرُ غيره من صفحات الموقع، ويوقفه ما طلبه الموقعُ نفسُه.
 */
final readonly class Errand
{
    public function __construct(public ?string $company = null, public bool $counts = true, public bool $own = false)
    {
    }

    public static function rules(?string $company = null, bool $own = false): self
    {
        return new self($company, false, $own);
    }
}
