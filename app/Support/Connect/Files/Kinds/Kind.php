<?php

namespace App\Support\Connect\Files\Kinds;

/**
 * نوعٌ من الجداول يحضره الناس: ما أسطرُه، وما يُسأل عنه شخص، وكيف تُسمّى أعمدتُه عادةً.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Files/Kinds/Kind.php
 */
final readonly class Kind
{
    /** لا رقمَ لأسطره: يرقّمها ما تقوله عن نفسها مجتمعاً (`Shape::NATURAL`) */
    public const TOGETHER = 'together';

    /**
     * @param  string  $source  نوعُ المصدر الذي يُحضر إليه
     * @param  ?string  $number  الحقلُ الذي يرقّم عمودُه المستندَ كلَّه، و`line` حيث لكلِّ سطرٍ رقم
     * @param  list<string>  $asks  ما يقوله شخصٌ حيث لا يقوله عمود. و`key` رقمُ المستند
     * @param  array<string, mixed>  $fixed
     * @param  array<string, string>  $columns  الحقلُ => مثالٌ مخترع
     * @param  list<string>  $needs
     * @param  list<array{dataset: string, fixed: array<string, mixed>, about?: array<string, string>, columns: array<string, array{0: list<string>, 1: string, 2?: array<string, mixed>}>}>  $children
     * @param  array<string, string|array{sum: string, of: string, minus?: bool}>  $sums
     */
    public function __construct(
        public string $key,
        public string $dataset,
        public string $source,
        public ?string $number,
        public array $asks,
        public array $fixed,
        public array $columns,
        public array $needs,
        public array $children,
        public array $sums,
        public bool $isPrepared,
    ) {}
}
