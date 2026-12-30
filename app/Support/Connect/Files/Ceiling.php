<?php

namespace App\Support\Connect\Files;

/**
 * كم يُقرأ من ملفٍّ على الأكثر وكم يطول ذلك. ما زاد يُرفض كلُّه ولا يُقصّ.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Files/Ceiling.php
 */
final class Ceiling
{
    public const LARGEST_BYTES = 12 * 1024 * 1024;

    public const MOST_ROWS = 250_000;

    public const MOST_COLUMNS = 200;

    /** ما تحمله خليّةُ جدولٍ على الأكثر */
    public const LONGEST_CELL = 32_767;

    /** عناصرُ بعضُها داخل بعض. وأعمقُ ما يُقرأ في كشفٍ هو الرابع عشر */
    public const DEEPEST = 24;

    public const MOST_SECONDS = 240;

    private int $rows = 0;

    private readonly int $until;

    public function __construct()
    {
        $this->until = hrtime(true) + self::MOST_SECONDS * 1_000_000_000;
    }

    /** صفٌّ آخر */
    public function row(int $line): void
    {
        if (++$this->rows > self::MOST_ROWS) throw new FileRefused(FileRefused::TOO_MANY_ROWS, $line);
        if ($this->rows % 256 === 0) $this->time($line);
    }

    public function time(?int $line = null): void
    {
        if (hrtime(true) > $this->until) throw new FileRefused(FileRefused::TOO_LONG, $line);
    }
}
