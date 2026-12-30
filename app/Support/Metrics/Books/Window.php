<?php

namespace App\Support\Metrics\Books;

use App\Support\Metrics\DateRange;

/** ما يُقرأ فعلاً من السؤال بعد معرفة حداثة الدفتر: الفترةُ (أو اليومُ) ومقابلُها، أو سببُ ألّا رقم */
final readonly class Window
{
    /** @param list<string> $notes */
    public function __construct(
        public ?string $stop,
        public ?string $detail,
        public DateRange $range,
        public ?DateRange $before = null,
        public ?string $beforeStop = null,   // نصُّ سببِ غياب المقارنة وحدها
        public array $notes = [],
        public ?string $through = null,
        public bool $whole = true,           // أيّامُ السؤال كلُّها مكتملةُ الاستيراد — ما دونها لا يُحكم عليه آليّاً
        public int $held = 0,
    ) {
    }

    public function day(): string
    {
        return $this->range->to();
    }
}
