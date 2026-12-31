<?php

namespace App\Support\Connect\Files;

use Closure;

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

    /** كشوفٌ في ملفٍّ واحد: سنةٌ من الأيّام لخمسة حسابات. يُقاس كلٌّ منها على ما يشاركه أيّامَه */
    public const MOST_STATEMENTS = 2_000;

    /** ما تحمله خليّةُ جدولٍ على الأكثر */
    public const LONGEST_CELL = 32_767;

    /** عناصرُ بعضُها داخل بعض. وأعمقُ ما يُقرأ في كشفٍ هو الرابع عشر */
    public const DEEPEST = 24;

    public const MOST_SECONDS = 240;

    /** متى ينتهي وقتُ العمل الجاري كلِّه، بساعة العمليّة */
    private static ?int $ends = null;

    private int $rows = 0;

    /** خطواتٌ لا تأتي بصفّ: عنصرٌ فارغ، أو سطرٌ بلا شيء */
    private int $steps = 0;

    private readonly int $until;

    public function __construct()
    {
        $this->until = min(hrtime(true) + self::MOST_SECONDS * 1_000_000_000, self::$ends ?? PHP_INT_MAX);
    }

    /**
     * عملٌ له وقتُه كلُّه، مهما قُرئ الملفُّ فيه من مرّة: طلبُ شخصٍ ينتظر، أو دقيقةٌ من الأمر المجدول.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public static function within(float $seconds, Closure $work): mixed
    {
        [$before, self::$ends] = [self::$ends, hrtime(true) + (int) ($seconds * 1_000_000_000)];

        try {
            return $work();
        } finally {
            self::$ends = $before;
        }
    }

    /** أانقضى وقتُ العمل الجاري؟ يُسأل بين صفحةٍ وصفحة */
    public static function isOver(): bool
    {
        return self::$ends !== null && hrtime(true) > self::$ends;
    }

    /** صفٌّ آخر */
    public function row(int $line): void
    {
        if (++$this->rows > self::MOST_ROWS) throw new FileRefused(FileRefused::TOO_MANY_ROWS, $line);
        if ($this->rows % 256 === 0) $this->time($line);
    }

    /** خطوةٌ أخرى قد لا يتبعها صفّ. حلقةٌ لا تأتي بصفوفٍ لا يوقفها عددُها، فتُسأل الساعةُ فيها */
    public function step(?int $line = null): void
    {
        if (++$this->steps % 1024 === 0) $this->time($line);
    }

    public function time(?int $line = null): void
    {
        if (hrtime(true) > $this->until) throw new FileRefused(FileRefused::TOO_LONG, $line);
    }
}
