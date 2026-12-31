<?php

namespace Tests\Feature\Connect\Files;

use App\Models\Connect\ConnectImport;
use App\Models\Connect\ConnectSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\FilesWorld;
use Tests\TestCase;

/**
 * **شرطُ القبول**: الكشفُ نفسُه مرّتين لا يكرّر حركة، بأيِّ صيغةٍ جاء كلٌّ منهما وأيُّهما سبق. رقمُ البنك يقول إنها هي. وحيث لا
 * رقمَ يجمعهما لا يُخمَّن: يُقال كم حركةً ستُحسب مرّتين، ولا يدخل إلا أن يؤكّد شخصٌ ويقول لماذا.
 */
class TheSameStatementInAnyFormatTest extends TestCase
{
    use FilesWorld;
    use RefreshDatabase;

    private const ENTRIES = [['2026-01-05', '100.000', 'A1'], ['2026-01-12', '-25.125', 'A2'], ['2026-01-12', '-25.125', 'A3'], ['2026-01-20', '7.500', 'A4']];

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTheFiles();
        $this->travelTo('2026-04-10 09:00:00');
    }

    /** @return iterable<string, array{string, string}> كلُّ صيغتين بترتيبيهما، والصيغةُ مع نفسِها محفوظةً من جديد */
    public static function pairs(): iterable
    {
        foreach (['sta', 'xml', 'ofx', 'csv', 'json'] as $first) foreach (['sta', 'xml', 'ofx', 'csv', 'json'] as $second) yield "{$first} ثم {$second}" => [$first, $second];
    }

    #[Test]
    #[DataProvider('pairs')]
    public function the_second_one_adds_no_movement(string $first, string $second): void
    {
        $source = $this->fileSource($this->ours);
        $this->takeFile($this->read($source, $first, self::written($first)));
        $stood = $this->told($source);
        self::assertSame([['2026-01-05', '100.000000', 'KWD'], ['2026-01-12', '-25.125000', 'KWD'], ['2026-01-12', '-25.125000', 'KWD'], ['2026-01-20', '7.500000', 'KWD']], $stood);

        $this->travel(1)->hours();
        $again = $this->read($source, $second, self::written($second) . "\n");
        self::assertNotNull($again->looked_digest, 'يُقبل: ' . implode(' ', self::codes($again)));
        self::assertNull(self::with($again, 'stand_under_another_number'));
        self::assertSame(ConnectImport::TAKEN, $this->takeFile($again)->state);
        self::assertSame($stood, $this->told($source));

        // ومن استُرجع وحدَه بقي ما قاله الآخر
        $this->undoFile($again);
        self::assertSame($stood, $this->told($source));
    }

    /** جدولٌ بلا رقم البنك، قبل الكشف أو بعده: لا يُقال إنها هي، ولا يُسكت عنها */
    #[Test]
    public function without_a_number_between_them_somebody_is_asked_and_nothing_is_taken_for_the_same(): void
    {
        $plain = "Date,Description,Amount\n" . implode('', array_map(static fn (array $one): string => "{$one[0]},Invented payment,{$one[1]}\n", self::ENTRIES));
        foreach ([['csv', $plain, 'sta', self::written('sta')], ['sta', self::written('sta'), 'csv', $plain]] as $at => [$first, $its, $second, $other]) {
            $source = $this->fileSource($this->ours, name: "Invented account {$at}");
            $this->takeFile($this->read($source, $first, $its));
            $again = $this->read($source, $second, $other);
            self::assertSame(['rows' => 4], self::with($again, 'stand_under_another_number'), "{$first} ثم {$second}");
            self::assertCount(4, $this->told($source));
            self::assertSame([ConnectImport::LOOKED, null], [$again->state, $again->taken_key]);
        }
    }

    /** والمبلغُ واليومُ نفساهما بعملةٍ أخرى، أو في شركةٍ أخرى، شيءٌ آخر */
    #[Test]
    public function the_same_amount_in_another_company_is_another_movement(): void
    {
        [$ours, $theirs] = [$this->fileSource($this->ours), $this->fileSource($this->theirs)];
        $this->takeFile($this->read($ours, 'sta', self::written('sta')));
        $other = $this->read($theirs, 'ofx', self::written('ofx'));
        self::assertSame([], array_intersect(['brought_before', 'stand_under_another_number', 'number_used_again'], self::codes($other)));
        self::assertSame(5, $this->takeFile($other)->rows_fresh);
        self::assertSame([4, 4], [count($this->told($ours)), count($this->told($theirs))]);
    }

    private function read(ConnectSource $source, string $format, string $contents): ConnectImport
    {
        $import = $this->bring($source, "january.{$format}", $contents);

        return in_array('shape_needed', self::codes($import), true) ? $this->readAsProposed($import, ['amounts' => 'point'], name: "Invented {$format}") : $import;
    }

    /** @return list<array{string, string, string}> */
    private function told(ConnectSource $source): array
    {
        return array_map(static fn (object $one): array => [substr((string) $one->booked_on, 0, 10), $one->amount, $one->currency], $this->standing($source, 'movements'));
    }

    private static function written(string $format): string
    {
        [$from, $to] = ['2026-01-01', '2026-01-31'];
        $side = static fn (string $amount): string => $amount[0] === '-' ? 'DBIT' : 'CRDT';

        return match ($format) {
            'sta' => self::mt940($from, '0.000', $to, '57.250', self::ENTRIES),
            'xml' => '<?xml version="1.0" encoding="UTF-8"?><Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.02"><BkToCstmrStmt><GrpHdr><MsgId>M1</MsgId><CreDtTm>2026-01-31T20:00:00Z</CreDtTm></GrpHdr><Stmt><Id>S1</Id><CreDtTm>2026-01-31T20:00:00Z</CreDtTm>'
                . "<FrToDt><FrDtTm>{$from}T00:00:00Z</FrDtTm><ToDtTm>{$to}T20:00:00Z</ToDtTm></FrToDt><Acct><Id><Othr><Id>0100200300</Id></Othr></Id><Ccy>KWD</Ccy></Acct>"
                . "<Bal><Tp><CdOrPrtry><Cd>OPBD</Cd></CdOrPrtry></Tp><Amt Ccy=\"KWD\">0.000</Amt><CdtDbtInd>CRDT</CdtDbtInd><Dt><Dt>{$from}</Dt></Dt></Bal><Bal><Tp><CdOrPrtry><Cd>CLBD</Cd></CdOrPrtry></Tp><Amt Ccy=\"KWD\">57.250</Amt><CdtDbtInd>CRDT</CdtDbtInd><Dt><Dt>{$to}</Dt></Dt></Bal>"
                . implode('', array_map(static fn (array $one): string => '<Ntry><Amt Ccy="KWD">' . ltrim($one[1], '-') . "</Amt><CdtDbtInd>{$side($one[1])}</CdtDbtInd><Sts>BOOK</Sts><BookgDt><Dt>{$one[0]}</Dt></BookgDt><AcctSvcrRef>{$one[2]}</AcctSvcrRef></Ntry>", self::ENTRIES)) . '</Stmt></BkToCstmrStmt></Document>',
            'ofx' => "OFXHEADER:100\r\nDATA:OFXSGML\r\nVERSION:102\r\nENCODING:USASCII\r\nCHARSET:1252\r\n\r\n<OFX><BANKMSGSRSV1><STMTTRNRS><STMTRS><CURDEF>KWD<BANKACCTFROM><BANKID>KWNB01<ACCTID>0100200300<ACCTTYPE>CHECKING</BANKACCTFROM><BANKTRANLIST><DTSTART>20260101<DTEND>20260131"
                . implode('', array_map(static fn (array $one): string => '<STMTTRN><TRNTYPE>OTHER<DTPOSTED>' . str_replace('-', '', $one[0]) . "<TRNAMT>{$one[1]}<FITID>{$one[2]}</STMTTRN>", self::ENTRIES))
                . '</BANKTRANLIST><LEDGERBAL><BALAMT>57.250<DTASOF>20260131</LEDGERBAL></STMTRS></STMTTRNRS></BANKMSGSRSV1></OFX>',
            'csv' => "Transaction ID,Date,Description,Amount\n" . implode('', array_map(static fn (array $one): string => "{$one[2]},{$one[0]},Invented payment,{$one[1]}\n", self::ENTRIES)),
            'json' => (string) json_encode(array_map(static fn (array $one): array => ['Transaction ID' => $one[2], 'Date' => $one[0], 'Description' => 'Invented payment', 'Amount' => $one[1]], self::ENTRIES)),
        };
    }
}
