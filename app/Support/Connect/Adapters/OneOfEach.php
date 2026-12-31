<?php

namespace App\Support\Connect\Adapters;

use App\Support\Connect\Contracts\ShapesARow;
use App\Support\Connect\Manifest\Place;

/**
 * يصنع صفّاً من كلِّ شيءٍ في قائمةٍ جاءت مع سؤالٍ تابعٍ لصفّ: مرتجعاتُ طلبٍ لا يقولها إلا الطلبُ نفسُه. ويحفظ كلٌّ تحت
 * `of` ما وُجد فيه. وحيث لا قائمةَ كهذه فالجوابُ غيرُ ما وُصف، ويمضي صفّاً بلا رقمٍ فيُنحّى ويُرى.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Adapters/OneOfEach.php
 */
final readonly class OneOfEach implements ShapesARow
{
    public function __construct(private string $list) {}

    public function shape(string $dataset, array $told): array
    {
        $things = Place::read($this->list)->in($told)[1];

        if (! is_array($things) || ! array_is_list($things)) {
            return [['of' => $told]];
        }

        return array_map(static fn (mixed $one): array => ['of' => $told] + (is_array($one) ? $one : []), $things);
    }
}
