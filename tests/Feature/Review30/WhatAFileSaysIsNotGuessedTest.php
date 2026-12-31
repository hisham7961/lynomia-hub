<?php

namespace Tests\Feature\Review30;

use App\Models\Connect\ConnectImport;
use App\Models\Connect\ConnectSource;
use App\Support\Connect\Files\Looks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\FilesWorld;
use Tests\TestCase;

/** حركةٌ لا تُعدّ مرّتين، ولا تضيع، ولا تُقلب إشارتُها، بلا أن يُسأل شخص. كلُّ اختبارٍ هنا يقبل أحدَ أمرين: الصواب، أو سؤالاً قبل الإدخال. */
class WhatAFileSaysIsNotGuessedTest extends TestCase
{
    use FilesWorld;
    use RefreshDatabase;

    private ConnectSource $source;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTheFiles();
        $this->travelTo('2026-04-10 09:00:00');
        $this->source = $this->fileSource($this->ours);
    }

    /** خصمان متشابهان في يومٍ واحد، كلٌّ في كشفٍ يبدأ من رصيد ما قبله: يضيع الثاني ويُقال «موجود من قبل»، والرصيدُ ينزل عشرين لا تفسّرها حركة */
    #[Test]
    public function a_second_movement_like_the_first_in_the_statement_that_follows_is_not_dropped(): void
    {
        $this->takeFile($this->bring($this->source, 'first.sta', self::mt940('2026-03-02', '100.000', '2026-03-02', '80.000', [['2026-03-02', '-20.000', '']])));
        $this->travel(1)->hours();
        $second = $this->bring($this->source, 'second.sta', self::mt940('2026-03-02', '80.000', '2026-03-03', '60.000', [['2026-03-02', '-20.000', '']], number: '2'));

        $this->assertAskedOrStands($second, ['2026-03-02 -20.000000', '2026-03-02 -20.000000']);
    }

    /** خصمان متشابهان والرصيدُ بعد كلٍّ منهما غيرُ الآخر: يضيع الثاني بلا سؤال مع أن الجدول نفسَه يقول إنهما اثنان */
    #[Test]
    public function a_second_movement_with_another_balance_beside_it_is_not_dropped(): void
    {
        $table = static fn (string $balance): string => "Date,Description,Amount,Balance\n2026-03-02,Coffee,-20.500,{$balance}\n";
        $this->takeFile($this->explained($this->bring($this->source, 'morning.csv', $table('80.500'))));
        $this->travel(1)->hours();
        $second = $this->bring($this->source, 'evening.csv', $table('60.000'));

        $this->assertAskedOrStands($second, ['2026-03-02 -20.500000', '2026-03-02 -20.500000']);
    }

    /** الحركةُ نفسُها برقم البنك نفسِه: MT940 يذكر يومَ القيمة وحدَه وCAMT يذكر يومَ القيد، فتُعدّ مرّتين بلا سؤال */
    #[Test]
    public function the_same_bank_number_with_the_value_day_in_one_format_and_the_booking_day_in_the_other_is_not_counted_twice(): void
    {
        $sta = str_replace(':61:2603060306', ':61:260306', self::mt940('2026-03-01', '100.000', '2026-03-31', '80.000', [['2026-03-06', '-20.000', 'BR-1']]));
        self::assertStringContainsString(':61:260306D', $sta);
        $this->takeFile($this->bring($this->source, 'march.sta', $sta));
        $this->travel(1)->hours();
        $balance = static fn (string $code, string $amount, string $day): string => "<Bal><Tp><CdOrPrtry><Cd>{$code}</Cd></CdOrPrtry></Tp><Amt Ccy=\"KWD\">{$amount}</Amt><CdtDbtInd>CRDT</CdtDbtInd><Dt><Dt>{$day}</Dt></Dt></Bal>";
        $camt = $this->bring($this->source, 'march.xml', '<?xml version="1.0" encoding="UTF-8"?><Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.02"><BkToCstmrStmt><GrpHdr><MsgId>M1</MsgId><CreDtTm>2026-03-31T20:00:00Z</CreDtTm></GrpHdr><Stmt><Id>S1</Id><CreDtTm>2026-03-31T20:00:00Z</CreDtTm>'
            . '<FrToDt><FrDtTm>2026-03-01T00:00:00Z</FrDtTm><ToDtTm>2026-03-31T20:00:00Z</ToDtTm></FrToDt><Acct><Id><Othr><Id>0100200300</Id></Othr></Id><Ccy>KWD</Ccy></Acct>' . $balance('OPBD', '100.000', '2026-03-01') . $balance('CLBD', '80.000', '2026-03-31')
            . '<Ntry><Amt Ccy="KWD">20.000</Amt><CdtDbtInd>DBIT</CdtDbtInd><Sts>BOOK</Sts><BookgDt><Dt>2026-03-05</Dt></BookgDt><ValDt><Dt>2026-03-06</Dt></ValDt><AcctSvcrRef>BR-1</AcctSvcrRef></Ntry></Stmt></BkToCstmrStmt></Document>');

        if ($this->isAsked($camt)) return;
        $this->takeFile($camt);
        self::assertCount(1, $this->told(), 'حركةٌ واحدةٌ عُدّت مرّتين: ' . implode('، ', $this->told()));
    }

    /** @return iterable<string, array{string}> */
    public static function sides(): iterable
    {
        yield 'بالإنجليزية' => ["Date,Description,Amount,Debit/Credit\n2026-03-13,Rent,500.250,DR\n2026-03-14,Sale,20.500,CR\n"];
        yield 'بالعربية' => ["التاريخ,البيان,المبلغ,نوع الحركة\n2026-03-13,ايجار,500.250,مدين\n2026-03-14,بيع,20.500,دائن\n"];
    }

    /** المبلغُ بلا إشارة وعمودٌ بجانبه يقول مدين أو دائن: يدخل كلُّ مصروفٍ دخلاً، ولا يُقال إلا أن عموداً لم يُقرأ */
    #[Test]
    #[DataProvider('sides')]
    public function a_column_that_says_debit_or_credit_is_not_passed_over(string $table): void
    {
        $this->assertAskedOrStands($this->bring($this->source, 'bank.csv', $table), ['2026-03-13 -500.250000', '2026-03-14 20.500000']);
    }

    /** ردُّ رسمٍ مكتوبٌ بالسالب في عمود السحب: يدخل سحباً ثانياً، فيصير الأثرُ مئتين بدل صفر */
    #[Test]
    public function a_reversal_in_the_column_of_withdrawals_is_not_another_withdrawal(): void
    {
        $import = $this->bring($this->source, 'bank.csv', "Reference,Date,Description,Withdrawal,Deposit\nR1,2026-03-13,Fee,100.250,\nR2,2026-03-14,Fee reversed,-100.250,\n");

        $this->assertAskedOrStands($import, ['2026-03-13 -100.250000', '2026-03-14 100.250000']);
    }

    /** سنةٌ بخانتين في أوّل اليوم: يناير 2027 يدخل يناير 2005، فلا يظهر في أيِّ شهرٍ يُنظر إليه */
    #[Test]
    public function a_day_that_begins_with_a_year_of_two_figures_is_asked_about(): void
    {
        $this->travelTo('2027-02-01 09:00:00');
        $import = $this->bring($this->source, 'bank.csv', "Date,Description,Amount\n27-01-05,Rent,-500.250\n27-01-08,Sale,20.500\n");

        $this->assertAskedOrStands($import, ['2027-01-05 -500.250000', '2027-01-08 20.500000'], 'days_not_settled');
    }

    /** OFX يسمّيها DEBIT ومبلغُها موجب: قولان متناقضان يُؤخذ أحدُهما، فيدخل المصروفُ دخلاً بلا سؤال */
    #[Test]
    public function a_debit_with_a_positive_amount_is_asked_about(): void
    {
        $import = $this->bring($this->source, 'march.ofx', "OFXHEADER:100\r\nDATA:OFXSGML\r\nVERSION:102\r\nENCODING:USASCII\r\nCHARSET:1252\r\n\r\n<OFX><BANKMSGSRSV1><STMTTRNRS><STMTRS><CURDEF>KWD<BANKACCTFROM><BANKID>KWNB01<ACCTID>0100200300<ACCTTYPE>CHECKING</BANKACCTFROM><BANKTRANLIST><DTSTART>20260301<DTEND>20260331"
            . '<STMTTRN><TRNTYPE>DEBIT<DTPOSTED>20260305<TRNAMT>20.000<FITID>F1</STMTTRN></BANKTRANLIST><LEDGERBAL><BALAMT>80.000<DTASOF>20260331</LEDGERBAL></STMTRS></STMTTRNRS></BANKMSGSRSV1></OFX>');

        $this->assertAskedOrStands($import, ['2026-03-05 -20.000000']);
    }

    /** @param  list<string>  $right */
    private function assertAskedOrStands(ConnectImport $import, array $right, string $open = 'amounts_unsigned'): void
    {
        // سؤالٌ عن معنى الأعمدة غيرُ سؤال الفاصلة الذي يُسأل دائماً
        if (in_array($open, $import->found['open'] ?? [], true)) return;
        $import = $this->explained($import);
        if ($this->isAsked($import)) return;
        $this->takeFile($import);
        self::assertSame($right, $this->told(), 'أُدخل بلا سؤال: ' . implode(' ', self::codes($import)));
    }

    private function explained(ConnectImport $import): ConnectImport
    {
        return in_array('shape_needed', self::codes($import), true) ? $this->readAsProposed($import, ['amounts' => 'point']) : $import;
    }

    private function isAsked(ConnectImport $import): bool
    {
        self::assertSame(ConnectImport::LOOKED, $import->state);

        return Looks::asked($import->found['findings'] ?? []) !== [];
    }

    /** @return list<string> */
    private function told(): array
    {
        return array_map(static fn (object $one): string => substr((string) $one->booked_on, 0, 10) . ' ' . $one->amount, $this->standing($this->source, 'movements'));
    }
}
