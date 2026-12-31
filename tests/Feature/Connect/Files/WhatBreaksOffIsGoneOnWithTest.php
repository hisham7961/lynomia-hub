<?php

namespace Tests\Feature\Connect\Files;

use App\Models\Connect\ConnectImport;
use App\Models\Connect\ConnectImportRow;
use App\Models\Connect\ConnectSource;
use App\Models\Role;
use App\Support\Connect\Contracts\SaysWhetherToRead;
use App\Support\Connect\Files\Ceiling;
use App\Support\Connect\Files\ForAWhile;
use App\Support\Connect\Files\Imports;
use App\Support\Connect\Files\Takes;
use App\Support\Fabric\Contracts\SourceScope;
use App\Support\Fabric\Contracts\Span;
use App\Support\Fabric\Contracts\Taken;
use App\Support\Fabric\Contracts\TakesFactsIn;
use App\Support\Fabric\Contracts\Taking;
use App\Support\Fabric\Intake\Intake;
use App\Support\Fabric\Keep\Retention;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;
use Tests\Concerns\FilesWorld;
use Tests\TestCase;

/**
 * لا عاملَ طوابيرَ في Hub: العملُ يُحمل دقيقةً بعد دقيقة، ويموت من يحمله، ويتغيّر ما حوله وهو في وسطه. فلا يدخل شيءٌ مرّتين،
 * ولا يُقال «أُدخل» عمّا لم يدخل كلُّه، ولا يكتب من أُخذ مكانُه.
 */
