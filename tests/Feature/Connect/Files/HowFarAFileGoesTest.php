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
use Illuminate\Testing\TestResponse;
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

    /** الأصل: backend/tests/Feature/Enterprise/Center/WhatIsConnectedTest.php. هنا حيث يُحضر الملفُّ الذي ينقص */
    #[Test]
    public function days_no_file_covers_are_said_to_be_missing_where_they_are_brought(): void
    {
        $source = $this->fileSource($this->ours);
        $page = fn (): TestResponse => $this->actingAs($this->owner)->get(route('sources.files.index', ['company' => $this->ours->id]))->assertOk();
        $missing = static fn (TestResponse $its): array => array_map(array_values(...), $its->viewData('f')['sources'][0]['missing']);
        self::assertSame([], $missing($page()->assertSee('لم يُدخل شيء بعد')->assertDontSee('بلا كشف')));

        $this->takeFile($this->bring($source, 'january.sta', self::mt940('2025-12-31', '100.000', '2026-01-31', '110.000', [['2026-01-05', '10.000', 'A1']])));
        self::assertSame([], $missing($page()->assertDontSee('بلا كشف')));
        $march = $this->takeFile($this->bring($source, 'march.sta', self::mt940('2026-02-28', '120.000', '2026-03-31', '125.000', [['2026-03-05', '5.000', 'C1']])));
        self::assertSame([['2026-02-01', '2026-02-28']], $missing($page()->assertSeeTextInOrder(['بلا كشف:', 'من', '2026-02-01', 'إلى', '2026-02-28'])));

        $this->takeFile($this->bring($source, 'february.sta', self::mt940('2026-01-31', '110.000', '2026-02-28', '120.000', [['2026-02-05', '10.000', 'B1']])));
        self::assertSame([], $missing($page()->assertDontSee('بلا كشف')));

        // وحيث هي كثيرةٌ يُقال عددُها كلُّه، والأحدثُ بأيّامه
        $this->undoFile($march);
        foreach (['03-02', '03-10', '03-12', '03-20', '03-25'] as $nth => $on) $this->takeFile($this->bring($source, "day {$on}.sta", self::mt940('2026-' . substr($on, 0, 3) . sprintf('%02d', (int) substr($on, 3) - 1), "13{$nth}.000", "2026-{$on}", "13{$nth}.000", [["2026-{$on}", '5.000', "D{$nth}"], ["2026-{$on}", '-5.000', "E{$nth}"]])));
        $page = $page()->assertSeeTextInOrder(['من', '2026-03-21', 'إلى', '2026-03-24', '، ومن', '2026-03-13', '، ويوم', '2026-03-11', '، وفترتان قبلها']);
        self::assertSame([['2026-03-21', '2026-03-24'], ['2026-03-13', '2026-03-19'], ['2026-03-11', '2026-03-11'], ['2026-03-03', '2026-03-09'], ['2026-03-01', '2026-03-01']], $missing($page));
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

    /** ما طال في MT940 يأتي أوراقاً، وقد تأتي كلٌّ في ملفّ: الكشفُ كاملٌ حيث جاءت كلُّها، لا بورقةٍ منها */
    #[Test]
    public function the_pages_of_one_statement_are_whole_once_all_of_them_came(): void
    {
        $page = static fn (int $nth, bool $isLast, string ...$said): string => str_replace(['1/1', ...($nth === 1 ? [] : [':60F:']), ...($isLast ? [] : [':62F:'])], ["1/{$nth}", ...($nth === 1 ? [] : [':60M:']), ...($isLast ? [] : [':62M:'])], self::mt940($said[0], $said[1], $said[2], $said[3], [[$said[4], $said[5], "P{$nth}"]]));
        $pages = [
            $page(1, false, '2025-12-31', '100.000', '2026-01-10', '110.000', '2026-01-05', '10.000'), $page(2, false, '2026-01-10', '110.000', '2026-01-20', '105.000', '2026-01-10', '-5.000'),
            $page(3, true, '2026-01-20', '105.000', '2026-01-31', '120.000', '2026-01-25', '15.000'),
        ];
        $source = $this->fileSource($this->ours);
        $all = $this->bring($source, 'january.sta', implode('', $pages));
        self::assertSame([], self::codes($all));
        $this->takeFile($all);
        self::assertSame([Covered::WHOLE, '2026-01-01', '2026-01-31'], array_slice($this->told($source), 0, 3));

        // كلٌّ في ملفّ، بأيِّ ترتيب: يُسأل عن بقيّته حيث لم تأتِ، ولا يُسأل عمّا جاء
        $other = $this->fileSource($this->ours, name: 'The same, page by page');
        foreach ([[0, ['more_follows'], Covered::NEVER], [2, ['something_comes_before'], Covered::NEVER], [1, [], Covered::WHOLE]] as [$at, $asked, $state]) {
            $import = $this->bring($other, "page {$at}.sta", $pages[$at]);
            self::assertSame($asked, array_values(array_diff(self::codes($import), ['account_of_another_source', 'older_than_what_stands'])), "the page {$at}");
            $this->takeFile($import);
            self::assertSame($state, $this->told($other)[0], "with the page {$at}");
        }
        self::assertSame([Covered::WHOLE, '2026-01-01', '2026-01-31'], array_slice($this->told($other), 0, 3));

        // وآخرُ ورقةٍ وحدَها لا تقول شيئاً عن كلِّه
        $third = $this->fileSource($this->ours, name: 'The last page alone');
        $import = $this->bring($third, 'last.sta', $pages[2]);
        self::assertContains('something_comes_before', self::codes($import));
        $this->takeFile($import);
        self::assertSame(Covered::NEVER, $this->told($third)[0]);
    }

    /** وفي CAMT يقول الكشفُ أيّامَه كلَّها على كلِّ ورقة: لا تُصدَّق واحدةٌ منها وحدَها */
    #[Test]
    public function a_page_of_a_camt_statement_does_not_speak_for_all_of_its_days(): void
    {
        $balance = static fn (string $what, string $on, string $amount): string => "<Bal><Tp><CdOrPrtry><Cd>{$what}</Cd></CdOrPrtry></Tp><Amt Ccy=\"KWD\">{$amount}</Amt><CdtDbtInd>CRDT</CdtDbtInd><Dt><Dt>{$on}</Dt></Dt></Bal>";
        $entry = static fn (string $on, string $amount): string => "<Ntry><Amt Ccy=\"KWD\">{$amount}</Amt><CdtDbtInd>CRDT</CdtDbtInd><Sts>BOOK</Sts><BookgDt><Dt>{$on}</Dt></BookgDt><AcctSvcrRef>C-{$on}</AcctSvcrRef></Ntry>";
        $pagination = static fn (string $tag, int $nth, bool $isLast): string => "<{$tag}><PgNb>{$nth}</PgNb><LastPgInd>" . ($isLast ? 'true' : 'false') . "</LastPgInd></{$tag}>";
        $camt = static fn (string $version, string $ofMessage, string $ofStatement, string $span, string $holds): string => "<?xml version=\"1.0\" encoding=\"UTF-8\"?><Document xmlns=\"urn:iso:std:iso:20022:tech:xsd:camt.053.001.{$version}\"><BkToCstmrStmt><GrpHdr><MsgId>M</MsgId><CreDtTm>2026-02-01T06:00:00+03:00</CreDtTm>{$ofMessage}</GrpHdr>"
            . "<Stmt><Id>JAN</Id>{$ofStatement}<CreDtTm>2026-02-01T06:00:00+03:00</CreDtTm>{$span}<Acct><Id><IBAN>KW81CBKU0000000000001234560101</IBAN></Id><Ccy>KWD</Ccy></Acct>{$holds}</Stmt></BkToCstmrStmt></Document>";
        $first = $balance('OPBD', '2025-12-31', '100.000') . $entry('2026-01-05', '10.000');
        $last = $balance('CLBD', '2026-01-31', '115.000') . $entry('2026-01-25', '5.000');

        $span = '<FrToDt><FrDtTm>2026-01-01T00:00:00+03:00</FrDtTm><ToDtTm>2026-01-31T23:59:59+03:00</ToDtTm></FrToDt>';

        foreach ([['StmtPgntn', '08', $span], ['StmtPgntn', '08', ''], ['MsgPgntn', '02', $span], ['MsgPgntn', '02', '']] as $nth => [$tag, $version, $days]) {
            $of = static fn (int $page, bool $isLast, string $holds): string => $camt($version, $tag === 'MsgPgntn' ? $pagination($tag, $page, $isLast) : '', $tag === 'StmtPgntn' ? $pagination($tag, $page, $isLast) : '', $days, $holds);
            $source = $this->fileSource($this->ours, name: "Pages {$nth}");
            $second = $this->bring($source, 'second.xml', $of(2, true, $last));
            self::assertContains('something_comes_before', self::codes($second));
            $this->takeFile($second);
            self::assertSame(Covered::NEVER, $this->told($source)[0], "{$tag}: the last page alone");
            $this->takeFile($this->bring($source, 'first.xml', $of(1, false, $first)));
            self::assertSame([Covered::WHOLE, '2026-01-01', '2026-01-31'], array_slice($this->told($source), 0, 3), "{$tag}: both");

            // ورسالةٌ من صفحاتٍ في كلٍّ منها كشفٌ برصيديه: كلٌّ منها كامل
            $only = $this->fileSource($this->ours, name: "Whole {$nth}");
            $this->takeFile($this->bring($only, 'one.xml', $of(1, $tag === 'StmtPgntn', $first . $last)));
            self::assertSame(Covered::WHOLE, $this->told($only)[0], $tag);
        }
    }

    /** بنوكٌ تؤرّخ الرصيدَ الذي يبدأ به الكشفُ بيومه هو، ولا تُصدر كشفاً ليوم عطلة: ما بين كشفين يتّصل رصيداهما لم يقع فيه شيء */
    #[Test]
    public function no_day_is_missing_between_statements_whose_balances_meet(): void
    {
        $bring = function (ConnectSource $source, array $days): void {
            foreach ($days as $nth => [$on, $opening, $moved, $closing]) $this->takeFile($this->bring($source, "{$on}.sta", self::mt940($on, $opening, $on, $closing, $moved === '' ? [] : [[$on, $moved, "D{$nth}"]], number: (string) ($nth + 1))));
        };
        // من الخميس إلى الأحد، ثم يومٌ لم يتحرّك فيه شيء
        $bring($daily = $this->fileSource($this->ours), [['2026-03-05', '100.000', '10.000', '110.000'], ['2026-03-08', '110.000', '-20.000', '90.000'], ['2026-03-09', '90.000', '', '90.000'], ['2026-03-10', '90.000', '5.000', '95.000']]);
        self::assertSame([Covered::WHOLE, '2026-03-05', '2026-03-10', []], array_slice($this->told($daily), 0, 4));

        // لا يتّصلان
        $bring($daily, [['2026-03-13', '99.000', '1.000', '100.000']]);
        self::assertSame([Covered::HOLES, [['2026-03-11', '2026-03-12']]], [$this->told($daily)[0], $this->told($daily)[3]]);

        // والصفرُ لا يشهد: حسابٌ يُفرَّغ كلَّ ليلةٍ يبدأ به دائماً. ولا رصيدٌ لم يتغيّر في شهر
        $bring($swept = $this->fileSource($this->ours, name: 'Emptied every night'), [['2026-03-05', '10.000', '-10.000', '0.000'], ['2026-03-08', '0.000', '7.000', '7.000']]);
        self::assertSame([['2026-03-06', '2026-03-07']], $this->told($swept)[3]);
        $bring($still = $this->fileSource($this->ours, name: 'It hardly moves'), [['2026-02-05', '10.000', '2.000', '12.000'], ['2026-03-08', '12.000', '3.000', '15.000']]);
        self::assertSame([['2026-02-06', '2026-03-07']], $this->told($still)[3]);
    }

    /** ما يُقال عند المعاينة هو ما يُقال بعد الإدخال: لا رصيدَ منقطعٌ ولا يومَ ناقصٌ حيث غطّى الأيّامَ ملفٌّ آخر، ولا يُسكت عمّا ينقص */
    #[Test]
    public function what_is_asked_of_a_file_is_what_is_missing_once_it_came(): void
    {
        $day = static fn (string $on, string $opening, string $moved, string $closing): string => self::mt940($on, $opening, $on, $closing, $moved === '' ? [] : [[$on, $moved, "D{$on}"]], number: substr($on, 8));
        $about = static fn (ConnectImport $import): array => array_values(array_intersect(self::codes($import), ['does_not_go_on', 'days_between']));
        $source = $this->fileSource($this->ours);
        $this->takeFile($this->bring($source, 'december.sta', self::mt940('2025-11-30', '100.000', '2025-12-31', '120.000', [['2025-12-05', '20.000', 'Z1']])));
        $this->takeFile($this->bring($source, 'january.sta', self::mt940('2025-12-31', '120.000', '2026-01-31', '140.000', [['2026-01-10', '15.000', 'A1'], ['2026-01-28', '5.000', 'A2']])));

        // أسبوعٌ يبدأ في وسط ما هنا ويمضي بعده: لا يُقاس رصيدُه على آخر ديسمبر
        $week = $this->takeFile($this->bring($source, 'week.sta', self::mt940('2026-01-25', '135.000', '2026-02-03', '150.000', [['2026-01-28', '5.000', 'A2'], ['2026-02-02', '10.000', 'B1']])));
        self::assertSame([], $about($week));

        // أيّامٌ في ملفٍّ واحدٍ لم يتحرّك في أحدها شيء
        $days = $this->takeFile($this->bring($source, 'days.sta', $day('2026-02-04', '150.000', '10.000', '160.000') . $day('2026-02-05', '160.000', '', '160.000') . $day('2026-02-08', '160.000', '-5.000', '155.000')));
        self::assertSame([], $about($days));
        // ويومٌ بعد عطلةٍ في ملفٍّ وحدَه، وجزءٌ ممّا هنا يُحضر متأخّراً
        foreach (['tenth.sta' => $day('2026-02-10', '155.000', '', '155.000'), 'late.sta' => self::mt940('2026-01-05', '120.000', '2026-01-28', '140.000', [['2026-01-10', '15.000', 'A1'], ['2026-01-28', '5.000', 'A2']])] as $name => $said) {
            self::assertSame([], $about($this->takeFile($this->bring($source, $name, $said))), $name);
        }
        self::assertSame([Covered::WHOLE, '2025-12-01', '2026-02-10', []], array_slice($this->told($source), 0, 4));

        // يتّصل رصيداهما وبينهما شهر: قد يكون دخل فيه ما خرج
        $march = $this->takeFile($this->bring($source, 'march.sta', $day('2026-03-20', '155.000', '5.000', '160.000')));
        self::assertSameByKey([['days_between'], ['from' => '2026-02-10', 'to' => '2026-03-20'], [['2026-02-11', '2026-03-19']]], [$about($march), self::with($march, 'days_between'), $this->told($source)[3]]);

        // وكذلك ما لا رصيدَ فيه: يُنزَّل كلَّ أسبوعٍ آخرُ ما وقع
        $ofx = static fn (string $from, string $to, string $on, string $id): string => "OFXHEADER:100\r\nDATA:OFXSGML\r\nVERSION:102\r\nENCODING:USASCII\r\nCHARSET:1252\r\n\r\n<OFX><BANKMSGSRSV1><STMTTRNRS><STMTRS><CURDEF>KWD<BANKACCTFROM><BANKID>1<ACCTID>0100200300<ACCTTYPE>CHECKING</BANKACCTFROM><BANKTRANLIST><DTSTART>{$from}<DTEND>{$to}"
            . "<STMTTRN><TRNTYPE>CREDIT<DTPOSTED>{$on}<TRNAMT>5.000<FITID>{$id}<NAME>Invented</STMTTRN></BANKTRANLIST></STMTRS></STMTTRNRS></BANKMSGSRSV1></OFX>";
        $weekly = $this->fileSource($this->ours, name: 'Downloaded every week');
        foreach ([['20251201', '20251231', '20251205', 'W1'], ['20251220', '20260110', '20260104', 'W2'], ['20260105', '20260120', '20260112', 'W3']] as $nth => $said) {
            self::assertSame([], $about($this->takeFile($this->bring($weekly, "{$nth}.ofx", $ofx(...$said)))), "the download {$nth}");
        }
        $late = $this->takeFile($this->bring($weekly, 'late.ofx', $ofx('20260201', '20260205', '20260203', 'W4')));
        self::assertSameByKey([['days_between'], ['from' => '2026-01-20', 'to' => '2026-02-01'], [['2026-01-21', '2026-01-31']]], [$about($late), self::with($late, 'days_between'), $this->told($weekly)[3]]);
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
