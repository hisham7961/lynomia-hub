<?php

namespace Tests\Feature\Connect\Files;

use App\Models\Connect\ConnectImport;
use App\Models\Connect\ConnectSource;
use App\Models\Setting;
use App\Support\Connect\Files\Imports;
use App\Support\Connect\Files\Takes;
use App\Support\Ops\Health;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Concerns\FilesWorld;
use Tests\TestCase;

/** ما لم يتّسع له طلبُ صاحبه يُكمله الأمرُ المجدول: كلُّ ملفٍّ في دوره، ومن حيث بلغ، ثم يُمحى ما انتهى وقتُه. */
class TheMinuteCarriesWhatIsLeftTest extends TestCase
{
    use FilesWorld;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTheFiles();
    }

    #[Test]
    public function what_a_request_had_no_time_for_is_looked_at_taken_in_and_taken_back_by_the_minute(): void
    {
        $source = $this->fileSource($this->ours);
        $import = $this->left($source, 'march.sta', self::mt940('2026-03-01', '100.000', '2026-03-31', '150.500', [['2026-03-05', '50.500', 'R1']]));
        self::assertSame(ConnectImport::LOOKING, $import->state);
        $this->minute();
        self::assertSame([ConnectImport::LOOKED, 1], [$import->refresh()->state, $import->found['seen']['datasets']['movements']['rows']]);

        app(Imports::class)->take($import, $this->owner, (string) $import->looked_digest, [], null);
        $this->minute();
        self::assertSame([ConnectImport::TAKEN, null], [$import->refresh()->state, $import->file_path]);
        self::assertSame(['50.500000'], array_column($this->standing($source, 'movements'), 'amount'));

        app(Imports::class)->undo($import, $this->owner, 'It was the wrong file.');
        $this->minute();
        self::assertSame(ConnectImport::UNDONE, $import->refresh()->state);
        self::assertSame([], $this->standing($source, 'movements'));
    }

    #[Test]
    public function files_take_turns_and_one_that_was_given_less_than_a_minute_is_not_held_to_it(): void
    {
        $source = $this->fileSource($this->ours);
        // ما هو أقصرُ يُقرأ كلُّه قبل أن يُسأل عن الوقت
        $long = static fn (string $what): string => "Date,Description,Amount\n" . str_repeat("2026-03-01,{$what},1.00\n", 600);
        [$first, $second] = [$this->left($source, 'a.csv', $long('One')), $this->left($source, 'b.csv', $long('Two'))];
        ConnectImport::query()->update(['updated_at' => now()->subMinute()]);
        self::assertSame([(int) $first->id, (int) $second->id, null], [app(Takes::class)->next(), app(Takes::class)->next([(int) $first->id]), app(Takes::class)->next([(int) $first->id, (int) $second->id])]);

        // ستُّ مرّاتٍ في آخر الدقيقة، ولم يُعطَ فيها ما يكفي: لم يَمُت أحد، ودورُه الآن خلف من لم يُنظر فيه
        for ($time = 0; $time < 6; $time++) app(Takes::class)->carryOn((int) $first->id, 0, isLast: false);
        self::assertSame([ConnectImport::LOOKING, 0, null], [$first->refresh()->state, $first->tries, $first->busy_until]);
        self::assertSame((int) $second->id, app(Takes::class)->next());

        // ومن أُعطي وقتَه كلَّه ولم يتقدّم يُعدّ عليه
        ConnectImport::query()->whereKey($second->id)->update(['state' => ConnectImport::TAKING, 'taken_by' => $this->owner->id]);
        for ($time = 1; $time <= 4; $time++) {
            app(Takes::class)->carryOn((int) $second->id, 0);
            self::assertSame([ConnectImport::TAKING, $time], [$second->refresh()->state, $second->tries]);
        }
        app(Takes::class)->carryOn((int) $second->id, 0);
        self::assertSame([ConnectImport::STOPPED, 'the_worker_stopped'], [$second->refresh()->state, $second->state_why]);

        // ومن يحمله غيرُنا ليس في الدور
        ConnectImport::query()->whereKey($first->id)->update(['busy_until' => now()->addMinute()]);
        self::assertNull(app(Takes::class)->next());
        $this->travel(2)->minutes();
        self::assertSame((int) $first->id, app(Takes::class)->next());
    }

    #[Test]
    public function what_nobody_took_in_in_time_is_deleted_by_the_minute_and_said_so(): void
    {
        $source = $this->fileSource($this->ours);
        $import = $this->left($source, 'march.sta', self::mt940('2026-03-01', '100.000', '2026-03-31', '150.500', [['2026-03-05', '50.500', 'R1']]));
        $this->minute();
        $this->travel(59)->minutes();
        $this->minute();
        self::assertCount(1, Storage::disk('local')->allFiles());

        $this->travel(2)->minutes();
        $this->minute();
        self::assertSame([ConnectImport::LET_GO, 'not_taken_in_time', null], [$import->refresh()->state, $import->state_why, $import->file_path]);
        self::assertNotNull($import->file_gone_at);
        self::assertSame([], Storage::disk('local')->allFiles());
    }

    #[Test]
    public function it_runs_every_minute_says_that_it_did_and_says_when_it_could_not(): void
    {
        $its = array_values(array_filter(app(Schedule::class)->events(), static fn (Event $one): bool => str_contains((string) $one->command, 'hub:connect-files')));
        self::assertSame(['* * * * *'], array_map(static fn (Event $one): string => $one->expression, $its));
        self::assertTrue($its[0]->withoutOverlapping);
        self::assertArrayHasKey('connect-files', Health::JOBS);

        $this->minute();
        self::assertSame('ok', Setting::query()->where('key', 'heartbeat.connect-files.meta')->firstOrFail()->value['result']);

        Exceptions::fake();
        Storage::shouldReceive('disk')->andThrow(new RuntimeException('there is no disk'));
        $this->artisan('hub:connect-files')->assertFailed();
        Exceptions::assertReported(RuntimeException::class);
        self::assertSame('fail', Setting::query()->where('key', 'heartbeat.connect-files.meta')->firstOrFail()->value['result']);
    }

    /** ملفٌّ أُحضر ولم يتّسع له الطلب */
    private function left(ConnectSource $source, string $name, string $contents): ConnectImport
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'brought');
        file_put_contents($path, $contents);

        try {
            return app(Imports::class)->bring($source, $this->owner, ['name' => $name, 'extension' => pathinfo($name, PATHINFO_EXTENSION), 'bytes' => strlen($contents), 'sha256' => hash('sha256', $contents), 'path' => $path]);
        } finally {
            unlink($path);
        }
    }

    private function minute(): void
    {
        $this->artisan('hub:connect-files')->assertSuccessful();
    }
}
