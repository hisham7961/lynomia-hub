<?php

namespace Tests\Feature\Connect\Files;

use App\Models\Connect\ConnectImport;
use App\Support\Connect\Files\Imports;
use App\Support\Connect\Files\Sample;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\FilesWorld;
use Tests\Concerns\MakesAWorkbook;
use Tests\TestCase;

/** أين يقف الجدولُ في ملفّه: يُعرف في كلِّ ملفٍّ على حدة، وما قاله شخصٌ مرّةً لا يُسأل عنه كلَّ شهر. */
class WhereATableStandsTest extends TestCase
{
    use FilesWorld;
    use MakesAWorkbook;
    use RefreshDatabase;

    private const HEADINGS = 'Date,Description,Amount';

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTheFiles();
    }

    #[Test]
    public function a_file_with_more_lines_above_its_table_is_read_by_what_is_known_of_the_table(): void
    {
        $source = $this->fileSource($this->ours);
        $this->takeFile($this->readAsProposed($this->bring($source, 'january.csv', self::csv('2026-01-05', 'Invented bank', 'Account 1'))));

        $next = $this->bring($source, 'february.csv', self::csv('2026-02-05', 'Invented bank', 'Account 1', 'Printed 2026-03-01', 'Page 1'));
        self::assertSame([5, 1, 0], [$next->found['headings_at'], $next->found['seen']['read'], $next->found['seen']['refused']]);
        self::assertNotNull($next->looked_digest);
        $this->takeFile($next);

        // وملفٌّ بلا مقدّمةٍ كذلك
        $last = $this->takeFile($this->bring($source, 'march.csv', self::csv('2026-03-05')));
        self::assertSame([1, 1], [$last->found['headings_at'], $last->rows_fresh]);
        self::assertCount(3, $this->standing($source, 'movements'));
    }

    #[Test]
    public function a_line_somebody_pointed_at_is_looked_at_first_in_the_next_file(): void
    {
        // سطرٌ فوق الجدول بعرضه وكلُّه كلمات: يُظنّ أنّه العناوين
        $like = 'Invented bank,Statement of,Current account';
        $source = $this->fileSource($this->ours);
        $import = $this->bring($source, 'january.csv', self::csv('2026-01-05', $like));
        self::assertSame(['Invented bank', 'Statement of', 'Current account'], $import->found['headings']);

        $import = $this->lookAgain($import, ['headings_at' => 2]);
        self::assertSame(explode(',', self::HEADINGS), $import->found['headings']);
        $this->takeFile($this->readAsProposed($import));
        $next = $this->bring($source, 'february.csv', self::csv('2026-02-05', $like));
        self::assertSame([2, []], [$next->found['headings_at'], array_intersect(['shape_needed', 'headings_changed'], self::codes($next))]);
        $this->takeFile($next);

        // لا حيث وقفت ولا حيث يُظنّ: يُسأل عن السطر وحدَه، ولا يُسأل عن معنى الأعمدة ثانية
        $moved = $this->bring($source, 'march.csv', self::csv('2026-03-05', $like, $like));
        self::assertSame(['headings_changed'], self::codes($moved));
        $moved = $this->lookAgain($moved, ['headings_at' => 3]);
        self::assertNotNull($moved->looked_digest);
        $this->takeFile($moved);
        self::assertSame(3, $this->bring($source, 'april.csv', self::csv('2026-04-05', $like, $like))->found['headings_at']);

        // وما قيل عن مصدرٍ لا يُقرأ به غيرُه
        self::assertSame(1, $this->bring($this->fileSource($this->ours, name: 'Another bank'), 'january.csv', self::csv('2026-01-05', $like))->found['headings_at']);
    }

    #[Test]
    public function what_was_said_of_the_place_can_be_taken_back(): void
    {
        $import = $this->lookAgain($this->bring($this->fileSource($this->ours), 'january.csv', self::csv('2026-01-05', 'Invented bank')), ['headings_at' => 3, 'kind' => 'orders']);
        self::assertSame(['2026-01-05', 3, 'orders'], [$import->found['headings'][0], $import->told['headings_at'], $import->kind]);

        $import = $this->lookAgain($import, ['headings_at' => null, 'sheet' => null, 'kind' => null]);
        self::assertSame(['Date', 2, 'bank', []], [$import->found['headings'][0], $import->found['headings_at'], $import->kind, array_intersect_key($import->told, ['headings_at' => 1, 'kind' => 1])]);
    }

    #[Test]
    public function the_sheet_somebody_chose_is_read_the_next_time_and_not_asked_about_again(): void
    {
        $source = $this->fileSource($this->ours);
        $table = static fn (string $day, string $amount): array => [explode(',', self::HEADINGS), [$day, 'Invented', $amount]];
        $file = static fn (string $month): string => self::workbook(['Branch 1' => $table("2026-{$month}-05", '1.50'), 'Branch 2' => $table("2026-{$month}-06", '2.50')]);

        $import = $this->bring($source, 'january.xlsx', $file('01'));
        self::assertSame(1, $import->found['sheet']);
        $import = $this->takeFile($this->readAsProposed($this->lookAgain($import, ['sheet' => 2])));
        self::assertNull(self::with($import, 'other_sheets'));

        $next = $this->bring($source, 'february.xlsx', $file('02'));
        self::assertSame([2, null], [$next->found['sheet'], self::with($next, 'other_sheets')]);
        $this->takeFile($next);
        self::assertSame(['2.500000', '2.500000'], array_column($this->standing($source, 'movements'), 'amount'));

        // ومن لم يخترها أحدٌ يُسأل عن أخواتها كلَّ مرّة
        $other = $this->fileSource($this->ours, name: 'Another bank');
        $this->takeFile($this->readAsProposed($this->bring($other, 'january.xlsx', $file('01'))));
        self::assertSame(['sheets' => [2]], self::with($this->bring($other, 'february.xlsx', $file('02')), 'other_sheets'));
    }

    #[Test]
    public function marks_nobody_sees_do_not_make_another_word_of_it(): void
    {
        $source = $this->fileSource($this->ours);
        $import = $this->readAsProposed($this->bring($source, 'marks.csv', "\u{200F}التاريخ,البيان\u{200F},\u{202B}المبلغ\u{202C},الحالة\n2026-01-05,Invented,1.50,\u{200F}معلق\n"));
        self::assertSame(['2026-01-05' => 'pending'], array_column($this->standing($this->takeFile($import)->source, 'movements'), 'state', 'on_day'));
        $next = $this->bring($source, 'plain.csv', "التاريخ,البيان,المبلغ,الحالة\n2026-02-05,Invented,1.50,معلق\n");
        self::assertNotContains('shape_needed', self::codes($next), 'الجدولُ نفسُه بلا علاماته');
    }

    #[Test]
    public function whoever_says_what_columns_mean_sees_their_first_lines_and_their_words(): void
    {
        $lines = [];
        for ($at = 1; $at <= 90; $at++) $lines[] = sprintf('2026-01-05,Word %d,%d.50,%s,4111111111111111', $at, $at, $at % 2 === 0 ? 'Posted' : 'Pending');
        $import = $this->bring($this->fileSource($this->ours), 'words.csv', "Date,Note,Amount,Status,Card number\n" . implode("\n", $lines) . "\n");
        $raw = app(Sample::class)->raw($import);

        self::assertSame(['Date', 'Note', 'Amount', 'Status', 'Card number'], $raw['headings']);
        self::assertSame(['2026-01-05', 'Word 1', '1.50', 'Pending', ''], $raw['rows'][0]);
        self::assertSame([8, ['Pending', 'Posted'], 60, ['2026-01-05']], [count($raw['rows']), $raw['words']['Status'], count($raw['words']['Note']), $raw['words']['Date']]);
        self::assertArrayNotHasKey('Card number', $raw['words']);
    }

    /** @param  array<string, mixed>  $told */
    private function lookAgain(ConnectImport $import, array $told): ConnectImport
    {
        return $this->carried(fn (): ConnectImport => app(Imports::class)->lookAgain($import, $this->owner, $told));
    }

    private static function csv(string $day, string ...$above): string
    {
        return implode("\n", [...$above, self::HEADINGS, "{$day},Invented rent,-100.50", '']);
    }
}
