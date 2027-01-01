<?php

namespace App\Support\Metrics\Books\Choices;

/** ما يُختار له: ضريبةٌ تُصنَّف للإقرار، أو حسابٌ يُقال دورُه. ولكلٍّ قائمتُه وما يقوله أودو فيه وما يجوز له منها */
interface Subject
{
    /** `tax` أو `role`، كما يُحفظ */
    public static function key(): string;

    /** القدرةُ التي تُفعَّل لكلِّ شركة */
    public static function feature(): string;

    /** @return array<string, string> الاختيارُ ⇒ اسمُه */
    public static function names(): array;

    /** ما يقوله أودو فيه الآن مختصراً: إن تبدّل سقط ما اعتُمد عليه */
    public static function facts(object $row): string;

    /** ما يجوز له من القائمة. فارغةٌ = لا يُختار له شيء @return list<string> */
    public static function allowed(object $row): array;
}
