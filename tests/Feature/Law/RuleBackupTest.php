<?php

namespace Tests\Feature\Law;

use App\Models\LawSourceChange;
use App\Models\LawSourceWatch;
use App\Support\Law\Rules\QualifiedDesk;
use App\Support\Law\Rules\RuleDesk;
use App\Support\Law\Rules\RuleScope;
use App\Support\Law\Rules\Verdicts;
use App\Support\Law\Sources\SourceWatch;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** نسخةُ الأمس تعيد القواعد، ولا تعيد حكماً سُحب اليوم ولا تأهيلاً سُحب */
class RuleBackupTest extends TestCase
{
    use RuleFixture;

    private string $file = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootRules();
    }

    protected function tearDown(): void
    {
        if ($this->file !== '') @unlink($this->file);
        parent::tearDown();
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function ways(): iterable
    {
        yield 'دمجاً' => [[]];
        yield 'بالتفريغ' => [['--truncate' => true]];
    }

    /** @param array<string, mixed> $with */
    #[DataProvider('ways')]
    public function test_yesterdays_backup_does_not_revive_a_withdrawn_rule(array $with): void
    {
        $this->coverage();
        $kept = $this->passed($this->ready());
        $gone = $this->passed($this->ready());
        $this->backup();

        RuleDesk::withdraw($this->second, $gone, 'نُقض مصدرُها');
        QualifiedDesk::revoke($this->second, (string) $gone->qualified_id, 'انتهى ترخيصُه');
        $next = $this->written(RuleDesk::next($this->writer, $kept->rule), ['from' => '2027-02-01', 'expression' => $kept->expression]);
        $this->qualified($other = $this->person());
        $this->unasked(fn () => RuleDesk::sign($other, $next->fresh(), RuleDesk::seen($next->fresh())));
        $this->unasked(fn () => RuleDesk::approve($this->second, $next->fresh(), RuleDesk::seen($next->fresh())));
        $live = fn () => Verdicts::inForce('KW', '2027-03-10')->map(fn ($v) => (string) $v->id)->all();
        $this->assertCount(2, $live());
        $this->assertSame(0, Artisan::call('hub:import', ['file' => $this->file] + $with), Artisan::output());

        $this->assertNotContains((string) $gone->id, $live());
        $this->assertSame(['withdrawn', 'نُقض مصدرُها'], [$gone->fresh()->state, $gone->fresh()->end_reason]);
        $this->assertNull(RuleScope::qualification($this->adviser->fresh(), 'KW'));
        // حكمٌ واحدٌ للقاعدة الباقية، من الأحدث إن بقي
        $this->assertCount(2, $live());
        if ($with === []) $this->assertContains((string) $next->id, $live());
        // وما في النسخة يعود كما كان على قاعدةٍ فارغة، وتبقى بصمتُه صحيحة
        foreach (['law_rule_versions', 'law_rules', 'law_sources', 'law_packs', 'law_qualified'] as $t) DB::table($t)->delete();
        $this->assertSame(0, Artisan::call('hub:import', ['file' => $this->file]), Artisan::output());
        $this->assertSame([(string) $kept->id, (string) $gone->id], array_values(array_diff($live(), [(string) Verdicts::inForce('KW', '2027-03-10')->get(0)?->id])));
    }

    /** @param array<string, mixed> $with */
    #[DataProvider('ways')]
    public function test_yesterdays_backup_does_not_start_reading_a_page_that_was_stopped(array $with): void
    {
        SourceWatch::set($this->writer, $this->text, true);
        $c = LawSourceChange::create(['source_id' => $this->text->id, 'pack_id' => $this->pack->id, 'kind' => 'text', 'seen_at' => now(), 'added' => [[1, 'سطرٌ تجريبيّ']], 'added_count' => 1, 'rules' => []]);
        $this->backup();
        SourceWatch::set($this->writer, $this->text->fresh(), false);
        $this->assertSame(0, Artisan::call('hub:import', ['file' => $this->file] + $with), Artisan::output());
        $this->assertSame('off', LawSourceWatch::where('source_id', $this->text->id)->sole()->state);
        // وعلى قاعدةٍ فارغة تعود المتابعةُ وما رُصد
        foreach (['law_source_changes', 'law_source_watches'] as $t) DB::table($t)->delete();
        $this->assertSame(0, Artisan::call('hub:import', ['file' => $this->file]), Artisan::output());
        $this->assertSame('on', LawSourceWatch::where('source_id', $this->text->id)->sole()->state);
        $this->assertSame([[1, 'سطرٌ تجريبيّ']], LawSourceChange::query()->findOrFail($c->id)->added);
    }

    private function backup(): void
    {
        $this->artisan('hub:backup')->assertExitCode(0);
        $files = glob(storage_path('app/backups/hub-*.json')) ?: [];
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        rename($files[0], $this->file = storage_path('app/backups/rules-' . Str::random(8) . '.json'));
    }
}
