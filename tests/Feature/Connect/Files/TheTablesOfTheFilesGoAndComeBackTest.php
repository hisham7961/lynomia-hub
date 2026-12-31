<?php

namespace Tests\Feature\Connect\Files;

use App\Models\Connect\ConnectImport;
use App\Models\Connect\ConnectSource;
use App\Support\Platform\SchemaCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\FilesWorld;
use Tests\TestCase;

/**
 * جداولُ الملفّات تذهب وتعود كما كانت. وما دخل منها حقائقُ تبقى، فلا يكرّرها كشفٌ يُرفع بعد ذلك.
 *
 * على SQLite وحدها: تغييرُ الجداول على MySQL يُودع معاملةَ الاختبار. وهجرةُ الصعود على MySQL تُختبر مع كلِّ تشغيل.
 */
class TheTablesOfTheFilesGoAndComeBackTest extends TestCase
{
    use FilesWorld;
    use RefreshDatabase;

    private const TABLES = ['connect_import_rows', 'connect_imports', 'connect_mappings'];

    #[Test]
    public function they_go_with_what_is_in_them_and_what_came_in_is_not_brought_twice_after_that(): void
    {
        if (DB::getDriverName() !== 'sqlite') self::markTestSkipped('تغييرُ الجداول يُودع معاملةَ الاختبار على MySQL');

        $this->openTheFiles();
        $this->travelTo('2026-04-10 09:00:00');
        $statement = self::mt940('2025-12-31', '100.000', '2026-01-31', '110.000', [['2026-01-05', '15.000', 'A1'], ['2026-01-06', '-5.000', 'A2']]);
        $source = $this->fileSource($this->ours);
        self::assertSame(2, $this->takeFile($this->bring($source, 'january.sta', $statement))->rows_fresh - 1, 'two movements and the balance of its last day');
        $drawn = static fn (): array => array_map(static fn (string $one): array => Schema::hasTable($one) ? [Schema::getColumns($one), collect(Schema::getIndexes($one))->sortBy('name')->values()->all()] : [], self::TABLES);
        [$were, $stood] = [$drawn(), $this->standing($source, 'movements')];
        self::assertCount(2, $stood);
        $step = require database_path('migrations/2027_01_05_000301_create_connect_import_tables.php');

        $step->down();
        SchemaCache::flush();
        self::assertSame([[], [], []], $drawn());
        self::assertEquals($stood, $this->standing($source, 'movements'));
        self::assertSame(1, ConnectSource::query()->whereKey($source->id)->count());
        $this->artisan('hub:connect-files')->assertSuccessful();

        // وتشغيلُها ثانيةً لا يغيّر شيئاً
        foreach ([1, 2] as $_) $step->up();
        SchemaCache::flush();
        self::assertSame($were, $drawn());
        self::assertSame(0, ConnectImport::query()->count());

        $again = $this->takeFile($this->bring($source, 'january.sta', $statement));
        self::assertSame([ConnectImport::TAKEN, 0, 3], [$again->state, $again->rows_fresh, $again->rows_same]);
        self::assertEquals($stood, $this->standing($source, 'movements'));
    }
}
