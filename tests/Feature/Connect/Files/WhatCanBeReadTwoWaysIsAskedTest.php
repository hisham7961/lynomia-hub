<?php

namespace Tests\Feature\Connect\Files;

use App\Models\Connect\ConnectImport;
use App\Models\Connect\ConnectSource;
use App\Support\Connect\Files\Ceiling;
use App\Support\Connect\Files\FileRefused;
use App\Support\Connect\Files\Kinds\Kinds;
use App\Support\Connect\Files\Shapes\Shape;
use App\Support\Connect\Files\Shapes\ShapeForm;
use App\Support\Connect\Files\Workbook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\FilesWorld;
use Tests\Concerns\MakesAWorkbook;
use Tests\TestCase;

/**
 * ما يحتمل قراءتين يُسأل عنه قبل أن يدخل: لا تضيع حركةٌ ولا تُعدّ مرّتين ولا تنقلب إشارتُها. وما تحسمه الأرصدةُ أو الأرقامُ لا
 * يُسأل عنه. أشقّاءُ ما أثبتته المراجعة ({@see \Tests\Feature\Review30\WhatAFileSaysIsNotGuessedTest}).
 */
class WhatCanBeReadTwoWaysIsAskedTest extends TestCase
{
    use FilesWorld;
    use MakesAWorkbook;
    use RefreshDatabase;

