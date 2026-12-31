<?php

namespace App\Support\Research\Way;

/** لأيِّ شركةٍ هذه القراءة؟ وأتُحسب من حدود اليوم؟ `robots.txt` لا يُحسب: يُسأل عنه لنعرف ما يُسمح به */
final readonly class Errand
{
    public function __construct(public ?string $company = null, public bool $counts = true)
    {
    }

    public static function rules(?string $company = null): self
    {
        return new self($company, false);
    }
}
