<?php

namespace Tests\Feature\Connect\Files;

use App\Models\Connect\ConnectImport;
use App\Models\Connect\ConnectSource;
use App\Support\Connect\Files\Imports;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\FilesWorld;
use Tests\TestCase;

/**
 * ما تقوله ملفّاتٌ عدّةٌ لحسابٍ واحدٍ معاً: كلُّ حركةٍ مرّة، ولا تضيع منها واحدة، وتعود كلُّها كما كانت متى استُرجع ملفّ.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Files/WhatStandsIsNeverLostToAFileTest.php
 */
class WhatStandsIsNeverLostToAFileTest extends TestCase
{
    use FilesWorld;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTheFiles();
    }

    /** رقمٌ بأصفاره غيرُه بلا أصفار، وما لم يُقل غيرُ الصفر: كلُّ تغييرٍ يُعدّ قبل أن يُقبل الملفّ */
    #[Test]
    public function a_name_that_only_looks_like_the_same_number_is_a_change(): void
    {
        $portal = $this->fileSource($this->ours, 'table', 'Invented portal');
        $table = static fn (string $vendor): string => "PO number,PO date,Vendor,Status,Item code,Qty,Received,Unit price,Line total\nPO-7,2026-01-05,{$vendor},Received,A-1,2,2,5.250,10.500\n";
        $this->takeFile($this->readAsProposed($this->bring($portal, 'one.csv', $table('0012')), ['amounts' => 'point']));

        self::assertNull(self::with($this->bring($portal, 'same.csv', $table('0012') . "\n"), 'changes_what_stands'));
        self::assertSame(['rows' => 1], self::with($this->bring($portal, 'other.csv', $table('12')), 'changes_what_stands'));
        self::assertSame(['rows' => 1], self::with($this->bring($portal, 'power.csv', $table('1.2e1')), 'changes_what_stands'));
    }

    #[Test]
    public function a_number_the_bank_gives_again_names_a_second_movement_and_the_first_one_stays(): void
    {
        $files = [
            self::mt940('2026-01-01', '100.000', '2026-01-31', '150.000', [['2026-01-05', '100.000', 'BK1'], ['2026-01-10', '-50.000', 'SO77']]),
            // الأمرُ المستديمُ يخرج ثانية، والدفعةُ تُعكس برقمها الذي جاءت به
            str_replace(':61:2602030203D100', ':61:2602030203RC100', self::mt940('2026-02-01', '150.000', '2026-02-28', '0.000', [['2026-02-03', '-100.000', 'BK1'], ['2026-02-10', '-50.000', 'SO77']], number: '2')),
        ];

        foreach ([$this->ours, $this->ownBooks] as $at => $company) {
            $source = $this->fileSource($company);

            foreach ($at === 0 ? $files : array_reverse($files) as $file) {
                $import = $this->takeFile($this->bring($source, 'statement.sta', $file));
                self::assertNotContains('number_used_again', self::codes($import), 'each statement comes to its closing balance, so nothing has to be asked');
            }

            self::assertSame([['2026-01-05', '100.000000'], ['2026-01-10', '-50.000000'], ['2026-02-03', '-100.000000'], ['2026-02-10', '-50.000000']], self::told($this->standing($source, 'movements')));
        }

        $source = $this->fileSource($this->ours, name: 'Another account');
        $this->takeFile($this->bring($source, 'statement.sta', $files[0]));
        $this->takeFile($this->bring($source, 'statement.sta', $files[1]));
        $movements = $this->standing($source, 'movements');
        self::assertSame([$movements[0]->key, null], [$movements[2]->reverses_key, $movements[3]->reverses_key]);

        // لا شيءَ يُثبته حيث لا تتّفق الأرصدة، فيُسأل شخص
        $import = $this->bring($source, 'march.sta', self::mt940('2026-03-01', '0.000', '2026-03-31', '9.000', [['2026-03-10', '-50.000', 'SO77']], number: '3'));
        self::assertContains('number_used_again', self::codes($import));

        // الملفُّ نفسُه ثانيةً يجد كلّاً منها برقمها هنا
        $again = $this->bring($source, 'february-again.sta', $files[1]."\r\n");
        self::assertSame(['rows' => 3], self::with($again, 'already_there'), 'two movements and a balance');
    }

    #[Test]
    public function a_file_that_is_taken_back_leaves_what_the_others_say_and_can_be_brought_again(): void
    {
        $source = $this->fileSource($this->ours);
        $right = "Date,Transaction ID,Description,Amount,Reference\n2026-01-05,T1,Invented rent,-100.50,R1\n2026-01-20,T2,Invented sale,250.75,R2\n";
        $this->takeFile($this->readAsProposed($this->bring($source, 'january.csv', $right)));
        $before = $this->facts($source);

        $wrong = $this->takeFile($this->bring($source, 'wrong.csv', str_replace(['Invented sale', 'R2'], ['Something else', 'R9'], $right)."2026-01-21,T3,Not ours,9.25,R3\n"));
        self::assertNotSame($before, $this->facts($source));

        $this->undoFile($wrong);
        self::assertSame($before, $this->facts($source), 'what the file changed is as it was, and what it added is gone');
        $words = fn (): array => array_map(static fn (object $one): bool => $one->about !== null, $this->standing($source, 'movements'));
        self::assertSame([true, false], $words(), 'the words beside a movement are closed and kept once, so those that were written over are gone');
        $this->takeFile($this->bring($source, 'january-again.csv', $right."\n"));
        self::assertSame([[true, true], $before], [$words(), $this->facts($source)], 'and come back with the file that tells them');

        $this->takeFile($this->bring($source, 'wrong.csv', str_replace('Invented sale', 'Something else', $right)."2026-01-21,T3,Not ours,9.25,R3\n"));
        self::assertCount(3, $this->standing($source, 'movements'), 'taken back is not forbidden');
    }

    #[Test]
    public function what_a_later_statement_let_go_is_expected_again_when_that_statement_is_taken_back(): void
    {
        $source = $this->fileSource($this->ours);
        $this->takeFile($this->bring($source, 'first.xml', self::camt('053', '2026-03-01', '2026-03-05', [['P1', '40.000', 'PDNG', '2026-03-04'], ['B1', '10.000', 'BOOK', '2026-03-02']], '0.000', '10.000')));
        self::assertSame(['B1' => 'booked', 'P1' => 'pending'], $this->states($source));

        $later = $this->takeFile($this->bring($source, 'second.xml', self::camt('053', '2026-03-01', '2026-03-06', [['B1', '10.000', 'BOOK', '2026-03-02']], '0.000', '10.000')));
        self::assertSame(['B1' => 'booked'], $this->states($source));

        $this->undoFile($later);
        self::assertSame(['B1' => 'booked', 'P1' => 'pending'], $this->states($source));
    }

    #[Test]
    public function movements_that_stand_under_other_numbers_are_told_before_they_would_count_twice(): void
    {
        $source = $this->fileSource($this->ours);
        $this->takeFile($this->bring($source, 'january.sta', self::mt940('2026-01-01', '0.000', '2026-01-31', '75.000', [['2026-01-05', '100.000', 'A1'], ['2026-01-12', '-25.000', 'A2']])));
        $import = $this->readAsProposed($this->bring($source, 'january.csv', "Date,Description,Amount\n2026-01-05,Invented sale,100.00\n2026-01-12,Invented fee,-25.00\n2026-01-13,Invented fee,-1.00\n"));

        self::assertSame(['rows' => 2], self::with($import, 'stand_under_another_number'));
    }

    #[Test]
    public function statements_of_one_file_that_share_days_bring_each_movement_once(): void
    {
        $source = $this->fileSource($this->ours);
        // دفعتان بمبلغٍ واحدٍ في يومٍ واحدٍ تبقيان اثنتين، والأسبوعُ المذكورُ داخل الشهر لا يزيد شيئاً
        $month = self::mt940('2026-01-01', '0.000', '2026-01-31', '27.000', [['2026-01-05', '10.000', ''], ['2026-01-05', '10.000', ''], ['2026-01-20', '7.000', '']]);
        $week = self::mt940('2026-01-04', '0.000', '2026-01-10', '20.000', [['2026-01-05', '10.000', ''], ['2026-01-05', '10.000', '']], number: '2');
        $import = $this->bring($source, 'both.sta', $month.$week);

        self::assertSame(['statements_overlap'], self::codes($import));
        self::assertSame(['rows' => 2], $import->found['findings'][0]['with']);
        $this->takeFile($import);
        self::assertCount(3, $this->standing($source, 'movements'));

        // يومٌ ينتهي في كشفٍ ويمضي في التالي يقوله كلٌّ منهما مرّة
        $other = $this->fileSource($this->ownBooks);
        $halves = self::mt940('2026-01-05', '0.000', '2026-01-05', '10.000', [['2026-01-05', '10.000', '']]).self::mt940('2026-01-05', '10.000', '2026-01-05', '20.000', [['2026-01-05', '10.000', '']], number: '2');
        $import = $this->bring($other, 'halves.sta', $halves);
        self::assertSame([], self::codes($import));
        $this->takeFile($import);
        self::assertCount(2, $this->standing($other, 'movements'));
    }

    #[Test]
    public function a_file_is_looked_at_anew_where_another_one_came_in_since(): void
    {
        $source = $this->fileSource($this->ours);
        $ours = $this->bring($source, 'ours.sta', self::mt940('2026-01-01', '0.000', '2026-01-31', '5.000', [['2026-01-05', '5.000', 'A1']]));
        $theirs = $this->bring($source, 'theirs.sta', self::mt940('2026-02-01', '0.000', '2026-02-28', '6.000', [['2026-02-05', '6.000', 'B1']], account: '0999888777'));
        $this->takeFile($ours);
        $theirs = $this->takeFile($theirs);

        self::assertSame([ConnectImport::LOOKED, 'looked_anew', null], [$theirs->state, $theirs->state_why, $theirs->taken_at]);
        self::assertContains('another_account', self::codes($theirs));
        self::assertCount(1, $this->standing($source, 'movements'));

        // ما دام ملفٌّ يُدخَل فلا يُدخَل غيرُه من المصدر
        $next = $this->bring($source, 'next.sta', self::mt940('2026-02-01', '5.000', '2026-02-28', '6.000', [['2026-02-05', '1.000', 'A2']]));
        $ours->update(['state' => ConnectImport::TAKING]);
        self::assertRefused('another_is_being_taken', fn () => app(Imports::class)->take($next, $this->owner, (string) $next->looked_digest, [], null));
    }

    #[Test]
    public function a_notice_of_one_movement_says_nothing_of_the_others_of_its_day(): void
    {
        $source = $this->fileSource($this->ours);
        $this->takeFile($this->bring($source, 'first.xml', self::camt('053', '2026-03-01', '2026-03-05', [['P1', '40.000', 'PDNG', '2026-03-04'], ['P2', '30.000', 'PDNG', '2026-03-04']], '0.000', '0.000')));
        $this->takeFile($this->bring($source, 'notice.xml', self::camt('054', null, null, [['P1', '40.000', 'BOOK', '2026-03-04']], null, null, made: '2026-03-06T09:00:00Z')));

        self::assertSame(['P1' => 'booked', 'P2' => 'pending'], $this->states($source));
    }

    /** ولا كشفٌ رُدَّ منه سطر: قد يكون هو. ولا ورقةٌ من كشفٍ لم تأتِ بقيّتُه */
    #[Test]
    public function what_was_expected_is_let_go_only_by_a_statement_that_was_read_to_its_end(): void
    {
        $source = $this->fileSource($this->ours);
        $this->takeFile($this->bring($source, 'first.xml', self::camt('053', '2026-03-01', '2026-03-05', [['B1', '5.000', 'BOOK', '2026-03-02'], ['P1', '40.000', 'PDNG', '2026-03-04']], '0.000', '5.000')));
        $later = fn (string $amount): string => self::camt('053', '2026-03-01', '2026-03-06', [['B1', '5.000', 'BOOK', '2026-03-02'], ['B2', $amount, 'BOOK', '2026-03-04']], '0.000', '45.000');

        $this->takeFile($this->bring($source, 'a line of it.xml', $later('forty')));
        self::assertSame(['B1' => 'booked', 'P1' => 'pending'], $this->states($source));
        $this->takeFile($this->bring($source, 'a page of it.xml', str_replace('<Id>S1</Id>', '<Id>S1</Id><StmtPgntn><PgNb>1</PgNb><LastPgInd>false</LastPgInd></StmtPgntn>', $later('40.000'))));
        self::assertSame(['B1' => 'booked', 'B2' => 'booked', 'P1' => 'pending'], $this->states($source));

        $this->takeFile($this->bring($source, 'all of it.xml', $later('40.000')));
        self::assertSame(['B1' => 'booked', 'B2' => 'booked'], $this->states($source));
    }

    #[Test]
    public function what_is_newer_stays_whichever_file_comes_last(): void
    {
        $source = $this->fileSource($this->ours);
        $table = static fn (string $state, string $more = ''): string => "Date,Transaction ID,Description,Amount,Status\n2026-01-05,T1,Invented rent,-100.50,{$state}\n{$more}";
        $this->takeFile($this->readAsProposed($this->bring($source, 'later.csv', $table('Posted', "2026-01-20,T2,Invented sale,9.000,Posted\n"))));
        $this->takeFile($this->bring($source, 'earlier.csv', $table('Pending')));
        self::assertSame(['T1' => 'booked', 'T2' => 'booked'], $this->states($source));

        // الرصيدُ الذي انتهى به اليومُ لا يحلّ محلَّه رصيدٌ من وسطه
        $other = $this->fileSource($this->ownBooks);
        $interim = str_replace(':62F:', ':62M:', self::mt940('2026-01-05', '10.000', '2026-01-05', '15.000', [['2026-01-05', '5.000', 'A2']], number: '1'));
        $this->takeFile($this->bring($other, 'day.sta', self::mt940('2026-01-05', '0.000', '2026-01-05', '10.000', [['2026-01-05', '10.000', 'A1']]).$interim));
        self::assertSame(['10.000000'], array_column($this->standing($other, 'balances'), 'amount'));

        // قائمةُ الأسعار لا تقول متى صُنعت، فيقول من أحضرها إنّها الأحدث
        $prices = $this->fileSource($this->ours, 'table', 'Prices of an invented supplier', 'USD');
        $list = "Item code,Item name,Price,Currency\nA-1,Invented lamp,%s,USD\nA-2,Invented chair,20.00,USD\n";
        $this->takeFile($this->readAsProposed($this->bring($prices, 'march.csv', sprintf($list, '12.40'))));
        self::assertSame(['rows' => 1], self::with($this->bring($prices, 'february.csv', sprintf($list, '11.00')), 'changes_what_stands'));
    }

    #[Test]
    public function an_amount_in_another_currency_is_kept_in_that_one(): void
    {
        $source = $this->fileSource($this->ours);
        $ofx = "OFXHEADER:100\r\nDATA:OFXSGML\r\nVERSION:102\r\nENCODING:USASCII\r\nCHARSET:1252\r\n\r\n<OFX><BANKMSGSRSV1><STMTTRNRS><STMTRS><CURDEF>KWD<BANKACCTFROM><BANKID>1<ACCTID>0100200300<ACCTTYPE>CHECKING</BANKACCTFROM><BANKTRANLIST><DTSTART>20260101<DTEND>20260131"
            .'<STMTTRN><TRNTYPE>DEBIT<DTPOSTED>20260105<TRNAMT>-50.00<FITID>F1<NAME>Invented hotel<CURRENCY><CURRATE>0.31<CURSYM>USD</CURRENCY></STMTTRN>'
            .'<STMTTRN><TRNTYPE>DEBIT<DTPOSTED>20260106<TRNAMT>-15.500<FITID>F2<NAME>Invented shop<ORIGCURRENCY><CURRATE>0.31<CURSYM>USD</ORIGCURRENCY></STMTTRN></BANKTRANLIST></STMTRS></STMTTRNRS></BANKMSGSRSV1></OFX>';
        $this->takeFile($this->bring($source, 'card.ofx', $ofx));

        self::assertSame([['-50.000000', 'USD', null], ['-15.500000', 'KWD', 'USD']], array_map(static fn (object $one): array => [$one->amount, $one->currency, $one->original_currency], $this->standing($source, 'movements')));
    }

    /** @return array<string, string> */
    private function states(ConnectSource $source): array
    {
        $states = array_column($this->standing($source, 'movements'), 'state', 'key');
        ksort($states);

        return $states;
    }

    /** @return list<array<string, mixed>> ما يهمّ من كلِّ حركة، بلا ما يخصّ كتابتَها وحدَها */
    private function facts(ConnectSource $source): array
    {
        return array_map(static fn (object $one): array => array_diff_key((array) $one, array_flip(['id', 'revision', 'fabric_record_id', 'seen_at', 'taken_at', 'created_at', 'updated_at', 'about'])), $this->standing($source, 'movements'));
    }

    /**
     * @param  list<object>  $movements
     * @return list<array{string, string}>
     */
    private static function told(array $movements): array
    {
        return array_map(static fn (object $one): array => [substr($one->booked_on, 0, 10), $one->amount], $movements);
    }

    /** @param  list<array{string, string, string, string}>  $entries  الرقم، والمبلغ، والحالة، واليوم */
    private static function camt(string $message, ?string $from, ?string $to, array $entries, ?string $opening, ?string $closing, ?string $made = null): string
    {
        [$whole, $one] = $message === '054' ? ['BkToCstmrDbtCdtNtfctn', 'Ntfctn'] : ['BkToCstmrStmt', 'Stmt'];
        $balance = static fn (string $code, ?string $amount, ?string $day): string => $amount === null ? '' : "<Bal><Tp><CdOrPrtry><Cd>{$code}</Cd></CdOrPrtry></Tp><Amt Ccy=\"KWD\">{$amount}</Amt><CdtDbtInd>CRDT</CdtDbtInd><Dt><Dt>{$day}</Dt></Dt></Bal>";
        $its = implode('', array_map(static fn (array $entry): string => "<Ntry><Amt Ccy=\"KWD\">{$entry[1]}</Amt><CdtDbtInd>CRDT</CdtDbtInd><Sts>{$entry[2]}</Sts><BookgDt><Dt>{$entry[3]}</Dt></BookgDt><AcctSvcrRef>{$entry[0]}</AcctSvcrRef></Ntry>", $entries));
        $made ??= $to.'T20:00:00Z';
        $span = $from === null ? '' : "<FrToDt><FrDtTm>{$from}T00:00:00Z</FrDtTm><ToDtTm>{$to}T20:00:00Z</ToDtTm></FrToDt>";

        return "<?xml version=\"1.0\" encoding=\"UTF-8\"?><Document xmlns=\"urn:iso:std:iso:20022:tech:xsd:camt.{$message}.001.02\"><{$whole}><GrpHdr><MsgId>M1</MsgId><CreDtTm>{$made}</CreDtTm></GrpHdr><{$one}><Id>S1</Id><CreDtTm>{$made}</CreDtTm>{$span}"
            ."<Acct><Id><Othr><Id>0100200300</Id></Othr></Id><Ccy>KWD</Ccy></Acct>{$balance('OPBD', $opening, $from)}{$balance('CLBD', $closing, $to)}{$its}</{$one}></{$whole}></Document>";
    }
}
