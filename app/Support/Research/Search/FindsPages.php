<?php

namespace App\Support\Research\Search;

/**
 * **مزوّدُ بحثٍ في الإنترنت، إن اختاره المالكُ يوماً** (القرار 31: لا مزوّدَ الآن). يعطي عناوينَ وحدَها: لا يُؤخذ من جوابه قولٌ ولا
 * رقم، بل تُفتح الصفحةُ من `Door` وتُقرأ كأيِّ صفحةٍ كتب إنسانٌ عنوانَها. ومن يبنيه يكتب معه حجزَ كلفته قبل أن يبدأ.
 */
interface FindsPages
{
    public function name(): string;

    /** @return list<array{url: string, title: string}> */
    public function find(string $words, int $most): array;
}
