<?php

namespace Tests\Feature\Connect;

use App\Support\Platform\SchemaCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\KnocksWithMessages;
use Tests\TestCase;

/**
 * جداولُ المحرّك تذهب بما فيها وتعود كما كانت، وتبقى الحساباتُ والمصادرُ ولمن هي.
 *
 * على SQLite وحدها: تغييرُ الجداول على MySQL يُودع معاملةَ الاختبار. وهجرةُ الصعود على MySQL تُختبر مع كلِّ تشغيل.
 */
class TheTablesOfTheEngineGoAndComeBackTest extends TestCase
{
    use KnocksWithMessages;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTheDoors();
    }

    #[Test]
    public function with_rows_in_them_they_go_and_come_back_as_they_were_and_the_sources_stay(): void
    {
        if (DB::getDriverName() !== 'sqlite') self::markTestSkipped('تغييرُ الجداول يُودع معاملةَ الاختبار على MySQL');

        [$source, $door, $secret] = $this->doorOf($this->ours);
        $this->knock($door, $secret, '{"id":1001}')->assertOk();
        $steps = array_map(static fn (string $file): object => require $file, glob(database_path('migrations/2027_01_05_0001*.php')) ?: []);
        self::assertCount(4, $steps);
        $before = $this->drawn();
        $whose = static fn (): array => array_map(static fn (object $row): array => (array) $row, [...DB::table('connect_accounts')->orderBy('id')->get(['id', 'company_id', 'provider', 'state']), ...DB::table('connect_sources')->orderBy('id')->get(['id', 'company_id', 'source_key', 'state'])]);
        $were = $whose();
        self::assertGreaterThan(1, count($were));

        foreach (array_reverse($steps) as $step) $step->down();
        // وجداولُ الملفّات من هجرةٍ أخرى، فتبقى
        self::assertSame(['connect_accounts', 'connect_import_rows', 'connect_imports', 'connect_mappings', 'connect_sources'], array_keys($this->drawn()));
        self::assertSame($were, $whose());
        // قاعدةٌ بلا هذه الجداول: البابُ يجيب كأنّ العنوانَ لم يكن، ولا ينكسر
        SchemaCache::flush();
        $this->knock($door, $secret, '{"id":1002}', ['X-Shop-Message' => 'm-2'])->assertNotFound();

        foreach ($steps as $step) $step->up();
        // وتشغيلُها ثانيةً لا يغيّر شيئاً
        foreach ($steps as $step) $step->up();
        SchemaCache::flush();
        self::assertSame($before, $this->drawn());
        self::assertSame($were, $whose());
        self::assertSame([0, 0, 0], array_map(static fn (string $table): int => DB::table($table)->count(), ['connect_hooks', 'connect_deliveries', 'connect_secrets']));
    }

    /** @return array<string, array{mixed, mixed}> أعمدةُ كلِّ جدولٍ وفهارسُه */
    private function drawn(): array
    {
        $tables = array_values(array_filter(array_column(Schema::getTables(), 'name'), static fn (string $one): bool => str_starts_with($one, 'connect_')));
        sort($tables);

        return array_combine($tables, array_map(static fn (string $one): array => [Schema::getColumns($one), collect(Schema::getIndexes($one))->sortBy('name')->values()->all()], $tables));
    }
}
