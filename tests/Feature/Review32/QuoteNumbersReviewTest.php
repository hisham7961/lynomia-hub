<?php

namespace Tests\Feature\Review32;

use App\Models\Company;
use App\Models\Quote;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** رقمُ العرض باتّصالاتٍ حقيقيّة: أوّلُ السنة، وجدولُ الترقيم يُفرغ، وعرضٌ داخل معاملةٍ أوسع */
class QuoteNumbersReviewTest extends TestCase
{
    protected $connectionsToTransact = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'mysql') $this->markTestSkipped('اتصالان على قاعدةٍ واحدة: MySQL وحدَه');
        $this->seedCore();
        Company::create(['name_ar' => 'شركة النخيل', 'status' => 'نشطة']);
        $year = (int) now()->format('Y');
        Quote::create(['title' => 'قديم', 'total' => 0, 'doc_no' => 'QT-' . ($year - 1) . '-0500']);
        DB::table('quote_numbers')->update(['last' => 'QT-' . ($year - 1) . '-0500']);
    }

    protected function tearDown(): void
    {
        RefreshDatabaseState::$migrated = false;
        parent::tearDown();
    }

    /** @param list<string> $hows @return list<array<string, mixed>> */
    private function together(array $hows, int $rounds): array
    {
        $at = (string) (microtime(true) + 5);
        $procs = [];
        foreach ($hows as $how) {
            $p = proc_open([PHP_BINARY, __DIR__ . '/quote_worker.php', $at, $this->owner->id, (string) $rounds, $how], [1 => ['pipe', 'w'], 2 => STDERR], $pipes, base_path(), array_filter(getenv(), 'is_string'));
            $procs[] = [$p, $pipes[1]];
        }
        $out = [];
        foreach ($procs as [$p, $o]) {
            $out[] = json_decode($said = (string) stream_get_contents($o), true) ?? ['bad' => [$said], 'max' => 99];
            proc_close($p);
        }
        fwrite(STDERR, json_encode($out, JSON_UNESCAPED_UNICODE) . "\n");

        return $out;
    }

    public function test_numbers_at_the_start_of_a_year_and_when_the_table_is_empty(): void
    {
        $year = now()->format('Y');
        $all = $this->together(['run', 'run', 'outer', 'outer'], 12);
        $this->assertSame([], array_merge(...array_column($all, 'bad')));
        $nos = Quote::where('title', 'عرض')->pluck('doc_no');
        $this->assertSame([48, "QT-$year-0001", "QT-$year-0048"], [$nos->unique()->count(), $nos->min(), $nos->max()]);
        $this->assertLessThan(5, max(array_column($all, 'max')));

        // والجدولُ يُفرغ قبل كلِّ جولة
        $all = $this->together(['run', 'run', 'outer', 'outer', 'empty'], 12);
        $this->assertLessThan(5, max(array_column($all, 'max')));
        $nos = Quote::where('title', 'عرض')->pluck('doc_no');
        $this->assertCount($nos->count(), $nos->unique(), 'رقمٌ لعرضين');
        $this->assertSame([], array_merge(...array_column($all, 'bad')));
    }
}
