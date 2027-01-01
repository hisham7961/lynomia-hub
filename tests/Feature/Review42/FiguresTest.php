<?php

namespace Tests\Feature\Review42;

use App\Support\Ai\Verify\Checks\FiguresFromTheData;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** مراجعةُ الدفعة 42: العددُ الصغيرُ بلا وحدة */
class FiguresTest extends TestCase
{
    private const DATA = ['project' => '[P]', 'progress' => 40, 'tasks' => ['open' => 12, 'late' => 4, 'done' => 31], 'deadline' => '2026-09-30', 'note' => 'تأخر المورد'];

    /** ما ليس عدّاً، أو عدُّ القارئ نفسِه @return array<string, array{string}> */
    public static function sound(): array
    {
        $all = ["1. راجع المورد\n2. أغلق المتأخر\n3. حدّث الموعد", "1) راجع المورد\n2) أغلق المتأخر\n3) حدّث", 'الموعد 30 سبتمبر 2026.', 'الموعد ٣٠/٩/٢٠٢٦.', 'الموعد 2026-09-30.', 'المهام المفتوحة ١٢ والمتأخرة ٤.', 'السجل 3f2b8c1a-1111-4222-8333-123456789012 متأخر.', 'الساعة 10:30 صباحاً.', 'الربع Q3.',
            'الدعم 24/7.', '12 مهمة مفتوحة، 4 منها متأخرة، و31 منجزة.', 'الإصدار 2.5.1 جاهز.', 'أُنجز 31 من 43.', 'هناك 3 أمور تحتاج انتباهاً: المورد، والموعد، والمهام المتأخرة.', 'أهم 3 نقاط: المورد والموعد والتأخير.', 'بقي 8 مهام غير متأخرة.', 'المرحلة 2 بدأت.'];

        return array_combine($all, array_map(fn ($t) => [$t], $all));
    }

    #[DataProvider('sound')]
    public function test_it_is_left_alone(string $text): void
    {
        $this->assertNull(FiguresFromTheData::note($text, self::DATA));
    }

    /** @return array<string, array{string, string}> */
    public static function invented(): array
    {
        $all = ['المهام المفتوحة 57.' => '57', 'المهام المفتوحة ٥٧.' => '57', 'لدينا 23 عميلاً.' => '23', 'تأخر 17 يوماً.' => '17', 'استقال 9 موظفين.' => '9', 'المتأخرة 7.' => '7', 'النسبة ٨٨٪.' => '88', 'المهام: 12، 4، 66.' => '66', 'تأخرنا من 5 إلى 14 يوماً.' => '14'];
        $out = [];
        foreach ($all as $t => $n) $out[$t] = [$t, $n];

        return $out;
    }

    #[DataProvider('invented')]
    public function test_it_is_named(string $text, string $n): void
    {
        $note = strtr((string) FiguresFromTheData::note($text, self::DATA), array_combine(['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'], range(0, 9)));
        $this->assertStringContainsString($n, $note);
    }

    /** قائمةٌ طويلةٌ واحدةٌ في البيانات لا تُسكت عن كلِّ عددٍ دونها */
    public function test_one_long_list_does_not_silence_every_small_number(): void
    {
        $data = self::DATA + ['weekly' => array_map(fn ($i) => ['w' => "2026-W$i", 'v' => 50 + $i], range(10, 49))];
        $this->assertStringContainsString('23', (string) FiguresFromTheData::note('استقال 23 موظفاً.', $data));
    }
}
