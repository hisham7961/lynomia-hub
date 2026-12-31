<?php

namespace Tests\Feature\Connect\Files;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectImport;
use App\Models\Connect\ConnectRun;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStream;
use App\Support\Connect\Contracts\TellsWhatWasBrought;
use App\Support\Connect\Runs\AccountHealth;
use App\Support\Connect\Runs\Its;
use App\Support\Fabric\Contracts\Covered;
use App\Support\Fabric\Contracts\TellsHowFarASourceGoes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\FilesWorld;
use Tests\TestCase;

/**
 * ما جاء بملفٍّ يبلغ ما يقول الملفُّ إنه يغطّيه، ولا يُقال «مكتمل» عن أيّامٍ لم يسمّها. ولا يُسأل عنه مزوّد، ولا يُعدّ متأخّراً
 * لأنّه لم يُسأل.
 */
class HowFarAFileGoesTest extends TestCase
{
    use FilesWorld;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTheFiles();
        $this->travelTo('2026-04-10 09:00:00');
    }

    #[Test]
    public function statements_go_as_far_as_they_say_and_the_days_between_them_are_named(): void
    {
        $source = $this->fileSource($this->ours);
        self::assertSame(Covered::NOT_READ, $this->reach($source)->state, 'nothing came yet');

        $this->takeFile($this->bring($source, 'january.sta', self::mt940('2025-12-31', '100.000', '2026-01-31', '110.000', [['2026-01-05', '10.000', 'A1']])));
        self::assertSame([Covered::WHOLE, '2026-01-01', '2026-01-31', [], 'brought_by_hand'], $this->told($source));

        $this->takeFile($this->bring($source, 'march.sta', self::mt940('2026-02-28', '120.000', '2026-03-31', '125.000', [['2026-03-05', '5.000', 'C1']])));
        self::assertSame([Covered::HOLES, '2026-01-01', '2026-03-31', [['2026-02-01', '2026-02-28']], 'brought_by_hand'], $this->told($source));
        self::assertFalse($this->reach($source)->has(now('Asia/Kuwait')->setDate(2026, 2, 10)->toImmutable(), now('Asia/Kuwait')->setDate(2026, 2, 11)->toImmutable()));

        $february = $this->takeFile($this->bring($source, 'february.sta', self::mt940('2026-01-31', '110.000', '2026-02-28', '120.000', [['2026-02-05', '10.000', 'B1']])));
        self::assertSame([Covered::WHOLE, '2026-01-01', '2026-03-31', [], 'brought_by_hand'], $this->told($source));
        self::assertSame(now()->getTimestamp() - now('Asia/Kuwait')->setDate(2026, 4, 1)->startOfDay()->getTimestamp() + 1, $this->reach($source)->lag, 'since the end of March in Kuwait');

        // ما استُرجع لم يعد يغطّي شيئاً
        $this->undoFile($february);
        self::assertSame(Covered::HOLES, $this->told($source)[0]);
    }

    #[Test]
    public function a_table_never_says_which_days_it_is_for_so_nobody_calls_it_complete(): void
    {
        $source = $this->fileSource($this->ours);
        $this->takeFile($this->readAsProposed($this->bring($source, 'bank.csv', "Date,Transaction ID,Description,Amount\n2026-01-13,T1,One,10.00\n2026-01-31,T2,Two,20.00\n")));

        $its = $this->reach($source);
        self::assertSame([Covered::UNTOLD, null, null, []], [$its->state, $its->from, $its->to, $its->holes]);
        self::assertNull($its->has(now()->subMonths(3)->toImmutable(), now()->subMonths(2)->toImmutable()), 'neither yes nor no');
        self::assertNotNull($its->askedAt, 'but when the last one came is known');

        // والكشفُ يقول رصيدَ يومه الأخير، لا رصيدَ كلِّ يوم
        $this->takeFile($this->bring($other = $this->fileSource($this->ours, name: 'Another account'), 'january.sta', self::mt940('2025-12-31', '100.000', '2026-01-31', '110.000', [['2026-01-05', '10.000', 'A1']])));
        self::assertSame([Covered::WHOLE, Covered::UNTOLD, Covered::NOT_READ], array_map(fn (string $dataset): string => $this->reach($other, $dataset)->state, ['movements', 'balances', 'orders']));
    }

    #[Test]
    public function what_was_not_read_to_its_end_is_not_told_as_whole(): void
    {
        $source = $this->fileSource($this->ours);
        $january = $this->takeFile($this->bring($source, 'january.sta', self::mt940('2025-12-31', '100.000', '2026-01-31', '115.000', [['2026-01-05', '10.000', 'A1']])));
        self::assertSame([ConnectImport::TAKEN, Covered::NEVER], [$january->state, $this->told($source)[0]], 'somebody confirmed that its balance does not fit, and that makes it no more complete');

        $this->takeFile($this->bring($source, 'february.sta', self::mt940('2026-01-31', '115.000', '2026-02-28', '120.000', [['2026-02-05', '5.000', 'B1']])));
        self::assertSame([Covered::WHOLE, '2026-02-01', '2026-02-28'], array_slice($this->told($source), 0, 3));

        // كشفٌ أحدثُ توقّف في وسطه
        $march = $this->takeFile($this->bring($source, 'march.sta', self::mt940('2026-02-28', '120.000', '2026-03-31', '125.000', [['2026-03-05', '5.000', 'C1']])));
        self::assertSame([Covered::WHOLE, '2026-02-01', '2026-03-31'], array_slice($this->told($source), 0, 3));
        ConnectImport::query()->whereKey($march->id)->update(['state' => ConnectImport::STOPPED]);
        self::assertSame([Covered::PARTIAL, '2026-02-01', '2026-02-28'], array_slice($this->told($source), 0, 3));
        ConnectImport::query()->whereKey($march->id)->update(['state' => ConnectImport::TAKEN, 'rows_refused' => 1]);
        self::assertSame(Covered::PARTIAL, $this->told($source)[0], 'nor is one of which a line was left out');
    }

    /** ما يُنزَّل من موقع البنك في أثناء يومٍ لا يعرف بقيّتَه، وما صُنع في يومٍ لا يعرف ما بعده */
    #[Test]
    public function a_file_does_not_speak_for_what_had_not_happened_when_it_was_made(): void
    {
        $source = $this->fileSource($this->ours);
        $ofx = static fn (string $made): string => "OFXHEADER:100\r\nDATA:OFXSGML\r\nVERSION:102\r\nSECURITY:NONE\r\nENCODING:USASCII\r\nCHARSET:1252\r\nCOMPRESSION:NONE\r\nOLDFILEUID:NONE\r\nNEWFILEUID:NONE\r\n\r\n"
            ."<OFX><SIGNONMSGSRSV1><SONRS><STATUS><CODE>0<SEVERITY>INFO</STATUS><DTSERVER>{$made}<LANGUAGE>ENG</SONRS></SIGNONMSGSRSV1><BANKMSGSRSV1><STMTTRNRS><TRNUID>1<STATUS><CODE>0<SEVERITY>INFO</STATUS>"
            .'<STMTRS><CURDEF>KWD<BANKACCTFROM><BANKID>1<ACCTID>0100200300<ACCTTYPE>CHECKING</BANKACCTFROM><BANKTRANLIST><DTSTART>20260301<DTEND>20260331'
            .'<STMTTRN><TRNTYPE>CREDIT<DTPOSTED>20260305<TRNAMT>5.000<FITID>A1<NAME>Invented</STMTTRN></BANKTRANLIST><LEDGERBAL><BALAMT>5.000<DTASOF>20260331</LEDGERBAL></STMTRS></STMTTRNRS></BANKMSGSRSV1></OFX>';
        $this->takeFile($this->bring($source, 'march.ofx', $ofx('20260331100000[+3:AST]')));
        self::assertSame([Covered::WHOLE, '2026-03-01', '2026-03-30'], array_slice($this->told($source), 0, 3), 'the day it was downloaded on was not over');

        $this->takeFile($this->bring($source, 'march again.ofx', $ofx('20260402100000[+3:AST]')));
        self::assertSame([Covered::WHOLE, '2026-03-01', '2026-03-31'], array_slice($this->told($source), 0, 3));
    }

    #[Test]
    public function how_far_a_source_goes_is_told_to_its_company_alone(): void
    {
        [$ours, $theirs] = [$this->fileSource($this->ours), $this->fileSource($this->theirs)];
        foreach ([$ours, $theirs] as $source) $this->takeFile($this->bring($source, 'january.sta', self::mt940('2025-12-31', '100.000', '2026-01-31', '110.000', [['2026-01-05', '10.000', 'A1']])));

        self::assertSame([(string) $ours->id], array_keys(app(TellsWhatWasBrought::class)->of((string) $this->ours->id, [(string) $ours->id, (string) $theirs->id], 'movements')));
        self::assertSame([Covered::WHOLE, Covered::NOT_READ], array_values(array_map(static fn (Covered $one): string => $one->state, app(TellsHowFarASourceGoes::class)->of((string) $this->ours->id, [(string) $ours->id, (string) $theirs->id], 'movements'))));
    }

    #[Test]
    public function nobody_asks_a_provider_for_it_and_it_is_not_late_for_not_having_been_asked(): void
    {
        $source = $this->fileSource($this->ours);
        $this->takeFile($this->bring($source, 'january.sta', self::mt940('2025-12-31', '100.000', '2026-01-31', '110.000', [['2026-01-05', '10.000', 'A1']])));
        $this->travelTo('2027-04-10 09:00:00');

        $this->artisan('hub:connect')->expectsOutputToContain('طُلب 0، وحُملت 0 شريحة، وانكسر 0')->assertSuccessful();
        self::assertSame([0, 0], [ConnectRun::query()->count(), ConnectStream::query()->count()]);
        self::assertSame(Covered::WHOLE, $this->told($source)[0], 'a year later it still says what it said, and since when is told beside it');

        // ولو كُتب له نوعٌ يُقرأ (خطأً أو قبل أن يُعرف أنّه يأتي بملفّ) فلا يُسأل عنه ولا يُعلَّم متأخّراً
        $stream = ConnectStream::query()->create(['company_id' => $source->company_id, 'connect_source_id' => $source->id, 'dataset' => 'movements', 'is_on' => true, 'every_minutes' => 60, 'next_at' => now()->subDay(), 'on_since' => now()->subYear(), 'set_by' => $this->owner->id]);
        $this->artisan('hub:connect')->expectsOutputToContain('طُلب 0، وحُملت 0 شريحة، وانكسر 0')->assertSuccessful();
        self::assertSame([0, null], [ConnectRun::query()->count(), $stream->refresh()->late_since]);
        Http::assertNothingSent();

        $account = ConnectAccount::query()->findOrFail($source->connect_account_id);
        self::assertSame(['brought_by_hand', []], [app(Its::class)->whyNot($source, $account), app(Its::class)->datasets($account)]);
        self::assertSame(0, app(AccountHealth::class)->of($account, [(string) $this->ours->id])->evidence['late']);
    }

    private function reach(ConnectSource $source, string $dataset = 'movements'): Covered
    {
        return app(TellsHowFarASourceGoes::class)->of((string) $source->company_id, [(string) $source->id], $dataset)[(string) $source->id];
    }

    /** @return array{string, ?string, ?string, list<array{string, string}>, ?string} */
    private function told(ConnectSource $source): array
    {
        $its = $this->reach($source);
        $day = static fn (?\Carbon\CarbonImmutable $at): ?string => $at?->setTimezone('Asia/Kuwait')->toDateString();

        return [$its->state, $day($its->from), $day($its->to), array_map(static fn (array $one): array => [(string) $day($one['from']), (string) $day($one['to'])], $its->holes), $its->why];
    }
}
