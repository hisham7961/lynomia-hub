<?php

namespace App\Http\Controllers\Api\Concerns;

/**
 * **السجلُّ بمفاتيح المخطّط** — `GET schema` يعلن `nameAr`، والسجلُّ كان يعود بعموده `name_ar`
 * وحدَه: فنحوُ ٤٠٪ من الحقول لا تُعرض على الجوال، وأسوأُ منه أنّ نموذجَ التعديل يقرؤها خاليةً
 * ثم يستبدل السجلَّ كاملاً بها **فيمحوها**. هنا يُضاف المفتاحُ المعلَنُ بجانب العمود
 * (إضافةٌ لا كسر)، فتصحّ النسخُ المثبَّتةُ على الأجهزة قبل تحديثها.
 *
 * بعد `shape` الأصل حصراً: ما أسقطه قناعُ الحقل أو السرّ **غائبٌ** عن عموده فلا مفتاحَ له.
 */
trait LogicalFieldKeys
{
    protected function shape(array $def, $row, ?string $fields = null)
    {
        $arr = parent::shape($def, $row, $fields);
        foreach ($def['fields'] as $f) {
            if ($f['key'] !== $f['col'] && array_key_exists($f['col'], $arr) && ! array_key_exists($f['key'], $arr)) {
                $arr[$f['key']] = $arr[$f['col']];
            }
        }

        return $arr;
    }
}
