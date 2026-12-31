<?php

namespace Tests\Feature\Connect\Files;

use App\Models\AuditEntry;
use App\Models\Connect\ConnectImport;
use App\Models\Connect\ConnectImportRow;
use App\Support\Connect\Files\Ceiling;
use App\Support\Connect\Files\FileRefused;
use App\Support\Connect\Files\Takes;
use App\Support\Fabric\Contracts\Taken;
use App\Support\Fabric\Contracts\TakesFactsIn;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\FilesWorld;
use Tests\TestCase;

/**
 * الكشفُ الواحدُ والحركةُ الواحدةُ مرّة، بأيِّ ترتيبٍ جاءا، ولا شيءَ يعبر من شركةٍ إلى أخرى.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Files/StatementsAreTakenInOnceTest.php
 */
class StatementsAreTakenInOnceTest extends TestCase
{
    use FilesWorld;
    use RefreshDatabase;

    private const JANUARY = [['2026-01-05', '100.500', 'A1'], ['2026-01-12', '-20.250', 'A2'], ['2026-01-20', '7.000', '']];

    /** آخرُ أسبوعٍ من يناير وأوّلُ فبراير: حركةٌ منه وقفت في الكشف الذي قبله */
    private const OVERLAP = [['2026-01-20', '7.000', ''], ['2026-02-02', '-5.000', 'B1']];

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTheFiles();
    }

    #[Test]
    public function a_statement_is_looked_at_first_and_then_its_movements_and_its_balance_stand(): void
    {
        $source = $this->fileSource($this->ours);
        $import = $this->bring($source, 'january.sta', self::january());

        self::assertSame([ConnectImport::LOOKED, []], [$import->state, self::codes($import)]);
        self::assertSame([], $this->standing($source, 'movements'), 'looking takes nothing in');
        self::assertSame(['2026-01-05', '2026-01-31', '0300'], [$import->covers_from->toDateString(), $import->covers_to->toDateString(), $import->account_hint]);
        self::assertStringNotContainsString('0100200300', (string) json_encode($import->getAttributes()), 'the number of the account is nowhere');

        $import = $this->takeFile($import);

        self::assertSame([ConnectImport::TAKEN, 4, 4, 0, 0], [$import->state, $import->rows_read, $import->rows_fresh, $import->rows_same, $import->rows_refused]);
        self::assertSame([['2026-01-05', '100.500000', 'KWD'], ['2026-01-12', '-20.250000', 'KWD'], ['2026-01-20', '7.000000', 'KWD']], array_map(static fn (object $one): array => [substr($one->booked_on, 0, 10), $one->amount, $one->currency], $this->standing($source, 'movements')));
        self::assertSame([['booked', '187.250000']], array_map(static fn (object $one): array => [$one->kind, $one->amount], $this->standing($source, 'balances')));
        self::assertNull($import->file_path);
        self::assertNotNull($import->file_gone_at, 'and it is written that it is gone');
        self::assertSame([], Storage::disk('local')->allFiles(), 'the file is gone once it is in');
    }

    #[Test]
    public function two_statements_that_share_a_week_bring_each_movement_once_whichever_comes_first(): void
    {
        $sorted = [];
        foreach ([[self::january(), self::february()], [self::february(), self::january()]] as $at => $order) {
            $source = $this->fileSource($at === 0 ? $this->ours : $this->ownBooks);
            foreach ($order as $contents) $this->takeFile($this->bring($source, 'statement.sta', $contents));

            $sorted[$at] = array_map(static fn (object $one): array => [$one->key, $one->amount], $this->standing($source, 'movements'));
            self::assertCount(4, $sorted[$at]);
        }

        sort($sorted[0]);
        sort($sorted[1]);
        self::assertSame($sorted[0], $sorted[1]);
    }

    #[Test]
    public function the_same_file_is_not_taken_twice_unless_it_was_taken_back(): void
    {
        $source = $this->fileSource($this->ours);
        $first = $this->takeFile($this->bring($source, 'january.sta', self::january()));
        $again = $this->bring($source, 'january (2).sta', self::january());

        self::assertContains('brought_before', self::codes($again));
        self::assertRefused('something_stops_it', fn () => $this->takeFile($again));
        self::assertCount(3, $this->standing($source, 'movements'), 'the same statement twice repeats no movement');

        $undone = $this->undoFile($first);
        self::assertSame([ConnectImport::UNDONE, 4], [$undone->state, $undone->rows_gone]);
        self::assertSame([], $this->standing($source, 'movements'));

        $taken = $this->takeFile($this->bring($source, 'january.sta', self::january()));
        self::assertSame([ConnectImport::TAKEN, 4], [$taken->state, $taken->rows_fresh]);
        self::assertCount(3, $this->standing($source, 'movements'), 'what was undone and is brought again stands again');
    }

    /** زاد في الدمج: اثنان نظرا في الملفّ نفسِه قبل أن يُدخله أيٌّ منهما */
    #[Test]
    public function two_who_looked_at_the_same_file_take_it_in_once(): void
    {
        $source = $this->fileSource($this->ours);
        [$one, $two] = [$this->bring($source, 'january.sta', self::january()), $this->bring($source, 'january.sta', self::january())];
        self::assertSame([[], []], [self::codes($one), self::codes($two)], 'neither was there when the other was looked at');

        $this->takeFile($one);
        self::assertRefused('brought_before', fn () => $this->takeFile($two));
        self::assertSame(ConnectImport::LOOKED, $two->refresh()->state);
        self::assertCount(3, $this->standing($source, 'movements'));
    }

    #[Test]
    public function taking_a_statement_back_leaves_what_another_one_says_too(): void
    {
        $source = $this->fileSource($this->ours);
        $january = $this->takeFile($this->bring($source, 'january.sta', self::january()));
        $february = $this->takeFile($this->bring($source, 'february.sta', self::february()));

        self::assertSame((string) $this->owner->id, $this->undoFile($january)->undone_by);
        self::assertSame(['7.000000', '-5.000000'], array_column($this->standing($source, 'movements'), 'amount'));
        $this->undoFile($february);
        self::assertSame([], $this->standing($source, 'movements'));
    }

    #[Test]
    public function a_balance_that_does_not_fit_is_taken_only_by_somebody_who_says_why(): void
    {
        $source = $this->fileSource($this->ours);
        $import = $this->bring($source, 'january.sta', self::mt940('2026-01-01', '100.000', '2026-01-31', '190.000', self::JANUARY));

        self::assertSame(['does_not_fit'], self::codes($import));
        self::assertSame(['2.750', 'KWD'], [self::with($import, 'does_not_fit')['difference'], self::with($import, 'does_not_fit')['currency']]);
        self::assertRefused('without_a_reason', fn () => $this->takeFile($import, ' '));
        self::assertSame(ConnectImport::TAKEN, $this->takeFile($import)->state);

        $told = AuditEntry::query()->where('action', Takes::AUDIT_TAKEN)->where('company_id', $this->ours->id)->sole();
        self::assertSame([(int) $import->id, ['does_not_fit']], [$told->after['import'], $told->after['acknowledged']]);
    }

    #[Test]
    public function a_gap_between_two_statements_is_told_from_their_balances(): void
    {
        $source = $this->fileSource($this->ours);
        $this->takeFile($this->bring($source, 'january.sta', self::january()));
        $next = $this->bring($source, 'march.sta', self::mt940('2026-03-01', '150.000', '2026-03-31', '151.000', [['2026-03-05', '1.000', 'C1']]));

        self::assertSame(['does_not_go_on'], self::codes($next));
    }

    #[Test]
    public function a_statement_of_another_account_does_not_get_into_this_one(): void
    {
        $source = $this->fileSource($this->ours);
        $this->takeFile($this->bring($source, 'january.sta', self::january()));
        $other = $this->bring($source, 'other.sta', self::mt940('2026-02-01', '0.000', '2026-02-28', '1.000', [['2026-02-05', '1.000', 'Z1']], '7777766666'));

        self::assertContains('another_account', self::codes($other));
        self::assertRefused('something_stops_it', fn () => $this->takeFile($other));
    }

    #[Test]
    public function two_companies_with_the_same_account_never_hear_of_each_other(): void
    {
        [$ours, $theirs] = [$this->fileSource($this->ours), $this->fileSource($this->theirs)];
        $one = $this->takeFile($this->bring($ours, 'january.sta', self::january()));
        $two = $this->bring($theirs, 'january.sta', self::january());

        self::assertSame([], self::codes($two), 'nothing says that somebody else has it');
        self::assertNotSame($one->account_digest, $two->account_digest);
        $this->takeFile($two);
        $this->undoFile($two);
        self::assertCount(3, $this->standing($ours, 'movements'));
        self::assertSame(1, ConnectImport::query()->where('company_id', $this->ours->id)->count());
        self::assertSame([(string) $ours->id], ConnectImportRow::query()->where('company_id', $this->ours->id)->distinct()->pluck('connect_source_id')->all());
    }

    #[Test]
    public function what_was_still_to_come_and_never_came_goes_with_the_next_statement(): void
    {
        $this->travelTo('2027-02-10 09:00:00');
        $source = $this->fileSource($this->ours);
        $camt = (string) file_get_contents(base_path('tests/Fixtures/statements/statement.camt053.xml'));
        $taken = $this->takeFile($this->bring($source, 'statement.xml', $camt));
        $pending = fn (): int => DB::table('fabric_movements')->where('company_id', $this->ours->id)->where('state', 'pending')->whereNull('gone_at')->count();

        self::assertSame(ConnectImport::TAKEN, $taken->state);
        self::assertGreaterThan(0, $pending());
        // صُنع بعد يوم، بلا الحركة التي أُعلنت فقط
        $later = (string) preg_replace('#<Ntry>(?:(?!</Ntry>).)*PDNG.*?</Ntry>#s', '', $camt);
        $later = (string) preg_replace_callback('#<CreDtTm>(\d{4}-\d{2}-\d{2})#', static fn (array $on): string => '<CreDtTm>'.date('Y-m-d', strtotime($on[1].' +1 day')), $later);
        $this->takeFile($this->bring($source, 'later.xml', $later));

        self::assertSame(0, $pending());
    }

    private static function january(): string
    {
        return self::mt940('2026-01-01', '100.000', '2026-01-31', '187.250', self::JANUARY);
    }

    private static function february(): string
    {
        return self::mt940('2026-01-20', '180.250', '2026-02-03', '182.250', self::OVERLAP, number: '2');
    }

    /** يكتب بنكٌ رقمَ الحساب في كلِّ ما يقوله، ويضعه أحدُهم في اسم الملفّ. لا يبقى منه إلا آخرُه، وتبقى الحركةُ بما يميّزها */
    #[Test]
    public function the_number_of_the_account_is_kept_nowhere_however_the_bank_writes_it(): void
    {
        $source = $this->fileSource($this->ours);
        $one = static fn (string $day, string $amount, int $nth): string => "<STMTTRN><TRNTYPE>CREDIT<DTPOSTED>{$day}<TRNAMT>{$amount}<FITID>{$day}0100200300{$nth}<REFNUM>100200300-{$nth}<NAME>Invented shop {$nth}<MEMO>To 0100-200-300</STMTTRN>";
        $first = $this->takeFile($this->bring($source, 'Statement_0100200300 (KW81CBKU0000000000001234560101).ofx', self::ofx('0100200300', '20260105', '20260107', $one('20260105', '5.250', 1).$one('20260106', '5.250', 2))));
        self::assertSame([2, 0], [$first->rows_fresh, $first->rows_refused]);
        self::assertSame(['20260105****03001', '20260106****03002'], array_column($this->standing($source, 'movements'), 'key'));
        self::assertSame('Statement_****0300 ([…]).ofx', $first->file_name);

        $next = $this->takeFile($this->bring($source, 'two.ofx', self::ofx('0100200300', '20260106', '20260108', $one('20260106', '5.250', 2).$one('20260108', '7.250', 3))));
        self::assertSame([1, 0, 3], [$next->rows_fresh, $next->rows_refused, count($this->standing($source, 'movements'))]);

        $iban = $this->fileSource($this->ours, name: 'Another account');
        $lines = str_replace([':28C:1/1', '//X1'], [':28C:KW81CBKU0000000000001234560101/1', '//KW81CBKU0000000000001234560101-7'], self::mt940('2026-01-31', '0.000', '2026-02-28', '10.000', [['2026-02-03', '10.000', 'X1']], account: 'KW81 CBKU 0000 0000 0000 1234 5601 01'));
        $this->takeFile($this->bring($iban, 'three.sta', $lines));
        self::assertSame(['****0101-7'], array_column($this->standing($iban, 'movements'), 'key'));

        $kept = json_encode(array_map(static fn (string $table): object => DB::table($table)->get(), ['fabric_movements', 'fabric_records', 'connect_imports', 'connect_import_rows', 'connect_sources', 'audits']), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        self::assertDoesNotMatchRegularExpression('/100-?200-?300|1234560101|KW81/', $kept);
    }

    /** رقمٌ طويلٌ لا يُقطع آخرُه: فيه وحدَه قد يختلف عن غيره. وما فيه حسابُ غيرنا لا يُحفظ، وتُعرف الحركةُ ممّا تقوله */
    #[Test]
    public function a_long_number_is_not_cut_and_one_that_reaches_somebody_is_made_anew(): void
    {
        $source = $this->fileSource($this->ours);
        $one = static fn (string $number, string $amount): string => "<STMTTRN><TRNTYPE>CREDIT<DTPOSTED>20260105<TRNAMT>{$amount}<FITID>{$number}<NAME>Invented</STMTTRN>";
        $rows = $one(str_repeat('LONG-', 34).'1', '5.250').$one(str_repeat('LONG-', 34).'2', '6.250').$one('FROM KW81CBKU0000000000001234560101', '7.250').$one('somebody@example.com', '8.250');
        foreach ([[4, 0], [0, 4]] as $nth => [$fresh, $same]) {
            $import = $this->takeFile($this->bring($source, "{$nth}.ofx", self::ofx('0100200300', '20260105', $nth === 0 ? '20260107' : '20260108', $rows)));
            self::assertSame([$fresh, $same, 0], [$import->rows_fresh, $import->rows_same, $import->rows_refused]);
        }
        self::assertSame(['5.250000', '6.250000', '7.250000', '8.250000'], array_column($this->standing($source, 'movements'), 'amount'));
        self::assertDoesNotMatchRegularExpression('/KW81|somebody/', json_encode([DB::table('fabric_movements')->get(), DB::table('fabric_records')->get(), DB::table('connect_import_rows')->get()], JSON_THROW_ON_ERROR));
    }

    /** ما لا يصلح رقماً يردّه القارئ. ولو فاته شيءٌ وردّه بابُ الحقائق بلا رقمه، لم يُحفظ من صفحته شيء */
    #[Test]
    public function a_row_the_intake_gives_back_without_its_number_leaves_nothing_behind(): void
    {
        $source = $this->fileSource($this->ours);
        $import = $this->bring($source, 'one.sta', self::mt940('2026-01-31', '0.000', '2026-02-28', '10.000', [['2026-02-03', '10.000', 'X1']]));
        $this->mock(TakesFactsIn::class)->shouldReceive('take')->andReturn(new Taken(1, refused: [['key' => null, 'why' => 'key_not_usable', 'field' => 'key']]));

        $import = $this->takeFile($import);
        self::assertSame([ConnectImport::STOPPED, 'broke_off', 0], [$import->state, $import->state_why, $import->rows()->count()]);
    }

    /** كلُّ كشفٍ يُقاس على ما يشاركه أيّامَه: ما كثر منها يُرفض كلُّه بسببه، ولا يُشغل به الخادمُ ولا يُقصّ */
    #[Test]
    public function a_file_of_very_many_statements_is_turned_down_whole(): void
    {
        $import = $this->bring($this->fileSource($this->ours), 'many.sta', str_repeat(self::mt940('2026-03-05', '5.000', '2026-03-05', '5.000', []), Ceiling::MOST_STATEMENTS + 1));

        self::assertSame([ConnectImport::LET_GO, FileRefused::TOO_MANY_STATEMENTS, null], [$import->state, $import->state_why, $import->file_path]);
    }

    private static function ofx(string $account, string $from, string $to, string $rows): string
    {
        return "OFXHEADER:100\r\nDATA:OFXSGML\r\nVERSION:102\r\nENCODING:USASCII\r\nCHARSET:1252\r\n\r\n<OFX><BANKMSGSRSV1><STMTTRNRS><STMTRS><CURDEF>KWD<BANKACCTFROM><BANKID>1<ACCTID>{$account}<ACCTTYPE>CHECKING</BANKACCTFROM><BANKTRANLIST><DTSTART>{$from}<DTEND>{$to}{$rows}</BANKTRANLIST></STMTRS></STMTTRNRS></BANKMSGSRSV1></OFX>";
    }
}
