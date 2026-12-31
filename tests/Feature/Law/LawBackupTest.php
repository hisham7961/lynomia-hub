<?php

namespace Tests\Feature\Law;

use App\Support\Documents\Privilege;
use App\Support\Law\EntityScope;
use App\Support\Law\GrantDesk;
use App\Support\Law\LinkDesk;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** نسخةُ الأمس تعيد البيانات، ولا تعيد فتحَ ملفٍّ قانونيٍّ أُغلق اليوم ولا ورقةٍ صارت سريةً مهنياً */
class LawBackupTest extends TestCase
{
    use LawFixture;

    private string $file = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLaw();
        $this->actingAs($this->owner);
    }

    protected function tearDown(): void
    {
        if ($this->file !== '') @unlink($this->file);
        parent::tearDown();
    }

    private function backup(): void
    {
        $this->artisan('hub:backup')->assertExitCode(0);
        $files = glob(storage_path('app/backups/hub-*.json')) ?: [];
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        rename($files[0], $this->file = storage_path('app/backups/law-' . Str::random(8) . '.json'));
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function ways(): iterable
    {
        yield 'دمجاً' => [[]];
        yield 'بالتفريغ' => [['--truncate' => true]];
    }

    /** @param array<string, mixed> $with */
    #[DataProvider('ways')]
    public function test_what_was_shut_after_the_backup_stays_shut(array $with): void
    {
        $e = $this->entity();
        $link = $this->linked($e, $this->co);
        $reader = $this->person();
        $to = $this->person(self::READ, [$this->off->id]);
        $grant = GrantDesk::give($this->owner, $e, ['user' => (string) $to->id, 'purpose' => 'مراجعةُ عقد التأسيس']);
        $doc = $this->signed(['name' => 'رأيُ المكتب']);
        $att = $this->paper('contracts', \App\Models\Contract::create(['title' => 'عقدُ التوريد', 'company_id' => $this->co->id, 'type' => 'توريد', 'status' => 'ساري'])->id);
        $open = fn () => [EntityScope::reaches($reader->fresh(), (string) $e->id), EntityScope::reaches($to->fresh(), (string) $e->id)];
        $this->assertSame([true, true], $open());
        $this->backup();

        LinkDesk::end($this->owner, $e, (string) $link->id, 'رُبطت بغير كيانها');
        GrantDesk::takeBack($this->owner, $e, (string) $grant->id, 'انتهت المراجعة');
        $this->privileged($doc);
        $this->privileged($att);
        $this->assertSame([false, false], $open());

        $this->assertSame(0, Artisan::call('hub:import', ['file' => $this->file] + $with));
        $said = Artisan::output();

        $this->assertSame([false, false], $open());
        $this->assertSame(['ended', null], [$link->fresh()->state, $link->fresh()->live_key]);
        foreach (['documents' => $doc->id, 'attachments' => $att->id] as $table => $id) {
            $now = DB::table($table)->where('id', $id)->first(['privileged_at', 'privileged_by', 'privilege_reason']);
            $this->assertNotNull($now->privileged_at, $table);
            $this->assertNotNull($now->privileged_by, $table);
            $this->assertSame('مشورةُ المكتب في نزاع التوريد', $now->privilege_reason);
        }
        $this->assertStringContainsString('ربط الملفات القانونية بالشركات: أُوقف بعد النسخة فبقي موقوفاً: ' . $this->co->name_ar, $said);
        $this->assertStringContainsString('أوراقٌ وُسمت سريةً مهنياً بعد النسخة فبقيت سرية. العدد: 2', $said);
        $this->assertStringNotContainsString('رأيُ المكتب', $said);
    }

    public function test_what_was_open_then_and_now_returns_as_it_was_and_nothing_is_said(): void
    {
        $e = $this->entity();
        $link = $this->linked($e, $this->co);
        $doc = $this->privileged($this->signed());
        $f = $this->fact($e, 'branch', ['label' => 'فرعُ السالمية', 'country' => 'KW']);
        $this->backup();
        // رُفعت بعدها: تعود سريةً كما في النسخة، فالأمانُ في الأضيق
        Privilege::lift($this->owner, $doc, 'أُرسلت إلى الطرف الآخر');

        $this->assertSame(0, Artisan::call('hub:import', ['file' => $this->file]));
        $said = Artisan::output();
        $this->assertSame('verified', $link->fresh()->state);
        $this->assertNotNull($doc->fresh()->privileged_at);
        $this->assertSame('فرعُ السالمية', $f->fresh()->said()['label']);
        $this->assertStringNotContainsString('ربط الملفات القانونية', $said);
        $this->assertStringNotContainsString('وُسمت سريةً مهنياً بعد النسخة', $said);
    }
}