class WhatBreaksOffIsGoneOnWithTest extends TestCase
{
    use FilesWorld;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTheFiles();
    }

    #[Test]
    public function what_does_not_fit_into_one_run_goes_on_in_the_next_and_no_page_comes_in_twice(): void
    {
        $source = $this->fileSource($this->ours);
        $import = $this->looked($source, 2300);
        $pages = $this->afterEachPage(static fn () => self::timeIsOver());
        $import = app(Imports::class)->take($import, $this->owner, (string) $import->looked_digest, [], null);

        $runs = [];
        for ($run = 0; $run < 10 && $import->refresh()->state === ConnectImport::TAKING; $run++) {
            app(Takes::class)->carryOn((int) $import->id, 600);
            $runs[] = [$import->refresh()->state, $import->rows_read, $import->busy_until, $import->tries];
        }

        // الثالثةُ أدخلت آخرَ صفحةٍ وانتهى وقتُها، والرابعةُ وجدت كلَّ شيءٍ قد دخل
        self::assertSame([[ConnectImport::TAKING, 1000, null, 0], [ConnectImport::TAKING, 2000, null, 0], [ConnectImport::TAKING, 2300, null, 0], [ConnectImport::TAKEN, 2300, null, 0]], $runs);
        self::assertSame([1000, 1000, 300], $pages->getArrayCopy(), 'each page went through the door once');
        self::assertSame([2300, 0, 0], [$import->rows_fresh, $import->rows_same, $import->rows_refused]);
        self::assertCount(2300, $this->standing($source, 'movements'));
        self::assertNull($import->file_path);
    }

    #[Test]
    public function whoever_was_taken_over_from_writes_nothing_more(): void
    {
        $source = $this->fileSource($this->ours);
        $import = $this->looked($source, 1500);
        // عاملٌ آخر أخذ العملَ بعد الصفحة الأولى: ظُنّ الأوّلُ ميّتاً
        $this->afterEachPage(static fn () => ConnectImport::query()->where('state', ConnectImport::TAKING)->increment('turn'));
        $import = $this->takeFile($import);
        self::assertSame([ConnectImport::TAKING, 1000], [$import->state, $import->rows_read], 'the page it had in hand stands, and it goes on with none after it');

        app(Takes::class)->carryOn((int) $import->id, 600);
        self::assertSame(1000, $import->refresh()->rows_read, 'nobody else touches it while it is held');
        $this->travel(4)->minutes();
        $this->app->forgetInstance(TakesFactsIn::class);
        $this->app->bind(TakesFactsIn::class, Intake::class);
        app(Takes::class)->carryOn((int) $import->id, 600);
        self::assertSame([ConnectImport::TAKEN, 1500, 1500], [$import->refresh()->state, $import->rows_read, $import->rows_fresh]);
        self::assertCount(1500, $this->standing($source, 'movements'));
    }

    #[Test]
    public function work_that_dies_again_and_again_is_told_and_does_not_stay_under_way(): void
    {
        $source = $this->fileSource($this->ours);
        $import = $this->looked($source, 3);
        $import = app(Imports::class)->take($import, $this->owner, (string) $import->looked_digest, [], null);
        // أربعةٌ أخذوه ولم يعد منهم أحد
        ConnectImport::query()->whereKey($import->id)->update(['tries' => 4, 'busy_until' => now()->subMinute()]);
        app(Takes::class)->carryOn((int) $import->id, 600);
        self::assertSame([ConnectImport::STOPPED, 'the_worker_stopped', null], [$import->refresh()->state, $import->state_why, $import->taken_key]);

        self::assertSame([ConnectImport::TAKEN, 3], [$this->takeFile($import)->state, $import->refresh()->rows_fresh], 'a person can go on with it');
    }

    #[Test]
    public function a_look_that_takes_too_long_waits_for_the_minute_and_is_refused_only_there(): void
    {
        $source = $this->fileSource($this->ours);
        $import = app(Imports::class)->bring($source, $this->owner, $this->onDisk('bank.csv', self::table(600)));
        app(Takes::class)->carryOn((int) $import->id, 0, isLast: false);
        self::assertSame([ConnectImport::LOOKING, null], [$import->refresh()->state, $import->busy_until], 'it is left for the scheduled run');

        app(Takes::class)->carryOn((int) $import->id, 0);
        self::assertSame([ConnectImport::LET_GO, 'takes_too_long', null], [$import->refresh()->state, $import->state_why, $import->file_path]);
        self::assertSame([], Storage::disk('local')->allFiles());
    }

    #[Test]
    public function a_door_that_closes_in_the_middle_stops_it_and_turns_no_line_down(): void
    {
        $source = $this->fileSource($this->ours);
        $import = $this->looked($source, 1500);
        $this->afterEachPage(fn () => $this->turn($this->ours, false));
        $import = $this->takeFile($import);
        self::assertSame([ConnectImport::STOPPED, 'center_off', 1000, 1000, 0], [$import->state, $import->state_why, $import->rows_read, $import->rows_fresh, $import->rows_refused]);

        // والبابُ نفسُه يردّ الصفحةَ كلَّها إن سبق إطفاؤه سؤالَنا: لا تُكتب أسطراً مردودة
        $this->turn($this->ours, true);
        $next = $this->looked($other = $this->fileSource($this->ours, name: 'Another account'), 5);
        $this->app->bind(SaysWhetherToRead::class, static fn () => new class implements SaysWhetherToRead
        {
            public function whyNot(string $company): ?string
            {
                return null;
            }
        });
        $this->app->bind(TakesFactsIn::class, fn (): TakesFactsIn => $this->door(fn () => $this->turn($this->ours, false), null));
        $next = $this->takeFile($next);
        self::assertSame([ConnectImport::STOPPED, 'center_off', 0, 0], [$next->state, $next->state_why, $next->rows_read, $next->rows_refused]);
        self::assertSame(0, ConnectImportRow::query()->where('connect_import_id', $next->id)->count());
        self::assertSame([], $this->standing($other, 'movements'));
    }

    #[Test]
    public function whoever_asked_and_may_not_any_more_is_not_served_in_the_background(): void
    {
        $source = $this->fileSource($this->ours);
        $person = $this->personWith(['v' => 1, 'connect' => 1], [$this->ours], ['fin' => ['v' => 1, 'fieldsec' => 1], 'banks' => ['v' => 1, 'fieldsec' => 1]]);
        $import = $this->bring($source, 'bank.csv', self::table(3), by: $person);
        self::assertSame(ConnectImport::LOOKED, $import->state);
        $import = $this->readAsProposed($import);
        $import = app(Imports::class)->take($import, $person, (string) $import->looked_digest, [], null);

        Role::query()->whereKey($person->role_id)->update(['matrix' => json_encode(['apis' => ['v' => 1, 'connect' => 1]])]);
        app(Takes::class)->carryOn((int) $import->id, 600);
        self::assertSame([ConnectImport::STOPPED, 'not_allowed_any_more'], [$import->refresh()->state, $import->state_why]);
        self::assertSame([], $this->standing($source, 'movements'));
    }

    #[Test]
    public function what_the_company_no_longer_keeps_is_told_before_it_is_taken(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-06-30 09:00:00', 'UTC'));
        $source = $this->fileSource($this->ours);
        $head = "Date,Transaction ID,Description,Amount\n";
        $this->takeFile($this->readAsProposed($this->bring($source, 'old.csv', $head."2026-01-13,T1,One,10.00\n")));
        app(Retention::class)->choose((string) $this->ours->id, 'movements', 90, 'نكتفي بثلاثة أشهر', $this->owner);

        $import = $this->bring($source, 'all.csv', $head."2026-01-13,T1,One and what it was for,10.00\n2026-01-14,T2,Two,20.00\n2026-06-20,T3,Three,30.00\n");
        self::assertSame(['past_keeping' => 1], $import->found['seen']['reasons'], 'what stands is still heard, however old');
        self::assertSame([['line' => 3, 'why' => 'past_keeping', 'field' => 'booked_on']], array_map(static fn (array $one): array => ['line' => $one['line'], 'why' => $one['why'], 'field' => $one['field']], $import->found['seen']['lines']));

        $import = $this->takeFile($import);
        self::assertSame([3, 1, 1, 1], [$import->rows_read, $import->rows_fresh, $import->rows_changed, $import->rows_refused], 'and what was told is what was done');
        self::assertSame(['past_keeping'], ConnectImportRow::query()->where('connect_import_id', $import->id)->where('was', ConnectImportRow::REFUSED)->pluck('why')->all());
    }

    #[Test]
    public function a_point_somebody_confirmed_holds_for_the_numbers_they_saw(): void
    {
        $source = $this->fileSource($this->ours, 'table', 'Prices of an invented supplier', 'USD');
        $list = "Item code,Item name,Price,Currency\nA-1,Invented lamp,%s,USD\nA-2,Invented chair,%s,USD\n";
        $this->takeFile($this->readAsProposed($this->bring($source, 'march.csv', sprintf($list, '12.40', '20.00'))));
        $april = $this->bring($source, 'april.csv', sprintf($list, '11.00', '20.00'));
        self::assertSame(['rows' => 1], self::with($april, 'changes_what_stands'));

        // دخل بينهما ملفٌّ آخر: ما كان يُغيّر سطراً صار يغيّر سطرين، ولم يرَ ذلك أحد
        $this->takeFile($this->bring($source, 'may.csv', sprintf($list, '12.40', '21.00')));
        $april = $this->takeFile($april);
        self::assertSame([ConnectImport::LOOKED, 'looked_anew', ['rows' => 2]], [$april->state, $april->state_why, self::with($april, 'changes_what_stands')]);
        self::assertSame(['12.400000', '21.000000'], array_column($this->standing($source, 'listings'), 'price'));
        self::assertSame(ConnectImport::TAKEN, $this->takeFile($april)->state, 'and once it is seen it is taken');
    }

    #[Test]
    public function an_undoing_that_breaks_off_is_not_told_as_if_the_file_were_in(): void
    {
        $source = $this->fileSource($this->ours);
        $import = $this->takeFile($this->looked($source, 1200));
        $this->app->bind(TakesFactsIn::class, fn (): TakesFactsIn => $this->door(null, static fn () => self::timeIsOver()));
        $import = app(Imports::class)->undo($import, $this->owner, 'It was the wrong file.');
        app(Takes::class)->carryOn((int) $import->id, 600);
        self::assertSame([ConnectImport::UNDOING, 500], [$import->refresh()->state, $import->rows_gone], 'half a page of the file at a time');

        // انقطع وقد ذهب بعضُه
        ConnectImport::query()->whereKey($import->id)->update(['tries' => 9]);
        app(Takes::class)->carryOn((int) $import->id, 600);
        self::assertSame([ConnectImport::STOPPED, 'undoing_broke_off', null], [$import->refresh()->state, $import->state_why, $import->taken_key]);

        $this->app->bind(TakesFactsIn::class, Intake::class);
        self::assertSame([ConnectImport::UNDONE, 1200], [$this->undoFile($import)->state, $import->refresh()->rows_gone]);
        self::assertSame([], $this->standing($source, 'movements'));
    }

    #[Test]
    public function what_stood_before_and_is_no_longer_kept_cannot_come_back_and_nothing_is_undone_by_halves(): void
    {
        $source = $this->fileSource($this->ours, 'table', 'Prices of an invented supplier', 'USD');
        $list = "Item code,Item name,Price,Currency\nA-1,Invented lamp,%s,USD\nA-2,Invented chair,20.00,USD\n";
        $this->takeFile($this->readAsProposed($this->bring($source, 'march.csv', sprintf($list, '12.40'))));
        $second = $this->takeFile($this->bring($source, 'april.csv', sprintf($list, '11.00')));
        self::assertSame(['11.000000', '20.000000'], array_column($this->standing($source, 'listings'), 'price'));
        self::assertSame(1, DB::table('fabric_records')->where('connect_source_id', $source->id)->whereNull('live_key')->delete(), 'the state of March is gone');

        self::assertRefused('earlier_state_not_kept', fn () => $this->undoFile($second));
        self::assertSame(ConnectImport::TAKEN, $second->refresh()->state);
        self::assertSame(['11.000000', '20.000000'], array_column($this->standing($source, 'listings'), 'price'));

        // وفي ملفٍّ كبيرٍ يُعرف ذلك حيث يُسترجع: يعود كما كان وقد قيل لماذا
        ConnectImport::query()->whereKey($second->id)->update(['rows_read' => 6000]);
        $second = $this->undoFile($second->refresh());
        self::assertSame([ConnectImport::TAKEN, 'earlier_state_not_kept', null, 0], [$second->state, $second->state_why, $second->undone_by, $second->rows_gone]);
        self::assertNotNull($second->taken_key, 'and the same file cannot come in beside it');
    }

    #[Test]
    public function somebody_who_lets_it_go_while_it_is_looked_at_is_heard(): void
    {
        $source = $this->fileSource($this->ours);
        $import = app(Imports::class)->bring($source, $this->owner, $this->onDisk('bank.csv', self::table(5)));
        // أوّلُ ما يُسأل عنه أثناء النظر، ثم يُترك الملفُّ من شخصٍ آخر
        $this->app->bind(SaysWhetherToRead::class, fn () => new class($import, $this->owner) implements SaysWhetherToRead
        {
            public function __construct(private ConnectImport $import, private \App\Models\User $by) {}

            public function whyNot(string $company): ?string
            {
                app()->bind(SaysWhetherToRead::class, \App\Support\Connect\Runs\MayRead::class);
                app(Imports::class)->letGo($this->import, $this->by);

                return null;
            }
        });
        app(Takes::class)->carryOn((int) $import->id, 600);
        self::assertSame([ConnectImport::LET_GO, 'not_wanted', null], [$import->refresh()->state, $import->state_why, $import->looked_digest]);
    }

    #[Test]
    public function what_lies_on_the_disk_without_an_import_goes_and_what_is_in_use_stays(): void
    {
        $source = $this->fileSource($this->ours);
        $waiting = $this->bring($source, 'bank.csv', self::table(3));
        $stray = app(ForAWhile::class)->put((string) $this->ours->id, $this->onDisk('lost.csv', 'lost')['path']);
        touch(Storage::disk('local')->path($stray), now()->subDays(3)->getTimestamp());
        touch(Storage::disk('local')->path((string) $waiting->file_path), now()->subDays(3)->getTimestamp());

        self::assertSame(1, app(Imports::class)->sweep());
        self::assertSame([$waiting->file_path], Storage::disk('local')->allFiles());

        // ملفٌّ في يد من يحمله لا يُمحى وإن فات وقتُه
        ConnectImport::query()->whereKey($waiting->id)->update(['state' => ConnectImport::TAKING, 'kept_until' => now()->subMinute(), 'busy_until' => now()->addMinute()]);
        self::assertSame(0, app(Imports::class)->sweep());
        ConnectImport::query()->whereKey($waiting->id)->update(['busy_until' => null]);
        self::assertSame(1, app(Imports::class)->sweep());
        self::assertSame([ConnectImport::STOPPED, 'no_longer_there', null], [$waiting->refresh()->state, $waiting->state_why, $waiting->file_path]);
    }

    /** ملفٌّ كبيرٌ كان يقف عند آخره: يُعاد من أوّله فيأخذ ما مضى منه الوقتَ كلَّه، ولا يتقدّم أبداً */
    #[Test]
    public function what_does_not_get_on_is_given_more_time_and_never_more_than_it_is_held_for(): void
    {
        self::assertSame([40.0, 40.0, 80.0, 150.0], array_map(static fn (int $tries): float => Takes::timeFor(40.0, $tries, true), [0, 1, 2, 4]));
        self::assertSame(5.0, Takes::timeFor(5.0, 4, false), 'من ينتظر أمام شاشته لا ينتظر أطول');
    }

    /** ما يقوم من أرقام الصفحة يُسأل عنه بفهرسه: كان SQLite يمرّ على حقائق الشركة كلِّها لكلِّ صفحة */
    #[Test]
    public function what_stands_is_found_by_its_number(): void
    {
        if (DB::getDriverName() !== 'sqlite') self::markTestSkipped('خطّةُ SQLite');

        $source = $this->fileSource($this->ours);
        DB::enableQueryLog();
        app(\App\Support\Connect\Files\Stands::class)->among($source, 'movements', array_map(static fn (int $at): string => "T{$at}", range(1, 500)));
        $asked = DB::getQueryLog()[0];
        self::assertStringContainsString('connect_source_id=? AND key=?', DB::select('explain query plan ' . $asked['query'], $asked['bindings'])[0]->detail);
    }

    /** بُدّل مفتاحُ التطبيق ولم يُذكر السابق: ما خُتم به لا يُفتح، فيُقال أن يُحضَر ثانيةً ولا ينكسر شيء. وما ذُكر سابقُه يُفتح */
    #[Test]
    public function a_file_sealed_by_a_key_that_is_gone_is_asked_for_again(): void
    {
        $source = $this->fileSource($this->ours);
        [$kept, $lost] = [$this->bring($source, 'kept.csv', self::table(3)), $this->bring($source, 'lost.csv', self::table(4))];
        $old = config('app.key');
        $turn = function (array $older): void {
            config(['app.key' => 'base64:' . base64_encode(random_bytes(32)), 'app.previous_keys' => $older]);
            $this->app->forgetInstance('encrypter');
            \Illuminate\Support\Facades\Crypt::clearResolvedInstance('encrypter');
        };

        $turn([$old]);
        self::assertSame(3, $this->readAsProposed($kept)->found['seen']['read']);
        $turn([]);
        $lost = $this->readAsProposed($lost);
        self::assertSame(['no_longer_there', null, null], [$lost->state_why, $lost->looked_digest, $lost->file_path]);
    }

    /** جدولٌ نُظر فيه وقيل معنى أعمدته */
    private function looked(ConnectSource $source, int $lines): ConnectImport
    {
        return $this->readAsProposed($this->bring($source, 'bank.csv', self::table($lines)));
    }

    private static function table(int $lines): string
    {
        $made = "Transaction ID,Date,Description,Amount\n";
        for ($at = 1; $at <= $lines; $at++) $made .= sprintf("T%d,2026-01-%02d,Line %d,%d.50\n", $at, 13 + $at % 15, $at, $at);

        return $made;
    }

    /** @return array{name: string, extension: string, bytes: int, sha256: string, path: string} */
    private function onDisk(string $name, string $contents): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'brought');
        file_put_contents($path, $contents);
        $this->beforeApplicationDestroyed(static fn () => @unlink($path));

        return ['name' => $name, 'extension' => pathinfo($name, PATHINFO_EXTENSION), 'bytes' => strlen($contents), 'sha256' => hash('sha256', $contents), 'path' => $path];
    }

    private static function timeIsOver(): void
    {
        (new ReflectionProperty(Ceiling::class, 'ends'))->setValue(null, 1);
    }

    /** @return \ArrayObject<int, int> كم صفّاً مرّ من الباب في كلِّ مرّة */
    private function afterEachPage(Closure $do): \ArrayObject
    {
        $pages = new \ArrayObject;
        $this->app->bind(TakesFactsIn::class, fn (): TakesFactsIn => $this->door(null, $do, $pages));

        return $pages;
    }

    /** البابُ الحقيقيّ، ويحدث شيءٌ قبله أو بعده */
    private function door(?Closure $before, ?Closure $after, ?\ArrayObject $pages = null): TakesFactsIn
    {
        return new class($this->app->make(Intake::class), $before, $after, $pages ?? new \ArrayObject) implements TakesFactsIn
        {
            public function __construct(private TakesFactsIn $door, private ?Closure $before, private ?Closure $after, private \ArrayObject $pages) {}

            public function take(SourceScope $source, string $dataset, iterable $rows, Taking $how): Taken
            {
                if ($this->before !== null) ($this->before)();
                $taken = $this->door->take($source, $dataset, $rows, $how);
                $this->pages->append($taken->seen);
                if ($this->after !== null) ($this->after)();

                return $taken;
            }

            public function missing(SourceScope $source, string $dataset, Span $whole, array $there, Taking $how, ?CarbonImmutable $began = null): Taken
            {
                return $this->door->missing($source, $dataset, $whole, $there, $how, $began);
            }

            public function bringBack(SourceScope $source, string $dataset, array $states, Taking $how): Taken
            {
                $taken = $this->door->bringBack($source, $dataset, $states, $how);
                if ($this->after !== null) ($this->after)();

                return $taken;
            }
        };
    }
}
