<?php

namespace App\Support\Fabric\Datasets;

use InvalidArgumentException;

/**
 * حقلٌ في نوع. `person` لا يدخل إلا بصمةً صُنعت لهذه الشركة، و`private` نصُّ بنكٍ له حقُّه ولا يُسلَّم لنموذج.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Datasets/Field.php
 */
final class Field
{
    public const TYPES = ['text', 'code', 'key', 'country', 'currency', 'money', 'rate', 'quantity', 'decimal', 'integer', 'flag', 'moment', 'day', 'one_of', 'person', 'private', 'list', 'map'];

    /** @param list<string> $words ما يجوز في `one_of` */
    private function __construct(public readonly string $key, public readonly string $type, public readonly bool $isRequired, public readonly array $words) {}

    /** `money!` مبلغٌ لا بدّ منه، و`one_of:a,b` إحدى هاتين الكلمتين */
    public static function read(string $key, string $told): self
    {
        [$type, $words] = [...explode(':', $told, 2), ''];
        $isRequired = str_ends_with($type, '!');
        $type = rtrim($type, '!');
        if (! in_array($type, self::TYPES, true) || ($type === 'one_of') === ($words === '')) throw new InvalidArgumentException("الحقل {$key} معرَّفٌ هكذا: {$told}");

        return new self($key, $type, $isRequired, $words === '' ? [] : explode(',', $words));
    }

    public function isAboutAPerson(): bool
    {
        return $this->type === 'person';
    }
}
