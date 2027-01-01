<?php

namespace Tests\Feature\Connect\Files;

use App\Models\Connect\ConnectImport;
use App\Support\Connect\Files\Imports;
use App\Support\Connect\Files\Shapes\Shape;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\FilesWorld;
use Tests\TestCase;

/**
 * مئتا ألف سطرٍ يحملها الأمرُ المجدول تشغيلاً بعد تشغيل: كم يأخذ كلٌّ منها من الوقت والذاكرة، وكم تشغيلاً يلزم.
 *
 * يأخذ دقائق، فلا يعمل مع الحزمة كلَّ يوم:
 * `CONNECT_LARGE_FILE=1 php -d memory_limit=256M vendor/bin/phpunit tests/Feature/Connect/Files/ALargeFileTest.php`
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Files/ALargeFileTest.php
 */
class ALargeFileTest extends TestCase
{
    use FilesWorld;
    use RefreshDatabase;

    private const LINES = 200_000;

    /** أقلُّ من الدقيقة التي يعمل فيها الأمر */
    private const SECONDS = 50;

    private const MEGABYTES = 256;

    /** @var array<string, list<array{float, float}>> */
    private array $told = [];

    #[Test]
    public function two_hundred_thousand_lines_are_carried_run_by_run_in_little_memory(): void
    {
        if (getenv('CONNECT_LARGE_FILE') !== '1') $this->markTestSkipped('مئتا ألف سطرٍ تأخذ دقائق. شغّله بـCONNECT_LARGE_FILE=1');

        $this->openTheFiles();
        $source = $this->fileSource($this->ours);
        $path = (string) tempnam(sys_get_temp_dir(), 'large');
        $out = fopen($path, 'wb');
        fwrite($out, "Transaction ID,Date,Description,Amount\n");
        for ($at = 1; $at <= self::LINES; $at++) fwrite($out, sprintf("T%d,2026-%02d-%02d,Payment %d,%d.5\n", $at, 1 + $at % 11, 13 + $at % 15, $at % 97, $at % 900));
        fclose($out);
        $imports = app(Imports::class);
        $import = $imports->now($imports->bring($source, $this->owner, ['name' => 'year.csv', 'extension' => 'csv', 'bytes' => (int) filesize($path), 'sha256' => (string) hash_file('sha256', $path), 'path' => $path], []));
        unlink($path);
        self::assertSame(ConnectImport::LOOKING, $import->state, 'لا يحمله طلبُ من أحضره');

        $this->carry('looked', $import, ConnectImport::LOOKED);
        self::assertSame(['shape_needed'], self::codes($import));
        $imports->readBy($import, $this->owner, 'Invented table', (string) $import->kind, Shape::of($import->found['proposal']), [], null);
        $this->carry('looked by its columns', $import, ConnectImport::LOOKED);
        self::assertSame([[], self::LINES], [self::codes($import), $import->found['seen']['read']]);

        $imports->take($import, $this->owner, (string) $import->looked_digest, [], null);
        $this->carry('taken in', $import, ConnectImport::TAKEN);
        self::assertSame([self::LINES, self::LINES, 0], [$import->rows_read, $import->rows_fresh, $import->rows_refused]);
        self::assertSame(self::LINES, DB::table('fabric_movements')->where('company_id', $this->ours->id)->whereNull('gone_at')->count());

        // وصفحتُه تعدّ ما وقع منه في فترةٍ مقفلة، والاسترجاعُ يعدّه وهو يذهب
        $this->artisan('hub:set', ['key' => 'finance.closed_through', 'value' => '2026-06-30'])->assertSuccessful();
        $began = hrtime(true);
        $this->actingAs($this->owner)->get(route('sources.files.show', $import->id))->assertOk()->assertSee('أُقفلت دفاترها');
        $this->told['its page'][] = [(hrtime(true) - $began) / 1e9, memory_get_peak_usage(true) / 1048576];
        self::assertLessThan(15, $this->told['its page'][0][0]);

        $imports->undo($import, $this->owner, 'It was the wrong file.');
        $this->carry('taken back', $import, ConnectImport::UNDONE);
        self::assertSame(0, DB::table('fabric_movements')->where('company_id', $this->ours->id)->whereNull('gone_at')->count());
        self::assertSame(count(array_filter(range(1, self::LINES), static fn (int $at): bool => 1 + $at % 11 <= 6)), $import->found['closed']['rows']);

        foreach ($this->told as $what => $runs) fwrite(STDERR, sprintf("\n%s: %d تشغيل، %s", $what, count($runs), implode('، ', array_map(static fn (array $one): string => sprintf('%.1f ث و%.0f م.ب', ...$one), $runs))));
        fwrite(STDERR, sprintf("\n%s، والحمل %.1f\n", DB::getDriverName(), sys_getloadavg()[0]));
    }

    private function carry(string $what, ConnectImport $import, string $until): void
    {
        while (in_array($import->refresh()->state, ConnectImport::AT_WORK, true)) {
            memory_reset_peak_usage();
            $began = hrtime(true);
            $this->artisan('hub:connect-files')->assertSuccessful();
            $run = [(hrtime(true) - $began) / 1e9, memory_get_peak_usage(true) / 1048576];
            $this->told[$what][] = $run;
            self::assertLessThan(self::SECONDS, $run[0], $what);
            self::assertLessThan(self::MEGABYTES, $run[1], $what);
            self::assertLessThan(20, count($this->told[$what]), "{$what}: لا يتقدّم");
        }
        self::assertSame($until, $import->state, "{$what}: {$import->state_why}");
    }
}
