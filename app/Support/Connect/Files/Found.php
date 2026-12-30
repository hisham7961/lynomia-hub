<?php

namespace App\Support\Connect\Files;

use App\Support\Fabric\Contracts\Row;

/**
 * ما صار إليه سطرٌ من ملفّ: صفٌّ من نوعٍ من الحقائق، أو لماذا ليس صفّاً.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Files/Found.php
 */
final readonly class Found
{
    /** @param  ?array{gone: bool, revision: int, seen: string, state: ?string, day: ?string, amount: ?string, currency: ?string}  $stands */
    private function __construct(
        public string $dataset,
        public int $line,
        public ?Row $row,
        public ?string $why = null,
        public ?string $field = null,
        public ?string $otherwise = null,
        public bool $isReversal = false,
        public ?string $takesBack = null,
        public bool $wasAsked = false,
        public ?array $stands = null,
    ) {}

    /**
     * @param  ?string  $otherwise  الرقمُ الذي يقوم به الشيءُ نفسُه حيث رقّمه ملفٌّ آخر بطريقةٍ أخرى
     * @param  ?string  $takesBack  رقمُ الحركة التي يعكسها هذا السطر، في الملفّ نفسِه
     */
    public static function row(string $dataset, int $line, Row $row, ?string $otherwise = null, bool $isReversal = false, ?string $takesBack = null): self
    {
        return new self($dataset, $line, $row, otherwise: $otherwise, isReversal: $isReversal, takesBack: $takesBack);
    }

    /**
     * السطرُ نفسُه بالرقم الذي يقوم به هنا.
     *
     * @param  bool  $wasAsked  عُرف ما يقوم تحت ذلك الرقم، فلا يسأل عنه أحدٌ ثانية
     * @param  ?array{gone: bool, revision: int, seen: string, state: ?string, day: ?string, amount: ?string, currency: ?string}  $stands  null حيث لا شيء
     */
    public function with(Row $row, bool $wasAsked = false, ?array $stands = null): self
    {
        return new self($this->dataset, $this->line, $row, wasAsked: $wasAsked, stands: $stands);
    }

    /** @param  string  $why  كلمةٌ من مجموعة `lines` في `file_words.php` */
    public static function unread(string $dataset, int $line, string $why, ?string $field = null): self
    {
        return new self($dataset, $line, null, $why, $field);
    }
}
