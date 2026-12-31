<?php

namespace Tests\Feature\Connect\Files;

use App\Models\AuditEntry;
use App\Models\Connect\ConnectImport;
use App\Models\Connect\ConnectSource;
use App\Models\Role;
use App\Models\User;
use App\Support\Connect\Files\ImportRefused;
use App\Support\Connect\Files\Takes;
use App\Support\Fabric\Contracts\Row;
use App\Support\Fabric\Contracts\SourceScope;
use App\Support\Fabric\Contracts\TakesFactsIn;
use App\Support\Fabric\Contracts\Taking;
use App\Support\Fabric\Identity\Matcher;
use App\Support\Finance\Closing\Closings;
use App\Support\Finance\Closing\PeriodLock;
use App\Support\Platform\CompanyFeatures;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\FilesWorld;
use Tests\TestCase;

/** ما يذهب باسترجاع ملفٍّ يُقال قبل الضغط: ما بقي ممّا انقطع، وما لا خلافَ فيه ممّا يذهب معه، وما وقع في فترةٍ أُقفلت */
class WhatGoesIsSaidBeforeItGoesTest extends TestCase
{
    use FilesWorld;

    private const HEAD = "Date,Description,Amount\n";

    private ConnectSource $source;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTheFiles();
        $this->travelTo('2026-04-02 09:00:00');
        $this->source = $this->fileSource($this->ours);
    }

    private function in(string $name, string $said): ConnectImport
    {
        $import = $this->bring($this->source, $name, $said);
        if (array_intersect(['shape_needed', 'headings_changed'], self::codes($import)) !== []) $import = $this->readAsProposed($import, ['amounts' => 'point']);
        $this->travel(1)->minutes();

        return $this->takeFile($import);
    }

    /** @return list<ConnectImport> */
    private function three(): array
    {
        $plain = self::HEAD . "2026-03-02,Invented payment,20.500\n";

        return [
            $this->in('whole.csv', "Date,Description,Amount,Balance\n2026-03-02,Invented payment,20.500,120.500\n2026-03-02,Invented payment,20.500,141.000\n"),
            $this->in('first.csv', "{$plain}2026-03-04,Rent,-1.000\n"), $this->in('second.csv', "{$plain}2026-03-05,Rent,-2.000\n2026-04-01,Rent,-3.000\n"),
        ];
    }

    private function page(ConnectImport $import, ?User $by = null): TestResponse
    {
        return $this->actingAs($by ?? $this->owner)->get(route('sources.files.show', $import->id))->assertOk();
    }

    private function closed(string $through = '2026-03-31'): void
    {
        CompanyFeatures::set($this->owner, Closings::FEATURE, (string) $this->ours->id, true, 'تجربة');
        DB::table(PeriodLock::TABLE)->insert(['id' => (string) Str::uuid(), 'company_id' => $this->ours->id, 'through' => $through, 'state' => PeriodLock::CLOSED, 'asked_by' => $this->owner->id, 'asked_at' => now(), 'decided_by' => $this->owner->id, 'decided_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->travel(1)->minutes();
    }

    private function breaksOffAt(ConnectImport $its, bool &$isBroken): void
    {
        DB::listen(static function ($query) use (&$isBroken, $its): void {
            if ($isBroken && str_starts_with($query->sql, 'update') && str_contains($query->sql, 'rows_gone + ') && in_array($its->id, $query->bindings, false)) throw new ImportRefused('broke_off');
        });
    }

    #[Test]
    public function what_broke_off_names_what_is_left_and_counts_what_going_on_removes(): void
    {
        [$whole, $first, $second] = $this->three();
        self::assertRefused('others_say_one_like_it', fn () => $this->undoFile($whole));
        $isBroken = true;
        $this->breaksOffAt($second, $isBroken);
        $this->undoFile($whole->refresh(), with: [(int) $first->id, (int) $second->id]);
        self::assertSame([ConnectImport::STOPPED, ConnectImport::UNDONE, ConnectImport::TAKEN], [$whole->refresh()->state, $first->refresh()->state, $second->refresh()->state]);

        $isBroken = false;
        $before = DB::table('fabric_movements')->whereNull('gone_at')->count();
        // حركةٌ من المتشابهتين ذهبت مع الأوّل، وبقيت أختُها واثنتان من الثاني وحدَه
        $this->page($whole)->assertSeeInOrder(['بدأ الاسترجاع ولم يكتمل. إن تابعته أُزيل ما بقي: 3 أسطر، من هذا الملف ومن:', 'second.csv', 'يجب إحضارها مرة أخرى', 'أكمل الاسترجاع'])
            ->assertDontSee('first.csv')->assertDontSee('name="with[]"', false);
        self::assertSame(ConnectImport::UNDONE, $this->undoFile($whole->refresh())->state);
        self::assertSame(3, $before - DB::table('fabric_movements')->whereNull('gone_at')->count());
        $this->page($whole)->assertDontSee('استرجاع الملف</h3>', false);
    }

    /** أسطرٌ في شهرٍ مقفلٍ تُقال ولا تمنع، وتُكتب عن كلِّ ملفٍّ ذهب */
    #[Test]
    public function lines_in_a_closed_month_are_said_and_written_down_and_stop_nothing(): void
    {
        [$whole, , $second] = $this->three();
        $this->page($whole)->assertDontSee('أُقفلت دفاترها');
        $this->closed();
        self::assertRefused('others_say_one_like_it', fn () => $this->undoFile($whole));
        // لم يبقَ من الكشف وحدَه إلا الثانية: الأولى يقولها غيرُه
        $this->page($whole)->assertSeeInOrder(['في فترة أُقفلت دفاترها حتى', '2026-03-31', 'سطر واحد', 'second.csv', 'مما لا خلاف فيه: سطران', 'في الفترة المقفلة منه: سطر واحد']);

        self::assertSame(ConnectImport::UNDONE, $this->undoFile($whole->refresh(), with: [(int) $second->id])->state);
        $said = AuditEntry::query()->where('action', Takes::AUDIT_UNDONE)->get()->map(static fn (AuditEntry $one): array => (array) $one->after)->keyBy('import');
        foreach ([[$whole, 1], [$second, 1]] as [$one, $rows]) self::assertSame(['2026-03-31', $rows, 0], [$said[$one->id]['closed_through'], $said[$one->id]['closed_rows'], $said[$one->id]['closed_matched']]);
        // لم يُطابَق منها شيء: لا يُقال في صفحة الإقفال شيء
        $this->get(route('closing.index', ['company' => $this->ours->id]))->assertOk()->assertDontSee('تغيّر بعد الإقفال');
    }

    #[Test]
    public function an_open_month_says_and_writes_nothing_of_it(): void
    {
        $this->closed('2026-02-28');
        $import = $this->in('march.csv', self::HEAD . "2026-03-04,Rent,-1.000\n");
        $this->page($import)->assertDontSee('أُقفلت دفاترها');
        $this->undoFile($import);
        self::assertArrayNotHasKey('closed_rows', (array) AuditEntry::query()->where('action', Takes::AUDIT_UNDONE)->sole()->after);
    }

    /** حركةٌ طوبقت بتحويلٍ ثم أُقفل شهرُها: من يفتح صفحةَ الإقفال يرى أنّ ما قامت عليه المطابقةُ ذهب */
    #[Test]
    public function a_closed_month_shows_that_what_it_was_matched_by_was_taken_back(): void
    {
        $gate = $this->fileSource($this->ours, 'payment_account', 'Invented gate');
        app(TakesFactsIn::class)->take(SourceScope::of($gate), 'payouts', [new Row('2026031', CarbonImmutable::parse('2026-03-10T10:00:00Z'), ['state' => 'paid', 'made_on' => '2026-03-10', 'amount' => '250', 'currency' => 'KWD', 'reference' => 'PO-2026031'])], new Taking('test', 'invented', '1', '1'));
        $before = $this->in('before.csv', self::HEAD . "2026-03-12,GATE PO-2026031,250.000\n");
        $match = fn () => app(Matcher::class)->propose((string) $this->ours->id, 'transfer');
        self::assertSame(2, $match()->linked);

        // قبل الإقفال: من وقّع رآه كما صار
        $this->undoFile($before);
        $this->travel(1)->minutes();
        $this->closed();
        $closing = route('closing.index', ['company' => $this->ours->id]);
        $this->actingAs($this->owner)->get($closing)->assertOk()->assertDontSee('تغيّر بعد الإقفال');

        $matched = $this->in('matched.csv', self::HEAD . "2026-03-12,GATE PO-2026031,250.000\n2026-03-13,Rent,-7.000\n");
        $match();
        $this->undoFile($matched);
        $after = (array) AuditEntry::query()->where('action', Takes::AUDIT_UNDONE)->orderByDesc('id')->get()->first(static fn (AuditEntry $one): bool => $one->after['import'] === (int) $matched->id)?->after;
        self::assertSame([2, 1], [$after['closed_rows'], $after['closed_matched']]);
        $this->actingAs($this->owner)->get($closing)->assertOk()->assertSeeInOrder(['تغيّر بعد الإقفال ما طوبقت به الفترة', 'matched.csv', 'الحركاتُ المطابَقة: 1', '2026-03-12'])->assertDontSee('before.csv');

        // من يرى القيودَ ولا يرى البنكَ يُقال له ولا يُسمّى الملفّ
        $role = Role::create(['name' => 'keeper', 'scope' => 'all', 'flags' => [], 'matrix' => ['entries' => ['v' => 1]]]);
        $keeper = User::create(['name' => 'keeper', 'email' => 'keeper@c.local', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now(), 'companies' => [$this->ours->id]]);
        $this->actingAs($keeper)->get($closing)->assertOk()->assertSee('ملفٌّ من مصدرٍ لا تراه')->assertDontSee('matched.csv');

        // وأُقفل من جديدٍ بعد ذلك: وُقّع عليه كما صار
        DB::table(PeriodLock::TABLE)->update(['state' => 'reopened']);
        $this->travel(1)->minutes();
        $this->closed();
        $this->actingAs($this->owner)->get($closing)->assertOk()->assertDontSee('matched.csv');
    }
}
