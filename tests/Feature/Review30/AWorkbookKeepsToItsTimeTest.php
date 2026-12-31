<?php

namespace Tests\Feature\Review30;

use App\Support\Connect\Files\Ceiling;
use App\Support\Connect\Files\FileRefused;
use App\Support\Connect\Files\Workbook;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\MakesAWorkbook;
use Tests\TestCase;

class AWorkbookKeepsToItsTimeTest extends TestCase
{
    use MakesAWorkbook;

    /** ملفٌّ من تسعة كيلوبايت، أوراقُه كلُّها جزءٌ واحدٌ صفوفُه فارغة: لا يُسأل عن الوقت أبداً، فيقف طلبُ الرفع ثم أمرُ الدقيقة ما شاء كاتبُه */
    #[Test]
    public function rows_with_nothing_in_them_do_not_outlast_the_time_that_was_given(): void
    {
        $sheets = implode('', array_map(static fn (int $nth): string => "<sheet name=\"S{$nth}\" sheetId=\"{$nth}\" r:id=\"rId1\"/>", range(1, 60)));
        $path = (string) tempnam(sys_get_temp_dir(), 'made');
        file_put_contents($path, self::workbook(['A' => [['Date']]], [
            'xl/workbook.xml' => '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><workbookPr/><sheets>' . $sheets . '</sheets></workbook>',
            'xl/worksheets/sheet1.xml' => '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>' . str_repeat('<row r="1"/>', 300_000) . '</sheetData></worksheet>',
        ]));
        self::assertLessThan(20_000, filesize($path));

        $why = null;
        try {
            Ceiling::within(0.5, static function () use ($path): void {
                foreach ((new Workbook($path))->rows() as $row) unset($row);
            });
        } catch (FileRefused $refused) {
            $why = $refused->why;
        } finally {
            unlink($path);
        }

        self::assertNotNull($why, 'قُرئ إلى آخره وقد انتهى وقتُه');
    }
}