    private ConnectSource $source;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTheFiles();
        $this->travelTo('2026-04-10 09:00:00');
        $this->source = $this->fileSource($this->ours);
    }

    /** كشفان يتتابعان في يومٍ واحد، أيُّهما جاء أوّلاً، ثم كلٌّ منهما ثانيةً بصيغةٍ أخرى */
    #[Test]
    public function two_alike_in_statements_that_follow_each_other_are_two_in_either_order_and_stay_two(): void
    {
        $first = static fn (string $format): string => self::statement($format, '1', ['2026-03-02', '100.000'], ['2026-03-02', '80.000'], [['2026-03-02', '-20.000', '']]);
        $second = static fn (string $format): string => self::statement($format, '2', ['2026-03-02', '80.000'], ['2026-03-02', '60.000'], [['2026-03-02', '-20.000', '']]);
        $third = static fn (string $format): string => self::statement($format, '3', ['2026-03-02', '60.000'], ['2026-03-03', '40.000'], [['2026-03-02', '-20.000', '']]);

        foreach ([[$first, $second, $third], [$third, $second, $first], [$second, $third, $first]] as $nth => $order) {
            $source = $this->fileSource($this->ours, name: "Invented account {$nth}");
            foreach ($order as $at => $one) {
                $import = $this->bring($source, "{$at}.sta", $one('sta'));
                self::assertSame($at === 0 ? null : ['rows' => 1], self::with($import, 'alike_but_apart'), "{$nth}: {$at}");
                self::assertSame($at, count($this->told($source)), 'لا شيءَ يدخل قبل أن يُؤكَّد');
                $this->takeFile($import);
                $this->travel(1)->hours();
            }
            self::assertSame(array_fill(0, 3, '2026-03-02 -20.000000'), $this->told($source));

            foreach ($order as $at => $one) {
                $again = $this->bring($source, "{$at}.sta", $one('sta') . "\r\n");
                self::assertSame([], array_intersect(['alike_but_apart', 'may_be_another', 'stand_under_another_number'], self::codes($again)), "{$nth}: {$at} ثانيةً");
                $this->takeFile($again);
                self::assertCount(3, $this->told($source));
            }
        }
    }

    #[Test]
    public function a_statement_whose_balances_meet_nothing_before_it_is_asked_about(): void
    {
        $this->takeFile($this->bring($this->source, 'first.sta', self::statement('sta', '1', ['2026-03-02', '100.000'], ['2026-03-02', '80.000'], [['2026-03-02', '-20.000', '']])));
        $later = $this->bring($this->source, 'later.sta', self::statement('sta', '3', ['2026-03-02', '60.000'], ['2026-03-02', '40.000'], [['2026-03-02', '-20.000', '']]));
        self::assertSameByKey(['rows' => 1, 'day' => '2026-03-02'], self::with($later, 'may_be_another'));
    }

    /** أسبوعٌ يشترك فيه كشفان: أكثرُ ما يحدث، ولا سؤالَ فيه */
    #[Test]
    public function statements_that_share_days_and_agree_ask_nothing(): void
    {
        $days = [['2026-03-02', '-20.000', ''], ['2026-03-03', '-20.000', ''], ['2026-03-03', '-20.000', ''], ['2026-03-04', '5.000', ''], ['2026-03-05', '-1.000', '']];
        $this->takeFile($this->bring($this->source, 'one.sta', self::statement('sta', '1', ['2026-03-01', '100.000'], ['2026-03-04', '45.000'], array_slice($days, 0, 4))));
        $this->travel(1)->hours();
        $next = $this->bring($this->source, 'two.sta', self::statement('sta', '2', ['2026-03-03', '80.000'], ['2026-03-05', '44.000'], array_slice($days, 1)));
        self::assertSame([], array_intersect(['alike_but_apart', 'may_be_another', 'stand_under_another_number'], self::codes($next)));
        $this->takeFile($next);
        self::assertCount(5, $this->told());
    }

    /** في الجدول: الرصيدُ بجانب السطر يقول أيُّ المتشابهتين هي */
    #[Test]
    public function the_balance_beside_a_line_says_which_of_two_alike_it_is(): void
    {
        $table = static fn (string ...$balances): string => "Date,Description,Amount,Balance\n" . implode('', array_map(static fn (string $one): string => "2026-03-02,Coffee,-20.500,{$one}\n", $balances));
        $this->takeFile($this->read($this->source, 'morning.csv', $table('80.500')));
        $evening = $this->read($this->source, 'evening.csv', $table('60.000'));
        self::assertSame(['rows' => 1], self::with($evening, 'alike_but_apart'));
        self::assertNull(self::with($evening, 'stand_under_another_number'));
        $this->takeFile($evening);
        self::assertCount(2, $this->told());

        // الأحدثُ أوّلاً، ثم المساءُ وحدَه ثانية
        foreach (["Date,Description,Amount,Balance\n2026-03-02,Coffee,-20.500,60.000\n2026-03-02,Coffee,-20.500,80.500\n", $table('60.000') . "\n"] as $at => $said) {
            $again = $this->read($this->source, "again{$at}.csv", $said);
            self::assertNull(self::with($again, 'alike_but_apart'));
            self::assertNull(self::with($again, 'may_be_another'));
            $this->takeFile($again);
            self::assertCount(2, $this->told());
        }
    }

    /** بلا رصيدٍ ولا رقم: جدولٌ يترك من اليوم ما دخل قبله لا يقول إنّ ما فيه هو ما دخل */
    #[Test]
    public function a_table_that_leaves_out_what_stands_on_its_day_is_asked_about(): void
    {
        $this->takeFile($this->read($this->source, 'morning.csv', "Date,Description,Amount\n2026-03-02,Coffee,-20.500\n2026-03-02,Rent,-7.000\n"));
        self::assertSameByKey(['rows' => 1, 'day' => '2026-03-02'], self::with($this->read($this->source, 'evening.csv', "Date,Description,Amount\n2026-03-02,Coffee,-20.500\n2026-03-02,Sale,9.000\n"), 'may_be_another'));
        // وما يعيد اليومَ كلَّه ويزيد عليه كذلك: لا شيءَ فيه يقول إنّ قهوتَه هي تلك (المراجعة الثانية)
        self::assertSameByKey(['rows' => 2, 'day' => '2026-03-02'], self::with($this->read($this->source, 'day.csv', "Date,Description,Amount\n2026-03-02,Coffee,-20.500\n2026-03-02,Rent,-7.000\n2026-03-02,Sale,9.000\n"), 'may_be_another'));
    }

    /** CAMT أوّلاً ثم MT940 بيوم القيمة وحدَه: واحدةٌ، ويومُ قيدها يبقى */
    #[Test]
    public function a_bank_number_with_its_value_day_alone_is_the_movement_that_stands_with_both_days(): void
    {
        $this->takeFile($this->bring($this->source, 'march.xml', self::statement('xml', '1', ['2026-03-01', '100.000'], ['2026-03-31', '80.000'], [['2026-03-05', '-20.000', 'BR-1', '2026-03-06']])));
        $this->travel(1)->hours();
        $sta = str_replace(':61:2603060306', ':61:260306', self::statement('sta', '1', ['2026-03-01', '100.000'], ['2026-03-31', '80.000'], [['2026-03-06', '-20.000', 'BR-1']]));
        $again = $this->bring($this->source, 'march.sta', $sta);
        self::assertSame([], array_intersect(['number_used_again', 'number_on_another_day', 'stand_under_another_number'], self::codes($again)));
        $this->takeFile($again);
        self::assertSame(['2026-03-05 -20.000000'], $this->told());
        self::assertSame('2026-03-06', substr((string) $this->standing($this->source, 'movements')[0]->value_on, 0, 10));
    }

    /** وبلا رقمٍ بينهما لا يقول شيءٌ إنها هي: يُسأل، في الترتيبين */
    #[Test]
    public function without_a_number_the_two_days_of_one_movement_are_asked_about(): void
    {
        $xml = self::statement('xml', '1', ['2026-03-01', '100.000'], ['2026-03-31', '80.000'], [['2026-03-05', '-20.000', '', '2026-03-06']]);
        $sta = str_replace(':61:2603060306', ':61:260306', self::statement('sta', '1', ['2026-03-01', '100.000'], ['2026-03-31', '80.000'], [['2026-03-06', '-20.000', '']]));
        foreach ([['a.xml', $xml, 'b.sta', $sta], ['a.sta', $sta, 'b.xml', $xml]] as $at => [$first, $its, $second, $other]) {
            $source = $this->fileSource($this->ours, name: "Invented account {$at}");
            $this->takeFile($this->bring($source, $first, $its));
            self::assertSame(['rows' => 1], self::with($this->bring($source, $second, $other), 'stand_under_another_number'), $second);
        }
    }

    #[Test]
    public function the_same_number_and_amount_some_days_away_is_asked_about_and_a_week_away_is_not(): void
    {
        $of = static fn (string $number, string $day, string $opening, string $closing): string => self::statement('sta', $number, [$day, $opening], [$day, $closing], [[$day, '-20.000', 'SO-1']]);
        $this->takeFile($this->bring($this->source, 'one.sta', $of('1', '2026-03-02', '100.000', '80.000')));
        self::assertSameByKey(['rows' => 1, 'at' => 5], self::with($this->bring($this->source, 'near.sta', $of('2', '2026-03-04', '80.000', '60.000')), 'number_on_another_day'));
        self::assertNull(self::with($this->bring($this->source, 'week.sta', $of('2', '2026-03-09', '80.000', '60.000')), 'number_on_another_day'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function written(): iterable
    {
        $rows = [['2026-03-13', 'Rent', '500.250', 'Dr.'], ['2026-03-14', 'Sale', '20.500', 'CR']];
        yield 'csv' => ['bank.csv', "Date,Description,Amount,DR/CR\n" . implode('', array_map(static fn (array $one): string => implode(',', $one) . "\n", $rows))];
        yield 'json' => ['bank.json', (string) json_encode(array_map(static fn (array $one): array => array_combine(['Date', 'Description', 'Amount', 'Posting side'], $one), $rows))];
        yield 'في الخانة نفسِها' => ['bank.csv', "التاريخ,البيان,المبلغ\n2026-03-13,ايجار,500.250 مدين\n2026-03-14,بيع,20.500 دائن\n"];
        yield 'بإشارته ومعه مدين' => ['bank.csv', "Date,Description,Amount,Type\n2026-03-13,Rent,-500.250,Debit\n2026-03-14,Sale,20.500,Credit\n"];
    }

    #[Test]
    #[DataProvider('written')]
    public function where_the_money_went_is_read_from_beside_the_amount_without_a_question(string $name, string $said): void
    {
        $import = $this->read($this->source, $name, $said);
        self::assertSame([], array_intersect(['direction_not_read', 'minus_is_a_return', 'minus_is_what_went', 'columns_not_read'], self::codes($import)));
        $this->takeFile($import);
        self::assertSame(['2026-03-13 -500.250000', '2026-03-14 20.500000'], $this->told());
    }

    #[Test]
    public function a_word_that_says_neither_way_turns_its_line_down(): void
    {
        $import = $this->bring($this->source, 'bank.csv', "Date,Description,Amount,Side\n2026-03-13,Rent,500.250,DR\n2026-03-14,Sale,20.500,CR\n");
        $shape = $import->found['proposal'];
        self::assertSame(['from' => ['Amount'], 'side' => 'Side'], $shape['columns']['amount']);
        $this->takeFile($this->readAsProposed($import, ['amounts' => 'point']));
        $next = $this->bring($this->source, 'next.csv', "Date,Description,Amount,Side\n2026-03-15,Rent,500.250,ZZ\n2026-03-16,Sale,20.500,\n2026-03-17,Sale,1.500,CR\n");
        self::assertSameByKey(['word_not_known' => 1, 'nothing_there' => 1], $next->found['seen']['reasons']);
        self::assertContains('lines_refused', self::codes($next));
    }

    /** كلُّ المبالغ بلا سالب، وعمودٌ يسمّي نوعَ الحركة بكلماتٍ لا تقول الجهة */
    #[Test]
    public function amounts_without_a_sign_beside_a_column_of_kinds_are_asked_about(): void
    {
        $table = static fn (string $sale): string => "Date,Description,Amount,Transaction type\n2026-03-13,Rent,500.250,Purchase\n2026-03-14,Sale,{$sale},Transfer\n";
        self::assertSame(['columns' => ['Transaction type']], self::with($this->read($this->source, 'bank.csv', $table('20.500')), 'direction_not_read'));
        self::assertNull(self::with($this->read($this->fileSource($this->ours, name: 'Other'), 'bank.csv', $table('-20.500')), 'direction_not_read'));
        // والرصيدُ بجانبها يقول إنها كما كُتبت
        $proven = $this->read($this->fileSource($this->ours, name: 'Third'), 'bank.csv', "Date,Description,Amount,Transaction type,Balance\n2026-03-13,Sale,500.250,Transfer,600.250\n2026-03-14,Sale,20.500,Transfer,620.750\n");
        self::assertSame([], array_intersect(['direction_not_read', 'balances_break'], self::codes($proven)));
    }

    #[Test]
    public function a_minus_in_a_column_of_one_way_is_asked_about_unless_the_balances_say_it(): void
    {
        $of = fn (string $name, string $said): ConnectImport => $this->read($this->fileSource($this->ours, name: $name), 'bank.csv', $said);

        self::assertSameByKey(['rows' => 1, 'at' => 3], self::with($of('In', "Date,Description,Withdrawal,Deposit\n2026-03-13,Sale,,100.250\n2026-03-14,Taken back,,-100.250\n"), 'minus_is_a_return'));
        $said = "Date,Description,Withdrawal,Deposit,Balance\n2026-03-13,Sale,,50.500,150.500\n2026-03-13,Fee,100.250,,50.250\n2026-03-14,Fee back,-100.250,,150.500\n";
        self::assertSame([], array_intersect(['minus_is_a_return', 'balances_break'], self::codes($proven = $of('Proven', $said))));
        $this->takeFile($proven);
        self::assertSame(['50.500000', '-100.250000', '100.250000'], array_column($this->standing($proven->source, 'movements'), 'amount'));
        // وعمودُ مدين ودائن كذلك
        self::assertSameByKey(['rows' => 1, 'at' => 3], self::with($of('Side', "Date,Description,Amount,DR/CR\n2026-03-13,Fee,100.250,DR\n2026-03-14,Fee back,-100.250,DR\n"), 'minus_is_a_return'));
    }

    /** بنكٌ يكتب كلَّ خارجٍ بسالبه يُسأل عنه مرّةً لا كلَّ شهر */
    #[Test]
    public function a_bank_that_writes_every_withdrawal_with_a_minus_is_asked_about_once(): void
    {
        $table = static fn (string $month): string => "Date,Description,Withdrawal,Deposit\n2026-{$month}-13,Rent,-500.250,\n2026-{$month}-14,Sale,,20.500\n";
        $first = $this->read($this->source, 'february.csv', $table('02'));
        self::assertSameByKey(['rows' => 1, 'at' => 2], self::with($first, 'minus_is_what_went'));
        $this->takeFile($first);
        $next = $this->bring($this->source, 'march.csv', $table('03'));
        self::assertNull(self::with($next, 'minus_is_what_went'));
        $this->takeFile($next);
        self::assertSame(['2026-02-13 -500.250000', '2026-02-14 20.500000', '2026-03-13 -500.250000', '2026-03-14 20.500000'], $this->told());
    }

    #[Test]
    public function what_ofx_calls_a_movement_is_held_against_its_sign(): void
    {
        foreach ([['DEBIT', '20.000', true], ['CREDIT', '-20.000', true], ['FEE', '2.000', true], ['DIRECTDEP', '-2.000', true], ['DEBIT', '-20.000', false], ['POS', '20.000', false], ['INT', '-1.000', false], ['OTHER', '20.000', false]] as [$type, $amount, $isAsked]) {
            $import = $this->bring($this->source, 'march.ofx', self::ofx($type, '20260305', $amount));
            self::assertSameByKey($isAsked ? ['statement' => '1', 'lines' => 1] : null, self::with($import, 'sign_against_its_name'), "{$type} {$amount}");
        }
    }

    /** تحويلٌ من منصّةٍ تكتب عمولتَها بلا سالب: يزيد التحويلُ بها */
    #[Test]
    public function a_cost_of_a_payout_without_its_minus_is_asked_about(): void
    {
        $market = $this->fileSource($this->ours, 'marketplace', 'Invented market');
        $said = static fn (string $commission): string => "Settlement ID,Settlement date,Order number,Sales,Commission\nS-1,2026-03-13,1001,200.000,{$commission}\n";
        foreach (['30.000' => ['rows' => 1], '-30.000' => null] as $commission => $expected) {
            $import = $this->bring($market, 'march.csv', $said($commission), ['kind' => 'marketplace_settlement', 'given' => ['key' => 'S-1', 'made_on' => '2026-03-13']]);
            $import = in_array('shape_needed', self::codes($import), true) ? $this->readAsProposed($import, ['amounts' => 'point'], ['given' => ['key' => 'S-1', 'made_on' => '2026-03-13']]) : $import;
            self::assertSame($expected, self::with($import, 'costs_without_their_sign'), $commission . ' ' . implode(' ', self::codes($import)));
        }
    }

    /** السنةُ برقمين أوّلاً: يُسأل، والجوابان كلاهما في القائمة */
    #[Test]
    public function a_year_of_two_figures_is_read_as_somebody_says(): void
    {
        $table = "Date,Description,Amount\n27-01-05,Rent,-500.250\n27-01-08,Sale,20.500\n";
        foreach (['yymd' => ['2027-01-05', '2027-01-08'], 'dmy' => ['2005-01-27', '2008-01-27']] as $way => $days) {
            $source = $this->fileSource($this->ours, name: "Invented {$way}");
            $import = $this->bring($source, 'bank.csv', $table);
            self::assertEqualsCanonicalizing(['dmy', 'yymd'], $import->found['days']);
            $import = $this->readAsProposed($import, ['amounts' => 'point', 'days' => $way]);
            $this->takeFile($import);
            self::assertSame($days, array_map(static fn (object $one): string => substr((string) $one->booked_on, 0, 10), $this->standing($source, 'movements')));
        }
    }

    /** كسرٌ أطولُ ممّا يُحفظ يُردّ سطرُه، ولا يُقرَّب. وأصفارُ آخره لا تُعدّ */
    #[Test]
    public function an_amount_longer_than_is_kept_turns_its_line_down(): void
    {
        $import = $this->read($this->source, 'bank.csv', "Date,Description,Amount\n2026-03-13,Rent,-1.1234567\n2026-03-14,Sale,20.12345600\n");
        self::assertSame(['more_decimals_than_kept' => 1], $import->found['seen']['reasons']);
        self::assertContains('lines_refused', self::codes($import));
        $this->takeFile($import);
        self::assertSame(['2026-03-14 20.123456'], $this->told());

        $prices = $this->bring($this->fileSource($this->ours, 'table', 'Invented supplier', 'USD'), 'prices.csv', "SKU,Product name,Price\nABC-1,Lamp,12.4\nABC-2,Lamp two,1.23456789\n", ['kind' => 'supplier_prices']);
        self::assertSame(['more_decimals_than_kept' => 1], $this->readAsProposed($prices, ['amounts' => 'point'])->found['seen']['reasons']);
    }

    /** خليّةٌ من ثلاثة أسطر: ما بعدها يُقال بسطره على الشاشة */
    #[Test]
    public function a_line_after_a_cell_of_several_lines_is_named_where_it_stands(): void
    {
        $import = $this->read($this->source, 'bank.csv', "Invented bank\n\nDate,Description,Amount\n2026-03-13,\"Rent\nof the\nshop\",-7.000\n2026-03-14,Sale,abc\n2026-03-15,Sale,20.500\n");
        self::assertSame([[7, 'not_an_amount']], array_map(static fn (array $one): array => [$one['line'], $one['why']], $import->found['seen']['lines']));
        self::assertSame(3, $import->found['headings_at']);
    }

    /** لحظةٌ بتوقيت غرينتش يومُها في الكويت التالي: كما يضعها قارئُ الأنظمة. وبلا منطقةٍ فاليومُ كما كُتب */
    #[Test]
    public function a_moment_with_its_zone_beside_it_falls_on_the_day_of_the_source(): void
    {
        $camt = static fn (string $at): string => str_replace('<BookgDt><Dt>2026-03-05</Dt></BookgDt>', "<BookgDt><DtTm>{$at}</DtTm></BookgDt>", self::statement('xml', '1', ['2026-03-01', '100.000'], ['2026-03-31', '80.000'], [['2026-03-05', '-20.000', 'BR-1']]));
        foreach ([
            'csv' => ["Date,Description,Amount\n2026-03-05T22:30:00Z,Rent,-20.000\n", '2026-03-06'], 'csv ' => ["Date,Description,Amount\n2026-03-05 22:30:00,Rent,-20.000\n", '2026-03-05'],
            'xml' => [$camt('2026-03-05T22:30:00Z'), '2026-03-06'], 'xml ' => [$camt('2026-03-05T22:30:00'), '2026-03-05'], 'xml  ' => [$camt('2026-03-05T22:30:00+03:00'), '2026-03-05'],
            'ofx' => [self::ofx('DEBIT', '20260305223000[0:GMT]', '-20.000'), '2026-03-06'], 'ofx ' => [self::ofx('DEBIT', '20260305223000', '-20.000'), '2026-03-05'], 'ofx  ' => [self::ofx('DEBIT', '20260305000000[-5:EST]', '-20.000'), '2026-03-05'],
        ] as $format => [$said, $day]) {
            $source = $this->fileSource($this->ours, name: "Invented {$format} {$day}" . strlen($format));
            $this->takeFile($this->read($source, 'march.' . trim($format), $said));
            self::assertSame([$day . ' -20.000000'], $this->told($source), $format);
        }
    }

    /** والعمودُ الذي يقول الجهةَ يُختار على الشاشة، ولا يُجمع مع عمودين لها */
    #[Test]
    public function the_column_that_says_the_way_is_chosen_on_the_page(): void
    {
        $headings = ['Date', 'Amount', 'Way'];
        $base = ['dataset' => 'movements', 'headings' => $headings, 'columns' => ['booked_on' => ['from' => ['Date']], 'amount' => ['from' => ['Amount']], 'state' => ['is' => 'booked'], 'kind' => ['is' => 'unknown']], 'days' => 'ymd', 'amounts' => 'point', 'currency' => 'KWD'];
        $form = new ShapeForm(Kinds::all()['bank'], $base, $headings);
        $said = $form->heard(['means' => [['booked_on'], ['amount'], ['amount:side']], 'days' => 'ymd', 'amounts' => 'point', 'currency' => 'KWD']);
        $shape = $form->shape($said);
        self::assertSame(['from' => ['Amount'], 'side' => 'Way'], $shape->columns['amount']);
        self::assertSame([], $shape->problems());

        // وما حُفظ يعود كما قيل، وإلغاؤه يُلغيه
        $again = new ShapeForm(Kinds::all()['bank'], $shape->body(), $headings);
        self::assertSame(['amount:side'], $again->asItStands()['means']['Way']);
        self::assertTrue($again->shape($again->asItStands())->isTheSameAs(Shape::of($shape->body())));
        self::assertSame(['from' => ['Amount']], $again->shape($again->heard(['means' => [['booked_on'], ['amount']], 'days' => 'ymd', 'amounts' => 'point']))->columns['amount']);

        self::assertRefused('shape.amount_told_twice', static fn (): Shape => $form->shape($form->heard(['means' => [['amount:in'], ['amount:out'], ['amount:side']]])));
        self::assertContains('field_told_wrongly:amount', $form->shape($form->heard(['means' => [['booked_on'], [], ['amount:side']], 'days' => 'ymd', 'amounts' => 'point']))->problems());
    }

    /** لكلِّ ورقةٍ جزؤها، والنصوصُ المشتركةُ لها سقف، والساعةُ تُسأل ولو لم يأتِ صفٌّ ولا نصّ */
    #[Test]
    public function a_workbook_of_nothing_stops_at_its_ceiling_and_at_its_time(): void
    {
        $main = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"';
        $empty = '<?xml version="1.0"?><worksheet ' . $main . '><sheetData>' . str_repeat('<row r="1"/>', 300_000) . '</sheetData></worksheet>';
        $texts = static fn (int $many): string => '<?xml version="1.0"?><sst ' . $main . '>' . str_repeat('<si/>', $many) . '</sst>';
        $twice = '<?xml version="1.0"?><workbook ' . $main . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="A" sheetId="1" r:id="rId1"/><sheet name="B" sheetId="2" r:id="rId1"/></sheets></workbook>';
        foreach ([
            [FileRefused::BROKEN, 60, ['xl/workbook.xml' => $twice]], [FileRefused::TOO_MANY_ROWS, 60, ['xl/sharedStrings.xml' => $texts(1_000_100)]],
            [FileRefused::TOO_LONG, 0.02, ['xl/worksheets/sheet1.xml' => $empty]], [FileRefused::TOO_LONG, 0.02, ['xl/sharedStrings.xml' => $texts(900_000)]],
        ] as $at => [$why, $seconds, $parts]) {
            $path = (string) tempnam(sys_get_temp_dir(), 'made');
            file_put_contents($path, self::workbook(['A' => [['Date']]], $parts));
            $said = null;
            try {
                Ceiling::within($seconds, static fn (): int => iterator_count((new Workbook($path))->rows()));
            } catch (FileRefused $refused) {
                $said = $refused->why;
            } finally {
                unlink($path);
            }
            self::assertSame($why, $said, (string) $at);
        }
    }

    private function read(ConnectSource $source, string $name, string $said): ConnectImport
    {
        $import = $this->bring($source, $name, $said);

        return in_array('shape_needed', self::codes($import), true) ? $this->readAsProposed($import, ['amounts' => 'point']) : $import;
    }

    /** @return list<string> */
    private function told(?ConnectSource $source = null): array
    {
        return array_map(static fn (object $one): string => substr((string) $one->booked_on, 0, 10) . ' ' . $one->amount, $this->standing($source ?? $this->source, 'movements'));
    }

    private static function ofx(string $type, string $at, string $amount): string
    {
        return "OFXHEADER:100\r\nDATA:OFXSGML\r\nVERSION:102\r\nENCODING:USASCII\r\nCHARSET:1252\r\n\r\n<OFX><BANKMSGSRSV1><STMTTRNRS><STMTRS><CURDEF>KWD<BANKACCTFROM><BANKID>KWNB01<ACCTID>0100200300<ACCTTYPE>CHECKING</BANKACCTFROM><BANKTRANLIST><DTSTART>20260301<DTEND>20260331"
            . "<STMTTRN><TRNTYPE>{$type}<DTPOSTED>{$at}<TRNAMT>{$amount}<FITID>F1</STMTTRN></BANKTRANLIST><LEDGERBAL><BALAMT>80.000<DTASOF>20260331</LEDGERBAL></STMTRS></STMTTRNRS></BANKMSGSRSV1></OFX>";
    }

    /**
     * @param  array{string, string}  $opening  اليوم والرصيد
     * @param  array{string, string}  $closing
     * @param  list<array{0: string, 1: string, 2: string, 3?: string}>  $entries  ويومُ القيمة رابعاً
     */
    private static function statement(string $format, string $number, array $opening, array $closing, array $entries): string
    {
        if ($format === 'sta') return self::mt940($opening[0], $opening[1], $closing[0], $closing[1], $entries, number: $number);

        $balance = static fn (string $code, array $one): string => "<Bal><Tp><CdOrPrtry><Cd>{$code}</Cd></CdOrPrtry></Tp><Amt Ccy=\"KWD\">{$one[1]}</Amt><CdtDbtInd>CRDT</CdtDbtInd><Dt><Dt>{$one[0]}</Dt></Dt></Bal>";

        return '<?xml version="1.0" encoding="UTF-8"?><Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.02"><BkToCstmrStmt><GrpHdr><MsgId>M1</MsgId><CreDtTm>2026-04-01T06:00:00+03:00</CreDtTm></GrpHdr><Stmt><Id>S' . $number . '</Id><CreDtTm>2026-04-01T06:00:00+03:00</CreDtTm>'
            . '<Acct><Id><Othr><Id>0100200300</Id></Othr></Id><Ccy>KWD</Ccy></Acct>' . $balance('OPBD', $opening) . $balance('CLBD', $closing)
            . implode('', array_map(static fn (array $one): string => '<Ntry><Amt Ccy="KWD">' . ltrim($one[1], '-') . '</Amt><CdtDbtInd>' . ($one[1][0] === '-' ? 'DBIT' : 'CRDT') . "</CdtDbtInd><Sts>BOOK</Sts><BookgDt><Dt>{$one[0]}</Dt></BookgDt>"
                . (isset($one[3]) ? "<ValDt><Dt>{$one[3]}</Dt></ValDt>" : '') . ($one[2] === '' ? '' : "<AcctSvcrRef>{$one[2]}</AcctSvcrRef>") . '</Ntry>', $entries)) . '</Stmt></BkToCstmrStmt></Document>';
    }
}
